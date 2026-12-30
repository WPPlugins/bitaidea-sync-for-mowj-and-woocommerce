<?php

declare(strict_types=1);

namespace MowjWoo;

/**
 * PSR-4 autoloader for the plugin namespace, so the plugin can be installed
 * from a zip without running Composer.
 */
final class Autoloader
{
    private const PREFIX = 'MowjWoo\\';

    public static function register(): void
    {
        spl_autoload_register([self::class, 'autoload']);
    }

    public static function autoload(string $class): void
    {
        if (strncmp(self::PREFIX, $class, strlen(self::PREFIX)) !== 0) {
            return;
        }

        $relative = substr($class, strlen(self::PREFIX));
        $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';

        if (is_readable($file)) {
            require_once $file;
        }
    }
}
