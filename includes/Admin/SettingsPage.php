<?php

declare(strict_types=1);

namespace MowjWoo\Admin;

use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Queue\ProductSyncJob;
use MowjWoo\Queue\Scheduler;
use MowjWoo\Queue\StockSyncJob;
use MowjWoo\Settings\Settings;

/**
 * Stores the sync options. The form is submitted in full, which is what
 * Settings::update() expects.
 */
final class SettingsPage
{
    /**
     * @return array<string, string>
     */
    private static function directionLabels(): array
    {
        return [
            'off' => __('Off', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'mowj_to_wp' => __('Mowj → WordPress', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'wp_to_mowj' => __('WordPress → Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'both' => __('Both ways', 'bitaidea-sync-for-mowj-and-woocommerce'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function refundLabels(): array
    {
        return [
            'return_invoice' => __('Create a return-sell invoice', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'delete_invoice' => __('Delete the original invoice', 'bitaidea-sync-for-mowj-and-woocommerce'),
        ];
    }

    public function register(): void
    {
        add_action('admin_post_mowj_woo_save_settings', [$this, 'handleSave']);
    }

    public function render(): void
    {
        $settings = Settings::all();
        ?>
        <div class="wrap mowj-woo">
            <?php Ui::header('settings', __('Mowj settings', 'bitaidea-sync-for-mowj-and-woocommerce')); ?>

            <?php if (isset($_GET['updated'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only saved notice; handleSave() verifies the nonce. ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p></div>
            <?php endif; ?>

            <?php if (Settings::writesAreDryRun()) : ?>
                <div class="notice notice-warning inline">
                    <p><?php esc_html_e('Write safety: WordPress → Mowj writes are in dry-run mode. Payloads are logged, nothing is sent. People and sell-invoice directions stay off until you review them.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                </div>
            <?php endif; ?>

            <?php $this->renderStatus(); ?>
            <?php $this->renderRecentErrors(); ?>

            <?php (new SyncTools())->render(); ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="mowj_woo_save_settings">
                <?php wp_nonce_field('mowj_woo_settings'); ?>

                <div class="mowj-section">
                <h2><?php esc_html_e('Sync direction', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="products_direction"><?php esc_html_e('Products', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td><?php $this->renderDirection('products_direction', Settings::DIRECTIONS['products'], (string) $settings['products_direction']); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="stock_direction"><?php esc_html_e('Stock', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td>
                            <?php $this->renderDirection('stock_direction', Settings::DIRECTIONS['stock'], (string) $settings['stock_direction']); ?>
                            <p class="description"><?php esc_html_e('Mowj owns the stock ledger. WooCommerce sales reach Mowj as sell invoices, which is what moves the stock there.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="people_direction"><?php esc_html_e('People', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td>
                            <?php $this->renderDirection('people_direction', Settings::DIRECTIONS['people'], (string) $settings['people_direction']); ?>
                            <p class="description"><?php esc_html_e('Only exports customers to Mowj. WordPress accounts are never created or updated from Mowj.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="invoices_direction"><?php esc_html_e('Sell invoices', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td><?php $this->renderDirection('invoices_direction', Settings::DIRECTIONS['invoices'], (string) $settings['invoices_direction']); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="products_interval"><?php esc_html_e('Products check (minutes)', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td><input type="number" id="products_interval" name="mowj_woo[products_interval]" min="5" max="1440" value="<?php echo esc_attr((string) $settings['products_interval']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="stock_interval"><?php esc_html_e('Stock refresh (minutes)', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td>
                            <input type="number" id="stock_interval" name="mowj_woo[stock_interval]" min="5" max="1440" value="<?php echo esc_attr((string) $settings['stock_interval']); ?>">
                            <p class="description"><?php esc_html_e('Re-reads the product feed and updates stock only. Stock changes do not move the product cursor, so this runs on its own schedule.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="write_mode"><?php esc_html_e('WordPress → Mowj writes', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td>
                            <select id="write_mode" name="mowj_woo[write_mode]">
                                <option value="dry_run" <?php selected((string) $settings['write_mode'], 'dry_run'); ?>><?php esc_html_e('Dry run — log the payload, send nothing', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></option>
                                <option value="live" <?php selected((string) $settings['write_mode'], 'live'); ?>><?php esc_html_e('Live — send writes to Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e('Keep this on dry run until you have reviewed the logged payloads. Directions that write to Mowj (people, sell invoices) are off by default.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Products', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="mowj_woo[publish_only_store_channel]" value="1" <?php checked((bool) $settings['publish_only_store_channel']); ?>>
                                <?php esc_html_e('Only publish products that are enabled for the store channel in Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                            </label>
                            <br>
                            <label>
                                <input type="checkbox" name="mowj_woo[sync_images]" value="1" <?php checked((bool) $settings['sync_images']); ?>>
                                <?php esc_html_e('Sync product images', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="refund_mode"><?php esc_html_e('Refunds', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td>
                            <select id="refund_mode" name="mowj_woo[refund_mode]">
                                <?php foreach (Settings::refundModes() as $mode) : ?>
                                    <option value="<?php echo esc_attr($mode); ?>" <?php selected((string) $settings['refund_mode'], $mode); ?>>
                                        <?php echo esc_html(self::refundLabels()[$mode] ?? $mode); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="default_person_id"><?php esc_html_e('Fallback person', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td>
                            <input type="number" id="default_person_id" name="mowj_woo[default_person_id]" min="0" value="<?php echo esc_attr((string) $settings['default_person_id']); ?>">
                            <p class="description"><?php esc_html_e('Mowj person used for orders without a usable mobile number. Leave 0 to skip those orders.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                        </td>
                    </tr>
                </table>
                </div>

                <div class="mowj-section">
                <h2><?php esc_html_e('Logging', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="log_level"><?php esc_html_e('Log level', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td>
                            <select id="log_level" name="mowj_woo[log_level]">
                                <?php foreach (array_keys(Logger::LEVELS) as $level) : ?>
                                    <option value="<?php echo esc_attr($level); ?>" <?php selected((string) $settings['log_level'], $level); ?>>
                                        <?php echo esc_html(Ui::level($level)); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="log_retention_days"><?php esc_html_e('Keep logs for (days)', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td><input type="number" id="log_retention_days" name="mowj_woo[log_retention_days]" min="1" max="365" value="<?php echo esc_attr((string) $settings['log_retention_days']); ?>"></td>
                    </tr>
                </table>
                </div>

                <div class="mowj-section">
                <h2><?php esc_html_e('Advanced', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="request_timeout"><?php esc_html_e('Request timeout (seconds)', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                        <td><input type="number" id="request_timeout" name="mowj_woo[request_timeout]" min="5" max="120" value="<?php echo esc_attr((string) $settings['request_timeout']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Uninstall', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="mowj_woo[delete_data_on_uninstall]" value="1" <?php checked((bool) $settings['delete_data_on_uninstall']); ?>>
                                <?php esc_html_e('Delete the plugin settings, connection and logs when the plugin is uninstalled', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>
                            </label>
                        </td>
                    </tr>
                </table>
                </div>

                <?php submit_button(__('Save settings', 'bitaidea-sync-for-mowj-and-woocommerce')); ?>
            </form>
        </div>
        <?php
    }

    /**
     * Per-entity status at a glance: connection, products, stock and the
     * write-safety mode, each with its last and next run where that applies.
     */
    private function renderStatus(): void
    {
        $connected = Connection::isConnected();
        $labels = self::directionLabels();

        $productsState = $this->entityState($connected, Scheduler::productsEnabled(), ProductSyncJob::inProgress(), ProductSyncJob::STATS_OPTION, Scheduler::PRODUCTS_HOOK);
        $stockState = $this->entityState($connected, Scheduler::stockEnabled(), StockSyncJob::inProgress(), StockSyncJob::STATS_OPTION, Scheduler::STOCK_HOOK);
        $invoiceStats = get_option(\MowjWoo\Queue\InvoiceSyncJob::STATS_OPTION);
        $invoiceStats = is_array($invoiceStats) ? $invoiceStats : [];
        $settings = Settings::all();
        $dryRun = Settings::writesAreDryRun();
        ?>
        <div class="mowj-status-grid">
            <div class="mowj-status-card <?php echo $connected ? 'mowj-status-ok' : 'mowj-status-error'; ?>">
                <h2><?php esc_html_e('Connection', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                <p>
                    <?php if ($connected) : ?>
                        <span class="mowj-pill mowj-pill-ok"><?php esc_html_e('Connected', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></span>
                        <?php echo esc_html(Connection::shopName()); ?>
                    <?php else : ?>
                        <span class="mowj-pill mowj-pill-error"><?php esc_html_e('Not connected', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></span>
                    <?php endif; ?>
                </p>
                <p class="mowj-status-meta">
                    <a href="<?php echo esc_url(admin_url('admin.php?page=mowj-woo-connection')); ?>"><?php esc_html_e('Connection screen', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></a>
                </p>
            </div>

            <div class="mowj-status-card <?php echo esc_attr($productsState['card']); ?>">
                <h2><?php esc_html_e('Products', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                <p><span class="mowj-pill <?php echo esc_attr($productsState['pill']); ?>"><?php echo esc_html($productsState['label']); ?></span></p>
                <?php if ($productsState['meta'] !== '') : ?>
                    <p class="mowj-status-meta"><?php echo esc_html($productsState['meta']); ?></p>
                <?php endif; ?>
            </div>

            <div class="mowj-status-card <?php echo esc_attr($stockState['card']); ?>">
                <h2><?php esc_html_e('Stock', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                <p><span class="mowj-pill <?php echo esc_attr($stockState['pill']); ?>"><?php echo esc_html($stockState['label']); ?></span></p>
                <?php if ($stockState['meta'] !== '') : ?>
                    <p class="mowj-status-meta"><?php echo esc_html($stockState['meta']); ?></p>
                <?php endif; ?>
            </div>

            <div class="mowj-status-card <?php echo ! $connected ? 'mowj-status-error' : (! Scheduler::invoicesEnabled() ? '' : ($dryRun ? 'mowj-status-warn' : 'mowj-status-ok')); ?>">
                <h2><?php esc_html_e('Sell invoices', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                <p>
                    <?php if (! $connected) : ?>
                        <span class="mowj-pill mowj-pill-error"><?php esc_html_e('No shop', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></span>
                    <?php elseif (! Scheduler::invoicesEnabled()) : ?>
                        <span class="mowj-pill"><?php esc_html_e('Off', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></span>
                    <?php elseif ($dryRun) : ?>
                        <span class="mowj-pill mowj-pill-warn"><?php esc_html_e('Dry run', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></span>
                    <?php else : ?>
                        <span class="mowj-pill mowj-pill-ok"><?php esc_html_e('Live', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></span>
                    <?php endif; ?>
                </p>
                <?php if ($invoiceStats !== []) : ?>
                    <p class="mowj-status-meta">
                        <?php
                        printf(
                            /* translators: 1: date/time, 2: outcome word */
                            esc_html__('Last job %1$s: %2$s', 'bitaidea-sync-for-mowj-and-woocommerce'),
                            esc_html(Ui::dateTime((string) ($invoiceStats['finished_at'] ?? ''))),
                            esc_html(Ui::outcome((string) ($invoiceStats['outcome'] ?? '')))
                        );
                        ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="mowj-status-card <?php echo $dryRun ? 'mowj-status-warn' : 'mowj-status-ok'; ?>">
                <h2><?php esc_html_e('Writes to Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                <p>
                    <?php if ($dryRun) : ?>
                        <span class="mowj-pill mowj-pill-warn"><?php esc_html_e('Dry run', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></span>
                    <?php else : ?>
                        <span class="mowj-pill mowj-pill-ok"><?php esc_html_e('Live', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></span>
                    <?php endif; ?>
                </p>
                <p class="mowj-status-meta">
                    <?php
                    printf(
                        /* translators: 1: people direction, 2: invoices direction */
                        esc_html__('People: %1$s · Sell invoices: %2$s', 'bitaidea-sync-for-mowj-and-woocommerce'),
                        esc_html($labels[(string) $settings['people_direction']] ?? (string) $settings['people_direction']),
                        esc_html($labels[(string) $settings['invoices_direction']] ?? (string) $settings['invoices_direction'])
                    );
                    ?>
                </p>
            </div>
        </div>
        <?php
    }

    /**
     * Last errors from the sync/API logs, surfaced here so a failing shop
     * connection or plan limit is visible without opening the log screen.
     * These are terminal errors (auth, permissions, limits) — they are
     * reported, never retried automatically.
     *
     * @return array{label: string, pill: string, card: string, meta: string}
     */
    private function entityState(bool $connected, bool $enabled, bool $inProgress, string $statsOption, string $hook): array
    {
        if (! $connected) {
            return [
                'label' => __('No shop', 'bitaidea-sync-for-mowj-and-woocommerce'),
                'pill' => 'mowj-pill-error',
                'card' => 'mowj-status-error',
                'meta' => '',
            ];
        }

        if (! $enabled) {
            return [
                'label' => __('Off', 'bitaidea-sync-for-mowj-and-woocommerce'),
                'pill' => '',
                'card' => '',
                'meta' => '',
            ];
        }

        $meta = '';

        $lastRun = get_option($statsOption);
        $lastRun = is_array($lastRun) ? $lastRun : [];

        if ($lastRun !== []) {
            $meta = sprintf(
                /* translators: %s: date and time of the last finished run */
                __('Last run %s', 'bitaidea-sync-for-mowj-and-woocommerce'),
                Ui::dateTime((string) ($lastRun['finished_at'] ?? ''))
            );
        }

        if (Scheduler::available()) {
            $next = as_next_scheduled_action($hook, null, Scheduler::GROUP);

            if (is_int($next)) {
                $meta .= ($meta !== '' ? ' · ' : '') . sprintf(
                    /* translators: %s: date and time of the next scheduled run */
                    __('Next %s', 'bitaidea-sync-for-mowj-and-woocommerce'),
                    Ui::dateTime(wp_date('Y-m-d H:i:s', $next))
                );
            }
        }

        if ($inProgress) {
            return [
                'label' => __('Running', 'bitaidea-sync-for-mowj-and-woocommerce'),
                'pill' => 'mowj-pill-warn',
                'card' => 'mowj-status-warn',
                'meta' => $meta,
            ];
        }

        return [
            'label' => __('Idle', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'pill' => 'mowj-pill-ok',
            'card' => 'mowj-status-ok',
            'meta' => $meta,
        ];
    }

    private function renderRecentErrors(): void
    {
        $recent = Logger::query(['level' => 'error'], 1, 3);

        if ((int) $recent['total'] === 0) {
            return;
        }
        ?>
        <div class="mowj-recent-errors">
            <strong>
                <?php
                printf(
                    /* translators: %d: number of error log entries */
                    esc_html(_n('%d error in the Mowj logs', '%d errors in the Mowj logs', (int) $recent['total'], 'bitaidea-sync-for-mowj-and-woocommerce')),
                    (int) $recent['total']
                );
                ?>
            </strong>
            <ul>
                <?php foreach ((array) $recent['items'] as $row) : ?>
                    <li>
                        <?php echo esc_html(Ui::dateTime((string) ($row['created_at'] ?? ''), 'Y-m-d H:i:s')); ?>
                        — <?php echo esc_html((string) ($row['message'] ?? '')); ?>
                        <span class="mowj-status-meta">(<?php echo esc_html((string) ($row['channel'] ?? '')); ?>)</span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <a href="<?php echo esc_url(admin_url('admin.php?page=mowj-woo-logs&level=error')); ?>"><?php esc_html_e('Open the error logs', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></a>
        </div>
        <?php
    }

    public function handleSave(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to change these settings.', 'bitaidea-sync-for-mowj-and-woocommerce'), 403);
        }

        check_admin_referer('mowj_woo_settings');

        $input = isset($_POST['mowj_woo']) && is_array($_POST['mowj_woo'])
            ? wp_unslash($_POST['mowj_woo']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Settings::update() sanitizes every allowlisted field before persistence.
            : [];

        $saved = Settings::update($input);

        Logger::info('settings', 'Settings saved.', ['log_level' => (string) $saved['log_level']]);

        wp_safe_redirect(add_query_arg(
            ['page' => 'mowj-woo-settings', 'updated' => '1'],
            admin_url('admin.php')
        ));

        exit;
    }

    /**
     * @param array<int, string> $allowed
     */
    private function renderDirection(string $key, array $allowed, string $current): void
    {
        $labels = self::directionLabels();

        printf('<select id="%1$s" name="mowj_woo[%1$s]">', esc_attr($key));

        foreach ($allowed as $value) {
            printf(
                '<option value="%1$s" %2$s>%3$s</option>',
                esc_attr($value),
                selected($current, $value, false),
                esc_html($labels[$value] ?? $value)
            );
        }

        echo '</select>';
    }
}
