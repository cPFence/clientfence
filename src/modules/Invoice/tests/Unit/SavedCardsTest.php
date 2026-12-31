<?php

declare(strict_types=1);

/**
 * ClientFence: saved cards (Invoice/SavedCards.php): the days of the tries, which invoices the cron
 * charges, and what a failed try does. In-memory SQLite and a fake Stripe adapter.
 */

use ClientFence\InformationException;
use ClientFence\Mod\Invoice\SavedCards;

function savedCardsWorld(): object
{
    $world = new stdClass();
    $world->charged = [];
    $world->recorded = [];
    $world->emails = [];
    // The client's account balance and the invoice total for the credit run's check (SavedCards::creditPays()).
    $world->balance = 0.0;
    $world->total = 10.0;
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, approved INTEGER, due_at TEXT, gateway_id INTEGER, currency TEXT DEFAULT \'USD\', updated_at TEXT)');
    $db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id INTEGER, task TEXT, unit TEXT, price REAL, quantity REAL)');
    $db->executeStatement('CREATE TABLE subscription (id INTEGER PRIMARY KEY, client_id INTEGER, pay_gateway_id INTEGER, sid TEXT, rel_type TEXT, rel_id INTEGER, status TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, gateway TEXT, enabled INTEGER)');
    $db->insert('pay_gateway', ['id' => 1, 'gateway' => 'Stripe', 'enabled' => 1]);
    $db->executeStatement('CREATE TABLE pay_gateway_customer (id INTEGER PRIMARY KEY, pay_gateway_id INTEGER, client_id INTEGER, test_mode INTEGER, external_customer_id TEXT, saved_cards INTEGER DEFAULT 0, default_payment_method TEXT, default_card TEXT, auto_pay_at TEXT, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE invoice_card_charge (invoice_id INTEGER PRIMARY KEY, attempts INTEGER NOT NULL DEFAULT 0, last_attempt_at TEXT, last_error TEXT)');
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, status TEXT, txn_status TEXT, amount TEXT, currency TEXT, created_at TEXT)');
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, auto_charge INTEGER NOT NULL DEFAULT 1, currency TEXT DEFAULT \'USD\')');
    $db->executeStatement('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, extension TEXT, meta_key TEXT, rel_id TEXT)');
    foreach ([7, 8, 11, 12] as $client) {
        $db->insert('client', ['id' => $client]);
    }
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'client_id' => 7, 'test_mode' => 0, 'external_customer_id' => 'cus_7', 'saved_cards' => 1, 'default_payment_method' => 'pm_7', 'default_card' => 'Visa •••• 4242 (12/2030)']);
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'client_id' => 8, 'test_mode' => 0, 'external_customer_id' => 'cus_8', 'saved_cards' => 1]);
    // A subscription customer found by email: its card is not used.
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'client_id' => 11, 'test_mode' => 0, 'external_customer_id' => 'cus_11', 'default_payment_method' => 'pm_11']);
    $world->db = $db;

    $adapter = Mockery::mock(Payment_Adapter_Stripe::class);
    $adapter->allows('gatewayId')->andReturn(1);
    $adapter->allows('testMode')->andReturn(false);
    $adapter->allows('savedCard')->andReturn(['payment_method' => 'pm_7', 'card' => 'Visa •••• 4242 (12/2030)'])->byDefault();
    $adapter->allows('chargeSavedCard')->andReturnUsing(function (Model_Invoice $invoice, string $attempt) use ($world): string {
        $world->charged[] = [(int) $invoice->id, $attempt];

        return (int) $invoice->id === 7 ? throw new InformationException('The card was declined. Stripe’s reply: “insufficient funds”') : 'pi_' . $invoice->id;
    })->byDefault();
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $di['logger'] = new class {
        public function __call(string $name, array $arguments): mixed
        {
            return $this;
        }
    };
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $redbean = Mockery::mock();
    // Gateway lookups read the pay_gateway table; any other lookup keeps the one dummy model it always had.
    $redbean->allows('find')->andReturnUsing(fn (string $type, string $where, array $values = []): array => $type !== 'PayGateway' ? [] : array_map(
        fn (array $row): Model_PayGateway => Tests\Helpers\model(Model_PayGateway::class, $row),
        $db->fetchAllAssociative('SELECT * FROM pay_gateway WHERE ' . $where, $values),
    ));
    $redbean->allows('findOne')->andReturnUsing(fn (string $type, string $where, array $values): ?Model_PayGateway => $type !== 'PayGateway' ? $gateway : ($redbean->find($type, $where, $values)[0] ?? null))->byDefault();
    $redbean->allows('load')->with('PayGateway', Mockery::any())->andReturnUsing(fn (string $type, int $id): ?Model_PayGateway => $redbean->findOne($type, 'id = ?', [$id]));
    $redbean->allows('load')->with('Client', Mockery::any())->andReturnUsing(fn (string $type, int $id): Model_Client => Tests\Helpers\model(Model_Client::class, $db->fetchAssociative('SELECT * FROM client WHERE id = ?', [$id])));
    $redbean->allows('load')->andReturnUsing(function (string $type, int $id) use ($db): Model_Invoice {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new Tests\Helpers\DummyBean());
        foreach ($db->fetchAssociative('SELECT * FROM invoice WHERE id = ?', [$id]) as $key => $value) {
            $invoice->{$key} = $value;
        }

        return $invoice;
    })->byDefault();
    $di['db'] = $redbean;
    $payGateway = Mockery::mock();
    // A new adapter per lookup, as ServicePayGateway::getPaymentAdapter() builds one.
    $payGateway->allows('getPaymentAdapter')->andReturnUsing(fn (): object => clone $adapter)->byDefault();
    $payGateway->allows('getAdapterClassName')->andReturnUsing(fn (Model_PayGateway $gateway): string => 'Payment_Adapter_' . $gateway->gateway);
    // Every gateway takes the invoice's currency (ServicePayGateway::acceptsCurrency()) and one-time payments (enabledFor()).
    $payGateway->allows('acceptsCurrency')->andReturnTrue()->byDefault();
    $payGateway->allows('enabledFor')->andReturnArg(0)->byDefault();
    $transactions = Mockery::mock();
    $transactions->allows('createAndProcess')->andReturnUsing(function (array $data) use ($world, $db): int {
        $world->recorded[] = $data;
        if (!str_starts_with((string) current($data['get'] ?? ['']), 'pending')) {
            $db->update('invoice', ['status' => 'paid'], ['id' => $data['invoice_id']]);
        }

        return 1;
    });
    $invoices = Mockery::mock();
    $invoices->allows('toApiArray')->andReturn([]);
    // The gateway fee (GatewayFees::apply()): the gateways here have none.
    $invoices->allows('isInvoiceTypeDeposit')->andReturn(false);
    $invoices->allows('withBillingRecipient')->andReturnUsing(fn (array $email): array => $email);
    $invoices->allows('getReservedCredit')->andReturn(0.0);
    $invoices->allows('getTotalWithTax')->andReturnUsing(fn (): float => $world->total);
    $balance = Mockery::mock();
    $balance->allows('getClientBalance')->andReturnUsing(fn (): float => $world->balance);
    $email = Mockery::mock();
    $email->allows('sendTemplate')->andReturnUsing(function (array $data) use ($world): bool {
        $world->emails[] = $data;

        return true;
    });
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn([])->byDefault();
    $di['mod_service'] = $di->protect(fn (string $mod, string $sub = '') => match (strtolower($mod) . $sub) {
        'invoicePayGateway' => $payGateway,
        'invoiceTransaction' => $transactions,
        'invoice' => $invoices,
        'clientBalance' => $balance,
        'email' => $email,
        'extension' => $extension,
    });
    $world->di = $di;

    return $world;
}

test('a saved method is tried on the due date less the days before, then every set number of days', function (): void {
    $default = ['days_before' => 0, 'every' => 7, 'retries' => 2];
    expect(SavedCards::tryDate('2026-11-10 00:00:00', 0, $default))->toBe('2026-11-10')
        ->and(SavedCards::tryDate('2026-11-10 00:00:00', 1, $default))->toBe('2026-11-17')
        ->and(SavedCards::tryDate('2026-11-10 00:00:00', 2, $default))->toBe('2026-11-24')
        ->and(SavedCards::tryDate('2026-11-10 00:00:00', 0, ['days_before' => 3] + $default))->toBe('2026-11-07')
        ->and(SavedCards::tryDate('2026-11-10 00:00:00', 2, ['every' => 3] + $default))->toBe('2026-11-16');
});

test('the retry settings default to two retries a week apart, and the old on/off switch still counts', function (?array $config, array $settings): void {
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn($config ?? []);
    $di = Tests\Helpers\container();
    $di['mod_service'] = $di->protect(fn () => $extension);

    expect(SavedCards::settings($di))->toBe($settings);
})->with([
    'nothing set' => [null, ['days_before' => 0, 'debit_days_before' => 0, 'every' => 7, 'retries' => 2, 'try_others' => true]],
    'retries switched off before the count' => [['card_retries' => '0'], ['days_before' => 0, 'debit_days_before' => 0, 'every' => 7, 'retries' => 0, 'try_others' => true]],
    'the new fields' => [['card_days_before' => '2', 'card_retry_every' => '3', 'card_retry_count' => '4', 'card_retries' => '0', 'card_try_other_methods' => '0'], ['days_before' => 2, 'debit_days_before' => 2, 'every' => 3, 'retries' => 4, 'try_others' => false]],
    'bank debits emptied: as cards' => [['card_days_before' => '2', 'card_debit_days_before' => ''], ['days_before' => 2, 'debit_days_before' => 2, 'every' => 7, 'retries' => 2, 'try_others' => true]],
    'bank debits on the due date, cards before it' => [['card_days_before' => '2', 'card_debit_days_before' => '0'], ['days_before' => 2, 'debit_days_before' => 0, 'every' => 7, 'retries' => 2, 'try_others' => true]],
    'out of range' => [['card_retry_every' => '0', 'card_retry_count' => '9'], ['days_before' => 0, 'debit_days_before' => 0, 'every' => 1, 'retries' => 5, 'try_others' => true]],
]);

