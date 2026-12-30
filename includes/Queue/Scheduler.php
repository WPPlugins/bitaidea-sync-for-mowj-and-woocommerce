<?php

declare(strict_types=1);

namespace MowjWoo\Queue;

use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Settings\Settings;

/**
 * Connects the sync jobs to Action Scheduler, which ships with WooCommerce.
 *
 * Each recurring sync is re-created whenever the configured interval changes
 * or the action disappears, so a lost schedule heals itself.
 */
final class Scheduler
{
    public const GROUP = 'mowj-woo';

    public const PRODUCTS_HOOK = 'mowj_woo_sync_products';

    public const STOCK_HOOK = 'mowj_woo_sync_stock';

    public const IMAGES_HOOK = 'mowj_woo_sync_product_images';

    public const PEOPLE_HOOK = 'mowj_woo_sync_people';

    public const INVOICE_HOOK = 'mowj_woo_create_invoice';

    public const REFUND_INVOICE_HOOK = 'mowj_woo_refund_invoice';

    public const PRODUCT_PUSH_HOOK = 'mowj_woo_push_product';

    private const INTERVAL_OPTION = 'mowj_woo_products_interval';

    private const STOCK_INTERVAL_OPTION = 'mowj_woo_stock_interval';

    private const PEOPLE_INTERVAL_OPTION = 'mowj_woo_people_interval';

    public function register(): void
    {
        add_action(self::PRODUCTS_HOOK, [ProductSyncJob::class, 'handle']);
        add_action(self::STOCK_HOOK, [StockSyncJob::class, 'handle']);
        add_action(self::PEOPLE_HOOK, [PeopleSyncJob::class, 'handle']);
        add_action(self::INVOICE_HOOK, [InvoiceSyncJob::class, 'handle'], 10, 1);
        add_action(self::REFUND_INVOICE_HOOK, [InvoiceSyncJob::class, 'handleRefund'], 10, 2);
        add_action(self::PRODUCT_PUSH_HOOK, [ProductPushJob::class, 'handle'], 10, 1);
        add_action(self::IMAGES_HOOK, [ImageSyncJob::class, 'handle'], 10, 4);

        add_action('admin_init', [$this, 'ensureScheduled']);
        add_action('action_scheduler_run_queue', [$this, 'ensureScheduled']);
    }

    public static function available(): bool
    {
        return function_exists('as_schedule_recurring_action')
            && function_exists('as_schedule_single_action')
            && function_exists('as_next_scheduled_action');
    }

    /**
     * True when Mowj products should flow into WooCommerce.
     */
    public static function productsEnabled(): bool
    {
        return in_array(
            (string) Settings::get('products_direction', 'mowj_to_wp'),
            ['mowj_to_wp', 'both'],
            true
        );
    }

    /**
     * True when Mowj stock should flow into WooCommerce.
     */
    public static function stockEnabled(): bool
    {
        return (string) Settings::get('stock_direction', 'mowj_to_wp') === 'mowj_to_wp';
    }

    /**
     * Inbound WordPress account management is no longer supported.
     */
    public static function peopleEnabled(): bool
    {
        // Old scheduled actions and saved inbound directions are inert.
        return false;
    }

    /**
     * True when WordPress customers may be created as people in Mowj.
     * The dry-run mode still decides whether anything is actually sent.
     */
    public static function peopleWritesEnabled(): bool
    {
        return in_array(
            (string) Settings::get('people_direction', 'off'),
            ['wp_to_mowj', 'both'],
            true
        );
    }

    /**
     * True when paid WooCommerce orders may become sell invoices in Mowj.
     */
    public static function invoicesEnabled(): bool
    {
        return (string) Settings::get('invoices_direction', 'off') === 'wp_to_mowj';
    }

    /**
     * True when new WordPress products may be created in Mowj (create-only).
     */
    public static function productPushEnabled(): bool
    {
        return in_array(
            (string) Settings::get('products_direction', 'mowj_to_wp'),
            ['wp_to_mowj', 'both'],
            true
        );
    }

