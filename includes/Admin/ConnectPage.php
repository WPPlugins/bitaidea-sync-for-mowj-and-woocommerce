<?php

declare(strict_types=1);

namespace MowjWoo\Admin;

use MowjWoo\Api\ApiException;
use MowjWoo\Api\Endpoints;
use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Support\Mobile;
use Throwable;

/**
 * The connect wizard: sign in with a Mowj mobile number, confirm the SMS code,
 * then pick the shop this store syncs with.
 */
final class ConnectPage
{
    private const PENDING_TRANSIENT = 'mowj_woo_pending_login';

    public function register(): void
    {
        add_action('wp_ajax_mowj_woo_send_otp', [$this, 'ajaxSendOtp']);
        add_action('wp_ajax_mowj_woo_verify_otp', [$this, 'ajaxVerifyOtp']);
        add_action('wp_ajax_mowj_woo_select_shop', [$this, 'ajaxSelectShop']);
        add_action('wp_ajax_mowj_woo_test_connection', [$this, 'ajaxTestConnection']);
        add_action('wp_ajax_mowj_woo_disconnect', [$this, 'ajaxDisconnect']);
    }

    private static bool $rendered = false;

    public function render(): void
    {
        // The connection slug is registered for both the top-level menu and
        // its first submenu item, so WordPress can invoke this callback
        // twice in one request; render the screen only once.
        if (self::$rendered) {
            return;
        }

        self::$rendered = true;

        $connected = Connection::isConnected();
        $hasToken = Connection::hasToken();
        $user = Connection::user();
        $missing = Connection::missingPermissions();
        $pending = get_transient($this->pendingKey());
        $pending = is_array($pending) ? $pending : null;
        ?>
        <div class="wrap mowj-woo">
            <?php Ui::header('connection', __('Mowj connection', 'bitaidea-sync-for-mowj-and-woocommerce')); ?>
            <div id="mowj-woo-notice" class="notice" hidden></div>

            <?php if ($connected) : ?>
                <div class="mowj-card">
                    <h2><?php esc_html_e('Connected', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                    <table class="widefat striped mowj-details">
                        <tbody>
                            <tr>
                                <th><?php esc_html_e('Mowj address', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                                <td><?php echo esc_html(Connection::baseUrl()); ?></td>
                            </tr>
                            <tr>
                                <th><?php esc_html_e('Shop', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                                <td><?php echo esc_html(sprintf('%s (#%d)', Connection::shopName(), (int) Connection::shopId())); ?></td>
                            </tr>
                            <tr>
                                <th><?php esc_html_e('Account', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                                <td><?php echo esc_html(trim(($user['name'] ?? '') . ' ' . ($user['family'] ?? '')) . ' — ' . ($user['mobile'] ?? '')); ?></td>
                            </tr>
                            <tr>
                                <th><?php esc_html_e('Connected at', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></th>
                                <td><?php echo esc_html(Ui::dateTime(Connection::connectedAt(), 'Y-m-d H:i:s')); ?></td>
                            </tr>
                        </tbody>
                    </table>

                    <?php if ($missing !== []) : ?>
                        <div class="notice notice-warning inline">
                            <p><?php esc_html_e('This Mowj user is missing permissions the sync will need:', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                            <p><code><?php echo esc_html(implode(', ', $missing)); ?></code></p>
                        </div>
                    <?php endif; ?>

                    <p class="submit">
                        <button type="button" class="button button-primary" id="mowj-woo-test"><?php esc_html_e('Test connection', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
                        <button type="button" class="button button-link-delete" id="mowj-woo-disconnect"><?php esc_html_e('Disconnect', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
                    </p>
                </div>
            <?php elseif ($hasToken) : ?>
                <div class="mowj-card">
                    <h2><?php esc_html_e('Choose a shop', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                    <p><?php esc_html_e('This account can access more than one shop. Pick the one this store should sync with.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                    <select id="mowj-woo-shop">
                        <?php foreach (Connection::shops() as $shop) : ?>
                            <option value="<?php echo esc_attr((string) ($shop['id'] ?? '')); ?>">
                                <?php echo esc_html((string) ($shop['name'] ?? '')); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="submit">
                        <button type="button" class="button button-primary" id="mowj-woo-select-shop"><?php esc_html_e('Use this shop', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
                        <button type="button" class="button button-link-delete" id="mowj-woo-disconnect"><?php esc_html_e('Cancel', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
                    </p>
                </div>
            <?php else : ?>
                <div class="mowj-card">
                    <h2><?php esc_html_e('Connect to Mowj', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                    <p><?php esc_html_e('Sign in with the mobile number of a Mowj user who can access the shop. Mowj sends a verification code by SMS.', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></p>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="mowj-woo-base-url"><?php esc_html_e('Mowj address', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                            <td><input type="url" id="mowj-woo-base-url" class="regular-text" value="<?php echo esc_attr(Connection::baseUrl()); ?>"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="mowj-woo-mobile"><?php esc_html_e('Mobile number', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                            <td><input type="tel" id="mowj-woo-mobile" class="regular-text" autocomplete="tel" placeholder="09120000000"></td>
                        </tr>
                    </table>
                    <p class="submit">
                        <button type="button" class="button button-primary" id="mowj-woo-send-otp"><?php esc_html_e('Send verification code', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
                    </p>
                </div>

                <div class="mowj-card" id="mowj-woo-verify-step" <?php echo $pending === null ? 'hidden' : ''; ?>>
                    <h2><?php esc_html_e('Enter the code', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></h2>
                    <p id="mowj-woo-verify-hint">
                        <?php
                        if ($pending !== null) {
                            echo esc_html(sprintf(
                                /* translators: %s: mobile number */
                                __('We sent a verification code by SMS to %s.', 'bitaidea-sync-for-mowj-and-woocommerce'),
                                (string) ($pending['mobile'] ?? '')
                            ));
                        }
                        ?>
                    </p>
                    <input type="hidden" id="mowj-woo-verify-mobile" value="<?php echo esc_attr((string) ($pending['mobile'] ?? '')); ?>">
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="mowj-woo-code"><?php esc_html_e('Verification code', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></label></th>
                            <td><input type="text" id="mowj-woo-code" class="regular-text" inputmode="numeric" autocomplete="one-time-code"></td>
                        </tr>
                    </table>
                    <p class="submit">
                        <button type="button" class="button button-primary" id="mowj-woo-verify-otp"><?php esc_html_e('Verify and connect', 'bitaidea-sync-for-mowj-and-woocommerce'); ?></button>
                    </p>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    public function ajaxSendOtp(): void
    {
        check_ajax_referer('mowj_woo_admin', 'nonce');
        $this->guard();

        try {
            $baseUrl = Connection::sanitizeBaseUrl(sanitize_text_field(wp_unslash($_POST['base_url'] ?? '')));
            $mobile = Mobile::normalize(sanitize_text_field(wp_unslash($_POST['mobile'] ?? '')));

            if ($mobile === '') {
                $this->fail(__('Enter a valid mobile number.', 'bitaidea-sync-for-mowj-and-woocommerce'));
            }

            $result = Endpoints::sendOtp($baseUrl, $mobile);
            Connection::setBaseUrl($baseUrl);

            if (! empty($result['token'])) {
                $this->storeSession($result['token'], [], $result['shops'] ?? [], []);

                wp_send_json_success(['step' => $this->nextStep()]);
            }

            set_transient(
                $this->pendingKey(),
                ['base_url' => $baseUrl, 'mobile' => $mobile],
                10 * MINUTE_IN_SECONDS
            );

            wp_send_json_success([
                'step' => 'verify',
                'mobile' => $mobile,
                'is_registered' => (bool) ($result['is_registered'] ?? false),
            ]);
        } catch (ApiException $exception) {
            $this->fail($exception->getMessage(), $exception);
        } catch (Throwable $exception) {
            $this->fail($exception->getMessage(), $exception);
        }
    }

    public function ajaxVerifyOtp(): void
    {
        check_ajax_referer('mowj_woo_admin', 'nonce');
        $this->guard();

        $pending = get_transient($this->pendingKey());
        $pending = is_array($pending) ? $pending : [];

        $mobile = Mobile::normalize(sanitize_text_field(wp_unslash($_POST['mobile'] ?? ($pending['mobile'] ?? ''))));
        $code = preg_replace('/\D+/', '', sanitize_text_field(wp_unslash($_POST['code'] ?? ''))) ?? '';
        $baseUrl = (string) ($pending['base_url'] ?? Connection::baseUrl());

        if ($mobile === '' || $code === '') {
            $this->fail(__('Enter the mobile number and the verification code.', 'bitaidea-sync-for-mowj-and-woocommerce'));
        }

        try {
            $result = Endpoints::verifyOtp($baseUrl, $mobile, $code);

            $this->storeSession($result['token'], $result['user'], $result['shops'], $result['permissions']);
            delete_transient($this->pendingKey());

            wp_send_json_success(['step' => $this->nextStep()]);
        } catch (ApiException $exception) {
            $this->fail($exception->getMessage(), $exception);
        } catch (Throwable $exception) {
            $this->fail($exception->getMessage(), $exception);
        }
    }

    public function ajaxSelectShop(): void
    {
        check_ajax_referer('mowj_woo_admin', 'nonce');
        $this->guard();

        try {
            Connection::selectShop((int) sanitize_text_field(wp_unslash($_POST['shop_id'] ?? '')));

            wp_send_json_success(['step' => 'done']);
        } catch (Throwable $exception) {
            $this->fail($exception->getMessage(), $exception);
        }
    }

    public function ajaxTestConnection(): void
    {
        check_ajax_referer('mowj_woo_admin', 'nonce');
        $this->guard();

        $result = Connection::test();

        if (! $result['ok']) {
            wp_send_json_error(['message' => $result['message']], 400);
        }

        wp_send_json_success(['message' => $result['message']]);
    }

    public function ajaxDisconnect(): void
    {
        check_ajax_referer('mowj_woo_admin', 'nonce');
        $this->guard();

        Connection::disconnect();
        delete_transient($this->pendingKey());

        wp_send_json_success(['step' => 'login']);
    }

    /**
     * @param array<string, mixed>            $user
     * @param array<int, array<string, mixed>> $shops
     * @param array<int, string>              $permissions
     */
    private function storeSession(string $token, array $user, array $shops, array $permissions): void
    {
        Connection::storeToken($token, $user, $shops, $permissions);

        if ($user === [] || $shops === []) {
            try {
                $endpoints = Connection::endpoints();
                $user = $user !== [] ? $user : $endpoints->currentUser();
                $shops = $shops !== [] ? $shops : $endpoints->shops();

                Connection::storeToken($token, $user, $shops, $permissions);
            } catch (ApiException $exception) {
                Logger::warning('auth', 'The Mowj profile could not be loaded after signing in.', [
                    'status' => $exception->status(),
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $shops = Connection::shops();

        if (count($shops) === 1) {
            Connection::selectShop((int) ($shops[0]['id'] ?? 0));
        }

        Logger::info('auth', 'Mowj account connected.', [
            'shop_count' => count($shops),
            'user_id' => (int) (Connection::user()['id'] ?? 0),
        ]);
    }

    private function nextStep(): string
    {
        if (Connection::isConnected()) {
            return 'done';
        }

        return Connection::hasToken() ? 'shop' : 'verify';
    }

    private function pendingKey(): string
    {
        return self::PENDING_TRANSIENT . '_' . get_current_user_id();
    }

    private function guard(): void
    {
        if (! current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You are not allowed to manage the Mowj connection.', 'bitaidea-sync-for-mowj-and-woocommerce')], 403);
        }
    }

    private function fail(string $message, ?Throwable $exception = null): void
    {
        if ($exception !== null && ! $exception instanceof ApiException) {
            Logger::error('auth', 'The connect wizard failed.', ['error' => $exception->getMessage()]);
        }

        wp_send_json_error(['message' => $message], 400);
    }
}