test('the retry settings refuse values out of range', function (array $data, string $error): void {
    $di = Tests\Helpers\container();
    expect(fn () => SavedCards::saveSettings($di, $data))->toThrow(InformationException::class, $error);
})->with([
    [['card_days_before' => 0, 'card_retry_every' => 0, 'card_retry_count' => 2], 'Days between retries'],
    [['card_days_before' => 0, 'card_retry_every' => 7, 'card_retry_count' => 6], 'Retries must be'],
    [['card_days_before' => 0, 'card_debit_days_before' => '31'], 'for bank debits must be'],
    [['card_days_before' => 0, 'card_debit_days_before' => 'five'], 'for bank debits must be'],
]);

test('saving the retry settings keeps the stored "Try other saved methods" when the request has none', function (array $stored, array $data, ?string $saved): void {
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn($stored);
    $config = [];
    $extension->allows('setConfig')->andReturnUsing(function (array $values) use (&$config): bool {
        $config = $values;

        return true;
    });
    $di = Tests\Helpers\container();
    $di['mod_service'] = $di->protect(fn () => $extension);
    $di['logger'] = new Tests\Helpers\TestLogger();

    SavedCards::saveSettings($di, ['card_days_before' => 0, 'card_retry_every' => 7, 'card_retry_count' => 2] + $data);

    expect($config['card_try_other_methods'] ?? null)->toBe($saved);
})->with([
    'an API call with the retry fields only keeps it off' => [['card_try_other_methods' => '0'], [], '0'],
    'the admin form switches it on' => [['card_try_other_methods' => '0'], ['card_try_other_methods' => '1'], '1'],
]);

test('the days before for bank debits are saved, emptied, and kept when the request has none (CF-778)', function (array $data, string $saved): void {
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn(['card_debit_days_before' => '5']);
    $config = [];
    $extension->allows('setConfig')->andReturnUsing(function (array $values) use (&$config): bool {
        $config = $values;

        return true;
    });
    $di = Tests\Helpers\container();
    $di['mod_service'] = $di->protect(fn () => $extension);
    $di['logger'] = new Tests\Helpers\TestLogger();

    SavedCards::saveSettings($di, ['card_days_before' => 2] + $data);

    expect($config['card_debit_days_before'])->toBe($saved)
        ->and($config['card_days_before'])->toBe('2');
})->with([
    'a number' => [['card_debit_days_before' => '7'], '7'],
    'zero' => [['card_debit_days_before' => '0'], '0'],
    'emptied' => [['card_debit_days_before' => ''], ''],
    'not sent' => [[], '5'],
]);

/** Client 7 has a Stripe card, client 8 the method $label on $kind; their invoices 1 and 2 are due in $due days. */
function savedDebitWorld(string $kind, string $label, array $config, int $due, bool $refused = false): object
{
    $world = savedCardsWorld();
    $db = $world->db;
    $di = $world->di;
    $id = ['Stripe' => 1, 'GoCardless' => 3, 'Mollie' => 4][$kind];
    if ($id !== 1) {
        $db->insert('pay_gateway', ['id' => $id, 'gateway' => $kind, 'enabled' => 1]);
    }
    $db->delete('pay_gateway_customer', ['client_id' => 8]);
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => $id, 'client_id' => 8, 'test_mode' => 0, 'saved_cards' => 1, 'default_payment_method' => 'pm_8', 'default_card' => $label]);
    foreach ([1 => 7, 2 => 8] as $invoice => $client) {
        $db->insert('invoice', ['id' => $invoice, 'client_id' => $client, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00', strtotime("{$due} days"))]);
    }
    $adapters = [];
    foreach ([1 => Payment_Adapter_Stripe::class, $id => 'Payment_Adapter_' . $kind] as $gateway => $class) {
        $adapters[$gateway] = Mockery::mock($class);
        $adapters[$gateway]->allows(['gatewayId' => $gateway, 'testMode' => false] + match ($class) {
            Payment_Adapter_Stripe::class => ['cards' => []],
            Payment_Adapter_Mollie::class => ['option' => true],
            default => [],
        });
        $adapters[$gateway]->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($di, $gateway, false, $clientId));
        $adapters[$gateway]->allows('chargeSavedCard')->andReturnUsing(function (Model_Invoice $invoice) use ($world, $refused): string {
            $world->charged[] = (int) $invoice->id;

            return $refused ? throw new InformationException('Refused') : 'paid-' . $invoice->id;
        });
    }
    $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(fn (Model_PayGateway $gateway): object => $adapters[(int) $gateway->id]);
    $di['mod_service']('extension')->allows('getConfig')->with('mod_invoice')->andReturn($config);

    return $world;
}

test('a bank debit and a card due the same day are charged on their own days, and the invoice email says so (CF-778)', function (string $kind, string $label, string $debitDays, int $days): void {
    $world = savedDebitWorld($kind, $label, ['card_days_before' => '2', 'card_debit_days_before' => $debitDays], 5);
    $di = $world->di;
    $day = fn (int $days): string => date('Y-m-d', strtotime("{$days} days"));

    expect(SavedCards::nextCharge($di, $di['db']->load('Invoice', 1))['charge_on'])->toBe($day(3))
        ->and(SavedCards::nextCharge($di, $di['db']->load('Invoice', 2)))->toBe(['method' => $label, 'charge_on' => $day(5 - $days), 'expired' => false]);

    SavedCards::runDue($di);
    expect($world->charged)->toBe($days === 5 ? [2] : []);

    // Three days later: the card's day.
    $world->db->executeStatement('UPDATE invoice SET due_at = ?', [$day(2)]);
    SavedCards::runDue($di);
    expect($world->charged)->toEqualCanonicalizing([1, 2]);
})->with([
    'GoCardless, whatever its label' => ['GoCardless', 'ACH Debit ••12', '5', 5],
    'Stripe BECS' => ['Stripe', 'BECS Direct Debit •••• 3456 (000-000)', '5', 5],
    'Stripe SEPA' => ['Stripe', 'SEPA Direct Debit •••• 3000 (DE)', '5', 5],
    'Stripe Bacs' => ['Stripe', 'Bacs Direct Debit •••• 2345 (10-88-00)', '5', 5],
    'Mollie bank account' => ['Mollie', 'SEPA NL…1234', '5', 5],
    'Mollie card' => ['Mollie', 'Visa •••• 1234', '5', 2],
    'empty: as cards' => ['GoCardless', 'Bacs Direct Debit ••12', '', 2],
]);

test('the retry date in the failed payment email is counted with the days of the method charged next (CF-778)', function (): void {
    $world = savedDebitWorld('GoCardless', 'Bacs Direct Debit ••12', ['card_debit_days_before' => '5'], 5, true);
    $day = fn (int $days): string => date('Y-m-d', strtotime("{$days} days"));

    SavedCards::runDue($world->di);
    expect($world->charged)->toBe([2])
        ->and($world->emails[0])->toMatchArray(['to_client' => 8, 'retry_at' => $day(7)]);

    // A debit failed after the primary card was refused: the card is charged again next, on the card's day.
    SavedCards::debitFailedTry($world->di, $world->di['db']->load('Invoice', 1), 'Bacs Direct Debit ••12', 'Failed', 'attempt_1');
    expect($world->emails[1])->toMatchArray(['to_client' => 7, 'retry_at' => $day(12)]);
});

test('a debit refused days after its charge is charged again on the emailed retry date, not before; a staff one never (CF-778)', function (string $reference, bool $retried): void {
    $world = savedDebitWorld('GoCardless', 'Bacs Direct Debit ••12', ['card_debit_days_before' => '5'], 2);
    $world->db->insert('invoice_card_charge', ['invoice_id' => 2, 'attempts' => 99, 'last_attempt_at' => date('Y-m-d H:i:s', strtotime('-3 days'))]);
    SavedCards::debitFailedTry($world->di, $world->di['db']->load('Invoice', 2), 'Bacs Direct Debit ••12', 'Failed', $reference);
    expect(array_column($world->emails, 'retry_at'))->toBe($retried ? [date('Y-m-d', strtotime('7 days'))] : []);
    $refusedAt = (string) $world->db->fetchOne('SELECT last_attempt_at FROM invoice_card_charge WHERE invoice_id = 2');

    // The cron $days days later: the invoice's dates moved back instead of the clock.
    $cron = function (int $days) use ($world, $refusedAt): array {
        $world->db->update('invoice', ['due_at' => date('Y-m-d 00:00:00', strtotime((2 - $days) . ' days'))], ['id' => 2]);
        $world->db->update('invoice_card_charge', ['last_attempt_at' => date('Y-m-d H:i:s', strtotime("{$refusedAt} -{$days} days"))], ['invoice_id' => 2]);
        SavedCards::runDue($world->di);

        return $world->charged;
    };
    expect($cron(6))->toBe([])
        ->and($cron(7))->toBe($retried ? [2] : []);
})->with([
    'a cron charge' => ['attempt_1', true],
    'a staff charge' => ['staff_1', false],
]);

