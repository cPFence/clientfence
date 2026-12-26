<?php

declare(strict_types=1);

/**
 * ClientFence (CF-759, GitHub #175): how an invoice was paid (InvoicePayments.php). The rows a payment leaves are written to
 * in-memory SQLite as ServiceTransaction, Service and MassPay write them; the total is the invoice's lines.
 */

use ClientFence\Mod\Invoice\Api\Guest;
use ClientFence\Mod\Invoice\InvoicePayments;
use ClientFence\Mod\Invoice\InvoicePdf;
use ClientFence\Mod\Invoice\Service;
use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

use function Tests\Helpers\container;

/** Invoice #30 of client #7: one 25.00 line, plus $rows ([table, row]). Gateways: #1 Stripe, #2 Bank transfer. */
function paymentsDi(string $status, array $rows, float $total = 25.0): Pimple\Container
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, gateway_id INTEGER, paid_at TEXT)',
        'CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, task TEXT, unit TEXT, price REAL, quantity REAL)',
        'CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, amount REAL, description TEXT, created_at TEXT)',
        'CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, gateway_id INTEGER, txn_id TEXT, txn_status TEXT, amount TEXT, currency TEXT, type TEXT, status TEXT, error TEXT, ipn TEXT, note TEXT, created_at TEXT)',
        'CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, client_id INTEGER, amount REAL, created_at TEXT)',
        'CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE mod_clientfence_import_map (source TEXT, entity TEXT, source_id TEXT, target_id INTEGER)',
        'CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, client_id INTEGER, extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT, meta_value TEXT, created_at TEXT)',
    ] as $sql) {
        $db->executeStatement($sql);
    }
    $db->insert('pay_gateway', ['id' => 1, 'name' => 'Stripe']);
    $db->insert('pay_gateway', ['id' => 2, 'name' => 'Bank transfer']);
    // The method once picked: never shown for itself.
    $db->insert('invoice', ['id' => 30, 'client_id' => 7, 'status' => $status, 'gateway_id' => 2, 'paid_at' => $status === 'unpaid' ? null : '2026-12-24 10:00:05']);
    $db->insert('invoice_item', ['invoice_id' => 30, 'type' => 'custom', 'price' => $total, 'quantity' => 1]);
    foreach ($rows as [$table, $row]) {
        $db->insert($table, $row);
    }
    $di = container();
    $di['dbal'] = $db;
    $service = Mockery::mock(Service::class);
    $service->shouldReceive('getTotalWithTax')->andReturnUsing(fn (Model_Invoice $i): float => (float) $db->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$i->id]));
    $di['mod_service'] = $di->protect(fn (): object => $service);
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->shouldReceive('getExistingModelById')->andReturnUsing(fn (string $model, int $id): Model_Invoice => paymentsInvoice($di, $id));

    return $di;
}

function paymentsInvoice(Pimple\Container $di, int $id = 30): Model_Invoice
{
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach ($di['dbal']->fetchAssociative('SELECT * FROM invoice WHERE id = ?', [$id]) as $column => $value) {
        $invoice->{$column} = $value;
    }

    return $invoice;
}

/** A transaction of invoice #30: 25.00 by Stripe on Dec 24, with $changes. */
function paymentsTx(array $changes = []): array
{
    return ['`transaction`', $changes + ['id' => 1, 'invoice_id' => 30, 'gateway_id' => 1, 'txn_id' => 'pi_3Qx81', 'txn_status' => 'succeeded', 'amount' => '25.00', 'currency' => 'USD', 'type' => 'payment', 'status' => 'processed', 'note' => 'PRIVATE', 'error' => 'PRIVATE', 'ipn' => 'PRIVATE', 'created_at' => '2026-12-24 10:00:00']];
}

function paymentsBalance(string $type, string $rel, float $amount, string $at = '2026-12-24 10:00:05'): array
{
    return ['client_balance', ['client_id' => 7, 'type' => $type, 'rel_id' => $rel, 'amount' => $amount, 'created_at' => $at]];
}

