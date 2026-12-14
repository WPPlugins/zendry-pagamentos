<?php
/**
 * Admin side: connecting the key (check + payment notice on Zendry), the settings link and the order actions
 * ("Check payment on Zendry" and, with a test key, "Simulate Pix payment").
 *
 * @package ZendryPagamentos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin helpers.
 */
class Zendry_Admin {

	const OPTION_WEBHOOK = 'zendry_pagamentos_webhook';

	/**
	 * The signing secret of this store's endpoint on Zendry: notices signed with it are trusted without reading the
	 * charge on the API.
	 */
	const OPTION_SECRET = 'zendry_pagamentos_webhook_secret';

	/**
	 * Which set of events this store's endpoint was last brought up to (see EVENTS).
	 */
	const OPTION_EVENTS = 'zendry_pagamentos_webhook_events';

	/**
	 * The events this store needs: Pix received (0.1) and card approved (0.3).
	 */
	const EVENTS = array( 'pix.received', 'card.approved' );

	/**
	 * Version of EVENTS: when it changes, stores already connected get the new events without saving the settings.
	 */
	const EVENTS_VERSION = '2';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'plugin_action_links_' . plugin_basename( ZENDRY_PAGAMENTOS_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_zendry_check_payment', array( __CLASS__, 'action_check_payment' ) );
		add_action( 'woocommerce_order_action_zendry_simulate_payment', array( __CLASS__, 'action_simulate_payment' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_renew_endpoint' ) );
	}

	/**
	 * Stores connected before 0.2.0 have an endpoint on Zendry without the store's own signing secret, and stores
	 * connected before 0.3.0 one without the "card approved" event: bring it up to date once (at most one try a day),
	 * without waiting for the merchant to save the settings again.
	 */
	public static function maybe_renew_endpoint() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( ! get_option( self::OPTION_WEBHOOK ) ) {
			return;
		}
		if ( get_option( self::OPTION_SECRET ) && self::EVENTS_VERSION === get_option( self::OPTION_EVENTS ) ) {
			return;
		}
		if ( get_transient( 'zendry_pagamentos_renew_endpoint' ) ) {
			return;
		}
		set_transient( 'zendry_pagamentos_renew_endpoint', 1, DAY_IN_SECONDS );
		$gateway = Zendry_Orders::gateway();
		if ( $gateway ) {
			self::connect( $gateway, true );
		}
	}

	/**
	 * Message on the settings page (nothing when running quietly).
	 *
	 * @param string $type    message|error.
	 * @param string $message Text.
	 * @param bool   $quiet   No message.
	 */
	private static function notice( $type, $message, $quiet ) {
		if ( $quiet || ! class_exists( 'WC_Admin_Settings' ) ) {
			return;
		}
		if ( 'error' === $type ) {
			WC_Admin_Settings::add_error( $message );
		} else {
			WC_Admin_Settings::add_message( $message );
		}
	}

	/**
	 * "Settings" link on the plugins list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=zendry_pix' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'zendry-pagamentos' ) . '</a>' );
		return $links;
	}

	/**
	 * Checks the key and makes sure Zendry sends the "Pix received" and "card approved" notices to this store.
	 *
	 * A store that is not reachable from the internet (localhost, .test, .local) does not get notices: the payment is
	 * confirmed by the order page and by the check every five minutes.
	 *
	 * The endpoint is created by the plugin, and Zendry answers with its own signing secret, which the plugin keeps to
	 * check each notice. An endpoint for this address without that secret (made by hand, or by a version before 0.2.0)
	 * is replaced by a new one.
	 *
	 * @param Zendry_Gateway_Pix $gateway Gateway with the new key.
	 * @param bool               $quiet   No messages (outside the settings page).
	 */
	public static function connect( $gateway, $quiet = false ) {
		$api  = $gateway->api();
		$list = $api->list_webhook_endpoints();

		if ( is_wp_error( $list ) ) {
			$data = $list->get_error_data();
			$http = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			if ( 401 === $http || 403 === $http ) {
				self::notice( 'error', __( 'Zendry did not accept this API key. Check that you copied the whole key from the Zendry panel (menu Integrations).', 'zendry-pagamentos' ), $quiet );
			} else {
				self::notice(
					'error',
					sprintf(
						/* translators: %s: error */
						__( 'Could not check the key with Zendry now (%s). The key was saved; save again later to finish the connection.', 'zendry-pagamentos' ),
						$list->get_error_message()
					),
					$quiet
				);
			}
			$gateway->log( 'error', 'Key check failed: ' . $list->get_error_message() );
			return;
		}

		$url = Zendry_Rest::webhook_url();
		if ( ! self::is_public_url( $url ) ) {
			delete_option( self::OPTION_WEBHOOK );
			delete_option( self::OPTION_SECRET );
			self::notice( 'message', __( 'Key accepted by Zendry. This store is not reachable from the internet, so payments are confirmed on the order page and by the automatic check every five minutes.', 'zendry-pagamentos' ), $quiet );
			return;
		}

		$existing  = null;
		$endpoints = isset( $list['endpoints'] ) && is_array( $list['endpoints'] ) ? $list['endpoints'] : array();
		foreach ( $endpoints as $endpoint ) {
			if ( isset( $endpoint['url'] ) && untrailingslashit( $endpoint['url'] ) === untrailingslashit( $url ) ) {
				$existing = $endpoint;
				break;
			}
		}

		// The endpoint this plugin created and whose secret it keeps: only make sure it gets the notice.
		$ours = $existing
			&& '' !== (string) get_option( self::OPTION_SECRET, '' )
			&& (string) $existing['id'] === (string) get_option( self::OPTION_WEBHOOK, '' );
		if ( $existing && ( $ours || ! empty( $existing['managed'] ) ) ) {
			$events  = isset( $existing['events'] ) && is_array( $existing['events'] ) ? $existing['events'] : array();
			$missing = in_array( '*', $events, true ) ? array() : array_diff( self::EVENTS, $events );
			$ok      = ! empty( $existing['active'] ) && empty( $missing );
			// A managed endpoint (the mirror of a fixed channel) only changes in the Zendry panel.
			if ( ! $ok && empty( $existing['managed'] ) ) {
				$updated = $api->update_webhook_endpoint(
					(string) $existing['id'],
					array(
						'events' => array_values( array_unique( array_merge( $events, self::EVENTS ) ) ),
						'active' => true,
					)
				);
				if ( is_wp_error( $updated ) ) {
					$gateway->log( 'error', sprintf( 'Webhook endpoint %s not updated: %s', $existing['id'], $updated->get_error_message() ) );
					update_option( self::OPTION_WEBHOOK, (string) $existing['id'], false );
					return;
				}
			}
			update_option( self::OPTION_WEBHOOK, (string) $existing['id'], false );
			update_option( self::OPTION_EVENTS, self::EVENTS_VERSION, false );
			self::notice( 'message', __( 'Connected to Zendry. Payments are confirmed automatically.', 'zendry-pagamentos' ), $quiet );
			return;
		}

		$created = $api->create_webhook_endpoint(
			$url,
			self::EVENTS,
			'WooCommerce - ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		if ( is_wp_error( $created ) || empty( $created['id'] ) ) {
			$message = is_wp_error( $created ) ? $created->get_error_message() : 'no id';
			self::notice(
				'error',
				sprintf(
					/* translators: %s: error */
					__( 'Key accepted, but the payment notice could not be registered on Zendry (%s). Payments are still confirmed by the automatic check every five minutes.', 'zendry-pagamentos' ),
					$message
				),
				$quiet
			);
			$gateway->log( 'error', 'Webhook registration failed: ' . $message );
			return;
		}
		update_option( self::OPTION_WEBHOOK, (string) $created['id'], false );
		update_option( self::OPTION_EVENTS, self::EVENTS_VERSION, false );
		$secret = isset( $created['signing_secret'] ) ? trim( (string) $created['signing_secret'] ) : '';
		if ( '' !== $secret ) {
			update_option( self::OPTION_SECRET, $secret, false );
		} else {
			delete_option( self::OPTION_SECRET );
		}
		$gateway->log( 'info', sprintf( 'Webhook endpoint %s registered (%s).', $created['id'], '' !== $secret ? 'with its own signing secret' : 'without a signing secret' ) );

		// The endpoint for this address that had no secret of ours: the new one replaces it (one notice per address).
		if ( $existing && empty( $existing['managed'] ) && ! empty( $existing['id'] ) ) {
			$removed = $api->delete_webhook_endpoint( (string) $existing['id'] );
			if ( is_wp_error( $removed ) ) {
				$gateway->log( 'error', sprintf( 'Old webhook endpoint %s not removed: %s', $existing['id'], $removed->get_error_message() ) );
			}
		}
		self::notice( 'message', __( 'Connected to Zendry. Payments are confirmed automatically.', 'zendry-pagamentos' ), $quiet );
	}

	/**
	 * Can Zendry reach this address?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_public_url( $url ) {
		$parts = wp_parse_url( $url );
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( '' === $host || 'https' !== ( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ) ) {
			return false;
		}
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) {
			return false;
		}
		foreach ( array( '.localhost', '.local', '.test', '.example', '.invalid' ) as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return false;
			}
		}
		return ! filter_var( $host, FILTER_VALIDATE_IP ) || filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Order actions of the Pix and card orders waiting for payment.
	 *
	 * @param array    $actions Actions.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public static function order_actions( $actions, $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			global $theorder;
			$order = $theorder;
		}
		if ( Zendry_Orders::is_card_order( $order ) && ! $order->is_paid() ) {
			$actions['zendry_check_payment'] = __( 'Check card payment on Zendry', 'zendry-pagamentos' );
			return $actions;
		}
		if ( ! Zendry_Orders::is_zendry_order( $order ) || $order->is_paid() ) {
			return $actions;
		}
		$actions['zendry_check_payment'] = __( 'Check Pix payment on Zendry', 'zendry-pagamentos' );
		if ( 'producao' !== $order->get_meta( Zendry_Orders::META_ENV ) ) {
			$actions['zendry_simulate_payment'] = __( 'Simulate Pix payment (test key only)', 'zendry-pagamentos' );
		}
		return $actions;
	}

	/**
	 * "Check Pix payment on Zendry".
	 *
	 * @param WC_Order $order Order.
	 */
	public static function action_check_payment( $order ) {
		$result = Zendry_Orders::sync_order( $order );
		$order->add_order_note(
			sprintf(
				/* translators: %s: paid|pending|expired|error */
				__( 'Zendry: manual check — %s.', 'zendry-pagamentos' ),
				self::status_label( $result )
			)
		);
	}

	/**
	 * "Simulate Pix payment": test environment only (Zendry refuses it with a production key).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function action_simulate_payment( $order ) {
		$gateway = Zendry_Orders::gateway();
		if ( ! $gateway || ! Zendry_Orders::is_zendry_order( $order ) ) {
			return;
		}
		$response = $gateway->api()->simulate_payment( (string) $order->get_meta( Zendry_Orders::META_CHARGE_ID ) );
		if ( is_wp_error( $response ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: error */
					__( 'Zendry: the simulation was refused (%s). Only test keys can simulate payments.', 'zendry-pagamentos' ),
					$response->get_error_message()
				)
			);
			return;
		}
		$order->add_order_note( __( 'Zendry: payment simulated in the test environment.', 'zendry-pagamentos' ) );
		// No check here: the order is confirmed by Zendry's "Pix received" notice, as a real payment would be.
	}

	/**
	 * Label of the check result.
	 *
	 * @param string $result Result.
	 * @return string
	 */
	private static function status_label( $result ) {
		switch ( $result ) {
			case 'paid':
				return __( 'paid', 'zendry-pagamentos' );
			case 'pending':
				return __( 'waiting for payment', 'zendry-pagamentos' );
			case 'expired':
				return __( 'expired', 'zendry-pagamentos' );
			default:
				return __( 'could not check now', 'zendry-pagamentos' );
		}
	}
}
