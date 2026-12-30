<?php

declare(strict_types=1);

namespace MowjWoo\Queue;

use MowjWoo\Api\ApiException;
use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Sync\StockSyncer;

/**
 * Re-reads every Mowj product page and applies each row's stock to the
 * mapped WooCommerce product.
 *
 * There is deliberately no cursor: a stock change does not bump
 * `products.updated_at` in Mowj (see ADR 0004), so a pass that only read
 * rows newer than a cursor would miss exactly the changes it exists to
 * pick up. The cost is one page per 100 products per run, and the time
 * budget plus continuation keep each queue run bounded, like the product
 * pass.
 */
final class StockSyncJob
{
    public const STATE_OPTION = 'mowj_woo_stock_run';

    public const STATS_OPTION = 'mowj_woo_stock_last_run';

    private const LOCK_TRANSIENT = 'mowj_woo_stock_lock';

    private const LOCK_TTL = 10 * MINUTE_IN_SECONDS;

    private const PAGE_SIZE = 100;

    private const TIME_BUDGET_SECONDS = 15;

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
            Logger::warning('sync', 'The stock refresh needs a connected shop.');

            return [];
        }

        if (! Scheduler::stockEnabled()) {
            Logger::debug('sync', 'The stock refresh is switched off.');

            return [];
        }

        if (! self::acquireLock()) {
            Logger::debug('sync', 'Another stock refresh is already running.');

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

    /**
     * Forgets any interrupted run, so the next run reads from page one.
     */
    public static function resetState(): void
    {
        delete_option(self::STATE_OPTION);
        delete_transient(self::LOCK_TRANSIENT);
    }

    /**
     * @return array<string, int>
     */
    private static function process(bool $ignoreBudget): array
    {
        $state = self::state();
        $syncer = new StockSyncer();

        if ($state === null) {
            $state = [
                'page' => 1,
                'started_at' => current_time('mysql'),
                'counts' => StockSyncer::emptyCounts(),
                'failures' => 0,
            ];
        }

        $startedAt = microtime(true);

        while (true) {
            $entity = self::fetchPage($state);
            $rows = self::rows($entity);

            $state['counts'] = $syncer->syncBatch($rows, $state['counts']);

            $currentPage = (int) ($entity['current_page'] ?? $state['page']);
            $lastPage = max(1, (int) ($entity['last_page'] ?? 1));

            if ($currentPage >= $lastPage) {
                self::finish($state);

                return $state['counts'];
            }

            $state['page'] = $currentPage + 1;

            if (! $ignoreBudget && (microtime(true) - $startedAt) >= self::TIME_BUDGET_SECONDS) {
                self::saveState($state);
                Scheduler::scheduleStockContinuation();

                Logger::info('sync', 'The stock refresh paused and continues in a new job.', [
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
        // No `updated_at` parameter on purpose: the whole feed is re-read,
        // because stock changes do not move `updated_at` (ADR 0004).
        $response = Connection::client()->get('api/v1/products', [
            'page' => (int) $state['page'],
            'page_size' => self::PAGE_SIZE,
        ]);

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
     * @param array<string, mixed> $state
     */
    private static function finish(array $state): void
    {
        update_option(self::STATS_OPTION, [
            'started_at' => (string) $state['started_at'],
            'finished_at' => current_time('mysql'),
            'counts' => $state['counts'],
        ], false);

        delete_option(self::STATE_OPTION);

        Logger::info('sync', 'The stock refresh finished.', [
            'counts' => $state['counts'],
        ]);
    }

    private static function recordFailure(ApiException $exception): void
    {
        $state = self::state();
        $failures = (int) ($state['failures'] ?? 0) + 1;

        Logger::error('sync', 'The product feed could not be read for the stock refresh.', [
            'status' => $exception->status(),
            'error' => $exception->getMessage(),
            'failures' => $failures,
        ]);

        if ($state === null) {
            return;
        }

        if ($failures >= self::MAX_FAILURES) {
            delete_option(self::STATE_OPTION);

            Logger::error('sync', 'The interrupted stock refresh was abandoned; the next run starts from page one.', [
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
