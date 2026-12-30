<?php

declare(strict_types=1);

namespace MowjWoo\Admin;

/**
 * Registers the plugin's admin screens and their assets.
 */
final class AdminMenu
{
    public function register(): void
    {
        (new ConnectPage())->register();
        (new SettingsPage())->register();
        (new LogsPage())->register();
        (new FailedInvoicesPage())->register();

        add_action('admin_menu', [$this, 'addMenu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_filter('plugin_action_links_' . plugin_basename(MOWJ_WOO_FILE), [$this, 'pluginActionLinks']);
    }

    /**
     * @param array<int, string> $links
     * @return array<int, string>
     */
    public function pluginActionLinks(array $links): array
    {
        $settings = sprintf(
            '<a href="%1$s">%2$s</a>',
            esc_url(admin_url('admin.php?page=mowj-woo-settings')),
            esc_html__('Settings', 'bitaidea-sync-for-mowj-and-woocommerce')
        );

        array_unshift($links, $settings);

        return $links;
    }

    private function menuIcon(): string
    {
        $file = MOWJ_WOO_PATH . 'assets/images/mowj-logo.png';
        $svg = is_readable($file) ? file_get_contents($file) : false;

        if (is_string($svg) && $svg !== '') {
            return 'data:image/png;base64,' . base64_encode($svg);
        }

        return 'dashicons-randomize';
    }

    public function addMenu(): void
    {
        add_menu_page(
            __('Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'),
            __('Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'manage_options',
            'mowj-woo',
            [new DashboardPage(), 'render'],
            $this->menuIcon(),
            56
        );

        add_submenu_page(
            'mowj-woo',
            __('Dashboard', 'bitaidea-sync-for-mowj-and-woocommerce'),
            __('Dashboard', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'manage_options',
            'mowj-woo',
            [new DashboardPage(), 'render']
        );

        add_submenu_page(
            'mowj-woo',
            __('Connection', 'bitaidea-sync-for-mowj-and-woocommerce'),
            __('Connection', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'manage_options',
            'mowj-woo-connection',
            [new ConnectPage(), 'render']
        );

        add_submenu_page(
            'mowj-woo',
            __('Settings', 'bitaidea-sync-for-mowj-and-woocommerce'),
            __('Settings', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'manage_options',
            'mowj-woo-settings',
            [new SettingsPage(), 'render']
        );

        add_submenu_page(
            'mowj-woo',
            __('Failed invoices', 'bitaidea-sync-for-mowj-and-woocommerce'),
            __('Failed invoices', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'manage_options',
            'mowj-woo-failed-invoices',
            [new FailedInvoicesPage(), 'render']
        );

        add_submenu_page(
            'mowj-woo',
            __('Logs', 'bitaidea-sync-for-mowj-and-woocommerce'),
            __('Logs', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'manage_options',
            'mowj-woo-logs',
            [new LogsPage(), 'render']
        );
    }

    public function enqueueAssets(string $hookSuffix): void
    {
        if (! str_contains($hookSuffix, 'mowj-woo')) {
            return;
        }

        wp_enqueue_style('mowj-woo-admin', MOWJ_WOO_URL . 'assets/css/admin.css', [], MOWJ_WOO_VERSION);
        wp_enqueue_script('mowj-woo-admin', MOWJ_WOO_URL . 'assets/js/admin.js', [], MOWJ_WOO_VERSION, true);

        wp_localize_script('mowj-woo-admin', 'mowjWoo', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('mowj_woo_admin'),
            'i18n' => [
                'working' => __('Working…', 'bitaidea-sync-for-mowj-and-woocommerce'),
                'failed' => __('The request failed. Check the Mowj logs for details.', 'bitaidea-sync-for-mowj-and-woocommerce'),
                /* translators: %s: mobile number */
                'codeSent' => __('We sent a verification code by SMS to %s.', 'bitaidea-sync-for-mowj-and-woocommerce'),
            ],
        ]);
    }
}