test('the invoice email gives the saved method and first charge date only for invoices the cron can charge', function (): void {
    $world = savedCardsWorld();
    savedCardsPaypal($world);
    $di = $world->di;
    $di['mod_service']('extension')->allows('getConfig')->with('mod_invoice')->andReturn(['card_days_before' => 3]);
    SavedCards::remember($di, 2, false, 7, 'paypal-customer', 'vault-token', 'PayPal buyer@example.com');
    $day = fn (int $days): string => date('Y-m-d', strtotime("{$days} days"));
    $invoice = fn (int $id, int $client, int $days, ?int $gateway = null) => $world->db->insert('invoice', ['id' => $id, 'client_id' => $client, 'status' => 'unpaid', 'approved' => 1, 'due_at' => $day($days), 'gateway_id' => $gateway]);
    // The product categories' payment methods (ServicePayGateway::invoiceCategoryGateways()).
    $world->db->executeStatement('CREATE TABLE product_category (id INTEGER PRIMARY KEY, gateways TEXT)');
    $world->db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, product_category_id INTEGER, is_addon INTEGER DEFAULT 0)');
    $world->db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, product_id INTEGER, config TEXT, group_id TEXT, client_id INTEGER)');
    $invoice(1, 7, 10);
    // A manual method (bank transfer): the client pays it themselves.
    $world->db->insert('pay_gateway', ['id' => 3, 'gateway' => 'Custom', 'enabled' => 1]);
    $invoice(2, 7, 10, 3);
    $invoice(3, 8, 10, 1);
    $invoice(4, 7, -1, 1);
    $invoice(5, 7, 10, 1);
    $world->db->insert('invoice_item', ['invoice_id' => 5, 'type' => 'order', 'rel_id' => 50]);
    $world->db->insert('invoice_item', ['invoice_id' => 90, 'type' => 'order', 'rel_id' => 50]);
    $world->db->insert('subscription', ['rel_type' => 'invoice', 'rel_id' => 90, 'status' => 'active']);

    $charge = fn (int $id): ?array => SavedCards::nextCharge($di, $di['db']->load('Invoice', $id));
    expect($charge(1))->toBe(['method' => 'PayPal buyer@example.com', 'charge_on' => $day(7), 'expired' => false])
        ->and($charge(2))->toBeNull()
        ->and($charge(3))->toBeNull()
        // On Stripe, but the PayPal account saved later is the primary method (CF-470).
        ->and($charge(4))->toBe(['method' => 'PayPal buyer@example.com', 'charge_on' => $day(0), 'expired' => false])
        ->and($charge(5))->toBeNull();

    $world->db->insert('invoice_card_charge', ['invoice_id' => 4, 'attempts' => 1]);
    expect($charge(4))->toBeNull();

    $invoice(6, 7, 10);
    // The categories allow a gateway the client saved nothing on.
    $world->db->insert('product_category', ['id' => 1, 'gateways' => '[4]']);
    $world->db->insert('product', ['id' => 1, 'product_category_id' => 1]);
    $world->db->insert('client_order', ['id' => 10, 'product_id' => 1]);
    $world->db->insert('invoice_item', ['invoice_id' => 6, 'type' => 'order', 'rel_id' => 10]);
    expect($charge(6))->toBeNull();

    $world->db->update('client', ['auto_charge' => 0], ['id' => 7]);
    expect($charge(1))->toBeNull();
});

test('the invoice email names no charge when the cron\'s credit run pays the invoice from the account balance first', function (): void {
    $world = savedCardsWorld();
    $di = $world->di;
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d', strtotime('10 days')), 'gateway_id' => 1]);
    $charge = fn (): ?array => SavedCards::nextCharge($di, $di['db']->load('Invoice', 1));

    $world->balance = 9.99;
    expect($charge())->not->toBeNull();
    $world->balance = 10.0;
    expect($charge())->toBeNull();

    // Credit does not pay an invoice in another currency or one set to "Do not apply credit".
    $world->db->update('client', ['currency' => 'EUR'], ['id' => 7]);
    expect($charge())->not->toBeNull();
    $world->db->update('client', ['currency' => 'USD'], ['id' => 7]);
    $world->db->insert('extension_meta', ['extension' => 'mod_invoice', 'meta_key' => 'no_auto_credit', 'rel_id' => '1']);
    expect($charge())->not->toBeNull();
    $world->db->executeStatement('DELETE FROM extension_meta');
    $world->db->insert('invoice_item', ['invoice_id' => 1, 'type' => Model_InvoiceItem::TYPE_DEPOSIT, 'rel_id' => 0]);
    expect($charge())->toBeNull();
});

test('the invoice email warns instead of naming the charge when the saved card expires before the charge day', function (string $label, string $day, bool $expired): void {
    expect(SavedCards::expiredBy($label, $day))->toBe($expired);
})->with([
    'Stripe card over before the charge month' => ['Visa •••• 4242 (11/2027)', '2027-12-01', true],
    'Stripe card valid through the charge month' => ['Visa •••• 4242 (12/2027)', '2027-12-31', false],
    'eWAY two-digit year, over' => ['Card •••• 1111 (02/27)', '2027-03-01', true],
    'eWAY two-digit year, valid' => ['Card •••• 1111 (02/28)', '2028-02-29', false],
    'PayPal account, no expiry' => ['PayPal buyer@example.com', '2099-01-01', false],
    'BECS debit, no expiry' => ['BECS Direct Debit •••• 1234 (000-123)', '2099-01-01', false],
]);

test('a Stripe card whose stored label looks expired is read again from Stripe: no warning when renewed there or when Stripe fails (CF-368)', function (?string $fresh, string $method, bool $expired): void {
    $world = savedCardsWorld();
    $di = $world->di;
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d'), 'gateway_id' => 1]);
    $stripe = Mockery::mock(Payment_Adapter_Stripe::class);
    $stripe->allows('gatewayId')->andReturn(1);
    $stripe->allows('testMode')->andReturn(false);
    $stripe->allows('savedCard')->andReturn(['payment_method' => 'pm_7', 'card' => 'Visa •••• 4242 (01/2020)']);
    $stripe->shouldReceive('refreshedCardLabel')->once()->with(7)->andReturn($fresh);
    $di['mod_service']('invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturn($stripe);

    expect(SavedCards::nextCharge($di, $di['db']->load('Invoice', 1)))->toBe(['method' => $method, 'charge_on' => date('Y-m-d'), 'expired' => $expired]);
})->with([
    'renewed at Stripe' => ['Visa •••• 4242 (01/2099)', 'Visa •••• 4242 (01/2099)', false],
    'still expired at Stripe' => ['Visa •••• 4242 (01/2020)', 'Visa •••• 4242 (01/2020)', true],
    'Stripe fails' => [null, 'Visa •••• 4242 (01/2020)', false],
]);

test('the cron charges due invoices without a payment method or with Stripe, never a subscription\'s, and retries a declined card', function (): void {
    $world = savedCardsWorld();
    $day = fn (int $days): string => date('Y-m-d 00:00:00', strtotime("{$days} days"));
    $invoice = fn (int $id, int $client, string $due, ?int $gateway = null, string $status = 'unpaid') => $world->db->insert('invoice', ['id' => $id, 'client_id' => $client, 'status' => $status, 'approved' => 1, 'due_at' => $due, 'gateway_id' => $gateway]);
    $invoice(1, 7, $day(0));          // due today, no payment method: charged
    $world->db->insert('pay_gateway', ['id' => 2, 'gateway' => 'Custom', 'enabled' => 1]);
    $invoice(2, 7, $day(0), 2);       // the client chose to pay by bank transfer
    $invoice(3, 8, $day(0));          // a Stripe customer without a saved card
    $invoice(4, 7, $day(1));          // not due yet
    $invoice(5, 7, $day(0), 1);       // paid by a Stripe subscription (its order's first invoice started it)
    $world->db->insert('invoice_item', ['invoice_id' => 5, 'type' => 'order', 'rel_id' => 50]);
    $world->db->insert('invoice_item', ['invoice_id' => 90, 'type' => 'order', 'rel_id' => 50]);
    $world->db->insert('subscription', ['rel_type' => 'invoice', 'rel_id' => 90, 'status' => 'active']);
    $invoice(6, 7, $day(-3));         // tried once; the next try is 7 days after the due date
    $world->db->insert('invoice_card_charge', ['invoice_id' => 6, 'attempts' => 1]);
    $invoice(7, 7, $day(-8));         // tried once 8 days ago: tried again, and declined
    $world->db->insert('invoice_card_charge', ['invoice_id' => 7, 'attempts' => 1]);
    $invoice(8, 7, $day(-20));        // long overdue, tried today: the next try waits 7 days, not one cron run
    $world->db->insert('invoice_card_charge', ['invoice_id' => 8, 'attempts' => 1, 'last_attempt_at' => date('Y-m-d H:i:s')]);
    $invoice(9, 7, $day(-20), null, 'paid');
    $invoice(10, 7, $day(0));
    $world->db->insert('invoice_item', ['invoice_id' => 10, 'type' => Model_InvoiceItem::TYPE_DEPOSIT]);
    $invoice(11, 11, $day(0));

    SavedCards::runDue($world->di);

    expect($world->charged)->toBe([[1, 'attempt_1'], [7, 'attempt_2']])
        ->and($world->recorded)->toHaveCount(1)
        ->and($world->recorded[0])->toMatchArray(['invoice_id' => 1, 'gateway_id' => 1, 'get' => ['payment_intent' => 'pi_1', 'invoice_id' => 1]])
        // 99 on the paid invoice: once a payment is taken it is never tried again.
        ->and($world->db->fetchAllKeyValue('SELECT invoice_id, attempts FROM invoice_card_charge ORDER BY invoice_id'))->toBe([1 => 99, 6 => 1, 7 => 2, 8 => 1])
        ->and($world->emails)->toHaveCount(1)
        ->and($world->emails[0])->toMatchArray(['code' => 'mod_invoice_card_failed', 'to_client' => 7, 'card' => 'Visa •••• 4242 (12/2030)', 'retry_at' => substr($day(7), 0, 10), 'reason' => 'The card was declined. Stripe’s reply: “insufficient funds”']);

    // A second cron run the same day tries nothing again.
    SavedCards::runDue($world->di);
    expect($world->charged)->toHaveCount(2);
});

test('with Disable CC Processing the cron charges nothing and keeps the PayPal subscriptions, staff can still charge', function (): void {
    $world = savedCardsWorld();
    savedCardsPaypal($world);
    $world->db->update('client', ['auto_charge' => 0], ['id' => 7]);
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00')]);
    $world->db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'external_customer_id' => 'paypal-customer', 'saved_cards' => 1, 'default_payment_method' => 'vault-token', 'default_card' => 'PayPal buyer@example.com']);
    $world->db->insert('subscription', ['id' => 1, 'client_id' => 7, 'pay_gateway_id' => 2, 'sid' => 'I-KEPT', 'status' => 'active']);
    $subscriptions = Mockery::mock();
    $subscriptions->expects('cancel')->never();
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $mod, string $sub = '') => strtolower($mod) . $sub === 'invoiceSubscription' ? $subscriptions : $services($mod, $sub));

    SavedCards::runDue($world->di);
    expect($world->charged)->toBe([]);

    SavedCards::charge($world->di, $world->di['db']->load('Invoice', 1), SavedCards::stripe($world->di), true);
    expect($world->charged)->toHaveCount(1);
});

