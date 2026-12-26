<?php

declare(strict_types=1);

/**
 * ClientFence: payment gateway fees, as HostBill's Gateway Fees and the WHMCS gateway fee add-ons (owner decisions
 * 2026-11-12). Each gateway may have a percentage and a fixed amount (in the default currency, converted at the
 * portal's exchange rates), taxed or not, and client groups that pay none (its config "fee", saved on the gateway's
 * page). The fee is one line of the invoice (task gateway_fee, titled after the gateway) that follows the invoice's gateway:
 * it is set when an unpaid invoice gets a gateway (issued with one, the client starts paying or sends a receipt, staff
 * change it, a saved method is charged) and replaced or removed when the gateway changes. It is a share of the
 * balance due without the fee, so credit the client applies pays no fee (applyCredit()). Its rel_id stays empty: order
 * code matches invoice lines to orders by rel_id.
 */

namespace ClientFence\Mod\Invoice;

final class GatewayFees
{
    public const TASK = 'gateway_fee';

    /** A gateway's fee settings: {percent, fixed, taxable, exempt_groups}. */
    public static function settings(\Model_PayGateway $gateway): array
    {
        $fee = json_decode((string) $gateway->config, true)['fee'] ?? [];

        return self::clean(is_array($fee) ? $fee : []);
    }

    /** The fee settings as saved from the gateway's page: a percentage of 0-100, a fixed amount of 0 or more. */
    public static function clean(array $fee): array
    {
        $number = static fn (mixed $value): float => is_numeric($value) ? round(max(0.0, (float) $value), 4) : 0.0;

        return [
            'percent' => min(100.0, $number($fee['percent'] ?? 0)),
            'fixed' => round($number($fee['fixed'] ?? 0), 2),
            'taxable' => !empty($fee['taxable']),
            'exempt_groups' => array_values(array_unique(array_map('intval', array_filter((array) ($fee['exempt_groups'] ?? []), 'is_numeric')))),
        ];
    }

    /** The fee of paying $base in $currency with $gateway (client $clientId, or a guest), before tax. */
    public static function fee(\Pimple\Container $di, \Model_PayGateway $gateway, float $base, string $currency, ?int $clientId): float
    {
        if ($base <= 0) {
            return 0.0;
        }
        $terms = self::terms($di, $gateway, $currency, $clientId);

        return round($base * $terms['percent'] / 100 + $terms['fixed'], 2);
    }

    /** What $gateway charges client $clientId (or a guest) in $currency: {percent, fixed, taxable}, no fee for an exempt group. */
    public static function terms(\Pimple\Container $di, \Model_PayGateway $gateway, string $currency, ?int $clientId): array
    {
        $fee = self::settings($gateway);
        if (($fee['percent'] <= 0 && $fee['fixed'] <= 0) || ($clientId !== null && $fee['exempt_groups'] !== []
            && array_intersect(\ClientFence\Mod\Client\Groups::ids($di, $clientId), $fee['exempt_groups']) !== [])) {
            return ['percent' => 0.0, 'fixed' => 0.0, 'taxable' => false];
        }

        return ['percent' => $fee['percent'], 'fixed' => $fee['fixed'] > 0 ? $fee['fixed'] / $di['mod_service']('Currency')->getBaseCurrencyRate($currency) : 0.0, 'taxable' => $fee['taxable']];
    }

    /** What paying $base of $invoice with gateway $gatewayId adds to it: the fee, and its tax when the fee is taxed. */
    public static function charge(\Pimple\Container $di, \Model_Invoice $invoice, int $gatewayId, float $base): float
    {
        $gateway = $di['db']->load('PayGateway', $gatewayId);
        if (!$gateway instanceof \Model_PayGateway || !$gateway->id) {
            return 0.0;
        }
        $fee = self::fee($di, $gateway, $base, (string) $invoice->currency, (int) $invoice->client_id);

        return round($fee + ($fee > 0 && self::settings($gateway)['taxable'] ? self::tax($di, $invoice, $fee) : 0.0), 2);
    }

    /** The invoice's balance due without its fee line: what a fee is a share of. */
    public static function base(\Pimple\Container $di, \Model_Invoice $invoice): float
    {
        return round($di['mod_service']('Invoice')->getBalanceDue($invoice) - self::amount($di, $invoice), 2);
    }

    /** What the fee line adds to the invoice, with its tax (0 without one): account credit pays without it (Service::tryPayWithCredits()). */
    public static function amount(\Pimple\Container $di, \Model_Invoice $invoice): float
    {
        $line = self::line($di, (int) $invoice->id);

        return $line === null ? 0.0 : self::total($di, $invoice, $line);
    }

    /**
     * The tax a taxed $fee adds to an invoice whose taxed lines come to $taxed (before tax) at $rate: the store pages'
     * figure before the invoice exists (paymentMethods(), checkout.js). The tax_adjust cents of tax() cancel out.
     */
    public static function taxOn(float $taxed, float $rate, float $fee): float
    {
        return round(Service::taxOf($taxed + $fee, $rate, 0) - Service::taxOf($taxed, $rate, 0), 2);
    }

    /** The tax a taxed $fee adds to the invoice, rounded once over all its taxed lines as Service::getTax() does. */
    public static function tax(\Pimple\Container $di, \Model_Invoice $invoice, float $fee): float
    {
        $taxed = (float) $di['dbal']->fetchOne("SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ? AND taxed = 1 AND COALESCE(task, '') <> ?", [(int) $invoice->id, self::TASK]);
        $rate = (float) $invoice->taxrate;
        $adjust = (float) $invoice->tax_adjust;

        return round(Service::taxOf($taxed + $fee, $rate, $adjust) - Service::taxOf($taxed, $rate, $adjust), 2);
    }

