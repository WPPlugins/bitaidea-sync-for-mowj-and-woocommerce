<?php

declare(strict_types=1);

namespace MowjWoo\Queue;

use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Sync\ProductCreator;
use MowjWoo\Sync\ProductSyncer;
use WC_Product;
use WP_Post;

/**
 * Queues creation of WordPress-native products in Mowj. The save hook only
 * queues; the creator re-checks mapping, type and category at run time, so
 * a product the Mowj → WordPress pass is creating at that moment (its meta
 * is written after `save_post_product` fires) is skipped, never duplicated.
 */
final class ProductPushJob
{
    public const STATS_OPTION = 'mowj_woo_product_push_last_run';

    public static function registerHooks(): void
    {
        add_action('save_post_product', [self::class, 'queueForSave'], 20, 2);
    }

    /**
     * @param int|WP_Post $postId
     */
    public static function queueForSave($postId, ?WP_Post $post = null): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if ($post instanceof WP_Post && ($post->post_type !== 'product' || $post->post_status !== 'publish')) {
            return;
        }

        if (! Scheduler::productPushEnabled() || ! Connection::isConnected() || ! Scheduler::available()) {
            return;
        }

        $product = wc_get_product((int) $postId);

        if (! $product instanceof WC_Product || $product->get_type() !== 'simple') {
            return;
        }

        if ((int) $product->get_meta(ProductSyncer::META_ID, true) > 0) {
            return;
        }

        Scheduler::scheduleProductPush((int) $postId);
    }

    public static function handle(int $postId): void
    {
        self::runForProduct($postId);
    }

    /**
     * Runs one product's creation now (queue entry point and CLI).
     *
     * @return string The outcome word from the creator.
     */
    public static function runForProduct(int $postId): string
    {
        if (! Connection::isConnected()) {
            Logger::warning('sync', 'A product cannot be created in Mowj without a connected shop.');

            return 'skipped';
        }

        if (! Scheduler::productPushEnabled()) {
            Logger::debug('sync', 'Creating products in Mowj is switched off by the products direction.');

            return 'skipped';
        }

        $product = wc_get_product($postId);

        if (! $product instanceof WC_Product) {
            return 'skipped';
        }

        $outcome = (new ProductCreator())->create($product);
        self::record($postId, $outcome);

        return $outcome;
    }

    private static function record(int $postId, string $outcome): void
    {
        $stats = get_option(self::STATS_OPTION);
        $stats = is_array($stats) ? $stats : [];
        $counts = is_array($stats['counts'] ?? null) ? $stats['counts'] : [
            'created' => 0,
            'dry_run' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;

        update_option(self::STATS_OPTION, [
            'finished_at' => current_time('mysql'),
            'post_id' => $postId,
            'outcome' => $outcome,
            'counts' => $counts,
        ], false);
    }
}
