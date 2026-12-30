<?php

declare(strict_types=1);

namespace MowjWoo\Support;

/**
 * Encrypts the Mowj access token before it is written to wp_options.
 *
 * The key is derived from the WordPress salts, so the stored value is useless
 * on its own. Rotating the salts makes the token unreadable, which the
 * connection screen reports as "reconnect required".
 */
final class Crypto
{
    private const METHOD = 'aes-256-gcm';

    private const IV_LENGTH = 12;

    private const TAG_LENGTH = 16;

    public static function available(): bool
    {
        return function_exists('openssl_encrypt')
            && in_array(self::METHOD, openssl_get_cipher_methods(), true);
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $cipher = openssl_encrypt($plain, self::METHOD, self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH);

        if ($cipher === false) {
            throw new \RuntimeException('Unable to encrypt the Mowj token.');
        }

        return base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $stored): ?string
    {
        $raw = base64_decode($stored, true);

        if ($raw === false || strlen($raw) <= self::IV_LENGTH + self::TAG_LENGTH) {
            return null;
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
        $cipher = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);

        $plain = openssl_decrypt($cipher, self::METHOD, self::key(), OPENSSL_RAW_DATA, $iv, $tag);

        return $plain === false ? null : $plain;
    }

    private static function key(): string
    {
        return hash('sha256', wp_salt('auth') . '|' . wp_salt('secure_auth'), true);
    }
}
