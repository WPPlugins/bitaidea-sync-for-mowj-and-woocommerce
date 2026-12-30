<?php

declare(strict_types=1);

namespace MowjWoo\Sync;

use Automattic\WooCommerce\Utilities\OrderUtil;
use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Queue\Scheduler;
use MowjWoo\Settings\Settings;
use MowjWoo\Support\InvoiceLock;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

/** Shop-bound failed sell orders; manual requests only, never automatic POST retries. */
final class FailedInvoices
{
    public const META_SHOP = '_mowj_invoice_shop_id';
    public const META_FAILED_AT = '_mowj_invoice_failed_at';
    public const META_RETRY_MODE = '_mowj_invoice_retry_mode';

    public static function register(): void
    {
        add_filter('woocommerce_order_data_store_cpt_get_orders_query', [self::class, 'legacyQuery'], 10, 2);
    }

    public static function usesHpos(): bool
    {
        return class_exists(OrderUtil::class) && OrderUtil::custom_orders_table_usage_is_enabled();
    }

    public static function listSupported(): bool
    {
        return function_exists('wc_get_orders')
            && (! self::usesHpos() || version_compare(WC_VERSION, '8.2', '>='));
    }

    /** @return array{orders: array<int, WC_Order>, pages: int} */
    public static function page(int $page): array
    {
        if (! current_user_can('manage_options') || ! current_user_can('edit_shop_orders')
            || ! Connection::isConnected() || ! self::listSupported()) {
            return ['orders' => [], 'pages' => 0];
        }

        $args = [
            'type' => 'shop_order', 'limit' => 20, 'page' => max(1, $page),
            'paginate' => true, 'orderby' => 'date', 'order' => 'DESC',
        ];
        if (self::usesHpos()) {
            $args['meta_query'] = self::metaQuery(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Core-paginated order lookup must match failed state and the server-resolved shop; WooCommerce handles HPOS storage.
        } else {
            $args['mowj_failed_invoices'] = (int) Connection::shopId();
        }
        $result = wc_get_orders($args);
        $orders = [];
        foreach ($result->orders as $order) {
            if ($order instanceof WC_Order && self::ownership($order) === 'current'
                && (int) $order->get_meta(InvoiceSyncer::META_INVOICE_ID) <= 0
                && (string) $order->get_meta(InvoiceSyncer::META_INVOICE_ERROR) !== '') {
                $orders[] = $order;
            }
        }

        return ['orders' => $orders, 'pages' => (int) $result->max_num_pages];
    }

    /** @param array<string, mixed> $args @param array<string, mixed> $vars @return array<string, mixed> */
    public static function legacyQuery(array $args, array $vars): array
    {
        if (! empty($vars['mowj_failed_invoices'])) {
            $args['meta_query'][] = self::metaQuery(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Legacy WooCommerce adapter for the same paginated, shop-scoped failure query; unsupported HPOS arguments are never passed to CPT storage.
        }

        return $args;
    }

    /** @return array<string|int, mixed> */
    private static function metaQuery(): array
    {
        return [
            'relation' => 'AND',
            ['key' => InvoiceSyncer::META_INVOICE_ERROR, 'value' => '', 'compare' => '!='],
            ['relation' => 'OR',
                ['key' => InvoiceSyncer::META_INVOICE_ID, 'compare' => 'NOT EXISTS'],
                ['key' => InvoiceSyncer::META_INVOICE_ID, 'value' => 0, 'compare' => '=', 'type' => 'NUMERIC'],
            ],
            ['relation' => 'OR',
                ['key' => self::META_SHOP, 'value' => (int) Connection::shopId(), 'compare' => '=', 'type' => 'NUMERIC'],
                ['key' => self::META_SHOP, 'compare' => 'NOT EXISTS'],
                ['key' => self::META_SHOP, 'value' => 0, 'compare' => '=', 'type' => 'NUMERIC'],
            ],
        ];
    }

    /** Legacy errors are admitted only when every product identifies the connected shop. */
    public static function ownership(WC_Order $order): string
    {
        $shop = (int) (Connection::shopId() ?? 0);
        if ($shop <= 0) {
            return 'unknown';
        }
        $bound = (int) $order->get_meta(self::META_SHOP);
        if ($bound > 0) {
            return $bound === $shop ? 'current' : 'other';
        }
        $found = false;
        foreach ($order->get_items('line_item') as $item) {
            if (! $item instanceof WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            if (! $product instanceof WC_Product || (int) $product->get_meta(ProductSyncer::META_ID) <= 0) {
                return 'unknown';
            }
            if ((int) $product->get_meta(ProductSyncer::META_SHOP) !== $shop) {
                return 'other';
            }
            $found = true;
        }

        return $found ? 'current' : 'unknown';
    }

    public static function pending(int $orderId): bool
    {
        return Scheduler::available() && function_exists('as_has_scheduled_action')
            && (bool) as_has_scheduled_action(Scheduler::INVOICE_HOOK, [$orderId], Scheduler::GROUP);
    }

    public static function reason(WC_Order $order, bool $checkPending = true): string
    {
        if (! Connection::isConnected() || self::ownership($order) !== 'current') {
            return __('This order does not belong to the connected shop.', 'bitaidea-sync-for-mowj-and-woocommerce');
        }
        if (! Scheduler::invoicesEnabled() || ! Scheduler::available()) {
            return __('Enable invoice sync and make Action Scheduler available first.', 'bitaidea-sync-for-mowj-and-woocommerce');
        }
        if ((string) $order->get_meta(InvoiceSyncer::META_INVOICE_ERROR) === ''
            || (int) $order->get_meta(InvoiceSyncer::META_INVOICE_ID) > 0) {
            return __('This order no longer has a failed sell invoice.', 'bitaidea-sync-for-mowj-and-woocommerce');
        }
        if (($order->get_date_paid() === null && ! $order->has_status(['processing', 'completed']))
            || $order->has_status(['cancelled', 'failed', 'refunded', 'trash'])) {
            return __('Only active paid orders can be retried.', 'bitaidea-sync-for-mowj-and-woocommerce');
        }
        if ($checkPending && self::pending($order->get_id())) {
            return __('A send is already queued or running.', 'bitaidea-sync-for-mowj-and-woocommerce');
        }

        return '';
    }

    public static function queue(int $orderId): bool
    {
        if (! current_user_can('manage_options') || ! current_user_can('edit_shop_orders')
            || ! function_exists('wc_get_order') || ! Scheduler::available()
            || $orderId <= 0 || ! InvoiceLock::acquire($orderId, 'schedule')) {
            return false;
        }
        try {
            $order = wc_get_order($orderId);
            if (! $order instanceof WC_Order) {
                return false;
            }
            $order->read_meta_data(true);
            if (self::reason($order) !== '') {
                return false;
            }
            $priorShop = $order->get_meta(self::META_SHOP);
            $priorMode = $order->get_meta(self::META_RETRY_MODE);
            $order->update_meta_data(self::META_SHOP, (int) Connection::shopId());
            $order->update_meta_data(self::META_RETRY_MODE, (string) Settings::get('write_mode', 'dry_run'));
            $order->save();
            if (! Scheduler::scheduleInvoice($orderId)) {
                foreach ([self::META_SHOP => $priorShop, self::META_RETRY_MODE => $priorMode] as $key => $value) {
                    $value === '' ? $order->delete_meta_data($key) : $order->update_meta_data($key, $value);
                }
                $order->save();

                return false;
            }
            $order->add_order_note(__('Mowj: a manual invoice retry was queued.', 'bitaidea-sync-for-mowj-and-woocommerce'), false, true);
            Logger::info('queue', 'A failed invoice was queued manually.', ['order_id' => $orderId, 'shop_id' => (int) Connection::shopId(), 'wp_user_id' => get_current_user_id(), 'write_mode' => (string) Settings::get('write_mode', 'dry_run')]);

            return true;
        } finally {
            InvoiceLock::release($orderId, 'schedule');
        }
    }
}
