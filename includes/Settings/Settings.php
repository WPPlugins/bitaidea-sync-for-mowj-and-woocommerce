<?php

declare(strict_types=1);

namespace MowjWoo\Settings;

use MowjWoo\Logging\Logger;

/**
 * Plugin options. `update()` always writes a complete, sanitised set, so the
 * settings form must be submitted in full.
 */
final class Settings
{
    public const OPTION = 'mowj_woo_settings';

    /**
     * Allowed sync directions per entity.
     */
    public const DIRECTIONS = [
        'products' => ['off', 'mowj_to_wp', 'wp_to_mowj', 'both'],
        'stock' => ['off', 'mowj_to_wp'],
        'people' => ['off', 'wp_to_mowj'],
        'invoices' => ['off', 'wp_to_mowj'],
    ];

    private const REFUND_MODES = ['return_invoice', 'delete_invoice'];

    /**
     * How a WordPress → Mowj write is handled: sent, or only logged.
     */
    public const WRITE_MODES = ['live', 'dry_run'];

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'products_direction' => 'mowj_to_wp',
            'stock_direction' => 'mowj_to_wp',
            // Writes to Mowj stay off until they have been reviewed.
            'people_direction' => 'off',
            'invoices_direction' => 'off',
            'products_interval' => 15,
            'stock_interval' => 30,
            'people_interval' => 30,
            'write_mode' => 'dry_run',
            'publish_only_store_channel' => true,
            'sync_images' => true,
            'default_person_id' => 0,
            'refund_mode' => 'return_invoice',
            'log_level' => 'info',
            'log_retention_days' => 30,
            'request_timeout' => 30,
            'delete_data_on_uninstall' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $stored = get_option(self::OPTION, []);

        $settings = array_merge(self::defaults(), is_array($stored) ? $stored : []);
        // Preserve previously enabled outbound writes without retaining imports.
        if ($settings['people_direction'] === 'both') {
            $settings['people_direction'] = 'wp_to_mowj';
        } elseif ($settings['people_direction'] !== 'wp_to_mowj') {
            $settings['people_direction'] = 'off';
        }

        return $settings;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();

        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> The sanitised settings that were saved.
     */
    public static function update(array $input): array
    {
        $clean = self::sanitize($input);
        update_option(self::OPTION, $clean, true);

        return $clean;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function sanitize(array $input): array
    {
        $clean = self::defaults();

        foreach (self::DIRECTIONS as $entity => $allowed) {
            $key = $entity . '_direction';
            $value = (string) ($input[$key] ?? $clean[$key]);
            $clean[$key] = in_array($value, $allowed, true) ? $value : $clean[$key];
        }

        $clean['products_interval'] = self::clamp((int) ($input['products_interval'] ?? $clean['products_interval']), 5, 1440);
        $clean['stock_interval'] = self::clamp((int) ($input['stock_interval'] ?? $clean['stock_interval']), 5, 1440);
        $clean['people_interval'] = self::clamp((int) ($input['people_interval'] ?? $clean['people_interval']), 5, 1440);
        $clean['publish_only_store_channel'] = ! empty($input['publish_only_store_channel']);
        $clean['sync_images'] = ! empty($input['sync_images']);
        $clean['default_person_id'] = absint($input['default_person_id'] ?? 0);

        $refundMode = (string) ($input['refund_mode'] ?? $clean['refund_mode']);
        $clean['refund_mode'] = in_array($refundMode, self::REFUND_MODES, true) ? $refundMode : $clean['refund_mode'];

        $writeMode = (string) ($input['write_mode'] ?? $clean['write_mode']);
        $clean['write_mode'] = in_array($writeMode, self::WRITE_MODES, true) ? $writeMode : $clean['write_mode'];

        $logLevel = (string) ($input['log_level'] ?? $clean['log_level']);
        $clean['log_level'] = array_key_exists($logLevel, Logger::LEVELS) ? $logLevel : $clean['log_level'];

        $clean['log_retention_days'] = self::clamp((int) ($input['log_retention_days'] ?? $clean['log_retention_days']), 1, 365);
        $clean['request_timeout'] = self::clamp((int) ($input['request_timeout'] ?? $clean['request_timeout']), 5, 120);
        $clean['delete_data_on_uninstall'] = ! empty($input['delete_data_on_uninstall']);

        return $clean;
    }

    /**
     * @return array<int, string>
     */
    public static function refundModes(): array
    {
        return self::REFUND_MODES;
    }

    /**
     * True while every WordPress → Mowj write must be logged instead of sent.
     */
    public static function writesAreDryRun(): bool
    {
        return (string) self::get('write_mode', 'dry_run') === 'dry_run';
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