test('a staff charge does not count as a try and emails nobody', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 7, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $invoice = $world->di['db']->load('Invoice', 7);

    $result = SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true);

    expect($result)->toBe(['paid' => false, 'error' => 'The card was declined. Stripe’s reply: “insufficient funds”'])
        ->and($world->charged[0][1])->toStartWith('staff_')
        ->and($world->db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = 7'))->toBeFalse()
        ->and($world->emails)->toBe([]);
});

test('cron charges an invoice on a second gateway copy no site offers for saved methods with the primary method, never on that copy', function (): void {
    $world = savedCardsWorld();
    $di = $world->di;
    $db = $world->db;
    $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'Stripe', 'enabled' => 1]);
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'saved_cards' => 1, 'default_payment_method' => 'pm_second']);
    $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d'), 'gateway_id' => 2]);
    $second = Mockery::mock(Payment_Adapter_Stripe::class);
    $second->allows(['gatewayId' => 2, 'testMode' => false, 'savedCard' => ['card' => 'Second card']]);
    $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')
        ->with(Mockery::on(fn (Model_PayGateway $gateway): bool => (int) $gateway->id === 2))->andReturn($second);

    $second->shouldNotReceive('chargeSavedCard');

    SavedCards::runDue($di);

    expect(array_column($world->recorded, 'gateway_id'))->toBe([1]);
});

describe('saved methods on sites with separate gateways', function (): void {
    beforeEach(function (): void {
        $this->world = savedCardsWorld();
        $di = $this->world->di;
        $this->world->db->executeStatement('ALTER TABLE client ADD COLUMN site TEXT');
        $shop = new class {
            public function siteByKey(string $key): ClientFence\Site
            {
                return new ClientFence\Site("https://{$key}.example.test/", "{$key}.example.test", $key);
            }

            public function siteNames(): array
            {
                return ['b' => 'Brand'];
            }

            public function visibility(string $resource, ClientFence\Site $site): array
            {
                return $site->key === null ? [1, 2] : [2];
            }
        };
        $module = Mockery::mock(ClientFence\Module::class);
        $module->allows(['hasManifest' => true, 'getManifest' => ['sites' => true], 'cannotRun' => null]);
        $di['mod'] = $di->protect(fn () => $module);
        $services = $di['mod_service'];
        $services('extension')->allows('getCoreAndActiveModules')->andReturn(['shop']);
        $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $name === 'shop' ? $shop : $services($name, $sub));
        $di['site'] = ClientFence\Site::byKey($di, 'shop/b');
    });

    test('a site uses its own gateway copy for its saved card and a due invoice without a gateway', function (string $invoiceSite, ?int $invoiceGateway, array $charged): void {
        $world = $this->world;
        $di = $world->di;
        $db = $world->db;
        $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'Stripe', 'enabled' => 1]);
        $db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'saved_cards' => 1, 'default_payment_method' => 'pm_second', 'default_card' => 'Second card']);
        $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
        $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d'), 'site' => $invoiceSite, 'gateway_id' => $invoiceGateway]);

        $second = Mockery::mock(Payment_Adapter_Stripe::class);
        $second->allows(['gatewayId' => 2, 'testMode' => false]);
        $second->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($di, 2, false, $clientId));
        $second->expects('chargeSavedCard')->times(count(array_keys($charged, 2, true)))->andReturn('pi_10');
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')
            ->with(Mockery::on(fn (Model_PayGateway $gateway): bool => (int) $gateway->id === 2))->andReturn($second);
        $site = $di['site'];
        unset($di['site']);
        $di['request'] = Symfony\Component\HttpFoundation\Request::create(SYSTEM_URL . 'api/admin/invoice/card_get');

        expect(SavedCards::stripe($di, $site)?->gatewayId())->toBe(2)
            ->and(SavedCards::method($di, 7, $site)['card'])->toBe('Second card');

        SavedCards::runDue($di);

        expect(array_column($world->recorded, 'gateway_id'))->toBe($charged);
    })->with([
        'the brand\'s invoice without a gateway' => ['shop/b', null, [2]],
        // The main site saves cards on gateway 1 only (its Payment methods page would not show the card on 2): that card pays.
        'a main-site invoice on the copy the brand uses' => ['', 2, [1]],
    ]);

    test('with "Try other saved methods" off only the account\'s primary method or the invoice\'s own gateway\'s is charged, never one the brand offers instead (CF-470)', function (bool $tryOthers, array $charged): void {
        $world = $this->world;
        $di = $world->di;
        $db = $world->db;
        // The primary card is on gateway 1, which only the main site offers; the brand offers an older card on gateway 2.
        $db->update('pay_gateway_customer', ['auto_pay_at' => '2026-11-05 10:00:00'], ['client_id' => 7]);
        $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'Stripe', 'enabled' => 1]);
        $db->insert('pay_gateway', ['id' => 3, 'gateway' => 'Stripe', 'enabled' => 0]);
        $db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'saved_cards' => 1, 'default_payment_method' => 'pm_second', 'default_card' => 'Second card', 'auto_pay_at' => '2026-11-01 10:00:00']);
        $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
        // A brand invoice on a third gateway.
        $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d'), 'site' => 'shop/b', 'gateway_id' => 3]);
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(function (Model_PayGateway $gateway) use ($di): Payment_Adapter_Stripe {
            $id = (int) $gateway->id;
            $adapter = Mockery::mock(Payment_Adapter_Stripe::class);
            $adapter->allows(['gatewayId' => $id, 'testMode' => false, 'chargeSavedCard' => 'pi_' . $id]);
            $adapter->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($di, $id, false, $clientId));

            return $adapter;
        });
        $di['mod_service']('extension')->allows('getConfig')->with('mod_invoice')->andReturn(['card_try_other_methods' => $tryOthers ? '1' : '0']);
        unset($di['site']);
        $di['request'] = Symfony\Component\HttpFoundation\Request::create(SYSTEM_URL . 'api/admin/invoice/card_get');

        SavedCards::runDue($di);

        expect(array_column($world->recorded, 'gateway_id'))->toBe($charged);
    })->with([
        'off' => [false, []],
        'on' => [true, [2]],
    ]);

    test('a client on the brand pays a main-site invoice with the main-site account', function (): void {
        $di = $this->world->di;
        $db = $this->world->db;
        $db->update('pay_gateway', ['gateway' => 'PayPalEmail'], ['id' => 1]);
        $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'PayPalEmail', 'enabled' => 1]);
        $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
        $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'gateway_id' => 1, 'site' => '']);
        $di['db']->allows('findOne')->with('Invoice', Mockery::any(), ['main-invoice', 7, 'unpaid'])->andReturn($di['db']->load('Invoice', 10));
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(function (Model_PayGateway $gateway): Payment_Adapter_PayPalEmail {
            $adapter = Mockery::mock(Payment_Adapter_PayPalEmail::class);
            $adapter->allows(['gatewayId' => (int) $gateway->id, 'canVault' => true, 'savedCard' => ['card' => 'Saved account'], 'chargeSavedCard' => 'capture-10']);

            return $adapter;
        });
        $api = new ClientFence\Mod\Invoice\Api\Client();
        $api->setDi($di);
        $api->setIdentity(Tests\Helpers\client(['id' => 7]));

        expect($api->paypal_pay(['hash' => 'main-invoice'])['paid'])->toBeTrue()
            ->and(array_column($this->world->recorded, 'gateway_id'))->toBe([1]);
    });

    test('checkout from the brand starts and captures a main-site invoice on the main gateway', function (): void {
        $di = $this->world->di;
        $db = $this->world->db;
        $db->update('pay_gateway', ['gateway' => 'PayPalEmail'], ['id' => 1]);
        $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'PayPalEmail', 'enabled' => 1]);
        $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
        $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'gateway_id' => 1, 'site' => '']);
        $invoice = $di['db']->load('Invoice', 10);
        $invoice->hash = 'maininvoice';
        $di['db']->allows('findOne')->with('Invoice', Mockery::any(), ['maininvoice', 7, 'unpaid'])->andReturn($invoice);
        $di['db']->allows('getExistingModelById')->with('Invoice', 10, 'Invoice not found')->andReturn($invoice);
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(function (Model_PayGateway $gateway): Payment_Adapter_PayPalEmail {
            $adapter = Mockery::mock(Payment_Adapter_PayPalEmail::class);
            $adapter->allows(['gatewayId' => (int) $gateway->id, 'canVault' => true,
                'vaultOrder' => ['id' => 'order-10', 'url' => 'https://payments.example.test/' . $gateway->id], 'vaultCapture' => 'capture-' . $gateway->id]);

            return $adapter;
        });
        $di['request'] = Symfony\Component\HttpFoundation\Request::create($di['site']->url, cookies: [session_name() => 'owner']);
        $di['is_client_logged'] = true;
        $di['session']->allows('get')->with('client_id')->andReturn(7);
        $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
        $di['url'] = new ClientFence\Url();
        $di['url']->setDi($di);
        $controller = new ClientFence\Mod\Invoice\Controller\Client();
        $controller->setDi($di);
        $app = new ClientFence\App();
        $app->setDi($di);

        $start = $controller->get_invoice_paypal_save($app, $invoice->hash);
        expect($start->headers->get('Location'))->toBe('https://payments.example.test/1');
        $di['cookie_queue']->applyToResponse($start);
        $cookie = $start->headers->getCookies()[0];
        $di['request']->cookies->set($cookie->getName(), $cookie->getValue());
        $di['request']->query->set('token', 'order-10');
        // Switched off while the client is at PayPal: still recorded there, not on gateway 2 (CF-748).
        $db->update('pay_gateway', ['enabled' => 0], ['id' => 1]);
        $controller->get_invoice_paypal_paid($app);

        expect($this->world->recorded[0])->toMatchArray(['gateway_id' => 1, 'get' => ['paypal_capture' => 'capture-1', 'invoice_id' => 10]]);
    });

    test('PayPal starts no payment while one of the invoice is clearing', function (string $gateway, string $start): void {
        $di = $this->world->di;
        $db = $this->world->db;
        $db->update('pay_gateway', ['gateway' => $gateway], ['id' => 1]);
        $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
        $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'gateway_id' => 1, 'site' => '']);
        $db->insert('`transaction`', ['invoice_id' => 10, 'status' => 'received', 'txn_status' => 'processing', 'created_at' => date('Y-m-d H:i:s')]);
        $invoice = $di['db']->load('Invoice', 10);
        $invoice->hash = 'clearinginvoice';
        $di['db']->allows('findOne')->with('Invoice', Mockery::any(), Mockery::any())->andReturn($invoice);
        $adapter = Mockery::mock('Payment_Adapter_' . $gateway);
        $adapter->allows(['gatewayId' => 1, 'canVault' => true, 'option' => true]);
        $adapter->shouldNotReceive('vaultOrder', 'checkout');
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturn($adapter);
        $di['request'] = Symfony\Component\HttpFoundation\Request::create($di['site']->url);
        $di['is_client_logged'] = true;
        $di['session']->allows('get')->with('client_id')->andReturn(7);
        $controller = new ClientFence\Mod\Invoice\Controller\Client();
        $controller->setDi($di);
        $app = Mockery::mock(ClientFence\App::class);
        $app->allows('getRequest')->andReturn($di['request']);
        $app->shouldReceive('redirect')->once()->with('invoice/clearinginvoice')->andReturn(new Symfony\Component\HttpFoundation\RedirectResponse('/invoice/clearinginvoice'));

        expect($controller->{$start}($app, $invoice->hash)->headers->get('Location'))->toBe('/invoice/clearinginvoice');
    })->with([
        'saving the PayPal account' => ['PayPalEmail', 'get_invoice_paypal_save'],
        'PayPal Auto-Pay' => ['PayPalAutoPay', 'get_invoice_autopay'],
    ]);

    test('finding cards on the brand links a shared email only to the client on that site', function (bool $linkedOnMain, array $saved): void {
        $di = $this->world->di;
        $db = $this->world->db;
        $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'Stripe', 'enabled' => 1]);
        $db->executeStatement('ALTER TABLE client ADD COLUMN email TEXT');
        foreach ([19 => null, 20 => 'shop/b'] as $clientId => $site) {
            $db->insert('client', ['id' => $clientId, 'site' => $site, 'email' => 'shared@example.test']);
            $db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'test_mode' => 1, 'client_id' => $clientId, 'external_customer_id' => 'old_' . $clientId]);
        }
        if ($linkedOnMain) {
            $db->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'test_mode' => 1, 'client_id' => 19, 'external_customer_id' => 'cus_brand']);
        }
        $brand = new Payment_Adapter_Stripe(['gateway_id' => 2, 'test_mode' => true, 'test_api_key' => 'sk_test_dummy', 'test_pub_key' => 'pk_test_dummy']);
        $brand->setDi($di);
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')
            ->with(Mockery::on(fn (Model_PayGateway $gateway): bool => (int) $gateway->id === 2))->andReturn($brand);
        $remote = Mockery::mock(Stripe\StripeClient::class);
        $remote->customers = Mockery::mock();
        $remote->customers->allows('search')->with(['query' => "email:'shared@example.test'", 'limit' => 1])->andReturn((object) ['data' => [(object) ['id' => 'cus_brand']]]);
        $remote->customers->allows('retrieve')->with('cus_brand', [])->andReturn((object) ['invoice_settings' => (object) ['default_payment_method' => 'pm_brand']]);
        $remote->paymentMethods = Mockery::mock();
        $remote->paymentMethods->allows('retrieve')->with('pm_brand', [])->andReturn((object) ['id' => 'pm_brand', 'customer' => 'cus_brand', 'type' => 'card']);
        Tests\Helpers\accessPrivate($brand, 'stripe', $remote);

        $page = $brand->findCards(12, 1);
        expect($page)->toBe(['checked' => 1, 'found' => 0, 'next' => 19]);
        $brand->findCards($page['next'], 1);
        expect($db->fetchAllKeyValue('SELECT client_id, default_payment_method FROM pay_gateway_customer WHERE pay_gateway_id = 2 AND saved_cards = 1'))->toBe($saved);
    })->with([
        'a customer no client here uses' => [false, [20 => 'pm_brand']],
        // A copy that kept the main account's keys: the customer is the main-site client's.
        'a customer the main-site client uses on another gateway' => [true, []],
    ]);
});

