<?php

declare(strict_types=1);

namespace MowjWoo\Auth;

use InvalidArgumentException;
use MowjWoo\Api\ApiException;
use MowjWoo\Api\Client;
use MowjWoo\Api\Endpoints;
use MowjWoo\Logging\Logger;
use MowjWoo\Settings\Settings;
use MowjWoo\Support\Crypto;
use RuntimeException;

/**
 * Stores and exposes the link between this site and one Mowj shop.
 *
 * The token is written encrypted; the shop is only considered connected once
 * the owner has picked one of the shops the account can access.
 */
final class Connection
{
    public const OPTION = 'mowj_woo_connection';

    public const DEFAULT_BASE_URL = 'https://api.mowjapp.ir';

    /**
     * Permissions the sync jobs will need. Missing ones are reported on the
     * connection screen so they can be granted before the first sync runs.
     */
    private const REQUIRED_PERMISSIONS = [
        'view-product',
        'add-product',
        'update-product',
        'view-people',
        'add-people',
        'update-people',
        'view-invoice-sell',
        'add-invoice-sell',
        'delete-invoice-sell',
        'view-units',
    ];

    private static ?array $cache = null;

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        if (self::$cache === null) {
            $stored = get_option(self::OPTION, []);
            self::$cache = is_array($stored) ? $stored : [];
        }

        return self::$cache;
    }

    public static function baseUrl(): string
    {
        $url = (string) (self::all()['base_url'] ?? '');

        return $url !== '' ? $url : self::DEFAULT_BASE_URL;
    }

    public static function setBaseUrl(string $url): void
    {
        $data = self::all();
        $data['base_url'] = self::sanitizeBaseUrl($url);
        self::persist($data);
    }

    /**
     * @throws InvalidArgumentException When the value is not a full https URL (loopback http is allowed for a local stub).
     */
    public static function sanitizeBaseUrl(string $url): string
    {
        $url = untrailingslashit(trim($url));
        $parts = wp_parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $loopbackHosts = ['127.0.0.1', 'localhost', '::1'];

        // The access token travels as a bearer header, so a plain http address
        // would put it on the wire in clear text — except on loopback, where
        // the request never leaves this machine (the local stub server).
        $allowed = $scheme === 'https'
            || ($scheme === 'http' && in_array($host, $loopbackHosts, true));

        if (! is_array($parts) || ! $allowed || $host === '') {
            throw new InvalidArgumentException(
                __('The Mowj address must be a full https URL, for example https://api.mowjapp.ir', 'bitaidea-sync-for-mowj-and-woocommerce') // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, never output directly
            );
        }

        return esc_url_raw($url);
    }

    public static function token(): ?string
    {
        $stored = (string) (self::all()['token'] ?? '');

        return $stored === '' ? null : Crypto::decrypt($stored);
    }

    public static function hasToken(): bool
    {
        return self::token() !== null;
    }

    public static function shopId(): ?int
    {
        $id = (int) (self::all()['shop_id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    public static function isConnected(): bool
    {
        return self::hasToken() && self::shopId() !== null;
    }

    /**
     * @return array<int, array{id: int, name: string, role: string}>
     */
    public static function shops(): array
    {
        $shops = self::all()['shops'] ?? [];

        return is_array($shops) ? $shops : [];
    }

    public static function shopName(): string
    {
        return (string) (self::all()['shop_name'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    public static function user(): array
    {
        $user = self::all()['user'] ?? [];

        return is_array($user) ? $user : [];
    }

    /**
     * @return array<int, string>
     */
    public static function permissions(): array
    {
        $permissions = self::all()['permissions'] ?? [];

        return is_array($permissions) ? $permissions : [];
    }

    public static function connectedAt(): string
    {
        return (string) (self::all()['connected_at'] ?? '');
    }

    /**
     * @param array<string, mixed>            $user
     * @param array<int, array<string, mixed>> $shops
     * @param array<int, string>              $permissions
     */
    public static function storeToken(string $token, array $user, array $shops, array $permissions): void
    {
        if (! Crypto::available()) {
            throw new RuntimeException('OpenSSL is required to store the Mowj token securely.');
        }

        $data = self::all();
        $data['token'] = Crypto::encrypt($token);
        $data['user'] = [
            'id' => (int) ($user['id'] ?? 0),
            'name' => (string) ($user['name'] ?? ''),
            'family' => (string) ($user['family'] ?? ''),
            'mobile' => (string) ($user['mobile'] ?? ''),
        ];
        $data['shops'] = array_values(array_map(
            static fn (array $shop): array => [
                'id' => (int) ($shop['id'] ?? 0),
                'name' => (string) ($shop['name'] ?? ''),
                'role' => (string) ($shop['role'] ?? ''),
            ],
            array_filter($shops, 'is_array')
        ));
        $data['permissions'] = array_values(array_map('strval', $permissions));

        unset($data['shop_id'], $data['shop_name'], $data['connected_at']);

        self::persist($data);
    }

    /**
     * @throws InvalidArgumentException When the shop is not one of the stored shops.
     */
    public static function selectShop(int $shopId): void
    {
        $match = null;

        foreach (self::shops() as $shop) {
            if ((int) ($shop['id'] ?? 0) === $shopId) {
                $match = $shop;
                break;
            }
        }

        if ($match === null) {
            throw new InvalidArgumentException('That shop is not available for this account.');
        }

        $data = self::all();
        $data['shop_id'] = $shopId;
        $data['shop_name'] = (string) ($match['name'] ?? '');
        $data['connected_at'] = current_time('mysql');

        self::persist($data);
    }

    public static function client(): Client
    {
        return new Client(
            self::baseUrl(),
            self::token(),
            self::shopId(),
            (int) Settings::get('request_timeout', 30)
        );
    }

    public static function endpoints(): Endpoints
    {
        return new Endpoints(self::client());
    }

    /**
     * @return array{ok: bool, message: string, status: int, user?: array<string, mixed>}
     */
    public static function test(): array
    {
        try {
            $user = self::endpoints()->currentUser();
        } catch (ApiException $exception) {
            return [
                'ok' => false,
                'message' => $exception->getMessage(),
                'status' => $exception->status(),
            ];
        }

        return [
            'ok' => true,
            'message' => __('Mowj answered and the token is valid.', 'bitaidea-sync-for-mowj-and-woocommerce'),
            'status' => 200,
            'user' => $user,
        ];
    }

    /**
     * Revokes the token on Mowj when possible, then forgets it locally.
     */
    public static function disconnect(): void
    {
        if (self::hasToken()) {
            try {
                self::endpoints()->logout();
            } catch (ApiException $exception) {
                Logger::warning('auth', 'The Mowj token could not be revoked.', [
                    'status' => $exception->status(),
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $data = self::all();
        unset(
            $data['token'],
            $data['user'],
            $data['shops'],
            $data['permissions'],
            $data['shop_id'],
            $data['shop_name'],
            $data['connected_at']
        );

        self::persist($data);
    }

    /**
     * @return array<int, string>
     */
    public static function missingPermissions(): array
    {
        return array_values(array_diff(self::REQUIRED_PERMISSIONS, self::permissions()));
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function persist(array $data): void
    {
        self::$cache = $data;
        update_option(self::OPTION, $data, false);
    }
}
