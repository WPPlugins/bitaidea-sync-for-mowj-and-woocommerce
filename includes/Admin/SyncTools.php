<?php

declare(strict_types=1);

namespace MowjWoo\Admin;

use MowjWoo\Auth\Connection;
use MowjWoo\Queue\InvoiceSyncJob;
use MowjWoo\Queue\PeopleSyncJob;
use MowjWoo\Queue\ProductSyncJob;
use MowjWoo\Queue\Scheduler;
use MowjWoo\Queue\StockSyncJob;
use MowjWoo\Settings\Settings;

/**
 * The product sync section of the settings screen: current position in the
 * Mowj feed, the result of the last run, and buttons to queue a run now.
 */
final class SyncTools
{
    public function register(): void
    {
        add_action('admin_post_mowj_woo_sync_products', [$this, 'handleSync']);
        add_action('admin_post_mowj_woo_sync_products_full', [$this, 'handleFullSync']);
        add_action('admin_post_mowj_woo_sync_stock', [$this, 'handleStockSync']);
        add_action('admin_post_mowj_woo_sync_people', [$this, 'handlePeopleSync']);
    }

    public function render(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only outcome notice; every sync handler checks its own nonce.
        if (isset($_GET['sync'])) {
            $this->renderNotice(sanitize_key(wp_unslash($_GET['sync'])));
        }

        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $this->renderProducts();
        $this->renderStock();
        $this->renderPeople();
        $this->renderInvoices();
    }

