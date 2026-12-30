<?php

declare(strict_types=1);

namespace MowjWoo\Admin;

use MowjWoo\Logging\Logger;

/**
 * Read-only view of the sync log with level, channel and text filters.
 */
final class LogsPage
{
    private const PER_PAGE = 50;

    public function register(): void
    {
        add_action('admin_post_mowj_woo_clear_logs', [$this, 'handleClear']);
    }

    public function render(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters and display notices; the clear handler separately checks capability and nonce.
        $filters = [
            'level' => isset($_GET['level']) ? sanitize_key(wp_unslash($_GET['level'])) : '',
            'channel' => isset($_GET['channel']) ? sanitize_key(wp_unslash($_GET['channel'])) : '',
            'search' => isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '',
        ];

        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        $result = Logger::query($filters, $page, self::PER_PAGE);
        ?>
        <div class="wrap mowj-woo">
            <?php Ui::header('logs', __('Mowj logs', 'bitaidea-sync-for-mowj-and-woocommerce')); ?>

            <?php if (isset($_GET['cleared'])) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Logs cleared.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p></div>
            <?php endif; ?>

            <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
            <form method="get" class="mowj-log-filters">
                <input type="hidden" name="page" value="mowj-woo-logs">
                <select name="level">
                    <option value=""><?php esc_html_e('All levels', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></option>
                    <?php foreach (array_keys(Logger::LEVELS) as $level) : ?>
                        <option value="<?php echo esc_attr($level); ?>" <?php selected($filters['level'], $level); ?>>
                            <?php echo esc_html(Ui::level($level)); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <select name="channel">
                    <option value=""><?php esc_html_e('All channels', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></option>
                    <?php foreach (Logger::CHANNELS as $channel) : ?>
                        <option value="<?php echo esc_attr($channel); ?>" <?php selected($filters['channel'], $channel); ?>>
                            <?php echo esc_html(Ui::channel($channel)); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <input type="search" name="s" value="<?php echo esc_attr($filters['search']); ?>" placeholder="<?php esc_attr_e('Search messages', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>">
                <button type="submit" class="button"><?php esc_html_e('Filter', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
            </form>

            <table class="widefat striped mowj-logs">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Time', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <th><?php esc_html_e('Level', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <th><?php esc_html_e('Channel', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <th><?php esc_html_e('Message', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        <th><?php esc_html_e('Context', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($result['items'] === []) : ?>
                        <tr><td colspan="5"><?php esc_html_e('No log entries match these filters.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></td></tr>
                    <?php else : ?>
                        <?php foreach ($result['items'] as $row) : ?>
                            <tr>
                                <td><?php echo esc_html(Ui::dateTime((string) $row['created_at'], 'Y-m-d H:i:s')); ?></td>
                                <td>
                                    <span class="mowj-level mowj-level-<?php echo esc_attr((string) $row['level']); ?>">
                                        <?php echo esc_html(Ui::level((string) $row['level'])); ?>
                                    </span>
                                </td>
                                <td><?php echo esc_html(Ui::channel((string) $row['channel'])); ?></td>
                                <td><?php echo esc_html((string) $row['message']); ?></td>
                                <td>
                                    <?php if (! empty($row['context'])) : ?>
                                        <details>
                                            <summary><?php esc_html_e('Details', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></summary>
                                            <pre><?php echo esc_html(Ui::logContext((string) $row['context'])); ?></pre>
                                        </details>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php
            $links = paginate_links([
                'base' => add_query_arg('paged', '%#%'),
                'format' => '',
                'prev_text' => esc_html__('Previous', 'bitaidea-sync-for-mowj-and-woocommerce'),
                'next_text' => esc_html__('Next', 'bitaidea-sync-for-mowj-and-woocommerce'),
                'total' => $result['pages'],
                'current' => $result['page'],
                'type' => 'plain',
            ]);

            if (is_string($links) && $links !== '') {
                echo '<nav class="mowj-pagination" aria-label="' . esc_attr__('Logs', 'bitaidea-sync-for-mowj-and-woocommerce') . '">' . wp_kses_post($links) . '</nav>';
            }
            ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="mowj-clear-logs">
                <input type="hidden" name="action" value="mowj_woo_clear_logs">
                <?php wp_nonce_field('mowj_woo_clear_logs'); ?>
                <button type="submit" class="button button-link-delete"><?php esc_html_e('Clear all logs', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
            </form>
        </div>
        <?php
    }

    public function handleClear(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to clear the logs.', 'bitaidea-sync-for-mowj-and-woocommerce'), 403);
        }

        check_admin_referer('mowj_woo_clear_logs');

        Logger::clear();

        wp_safe_redirect(add_query_arg(
            ['page' => 'mowj-woo-logs', 'cleared' => '1'],
            admin_url('admin.php')
        ));

        exit;
    }
}
