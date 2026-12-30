<?php

declare(strict_types=1);

namespace MowjWoo\Api;

/**
 * The Mowj endpoints the plugin uses.
 *
 * Reads and writes for people, sell invoices and product creation live here
 * so the syncers never build paths by hand. Every write method is a single
 * POST/DELETE through the client, which never retries non-GET requests: a
 * timed-out write may already have been processed by Mowj. Callers gate all
 * writes behind the direction settings and the dry-run mode (see
 * docs/guides/mowj-api-contract.md) — these methods only send.
 */
final class Endpoints
{
    public function __construct(private Client $client)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function currentUser(): array
    {
        $body = $this->client->get('api/v1/auth/user');

        return is_array($body['entity'] ?? null) ? $body['entity'] : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function shops(): array
    {
        $body = $this->client->get('api/v1/users/shops');

        return is_array($body['entity'] ?? null) ? $body['entity'] : [];
    }

    public function logout(): void
    {
        $this->client->post('api/v1/auth/logout');
    }

    /**
     * One page of the people feed. With a cursor inside `updated_at` the
     * feed returns trashed rows too, ascending — the same contract as the
     * product feed.
     *
     * @return array<string, mixed> The paginated entity.
     */
    public function peoplePage(?string $updatedAt, int $page, int $pageSize = 100): array
    {
        $query = ['page' => $page, 'page_size' => $pageSize];

        if ($updatedAt !== null && $updatedAt !== '') {
            $query['updated_at'] = $updatedAt;
        }

        $body = $this->client->get('api/v1/peoples', $query);

        return is_array($body['entity'] ?? null) ? $body['entity'] : [];
    }

    /**
     * Probes for an existing person by mobile (tel1) or code before creating
     * one, so a retry never duplicates a customer.
     *
     * @return array{id: int, duplicate: bool}
     */
    public function validatePerson(string $tel1): array
    {
        $body = $this->client->post('api/v1/peoples/validate', ['tel1' => $tel1]);
        $existing = $body['entity']['existing_data'] ?? null;

        return [
            'id' => is_array($existing) ? (int) ($existing['id'] ?? 0) : 0,
            'duplicate' => (string) ($body['status'] ?? '') === 'duplicate',
        ];
    }

    /**
     * Creates a person. The payload must carry display_name, type_id (1 =
     * natural person) and roles as `[['id' => role_id]]` entries (see
     * peopleRoles(); the controller plucks `id` from each entry); the mobile
     * number goes in tel1 — there is no persisted `mobile` field.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed> The created person row.
     */
    public function createPerson(array $payload): array
    {
        $body = $this->client->post('api/v1/peoples', $payload);

        return is_array($body['entity'] ?? null) ? $body['entity'] : [];
    }

    /**
     * The roles that may be assigned to people (type 2). The v1 endpoint
     * answers with a bare list rather than the usual envelope, so both
     * shapes are accepted here.
     *
     * @return array<int, array<string, mixed>>
     */
    public function peopleRoles(): array
    {
        $body = $this->client->get('api/v1/roles/people');
        $rows = is_array($body['entity'] ?? null) ? $body['entity'] : $body;

        return array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function units(): array
    {
        $body = $this->client->get('api/v1/units');

        return is_array($body['entity'] ?? null)
            ? array_values(array_filter($body['entity'], 'is_array'))
            : [];
    }

    /** Return only a verified issued invoice; occupied numbers are never adopted. */
    public function findInvoiceIdByCode(int $code, int $invoiceType, ?int $parentOrderId = null, ?int $sourceId = null, ?int $financialYear = null): int
    {
        $result = $this->inspectInvoiceNumber($code, $invoiceType, $parentOrderId, $sourceId, $financialYear);
        if ($result['state'] === 'owned') {
            return $result['id'];
        }
        if ($result['state'] === 'free') {
            return 0;
        }
        if (in_array($result['state'], ['draft', 'owned_draft'], true)) {
            throw new ApiException('This invoice number is already used by a draft in Mowj. Review that draft in Mowj before retrying; it was not changed or linked.', 409);
        }
        throw new ApiException('This invoice number belongs to a different or unverified Mowj invoice. Automatic linking was refused; review the number in Mowj.', 409);
    }

    /** Read the connected shop's current accounting context; never persist the full settings payload. */
    public function invoiceFinancialYear(): int
    {
        $body = $this->client->get('api/v1/settings');
        $shop = $body['entity']['shop'] ?? null;
        if (! is_array($shop) || self::positiveInteger($shop['id'] ?? null) !== $this->client->shopId()
            || ! array_key_exists('financial_year_id', $shop)) {
            throw new ApiException('Mowj did not confirm the invoice shop and financial year.');
        }
        $year = $shop['financial_year_id'];
        if ($year === null || $year === 0 || $year === '0') {
            return 0;
        }
        $year = self::positiveInteger($year);
        if ($year === null) {
            throw new ApiException('Mowj returned an invalid financial year.');
        }

        return $year;
    }

    /** Existing read-only init operation uses POST; it is never automatically retried. */
    public function nextInvoiceCode(int $invoiceType): int
    {
        if (($this->client->shopId() ?? 0) <= 0 || ! in_array($invoiceType, [1, 3], true)) {
            throw new ApiException('Invoice numbering requires a connected shop and valid type.');
        }
        $body = $this->client->post('api/v1/invoices/init', ['invoice_type' => $invoiceType, 'is_draft' => 0]);
        $entity = $body['entity'] ?? [];
        $code = self::positiveInteger($entity['code'] ?? null);
        if ($code === null || self::positiveInteger($entity['invoice_type'] ?? null) !== $invoiceType) {
            throw new ApiException('Mowj did not return a valid next invoice number.');
        }

        return $code;
    }

    /**
     * Verify issued plugin-owned matches and draft collisions before a create.
     * Incomplete, ambiguous or unowned matches stop the workflow, never imply absence.
     */
    public function inspectInvoiceNumber(int $code, int $invoiceType, ?int $parentOrderId = null, ?int $sourceId = null, ?int $financialYear = null): array
    {
        $shopId = $this->client->shopId();
        if ($shopId === null || $shopId <= 0 || $code <= 0
            || ! in_array($invoiceType, [1, 3], true)
            || ($invoiceType === 3 && ($parentOrderId === null || $parentOrderId <= 0))) {
            throw new ApiException('Invoice lookup requires a connected shop and valid order context.');
        }
        $sourceId = $sourceId ?? $code;
        $conflict = null;
        $description = $invoiceType === 1
            ? sprintf('WooCommerce order #%d', $sourceId)
            : sprintf('WooCommerce refund #%d (order #%d)', $sourceId, $parentOrderId);

        // The normal list hides drafts, but Mowj's duplicate-code check includes
        // them. Both searches must complete before declaring the number free.
        foreach ([0, 1] as $draft) {
            $matches = [];
            for ($page = 1; $page <= 5; $page++) {
                $body = $this->client->get('api/v1/invoices', [
                    'search' => '#' . $code, 'invoice_type' => $invoiceType,
                    'is_draft' => $draft, 'page_size' => 50, 'page' => $page,
                ]);
                $paginator = $body['entity']['invoices'] ?? null;
                $current = is_array($paginator) ? self::positiveInteger($paginator['current_page'] ?? null) : null;
                $last = is_array($paginator) ? self::positiveInteger($paginator['last_page'] ?? null) : null;
                if ($current !== $page || $last === null || $last < $page || ! is_array($paginator['data'] ?? null)) {
                    throw new ApiException('Mowj invoice lookup returned an incomplete response; invoice creation was stopped.');
                }
                if ($last > 5) {
                    throw new ApiException('Mowj invoice lookup has too many matches to verify safely; narrow or resolve the invoice search in Mowj.');
                }
                foreach ($paginator['data'] as $row) {
                    if (! is_array($row) || self::positiveInteger($row['id'] ?? null) === null
                        || self::positiveInteger($row['invoice_type'] ?? null) === null
                        || ! isset($row['code']) || (! is_string($row['code']) && ! is_int($row['code']))
                        || ! in_array($row['is_draft'] ?? null, [true, false, 0, 1, '0', '1'], true)) {
                        throw new ApiException('Mowj invoice lookup returned unverifiable invoice fields; invoice creation was stopped.');
                    }
                    if (self::positiveInteger($row['shop_id'] ?? null) !== $shopId) {
                        throw new ApiException('Mowj invoice lookup did not confirm the connected shop; synchronization was stopped.');
                    }
                    if ($financialYear !== null && (! array_key_exists('financial_year_id', $row)
                        || ! in_array($row['financial_year_id'], [null, 0, '0'], true) && self::positiveInteger($row['financial_year_id']) === null
                        || (int) ($row['financial_year_id'] ?? 0) !== $financialYear)) {
                        throw new ApiException('Invoice lookup did not confirm the saved financial year.');
                    }
                    if ((string) $row['code'] !== (string) $code
                        || (int) $row['invoice_type'] !== $invoiceType
                        || (int) $row['is_draft'] !== $draft) {
                        continue;
                    }
                    if ($draft === 1) {
                        if (($row['description'] ?? null) === $description) {
                            return ['state' => 'owned_draft', 'id' => 0];
                        }
                        $conflict = 'draft';
                        continue;
                    }
                    if (($row['description'] ?? null) !== $description) {
                        $conflict = 'occupied';
                        continue;
                    }
                    $matches[(int) $row['id']] = true;
                }
                if ($page === $last) {
                    break;
                }
            }
            if (count($matches) > 1 || ($matches !== [] && $conflict !== null)) {
                throw new ApiException('Multiple Mowj invoices match this order. Reconcile them in Mowj before retrying.', 409);
            }
            if ($matches !== []) {
                return ['state' => 'owned', 'id' => (int) array_key_first($matches)];
            }
        }

        return ['state' => $conflict ?? 'free', 'id' => 0];
    }

    private static function positiveInteger(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $integer === false ? null : $integer;
    }

    /**
     * Creates an invoice on the v2 path. Totals are not recomputed by Mowj
     * on this path, so the payload must carry total_price, total_count, tax
     * and discount_unit_total. lat, lng and force_unique must never be sent.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed> The created invoice row (entity.invoice).
     */
    public function createInvoice(array $payload): array
    {
        $body = $this->client->post('api/v1/invoices/v2', $payload);
        $invoice = $body['entity']['invoice'] ?? null;

        return is_array($invoice) ? $invoice : [];
    }

    /**
     * Deletes an invoice. Mowj only allows the user who created it, so a
     * 403 here is terminal and must be surfaced, not retried.
     */
    public function deleteInvoice(int $invoiceId): void
    {
        $this->client->delete('api/v1/invoices/' . $invoiceId);
    }

    /**
     * Creates a product. Create-only on purpose: the update endpoint is a
     * full replace (see the API contract guide), so the plugin never calls
     * it. The payload must carry name, type, an own-shop unit_id and
     * category_id, and the price arrays, or prices/opening stock are zeroed.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed> The created product row.
     */
    public function createProduct(array $payload): array
    {
        $body = $this->client->post('api/v1/products', $payload);

        return is_array($body['entity'] ?? null) ? $body['entity'] : [];
    }

    /**
     * Step one of the OTP login. Mowj answers with a token directly when the
     * account does not need a code; otherwise it sends an SMS and reports
     * whether the mobile is already registered.
     *
     * @return array{token?: string, shops?: array<int, array<string, mixed>>, is_registered?: bool}
     */
    public static function sendOtp(string $baseUrl, string $mobile): array
    {
        $body = (new Client($baseUrl))->post('api/v1/auth/mobile/send', [
            'mobile' => $mobile,
            'device_id' => 'mowj-woo-' . substr(md5(get_site_url()), 0, 12),
        ]);

        if (! empty($body['token'])) {
            return [
                'token' => (string) $body['token'],
                'shops' => is_array($body['shops'] ?? null) ? $body['shops'] : [],
            ];
        }

        return [
            'is_registered' => (bool) ($body['entity']['is_registered'] ?? false),
        ];
    }

    /**
     * @return array{token: string, shops: array<int, array<string, mixed>>, user: array<string, mixed>, permissions: array<int, string>}
     */
    public static function verifyOtp(string $baseUrl, string $mobile, string $code): array
    {
        $body = (new Client($baseUrl))->post('api/v1/auth/mobile/verify', [
            'mobile' => $mobile,
            'verification_code' => (int) $code,
        ]);

        $token = (string) ($body['token'] ?? $body['entity']['token'] ?? '');

        if ($token === '') {
            throw new ApiException('Mowj did not return an access token.', 0, [], $body, 'POST', 'api/v1/auth/mobile/verify'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, never output directly
        }

        return [
            'token' => $token,
            'shops' => is_array($body['shops'] ?? null) ? $body['shops'] : [],
            'user' => is_array($body['user'] ?? null) ? $body['user'] : [],
            'permissions' => is_array($body['permissions'] ?? null) ? array_values(array_map('strval', $body['permissions'])) : [],
        ];
    }
}
