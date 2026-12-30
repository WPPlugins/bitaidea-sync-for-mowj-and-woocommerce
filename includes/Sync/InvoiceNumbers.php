<?php

declare(strict_types=1);

namespace MowjWoo\Sync;

use MowjWoo\Api\ApiException;
use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Support\InvoiceLock;
use WC_Abstract_Order;

/** Persistent per-order/refund invoice identity; init suggests, but does not reserve. */
final class InvoiceNumbers
{
    public const META_YEAR = '_mowj_invoice_financial_year_id';
    public const META_STATE = '_mowj_invoice_submission_state';

    public static function register(): void
    {
        add_filter('woocommerce_order_data_store_cpt_get_orders_query', [self::class, 'legacyReservations'], 10, 2);
    }

    public static function locked(int $type, callable $callback): string
    {
        $shop = (int) (Connection::shopId() ?? 0);
        if ($shop <= 0 || ! InvoiceLock::acquire($shop, 'numbers:' . $type)) {
            throw new ApiException('Another invoice number is being allocated for this shop. Retry this order later.');
        }
        try {
            return $callback();
        } finally {
            InvoiceLock::release($shop, 'numbers:' . $type);
        }
    }

    /** @return array{code: int, existing: int} */
    public static function prepare(WC_Abstract_Order $source, int $type, ?int $parent = null): array
    {
        $api = Connection::endpoints();
        $year = $api->invoiceFinancialYear();
        $shop = (int) Connection::shopId();
        $code = (int) $source->get_meta(InvoiceSyncer::META_INVOICE_CODE);
        if ($code > 0) {
            if ((int) $source->get_meta(FailedInvoices::META_SHOP) !== $shop) {
                throw new ApiException('The saved invoice number belongs to another shop.');
            }
            if (! $source->meta_exists(self::META_YEAR)) {
                $existing = $api->findInvoiceIdByCode($code, $type, $parent, $source->get_id(), $year);
                if ($existing <= 0) {
                    throw new ApiException('The saved invoice number has no verified financial year. Reconcile it in Mowj before retrying.');
                }
                self::persist($source, $code, $year, 'synced');

                return ['code' => $code, 'existing' => $existing];
            }
            if ((int) $source->get_meta(self::META_YEAR) !== $year) {
                throw new ApiException('Mowj financial year changed. Restore the saved invoice context before retrying; no new number was selected.');
            }
            if (self::reservedElsewhere($source, $code, $year, $type)) {
                throw new ApiException('This invoice number is reserved by another local order. Review the mappings before retrying.');
            }
            $existing = $api->findInvoiceIdByCode($code, $type, $parent, $source->get_id(), $year);
            if ($existing <= 0 && ! in_array((string) $source->get_meta(self::META_STATE), ['ready', 'rejected'], true)) {
                throw new ApiException('The previous invoice send has an unknown outcome. Check Mowj before retrying; this check did not send another invoice.');
            }

            return ['code' => $code, 'existing' => $existing];
        }

        // Recover invoices created by older releases before moving away from order-ID numbering.
        $legacy = $api->inspectInvoiceNumber($source->get_id(), $type, $parent, $source->get_id(), $year);
        if ($legacy['state'] === 'owned') {
            self::persist($source, $source->get_id(), $year, 'synced');

            return ['code' => $source->get_id(), 'existing' => $legacy['id']];
        }
        if ($legacy['state'] === 'owned_draft') {
            throw new ApiException('A Mowj draft already identifies this order. Reconcile that draft before assigning a new number.');
        }

        $candidate = $api->nextInvoiceCode($type);
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if (! self::reservedElsewhere($source, $candidate, $year, $type)) {
                $status = $api->inspectInvoiceNumber($candidate, $type, $parent, $source->get_id(), $year);
                if ($status['state'] === 'owned_draft') {
                    throw new ApiException('A draft already identifies this order. Reconcile it before assigning a number.');
                }
                if (in_array($status['state'], ['free', 'owned'], true)) {
                    self::persist($source, $candidate, $year, $status['state'] === 'owned' ? 'synced' : 'ready');
                    $noteOrder = $source instanceof \WC_Order_Refund ? wc_get_order($source->get_parent_id()) : $source;
                    if ($noteOrder instanceof \WC_Order) {
                        $noteOrder->add_order_note(sprintf('Mowj invoice number %d selected and saved for source #%d retries.', $candidate, $source->get_id()));
                    }
                    Logger::info('sync', 'A Mowj invoice number was saved before sending.', ['source_id' => $source->get_id(), 'invoice_code' => $candidate, 'shop_id' => $shop, 'invoice_type' => $type]);

                    return ['code' => $candidate, 'existing' => $status['id']];
                }
            }
            if ($candidate >= PHP_INT_MAX) {
                break;
            }
            $candidate++;
        }
        throw new ApiException('No available invoice number was confirmed within the bounded search. Nothing was sent.');
    }

    public static function beforeSend(WC_Abstract_Order $source): void
    {
        if ((int) $source->get_meta(FailedInvoices::META_SHOP) !== (int) Connection::shopId()
            || ! $source->meta_exists(self::META_YEAR)
            || Connection::endpoints()->invoiceFinancialYear() !== (int) $source->get_meta(self::META_YEAR)
            || ! in_array((string) $source->get_meta(self::META_STATE), ['ready', 'rejected'], true)) {
            throw new ApiException('Invoice context or previous send outcome is not confirmed. No invoice was sent.');
        }
        self::persist($source, (int) $source->get_meta(InvoiceSyncer::META_INVOICE_CODE), (int) $source->get_meta(self::META_YEAR), 'uncertain');
    }

    public static function rejected(WC_Abstract_Order $source, ApiException $error): void
    {
        if (in_array($error->status(), [400, 401, 403, 404, 409, 422, 429], true)) {
            self::persist($source, (int) $source->get_meta(InvoiceSyncer::META_INVOICE_CODE), (int) $source->get_meta(self::META_YEAR), 'rejected');
        }
    }

    private static function persist(WC_Abstract_Order $source, int $code, int $year, string $state): void
    {
        if ($code <= 0) {
            throw new ApiException('A valid invoice number must be saved before sending.');
        }
        $source->update_meta_data(InvoiceSyncer::META_INVOICE_CODE, $code);
        $source->update_meta_data(FailedInvoices::META_SHOP, (int) Connection::shopId());
        $source->update_meta_data(self::META_YEAR, $year);
        $source->update_meta_data(self::META_STATE, $state);
        $source->save();
        $source->read_meta_data(true);
        if ((int) $source->get_meta(InvoiceSyncer::META_INVOICE_CODE) !== $code
            || (int) $source->get_meta(FailedInvoices::META_SHOP) !== (int) Connection::shopId()
            || ! $source->meta_exists(self::META_YEAR) || (int) $source->get_meta(self::META_YEAR) !== $year
            || $source->get_meta(self::META_STATE) !== $state) {
            throw new ApiException('Invoice number/state could not be verified in local storage. Nothing was sent.');
        }
    }

    private static function reservedElsewhere(WC_Abstract_Order $source, int $code, int $year, int $type): bool
    {
        if (! FailedInvoices::listSupported()) {
            throw new ApiException('Invoice number reservations require supported WooCommerce order storage.');
        }
        $meta = [
            'relation' => 'AND',
            ['key' => InvoiceSyncer::META_INVOICE_CODE, 'value' => $code, 'compare' => '=', 'type' => 'NUMERIC'],
            ['key' => FailedInvoices::META_SHOP, 'value' => (int) Connection::shopId(), 'compare' => '=', 'type' => 'NUMERIC'],
            ['key' => self::META_YEAR, 'value' => $year, 'compare' => '=', 'type' => 'NUMERIC'],
        ];
        $args = ['type' => $type === 3 ? 'shop_order_refund' : 'shop_order', 'status' => array_merge(array_keys(wc_get_order_statuses()), ['trash']), 'limit' => 2, 'return' => 'ids'];
        if (FailedInvoices::usesHpos()) {
            $args['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded local number reservation lookup requires code, shop and financial-year predicates.
        } else {
            $args['mowj_invoice_reservation'] = $meta;
        }

        // Two rows suffice: our own reservation plus at most one conflicting source.
        foreach (wc_get_orders($args) as $id) {
            if ((int) $id !== $source->get_id()) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $args @param array<string, mixed> $vars @return array<string, mixed> */
    public static function legacyReservations(array $args, array $vars): array
    {
        if (isset($vars['mowj_invoice_reservation']) && is_array($vars['mowj_invoice_reservation'])) {
            $args['meta_query'][] = $vars['mowj_invoice_reservation']; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Internal WooCommerce adapter for the same bounded shop/year/code reservation lookup.
        }

        return $args;
    }
}
