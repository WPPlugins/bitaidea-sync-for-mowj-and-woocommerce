<?php

declare(strict_types=1);

namespace MowjWoo\Admin;

use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Queue\InvoiceSyncJob;
use MowjWoo\Queue\ProductPushJob;
use MowjWoo\Queue\ProductSyncJob;
use MowjWoo\Queue\Scheduler;
use MowjWoo\Queue\StockSyncJob;
use MowjWoo\Settings\Settings;
use MowjWoo\Sync\PeopleSyncer;
use MowjWoo\Sync\ProductSyncer;

/**
 * The plugin's default screen: at a glance metrics and status for the
 * connection and every sync direction. While no shop is connected the
 * screen is the Mowj login wizard instead (ConnectPage), so landing on
 * the menu always leads somewhere useful.
 */
final class DashboardPage
{
    private static bool $rendered = false;

    private const CACHE_GROUP = 'mowj_woo_dashboard_counts';

    public function render(): void
    {
        // Same slug is registered for the top-level item and its first
        // submenu item; WordPress may invoke the callback twice.
        if (self::$rendered) {
            return;
        }

        self::$rendered = true;

        if (! Connection::isConnected()) {
            (new ConnectPage())->render();

            return;
        }

        ?>
        <div class="wrap mowj-woo">
            <?php Ui::header('dashboard', __('Dashboard', 'bitaidea-sync-for-mowj-and-woocommerce')); ?>
            <div id="mowj-woo-notice" class="notice" hidden></div>

            <?php if (Settings::writesAreDryRun()) : ?>
                <div class="notice notice-warning inline">
                    <p><?php esc_html_e('Write safety: WordPress → Mowj writes are in dry-run mode. Payloads are logged, nothing is sent. People and sell-invoice directions stay off until you review them.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                </div>
            <?php endif; ?>

            <?php $this->renderConnection(); ?>
            <?php $this->renderMetrics(); ?>
            <?php $this->renderQuickActions(); ?>
            <?php $this->renderRecentActivity(); ?>
        </div>
        <?php
    }

    private function renderConnection(): void
    {
        $user = Connection::user();
        $missing = Connection::missingPermissions();
        ?>
        <section class="mowj-section mowj-dashboard-hero">
            <h2>
                <?php esc_html_e('Connection', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                <span class="mowj-pill mowj-pill-ok"><?php esc_html_e('Connected', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></span>
            </h2>
            <table class="widefat striped mowj-details">
                <tbody>
                    <tr>
                        <th><?php esc_html_e('Shop', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <td><?php echo esc_html(sprintf('%s (#%d)', Connection::shopName(), (int) Connection::shopId())); ?></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Account', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <td><?php echo esc_html(trim(($user['name'] ?? '') . ' ' . ($user['family'] ?? '')) . ' — ' . ($user['mobile'] ?? '')); ?></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Mowj address', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <td><?php echo esc_html(Connection::baseUrl()); ?></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Connected at', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <td><?php echo esc_html(Ui::dateTime(Connection::connectedAt(), 'Y-m-d H:i:s')); ?></td>
                    </tr>
                </tbody>
            </table>

            <?php if ($missing !== []) : ?>
                <div class="notice notice-warning inline">
                    <p><?php esc_html_e('This Mowj user is missing permissions the sync will need:', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                    <p><code><?php echo esc_html(implode(', ', $missing)); ?></code></p>
                </div>
            <?php endif; ?>

            <p class="mowj-quick-actions">
                <button type="button" class="button button-primary" id="mowj-woo-test"><?php esc_html_e('Test connection', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
                <button type="button" class="button button-link-delete" id="mowj-woo-disconnect"><?php esc_html_e('Disconnect', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
            </p>
        </section>
        <?php
    }

    private function renderMetrics(): void
    {
        $settings = Settings::all();
        ?>
        <div class="mowj-status-grid">
            <?php
            $this->entityCard(
                __('Products', 'bitaidea-sync-for-mowj-and-woocommerce'),
                Scheduler::productsEnabled(),
                ProductSyncJob::inProgress(),
                ProductSyncJob::STATS_OPTION,
                Scheduler::PRODUCTS_HOOK,
                (string) $settings['products_direction']
            );
            $this->entityCard(
                __('Stock', 'bitaidea-sync-for-mowj-and-woocommerce'),
                Scheduler::stockEnabled(),
                StockSyncJob::inProgress(),
                StockSyncJob::STATS_OPTION,
                Scheduler::STOCK_HOOK,
                (string) $settings['stock_direction']
            );
            $this->outcomeCard(
                __('Sell invoices', 'bitaidea-sync-for-mowj-and-woocommerce'),
                Scheduler::invoicesEnabled(),
                InvoiceSyncJob::STATS_OPTION,
                (string) $settings['invoices_direction']
            );
            $this->outcomeCard(
                __('Product push', 'bitaidea-sync-for-mowj-and-woocommerce'),
                Scheduler::productPushEnabled(),
                ProductPushJob::STATS_OPTION,
                (string) $settings['products_direction']
            );
            ?>
            <div class="mowj-status-card">
                <h2><?php esc_html_e('Catalog', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                <p class="mowj-metric-value"><?php echo esc_html(number_format_i18n($this->mappedProductCount())); ?></p>
                <p class="mowj-status-meta">
                    <?php esc_html_e('Mapped products', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                    ·
                    <?php echo esc_html(number_format_i18n($this->mappedPeopleCount())); ?>
                    <?php esc_html_e('Mapped people', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                </p>
            </div>
        </div>
        <?php
    }

    /**
     * @param string $title Already-translated card title.
     */
    private function entityCard(string $title, bool $enabled, bool $inProgress, string $statsOption, string $hook, string $direction): void
    {
        $state = $this->state($enabled, $inProgress);
        $stats = $this->stats($statsOption);
        ?>
        <div class="mowj-status-card <?php echo esc_attr($state['card']); ?>">
            <h2><?php echo esc_html($title); ?></h2>
            <p><span class="mowj-pill <?php echo esc_attr($state['pill']); ?>"><?php echo esc_html($state['label']); ?></span></p>
            <p class="mowj-status-meta"><?php echo esc_html($this->directionLabel($direction)); ?></p>
            <?php if ($stats !== []) : ?>
                <p class="mowj-status-meta">
                    <?php echo esc_html(sprintf(/* translators: %s: date and time of the last finished run */ __('Last run %s', 'bitaidea-sync-for-mowj-and-woocommerce'), Ui::dateTime((string) ($stats['finished_at'] ?? '')))); ?>
                    <?php if (! empty($stats['counts']) && is_array($stats['counts'])) : ?>
                        <br><?php echo esc_html($this->formatCounts($stats['counts'])); ?>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <?php $next = $this->nextRun($hook); ?>
            <?php if ($next !== '') : ?>
                <p class="mowj-status-meta"><?php echo esc_html(sprintf(/* translators: %s: date and time of the next scheduled run */ __('Next %s', 'bitaidea-sync-for-mowj-and-woocommerce'), $next)); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    private function outcomeCard(string $title, bool $enabled, string $statsOption, string $direction): void
    {
        if (! $enabled) {
            $state = ['label' => __('Off', 'bitaidea-sync-for-mowj-and-woocommerce'), 'pill' => '', 'card' => ''];
        } elseif (Settings::writesAreDryRun()) {
            $state = ['label' => __('Dry run', 'bitaidea-sync-for-mowj-and-woocommerce'), 'pill' => 'mowj-pill-warn', 'card' => 'mowj-status-warn'];
        } else {
            $state = ['label' => __('Live', 'bitaidea-sync-for-mowj-and-woocommerce'), 'pill' => 'mowj-pill-ok', 'card' => 'mowj-status-ok'];
        }

        $stats = $this->stats($statsOption);
        ?>
        <div class="mowj-status-card <?php echo esc_attr($state['card']); ?>">
            <h2><?php echo esc_html($title); ?></h2>
            <p><span class="mowj-pill <?php echo esc_attr($state['pill']); ?>"><?php echo esc_html($state['label']); ?></span></p>
            <p class="mowj-status-meta"><?php echo esc_html($this->directionLabel($direction)); ?></p>
            <?php if ($stats !== []) : ?>
                <p class="mowj-status-meta">
                    <?php echo esc_html(sprintf(/* translators: %s: date and time of the last finished run */ __('Last run %s', 'bitaidea-sync-for-mowj-and-woocommerce'), Ui::dateTime((string) ($stats['finished_at'] ?? '')))); ?>
                    <?php if (! empty($stats['outcome'])) : ?>
                        — <?php echo esc_html(Ui::outcome((string) $stats['outcome'])); ?>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * @return array{label: string, pill: string, card: string}
     */
    private function state(bool $enabled, bool $inProgress): array
    {
        if (! $enabled) {
            return ['label' => __('Off', 'bitaidea-sync-for-mowj-and-woocommerce'), 'pill' => '', 'card' => ''];
        }

        if ($inProgress) {
            return ['label' => __('Running', 'bitaidea-sync-for-mowj-and-woocommerce'), 'pill' => 'mowj-pill-warn', 'card' => 'mowj-status-warn'];
        }

        return ['label' => __('Idle', 'bitaidea-sync-for-mowj-and-woocommerce'), 'pill' => 'mowj-pill-ok', 'card' => 'mowj-status-ok'];
    }

    private function directionLabel(string $direction): string
    {
        return match ($direction) {
            'off' => __('Off', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'mowj_to_wp' => __('Mowj → WordPress', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'wp_to_mowj' => __('WordPress → Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'both' => __('Both ways', 'bitaidea-sync-for-mowj-and-woocommerce'),
            default => $direction,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(string $option): array
    {
        $stats = get_option($option);

        return is_array($stats) ? $stats : [];
    }

    private function nextRun(string $hook): string
    {
        if (! Scheduler::available()) {
            return '';
        }

        $next = as_next_scheduled_action($hook, null, Scheduler::GROUP);

        return is_int($next) ? Ui::dateTime(wp_date('Y-m-d H:i:s', $next), 'Y-m-d H:i:s') : '';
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

        return implode(', ', $parts);
    }

    private function mappedProductCount(): int
    {
        global $wpdb;

        $shopId = (int) (Connection::shopId() ?? 0);

        // One render's counts only: isolate by site and connected shop.
        wp_cache_add_non_persistent_groups([self::CACHE_GROUP]);
        $cacheKey = $wpdb->prefix . ':products:' . $shopId;
        $cached = wp_cache_get($cacheKey, self::CACHE_GROUP, false, $found);

        if ($found) {
            return (int) $cached;
        }

        $count = (int) $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Prepared DISTINCT metadata aggregate preserves shop isolation without loading records; cached for this render.
            "SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->postmeta} sm ON sm.post_id = pm.post_id AND sm.meta_key = %s AND sm.meta_value = %s
             WHERE pm.meta_key = %s",
            ProductSyncer::META_SHOP,
            (string) $shopId,
            ProductSyncer::META_ID
        ));

        wp_cache_set($cacheKey, $count, self::CACHE_GROUP);

        return $count;
    }

    private function mappedPeopleCount(): int
    {
        global $wpdb;

        $shopId = (int) (Connection::shopId() ?? 0);

        // One render's counts only: isolate by site and connected shop.
        wp_cache_add_non_persistent_groups([self::CACHE_GROUP]);
        $cacheKey = $wpdb->prefix . ':people:' . $shopId;
        $cached = wp_cache_get($cacheKey, self::CACHE_GROUP, false, $found);

        if ($found) {
            return (int) $cached;
        }

        $count = (int) $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Prepared DISTINCT metadata aggregate preserves shop isolation without loading records; cached for this render.
            "SELECT COUNT(DISTINCT um.user_id) FROM {$wpdb->usermeta} um
             INNER JOIN {$wpdb->usermeta} sm ON sm.user_id = um.user_id AND sm.meta_key = %s AND sm.meta_value = %s
             WHERE um.meta_key = %s AND um.meta_value <> ''",
            PeopleSyncer::META_SHOP,
            (string) $shopId,
            PeopleSyncer::META_PERSON
        ));

        wp_cache_set($cacheKey, $count, self::CACHE_GROUP);

        return $count;
    }

    private function renderQuickActions(): void
    {
        $productsBusy = ProductSyncJob::inProgress();
        $stockBusy = StockSyncJob::inProgress();
        ?>
        <section class="mowj-section">
            <h2><?php esc_html_e('Quick actions', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
            <p class="mowj-quick-actions">
                <?php $this->actionButton('mowj_woo_sync_products', __('Sync products now', 'bitaidea-sync-for-mowj-and-woocommerce'), Scheduler::productsEnabled() && ! $productsBusy); ?>
                <?php $this->actionButton('mowj_woo_sync_products_full', __('Read everything again', 'bitaidea-sync-for-mowj-and-woocommerce'), Scheduler::productsEnabled() && ! $productsBusy); ?>
                <?php $this->actionButton('mowj_woo_sync_stock', __('Refresh stock now', 'bitaidea-sync-for-mowj-and-woocommerce'), Scheduler::stockEnabled() && ! $stockBusy); ?>
            </p>
        </section>
        <?php
    }

    private function actionButton(string $action, string $label, bool $enabled): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <?php wp_nonce_field($action); ?>
            <button type="submit" class="button" <?php disabled(! $enabled); ?>><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    private function renderRecentActivity(): void
    {
        $recent = Logger::query([], 1, 8);
        $errors = Logger::query(['level' => 'error'], 1, 1);
        ?>
        <section class="mowj-section">
            <h2>
                <?php esc_html_e('Recent activity', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                <?php if ((int) $errors['total'] > 0) : ?>
                    <span class="mowj-pill mowj-pill-error">
                        <?php echo esc_html(sprintf(/* translators: %d: number of error log entries */ _n('%d error in the Mowj logs', '%d errors in the Mowj logs', (int) $errors['total'], 'bitaidea-sync-for-mowj-and-woocommerce'), (int) $errors['total'])); ?>
                    </span>
                <?php endif; ?>
            </h2>

            <?php if ($recent['items'] === []) : ?>
                <p><?php esc_html_e('No activity yet.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
            <?php else : ?>
                <ul class="mowj-activity">
                    <?php foreach ((array) $recent['items'] as $row) : ?>
                        <li>
                            <span class="mowj-level mowj-level-<?php echo esc_attr((string) $row['level']); ?>"><?php echo esc_html(Ui::level((string) $row['level'])); ?></span>
                            <span class="mowj-activity-message"><?php echo esc_html((string) $row['message']); ?></span>
                            <span class="mowj-status-meta">
                                <?php echo esc_html(Ui::channel((string) $row['channel'])); ?>
                                ·
                                <?php echo esc_html(Ui::dateTime((string) $row['created_at'], 'Y-m-d H:i')); ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <p>
                <a href="<?php echo esc_url(admin_url('admin.php?page=mowj-woo-logs')); ?>"><?php esc_html_e('Logs', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></a>
            </p>
        </section>
        <?php
    }
}
