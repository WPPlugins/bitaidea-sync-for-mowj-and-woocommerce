<?php

declare(strict_types=1);

namespace MowjWoo\Sync;

use MowjWoo\Logging\Logger;
use Throwable;
use WC_Product;

/**
 * Applies Mowj stock to already-mapped WooCommerce products.
 *
 * Stock changes never bump `products.updated_at` in Mowj (the recount stored
 * procedure updates only the stock column, see ADR 0004), so the cursor-based
 * product pass cannot see them. This syncer therefore runs over a full
 * re-read of the product feed and updates stock only — never the name, price,
 * categories, descriptions or images, and it never creates a product.
 */
final class StockSyncer
{
    /**
     * @return array<string, int>
     */
    public static function emptyCounts(): array
    {
        return [
            'updated' => 0,
            'unchanged' => 0,
            'missing' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, int>               $counts
     * @return array<string, int>
     */
    public function syncBatch(array $rows, array $counts): array
    {
        $ids = [];

        foreach ($rows as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
                $ids[] = (int) $row['id'];
            }
        }

        $map = ProductSyncer::mapForShop($ids);

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $mowjId = (int) ($row['id'] ?? 0);

            try {
                $result = $this->syncOne($row, $map[$mowjId] ?? 0);
                $counts[$result] = ($counts[$result] ?? 0) + 1;
            } catch (Throwable $exception) {
                Logger::error('sync', 'The stock of a product could not be synced.', [
                    'mowj_id' => $mowjId,
                    'error' => $exception->getMessage(),
                ], 'product', $mowjId);

                $counts['failed'] = ($counts['failed'] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function syncOne(array $row, int $postId): string
    {
        $mowjId = (int) ($row['id'] ?? 0);

        if ($mowjId <= 0) {
            return 'skipped';
        }

        // Only mapped products are touched; the product pass owns creation,
        // and ineligible products keep whatever the product pass set.
        if ($postId === 0 || ! ProductSyncer::isEligible($row)) {
            return $postId === 0 ? 'missing' : 'skipped';
        }

        if ((int) ($row['type'] ?? 1) === ProductSyncer::TYPE_SERVICE) {
            return 'skipped';
        }

        $product = wc_get_product($postId);

        if (! $product instanceof WC_Product) {
            Logger::warning('sync', 'A mapped product no longer exists in WooCommerce.', [
                'mowj_id' => $mowjId,
                'post_id' => $postId,
            ], 'product', $mowjId);

            return 'missing';
        }

        // The product import creates simple products only. A variation-aware
        // product keeps its own stock handling, so leave it to the product
        // pass instead of writing a quantity the parent does not own.
        if ($product->get_type() !== 'simple') {
            return 'skipped';
        }

        $stock = (float) ($row['stock'] ?? 0);
        $storedStock = (float) wc_stock_amount($stock);
        $status = $stock > 0 ? 'instock' : 'outofstock';

        $unchanged = $product->get_manage_stock()
            && (float) $product->get_stock_quantity() === $storedStock
            && (float) $product->get_meta(ProductSyncer::META_STOCK, true) === $stock
            && $product->get_stock_status() === $status;

        if ($unchanged) {
            return 'unchanged';
        }

        $product->set_manage_stock(true);
        $product->set_stock_quantity($storedStock);
        $product->set_stock_status($status);
        // The exact Mowj quantity, as the product pass stores it. The
        // `_mowj_updated_at` meta is deliberately left alone: this pass
        // must not pretend the row itself changed.
        $product->update_meta_data(ProductSyncer::META_STOCK, $stock);
        $product->save();

        return 'updated';
    }
}