    public function ensureScheduled(): void
    {
        $this->ensureRecurring(
            self::PRODUCTS_HOOK,
            'products_interval',
            self::INTERVAL_OPTION,
            self::productsEnabled(),
            ProductSyncJob::inProgress()
        );

        $this->ensureRecurring(
            self::STOCK_HOOK,
            'stock_interval',
            self::STOCK_INTERVAL_OPTION,
            self::stockEnabled(),
            StockSyncJob::inProgress()
        );

        $this->ensureRecurring(
            self::PEOPLE_HOOK,
            'people_interval',
            self::PEOPLE_INTERVAL_OPTION,
            self::peopleEnabled(),
            false // Cancel legacy continuations as well as recurring people jobs.
        );
    }

    private function ensureRecurring(
        string $hook,
        string $settingKey,
        string $intervalOption,
        bool $enabled,
        bool $runInProgress
    ): void {
        if (! self::available()) {
            return;
        }

        // A disabled entity must not leave a stale recurring action behind:
        // it would fire on the next queue run long after the switch-off.
        // An interrupted run's continuation is never cancelled, though.
        if (! $enabled && ! $runInProgress) {
            as_unschedule_all_actions($hook, null, self::GROUP);

            return;
        }

        if (! $enabled || ! Connection::isConnected()) {
            return;
        }

        $interval = max(5, (int) Settings::get($settingKey, 15)) * MINUTE_IN_SECONDS;

        if (as_next_scheduled_action($hook, null, self::GROUP)
            && (int) get_option($intervalOption, 0) === $interval) {
            return;
        }

        // Replacing the recurring action cancels every pending action with this
        // hook, including the one that resumes an interrupted run. Leave the
        // queue alone while such a run is waiting; the schedule is healed on a
        // later call, once the run has finished.
        if ($runInProgress && as_has_scheduled_action($hook, null, self::GROUP)) {
            return;
        }

        as_unschedule_all_actions($hook, null, self::GROUP);
        as_schedule_recurring_action(time() + MINUTE_IN_SECONDS, $interval, $hook, [], self::GROUP);
        update_option($intervalOption, $interval, false);

        Logger::info('queue', 'A sync is scheduled.', [
            'hook' => $hook,
            'interval_minutes' => (int) round($interval / MINUTE_IN_SECONDS),
        ]);
    }

    /**
     * Queues a product sync to run as soon as the queue is processed.
     *
     * @param bool $full Drop the stored cursor so the next run reads everything again.
     */
    public static function scheduleProductsNow(bool $full = false): bool
    {
        if (! self::available() || ! self::productsEnabled() || ! Connection::isConnected()) {
            return false;
        }

        if ($full) {
            ProductSyncJob::resetState();
        }

        if (ProductSyncJob::inProgress()) {
            return false;
        }

        return as_schedule_single_action(time(), self::PRODUCTS_HOOK, [], self::GROUP) > 0;
    }

    /**
     * Queues a stock refresh to run as soon as the queue is processed.
     */
    public static function scheduleStockNow(): bool
    {
        if (! self::available() || ! self::stockEnabled() || ! Connection::isConnected()) {
            return false;
        }

        if (StockSyncJob::inProgress()) {
            return false;
        }

        return as_schedule_single_action(time(), self::STOCK_HOOK, [], self::GROUP) > 0;
    }

    /**
     * Queues a people sync to run as soon as the queue is processed.
     */
    public static function schedulePeopleNow(): bool
    {
        if (! self::available() || ! self::peopleEnabled() || ! Connection::isConnected()) {
            return false;
        }

        if (PeopleSyncJob::inProgress()) {
            return false;
        }

        return as_schedule_single_action(time(), self::PEOPLE_HOOK, [], self::GROUP) > 0;
    }

