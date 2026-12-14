<?php
/**
 * The Pix method in the block-based checkout (the default checkout since WooCommerce 8.3).
 *
 * @package ZendryPagamentos
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Block checkout integration.
 */
final class Zendry_Pix_Blocks extends AbstractPaymentMethodType {

	/**
	 * Same id as the gateway.
	 *
	 * @var string
	 */
	protected $name = 'zendry_pix';

	/**
	 * Loads the gateway settings.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_zendry_pix_settings', array() );
	}

	/**
	 * Active when enabled, with key and in BRL.
	 *
	 * @return bool
	 */
	public function is_active() {
		return 'yes' === $this->get_setting( 'enabled' )
			&& '' !== trim( (string) $this->get_setting( 'api_key' ) )
			&& 'BRL' === get_woocommerce_currency();
	}

	/**
	 * The script that registers the method in the checkout block.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'zendry-pix-blocks',
			ZENDRY_PAGAMENTOS_URL . 'assets/js/pix-checkout-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			ZENDRY_PAGAMENTOS_VERSION,
			true
		);
		return array( 'zendry-pix-blocks' );
	}

	/**
	 * What the script receives (never the key).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => $this->get_setting( 'title', 'Pix' ),
			'description' => $this->get_setting( 'description', '' ),
			'icon'        => ZENDRY_PAGAMENTOS_URL . 'assets/img/pix.svg',
			'supports'    => array( 'products' ),
		);
	}
}
