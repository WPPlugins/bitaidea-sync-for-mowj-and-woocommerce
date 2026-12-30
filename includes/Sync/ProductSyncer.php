<?php

declare(strict_types=1);

namespace MowjWoo\Sync;

use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Queue\Scheduler;
use MowjWoo\Settings\Settings;
use Throwable;
use WC_Product;
use WC_Product_Simple;

/**
 * Creates and updates WooCommerce products from Mowj rows.
 *
 * Mowj owns the catalog: every mapped field is overwritten on each run, and a
 * product that is archived, deleted or off the store channel is moved to
 * draft instead of being removed, so its order history stays intact.
 */
final class ProductSyncer
{
    public const META_ID = '_mowj_product_id';

    public const META_SHOP = '_mowj_shop_id';

    public const META_UPDATED_AT = '_mowj_updated_at';

    public const META_BARCODE = '_mowj_barcode';

    public const META_TYPE = '_mowj_type';

    public const META_STOCK = '_mowj_stock';

    public const META_IMAGE_SIGNATURE = '_mowj_images_signature';

    /**
     * Mowj unit and category ids, kept so a later write back to Mowj (sell
     * invoice lines, product creation) can resend the exact values Mowj
     * expects instead of guessing.
     */
    public const META_UNIT = '_mowj_unit_id';

    public const META_CATEGORY = '_mowj_category_id';

    public const TYPE_SERVICE = 2;

    private static bool $warnedAboutRounding = false;

