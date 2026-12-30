<?php

declare(strict_types=1);

namespace MowjWoo\Sync;

use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use WP_Error;

/**
 * Mirrors the Mowj product categories into the WooCommerce `product_cat`
 * taxonomy. Terms are matched on `_mowj_category_id`; a term that already
 * exists with the same name and parent is adopted instead of duplicated.
 *
 * The whole tree is walked, at any depth. Categories the categories endpoint
 * does not return are created from the product rows that reference them, see
 * `ensureTerm()`.
 *
 * Categories that disappear from Mowj are left alone, so categories the shop
 * owner created in WooCommerce are never removed.
 */
final class CategorySyncer
{
    public const META_KEY = '_mowj_category_id';

    private const TAXONOMY = 'product_cat';

    /** @var array<int, int>|null */
    private static ?array $map = null;

    /**
     * @return array{created: int, adopted: int, updated: int, unchanged: int, skipped: int}
     */
    public function sync(): array
    {
        if (! taxonomy_exists(self::TAXONOMY)) {
            return self::emptyStats();
        }

        $response = Connection::client()->get('api/v1/categories/products');
        $categories = is_array($response['entity'] ?? null) ? $response['entity'] : [];

        return $this->syncNodes($categories);
    }

    /**
     * Syncs a category tree of any depth.
     *
     * @param array<int, mixed> $nodes
     * @return array<string, int>
     */
    public function syncNodes(array $nodes, int $parentMowjId = 0): array
    {
        $stats = self::emptyStats();

        if (! taxonomy_exists(self::TAXONOMY)) {
            return $stats;
        }

        $map = self::map();

        $stats = $this->syncBranch($nodes, $parentMowjId, $map, $stats);

        self::$map = $map;

        return $stats;
    }

    /**
     * @return array<string, int>
     */
    private static function emptyStats(): array
    {
        return ['created' => 0, 'adopted' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];
    }

    /**
     * Walks one branch of the tree and recurses into every child, so a
     * category nested deeper than one level is synced as well.
     *
     * @param array<int, mixed>  $nodes
     * @param array<int, int>    $map
     * @param array<string, int> $stats
     * @return array<string, int>
     */
    private function syncBranch(array $nodes, int $parentMowjId, array &$map, array $stats): array
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $stats = $this->syncOne($node, $parentMowjId, $map, $stats);
            $stats = $this->syncBranch((array) ($node['children'] ?? []), (int) ($node['id'] ?? 0), $map, $stats);
        }

        return $stats;
    }

    /**
     * Mowj category id => WooCommerce term id, loaded once per request.
     *
     * @return array<int, int>
     */
    public static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }

        self::$map = [];

        $terms = get_terms([
            'taxonomy' => self::TAXONOMY,
            'hide_empty' => false,
            'meta_key' => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Core-cached term lookup builds the mapped-category index once per request.
            'fields' => 'ids',
        ]);

        if (is_wp_error($terms) || ! is_array($terms)) {
            return self::$map;
        }

        // Prime mapping metadata in one query instead of one query per term.
        update_meta_cache('term', array_map('intval', $terms));

        foreach ($terms as $termId) {
            $mowjId = (int) get_term_meta((int) $termId, self::META_KEY, true);

            if ($mowjId > 0) {
                self::$map[$mowjId] = (int) $termId;
            }
        }

        return self::$map;
    }

    public static function termId(int $mowjCategoryId): int
    {
        return self::map()[$mowjCategoryId] ?? 0;
    }

    public static function resetMap(): void
    {
        self::$map = null;
    }

    /**
     * Makes sure a term exists for a Mowj category the categories endpoint
     * does not return, such as "بدون دسته" (id 1). The product row carries the
     * id and the name, so the term is created from there; a term that already
     * exists with the same name is adopted, exactly like a category from the
     * tree.
     */
    public static function ensureTerm(int $mowjId, string $name): int
    {
        $name = trim($name);

        if ($mowjId <= 0 || $name === '' || ! taxonomy_exists(self::TAXONOMY)) {
            return 0;
        }

        $map = self::map();

        if (isset($map[$mowjId])) {
            return $map[$mowjId];
        }

        $existing = term_exists($name, self::TAXONOMY, null);
        $termId = is_array($existing) ? (int) $existing['term_id'] : 0;

        if ($termId === 0) {
            $inserted = wp_insert_term($name, self::TAXONOMY, ['parent' => 0]);

            if ($inserted instanceof WP_Error) {
                Logger::warning('sync', 'A product category could not be created.', [
                    'mowj_id' => $mowjId,
                    'name' => $name,
                    'error' => $inserted->get_error_message(),
                ], 'category', $mowjId);

                return 0;
            }

            $termId = (int) $inserted['term_id'];

            Logger::info('sync', 'A product category was created from a product row.', [
                'mowj_id' => $mowjId,
                'name' => $name,
                'term_id' => $termId,
            ], 'category', $mowjId);
        }

        update_term_meta($termId, self::META_KEY, $mowjId);

        $map[$mowjId] = $termId;
        self::$map = $map;

        return $termId;
    }

    /**
     * @param array<string, mixed> $category
     * @param array<int, int>      $map
     * @param array<string, int>   $stats
     * @return array<string, int>
     */
    private function syncOne(array $category, int $parentMowjId, array &$map, array $stats): array
    {
        $mowjId = (int) ($category['id'] ?? 0);
        $name = trim((string) ($category['name'] ?? ''));

        if ($mowjId <= 0 || $name === '') {
            $stats['skipped']++;

            return $stats;
        }

        $parentTermId = $parentMowjId > 0 ? ($map[$parentMowjId] ?? 0) : 0;
        $termId = $map[$mowjId] ?? 0;

        if ($termId === 0) {
            $existing = term_exists($name, self::TAXONOMY, $parentTermId > 0 ? $parentTermId : null);

            if (is_array($existing)) {
                $termId = (int) $existing['term_id'];
                $stats['adopted']++;
            } else {
                $inserted = wp_insert_term($name, self::TAXONOMY, ['parent' => $parentTermId]);

                if ($inserted instanceof WP_Error) {
                    Logger::warning('sync', 'A product category could not be created.', [
                        'mowj_id' => $mowjId,
                        'name' => $name,
                        'error' => $inserted->get_error_message(),
                    ], 'category', $mowjId);

                    $stats['skipped']++;

                    return $stats;
                }

                $termId = (int) $inserted['term_id'];
                $stats['created']++;
            }

            update_term_meta($termId, self::META_KEY, $mowjId);
            $map[$mowjId] = $termId;

            return $stats;
        }

        $term = get_term($termId, self::TAXONOMY);

        if (! $term || $term instanceof WP_Error) {
            unset($map[$mowjId]);
            $stats['skipped']++;

            return $stats;
        }

        if ($term->name === $name && (int) $term->parent === $parentTermId) {
            $stats['unchanged']++;

            return $stats;
        }

        $updated = wp_update_term($termId, self::TAXONOMY, ['name' => $name, 'parent' => $parentTermId]);

        if ($updated instanceof WP_Error) {
            Logger::warning('sync', 'A product category could not be updated.', [
                'mowj_id' => $mowjId,
                'term_id' => $termId,
                'error' => $updated->get_error_message(),
            ], 'category', $mowjId);

            $stats['skipped']++;

            return $stats;
        }

        $stats['updated']++;

        return $stats;
    }
}
