<?php

declare(strict_types=1);

namespace MowjWoo\Sync;

use MowjWoo\Api\ApiException;
use MowjWoo\Auth\Connection;
use MowjWoo\Logging\Logger;
use MowjWoo\Queue\Scheduler;
use MowjWoo\Settings\Settings;
use MowjWoo\Support\Mobile;
use Throwable;
use WC_Order;
use WC_Abstract_Order;
use WC_Order_Item_Product;
use WC_Order_Refund;
use WC_Product;

/**
 * Turns paid WooCommerce orders into Mowj sell invoices, and refunds into
 * return invoices (or invoice deletions).
 *
 * Safety shape, per docs/guides/mowj-api-contract.md:
 * - Mowj suggests the invoice number; it is saved before sending and reused
 *   on retries. Unknown send outcomes permit reconciliation only.
 * - Totals are computed here and sent (total_price, total_count, tax,
 *   discount_unit_total): Mowj does not recompute them on the v2 path.
 * - lat, lng and force_unique are never sent — they are not invoice columns.
 * - Financial-year, plan-limit and unpaid-limit answers (403/422) are
 *   logged and noted on the order, never retried. The client never retries
 *   a POST in any case.
 * - In dry-run mode the payload is logged and nothing is sent.
 */
final class InvoiceSyncer
{
    public const META_INVOICE_ID = '_mowj_invoice_id';

    public const META_INVOICE_CODE = '_mowj_invoice_code';

    public const META_INVOICE_ERROR = '_mowj_invoice_error';

    public const META_QUEUED = '_mowj_invoice_queued';

    public const META_INVOICE_DELETED = '_mowj_invoice_deleted';

    private const TYPE_SELL = 1;

    private const TYPE_RETURN_SELL = 3;