test('a saved method charged by cron or staff is on the invoice\'s site; the client\'s own Pay now stays where the client is', function (): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
    $db->executeStatement('ALTER TABLE client ADD COLUMN site TEXT');
    $db->update('client', ['site' => 'shop/a'], ['id' => 7]);
    $db->insert('invoice', ['id' => 20, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/b']);
    $db->insert('invoice', ['id' => 21, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/b']);
    $db->insert('invoice', ['id' => 22, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/b']);
    $di = $world->di;
    // The module "shop" serves sites A and B.
    $sites = new class {
        public function siteByKey(string $key): ?ClientFence\Site
        {
            return new ClientFence\Site("https://{$key}.example.test/", "{$key}.example.test", $key);
        }
    };
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn([]);
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $mod, string $sub = ''): object => match (strtolower($mod)) {
        'extension' => $extension,
        'shop' => $sites,
        default => $services($mod, $sub),
    });
    $modules = $di['mod'];
    $shop = Mockery::mock(ClientFence\Module::class);
    $shop->allows('hasManifest')->andReturn(true);
    $shop->allows('getManifest')->andReturn(['sites' => true]);
    $shop->allows('cannotRun')->andReturn(null);
    $di['mod'] = $di->protect(fn (string $name): object => $name === 'shop' ? $shop : $modules($name));
    $charged = [];
    $stripe = Mockery::mock(Payment_Adapter_Stripe::class);
    $stripe->allows('gatewayId')->andReturn(1);
    $stripe->allows('savedCard')->andReturn(['card' => 'Visa •••• 4242 (12/2030)']);
    $stripe->allows('chargeSavedCard')->andReturnUsing(function (Model_Invoice $invoice) use ($di, &$charged): string {
        $charged[] = ClientFence\Site::current($di)->url;

        return 'pi_' . $invoice->id;
    });

    // Cron (the primary site); then, in a request on A, staff charging and the client's own Pay now.
    SavedCards::charge($di, $di['db']->load('Invoice', 20), $stripe, false);
    $di['site'] = new ClientFence\Site('https://a.example.test/', 'a.example.test', 'shop/a');
    SavedCards::charge($di, $di['db']->load('Invoice', 21), $stripe, true);
    SavedCards::charge($di, $di['db']->load('Invoice', 22), $stripe, true, true);

    expect($charged)->toBe(['https://b.example.test/', 'https://b.example.test/', 'https://a.example.test/'])
        ->and(ClientFence\Site::current($di)->key)->toBe('shop/a');
});

test('a lapsed or retired brand\'s invoice is left untried by cron and staff: no attempt counted, not held, nothing charged', function (): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
    $db->executeStatement('ALTER TABLE client ADD COLUMN site TEXT');
    $db->insert('invoice', ['id' => 20, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/c']);
    $di = $world->di;
    // The module "shop" is switched on but no longer serves site C.
    $sites = new class {
        public function siteByKey(string $key): ?ClientFence\Site
        {
            return null;
        }
    };
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn([]);
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $mod, string $sub = ''): object => match (strtolower($mod)) {
        'extension' => $extension,
        'shop' => $sites,
        default => $services($mod, $sub),
    });
    $modules = $di['mod'];
    $shop = Mockery::mock(ClientFence\Module::class);
    $shop->allows('hasManifest')->andReturn(true);
    $shop->allows('getManifest')->andReturn(['sites' => true]);
    $shop->allows('cannotRun')->andReturn(null);
    $di['mod'] = $di->protect(fn (string $name): object => $name === 'shop' ? $shop : $modules($name));
    $stripe = Mockery::mock(Payment_Adapter_Stripe::class);
    $stripe->allows('gatewayId')->andReturn(1);
    $stripe->shouldNotReceive('chargeSavedCard');

    expect(SavedCards::charge($di, $di['db']->load('Invoice', 20), $stripe, false)['paid'])->toBeFalse()
        ->and(SavedCards::charge($di, $di['db']->load('Invoice', 20), $stripe, true)['paid'])->toBeFalse()
        ->and($db->fetchAllAssociative('SELECT * FROM invoice_card_charge'))->toBe([]);
});

test('a draft invoice is never charged, by staff either', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 7, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 0, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $invoice = $world->di['db']->load('Invoice', 7);

    expect(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true))->toBe(['paid' => false, 'error' => 'This invoice is a draft. Approve it before charging it.'])
        ->and($world->charged)->toBe([]);
});

test('a cron try skips an invoice set to another payment method after the cron read it, staff can still charge it', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $invoice = $world->di['db']->load('Invoice', 1);
    // The client sends a transfer receipt while the cron is on its way to this invoice.
    $world->db->executeStatement('UPDATE invoice SET gateway_id = 2 WHERE id = 1');

    expect(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), false))->toBe(['paid' => false, 'error' => null])
        ->and($world->charged)->toBe([])
        ->and($world->db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = 1'))->toBeFalse()
        ->and(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true)['paid'])->toBeTrue()
        ->and($world->charged)->toHaveCount(1);
});