/** The rows as "day method number amount". */
function paymentsShown(Pimple\Container $di, int $id = 30): array
{
    return array_map(static fn (array $row): string => substr($row['date'], 8, 2) . ' ' . ($row['method'] ?? '-') . ' ' . ($row['transaction'] ?? '-') . ' ' . number_format($row['amount'], 2), InvoicePayments::rows($di, paymentsInvoice($di, $id)));
}

test('the payments an invoice received are listed once each, in time order', function (string $status, array $rows, array $shown, float $total = 25.0): void {
    expect(paymentsShown(paymentsDi($status, $rows, $total)))->toBe($shown);
})->with([
    'a gateway payment through the balance' => ['paid', [paymentsTx(), paymentsBalance('transaction', '1', 25), paymentsBalance('invoice', '30', -25)], ['24 Stripe pi_3Qx81 25.00']],
    'the same under the gateway\'s own type' => ['paid', [paymentsTx(), paymentsBalance('Stripe', 'pi_3Qx81', 25), paymentsBalance('invoice', '30', -25)], ['24 Stripe pi_3Qx81 25.00']],
    'credit applied, then a gateway payment' => ['paid', [paymentsTx(['amount' => '15.00']), paymentsBalance('transaction', '1', 15), ['invoice_credit', ['invoice_id' => 30, 'client_id' => 7, 'amount' => 10, 'created_at' => '2026-12-20 09:00:00']], paymentsBalance('invoice', '30', -25)], ['20 Account credit - 10.00', '24 Stripe pi_3Qx81 15.00']],
    'credit taken by itself with a gateway payment' => ['paid', [paymentsTx(['amount' => '15.00']), paymentsBalance('transaction', '1', 15), paymentsBalance('invoice', '30', -25)], ['24 Stripe pi_3Qx81 15.00', '24 Account credit - 10.00']],
    'account credit only' => ['paid', [paymentsBalance('invoice', '30', -25)], ['24 Account credit - 25.00']],
    'two part payments' => ['paid', [paymentsTx(['id' => 2, 'gateway_id' => 2, 'txn_id' => 'TR-2', 'amount' => '15.00']), paymentsTx(['amount' => '10.00', 'created_at' => '2026-12-21 08:00:00']), paymentsBalance('transaction', '1', 10, '2026-12-21 08:00:00'), paymentsBalance('transaction', '2', 15), paymentsBalance('invoice', '30', -25)], ['21 Stripe pi_3Qx81 10.00', '24 Bank transfer TR-2 15.00']],
    'a part paid, unpaid invoice' => ['unpaid', [paymentsTx(['amount' => '10.00']), paymentsBalance('transaction', '1', 10), ['invoice_credit', ['invoice_id' => 30, 'client_id' => 7, 'amount' => 5, 'created_at' => '2026-12-25 09:00:00']]], ['24 Stripe pi_3Qx81 10.00', '25 Account credit - 5.00']],
    'Mark as Paid with a number' => ['paid', [paymentsTx(['gateway_id' => 2, 'txn_id' => 'TR-9', 'txn_status' => null, 'type' => null])], ['24 Bank transfer TR-9 25.00']],
    'Mark as Paid without a number' => ['paid', [paymentsTx(['gateway_id' => 2, 'txn_id' => '', 'txn_status' => null, 'type' => null])], ['24 Bank transfer - 25.00']],
    'a part payment, credit, and the rest marked paid' => ['paid', [paymentsTx(['amount' => '10.00', 'created_at' => '2026-12-20 08:00:00']), paymentsBalance('transaction', '1', 10, '2026-12-20 08:00:00'), ['invoice_credit', ['invoice_id' => 30, 'client_id' => 7, 'amount' => 5, 'created_at' => '2026-12-21 09:00:00']], paymentsBalance('invoice', '30', -15), paymentsTx(['id' => 2, 'gateway_id' => 2, 'txn_id' => null, 'amount' => '10.00'])], ['20 Stripe pi_3Qx81 10.00', '21 Account credit - 5.00', '24 Bank transfer - 10.00']],
    'a method that is gone' => ['paid', [paymentsTx(['gateway_id' => 9])], ['24 - pi_3Qx81 25.00']],
    'a refunded invoice' => ['refunded', [paymentsTx(), paymentsTx(['id' => 2, 'type' => 'refund', 'txn_id' => 're_1'])], ['24 Stripe pi_3Qx81 25.00']],
    'more than the invoice, then paid again' => ['paid', [paymentsTx(['amount' => '40.00']), paymentsBalance('transaction', '1', 40), paymentsBalance('invoice', '30', -25), paymentsTx(['id' => 2, 'txn_id' => 'pi_again', 'created_at' => '2026-12-26 10:00:00']), paymentsBalance('transaction', '2', 25)], ['24 Stripe pi_3Qx81 25.00']],
    'paid in another currency: the amount the invoice counts' => ['paid', [paymentsTx(['note' => 'PayPal: 1250.00 EGP.']), paymentsBalance('PayPal', 'pi_3Qx81', 25), paymentsBalance('invoice', '30', -25)], ['24 Stripe pi_3Qx81 25.00']],
    'an old bank transfer without an amount' => ['paid', [paymentsTx(['gateway_id' => 2, 'txn_id' => 'TR-1', 'amount' => null, 'txn_status' => null]), ['client_balance', ['client_id' => 7, 'type' => 'gift', 'amount' => 25, 'description' => 'Bank transfer transaction No: TR-1']], paymentsBalance('invoice', '30', -25)], ['24 Bank transfer TR-1 25.00']],
    'imported, part paid before' => ['unpaid', [paymentsTx(['amount' => '10.00', 'txn_status' => 'imported']), ['invoice_item', ['invoice_id' => 30, 'type' => 'custom', 'unit' => 'received', 'price' => -10, 'quantity' => 1]]], ['24 Stripe pi_3Qx81 10.00']],
    'paid from credit, then the same amount again from an open tab' => ['paid', [paymentsBalance('invoice', '30', -25), paymentsTx(['created_at' => '2026-12-24 09:00:00']), paymentsBalance('Stripe', 'pi_3Qx81', 25, '2026-12-26 10:00:00')], ['24 Account credit - 25.00']],
    'paid from credit, then a smaller payment' => ['paid', [paymentsBalance('invoice', '30', -25), paymentsTx(['amount' => '10.00']), paymentsBalance('transaction', '1', 10, '2026-12-26 10:00:00')], ['24 Account credit - 25.00']],
    'a payment, credit for the rest, then a late payment' => ['paid', [paymentsTx(['amount' => '15.00']), paymentsBalance('transaction', '1', 15), paymentsBalance('invoice', '30', -25), paymentsTx(['id' => 2, 'txn_id' => 'pi_late', 'amount' => '10.00']), paymentsBalance('transaction', '2', 10, '2026-12-26 10:00:00')], ['24 Stripe pi_3Qx81 15.00', '24 Account credit - 10.00']],
    // The paid date is staff's to change: what the balance did decides, not that date.
    'a payment whose paid date staff moved back' => ['paid', [paymentsTx(['created_at' => '2026-12-27 10:00:00']), paymentsBalance('transaction', '1', 25, '2026-12-27 10:00:00'), paymentsBalance('invoice', '30', -25, '2026-12-27 10:00:00')], ['27 Stripe pi_3Qx81 25.00']],
    'a bank debit started days before the money came' => ['paid', [paymentsTx(['created_at' => '2026-12-19 08:00:00']), paymentsBalance('Stripe', 'pi_3Qx81', 25), paymentsBalance('invoice', '30', -25)], ['24 Stripe pi_3Qx81 25.00']],
    'imported, with a number the importer made up' => ['paid', [paymentsTx(['amount' => '10.00', 'txn_id' => 'blesta-55', 'txn_status' => 'imported']), paymentsTx(['id' => 2, 'amount' => '15.00', 'txn_id' => 'blesta-55-A', 'txn_status' => 'imported'])], ['24 Stripe - 10.00', '24 Stripe blesta-55-A 15.00']],
    'nothing recorded' => ['paid', [], []],
    'cancelled: its payment is free credit' => ['canceled', [paymentsTx(['amount' => '10.00']), paymentsBalance('transaction', '1', 10)], []],
    'a credit note' => ['refunded', [paymentsBalance('invoice', '30', -25)], [], -25.0],
]);

