<?php

declare(strict_types=1);

/**
 * ClientFence: automatic payments with saved cards and saved PayPal accounts, as WHMCS charges a payment method on
 * file (owner decisions 2026-11-06 and 2026-11-07). A client saves a Stripe card or their PayPal account (PayPal
 * Email with its REST API keys and "Saved PayPal accounts" on), agrees to a PayPal billing agreement (PayPal Auto-Pay),
 * or saves a card on PayTabs' or eWAY's payment page (PayTabs, eWAY) or a card or bank account at Mollie (Mollie) or sets up a Direct Debit on GoCardless' page, when paying an invoice or on the client area's Payment methods page (/payment-methods). Each gateway keeps the saved method in pay_gateway_customer
 * (default_payment_method); the one the client saved or chose last (auto_pay_at, the primary one) pays. The cron charges it
 * for unpaid invoices, whatever their payment method, except one the client pays by transfer (a manual method); when it is
 * refused, the client's other saved methods are tried at once (card_try_other_methods, on by default; CF-470): the
 * invoice's own gateway's first. Both the set number of days before the due date (bank debits can have their own number, CF-778), then
 * every set number of days up to the set number of retries (invoice_card_charge counts the tries). A failed try
 * emails the client (mod_invoice_card_failed). Invoices of orders that a gateway subscription pays are left to it.
 * Staff can charge the saved method from the invoice page. A client with Disable CC Processing on (client.auto_charge 0,
 * WHMCS) is never charged by the cron, and their PayPal subscriptions are kept.
 */

namespace ClientFence\Mod\Invoice;

use ClientFence\InformationException;
use ClientFence\Site;

final class SavedCards
{
    /** invoice_card_charge.attempts of an invoice that is never charged automatically again (hold()). */
    private const HELD = 99;

    /** {days_before, debit_days_before, every, retries, try_others} from the Invoices settings page. */
    public static function settings(\Pimple\Container $di): array
    {
        $config = $di['mod_service']('extension')->getConfig('mod_invoice');
        // Before the retry count, card_retries switched the two retries on or off.
        $retries = $config['card_retry_count'] ?? ((string) ($config['card_retries'] ?? '1') === '0' ? 0 : 2);

        $days = max(0, min(30, (int) ($config['card_days_before'] ?? 0)));
        $debitDays = (string) ($config['card_debit_days_before'] ?? '');

        return [
            'days_before' => $days,
            // ClientFence core patch (CF-778): a bank debit's own number; empty = as cards.
            'debit_days_before' => $debitDays === '' ? $days : max(0, min(30, (int) $debitDays)),
            'every' => max(1, min(30, (int) ($config['card_retry_every'] ?? 7))),
            'retries' => max(0, min(5, (int) $retries)),
            'try_others' => (string) ($config['card_try_other_methods'] ?? '1') !== '0',
        ];
    }