test('the method a client saved or chose last pays: a saved PayPal account over an older card', function (): void {
    $world = savedCardsWorld();
    $world->db->update('pay_gateway_customer', ['auto_pay_at' => '2026-11-01 10:00:00'], ['client_id' => 7]);
    $world->db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'external_customer_id' => 'paypal-customer', 'saved_cards' => 1, 'default_payment_method' => 'vault-token', 'default_card' => 'PayPal buyer@example.com', 'auto_pay_at' => '2026-11-05 10:00:00']);
    $paypal = savedCardsPaypal($world);
    $stripe = SavedCards::stripe($world->di);
    // No payment method on the invoice: the client's newest saved method pays.
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);

    expect(SavedCards::method($world->di, 7))->toMatchArray(['payment_method' => 'vault-token', 'card' => 'PayPal buyer@example.com', 'adapter' => $paypal]);

    SavedCards::runDue($world->di);

    expect($world->charged)->toBe([['paypal', 1, 'attempt_1']])
        ->and($world->recorded[0])->toMatchArray(['gateway_id' => 2, 'get' => ['paypal_capture' => 'capture-1', 'invoice_id' => 1]]);

    // Choosing the card again makes it pay.
    SavedCards::choose($world->di, 1, false, 7);
    expect(SavedCards::method($world->di, 7)['adapter'])->toBe($stripe);
});

test('the cron charges the primary method; after a clear refusal, with the setting on, the invoice\'s own gateway\'s, then the rest (CF-470)', function (array $saved, int $gateway, array $answers, bool $tryOthers, array $charged, int $emails, ?int $attempts): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $di = $world->di;
    $db->executeStatement('DELETE FROM pay_gateway_customer');
    $db->executeStatement('ALTER TABLE pay_gateway ADD COLUMN allow_single INTEGER DEFAULT 1');
    $db->executeStatement('ALTER TABLE pay_gateway ADD COLUMN accepted_currencies TEXT');
    $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'PayPalEmail', 'enabled' => 1]);
    $db->insert('pay_gateway', ['id' => 3, 'gateway' => 'GoCardless', 'enabled' => 1]);
    $db->insert('pay_gateway', ['id' => 4, 'gateway' => 'Custom', 'enabled' => 1]);
    foreach ($saved as $id => $at) {
        $db->insert('pay_gateway_customer', ['pay_gateway_id' => $id, 'client_id' => 7, 'test_mode' => 0, 'saved_cards' => 1, 'default_payment_method' => 'pm_' . $id, 'default_card' => 'Method ' . $id, 'auto_pay_at' => $at]);
    }
    foreach ($answers as $id => $answer) {
        match ($answer) {
            'not this currency' => $db->update('pay_gateway', ['accepted_currencies' => '["EUR"]'], ['id' => $id]),
            // Hidden at checkout and on invoices: automatic charges still use it.
            'not at checkout' => $db->update('pay_gateway', ['allow_single' => 0], ['id' => $id]),
            default => null,
        };
    }
    $db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => $gateway]);
    $adapters = [];
    foreach ([1 => Payment_Adapter_Stripe::class, 2 => Payment_Adapter_PayPalEmail::class, 3 => Payment_Adapter_GoCardless::class] as $id => $class) {
        $adapters[$id] = Mockery::mock($class);
        $adapters[$id]->allows(['gatewayId' => $id, 'testMode' => false] + ($id === 2 ? ['canVault' => true] : []));
        $adapters[$id]->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($di, $id, false, $clientId));
        $adapters[$id]->allows('chargeSavedCard')->andReturnUsing(function (Model_Invoice $invoice, string $attempt) use ($world, $id, $answers): string {
            $world->charged[] = [$id, $attempt];

            return match ($answers[$id] ?? 'paid') {
                'refused' => throw new InformationException('Refused'),
                'no answer' => throw new RuntimeException('Operation timed out'),
                'held' => 'pending-' . $id,
                default => 'paid-' . $id,
            };
        });
    }
    $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(fn (Model_PayGateway $gateway): object => $adapters[(int) $gateway->id]);
    $di['mod_service']('Invoice', 'PayGateway')->allows('acceptsCurrency')->andReturnUsing(fn (Model_PayGateway $gateway, string $currency): bool => in_array($currency, json_decode((string) ($gateway->accepted_currencies ?? '["USD"]'), true), true));
    $di['mod_service']('extension')->allows('getConfig')->with('mod_invoice')->andReturn(['card_try_other_methods' => $tryOthers ? '1' : '0']);

    // The invoice email names the method the cron tries first.
    expect(SavedCards::nextCharge($di, $di['db']->load('Invoice', 1))['method'] ?? null)->toBe($charged === [] ? null : 'Method ' . $charged[0]);

    SavedCards::runDue($di);

    expect(array_column($world->charged, 0))->toBe($charged)
        // One try, counted once, whatever the number of methods charged in it.
        ->and(array_unique(array_column($world->charged, 1)))->toBe($charged === [] ? [] : ['attempt_1'])
        ->and($db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = 1'))->toBe($attempts ?? false)
        ->and($world->emails)->toHaveCount($emails);
    if ($emails > 0) {
        // The primary method's refusal is the one the client reads; the invoice keeps its own payment method.
        expect($world->emails[0])->toMatchArray(['code' => 'mod_invoice_card_failed', 'card' => 'Method ' . $charged[0]])
            ->and((int) $db->fetchOne('SELECT gateway_id FROM invoice WHERE id = 1'))->toBe($gateway);
    }
})->with([
    'the invoice\'s own gateway is the only one saved' => [[1 => '2026-11-01 10:00:00'], 1, [], true, [1], 0, 99],
    'only another gateway saved' => [[2 => '2026-11-01 10:00:00'], 1, [], true, [2], 0, 99],
    'the primary method over the invoice\'s own gateway' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00'], 1, [], true, [2], 0, 99],
    'primary refused: the own gateway\'s pays' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00'], 1, [2 => 'refused'], true, [2, 1], 0, 99],
    'all refused: one email' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00'], 1, [2 => 'refused', 1 => 'refused'], true, [2, 1], 1, 1],
    'primary, then the own gateway\'s, then the rest' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00', 3 => '2026-11-03 10:00:00'], 1, [1 => 'refused', 2 => 'refused', 3 => 'refused'], true, [2, 1, 3], 1, 1],
    'setting off: no other method' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00'], 1, [2 => 'refused'], false, [2], 1, 1],
    'held by the payment service: no other method' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00'], 1, [2 => 'held'], true, [2], 0, 99],
    'no answer: no other method' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00'], 1, [2 => 'no answer'], true, [2], 0, 99],
    'setting off, primary cannot pay this invoice: the own gateway\'s' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00', 3 => '2026-11-03 10:00:00'], 1, [2 => 'not this currency'], false, [1], 0, 99],
    'setting off, primary cannot pay and nothing on the own gateway: never another method' => [[2 => '2026-11-05 10:00:00', 3 => '2026-11-03 10:00:00'], 1, [2 => 'not this currency'], false, [], 0, null],
    'a gateway that does not take the invoice\'s currency is skipped' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00'], 1, [2 => 'not this currency'], true, [1], 0, 99],
    'a gateway hidden at checkout still charges its saved method' => [[1 => '2026-11-01 10:00:00', 2 => '2026-11-05 10:00:00'], 1, [2 => 'not at checkout'], false, [2], 0, 99],
    'an invoice the client pays by transfer' => [[2 => '2026-11-05 10:00:00'], 4, [], true, [], 0, null],
]);

