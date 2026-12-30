<?php

declare(strict_types=1);

namespace MowjWoo\Sync;

use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use WC_Product;

/**
 * Downloads Mowj product images into the WordPress media library.
 *
 * Every attachment remembers the URL it came from, so a product that is
 * synced again reuses the file instead of downloading it twice. The stored
 * signature is only written when every image arrived, which makes a partial
 * failure retry on the next product sync.
 */
final class ImageSyncer
{
    public const META_SOURCE = '_mowj_image_source';

    /**
     * @param array<int, string> $galleryUrls
     */
    public function sync(int $postId, string $featuredUrl, array $galleryUrls, string $signature): void
    {
        $product = wc_get_product($postId);

        if (! $product instanceof WC_Product) {
            Logger::warning('sync', 'Images were queued for a product that no longer exists.', [
                'post_id' => $postId,
            ], 'product', $postId);

            return;
        }

        $failed = 0;
        $featuredId = 0;

        if ($featuredUrl !== '') {
            $featuredId = $this->import($featuredUrl, $postId, $product->get_name());
            $failed += $featuredId === 0 ? 1 : 0;
        }

        $galleryIds = [];

        foreach ($galleryUrls as $url) {
            $url = (string) $url;

            if ($url === '' || $url === $featuredUrl) {
                continue;
            }

            $attachmentId = $this->import($url, $postId, $product->get_name());

            if ($attachmentId > 0) {
                $galleryIds[] = $attachmentId;
            } else {
                $failed++;
            }
        }

        if ($failed > 0) {
            Logger::warning('sync', 'Some product images could not be imported; they will be retried.', [
                'post_id' => $postId,
                'failed' => $failed,
            ], 'product', $postId);

            return;
        }

        $product->set_image_id($featuredId);
        $product->set_gallery_image_ids(array_values(array_unique($galleryIds)));
        $product->update_meta_data(ProductSyncer::META_IMAGE_SIGNATURE, $signature);
        $product->save();

        Logger::info('sync', 'Product images synced.', [
            'post_id' => $postId,
            'featured' => $featuredId,
            'gallery' => count($galleryIds),
        ], 'product', $postId);
    }

    private function import(string $url, int $postId, string $title): int
    {
        $existing = get_posts([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_key' => self::META_SOURCE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Core-cached, one-ID lookup prevents downloading an already imported source.
            'meta_value' => $url, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact source match is necessary for image deduplication; result is limited to one ID.
        ]);

        if ($existing !== []) {
            return (int) $existing[0];
        }

        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        $allowedHost = (string) wp_parse_url(Connection::baseUrl(), PHP_URL_HOST);

        if ($host === '' || $allowedHost === '' || strcasecmp($host, $allowedHost) !== 0) {
            Logger::warning('sync', 'A product image was skipped because it is not hosted on the connected Mowj address.', [
                'url' => $url,
            ], 'product', $postId);

            return 0;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $temporary = download_url($url, 30);

        if (is_wp_error($temporary)) {
            Logger::warning('sync', 'A product image could not be downloaded.', [
                'url' => $url,
                'error' => $temporary->get_error_message(),
            ], 'product', $postId);

            return 0;
        }

        $fileName = wp_basename((string) wp_parse_url($url, PHP_URL_PATH));
        $fileType = wp_check_filetype($fileName);

        if ($fileName === '' || empty($fileType['type']) || ! str_starts_with((string) $fileType['type'], 'image/')) {
            Logger::warning('sync', 'A product image was skipped because it is not a supported image.', [
                'url' => $url,
            ], 'product', $postId);

            return 0;
        }

        $attachmentId = media_handle_sideload(
            ['name' => $fileName, 'tmp_name' => $temporary],
            $postId,
            $title
        );

        if (is_wp_error($attachmentId)) {
            Logger::warning('sync', 'A product image could not be imported.', [
                'url' => $url,
                'error' => $attachmentId->get_error_message(),
            ], 'product', $postId);

            return 0;
        }

        update_post_meta((int) $attachmentId, self::META_SOURCE, $url);

        return (int) $attachmentId;
    }
}