test('failed, pending, reversed and duplicate transactions are not listed', function (string $status): void {
    $di = paymentsDi($status, [
        paymentsTx(['id' => 1, 'status' => 'error', 'txn_status' => 'failed', 'txn_id' => 'pi_failed']),
        paymentsTx(['id' => 2, 'status' => 'received', 'txn_status' => 'processing', 'txn_id' => 'pi_pending']),
        paymentsTx(['id' => 3, 'status' => 'processing', 'txn_id' => 'pi_working']),
        paymentsTx(['id' => 4, 'status' => 'reversed', 'txn_id' => 'TR-reversed']), paymentsBalance('transaction', '4', 25), paymentsBalance('transaction', '4', -25),
        // The same payment's second notice: processed without an amount.
        paymentsTx(['id' => 5, 'amount' => '10.00']), paymentsTx(['id' => 6, 'amount' => null]), paymentsBalance('Stripe', 'pi_3Qx81', 10),
    ]);

    expect(paymentsShown($di))->toBe(['24 Stripe pi_3Qx81 10.00']);
})->with(['paid', 'unpaid']);

// The adapters mark their transaction processed after the invoice is paid, so after the paid email.
test('the payment that is paying the invoice is on its paid email', function (array $rows, array $shown): void {
    expect(paymentsShown(paymentsDi('paid', [...$rows, paymentsBalance('invoice', '30', -25)])))->toBe($shown);
})->with([
    'a gateway' => [[paymentsTx(['status' => 'received']), paymentsBalance('Stripe', 'pi_3Qx81', 25)], ['24 Stripe pi_3Qx81 25.00']],
    'a gateway payment processed again after an error' => [[paymentsTx(['status' => 'error']), paymentsBalance('Stripe', 'pi_3Qx81', 25)], ['24 Stripe pi_3Qx81 25.00']],
    'a bank transfer staff process, no amount entered' => [[paymentsTx(['gateway_id' => 2, 'txn_id' => 'TR-3', 'status' => 'received', 'amount' => null]), paymentsBalance('transaction', '1', 25)], ['24 Bank transfer TR-3 25.00']],
    'a second payment without a number' => [[paymentsTx(['gateway_id' => 2, 'txn_id' => '', 'amount' => '10.00']), paymentsBalance('transaction', '1', 10, '2026-12-20 08:00:00'), paymentsTx(['id' => 2, 'gateway_id' => 2, 'txn_id' => '', 'status' => 'received', 'amount' => '15.00']), paymentsBalance('transaction', '2', 15)], ['20 Bank transfer - 10.00', '24 Bank transfer - 15.00']],
    'the return and the notice of one payment' => [[paymentsTx(['status' => 'received']), paymentsTx(['id' => 2, 'status' => 'processing']), paymentsBalance('Stripe', 'pi_3Qx81', 25)], ['24 Stripe pi_3Qx81 25.00']],
]);

