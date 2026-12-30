<?php

declare(strict_types=1);

namespace MowjWoo;

use MowjWoo\Admin\AdminMenu;
use MowjWoo\Admin\SyncTools;
use MowjWoo\Cli\Commands;
use MowjWoo\Database\Schema;
use MowjWoo\Logging\Logger;
use MowjWoo\Queue\InvoiceSyncJob;
use MowjWoo\Queue\ProductPushJob;
use MowjWoo\Queue\Scheduler;
use MowjWoo\Sync\FailedInvoices;

final class Plugin
{
    private const MAINTENANCE_HOOK = 'mowj_woo_daily_maintenance';

    private static ?self $instance = null;

    private bool $booted = false;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public static function activate(): void
    {
        Schema::install();

        if (! wp_next_scheduled(self::MAINTENANCE_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::MAINTENANCE_HOOK);
        }
    }

    public static function deactivate(): void
    {
        $timestamp = wp_next_scheduled(self::MAINTENANCE_HOOK);

        if ($timestamp) {
            wp_unschedule_event($timestamp, self::MAINTENANCE_HOOK);
        }

        Scheduler::unscheduleAll();
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        Schema::maybe_upgrade();

        add_action(self::MAINTENANCE_HOOK, [Logger::class, 'runMaintenance']);

        FailedInvoices::register();
        \MowjWoo\Sync\InvoiceNumbers::register();
        (new Scheduler())->register();
        (new Commands())->register();

        // Order/refund and product-save hooks only queue work; every job
        // re-checks its direction, the connection and the dry-run mode at
        // run time, so these are inert while the write gates are closed.
        InvoiceSyncJob::registerHooks();
        ProductPushJob::registerHooks();

        if (is_admin()) {
            (new AdminMenu())->register();
            (new SyncTools())->register();
        }

        if (! class_exists('WooCommerce')) {
            add_action('admin_notices', [$this, 'renderMissingWooCommerceNotice']);
        }
    }

    public function renderMissingWooCommerceNotice(): void
    {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        // Only on this plugin's own screens, never site-wide (the
        // `Requires Plugins: woocommerce` header normally prevents
        // activation without WooCommerce in the first place).
        $screen = get_current_screen();

        if ($screen === null || ! str_contains($screen->id, 'mowj-woo')) {
            return;
        }

        printf(
            '<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
            esc_html__('Bita Idea Sync for Mowj and WooCommerce needs WooCommerce to be installed and active.', 'bitaidea-sync-for-mowj-and-woocommerce')
        );
    }
}
