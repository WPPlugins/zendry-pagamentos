<?php
/**
 * The credit card method in the block-based checkout (the default checkout since WooCommerce 8.3).
 *
 * @package ZendryPagamentos
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Block checkout integration.
 */
final class Zendry_Card_Blocks extends AbstractPaymentMethodType {

	/**
	 * Same id as the gateway.
	 *
	 * @var string
	 */
	protected $name = 'zendry_card';

	/**
	 * Loads the gateway settings.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_zendry_card_settings', array() );
	}

	/**
	 * Active when enabled, with the key (set in Zendry – Pix) and in BRL.
	 *
	 * @return bool
	 */
	public function is_active() {
		$pix = get_option( 'woocommerce_zendry_pix_settings', array() );
		$key = is_array( $pix ) && isset( $pix['api_key'] ) ? trim( (string) $pix['api_key'] ) : '';
		return 'yes' === $this->get_setting( 'enabled' )
			&& '' !== $key
			&& 'BRL' === get_woocommerce_currency();
	}

	/**
	 * The script that registers the method in the checkout block.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'zendry-card-blocks',
			ZENDRY_PAGAMENTOS_URL . 'assets/js/card-checkout-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			ZENDRY_PAGAMENTOS_VERSION,
			true
		);
		return array( 'zendry-card-blocks' );
	}

	/**
	 * What the script receives (never the key).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => $this->get_setting( 'title', __( 'Credit card', 'zendry-pagamentos' ) ),
			'description' => $this->get_setting( 'description', '' ),
			'icon'        => ZENDRY_PAGAMENTOS_URL . 'assets/img/card.svg',
			'supports'    => array( 'products' ),
		);
	}
}
