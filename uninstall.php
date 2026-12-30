<?php

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Everything the plugin stores is kept unless the site owner explicitly asked
// for it to be removed on uninstall (Settings → Advanced).
$mowj_woo_settings = get_option('mowj_woo_settings', []);

if (empty($mowj_woo_settings['delete_data_on_uninstall'])) {
    return;
}

delete_option('mowj_woo_settings');
delete_option('mowj_woo_connection');
delete_option('mowj_woo_db_version');
delete_option('mowj_woo_cursor_products');
delete_option('mowj_woo_products_run');
delete_option('mowj_woo_products_last_run');
delete_option('mowj_woo_products_interval');
delete_option('mowj_woo_stock_run');
delete_option('mowj_woo_stock_last_run');
delete_option('mowj_woo_stock_interval');
delete_option('mowj_woo_cursor_people');
delete_option('mowj_woo_people_run');
delete_option('mowj_woo_people_last_run');
delete_option('mowj_woo_people_interval');
delete_option('mowj_woo_invoices_last_run');
delete_option('mowj_woo_product_push_last_run');

global $wpdb;

$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'mowj_woo_logs')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Opt-in uninstall removes only this site's plugin-owned table; schema deletion has no core API or result to cache.