test('a refused Stripe card: with the setting on, the client\'s other Stripe cards are charged next, before the other gateways (CF-472)', function (array $answers, bool $tryOthers, array $charged, int $emails, int $attempts): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $di = $world->di;
    $db->executeStatement('DELETE FROM pay_gateway_customer');
    $db->executeStatement('ALTER TABLE pay_gateway ADD COLUMN allow_single INTEGER DEFAULT 1');
    $db->executeStatement('ALTER TABLE pay_gateway ADD COLUMN accepted_currencies TEXT');
    $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'PayPalEmail', 'enabled' => 1]);
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'client_id' => 7, 'test_mode' => 0, 'saved_cards' => 1, 'default_payment_method' => 'pm_1', 'default_card' => 'Visa 4242', 'auto_pay_at' => '2026-11-05 10:00:00']);
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'saved_cards' => 1, 'default_payment_method' => 'pm_2', 'default_card' => 'PayPal', 'auto_pay_at' => '2026-11-01 10:00:00']);
    $db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => 1]);
    $adapters = [];
    foreach ([1 => Payment_Adapter_Stripe::class, 2 => Payment_Adapter_PayPalEmail::class] as $id => $class) {
        $adapters[$id] = Mockery::mock($class);
        $adapters[$id]->allows(['gatewayId' => $id, 'testMode' => false] + ($id === 2 ? ['canVault' => true] : []));
        $adapters[$id]->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($di, $id, false, $clientId));
        $adapters[$id]->allows('chargeSavedCard')->andReturnUsing(function (Model_Invoice $invoice, string $attempt, ?string $method = null) use ($world, $id, $answers): string {
            $method ??= 'pm_' . $id;
            $world->charged[] = [$method, $attempt];

            return match ($answers[$method] ?? 'paid') {
                'refused' => throw new InformationException('Refused ' . $method),
                'no answer' => throw new RuntimeException('Operation timed out'),
                'held' => 'pending-' . $method,
                default => 'paid-' . $method,
            };
        });
    }
    // The client's cards at Stripe, the saved (default) one among them.
    $adapters[1]->allows('cards')->with(7)->andReturn([
        ['id' => 'pm_1b', 'card' => 'Mastercard 4444', 'default' => false],
        ['id' => 'pm_1', 'card' => 'Visa 4242', 'default' => true],
    ]);
    $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(fn (Model_PayGateway $gateway): object => $adapters[(int) $gateway->id]);
    $di['mod_service']('extension')->allows('getConfig')->with('mod_invoice')->andReturn(['card_try_other_methods' => $tryOthers ? '1' : '0']);

    SavedCards::runDue($di);

    expect(array_column($world->charged, 0))->toBe($charged)
        ->and(array_unique(array_column($world->charged, 1)))->toBe(['attempt_1'])
        ->and((int) $db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = 1'))->toBe($attempts)
        ->and($world->emails)->toHaveCount($emails);
    if ($emails > 0) {
        // The saved card's refusal is the one the client reads.
        expect($world->emails[0])->toMatchArray(['card' => 'Visa 4242', 'reason' => 'Refused pm_1']);
    } elseif (($answers[end($charged)] ?? 'paid') !== 'no answer') {
        // The last method charged is recorded on its own gateway.
        expect(end($world->recorded))->toMatchArray(['gateway_id' => end($charged) === 'pm_2' ? 2 : 1]);
        expect(current(end($world->recorded)['get']))->toBe((($answers[end($charged)] ?? 'paid') === 'held' ? 'pending-' : 'paid-') . end($charged));
    }
})->with([
    'saved card refused: the other Stripe card pays' => [['pm_1' => 'refused'], true, ['pm_1', 'pm_1b'], 0, 99],
    'both Stripe cards refused: the next gateway\'s method pays' => [['pm_1' => 'refused', 'pm_1b' => 'refused'], true, ['pm_1', 'pm_1b', 'pm_2'], 0, 99],
    'all refused: one email' => [['pm_1' => 'refused', 'pm_1b' => 'refused', 'pm_2' => 'refused'], true, ['pm_1', 'pm_1b', 'pm_2'], 1, 1],
    'setting off: the other Stripe card is not tried' => [['pm_1' => 'refused'], false, ['pm_1'], 1, 1],
    'the other Stripe card held by Stripe: nothing else' => [['pm_1' => 'refused', 'pm_1b' => 'held'], true, ['pm_1', 'pm_1b'], 0, 99],
    'no answer for the other Stripe card: nothing else' => [['pm_1' => 'refused', 'pm_1b' => 'no answer'], true, ['pm_1', 'pm_1b'], 0, 99],
]);

test('a payment taken but not completed, or maybe taken without an answer, is never charged again automatically', function (bool $byStaff, Closure $charge): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 12, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $stripe = SavedCards::stripe($world->di);
    $stripe->allows('chargeSavedCard')->andReturnUsing($charge);

    expect(SavedCards::charge($world->di, $world->di['db']->load('Invoice', 12), $stripe, $byStaff))->toMatchArray(['paid' => false])
        ->and((int) $world->db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = 12'))->toBe(99)
        ->and($world->emails)->toBe([]);

    // Days later the cron leaves it alone.
    $world->db->update('invoice_card_charge', ['last_attempt_at' => '2000-01-01 00:00:00'], ['invoice_id' => 12]);
    $world->charged = [];
    SavedCards::runDue($world->di);
    expect($world->charged)->toBe([]);
})->with([
    'held by the payment service, cron try' => [false, fn (): string => 'pending-12'],
    'held by the payment service, staff try' => [true, fn (): string => 'pending-12'],
    'no answer, cron try' => [false, fn (): string => throw new RuntimeException('Operation timed out')],
]);

test('a charge whose process stops before the answer leaves the invoice held: no second charge by the cron (CF-770)', function (bool $byStaff, bool $byClient, bool $refusedFirst): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $db->insert('invoice', ['id' => 12, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $kept = null;
    $stripe = SavedCards::stripe($world->di);
    $charge = function (Model_Invoice $invoice, string $attempt, ?string $method = null) use ($world, $db, $refusedFirst, &$kept): string {
        $world->charged[] = $attempt;
        if ($refusedFirst && $method === null) {
            throw new InformationException('Refused');
        }
        // What the database holds while the provider is called: all that is left when the process stops here.
        $kept = $db->fetchAssociative('SELECT * FROM invoice_card_charge WHERE invoice_id = 12');

        return 'pi_12';
    };
    $stripe->allows('chargeSavedCard')->andReturnUsing($charge);
    $stripe->allows('cards')->andReturn([['id' => 'pm_other', 'card' => 'Mastercard 4444', 'default' => false]]);
    SavedCards::charge($world->di, $world->di['db']->load('Invoice', 12), $stripe, $byStaff, $byClient);

    expect($kept)->toMatchArray(['attempts' => 99]);
    $db->delete('invoice_card_charge', ['invoice_id' => 12]);
    $db->insert('invoice_card_charge', ['last_attempt_at' => date('Y-m-d H:i:s', strtotime('-8 days'))] + $kept);
    $db->update('invoice', ['status' => 'unpaid', 'due_at' => date('Y-m-d', strtotime('-8 days'))], ['id' => 12]);
    $world->charged = [];
    SavedCards::runDue($world->di);

    expect($world->charged)->toBe([])
        ->and(SavedCards::charge($world->di, $world->di['db']->load('Invoice', 12), $stripe, true, true)['error'])->toBe('A payment for this invoice is still clearing.');
})->with([
    'cron' => [false, false, false],
    'staff' => [true, false, false],
    'client, Pay now' => [true, true, false],
    'cron, the second method after a refusal' => [false, false, true],
]);

test('a refused charge leaves the tries, their dates and the email as they were (CF-770)', function (bool $byStaff, ?array $before, ?array $after, int $emails): void {
    $world = savedCardsWorld();
    // Invoice 7's card is always declined.
    $world->db->insert('invoice', ['id' => 7, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    if ($before !== null) {
        $world->db->insert('invoice_card_charge', ['invoice_id' => 7] + $before);
    }
    $stripe = SavedCards::stripe($world->di);
    $stripe->allows('cards')->andReturn([]);

    SavedCards::charge($world->di, $world->di['db']->load('Invoice', 7), $stripe, $byStaff);

    $row = $world->db->fetchAssociative('SELECT attempts, last_attempt_at, last_error FROM invoice_card_charge WHERE invoice_id = 7');
    if ($after === null) {
        expect($row)->toBeFalse();
    } else {
        expect($row)->toMatchArray($after + ['last_error' => 'The card was declined. Stripe’s reply: “insufficient funds”']);
    }
    expect($world->emails)->toHaveCount($emails);
})->with([
    'cron, first try' => [false, null, ['attempts' => 1], 1],
    'cron, second try' => [false, ['attempts' => 1, 'last_attempt_at' => '2026-01-01 00:00:00'], ['attempts' => 2], 1],
    'staff, never tried' => [true, null, null, 0],
    'staff, tried before' => [true, ['attempts' => 1, 'last_attempt_at' => '2026-01-01 00:00:00'], ['attempts' => 1, 'last_attempt_at' => '2026-01-01 00:00:00'], 0],
    'staff, on an invoice held before' => [true, ['attempts' => 99, 'last_attempt_at' => '2026-01-01 00:00:00'], ['attempts' => 99, 'last_attempt_at' => '2026-01-01 00:00:00'], 0],
]);

test('a bank debit still clearing is neither charged again nor tried by the cron; a debit that starts says so', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $world->db->insert('invoice', ['id' => 2, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $world->db->insert('`transaction`', ['invoice_id' => 1, 'status' => 'received', 'txn_status' => 'processing', 'amount' => '25.50', 'currency' => 'EUR', 'created_at' => date('Y-m-d H:i:s')]);
    // One Stripe never answered for stops counting after 21 days.
    $world->db->insert('`transaction`', ['invoice_id' => 2, 'status' => 'received', 'txn_status' => 'processing', 'amount' => '25.50', 'currency' => 'EUR', 'created_at' => date('Y-m-d H:i:s', strtotime('-22 days'))]);

    SavedCards::runDue($world->di);
    expect($world->charged)->toBe([[2, 'attempt_1']])
        ->and(SavedCards::charge($world->di, $world->di['db']->load('Invoice', 1), SavedCards::stripe($world->di), true))
        ->toBe(['paid' => false, 'error' => 'A payment for this invoice is still clearing.']);

    $world->db->insert('invoice', ['id' => 3, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $stripe = SavedCards::stripe($world->di);
    $stripe->allows('chargeSavedCard')->andReturnUsing(function () use ($world): string {
        // Recording the processing PaymentIntent leaves a received, processing transaction.
        $world->db->insert('`transaction`', ['invoice_id' => 3, 'status' => 'received', 'txn_status' => 'processing', 'amount' => '25.50', 'currency' => 'EUR', 'created_at' => date('Y-m-d H:i:s')]);

        return 'pending-3';
    });
    expect(SavedCards::charge($world->di, $world->di['db']->load('Invoice', 3), $stripe, false))
        ->toBe(['paid' => false, 'error' => 'The bank debit has started. The invoice is marked paid when it clears.'])
        ->and($world->emails)->toBe([]);
});

test('a failed bank debit emails the client without a retry date', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);

    SavedCards::emailDebitFailure($world->di, $world->di['db']->load('Invoice', 1), 'SEPA Direct Debit •••• 3000 (DE)', 'Stripe payment failed: insufficient funds');

    expect($world->emails)->toHaveCount(1)
        ->and($world->emails[0])->toMatchArray(['code' => 'mod_invoice_card_failed', 'to_client' => 7, 'card' => 'SEPA Direct Debit •••• 3000 (DE)', 'retry_at' => '']);
});

test('a cron try or the client\'s Pay now leaves an invoice held after runDue read it, staff can still charge it', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    // A staff charge PayPal holds while the cron is on its way to this invoice.
    SavedCards::hold($world->di, 1, 'Payment held-1 is not completed yet.');
    $invoice = $world->di['db']->load('Invoice', 1);

    expect(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), false))->toBe(['paid' => false, 'error' => null])
        ->and(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true, true))->toBe(['paid' => false, 'error' => 'A payment for this invoice is still clearing.'])
        ->and($world->charged)->toBe([])
        ->and(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true)['paid'])->toBeTrue();
});