test('an invoice paid through a Mass Pay invoice names that payment', function (array $payments, array $child, array $group): void {
    $at = '2026-12-24 10:00:09';
    $di = paymentsDi('paid', [
        ['invoice', ['id' => 40, 'client_id' => 7, 'status' => 'paid', 'paid_at' => $at]],
        ['invoice_item', ['invoice_id' => 40, 'type' => 'deposit', 'task' => 'mass_pay:30', 'price' => 25, 'quantity' => 1]],
        ['invoice_item', ['invoice_id' => 40, 'type' => 'deposit', 'task' => 'mass_pay:31', 'price' => 50, 'quantity' => 1]],
        ['extension_meta', ['client_id' => 7, 'extension' => 'mod_invoice', 'rel_type' => 'invoice', 'rel_id' => '40', 'meta_key' => 'mass_pay_settled', 'created_at' => $at]],
        ['invoice_credit', ['invoice_id' => 30, 'client_id' => 7, 'amount' => 25, 'created_at' => $at]],
        paymentsBalance('invoice', '30', -25),
        ...$payments,
    ]);

    expect(paymentsShown($di))->toBe($child)->and(paymentsShown($di, 40))->toBe($group);
})->with([
    'one payment' => [[paymentsTx(['invoice_id' => 40, 'amount' => '75.00']), paymentsBalance('transaction', '1', 75)], ['24 Stripe pi_3Qx81 25.00'], ['24 Stripe pi_3Qx81 75.00']],
    'one payment, still being recorded (the paid email)' => [[paymentsTx(['invoice_id' => 40, 'amount' => '75.00', 'status' => 'received']), paymentsBalance('transaction', '1', 75)], ['24 Stripe pi_3Qx81 25.00'], ['24 Stripe pi_3Qx81 75.00']],
    'paid in parts' => [[paymentsTx(['invoice_id' => 40, 'amount' => '35.00']), paymentsTx(['id' => 2, 'invoice_id' => 40, 'gateway_id' => 2, 'txn_id' => 'TR-2', 'amount' => '40.00'])], ['24 Stripe, Bank transfer pi_3Qx81, TR-2 25.00'], ['24 Stripe pi_3Qx81 35.00', '24 Bank transfer TR-2 40.00']],
    'nothing recorded on it' => [[], ['24 Account credit - 25.00'], []],
]);

