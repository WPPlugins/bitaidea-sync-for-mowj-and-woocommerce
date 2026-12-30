<?php

declare(strict_types=1);

namespace MowjWoo\Sync;

use MowjWoo\Api\ApiException;
use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Queue\Scheduler;
use MowjWoo\Settings\Settings;
use MowjWoo\Support\Mobile;
use WP_User;

/**
 * Exports WordPress customers to Mowj behind direction and live-write gates.
 * Remote people feeds never create, update, or authenticate WordPress users.
 * Existing person mappings remain scoped to the connected shop.
 */
final class PeopleSyncer
{
    public const META_PERSON = '_mowj_person_id';

    public const META_SHOP = '_mowj_shop_id';

    public const META_MOBILE = '_mowj_mobile';

    private const TYPE_NATURAL = 1;

    /**
     * @return array<string, int>
     */
    public static function emptyCounts(): array
    {
        return [
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, int>               $counts
     * @return array<string, int>
     */
    public function syncBatch(array $rows, array $counts): array
    {
        // Retained for old callers; remote feeds must never manage WP accounts.
        foreach ($rows as $row) {
            if (is_array($row)) {
                $counts['skipped'] = ($counts['skipped'] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * The Mowj person behind a WordPress customer, without creating anything:
     * the `_mowj_person_id` meta first, then another WordPress user mapped
     * from the same mobile number, then the fallback-person setting.
     *
     * @param array{wp_user_id: int, phone: string} $customer
     * @return array{id: int, via: string}
     */
    public function resolveMowjPersonId(array $customer): array
    {
        $shopId = (int) (Connection::shopId() ?? 0);
        $userId = (int) ($customer['wp_user_id'] ?? 0);

        if ($userId > 0) {
            $mapped = self::mappedPersonId($userId, $shopId);

            if ($mapped > 0) {
                return ['id' => $mapped, 'via' => 'meta'];
            }
        }

        $phone = Mobile::normalize((string) ($customer['phone'] ?? ''));

        if ($phone !== '') {
            $byMobile = $this->userIdByMobile($phone);

            if ($byMobile > 0) {
                $mapped = self::mappedPersonId($byMobile, $shopId);

                if ($mapped > 0) {
                    return ['id' => $mapped, 'via' => 'mobile'];
                }
            }
        }

        $fallback = (int) Settings::get('default_person_id', 0);

        return $fallback > 0
            ? ['id' => $fallback, 'via' => 'default_person']
            : ['id' => 0, 'via' => 'none'];
    }

    /**
     * Builds the customer shape the invoice flow resolves a person from.
     *
     * @return array{wp_user_id: int, first_name: string, last_name: string, display_name: string, phone: string, email: string, address1: string}
     */
    public static function customerForWpUser(int $userId): array
    {
        $empty = [
            'wp_user_id' => $userId,
            'first_name' => '',
            'last_name' => '',
            'display_name' => '',
            'phone' => '',
            'email' => '',
            'address1' => '',
        ];

        $user = get_userdata($userId);

        if (! $user instanceof WP_User) {
            return $empty;
        }

        $phone = (string) get_user_meta($userId, 'billing_phone', true);
        $mappedMobile = (string) get_user_meta($userId, self::META_MOBILE, true);

        $addressParts = array_values(array_filter([
            (string) get_user_meta($userId, 'billing_address_1', true),
            (string) get_user_meta($userId, 'billing_city', true),
        ]));

        $firstName = (string) get_user_meta($userId, 'first_name', true);
        $lastName = (string) get_user_meta($userId, 'last_name', true);
        $fullName = trim($firstName . ' ' . $lastName);

        return [
            'wp_user_id' => $userId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            // WP display_name is often a login/nickname ("admin"); the
            // person's real first+last name is what Mowj should show.
            'display_name' => $fullName !== '' ? $fullName : $user->display_name,
            'phone' => Mobile::normalize($mappedMobile !== '' ? $mappedMobile : $phone),
            'email' => $user->user_email,
            'address1' => trim(implode(', ', $addressParts)),
        ];
    }

    /**
     * Creates the WordPress customer as a person in Mowj, or adopts the
     * person a duplicate probe finds for their mobile number. Returns the
     * Mowj person id, or null when gated off, in dry-run, or on failure.
     *
     * @param array{wp_user_id?: int, first_name?: string, last_name?: string, display_name?: string, phone?: string, email?: string, address1?: string} $customer
     */
    public function createInMowj(array $customer): ?int
    {
        if (! Scheduler::peopleWritesEnabled()) {
            Logger::debug('sync', 'Creating a person in Mowj is switched off by the people direction.');

            return null;
        }

        $phone = Mobile::normalize((string) ($customer['phone'] ?? ''));

        // Prefer the real first+last name over a WP display_name, which
        // is frequently just the login ("admin") — Mowj lists people by
        // display_name, so the login-like value must not win.
        $displayName = trim(
            (string) ($customer['first_name'] ?? '') . ' ' . (string) ($customer['last_name'] ?? '')
        );

        if ($displayName === '') {
            $displayName = trim((string) ($customer['display_name'] ?? ''));
        }

        if ($phone === '' || $displayName === '') {
            Logger::warning('sync', 'A person cannot be created in Mowj without a mobile number and a name.', [
                'wp_user_id' => (int) ($customer['wp_user_id'] ?? 0),
            ]);

            return null;
        }

        $payload = [
            'name' => (string) ($customer['first_name'] ?? ''),
            'family' => (string) ($customer['last_name'] ?? ''),
            'display_name' => $displayName,
            'tel1' => $phone,
            'type_id' => self::TYPE_NATURAL,
        ];

        $email = trim((string) ($customer['email'] ?? ''));

        if ($email !== '' && is_email($email)) {
            $payload['email'] = $email;
        }

        if (trim((string) ($customer['address1'] ?? '')) !== '') {
            $payload['address1'] = trim((string) $customer['address1']);
        }

        if (Settings::writesAreDryRun()) {
            Logger::info('sync', 'Dry-run: a person would be created in Mowj; nothing was sent.', [
                'endpoint' => 'POST api/v1/peoples',
                'payload' => $this->maskedPayload($payload),
            ]);

            return null;
        }

        try {
            $endpoints = Connection::endpoints();
            $probe = $endpoints->validatePerson($phone);

            if ($probe['duplicate'] && $probe['id'] > 0) {
                $this->storeMapping((int) ($customer['wp_user_id'] ?? 0), $probe['id'], $phone);

                return $probe['id'];
            }

            // The people controller plucks `id` from each role entry (the
            // C# client shape); a bare `[21]` becomes `[null]` there and
            // the pivot sync fails with a 500 after the person row is
            // already inserted. Send `[['id' => 21]]`.
            $payload['roles'] = [['id' => $this->buyerRoleId($endpoints->peopleRoles())]];
            $created = $endpoints->createPerson($payload);
            $personId = (int) ($created['id'] ?? 0);

            if ($personId <= 0) {
                Logger::error('sync', 'Mowj did not return a person id for the new person.');

                return null;
            }

            $this->storeMapping((int) ($customer['wp_user_id'] ?? 0), $personId, $phone);

            return $personId;
        } catch (ApiException $exception) {
            Logger::error('sync', 'A person could not be created in Mowj.', [
                'status' => $exception->status(),
                'error' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ]);

            return null;
        }
    }

    /**
     * Creates a person in Mowj for one WordPress user. Used by the invoice
     * flow and the `wp mowj people create <user_id>` command.
     */
    public function createInMowjForWpUser(int $userId): ?int
    {
        $resolved = $this->resolveMowjPersonId(self::customerForWpUser($userId));

        if ($resolved['id'] > 0 && $resolved['via'] !== 'default_person') {
            return $resolved['id'];
        }

        return $this->createInMowj(self::customerForWpUser($userId));
    }

    private function userIdByMobile(string $tel1): int
    {
        $shopId = (int) (Connection::shopId() ?? 0);

        $users = get_users([
            'fields' => 'ID',
            'number' => 1,
            'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One-ID lookup requires both normalized mobile and connected shop; phone alone is not a tenant boundary.
                'relation' => 'AND',
                ['key' => self::META_MOBILE, 'value' => $tel1, 'compare' => '=', 'type' => 'CHAR'],
                ['key' => self::META_SHOP, 'value' => $shopId, 'compare' => '=', 'type' => 'NUMERIC'],
            ],
        ]);

        return $users === [] ? 0 : (int) $users[0];
    }

    private function storeMapping(int $userId, int $personId, string $tel1): bool
    {
        if ($userId <= 0 || $personId <= 0) {
            return false;
        }

        $shopId = (int) (Connection::shopId() ?? 0);
        $changed = false;

        foreach ([
            self::META_PERSON => $personId,
            self::META_SHOP => $shopId,
            self::META_MOBILE => $tel1,
        ] as $key => $value) {
            if ((string) get_user_meta($userId, $key, true) !== (string) $value) {
                update_user_meta($userId, $key, $value);
                $changed = true;
            }
        }

        return $changed;
    }

    private static function mappedPersonId(int $userId, int $shopId): int
    {
        if ((int) get_user_meta($userId, self::META_SHOP, true) !== $shopId) {
            return 0;
        }

        return (int) get_user_meta($userId, self::META_PERSON, true);
    }

    /**
     * @param array<int, array<string, mixed>> $roles
     */
    private function buyerRoleId(array $roles): int
    {
        foreach ($roles as $role) {
            if (strcasecmp((string) ($role['name'] ?? ''), 'buyer') === 0) {
                return (int) ($role['id'] ?? 0);
            }
        }

        foreach ($roles as $role) {
            if (str_contains((string) ($role['fa_name'] ?? ''), 'خریدار')) {
                return (int) ($role['id'] ?? 0);
            }
        }

        throw new \RuntimeException('Mowj offers no buyer role for people creation.');
    }

    /**
     * The phone number is masked to its last four digits in dry-run logs:
     * the payload is for review, the full number is already known to the
     * person who entered it in WordPress.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function maskedPayload(array $payload): array
    {
        if (isset($payload['tel1'])) {
            $digits = (string) $payload['tel1'];
            $payload['tel1'] = '***' . substr($digits, -4);
        }

        unset($payload['email']);

        return $payload;
    }
}
