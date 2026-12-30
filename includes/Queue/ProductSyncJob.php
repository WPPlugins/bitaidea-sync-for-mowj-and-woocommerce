<?php

declare(strict_types=1);

namespace MowjWoo\Queue;

use MowjWoo\Api\ApiException;
use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Sync\CategorySyncer;
use MowjWoo\Sync\ProductSyncer;

/**
 * Reads the Mowj product feed page by page and hands every page to the
 * product syncer.
 *
 * The cursor only moves once every page of a pass has been read, because the
 * feed is not ordered by `updated_at` alone; a run that stops early keeps its
 * position and resumes in a new job. The stored cursor is one second older
 * than the newest row seen, so rows written within the same second are read
 * again instead of being skipped.
 */
final class ProductSyncJob
{
    public const CURSOR_OPTION = 'mowj_woo_cursor_products';

    public const STATE_OPTION = 'mowj_woo_products_run';

    public const STATS_OPTION = 'mowj_woo_products_last_run';

    private const LOCK_TRANSIENT = 'mowj_woo_products_lock';

    private const LOCK_TTL = 10 * MINUTE_IN_SECONDS;

    private const PAGE_SIZE = 100;

    private const TIME_BUDGET_SECONDS = 15;

    private const OVERLAP_SECONDS = 1;

    private const MAX_FAILURES = 3;

    public static function handle(): void
    {
        self::run(false);
    }

    /**
     * @return array<string, int> Counts for the pages processed by this call.
     */
    public static function run(bool $ignoreBudget = false): array
    {
        if (! Connection::isConnected()) {
            Logger::warning('sync', 'The product sync needs a connected shop.');

            return [];
        }

        if (! Scheduler::productsEnabled()) {
            Logger::debug('sync', 'The product sync is switched off.');

            return [];
        }

        if (! self::acquireLock()) {
            Logger::debug('sync', 'Another product sync is already running.');

            return [];
        }

        try {
            return self::process($ignoreBudget);
        } catch (ApiException $exception) {
            self::recordFailure($exception);

            return [];
        } finally {
            self::releaseLock();
        }
    }

    public static function inProgress(): bool
    {
        return self::state() !== null;
    }

    public static function cursor(): string
    {
        return (string) get_option(self::CURSOR_OPTION, '');
    }

    /**
     * Forgets the cursor and any interrupted run, so the next run reads everything.
     */
    public static function resetState(): void
    {
        delete_option(self::CURSOR_OPTION);
        delete_option(self::STATE_OPTION);
        delete_transient(self::LOCK_TRANSIENT);
    }