    /**
     * Queues the sell invoice for one paid order.
     */
    public static function scheduleInvoice(int $orderId): bool
    {
        if (! self::available() || ! self::invoicesEnabled() || ! Connection::isConnected()) {
            return false;
        }

        $args = [$orderId];

        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::INVOICE_HOOK, $args, self::GROUP)) {
            return false;
        }

        return as_schedule_single_action(time(), self::INVOICE_HOOK, $args, self::GROUP, true) > 0;
    }

    /**
     * Queues the Mowj side of one order refund.
     */
    public static function scheduleRefundInvoice(int $refundId, int $orderId): bool
    {
        if (! self::available() || ! self::invoicesEnabled() || ! Connection::isConnected()) {
            return false;
        }

        $args = [$refundId, $orderId];

        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::REFUND_INVOICE_HOOK, $args, self::GROUP)) {
            return false;
        }

        return as_schedule_single_action(time(), self::REFUND_INVOICE_HOOK, $args, self::GROUP) > 0;
    }

    /**
     * Queues creation of one WordPress product in Mowj (create-only).
     */
    public static function scheduleProductPush(int $postId): bool
    {
        if (! self::available() || ! self::productPushEnabled() || ! Connection::isConnected()) {
            return false;
        }

        $args = [$postId];

        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::PRODUCT_PUSH_HOOK, $args, self::GROUP)) {
            return false;
        }

        return as_schedule_single_action(time(), self::PRODUCT_PUSH_HOOK, $args, self::GROUP) > 0;
    }

    /**
     * Queues the remaining pages of an interrupted product run.
     */
    public static function scheduleContinuation(): void
    {
        self::queueContinuation(self::PRODUCTS_HOOK);
    }

    /**
     * Queues the remaining pages of an interrupted stock run.
     */
    public static function scheduleStockContinuation(): void
    {
        self::queueContinuation(self::STOCK_HOOK);
    }

    /**
     * Queues the remaining pages of an interrupted people run.
     */
    public static function schedulePeopleContinuation(): void
    {
        self::queueContinuation(self::PEOPLE_HOOK);
    }

    private static function queueContinuation(string $hook): void
    {
        if (! self::available()) {
            return;
        }

        // The recurring action shares this hook, so it must never hold an
        // interrupted run back: the continuation is queued on its own and
        // resumes with the next queue run instead of waiting for the next
        // interval. The run lock keeps two runs apart, and a continuation that
        // is queued twice only costs one extra pass.
        as_schedule_single_action(time(), $hook, [], self::GROUP);
    }

    /**
     * @param array<int, string> $galleryUrls
     */
    public static function scheduleImages(int $postId, string $featuredUrl, array $galleryUrls, string $signature): void
    {
        if (! self::available()) {
            return;
        }

        $args = [$postId, $featuredUrl, array_values($galleryUrls), $signature];

        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::IMAGES_HOOK, $args, self::GROUP)) {
            return;
        }

        as_schedule_single_action(time(), self::IMAGES_HOOK, $args, self::GROUP);
    }

    public static function unscheduleAll(): void
    {
        if (! function_exists('as_unschedule_all_actions')) {
            return;
        }

        as_unschedule_all_actions(self::PRODUCTS_HOOK, null, self::GROUP);
        as_unschedule_all_actions(self::STOCK_HOOK, null, self::GROUP);
        as_unschedule_all_actions(self::PEOPLE_HOOK, null, self::GROUP);
        as_unschedule_all_actions(self::INVOICE_HOOK, null, self::GROUP);
        as_unschedule_all_actions(self::REFUND_INVOICE_HOOK, null, self::GROUP);
        as_unschedule_all_actions(self::PRODUCT_PUSH_HOOK, null, self::GROUP);
        as_unschedule_all_actions(self::IMAGES_HOOK, null, self::GROUP);

        delete_option(self::INTERVAL_OPTION);
        delete_option(self::STOCK_INTERVAL_OPTION);
        delete_option(self::PEOPLE_INTERVAL_OPTION);
    }
}
