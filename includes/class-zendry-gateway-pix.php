<?php
/**
 * The Pix payment method.
 *
 * At checkout: creates a Pix charge on the merchant's Zendry account for the order total (the order key goes as
 * `external_id`), puts the order "on hold" with the stock reserved and sends the customer to the order page, where the
 * QR Code is shown. The payment is confirmed by the notice from Zendry — by itself when it is signed with this store's
 * secret, otherwise by reading the charge from the API — and, as a fallback, by the order page and by the check every
 * five minutes (see Zendry_Orders::sync_order and Zendry_Rest::webhook).
 *
 * @package ZendryPagamentos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Zendry Pix gateway.
 */
class Zendry_Gateway_Pix extends WC_Payment_Gateway {

	/**
	 * API key.
	 *
	 * @var string
	 */
	protected $api_key = '';

	/**
	 * QR Code validity, in minutes.
	 *
	 * @var int
	 */
	protected $expires_minutes = 30;

	/**
	 * Debug log on.
	 *
	 * @var bool
	 */
	protected $debug = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'zendry_pix';
		$this->icon               = ZENDRY_PAGAMENTOS_URL . 'assets/img/pix.svg';
		$this->has_fields         = false;
		$this->method_title       = __( 'Zendry – Pix', 'zendry-pagamentos' );
		$this->method_description = __( 'Receive Pix in your Zendry account. The customer sees the QR Code right after placing the order and the order is confirmed automatically.', 'zendry-pagamentos' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title           = $this->get_option( 'title' );
		$this->description     = $this->get_option( 'description' );
		$this->api_key         = trim( (string) $this->get_option( 'api_key' ) );
		$this->expires_minutes = max( 1, min( 1440, (int) $this->get_option( 'expires_minutes', 30 ) ) );
		$this->debug           = 'yes' === $this->get_option( 'debug' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'         => array(
				'title'   => __( 'Enable', 'zendry-pagamentos' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept Pix with Zendry', 'zendry-pagamentos' ),
				'default' => 'no',
			),
			'title'           => array(
				'title'       => __( 'Title', 'zendry-pagamentos' ),
				'type'        => 'text',
				'description' => __( 'Name of the payment method at checkout.', 'zendry-pagamentos' ),
				'default'     => 'Pix',
				'desc_tip'    => true,
			),
			'description'     => array(
				'title'       => __( 'Description', 'zendry-pagamentos' ),
				'type'        => 'textarea',
				'description' => __( 'Text shown to the customer when choosing Pix.', 'zendry-pagamentos' ),
				'default'     => __( 'Pay instantly with Pix. The QR Code appears right after you place the order.', 'zendry-pagamentos' ),
				'desc_tip'    => true,
			),
			'api_key'         => array(
				'title'       => __( 'Zendry API key', 'zendry-pagamentos' ),
				'type'        => 'password',
				'description' => __( 'Create the key in the Zendry panel, menu Integrations. A test key creates test charges only (no real money).', 'zendry-pagamentos' ),
				'default'     => '',
			),
			'expires_minutes' => array(
				'title'             => __( 'QR Code validity (minutes)', 'zendry-pagamentos' ),
				'type'              => 'number',
				'description'       => __( 'After this time without payment the order is cancelled and the stock returns. From 1 to 1440.', 'zendry-pagamentos' ),
				'default'           => '30',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '1440',
					'step' => '1',
				),
			),
			'debug'           => array(
				'title'       => __( 'Debug log', 'zendry-pagamentos' ),
				'type'        => 'checkbox',
				'label'       => __( 'Record the communication with Zendry in WooCommerce › Status › Logs', 'zendry-pagamentos' ),
				'default'     => 'no',
				'description' => __( 'Errors are always recorded. The API key is never recorded.', 'zendry-pagamentos' ),
			),
		);
	}

	/**
	 * API client with the merchant's key.
	 *
	 * @return Zendry_API
	 */
	public function api() {
		return new Zendry_API( $this->api_key );
	}

	/**
	 * Log (source "zendry-pagamentos"). Info only with debug on; errors always.
	 *
	 * @param string $level   info|error.
	 * @param string $message Message.
	 */
	public function log( $level, $message ) {
		if ( 'error' !== $level && ! $this->debug ) {
			return;
		}
		wc_get_logger()->log( $level, $message, array( 'source' => 'zendry-pagamentos' ) );
	}

	/**
	 * Available only with key and in Brazilian reais.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available() && '' !== $this->api_key && 'BRL' === get_woocommerce_currency();
	}

	/**
	 * Saves the settings and, with a new key, checks it and registers the payment notice on Zendry.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$old_key = $this->api_key;
		$saved   = parent::process_admin_options();
		$this->init_settings();
		$this->api_key = trim( (string) $this->get_option( 'api_key' ) );

		if ( '' === $this->api_key ) {
			return $saved;
		}
		if ( 'BRL' !== get_woocommerce_currency() ) {
			WC_Admin_Settings::add_error( __( 'Zendry Pix only works with the store currency in Brazilian reais (BRL).', 'zendry-pagamentos' ) );
		}
		if ( $old_key !== $this->api_key || ! get_option( 'zendry_pagamentos_webhook' ) ) {
			Zendry_Admin::connect( $this );
		}
		return $saved;
	}

	/**
	 * Checkout: creates (or reuses) the Pix charge and sends the customer to the order page.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( __( 'Order not found.', 'zendry-pagamentos' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$amount = Zendry_Orders::order_amount_cents( $order );
		if ( $amount < 1 ) {
			wc_add_notice( __( 'Invalid order total for Pix.', 'zendry-pagamentos' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Same order sent again (double click, going back): reuse the charge while it is valid and has the same total.
		$existing_id  = (string) $order->get_meta( Zendry_Orders::META_CHARGE_ID );
		$existing_exp = (int) $order->get_meta( Zendry_Orders::META_EXPIRES_AT );
		$existing_amt = (int) $order->get_meta( '_zendry_amount_cents' );
		$reuse        = '' !== $existing_id && $existing_exp > time() + 60 && $existing_amt === $amount;

		if ( ! $reuse ) {
			$description = sprintf(
				/* translators: 1: order number, 2: store name */
				__( 'Order %1$s - %2$s', 'zendry-pagamentos' ),
				$order->get_order_number(),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
			);
			$charge = $this->api()->create_pix_charge( $amount, $description, $order->get_order_key(), $this->expires_minutes * MINUTE_IN_SECONDS );

			if ( is_wp_error( $charge ) || empty( $charge['id'] ) || empty( $charge['pix_code'] ) ) {
				$detail = is_wp_error( $charge ) ? $charge->get_error_message() : 'response without id or Pix code';
				$this->log( 'error', sprintf( 'Order %d: Pix charge not created: %s', $order->get_id(), $detail ) );
				$order->add_order_note( sprintf( /* translators: %s: error */ __( 'Zendry: Pix not generated (%s).', 'zendry-pagamentos' ), $detail ) );
				wc_add_notice( __( 'We could not generate your Pix right now. Please try again in a few moments or choose another payment method.', 'zendry-pagamentos' ), 'error' );
				return array( 'result' => 'failure' );
			}

			$order->update_meta_data( Zendry_Orders::META_CHARGE_ID, sanitize_text_field( $charge['id'] ) );
			$order->update_meta_data( Zendry_Orders::META_PIX_CODE, sanitize_text_field( $charge['pix_code'] ) );
			$order->update_meta_data( Zendry_Orders::META_EXPIRES_AT, time() + $this->expires_minutes * MINUTE_IN_SECONDS );
			$order->update_meta_data( '_zendry_amount_cents', $amount );
			$order->set_transaction_id( sanitize_text_field( $charge['id'] ) );

			// Test or production (comes from the key): shown on the order page and in the order actions. Read from the
			// list, not from GET /charges/{id}: that one answers once a minute per charge and is kept for the payment.
			$read = $this->api()->find_charge( $charge['id'], 'pending' );
			if ( is_array( $read ) && ! empty( $read['environment'] ) ) {
				$order->update_meta_data( Zendry_Orders::META_ENV, sanitize_key( $read['environment'] ) );
			}
			$this->log( 'info', sprintf( 'Order %d: Pix charge %s created (%d cents).', $order->get_id(), $charge['id'], $amount ) );
		}

		$order->update_status(
			'on-hold',
			sprintf(
				/* translators: %s: charge id */
				__( 'Zendry: waiting for the Pix payment (charge %s).', 'zendry-pagamentos' ),
				$order->get_meta( Zendry_Orders::META_CHARGE_ID )
			)
		);
		wc_maybe_reduce_stock_levels( $order->get_id() );
		$order->save();

		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