    private function renderProducts(): void
    {
        $connected = Connection::isConnected();
        $enabled = Scheduler::productsEnabled();
        $cursor = ProductSyncJob::cursor();
        $inProgress = ProductSyncJob::inProgress();

        $lastRun = get_option(ProductSyncJob::STATS_OPTION);
        $lastRun = is_array($lastRun) ? $lastRun : [];

        $next = Scheduler::available()
            ? as_next_scheduled_action(Scheduler::PRODUCTS_HOOK, null, Scheduler::GROUP)
            : false;
        ?>
        <section class="mowj-section">
        <h2><?php esc_html_e('Product sync', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>

        <table class="widefat striped mowj-details">
            <tbody>
                <tr>
                    <th><?php esc_html_e('State', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    <td>
                        <?php
                        if (! $connected) {
                            esc_html_e('Connect a Mowj shop first.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } elseif (! $enabled) {
                            esc_html_e('Switched off by the products direction.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } elseif ($inProgress) {
                            esc_html_e('A run is in progress.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } else {
                            esc_html_e('Idle.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        }
                        ?>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Position in the feed', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    <td><?php echo $cursor === '' ? esc_html__('Not started yet.', 'bitaidea-sync-for-mowj-and-woocommerce') : esc_html($cursor); ?></td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Last run', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    <td>
                        <?php if ($lastRun === []) : ?>
                            <?php esc_html_e('No run has finished yet.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                        <?php else : ?>
                            <?php
                            echo esc_html(Ui::dateTime((string) ($lastRun['finished_at'] ?? '')));
                            echo ' — ';
                            echo esc_html($this->formatCounts(is_array($lastRun['counts'] ?? null) ? $lastRun['counts'] : []));
                            ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Next run', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    <td>
                        <?php
                        if (is_int($next)) {
                            echo esc_html(Ui::dateTime(wp_date('Y-m-d H:i:s', $next), 'Y-m-d H:i:s'));
                        } elseif ($next === true) {
                            esc_html_e('Queued and waiting for the queue to run.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } else {
                            esc_html_e('Not scheduled.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        }
                        ?>
                    </td>
                </tr>
            </tbody>
        </table>

        <p class="submit">
            <?php $this->renderButton('mowj_woo_sync_products', __('Sync products now', 'bitaidea-sync-for-mowj-and-woocommerce'), $connected && $enabled && ! $inProgress); ?>
            <?php $this->renderButton('mowj_woo_sync_products_full', __('Read everything again', 'bitaidea-sync-for-mowj-and-woocommerce'), $connected && $enabled && ! $inProgress); ?>
        </p>
        </section>
        <?php
    }

    private function renderStock(): void
    {
        $connected = Connection::isConnected();
        $enabled = Scheduler::stockEnabled();
        $inProgress = StockSyncJob::inProgress();

        $lastRun = get_option(StockSyncJob::STATS_OPTION);
        $lastRun = is_array($lastRun) ? $lastRun : [];

        $next = Scheduler::available()
            ? as_next_scheduled_action(Scheduler::STOCK_HOOK, null, Scheduler::GROUP)
            : false;
        ?>
        <section class="mowj-section">
        <h2><?php esc_html_e('Stock refresh', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>

        <table class="widefat striped mowj-details">
            <tbody>
                <tr>
                    <th><?php esc_html_e('State', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    <td>
                        <?php
                        if (! $connected) {
                            esc_html_e('Connect a Mowj shop first.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } elseif (! $enabled) {
                            esc_html_e('Switched off by the stock direction.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } elseif ($inProgress) {
                            esc_html_e('A refresh is in progress.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } else {
                            esc_html_e('Idle.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        }
                        ?>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Last run', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    <td>
                        <?php if ($lastRun === []) : ?>
                            <?php esc_html_e('No refresh has finished yet.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                        <?php else : ?>
                            <?php
                            echo esc_html(Ui::dateTime((string) ($lastRun['finished_at'] ?? '')));
                            echo ' — ';
                            echo esc_html($this->formatCounts(is_array($lastRun['counts'] ?? null) ? $lastRun['counts'] : []));
                            ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Next run', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    <td>
                        <?php
                        if (is_int($next)) {
                            echo esc_html(Ui::dateTime(wp_date('Y-m-d H:i:s', $next), 'Y-m-d H:i:s'));
                        } elseif ($next === true) {
                            esc_html_e('Queued and waiting for the queue to run.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } else {
                            esc_html_e('Not scheduled.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        }
                        ?>
                    </td>
                </tr>
            </tbody>
        </table>

        <p class="submit">
            <?php $this->renderButton('mowj_woo_sync_stock', __('Refresh stock now', 'bitaidea-sync-for-mowj-and-woocommerce'), $connected && $enabled && ! $inProgress); ?>
        </p>
        <p class="description"><?php esc_html_e('Re-reads the whole product feed and updates stock on mapped products only. Prices, names, categories and images belong to the product sync.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
        </section>
        <?php
    }

    public function handleStockSync(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to start a stock refresh.', 'bitaidea-sync-for-mowj-and-woocommerce'), 403);
        }

        check_admin_referer('mowj_woo_sync_stock');

        $scheduled = Scheduler::scheduleStockNow();
        $notice = $scheduled ? 'stock-scheduled' : 'stock-skipped';

        wp_safe_redirect(add_query_arg(
            ['page' => 'mowj-woo-settings', 'sync' => $notice],
            admin_url('admin.php')
        ));

        exit;
    }

    private function renderPeople(): void
    {
        ?>
        <section class="mowj-section">
            <h2><?php esc_html_e('Customer export to Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
            <p><?php esc_html_e('Existing WordPress customers can be exported to Mowj when the People direction is enabled. Mowj data never creates or changes WordPress accounts.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
        </section>
        <?php
    }

    public function handlePeopleSync(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to start a people sync.', 'bitaidea-sync-for-mowj-and-woocommerce'), 403);
        }

        check_admin_referer('mowj_woo_sync_people');

        $scheduled = Scheduler::schedulePeopleNow();
        $notice = $scheduled ? 'people-scheduled' : 'people-skipped';

        wp_safe_redirect(add_query_arg(
            ['page' => 'mowj-woo-settings', 'sync' => $notice],
            admin_url('admin.php')
        ));

        exit;
    }

    private function renderInvoices(): void
    {
        $connected = Connection::isConnected();
        $enabled = Scheduler::invoicesEnabled();
        $dryRun = Settings::writesAreDryRun();

        $stats = get_option(InvoiceSyncJob::STATS_OPTION);
        $stats = is_array($stats) ? $stats : [];
        ?>
        <section class="mowj-section">
        <h2><?php esc_html_e('Sell invoices', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>

        <table class="widefat striped mowj-details">
            <tbody>
                <tr>
                    <th><?php esc_html_e('State', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    <td>
                        <?php
                        if (! $connected) {
                            esc_html_e('Connect a Mowj shop first.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } elseif (! $enabled) {
                            esc_html_e('Switched off by the sell-invoice direction.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } elseif ($dryRun) {
                            esc_html_e('Dry-run: payloads are logged, nothing is sent.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        } else {
                            esc_html_e('Live: paid orders become sell invoices in Mowj.', 'bitaidea-sync-for-mowj-and-woocommerce');
                        }
                        ?>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Last invoice job', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    <td>
                        <?php if ($stats === []) : ?>
                            <?php esc_html_e('No invoice job has finished yet.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                        <?php else : ?>
                            <?php
                            echo esc_html(Ui::dateTime((string) ($stats['finished_at'] ?? '')));
                            echo ' — ';
                            printf(
                                /* translators: %s: outcome of the last invoice job (created, dry_run, skipped, failed, deleted) */
                                esc_html__('order %1$s: %2$s', 'bitaidea-sync-for-mowj-and-woocommerce'),
                                esc_html((string) ($stats['order_id'] ?? '')),
                                esc_html(Ui::outcome((string) ($stats['outcome'] ?? '')))
                            );
                            ?>
                        <?php endif; ?>
                    </td>
                </tr>
            </tbody>
        </table>

        <p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=mowj-woo-failed-invoices')); ?>"><?php esc_html_e('View failed invoices', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></a></p>
        <p class="description"><?php esc_html_e('Paid orders are invoiced automatically (next Mowj number saved on the order and reused on retries). Refunds follow the refund mode above. Run one order by hand with: wp mowj invoice <order_id>', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
        </section>
        <?php
    }

    public function handleSync(): void
    {
        $this->handle(false);
    }

    public function handleFullSync(): void
    {
        $this->handle(true);
    }

    private function handle(bool $full): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to start a sync.', 'bitaidea-sync-for-mowj-and-woocommerce'), 403);
        }

        check_admin_referer($full ? 'mowj_woo_sync_products_full' : 'mowj_woo_sync_products');

        $scheduled = Scheduler::scheduleProductsNow($full);
        $notice = ! $scheduled ? 'skipped' : ($full ? 'full-scheduled' : 'scheduled');

        wp_safe_redirect(add_query_arg(
            ['page' => 'mowj-woo-settings', 'sync' => $notice],
            admin_url('admin.php')
        ));

        exit;
    }

    private function renderButton(string $action, string $label, bool $enabled): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <?php wp_nonce_field($action); ?>
            <button type="submit" class="button" <?php disabled(! $enabled); ?>><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    private function renderNotice(string $state): void
    {
        $messages = [
            'scheduled' => __('The product sync is queued and starts with the next queue run.', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'full-scheduled' => __('The cursor was cleared and a full product sync is queued.', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'skipped' => __('The sync could not be queued. Check that a shop is connected, the direction allows it, and no run is in progress.', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'stock-scheduled' => __('The stock refresh is queued and starts with the next queue run.', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'stock-skipped' => __('The stock refresh could not be queued. Check that a shop is connected, the stock direction is Mowj → WordPress, and no refresh is in progress.', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'people-scheduled' => __('The people sync is queued and starts with the next queue run.', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'people-skipped' => __('The people sync could not be queued. Check that a shop is connected, the people direction allows it, and no run is in progress.', 'bitaidea-sync-for-mowj-and-woocommerce'),
        ];

        if (! isset($messages[$state])) {
            return;
        }

        printf(
            '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
            str_contains($state, 'skipped') ? 'warning' : 'success',
            esc_html($messages[$state])
        );
    }

    /**
     * @param array<string, int> $counts
     */
    private function formatCounts(array $counts): string
    {
        $parts = [];

        foreach ($counts as $label => $count) {
            $parts[] = sprintf('%s: %s', Ui::count($label), number_format_i18n((int) $count));
        }

        return $parts === [] ? '' : implode(', ', $parts);
    }
}
