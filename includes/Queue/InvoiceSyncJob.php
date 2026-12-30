<?php

declare(strict_types=1);

namespace MowjWoo\Queue;

use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Sync\InvoiceSyncer;
use MowjWoo\Sync\FailedInvoices;
use MowjWoo\Support\InvoiceLock;
use MowjWoo\Settings\Settings;
use WC_Order;

/**
 * Queues sell invoices for paid orders and the Mowj side of refunds, one
 * order at a time. The hooks only queue the work (and refuse to queue the
 * same order twice); the syncer re-checks everything at run time, including
 * the idempotency search by invoice code.
 */
final class InvoiceSyncJob
{
    public const STATS_OPTION = 'mowj_woo_invoices_last_run';

    public static function registerHooks(): void
    {
        add_action('woocommerce_payment_complete', [self::class, 'queueForOrder']);
        add_action('woocommerce_order_status_processing', [self::class, 'queueForOrder']);
        add_action('woocommerce_order_status_completed', [self::class, 'queueForOrder']);
        add_action('woocommerce_refund_created', [self::class, 'queueForRefund'], 10, 3);
    }

    public static function queueForOrder(int $orderId): void
    {
        if (! Scheduler::invoicesEnabled() || ! Connection::isConnected() || ! Scheduler::available()) {
            return;
        }

        $order = wc_get_order($orderId);

        if (! $order instanceof WC_Order) {
            return;
        }

        // payment_complete and the status change to processing can both
        // fire for one payment; queue the invoice once.
        if ((string) $order->get_meta(InvoiceSyncer::META_QUEUED) === '1') {
            return;
        }

        if ((int) $order->get_meta(InvoiceSyncer::META_INVOICE_ID) > 0) {
            return;
        }

        $boundShop = (int) $order->get_meta(FailedInvoices::META_SHOP);
        if (($boundShop > 0 && $boundShop !== (int) Connection::shopId())
            || ($boundShop <= 0 && (string) $order->get_meta(InvoiceSyncer::META_INVOICE_ERROR) !== ''
                && FailedInvoices::ownership($order) !== 'current')) {
            return;
        }
        $order->update_meta_data(FailedInvoices::META_SHOP, (int) Connection::shopId());
        $order->update_meta_data(InvoiceSyncer::META_QUEUED, '1');
        $order->save();

        if (! Scheduler::scheduleInvoice($orderId)) {
            $order->delete_meta_data(InvoiceSyncer::META_QUEUED);
            $order->save();
        }
    }

    /**
     * WooCommerce fires this action with the refund id and the refund args
     * array (which carries order_id) — not with the order id directly.
     *
     * @param int|array<string, mixed> $args
     */
    public static function queueForRefund(int $refundId, $args = []): void
    {
        $orderId = is_array($args) ? (int) ($args['order_id'] ?? 0) : (int) $args;

        if ($orderId <= 0) {
            return;
        }

        if (! Scheduler::invoicesEnabled() || ! Connection::isConnected() || ! Scheduler::available()) {
            return;
        }

        Scheduler::scheduleRefundInvoice($refundId, $orderId);
    }

    public static function handle(int $orderId): void
    {
        self::runForOrder($orderId);
    }

    public static function handleRefund(int $refundId, int $orderId): void
    {
        self::runForRefund($refundId, $orderId);
    }

    /**
     * Runs one order's invoice now (queue entry point and CLI).
     *
     * @return string The outcome word from the syncer.
     */
    public static function runForOrder(int $orderId): string
    {
        if (! Connection::isConnected()) {
            Logger::warning('sync', 'An invoice cannot be created without a connected shop.');

            return 'skipped';
        }

        if (! Scheduler::invoicesEnabled()) {
            Logger::debug('sync', 'Sell invoices are switched off.');

            return 'skipped';
        }

        if (! InvoiceLock::acquire($orderId)) {
            Logger::debug('sync', 'An invoice attempt is already running.', ['order_id' => $orderId]);

            return 'skipped';
        }
        try {
            $order = wc_get_order($orderId);
            if (! $order instanceof WC_Order) {
                return 'skipped';
            }
            $order->read_meta_data(true);
            $retryMode = (string) $order->get_meta(FailedInvoices::META_RETRY_MODE);
            if ($retryMode !== '' && ($retryMode !== (string) Settings::get('write_mode', 'dry_run')
                || FailedInvoices::reason($order, false) !== '')) {
                Logger::warning('sync', 'A manual invoice retry was skipped because its shop, settings or order state changed.', ['order_id' => $orderId]);

                return 'skipped';
            }
            $outcome = (new InvoiceSyncer())->createForOrder($orderId);
            if ($retryMode !== '') {
                $order = wc_get_order($orderId);
                if ($order instanceof WC_Order) {
                    $order->read_meta_data(true);
                    $order->delete_meta_data(FailedInvoices::META_RETRY_MODE);
                    $order->save();
                }
            }
            self::record($orderId, $outcome);

            return $outcome;
        } finally {
            InvoiceLock::release($orderId);
        }
    }

    /**
     * @return string The outcome word from the syncer.
     */
    public static function runForRefund(int $refundId, int $orderId): string
    {
        if (! Connection::isConnected()) {
            Logger::warning('sync', 'A refund invoice cannot be created without a connected shop.');

            return 'skipped';
        }

        if (! Scheduler::invoicesEnabled()) {
            Logger::debug('sync', 'Sell invoices are switched off.');

            return 'skipped';
        }

        $outcome = (new InvoiceSyncer())->refundForRefund($refundId, $orderId);
        self::record($orderId, $outcome);

        return $outcome;
    }

    private static function record(int $orderId, string $outcome): void
    {
        $stats = get_option(self::STATS_OPTION);
        $stats = is_array($stats) ? $stats : [];
        $counts = is_array($stats['counts'] ?? null) ? $stats['counts'] : [
            'created' => 0,
            'dry_run' => 0,
            'skipped' => 0,
            'failed' => 0,
            'deleted' => 0,
        ];

        $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;

        update_option(self::STATS_OPTION, [
            'finished_at' => current_time('mysql'),
            'order_id' => $orderId,
            'outcome' => $outcome,
            'counts' => $counts,
        ], false);
    }
}