    /**
     * @return array<string, int>
     */
    public static function emptyCounts(): array
    {
        return [
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'drafted' => 0,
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

        $map = self::mapForShop($ids);

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $mowjId = (int) ($row['id'] ?? 0);

            try {
                $result = $this->upsert($row, $map);
                $counts[$result] = ($counts[$result] ?? 0) + 1;
            } catch (Throwable $exception) {
                Logger::error('sync', 'A product could not be synced.', [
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
     * @param array<int, int>      $map
     */
    private function upsert(array $row, array $map): string
    {
        $mowjId = (int) ($row['id'] ?? 0);

        if ($mowjId <= 0) {
            return 'skipped';
        }

        $postId = $map[$mowjId] ?? 0;
        $eligible = self::isEligible($row);

        // Products that must not be sold are never created here.
        if ($postId === 0 && ! $eligible) {
            return 'skipped';
        }

        $product = $postId > 0 ? wc_get_product($postId) : null;

        if (! $product instanceof WC_Product) {
            if ($postId > 0) {
                Logger::warning('sync', 'A mapped product no longer exists in WooCommerce.', [
                    'mowj_id' => $mowjId,
                    'post_id' => $postId,
                ], 'product', $mowjId);
            }

            if (! $eligible) {
                return 'skipped';
            }

            $product = new WC_Product_Simple();
            $postId = 0;
        }

        $desired = $this->desired($row, $mowjId, $postId, $eligible);

        if ($postId > 0 && ! $this->needsUpdate($product, $desired, $row)) {
            $this->maybeScheduleImages($row, $product);

            return 'unchanged';
        }

        $this->apply($product, $desired, $row, $mowjId);
        $product->save();

        $this->maybeScheduleImages($row, $product);

        if ($desired['status'] === 'draft') {
            return 'drafted';
        }

        return $postId === 0 ? 'created' : 'updated';
    }

    /**
     * Mowj product id => post id, limited to the connected shop so a site that
     * switches shops never overwrites the previous shop's products.
     *
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    public static function mapForShop(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $posts = get_posts([
            'post_type' => 'product',
            'post_status' => ['publish', 'draft', 'pending', 'private', 'trash'],
            'posts_per_page' => -1,
            'fields' => 'ids',
            'ignore_sticky_posts' => true,
            'no_found_rows' => true,
            'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Core-cached lookup is limited to the requested feed IDs and must also match the connected shop.
                'relation' => 'AND',
                [
                    'key' => self::META_ID,
                    'value' => $ids,
                    'compare' => 'IN',
                    'type' => 'NUMERIC',
                ],
                [
                    'key' => self::META_SHOP,
                    'value' => (int) (Connection::shopId() ?? 0),
                    'compare' => '=',
                    'type' => 'NUMERIC',
                ],
            ],
        ]);

        $map = [];

        foreach ($posts as $postId) {
            $mowjId = (int) get_post_meta((int) $postId, self::META_ID, true);

            if ($mowjId > 0) {
                $map[$mowjId] = (int) $postId;
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function isEligible(array $row): bool
    {
        if (! empty($row['deleted_at']) || ! empty($row['is_archived'])) {
            return false;
        }

        if ((bool) Settings::get('publish_only_store_channel', true) && empty($row['store_channel'])) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function desired(array $row, int $mowjId, int $postId, bool $eligible): array
    {
        $name = trim((string) ($row['name'] ?? ''));
        $storeDescription = (string) ($row['store_description'] ?? '');
        $description = (string) ($row['description'] ?? '');
        $isService = (int) ($row['type'] ?? 1) === self::TYPE_SERVICE;
        $stock = (float) ($row['stock'] ?? 0);
        $storedStock = $isService ? null : (float) wc_stock_amount($stock);
        $price = $row['price'] ?? null;
        $categoryTermId = $this->categoryTermId($row);

        if (! $isService && ! self::$warnedAboutRounding && $storedStock !== $stock) {
            self::$warnedAboutRounding = true;

            Logger::warning('sync', 'Mowj sends fractional stock and this store keeps whole units only. The exact Mowj quantity is stored in the product meta _mowj_stock.', [
                'mowj_id' => $mowjId,
                'mowj_stock' => $stock,
                'stored_stock' => $storedStock,
            ], 'product', $mowjId);
        }

        return [
            'name' => $name !== '' ? $name : sprintf('Mowj #%d', $mowjId),
            'sku' => $this->resolveSku($row, $mowjId, $postId),
            'regular_price' => $price === null || $price === ''
                ? ''
                : wc_format_decimal((float) $price, wc_get_price_decimals()),
            'manage_stock' => ! $isService,
            'stock_quantity' => $storedStock,
            'mowj_stock' => $stock,
            'stock_status' => $isService ? 'instock' : ($stock > 0 ? 'instock' : 'outofstock'),
            'description' => $storeDescription !== '' ? $storeDescription : $description,
            'short_description' => $storeDescription !== '' ? $description : '',
            'status' => $eligible ? 'publish' : 'draft',
            'category_ids' => $categoryTermId > 0 ? [$categoryTermId] : [],
            'barcode' => (string) ($row['barcode'] ?? ''),
            'type' => $isService ? 'service' : 'real',
            'unit_id' => (int) ($row['unit_id'] ?? 0),
            'category_id' => (int) ($row['category_id'] ?? 0),
        ];
    }

    /**
     * The WooCommerce term for a product row. A category the categories
     * endpoint does not return, such as Mowj's "بدون دسته" (id 1), is created
     * from the row's own category object so the product still lands in a term
     * instead of WooCommerce's default category.
     *
     * @param array<string, mixed> $row
     */
    private function categoryTermId(array $row): int
    {
        $categoryId = (int) ($row['category_id'] ?? 0);

        if ($categoryId <= 0) {
            return 0;
        }

        $termId = CategorySyncer::termId($categoryId);

        if ($termId > 0) {
            return $termId;
        }

        $category = $row['category'] ?? null;

        return is_array($category)
            ? CategorySyncer::ensureTerm($categoryId, (string) ($category['name'] ?? ''))
            : 0;
    }

    /**
     * Mowj's product code, then its barcode, then a generated SKU. A value
     * already used by another WooCommerce product is never stolen.
     *
     * @param array<string, mixed> $row
     */
    private function resolveSku(array $row, int $mowjId, int $postId): string
    {
        $code = trim((string) ($row['code'] ?? ''));
        $barcode = trim((string) ($row['barcode'] ?? ''));

        $candidates = array_values(array_filter([$code, $barcode]));

        if ($code !== '') {
            $candidates[] = $code . '-' . $mowjId;
        }

        $candidates[] = 'mowj-' . $mowjId;

        foreach ($candidates as $candidate) {
            if (wc_product_has_unique_sku($postId, $candidate)) {
                return $candidate;
            }
        }

        Logger::warning('sync', 'No free SKU could be found for a product.', [
            'mowj_id' => $mowjId,
            'tried' => $candidates,
        ], 'product', $mowjId);

        return '';
    }

    /**
     * @param array<string, mixed> $desired
     * @param array<string, mixed> $row
     */
    private function needsUpdate(WC_Product $product, array $desired, array $row): bool
    {
        if ($product->get_name() !== $desired['name']) {
            return true;
        }

        if ($desired['sku'] !== '' && $product->get_sku() !== $desired['sku']) {
            return true;
        }

        if ($desired['regular_price'] !== '' && (string) $product->get_regular_price() !== $desired['regular_price']) {
            return true;
        }

        if ($product->get_manage_stock() !== $desired['manage_stock']) {
            return true;
        }

        if ($desired['manage_stock'] && (float) $product->get_stock_quantity() !== (float) $desired['stock_quantity']) {
            return true;
        }

        if ($product->get_stock_status() !== $desired['stock_status']) {
            return true;
        }

        if ($product->get_description() !== $desired['description']) {
            return true;
        }

        if ($product->get_short_description() !== $desired['short_description']) {
            return true;
        }

        if ($product->get_status() !== $desired['status']) {
            return true;
        }

        if ($desired['category_ids'] !== []) {
            $current = $product->get_category_ids();
            sort($current);

            if ($current !== $desired['category_ids']) {
                return true;
            }
        }

        if ((string) $product->get_meta(self::META_UPDATED_AT, true) !== (string) ($row['updated_at'] ?? '')) {
            return true;
        }

        if ((string) $product->get_meta(self::META_BARCODE, true) !== $desired['barcode']) {
            return true;
        }

        if ((float) $product->get_meta(self::META_STOCK, true) !== (float) $desired['mowj_stock']) {
            return true;
        }

        return (string) $product->get_meta(self::META_TYPE, true) !== $desired['type'];
    }

    /**
     * @param array<string, mixed> $desired
     * @param array<string, mixed> $row
     */
    private function apply(WC_Product $product, array $desired, array $row, int $mowjId): void
    {
        $product->set_name($desired['name']);

        if ($desired['sku'] !== '') {
            $product->set_sku($desired['sku']);
        }

        if ($desired['regular_price'] !== '') {
            $product->set_regular_price($desired['regular_price']);
        }

        $product->set_manage_stock($desired['manage_stock']);

        if ($desired['manage_stock']) {
            $product->set_stock_quantity($desired['stock_quantity']);
        }

        $product->set_stock_status($desired['stock_status']);
        $product->set_description($desired['description']);
        $product->set_short_description($desired['short_description']);
        $product->set_status($desired['status']);

        if ($desired['category_ids'] !== []) {
            $product->set_category_ids($desired['category_ids']);
        }

        $product->update_meta_data(self::META_ID, $mowjId);
        $product->update_meta_data(self::META_SHOP, (int) (Connection::shopId() ?? 0));
        $product->update_meta_data(self::META_UPDATED_AT, (string) ($row['updated_at'] ?? ''));
        $product->update_meta_data(self::META_BARCODE, $desired['barcode']);
        $product->update_meta_data(self::META_TYPE, $desired['type']);
        $product->update_meta_data(self::META_STOCK, $desired['mowj_stock']);
        $product->update_meta_data(self::META_UNIT, $desired['unit_id']);
        $product->update_meta_data(self::META_CATEGORY, $desired['category_id']);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function imageSignature(array $row): string
    {
        $parts = [(string) ($row['pic'] ?? '')];

        foreach ((array) ($row['images'] ?? []) as $image) {
            if (is_array($image)) {
                $parts[] = (string) ($image['image'] ?? '');
            }
        }

        return md5(implode('|', $parts));
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: string, 1: array<int, string>}
     */
    private function imageUrls(array $row): array
    {
        $featured = '';

        if (! empty($row['pic'])) {
            $featured = (string) ($row['pic_url'] ?? $row['pic_large_url'] ?? '');
        }

        $gallery = [];

        foreach ((array) ($row['images'] ?? []) as $image) {
            if (! is_array($image) || empty($image['image'])) {
                continue;
            }

            $url = (string) ($image['image_url'] ?? '');

            if ($url !== '' && $url !== $featured) {
                $gallery[] = $url;
            }
        }

        return [$featured, $gallery];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function maybeScheduleImages(array $row, WC_Product $product): void
    {
        if (! (bool) Settings::get('sync_images', true)) {
            return;
        }

        $signature = $this->imageSignature($row);
        $stored = (string) $product->get_meta(self::META_IMAGE_SIGNATURE, true);

        if ($signature === $stored) {
            return;
        }

        [$featured, $gallery] = $this->imageUrls($row);

        // Nothing in Mowj and nothing imported yet: there is no work to queue.
        if ($featured === '' && $gallery === [] && $stored === '') {
            return;
        }

        Scheduler::scheduleImages((int) $product->get_id(), $featured, $gallery, $signature);
    }
}
