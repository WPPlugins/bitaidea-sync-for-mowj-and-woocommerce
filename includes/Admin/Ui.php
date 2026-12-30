<?php

declare(strict_types=1);

namespace MowjWoo\Admin;

/**
 * Shared admin UI pieces: the branded page header with screen tabs, and
 * localised labels for the raw machine values (log levels/channels, sync
 * counts, job outcomes) that the screens display.
 */
final class Ui
{
    /**
     * Branded header shown at the top of every plugin screen: Mowj logo,
     * screen title, one-line description and a tab for each screen.
     */
    public static function header(string $current, string $title): void
    {
        $tabs = [
            'dashboard' => [__('Dashboard', 'bitaidea-sync-for-mowj-and-woocommerce'), 'mowj-woo'],
            'connection' => [__('Connection', 'bitaidea-sync-for-mowj-and-woocommerce'), 'mowj-woo-connection'],
            'settings' => [__('Settings', 'bitaidea-sync-for-mowj-and-woocommerce'), 'mowj-woo-settings'],
            'failed-invoices' => [__('Failed invoices', 'bitaidea-sync-for-mowj-and-woocommerce'), 'mowj-woo-failed-invoices'],
            'logs' => [__('Logs', 'bitaidea-sync-for-mowj-and-woocommerce'), 'mowj-woo-logs'],
        ];
        ?>
        <div class="mowj-header">
            <div class="mowj-brand">
                <img class="mowj-logo" src="<?php echo esc_url(MOWJ_WOO_URL . 'assets/images/mowj-logo.png'); ?>" alt="<?php echo esc_attr__('Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>" width="44" height="44">
                <div class="mowj-titleblock">
                    <h1><?php echo esc_html($title); ?></h1>
                    <p><?php esc_html_e('Sync products, stock, people and invoices between WooCommerce and Mowj.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                </div>
            </div>
            <nav class="mowj-tabs" aria-label="<?php echo esc_attr__('Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'); ?>">
                <?php foreach ($tabs as $key => [$label, $page]) : ?>
                    <a class="mowj-tab" href="<?php echo esc_url(admin_url('admin.php?page=' . $page)); ?>"<?php echo $key === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
        <?php
    }

    /** Decode historical JSON escapes for display; callers must still escape HTML. */
    public static function logContext(string $context): string
    {
        $decoded = json_decode($context, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $context;
        }
        $formatted = wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($formatted) ? $formatted : $context;
    }

    public static function level(string $level): string
    {
        return match ($level) {
            'debug' => __('Debug', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'info' => __('Info', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'warning' => __('Warning', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'error' => __('Error', 'bitaidea-sync-for-mowj-and-woocommerce'),
            default => $level,
        };
    }

    public static function channel(string $channel): string
    {
        return match ($channel) {
            'api' => __('API', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'auth' => __('Authentication', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'sync' => __('Sync', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'settings' => __('Settings', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'queue' => __('Queue', 'bitaidea-sync-for-mowj-and-woocommerce'),
            default => $channel,
        };
    }

    public static function count(string $key): string
    {
        return match ($key) {
            'created' => __('Created', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'updated' => __('Updated', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'unchanged' => __('Unchanged', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'drafted' => __('Drafted', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'missing' => __('Missing', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'skipped' => __('Skipped', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'failed' => __('Failed', 'bitaidea-sync-for-mowj-and-woocommerce'),
            default => $key,
        };
    }

    public static function outcome(string $outcome): string
    {
        return match ($outcome) {
            'created' => __('Created', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'dry_run' => __('Dry run', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'skipped' => __('Skipped', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'failed' => __('Failed', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'deleted' => __('Deleted', 'bitaidea-sync-for-mowj-and-woocommerce'),
            default => $outcome,
        };
    }

    /**
     * Formats a stored `Y-m-d H:i:s` timestamp for display in the site
     * locale; unparseable values pass through unchanged. Persian locales
     * render the Jalali calendar (via ICU's Persian calendar when the
     * intl extension is available) with Persian digits.
     */
    public static function dateTime(string $value, string $format = 'Y-m-d H:i'): string
    {
        $timestamp = strtotime($value);

        if ($timestamp === false) {
            return $value;
        }

        // The admin UI language is the per-user locale, which may differ
        // from the site locale get_locale() returns.
        if (str_starts_with((string) get_user_locale(), 'fa') && class_exists(\IntlCalendar::class) && class_exists(\IntlDateFormatter::class)) {
            $pattern = strtr($format, [
                'Y' => 'yyyy',
                'm' => 'MM',
                'd' => 'dd',
                'H' => 'HH',
                'i' => 'mm',
                's' => 'ss',
            ]);
            $timezone = wp_timezone();
            $calendar = \IntlCalendar::createInstance($timezone, 'fa_IR@calendar=persian');

            if ($calendar !== null && $calendar->getType() === 'persian') {
                $formatter = new \IntlDateFormatter('fa_IR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $timezone, $calendar, $pattern);
                // Stored values are site-local wall-clock strings (the
                // date_i18n convention), so build the instant in the site
                // timezone rather than from the raw Unix timestamp.
                $out = $formatter->format(new \DateTimeImmutable((string) $value, $timezone));

                if (is_string($out) && $out !== '') {
                    return self::isolateLtr($out);
                }
            }
        }

        return self::isolateLtr(date_i18n($format, $timestamp));
    }

    /**
     * Datetimes are LTR material (yyyy-MM-dd HH:mm:ss) embedded in RTL
     * sentences; without isolation the bidi algorithm flips the date and
     * time halves. U+2066/U+2069 (LRI/PDI) isolate the run in place.
     */
    private static function isolateLtr(string $value): string
    {
        return $value === '' ? $value : "\u{2066}" . $value . "\u{2069}";
    }
}