    public static function saveSettings(\Pimple\Container $di, array $data): void
    {
        $days = filter_var($data['card_days_before'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 30]]);
        if ($days === false) {
            throw new InformationException('Days before the due date must be a whole number from 0 to 30.');
        }
        $debitDays = $data['card_debit_days_before'] ?? '';
        if ($debitDays !== '' && ($debitDays = filter_var($debitDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 30]])) === false) {
            throw new InformationException('Days before the due date for bank debits must be empty or a whole number from 0 to 30.');
        }
        $every = filter_var($data['card_retry_every'] ?? 7, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 30]]);
        if ($every === false) {
            throw new InformationException('Days between retries must be a whole number from 1 to 30.');
        }
        $retries = filter_var($data['card_retry_count'] ?? 2, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 5]]);
        if ($retries === false) {
            throw new InformationException('Retries must be a whole number from 0 to 5.');
        }
        $extension = $di['mod_service']('extension');
        $extension->setConfig(array_merge($extension->getConfig('mod_invoice'), [
            'card_days_before' => (string) $days,
            'card_retry_every' => (string) $every,
            'card_retry_count' => (string) $retries,
            'ext' => 'mod_invoice',
        ], isset($data['card_try_other_methods']) ? ['card_try_other_methods' => (string) $data['card_try_other_methods'] === '0' ? '0' : '1'] : [],
            isset($data['card_debit_days_before']) ? ['card_debit_days_before' => (string) $debitDays] : []));
        $di['logger']->info('Invoice: saved payment methods are charged %s days before the due date, retried %s times every %s days', $days, $retries, $every);
    }

    /** The enabled Stripe payment gateway's adapter, or null. */
    public static function stripe(\Pimple\Container $di, ?Site $site = null): ?\Payment_Adapter_Stripe
    {
        $adapter = self::adapter($di, 'Stripe', $site);

        return $adapter instanceof \Payment_Adapter_Stripe ? $adapter : null;
    }

    /**
     * The enabled PayPal Auto-Pay gateway's adapter (billing agreements), or null; with $saving also null when its
     * "Automatic payments" are off, as mollie().
     */
    public static function autopay(\Pimple\Container $di, bool $saving = true, ?Site $site = null, int $gatewayId = 0): ?\Payment_Adapter_PayPalAutoPay
    {
        $adapter = self::adapter($di, 'PayPalAutoPay', $site, $gatewayId);

        return $adapter instanceof \Payment_Adapter_PayPalAutoPay && (!$saving || $adapter->option('saved_methods')) ? $adapter : null;
    }

    /** The enabled PayTabs gateway's adapter (cards saved on PayTabs' page), or null; with $saving also null when its "Saved cards" are off, as mollie(). */
    public static function paytabs(\Pimple\Container $di, bool $saving = true, ?Site $site = null, int $gatewayId = 0): ?\Payment_Adapter_PayTabs
    {
        $adapter = self::adapter($di, 'PayTabs', $site, $gatewayId);

        return $adapter instanceof \Payment_Adapter_PayTabs && (!$saving || $adapter->option('saved_methods')) ? $adapter : null;
    }

    /** The enabled eWAY gateway's adapter (cards saved on eWAY's page), or null; with $saving also null when its "Saved cards" are off, as mollie(). */
    public static function eway(\Pimple\Container $di, bool $saving = true, ?Site $site = null, int $gatewayId = 0): ?\Payment_Adapter_Eway
    {
        $adapter = self::adapter($di, 'Eway', $site, $gatewayId);

        return $adapter instanceof \Payment_Adapter_Eway && (!$saving || $adapter->option('saved_methods')) ? $adapter : null;
    }

    /** The enabled GoCardless gateway's adapter (Direct Debits set up on GoCardless' page), or null. */
    public static function gocardless(\Pimple\Container $di, ?Site $site = null): ?\Payment_Adapter_GoCardless
    {
        $adapter = self::adapter($di, 'GoCardless', $site);

        return $adapter instanceof \Payment_Adapter_GoCardless ? $adapter : null;
    }

    /**
     * The enabled Mollie gateway's adapter (methods saved at Mollie), or null; with $saving (charging, saving, the Payment
     * methods page) also null when its "Saved payment methods" are off.
     */
    public static function mollie(\Pimple\Container $di, bool $saving = true, ?Site $site = null, int $gatewayId = 0): ?\Payment_Adapter_Mollie
    {
        $adapter = self::adapter($di, 'Mollie', $site, $gatewayId);

        return $adapter instanceof \Payment_Adapter_Mollie && (!$saving || $adapter->option('saved_methods')) ? $adapter : null;
    }

    /** The enabled PayPal Email gateway's adapter when clients can save their PayPal account, or null. */
    public static function paypal(\Pimple\Container $di, ?Site $site = null): ?\Payment_Adapter_PayPalEmail
    {
        $adapter = self::adapter($di, 'PayPalEmail', $site);

        return $adapter instanceof \Payment_Adapter_PayPalEmail && $adapter->canVault() ? $adapter : null;
    }

    /**
     * Whether the invoice's site saves methods on this gateway: on the first one of its kind only, the one the Payment methods
     * page and the automatic charges use (adapters()). Another one of the same kind takes single payments (CF-346).
     */
    public static function saves(\Pimple\Container $di, \Model_Invoice $invoice, string $code, int $gatewayId): bool
    {
        return (int) self::gateway($di, $code, Site::forRecord($di, 'invoice', (int) $invoice->id))?->id === $gatewayId;
    }

    /**
     * Whether a client can pay with this gateway on $site (default the current one): every GoCardless payment sets up a
     * Direct Debit, which only the first GoCardless gateway of the site can keep (saves()).
     */
    public static function payable(\Pimple\Container $di, \Model_PayGateway $gateway, ?Site $site): bool
    {
        return $gateway->gateway !== 'GoCardless' || (int) self::gateway($di, 'GoCardless', $site)?->id === (int) $gateway->id;
    }

    private static function adapter(\Pimple\Container $di, string $code, ?Site $site = null, int $gatewayId = 0): ?object
    {
        $gateway = self::gateway($di, $code, $site, $gatewayId);

        return $gateway === null ? null : $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
    }

    /** The enabled gateway of this kind that the site offers: the one asked for ($gatewayId), or the first. */
    private static function gateway(\Pimple\Container $di, string $code, ?Site $site, int $gatewayId = 0): ?\Model_PayGateway
    {
        // Staff and cron need the site's own gateways even when staff can see every gateway.
        $visible = Site::visible($di, 'gateway', $site, true);
        if ($visible === []) {
            return null;
        }
        $offered = $visible === null ? '' : ' AND id IN (' . implode(',', $visible) . ')';
        $asked = $gatewayId > 0 ? ' AND id = ' . $gatewayId : '';
        $gateway = $di['db']->findOne('PayGateway', 'gateway = ? AND enabled = 1' . $offered . $asked . ' ORDER BY id', [$code]);

        return $gateway instanceof \Model_PayGateway ? $gateway : null;
    }

    /**
     * The gateway a payment was started with, for its return: the one of this kind that the return names, also when staff
     * turned it off or took it off the site meanwhile (only a start checks that). The payment is read back with this
     * gateway's own keys, so a return changed to name another account finds none. A return that names no gateway: the
     * site's first.
     *
     * @template T of object
     *
     * @param class-string<T> $class the kind's adapter
     *
     * @return T|null
     */
    public static function started(\Pimple\Container $di, string $class, \Model_Invoice $invoice, int $gatewayId): ?object
    {
        $code = substr($class, strlen('Payment_Adapter_'));
        $gateway = $gatewayId > 0
            ? $di['db']->findOne('PayGateway', 'gateway = ? AND id = ?', [$code, $gatewayId])
            : self::gateway($di, $code, Site::forRecord($di, 'invoice', (int) $invoice->id));
        $adapter = $gateway instanceof \Model_PayGateway ? $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway) : null;

        return $adapter instanceof $class ? $adapter : null;
    }

    /** @return list<\Payment_Adapter_Stripe|\Payment_Adapter_PayPalEmail|\Payment_Adapter_PayPalAutoPay|\Payment_Adapter_PayTabs|\Payment_Adapter_Eway|\Payment_Adapter_Mollie|\Payment_Adapter_GoCardless> the gateways that charge saved methods */
    public static function adapters(\Pimple\Container $di, ?Site $site = null): array
    {
        return array_values(array_filter([self::stripe($di, $site), self::paypal($di, $site), self::autopay($di, true, $site), self::paytabs($di, true, $site), self::eway($di, true, $site), self::mollie($di, true, $site), self::gocardless($di, $site)]));
    }

    /** @return list<\Payment_Adapter_Stripe|\Payment_Adapter_PayPalEmail|\Payment_Adapter_PayPalAutoPay|\Payment_Adapter_PayTabs|\Payment_Adapter_Eway|\Payment_Adapter_Mollie|\Payment_Adapter_GoCardless> */
    public static function all(\Pimple\Container $di): array
    {
        $adapters = [];
        foreach ($di['db']->find('PayGateway', "enabled = 1 AND gateway IN ('Stripe', 'PayPalEmail', 'PayPalAutoPay', 'PayTabs', 'Eway', 'Mollie', 'GoCardless') ORDER BY id") as $gateway) {
            $adapter = $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
            // Their "Saved payment methods", "Saved cards" or "Automatic payments" off: nothing saved is offered or charged.
            if (($adapter instanceof \Payment_Adapter_PayPalEmail && !$adapter->canVault())
                || (($adapter instanceof \Payment_Adapter_Mollie || $adapter instanceof \Payment_Adapter_PayPalAutoPay || $adapter instanceof \Payment_Adapter_PayTabs || $adapter instanceof \Payment_Adapter_Eway) && !$adapter->option('saved_methods'))) {
                continue;
            }
            $adapters[] = $adapter;
        }

        return $adapters;
    }

    /**
     * The method that pays the client's invoices: the saved one the client saved or chose last.
     * {adapter, payment_method, card (its label)}, or null.
     */
    public static function method(\Pimple\Container $di, int $clientId, ?Site $site = null): ?array
    {
        $method = null;
        foreach (self::adapters($di, $site) as $adapter) {
            $saved = $adapter->savedCard($clientId);
            if ($saved !== null && ($method === null || (string) ($saved['auto_pay_at'] ?? '') > (string) ($method['auto_pay_at'] ?? ''))) {
                $method = $saved + ['adapter' => $adapter];
            }
        }

        return $method;
    }

    /** The client's method for automatic charges: {adapter, payment_method, card}, or null. */
    public static function card(\Pimple\Container $di, int $clientId, ?Site $site = null): ?array
    {
        return self::method($di, $clientId, $site);
    }

    /** The saved method of a gateway's client ({payment_method, card, auto_pay_at}), or null (the adapters' savedCard()). */
    public static function saved(\Pimple\Container $di, int $gatewayId, bool $testMode, int $clientId): ?array
    {
        $row = $di['dbal']->fetchAssociative(
            'SELECT default_payment_method, default_card, auto_pay_at FROM pay_gateway_customer WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ? AND saved_cards = 1',
            [$gatewayId, $clientId, (int) $testMode]
        );

        return is_array($row) && (string) $row['default_payment_method'] !== ''
            ? ['payment_method' => (string) $row['default_payment_method'], 'card' => (string) $row['default_card'], 'auto_pay_at' => (string) $row['auto_pay_at']]
            : null;
    }

    /** Keeps a saved PayPal account (one per client and gateway) as the method that pays the client's invoices. */
    public static function remember(\Pimple\Container $di, int $gatewayId, bool $testMode, int $clientId, string $customerId, string $paymentMethod, string $label): void
    {
        $key = [$gatewayId, $clientId, (int) $testMode];
        $now = date('Y-m-d H:i:s');
        if ($di['dbal']->executeStatement(
            'UPDATE pay_gateway_customer SET external_customer_id = ?, saved_cards = 1, default_payment_method = ?, default_card = ?, auto_pay_at = ?, updated_at = ? WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ?',
            [$customerId, $paymentMethod, mb_substr($label, 0, 100), $now, $now, ...$key]
        ) === 0) {
            $di['dbal']->insert('pay_gateway_customer', [
                'pay_gateway_id' => $gatewayId, 'client_id' => $clientId, 'test_mode' => (int) $testMode, 'external_customer_id' => $customerId, 'saved_cards' => 1,
                'default_payment_method' => $paymentMethod, 'default_card' => mb_substr($label, 0, 100), 'auto_pay_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** Makes a gateway's saved method the one that pays the client's invoices. */
    public static function choose(\Pimple\Container $di, int $gatewayId, bool $testMode, int $clientId): void
    {
        $di['dbal']->executeStatement('UPDATE pay_gateway_customer SET auto_pay_at = ? WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ?', [date('Y-m-d H:i:s'), $gatewayId, $clientId, (int) $testMode]);
    }

    private static function chargeableInvoicesSql(): string
    {
        return "FROM invoice i
                  JOIN pay_gateway_customer g ON g.client_id = i.client_id AND g.pay_gateway_id = ? AND g.test_mode = ? AND g.saved_cards = 1
                       AND g.default_payment_method IS NOT NULL AND g.default_payment_method <> ''
                  JOIN client cl ON cl.id = i.client_id AND cl.auto_charge = 1
                  LEFT JOIN invoice_card_charge c ON c.invoice_id = i.id
                 WHERE i.status = 'unpaid' AND i.approved = 1 AND i.due_at IS NOT NULL
                   AND NOT " . PendingPayments::sql('i.id') . '
                   AND NOT ' . MassPay::sql('i.id') . "
                   AND NOT EXISTS (SELECT 1 FROM invoice_item ii
                         JOIN invoice_item si ON si.type = ii.type AND si.rel_id = ii.rel_id
                         JOIN subscription s ON s.rel_type = 'invoice' AND s.rel_id = si.invoice_id AND s.status = 'active'
                        WHERE ii.invoice_id = i.id AND ii.type = 'order')";
    }

    /**
     * The saved methods the cron charges an invoice with, in order ({adapter, payment_method, card, auto_pay_at}; CF-470):
     * the client's primary one (as method()), then the one on the invoice's own gateway, then the rest, newest first; with
     * card_try_other_methods off, only the account's primary one (on any site) or else the own gateway's. Only gateways the invoice's site saves methods on, its
     * products' categories allow and that take its currency; none for an invoice on a manual method (the client pays it by
     * transfer: a receipt sets it, Receipts.php).
     */
    public static function methods(\Pimple\Container $di, \Model_Invoice $invoice, ?Site $site): array
    {
        $own = (int) $invoice->gateway_id;
        $adapters = self::adapters($di, $site);
        // A gateway that saves methods is never a manual one: no need to look.
        if ($own > 0 && !in_array($own, array_map(static fn (object $adapter): int => $adapter->gatewayId(), $adapters), true) && PaymentReversal::isCustom($di, $own)) {
            return [];
        }
        $methods = [];
        foreach ($adapters as $adapter) {
            $saved = $adapter->savedCard((int) $invoice->client_id);
            if ($saved !== null) {
                $methods[] = $saved + ['adapter' => $adapter];
            }
        }
        // Newest first; the sort is stable, so on a tie the first adapter leads, as in method().
        usort($methods, static fn (array $a, array $b): int => (string) ($b['auto_pay_at'] ?? '') <=> (string) ($a['auto_pay_at'] ?? ''));
        $at = array_search($own, array_map(static fn (array $method): int => $method['adapter']->gatewayId(), $methods), true);
        if ($at > 1) {
            array_splice($methods, 1, 0, array_splice($methods, $at, 1));
        }
        // Without the fallback: the account's primary method (newest on any site), or the own gateway's when it cannot pay this invoice.
        $tryOthers = self::settings($di)['try_others'];
        if (!$tryOthers) {
            $primary = null;
            foreach (self::all($di) as $adapter) {
                $saved = $adapter->savedCard((int) $invoice->client_id);
                if ($saved !== null && ($primary === null || (string) ($saved['auto_pay_at'] ?? '') > $primary[1])) {
                    $primary = [$adapter->gatewayId(), (string) ($saved['auto_pay_at'] ?? '')];
                }
            }
            $methods = array_filter($methods, static fn (array $method): bool => in_array($method['adapter']->gatewayId(), [$primary[0] ?? null, $own], true));
        }
        // Only methods the invoice's product categories allow and whose gateway takes its currency; not the checkout switch (allow_single).
        $allowed = $methods === [] ? null : ServicePayGateway::invoiceCategoryGateways($di, $invoice);
        $gateways = $di['mod_service']('Invoice', 'PayGateway');
        $methods = array_values(array_filter($methods, static fn (array $method): bool => ($allowed === null || in_array($method['adapter']->gatewayId(), $allowed, true))
            && $gateways->acceptsCurrency($di['db']->load('PayGateway', $method['adapter']->gatewayId()), (string) $invoice->currency)));

        return $tryOthers ? $methods : array_slice($methods, 0, 1);
    }

    public static function nextCharge(\Pimple\Container $di, \Model_Invoice $invoice): ?array
    {
        $clientId = (int) $invoice->client_id;
        $method = self::methods($di, $invoice, Site::forRecord($di, 'invoice', (int) $invoice->id))[0] ?? null;
        $adapter = $method['adapter'] ?? null;
        if ($method === null || $di['dbal']->fetchOne(
            'SELECT 1 ' . self::chargeableInvoicesSql() . ' AND i.id = ? AND c.invoice_id IS NULL',
            [$adapter->gatewayId(), (int) $adapter->testMode(), (int) $invoice->id]
        ) === false) {
            return null;
        }
        if (self::creditPays($di, $invoice)) {
            return null;
        }

        $chargeOn = max(date('Y-m-d'), self::tryDate((string) $invoice->due_at, 0, self::settings($di), self::isBankDebit($adapter, (string) $method['card'])));
        $card = $method['card'];
        $expired = self::expiredBy($card, $chargeOn);
        // A bank renews a Stripe card at Stripe, not in our label: read it again; when Stripe fails, no warning.
        if ($expired && $adapter instanceof \Payment_Adapter_Stripe) {
            $fresh = $adapter->refreshedCardLabel($clientId);
            $card = $fresh ?? $card;
            $expired = $fresh !== null && self::expiredBy($fresh, $chargeOn);
        }

        return ['method' => $card, 'charge_on' => $chargeOn, 'expired' => $expired];
    }

    /**
     * Whether the cron's credit run (Service::doBatchPayWithCredits()) will pay the invoice from account credit before any
     * charge: the same checks as Service::tryPayWithCredits() for a new invoice (no "Do not apply credit", not Add funds, the
     * client's currency, the free balance covers it without the gateway fee).
     */
    private static function creditPays(\Pimple\Container $di, \Model_Invoice $invoice): bool
    {
        $id = (int) $invoice->id;
        $clientId = (int) $invoice->client_id;
        if ($di['dbal']->fetchOne("SELECT 1 FROM extension_meta WHERE extension = 'mod_invoice' AND meta_key = 'no_auto_credit' AND rel_id = ?", [(string) $id]) !== false
            || $di['dbal']->fetchOne('SELECT 1 FROM invoice_item WHERE invoice_id = ? AND type = ? LIMIT 1', [$id, \Model_InvoiceItem::TYPE_DEPOSIT]) !== false) {
            return false;
        }
        $client = $di['db']->load('Client', $clientId);
        if (strtoupper((string) $client->currency) !== strtoupper((string) $invoice->currency)) {
            return false;
        }
        $service = $di['mod_service']('Invoice');
        $balance = $di['mod_service']('Client', 'Balance')->getClientBalance($client) - $service->getReservedCredit($clientId, $id);

        return round($balance, 2) >= round($service->getTotalWithTax($invoice) - GatewayFees::amount($di, $invoice), 2);
    }

    /**
     * Whether a saved card's label ends in an expiry month ("(12/2027)", or eWAY's "(12/28)") that is over before $day.
     * Stripe, PayTabs and eWAY write that end on their card labels; labels without it (PayPal, bank debits, Mollie) never expire.
     */
    public static function expiredBy(string $label, string $day): bool
    {
        if (preg_match('#\((\d{1,2})/(\d{2}|\d{4})\)$#', $label, $expiry) !== 1) {
            return false;
        }
        $year = (int) $expiry[2] + (strlen($expiry[2]) === 2 ? 2000 : 0);

        return date('Y-m-t', mktime(0, 0, 0, (int) $expiry[1], 1, $year)) < substr($day, 0, 10);
    }

    /** From the cron: charges the saved method of every invoice whose next try is due today (clients with auto_charge on). */
    public static function runDue(\Pimple\Container $di): void
    {
        $adapters = [];
        foreach ([null, ...array_keys(Site::names($di))] as $key) {
            foreach (self::adapters($di, Site::byKey($di, $key)) as $adapter) {
                $adapters[$adapter->gatewayId()] = $adapter;
            }
        }
        if ($adapters === []) {
            return;
        }
        foreach ($adapters as $adapter) {
            if ($adapter instanceof \Payment_Adapter_PayPalEmail) {
                self::endPaypalSubscriptions($di, $adapter);
            }
        }
        $settings = self::settings($di);
        foreach ($adapters as $adapter) {
            $rows = $di['dbal']->fetchAllAssociative(
                'SELECT i.id, i.client_id, i.due_at, i.gateway_id, g.default_card, COALESCE(c.attempts, 0) AS attempts ' . self::chargeableInvoicesSql() . '
                    AND COALESCE(c.attempts, 0) < ?
                    AND (c.last_attempt_at IS NULL OR c.last_attempt_at < ?)
                  ORDER BY i.id',
                // Tries at least the retry gap apart, also for an invoice long overdue when the method was saved.
                [$adapter->gatewayId(), (int) $adapter->testMode(), 1 + $settings['retries'], date('Y-m-d', strtotime('-' . ($settings['every'] - 1) . ' days'))]
            );
            $today = date('Y-m-d');
            foreach ($rows as $row) {
                if (self::tryDate((string) $row['due_at'], (int) $row['attempts'], $settings, self::isBankDebit($adapter, (string) $row['default_card'])) > $today) {
                    continue;
                }
                $invoice = $di['db']->load('Invoice', (int) $row['id']);
                // Only gateways the invoice's site saves methods on: the client sees and removes those on its Payment methods page.
                $methods = $invoice instanceof \Model_Invoice ? array_column(self::methods($di, $invoice, Site::forRecord($di, 'invoice', (int) $row['id'])), 'adapter') : [];
                // Each saved method's gateway reads the invoice: it is charged once, in its primary method's turn.
                if (($methods[0] ?? null)?->gatewayId() !== $adapter->gatewayId()) {
                    continue;
                }
                self::charge($di, $invoice, $methods[0], false, false, array_slice($methods, 1));
            }
        }
    }

    /**
     * As WHMCS, a client who saved their PayPal account no longer needs their PayPal subscriptions: they are cancelled
     * (PayPal emails the client) and the saved account pays the renewal invoices.
     */
    private static function endPaypalSubscriptions(\Pimple\Container $di, \Payment_Adapter_PayPalEmail $paypal): void
    {
        $ids = $di['dbal']->fetchFirstColumn(
            "SELECT s.id FROM subscription s JOIN pay_gateway_customer g ON g.client_id = s.client_id AND g.pay_gateway_id = s.pay_gateway_id AND g.test_mode = ?
               JOIN client cl ON cl.id = s.client_id AND cl.auto_charge = 1
              WHERE s.pay_gateway_id = ? AND s.status = 'active' AND s.sid IS NOT NULL AND s.sid <> '' AND g.saved_cards = 1
                AND g.default_payment_method IS NOT NULL AND g.default_payment_method <> ''
                AND (s.updated_at IS NULL OR s.updated_at < ?)",
            // A subscription PayPal refused to cancel is tried again a day later, not every cron run.
            [(int) $paypal->testMode(), $paypal->gatewayId(), date('Y-m-d H:i:s', strtotime('-1 day'))]
        );
        foreach ($ids as $id) {
            $subscription = $di['db']->load('Subscription', (int) $id);
            try {
                $di['mod_service']('Invoice', 'Subscription')->cancel($subscription);
                $di['logger']->info('Subscription #%s (%s): cancelled at PayPal, the saved PayPal account pays from now on', $id, $subscription->sid);
            } catch (\Throwable $e) {
                $di['dbal']->executeStatement('UPDATE subscription SET updated_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), (int) $id]);
                $di['logger']->warning('Subscription #%s (%s): not cancelled at PayPal: %s', $id, $subscription->sid, $e->getMessage());
            }
        }
    }

    /**
     * ClientFence core patch (CF-778): whether a saved method is a bank debit: every GoCardless one; at Stripe and Mollie by
     * the start of the label their adapters save ("BECS Direct Debit ...", "SEPA NL…1234"; cards and PayPal start otherwise).
     */
    private static function isBankDebit(object $adapter, string $label): bool
    {
        return $adapter instanceof \Payment_Adapter_GoCardless || preg_match('/^(BECS|SEPA|Bacs) /', $label) === 1;
    }

    /** The day of a try (0 = the first) for an invoice due on $dueAt; $debit: with a bank debit's own days before. */
    public static function tryDate(string $dueAt, int $try, array $settings, bool $debit = false): string
    {
        return date('Y-m-d', strtotime(substr($dueAt, 0, 10) . ' ' . ($try * $settings['every'] - $settings[$debit ? 'debit_days_before' : 'days_before']) . ' days'));
    }

    /**
     * Charges the saved method for the invoice's balance and records the payment: {paid, error}. A try of the cron
     * counts towards the retries and a failure emails the client; staff tries do neither. $others (methods()' adapters)
     * are charged in turn after a clear refusal, in the same try: one attempt counted, one email when all are refused.
     * With card_try_other_methods on, a cron try also charges a refused Stripe method's other cards at Stripe (cards()) next.
     * $started: the client is back from the provider's page (started()), so whether the gateway is offered was checked before.
     */
    public static function charge(\Pimple\Container $di, \Model_Invoice $invoice, \Payment_Adapter_Stripe|\Payment_Adapter_PayPalEmail|\Payment_Adapter_PayPalAutoPay|\Payment_Adapter_PayTabs|\Payment_Adapter_Eway|\Payment_Adapter_Mollie|\Payment_Adapter_GoCardless $adapter, bool $byStaff, bool $byClient = false, array $others = [], bool $started = false): array
    {
        return \ClientFence\Tools::withLock($di, 'cf:card-charge:' . (int) $invoice->id, static function () use ($di, $invoice, $adapter, $byStaff, $byClient, $others, $started): array {
            $db = $di['dbal'];
            $row = $db->fetchAssociative('SELECT status, approved, gateway_id FROM invoice WHERE id = ?', [(int) $invoice->id]) ?: [];
            if (($row['status'] ?? null) !== \Model_Invoice::STATUS_UNPAID) {
                return ['paid' => false, 'error' => __trans('This invoice is already paid or cancelled.')];
            }
            if (!$row['approved']) {
                return ['paid' => false, 'error' => __trans('This invoice is a draft. Approve it before charging it.')];
            }
            if (PendingPayments::forInvoice($di, (int) $invoice->id) !== null) {
                return ['paid' => false, 'error' => __trans('A payment for this invoice is still clearing.')];
            }
            // The client's own Pay now is a new payment: only with a gateway the invoice page offers (Receipts::paymentMethods()).
            if ($byClient && !$started && (!\ClientFence\Site::shows($di, 'gateway', $adapter->gatewayId(), \ClientFence\Site::forRecord($di, 'invoice', (int) $invoice->id))
                || $di['mod_service']('Invoice', 'PayGateway')->enabledFor($adapter->gatewayId(), (string) $invoice->currency) === null)) {
                return ['paid' => false, 'error' => __trans('Payment method not found')];
            }
            // A cron try leaves an invoice whose payment method changed after runDue chose its saved methods (the client chose
            // to pay another way, a receipt sent meanwhile).
            if (!$byStaff && (int) $row['gateway_id'] !== (int) $invoice->gateway_id) {
                return ['paid' => false, 'error' => null];
            }
            $allowed = $started ? null : ServicePayGateway::invoiceCategoryGateways($di, $invoice);
            if ($allowed !== null && !in_array($adapter->gatewayId(), $allowed, true)) {
                $di['logger']->info(sprintf('Invoice #%s: skipped saved payment method #%s excluded by product categories.', $invoice->id, $adapter->gatewayId()));

                return ['paid' => false, 'error' => __trans('Payment method not found')];
            }
            $attempt = (int) $db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = ?', [(int) $invoice->id]);
            // Held after runDue read it (a staff charge PayPal holds): a cron try would charge twice.
            if (!$byStaff && $attempt >= self::HELD) {
                return ['paid' => false, 'error' => null];
            }
            // The client's own "Pay now" never charges again while a payment may be taken (staff may, on purpose).
            if ($byClient && $attempt >= self::HELD) {
                return ['paid' => false, 'error' => __trans('A payment for this invoice is still clearing.')];
            }
            // A lapsed or retired brand's invoice waits untried (Site::on() below refuses it): no attempt counted, not held.
            if (!$byClient) {
                try {
                    \ClientFence\Site::byKeyStrict($di, \ClientFence\Site::storedKey($di, 'invoice', (int) $invoice->id, preservePrimary: true));
                } catch (\ClientFence\SiteUnavailableException $e) {
                    return ['paid' => false, 'error' => $e->getMessage()];
                }
            }
            if (!$byStaff && $db->executeStatement('UPDATE invoice_card_charge SET attempts = attempts + 1, last_attempt_at = ? WHERE invoice_id = ?', [date('Y-m-d H:i:s'), (int) $invoice->id]) === 0) {
                $db->insert('invoice_card_charge', ['invoice_id' => (int) $invoice->id, 'attempts' => 1, 'last_attempt_at' => date('Y-m-d H:i:s')]);
            }
            // {adapter, Stripe payment method (null: the saved one), its label}
            $methods = array_map(static fn ($method): array => [$method, null, null], [$adapter, ...$others]);
            $tryOthers = !$byStaff && self::settings($di)['try_others'];
            $gatewayBefore = $invoice->gateway_id === null ? null : (int) $invoice->gateway_id;
            $paymentId = $card = ''; // set by the loop's break; every other way out returns
            for ($i = 0; isset($methods[$i]); ++$i) {
                /**
                 * @var ?string $paymentMethod
                 * @var ?string $card
                 */
                [$adapter, $paymentMethod, $card] = $methods[$i];
                // The saved method's gateway takes the payment, with its fee (GatewayFees.php).
                GatewayFees::apply($di, $invoice, $adapter->gatewayId());
                $card ??= (string) ($adapter->savedCard((int) $invoice->client_id)['card'] ?? '');
                // Held while it is charged: a process that stops before the answer leaves it held, never charged again automatically (CF-770).
                $before = $db->fetchAssociative('SELECT attempts, last_attempt_at FROM invoice_card_charge WHERE invoice_id = ?', [(int) $invoice->id]);
                $held = ['invoice_id' => (int) $invoice->id, 'last_error' => 'The charge was started and has no result yet.'];
                self::hold($di, (int) $invoice->id, $held['last_error']);

                try {
                    $reference = $byStaff ? 'staff_' . time() : 'attempt_' . ($attempt + 1);
                    $charge = static fn (): string => $paymentMethod === null ? $adapter->chargeSavedCard($invoice, $reference) : $adapter->chargeSavedCard($invoice, $reference, $paymentMethod);
                    // The client's own Pay now stays where the payer is; cron and staff charge on the invoice's site (ClientFence\Site::on()).
                    $paymentId = $byClient ? $charge() : \ClientFence\Site::on($di, 'invoice', (int) $invoice->id, $charge);
                    break;
                } catch (\Throwable $e) {
                    $error = $e instanceof InformationException ? $e->getMessage() : __trans('The payment service did not answer. Please try again later.');
                    if ($e instanceof InformationException) {
                        // Nothing was taken: as it was before this charge, unless a payment made meanwhile holds it (hold()).
                        $before === false ? $db->delete('invoice_card_charge', $held) : $db->update('invoice_card_charge', ['last_error' => mb_substr($error, 0, 255)] + $before, $held);
                    } else {
                        // Maybe taken without an answer (a timeout): a new try could charge twice (owner decision 2026-11-07).
                        self::hold($di, (int) $invoice->id, 'No answer: ' . $e->getMessage());
                    }
                    $di['logger']->warning('Invoice #%s: charging the saved method %s failed: %s', $invoice->id, $card, $e->getMessage());
                    // An InformationException means nothing was taken (the provider refused, or this method cannot pay it): the next may.
                    $failed ??= [$card, $error];
                    // Only Stripe keeps several of a client's methods on one gateway: its others are tried right after its saved one (CF-472).
                    if ($tryOthers && $e instanceof InformationException && $paymentMethod === null && $adapter instanceof \Payment_Adapter_Stripe) {
                        try {
                            $cards = $adapter->cards((int) $invoice->client_id);
                        } catch (\Throwable $listing) {
                            $cards = [];
                            $di['logger']->warning('Invoice #%s: the client\'s other Stripe methods were not read: %s', $invoice->id, $listing->getMessage());
                        }
                        $stripeOthers = array_map(static fn (array $other): array => [$adapter, $other['id'], $other['card']], array_filter($cards, static fn (array $other): bool => !$other['default']));
                        array_splice($methods, $i + 1, 0, $stripeOthers);
                    }
                    if ($e instanceof InformationException && isset($methods[$i + 1])) {
                        continue;
                    }
                    if (!$byStaff && $e instanceof InformationException) {
                        // All refused: the invoice keeps its own payment method and fee, not the last one tried (CF-470).
                        if ($gatewayBefore !== null && $gatewayBefore !== $adapter->gatewayId()) {
                            GatewayFees::apply($di, $invoice, $gatewayBefore);
                        }
                        // The primary method's refusal: the one the client looks after.
                        self::emailFailure($di, $invoice, $failed[0], $failed[1], $attempt + 1);
                    }

                    return ['paid' => false, 'error' => $error];
                }
            }
            // Taken: until it is recorded as paid (PayPal may hold it, or reading it back may fail), never charged again.
            self::hold($di, (int) $invoice->id, 'Payment ' . $paymentId . ' is not completed yet.');
            $di['mod_service']('Invoice', 'Transaction')->createAndProcess([
                'invoice_id' => (int) $invoice->id,
                'gateway_id' => $adapter->gatewayId(),
                'source' => 'saved_card',
                'get' => [match (true) {
                    $adapter instanceof \Payment_Adapter_Stripe => 'payment_intent',
                    $adapter instanceof \Payment_Adapter_PayPalAutoPay => 'paypal_txn',
                    $adapter instanceof \Payment_Adapter_PayTabs => 'paytabs_tran',
                    $adapter instanceof \Payment_Adapter_Eway => 'eway_tran',
                    $adapter instanceof \Payment_Adapter_GoCardless => 'gocardless_payment',
                    $adapter instanceof \Payment_Adapter_Mollie => 'mollie_payment',
                    default => 'paypal_capture',
                } => $paymentId, 'invoice_id' => (int) $invoice->id],
            ]);
            $di['logger']->info('Invoice #%s: charged the saved method %s (%s)', $invoice->id, $card, $paymentId);
            if ($db->fetchOne('SELECT status FROM invoice WHERE id = ?', [(int) $invoice->id]) !== \Model_Invoice::STATUS_PAID) {
                return ['paid' => false, 'error' => PendingPayments::forInvoice($di, (int) $invoice->id) !== null
                    ? __trans('The bank debit has started. The invoice is marked paid when it clears.')
                    : __trans('The payment was taken but is not completed yet. Check it with the payment service.')];
            }

            return ['paid' => true, 'error' => null];
        });
    }

    /** Stops automatic tries for an invoice whose payment may have been taken already (staff can still charge it). */
    public static function hold(\Pimple\Container $di, int $invoiceId, string $note): void
    {
        $db = $di['dbal'];
        $values = ['attempts' => self::HELD, 'last_attempt_at' => date('Y-m-d H:i:s'), 'last_error' => mb_substr($note, 0, 255)];
        $db->fetchOne('SELECT 1 FROM invoice_card_charge WHERE invoice_id = ?', [$invoiceId]) === false
            ? $db->insert('invoice_card_charge', ['invoice_id' => $invoiceId] + $values)
            : $db->update('invoice_card_charge', $values, ['invoice_id' => $invoiceId]);
    }

    /** A saved bank debit that was clearing failed (Payment_Adapter_Stripe): the client is told, with no automatic retry. */
    public static function emailDebitFailure(\Pimple\Container $di, \Model_Invoice $invoice, string $method, string $reason): void
    {
        self::emailFailure($di, $invoice, $method, $reason, self::HELD);
    }

    /**
     * A saved bank debit that was clearing failed (Payment_Adapter_GoCardless): one failed try ($reference attempt_N),
     * retried as set and emailed as a declined card; a staff one is not retried, and the client can pay again.
     */
    public static function debitFailedTry(\Pimple\Container $di, \Model_Invoice $invoice, string $method, string $reason, string $reference): void
    {
        $tries = preg_match('/^attempt_(\d+)$/', $reference, $match) === 1 ? (int) $match[1] : 1 + self::settings($di)['retries'];
        // ClientFence core patch (CF-778): the days between retries count from the refusal, as the email's retry date does.
        $di['dbal']->update('invoice_card_charge', ['attempts' => $tries, 'last_attempt_at' => date('Y-m-d H:i:s'), 'last_error' => mb_substr($reason, 0, 255)], ['invoice_id' => (int) $invoice->id]);
        if ($match !== []) {
            self::emailFailure($di, $invoice, $method, $reason, $tries);
        }
    }

    private static function emailFailure(\Pimple\Container $di, \Model_Invoice $invoice, string $card, string $reason, int $tries): void
    {
        $settings = self::settings($di);
        try {
            $retryAt = '';
            if ($tries <= $settings['retries']) {
                // The retry charges the primary method again, which may not be the one that failed.
                $next = $settings['debit_days_before'] === $settings['days_before'] ? null : self::methods($di, $invoice, Site::forRecord($di, 'invoice', (int) $invoice->id))[0] ?? null;
                $debit = $next !== null && self::isBankDebit($next['adapter'], (string) $next['card']);
                $retryAt = max(self::tryDate((string) $invoice->due_at, $tries, $settings, $debit), date('Y-m-d', strtotime('+' . $settings['every'] . ' days')));
            }
            $service = $di['mod_service']('Invoice');
            $data = $service->toApiArray($invoice, true, null, true);
            $email = $service->withBillingRecipient([
                'to_client' => (int) $invoice->client_id,
                'code' => 'mod_invoice_card_failed',
                'invoice' => $data,
                'card' => $card,
                'reason' => $reason,
                'retry_at' => $retryAt,
            ], $data);
            $di['mod_service']('email')->sendTemplate($email);
        } catch (\Throwable $e) {
            $di['logger']->error('Invoice #%s: the failed payment email was not sent: %s', $invoice->id, $e->getMessage());
        }
    }
}
