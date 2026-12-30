<?php

declare(strict_types=1);

namespace MowjWoo\Cli;

use MowjWoo\Auth\Connection;
use MowjWoo\Queue\InvoiceSyncJob;
use MowjWoo\Queue\ProductPushJob;
use MowjWoo\Queue\ProductSyncJob;
use MowjWoo\Queue\StockSyncJob;
use MowjWoo\Settings\Settings;
use MowjWoo\Sync\CategorySyncer;
use MowjWoo\Sync\PeopleSyncer;
use WP_CLI;

/**
 * WP-CLI access to the sync jobs, useful for a first import on a large
 * catalog because it runs every page in one process.
 */
final class Commands
{
    public function register(): void
    {
        if (! defined('WP_CLI') || ! WP_CLI) {
            return;
        }

        WP_CLI::add_command('mowj sync', [$this, 'sync']);
        WP_CLI::add_command('mowj invoice', [$this, 'invoice']);
        WP_CLI::add_command('mowj push', [$this, 'push']);
        WP_CLI::add_command('mowj people', [$this, 'people']);
    }

    /**
     * Runs a sync now.
     *
     * ## OPTIONS
     *
     * <entity>
     * : What to sync: products, categories or stock. The stock
     *   refresh re-reads every product page and updates stock only; it has
     *   no cursor and ignores --full. The legacy people import is disabled.
     *
     * [--full]
     * : Ignore the stored cursor and read everything again (products and
     *   products only).
     *
     * ## EXAMPLES
     *
     *     wp mowj sync products
     *     wp mowj sync products --full
     *     wp mowj sync categories
     *     wp mowj sync stock
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assocArgs
     */
    public function sync(array $args, array $assocArgs): void
    {
        $entity = (string) ($args[0] ?? '');
        $full = (bool) ($assocArgs['full'] ?? false);

        if ($entity === 'categories') {
            if (! Connection::isConnected()) {
                WP_CLI::error(__('Connect a Mowj shop first (Mowj → Connection).', 'bitaidea-sync-for-mowj-and-woocommerce'));
            }

            WP_CLI::success(wp_json_encode((new CategorySyncer())->sync()));

            return;
        }

        if ($entity === 'people') {
            WP_CLI::error(__('Inbound people import has been removed. Use "wp mowj people create <user_id>" to export an existing customer.', 'bitaidea-sync-for-mowj-and-woocommerce'));
        }

        if ($entity === 'stock') {
            $counts = StockSyncJob::run(true);

            if ($counts === []) {
                WP_CLI::error(__('Nothing was refreshed. Check the connection, the stock direction and the Mowj logs.', 'bitaidea-sync-for-mowj-and-woocommerce'));
            }

            WP_CLI::success(wp_json_encode($counts));

            return;
        }

        if ($entity !== 'products') {
            WP_CLI::error(__('Unknown entity. Use "products", "categories" or "stock".', 'bitaidea-sync-for-mowj-and-woocommerce'));
        }

        if ($full) {
            ProductSyncJob::resetState();
        }

        $counts = ProductSyncJob::run(true);

        if ($counts === []) {
            WP_CLI::error(__('Nothing was synced. Check the connection, the products direction and the Mowj logs.', 'bitaidea-sync-for-mowj-and-woocommerce'));
        }

        WP_CLI::success(wp_json_encode($counts));
    }

    /**
     * Runs the sell invoice for one paid order now, or the Mowj side of one
     * refund with --refund. Respects the invoices direction and the
     * dry-run mode: in dry-run the payload is logged, nothing is sent.
     *
     * ## OPTIONS
     *
     * <order_id>
     * : The WooCommerce order to invoice.
     *
     * [--refund=<refund_id>]
     * : Apply the configured refund mode to this refund instead.
     *
     * ## EXAMPLES
     *
     *     wp mowj invoice 575
     *     wp mowj invoice 575 --refund=912
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assocArgs
     */
    public function invoice(array $args, array $assocArgs): void
    {
        $orderId = (int) ($args[0] ?? 0);

        if ($orderId <= 0) {
            WP_CLI::error(__('Give a WooCommerce order id.', 'bitaidea-sync-for-mowj-and-woocommerce'));
        }

        $this->reportWriteMode();

        $refundId = (int) ($assocArgs['refund'] ?? 0);
        $outcome = $refundId > 0
            ? InvoiceSyncJob::runForRefund($refundId, $orderId)
            : InvoiceSyncJob::runForOrder($orderId);

        WP_CLI::success(sprintf('outcome: %s', $outcome));
    }

    /**
     * Creates one WordPress product in Mowj (create-only). Requires the
     * products direction to allow WordPress → Mowj writes and a mapped
     * Mowj category on the product. Respects the dry-run mode.
     *
     * ## OPTIONS
     *
     * <entity>
     * : product
     *
     * <post_id>
     * : The WooCommerce product id.
     *
     * ## EXAMPLES
     *
     *     wp mowj push product 473
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assocArgs
     */
    public function push(array $args, array $assocArgs): void
    {
        if (($args[0] ?? '') !== 'product' || (int) ($args[1] ?? 0) <= 0) {
            WP_CLI::error(__('Usage: wp mowj push product <post_id>', 'bitaidea-sync-for-mowj-and-woocommerce'));
        }

        $this->reportWriteMode();
        $outcome = ProductPushJob::runForProduct((int) $args[1]);

        WP_CLI::success(sprintf('outcome: %s', $outcome));
    }

    /**
     * Creates one WordPress user as a person in Mowj (or adopts the person
     * the duplicate probe finds for their mobile number). Requires the
     * people direction to allow WordPress → Mowj writes. Respects the
     * dry-run mode.
     *
     * ## OPTIONS
     *
     * <entity>
     * : create
     *
     * <user_id>
     * : The WordPress user id.
     *
     * ## EXAMPLES
     *
     *     wp mowj people create 42
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assocArgs
     */
    public function people(array $args, array $assocArgs): void
    {
        if (($args[0] ?? '') !== 'create' || (int) ($args[1] ?? 0) <= 0) {
            WP_CLI::error(__('Usage: wp mowj people create <user_id>', 'bitaidea-sync-for-mowj-and-woocommerce'));
        }

        $this->reportWriteMode();
        $personId = (new PeopleSyncer())->createInMowjForWpUser((int) $args[1]);

        WP_CLI::success(sprintf('person_id: %d', $personId ?? 0));
    }

    private function reportWriteMode(): void
    {
        if (Settings::writesAreDryRun()) {
            WP_CLI::warning(__('Dry-run mode is on: payloads are logged, nothing is sent to Mowj.', 'bitaidea-sync-for-mowj-and-woocommerce'));
        }
    }
}