test('a row has only the date, method, number and amount, and nothing of another invoice or client', function (): void {
    $di = paymentsDi('paid', [
        paymentsTx(), paymentsBalance('invoice', '30', -25),
        ['invoice', ['id' => 31, 'client_id' => 8, 'status' => 'paid', 'paid_at' => '2026-12-24 10:00:00']],
        ['invoice_item', ['invoice_id' => 31, 'type' => 'custom', 'price' => 50, 'quantity' => 1]],
        // Client #7's balance row never counts for client #8's invoice.
        paymentsTx(['id' => 2, 'invoice_id' => 31, 'status' => 'error', 'txn_id' => 'pi_other']), paymentsBalance('Stripe', 'pi_other', 50),
    ]);

    expect(InvoicePayments::rows($di, paymentsInvoice($di)))->toBe([['date' => '2026-12-24 10:00:00', 'method' => 'Stripe', 'transaction' => 'pi_3Qx81', 'amount' => 25.0]])
        ->and(paymentsShown($di, 31))->toBe([]);
});

test('the invoice API gives the payments to whoever may open the invoice, and nothing to anyone else', function (bool $allowed): void {
    $di = paymentsDi('paid', [paymentsTx()]);
    $di['db']->shouldReceive('findOne')->andReturn(paymentsInvoice($di));
    $di['rate_limiter'] = Mockery::mock()->shouldIgnoreMissing();
    $di['auth'] = Mockery::mock(['isClientLoggedIn' => false]);
    $service = ($di['mod_service'])('Invoice');
    $check = $service->shouldReceive('checkInvoiceAuth')->once();
    if (!$allowed) {
        $check->andThrow(new ClientFence\InformationException('You do not have permission to perform this action', [], 403));
    }
    $service->shouldReceive('toApiArray')->times($allowed ? 1 : 0)->andReturn(['id' => 30]);
    $api = apiEndpoint(new Guest());
    $api->setDi($di);
    $api->setService($service);
    $api->setIdentity(new Model_Admin());
    $get = fn (): array => $api->get(['hash' => str_repeat('a', 32)]);

    $allowed ? expect($get()['payments'])->toHaveCount(1) : expect($get)->toThrow(ClientFence\InformationException::class);
})->with(['may open it' => [true], 'may not' => [false]]);

$payments = [
    ['date' => '2026-12-20 09:00:00', 'method' => 'Account credit', 'transaction' => null, 'amount' => 10.0],
    ['date' => '2026-12-24 10:00:00', 'method' => 'Pay <b>now</b>', 'transaction' => 'pi_"<i>3Qx81', 'amount' => 15.0],
];

