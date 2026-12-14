<?php
/**
 * The order side: confirming the Pix and the card with Zendry, the Pix box and the card box on the order page, the Pix
 * in the e-mail, and the periodic check of pending orders.
 *
 * Rule of trust: the store only marks an order as paid after READING the charge (Pix) or the payment link (card) from
 * the Zendry API with the merchant's key, or on a notice signed with this store's own secret. Any other notice arriving
 * at the store is only a signal to go and check.
 *
 * @package ZendryPagamentos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order helpers.
 */
class Zendry_Orders {

	const META_CHARGE_ID  = '_zendry_charge_id';
	const META_PIX_CODE   = '_zendry_pix_code';
	const META_EXPIRES_AT = '_zendry_expires_at';
	const META_ENV        = '_zendry_environment';
	const META_LINK_ID    = '_zendry_link_id';
	const META_LINK_URL   = '_zendry_link_url';

	/**
	 * The Pix box already printed in this request (the thank-you hook and the order details hook may both run).
	 *
	 * @var bool
	 */
	private static $box_rendered = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'zendry_pagamentos_check_pending', array( __CLASS__, 'check_pending_orders' ) );
		add_action( 'zendry_pagamentos_check_order', array( __CLASS__, 'check_order' ) );
		add_action( 'woocommerce_order_details_before_order_table', array( __CLASS__, 'render_pix_box' ), 5 );
		// Block themes render the "order received" page with blocks, which run this hook but not the one above.
		add_action( 'woocommerce_thankyou_zendry_pix', array( __CLASS__, 'render_pix_box_by_id' ), 5 );
		add_action( 'woocommerce_thankyou_zendry_card', array( __CLASS__, 'render_pix_box_by_id' ), 5 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email_instructions' ), 10, 4 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );

		// The cron event may be missing if the plugin was copied instead of activated.
		if ( ! wp_next_scheduled( 'zendry_pagamentos_check_pending' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'zendry_every_five_minutes', 'zendry_pagamentos_check_pending' );
		}
	}

	/**
	 * The Pix gateway instance (settings and API key).
	 *
	 * @return Zendry_Gateway_Pix|null
	 */
	public static function gateway() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		return isset( $gateways['zendry_pix'] ) ? $gateways['zendry_pix'] : null;
	}

	/**
	 * Is it an order paid with Zendry Pix that has a charge?
	 *
	 * @param WC_Order|false|null $order Order.
	 * @return bool
	 */
	public static function is_zendry_order( $order ) {
		return $order instanceof WC_Order
			&& 'zendry_pix' === $order->get_payment_method()
			&& '' !== (string) $order->get_meta( self::META_CHARGE_ID );
	}

	/**
	 * Is it an order paid with the Zendry card that has a payment link?
	 *
	 * @param WC_Order|false|null $order Order.
	 * @return bool
	 */
	public static function is_card_order( $order ) {
		return $order instanceof WC_Order
			&& 'zendry_card' === $order->get_payment_method()
			&& '' !== (string) $order->get_meta( self::META_LINK_ID );
	}

	/**
	 * State of a charge in English. `state` is always English; `status` is Portuguese for keys of the old contract
	 * (pago, expirado, pendente), so it is only the fallback.
	 *
	 * @param array $charge Charge from the API.
	 * @return string paid|pending|expired|... or ''.
	 */
	public static function charge_state( $charge ) {
		$value = '';
		if ( isset( $charge['state'] ) && '' !== (string) $charge['state'] ) {
			$value = (string) $charge['state'];
		} elseif ( isset( $charge['status'] ) ) {
			$value = (string) $charge['status'];
		}
		$value = strtolower( trim( $value ) );
		$pt    = array(
			'pago'      => 'paid',
			'paga'      => 'paid',
			'pendente'  => 'pending',
			'expirado'  => 'expired',
			'expirada'  => 'expired',
			'cancelado' => 'canceled',
			'cancelada' => 'canceled',
		);
		return isset( $pt[ $value ] ) ? $pt[ $value ] : $value;
	}

	/**
	 * Reads the charge. Zendry answers the same charge once a minute; inside that minute the charge is looked for
	 * among the newest paid ones (the list has no such limit), which is where a charge that has just been paid is.
	 *
	 * @param Zendry_Gateway_Pix $gateway   Gateway.
	 * @param string             $charge_id Charge id.
	 * @return array|null|WP_Error The charge; null when it was read less than a minute ago and is not paid yet.
	 */
	private static function read_charge( $gateway, $charge_id ) {
		$charge = $gateway->api()->get_charge( $charge_id );
		if ( ! Zendry_API::is_rate_limited( $charge ) ) {
			return $charge;
		}
		$found = $gateway->api()->find_charge( $charge_id, 'paid' );
		$gateway->log(
			'info',
			sprintf(
				'Charge %s read less than a minute ago; among the newest paid charges: %s.',
				$charge_id,
				is_wp_error( $found ) ? 'error ' . $found->get_error_message() : ( null === $found ? 'not there' : 'found' )
			)
		);
		return $found;
	}

	/**
	 * Reads the charge from Zendry and brings the order up to date:
	 *   paid    → payment complete (processing/completed, per WooCommerce);
	 *   expired → order cancelled (WooCommerce returns the stock);
	 *   pending → nothing.
	 *
	 * @param WC_Order $order Order.
	 * @return string paid|pending|expired|error|ignored
	 */
	public static function sync_order( $order ) {
		if ( self::is_card_order( $order ) ) {
			return self::sync_card_order( $order );
		}
		if ( ! self::is_zendry_order( $order ) ) {
			return 'ignored';
		}
		if ( $order->is_paid() ) {
			return 'paid';
		}

		$gateway = self::gateway();
		if ( ! $gateway ) {
			return 'error';
		}

		$charge_id = (string) $order->get_meta( self::META_CHARGE_ID );

		// One check at a time per order (the page, the cron and the notice may arrive together).
		$lock = 'zendry_sync_' . $order->get_id();
		if ( get_transient( $lock ) ) {
			$gateway->log( 'info', sprintf( 'Order %d: another check is running.', $order->get_id() ) );
			return 'pending';
		}
		set_transient( $lock, 1, 15 );

		$charge = self::read_charge( $gateway, $charge_id );
		delete_transient( $lock );

		if ( null === $charge ) {
			// Read less than a minute ago and not among the newest paid charges: still waiting.
			return 'pending';
		}
		if ( is_wp_error( $charge ) ) {
			$gateway->log( 'error', sprintf( 'Order %d: could not read charge %s: %s', $order->get_id(), $charge_id, $charge->get_error_message() ) );
			return 'error';
		}

		return self::apply_charge( $order, $charge );
	}

	/**
	 * Brings the order up to date with a charge read from Zendry — from the API, or from a notice signed with this
	 * store's secret (the notice carries the same fields; its charge id comes in `charge_id`).
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge: id, external_id, amount_cents, state/status, end_to_end_id, environment, payer.
	 * @return string paid|pending|expired|error|ignored
	 */
	public static function apply_charge( $order, $charge ) {
		if ( ! self::is_zendry_order( $order ) ) {
			return 'ignored';
		}
		if ( $order->is_paid() ) {
			return 'paid';
		}
		$gateway = self::gateway();
		if ( ! $gateway ) {
			return 'error';
		}
		$charge_id = (string) $order->get_meta( self::META_CHARGE_ID );

		// The charge must be the one of this order.
		if ( ! isset( $charge['id'] ) || (string) $charge['id'] !== $charge_id ) {
			return 'error';
		}
		if ( isset( $charge['external_id'] ) && (string) $charge['external_id'] !== $order->get_order_key() ) {
			$gateway->log( 'error', sprintf( 'Order %d: charge %s belongs to another order.', $order->get_id(), $charge_id ) );
			return 'error';
		}

		if ( ! empty( $charge['environment'] ) ) {
			$order->update_meta_data( self::META_ENV, sanitize_key( $charge['environment'] ) );
		}

		$status = self::charge_state( $charge );
		$gateway->log( 'info', sprintf( 'Order %d: charge %s is %s.', $order->get_id(), $charge_id, '' !== $status ? $status : '(no state)' ) );

		if ( 'paid' === $status ) {
			$amount = isset( $charge['amount_cents'] ) ? (int) $charge['amount_cents'] : 0;
			if ( $amount !== self::order_amount_cents( $order ) ) {
				// Never expected (the charge is created with the order total); keep the order for the merchant to look at.
				$order->add_order_note(
					sprintf(
						/* translators: 1: amount paid, 2: order total */
						__( 'Zendry: Pix paid with an amount (%1$s) different from the order total (%2$s). Please check before shipping.', 'zendry-pagamentos' ),
						wc_price( $amount / 100 ),
						wc_price( $order->get_total() )
					)
				);
				$order->update_status( 'on-hold' );
				$order->save();
				return 'error';
			}

			$was_cancelled = $order->has_status( 'cancelled' );
			$payer         = isset( $charge['payer']['name'] ) ? sanitize_text_field( $charge['payer']['name'] ) : '';
			$e2e           = isset( $charge['end_to_end_id'] ) ? sanitize_text_field( $charge['end_to_end_id'] ) : '';
			$test          = isset( $charge['environment'] ) && 'producao' !== $charge['environment'];

			$order->payment_complete( $charge_id );
			$note = __( 'Zendry: Pix received.', 'zendry-pagamentos' );
			if ( $payer ) {
				/* translators: %s: payer name */
				$note .= ' ' . sprintf( __( 'Payer: %s.', 'zendry-pagamentos' ), $payer );
			}
			if ( $e2e ) {
				/* translators: %s: Pix end-to-end id */
				$note .= ' ' . sprintf( __( 'End-to-end: %s.', 'zendry-pagamentos' ), $e2e );
			}
			if ( $test ) {
				$note .= ' ' . __( '(test environment)', 'zendry-pagamentos' );
			}
			$order->add_order_note( $note );
			if ( $was_cancelled ) {
				$order->add_order_note( __( 'Zendry: the Pix was paid after the order had been cancelled. The order was reopened as paid; check the stock before shipping.', 'zendry-pagamentos' ) );
			}
			$order->save();
			return 'paid';
		}

		if ( 'expired' === $status ) {
			if ( $order->has_status( array( 'on-hold', 'pending' ) ) ) {
				$order->update_status( 'cancelled', __( 'Zendry: the Pix QR Code expired without payment.', 'zendry-pagamentos' ) );
			}
			$order->save();
			return 'expired';
		}

		$order->save();
		return 'pending';
	}

	/**
	 * Reads the order's payment link from Zendry and brings the order up to date:
	 *   paid             → payment complete;
	 *   expired/canceled → order cancelled, if it was still waiting;
	 *   active           → nothing.
	 *
	 * @param WC_Order $order Order.
	 * @return string paid|pending|expired|error|ignored
	 */
	public static function sync_card_order( $order ) {
		if ( ! self::is_card_order( $order ) ) {
			return 'ignored';
		}
		if ( $order->is_paid() ) {
			return 'paid';
		}
		$gateway = self::gateway();
		if ( ! $gateway ) {
			return 'error';
		}
		$link_id = (string) $order->get_meta( self::META_LINK_ID );

		$lock = 'zendry_sync_' . $order->get_id();
		if ( get_transient( $lock ) ) {
			$gateway->log( 'info', sprintf( 'Order %d: another check is running.', $order->get_id() ) );
			return 'pending';
		}
		set_transient( $lock, 1, 15 );
		$link = $gateway->api()->get_payment_link( $link_id );
		delete_transient( $lock );

		if ( is_wp_error( $link ) ) {
			$gateway->log( 'error', sprintf( 'Order %d: could not read payment link %s: %s', $order->get_id(), $link_id, $link->get_error_message() ) );
			return 'error';
		}
		// The link must be the one of this order.
		if ( ! isset( $link['id'] ) || (string) $link['id'] !== $link_id
			|| ! isset( $link['external_id'] ) || (string) $link['external_id'] !== $order->get_order_key() ) {
			$gateway->log( 'error', sprintf( 'Order %d: payment link %s belongs to another order.', $order->get_id(), $link_id ) );
			return 'error';
		}

		$state = isset( $link['state'] ) ? strtolower( (string) $link['state'] ) : '';
		$gateway->log( 'info', sprintf( 'Order %d: payment link %s is %s.', $order->get_id(), $link_id, '' !== $state ? $state : '(no state)' ) );

		if ( 'paid' === $state ) {
			if ( (int) ( isset( $link['amount_cents'] ) ? $link['amount_cents'] : 0 ) !== self::order_amount_cents( $order ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: amount of the payment link, 2: order total */
						__( 'Zendry: card paid on a payment link of %1$s, different from the order total (%2$s). Please check before shipping.', 'zendry-pagamentos' ),
						wc_price( ( isset( $link['amount_cents'] ) ? (int) $link['amount_cents'] : 0 ) / 100 ),
						wc_price( $order->get_total() )
					)
				);
				$order->update_status( 'on-hold' );
				$order->save();
				return 'error';
			}
			$payment = isset( $link['payment'] ) && is_array( $link['payment'] ) ? $link['payment'] : array();
			return self::apply_card_payment(
				$order,
				array(
					'transaction_id' => $link_id,
					'amount_cents'   => isset( $payment['amount_cents'] ) ? (int) $payment['amount_cents'] : self::order_amount_cents( $order ),
					'installments'   => isset( $payment['installments'] ) ? (int) $payment['installments'] : 0,
					'nsu'            => '',
				)
			);
		}

		if ( 'expired' === $state || 'canceled' === $state ) {
			if ( $order->has_status( array( 'pending', 'on-hold' ) ) ) {
				$order->update_status( 'cancelled', __( 'Zendry: the card payment page expired without payment.', 'zendry-pagamentos' ) );
			}
			return 'expired';
		}
		return 'pending';
	}

	/**
	 * Completes a card order: from Zendry's signed "card approved" notice, or from the payment link read on the API.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $paid  transaction_id (charge or link id), amount_cents (what the customer paid, with the
	 *                        installment interest when they pay it), installments, nsu.
	 * @return string paid|error|ignored
	 */
	public static function apply_card_payment( $order, $paid ) {
		if ( ! self::is_card_order( $order ) ) {
			return 'ignored';
		}
		if ( $order->is_paid() ) {
			return 'paid';
		}
		$total  = self::order_amount_cents( $order );
		$amount = isset( $paid['amount_cents'] ) ? (int) $paid['amount_cents'] : 0;
		if ( $amount < $total ) {
			// Never expected (the link is created with the order total); keep the order for the merchant to look at.
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount paid, 2: order total */
					__( 'Zendry: card paid with an amount (%1$s) lower than the order total (%2$s). Please check before shipping.', 'zendry-pagamentos' ),
					wc_price( $amount / 100 ),
					wc_price( $order->get_total() )
				)
			);
			$order->update_status( 'on-hold' );
			$order->save();
			return 'error';
		}

		$was_cancelled = $order->has_status( 'cancelled' );
		$installments  = isset( $paid['installments'] ) ? (int) $paid['installments'] : 0;
		$nsu           = isset( $paid['nsu'] ) ? preg_replace( '/\D/', '', (string) $paid['nsu'] ) : '';

		$order->payment_complete( sanitize_text_field( (string) $paid['transaction_id'] ) );
		$note = $installments > 1
			/* translators: %d: number of installments */
			? sprintf( __( 'Zendry: credit card payment approved in %dx.', 'zendry-pagamentos' ), $installments )
			: __( 'Zendry: credit card payment approved.', 'zendry-pagamentos' );
		if ( $amount > $total ) {
			/* translators: %s: amount paid by the customer */
			$note .= ' ' . sprintf( __( 'The customer paid %s with the installment interest.', 'zendry-pagamentos' ), wp_strip_all_tags( wc_price( $amount / 100 ) ) );
		}
		if ( '' !== $nsu ) {
			/* translators: %s: card authorization NSU */
			$note .= ' ' . sprintf( __( 'NSU: %s.', 'zendry-pagamentos' ), $nsu );
		}
		$order->add_order_note( $note );
		if ( $was_cancelled ) {
			$order->add_order_note( __( 'Zendry: the card was paid after the order had been cancelled. The order was reopened as paid; check the stock before shipping.', 'zendry-pagamentos' ) );
		}
		$order->save();
		return 'paid';
	}

	/**
	 * The order total in cents.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	public static function order_amount_cents( $order ) {
		return (int) round( (float) $order->get_total() * 100 );
	}

	/**
	 * Schedules one more check of an order, once (a second call while one is scheduled does nothing).
	 *
	 * @param int $order_id Order id.
	 * @param int $delay    Seconds from now.
	 */
	public static function schedule_check( $order_id, $delay ) {
		$args = array( (int) $order_id );
		if ( ! wp_next_scheduled( 'zendry_pagamentos_check_order', $args ) ) {
			wp_schedule_single_event( time() + (int) $delay, 'zendry_pagamentos_check_order', $args );
		}
	}

	/**
	 * Cron: the check scheduled by schedule_check().
	 *
	 * @param int $order_id Order id.
	 */
	public static function check_order( $order_id ) {
		$order = wc_get_order( (int) $order_id );
		if ( ( self::is_zendry_order( $order ) || self::is_card_order( $order ) ) && $order->has_status( array( 'on-hold', 'pending' ) ) ) {
			self::sync_order( $order );
		}
	}

	/**
	 * Cron: checks the Pix and card orders still waiting (last 2 days).
	 */
	public static function check_pending_orders() {
		foreach ( array( 'zendry_pix', 'zendry_card' ) as $method ) {
			$orders = wc_get_orders(
				array(
					'payment_method' => $method,
					'status'         => array( 'wc-on-hold', 'wc-pending' ),
					'date_created'   => '>' . ( time() - 2 * DAY_IN_SECONDS ),
					'limit'          => 50,
					'orderby'        => 'date',
					'order'          => 'ASC',
				)
			);
			foreach ( $orders as $order ) {
				self::sync_order( $order );
			}
		}
	}

	/**
	 * Registers the order page assets.
	 */
	public static function register_assets() {
		if ( wp_script_is( 'zendry-pix-order', 'registered' ) ) {
			return;
		}
		wp_register_script( 'zendry-qrcode', ZENDRY_PAGAMENTOS_URL . 'assets/js/vendor/qrcode.js', array(), '1.5.4', true );
		wp_register_script( 'zendry-pix-order', ZENDRY_PAGAMENTOS_URL . 'assets/js/pix-order.js', array( 'zendry-qrcode' ), ZENDRY_PAGAMENTOS_VERSION, true );
		wp_register_script( 'zendry-card-order', ZENDRY_PAGAMENTOS_URL . 'assets/js/card-order.js', array(), ZENDRY_PAGAMENTOS_VERSION, true );
		wp_register_style( 'zendry-pagamentos', ZENDRY_PAGAMENTOS_URL . 'assets/css/zendry.css', array(), ZENDRY_PAGAMENTOS_VERSION );
	}

	/**
	 * The Pix box on the "order received" page and on "My account › Order": QR Code, copy-and-paste code and the
	 * automatic confirmation.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function render_pix_box( $order ) {
		if ( ! self::$box_rendered && self::is_card_order( $order ) ) {
			self::render_card_box( $order );
			return;
		}
		if ( self::$box_rendered || ! self::is_zendry_order( $order ) ) {
			return;
		}
		self::$box_rendered = true;

		if ( $order->is_paid() ) {
			echo '<div class="zendry-pix zendry-pix--paid"><p><strong>' . esc_html__( 'Payment confirmed. Thank you!', 'zendry-pagamentos' ) . '</strong></p></div>';
			return;
		}
		if ( ! $order->has_status( array( 'on-hold', 'pending' ) ) ) {
			return;
		}

		$code       = (string) $order->get_meta( self::META_PIX_CODE );
		$expires_at = (int) $order->get_meta( self::META_EXPIRES_AT );
		if ( '' === $code ) {
			return;
		}

		// Block themes render the page before `wp_enqueue_scripts`: register here too, or the data below is lost.
		self::register_assets();
		wp_enqueue_style( 'zendry-pagamentos' );
		wp_enqueue_script( 'zendry-pix-order' );
		wp_localize_script(
			'zendry-pix-order',
			'zendryPix',
			array(
				'statusUrl' => rest_url( 'zendry/v1/order-status' ),
				'orderId'   => $order->get_id(),
				'orderKey'  => $order->get_order_key(),
				'expiresAt' => $expires_at,
				'i18n'      => array(
					'copied'  => __( 'Code copied!', 'zendry-pagamentos' ),
					'copy'    => __( 'Copy code', 'zendry-pagamentos' ),
					'paid'    => __( 'Payment confirmed. Thank you!', 'zendry-pagamentos' ),
					'expired' => __( 'This Pix expired. Please place the order again.', 'zendry-pagamentos' ),
					'left'    => __( 'Expires in', 'zendry-pagamentos' ),
				),
			)
		);

		$is_test = 'sandbox' === $order->get_meta( self::META_ENV );
		?>
		<section class="zendry-pix" data-zendry-pix>
			<h2 class="zendry-pix__title"><?php esc_html_e( 'Pay with Pix', 'zendry-pagamentos' ); ?></h2>
			<?php if ( $is_test ) : ?>
				<p class="zendry-pix__test"><?php esc_html_e( 'Test environment: this Pix does not move real money.', 'zendry-pagamentos' ); ?></p>
			<?php endif; ?>
			<ol class="zendry-pix__steps">
				<li><?php esc_html_e( 'Open your bank app and choose Pix.', 'zendry-pagamentos' ); ?></li>
				<li><?php esc_html_e( 'Scan the QR Code or paste the copy-and-paste code.', 'zendry-pagamentos' ); ?></li>
				<li><?php esc_html_e( 'This page updates by itself once the payment is confirmed.', 'zendry-pagamentos' ); ?></li>
			</ol>
			<div class="zendry-pix__qr"><canvas data-zendry-qr aria-label="<?php esc_attr_e( 'Pix QR Code', 'zendry-pagamentos' ); ?>"></canvas></div>
			<label class="zendry-pix__label" for="zendry-pix-code"><?php esc_html_e( 'Pix copy and paste', 'zendry-pagamentos' ); ?></label>
			<textarea id="zendry-pix-code" class="zendry-pix__code" readonly rows="3" data-zendry-code><?php echo esc_textarea( $code ); ?></textarea>
			<button type="button" class="button zendry-pix__copy" data-zendry-copy><?php esc_html_e( 'Copy code', 'zendry-pagamentos' ); ?></button>
			<p class="zendry-pix__status" data-zendry-status aria-live="polite">
				<?php esc_html_e( 'Waiting for payment…', 'zendry-pagamentos' ); ?>
				<span data-zendry-timer></span>
			</p>
		</section>
		<?php
	}

	/**
	 * The card box on the "order received" page — where the Zendry page sends the customer after paying — and on
	 * "My account › Order": confirms the payment right away (the notice usually got here first) and, while it is not
	 * confirmed, keeps asking and offers the payment page again.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function render_card_box( $order ) {
		self::$box_rendered = true;

		if ( ! $order->is_paid() && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			// One read of the link per order every 10 seconds (the page may be reloaded).
			$throttle = 'zendry_cb_' . $order->get_id();
			if ( ! get_transient( $throttle ) ) {
				set_transient( $throttle, 1, 10 );
				self::sync_card_order( $order );
				$order = wc_get_order( $order->get_id() );
			}
		}

		if ( $order->is_paid() ) {
			echo '<div class="zendry-pix zendry-pix--paid"><p><strong>' . esc_html__( 'Payment confirmed. Thank you!', 'zendry-pagamentos' ) . '</strong></p></div>';
			return;
		}
		if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			return;
		}

		$url        = (string) $order->get_meta( self::META_LINK_URL );
		$expires_at = (int) $order->get_meta( self::META_EXPIRES_AT );

		self::register_assets();
		wp_enqueue_style( 'zendry-pagamentos' );
		wp_enqueue_script( 'zendry-card-order' );
		wp_localize_script(
			'zendry-card-order',
			'zendryCard',
			array(
				'statusUrl' => rest_url( 'zendry/v1/order-status' ),
				'orderId'   => $order->get_id(),
				'orderKey'  => $order->get_order_key(),
				'i18n'      => array(
					'paid'    => __( 'Payment confirmed. Thank you!', 'zendry-pagamentos' ),
					'expired' => __( 'The payment time is over. Please place the order again.', 'zendry-pagamentos' ),
				),
			)
		);
		?>
		<section class="zendry-pix" data-zendry-card>
			<h2 class="zendry-pix__title"><?php esc_html_e( 'Credit card payment', 'zendry-pagamentos' ); ?></h2>
			<p class="zendry-pix__status" data-zendry-status aria-live="polite">
				<?php esc_html_e( 'Waiting for Zendry to confirm the payment… This page updates by itself.', 'zendry-pagamentos' ); ?>
			</p>
			<?php if ( '' !== $url && $expires_at > time() ) : ?>
				<p><?php esc_html_e( 'Have not paid yet?', 'zendry-pagamentos' ); ?></p>
				<a class="button zendry-pix__copy" href="<?php echo esc_url( $url ); ?>" data-zendry-pay><?php esc_html_e( 'Pay by credit card', 'zendry-pagamentos' ); ?></a>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Same box, from the thank-you hook (which passes the order id).
	 *
	 * @param int $order_id Order id.
	 */
	public static function render_pix_box_by_id( $order_id ) {
		self::render_pix_box( wc_get_order( $order_id ) );
	}

	/**
	 * The Pix copy-and-paste in the "order on hold" e-mail to the customer.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Sent to the admin.
	 * @param bool     $plain_text    Plain text e-mail.
	 * @param WC_Email $email         E-mail.
	 */
	public static function email_instructions( $order, $sent_to_admin, $plain_text, $email = null ) {
		if ( $sent_to_admin || ! self::is_zendry_order( $order ) || ! $order->has_status( 'on-hold' ) ) {
			return;
		}
		$code = (string) $order->get_meta( self::META_PIX_CODE );
		if ( '' === $code ) {
			return;
		}
		$url = $order->get_checkout_order_received_url();

		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Pay with Pix', 'zendry-pagamentos' ) . "\n";
			echo esc_html__( 'Pix copy and paste:', 'zendry-pagamentos' ) . "\n" . esc_html( $code ) . "\n";
			echo esc_html__( 'QR Code and payment status:', 'zendry-pagamentos' ) . ' ' . esc_url( $url ) . "\n\n";
			return;
		}
		?>
		<h2><?php esc_html_e( 'Pay with Pix', 'zendry-pagamentos' ); ?></h2>
		<p><?php esc_html_e( 'Copy the code below and paste it in your bank app, in Pix copy and paste:', 'zendry-pagamentos' ); ?></p>
		<p style="word-break:break-all;font-family:monospace;background:#f6f7f7;padding:12px;border-radius:4px;"><?php echo esc_html( $code ); ?></p>
		<p><a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'See the QR Code and the payment status', 'zendry-pagamentos' ); ?></a></p>
		<?php
	}
}