test('the client\'s Pay now needs a gateway the invoice page offers, staff can still charge the saved method', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $world->di['mod_service']('Invoice', 'PayGateway')->allows('enabledFor')->andReturn(null);
    $invoice = $world->di['db']->load('Invoice', 1);

    expect(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true, true))->toBe(['paid' => false, 'error' => 'Payment method not found'])
        ->and($world->charged)->toBe([])
        ->and(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true)['paid'])->toBeTrue();
});

/** Adds an enabled PayPal gateway (2) with saved accounts on to the world: its adapter mock. */
function savedCardsPaypal(object $world): Mockery\MockInterface
{
    $paypal = Mockery::mock(Payment_Adapter_PayPalEmail::class);
    $paypal->allows('canVault')->andReturnTrue();
    $paypal->allows('gatewayId')->andReturn(2);
    $paypal->allows('testMode')->andReturnFalse();
    $paypal->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($world->di, 2, false, $clientId));
    $paypal->allows('chargeSavedCard')->andReturnUsing(function (Model_Invoice $invoice, string $attempt) use ($world): string {
        $world->charged[] = ['paypal', (int) $invoice->id, $attempt];

        return 'capture-' . $invoice->id;
    });
    $stripe = SavedCards::stripe($world->di);
    $stripe->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($world->di, 1, false, $clientId));
    $world->db->insert('pay_gateway', ['id' => 2, 'gateway' => 'PayPalEmail', 'enabled' => 1]);
    $payGateway = Mockery::mock();
    $payGateway->allows('getPaymentAdapter')->andReturnUsing(fn (Model_PayGateway $gateway): object => (int) $gateway->id === 2 ? $paypal : $stripe);
    $payGateway->allows('acceptsCurrency')->andReturnTrue();
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $mod, string $sub = '') => strtolower($mod) . $sub === 'invoicePayGateway' ? $payGateway : $services($mod, $sub));

    return $paypal;
}

test('a client who saved their PayPal account has their PayPal subscriptions cancelled, a refused one once a day', function (): void {
    $world = savedCardsWorld();
    savedCardsPaypal($world);
    $world->db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'external_customer_id' => 'paypal-customer', 'saved_cards' => 1, 'default_payment_method' => 'vault-token', 'default_card' => 'PayPal buyer@example.com']);
    $world->db->insert('subscription', ['id' => 1, 'client_id' => 7, 'pay_gateway_id' => 2, 'sid' => 'I-SAVED', 'status' => 'active']);
    $world->db->insert('subscription', ['id' => 2, 'client_id' => 8, 'pay_gateway_id' => 2, 'sid' => 'I-OTHER', 'status' => 'active']);
    $world->db->insert('subscription', ['id' => 3, 'client_id' => 7, 'pay_gateway_id' => 2, 'sid' => 'I-REFUSED', 'status' => 'active']);
    $world->di['db']->allows('load')->with('Subscription', Mockery::any())->andReturnUsing(function (string $type, int $id) use ($world): Model_Subscription {
        $subscription = new Model_Subscription();
        $subscription->loadBean(new Tests\Helpers\DummyBean());
        foreach ($world->db->fetchAssociative('SELECT * FROM subscription WHERE id = ?', [$id]) as $key => $value) {
            $subscription->{$key} = $value;
        }

        return $subscription;
    });
    $cancelled = [];
    $subscriptions = Mockery::mock();
    $subscriptions->allows('cancel')->andReturnUsing(function (Model_Subscription $subscription) use (&$cancelled, $world): void {
        $cancelled[] = $subscription->sid;
        if ($subscription->sid === 'I-REFUSED') {
            throw new InformationException('PayPal did not cancel subscription I-REFUSED');
        }
        $world->db->update('subscription', ['status' => 'canceled'], ['id' => $subscription->id]);
    });
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $mod, string $sub = '') => strtolower($mod) . $sub === 'invoiceSubscription' ? $subscriptions : $services($mod, $sub));

    SavedCards::runDue($world->di);
    SavedCards::runDue($world->di);

    expect($cancelled)->toBe(['I-SAVED', 'I-REFUSED']);
});

test('the client\'s own Pay now needs a gateway the invoice\'s site offers; a cron charge keeps the saved method\'s gateway', function (): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
    $db->executeStatement('ALTER TABLE client ADD COLUMN site TEXT');
    foreach ([30, 31] as $id) {
        $db->insert('invoice', ['id' => $id, 'client_id' => 8, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/b']);
    }
    // ClientFence\Site: site B offers gateway 2 only; the saved card is on gateway 1.
    Tests\Helpers\offeringSite($world->di, ['gateway' => [2]]);
    $adapter = $world->di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter();

    $refused = SavedCards::charge($world->di, $world->di['db']->load('Invoice', 30), $adapter, true, true);
    SavedCards::charge($world->di, $world->di['db']->load('Invoice', 31), $adapter, false);

    expect($refused)->toBe(['paid' => false, 'error' => 'Payment method not found'])
        ->and(array_column($world->charged, 0))->toBe([31]);
});

test('back from a provider\'s page, the payment is recorded on the gateway it was started with, turned off and taken off the site meanwhile (CF-748)', function (string $kind, string $method, array $answers, array $query): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $di = $world->di;
    foreach (['invoice ADD COLUMN site TEXT', 'client ADD COLUMN site TEXT', '`transaction` ADD COLUMN type TEXT', '`transaction` ADD COLUMN txn_id TEXT'] as $column) {
        $db->executeStatement('ALTER TABLE ' . $column);
    }
    $db->insert('pay_gateway', ['id' => 3, 'gateway' => $kind, 'enabled' => 0]);
    $db->insert('pay_gateway', ['id' => 4, 'gateway' => $kind, 'enabled' => 1]);
    $db->insert('invoice', ['id' => 30, 'client_id' => 8, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d'), 'site' => 'shop/b']);
    Tests\Helpers\offeringSite($di, ['gateway' => [4]]);
    $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(function (Model_PayGateway $gateway) use ($answers): object {
        $adapter = Mockery::mock('Payment_Adapter_' . $gateway->gateway);
        $adapter->allows(['gatewayId' => (int) $gateway->id, 'savedCard' => null] + $answers);

        return $adapter;
    });
    $lookup = $di['db'];
    $lookup->allows('findOne')->with('Invoice', Mockery::any(), Mockery::any())->andReturnUsing(fn () => $lookup->load('Invoice', 30));
    $lookup->allows('getExistingModelById')->with('Invoice', 30, Mockery::any())->andReturnUsing(fn () => $lookup->load('Invoice', 30));
    // What paypalBind() kept when the client left for PayPal.
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $di['cache']->save($di['cache']->getItem('clientfence_paypal_' . hash('sha256', 'T1'))->set(['invoice' => 30, 'gateway' => 3, 'bind' => hash('sha256', 'browser')]));
    $di['request'] = Symfony\Component\HttpFoundation\Request::create('/', 'GET', $query + ['hash' => 'abc', 'gateway' => '3'], ['paypal_return' => 'browser']);
    $di['url'] = new class {
        public function link(string $path): string
        {
            return '/' . $path;
        }
    };
    $app = Mockery::mock(ClientFence\App::class);
    $app->allows('getRequest')->andReturn($di['request']);
    $controller = new ClientFence\Mod\Invoice\Controller\Client();
    $controller->setDi($di);

    $controller->{$method}($app, 3);

    expect(array_map(fn (array $data): array => [$data['invoice_id'], $data['gateway_id']], $world->recorded))->toBe([[30, 3]]);
})->with([
    'eWAY' => ['Eway', 'get_invoice_eway_paid', [], ['AccessCode' => 'abcdefghij12']],
    'Mollie' => ['Mollie', 'get_invoice_mollie_paid', ['paymentOf' => 'tr_1'], ['ref' => 'r1']],
    'PayTabs' => ['PayTabs', 'get_invoice_paytabs_paid', [], ['cart' => 'cf-invoice-30-pay1']],
    'CCAvenue' => ['CCAvenue', 'get_invoice_ccavenue_paid', ['returnedOrder' => [30, '1']], []],
    'GoCardless' => ['GoCardless', 'get_invoice_gocardless_paid', ['mandateSaved' => [8, 30], 'chargeSavedCard' => 'PM1'], ['br' => 'BRQ1']],
    'PayPal Auto-Pay' => ['PayPalAutoPay', 'get_invoice_autopay_paid', ['checkoutPaid' => 'TXN1'], ['token' => 'T1']],
    'PayPal, saving the account' => ['PayPalEmail', 'get_invoice_paypal_paid', ['canVault' => false, 'vaultCapture' => 'CAP1'], ['token' => 'T1']],
]);

test('a return takes only the gateway of its kind that it names, and the site\'s first when it names none (CF-748)', function (int $named, ?int $used): void {
    $world = savedCardsWorld();
    $world->db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
    $world->db->insert('pay_gateway', ['id' => 3, 'gateway' => 'Eway', 'enabled' => 0]);
    $world->db->insert('pay_gateway', ['id' => 4, 'gateway' => 'Eway', 'enabled' => 1]);
    $world->db->insert('invoice', ['id' => 30, 'client_id' => 8, 'status' => 'unpaid', 'approved' => 1]);
    $world->di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(function (Model_PayGateway $gateway): object {
        $adapter = Mockery::mock('Payment_Adapter_' . $gateway->gateway);
        $adapter->allows('gatewayId')->andReturn((int) $gateway->id);

        return $adapter;
    });

    expect(SavedCards::started($world->di, Payment_Adapter_Eway::class, $world->di['db']->load('Invoice', 30), $named)?->gatewayId())->toBe($used);
})->with([
    'turned off since' => [3, 3],
    'another kind' => [1, null],
    'unknown' => [99, null],
    'none named' => [0, 4],
]);