    /**
     * @return array<string, int>
     */
    private static function process(bool $ignoreBudget): array
    {
        $state = self::state();
        $syncer = new ProductSyncer();

        if ($state === null) {
            $state = [
                'cursor' => self::cursor(),
                'page' => 1,
                'max_updated_at' => null,
                'started_at' => current_time('mysql'),
                'counts' => ProductSyncer::emptyCounts(),
                'failures' => 0,
            ];

            Logger::info('sync', 'Product categories synced.', (new CategorySyncer())->sync());
        }

        $startedAt = microtime(true);

        while (true) {
            $entity = self::fetchPage($state);
            $rows = self::rows($entity);

            $state['counts'] = $syncer->syncBatch($rows, $state['counts']);
            $state['max_updated_at'] = self::newest($state['max_updated_at'], $rows);

            $currentPage = (int) ($entity['current_page'] ?? $state['page']);
            $lastPage = max(1, (int) ($entity['last_page'] ?? 1));

            if ($currentPage >= $lastPage) {
                self::finish($state);

                return $state['counts'];
            }

            $state['page'] = $currentPage + 1;

            if (! $ignoreBudget && (microtime(true) - $startedAt) >= self::TIME_BUDGET_SECONDS) {
                self::saveState($state);
                Scheduler::scheduleContinuation();

                Logger::info('sync', 'The product sync paused and continues in a new job.', [
                    'page' => $state['page'],
                    'last_page' => $lastPage,
                ]);

                return $state['counts'];
            }
        }
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function fetchPage(array $state): array
    {
        $query = [
            'page' => (int) $state['page'],
            'page_size' => self::PAGE_SIZE,
        ];

        $cursor = (string) ($state['cursor'] ?? '');

        if ($cursor !== '') {
            $query['updated_at'] = $cursor;
        }

        $response = Connection::client()->get('api/v1/products', $query);

        return is_array($response['entity'] ?? null) ? $response['entity'] : [];
    }

    /**
     * @param array<string, mixed> $entity
     * @return array<int, array<string, mixed>>
     */
    private static function rows(array $entity): array
    {
        if (is_array($entity['data'] ?? null)) {
            return array_values(array_filter($entity['data'], 'is_array'));
        }

        return array_values(array_filter($entity, 'is_array'));
    }

    /**
     * Mowj returns `updated_at` in its own format (ISO-8601 in production), so
     * rows are compared as timestamps rather than as strings.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private static function newest(?string $current, array $rows): ?string
    {
        $newest = $current;
        $newestTime = $newest === null ? null : self::timestamp($newest);

        foreach ($rows as $row) {
            $updatedAt = (string) ($row['updated_at'] ?? '');

            if ($updatedAt === '') {
                continue;
            }

            $time = self::timestamp($updatedAt);

            $isNewer = match (true) {
                $newest === null => true,
                $time !== null && $newestTime !== null => $time > $newestTime,
                default => strcmp($updatedAt, $newest) > 0,
            };

            if ($isNewer) {
                $newest = $updatedAt;
                $newestTime = $time;
            }
        }

        return $newest;
    }

    private static function timestamp(string $value): ?int
    {
        $time = strtotime($value);

        return $time === false ? null : $time;
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function finish(array $state): void
    {
        $newest = $state['max_updated_at'];

        if (is_string($newest) && $newest !== '') {
            $timestamp = strtotime($newest);
            $next = $timestamp === false
                ? $newest
                : gmdate('Y-m-d H:i:s', $timestamp - self::OVERLAP_SECONDS);

            update_option(self::CURSOR_OPTION, $next, false);
        }

        update_option(self::STATS_OPTION, [
            'started_at' => (string) $state['started_at'],
            'finished_at' => current_time('mysql'),
            'cursor' => self::cursor(),
            'counts' => $state['counts'],
        ], false);

        delete_option(self::STATE_OPTION);

        Logger::info('sync', 'The product sync finished.', [
            'counts' => $state['counts'],
            'cursor' => self::cursor(),
        ]);
    }

    private static function recordFailure(ApiException $exception): void
    {
        $state = self::state();
        $failures = (int) ($state['failures'] ?? 0) + 1;

        Logger::error('sync', 'The product feed could not be read.', [
            'status' => $exception->status(),
            'error' => $exception->getMessage(),
            'failures' => $failures,
        ]);

        if ($state === null) {
            return;
        }

        if ($failures >= self::MAX_FAILURES) {
            delete_option(self::STATE_OPTION);

            Logger::error('sync', 'The interrupted product sync was abandoned; the next run starts from the stored cursor.', [
                'failures' => $failures,
            ]);

            return;
        }

        $state['failures'] = $failures;
        self::saveState($state);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function state(): ?array
    {
        $state = get_option(self::STATE_OPTION);

        return is_array($state) && $state !== [] ? $state : null;
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function saveState(array $state): void
    {
        update_option(self::STATE_OPTION, $state, false);
    }

    private static function acquireLock(): bool
    {
        if (get_transient(self::LOCK_TRANSIENT)) {
            return false;
        }

        set_transient(self::LOCK_TRANSIENT, time(), self::LOCK_TTL);

        return true;
    }

    private static function releaseLock(): void
    {
        delete_transient(self::LOCK_TRANSIENT);
    }
}
