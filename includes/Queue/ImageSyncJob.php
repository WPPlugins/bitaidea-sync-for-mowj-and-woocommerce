<?php

declare(strict_types=1);

namespace MowjWoo\Queue;

use MowjWoo\Sync\ImageSyncer;

/**
 * Imports the images of one product. Queued separately from the product sync
 * because downloading and resizing media is slow.
 */
final class ImageSyncJob
{
    /**
     * @param array<int, string> $galleryUrls
     */
    public static function handle(int $postId, string $featuredUrl = '', array $galleryUrls = [], string $signature = ''): void
    {
        (new ImageSyncer())->sync($postId, $featuredUrl, $galleryUrls, $signature);
    }
}
