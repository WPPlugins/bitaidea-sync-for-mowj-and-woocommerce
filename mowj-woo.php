<?php
/**
 * Plugin Name:          Bita Idea Sync for Mowj and WooCommerce
 * Description:          Sync WooCommerce with the Mowj cloud accounting app — products, stock, customers and sell invoices stay in step automatically.
 * Version:              1.0.4
 * Requires at least:    6.2
 * Requires PHP:         8.0
 * Requires Plugins:     woocommerce
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          bitaidea-sync-for-mowj-and-woocommerce
 * WC requires at least: 7.0
 * WC tested up to:      11.3
 *
 * @package MowjWoo
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

define('MOWJ_WOO_VERSION', '1.0.4');
define('MOWJ_WOO_FILE', __FILE__);
define('MOWJ_WOO_PATH', plugin_dir_path(__FILE__));
define('MOWJ_WOO_URL', plugin_dir_url(__FILE__));

require_once MOWJ_WOO_PATH . 'includes/Autoloader.php';

\MowjWoo\Autoloader::register();

register_activation_hook(MOWJ_WOO_FILE, [\MowjWoo\Plugin::class, 'activate']);
register_deactivation_hook(MOWJ_WOO_FILE, [\MowjWoo\Plugin::class, 'deactivate']);

// The plugin reads and writes orders through the WooCommerce order API only,
// so it works with both the legacy posts storage and High-Performance Order Storage.
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', MOWJ_WOO_FILE, true);
    }
});

add_action('plugins_loaded', static function (): void {
    \MowjWoo\Plugin::instance()->boot();
});
