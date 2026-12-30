<?php

declare(strict_types=1);

namespace MowjWoo\Database;

/**
 * Owns the plugin's single table: the sync log.
 */
final class Schema
{
    public const VERSION = '1.0.0';

    private const VERSION_OPTION = 'mowj_woo_db_version';

    public static function install(): void
    {
        global $wpdb;

        $table = self::table();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            level varchar(10) NOT NULL,
            channel varchar(40) NOT NULL,
            message text NOT NULL,
            context longtext NULL,
            object_type varchar(40) NULL,
            object_id bigint(20) unsigned NULL,
            request_id varchar(40) NULL,
            PRIMARY KEY  (id),
            KEY level (level),
            KEY channel (channel),
            KEY created_at (created_at),
            KEY object (object_type, object_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::VERSION_OPTION, self::VERSION);
    }

    public static function maybe_upgrade(): void
    {
        if (get_option(self::VERSION_OPTION) !== self::VERSION) {
            self::install();
        }
    }

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'mowj_woo_logs';
    }
}
