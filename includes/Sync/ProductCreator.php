<?php

declare(strict_types=1);

namespace MowjWoo\Sync;

use MowjWoo\Api\ApiException;
use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Settings\Settings;
use WC_Product;

/**
 * Creates one WooCommerce product in Mowj — create-only.
 *
 * The Mowj update endpoint is a full replace: omitting name, type, unit_id,
 * category_id, any prices_* array or init_stock zeroes prices and opening
 * stock. The plugin therefore never updates a Mowj product from WordPress;
 * it only ever sends a complete create payload for a product that has no
 * Mowj id yet, and it refuses the product when Mowj has no mapped category
 * for it (category_id is required there) rather than guessing one.
 */
final class ProductCreator
{
    private const TYPE_REAL = 1;

    /**
     * @return string One of created, dry_run, skipped, failed.
     */
    public function create(WC_Product $product): string
    {
        $postId = (int) $product->get_id();
        $shopId = (int) (Connection::shopId() ?? 0);

        if ((int) $product->get_meta(ProductSyncer::META_ID, true) > 0) {
            // Already a Mowj product (e.g. queued by the save hook while
            // the product pass was mid-save): create-only means stop here.
            return 'skipped';
        }

        if ($product->get_type() !== 'simple') {
            Logger::warning('sync', 'A non-simple product cannot be created in Mowj.', [
                'post_id' => $postId,
                'type' => $product->get_type(),
            ]);

            return 'skipped';
        }

        $name = trim($product->get_name());

        if ($name === '') {
            return 'skipped';
        }

        $categoryId = $this->mowjCategoryId($product);

        if ($categoryId <= 0) {
            Logger::warning('sync', 'A product was not created in Mowj because none of its categories is mapped to a Mowj category.', [
                'post_id' => $postId,
                'name' => $name,
            ], 'product', $postId);

            return 'failed';
        }

        $unitId = $this->defaultUnitId();

        if ($unitId <= 0) {
            Logger::error('sync', 'A product was not created in Mowj because the shop has no unit.', [
                'post_id' => $postId,
            ], 'product', $postId);

            return 'failed';
        }

        $payload = $this->buildPayload($product, $name, $categoryId, $unitId);

        if (Settings::writesAreDryRun()) {
            Logger::info('sync', 'Dry-run: a product would be created in Mowj; nothing was sent.', [
                'endpoint' => 'POST api/v1/products',
                'post_id' => $postId,
                'payload' => $payload,
            ]);

            return 'dry_run';
        }

        try {
            $created = Connection::endpoints()->createProduct($payload);
        } catch (ApiException $exception) {
            Logger::error('sync', 'A product could not be created in Mowj.', [
                'post_id' => $postId,
                'status' => $exception->status(),
                'error' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ], 'product', $postId);

            return 'failed';
        }

        $mowjId = (int) ($created['id'] ?? 0);

        if ($mowjId <= 0) {
            Logger::error('sync', 'Mowj did not return a product id for the new product.', [
                'post_id' => $postId,
            ], 'product', $postId);

            return 'failed';
        }

        $product->update_meta_data(ProductSyncer::META_ID, $mowjId);
        $product->update_meta_data(ProductSyncer::META_SHOP, $shopId);
        $product->update_meta_data(ProductSyncer::META_UNIT, $unitId);
        $product->update_meta_data(ProductSyncer::META_CATEGORY, $categoryId);
        $product->update_meta_data(ProductSyncer::META_TYPE, 'real');
        $product->update_meta_data(ProductSyncer::META_STOCK, $this->openingStock($product));
        $product->save();

        Logger::info('sync', 'A product was created in Mowj.', [
            'post_id' => $postId,
            'mowj_id' => $mowjId,
        ], 'product', $postId);

        return 'created';
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(WC_Product $product, string $name, int $categoryId, int $unitId): array
    {
        $price = (float) $product->get_regular_price();
        $sku = trim($product->get_sku());
        $payload = [
            'name' => mb_substr($name, 0, 190),
            'type' => self::TYPE_REAL,
            'unit_id' => $unitId,
            'category_id' => $categoryId,
            // The DTO turns an omitted prices array into a zero-price row;
            // empty arrays keep Mowj free of placeholder buy/end-user prices.
            'prices_buy' => [],
            'prices_sell' => [['price' => $price]],
            'prices_end_user' => [],
            'init_stock' => $this->openingStock($product),
            'is_vat' => 0,
            'store_channel' => true,
        ];

        if ($sku !== '') {
            $payload['code'] = mb_substr($sku, 0, 50);
        }

        $description = trim($product->get_description());

        if ($description !== '') {
            $payload['store_description'] = $description;
        }

        $short = trim($product->get_short_description());

        if ($short !== '') {
            $payload['description'] = $short;
        }

        return $payload;
    }

    private function openingStock(WC_Product $product): float
    {
        return $product->get_manage_stock()
            ? (float) $product->get_stock_quantity()
            : 0.0;
    }

    private function mowjCategoryId(WC_Product $product): int
    {
        foreach ($product->get_category_ids() as $termId) {
            $mowjId = (int) get_term_meta((int) $termId, CategorySyncer::META_KEY, true);

            if ($mowjId > 0) {
                return $mowjId;
            }
        }

        return 0;
    }

    private function defaultUnitId(): int
    {
        $cached = get_transient('mowj_woo_units');

        if (is_array($cached) && $cached !== []) {
            return (int) ($cached[0] ?? 0);
        }

        try {
            $units = Connection::endpoints()->units();
        } catch (ApiException $exception) {
            Logger::error('sync', 'The Mowj units could not be read.', [
                'status' => $exception->status(),
                'error' => $exception->getMessage(),
            ]);

            return 0;
        }

        $chosen = 0;

        foreach ($units as $unit) {
            if (in_array((string) ($unit['name'] ?? ''), ['عدد', 'unit'], true)) {
                $chosen = (int) ($unit['id'] ?? 0);
                break;
            }
        }

        if ($chosen <= 0 && isset($units[0])) {
            $chosen = (int) ($units[0]['id'] ?? 0);
        }

        if ($chosen > 0) {
            set_transient('mowj_woo_units', [$chosen], HOUR_IN_SECONDS);
        }

        return $chosen;
    }
}