    /**
     * Creates the sell invoice for one paid order.
     *
     * @return string One of created, dry_run, skipped, failed.
     */
    public function createForOrder(int $orderId): string
    {
        $order = wc_get_order($orderId);

        if (! $order instanceof WC_Order) {
            return 'skipped';
        }

        $boundShop = (int) $order->get_meta(FailedInvoices::META_SHOP);
        if ($boundShop > 0 && $boundShop !== (int) Connection::shopId()) {
            return 'skipped';
        }
        if ($boundShop <= 0 && (string) $order->get_meta(self::META_INVOICE_ERROR) !== ''
            && FailedInvoices::ownership($order) !== 'current') {
            return 'skipped';
        }

        if ((int) $order->get_meta(self::META_INVOICE_ID) > 0) {
            return 'skipped';
        }

        if (! $this->isPaid($order)) {
            Logger::debug('sync', 'An unpaid order was not invoiced.', [
                'order_id' => $orderId,
                'status' => $order->get_status(),
            ]);

            return 'skipped';
        }

        $order->update_meta_data(FailedInvoices::META_SHOP, (int) Connection::shopId());
        $order->save();

        try {
            $lines = $this->linesForOrder($order);
        } catch (Throwable $exception) {
            return $this->fail($order, $exception->getMessage());
        }

        if ($lines === []) {
            return $this->fail($order, 'The order has no invoiceable lines.');
        }

        try {
            return InvoiceNumbers::locked(self::TYPE_SELL, fn (): string => $this->createSellInvoice($order, $lines));
        } catch (ApiException $exception) {
            return $this->fail($order, $exception->getMessage(), $exception);
        }
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function createSellInvoice(WC_Order $order, array $lines): string
    {
        $number = InvoiceNumbers::prepare($order, self::TYPE_SELL);
        $code = $number['code'];
        if ($number['existing'] > 0) {
            $this->adoptInvoice($order, $number['existing'], $code);

            return 'skipped';
        }

        $person = $this->resolvePersonForOrder($order, $lines);

        if ($person['outcome'] !== '') {
            return $person['outcome'] === 'failed'
                ? $this->fail($order, (string) $person['error'])
                : $person['outcome'];
        }

        $payload = $this->buildPayload(
            self::TYPE_SELL,
            $code,
            (int) $person['id'],
            $this->recordAt($order),
            sprintf('WooCommerce order #%d', $order->get_id()),
            $lines,
            (int) round((float) $order->get_shipping_total()),
            (int) round((float) $order->get_total_tax())
        );

        return $this->sendInvoice($order, $payload, $code, self::TYPE_SELL);
    }

    /**
     * Applies the configured refund mode to one WooCommerce refund.
     *
     * @return string One of created, dry_run, skipped, failed, deleted.
     */
    public function refundForRefund(int $refundId, int $orderId): string
    {
        $order = wc_get_order($orderId);
        $refund = wc_get_order($refundId);

        if (! $order instanceof WC_Order || ! $refund instanceof WC_Order_Refund) {
            return 'skipped';
        }

        if ((int) $refund->get_parent_id() !== $orderId || FailedInvoices::ownership($order) !== 'current') {
            return 'skipped';
        }

        if ((int) $refund->get_meta(self::META_INVOICE_ID) > 0) {
            return 'skipped';
        }

        try {
            return (string) Settings::get('refund_mode', 'return_invoice') === 'delete_invoice'
                ? $this->deleteOriginalInvoice($refund, $order)
                : InvoiceNumbers::locked(self::TYPE_RETURN_SELL, fn (): string => $this->createReturnInvoice($refund, $order));
        } catch (Throwable $exception) {
            return $this->fail($order, $exception->getMessage());
        }
    }

    /**
     * @return string
     */
    private function deleteOriginalInvoice(WC_Order_Refund $refund, WC_Order $order): string
    {
        $invoiceId = (int) $order->get_meta(self::META_INVOICE_ID);

        if ($invoiceId <= 0) {
            Logger::debug('sync', 'A refund has no Mowj invoice to delete.', [
                'order_id' => $order->get_id(),
                'refund_id' => $refund->get_id(),
            ]);

            return 'skipped';
        }

        if ((int) $order->get_meta(self::META_INVOICE_DELETED) === 1) {
            return 'skipped';
        }

        if (Settings::writesAreDryRun()) {
            Logger::info('sync', 'Dry-run: the original invoice would be deleted in Mowj; nothing was sent.', [
                'endpoint' => 'DELETE api/v1/invoices/' . $invoiceId,
                'order_id' => $order->get_id(),
                'refund_id' => $refund->get_id(),
            ]);

            return 'dry_run';
        }

        try {
            Connection::endpoints()->deleteInvoice($invoiceId);
        } catch (ApiException $exception) {
            // Delete is creator-only in Mowj; a 403 lands here and is final.
            return $this->fail($order, $exception->getMessage(), $exception);
        }

        $order->update_meta_data(self::META_INVOICE_DELETED, 1);
        $order->save();

        Logger::info('sync', 'The original Mowj invoice was deleted for a refund.', [
            'invoice_id' => $invoiceId,
            'order_id' => $order->get_id(),
            'refund_id' => $refund->get_id(),
        ]);

        return 'deleted';
    }

    /**
     * @return string
     */
    private function createReturnInvoice(WC_Order_Refund $refund, WC_Order $order): string
    {
        $lines = $this->linesForRefund($refund, $order);

        if ($lines === []) {
            return $this->fail($order, 'The refund has no invoiceable lines.');
        }

        $number = InvoiceNumbers::prepare($refund, self::TYPE_RETURN_SELL, $order->get_id());
        $code = $number['code'];
        if ($number['existing'] > 0) {
            $this->adoptInvoice($refund, $number['existing'], $code);

            return 'skipped';
        }

        $person = $this->resolvePersonForOrder($order, $lines);

        if ((int) $person['id'] <= 0) {
            if ($person['outcome'] === 'failed') {
                return $this->fail($order, (string) $person['error']);
            }

            if (! Settings::writesAreDryRun()) {
                return $this->fail($order, 'No Mowj person could be resolved for the refund.');
            }
        }

        $tax = 0;

        foreach ($lines as $line) {
            $tax += (int) round($line['tax_amount']);
        }

        $payload = $this->buildPayload(
            self::TYPE_RETURN_SELL,
            $code,
            (int) $person['id'],
            $this->recordAt($order),
            sprintf('WooCommerce refund #%d (order #%d)', $refund->get_id(), $order->get_id()),
            $lines,
            0,
            $tax
        );

        if (Settings::writesAreDryRun()) {
            $this->logDryRun($payload);

            return 'dry_run';
        }

        try {
            InvoiceNumbers::beforeSend($refund);
            $invoice = Connection::endpoints()->createInvoice($payload);
        } catch (ApiException $exception) {
            InvoiceNumbers::rejected($refund, $exception);
            // A concurrent queued run may have created it between our
            // pre-check and this send; adopt that invoice instead of failing.
            $adopted = $exception->status() === 422
                ? $this->searchAgain($refund, $code, self::TYPE_RETURN_SELL, $order->get_id())
                : 0;

            if ($adopted > 0) {
                $this->adoptInvoice($refund, $adopted, $code);

                return 'skipped';
            }

            return $this->fail($order, $exception->getMessage(), $exception);
        }

        $invoiceId = (int) ($invoice['id'] ?? 0);

        if ($invoiceId <= 0) {
            return $this->fail($order, 'Mowj did not return an invoice id for the return invoice.');
        }

        $refund->update_meta_data(InvoiceNumbers::META_STATE, 'synced');
        $refund->update_meta_data(self::META_INVOICE_ID, $invoiceId);
        $refund->update_meta_data(self::META_INVOICE_CODE, $code);
        $refund->save();

        Logger::info('sync', 'A return invoice was created in Mowj.', [
            'invoice_id' => $invoiceId,
            'code' => $code,
            'refund_id' => $refund->get_id(),
            'order_id' => $order->get_id(),
        ]);

        return 'created';
    }

    /**
     * The idempotency pre-check, the dry-run gate and the single send, for
     * the order's own sell invoice. Returns the outcome word.
     *
     * @param array<string, mixed> $payload
     */
    private function sendInvoice(WC_Order $order, array $payload, int $code, int $type): string
    {
        try {
            $existing = Connection::endpoints()->findInvoiceIdByCode($code, $type, null, $order->get_id(), (int) $order->get_meta(InvoiceNumbers::META_YEAR));
        } catch (ApiException $exception) {
            return $this->fail($order, $exception->getMessage(), $exception);
        }

        if ($existing > 0) {
            $order->update_meta_data(InvoiceNumbers::META_STATE, 'synced');
            $order->update_meta_data(self::META_INVOICE_ID, $existing);
            $order->update_meta_data(self::META_INVOICE_CODE, $code);
            $order->delete_meta_data(self::META_INVOICE_ERROR);
            $order->save();

            Logger::info('sync', 'The invoice already exists in Mowj; nothing was sent again.', [
                'invoice_id' => $existing,
                'code' => $code,
                'order_id' => $order->get_id(),
            ]);

            return 'skipped';
        }

        if (Settings::writesAreDryRun()) {
            $this->logDryRun($payload);

            return 'dry_run';
        }

        try {
            InvoiceNumbers::beforeSend($order);
            $invoice = Connection::endpoints()->createInvoice($payload);
        } catch (ApiException $exception) {
            InvoiceNumbers::rejected($order, $exception);
            // A concurrent queued run may have created it between our
            // pre-check and this send (duplicate-code 422); adopt it.
            $adopted = $exception->status() === 422
                ? $this->searchAgain($order, $code, $type)
                : 0;

            if ($adopted > 0) {
                $this->adoptInvoice($order, $adopted, $code);

                Logger::info('sync', 'The invoice already exists in Mowj; nothing was sent again.', [
                    'invoice_id' => $adopted,
                    'code' => $code,
                    'order_id' => $order->get_id(),
                ]);

                return 'skipped';
            }

            return $this->fail($order, $exception->getMessage(), $exception);
        }

        $invoiceId = (int) ($invoice['id'] ?? 0);

        if ($invoiceId <= 0) {
            return $this->fail($order, 'Mowj did not return an invoice id.');
        }

        $order->update_meta_data(InvoiceNumbers::META_STATE, 'synced');
        $order->update_meta_data(self::META_INVOICE_ID, $invoiceId);
        $order->update_meta_data(self::META_INVOICE_CODE, $code);
        $order->delete_meta_data(self::META_INVOICE_ERROR);
        $order->save();

        Logger::info('sync', 'A sell invoice was created in Mowj.', [
            'invoice_id' => $invoiceId,
            'code' => $code,
            'order_id' => $order->get_id(),
        ]);

        return 'created';
    }

    private function searchAgain(WC_Abstract_Order $source, int $code, int $type, ?int $parentOrderId = null): int
    {
        try {
            return Connection::endpoints()->findInvoiceIdByCode($code, $type, $parentOrderId, $source->get_id(), (int) $source->get_meta(InvoiceNumbers::META_YEAR));
        } catch (ApiException $exception) {
            return 0;
        }
    }

    private function adoptInvoice(WC_Abstract_Order $order, int $invoiceId, int $code): void
    {
        $order->update_meta_data(InvoiceNumbers::META_STATE, 'synced');
        $order->update_meta_data(self::META_INVOICE_ID, $invoiceId);
        $order->update_meta_data(self::META_INVOICE_CODE, $code);
        $order->delete_meta_data(self::META_INVOICE_ERROR);
        $order->save();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function logDryRun(array $payload): void
    {
        Logger::info('sync', 'Dry-run: an invoice would be sent to Mowj; nothing was sent.', [
            'endpoint' => 'POST api/v1/invoices/v2',
            'payload' => $payload,
        ]);
    }

    /**
     * Resolves (and, live only, creates) the Mowj person for an order.
     * Outcome '' means the caller should use the returned id — which is 0
     * only in dry-run, where the payload is logged rather than sent.
     *
     * @param array<int, array<string, mixed>> $lines
     * @return array{id: int, outcome: string, error: string}
     */
    private function resolvePersonForOrder(WC_Order $order, array $lines): array
    {
        $people = new PeopleSyncer();
        $customer = $this->customerForOrder($order);
        $resolved = $people->resolveMowjPersonId($customer);

        if ($resolved['id'] > 0) {
            return ['id' => $resolved['id'], 'outcome' => '', 'error' => ''];
        }

        $usableCustomer = $customer['phone'] !== '' && $customer['display_name'] !== '';

        if (! $usableCustomer) {
            return [
                'id' => 0,
                'outcome' => 'failed',
                'error' => 'The order has no usable customer mobile number and no fallback person is configured.',
            ];
        }

        if (! Settings::writesAreDryRun() && Scheduler::peopleWritesEnabled()) {
            $created = $people->createInMowj($customer);

            if ($created !== null && $created > 0) {
                return ['id' => $created, 'outcome' => '', 'error' => ''];
            }

            return [
                'id' => 0,
                'outcome' => 'failed',
                'error' => 'The customer could not be created as a person in Mowj (see the sync log).',
            ];
        }

        // Dry-run (or people writes off): the invoice preview carries
        // person_id 0 and is only logged. Live mode reaches this branch
        // only when people creation is switched off, which is a refusal,
        // not a preview.
        if (Settings::writesAreDryRun()) {
            return ['id' => 0, 'outcome' => '', 'error' => ''];
        }

        return [
            'id' => 0,
            'outcome' => 'failed',
            'error' => 'No Mowj person is mapped for this customer and people creation is switched off.',
        ];
    }

    /**
     * @return array{wp_user_id: int, first_name: string, last_name: string, display_name: string, phone: string, email: string, address1: string}
     */
    private function customerForOrder(WC_Order $order): array
    {
        $userId = (int) $order->get_user_id();
        $customer = $userId > 0
            ? PeopleSyncer::customerForWpUser($userId)
            : [
                'wp_user_id' => 0,
                'first_name' => '',
                'last_name' => '',
                'display_name' => '',
                'phone' => '',
                'email' => '',
                'address1' => '',
            ];

        $billingPhone = Mobile::normalize((string) $order->get_billing_phone());
        $billingName = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        $billingAddress = trim(implode(', ', array_filter([
            $order->get_billing_address_1(),
            $order->get_billing_city(),
        ])));

        if ($customer['phone'] === '') {
            $customer['phone'] = $billingPhone;
        }

        if ($customer['first_name'] === '') {
            $customer['first_name'] = (string) $order->get_billing_first_name();
        }

        if ($customer['last_name'] === '') {
            $customer['last_name'] = (string) $order->get_billing_last_name();
        }

        if ((string) $customer['display_name'] === '') {
            $customer['display_name'] = $billingName;
        }

        if ($customer['email'] === '') {
            $customer['email'] = (string) $order->get_billing_email();
        }

        if ($customer['address1'] === '') {
            $customer['address1'] = $billingAddress;
        }

        return $customer;
    }

    /**
     * Invoice lines for a paid order. Every line must already be mapped to
     * this shop in Mowj — an unmapped line aborts the whole invoice rather
     * than sending a partial one.
     *
     * @return array<int, array<string, mixed>>
     * @throws \RuntimeException When a line cannot be invoiced.
     */
    private function linesForOrder(WC_Order $order): array
    {
        $lines = [];

        foreach ($order->get_items() as $item) {
            if (! $item instanceof WC_Order_Item_Product) {
                continue;
            }

            $qty = (float) $item->get_quantity();
            $lineTotal = (float) $item->get_total();
            $lineSubtotal = (float) $item->get_subtotal();
            $taxes = $item->get_taxes();
            $lineTax = (float) ($taxes['total'] ?? 0);

            $lines[] = $this->line(
                $item->get_product(),
                (string) $item->get_name(),
                $qty,
                $lineTotal,
                $lineSubtotal,
                $lineTax
            );
        }

        return $lines;
    }

    /**
     * @return array<int, array<string, mixed>>
     * @throws \RuntimeException When a line cannot be invoiced.
     */
    private function linesForRefund(WC_Order_Refund $refund, WC_Order $order): array
    {
        $lines = [];

        foreach ($refund->get_items() as $item) {
            if (! $item instanceof WC_Order_Item_Product) {
                continue;
            }

            $qty = abs((float) $item->get_quantity());
            $lineTotal = abs((float) $item->get_total());
            $lineSubtotal = abs((float) $item->get_subtotal());
            $taxes = $item->get_taxes();
            $lineTax = abs((float) ($taxes['total'] ?? 0));
            $product = $item->get_product();

            if ($product === null) {
                $product = wc_get_product($item->get_product_id());
            }

            $lines[] = $this->line(
                $product instanceof WC_Product ? $product : null,
                (string) $item->get_name(),
                $qty,
                $lineTotal,
                $lineSubtotal,
                $lineTax
            );
        }

        if ($lines !== []) {
            return $lines;
        }

        // Amount-only refunds carry no line items (the common wp-admin
        // "refund full amount" path). Mowj rejects an item-less invoice,
        // so derive the return lines from the original order: a full
        // refund returns every original line as sold; a partial refund
        // scales quantities/totals by amount / order-items total.
        $refundAmount = abs((float) $refund->get_total());
        $orderItems = [];

        foreach ($order->get_items() as $item) {
            if ($item instanceof WC_Order_Item_Product) {
                $orderItems[] = $item;
            }
        }

        $itemsTotal = 0.0;

        foreach ($orderItems as $item) {
            $itemsTotal += abs((float) $item->get_total());
        }

        if ($refundAmount <= 0 || $itemsTotal <= 0) {
            throw new \RuntimeException('The refund has no line items and no derivable amount.');
        }

        $ratio = min(1.0, $refundAmount / $itemsTotal);

        Logger::warning('sync', 'The refund has no line items; return lines were derived from the original order.', [
            'order_id' => $order->get_id(),
            'refund_id' => $refund->get_id(),
            'refund_amount' => $refundAmount,
            'ratio' => round($ratio, 4),
        ]);

        foreach ($orderItems as $item) {
            $qty = (float) $item->get_quantity() * $ratio;

            if ($qty <= 0) {
                continue;
            }

            $taxes = $item->get_taxes();

            $lines[] = $this->line(
                $item->get_product(),
                (string) $item->get_name(),
                $qty,
                abs((float) $item->get_total()) * $ratio,
                abs((float) $item->get_subtotal()) * $ratio,
                abs((float) ($taxes['total'] ?? 0)) * $ratio
            );
        }

        return $lines;
    }

    /**
     * @return array<string, mixed>
     * @throws \RuntimeException When the line has no Mowj product/unit.
     */
    private function line(?WC_Product $product, string $name, float $qty, float $lineTotal, float $lineSubtotal, float $lineTax): array
    {
        if ($qty <= 0) {
            throw new \RuntimeException('An invoice line has no quantity.');
        }

        if ($product === null) {
            throw new \RuntimeException(sprintf('Order line "%s" has no product in WooCommerce.', $name)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, never output directly
        }

        $shopId = (int) (Connection::shopId() ?? 0);
        $mowjId = (int) $product->get_meta(ProductSyncer::META_ID, true);
        $mappedShop = (int) $product->get_meta(ProductSyncer::META_SHOP, true);

        if ($mowjId <= 0 || $mappedShop !== $shopId) {
            throw new \RuntimeException(sprintf(
                'Product "%s" is not mapped to this Mowj shop; run the product sync first.',
                $name // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, never output directly
            ));
        }

        $unitId = (int) $product->get_meta(ProductSyncer::META_UNIT, true);

        if ($unitId <= 0) {
            $unitId = $this->defaultUnitId();
        }

        if ($unitId <= 0) {
            throw new \RuntimeException(sprintf('Product "%s" has no Mowj unit.', $name)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, never output directly
        }

        $unitPrice = (int) round($lineTotal / $qty);
        $unitDiscount = (int) round(max(0.0, $lineSubtotal - $lineTotal) / $qty);

        return [
            'product_id' => $mowjId,
            'product_name' => mb_substr(trim($name) !== '' ? $name : $product->get_name(), 0, 190),
            'price' => $unitPrice,
            'count' => floor($qty) === $qty ? (int) $qty : $qty,
            'unit_id' => $unitId,
            'discount' => $unitDiscount,
            'tax_amount' => $lineTax,
            'tax_percent' => $lineTotal > 0 ? round($lineTax / $lineTotal * 100, 2) : 0,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    private function buildPayload(int $type, int $code, int $personId, string $recordAt, string $description, array $lines, int $transport, int $tax): array
    {
        $items = [];
        $totalPrice = 0;
        $totalCount = 0.0;
        $discountUnitTotal = 0;

        foreach ($lines as $line) {
            $qty = (float) $line['count'];
            $totalPrice += (int) $line['price'] * $qty;
            $totalCount += $qty;
            $discountUnitTotal += (int) $line['discount'] * $qty;

            $items[] = [
                'is_trash' => false,
                'stock_apply' => true,
                'product_id' => (int) $line['product_id'],
                'product_name' => (string) $line['product_name'],
                'price' => (int) $line['price'],
                'count' => $line['count'],
                'unit_id' => (int) $line['unit_id'],
                'discount' => (int) $line['discount'],
                'tax_percent' => $line['tax_percent'],
            ];
        }

        return [
            'is_draft' => false,
            'invoice_type' => $type,
            // WordPress-originated invoices are tagged channel 3 in Mowj
            // (1 = default/app, 2 = online store).
            'channel_id' => 3,
            'person_id' => $personId,
            'code' => $code,
            'record_at' => $recordAt,
            'description' => $description,
            'transport' => $transport,
            'total_price' => (int) round($totalPrice),
            'total_count' => floor($totalCount) === $totalCount ? (int) $totalCount : $totalCount,
            'tax' => $tax,
            'discount_unit_total' => (int) round($discountUnitTotal),
            'items' => $items,
        ];
    }

    private function defaultUnitId(): int
    {
        $units = Connection::endpoints()->units();

        foreach ($units as $unit) {
            if (in_array((string) ($unit['name'] ?? ''), ['عدد', 'unit'], true)) {
                return (int) ($unit['id'] ?? 0);
            }
        }

        return isset($units[0]) ? (int) ($units[0]['id'] ?? 0) : 0;
    }

    private function isPaid(WC_Order $order): bool
    {
        return $order->get_date_paid() !== null
            || in_array($order->get_status(), ['processing', 'completed'], true);
    }

    private function recordAt(WC_Order $order): string
    {
        $paid = $order->get_date_paid();
        $date = $paid !== null ? $paid : $order->get_date_created();

        return $date !== null ? $date->date_i18n('Y-m-d H:i:s') : current_time('mysql');
    }

    private function fail(WC_Order $order, string $message, ?ApiException $exception = null): string
    {
        $context = ['order_id' => $order->get_id(), 'error' => $message];

        if ($exception !== null) {
            $context['status'] = $exception->status();
            $context['errors'] = $exception->errors();
        }

        Logger::error('sync', 'A sell invoice could not be created in Mowj.', $context);
        $order->update_meta_data(self::META_INVOICE_ERROR, $message);
        $order->update_meta_data(FailedInvoices::META_FAILED_AT, current_time('mysql'));
        $order->add_order_note(sprintf('Mowj: %s', $message));
        $order->save();

        return 'failed';
    }
}