    /**
     * Sets the fee line of an unpaid invoice for the gateway that is to take its payment ($gatewayId; null removes it)
     * and makes that gateway the invoice's. Add funds invoices carry no fee; a Mass Pay one carries its payment's (MassPay.php).
     */
    public static function apply(\Pimple\Container $di, \Model_Invoice $invoice, ?int $gatewayId): void
    {
        \ClientFence\Tools::withLock($di, 'cf:gateway-fee:' . (int) $invoice->id, static function () use ($di, $invoice, $gatewayId): void {
            $row = $di['dbal']->fetchAssociative('SELECT status, gateway_id FROM invoice WHERE id = ?', [(int) $invoice->id]) ?: [];
            if (($row['status'] ?? null) !== \Model_Invoice::STATUS_UNPAID || ($di['mod_service']('Invoice')->isInvoiceTypeDeposit($invoice) && !MassPay::is($di, (int) $invoice->id))) {
                return;
            }
            if ($gatewayId !== null && (int) $row['gateway_id'] !== $gatewayId) {
                $di['dbal']->update('invoice', ['gateway_id' => $gatewayId, 'updated_at' => date('Y-m-d H:i:s')], ['id' => (int) $invoice->id]);
                $invoice->gateway_id = $gatewayId;
            }
            $gateway = $gatewayId === null ? null : $di['db']->load('PayGateway', $gatewayId);
            $fee = $gateway instanceof \Model_PayGateway && $gateway->id ? self::settings($gateway) : ['percent' => 0, 'fixed' => 0];
            $amount = $fee['percent'] > 0 || $fee['fixed'] > 0 ? self::fee($di, $gateway, self::base($di, $invoice), (string) $invoice->currency, (int) $invoice->client_id) : 0.0;
            $line = self::line($di, (int) $invoice->id);
            if ($amount <= 0) {
                if ($line !== null) {
                    $di['mod_service']('Invoice', 'InvoiceItem')->remove($line);
                }

                return;
            }
            $items = $di['mod_service']('Invoice', 'InvoiceItem');
            // In the client's language, whoever sets it (staff, cron, the client).
            $title = \ClientFence\Translate::with(\ClientFence\Mod\Product\Translations::locale($di['db']->load('Client', (int) $invoice->client_id)?->lang ?: null), static fn (): string => __trans(':gateway fee', [':gateway' => (string) $gateway->name]));
            $taxed = self::settings($gateway)['taxable'];
            if ($line !== null && $line->title === $title && round((float) $line->price, 2) === $amount && (bool) $line->taxed === $taxed) {
                return;
            }
            if ($line !== null) {
                $items->remove($line);
            }
            $items->addNew($invoice, ['title' => $title, 'price' => $amount, 'quantity' => 1, 'taxed' => $taxed, 'task' => self::TASK]);
        });
    }

    /**
     * The payment method the client picks on the invoice page becomes the invoice's, with its fee (as in WHMCS): one
     * the page offers for this unpaid invoice (paymentMethods()), never while a payment is clearing.
     */
    public static function choose(\Pimple\Container $di, \Model_Invoice $invoice, int $gatewayId): void
    {
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            throw new \ClientFence\InformationException('This invoice is already paid or cancelled.');
        }
        $offered = Receipts::paymentMethods($di, 0, (string) $invoice->currency, $di['mod_service']('Invoice', 'Subscription')->isSubscribable($invoice->id), $invoice);
        if (!in_array($gatewayId, array_column($offered, 'id'), true)) {
            throw new \ClientFence\InformationException('Payment method not found', null, 813);
        }
        // Under the saved-card charge's lock: a charge records its payment only after the gateway took it, with the fee.
        \ClientFence\Tools::withLock($di, 'cf:card-charge:' . (int) $invoice->id, static function () use ($di, $invoice, $gatewayId): void {
            if (PendingPayments::forInvoice($di, (int) $invoice->id) !== null) {
                throw new \ClientFence\InformationException('A payment for this invoice is still clearing.');
            }
            self::apply($di, $invoice, $gatewayId);
        });
    }

    /** Removes the fee line of an unpaid invoice (credit pays without a fee): the amount it took off, with its tax. */
    public static function remove(\Pimple\Container $di, \Model_Invoice $invoice): float
    {
        $line = self::line($di, (int) $invoice->id);
        if ($line === null || $di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [(int) $invoice->id]) !== \Model_Invoice::STATUS_UNPAID) {
            return 0.0;
        }
        $total = self::total($di, $invoice, $line);
        $di['mod_service']('Invoice', 'InvoiceItem')->remove($line);

        return $total;
    }

    /** What the fee line adds to the invoice: its price and the tax it adds to the invoice's tax. */
    private static function total(\Pimple\Container $di, \Model_Invoice $invoice, \Model_InvoiceItem $line): float
    {
        $price = (float) $line->price * (float) $line->quantity;

        return round($price + ($line->taxed ? self::tax($di, $invoice, $price) : 0.0), 2);
    }

    private static function line(\Pimple\Container $di, int $invoiceId): ?\Model_InvoiceItem
    {
        $line = $di['db']->findOne('InvoiceItem', 'invoice_id = ? AND type = ? AND task = ?', [$invoiceId, \Model_InvoiceItem::TYPE_CUSTOM, self::TASK]);

        return $line instanceof \Model_InvoiceItem ? $line : null;
    }
}
