<?php

declare(strict_types=1);

namespace MowjWoo\Logging;

use MowjWoo\Database\Schema;
use MowjWoo\Settings\Settings;

/**
 * Writes sync activity to the plugin's own table so it survives log rotation
 * and can be filtered per entity from the admin screen.
 */
final class Logger
{
    /** @var array<string, int> */
    public const LEVELS = ['debug' => 10, 'info' => 20, 'warning' => 30, 'error' => 40];

    /** @var array<int, string> */
    public const CHANNELS = ['api', 'auth', 'sync', 'settings', 'queue'];

    private const MAX_CONTEXT_BYTES = 8192;

    /** @var array<int, string> */
    private const REDACTED_KEYS = [
        'token',
        'access_token',
        'support_token',
        'authorization',
        'password',
        'verification_code',
        'secret',
    ];

    private static ?string $requestId = null;

    private const CACHE_GROUP = 'mowj_woo_log_queries';

    /** @var array<string, array<string, bool>> Request-local keys by site table prefix. */
    private static array $queryCacheKeys = [];

    /**
     * @param array<string, mixed> $context
     */
    public static function debug(string $channel, string $message, array $context = [], ?string $objectType = null, ?int $objectId = null): void
    {
        self::log('debug', $channel, $message, $context, $objectType, $objectId);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function info(string $channel, string $message, array $context = [], ?string $objectType = null, ?int $objectId = null): void
    {
        self::log('info', $channel, $message, $context, $objectType, $objectId);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function warning(string $channel, string $message, array $context = [], ?string $objectType = null, ?int $objectId = null): void
    {
        self::log('warning', $channel, $message, $context, $objectType, $objectId);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function error(string $channel, string $message, array $context = [], ?string $objectType = null, ?int $objectId = null): void
    {
        self::log('error', $channel, $message, $context, $objectType, $objectId);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function log(string $level, string $channel, string $message, array $context = [], ?string $objectType = null, ?int $objectId = null): void
    {
        if (! self::shouldLog($level)) {
            return;
        }

        global $wpdb;

        $inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- WordPress has no insert API for this plugin-owned log table.
            Schema::table(),
            [
                'created_at' => current_time('mysql'),
                'level' => $level,
                'channel' => $channel,
                'message' => $message,
                'context' => self::encodeContext($context),
                'object_type' => $objectType,
                'object_id' => $objectId,
                'request_id' => self::requestId(),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s']
        );

        if ($inserted !== false) {
            self::invalidateQueryCache();
        }
    }

    /**
     * @param array{level?: string, channel?: string, search?: string} $filters
     * @return array{items: array<int, array<string, mixed>>, total: int, pages: int, page: int}
     */
    public static function query(array $filters = [], int $page = 1, int $perPage = 50): array
    {
        global $wpdb;

        $table = Schema::table();
        // Each fragment below is a static clause run through prepare();
        // no user input reaches the SQL text itself.
        $where = ['1=1'];

        if (! empty($filters['level']) && array_key_exists($filters['level'], self::LEVELS)) {
            $where[] = $wpdb->prepare('level = %s', (string) $filters['level']);
        }

        if (! empty($filters['channel'])) {
            $where[] = $wpdb->prepare('channel = %s', (string) $filters['channel']);
        }

        if (! empty($filters['search'])) {
            $like = '%' . $wpdb->esc_like((string) $filters['search']) . '%';
            $where[] = $wpdb->prepare('(message LIKE %s OR context LIKE %s)', $like, $like);
        }

        $whereSql = implode(' AND ', $where);
        $perPage = max(1, min(200, $perPage));
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;

        // Never retain log data in a persistent object cache between requests.
        wp_cache_add_non_persistent_groups([self::CACHE_GROUP]);
        $cacheKey = md5($table . '|' . $whereSql . '|' . $page . '|' . $perPage);
        $cached = wp_cache_get($cacheKey, self::CACHE_GROUP, false, $found);

        if ($found && is_array($cached)) {
            return $cached;
        }

        $total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Prepared aggregate over the plugin-owned table; no WordPress query API exists.
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE ' . $whereSql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $whereSql holds only prepare()d static fragments, table via %i
                $table
            )
        );

        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Prepared paginated read of the plugin-owned table, cached for this request.
            $wpdb->prepare(
                'SELECT * FROM %i WHERE ' . $whereSql . ' ORDER BY id DESC LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $whereSql holds only prepare()d static fragments, table via %i
                $table,
                $perPage,
                $offset
            ),
            ARRAY_A
        );

        $result = [
            'items' => is_array($rows) ? $rows : [],
            'total' => $total,
            'pages' => (int) max(1, ceil($total / $perPage)),
            'page' => $page,
        ];

        wp_cache_set($cacheKey, $result, self::CACHE_GROUP);
        self::$queryCacheKeys[$wpdb->prefix][$cacheKey] = true;

        return $result;
    }

    public static function clear(): int
    {
        global $wpdb;

        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i', Schema::table())); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom-table deletion has no WordPress API; all request-cached reads are invalidated below.
        self::invalidateQueryCache();

        return (int) $deleted;
    }

    public static function prune(int $days): int
    {
        global $wpdb;

        $cutoff = wp_date('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));

        $deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention deletion is scoped to the plugin-owned table; cached reads are invalidated below.
            $wpdb->prepare('DELETE FROM %i WHERE created_at < %s', Schema::table(), $cutoff)
        );
        self::invalidateQueryCache();

        return (int) $deleted;
    }

    private static function invalidateQueryCache(): void
    {
        global $wpdb;

        foreach (self::$queryCacheKeys[$wpdb->prefix] ?? [] as $cacheKey => $unused) {
            wp_cache_delete($cacheKey, self::CACHE_GROUP);
        }

        unset(self::$queryCacheKeys[$wpdb->prefix]);
    }

    public static function runMaintenance(): void
    {
        $deleted = self::prune((int) Settings::get('log_retention_days', 30));

        if ($deleted > 0) {
            self::info('queue', sprintf('Removed %d log entries older than the retention period.', $deleted));
        }
    }

    public static function requestId(): string
    {
        return self::$requestId ??= wp_generate_uuid4();
    }

    private static function shouldLog(string $level): bool
    {
        $minimum = (string) Settings::get('log_level', 'info');

        return (self::LEVELS[$level] ?? 0) >= (self::LEVELS[$minimum] ?? self::LEVELS['info']);
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function encodeContext(array $context): ?string
    {
        if ($context === []) {
            return null;
        }

        $json = wp_json_encode(self::redact($context));

        if (! is_string($json)) {
            return null;
        }

        if (strlen($json) > self::MAX_CONTEXT_BYTES) {
            $json = wp_json_encode([
                '_truncated' => true,
                'preview' => substr($json, 0, self::MAX_CONTEXT_BYTES),
            ]);
        }

        return is_string($json) ? $json : null;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function redact(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_array($value)) {
                $context[$key] = self::redact($value);

                continue;
            }

            if (is_string($key) && in_array(strtolower($key), self::REDACTED_KEYS, true)) {
                $context[$key] = '***';
            }
        }

        return $context;
    }
}
