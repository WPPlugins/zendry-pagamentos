<?php
/**
 * The credit card payment method.
 *
 * At checkout: creates a payment link on the merchant's Zendry account for the order total (the order key goes as
 * `external_id`, the "order received" page as `return_url`) and sends the customer to the Zendry payment page, where
 * they pay by card, in installments, with the bank's verification (3DS). The card number never passes through the
 * store. Once paid, the page sends the customer back to the store.
 *
 * The payment is confirmed by Zendry's "card approved" notice — by itself when it is signed with this store's secret,
 * otherwise by reading the link from the API — and, as a fallback, by the order page and by the check every five
 * minutes (see Zendry_Orders::sync_card_order and Zendry_Rest::webhook).
 *
 * The API key, the debug log and the payment notice are the ones set up in Zendry – Pix.
 *
 * @package ZendryPagamentos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Zendry credit card gateway.
 */
class Zendry_Gateway_Card extends WC_Payment_Gateway {

	/**
	 * Maximum installments offered on the Zendry page.
	 *
	 * @var int
	 */
	protected $max_installments = 12;

	/**
	 * The customer pays the installment interest.
	 *
	 * @var bool
	 */
	protected $pass_fee = true;

	/**
	 * Payment page validity, in minutes.
	 *
	 * @var int
	 */
	protected $expires_minutes = 60;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'zendry_card';
		$this->icon               = ZENDRY_PAGAMENTOS_URL . 'assets/img/card.svg';
		$this->has_fields         = false;
		$this->method_title       = __( 'Zendry – Credit card', 'zendry-pagamentos' );
		$this->method_description = __( 'The customer pays by credit card, in installments, on the secure Zendry payment page and comes back to the store. The card number never passes through your store. Uses the API key set in Zendry – Pix.', 'zendry-pagamentos' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title            = $this->get_option( 'title' );
		$this->description      = $this->get_option( 'description' );
		$this->max_installments = max( 1, min( 21, (int) $this->get_option( 'max_installments', 12 ) ) );
		$this->pass_fee         = 'yes' === $this->get_option( 'pass_fee', 'yes' );
		$this->expires_minutes  = max( 5, min( 1440, (int) $this->get_option( 'expires_minutes', 60 ) ) );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'          => array(
				'title'       => __( 'Enable', 'zendry-pagamentos' ),
				'type'        => 'checkbox',
				'label'       => __( 'Accept credit card with Zendry', 'zendry-pagamentos' ),
				'default'     => 'no',
				'description' => __( 'Your Zendry account must be enabled for card payments.', 'zendry-pagamentos' ),
			),
			'title'            => array(
				'title'       => __( 'Title', 'zendry-pagamentos' ),
				'type'        => 'text',
				'description' => __( 'Name of the payment method at checkout.', 'zendry-pagamentos' ),
				'default'     => __( 'Credit card', 'zendry-pagamentos' ),
				'desc_tip'    => true,
			),
			'description'      => array(
				'title'       => __( 'Description', 'zendry-pagamentos' ),
				'type'        => 'textarea',
				'description' => __( 'Text shown to the customer when choosing the credit card.', 'zendry-pagamentos' ),
				'default'     => __( 'Pay by credit card, in installments, on the secure Zendry page. You come back to the store right after paying.', 'zendry-pagamentos' ),
				'desc_tip'    => true,
			),
			'max_installments' => array(
				'title'             => __( 'Maximum installments', 'zendry-pagamentos' ),
				'type'              => 'number',
				'description'       => __( 'From 1 to 21.', 'zendry-pagamentos' ),
				'default'           => '12',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '21',
					'step' => '1',
				),
			),
			'pass_fee'         => array(
				'title'       => __( 'Installment interest', 'zendry-pagamentos' ),
				'type'        => 'checkbox',
				'label'       => __( 'The customer pays the installment interest', 'zendry-pagamentos' ),
				'default'     => 'yes',
				'description' => __( 'On: the Zendry page shows each installment with the interest, and you receive the order total. Off: the customer pays the order total in any number of installments, and the interest comes out of what you receive.', 'zendry-pagamentos' ),
			),
			'expires_minutes'  => array(
				'title'             => __( 'Payment page validity (minutes)', 'zendry-pagamentos' ),
				'type'              => 'number',
				'description'       => __( 'After this time without payment the order is cancelled. From 5 to 1440.', 'zendry-pagamentos' ),
				'default'           => '60',
				'custom_attributes' => array(
					'min'  => '5',
					'max'  => '1440',
					'step' => '1',
				),
			),
		);
	}

	/**
	 * The Pix gateway, which holds the API key, the debug log and the payment notice.
	 *
	 * @return Zendry_Gateway_Pix|null
	 */
	protected function pix() {
		return Zendry_Orders::gateway();
	}

	/**
	 * Is the API key set (in Zendry – Pix)?
	 *
	 * @return bool
	 */
	protected function has_key() {
		$settings = get_option( 'woocommerce_zendry_pix_settings', array() );
		return is_array( $settings ) && '' !== trim( (string) ( isset( $settings['api_key'] ) ? $settings['api_key'] : '' ) );
	}

	/**
	 * Available only with the key and in Brazilian reais.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available() && $this->has_key() && 'BRL' === get_woocommerce_currency();
	}

	/**
	 * Saves the settings and, when the card is on, makes sure the payment notice also carries the card approvals.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		$this->init_settings();
		if ( 'yes' !== $this->get_option( 'enabled' ) ) {
			return $saved;
		}
		if ( ! $this->has_key() ) {
			WC_Admin_Settings::add_error( __( 'Set your Zendry API key in Zendry – Pix (the card uses the same key). Until then the credit card does not show at checkout.', 'zendry-pagamentos' ) );
			return $saved;
		}
		if ( 'BRL' !== get_woocommerce_currency() ) {
			WC_Admin_Settings::add_error( __( 'Zendry credit card only works with the store currency in Brazilian reais (BRL).', 'zendry-pagamentos' ) );
		}
		$pix = $this->pix();
		if ( $pix ) {
			Zendry_Admin::connect( $pix, true );
		}
		return $saved;
	}

	/**
	 * Checkout: creates (or reuses) the payment link and sends the customer to the Zendry payment page.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		$pix   = $this->pix();
		if ( ! $order || ! $pix ) {
			wc_add_notice( __( 'Order not found.', 'zendry-pagamentos' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$amount = Zendry_Orders::order_amount_cents( $order );
		if ( $amount < 1 ) {
			wc_add_notice( __( 'Invalid order total for credit card.', 'zendry-pagamentos' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Same order sent again (double click, going back, "Pay" in My account): reuse the link while it is valid and
		// has the same total.
		$existing_id  = (string) $order->get_meta( Zendry_Orders::META_LINK_ID );
		$existing_url = (string) $order->get_meta( Zendry_Orders::META_LINK_URL );
		$existing_exp = (int) $order->get_meta( Zendry_Orders::META_EXPIRES_AT );
		$existing_amt = (int) $order->get_meta( '_zendry_amount_cents' );
		$reuse        = '' !== $existing_id && '' !== $existing_url && $existing_exp > time() + 120 && $existing_amt === $amount;

		if ( ! $reuse ) {
			$description = sprintf(
				/* translators: 1: order number, 2: store name */
				__( 'Order %1$s - %2$s', 'zendry-pagamentos' ),
				$order->get_order_number(),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
			);
			$link = $pix->api()->create_payment_link(
				$amount,
				$description,
				$order->get_order_key(),
				$this->max_installments,
				$this->pass_fee,
				$this->expires_minutes * MINUTE_IN_SECONDS,
				$this->get_return_url( $order )
			);

			if ( is_wp_error( $link ) || empty( $link['id'] ) || empty( $link['url'] ) ) {
				$detail = is_wp_error( $link ) ? $link->get_error_message() : 'response without id or url';
				$code   = '';
				if ( is_wp_error( $link ) ) {
					$data = $link->get_error_data();
					$code = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
				}
				$pix->log( 'error', sprintf( 'Order %d: payment link not created: %s', $order->get_id(), $detail ) );
				$order->add_order_note(
					'payment_method_not_enabled' === $code
						? __( 'Zendry: your Zendry account is not enabled for card payments yet. Talk to Zendry support, or turn off the credit card method.', 'zendry-pagamentos' )
						/* translators: %s: error */
						: sprintf( __( 'Zendry: card payment page not created (%s).', 'zendry-pagamentos' ), $detail )
				);
				wc_add_notice( __( 'We could not open the card payment right now. Please try again in a few moments or choose another payment method.', 'zendry-pagamentos' ), 'error' );
				return array( 'result' => 'failure' );
			}

			$order->update_meta_data( Zendry_Orders::META_LINK_ID, sanitize_text_field( $link['id'] ) );
			$order->update_meta_data( Zendry_Orders::META_LINK_URL, esc_url_raw( $link['url'] ) );
			$order->update_meta_data( Zendry_Orders::META_EXPIRES_AT, time() + $this->expires_minutes * MINUTE_IN_SECONDS );
			$order->update_meta_data( '_zendry_amount_cents', $amount );
			$order->add_order_note(
				sprintf(
					/* translators: %s: payment link id */
					__( 'Zendry: customer sent to the card payment page (link %s).', 'zendry-pagamentos' ),
					sanitize_text_field( $link['id'] )
				)
			);
			$pix->log( 'info', sprintf( 'Order %d: payment link %s created (%d cents, up to %dx).', $order->get_id(), $link['id'], $amount, $this->max_installments ) );
		}

		// "Pending payment" until Zendry confirms: the stock is taken when the payment is complete, and WooCommerce
		// cancels the order by itself if it stays unpaid past the "Hold stock" time.
		if ( ! $order->has_status( 'pending' ) ) {
			$order->update_status( 'pending' );
		}
		$order->save();

		return array(
			'result'   => 'success',
			'redirect' => (string) $order->get_meta( Zendry_Orders::META_LINK_URL ),
		);
	}
}
