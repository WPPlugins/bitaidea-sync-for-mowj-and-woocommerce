<?php

declare(strict_types=1);

namespace MowjWoo\Admin;

use MowjWoo\Auth\Connection;
use MowjWoo\Settings\Settings;
use MowjWoo\Sync\FailedInvoices;
use MowjWoo\Sync\InvoiceSyncer;

final class FailedInvoicesPage
{
    public function register(): void
    {
        add_action('admin_post_mowj_woo_retry_invoice', [$this, 'handleRetry']);
    }

    public function render(): void
    {
        $this->guard();
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only pagination and fixed outcome notices; handleRetry verifies the per-order POST nonce.
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        $notice = isset($_GET['retry']) ? sanitize_key(wp_unslash($_GET['retry'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $result = FailedInvoices::page($page);
        ?>
        <div class="wrap mowj-woo">
            <?php Ui::header('failed-invoices', __('Failed invoices', 'bitaidea-sync-for-mowj-and-woocommerce')); ?>
            <?php if (in_array($notice, ['queued', 'rejected'], true)) : ?>
                <div class="notice notice-info"><p><?php echo $notice === 'queued'
                    ? esc_html__('Retry queued. Refresh after the queue runs to see the result.', 'bitaidea-sync-for-mowj-and-woocommerce')
                    : esc_html__('Retry was not queued. Check the order, connected shop, sync settings and pending actions.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p></div>
            <?php endif; ?>
            <section class="mowj-section">
                <?php if (Connection::isConnected()) : ?>
                    <p><strong><?php printf(
                        /* translators: %s: connected Mowj shop name */
                        esc_html__('Target shop: %s', 'bitaidea-sync-for-mowj-and-woocommerce'),
                        esc_html(Connection::shopName())
                    ); ?></strong></p>
                <?php endif; ?>
                <p><?php esc_html_e('Failed sell invoices for the connected shop. Fix the reported error before retrying. Each button queues one attempt; failures do not retry automatically.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                <p><?php echo Settings::writesAreDryRun()
                    ? esc_html__('Dry-run: retry previews the invoice without sending it.', 'bitaidea-sync-for-mowj-and-woocommerce')
                    : esc_html__('Live mode: retry can create a Mowj invoice. The existing-invoice check runs before sending.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                <?php if (! function_exists('wc_get_orders')) : ?>
                    <p><?php esc_html_e('Activate WooCommerce to view failed invoices.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                <?php elseif (! Connection::isConnected()) : ?>
                    <p><?php esc_html_e('Connect a Mowj shop first.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                <?php elseif (! FailedInvoices::listSupported()) : ?>
                    <p><?php esc_html_e('The failed-invoice list requires WooCommerce 8.2 or newer when HPOS is enabled.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                <?php else : ?>
                    <table class="widefat striped">
                        <thead><tr>
                            <th><?php esc_html_e('Order', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                            <th><?php esc_html_e('Mowj invoice number', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                            <th><?php esc_html_e('Last failure', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                            <th><?php esc_html_e('Error', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                            <th><?php esc_html_e('Action', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php if ($result['orders'] === []) : ?>
                            <tr><td colspan="5"><?php esc_html_e('No failed invoices on this page. Older failures appear only when their product mappings identify this shop.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($result['orders'] as $order) : ?>
                            <?php $reason = FailedInvoices::reason($order); ?>
                            <tr>
                                <td><a href="<?php echo esc_url($order->get_edit_order_url()); ?>">#<?php echo esc_html($order->get_order_number()); ?></a></td>
                                <td><?php echo esc_html((string) ($order->get_meta(InvoiceSyncer::META_INVOICE_CODE) ?: '—')); ?></td>
                                <td><?php echo esc_html(Ui::dateTime((string) $order->get_meta(FailedInvoices::META_FAILED_AT), 'Y-m-d H:i:s')); ?></td>
                                <td><?php echo esc_html(mb_substr(wp_strip_all_tags((string) $order->get_meta(InvoiceSyncer::META_INVOICE_ERROR)), 0, 500)); ?></td>
                                <td>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                        <input type="hidden" name="action" value="mowj_woo_retry_invoice">
                                        <input type="hidden" name="order_id" value="<?php echo esc_attr((string) $order->get_id()); ?>">
                                        <?php wp_nonce_field('mowj_woo_retry_invoice_' . $order->get_id()); ?>
                                        <button class="button button-primary" type="submit" <?php disabled($reason !== ''); ?>><?php echo Settings::writesAreDryRun()
                                            ? esc_html__('Preview retry', 'bitaidea-sync-for-mowj-and-woocommerce')
                                            : esc_html__('Send to Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
                                    </form>
                                    <?php if ($reason !== '') : ?><p class="description"><?php echo esc_html($reason); ?></p><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php $links = paginate_links(['base' => add_query_arg('paged', '%#%'), 'total' => max(1, $result['pages']), 'current' => $page]); ?>
                    <?php if (is_string($links)) : ?><nav class="mowj-pagination"><?php echo wp_kses_post($links); ?></nav><?php endif; ?>
                <?php endif; ?>
            </section>
        </div>
        <?php
    }

    public function handleRetry(): void
    {
        $this->guard();
        $rawId = sanitize_text_field(wp_unslash($_POST['order_id'] ?? ''));
        $orderId = preg_match('/^[1-9][0-9]*$/D', $rawId) ? (int) $rawId : 0;
        check_admin_referer('mowj_woo_retry_invoice_' . $orderId);
        $queued = FailedInvoices::queue($orderId);
        wp_safe_redirect(add_query_arg(['page' => 'mowj-woo-failed-invoices', 'retry' => $queued ? 'queued' : 'rejected'], admin_url('admin.php')));
        exit;
    }

    private function guard(): void
    {
        if (! current_user_can('manage_options') || ! current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('You are not allowed to manage failed invoices.', 'bitaidea-sync-for-mowj-and-woocommerce'), 403);
        }
    }
}
