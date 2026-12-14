<?php
/**
 * Removes the plugin settings when it is deleted. Orders and their notes stay.
 *
 * @package ZendryPagamentos
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_zendry_pix_settings' );
delete_option( 'woocommerce_zendry_card_settings' );
delete_option( 'zendry_pagamentos_webhook' );
delete_option( 'zendry_pagamentos_webhook_secret' );
delete_option( 'zendry_pagamentos_webhook_events' );
delete_transient( 'zendry_pagamentos_renew_endpoint' );
wp_clear_scheduled_hook( 'zendry_pagamentos_check_pending' );
wp_unschedule_hook( 'zendry_pagamentos_check_order' );
