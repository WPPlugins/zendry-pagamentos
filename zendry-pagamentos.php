<?php
/**
 * Plugin Name:          Zendry Pagamentos
 * Description:          Receive Pix and credit card payments in your WooCommerce store, straight into your Zendry account.
 * Version:              0.3.1
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Zendry
 * Author URI:           https://zendry.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          zendry-pagamentos
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package ZendryPagamentos
 */

defined( 'ABSPATH' ) || exit;

define( 'ZENDRY_PAGAMENTOS_VERSION', '0.3.1' );
define( 'ZENDRY_PAGAMENTOS_FILE', __FILE__ );
define( 'ZENDRY_PAGAMENTOS_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZENDRY_PAGAMENTOS_URL', plugin_dir_url( __FILE__ ) );

/*
 * Compatibility with WooCommerce features: order tables (HPOS) and the block-based cart and checkout.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', 'zendry_pagamentos_init', 11 );

/**
 * Loads the plugin once WooCommerce is available.
 */
function zendry_pagamentos_init() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}

	require_once ZENDRY_PAGAMENTOS_DIR . 'includes/class-zendry-api.php';
	require_once ZENDRY_PAGAMENTOS_DIR . 'includes/class-zendry-orders.php';
	require_once ZENDRY_PAGAMENTOS_DIR . 'includes/class-zendry-gateway-pix.php';
	require_once ZENDRY_PAGAMENTOS_DIR . 'includes/class-zendry-gateway-card.php';
	require_once ZENDRY_PAGAMENTOS_DIR . 'includes/class-zendry-rest.php';
	require_once ZENDRY_PAGAMENTOS_DIR . 'includes/class-zendry-admin.php';

	add_filter(
		'woocommerce_payment_gateways',
		static function ( $gateways ) {
			$gateways[] = 'Zendry_Gateway_Pix';
			$gateways[] = 'Zendry_Gateway_Card';
			return $gateways;
		}
	);

	Zendry_Rest::init();
	Zendry_Orders::init();
	Zendry_Admin::init();
}

/*
 * Block-based checkout: registers the Pix and card methods so they show up in the checkout block.
 */
add_action(
	'woocommerce_blocks_payment_method_type_registration',
	static function ( $registry ) {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}
		require_once ZENDRY_PAGAMENTOS_DIR . 'includes/class-zendry-pix-blocks.php';
		require_once ZENDRY_PAGAMENTOS_DIR . 'includes/class-zendry-card-blocks.php';
		$registry->register( new Zendry_Pix_Blocks() );
		$registry->register( new Zendry_Card_Blocks() );
	}
);

/*
 * Status check every five minutes: confirms Pix and card payments even when the store cannot receive Zendry's notices
 * (a store that is not reachable from the internet, a firewall, a notice that failed).
 */
add_filter(
	'cron_schedules',
	static function ( $schedules ) {
		$schedules['zendry_every_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'Zendry: every five minutes',
		);
		return $schedules;
	}
);

register_activation_hook(
	__FILE__,
	static function () {
		if ( ! wp_next_scheduled( 'zendry_pagamentos_check_pending' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'zendry_every_five_minutes', 'zendry_pagamentos_check_pending' );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'zendry_pagamentos_check_pending' );
		wp_unschedule_hook( 'zendry_pagamentos_check_order' );
	}
);
