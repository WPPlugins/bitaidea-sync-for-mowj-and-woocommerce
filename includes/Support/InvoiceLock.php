<?php

declare(strict_types=1);

namespace MowjWoo\Support;

/** Connection-owned MySQL locks serialize invoice work without stale lock rows. */
final class InvoiceLock
{
    /** @var array<string, bool> */
    private static array $held = [];

    public static function acquire(int $orderId, string $scope = 'run'): bool
    {
        global $wpdb;

        $key = self::key($orderId, $scope);
        if (isset(self::$held[$key])) {
            return false;
        }

        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $key)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-owned advisory lock, keyed by site and order; lock results must never be cached.
        if ((string) $locked !== '1') {
            return false;
        }

        self::$held[$key] = true;

        return true;
    }

    public static function release(int $orderId, string $scope = 'run'): void
    {
        global $wpdb;

        $key = self::key($orderId, $scope);
        if (isset(self::$held[$key])) {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only this connection's site/order lock; no cached or persistent lock state.
            unset(self::$held[$key]);
        }
    }

    private static function key(int $orderId, string $scope): string
    {
        global $wpdb;

        return 'mowj_invoice_' . md5(DB_NAME . '|' . $wpdb->prefix . '|' . $orderId . '|' . $scope);
    }
}
