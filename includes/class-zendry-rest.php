<?php
/**
 * The store's REST routes:
 *   POST /wp-json/zendry/v1/webhook       the notice from Zendry ("Pix received", "card approved"): signed with this
 *                                         store's own secret it confirms the order by itself; otherwise it is only a
 *                                         signal to read the charge (Pix) or the payment link (card);
 *   GET  /wp-json/zendry/v1/order-status  the order page asking whether the order was paid (needs the order key).
 *
 * @package ZendryPagamentos
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST routes.
 */
class Zendry_Rest {

	const NAMESPACE_V1 = 'zendry/v1';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * The store address that receives Zendry notices.
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return rest_url( self::NAMESPACE_V1 . '/webhook' );
	}

	/**
	 * Routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'webhook' ),
				// Public on purpose: only a notice signed with this store's secret changes the order by itself; any
				// other notice just makes the store read the charge on the API.
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/order-status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'order_status' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'order_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'key'      => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Notice from Zendry. Answers 200 even when the charge is not from this store: the account's notices also carry
	 * Pix received by other channels (links, API, app), and those are not our business.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function webhook( WP_REST_Request $request ) {
		$raw  = (string) $request->get_body();
		$body = json_decode( $raw, true );
		$data = is_array( $body ) && isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();

		// The pix.received notice carries the charge id in `charge_id` (`id` at the top is the notice's own id).
		$charge_id   = isset( $data['charge_id'] ) ? sanitize_text_field( (string) $data['charge_id'] ) : '';
		$external_id = isset( $data['external_id'] ) ? sanitize_text_field( (string) $data['external_id'] ) : '';
		if ( '' === $charge_id || '' === $external_id ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignored' => 'not a charge' ), 200 );
		}

		$order_id = wc_get_order_id_by_order_key( $external_id );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( Zendry_Orders::is_card_order( $order ) ) {
			return self::card_notice( $order, $raw, $body, $data, $charge_id, (string) $request->get_header( 'x-zendry-signature' ) );
		}
		if ( ! Zendry_Orders::is_zendry_order( $order ) || (string) $order->get_meta( Zendry_Orders::META_CHARGE_ID ) !== $charge_id ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignored' => 'not from this store' ), 200 );
		}

		$gateway = Zendry_Orders::gateway();
		$log     = static function ( $message ) use ( $gateway, $order ) {
			if ( $gateway ) {
				$gateway->log( 'info', sprintf( 'Order %d: notice — %s', $order->get_id(), $message ) );
			}
		};

		// Signed with the secret Zendry gave this store's endpoint: the notice is Zendry's word, no API read needed.
		$signed = self::signature_valid( $raw, (string) $request->get_header( 'x-zendry-signature' ) );
		if ( true === $signed && empty( $body['test'] ) && isset( $body['event'] ) && 'pix.received' === $body['event'] ) {
			$charge       = $data;
			$charge['id'] = $charge_id;
			$order        = wc_get_order( $order->get_id() );
			$result       = Zendry_Orders::apply_charge( $order, $charge );
			$log( 'signed, charge ' . $charge_id . ': ' . $result );
			if ( 'paid' === $result ) {
				return new WP_REST_Response( array( 'ok' => true, 'status' => 'paid' ), 200 );
			}
		} elseif ( false === $signed ) {
			$log( 'signature does not match this store\'s secret; reading the charge on the API' );
		}

		// A notice per charge every 10 seconds is enough (each one makes the store call the API).
		$throttle = 'zendry_wh_' . md5( $charge_id );
		if ( get_transient( $throttle ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'throttled' => true ), 200 );
		}
		set_transient( $throttle, 1, 10 );

		$log( 'received for charge ' . $charge_id );

		$result = Zendry_Orders::sync_order( $order );
		$log( 'first check: ' . $result );
		if ( 'pending' === $result ) {
			// The notice leaves Zendry the moment the Pix is paid, and Zendry's reading copy can be a moment behind:
			// look again shortly, with the order read again (someone else may have updated it meanwhile).
			sleep( 2 );
			$order  = wc_get_order( $order->get_id() );
			$result = Zendry_Orders::sync_order( $order );
			$log( 'second check: ' . $result );
		}
		if ( 'pending' === $result || 'error' === $result ) {
			// Past the one-read-per-minute window the charge itself can be read again.
			Zendry_Orders::schedule_check( $order->get_id(), 65 );
			$log( 'one more check scheduled in 65 s' );
		}
		return new WP_REST_Response( array( 'ok' => true, 'status' => $result ), 200 );
	}

	/**
	 * Notice about a card order. Only "card approved" matters (after a declined card the customer can try again on the
	 * Zendry page). Signed with this store's secret it completes the order at once; otherwise the store reads the
	 * payment link on the API.
	 *
	 * @param WC_Order $order     Order (paid with the Zendry card).
	 * @param string   $raw       Raw body.
	 * @param array    $body      Decoded body.
	 * @param array    $data      Its `data`.
	 * @param string   $charge_id Charge id of the card sale.
	 * @param string   $header    X-Zendry-Signature.
	 * @return WP_REST_Response
	 */
	private static function card_notice( $order, $raw, $body, $data, $charge_id, $header ) {
		$event = isset( $body['event'] ) ? (string) $body['event'] : '';
		if ( 'card.approved' !== $event ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignored' => 'not a card approval' ), 200 );
		}
		$gateway = Zendry_Orders::gateway();
		$log     = static function ( $message ) use ( $gateway, $order ) {
			if ( $gateway ) {
				$gateway->log( 'info', sprintf( 'Order %d: card notice — %s', $order->get_id(), $message ) );
			}
		};

		$signed   = self::signature_valid( $raw, $header );
		$approved = ! isset( $data['status'] ) || 'approved' === (string) $data['status'];
		if ( true === $signed && empty( $body['test'] ) && $approved ) {
			$order  = wc_get_order( $order->get_id() );
			$result = Zendry_Orders::apply_card_payment(
				$order,
				array(
					'transaction_id' => $charge_id,
					'amount_cents'   => isset( $data['amount_cents'] ) ? (int) $data['amount_cents'] : 0,
					'installments'   => isset( $data['installments'] ) ? (int) $data['installments'] : 0,
					'nsu'            => isset( $data['nsu'] ) ? (string) $data['nsu'] : '',
				)
			);
			$log( 'signed, charge ' . $charge_id . ': ' . $result );
			if ( 'paid' === $result ) {
				return new WP_REST_Response( array( 'ok' => true, 'status' => 'paid' ), 200 );
			}
		} elseif ( false === $signed ) {
			$log( 'signature does not match this store\'s secret; reading the payment link on the API' );
		}

		$throttle = 'zendry_wh_' . md5( 'card' . $order->get_id() );
		if ( get_transient( $throttle ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'throttled' => true ), 200 );
		}
		set_transient( $throttle, 1, 10 );

		$order  = wc_get_order( $order->get_id() );
		$result = Zendry_Orders::sync_order( $order );
		$log( 'check: ' . $result );
		if ( 'pending' === $result || 'error' === $result ) {
			Zendry_Orders::schedule_check( $order->get_id(), 30 );
			$log( 'one more check scheduled in 30 s' );
		}
		return new WP_REST_Response( array( 'ok' => true, 'status' => $result ), 200 );
	}

	/**
	 * Does the X-Zendry-Signature header match the raw body signed with this store's endpoint secret?
	 *
	 * @param string $raw    Raw request body, exactly as received.
	 * @param string $header Header value: "sha256=<hex>".
	 * @return bool|null Null when the store has no secret (endpoint registered before 0.2.0, or a local store).
	 */
	public static function signature_valid( $raw, $header ) {
		$secret = (string) get_option( Zendry_Admin::OPTION_SECRET, '' );
		if ( '' === $secret ) {
			return null;
		}
		$header = trim( $header );
		if ( '' === $header ) {
			return false;
		}
		return hash_equals( 'sha256=' . hash_hmac( 'sha256', $raw, $secret ), $header );
	}

	/**
	 * The order page asks for the status every few seconds. The answer comes from the order itself, which the Zendry
	 * notice updates; the API is read only as a fallback, at most every 30 seconds per order (Zendry answers the same
	 * Pix charge once a minute).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function order_status( WP_REST_Request $request ) {
		$order = wc_get_order( (int) $request->get_param( 'order_id' ) );
		if ( ! $order || ! hash_equals( $order->get_order_key(), (string) $request->get_param( 'key' ) ) ) {
			return new WP_REST_Response( array( 'status' => 'not_found' ), 404 );
		}
		if ( $order->is_paid() ) {
			return new WP_REST_Response( array( 'status' => 'paid' ), 200 );
		}
		if ( $order->has_status( 'cancelled' ) ) {
			return new WP_REST_Response( array( 'status' => 'expired' ), 200 );
		}

		$throttle = 'zendry_st_' . $order->get_id();
		if ( ! get_transient( $throttle ) ) {
			set_transient( $throttle, 1, 30 );
			$result = Zendry_Orders::sync_order( $order );
			if ( 'paid' === $result || 'expired' === $result ) {
				return new WP_REST_Response( array( 'status' => $result ), 200 );
			}
		}
		return new WP_REST_Response( array( 'status' => 'pending' ), 200 );
	}
}