test('the invoice page and its print list the payments, escaped, and nothing without them', function (string $template, bool $listed) use ($payments): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_THEMES . '/palisade/html/' . $template, [
        'invoice' => new PermissiveStub(['status' => 'paid', 'currency' => 'USD', 'total' => 25, 'balance_due' => 0, 'amount_paid' => 25, 'tax' => 0, 'discount' => 0, 'lines' => [], 'due_at' => '', 'paid_at' => '', 'created_at' => '2026-12-20 09:00:00', 'payments' => $listed ? $payments : []]),
        'client' => null,
    ]);

    if (!$listed) {
        expect($html)->not->toContain('>Payments</h2>')->not->toContain('Transaction ID');

        return;
    }
    expect($html)->toContain('>Payments</h2>')->toContain('Account credit')->toContain('10')
        ->toContain('Pay &lt;b&gt;now&lt;/b&gt;')->not->toContain('<b>now')
        ->toContain('title="pi_&quot;&lt;i&gt;3Qx81">pi_&quot;&lt;i&gt;3Qx81</bdi>');
})->with(['mod_invoice_invoice.html.twig', 'mod_invoice_print.html.twig'])->with(['payments' => [true], 'none' => [false]]);

test('the paid email has the method and number of its payment, and one line for each of several', function () use ($payments): void {
    $render = fn (array $payments): string => (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Invoice/templates/email/mod_invoice_paid.html.twig', [
        'invoice' => ['serie_nr' => 'CF-1', 'hash' => 'abc', 'total' => 25, 'currency' => 'USD', 'paid_at' => '2026-12-24 10:00:05', 'created_at' => '2026-12-20 09:00:00', 'payments' => $payments],
        'c' => ['first_name' => 'Jane', 'last_name' => 'Doe'],
    ], emailMode: true);

    expect($render([$payments[1]]))->toContain('>Payment method</td>')->toContain('>Pay &lt;b&gt;now&lt;/b&gt;</td>')->toContain('pi_&quot;&lt;i&gt;3Qx81</span>')
        ->and($render($payments))->toContain('>Account credit &middot; $10.00</td>')->toContain('>Pay &lt;b&gt;now&lt;/b&gt; &middot; $15.00</td>')
        ->and(substr_count($render($payments), 'Transaction ID'))->toBe(1)
        ->and($render([]))->not->toContain('Payment method')->not->toContain('Transaction ID');
});

test('the invoice PDF lists the payments, a long number in pieces, in both directions', function (string $locale) use ($payments): void {
    [$di, $data] = invoicePdfFixture($locale);
    $data['invoice']['payments'] = [$payments[0], ['transaction' => str_repeat('a', 28) . 'bc'] + $payments[1]];
    $html = fn (array $data): string => (new ReflectionMethod(InvoicePdf::class, 'html'))->invoke(null, $di, $data, static fn (mixed $amount): string => (string) $amount, $locale);
    $text = ClientFence\Mod\Invoice\RtlPdf::text($locale !== 'en_US');
    $heading = '>' . $text(__trans('Payments')) . '</b>';

    expect($html($data))->toContain($heading)->toContain($text(__trans('Account credit')))->toContain($text(str_repeat('a', 28)) . '<br>' . $text('bc'))
        ->toContain('&lt;b&gt;')->not->toContain('<b>now')
        ->and(InvoicePdf::render($di, $data, $locale))->toStartWith('%PDF-');
    $data['invoice']['payments'] = [];
    expect($html($data))->not->toContain($heading);
})->with(['English' => ['en_US'], 'Arabic' => ['ar_SA']]);

test('the amount paid and the discount keep their minus in front in a right-to-left page (CF-856)', function (string $template, int $amounts): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_THEMES . '/palisade/html/' . $template, [
        'invoice' => new PermissiveStub(['status' => 'unpaid', 'currency' => 'USD', 'total' => 25, 'balance_due' => 15, 'amount_paid' => 10, 'tax' => 0, 'discount' => 5, 'lines' => [], 'due_at' => '', 'paid_at' => '', 'created_at' => '2026-12-20 09:00:00', 'payments' => []]),
        'client' => null,
    ]);

    expect(preg_match_all('#<bdi dir="ltr">−\$[\d.]+</bdi>#', $html))->toBe($amounts)
        ->and(preg_match_all('#−\$#', $html))->toBe($amounts);
})->with([['mod_invoice_invoice.html.twig', 2], ['mod_invoice_print.html.twig', 1]]);
