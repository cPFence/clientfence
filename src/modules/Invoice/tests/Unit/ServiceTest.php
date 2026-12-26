<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Client\Service as ClientService;
use ClientFence\Mod\Currency\Entity\Currency as CurrencyEntity;
use ClientFence\Mod\Currency\Repository\CurrencyRepository;
use ClientFence\Mod\Currency\Service as CurrencyService;
use ClientFence\Mod\Email\Service as EmailService;
use ClientFence\Mod\Invoice\Service;
use ClientFence\Mod\Invoice\ServiceInvoiceItem;
use ClientFence\Mod\Invoice\ServicePayGateway;
use ClientFence\Mod\Invoice\ServiceSubscription;
use ClientFence\Mod\Invoice\ServiceTax;
use ClientFence\Mod\Order\Service as OrderService;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Service as ProductService;
use ClientFence\Mod\System\Service as SystemService;

use function Tests\Helpers\container;
use function Tests\Helpers\moduleService;
use function Tests\Helpers\order;

test('markAsPaid leaves a concurrently paid invoice and its items alone', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 7;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->status = Model_InvoiceItem::STATUS_EXECUTED;
    $item->charged = true;

    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $dbal->shouldReceive('getDatabase')->andReturn('clientfence');
    $dbal->shouldReceive('fetchOne')->once()->with('SELECT GET_LOCK(?, ?)', [ClientFence\Tools::lockName($dbal, 'fb:credit_payment:client:7'), 10])->ordered()->andReturn(1);
    $dbal->shouldReceive('fetchAssociative')->once()->with('SELECT * FROM invoice WHERE id = ?', [10])->ordered()
        ->andReturn(['id' => 10, 'client_id' => 7, 'status' => Model_Invoice::STATUS_PAID]);
    $dbal->shouldReceive('fetchOne')->once()->with('SELECT RELEASE_LOCK(?)', [ClientFence\Tools::lockName($dbal, 'fb:credit_payment:client:7')])->ordered()->andReturn(1);
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldNotReceive('find', 'store', 'dispense');
    $itemService = Mockery::mock(ServiceInvoiceItem::class);
    $itemService->shouldNotReceive('markAsPaid', 'creditInvoiceItem', 'executeTask');
    $di = container();
    $di['dbal'] = $dbal;
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(moduleService(['invoice:invoiceitem' => $itemService]));
    $service = new Service();
    $service->setDi($di);

    expect($service->markAsPaid($invoice))->toBeTrue()
        ->and($invoice->status)->toBe(Model_Invoice::STATUS_PAID)
        ->and($item->status)->toBe(Model_InvoiceItem::STATUS_EXECUTED)
        ->and($item->charged)->toBeTruthy()
        ->and($di['events_manager']->events)->toBe([])
        ->and($di['logger']->calls)->toBe([]);
});

test('settlement debits reconcile extended line tax to the invoice total', function (array $lines, array $expected): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'currency' => 'USD', 'status' => 'unpaid', 'taxrate' => 20] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $items = [];
    foreach ($lines as $key => [$price, $quantity]) {
        $item = new Model_InvoiceItem();
        $item->loadBean(new Tests\Helpers\DummyBean());
        foreach (['id' => $key + 1, 'invoice_id' => 10, 'type' => Model_InvoiceItem::TYPE_CUSTOM, 'title' => 'Line ' . $key, 'price' => $price, 'quantity' => $quantity, 'taxed' => 1, 'charged' => 0] as $column => $value) {
            $item->{$column} = $value;
        }
        $items[] = $item;
    }
    $debits = [];
    $di = container();
    $db = $di['db'];
    $db->shouldReceive('find')->with('InvoiceItem', Mockery::type('string'), Mockery::type('array'))->andReturn($items);
    $db->shouldReceive('dispense')->with('ClientBalance')->andReturnUsing(function (): Model_ClientBalance {
        $credit = new Model_ClientBalance();
        $credit->loadBean(new Tests\Helpers\DummyBean());

        return $credit;
    });
    $db->shouldReceive('store')->andReturnUsing(function ($model) use (&$debits): int {
        if ($model instanceof Model_ClientBalance) {
            $debits[] = -(float) $model->amount;
        }

        return 1;
    });
    $itemService = new ServiceInvoiceItem();
    $itemService->setDi($di);
    $repository = Mockery::mock(CurrencyRepository::class);
    $repository->shouldReceive('getRateByCode')->with('USD')->andReturn(1.0);
    $currency = Mockery::mock(CurrencyService::class);
    $currency->shouldReceive('getCurrencyRepository')->andReturn($repository);
    $di['mod_service'] = $di->protect(moduleService(['invoice:invoiceitem' => $itemService, 'currency' => $currency]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('countIncome', 'addNote');
    $service->setDi($di);
    $total = $service->getTotalWithTax($invoice);

    expect($service->markAsPaid($invoice, true, false, true))->toBeTrue()
        ->and($debits)->toBe($expected)
        ->and(round(array_sum($debits), 2))->toBe(round($total, 2));
})->with([
    'quantity tax' => [[[0.03, 1000]], [36.0]],
    'last line rounding' => [[[0.03, 1], [0.03, 1], [0.03, 1]], [0.04, 0.04, 0.03]],
]);

test('Manage requires Mark as Paid for Add Funds invoices', function (bool $deposit): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->type = $deposit ? Model_InvoiceItem::TYPE_DEPOSIT : Model_InvoiceItem::TYPE_CUSTOM;
    $di = container();
    $di['db']->shouldReceive('find')->with('InvoiceItem', 'invoice_id = ?', [10])->andReturn([$item]);
    $di['db']->shouldNotReceive('dispense');
    $clientService = Mockery::mock(ClientService::class);
    $clientService->shouldNotReceive('addFunds');
    $di['mod_service'] = $di->protect(moduleService(['client' => $clientService]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->andReturn([]);
    if ($deposit) {
        $di['db']->shouldNotReceive('store');
        $service->shouldNotReceive('markAsPaid');
    } else {
        $service->shouldReceive('markAsPaid')->once()->with($invoice, false)->andReturnUsing(function (Model_Invoice $model): bool {
            $model->status = Model_Invoice::STATUS_PAID;

            return true;
        });
    }
    $service->setDi($di);

    if ($deposit) {
        expect(fn () => $service->updateInvoice($invoice, ['status' => 'paid']))
            ->toThrow(ClientFence\InformationException::class, 'Use Mark as Paid to record payment for an Add Funds invoice.')
            ->and($invoice->status)->toBe(Model_Invoice::STATUS_UNPAID);
    } else {
        expect($service->updateInvoice($invoice, ['status' => 'paid']))->toBeTrue()
            ->and($invoice->status)->toBe(Model_Invoice::STATUS_PAID);
    }
})->with(['Add Funds' => true, 'ordinary invoice' => false]);

test('Mark as Paid records and credits only the unpaid deposit remainder', function (float $before, float $remaining): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, status TEXT, txn_status TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, client_id INTEGER, amount REAL, created_at TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, task TEXT)');
    $dbal->insert('invoice', ['id' => 10, 'status' => 'unpaid']);
    $dbal->insert('"transaction"', ['id' => 1, 'invoice_id' => 10, 'amount' => $before, 'status' => 'processed']);
    $dbal->insert('"transaction"', ['id' => 2, 'invoice_id' => 10, 'amount' => 80, 'status' => 'received']);
    $dbal->insert('"transaction"', ['id' => 3, 'invoice_id' => 99, 'amount' => 90, 'status' => 'processed']);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'gateway_id' => 5, 'currency' => 'USD', 'status' => 'unpaid'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 5, 'enabled' => 1, 'gateway' => 'Custom', 'name' => 'Bank transfer'] as $key => $value) {
        $gateway->{$key} = $value;
    }
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->type = Model_InvoiceItem::TYPE_DEPOSIT;
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 7;
    $transaction = new Model_Transaction();
    $transaction->loadBean(new Tests\Helpers\DummyBean());
    $transaction->invoice_id = 10;
    $di = container();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('getExistingModelById')->with('PayGateway', 5, Mockery::any())->andReturn($gateway);
    $di['db']->shouldReceive('getExistingModelById')->with('Client', 7, Mockery::any())->andReturn($client);
    $di['db']->shouldReceive('find')->with('InvoiceItem', 'invoice_id = ?', [10])->andReturn([$item]);
    $transactions = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    $clientService = Mockery::mock(ClientService::class);
    $balance = $before;
    if ($remaining > 0) {
        $transactions->shouldReceive('create')->once()->andReturn(4);
        $di['db']->shouldReceive('getExistingModelById')->with('Transaction', 4, Mockery::any())->andReturn($transaction);
        $di['db']->shouldReceive('store')->once()->with($transaction)->andReturn(4);
        $clientService->shouldReceive('addFunds')->once()->with($client, $remaining, Mockery::type('string'), ['type' => 'invoice', 'rel_id' => '10'])
            ->andReturnUsing(function ($client, float $amount) use (&$balance): bool {
                $balance += $amount;

                return true;
            });
    } else {
        $transactions->shouldNotReceive('create');
        $clientService->shouldNotReceive('addFunds');
        $di['db']->shouldNotReceive('store');
    }
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactions, 'client' => $clientService]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(100.0);
    // A payment recorded now defers the paid event and tasks to after its commit.
    $service->shouldReceive('markAsPaid')->once()->with(...($remaining > 0 ? [$invoice, false, false, true] : [$invoice, false]))->andReturnUsing(function (Model_Invoice $model): bool {
        $model->status = Model_Invoice::STATUS_PAID;

        return true;
    });
    $service->setDi($di);

    expect($service->markAsPaidByAdmin($invoice, ['transactionId' => 'bank-remainder']))->toBeTrue()
        ->and($balance)->toBe(100.0)
        ->and($invoice->status)->toBe(Model_Invoice::STATUS_PAID);
    if ($remaining > 0) {
        expect($transaction->amount)->toBe(60.0)->and($transaction->status)->toBe(Model_Transaction::STATUS_PROCESSED);
    }
})->with(['partly paid' => [40.0, 60.0], 'fully credited' => [100.0, 0.0]]);

// CF-177: an amount below the balance due on Mark as Paid is a part payment on any payment method, recorded without the
// gateway (a processed staff transaction whose amount waits on the client's balance); the rest then pays the invoice
// through the usual Mark as Paid path, which takes the recorded part from the balance (counted once).
test('Mark as Paid with an amount records a part payment, then the rest pays the invoice', function (string $code): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, gateway_id INTEGER)');
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, status TEXT, txn_status TEXT, currency TEXT, created_at TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, task TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, client_id INTEGER, amount REAL, created_at TEXT)');
    $dbal->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, description TEXT, amount REAL, created_at TEXT, updated_at TEXT)');
    $dbal->insert('invoice', ['id' => 10, 'status' => 'unpaid', 'gateway_id' => 5]);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'gateway_id' => 5, 'currency' => 'USD', 'status' => 'unpaid'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 5, 'enabled' => 1, 'gateway' => $code, 'name' => $code] as $key => $value) {
        $gateway->{$key} = $value;
    }
    $part = new Model_Transaction();
    $part->loadBean(new Tests\Helpers\DummyBean());
    $part->id = 4;
    $part->invoice_id = 10;
    $part->status = Model_Transaction::STATUS_RECEIVED;
    $rest = new Model_Transaction();
    $rest->loadBean(new Tests\Helpers\DummyBean());
    $rest->id = 5;
    $rest->invoice_id = 10;
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('getExistingModelById')->with('PayGateway', 5, Mockery::any())->andReturn($gateway);
    $di['db']->shouldReceive('getExistingModelById')->with('Transaction', 4, Mockery::any())->andReturn($part);
    $di['db']->shouldReceive('getExistingModelById')->with('Transaction', 5, Mockery::any())->andReturn($rest);
    $di['db']->shouldReceive('store')->once()->with($part)->andReturnUsing(function (Model_Transaction $tx) use ($dbal): int {
        $dbal->insert('"transaction"', ['id' => 4, 'invoice_id' => 10, 'amount' => $tx->amount, 'status' => $tx->status]);

        return 4;
    });
    // The rest is recorded on every method; a card gateway's is claimed at once, so cron never hands it to the adapter.
    $di['db']->shouldReceive('store')->once()->with($rest)->andReturn(5);
    $transactions = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    $transactions->shouldReceive('create')->once()->with(Mockery::on(fn (array $data): bool => ($data['amount'] ?? null) === 40.0 && $data['source'] === 'admin' && $data['txn_id'] === 'bank-1' && (int) $data['invoice_id'] === 10))->andReturn(4);
    $transactions->shouldReceive('claimForProcessing')->once()->with(4)->andReturnTrue();
    // As a gateway payment's: the amount goes to the client's balance.
    $transactions->shouldReceive('debitTransaction')->once()->with($part)->andReturnUsing(function (Model_Transaction $tx) use ($dbal): void {
        $dbal->insert('client_balance', ['client_id' => 7, 'type' => 'transaction', 'rel_id' => '4', 'amount' => $tx->amount]);
    });
    // Nothing goes to the gateway: its adapter never processes the payment.
    $transactions->shouldNotReceive('preProcessTransaction');
    $transactions->shouldNotReceive('processTransaction');
    $transactions->shouldReceive('create')->once()->with(Mockery::on(fn (array $data): bool => $data['txn_id'] === 'bank-2'))->andReturn(5);
    $transactions->shouldReceive('claimForProcessing')->times($code === 'Custom' ? 0 : 1)->with(5)->andReturnTrue();
    $gateways = Mockery::mock(ClientFence\Mod\Invoice\ServicePayGateway::class);
    $gateways->shouldReceive('getAdapterClassName')->andReturn(stdClass::class);
    $gateways->shouldNotReceive('getPaymentAdapter');
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactions, 'invoice:paygateway' => $gateways]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(100.0);
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturnFalse();
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturnUsing(function (Model_Invoice $model): bool {
        $model->status = Model_Invoice::STATUS_PAID;

        return true;
    });
    // 60 is still due after the part payment: the client's other credit does not pay it.
    $service->shouldNotReceive('tryPayWithCredits');
    $service->setDi($di);

    expect($service->markAsPaidByAdmin($invoice, ['transactionId' => 'bank-1'], true, 40.0))->toBeTrue()
        ->and($invoice->status)->toBe(Model_Invoice::STATUS_UNPAID)
        ->and($part->status)->toBe(Model_Transaction::STATUS_PROCESSED)
        ->and($part->amount)->toBe(40.0)
        ->and($service->getAmountPaid($invoice))->toBe(40.0)
        ->and($service->getBalanceDue($invoice))->toBe(60.0);

    // The rest: the recorded 40.00 is taken from the balance (which ends at zero), and the invoice is paid.
    expect($service->markAsPaidByAdmin($invoice, ['transactionId' => 'bank-2'], true, 60.0))->toBeTrue()
        ->and($invoice->status)->toBe(Model_Invoice::STATUS_PAID)
        ->and((float) $dbal->fetchOne("SELECT SUM(amount) FROM client_balance WHERE type = 'invoice' AND rel_id = '10'"))->toBe(-40.0)
        ->and((float) $dbal->fetchOne('SELECT SUM(amount) FROM client_balance WHERE client_id = 7'))->toBe(0.0);
    expect($rest->amount)->toBe(60.0)->and($rest->status)->toBe(Model_Transaction::STATUS_PROCESSED);
})->with(['manual method' => ['Custom'], 'card gateway' => ['Stripe']]);

// CF-177: the rest recorded with the part payment's own transaction ID would overwrite that payment's amount.
// CF-177: a part payment that removes the gateway fee on what is left (100 + 3.30 fee, 100 recorded) covers the invoice,
// which is then settled with that payment, as after a gateway part payment.
test('Mark as Paid settles an invoice that a part payment covers once the fee is gone', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, gateway_id INTEGER)');
    $dbal->insert('invoice', ['id' => 10, 'status' => 'unpaid', 'gateway_id' => null]);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'gateway_id' => null, 'currency' => 'USD', 'status' => 'unpaid'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 5, 'enabled' => 1, 'gateway' => 'Custom', 'name' => 'Custom'] as $key => $value) {
        $gateway->{$key} = $value;
    }
    $part = new Model_Transaction();
    $part->loadBean(new Tests\Helpers\DummyBean());
    $part->id = 4;
    $part->status = Model_Transaction::STATUS_RECEIVED;
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('getExistingModelById')->with('PayGateway', 5, Mockery::any())->andReturn($gateway);
    $di['db']->shouldReceive('getExistingModelById')->with('Transaction', 4, Mockery::any())->andReturn($part);
    $di['db']->shouldReceive('store')->andReturn(4);
    $transactions = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    $transactions->shouldReceive('create')->once()->andReturn(4);
    $transactions->shouldReceive('claimForProcessing')->once()->andReturnTrue();
    $transactions->shouldReceive('debitTransaction')->once();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactions]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturnFalse();
    // 103.30 due when recorded; nothing once the fee on what is left is gone.
    $service->shouldReceive('getBalanceDue')->with($invoice)->andReturn(103.30, 0.0);
    $service->shouldReceive('tryPayWithCredits')->once()->with($invoice)->andReturnTrue();
    $service->setDi($di);

    expect($service->markAsPaidByAdmin($invoice, ['gateway_id' => 5, 'transactionId' => 'bank-1'], true, 100.0))->toBeTrue();
});

// A draft is approved first: paid as a draft, the client got the payment email for an invoice it was never sent.
test('Mark as Paid refuses a draft invoice', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 0] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('markAsPaid');
    $service->setDi(container());

    expect(fn () => $service->markAsPaidByAdmin($invoice, ['transactionId' => 'bank-1']))
        ->toThrow(ClientFence\InformationException::class, 'A draft invoice cannot be marked as paid.');
});

test('Mark as Paid refuses the transaction ID of a recorded part payment', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, status TEXT, txn_status TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, client_id INTEGER, amount REAL, created_at TEXT)');
    $dbal->insert('invoice', ['id' => 10, 'status' => 'unpaid']);
    $dbal->insert('"transaction"', ['id' => 4, 'invoice_id' => 10, 'amount' => 40, 'status' => 'processed']);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'gateway_id' => 5, 'currency' => 'USD', 'status' => 'unpaid'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 5, 'enabled' => 1, 'gateway' => 'Custom', 'name' => 'Custom'] as $key => $value) {
        $gateway->{$key} = $value;
    }
    $part = new Model_Transaction();
    $part->loadBean(new Tests\Helpers\DummyBean());
    $part->id = 4;
    $part->invoice_id = 10;
    $part->amount = 40.0;
    $part->status = Model_Transaction::STATUS_PROCESSED;
    $di = container();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('getExistingModelById')->with('PayGateway', 5, Mockery::any())->andReturn($gateway);
    $di['db']->shouldReceive('getExistingModelById')->with('Transaction', 4, Mockery::any())->andReturn($part);
    $di['db']->shouldNotReceive('store');
    $transactions = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    $transactions->shouldReceive('create')->once()->andReturn(4);
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactions]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(100.0);
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturnFalse();
    $service->shouldNotReceive('markAsPaid');
    $service->setDi($di);

    expect(fn () => $service->markAsPaidByAdmin($invoice, ['transactionId' => 'bank-1'], true, 60.0))
        ->toThrow(ClientFence\InformationException::class, 'This transaction ID is already recorded.')
        ->and($part->amount)->toBe(40.0);
});

test('Mark as Paid refuses an amount above the balance due', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, status TEXT, txn_status TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, client_id INTEGER, amount REAL, created_at TEXT)');
    $dbal->insert('invoice', ['id' => 10, 'status' => 'unpaid']);
    $dbal->insert('"transaction"', ['id' => 1, 'invoice_id' => 10, 'amount' => 40, 'status' => 'processed']);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'gateway_id' => 5, 'currency' => 'USD', 'status' => 'unpaid'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $di = container();
    $di['dbal'] = $dbal;
    $transactions = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    $transactions->shouldNotReceive('create');
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactions]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(100.0);
    $service->shouldNotReceive('markAsPaid');
    $service->setDi($di);

    expect(fn () => $service->markAsPaidByAdmin($invoice, ['gateway_id' => 5, 'transactionId' => 'bank-1'], true, 60.01))
        ->toThrow(ClientFence\InformationException::class, 'more than the balance due (60.00)');
});

// CF-291: the receipt, the use of the recorded payments and the paid status are written together: a failure keeps none of
// them and fires no paid event, and the retry records the payment once.
test('Mark as Paid keeps nothing of a payment whose receipt fails to save, and the retry records it once', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, status TEXT, txn_status TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, client_id INTEGER, amount REAL, created_at TEXT)');
    $dbal->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, description TEXT, amount REAL, created_at TEXT, updated_at TEXT)');
    $dbal->insert('invoice', ['id' => 10, 'status' => 'unpaid']);
    // 40.00 recorded earlier waits on the client's balance.
    $dbal->insert('"transaction"', ['id' => 4, 'invoice_id' => 10, 'amount' => 40, 'status' => 'processed']);
    $dbal->insert('client_balance', ['client_id' => 7, 'type' => 'transaction', 'rel_id' => '4', 'amount' => 40]);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'gateway_id' => 5, 'currency' => 'USD', 'status' => 'unpaid'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 5, 'enabled' => 1, 'gateway' => 'Custom', 'name' => 'Bank transfer'] as $key => $value) {
        $gateway->{$key} = $value;
    }
    $receipt = new Model_Transaction();
    $receipt->loadBean(new Tests\Helpers\DummyBean());
    $receipt->id = 5;
    $receipt->invoice_id = 10;
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('getExistingModelById')->with('PayGateway', 5, Mockery::any())->andReturn($gateway);
    $di['db']->shouldReceive('getExistingModelById')->with('Transaction', 5, Mockery::any())->andReturn($receipt);
    $saves = 0;
    $di['db']->shouldReceive('store')->twice()->with($receipt)->andReturnUsing(function (Model_Transaction $tx) use ($dbal, &$saves): int {
        if (++$saves === 1) {
            throw new RuntimeException('Lost connection to the database');
        }
        $dbal->update('"transaction"', ['amount' => $tx->amount, 'status' => $tx->status], ['id' => 5]);

        return 5;
    });
    $transactions = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    $transactions->shouldReceive('create')->twice()->andReturnUsing(function () use ($dbal, $receipt): int {
        $dbal->insert('"transaction"', ['id' => 5, 'invoice_id' => 10, 'status' => 'received']);
        $receipt->status = Model_Transaction::STATUS_RECEIVED;

        return 5;
    });
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactions]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(100.0);
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturnFalse();
    $service->shouldReceive('markAsPaid')->twice()->with($invoice, false, false, true)->andReturnUsing(function (Model_Invoice $model) use ($dbal): bool {
        $dbal->update('invoice', ['status' => 'paid'], ['id' => 10]);
        $model->status = Model_Invoice::STATUS_PAID;

        return true;
    });
    $service->setDi($di);
    $paidEvents = fn (): int => count(array_filter($di['events_manager']->events, fn ($event): bool => ($event['event'] ?? null) === 'onAfterAdminInvoicePaymentReceived'));

    expect(fn () => $service->markAsPaidByAdmin($invoice, ['transactionId' => 'bank-2']))->toThrow(RuntimeException::class, 'Lost connection');
    // The caller's object is unpaid again too: Add New Order saves it with a note after a failure (Order\Service::approveStaffInvoice()).
    expect($invoice->status)->toBe(Model_Invoice::STATUS_UNPAID)
        ->and($dbal->isTransactionActive())->toBeFalse()
        ->and($dbal->fetchOne('SELECT status FROM invoice WHERE id = 10'))->toBe('unpaid')
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM "transaction" WHERE id = 5'))->toBe(0)
        ->and((float) $dbal->fetchOne('SELECT SUM(amount) FROM client_balance WHERE client_id = 7'))->toBe(40.0)
        ->and($paidEvents())->toBe(0);

    expect($service->markAsPaidByAdmin($invoice, ['transactionId' => 'bank-2']))->toBeTrue()
        ->and($dbal->fetchOne('SELECT status FROM "transaction" WHERE id = 5'))->toBe(Model_Transaction::STATUS_PROCESSED)
        ->and((float) $dbal->fetchOne('SELECT amount FROM "transaction" WHERE id = 5'))->toBe(60.0)
        ->and((float) $dbal->fetchOne('SELECT SUM(amount) FROM client_balance WHERE client_id = 7'))->toBe(0.0)
        ->and($paidEvents())->toBe(1);
});

// CF-291: a staff part payment's receipt and its credit are written together: a failed save keeps neither, the retry
// credits it once, and the same reference again is refused.
test('a part payment whose receipt fails to save keeps no credit; the retry credits it once and the same reference is then refused', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, gateway_id INTEGER, txn_id TEXT, amount REAL, status TEXT, txn_status TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, client_id INTEGER, amount REAL, created_at TEXT)');
    $dbal->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, description TEXT, amount REAL, created_at TEXT, updated_at TEXT)');
    $dbal->insert('invoice', ['id' => 10, 'status' => 'unpaid']);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'gateway_id' => null, 'currency' => 'USD', 'status' => 'unpaid'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 5, 'enabled' => 1, 'gateway' => 'Custom', 'name' => 'Bank transfer'] as $key => $value) {
        $gateway->{$key} = $value;
    }
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('getExistingModelById')->with('PayGateway', 5, Mockery::any())->andReturn($gateway);
    $di['db']->shouldReceive('getExistingModelById')->with('Transaction', Mockery::type('int'), Mockery::any())->andReturnUsing(function (string $type, int $id) use ($dbal): Model_Transaction {
        $tx = new Model_Transaction();
        $tx->loadBean(new Tests\Helpers\DummyBean());
        foreach ($dbal->fetchAssociative('SELECT * FROM "transaction" WHERE id = ?', [$id]) as $column => $value) {
            $tx->{$column} = $value;
        }

        return $tx;
    });
    $saves = 0;
    $di['db']->shouldReceive('store')->andReturnUsing(function (Model_Transaction $tx) use ($dbal, &$saves): int {
        if (++$saves === 1) {
            throw new RuntimeException('Lost connection to the database');
        }
        $dbal->update('"transaction"', ['amount' => $tx->amount, 'status' => $tx->status], ['id' => $tx->id]);

        return (int) $tx->id;
    });
    $transactions = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    // As create(): the processed transaction that already has this reference on the method is returned.
    $transactions->shouldReceive('create')->times(3)->andReturnUsing(function (array $data) use ($dbal): int {
        $existing = $dbal->fetchOne('SELECT id FROM "transaction" WHERE txn_id = ? AND gateway_id = ? AND status = ?', [$data['txn_id'], $data['gateway_id'], 'processed']);
        if ($existing !== false) {
            return (int) $existing;
        }
        $dbal->insert('"transaction"', ['invoice_id' => $data['invoice_id'], 'gateway_id' => $data['gateway_id'], 'txn_id' => $data['txn_id'], 'amount' => $data['amount'], 'status' => 'received']);

        return (int) $dbal->lastInsertId();
    });
    $transactions->shouldReceive('claimForProcessing')->andReturnTrue();
    $transactions->shouldReceive('debitTransaction')->andReturnUsing(function (Model_Transaction $tx) use ($dbal): void {
        $dbal->insert('client_balance', ['client_id' => 7, 'type' => 'transaction', 'rel_id' => (string) $tx->id, 'amount' => $tx->amount]);
    });
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactions]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(100.0);
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturnFalse();
    $service->shouldNotReceive('markAsPaid');
    $service->shouldNotReceive('tryPayWithCredits');
    $service->setDi($di);
    $data = ['gateway_id' => 5, 'transactionId' => 'bank-1'];

    expect(fn () => $service->markAsPaidByAdmin($invoice, $data, true, 40.0))->toThrow(RuntimeException::class, 'Lost connection');
    expect($dbal->isTransactionActive())->toBeFalse()
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM "transaction"'))->toBe(0)
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM client_balance'))->toBe(0);

    expect($service->markAsPaidByAdmin($invoice, $data, true, 40.0))->toBeTrue()
        ->and((float) $dbal->fetchOne('SELECT SUM(amount) FROM client_balance WHERE client_id = 7'))->toBe(40.0)
        ->and($service->getBalanceDue($invoice))->toBe(60.0);

    expect(fn () => $service->markAsPaidByAdmin($invoice, $data, true, 40.0))->toThrow(ClientFence\InformationException::class, 'This transaction ID is already recorded.');
    expect((float) $dbal->fetchOne('SELECT SUM(amount) FROM client_balance WHERE client_id = 7'))->toBe(40.0)
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM "transaction"'))->toBe(1);
});

test('Manage marks a partly paid invoice paid with its recorded payments', function (float $totalAfterSave, float $debit): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, paid_at TEXT)');
    $dbal->executeStatement('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT)');
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, status TEXT, txn_status TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, client_id INTEGER, amount REAL, created_at TEXT)');
    $dbal->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, description TEXT, amount REAL, created_at TEXT, updated_at TEXT)');
    $dbal->insert('invoice', ['id' => 10, 'status' => 'unpaid']);
    $dbal->insert('"transaction"', ['id' => 1, 'invoice_id' => 10, 'amount' => 20, 'status' => 'processed']);
    // A payment imported from WHMCS never reached the balance (the import subtracts it on the invoice).
    $dbal->insert('"transaction"', ['id' => 2, 'invoice_id' => 10, 'amount' => 30, 'status' => 'processed', 'txn_status' => 'imported']);
    // Account credit applied to the invoice is used too.
    $dbal->insert('invoice_credit', ['invoice_id' => 10, 'client_id' => 7, 'amount' => 5]);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 7;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $di = container();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('find')->andReturn([]);
    $di['db']->shouldReceive('store');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false)->andReturn(true);
    $service->shouldReceive('getTotalWithTax')->andReturn($totalAfterSave);
    $service->setDi($di);

    $service->updateInvoice($invoice, ['status' => 'paid']);

    expect($dbal->fetchAssociative('SELECT client_id, type, rel_id, amount FROM client_balance'))
        ->toBe(['client_id' => 7, 'type' => 'invoice', 'rel_id' => '10', 'amount' => $debit]);
})->with([
    'recorded 25.00 of 100.00' => [100.0, -25.0],
    // The same save lowered the total below what was recorded: the rest stays on the balance.
    'total lowered to 20.00 in the save' => [20.0, -20.0],
]);

test('gets dependency injection container', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toBe($di);
});

test('gets search query with various parameters', function (array $data, string $expectedStr, array $expectedParams): void {
    $service = new Service();
    $di = container();

    $service->setDi($di);
    $result = $service->getSearchQuery($data);
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();

    expect(str_contains((string) $result[0], $expectedStr))->toBeTrue($result[0]);
    expect($result[1])->toMatchArray($expectedParams);
})->with([
    [[], 'FROM invoice p', []],
    [
        ['order_id' => '1'],
        'AND pi.type = :item_type AND pi.rel_id = :order_id',
        [
            'item_type' => Model_InvoiceItem::TYPE_ORDER,
            'order_id' => 1,
        ],
    ],
    [
        ['id' => 1],
        'AND p.id = :id',
        [
            'id' => 1,
        ],
    ],
    [
        ['nr' => 1],
        'AND (p.id = :id_nr OR p.nr = :id_nr)',
        [
            'id_nr' => 1,
        ],
    ],
    [
        ['approved' => true],
        'AND p.approved = :approved',
        [
            'approved' => 1,
        ],
    ],
    [
        ['status' => 'unpaid'],
        'AND p.status = :status',
        [
            'status' => 'unpaid',
        ],
    ],
    [
        ['currency' => 'usd'],
        'AND p.currency = :currency',
        [
            'currency' => 'usd',
        ],
    ],
    [
        ['client_id' => 1],
        'AND p.client_id = :client_id',
        [
            'client_id' => 1,
        ],
    ],
    [
        ['client' => 'John'],
        'AND (cl.first_name LIKE :client_search OR cl.last_name LIKE :client_search OR cl.id = :client OR cl.email = :client)',
        [
            'client_search' => 'John%',
            'client' => 'John',
        ],
    ],
    [
        ['created_at' => '2012-11-23 12:34:56'],
        "AND DATE_FORMAT(p.created_at, '%Y-%m-%d') = :created_at",
        [
            'created_at' => '2012-11-23',
        ],
    ],
    [
        ['date_from' => '2012-11-23 12:34:56'],
        'AND UNIX_TIMESTAMP(p.created_at) >= :date_from',
        [
            'date_from' => 1353674096,
        ],
    ],
    [
        ['date_to' => '2012-11-23 12:34:56'],
        'AND UNIX_TIMESTAMP(p.created_at) <= :date_to',
        [
            'date_to' => strtotime('2012-11-23 23:59:59'),
        ],
    ],
    [
        ['paid_at' => '2012-11-23 12:34:56'],
        "AND DATE_FORMAT(p.paid_at, '%Y-%m-%d') = :paid_at",
        [
            'paid_at' => '2012-11-23',
        ],
    ],
    [
        ['search' => 'trend'],
        'AND (p.id = :search_numeric_id OR p.nr LIKE :search_like OR p.id LIKE :search OR pi.title LIKE :search_like OR p.po_number LIKE :search_like)',
        [
            'search' => 'trend',
            'search_like' => '%trend%',
            'search_numeric_id' => 0,
        ],
    ],
    [
        ['search' => 'FOSS00040'],
        "OR pi.title LIKE :search_like OR p.po_number LIKE :search_like OR (COALESCE(p.serie, '') = :search_serie AND p.nr = :search_nr))",
        [
            'search' => 'FOSS00040',
            'search_like' => '%FOSS00040%',
            'search_numeric_id' => 40,
            'search_serie' => 'FOSS',
            'search_nr' => '40',
        ],
    ],
    [
        ['search' => 'QAT1-00028'],
        "OR (COALESCE(p.serie, '') = :search_serie AND p.nr = :search_nr))",
        [
            'search_serie' => 'QAT1-',
            'search_nr' => '28',
        ],
    ],
]);

test('adds aggregated totals only to summary searches', function (): void {
    $service = new Service();
    $service->setDi(container());

    [$fullQuery] = $service->getSearchQuery([]);
    [$summaryQuery] = $service->getSearchQuery(['summary' => 1, 'order_id' => 42]);

    expect($fullQuery)->not->toContain('list_subtotal')
        ->and($summaryQuery)
        ->toContain('invoice_totals.invoice_id = p.id')
        ->toContain('list_subtotal')
        ->toContain('pi.rel_id = :order_id');
});

test('converts to api array', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->hash = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getCompany')
        ->atLeast()->once();
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(5);

    $subscriptionServiceMock = Mockery::mock(ServiceSubscription::class);
    $subscriptionServiceMock->shouldReceive('getSubscriptionPeriod')
        ->byDefault()
        ->andReturn('1W');
    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);

    $modelToArrayResult = [
        'id' => 1,
        'serie' => 'BB',
        'nr' => '0001',
        'serie_nr' => 'BB0001',
        'hash' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4',
        'gateway_id' => '',
        'taxname' => '',
        'taxrate' => '',
        'currency' => '',
        'status' => '',
        'notes' => '',
        'text_1' => '',
        'text_2' => '',
        'due_at' => '',
        'created_at' => '',
        'updated_at' => '',
        'buyer_first_name' => '',
        'buyer_last_name' => '',
        'buyer_company' => '',
        'buyer_company_vat' => '',
        'buyer_company_number' => '',
        'buyer_address' => '',
        'buyer_city' => '',
        'buyer_state' => '',
        'buyer_country' => '',
        'buyer_phone' => '',
        'buyer_email' => '',
        'buyer_zip' => '',
        'seller_company_vat' => '',
        'seller_company_number' => '',
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('toArray')
        ->atLeast()->once()
        ->andReturn($modelToArrayResult);
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $dbMock->shouldReceive('getCell')
        ->byDefault()
        ->andReturn('1W');
    $subscriptionServiceMock->shouldReceive('getSubscriptionPeriod')
        ->byDefault()
        ->andReturn('1W');

    $periodMock = Mockery::mock('ClientFence\Period');
    $periodMock->shouldReceive('getUnit');
    $periodMock->shouldReceive('getQty');

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $subscriptionServiceMock, $invoiceItemServiceMock) {
        $service = null;
        if ($sub == 'InvoiceItem') {
            $service = $invoiceItemServiceMock;
        }
        if (is_string($serviceName) && strtolower($serviceName) === 'system') {
            $service = $systemService;
        }
        if ($sub === 'Subscription') {
            $service = $subscriptionServiceMock;
        }

        return $service;
    });
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $service->setDi($di);

    $result = $service->toApiArray($invoiceModel);
    expect($result)->toBeArray();
    expect($result['currency_rate'])->toBe(1);
    expect($result['paid_at'])->toBeNull();
    expect($result['buyer']['phone_cc'])->toBe('');
});

test('converts an aggregated invoice row to an api summary', function (): void {
    $service = new Service();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('invoice_number_padding')
        ->andReturn('5');

    $di = container();
    $di['db'] = static function (): never {
        throw new RuntimeException('Summary conversion must not access the database');
    };
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $result = $service->toApiSummaryArray([
        'id' => 42,
        'serie' => 'INV-',
        'nr' => '42',
        'client_id' => 7,
        'currency' => 'USD',
        'taxrate' => '20',
        'list_subtotal' => '25.00',
        'list_taxable_subtotal' => '10.00',
        'status' => 'unpaid',
        'due_at' => '2026-08-01 00:00:00',
        'paid_at' => null,
        'created_at' => '2026-07-19 00:00:00',
        'updated_at' => '2026-07-19 00:00:00',
        'buyer_first_name' => 'Ada',
        'buyer_last_name' => 'Lovelace',
        'buyer_email' => 'ada@example.com',
        'approved' => 1,
    ]);

    expect($result)
        ->toMatchArray([
            'id' => 42,
            'serie_nr' => 'INV-00042',
            'client' => ['id' => 7],
            'subtotal' => 25.0,
            'tax' => 2.0,
            'total' => 27.0,
            'buyer' => [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada@example.com',
            ],
        ]);
});

test('guest invoice access requires staff invoice view when public hash access is off', function (bool $view, int $expected): void {
    $script = '<?php $view = ' . var_export($view, true) . ';' . <<<'PHP'
require 'src/vendor/autoload.php';
require 'tests/Helpers/Container.php';
require 'tests/Helpers/DummyBean.php';
define('DEBUG', false);
Mockery::mock('alias:ClientFence\Environment')->shouldReceive('isCLI')->andReturn(false);
Mockery::mock('alias:ClientFence\Config')->shouldReceive('getProperty')->andReturn(false);
$di = Tests\Helpers\container();
$di['auth'] = Mockery::mock(ClientFence\Authorization::class)
    ->shouldReceive('isAdminLoggedIn')->andReturn(true)
    ->shouldReceive('isClientLoggedIn')->andReturn(false)->getMock();
$admin = new Model_Admin();
$di['loggedin_admin'] = $admin;
$staff = Mockery::mock(ClientFence\Mod\Staff\Service::class)
    ->shouldReceive('hasPermission')->with($admin, 'invoice', 'view')->andReturn($view)->getMock();
$system = Mockery::mock(ClientFence\Mod\System\Service::class)
    ->shouldReceive('getParamValue')->with('invoice_accessible_from_hash', '0')->andReturn('0')->getMock();
$di['mod_service'] = $di->protect(static fn (string $name) => $name === 'staff' ? $staff : $system);
$invoice = new Model_Invoice();
$invoice->loadBean(new Tests\Helpers\DummyBean());
$invoice->client_id = 5;
$service = new ClientFence\Mod\Invoice\Service();
$service->setDi($di);
try {
    $service->checkInvoiceAuth($invoice);
    echo 200;
} catch (ClientFence\InformationException $exception) {
    echo $exception->getCode();
}
Mockery::close();
PHP;
    $process = new Symfony\Component\Process\PhpProcess($script, dirname(PATH_ROOT));
    $process->mustRun();

    expect((int) $process->getOutput())->toBe($expected);
})->with([
    'staff without invoice view' => [false, 403],
    'staff with invoice view' => [true, 200],
]);

test('a draft is not shown or paid by its link', function (int $approved, int $expected): void {
    $script = '<?php $approved = ' . $approved . ';' . <<<'PHP'
require 'src/vendor/autoload.php';
require 'tests/Helpers/Container.php';
require 'tests/Helpers/DummyBean.php';
define('DEBUG', false);
Mockery::mock('alias:ClientFence\Environment')->shouldReceive('isCLI')->andReturn(false);
Mockery::mock('alias:ClientFence\Config')->shouldReceive('getProperty')->andReturn(false);
$di = Tests\Helpers\container();
$di['auth'] = Mockery::mock(ClientFence\Authorization::class)
    ->shouldReceive('isAdminLoggedIn')->andReturn(false)
    ->shouldReceive('isClientLoggedIn')->andReturn(false)->getMock();
$system = Mockery::mock(ClientFence\Mod\System\Service::class)
    ->shouldReceive('getParamValue')->with('invoice_accessible_from_hash', '0')->andReturn('1')->getMock();
$di['mod_service'] = $di->protect(static fn (string $name) => $system);
$invoice = new Model_Invoice();
$invoice->loadBean(new Tests\Helpers\DummyBean());
$invoice->client_id = 5;
$invoice->approved = $approved;
$service = new ClientFence\Mod\Invoice\Service();
$service->setDi($di);
try {
    $service->checkInvoiceAuth($invoice, ClientFence\Mod\Invoice\InvoiceOperation::PAYMENT);
    echo 200;
} catch (ClientFence\InformationException $exception) {
    echo $exception->getCode();
}
Mockery::close();
PHP;
    $process = new Symfony\Component\Process\PhpProcess($script, dirname(PATH_ROOT));
    $process->mustRun();

    expect((int) $process->getOutput())->toBe($expected);
})->with([
    'draft' => [0, 404],
    'issued' => [1, 200],
]);

test('checkInvoiceAuth applies invoice permissions to authorized users for reads and payments', function (?array $context, string $hashAccess, bool $expired, array $expected, bool $revoke = false): void {
    $script = '<?php $case = ' . var_export(compact('context', 'hashAccess', 'expired', 'revoke'), true) . ';' . <<<'PHP'
require 'src/vendor/autoload.php';
require 'tests/Helpers/Container.php';
require 'tests/Helpers/DummyBean.php';
define('DEBUG', false);
Mockery::mock('alias:ClientFence\Environment')->shouldReceive('isCLI')->andReturn(false);
Mockery::mock('alias:ClientFence\Config')->shouldReceive('getProperty')->andReturn(false);
$di = Tests\Helpers\container();
$di['auth'] = Mockery::mock(ClientFence\Authorization::class)
    ->shouldReceive('isAdminLoggedIn')->andReturn(false)
    ->shouldReceive('isClientLoggedIn')->andReturn(true)->getMock();
$client = new Model_Client();
$client->loadBean(new Tests\Helpers\DummyBean());
$client->id = 5;
$di['loggedin_client'] = $client;
$di['session'] = Mockery::mock(ClientFence\Session::class)
    ->shouldReceive('get')->with(ClientFence\Mod\Client\Users::SESSION)->andReturn($case['context'] === null ? null : ['user_id' => 7, 'client_id' => 5, 'version' => 1])
    ->shouldReceive('get')->with('client_id')->andReturn(5)->getMock();
$db = Mockery::mock(Doctrine\DBAL\Connection::class);
$db->shouldReceive('fetchAssociative')->with(Mockery::type('string'), [5, ...Model_Client::OPEN, 7])->andReturnUsing(function () use (&$case): array {
    return ['status' => 'active', 'session_version' => 1, 'owner' => $case['context']['owner'], 'permissions' => implode(',', $case['context']['permissions']), 'email' => 'user@example.com', 'first_name' => 'Test', 'last_name' => 'User'];
});
$di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldReceive('getConnection')->andReturn($db)->getMock();
$system = Mockery::mock(ClientFence\Mod\System\Service::class)
    ->shouldReceive('getParamValue')->with('invoice_accessible_from_hash', '0')->andReturn($case['hashAccess'])->getMock();
$di['mod_service'] = $di->protect(fn (string $name) => $system);
$invoice = new Model_Invoice();
$invoice->loadBean(new Tests\Helpers\DummyBean());
$invoice->client_id = 5;
$invoice->hash_expires_at = $case['expired'] ? '2000-01-01 00:00:00' : null;
$service = new ClientFence\Mod\Invoice\Service();
$service->setDi($di);
$results = [];
foreach ($case['revoke'] ? [false, true] : [false] as $revoked) {
    if ($revoked) {
        $case['context']['permissions'] = ['tickets'];
        ClientFence\Mod\Client\Users::forget();
    }
    foreach (ClientFence\Mod\Invoice\InvoiceOperation::cases() as $operation) {
        try {
            $service->checkInvoiceAuth($invoice, $operation);
            $results[] = 200;
        } catch (ClientFence\InformationException $exception) {
            $results[] = $exception->getCode();
        }
    }
}
Mockery::close();
echo json_encode($results, JSON_THROW_ON_ERROR);
PHP;
    $process = new Symfony\Component\Process\PhpProcess($script, dirname(PATH_ROOT));
    $process->mustRun();
    expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe($expected);
})->with([
    'restricted user with public hash access off' => [['owner' => false, 'permissions' => ['tickets']], '0', false, [403, 403]],
    'user with invoice permission' => [['owner' => false, 'permissions' => ['invoices']], '0', false, [200, 200]],
    'owner session' => [null, '0', false, [200, 200]],
    'owner link without an explicit invoice permission' => [['owner' => true, 'permissions' => []], '0', false, [200, 200]],
    'restricted user with public hash access on' => [['owner' => false, 'permissions' => ['tickets']], '1', false, [200, 200]],
    'restricted user cannot use an expired public link' => [['owner' => false, 'permissions' => ['tickets']], '1', true, [403, 403]],
    'owner session still uses an expired link' => [null, '0', true, [200, 200]],
    'permitted user still uses an expired link' => [['owner' => false, 'permissions' => ['invoices']], '0', true, [200, 200]],
    'invoice permission revocation applies on the next request' => [['owner' => false, 'permissions' => ['invoices']], '0', false, [200, 200, 403, 403], true],
]);

test('ensure valid hash is a no-op for modern hashes', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->hash = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('store');

    $di = container();
    $di['db'] = $dbMock;

    $service->setDi($di);
    $service->ensureValidHash($invoiceModel);

    expect($invoiceModel->hash)->toBe('a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4');
});

test('ensure valid hash regenerates a missing hash', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn('90');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->once()
        ->with($invoiceModel);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($systemService) {
        if ($serviceName === 'system') {
            return $systemService;
        }

        return null;
    });

    $service->setDi($di);
    $service->ensureValidHash($invoiceModel);

    expect($invoiceModel->hash)->toBeString();
    expect(strlen($invoiceModel->hash))->toBeGreaterThanOrEqual(30);
    expect(strlen($invoiceModel->hash))->toBeLessThanOrEqual(60);
    expect($invoiceModel->hash)->toMatch('/^[a-f0-9]+$/');
    expect($invoiceModel->hash_expires_at)->toBeString();
});

test('ensure valid hash regenerates a legacy format hash', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->hash = 'AAAAAAAAC4C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8';

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn('90');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->once()
        ->with($invoiceModel);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($systemService) {
        if ($serviceName === 'system') {
            return $systemService;
        }

        return null;
    });

    $service->setDi($di);
    $service->ensureValidHash($invoiceModel);

    expect(strlen($invoiceModel->hash))->toBeGreaterThanOrEqual(30);
    expect(strlen($invoiceModel->hash))->toBeLessThanOrEqual(60);
    expect($invoiceModel->hash)->toMatch('/^[a-f0-9]+$/');
});

test('to api array self-heals invoice with missing hash', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getCompany')->atLeast()->once();
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturnUsing(function (string $param, string $default = '') {
            if ($param === 'invoice_hash_lifetime_days') {
                return '90';
            }

            return $default;
        });

    $subscriptionServiceMock = Mockery::mock(ServiceSubscription::class);
    $subscriptionServiceMock->shouldReceive('getSubscriptionPeriod')
        ->byDefault()
        ->andReturn('1W');
    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);

    $modelToArrayResult = [
        'id' => 1,
        'serie' => 'BB',
        'nr' => '0001',
        'serie_nr' => 'BB0001',
        'hash' => null,
        'gateway_id' => '',
        'taxname' => '',
        'taxrate' => '',
        'currency' => '',
        'status' => '',
        'notes' => '',
        'text_1' => '',
        'text_2' => '',
        'due_at' => '',
        'created_at' => '',
        'updated_at' => '',
        'buyer_first_name' => '',
        'buyer_last_name' => '',
        'buyer_company' => '',
        'buyer_company_vat' => '',
        'buyer_company_number' => '',
        'buyer_address' => '',
        'buyer_city' => '',
        'buyer_state' => '',
        'buyer_country' => '',
        'buyer_phone' => '',
        'buyer_email' => '',
        'buyer_zip' => '',
        'seller_company_vat' => '',
        'seller_company_number' => '',
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('toArray')
        ->atLeast()->once()
        ->andReturnUsing(function () use ($invoiceModel, $modelToArrayResult): array {
            $modelToArrayResult['hash'] = $invoiceModel->hash;

            return $modelToArrayResult;
        });
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $dbMock->shouldReceive('getCell')
        ->byDefault()
        ->andReturn('1W');
    $dbMock->shouldReceive('store')
        ->once()
        ->with($invoiceModel);

    $periodMock = Mockery::mock('ClientFence\Period');
    $periodMock->shouldReceive('getUnit');
    $periodMock->shouldReceive('getQty');

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $subscriptionServiceMock, $invoiceItemServiceMock) {
        $service = null;
        if ($sub === 'InvoiceItem') {
            $service = $invoiceItemServiceMock;
        }
        if ($serviceName === 'system' || $serviceName === 'System') {
            $service = $systemService;
        }
        if ($sub === 'Subscription') {
            $service = $subscriptionServiceMock;
        }

        return $service;
    });
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $service->setDi($di);

    $result = $service->toApiArray($invoiceModel);

    expect($result)->toBeArray();
    expect($result['hash'])->toBeString();
    expect(strlen((string) $result['hash']))->toBeGreaterThanOrEqual(30);
    expect(strlen((string) $result['hash']))->toBeLessThanOrEqual(60);
});

test('handles after admin invoice payment received event', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $arr = [
        'total' => 1,
        'client' => [
            'id' => 0,
        ],
    ];
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($arr);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->atLeast()->once()
        ->andReturn(null);

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once();

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->atLeast()->once();

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($invoiceModel);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($emailService, $serviceMock) {
        if ($serviceName === 'invoice') {
            return $serviceMock;
        }
        if ($serviceName === 'email') {
            return $emailService;
        }
    });
    $di['db'] = $dbMock;

    $service->setDi($di);
    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $result = $service->onAfterAdminInvoicePaymentReceived($eventMock);
    expect($result)->toBeBool()->toBeTrue();
});

test('handles after admin invoice reminder sent event', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $arr = [
        'total' => 1,
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($arr);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->atLeast()->once()
        ->andReturn(null);

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once();

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->atLeast()->once();

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($emailService, $serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'system' || $serviceName == 'System') {
            $systemService = Mockery::mock(SystemService::class);
            $systemService->shouldReceive('getParamValue')
                ->with('invoice_hash_lifetime_days', '90')
                ->andReturn('90');

            return $systemService;
        }
        if ($serviceName == 'email' || $serviceName == 'Email') {
            return $emailService;
        }
    });
    $di['db'] = $dbMock;

    $service->setDi($di);
    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $service->onAfterAdminInvoiceReminderSent($eventMock);
});

test('handles after admin cron run event', function (): void {
    $eventMock = Mockery::mock('ClientFence\Event');

    $remove_after_days = 64;
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->with('remove_after_days')
        ->atLeast()->once()
        ->andReturn($remove_after_days);
    // The other settings (EU VAT recheck) stay unset.
    $systemServiceMock->shouldReceive('getParamValue')->withArgs(fn (string $param) => $param !== 'remove_after_days')->andReturnNull();
    $systemServiceMock->shouldReceive('setParamValue')->once()->with('refunds_checked_on', date('Y-m-d'))->andReturn(true);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $invoiceServiceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $invoiceServiceMock->shouldReceive('findUnpaidOlderThan')
        ->with($remove_after_days)
        ->once()
        ->andReturn([$invoiceModel]);
    $invoiceServiceMock->shouldReceive('rmInvoice')
        ->once()
        ->with($invoiceModel)
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemServiceMock,
        'invoice' => $invoiceServiceMock,
    ]));

    $invoiceServiceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    Service::onAfterAdminCronRun($eventMock);
});

test('the cron reads waiting PayU, CCAvenue and module-provided payments back from the gateway', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, status TEXT, txn_status TEXT, type TEXT, gateway_id INTEGER, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $db->executeStatement("INSERT INTO invoice (id, status) VALUES (1, 'unpaid'), (2, 'paid')");
    $db->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, gateway TEXT)');
    $db->executeStatement("INSERT INTO pay_gateway (id, gateway) VALUES (10, 'ZzPay'), (11, 'PayTabs')");
    $now = date('Y-m-d H:i:s');
    // Row 2 was checked longest ago, so it is read first.
    foreach ([
        [1, 'received', 'payu', null, $now, date('Y-m-d H:i:s', time() - 300), 'processing', 1],
        [2, 'received', 'ccavenue', null, $now, date('Y-m-d H:i:s', time() - 600), 'processing', 1],
        [3, 'received', 'paytabs', 11, $now, $now, 'processing', 1],
        [4, 'received', 'payu', null, date('Y-m-d H:i:s', strtotime('-30 days')), $now, 'processing', 1],
        [5, 'error', 'payu', null, $now, $now, 'processing', 1],
        [6, 'received', 'zzpay', 10, $now, $now, 'processing', 1],
        // Confirmed, but crediting it failed half way (CF-685); not a recorded one, nor one whose invoice staff settled by hand.
        [7, 'received', 'payu', null, $now, date('Y-m-d H:i:s', time() - 60), 'Completed', 1],
        [8, 'processed', 'payu', null, $now, $now, 'Completed', 1],
        [9, 'received', 'payu', null, $now, $now, 'Completed', 2],
    ] as [$id, $status, $type, $gatewayId, $at, $checked, $txnStatus, $invoiceId]) {
        $db->insert('`transaction`', ['id' => $id, 'invoice_id' => $invoiceId, 'status' => $status, 'txn_status' => $txnStatus, 'type' => $type, 'gateway_id' => $gatewayId, 'created_at' => $at, 'updated_at' => $checked]);
    }
    $system = Mockery::mock(SystemService::class);
    $system->allows('getParamValue')->andReturnNull();
    $system->allows('getParamValue')->with('refunds_checked_on')->andReturn(date('Y-m-d'));
    $extension = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $extension->allows('getModuleAdapterFiles')->with('Payment/Adapter')->andReturn(['ZzPay' => '/x/ZzPay.php']);
    $read = [];
    $transactions = Mockery::mock();
    // processTransaction, which leaves a row whose read failed waiting (preProcessTransaction would mark it failed).
    $transactions->shouldNotReceive('preProcessTransaction');
    $transactions->allows('processTransaction')->andReturnUsing(function (int $id) use (&$read): bool {
        $read[] = $id;
        if ($id === 1) {
            throw new Payment_Exception('PayU did not answer');
        }

        return true;
    });
    $di = container();
    $di['dbal'] = $db;
    // The real logger takes printf arguments, as Service calls it.
    $logged = [];
    $di['logger'] = Mockery::mock();
    $di['logger']->allows('error')->andReturnUsing(function (string $message, ...$args) use (&$logged): void {
        $logged[] = vsprintf($message, $args);
    });
    $di['mod_service'] = $di->protect(moduleService(['system' => $system, 'invoice:transaction' => $transactions, 'extension' => $extension]));
    $event = Mockery::mock('ClientFence\Event');
    $event->allows('getDi')->andReturn($di);

    Service::onAfterAdminCronRun($event);
    expect($read)->toBe([2, 1, 7, 6])
        ->and($logged)->toContain('Invoice: reading pending payment #1 back failed: PayU did not answer')
        // The failed row moves behind the others, still waiting.
        ->and(strtotime($db->fetchOne('SELECT updated_at FROM `transaction` WHERE id = 1')))->toBeGreaterThan(time() - 60)
        ->and($db->fetchOne('SELECT status FROM `transaction` WHERE id = 1'))->toBe('received');
});

test('uses the client billing email for invoice notifications', function (): void {
    $service = new Service();
    $email = ['to_client' => 42, 'code' => 'mod_invoice_created'];
    $invoice = ['client' => ['billing_email' => ' billing@example.com ']];

    expect($service->withBillingRecipient($email, $invoice))->toBe([
        'to_client' => 42,
        'code' => 'mod_invoice_created',
        'client_billing_email' => 'billing@example.com',
    ]);
    expect($service->withBillingRecipient($email, ['client' => ['billing_email' => null]]))->toBe($email);
    expect($service->withBillingRecipient($email, ['client' => ['billing_email' => 'not-an-email']]))->toBe($email);
    expect($service->withBillingRecipient($email, ['client' => []]))->toBe($email);
});

test('handles event after invoice is due', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $arr = [
        'total' => 1,
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($arr);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->atLeast()->once()
        ->andReturn(null);

    $eventMock = Mockery::mock('ClientFence\Event');
    $params = ['days_passed' => 5, 'id' => 1];
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn($params);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->atLeast()->once();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('1, 5, 7');

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('exec')
        ->once()
        ->with(Mockery::type('string'), [':id' => 1])
        ->andReturn(1);
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($invoiceModel);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $serviceMock, $systemService) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'email') {
            return $emailService;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
    });
    $di['db'] = $dbMock;

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);
    $serviceMock->onEventAfterInvoiceIsDue($eventMock);
});

test('skips overdue invoice reminder when the invoice was already claimed', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')
        ->never();
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->never();

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn(['days_passed' => 5, 'id' => 1]);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->never();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('1, 5, 7');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('exec')
        ->once()
        ->with(Mockery::type('string'), [':id' => 1])
        ->andReturn(0);
    $dbMock->shouldReceive('load')
        ->never();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $serviceMock, $systemService) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'email') {
            return $emailService;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
    });
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $serviceMock->onEventAfterInvoiceIsDue($eventMock);
});

test('skips the overdue reminder of a client with Overdue Notices off, before claiming it', function (): void {
    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')->andReturn(['days_passed' => 5, 'id' => 1]);
    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->never();
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_reminder_after_due_days', '5')->andReturn('1, 5, 7');
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): object => match ($name) {
        'invoice' => $serviceMock,
        'email' => $emailService,
        'system' => $systemService,
    });
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchAssociative')->andReturn(false);
    $dbal->shouldReceive('fetchOne')->with(Mockery::pattern('/invoice_item/'), Mockery::any())->andReturn(false);
    $dbal->shouldReceive('fetchOne')->once()->with(Mockery::pattern('/overdue_notices = 0/'), [1])->andReturn(1);
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('exec')->never();
    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->andReturn($di);

    $serviceMock->onEventAfterInvoiceIsDue($eventMock);
});

test('releases the claim when sending the overdue invoice email fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $arr = [
        'total' => 1,
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($arr);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->atLeast()->once()
        ->andReturn(null);

    $eventMock = Mockery::mock('ClientFence\Event');
    $params = ['days_passed' => 5, 'id' => 1];
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn($params);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('SMTP timeout'));

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('1, 5, 7');

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('exec')
        ->once()
        ->with(Mockery::type('string'), [':id' => 1])
        ->andReturn(1);
    $dbMock->shouldReceive('exec')
        ->once()
        ->with('UPDATE invoice SET reminded_at = NULL WHERE id = :id', [':id' => 1]);
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($invoiceModel);

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $serviceMock, $systemService) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'email') {
            return $emailService;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
    });
    $di['db'] = $dbMock;
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);
    $serviceMock->onEventAfterInvoiceIsDue($eventMock);

    expect($logger->calls)->not->toBeEmpty();
});

test('releases the overdue reminder claim when invoice client data is unavailable', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')
        ->once()
        ->andReturn(['total' => 1, 'client' => null]);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->never();

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn(['days_passed' => 5, 'id' => 1]);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->never();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('1, 5, 7');

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('exec')
        ->once()
        ->with(Mockery::type('string'), [':id' => 1])
        ->andReturn(1);
    $dbMock->shouldReceive('exec')
        ->once()
        ->with('UPDATE invoice SET reminded_at = NULL WHERE id = :id', [':id' => 1]);
    $dbMock->shouldReceive('load')
        ->once()
        ->with('Invoice', 1)
        ->andReturn($invoiceModel);

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $serviceMock, $systemService) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'email') {
            return $emailService;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
    });
    $di['db'] = $dbMock;
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);
    $serviceMock->onEventAfterInvoiceIsDue($eventMock);

    expect($logger->calls)->not->toBeEmpty();
});

test('handles event before invoice is due', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->once()
        ->andReturnTrue();

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn(['days_left' => 7, 'id' => 1]);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('14, 7, 1');

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('exec')
        ->once()
        ->with(Mockery::type('string'), [':id' => 1])
        ->andReturn(1);
    $dbMock->shouldReceive('load')
        ->once()
        ->with('Invoice', 1)
        ->andReturn($invoiceModel);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock, $systemService) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
    });
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $service->onEventBeforeInvoiceIsDue($eventMock);
});

test('releases the claim when sending the before-due invoice reminder fails', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->once()
        ->andThrow(new Exception('DB write failed'));

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn(['days_left' => 7, 'id' => 1]);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('14, 7, 1');

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('exec')
        ->once()
        ->with(Mockery::type('string'), [':id' => 1])
        ->andReturn(1);
    $dbMock->shouldReceive('exec')
        ->once()
        ->with('UPDATE invoice SET reminded_at = NULL WHERE id = :id', [':id' => 1]);
    $dbMock->shouldReceive('load')
        ->once()
        ->with('Invoice', 1)
        ->andReturn($invoiceModel);

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock, $systemService) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
    });
    $di['db'] = $dbMock;
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $service->onEventBeforeInvoiceIsDue($eventMock);

    expect($logger->calls)->not->toBeEmpty();
});

test('skips before due invoice reminder when the invoice was already claimed', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->never();

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn(['days_left' => 7, 'id' => 1]);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('14, 7, 1');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('exec')
        ->once()
        ->with(Mockery::type('string'), [':id' => 1])
        ->andReturn(0);
    $dbMock->shouldReceive('load')
        ->never();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock, $systemService) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
    });
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $service->onEventBeforeInvoiceIsDue($eventMock);
});

test('skips before due invoice reminder when interval does not match', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->never();

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn(['days_left' => 3, 'id' => 1]);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('14, 7, 1');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->never();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock, $systemService) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
    });
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $service->onEventBeforeInvoiceIsDue($eventMock);
});

test('skips before due invoice reminder when intervals are blank', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->never();

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn(['days_left' => 7, 'id' => 1]);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->never();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock, $systemService) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
    });
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $service->onEventBeforeInvoiceIsDue($eventMock);
});

test('marks invoice as paid', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('countIncome')
        ->atLeast()->once();

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('markAsPaid')
        ->atLeast()->once();
    $itemInvoiceServiceMock->shouldReceive('executeTask')
        ->atLeast()->once();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once();

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->shouldIgnoreMissing();
    $currencyRepositoryMock->shouldReceive('getRateByCode')
        ->atLeast()->once()
        ->andReturn(1.0);

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')
        ->atLeast()->once()
        ->andReturn($currencyRepositoryMock);

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $productServiceMock = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $itemInvoiceServiceMock, $currencyServiceMock, $productServiceMock) {
        if ($serviceName == 'system') {
            return $systemService;
        }
        if ($sub == 'InvoiceItem') {
            return $itemInvoiceServiceMock;
        }
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if (strtolower($serviceName) == 'product') {
            return $productServiceMock;
        }
    });
    $di['db'] = $dbMock;
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->markAsPaid($invoiceModel, false);
    expect($result)->toBeBool()->toBeTrue();
});

test('admin mark as paid uses the recorded payments and records only the rest', function (float $credited): void {
    $calls = 1;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsPaid')
        ->times($calls)
        ->with(Mockery::type(Model_Invoice::class), false, false, true)
        ->andReturn(true);
    $serviceMock->shouldReceive('getTotalWithTax')
        ->once()
        ->with(Mockery::type(Model_Invoice::class))
        ->andReturn(42.50);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->once()
        ->with(Mockery::type(Model_Invoice::class))
        ->andReturn(false);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 10;
    $invoiceModel->gateway_id = 5;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $gatewayModel = new Model_PayGateway();
    $gatewayModel->loadBean(new Tests\Helpers\DummyBean());
    $gatewayModel->id = 5;
    $gatewayModel->gateway = 'Custom';
    $gatewayModel->enabled = 1;
    $gatewayModel->name = 'Manual payment'; // ClientFence: pay_gateway has no title column; name is the label

    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->invoice_id = 10;

    $transactionServiceMock = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    $transactionServiceMock->shouldReceive('create')
        ->times($calls)
        ->with(Mockery::on(fn (array $data): bool => $data['invoice_id'] === 10
            && $data['gateway_id'] === 5
            && $data['currency'] === 'USD'
            && $data['source'] === 'admin'
            && $data['post'] === ['invoice_id' => 10, 'txn_id' => 'manual-reference-1']
            && $data['txn_id'] === 'manual-reference-1'))
        ->andReturn(20);
    $transactionServiceMock->shouldNotReceive('processTransaction');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('PayGateway', 5, 'Payment gateway not found')
        ->andReturn($gatewayModel);
    $dbMock->shouldReceive('getExistingModelById')
        ->times($calls)
        ->with('Transaction', 20, 'Transaction not found')
        ->andReturn($transactionModel);
    $dbMock->shouldReceive('store')
        ->times($calls)
        ->with($transactionModel)
        ->andReturn(20);
    $dbMock->shouldReceive('find')->with('InvoiceItem', 'invoice_id = ?', [10])->andReturn([]);

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal']->shouldReceive('fetchOne')->once()
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'invoice_credit')), [10])
        ->andReturn($credited);
    if ($credited > 0) {
        $di['dbal']->shouldReceive('insert')->once()
            ->with('client_balance', Mockery::on(fn (array $row): bool => $row['amount'] === -$credited && $row['rel_id'] === '10' && $row['type'] === 'invoice'));
    } else {
        $di['dbal']->shouldNotReceive('insert');
    }
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:transaction' => $transactionServiceMock,
    ]));

    $serviceMock->setDi($di);

    $result = $serviceMock->markAsPaidByAdmin($invoiceModel, [
        'execute' => false,
        'transactionId' => 'manual-reference-1',
    ]);

    expect($result)->toBeTrue()
        ->and($transactionModel->amount)->toBe(round(42.50 - $credited, 2))
        ->and($transactionModel->currency)->toBe('USD')
        ->and($transactionModel->status)->toBe(Model_Transaction::STATUS_PROCESSED)
        ->and($transactionModel->note)->toBe('Manual payment transaction No: manual-reference-1');
})->with(['no recorded payments' => 0.0, 'processed partial payment' => 20.0]);

test('admin mark as paid credits client balance for a deposit invoice', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsPaid')
        ->once()
        ->with(Mockery::type(Model_Invoice::class), false, false, true)
        ->andReturn(true);
    $serviceMock->shouldReceive('getTotalWithTax')
        ->once()
        ->with(Mockery::type(Model_Invoice::class))
        ->andReturn(25.00);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->once()
        ->with(Mockery::type(Model_Invoice::class))
        ->andReturn(true);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 11;
    $invoiceModel->client_id = 7;
    $invoiceModel->gateway_id = 5;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $gatewayModel = new Model_PayGateway();
    $gatewayModel->loadBean(new Tests\Helpers\DummyBean());
    $gatewayModel->id = 5;
    $gatewayModel->gateway = 'Custom';
    $gatewayModel->enabled = 1;
    $gatewayModel->name = 'Manual payment'; // ClientFence: pay_gateway has no title column; name is the label

    $depositItem = new Model_InvoiceItem();
    $depositItem->loadBean(new Tests\Helpers\DummyBean());
    $depositItem->type = Model_InvoiceItem::TYPE_DEPOSIT;

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $clientModel->id = 7;

    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->invoice_id = 11;

    $transactionServiceMock = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    $transactionServiceMock->shouldReceive('create')
        ->once()
        ->andReturn(21);

    $clientServiceMock = Mockery::mock(ClientService::class);
    $clientServiceMock->shouldReceive('addFunds')
        ->once()
        ->with($clientModel, 25.00, 'Manual payment transaction No: ref-9', ['type' => 'invoice', 'rel_id' => '11'])
        ->andReturn(true);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('PayGateway', 5, 'Payment gateway not found')
        ->andReturn($gatewayModel);
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('Transaction', 21, 'Transaction not found')
        ->andReturn($transactionModel);
    // The deposit credit, then the item tasks after the commit.
    $dbMock->shouldReceive('find')
        ->twice()
        ->with('InvoiceItem', 'invoice_id = ?', [11])
        ->andReturn([$depositItem]);
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('Client', 7, 'Client not found')
        ->andReturn($clientModel);
    $dbMock->shouldReceive('store')
        ->once()
        ->with($transactionModel)
        ->andReturn(21);

    // CF-291: after the commit, the invoice's own paid event and tasks first, then the Mass Pay settlement (MassPay::is() is
    // its first query): a settlement that fails leaves them done.
    $steps = [];
    $events = Mockery::mock('ClientFence\EventManager');
    $events->shouldReceive('fire')->once()->with(['event' => 'onAfterAdminInvoicePaymentReceived', 'params' => ['id' => 11]])->andReturnUsing(function () use (&$steps): void {
        $steps[] = 'paid event';
    });
    $items = Mockery::mock(ServiceInvoiceItem::class);
    $items->shouldReceive('executeTask')->once()->with($depositItem)->andReturnUsing(function () use (&$steps): void {
        $steps[] = 'tasks';
    });

    $di = container();
    $di['db'] = $dbMock;
    $di['events_manager'] = $events;
    $di['dbal']->shouldReceive('fetchOne')->once()->with(Mockery::pattern('/mass_pay/'), [11])->andReturnUsing(function () use (&$steps): bool {
        $steps[] = 'settle';

        return false;
    });
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:transaction' => $transactionServiceMock,
        'invoice:invoiceitem' => $items,
        'client' => $clientServiceMock,
    ]));

    $serviceMock->setDi($di);

    $result = $serviceMock->markAsPaidByAdmin($invoiceModel, [
        'execute' => true,
        'transactionId' => 'ref-9',
    ]);

    expect($result)->toBeTrue()
        ->and($steps)->toBe(['paid event', 'tasks', 'settle']);
});

test('admin mark as paid with custom gateway rejects transaction linked to another invoice', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('markAsPaid');
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')->once()->andReturn(false);
    $serviceMock->shouldReceive('getTotalWithTax')
        ->once()
        ->with(Mockery::type(Model_Invoice::class))
        ->andReturn(42.50);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 10;
    $invoiceModel->gateway_id = 5;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $gatewayModel = new Model_PayGateway();
    $gatewayModel->loadBean(new Tests\Helpers\DummyBean());
    $gatewayModel->id = 5;
    $gatewayModel->gateway = 'Custom';
    $gatewayModel->enabled = 1;

    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->invoice_id = 99;

    $transactionServiceMock = Mockery::mock(ClientFence\Mod\Invoice\ServiceTransaction::class);
    $transactionServiceMock->shouldReceive('create')
        ->once()
        ->andReturn(20);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('PayGateway', 5, 'Payment gateway not found')
        ->andReturn($gatewayModel);
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('Transaction', 20, 'Transaction not found')
        ->andReturn($transactionModel);
    $dbMock->shouldNotReceive('store');

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:transaction' => $transactionServiceMock,
    ]));

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->markAsPaidByAdmin($invoiceModel, [
        'transactionId' => 'manual-reference-1',
    ]))->toThrow(ClientFence\InformationException::class, 'Transaction ID is already associated with another invoice.');
});

test('validateAdminMarkAsPaidRequest requires a gateway when neither request nor invoice has one', function (): void {
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('getExistingModelById');

    $di = container();
    $di['db'] = $dbMock;

    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->validateAdminMarkAsPaidRequest([], $invoiceModel))
        ->toThrow(ClientFence\InformationException::class, 'Payment gateway is required when marking an invoice as paid.');
});

test('validateAdminMarkAsPaidRequest rejects a disabled gateway', function (): void {
    $gatewayModel = new Model_PayGateway();
    $gatewayModel->loadBean(new Tests\Helpers\DummyBean());
    $gatewayModel->id = 5;
    $gatewayModel->gateway = 'Stripe';
    $gatewayModel->enabled = 0;

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('PayGateway', 5, 'Payment gateway not found')
        ->andReturn($gatewayModel);

    $di = container();
    $di['db'] = $dbMock;

    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->validateAdminMarkAsPaidRequest(['gateway_id' => 5], $invoiceModel))
        ->toThrow(ClientFence\InformationException::class, 'Payment gateway is not enabled');
});

test('validateAdminMarkAsPaidRequest accepts an explicit gateway for a gateway-less invoice', function (): void {
    $gatewayModel = new Model_PayGateway();
    $gatewayModel->loadBean(new Tests\Helpers\DummyBean());
    $gatewayModel->id = 7;
    $gatewayModel->gateway = 'Stripe';
    $gatewayModel->enabled = 1;

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('PayGateway', 7, 'Payment gateway not found')
        ->andReturn($gatewayModel);

    $di = container();
    $di['db'] = $dbMock;

    $service = new Service();
    $service->setDi($di);

    expect($service->validateAdminMarkAsPaidRequest(['gateway_id' => 7], $invoiceModel))->toBe($gatewayModel);
});

test('counts income', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->currency = 'USD';
    $invoiceModel->refund = 0;

    $currencyService = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyService->shouldReceive('toBaseCurrency')
        ->atLeast()->once()
        ->andReturn(0.0);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([]);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);

    $serviceMock->setDi($di);
    $serviceMock->countIncome($invoiceModel);
});

test('money received before the invoice came here counts as income', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    // 50 billed, 20 of it paid in WHMCS (a "received" line of -20): 30 due, 50 income.
    $serviceMock->shouldReceive('getTotal')->andReturn(30.0);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 16;
    $invoiceModel->currency = 'USD';
    $invoiceModel->refund = null;

    $received = new Model_InvoiceItem();
    $received->loadBean(new Tests\Helpers\DummyBean());
    $received->price = -20.0;
    $received->quantity = 1;
    $received->unit = ClientFence\Mod\Clientfence\Whmcs\Money::RECEIVED_UNIT;

    $currencyService = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyService->shouldReceive('toBaseCurrency')->once()->with('USD', 50.0)->andReturn(50.0);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->with('InvoiceItem', 'invoice_id = ?', [16])->andReturn([$received]);
    $dbMock->shouldReceive('store')->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);

    $serviceMock->setDi($di);
    $serviceMock->countIncome($invoiceModel);
    expect($invoiceModel->base_income)->toBe(50.0);
});

// CF-476: income is counted when the money comes in (owner 2026-12-13): a paid Add Funds invoice is income.
test('an Add Funds line is income: the money came in when it was paid', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(100.0);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 17;
    $invoiceModel->currency = 'USD';
    $invoiceModel->refund = null;

    $deposit = new Model_InvoiceItem();
    $deposit->loadBean(new Tests\Helpers\DummyBean());
    $deposit->type = Model_InvoiceItem::TYPE_DEPOSIT;
    $deposit->price = 100.0;
    $deposit->quantity = 1;

    $currencyService = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyService->shouldReceive('toBaseCurrency')->once()->with('USD', 100.0)->andReturn(100.0);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->with('InvoiceItem', 'invoice_id = ?', [17])->andReturn([$deposit]);
    $dbMock->shouldReceive('store')->once();

    $di = container();
    $di['db'] = $dbMock;
    // Account credit never pays an Add funds invoice: what it took from the balance is not asked.
    $di['dbal'] = Mockery::mock(Doctrine\DBAL\Connection::class);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);

    $serviceMock->setDi($di);
    $serviceMock->countIncome($invoiceModel);
    expect($invoiceModel->base_income)->toBe(100.0);
});

/** The tables Service::creditUsed() reads, on SQLite: invoice #30 of client 7. */
function incomeCreditDb(): Doctrine\DBAL\Connection
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, refund REAL)');
    $db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, task TEXT, price REAL, quantity REAL)');
    $db->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, amount REAL, description TEXT)');
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, txn_id TEXT)');
    $db->executeStatement('CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL)');
    $db->executeStatement('CREATE TABLE mod_clientfence_import_map (source TEXT, entity TEXT, source_id TEXT, target_id INTEGER)');
    $db->executeStatement('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, client_id INTEGER, extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT, meta_value TEXT)');
    $db->insert('invoice', ['id' => 30, 'client_id' => 7, 'status' => 'paid']);

    return $db;
}

// CF-476: migration 40 recounts an old invoice at the rate stored on it (amount / rate), not today's.
test('a recount at the invoice\'s stored rate converts with it', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(100.0);
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 30;
    $invoiceModel->client_id = 7;
    $invoiceModel->currency = 'EUR';
    $invoiceModel->refund = 20.0;
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldNotReceive('toBaseCurrency');
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->andReturn([]);
    $dbMock->shouldReceive('store')->once();
    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = incomeCreditDb();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);
    $serviceMock->setDi($di);

    $serviceMock->countIncome($invoiceModel, 0.5);

    expect($invoiceModel->base_income)->toBe(200.0)->and($invoiceModel->base_refund)->toBe(40.0);
});

// CF-476: money refunded to account credit stays with the business: still income, and spending that credit adds none.
test('a part refund to account credit stays income, and the invoice its credit pays counts nothing', function (): void {
    $db = incomeCreditDb();
    $db->insert('invoice', ['id' => 31, 'client_id' => 7, 'status' => 'paid']);
    // #30: 100 by a gateway through the balance, then 30 of it refunded to credit (credit note #50); #31 is paid with that 30.
    foreach ([['transaction', '1', 100], ['invoice', '30', -100], ['invoice', '50', 30], ['invoice', '31', -30]] as [$type, $rel, $amount]) {
        $db->insert('client_balance', ['client_id' => 7, 'type' => $type, 'rel_id' => $rel, 'amount' => $amount]);
    }
    $db->insert('`transaction`', ['id' => 1, 'invoice_id' => 30]);
    $db->insert('extension_meta', ['client_id' => 7, 'extension' => 'mod_invoice', 'rel_type' => 'invoice', 'rel_id' => '30', 'meta_key' => Service::REFUND_TO_CREDIT, 'meta_value' => '30']);
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturnUsing(fn (Model_Invoice $i): float => (int) $i->id === 30 ? 100.0 : 30.0);
    $serviceMock->shouldReceive('getTotalWithTax')->andReturnUsing(fn (Model_Invoice $i): float => (int) $i->id === 30 ? 100.0 : 30.0);
    $currencyService = Mockery::mock(CurrencyService::class)->makePartial();
    $currencyService->shouldReceive('toBaseCurrency')->andReturnUsing(fn (string $code, float $amount): float => $amount);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->andReturn([]);
    $dbMock->shouldReceive('store');
    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $db;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);
    $serviceMock->setDi($di);
    $invoices = [];
    foreach ([30 => 30.0, 31 => null] as $id => $refund) {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new Tests\Helpers\DummyBean());
        [$invoice->id, $invoice->client_id, $invoice->currency, $invoice->refund] = [$id, 7, 'USD', $refund];
        $serviceMock->countIncome($invoice);
        $invoices[$id] = $invoice;
    }

    expect($invoices[30]->base_income)->toBe(100.0)
        ->and($invoices[30]->base_refund)->toBe(0.0)
        ->and($invoices[31]->base_income)->toBe(0.0);
});

// CF-476: a gateway payment passes through the balance (added, then the invoice takes it): only credit from before it is left out.
test('income is the money received for the invoice, not account credit from before its payment', function (array $rows, float $income, ?float $refund = null, ?float $refunded = null, float $total = 100.0, float $gross = 100.0): void {
    $db = incomeCreditDb();
    foreach ($rows as [$table, $row]) {
        $db->insert($table, $row);
    }
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn($total);
    $serviceMock->shouldReceive('getTotalWithTax')->andReturn($gross);
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 30;
    $invoiceModel->client_id = 7;
    $invoiceModel->currency = 'USD';
    $invoiceModel->refund = $refund;
    $currencyService = Mockery::mock(CurrencyService::class)->makePartial();
    $currencyService->shouldReceive('toBaseCurrency')->andReturnUsing(fn (string $code, float $amount): float => $amount);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->andReturn([]);
    $dbMock->shouldReceive('store')->once();
    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $db;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);
    $serviceMock->setDi($di);

    $serviceMock->countIncome($invoiceModel);

    expect($invoiceModel->base_income)->toBe($income)->and($invoiceModel->base_refund)->toBe($refunded);
})->with([
    'paid in full from earlier credit' => [[['client_balance', ['client_id' => 7, 'type' => 'gift', 'amount' => 100]], ['client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -100]]], 0.0],
    'part credit, the rest by the gateway' => [[['`transaction`', ['id' => 1, 'invoice_id' => 30]], ['client_balance', ['client_id' => 7, 'type' => 'transaction', 'rel_id' => '1', 'amount' => 40]], ['client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -100]]], 40.0],
    'a gateway payment through the balance, under its own type' => [[['`transaction`', ['id' => 2, 'invoice_id' => 30, 'txn_id' => 'PAY-9']], ['client_balance', ['client_id' => 7, 'type' => 'PayPal', 'rel_id' => 'PAY-9', 'amount' => 100]], ['client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -100]]], 100.0],
    // 50.00 at 24%: 31.00 of the 62.00 was credit, so half of the 50.00 income.
    'part credit on a taxed invoice' => [[['`transaction`', ['id' => 1, 'invoice_id' => 30]], ['client_balance', ['client_id' => 7, 'type' => 'transaction', 'rel_id' => '1', 'amount' => 31]], ['client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -62]]], 25.0, null, null, 50.0, 62.0],
    // Mass Pay invoice #40 paid 100 and applied it to #30: its lines are not income, so #30 counts it.
    'paid by a Mass Pay payment' => [[['invoice', ['id' => 40, 'client_id' => 7, 'status' => 'paid']], ['invoice_item', ['invoice_id' => 40, 'type' => 'deposit', 'task' => 'mass_pay:30', 'price' => 100, 'quantity' => 1]], ['invoice_credit', ['invoice_id' => 30, 'amount' => 100]], ['`transaction`', ['id' => 3, 'invoice_id' => 40]], ['client_balance', ['client_id' => 7, 'type' => 'transaction', 'rel_id' => '3', 'amount' => 100]], ['client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -100]]], 100.0],
    'credit applied by staff, the rest marked paid' => [[['invoice_credit', ['invoice_id' => 30, 'amount' => 25]], ['client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -25]]], 75.0],
    // Before 1.0.58 a bank transfer went to the balance as a "gift" row without rel_id, named after its transaction.
    'an old bank transfer' => [[['`transaction`', ['id' => 2, 'invoice_id' => 30, 'txn_id' => 'BANK-1']], ['client_balance', ['client_id' => 7, 'type' => 'gift', 'amount' => 100, 'description' => 'Bank transfer transaction No: BANK-1']], ['client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -100]]], 100.0],
    'a gift, not a transfer of the invoice' => [[['`transaction`', ['id' => 2, 'invoice_id' => 30, 'txn_id' => 'BANK-1']], ['client_balance', ['client_id' => 7, 'type' => 'gift', 'amount' => 100, 'description' => 'Bank transfer transaction No: BANK-12']], ['client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -100]]], 0.0],
    // A WHMCS import's credit row: the import took it off with its "Credit applied" line.
    'credit an import recorded' => [[['client_balance', ['id' => 5, 'client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -30]], ['mod_clientfence_import_map', ['source' => 'whmcs', 'entity' => 'credit', 'source_id' => '77', 'target_id' => 5]]], 100.0],
    // The money left: a refund paid out comes off in full, however the invoice was paid.
    'a refund paid out comes off in full' => [[['`transaction`', ['id' => 1, 'invoice_id' => 30]], ['client_balance', ['client_id' => 7, 'type' => 'transaction', 'rel_id' => '1', 'amount' => 40]], ['client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '30', 'amount' => -100]]], 40.0, 70.0, 70.0],
]);

test('a refund of a taxed invoice counts without its tax, as the income does', function (float $refund, float $counted, float $received = 0.0, float $income = 50.0): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    // 50.00 at 24%: 62.00 paid (or the rest of one a WHMCS import found partly paid: a "received" line).
    $serviceMock->shouldReceive('getTotal')->andReturn(50.0 - $received);
    $serviceMock->shouldReceive('getTotalWithTax')->andReturn(62.0 - $received);
    $items = [];
    if ($received > 0) {
        $line = new Model_InvoiceItem();
        $line->loadBean(new Tests\Helpers\DummyBean());
        $line->price = -$received;
        $line->quantity = 1;
        $line->unit = ClientFence\Mod\Clientfence\Whmcs\Money::RECEIVED_UNIT;
        $items[] = $line;
    }
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 21;
    $invoiceModel->currency = 'USD';
    $invoiceModel->refund = $refund;
    $currencyService = Mockery::mock(CurrencyService::class)->makePartial();
    $currencyService->shouldReceive('toBaseCurrency')->andReturnUsing(fn (string $code, float $amount): float => $amount);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->andReturn($items);
    $dbMock->shouldReceive('store')->once();
    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);
    $serviceMock->setDi($di);

    $serviceMock->countIncome($invoiceModel);

    expect($invoiceModel->base_income)->toBe($income)->and($invoiceModel->base_refund)->toBe($counted);
})->with([
    'part refund' => [20.0, 16.13],
    // Refunded in two parts to the full 62.00: income 50 - 50 = 0.
    'whole amount' => [62.0, 50.0],
    // 12.00 paid in WHMCS, the other 50.00 here, all 50 refunded: its share of the 50.00 income without tax.
    'rest of a WHMCS invoice' => [50.0, 40.32, 12.0],
]);

// CF-182: A 100 and B 50 paid on their own, then the Mass Pay invoice of both (155 with a 5 fee) paid: its 150 is account credit.
test('a Mass Pay invoice and its credit note count only the fee as income, and a refund gives back its credit first', function (array $prices, ?float $refund, float $income, ?float $refunded): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(array_sum($prices));
    $items = [];
    foreach ($prices as $i => $price) {
        $item = new Model_InvoiceItem();
        $item->loadBean(new Tests\Helpers\DummyBean());
        // The last line is the gateway fee, the others the Mass Pay lines of invoices #1 and #2.
        [$item->type, $item->task] = $i < 2 ? [Model_InvoiceItem::TYPE_DEPOSIT, ClientFence\Mod\Invoice\MassPay::TASK . ($i + 1)] : [Model_InvoiceItem::TYPE_CUSTOM, ClientFence\Mod\Invoice\GatewayFees::TASK];
        $item->price = $price;
        $item->quantity = 1;
        $items[] = $item;
    }
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 20;
    $invoiceModel->currency = 'USD';
    $invoiceModel->refund = $refund;

    $currencyService = Mockery::mock(CurrencyService::class)->makePartial();
    $currencyService->shouldReceive('toBaseCurrency')->andReturnUsing(fn (string $code, float $amount): float => $amount);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->with('InvoiceItem', 'invoice_id = ?', [20])->andReturn($items);
    $dbMock->shouldReceive('store')->once();
    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);
    $serviceMock->setDi($di);

    $serviceMock->countIncome($invoiceModel);

    expect($invoiceModel->base_income)->toBe($income)
        ->and($invoiceModel->base_refund)->toBe($refunded);
})->with([
    'paid' => [[100.0, 50.0, 5.0], null, 5.0, null],
    // Refunded in full, its credit note takes the 5 back: income stays A 100 + B 50 + 5 - 5 = 150.
    'credit note of a full refund' => [[-100.0, -50.0, -5.0], null, -5.0, null],
    'part refund of 50 of its credit' => [[100.0, 50.0, 5.0], 50.0, 5.0, 0.0],
    'part refund of all 155' => [[100.0, 50.0, 5.0], 155.0, 5.0, 5.0],
]);

test('prepares invoice with undefined currency', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->atLeast()->once();

    $data = [
        'gateway_id' => '',
        'text_1' => '',
        'text_2' => '',
        'items' => [
            [
                'id' => 1,
            ],
        ],
        'approve',
    ];

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $currencyModel = Mockery::mock(CurrencyEntity::class);
    $defaultCurrencyCode = 'USD';
    $currencyModel->shouldReceive('getCode')
        ->andReturn($defaultCurrencyCode);

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->shouldIgnoreMissing();
    $currencyRepositoryMock->shouldReceive('findDefault')
        ->atLeast()->once()
        ->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')
        ->atLeast()->once()
        ->andReturn($currencyRepositoryMock);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('addNew')
        ->atLeast()->once();

    $newRecordId = 1;
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->allows('transaction')->andReturnUsing(fn (callable $work): mixed => $work());
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn($newRecordId);
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($invoiceModel);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($currencyServiceMock, $itemInvoiceServiceMock) {
        if ($serviceName == 'currency' || $serviceName == 'Currency') {
            return $currencyServiceMock;
        }
        if ($sub == 'InvoiceItem') {
            return $itemInvoiceServiceMock;
        }
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->prepareInvoice($clientModel, $data);
    expect($result)->toBeInstanceOf(Model_Invoice::class);
    expect($result->currency)->toBe($defaultCurrencyCode)
        // ClientFence: every new invoice has its event, once (ClientFence\Site).
        ->and(array_count_values(array_column($di['events_manager']->events, 'event'))['onAfterNewInvoice'] ?? 0)->toBe(1);
});

test('an invoice prepared explicitly on the primary site saves its default currency for a brand client', function (): void {
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['request_cache'] = new ArrayObject(['site.providers' => ['shop']]);
    $di['mod'] = $di->protect(fn (): object => Mockery::mock(['cannotRun' => null]));
    $di['dbal']->allows('fetchOne')->andReturn('shop/brand');
    $shop = new class {
        public function siteByKey(string $key): \ClientFence\Site
        {
            return new \ClientFence\Site('https://shop.example.test/', 'shop.example.test', $key);
        }

        public function siteDefaultCurrency(\ClientFence\Site $site): ?string
        {
            return $site->key === null ? null : 'EUR';
        }
    };
    $repository = Mockery::mock(CurrencyRepository::class);
    $repository->allows('findDefault')->andReturn(Mockery::mock(CurrencyEntity::class, ['getCode' => 'USD']));
    $repository->allows('findOneByCode')->with('EUR')->andReturn(Mockery::mock(CurrencyEntity::class, ['getCode' => 'EUR']));
    $currency = Mockery::mock(CurrencyService::class, ['getCurrencyRepository' => $repository]);
    $di['mod_service'] = $di->protect(fn (string $module): object => $module === 'shop' ? $shop : $currency);

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $di['db']->allows('dispense')->with('Invoice')->andReturn($invoice);
    $di['db']->expects('store')->with($client)->andReturn(1);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->allows('setInvoiceDefaults');
    $service->setDi($di);

    \ClientFence\Site::onKey($di, \ClientFence\Site::PRIMARY, fn () => $service->prepareInvoice($client, []));

    expect($invoice->currency)->toBe('USD')->and($client->currency)->toBe('USD');
});

test('sets invoice defaults', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $clientModel->po_number = 'PO-31';
    $clientModel->lang = 'sr_Cyrl_RS';

    $buyer = [
        'first_name' => '',
        'last_name' => '',
        'company' => '',
        'company_vat' => '',
        'company_number' => '',
        'address_1' => '',
        'address_2' => '',
        'city' => '',
        'state' => '',
        'country' => '',
        'phone_cc' => '',
        'phone' => '',
        'email' => '',
        'postcode' => '',
    ];

    $clientService = Mockery::mock(ClientService::class);
    $clientService->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($buyer);

    $systemService = Mockery::mock(SystemService::class);
    $seller = [
        'name' => 'Тесла',
        'vat_number' => '',
        'number' => '',
        'address_1' => 'Главна 1',
        'address_2' => 'Београд',
        'address_3' => '',
        'tel' => '',
        'email' => '',
    ];
    // GitHub #51: the seller name and address in the client's language.
    $systemService->shouldReceive('getCompany')
        ->atLeast()->once()
        ->with('sr_Cyrl_RS')
        ->andReturn($seller);
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(1);
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_starting_number')
        ->andReturn(1);
    // Only reached by the fallback path now that the counter is claimed atomically.
    $systemService->shouldReceive('setParamValue')
        ->zeroOrMoreTimes();

    $serviceTaxMock = Mockery::mock(ServiceTax::class);
    $serviceTaxMock->shouldReceive('getTaxRateForClient');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($clientModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($clientService, $systemService, $serviceTaxMock) {
        if ($serviceName == 'Client') {
            return $clientService;
        }
        if ($serviceName == 'system') {
            return $systemService;
        }
        if ($sub == 'Tax') {
            return $serviceTaxMock;
        }
    });

    $service->setDi($di);

    $service->setInvoiceDefaults($invoiceModel);
    // GitHub #31: a new invoice starts with the client's purchase order number.
    expect($invoiceModel->po_number)->toBe('PO-31')
        ->and($invoiceModel->seller_company)->toBe('Тесла')
        // GitHub #53: one line per address line.
        ->and($invoiceModel->seller_address)->toBe("Главна 1\nБеоград");
});

test('approves an invoice', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tryPayWithCredits')
        ->atLeast()->once();
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn(['id' => 1]);

    $data['use_credits'] = true;

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    // QA r6 M-08: only approved and updated_at are written, never the whole (possibly stale) invoice.
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('executeStatement')
        ->once()
        ->with('UPDATE invoice SET approved = 1, updated_at = ? WHERE id = ?', Mockery::any());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('store');

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbalMock;
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $result = $serviceMock->approveInvoice($invoiceModel, $data);
    expect($result)->toBeTrue();
});

test('approving a staff order invoice tells the email listener whether to send', function (bool|null $sendEmail, bool $skip): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 1]);
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')->once()->with(['event' => 'onBeforeAdminInvoiceApprove', 'params' => ['id' => 1]]);
    $eventManagerMock->shouldReceive('fire')->once()->with(['event' => 'onAfterAdminInvoiceApprove', 'params' => ['id' => 1, 'skip_email' => $skip]]);
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('executeStatement')->once();

    $di = container();
    $di['dbal'] = $dbalMock;
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceMock->approveInvoice($invoiceModel, $sendEmail === null ? [] : ['send_email' => $sendEmail]);
})->with([
    'not said' => [null, false],
    'send' => [true, false],
    'do not send' => [false, true],
]);

test('account credit never pays an Add funds invoice', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID);
    $dbalMock->shouldReceive('fetchOne')
        ->with('SELECT 1 FROM invoice_item WHERE invoice_id = ? AND type = ? LIMIT 1', [10, Model_InvoiceItem::TYPE_DEPOSIT])
        ->once()
        ->andReturn(1);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('load');
    $dbMock->shouldNotReceive('store');

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbalMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('account credit does not pay an invoice whose bank debit is clearing', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAssociative')->once()
        ->with(Mockery::pattern("/txn_status = 'processing'/"), Mockery::on(fn (array $p): bool => $p[0] === 10))
        ->andReturn(['amount' => '25.50', 'currency' => 'eur', 'created_at' => date('Y-m-d H:i:s')]);
    $dbalMock->shouldNotReceive('fetchOne');
    $di = container();
    $di['dbal'] = $dbalMock;
    $service = new Service();
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('gets total with tax', function (): void {
    $service = new Service();
    $total = 10.0;
    $tax = 2.2;
    $expected = $total + $tax;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')
        ->once()
        ->andReturn($total);
    $serviceMock->shouldReceive('getTax')
        ->once()
        ->andReturn($tax);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $result = $serviceMock->getTotalWithTax($invoiceModel);
    expect($result)->toBeFloat();
    expect($result)->toBe($expected);
});

function expectCreditPaymentLock(Mockery\MockInterface $dbalMock, int $clientId, string $status, array $row = []): void
{
    // CF-436: the lock name carries the database; Tools::withLock() still runs the work straight away (not MySQL).
    $dbalMock->shouldReceive('getDatabase')->byDefault()->andReturn('clientfence');
    $dbalMock->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $lockName = ClientFence\Tools::lockName($dbalMock, 'fb:credit_payment:client:' . $clientId);
    // No bank debit of the invoice is clearing (Invoice/PendingPayments.php).
    $dbalMock->shouldReceive('fetchAssociative')
        ->with(Mockery::pattern("/txn_status = 'processing'/"), Mockery::any())
        ->byDefault()
        ->andReturn(false);
    $dbalMock->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT GET_LOCK(:lock_name, 10)', ['lock_name' => $lockName])
        ->andReturn(1);
    $dbalMock->shouldReceive('fetchAssociative')
        ->once()
        ->with('SELECT * FROM invoice WHERE id = :id', Mockery::any())
        ->andReturn(['status' => $status] + $row);
    $dbalMock->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName])
        ->andReturn(1);
    // Not an Add funds invoice (QA r6 M-02: credit never pays one).
    $dbalMock->shouldReceive('fetchOne')
        ->with('SELECT 1 FROM invoice_item WHERE invoice_id = ? AND type = ? LIMIT 1', Mockery::any())
        ->byDefault()
        ->andReturn(false);
    // The debit and the paid status are written in one transaction.
    $dbalMock->shouldReceive('transactional')->byDefault()->andReturnUsing(fn (callable $work) => $work($dbalMock));
    // Nothing is set aside for the client's other unpaid invoices.
    $dbalMock->shouldReceive('fetchOne')
        ->with(Mockery::on(fn (mixed $sql): bool => is_string($sql) && str_contains($sql, 'LEAST(paid, total)')), Mockery::on(fn (mixed $params): bool => is_array($params) && $params[0] === $clientId))
        ->byDefault()
        ->andReturn(0);
}

test('pays a zero-total invoice without recording a balance transaction', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;

    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->once()->with($client)->andReturn(0.0);

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    // QA r7 X-02: a staff save that took the lock first set 19%; the payment charges the invoice as it is now.
    $invoice->taxrate = '0';
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID, ['taxrate' => '19']);

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('load')->once()->with('Client', 20)->andReturn($client);
    $db->shouldReceive('find')->once()->with('InvoiceItem', 'invoice_id = ?', [10])->andReturn([]);
    $db->shouldNotReceive('dispense');
    $db->shouldNotReceive('store');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(0.0);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue()
        ->and($invoice->taxrate)->toBe('19');
});

test('records a balance transaction for a one-cent invoice', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;

    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->once()->with($client)->andReturn(0.01);

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID);

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('load')->once()->with('Client', 20)->andReturn($client);
    $db->shouldReceive('find')->once()->with('InvoiceItem', 'invoice_id = ?', [10])->andReturn([]);
    $balanceTransaction = new Model_ClientBalance();
    $balanceTransaction->loadBean(new Tests\Helpers\DummyBean());
    $db->shouldReceive('dispense')->once()->with('ClientBalance')->andReturn($balanceTransaction);
    $db->shouldReceive('store')->once();

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(0.01);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue();
});

test('pays a fully funded invoice despite floating-point rounding dust', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;

    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    // 0.30 and 0.1 * 3 are equal at two-decimal scale but not as raw floats.
    $balanceService->shouldReceive('getClientBalance')->once()->with($client)->andReturn(0.30);

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID);

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('load')->once()->with('Client', 20)->andReturn($client);
    $db->shouldReceive('find')->once()->with('InvoiceItem', 'invoice_id = ?', [10])->andReturn([]);
    $balanceTransaction = new Model_ClientBalance();
    $balanceTransaction->loadBean(new Tests\Helpers\DummyBean());
    $db->shouldReceive('dispense')->once()->with('ClientBalance')->andReturn($balanceTransaction);
    $db->shouldReceive('store')->once();

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(0.1 * 3);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue();
});

test('pays an invoice with credits and records a balance transaction', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;

    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->once()->with($client)->andReturn(100.0);

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID);

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('load')->once()->with('Client', 20)->andReturn($client);
    $db->shouldReceive('find')->once()->with('InvoiceItem', 'invoice_id = ?', [10])->andReturn([]);
    $balanceTransaction = new Model_ClientBalance();
    $balanceTransaction->loadBean(new Tests\Helpers\DummyBean());
    $db->shouldReceive('dispense')->once()->with('ClientBalance')->andReturn($balanceTransaction);
    $db->shouldReceive('store')->once();

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(50.0);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue();
});

test('does not pay an invoice from credit in another currency', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->currency = 'USD';
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;
    $client->currency = 'EGP';

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID);
    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('load')->once()->with('Client', 20)->andReturn($client);
    $db->shouldNotReceive('dispense');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('markAsPaid');
    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('does not deduct credits when the invoice was paid, refunded or canceled before the lock was acquired', function (string $status): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    // Stand in for another request having paid this invoice while we waited on the lock.
    expectCreditPaymentLock($dbalMock, 20, $status);

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldNotReceive('load');
    $db->shouldNotReceive('dispense');
    $db->shouldNotReceive('store');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('getTotalWithTax');
    $service->shouldNotReceive('markAsPaid');

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
})->with([Model_Invoice::STATUS_PAID, Model_Invoice::STATUS_REFUNDED, Model_Invoice::STATUS_CANCELED]);

test('does not deduct credits when the locked balance is insufficient', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;

    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    // Another request spent the credit first, so the locked read sees the reduced balance.
    $balanceService->shouldReceive('getClientBalance')->once()->with($client)->andReturn(10.0);

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID);

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('load')->once()->with('Client', 20)->andReturn($client);
    $db->shouldNotReceive('dispense');
    $db->shouldNotReceive('store');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(50.0);
    $service->shouldNotReceive('markAsPaid');

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $balanceService);
    $service->shouldReceive('getAmountPaid')->once()->with($invoice)->andReturn(0.0);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('gets total', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemTotal = 10.0;
    $itemInvoiceServiceMock->shouldReceive('getTotal')
        ->atLeast()->once()
        ->andReturn($itemTotal);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);

    $service->setDi($di);
    $result = $service->getTotal($invoiceModel);
    expect($result)->toBeFloat();
    expect($result)->toBe($itemTotal);
});

test('refunds invoice with negative invoice logic', function (): void {
    $service = new Service();
    $newId = 1;
    $total = 10.0;
    $tax = 2.2;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')
        ->once()
        ->andReturn($total);
    $serviceMock->shouldReceive('getTax')
        ->once()
        ->andReturn($tax);
    $serviceMock->shouldReceive('countIncome')
        ->once();
    $serviceMock->shouldReceive('addNote')
        ->times(3);
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn(['id' => $newId]);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = $newId;
    $invoiceModel->status = Model_Invoice::STATUS_PAID;

    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    // ClientFence: the refund invoice is a new invoice, with its event (ClientFence\Site).
    $eventManagerMock->shouldReceive('fire')->once()->with(['event' => 'onAfterNewInvoice', 'params' => ['id' => $newId], 'isolated' => true]);
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn('negative_invoice');
    $nextNumber = 1;
    $systemService->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')
        ->andReturnUsing(function () use (&$nextNumber): int {
            return $nextNumber++;
        });

    $dbMock = Mockery::mock('ClientFence\Database');
    $dispenseCount = 0;
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturnUsing(function () use (&$dispenseCount, $invoiceModel, $invoiceItemModel) {
            return ++$dispenseCount === 1 ? $invoiceModel : $invoiceItemModel;
        });
    $dbMock->shouldReceive('store')
        ->atLeast()->once();
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $dbMock->shouldReceive('getAll')->andReturn([]);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->refundInvoice($invoiceModel, 'customNote');
    expect($result)->toBeInt()->toBe($newId)
        ->and($invoiceModel->nr)->toBe(1)
        ->and($serviceMock->getNextInvoiceNumber())->toBe(2);
});

// CF-476: money comes off income when it goes out: a full refund paid out takes off its whole amount, however the invoice was paid.
test('a full refund paid out takes off its whole amount', function (?float $counted, float $refunded): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(100.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once()->andReturnUsing(function (Model_Invoice $new): void {
        $new->base_income = -100.0;
    });
    $serviceMock->shouldReceive('addNote', 'toApiArray');

    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 5;
    $invoice->status = Model_Invoice::STATUS_PAID;
    $invoice->base_income = $counted;
    $new = new Model_Invoice();
    $new->loadBean(new Tests\Helpers\DummyBean());
    $new->id = 6;
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->andReturn('negative_invoice');
    $systemService->shouldReceive('reserveNextNumericParamValue')->andReturn(1);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('dispense')->with('Invoice')->andReturn($new);
    $dbMock->shouldReceive('dispense')->with('InvoiceItem')->andReturn($item);
    $dbMock->shouldReceive('store');
    $dbMock->shouldReceive('find')->andReturn([$item]);
    $dbMock->shouldReceive('getAll')->andReturn([]);
    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect($serviceMock->refundInvoice($invoice))->toBe(6)
        ->and($new->base_income)->toBe($refunded);
})->with([
    '40 counted, 60 was credit' => [40.0, -100.0],
    'all of it counted' => [100.0, -100.0],
]);

// CF-476: a full refund to account credit keeps the money as income: its credit note takes nothing off.
test('a full refund to account credit takes nothing off income', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(100.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once()->andReturnUsing(function (Model_Invoice $new): void {
        $new->base_income = -100.0;
    });
    $serviceMock->shouldReceive('addNote', 'toApiArray');
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    [$invoice->id, $invoice->client_id, $invoice->status, $invoice->base_income] = [5, 7, Model_Invoice::STATUS_PAID, 100.0];
    $new = new Model_Invoice();
    $new->loadBean(new Tests\Helpers\DummyBean());
    $new->id = 6;
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->andReturn('negative_invoice');
    $systemService->shouldReceive('reserveNextNumericParamValue')->andReturn(1);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('dispense')->with('Invoice')->andReturn($new);
    $dbMock->shouldReceive('dispense')->with('InvoiceItem')->andReturn($item);
    $dbMock->shouldReceive('store');
    $dbMock->shouldReceive('find')->andReturn([$item]);
    $dbMock->shouldReceive('getAll')->andReturn([]);
    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['dbal']->shouldReceive('insert')->once()->with('client_balance', Mockery::on(fn (array $row): bool => $row['amount'] === 100.0 && $row['rel_id'] === '6'));
    $di['dbal']->shouldReceive('insert')->once()->with('extension_meta', Mockery::on(fn (array $row): bool => $row['rel_id'] === '5' && $row['meta_value'] === '100'));
    $di['dbal']->shouldReceive('executeStatement')->once()->with('UPDATE invoice SET base_income = 0 WHERE id = ? AND base_income IS NOT NULL', [6]);
    $serviceMock->setDi($di);

    expect($serviceMock->refundInvoice($invoice, null, null, true))->toBe(6);
});

// ClientFence (QA r4 F-01): the refund of an invoice of a downgraded service takes the downgrade's credit back, once.
test('a refund takes back the downgrade credit given from the invoice, or refuses when it was spent', function (float $balance, ?string $error): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 7;
    $invoice->client_id = 5;
    $invoice->currency = 'USD';
    $invoice->serie = 'INV-';
    $invoice->nr = 7;
    $invoice->status = Model_Invoice::STATUS_PAID;
    $invoice->paid_at = '2026-09-01 10:00:00';
    $invoice->taxrate = 19;
    $invoice->po_number = 'PO-31';
    $creditNote = new Model_Invoice();
    $creditNote->loadBean(new Tests\Helpers\DummyBean());
    $creditNote->id = 8;
    $new = new Model_Invoice();
    $new->loadBean(new Tests\Helpers\DummyBean());
    $new->id = 9;
    $balances = [];

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(71.40);
    $serviceMock->shouldReceive('getTotalWithTax')->with($creditNote)->andReturn(-47.60);
    $serviceMock->shouldReceive('countIncome', 'addNote');
    $serviceMock->shouldReceive('toApiArray')->andReturn([]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->with(Mockery::type('string'), [7, 7])->andReturn([['id' => '2'], ['id' => 2]]);
    $dbMock->shouldReceive('getAll')->with(Mockery::type('string'), [7, 'order', '2', 'hook_call'])->andReturn([['type' => 'order', 'rel_id' => '2', 'price' => 60, 'quantity' => 1, 'taxed' => 1]]);
    // Only the credit notes of the period this invoice paid: from its payment to the next paid invoice of the order.
    $dbMock->shouldReceive('getCell')->once()->with(Mockery::type('string'), ['2', 7, '2026-09-01 10:00:00', 2, 7, '2026-09-01 10:00:00'])->andReturn('2026-10-01 10:00:00');
    // QA r10 P-02: none was given between the invoice's issue and its payment.
    $dbMock->shouldReceive('getAll')->with(Mockery::pattern('/cn.created_at >= \? AND cn.created_at < \?/'), [Service::CREDIT_NOTE_TASK, '2', '', '2026-09-01 10:00:00'])->andReturn([]);
    $dbMock->shouldReceive('getAll')->with(Mockery::pattern('/cn.created_at >= \? AND cn.created_at < \?/'), [Service::CREDIT_NOTE_TASK, '2', '2026-09-01 10:00:00', '2026-10-01 10:00:00'])->andReturn([['id' => 8]]);
    $dbMock->shouldReceive('getAll')->with(Mockery::pattern('/cn.created_at >= \?/'), [Service::CREDIT_NOTE_TASK, '2', '2026-10-01 10:00:00'])->andReturn([]);
    $marked = [];
    $dbMock->shouldReceive('exec')->andReturnUsing(function (string $sql, array $values) use (&$marked) {
        $marked[] = [$sql, $values];

        return 1;
    });
    $dbMock->shouldReceive('load')->with('Invoice', 8)->andReturn($creditNote);
    $dbMock->shouldReceive('getExistingModelById')->with('Client', 5, Mockery::any())->andReturn(new Model_Client());
    $dbMock->shouldReceive('find')->andReturn([]);
    $dbMock->shouldReceive('dispense')->andReturnUsing(function (string $type) use ($new) {
        if ($type === 'Invoice') {
            return $new;
        }
        $bean = new Model_ClientBalance();
        $bean->loadBean(new Tests\Helpers\DummyBean());

        return $bean;
    });
    $dbMock->shouldReceive('store')->andReturnUsing(function ($bean) use (&$balances) {
        if ($bean instanceof Model_ClientBalance) {
            $balances[] = [$bean->amount, $bean->description];
        }

        return 1;
    });

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->andReturn('negative_invoice');
    $systemService->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(1);
    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->andReturn($balance);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $name === 'Client' ? $balanceService : $systemService);
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldReceive('fire')->getMock();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    if ($error !== null) {
        expect(fn () => $serviceMock->refundInvoice($invoice))->toThrow(ClientFence\InformationException::class, $error);
        expect($invoice->status)->toBe(Model_Invoice::STATUS_PAID)->and($balances)->toBe([])->and($marked)->toBe([]);

        return;
    }
    expect($serviceMock->refundInvoice($invoice))->toBe(9)
        ->and($invoice->status)->toBe(Model_Invoice::STATUS_REFUNDED)
        // GitHub #31: the credit note keeps the purchase order number.
        ->and($new->po_number)->toBe('PO-31')
        ->and($balances)->toBe([[-47.6, 'Downgrade credit taken back with the refund of invoice INV-7']])
        ->and($marked)->toBe([['UPDATE invoice_item SET task = ? WHERE task = ? AND invoice_id IN (8)', [Service::CREDIT_NOTE_TAKEN_BACK_TASK, Service::CREDIT_NOTE_TASK]]]);
})->with([
    'credit still there' => [50.0, null],
    'credit spent' => [20.0, 'A downgrade already gave 47.60 USD of this invoice back as account credit'],
]);

test('a refund leaves uncertain downgrade credit to staff and keeps fully funded later credit', function (float $total, ?float $laterTotal, string $laterStatus, string $laterType, bool $takenBack, bool $refused, float $expectedTakeBack, ?float $priorRefundTotal = null, float $unrelated = 0.0, float $taxRate = 0.0, string $unrelatedType = 'custom'): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, paid_at TEXT, created_at TEXT, taxrate REAL DEFAULT 0, tax_adjust REAL DEFAULT 0)');
    $db->executeStatement('CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, task TEXT, rel_id TEXT, price REAL, quantity INTEGER DEFAULT 1, taxed INTEGER DEFAULT 1)');
    $db->executeStatement('CREATE TABLE ' . ClientFence\Mod\Order\Upgrades::TABLE . ' (id INTEGER PRIMARY KEY, order_id INTEGER, invoice_id INTEGER)');
    $db->insert('invoice', ['id' => 7, 'status' => 'paid', 'paid_at' => '2026-10-01 10:00:00']);
    $db->insert('invoice_item', ['invoice_id' => 7, 'type' => 'order', 'rel_id' => '2']);
    $totals = [7 => $total, 8 => -7.10, 10 => -7.10];
    foreach ([8, 10] as $id) {
        $db->insert('invoice', ['id' => $id, 'status' => 'refunded', 'created_at' => '2026-10-02 10:00:00']);
        $db->insert('invoice_item', ['invoice_id' => $id, 'type' => 'custom', 'task' => $takenBack ? Service::CREDIT_NOTE_TAKEN_BACK_TASK : Service::CREDIT_NOTE_TASK, 'rel_id' => '2']);
    }
    if ($laterTotal !== null) {
        $totals[9] = $laterTotal;
        $db->insert('invoice', ['id' => 9, 'status' => $laterStatus, 'paid_at' => '2026-10-02 10:00:00']);
        if ($laterType !== 'upgrade') {
            $db->insert('invoice_item', ['invoice_id' => 9, 'type' => 'order', 'task' => 'renew', 'rel_id' => '2']);
            $db->insert('invoice_item', ['invoice_id' => 9, 'type' => 'order', 'task' => 'renew', 'rel_id' => '2']);
        }
        if ($laterType !== 'order') {
            $db->insert(ClientFence\Mod\Order\Upgrades::TABLE, ['order_id' => 2, 'invoice_id' => 9]);
        }
    }
    if ($priorRefundTotal !== null) {
        $totals[11] = $priorRefundTotal;
        $db->insert('invoice', ['id' => 11, 'status' => 'refunded', 'paid_at' => '2026-10-03 10:00:00']);
        $db->insert('invoice_item', ['invoice_id' => 11, 'type' => 'order', 'rel_id' => '2']);
        $db->update('invoice', ['created_at' => '2026-10-15 10:00:00'], ['id' => 8]);
        $db->update('invoice', ['created_at' => '2026-10-15 10:00:00'], ['id' => 10]);
    }

    foreach ($totals as $id => $amount) {
        $count = (int) $db->fetchOne('SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ?', [$id]);
        if ($count > 0) {
            $db->update('invoice_item', ['price' => $amount / $count], ['invoice_id' => $id]);
        } else {
            $upgradeId = (int) $db->fetchOne('SELECT id FROM ' . ClientFence\Mod\Order\Upgrades::TABLE . ' WHERE invoice_id = ?', [$id]);
            $db->insert('invoice_item', ['invoice_id' => $id, 'type' => 'hook_call', 'rel_id' => json_encode(['upgrade_id' => $upgradeId]), 'price' => $amount]);
        }
        $db->update('invoice', ['taxrate' => $taxRate], ['id' => $id]);
        $totals[$id] = $amount + round($amount * $taxRate / 100, 2);
    }
    if ($unrelated > 0) {
        $id = $laterTotal === null ? 7 : 9;
        $relId = $unrelatedType === 'order' ? '3' : null;
        if ($unrelatedType === 'hook_call') {
            $db->insert(ClientFence\Mod\Order\Upgrades::TABLE, ['id' => 90, 'order_id' => 3, 'invoice_id' => $id]);
            $relId = json_encode(['upgrade_id' => 90]);
        }
        $db->insert('invoice_item', ['invoice_id' => $id, 'type' => $unrelatedType, 'rel_id' => $relId, 'price' => $unrelated]);
        $totals[$id] += $unrelated + round($unrelated * $taxRate / 100, 2);
    }

    $models = [];
    foreach ($db->fetchAllAssociative('SELECT * FROM invoice') as $row) {
        $model = new Model_Invoice();
        $model->loadBean(new Tests\Helpers\DummyBean());
        foreach ($row as $key => $value) {
            $model->{$key} = $value;
        }
        $models[(int) $model->id] = $model;
    }
    $invoice = $models[7];
    $invoice->client_id = 5;
    $invoice->currency = 'USD';
    $new = new Model_Invoice();
    $new->loadBean(new Tests\Helpers\DummyBean());
    $new->id = 99;
    $balances = [];

    $dbMock = Mockery::mock(ClientFence\Database::class);
    $dbMock->shouldReceive('getAll')->andReturnUsing(fn (string $sql, array $params): array => $db->fetchAllAssociative($sql, $params));
    $dbMock->shouldReceive('getCell')->andReturnUsing(fn (string $sql, array $params): mixed => $db->fetchOne($sql, $params));
    $dbMock->shouldReceive('load')->andReturnUsing(fn (string $type, int $id): Model_Invoice => $models[$id]);
    if ($refused) {
        $dbMock->shouldNotReceive('store', 'dispense', 'exec');
    } else {
        $dbMock->shouldReceive('getExistingModelById')->with('Client', 5, Mockery::any())->andReturn(new Model_Client());
        $dbMock->shouldReceive('find')->andReturn([]);
        $dbMock->shouldReceive('dispense')->andReturnUsing(function (string $type) use ($new) {
            if ($type === 'Invoice') {
                return $new;
            }
            $bean = new Model_ClientBalance();
            $bean->loadBean(new Tests\Helpers\DummyBean());

            return $bean;
        });
        $dbMock->shouldReceive('store')->andReturnUsing(function ($bean) use (&$balances): int {
            if ($bean instanceof Model_ClientBalance) {
                $balances[] = $bean->amount;
            }

            return 1;
        });
        $dbMock->shouldReceive('exec')->andReturnUsing(fn (string $sql, array $params): int => $db->executeStatement($sql, $params));
    }
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('getTotalWithTax')->andReturnUsing(fn (Model_Invoice $model): float => $totals[(int) $model->id]);
    $service->shouldReceive('toApiArray')->andReturn([]);
    $service->shouldReceive('countIncome', 'addNote');
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->andReturn('negative_invoice');
    $systemService->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(1);
    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->andReturn(100.0);
    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $name === 'Client' ? $balanceService : $systemService);
    $service->setDi($di);

    if ($refused) {
        expect(fn () => $service->refundInvoice($invoice))->toThrow(ClientFence\InformationException::class, 'Refund this invoice by hand.');
        expect($invoice->status)->toBe(Model_Invoice::STATUS_PAID)->and($balances)->toBe([]);
    } else {
        expect($service->refundInvoice($invoice))->toBe(99)
            ->and($invoice->status)->toBe(Model_Invoice::STATUS_REFUNDED)
            ->and($balances)->toBe($expectedTakeBack > 0 ? [-$expectedTakeBack] : []);
    }
    $expectedTask = $takenBack || $expectedTakeBack > 0 ? Service::CREDIT_NOTE_TAKEN_BACK_TASK : Service::CREDIT_NOTE_TASK;
    expect($db->fetchFirstColumn('SELECT task FROM invoice_item WHERE invoice_id IN (8, 10)'))->toBe([$expectedTask, $expectedTask]);
})->with([
    'in-window credit exceeds the invoice total' => [1.30, null, 'paid', 'order', false, true, 0.0],
    'later option payment cannot fund all later credit' => [30.0, 1.30, 'paid', 'upgrade', false, true, 0.0],
    'later paid upgrade fully funds its credit' => [30.0, 89.90, 'paid', 'upgrade', false, false, 0.0],
    'later renewal exactly funds its credit' => [30.0, 14.20, 'paid', 'order', false, false, 0.0],
    'later refunded upgrade still counts' => [30.0, 14.20, 'refunded', 'upgrade', false, false, 0.0],
    'later credit already taken back is ignored' => [30.0, 1.30, 'paid', 'upgrade', true, false, 0.0],
    'an invoice in both sets is counted only once' => [30.0, 7.10, 'paid', 'both', false, true, 0.0],
    'in-window credit equal to the total is taken back' => [14.20, null, 'paid', 'order', false, false, 14.20],
    'a prior refund invoice does not reduce later payment funding' => [30.0, 30.0, 'paid', 'order', false, false, 0.0, -30.0],
    'a zero-total later invoice adds no payment funding' => [30.0, 14.20, 'paid', 'order', false, false, 0.0, 0.0],
    'mixed original invoice cannot fund in-window credit' => [1.30, null, 'paid', 'order', false, true, 0.0, null, 50.0],
    'mixed later upgrade cannot fund later credit' => [30.0, 1.30, 'paid', 'upgrade', false, true, 0.0, null, 50.0],
    'taxed mixed original invoice cannot fund in-window credit' => [1.30, null, 'paid', 'order', false, true, 0.0, null, 50.0, 19.0],
    'taxed mixed later upgrade cannot fund later credit' => [30.0, 1.30, 'paid', 'upgrade', false, true, 0.0, null, 50.0, 19.0],
    'another order line cannot fund later credit' => [30.0, 1.30, 'paid', 'upgrade', false, true, 0.0, null, 50.0, 0.0, 'order'],
    'another orders upgrade line cannot fund later credit' => [30.0, 1.30, 'paid', 'upgrade', false, true, 0.0, null, 50.0, 0.0, 'hook_call'],
    'taxed service funding is sufficient including its tax' => [30.0, 14.20, 'paid', 'upgrade', false, false, 0.0, null, 50.0, 19.0],
]);

// ClientFence (QA r10 D-03, D-04): a credit is funded only by payments made before it, and an invoice with no payment
// date cannot tell which credit it funded.
test('a refund leaves a downgrade credit to staff when no earlier payment funded it or the payment date is empty', function (string $paidAt, ?string $renewalPaidAt, bool $refused): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, paid_at TEXT, created_at TEXT, taxrate REAL DEFAULT 0, tax_adjust REAL DEFAULT 0)');
    $db->executeStatement('CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, task TEXT, rel_id TEXT, price REAL, quantity INTEGER DEFAULT 1, taxed INTEGER DEFAULT 0)');
    $db->executeStatement('CREATE TABLE ' . ClientFence\Mod\Order\Upgrades::TABLE . ' (id INTEGER PRIMARY KEY, order_id INTEGER, invoice_id INTEGER)');
    // I1 (Pro 30), then an option upgrade U1 (1.30), then a downgrade credit note of 14.20.
    $totals = [7 => 30.0, 9 => 1.30, 8 => -14.20];
    $db->insert('invoice', ['id' => 7, 'status' => 'paid', 'paid_at' => $paidAt === '' ? null : $paidAt, 'created_at' => '2026-10-01 09:00:00']);
    $db->insert('invoice_item', ['invoice_id' => 7, 'type' => 'order', 'rel_id' => '2', 'price' => 30]);
    $db->insert('invoice', ['id' => 9, 'status' => 'paid', 'paid_at' => '2026-10-05 10:00:00']);
    $db->insert(ClientFence\Mod\Order\Upgrades::TABLE, ['id' => 1, 'order_id' => 2, 'invoice_id' => 9]);
    $db->insert('invoice_item', ['invoice_id' => 9, 'type' => 'hook_call', 'rel_id' => json_encode(['upgrade_id' => 1]), 'price' => 1.30]);
    $db->insert('invoice', ['id' => 8, 'status' => 'refunded', 'created_at' => '2026-10-10 10:00:00']);
    $db->insert('invoice_item', ['invoice_id' => 8, 'type' => 'custom', 'task' => Service::CREDIT_NOTE_TASK, 'rel_id' => '2', 'price' => -14.20]);
    if ($renewalPaidAt !== null) {
        // A renewal of 20: it funds the credit only when paid before it.
        $totals[11] = 20.0;
        $db->insert('invoice', ['id' => 11, 'status' => 'paid', 'paid_at' => $renewalPaidAt]);
        $db->insert('invoice_item', ['invoice_id' => 11, 'type' => 'order', 'task' => 'renew', 'rel_id' => '2', 'price' => 20]);
    }
    $models = [];
    foreach ($db->fetchAllAssociative('SELECT * FROM invoice') as $row) {
        $model = new Model_Invoice();
        $model->loadBean(new Tests\Helpers\DummyBean());
        foreach ($row as $key => $value) {
            $model->{$key} = $value;
        }
        $models[(int) $model->id] = $model;
    }
    $invoice = $models[7];
    $invoice->client_id = 5;
    $invoice->currency = 'USD';
    $new = new Model_Invoice();
    $new->loadBean(new Tests\Helpers\DummyBean());
    $new->id = 99;

    $dbMock = Mockery::mock(ClientFence\Database::class);
    $dbMock->shouldReceive('getAll')->andReturnUsing(fn (string $sql, array $params): array => $db->fetchAllAssociative($sql, $params));
    $dbMock->shouldReceive('getCell')->andReturnUsing(fn (string $sql, array $params): mixed => $db->fetchOne($sql, $params));
    $dbMock->shouldReceive('load')->andReturnUsing(fn (string $type, int $id): Model_Invoice => $models[$id]);
    if ($refused) {
        $dbMock->shouldNotReceive('store', 'dispense', 'exec');
    } else {
        $dbMock->shouldReceive('getExistingModelById')->andReturn(new Model_Client());
        $dbMock->shouldReceive('find')->andReturn([]);
        $dbMock->shouldReceive('dispense')->andReturn($new);
        $dbMock->shouldReceive('store')->andReturn(1);
        $dbMock->shouldReceive('exec')->andReturnUsing(fn (string $sql, array $params): int => $db->executeStatement($sql, $params));
    }
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('getTotalWithTax')->andReturnUsing(fn (Model_Invoice $model): float => $totals[(int) $model->id]);
    $service->shouldReceive('toApiArray')->andReturn([]);
    $service->shouldReceive('countIncome', 'addNote');
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->andReturn('negative_invoice');
    $systemService->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(1);
    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $systemService);
    $service->setDi($di);

    if ($refused) {
        expect(fn () => $service->refundInvoice($invoice))->toThrow(ClientFence\InformationException::class, 'A downgrade already gave 14.20 USD back as account credit. Refund this invoice by hand.');
        expect($invoice->status)->toBe(Model_Invoice::STATUS_PAID);
    } else {
        expect($service->refundInvoice($invoice))->toBe(99)->and($invoice->status)->toBe(Model_Invoice::STATUS_REFUNDED);
    }
})->with([
    'D-03: renewal paid after the credit' => ['2026-10-01 10:00:00', '2026-11-01 10:00:00', true],
    'renewal paid before the credit funds it' => ['2026-10-01 10:00:00', '2026-10-08 10:00:00', false],
    'D-04: no payment date' => ['', null, true],
    'P-02: payment date moved past the credit' => ['2026-10-11 10:00:00', null, true],
]);

test('the issue and paid dates of a paid invoice cannot be moved or cleared (QA r10 C-6)', function (array $data, bool $moves): void {
    // R1-01, R1-02: moved dates changed which period a refund takes downgrade credit back from.
    $model = new Model_Invoice();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->status = Model_Invoice::STATUS_PAID;
    $model->created_at = '2026-10-01 09:00:00';
    $model->paid_at = '2026-10-01 10:00:00';
    $service = new Service();

    expect((fn (): bool => $this->movesDates($model, $data))->call($service))->toBe($moves);
})->with([
    'an unchanged Manage save (dates alone)' => [['created_at' => '2026-10-01', 'paid_at' => '2026-10-01'], false],
    'fields not sent' => [['notes' => 'x'], false],
    'empty issue date (ignored by the save)' => [['created_at' => ''], false],
    'paid date moved' => [['paid_at' => '2026-10-12'], true],
    'paid date cleared' => [['paid_at' => ''], true],
    'issue date moved' => [['created_at' => '2026-10-12'], true],
    'same day, another time' => [['paid_at' => '2026-10-01 11:00:00'], true],
]);

test('updateInvoice refuses to move the paid date of a paid invoice', function (): void {
    $model = new Model_Invoice();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->status = Model_Invoice::STATUS_PAID;
    $model->paid_at = '2026-10-01 10:00:00';
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock(ServiceInvoiceItem::class));
    $service = new Service();
    $service->setDi($di);

    expect(fn () => (fn (): bool => $this->updateInvoiceLocked($model, ['paid_at' => '2026-10-12']))->call($service))
        ->toThrow(ClientFence\InformationException::class, 'The issue and payment dates of a paid invoice cannot be changed.')
        ->and($model->paid_at)->toBe('2026-10-01 10:00:00');
});

test('an invoice marked paid on the Manage tab is paid when it is saved, whatever date is sent (QA r10 C-6)', function (string $posted): void {
    $model = new Model_Invoice();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 5;
    $model->status = Model_Invoice::STATUS_UNPAID;
    $model->paid_at = null;
    $db = Mockery::mock(ClientFence\Database::class)->shouldIgnoreMissing();
    $db->shouldReceive('find')->with('InvoiceItem', 'invoice_id = ?', [5])->andReturn([]);
    $di = container();
    $di['db'] = $db;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->andReturn([]);
    $service->shouldReceive('markAsPaid')->once()->with($model, false)->andReturnUsing(static function (Model_Invoice $invoice): bool {
        expect($invoice->status)->toBe(Model_Invoice::STATUS_UNPAID);
        $invoice->status = Model_Invoice::STATUS_PAID;
        $invoice->paid_at = date('Y-m-d H:i:s');

        return true;
    });
    $service->setDi($di);
    $before = time();

    (new ReflectionMethod(Service::class, 'updateInvoiceLocked'))->invoke($service, $model, ['status' => 'paid', 'paid_at' => $posted]);
    expect($model->status)->toBe(Model_Invoice::STATUS_PAID)
        ->and(strtotime((string) $model->paid_at))->toBeGreaterThanOrEqual($before);
})->with(['a day before' => '2020-01-01', 'no date' => '', 'today, date only' => date('Y-m-d')]);

test('a date-only Manage save keeps the stored time on the same day (QA r10 P-01)', function (string $posted, ?string $stored, string $expected): void {
    // Midnight moved a renewal paid after a downgrade before it, so a refund counted it as funding that credit.
    $service = new Service();

    expect((fn (): string => $this->formTime($posted, $stored))->call($service))->toBe($expected);
})->with([
    'same day' => ['2026-10-24', '2026-10-24 18:10:35', '2026-10-24 18:10:35'],
    'another day' => ['2026-10-25', '2026-10-24 18:10:35', '2026-10-25 00:00:00'],
    'a full time is taken as sent' => ['2026-10-24 09:00:00', '2026-10-24 18:10:35', '2026-10-24 09:00:00'],
    'nothing stored' => ['2026-10-24', null, '2026-10-24 00:00:00'],
]);

// ClientFence (QA r3 M-04): a downgrade's account credit gets a numbered credit note with the paying invoice's buyer and tax.
test('creditNote copies the paying invoice and adds one negative account credit line', function (): void {
    $source = new Model_Invoice();
    $source->loadBean(new Tests\Helpers\DummyBean());
    $source->id = 70;
    $source->client_id = 5;
    $source->currency = 'USD';
    $source->taxname = 'VAT';
    $source->taxrate = '24';
    $source->buyer_email = 'client@example.com';

    $new = new Model_Invoice();
    $new->loadBean(new Tests\Helpers\DummyBean());
    $new->id = 90;
    $line = new Model_InvoiceItem();
    $line->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')->with('Invoice', 70, Mockery::any())->andReturn($source);
    $dbMock->shouldReceive('dispense')->with('Invoice')->andReturn($new);
    $dbMock->shouldReceive('dispense')->with('InvoiceItem')->andReturn($line);
    $dbMock->shouldReceive('store');

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn('90');
    $systemService->shouldReceive('setParamValue')->with('invoice_cn_starting_number', 2, true)->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('addNote')->once()->with($new, 'Account credit for the downgrade of order #2.');
    $service->setDi($di);

    expect($service->creditNote(70, 'Credit for the unused time of order #2 (downgrade)', 218.564, true, 'Account credit for the downgrade of order #2.', 2))->toBe(90)
        ->and([$new->client_id, $new->currency, $new->taxname, $new->taxrate, $new->buyer_email, $new->status, $new->serie, $new->nr])
        ->toBe([5, 'USD', 'VAT', '24', 'client@example.com', Model_Invoice::STATUS_REFUNDED, 'CN-', 1])
        ->and([$line->invoice_id, $line->task, $line->price, $line->taxed, $line->status])
        ->toBe([90, Service::CREDIT_NOTE_TASK, -218.56, '1', Model_InvoiceItem::STATUS_EXECUTED])
        ->and($line->rel_id)->toBe(2)
        // ClientFence: every new invoice has its event, once (ClientFence\Site).
        ->and($di['events_manager']->events)->toBe([['event' => 'onAfterNewInvoice', 'params' => ['id' => 90], 'isolated' => true]]);
});

test('a part refund credit note totals exactly the amount refunded', function (): void {
    $source = new Model_Invoice();
    $source->loadBean(new Tests\Helpers\DummyBean());
    $source->id = 70;
    $source->taxrate = '19';
    $new = new Model_Invoice();
    $new->loadBean(new Tests\Helpers\DummyBean());
    $new->id = 90;
    $line = new Model_InvoiceItem();
    $line->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')->andReturn($source);
    $dbMock->shouldReceive('dispense')->with('Invoice')->andReturn($new);
    $dbMock->shouldReceive('dispense')->with('InvoiceItem')->andReturn($line);
    $dbMock->shouldReceive('store');
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $dbal->shouldReceive('fetchOne')->andReturn('1');
    // 15.00 at 19%: net 12.61, tax 2.40 on it, so 0.01 back makes the credit note -15.00.
    $dbal->shouldReceive('update')->once()->with('invoice', ['tax_adjust' => 0.01], ['id' => 90]);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->andReturnUsing(fn (string $param, $default = null) => $default);
    $systemService->shouldReceive('setParamValue');

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('addNote');
    $service->setDi($di);

    $service->creditNote(70, 'Refund of invoice CF7', 15.0 / 1.19, true, 'Refund.', null, 15.0);
    expect(round((float) $line->price + Service::taxOf((float) $line->price, 19.0, 0.01), 2))->toBe(-15.0);
});

test('refuses to refund an invoice that is not paid or already refunded', function (string $status): void {
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = $status;

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire');
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->andReturn('negative_invoice');
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('dispense');

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['events_manager'] = $eventManagerMock;
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->andReturn([]);
    $service->setDi($di);

    expect(fn () => $service->refundInvoice($invoiceModel))->toThrow(ClientFence\InformationException::class);
})->with([Model_Invoice::STATUS_REFUNDED, Model_Invoice::STATUS_UNPAID]);

test('refuses to mark a refunded invoice paid', function (): void {
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 6;
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('fetchOne')->with('SELECT status FROM invoice WHERE id = ?', [6])->andReturn(Model_Invoice::STATUS_REFUNDED);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('store');

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbal;
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->markAsPaidByAdmin($invoiceModel, ['gateway_id' => 1]))->toThrow(ClientFence\InformationException::class, 'only Refund marks');
});

test('refuses a second refund when the database already shows the invoice refunded', function (): void {
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 5;
    $invoiceModel->status = Model_Invoice::STATUS_PAID;

    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('fetchOne')->with('SELECT status FROM invoice WHERE id = ?', [5])->andReturn(Model_Invoice::STATUS_REFUNDED);
    $dbal->shouldReceive('transactional')->andReturnUsing(fn (callable $work): mixed => $work($dbal));
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('dispense');

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbal;
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->refundInvoice($invoiceModel))->toThrow(ClientFence\InformationException::class, 'only once');
});

test('computes invoice tax from a numeric rate', function (): void {
    $service = new Service();

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 1;
    $invoiceModel->taxrate = '20';

    $itemModel = new Model_InvoiceItem();
    $itemModel->loadBean(new Tests\Helpers\DummyBean());
    $itemModel->taxed = true;
    $itemModel->price = 100;
    $itemModel->quantity = 1;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->once()->andReturn([$itemModel]);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect($service->getTax($invoiceModel))->toBe(20.0);
});

test('treats a non-numeric invoice tax rate as zero instead of crashing', function (): void {
    $service = new Service();

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 1;
    $invoiceModel->taxrate = 'not-a-rate';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->zeroOrMoreTimes()->andReturn([]);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect($service->getTax($invoiceModel))->toBe(0.0);
});

test('updates an invoice', function (): void {
    $service = new Service();
    $data = [
        'gateway_id' => '',
        'po_number' => '  PO-77  ',
        'taxname' => '',
        'taxrate' => '',
        'status' => '',
        'notes' => '',
        'text_1' => '',
        'text_2' => '',
        'due_at' => '',
        'paid_at' => '',
        'buyer_first_name' => '',
        'buyer_last_name' => '',
        'buyer_company' => '',
        'buyer_company_vat' => '',
        'buyer_company_number' => '',
        'buyer_address' => '',
        'buyer_city' => '',
        'buyer_state' => '',
        'buyer_country' => '',
        'buyer_phone' => '',
        'buyer_email' => '',
        'buyer_zip' => '',
        'seller_company' => '',
        'seller_address' => '',
        'seller_phone' => '',
        'seller_email' => '',
        'seller_company_vat' => '',
        'seller_company_number' => '',
        'approved' => '',
        'items' => [0 => []],
        'new_item' => ['title' => 'new Item'],
    ];

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('addNew')
        ->atLeast()->once();
    $itemInvoiceServiceMock->shouldReceive('update')
        ->atLeast()->once();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('transaction')->andReturnUsing(static fn (callable $work): mixed => $work());
    $dbMock->shouldReceive('store')
        ->atLeast()->once();
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($invoiceItemModel);
    // QA r10 C-1, D-02: the new line changes the amount, so the service it bills is marked.
    $dbMock->shouldReceive('getAll')->andReturn([['type' => 'order', 'rel_id' => '4']]);
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER, name TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($dbal);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn(['id' => 1]);

    $serviceMock->setDi($di);

    $result = $serviceMock->updateInvoice($invoiceModel, $data);
    expect($result)->toBeTrue()
        ->and($dbal->fetchAllAssociative('SELECT client_order_id, name FROM client_order_meta'))->toBe([])
        ->and($invoiceModel->po_number)->toBe('PO-77');
});

test('removes an invoice', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 5;

    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    // The credit applied to it and its card charge tries go with it (they were left behind).
    $dbMock->shouldReceive('exec')->once()->with('DELETE FROM invoice_credit WHERE invoice_id = :id', ['id' => 5]);
    $dbMock->shouldReceive('exec')->once()->with('DELETE FROM invoice_card_charge WHERE invoice_id = :id', ['id' => 5]);
    $dbMock->shouldReceive('exec')
        ->atLeast()->once();
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $dbMock->shouldReceive('trash')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;

    $service->setDi($di);

    $result = $service->rmInvoice($invoiceModel);
    expect($result)->toBeTrue();
});

test('deletes invoice by admin', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('rmInvoice')
        ->once();

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    $di = container();
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $result = $serviceMock->deleteInvoiceByAdmin($invoiceModel);
    expect($result)->toBeTrue();
});

// A deleted client's subscription broke the Subscriptions list for all staff.
test('removing a client also removes the client\'s invoices and subscriptions', function (): void {
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 9;
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->status = 'active';
    $refused = new Model_Subscription();
    $refused->loadBean(new Tests\Helpers\DummyBean());
    $refused->status = 'active';
    $canceled = new Model_Subscription();
    $canceled->loadBean(new Tests\Helpers\DummyBean());
    $canceled->status = 'canceled';

    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('find')->with('Invoice', 'client_id = ?', [9])->andReturn([$invoice]);
    $db->shouldReceive('find')->with('Subscription', 'client_id = ?', [9])->andReturn([$subscription, $refused, $canceled]);
    // Active ones are cancelled at the gateway first; a refusal is logged and the row still goes.
    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('cancel')->once()->with($subscription);
    $subscriptionService->shouldReceive('cancel')->once()->with($refused)->andThrow(new ClientFence\InformationException('Cancel it in PayPal'));
    $subscriptionService->shouldReceive('cancel')->never()->with($canceled);
    $subscriptionService->shouldReceive('delete')->times(3);
    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $logger = Mockery::mock();
    $logger->shouldReceive('warning')->once();
    $di['logger'] = $logger;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('rmInvoice')->once()->with($invoice);
    $serviceMock->setDi($di);

    $serviceMock->rmByClient($client);
});

test('renews an invoice', function (): void {
    $service = new Service();
    $newId = 2;
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = $newId;

    $clientOrder = new Model_ClientOrder();
    $clientOrder->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('approveInvoice')
        ->once();
    $serviceMock->shouldReceive('generateForOrder')
        ->once()
        ->andReturn($invoiceModel);

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    $di = container();
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->renewInvoice($clientOrder, []);
    expect($result)->toBeInt()->toBe($newId);
});

test('a staff renewal right after a paid renewal of the order is refused', function (int $paidAgo, bool $refused): void {
    // QA r6 M-08: two staff Renew clicks (or staff and the client's Renew Now) charged one period twice.
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, paid_at TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id TEXT)');
    $dbal->insert('invoice', ['id' => 1, 'status' => 'paid', 'paid_at' => date('Y-m-d H:i:s', time() - $paidAgo)]);
    $dbal->insert('invoice_item', ['invoice_id' => 1, 'type' => 'order', 'rel_id' => '7']);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 2;

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('generateForOrder')->times($refused ? 0 : 1)->andReturn($invoice);
    $serviceMock->shouldReceive('approveInvoice')->times($refused ? 0 : 1);
    $serviceMock->shouldReceive('getBalanceDue', 'getFreeCredit')->andReturn(0.0);
    $events = Mockery::mock('ClientFence\EventManager');
    $events->shouldReceive('fire');
    $di = container();
    $di['dbal'] = $dbal;
    $di['events_manager'] = $events;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $refused
        ? expect(fn () => $serviceMock->renewInvoice($order, []))->toThrow(ClientFence\InformationException::class, 'renewed a moment ago')
        : expect($serviceMock->renewInvoice($order, []))->toBe(2);
})->with([
    'paid 20 seconds ago' => [20, true],
    'paid two hours ago' => [7200, false],
]);

test('processes batch pay with credits, leaving invoices staff kept off credit', function (array $skip, int $paid): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('findAllUnpaid')
        ->atLeast()->once()
        ->andReturn([['id' => 7]]);
    $serviceMock->shouldReceive('tryPayWithCredits')
        ->times($paid);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->times($paid)
        ->andReturn($invoiceModel);
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchFirstColumn')->once()->andReturn($skip);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbalMock;

    $serviceMock->setDi($di);
    $result = $serviceMock->doBatchPayWithCredits([]);
    expect($result)->toBeBool()->toBeTrue();
})->with([
    'paid from credit' => [[], 1],
    'staff chose not to apply credit' => [['7'], 0],
]);

test('a staff batch renewal leaves a lapsed or retired brand\'s order out and still renews the other selected orders', function (): void {
    $orders = [];
    foreach ([1, 2] as $id) {
        $orders[$id] = new Model_ClientOrder();
        $orders[$id]->loadBean(new Tests\Helpers\DummyBean());
        $orders[$id]->id = $id;
        $orders[$id]->client_id = 7;
    }
    $di = container();
    $di['dbal']->allows('fetchOne')->andReturn(false);
    $di['db']->allows('getExistingModelById')->andReturnUsing(fn (string $model, int $id): Model_ClientOrder => $orders[$id]);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('renewInvoice')->andReturnUsing(fn (Model_ClientOrder $order): int => $order->id === 1 ? throw new ClientFence\SiteUnavailableException('This site is not available.') : 50);
    $service->setDi($di);

    expect($service->batchRenewalInvoice([1, 2]))->toBe(['invoice_ids' => [50], 'skipped_order_ids' => [1]]);
});

test('a staff batch renewal skips a domain whose paid renewal waits for the registrar (CF-827)', function (?string $waits, array $result): void {
    $di = container();
    foreach ([1 => 'domain', 2 => 'domain', 3 => 'hosting'] as $id => $type) {
        $di['db']->shouldReceive('getExistingModelById')->with('ClientOrder', $id, 'Order not found')->andReturn(order([
            'id' => $id, 'client_id' => 7, 'currency' => 'USD', 'service_type' => $type, 'expires_at' => '2030-01-01 10:00:00',
        ]));
    }
    $di['dbal']->shouldReceive('fetchOne')->andReturn(false);
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('renewalWaitsUntil')->with(1)->once()->andReturn($waits);
    $orderService->shouldReceive('renewalWaitsUntil')->with(2)->once()->andReturn(null);
    $di['mod_service'] = $di->protect(moduleService(['order' => $orderService]));
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('renewTogether')->once()->with($waits === null ? [1, 2, 3] : [2, 3], $orderService, false, null)
        ->andReturnUsing(function (array $ids, OrderService $orderService, bool $dueOnly, ?int &$invoiceId): array {
            $invoiceId = 50;

            return [];
        });
    $service->shouldNotReceive('renewInvoice');
    $service->setDi($di);

    expect($service->batchRenewalInvoice([1, 2, 3]))->toBe($result);
})->with([
    'waits' => ['2029-12-04 00:00:00', ['invoice_ids' => [50], 'skipped_order_ids' => [1]]],
    'does not wait' => [null, ['invoice_ids' => [50], 'skipped_order_ids' => []]],
]);

test('groups selected renewals due on the same day, as WHMCS also with Separate Invoices on', function (string $second, array $invoiceIds): void {
    $di = container();
    foreach ([1 => '2030-01-01 10:00:00', 2 => $second] as $id => $expires) {
        $di['db']->shouldReceive('getExistingModelById')->with('ClientOrder', $id, 'Order not found')->andReturn(order([
            'id' => $id, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $expires,
        ]));
    }
    $di['dbal']->shouldReceive('fetchOne')->with('SELECT separate_invoices FROM client WHERE id = ?', [7])->never();
    $di['dbal']->shouldReceive('fetchOne')->andReturn(false);
    $orderService = Mockery::mock(OrderService::class);
    $di['mod_service'] = $di->protect(moduleService(['order' => $orderService]));
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $sameDay = count($invoiceIds) === 1;
    $service->shouldReceive('renewTogether')->times($sameDay ? 1 : 0)->with([1, 2], $orderService, false, null)
        ->andReturnUsing(function (array $ids, OrderService $orderService, bool $dueOnly, ?int &$invoiceId): array {
            $invoiceId = 50;

            return [];
        });
    $service->shouldReceive('renewInvoice')->times($sameDay ? 0 : 2)->andReturn(51, 52);
    $service->setDi($di);

    expect($service->batchRenewalInvoice([1, 2]))->toBe(['invoice_ids' => $invoiceIds, 'skipped_order_ids' => []]);
})->with([
    'same due date' => ['2030-01-01 18:00:00', [50]],
    'other due date' => ['2030-02-15 10:00:00', [51, 52]],
]);

test('pays invoice with credits', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tryPayWithCredits')
        ->atLeast()->once();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->payInvoiceWithCredits($invoiceModel);
    expect($result)->toBeBool()->toBeTrue();
});

test('reuses an unpaid renewal invoice without invoking the usage provider', function (): void {
    $service = new Service();
    $clientOrder = new Model_ClientOrder();
    $clientOrder->loadBean(new Tests\Helpers\DummyBean());
    $clientOrder->id = 21;

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->allows('transaction')->andReturnUsing(fn (callable $work): mixed => $work());
    $dbMock->shouldReceive('load')
        ->once()->with('Invoice', 2)
        ->andReturn($invoiceModel);

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal']->shouldReceive('fetchAssociative')->once()->with('SELECT * FROM client_order WHERE id = ?', [21])
        ->andReturn(['unpaid_invoice_id' => 2]);
    $di['request_cache'] = new ArrayObject(['module_hooks' => ['serviceexample' => ['usage' => true]]]);
    $di['mod_service'] = $di->protect(static fn (string $name) => throw new RuntimeException("Unexpected service: {$name}"));

    $service->setDi($di);
    $result = $service->generateForOrder($clientOrder);
    expect($result)->toBe($invoiceModel);
});

test('clears stale paid invoice reference when generating for order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $clientOrder = new Model_ClientOrder();
    $clientOrder->loadBean(new Tests\Helpers\DummyBean());
    $clientOrder->unpaid_invoice_id = 2;
    $clientOrder->price = 10;
    $clientOrder->quantity = 1;

    $paidInvoice = new Model_Invoice();
    $paidInvoice->loadBean(new Tests\Helpers\DummyBean());
    $paidInvoice->status = Model_Invoice::STATUS_PAID;

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());

    $newInvoice = new Model_Invoice();
    $newInvoice->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->allows('transaction')->andReturnUsing(fn (callable $work): mixed => $work());
    $dbMock->shouldReceive('load')
        ->with('Invoice', 2)
        ->once()
        ->andReturn($paidInvoice);
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturn($clientModel);
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($newInvoice);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('unsetUnpaidInvoice')
        ->with($clientOrder)
        ->once();

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->with($newInvoice, $clientOrder, Model_InvoiceItem::TASK_RENEW, 10, Mockery::type('array'))
        ->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(function (string $module, ?string $submodule = null) use ($orderServiceMock, $invoiceItemServiceMock): Mockery\MockInterface {
        if ($module === 'Order') {
            return $orderServiceMock;
        }

        if ($module === 'Invoice' && $submodule === 'InvoiceItem') {
            return $invoiceItemServiceMock;
        }

        throw new RuntimeException(sprintf('Unexpected mod_service request: module "%s", submodule "%s"', $module, (string) $submodule));
    });

    $serviceMock->setDi($di);

    $result = $serviceMock->generateForOrder($clientOrder);

    expect($result)->toBe($newInvoice);
});

test('generates invoice for order', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->price = 10;
    $orderModel->promo_recurring = true;

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->allows('transaction')->andReturnUsing(fn (callable $work): mixed => $work());
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturn($clientModel);
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoiceItemServiceMock);

    $serviceMock->setDi($di);
    $result = $serviceMock->generateForOrder($orderModel);
    expect($result)->toBeInstanceOf(Model_Invoice::class);
});

test('uses the order price and skips usage for activation or a provider without the hook', function (bool $activate): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 21;
    $orderModel->status = $activate ? Model_ClientOrder::STATUS_PENDING_SETUP : Model_ClientOrder::STATUS_ACTIVE;
    $orderModel->product_id = 5;
    $orderModel->currency = 'USD';
    $orderModel->price = 25;
    $orderModel->quantity = 1;

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $product = Mockery::mock(Product::class)->makePartial();
    $product->shouldReceive('getType')->andReturn('hosting');

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')
        ->with(5)
        ->times($activate ? 0 : 1)
        ->andReturn($product);
    $productService->shouldReceive('getProductRenewalLineConfig')
        ->never();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->allows('transaction')->andReturnUsing(fn (callable $work): mixed => $work());
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturn($clientModel);
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->with($invoiceModel, $orderModel, $activate ? Model_InvoiceItem::TASK_ACTIVATE : Model_InvoiceItem::TASK_RENEW, 25, ['price' => 25, 'quantity' => 1])
        ->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['request_cache'] = new ArrayObject(['site.providers' => [], 'module_hooks' => ['serviceexample' => $activate ? ['usage' => true] : ['client_pages' => []]]]);
    $di['dbal']->shouldReceive('fetchAssociative')->times($activate ? 1 : 0)->with('SELECT * FROM client_order WHERE id = ?', [21])
        ->andReturn(['unpaid_invoice_id' => null]);
    $provider = Mockery::mock();
    $provider->shouldNotReceive('bill_usage');
    $subscriptions = Mockery::mock(ServiceSubscription::class);
    $subscriptions->shouldNotReceive('hasGatewaySubscriptionForOrder');
    $di['mod_service'] = $di->protect(moduleService([
        'product' => $productService, 'invoice:invoiceitem' => $invoiceItemServiceMock,
        'invoice:subscription' => $subscriptions, 'serviceexample' => $provider,
    ]));

    $serviceMock->setDi($di);
    $result = $serviceMock->generateForOrder($orderModel);
    expect($result)->toBeInstanceOf(Model_Invoice::class);
})->with(['renewal without a usage hook' => [false], 'activation with a usage hook' => [true]]);

// ClientFence core patch: an unpaid first invoice can be reissued at its original setup price.
test('a replacement invoice carries only the cancelled first invoice setup lines of an unpaid, unprovisioned order', function (string $task, ?string $activatedAt, string $previousStatus, bool $copySetup): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, tax_adjust REAL)');
    $db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id TEXT, task TEXT, title TEXT, price REAL, quantity INTEGER, unit TEXT, taxed INTEGER)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, activated_at TEXT)');
    $db->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $db->executeStatement("INSERT INTO setting VALUES ('tax_enabled', '1'), ('tax_inclusive', '1')");
    $db->insert('client_order', ['id' => 7, 'activated_at' => $activatedAt]);
    foreach ([40 => 'canceled', 41 => $previousStatus, 42 => 'unpaid'] as $id => $status) {
        $db->insert('invoice', ['id' => $id, 'status' => $status]);
        $db->insert('invoice_item', ['invoice_id' => $id, 'type' => 'order', 'rel_id' => '7', 'task' => $id === 42 ? $task : 'activate', 'price' => 120, 'quantity' => 1, 'taxed' => 1]);
    }
    $setupLine = ['title' => 'Hosting setup', 'price' => 25.75, 'quantity' => 1, 'unit' => 'service', 'rel_id' => '7', 'taxed' => 1];
    $db->insert('invoice_item', ['invoice_id' => 40, 'type' => 'custom'] + $setupLine);
    $db->insert('invoice_item', ['invoice_id' => 40, 'type' => 'custom', 'rel_id' => '8'] + $setupLine);
    $di = container();
    $di['dbal'] = $db;
    $items = Mockery::mock(ServiceInvoiceItem::class);
    $items->allows('addNew')->andReturnUsing(fn (Model_Invoice $invoice, array $line): int => (int) $db->insert('invoice_item', ['invoice_id' => $invoice->id, 'type' => 'custom'] + $line));
    $di['mod_service'] = $di->protect(moduleService(['invoice:invoiceitem' => $items]));
    $service = new Service();
    $service->setDi($di);
    $invoice = Tests\Helpers\model(Model_Invoice::class, ['id' => 42, 'client_id' => 5, 'taxrate' => 20]);
    $order = Tests\Helpers\model(Model_ClientOrder::class, ['id' => 7]);

    (fn () => $this->finishRenewalInvoice($invoice, $order))->call($service);

    expect($db->fetchFirstColumn("SELECT price FROM invoice_item WHERE invoice_id = 42 AND type = 'custom'"))->toBe($copySetup ? [25.75] : []);
})->with([
    'cancelled even if issued again without the fee' => ['activate', null, 'canceled', true],
    'paid before setup' => ['activate', null, 'paid', false],
    'set up before' => ['activate', '2026-12-01 10:00:00', 'canceled', false],
    'renewal' => ['renew', null, 'canceled', false],
]);

test('a domain renewal is billed at the TLD price, or free while its hosting gives it free', function (bool $free, float $price, ?float $override = null): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('setInvoiceDefaults')->once();

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 20;
    $orderModel->status = Model_ClientOrder::STATUS_ACTIVE;
    $orderModel->product_id = 2;
    $orderModel->currency = 'EUR';
    $orderModel->price = 8;
    $orderModel->quantity = 1;
    $orderModel->config = json_encode(['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']);

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $product = (new Product())->setType(ProductService::DOMAIN);
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->once()->with(2)->andReturn($product);
    $productService->shouldReceive('inCurrency')->once()->with('EUR', null)->andReturnSelf();
    $productService->shouldReceive('getProductRenewalLineConfig')->once()->andReturn(['price' => 12.0, 'quantity' => 1]);
    $productService->shouldReceive('hasFreeDomainRenewal')->once()->with(20)->andReturn($free);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->shouldReceive('getRateByCode')->once()->with('EUR')->andReturn(2.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencies);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->allows('transaction')->andReturnUsing(fn (callable $work): mixed => $work());
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn($clientModel);
    $dbMock->shouldReceive('dispense')->atLeast()->once()->andReturn($invoiceModel);
    $dbMock->shouldReceive('store')->atLeast()->once();

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->with($invoiceModel, $orderModel, Model_InvoiceItem::TASK_RENEW, $price, Mockery::on(fn ($line): bool => $line['price'] === $price && $line['quantity'] === 1))
        ->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal']->shouldReceive('fetchOne')->with(Mockery::type('string'), [20, 'domain_renewal_price'])->once()->andReturn($override ?? false);
    $domainService = Mockery::mock(ClientFence\Mod\Servicedomain\Service::class);
    $domainService->shouldReceive('capRenewalTerm')->once()->with($orderModel)->andReturn(false);
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Product' => $productService,
        'Currency' => $currencyService,
        'servicedomain' => $domainService,
        default => $invoiceItemServiceMock,
    });

    $serviceMock->setDi($di);
    expect($serviceMock->generateForOrder($orderModel))->toBeInstanceOf(Model_Invoice::class);
})->with([
    'billed' => [false, 24.0],
    'fixed price already in euros' => [false, 19.5, 19.5],
    'free hosting benefit still applies' => [true, 0.0, 19.5],
    'free' => [true, 0.0],
]);

test('a renewal bills the usage of a module that declares "usage", as usage lines of the order; a failing module leaves it out, logged', function (?string $fail): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('setInvoiceDefaults')->once();

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 21;
    $orderModel->client_id = 5;
    $orderModel->status = Model_ClientOrder::STATUS_ACTIVE;
    $orderModel->service_type = 'example';
    $orderModel->product_id = 3;
    $orderModel->currency = 'EUR';
    $orderModel->price = 10;
    $orderModel->quantity = 1;

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = 77;

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->once()->with(3)->andReturn((new Product())->setType('example'));
    $clientService = Mockery::mock(ClientService::class);
    $clientService->shouldReceive('isClientTaxable')->times($fail === null ? 2 : 1)->with($clientModel)->andReturn(true);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->allows('transaction')->andReturnUsing(fn (callable $work): mixed => $work());
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn($clientModel);
    $dbMock->shouldReceive('dispense')->atLeast()->once()->andReturn($invoiceModel);
    $dbMock->shouldReceive('store')->atLeast()->once();

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')->once();
    $added = [];
    $invoiceItemServiceMock->shouldReceive('addNew')->andReturnUsing(function (Model_Invoice $invoice, array $data) use (&$added): int {
        $added[] = $data;

        return count($added);
    });
    $module = new class($fail, $serviceMock) {
        /** @var list<int> */
        public array $lines = [];

        public function __construct(private readonly ?string $fail, private readonly Service $invoices)
        {
        }

        public function bill_usage(Model_Invoice $invoice, Model_ClientOrder $order): void
        {
            $this->lines[] = $this->invoices->addUsageLine($invoice, $order, 'Usage: 2.5 units', 1.25);
            if ($this->fail !== null) {
                throw str_starts_with($this->fail, 'Division') ? new DivisionByZeroError($this->fail) : new RuntimeException($this->fail);
            }
            $this->lines[] = $this->invoices->addUsageLine($invoice, $order, 'Usage: 10 units', 3.0);
        }
    };

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    // The switched-on modules' hooks, as read from their manifests.
    $di['request_cache'] = new ArrayObject(['module_hooks' => ['serviceexample' => ['usage' => true]]]);
    $subscriptions = Mockery::mock(ServiceSubscription::class);
    $subscriptions->shouldReceive('hasGatewaySubscriptionForOrder')->once()->with($orderModel)->andReturn(false);
    // All or nothing: the line added before the failure is removed (the invoice had no line above 0 before the module).
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchAssociative')->once()->with('SELECT * FROM client_order WHERE id = ?', [21])
        ->andReturn(['unpaid_invoice_id' => null, 'client_id' => $orderModel->client_id]);
    $dbal->shouldReceive('executeStatement')->times($fail === null ? 0 : 1)->with("DELETE FROM invoice_item WHERE invoice_id = ? AND rel_id = ? AND unit = 'usage' AND id > ?", [77, '21', 0]);
    $dbal->shouldIgnoreMissing();
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn (string $module_name, string $sub = '') => match ($module_name . $sub) {
        'Product' => $productService,
        'client' => $clientService,
        'serviceexample' => $module,
        'InvoiceSubscription' => $subscriptions,
        default => $invoiceItemServiceMock,
    });

    $serviceMock->setDi($di);
    expect($serviceMock->generateForOrder($orderModel))->toBe($invoiceModel)
        ->and($added)->toBe($fail === null ? [
            ['title' => 'Usage: 2.5 units', 'price' => 1.25, 'unit' => 'usage', 'rel_id' => 21, 'taxed' => true],
            ['title' => 'Usage: 10 units', 'price' => 3.0, 'unit' => 'usage', 'rel_id' => 21, 'taxed' => true],
        ] : [['title' => 'Usage: 2.5 units', 'price' => 1.25, 'unit' => 'usage', 'rel_id' => 21, 'taxed' => true]])
        ->and($module->lines)->toBe($fail === null ? [1, 2] : [1])
        ->and(array_column($di['logger']->calls, 'method'))->toBe($fail === null ? [] : ['warning'])
        ->and($fail === null ? '' : $di['logger']->calls[0]['params'][0])->toBe($fail === null ? '' : "The usage of order #21 from module serviceexample was not added to invoice #77: {$fail}");
})->with([
    'billed' => [null],
    'module fails' => ['panel down'],
    'module has a PHP error' => ['Division by zero'],
]);

test('renewal usage uses the order refreshed under lock and the observed part of its ending period', function (string $period, ?string $expiry, ?string $start, ?string $end, ?string $activatedAt = null, int $prorataDay = 0, bool $stored = false): void {
    $di = container();
    $di['request_cache'] = new ArrayObject(['site.providers' => [], 'module_hooks' => ['serviceexample' => ['usage' => true]]]);

    $order = new Model_ClientOrder();
    $bean = new Tests\Helpers\DummyBean();
    $bean->importRow([
        'id' => 21, 'client_id' => 5, 'product_id' => 3, 'status' => Model_ClientOrder::STATUS_ACTIVE,
        'price' => 10, 'quantity' => 1, 'currency' => 'EUR', 'title' => 'Stored title', 'period' => '1Y',
        'expires_at' => '2023-01-01 12:00:00', 'activated_at' => null, 'config' => null, 'unpaid_invoice_id' => null,
    ]);
    $order->loadBean($bean);
    $order->title = 'Edited title';
    if ($stored) {
        // Saved since it was loaded: RedBean keeps the load-time history but nothing is unsaved.
        $order->price = 20;
        $bean->setMeta('changed', false);
    }
    $current = array_replace($bean->getProperties(), [
        'title' => 'Stored title', 'price' => 25, 'period' => $period, 'expires_at' => $expiry,
        'activated_at' => $activatedAt, 'config' => json_encode(['prorata_day' => $prorataDay]),
    ]);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $dbal->shouldReceive('fetchOne')->once()->with('SELECT GET_LOCK(?, ?)', [ClientFence\Tools::lockName($dbal, 'fb:renewal:order:21'), 10])->ordered()->andReturn(1);
    $dbal->shouldReceive('fetchAssociative')->once()->with('SELECT * FROM client_order WHERE id = ?', [21])->ordered()->andReturn($current);
    $dbal->shouldReceive('fetchOne')->once()->with('SELECT COALESCE(MAX(id), 0) FROM invoice_item WHERE invoice_id = ?', [77])->ordered()->andReturn(0);
    $dbal->shouldReceive('fetchOne')->once()->with('SELECT RELEASE_LOCK(?)', [ClientFence\Tools::lockName($dbal, 'fb:renewal:order:21')])->ordered()->andReturn(1);
    $di['dbal'] = $dbal;

    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 77;
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $di['db']->shouldReceive('getExistingModelById')->with('Client', 5, 'Client not found')->andReturn($client);
    $di['db']->shouldReceive('dispense')->with('Invoice')->andReturn($invoice);
    $items = Mockery::mock(ServiceInvoiceItem::class);
    $orderService = new OrderService();
    $orderService->setDi($di);
    $items->shouldReceive('generateFromOrder')->once()->with($invoice, $order, Model_InvoiceItem::TASK_RENEW, 25, ['price' => 25, 'quantity' => 1])
        ->andReturnUsing(fn () => $orderService->setUnpaidInvoice($order, $invoice));
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->with(3)->andReturn((new Product())->setType('example'));
    $subscriptions = Mockery::mock(ServiceSubscription::class);
    $subscriptions->shouldReceive('hasGatewaySubscriptionForOrder')->once()->with($order)->andReturn(false);
    $context = null;
    $provider = Mockery::mock();
    $provider->shouldReceive('bill_usage')->once()->with($invoice, $order, Mockery::type('array'))
        ->andReturnUsing(function (Model_Invoice $invoice, Model_ClientOrder $order, array $snapshot) use (&$context): void {
            $context = $snapshot;
        });
    $di['mod_service'] = $di->protect(moduleService([
        'order' => $orderService, 'product' => $productService, 'invoice:invoiceitem' => $items,
        'invoice:subscription' => $subscriptions, 'serviceexample' => $provider,
    ]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('setInvoiceDefaults')->once();
    $service->setDi($di);

    $before = time();
    expect($service->generateForOrder($order, 2))->toBe($invoice)
        ->and($order->title)->toBe($stored ? 'Stored title' : 'Edited title')
        ->and($order->unpaid_invoice_id)->toBe(77);
    $after = time();
    $nominalEnd = $end === null ? null : strtotime($end);
    expect($context)->toMatchArray([
        'period' => strtoupper(ltrim($period, '0')),
        'period_start' => $start === null ? null : strtotime($start),
        'period_end' => $nominalEnd,
    ])->and($context['observed_cutoff'])->toBeGreaterThanOrEqual(min($before, $nominalEnd ?? $before))
        ->toBeLessThanOrEqual(min($after, $nominalEnd ?? $after));
})->with([
    'early monthly invoice leaves the tail' => [
        '1M', date('Y-m-01 00:00:00', strtotime('first day of next month')), date('Y-m-01 00:00:00'),
        date('Y-m-01 00:00:00', strtotime('first day of next month')),
    ],
    'overdue weekly invoice stops at expiry' => ['02w', '2024-06-21 12:00:00', '2024-06-07 12:00:00', '2024-06-21 12:00:00'],
    'prorata through a short month' => ['1M', '2024-02-29 12:00:00', '2024-01-31 12:00:00', '2024-02-29 12:00:00', '2024-01-15 12:00:00', 31],
    'first prorata period starts at activation' => ['1M', '2024-02-15 12:00:00', '2024-02-01 12:00:00', '2024-02-15 12:00:00', '2024-02-01 12:00:00', 15],
    'inverted period leaves only the known end' => ['1M', '2024-02-15 12:00:00', null, '2024-02-15 12:00:00', '2024-02-16 12:00:00'],
    'invalid expiry leaves no nominal bounds' => ['1M', '2024-02-31 12:00:00', null, null],
    'a model stored since loading takes the current row' => ['1M', '2024-02-15 12:00:00', '2024-01-15 12:00:00', '2024-02-15 12:00:00', null, 0, true],
]);

test('renewal with usage refuses an order moved to another client while it waited for the lock', function (): void {
    $di = container();
    $di['request_cache'] = new ArrayObject(['site.providers' => [], 'module_hooks' => ['serviceexample' => ['usage' => true]]]);
    $order = new Model_ClientOrder();
    $bean = new Tests\Helpers\DummyBean();
    $bean->importRow(['id' => 21, 'client_id' => 5, 'unpaid_invoice_id' => null]);
    $order->loadBean($bean);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $dbal->shouldReceive('fetchOne')->once()->with('SELECT GET_LOCK(?, ?)', [ClientFence\Tools::lockName($dbal, 'fb:renewal:order:21'), 10])->andReturn(1);
    $dbal->shouldReceive('fetchAssociative')->once()->with('SELECT * FROM client_order WHERE id = ?', [21])
        ->andReturn(['id' => 21, 'client_id' => 6, 'unpaid_invoice_id' => null]);
    $dbal->shouldReceive('fetchOne')->once()->with('SELECT RELEASE_LOCK(?)', [ClientFence\Tools::lockName($dbal, 'fb:renewal:order:21')])->andReturn(1);
    $di['dbal'] = $dbal;
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->generateForOrder($order))->toThrow(ClientFence\InformationException::class, 'Order not found')
        ->and($order->client_id)->toBe(5);
});

test('every switched-on module that declares usage bills it in name order; a failing one loses only its own lines; a subscription-paid order gets none', function (bool $subscription): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id INTEGER, rel_id TEXT, unit TEXT, title TEXT)');
    $dbal->insert('invoice_item', ['invoice_id' => 77, 'rel_id' => '21', 'unit' => null, 'title' => 'Renewal']);
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 21;
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 77;
    // Each module adds a usage line of the order (as addUsageLine() does), then fails or adds a second one.
    $module = static fn (string $id, bool $fail): object => new class($dbal, $id, $fail) {
        public int $calls = 0;

        public function __construct(private readonly Doctrine\DBAL\Connection $dbal, private readonly string $id, private readonly bool $fail)
        {
        }

        public function bill_usage(Model_Invoice $invoice, Model_ClientOrder $order): void
        {
            ++$this->calls;
            $line = ['invoice_id' => (int) $invoice->id, 'rel_id' => (string) $order->id, 'unit' => 'usage'];
            $this->dbal->insert('invoice_item', $line + ['title' => "{$this->id} 1"]);
            if ($this->fail) {
                throw new RuntimeException('Meter offline');
            }
            $this->dbal->insert('invoice_item', $line + ['title' => "{$this->id} 2"]);
        }
    };
    $modules = ['alpha' => $module('alpha', false), 'beta' => $module('beta', true), 'gamma' => $module('gamma', false), 'zeta' => $module('zeta', false)];
    $subscriptions = Mockery::mock(ServiceSubscription::class);
    $subscriptions->shouldReceive('hasGatewaySubscriptionForOrder')->once()->with($order)->andReturn($subscription);
    // "zeta" is switched off.
    $extensions = new class {
        public function isExtensionActive(string $type, string $id): bool
        {
            return $id !== 'zeta';
        }
    };
    $di = container();
    $di['dbal'] = $dbal;
    $di['logger'] = new Tests\Helpers\TestLogger();
    // Manifests on disk, not in name order; "other" does not declare usage as true.
    $di['request_cache'] = new ArrayObject(['module_manifests' => array_fill_keys(['gamma', 'zeta', 'beta', 'alpha'], ['usage' => true]) + ['other' => ['usage' => 'yes']]]);
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => match ($name) {
        'Invoice' => $subscriptions,
        'extension' => $extensions,
        default => $modules[$name],
    });
    $service = new Service();
    $service->setDi($di);

    (new ReflectionMethod($service, 'addUsageLines'))->invoke($service, $invoice, $order, '');

    expect($dbal->fetchFirstColumn('SELECT title FROM invoice_item ORDER BY id'))->toBe($subscription ? ['Renewal'] : ['Renewal', 'alpha 1', 'alpha 2', 'gamma 1', 'gamma 2'])
        ->and(array_map(static fn (object $m): int => $m->calls, $modules))->toBe($subscription ? ['alpha' => 0, 'beta' => 0, 'gamma' => 0, 'zeta' => 0] : ['alpha' => 1, 'beta' => 1, 'gamma' => 1, 'zeta' => 0])
        ->and(array_map(static fn (array $c): string => $c['params'][0], $di['logger']->calls))->toBe($subscription ? [] : ['The usage of order #21 from module beta was not added to invoice #77: Meter offline']);
})->with(['billed' => [false], 'paid by a gateway subscription' => [true]]);

// The client's domain page shows what the renewal invoice will bill (WHMCS Recurring Amount), without storing anything.
test('domainRenewal gives the next renewal of an active domain: 9 years at most, less the recurring promotion', function (string $period, int $years, float $price, float $discount, float $auto, bool $free, float $amount, bool $exemptInclusive = false, float $clientRate = 0.0, ?float $override = null): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 20;
    $order->client_id = 5;
    $order->status = Model_ClientOrder::STATUS_ACTIVE;
    $order->product_id = 2;
    $order->currency = 'EUR';
    $order->period = $period;
    $order->config = json_encode(['action' => 'register', 'register_tld' => '.com', 'period' => $period]);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->with(2)->andReturn((new Product())->setType(ProductService::DOMAIN));
    $productService->shouldReceive('inCurrency')->with('EUR', null)->andReturnSelf();
    $productService->shouldReceive('getProductRenewalLineConfig')->once()
        ->with(Mockery::any(), Mockery::on(fn (array $config): bool => $config['period'] === "{$years}Y"))->andReturn(['price' => $price, 'quantity' => $years]);
    $productService->shouldReceive('hasFreeDomainRenewal')->with(20)->andReturn($free);
    $productService->shouldReceive('getRenewalPromoAdjustment')->times($override === null ? 1 : 0)->andReturn($discount > 0 ? ['discount_amount' => $discount] : null);
    $client = new Model_Client();
    $productService->shouldReceive('getAutoRenewalPromoAdjustment')->times($override !== null || $discount > 0 ? 0 : 1)
        ->with($order, $client, Mockery::any(), (float) $years, true)->andReturn($auto > 0 ? ['discount_amount' => $auto] : null);
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->with('Client', 5)->andReturn($client);
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $dbal->executeStatement('CREATE TABLE client_order_meta (client_order_id INTEGER, name TEXT, value TEXT)');
    if ($override !== null) {
        $dbal->insert('client_order_meta', ['client_order_id' => 20, 'name' => 'domain_renewal_price', 'value' => $override]);
    }
    if ($exemptInclusive) {
        $dbal->insert('setting', ['param' => 'tax_enabled', 'value' => '1']);
        $dbal->insert('setting', ['param' => 'tax_inclusive', 'value' => '1']);
    }
    // Exempt from tax (unless $clientRate), in a place with 20%: a price that includes tax loses it.
    $taxService = Mockery::mock(ServiceTax::class);
    $taxService->shouldReceive('getTaxRateForClient')->andReturn($clientRate);
    $taxService->shouldReceive('getLocationTaxRate')->andReturn(20);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->shouldReceive('getRateByCode')->with('EUR')->andReturn(2.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencies);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Product' => $productService,
        'Currency' => $currencyService,
        'Invoice' => $taxService,
    });
    $di['db'] = $db;
    $di['dbal'] = $dbal;
    $service = new Service();
    $service->setDi($di);

    expect($service->domainRenewal($order))->toBe(['amount' => $amount, 'years' => $years, 'free' => $free])
        ->and($order->period)->toBe($period);
})->with([
    'a year' => ['1Y', 1, 7.0, 0.0, 0.0, false, 14.0],
    'two years at the override plus tax, no promotions' => ['2Y', 2, 7.0, 5.5, 1.0, false, 33.0, false, 10.0, 15.0],
    'zero override' => ['1Y', 1, 7.0, 0.0, 1.0, false, 0.0, false, 0.0, 0.0],
    'two years less a promotion' => ['2Y', 2, 7.0, 5.5, 0.0, false, 22.5],
    'less the client\'s automatic promotion' => ['1Y', 1, 7.0, 0.0, 1.404, false, 12.6],
    'rounded per year as the invoice line' => ['2Y', 2, 5.997, 0.0, 0.0, false, 23.98],
    '10 years renews as 9' => ['10Y', 9, 7.0, 0.0, 0.0, false, 126.0],
    'free with its hosting' => ['1Y', 1, 7.0, 0.0, 0.0, true, 0.0],
    'a price with tax in it, for a client exempt from tax' => ['1Y', 1, 7.0, 0.0, 0.0, false, 11.67, true],
    'a price without tax, for a taxed client: the invoice\'s 10% on the total after the promotion' => ['1Y', 1, 7.0, 0.0, 1.404, false, 13.86, false, 10.0],
]);

test('domainRenewal is null for a domain cancelled at the end of its period', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 20;
    $order->status = Model_ClientOrder::STATUS_ACTIVE;
    $order->product_id = 2;
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE client_order_meta (client_order_id INTEGER, name TEXT, value TEXT)');
    $dbal->insert('client_order_meta', ['client_order_id' => 20, 'name' => OrderService::META_CANCEL_AT_PERIOD_END, 'value' => '1']);
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->with(2)->andReturn((new Product())->setType(ProductService::DOMAIN));
    $productService->shouldReceive('getProductRenewalLineConfig')->never();
    $di = container();
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $productService);
    $service = new Service();
    $service->setDi($di);

    expect($service->domainRenewal($order))->toBeNull();
});

test('domainRenewal is null when the renewal has no price', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 20;
    $order->status = Model_ClientOrder::STATUS_ACTIVE;
    $order->product_id = 2;
    $order->currency = 'EUR';
    $order->period = '1Y';
    $order->config = json_encode(['action' => 'register', 'register_tld' => '.zz', 'period' => '1Y']);
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->with(2)->andReturn((new Product())->setType(ProductService::DOMAIN));
    $productService->shouldReceive('inCurrency')->with('EUR', null)->andReturnSelf();
    $productService->shouldReceive('getProductRenewalLineConfig')->once()->andThrow(new ClientFence\Exception('Unknown TLD. Could not determine registration price'));
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->shouldReceive('getRateByCode')->with('EUR')->andReturn(1.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencies);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Product' => $productService,
        'Currency' => $currencyService,
    });
    $service = new Service();
    $service->setDi($di);

    expect($service->domainRenewal($order))->toBeNull()->and($order->period)->toBe('1Y');
});

test('domainRenewal is null for an order that is not an active domain', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->product_id = 2;
    $order->status = Model_ClientOrder::STATUS_PENDING_SETUP;
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->never();
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $productService);
    $service = new Service();
    $service->setDi($di);

    expect($service->domainRenewal($order))->toBeNull();
});

test('generates invoice for zero amount order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->price = 0;
    $orderModel->quantity = 1;
    $orderModel->currency = 'USD';

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->allows('transaction')->andReturnUsing(fn (callable $work): mixed => $work());
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturn($clientModel);
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoiceItemServiceMock);

    $serviceMock->setDi($di);
    $result = $serviceMock->generateForOrder($orderModel);
    expect($result)->toBeInstanceOf(Model_Invoice::class);
});

test('throws exception when generating invoice for negative amount order', function (): void {
    $service = new Service();
    $clientOrder = new Model_ClientOrder();
    $clientOrder->loadBean(new Tests\Helpers\DummyBean());
    $clientOrder->price = -1;
    $clientOrder->quantity = 1;
    $service->setDi(container());

    expect(fn () => $service->generateForOrder($clientOrder))
        ->toThrow(ClientFence\Exception::class, 'Invoices are not generated for negative amount orders.');
});

test('returns true when no expiring orders found', function (): void {
    $service = new Service();
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);

    $service->setDi($di);
    $result = $service->generateInvoicesForExpiringOrders();
    expect($result)->toBeBool()->toBeTrue();
});

test('generates invoices for expiring orders', function (): void {
    $service = new Service();
    $clientOrder = new Model_ClientOrder();
    $clientOrder->loadBean(new Tests\Helpers\DummyBean());

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $newId = 4;
    $invoiceModel->id = $newId;

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('approveInvoice')
        ->once();
    $serviceMock->shouldReceive('generateForOrder')
        ->once()
        ->andReturn($invoiceModel);
    $serviceMock->shouldReceive('getBalanceDue', 'getFreeCredit')->andReturn(0.0);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')
        ->once()->with([])
        ->andReturn([['id' => 1]]);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')
        ->once()->with(['id' => 1])
        ->andReturn([['id' => 1]]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturn($clientOrder);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db'] = $dbMock;

    $serviceMock->setDi($di);
    $result = $serviceMock->generateInvoicesForExpiringOrders();
    expect($result)->toBeBool()->toBeTrue();
});

test('does not invoice or charge an order renewed since the expiring-order selection', function (): void {
    $locked = $recheckedUnderLock = false;
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $connection->shouldReceive('getDatabase')->andReturn('clientfence');
    $connection->shouldReceive('fetchOne')->once()->with('SELECT GET_LOCK(?, ?)', [ClientFence\Tools::lockName($connection, 'fb:renewal:order:1'), 10])
        ->andReturnUsing(function () use (&$locked): int {
            $locked = true;

            return 1;
        });
    $connection->shouldReceive('fetchOne')->once()->with('SELECT RELEASE_LOCK(?)', [ClientFence\Tools::lockName($connection, 'fb:renewal:order:1')])
        ->andReturnUsing(function () use (&$locked): int {
            $locked = false;

            return 1;
        });
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->once()->with([])->andReturn([['id' => 1]]);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->once()->with(['id' => 1])
        ->andReturnUsing(function () use (&$locked, &$recheckedUnderLock): array {
            $recheckedUnderLock = $locked;

            return [];
        });

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 1;
    $order->expires_at = date('Y-m-d H:i:s', strtotime('+1 month'));
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 4;
    $di = container();
    $di['dbal'] = $connection;
    $di['mod_service'] = $di->protect(fn (string $name): OrderService => $orderService);
    $di['db']->shouldReceive('getExistingModelById')->andReturn($order);

    $actions = [];
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('generateForOrder')->andReturnUsing(function () use (&$actions, $invoice): Model_Invoice {
        $actions[] = 'generate';

        return $invoice;
    });
    $service->shouldReceive('approveInvoice')->andReturnUsing(function () use (&$actions): bool {
        $actions[] = 'approve';

        return true;
    });
    $service->setDi($di);

    expect($service->generateInvoicesForExpiringOrders())->toBeTrue()
        ->and($recheckedUnderLock)->toBeTrue()
        ->and($actions)->toBe([])
        ->and($locked)->toBeFalse();
});

test('groups renewals with a separate usage snapshot for each order and invoices a subscribed order separately', function (): void {
    $orderService = Mockery::mock(OrderService::class)->makePartial();
    $due = date('Y-m-d', strtotime('+5 days'));
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->with([])->andReturn([
        ['id' => 1, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 10:00:00'],
        ['id' => 2, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 18:00:00'],
        ['id' => 3, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 12:00:00'],
    ]);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->andReturnUsing(fn (array $f): array => [['id' => $f['id']]]);
    $orders = [];
    foreach ([1 => ['1W', '10:00:00'], 2 => ['3M', '18:00:00'], 3 => ['1M', '12:00:00']] as $id => [$period, $hour]) {
        $orders[$id] = new Model_ClientOrder();
        $orders[$id]->loadBean(new Tests\Helpers\DummyBean());
        $orders[$id]->id = $id;
        $orders[$id]->client_id = 7;
        $orders[$id]->currency = 'USD';
        $orders[$id]->status = Model_ClientOrder::STATUS_ACTIVE;
        $orders[$id]->product_id = 5;
        $orders[$id]->period = $period;
        $orders[$id]->expires_at = $due . ' ' . $hour;
    }
    $subscriptions = Mockery::mock(ServiceSubscription::class);
    $subscriptions->shouldReceive('hasGatewaySubscriptionForOrder')->andReturnUsing(fn (Model_ClientOrder $o): bool => $o->id === 3);
    $di = container();
    $di['request_cache'] = new ArrayObject(['site.providers' => [], 'module_hooks' => ['serviceexample' => ['usage' => true]]]);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db']->shouldReceive('getExistingModelById')->with('ClientOrder', Mockery::type('int'))->andReturnUsing(fn (string $type, int $id): Model_ClientOrder => $orders[$id]);
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 7;
    $di['db']->shouldReceive('getExistingModelById')->with('Client', 7, 'Client not found')->andReturn($client);
    $di['db']->shouldReceive('load')->andReturnNull();
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $dbal->shouldReceive('fetchOne')->andReturn(false);
    $di['dbal'] = $dbal;
    $orderService->setDi($di);

    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 40;
    $di['db']->shouldReceive('dispense')->once()->with('Invoice')->andReturn($invoice);
    $products = Mockery::mock(ProductService::class);
    $products->shouldReceive('findProductById')->with(5)->andReturn((new Product())->setType('example'));
    $items = Mockery::mock(ServiceInvoiceItem::class);
    $items->shouldReceive('generateFromOrder')->twice()->with($invoice, Mockery::type(Model_ClientOrder::class), Model_InvoiceItem::TASK_RENEW, Mockery::any(), Mockery::type('array'));
    $snapshots = [];
    $provider = Mockery::mock();
    $provider->shouldReceive('bill_usage')->twice()->with($invoice, Mockery::type(Model_ClientOrder::class), Mockery::type('array'))
        ->andReturnUsing(function (Model_Invoice $invoice, Model_ClientOrder $order, array $context) use (&$snapshots): void {
            $snapshots[$order->id] = [$context['period'], $context['period_end']];
        });
    $di['mod_service'] = $di->protect(moduleService([
        'order' => $orderService, 'product' => $products, 'invoice:invoiceitem' => $items,
        'invoice:subscription' => $subscriptions, 'serviceexample' => $provider,
    ]));
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('setInvoiceDefaults')->once();
    $service->shouldReceive('finishRenewalInvoice')->once()->with($invoice, $orders[1]);
    $service->shouldReceive('generateForOrder')->once()->with($orders[3])->andReturn($invoice);
    $service->shouldReceive('approveInvoice')->twice();
    $service->setDi($di);

    expect($service->generateInvoicesForExpiringOrders())->toBeTrue()
        ->and($snapshots)->toBe([1 => ['1W', strtotime($due . ' 10:00:00')], 2 => ['3M', strtotime($due . ' 18:00:00')]]);
});

test('renews each order of a client with Separate Invoices on its own invoice', function (): void {
    $orderService = Mockery::mock(OrderService::class);
    $due = date('Y-m-d', strtotime('+5 days'));
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->with([])->andReturn([
        ['id' => 1, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 10:00:00'],
        ['id' => 2, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 18:00:00'],
    ]);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->andReturnUsing(fn (array $f): array => [['id' => $f['id']]]);
    $di = container();
    $di['mod_service'] = $di->protect(fn (): object => $orderService);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db']->shouldReceive('getExistingModelById')->andReturnUsing(function (string $type, int $id): Model_ClientOrder {
        $order = new Model_ClientOrder();
        $order->loadBean(new Tests\Helpers\DummyBean());
        $order->id = $id;

        return $order;
    });
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $dbal->shouldReceive('fetchOne')->once()->with('SELECT separate_invoices FROM client WHERE id = ?', [7])->andReturn(1);
    $di['dbal'] = $dbal;
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $renewed = [];
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('renewTogether')->never();
    $service->shouldReceive('generateForOrder')->twice()->andReturnUsing(function (Model_ClientOrder $o) use (&$renewed, $invoice): Model_Invoice {
        $renewed[] = $o->id;

        return $invoice;
    });
    $service->shouldReceive('applyPartCreditToRenewal');
    $service->shouldReceive('approveInvoice')->twice();
    $service->setDi($di);

    expect($service->generateInvoicesForExpiringOrders())->toBeTrue()
        ->and($renewed)->toBe([1, 2]);
});

test('renews services with different payment methods on separate invoices, as WHMCS; one left out renews with the client\'s choice', function (): void {
    $orderService = Mockery::mock(OrderService::class);
    $due = date('Y-m-d', strtotime('+5 days'));
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->with([])->andReturn([
        ['id' => 1, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 10:00:00', 'gateway_id' => 1],
        ['id' => 2, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 11:00:00', 'gateway_id' => 2],
        ['id' => 3, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 12:00:00', 'gateway_id' => 1],
        // Its gateway is disabled (renewalGatewayId() leaves it out): it renews with #5, on the client's choice.
        ['id' => 4, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 13:00:00', 'gateway_id' => 9],
        ['id' => 5, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 14:00:00', 'gateway_id' => null],
    ]);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->andReturnUsing(fn (array $f): array => [['id' => $f['id']]]);
    $di = container();
    $di['mod_service'] = $di->protect(fn (): object => $orderService);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $model = function (string $type, int $id): Model_ClientOrder {
        $order = new Model_ClientOrder();
        $order->loadBean(new Tests\Helpers\DummyBean());
        $order->id = $id;

        return $order;
    };
    $di['db']->shouldReceive('getExistingModelById')->andReturnUsing($model);
    $di['db']->shouldReceive('load')->with('ClientOrder', Mockery::any())->andReturnUsing($model);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $dbal->shouldReceive('fetchOne')->with('SELECT separate_invoices FROM client WHERE id = ?', [7])->andReturn(0);
    $di['dbal'] = $dbal;
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $alone = $together = [];
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('renewalGatewayId')->andReturnUsing(fn (Model_ClientOrder $o): ?int => [1 => 1, 2 => 2, 3 => 1, 4 => null][$o->id]);
    $service->shouldReceive('renewTogether')->twice()->andReturnUsing(function (array $ids) use (&$together): array {
        $together[] = $ids;

        return [];
    });
    $service->shouldReceive('generateForOrder')->once()->andReturnUsing(function (Model_ClientOrder $o) use (&$alone, $invoice): Model_Invoice {
        $alone[] = $o->id;

        return $invoice;
    });
    $service->shouldReceive('applyPartCreditToRenewal');
    $service->shouldReceive('approveInvoice')->once();
    $service->setDi($di);

    expect($service->generateInvoicesForExpiringOrders())->toBeTrue()
        ->and($together)->toBe([[1, 3], [4, 5]])
        ->and($alone)->toBe([2]);
});

// ClientFence: each renewal invoice is on its orders' site (ClientFence\Site::on()).
test('renews services of different sites on separate invoices; an order with no site of its own renews with its client\'s', function (): void {
    $orderService = Mockery::mock(OrderService::class);
    $due = date('Y-m-d', strtotime('+5 days'));
    // Client #7 is on site B; order #2 was made before the site module was switched on.
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->with([])->andReturn([
        ['id' => 1, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 10:00:00', 'site' => 'shop/b'],
        ['id' => 2, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 11:00:00', 'site' => null],
        ['id' => 3, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 12:00:00', 'site' => 'shop/c'],
        ['id' => 4, 'client_id' => 7, 'currency' => 'USD', 'expires_at' => $due . ' 13:00:00', 'site' => 'shop/c'],
    ]);
    $extension = Mockery::mock();
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $module): object => $module === 'extension' ? $extension : $orderService);
    $mod = Mockery::mock(ClientFence\Module::class);
    $mod->allows('hasManifest')->andReturn(true);
    $mod->allows('getManifest')->andReturn(['sites' => true]);
    $di['mod'] = $di->protect(fn (): object => $mod);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchOne')->with('SELECT separate_invoices FROM client WHERE id = ?', [7])->andReturn(0);
    $dbal->shouldReceive('fetchOne')->once()->with(Mockery::pattern('/FROM `client_order` r LEFT JOIN client c/'), [2])->andReturn('shop/b');
    $di['dbal'] = $dbal;
    $together = [];
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('renewTogether')->andReturnUsing(function (array $ids) use (&$together): array {
        $together[] = $ids;

        return [];
    });
    $service->shouldReceive('generateForOrder')->never();
    $service->setDi($di);

    expect($service->generateInvoicesForExpiringOrders())->toBeTrue()
        ->and($together)->toBe([[1, 2], [3, 4]]);
});

test('a renewal invoice preselects the service payment method while that gateway is enabled, takes its currency and one-time payments, and no gateway subscription pays it', function (bool $enabled, string $currency, bool $subscribed, ?int $expected, bool $single = true): void {
    $di = container();
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->id = 12;
    $gateway->enabled = (int) $enabled;
    $gateway->allow_single = (int) $single;
    $gateway->accepted_currencies = json_encode(['USD']);
    $di['db']->shouldReceive('load')->with('PayGateway', 12)->andReturn($gateway);
    $gateways = new ClientFence\Mod\Invoice\ServicePayGateway();
    $gateways->setDi($di);
    $subscriptions = Mockery::mock(ServiceSubscription::class)->shouldIgnoreMissing();
    $subscriptions->shouldReceive('hasGatewaySubscriptionForOrder')->andReturn($subscribed);
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $sub === 'PayGateway' ? $gateways : $subscriptions);
    $di['db']->shouldReceive('store')->times($expected === null ? 0 : 1);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('applyInclusiveTax');
    $service->setDi($di);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 33;
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->gateway_id = 12;
    $order->currency = $currency;

    (fn () => $this->finishRenewalInvoice($invoice, $order))->call($service);

    expect($invoice->gateway_id)->toBe($expected)
        // ClientFence: a renewal invoice is finished once, with the new invoice's event (ClientFence\Site).
        ->and($di['events_manager']->events)->toBe([['event' => 'onAfterNewInvoice', 'params' => ['id' => 33], 'isolated' => true]]);
})->with([
    'enabled' => [true, 'USD', false, 12],
    'disabled' => [false, 'USD', false, null],
    'not in the service currency' => [true, 'EUR', false, null],
    'paid by a gateway subscription' => [true, 'USD', true, null],
    'subscriptions only' => [true, 'USD', false, null, false],
]);

test('account credit alone pays without the gateway fee and removes its line; the invoice\'s own payment keeps it', function (bool $withoutFee, float $balance, float $paid, ?float $debit): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;
    // 100.00 and a 5.00 gateway fee line, untaxed.
    $fee = new Model_InvoiceItem();
    $fee->loadBean(new Tests\Helpers\DummyBean());
    $fee->price = 5.0;
    $fee->quantity = 1;
    $fee->taxed = 0;
    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->with($client)->andReturn($balance);
    $items = Mockery::mock(ClientFence\Mod\Invoice\ServiceInvoiceItem::class);
    $items->shouldReceive('remove')->times($withoutFee && $paid === 0.0 ? 1 : 0)->with($fee)->andReturnTrue();
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID);
    $dbalMock->shouldReceive('fetchOne')->with('SELECT status FROM invoice WHERE id = ?', [10])->andReturn(Model_Invoice::STATUS_UNPAID);
    $taken = new Model_ClientBalance();
    $taken->loadBean(new Tests\Helpers\DummyBean());
    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('load')->with('Client', 20)->andReturn($client);
    $db->shouldReceive('findOne')->with('InvoiceItem', Mockery::any(), [10, Model_InvoiceItem::TYPE_CUSTOM, ClientFence\Mod\Invoice\GatewayFees::TASK])->andReturn($fee);
    $db->shouldReceive('find')->andReturn([]);
    $db->shouldReceive('dispense')->times($debit === null ? 0 : 1)->with('ClientBalance')->andReturn($taken);
    $db->shouldReceive('store')->times($debit === null ? 0 : 1);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(105.0);
    $service->shouldReceive('getAmountPaid')->with($invoice)->andReturn($paid);
    $service->shouldReceive('markAsPaid')->times($debit === null ? 0 : 1)->andReturnTrue();
    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $sub === 'InvoiceItem' ? $items : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice, $withoutFee))->toBe($debit !== null)
        ->and($taken->amount)->toBe($debit);
})->with([
    // The credit batch, or approval with credit: 100.00 of credit pays it, the fee line goes.
    'credit only' => [true, 100.0, 0.0, -100.0],
    // A gateway payment of 105.00 recorded on the invoice pays it with its fee.
    'its own gateway payment' => [true, 105.0, 105.0, -105.0],
    // After a gateway payment that is still in the balance (adapters): the fee stays, 100.00 is not enough.
    'after a gateway payment' => [false, 100.0, 0.0, null],
]);

test('activates paid invoices in batch', function (): void {
    $service = new Service();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('executeTask')
        ->with($invoiceItemModel);
    $itemInvoiceServiceMock->shouldReceive('getAllNotExecutePaidItems')
        ->atLeast()->once()
        ->andReturn([[]]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturn($invoiceItemModel);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db'] = $dbMock;

    $service->setDi($di);
    $result = $service->doBatchPaidInvoiceActivation();
    expect($result)->toBeBool()->toBeTrue();
});

test('the cron leaves a paid renewal the registrar takes only later until its day (CF-827)', function (?string $until, int $runs): void {
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $items = Mockery::mock(ServiceInvoiceItem::class);
    $items->shouldReceive('getAllNotExecutePaidItems')->andReturn([['id' => 5, 'type' => 'order', 'task' => 'renew', 'rel_id' => '7']]);
    $items->shouldReceive('executeTask')->times($runs)->with($item);
    $orders = Mockery::mock();
    $orders->shouldReceive('renewalWaitsUntil')->once()->with(7)->andReturn($until);
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('getExistingModelById')->andReturn($item);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => $module === 'Order' ? $orders : $items);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db'] = $db;
    $service = new Service();
    $service->setDi($di);

    expect($service->doBatchPaidInvoiceActivation())->toBeTrue();
})->with(['waiting' => ['2099-01-01 00:00:00', 0], 'its day' => [null, 1]]);

test('handles exception during batch paid invoice activation', function (): void {
    $service = new Service();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('executeTask')
        ->with($invoiceItemModel)
        ->andThrow(new ClientFence\Exception('testing exception..'));
    $itemInvoiceServiceMock->shouldReceive('getAllNotExecutePaidItems')
        ->atLeast()->once()
        ->andReturn([[]]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturn($invoiceItemModel);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db'] = $dbMock;

    $service->setDi($di);
    $result = $service->doBatchPaidInvoiceActivation();
    expect($result)->toBeBool()->toBeTrue();
});

test('sends reminders in batch at most once per day', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('doBatchInvokeDueEvent')
        ->once()
        ->with(['once_per_day' => true])
        ->andReturnTrue();

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = $logger;

    $service->setDi($di);
    $result = $service->doBatchRemindersSend();
    expect($result)->toBeBool()->toBeTrue();
    expect($logger->calls)->toContain([
        'method' => 'info',
        'params' => ['Executed action to send invoice payment reminders.'],
    ]);
});

test('does not log reminder batch as executed when it is throttled', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('doBatchInvokeDueEvent')
        ->once()
        ->with(['once_per_day' => true])
        ->andReturnFalse();
    $service->shouldReceive('doBatchInvokePendingReminderEvents')
        ->once()
        ->andReturnFalse();

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->once()
        ->with(['event' => 'onBeforeAdminInvoiceSendReminders']);

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = $logger;

    $service->setDi($di);

    expect($service->doBatchRemindersSend())->toBeFalse()
        ->and($logger->calls)->toBeEmpty();
});

test('fires due events via the pending reminder fallback when the primary batch is throttled', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('doBatchInvokeDueEvent')
        ->once()
        ->with(['once_per_day' => true])
        ->andReturnFalse();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('7');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('5');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->twice()
        ->andReturn([['id' => 2, 'days_left' => 7]], []);

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->once()
        ->with(['event' => 'onBeforeAdminInvoiceSendReminders']);
    $eventManagerMock->shouldReceive('fire')
        ->once()
        ->with(['event' => 'onEventBeforeInvoiceIsDue', 'params' => ['id' => 2, 'days_left' => 7, 'reminder_intervals' => [7]]]);

    $di = container();
    $di['db'] = $dbMock;
    $di['events_manager'] = $eventManagerMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    expect($service->doBatchRemindersSend())->toBeTrue();
});

test('guards the primary reminder batch throttle while the fallback still dispatches', function (): void {
    $lastInvocation = date('Y-m-d H:i:s');

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->times(3)
        ->with('invoice_overdue_invoked')
        ->andReturn(null, $lastInvocation, $lastInvocation);
    $systemService->shouldReceive('getParamValue')
        ->twice()
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('7');
    $systemService->shouldReceive('getParamValue')
        ->twice()
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('5');
    $systemService->shouldReceive('setParamValue')
        ->once()
        ->with('invoice_overdue_invoked', Mockery::type('string'));

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->times(4)
        ->andReturn([['id' => 1, 'days_left' => 7]], [], [], []);

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->twice()
        ->with(['event' => 'onBeforeAdminInvoiceSendReminders']);
    $eventManagerMock->shouldReceive('fire')
        ->once()
        ->with(['event' => 'onEventBeforeInvoiceIsDue', 'params' => ['id' => 1, 'days_left' => 7, 'reminder_intervals' => [7]]]);

    $di = container();
    $di['db'] = $dbMock;
    $di['events_manager'] = $eventManagerMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service = new Service();
    $service->setDi($di);

    // Primary batch runs, then is throttled on the direct call, then the fallback still
    // dispatches due events (broadly, for any listener) even though the primary is throttled.
    expect($service->doBatchRemindersSend())->toBeTrue()
        ->and($service->doBatchInvokeDueEvent([]))->toBeFalse()
        ->and($service->doBatchRemindersSend())->toBeTrue();
});

test('invokes due event in batch', function (): void {
    $service = new Service();
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_overdue_invoked')
        ->andReturn(null);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('14, 7, 1');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('5');
    $systemService->shouldReceive('setParamValue')
        ->atLeast()->once();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->atLeast()->once()
        ->andReturn([['id' => 1]]);

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['events_manager'] = $eventManagerMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $result = $service->doBatchInvokeDueEvent([]);
    expect($result)->toBeBool()->toBeTrue();
});

test('protects from sending reminders to paid invoices', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = Model_Invoice::STATUS_PAID;

    $result = $service->sendInvoiceReminder($invoiceModel);
    expect($result)->toBeBool()->toBeTrue();
});

test('parses invoice reminder intervals', function (): void {
    $service = new Service();

    expect($service->parseInvoiceReminderIntervals('14, 7 1,7, 0, no'))
        ->toBe([1, 7, 14]);
});

test('sends invoice reminder', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $result = $service->sendInvoiceReminder($invoiceModel);
    expect($result)->toBeBool()->toBeTrue();
});

test('counts invoices', function (): void {
    $service = new Service();
    $sqlResult = [
        ['status' => Model_Invoice::STATUS_PAID,
            'counter' => 2],
    ];
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->atLeast()->once()
        ->andReturn($sqlResult);
    // CF-582: the overdue count uses the dashboard's filter.
    $dbMock->shouldReceive('getCell')->once()
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, Service::overdueSql())))
        ->andReturn('3');

    $di = container();
    $di['db'] = $dbMock;

    $service->setDi($di);
    $result = $service->counter();
    expect($result)->toBeArray()
        ->and($result['paid'])->toBe(2)
        ->and($result['overdue'])->toBe(3);
});

test('a first top-up gives a client without a currency the default one, saved only with the invoice', function (?string $default, string $error, bool $siteModule = false, ?string $clientSite = null, bool $onBrand = false): void {
    $service = new Service();
    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $clientModel->id = 7;

    $repo = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $repo->shouldReceive('findDefault')->andReturn($default === null ? null : Tests\Helpers\createEntity(ClientFence\Mod\Currency\Entity\Currency::class, ['code' => $default]));
    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($repo);
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('funds_enabled', true)->andReturn('0');
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->never();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => $name === 'currency' ? $currencyService : $systemService);
    // ClientFence: the client's stored site (null: the primary site) while a site module is switched on.
    $di['request_cache'] = new ArrayObject(['site.providers' => $siteModule ? ['shop'] : []]);
    $di['dbal']->allows('fetchOne')->with('SELECT site FROM client WHERE id = ?', [7])->andReturn($clientSite);
    $service->setDi($di);

    // Top-ups off stops it after the currency step, before anything is saved.
    $run = fn () => $service->generateFundsInvoice($clientModel, 10);
    $call = $onBrand ? fn () => ClientFence\Site::within($di, new ClientFence\Site('https://shop.example.test/', 'shop.example.test', 'shop/brand'), $run) : $run;
    expect($call)->toThrow(ClientFence\Exception::class, $error)
        ->and($clientModel->currency)->toBe($clientSite === null && !$onBrand ? $default : null);
})->with([
    'default found' => ['EUR', 'Adding funds to the account balance is currently disabled'],
    'no default currency' => [null, 'You must have at least one active order before you can add funds so you cannot proceed at the current time!'],
    'site module, a primary-site client' => ['EUR', 'Adding funds to the account balance is currently disabled', true],
    'site module, a brand client' => ['EUR', 'You must have at least one active order before you can add funds so you cannot proceed at the current time!', true, 'shop/brand'],
    'site module, a primary-site client on a brand' => ['EUR', 'You must have at least one active order before you can add funds so you cannot proceed at the current time!', true, null, true],
]);

test('throws exception when generating funds invoice while the feature is disabled', function (): void {
    $service = new Service();
    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $clientModel->currency = 'EUR';

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('funds_enabled', true)
        ->andReturn('0');

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service->setDi($di);

    expect(fn () => $service->generateFundsInvoice($clientModel, 10))
        ->toThrow(ClientFence\Exception::class, 'Adding funds to the account balance is currently disabled');
});

test('throws exception when generating funds invoice below minimum amount', function (): void {
    $service = new Service();
    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $clientModel->currency = 'EUR';
    $fundsAmount = 2;

    $minAmount = 10;
    $maxAmount = 50;
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('funds_enabled', true)->andReturn(true);
    $systemService->shouldReceive('getParamValue')->with('funds_min_amount', null)->andReturn($minAmount);
    $systemService->shouldReceive('getParamValue')->with('funds_max_amount', null)->andReturn($maxAmount);

    $di = container();
    $currencyRepository = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->andReturn(1.0);
    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => $name === 'currency' ? $currencyService : $systemService);

    $service->setDi($di);

    expect(fn () => $service->generateFundsInvoice($clientModel, $fundsAmount))
        ->toThrow(ClientFence\Exception::class, 'Amount must be at least ' . $minAmount);
});

test('throws exception when generating funds invoice above maximum amount', function (): void {
    $service = new Service();
    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $clientModel->currency = 'EUR';
    $fundsAmount = 200;

    $minAmount = 10;
    $maxAmount = 50;
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('funds_enabled', true)->andReturn(true);
    $systemService->shouldReceive('getParamValue')->with('funds_min_amount', null)->andReturn($minAmount);
    $systemService->shouldReceive('getParamValue')->with('funds_max_amount', null)->andReturn($maxAmount);

    $di = container();
    $currencyRepository = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->andReturn(1.0);
    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => $name === 'currency' ? $currencyService : $systemService);

    $service->setDi($di);

    expect(fn () => $service->generateFundsInvoice($clientModel, $fundsAmount))
        ->toThrow(ClientFence\Exception::class, 'Amount cannot exceed ' . $maxAmount);
});

test('generates funds invoice', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $clientModel->currency = 'EUR';
    $fundsAmount = 20;

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->atLeast()->once();

    $minAmount = 10;
    $maxAmount = 50;

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('funds_enabled', true)->andReturn(true);
    $systemService->shouldReceive('getParamValue')->with('funds_min_amount', null)->andReturn($minAmount);
    $systemService->shouldReceive('getParamValue')->with('funds_max_amount', null)->andReturn($maxAmount);
    $systemService->shouldReceive('getParamValue')->with('invoice_auto_approval', true)->andReturn(true);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('generateForAddFunds')
        ->atLeast()->once();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();
    $dbMock->shouldReceive('transaction')->once()->andReturnUsing(fn (callable $work): mixed => $work());

    $di = container();
    $currencyRepository = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->andReturn(1.0);
    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $itemInvoiceServiceMock, $currencyService) {
        if ($serviceName == 'system') {
            return $systemService;
        }
        if ($serviceName == 'currency') {
            return $currencyService;
        }
        if ($sub == 'InvoiceItem') {
            return $itemInvoiceServiceMock;
        }
    });
    $di['db'] = $dbMock;

    $serviceMock->setDi($di);

    $result = $serviceMock->generateFundsInvoice($clientModel, $fundsAmount);
    expect($result)->toBeInstanceOf(Model_Invoice::class)
        // ClientFence: every new invoice has its event, once (ClientFence\Site).
        ->and($di['events_manager']->events)->toBe([['event' => 'onAfterNewInvoice', 'params' => ['id' => (int) $result->id], 'isolated' => true]]);
});

test('isFundsEnabled defaults to true when the setting was never saved', function (): void {
    $service = new Service();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('funds_enabled', true)
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service->setDi($di);

    expect($service->isFundsEnabled())->toBeTrue();
});

test('isFundsEnabled returns false when explicitly disabled', function (): void {
    $service = new Service();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('funds_enabled', true)
        ->andReturn('0');

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service->setDi($di);

    expect($service->isFundsEnabled())->toBeFalse();
});

// CF-762: the PDF link of an unknown invoice answers 404, as its page does.
test('the PDF of an unknown invoice is not found', function (): void {
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->shouldReceive('findOne')->once()->andReturn(null);
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->generatePDF(str_repeat('a', 32), null))
        ->toThrow(fn (ClientFence\InformationException $e) => expect([$e->getMessage(), $e->getCode()])->toBe(['Invoice was not found', 404]));
});

test('throws exception when processing invoice not found', function (): void {
    $service = new Service();
    $data = [
        'hash' => 'hashString',
        'gateway_id' => 2,
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['db'] = $dbMock;

    $service->setDi($di);

    expect(fn (): array => $service->processInvoice($data))
        ->toThrow(ClientFence\InformationException::class, 'Invoice not found');
});

test('throws exception when processing invoice with gateway not found', function (): void {
    $service = new Service();
    $data = [
        'hash' => 'hashString',
        'gateway_id' => 2,
    ];

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['db'] = $dbMock;

    $service->setDi($di);

    expect(fn (): array => $service->processInvoice($data))
        ->toThrow(ClientFence\InformationException::class, 'Payment method not found');
});

test('throws exception when processing invoice with gateway not enabled', function (): void {
    $service = new Service();
    $data = [
        'hash' => 'hashString',
        'gateway_id' => 2,
    ];

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $payGatewayModel = new Model_PayGateway();
    $payGatewayModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($payGatewayModel);

    $di = container();
    $di['db'] = $dbMock;

    $service->setDi($di);

    expect(fn (): array => $service->processInvoice($data))
        ->toThrow(ClientFence\Exception::class, 'Payment method not enabled');
});

test('no payment starts for an invoice that is not waiting for one: back to the invoice page (code 815)', function (string $status, ?int $approved, bool $clearing, string $message): void {
    $invoice = Tests\Helpers\model(Model_Invoice::class, ['id' => 1, 'status' => $status, 'approved' => $approved]);
    $di = container();
    $di['db']->shouldReceive('findOne')->with('Invoice', 'hash = ?', ['hashString'])->andReturn($invoice);
    // Refused before the gateway is read, so before its fee goes on the invoice.
    $di['db']->shouldNotReceive('load');
    $di['dbal']->allows('fetchOne')->andReturn(false);
    $di['dbal']->allows('fetchAssociative')->andReturn($clearing ? ['amount' => '10.00', 'currency' => 'USD', 'created_at' => date('Y-m-d H:i:s')] : false);
    $service = new Service();
    $service->setDi($di);

    expect(fn (): array => $service->processInvoice(['hash' => 'hashString', 'gateway_id' => 2]))
        ->toThrow(fn (ClientFence\InformationException $e) => expect($e->getMessage())->toBe($message)->and($e->getCode())->toBe(815));
})->with([
    'paid' => [Model_Invoice::STATUS_PAID, 1, false, 'This invoice is not waiting for payment.'],
    'canceled' => [Model_Invoice::STATUS_CANCELED, 1, false, 'This invoice is not waiting for payment.'],
    'refunded' => [Model_Invoice::STATUS_REFUNDED, 1, false, 'This invoice is not waiting for payment.'],
    'a draft' => [Model_Invoice::STATUS_UNPAID, 0, false, 'This invoice is not waiting for payment.'],
    'a payment clearing' => [Model_Invoice::STATUS_UNPAID, 1, true, 'A payment for this invoice is still clearing.'],
]);

test('processes an invoice', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getPaymentInvoice')
        ->atLeast()->once()
        ->andReturn(new Payment_Invoice());

    $data = [
        'hash' => 'hashString',
        'gateway_id' => 2,
    ];

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $payGatewayModel = new Model_PayGateway();
    $payGatewayModel->loadBean(new Tests\Helpers\DummyBean());
    $payGatewayModel->enabled = true;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($payGatewayModel);

    $subscribeService = Mockery::mock(ServiceSubscription::class);
    $subscribeService->shouldReceive('isSubscribable')
        ->atLeast()->once()
        ->andReturn(true);

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('acceptsCurrency')->andReturn(true);
    $payGatewayService->shouldReceive('canPerformRecurrentPayment')
        ->atLeast()->once()
        ->andReturn(true);

    $adapterMock = Mockery::mock('\Payment_Adapter_Dummy');
    $adapterMock->shouldReceive('getConfig')
        ->atLeast()->once()
        ->andReturn([]);
    $adapterMock->shouldReceive('recurrentPayment')
        ->atLeast()->once()
        ->andReturn(['type' => 'html', 'result' => 'test']);
    $adapterMock->shouldReceive('getType')
        ->atLeast()->once()
        ->andReturn('html');
    $adapterMock->shouldReceive('getServiceURL')
        ->atLeast()->once()
        ->andReturn('http://example.com/payment');

    $payGatewayService->shouldReceive('getPaymentAdapter')
        ->atLeast()->once()
        ->andReturn($adapterMock);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($payGatewayService, $subscribeService) {
        if ($sub == 'PayGateway') {
            return $payGatewayService;
        }
        if ($sub == 'Subscription') {
            return $subscribeService;
        }
    });
    $di['api_admin'] = new ClientFence\Api\Proxy(new Model_Admin());
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->processInvoice($data);

    expect($result)->toBeArray();
    expect($result)->toHaveKey('type');
    expect($result)->toHaveKey('service_url');
    expect($result)->toHaveKey('subscription');
    expect($result)->toHaveKey('result');
});

test('a gateway that cannot start payment returns a message on the payment page', function (string $exception, string $message): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->id = 2;
    $gateway->gateway = 'Custom';
    $gateway->enabled = true;

    $di = container();
    $di['db']->shouldReceive('findOne')->with('Invoice', 'hash = ?', ['hashString'])->andReturn($invoice);
    $di['db']->shouldReceive('load')->with('PayGateway', 2)->andReturn($gateway);
    $di['api_system'] = new ClientFence\Api\Proxy(new Model_Admin());
    $di['logger'] = new Tests\Helpers\TestLogger();
    $adapter = new class(new $exception($message)) {
        public function __construct(private Throwable $exception)
        {
        }

        public function getConfig(): array
        {
            return ['can_load_in_iframe' => true];
        }

        public function getHtml($api, int $invoiceId, bool $subscribe): string
        {
            throw $this->exception;
        }
    };
    $subscription = Mockery::mock(ServiceSubscription::class);
    $subscription->allows('isSubscribable')->andReturn(false);
    $payGateway = Mockery::mock(ServicePayGateway::class);
    $payGateway->allows('canPerformSinglePayment')->andReturn(true);
    $payGateway->allows('acceptsCurrency')->andReturn(true)->byDefault();
    $payGateway->allows('getPaymentAdapter')->andReturn($adapter);
    $di['mod_service'] = $di->protect(moduleService(['invoice:subscription' => $subscription, 'invoice:paygateway' => $payGateway]));
    $service = new Service();
    $service->setDi($di);

    expect($service->processInvoice(['hash' => 'hashString', 'gateway_id' => 2]))->toBe([
        'iframe' => true,
        'type' => 'html',
        'service_url' => '',
        'subscription' => false,
        'result' => '<p>This payment method cannot start the payment right now. Choose another payment method or try again later.</p>',
    ])->and($di['logger']->calls)->toBe([['method' => 'error', 'params' => ['Invoice: starting payment via %s failed: %s', 'Custom', $message]]]);

    // A currency the gateway does not take: back to the invoice page (code 815), before its fee is applied.
    $payGateway->allows('acceptsCurrency')->andReturn(false);
    expect(fn () => $service->processInvoice(['hash' => 'hashString', 'gateway_id' => 2]))->toThrow(ClientFence\Exception::class, 'Payment method not found', 815);
})->with([
    'payment exception' => [Payment_Exception::class, 'Gateway does not support payments in <XYZ>'],
    'information exception' => [ClientFence\InformationException::class, 'Provider rejected <keys> & account'],
    'transport exception' => [Symfony\Component\HttpClient\Exception\TransportException::class, 'Provider timed out'],
]);

test('paypal email html generation does not require admin api invoice access', function (): void {
    $adapter = new Payment_Adapter_PayPalEmail([
        'email' => 'payments@example.com',
        'test_mode' => false,
        'auto_redirect' => false,
        'thankyou_url' => 'https://example.com/invoice/thank-you/hash',
        'cancel_url' => 'https://example.com/invoice/hash',
        'notify_url' => 'https://example.com/ipn.php',
    ]);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->once()
        ->with('Invoice', 1)
        ->andReturn($invoiceModel);

    $invoiceService = Mockery::mock(Service::class);
    $invoiceService->shouldReceive('toApiArray')
        ->once()
        ->with($invoiceModel, true)
        ->andReturn([
            'id' => 1,
            'nr' => '1001',
            'serie' => 'INV-',
            'currency' => 'USD',
            'subtotal' => 10.00,
            'tax' => 0.00,
            'lines' => [
                ['title' => 'Hosting'],
            ],
        ]);

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_get');

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($invoiceService) {
        if ($serviceName === 'Invoice') {
            return $invoiceService;
        }
    });

    $adapter->setDi($di);

    $html = $adapter->getHtml($apiAdmin, 1, false);

    expect($html)->toContain('https://www.paypal.com/cgi-bin/webscr');
    expect($html)->toContain('payments@example.com');
    expect($html)->toContain('Pay with PayPal');
});

test('adds note to invoice', function (): void {
    $service = new Service();
    $note = 'test Note';

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->addNote($invoiceModel, $note);
    expect($result)->toBeTrue();
});

test('finds all unpaid invoices', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $getAllResult = [
        [
            'id' => 1,
            'client_id' => 1,
            'serie' => 'BB',
            'nr' => '00',
        ],
    ];
    $dbMock->shouldReceive('getAll')
        ->atLeast()->once()
        ->andReturn($getAllResult);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->findAllUnpaid();
    expect($result)->toBeArray();
});

test('the credit batch picks an invoice the credit covers without its gateway fee line', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    // 100.00 of credit pays a 100.00 renewal that carries a 5.00 fee line: the line and its tax come off the total compared.
    $dbMock->shouldReceive('getAll')->once()
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, ' - 0.02 - (SELECT COALESCE(SUM(f.price * f.quantity * IF(f.taxed <> 0, 1 + CAST(m.taxrate AS DECIMAL(20, 10)) / 100, 1)), 0) FROM invoice_item f WHERE f.invoice_id = m.id AND f.task = :fee_task)')),
            Mockery::on(fn (array $params): bool => $params['fee_task'] === ClientFence\Mod\Invoice\GatewayFees::TASK))
        ->andReturn([]);
    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect($service->findAllUnpaid())->toBe([]);
});

test('unpaid invoices are matched to the summed credit, not to one credit row', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->once()
        ->with(Mockery::on(fn (string $sql): bool => !str_contains($sql, 'client_balance as cb') && str_contains($sql, 'SUM(b.amount)')), Mockery::any())
        ->andReturn([]);
    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect($service->findAllUnpaid())->toBe([]);
});

test('finds all paid invoices', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([$invoiceModel]);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->findAllPaid();
    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(Model_Invoice::class);
});

test('gets unpaid invoices late for', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([$invoiceModel]);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getUnpaidInvoicesLateFor();
    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(Model_Invoice::class);
});

test('old unpaid invoice cleanup keeps live renewals, invoices with a bank debit clearing and held orders\' drafts, and returns invoices without a live order', function (string $status): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->sqliteCreateFunction('NOW', fn (): string => '2026-10-31 00:00:00', 0);
    $pdo->sqliteCreateFunction('DATEDIFF', fn (string $later, string $earlier): int => (int) floor((strtotime($later) - strtotime($earlier)) / 86400), 2);
    $pdo->exec('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, due_at TEXT)');
    $pdo->exec('CREATE TABLE client_order (id INTEGER PRIMARY KEY, unpaid_invoice_id INTEGER, status TEXT)');
    $pdo->exec("INSERT INTO invoice VALUES (1, 'unpaid', '2026-09-01'), (2, 'unpaid', '2026-09-01'), (3, 'unpaid', '2026-09-01'), (4, 'unpaid', '2026-09-01'), (5, 'unpaid', '2026-09-01')");
    $pdo->exec("CREATE TABLE client_order_hold (id INTEGER PRIMARY KEY, invoice_id INTEGER, status TEXT)");
    $pdo->exec("INSERT INTO client_order_hold VALUES (1, 5, 'held'), (2, 2, 'approved')");
    $pdo->exec('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, status TEXT, txn_status TEXT, created_at TEXT)');
    $pdo->exec('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, task TEXT)');
    $pdo->prepare("INSERT INTO `transaction` VALUES (1, 4, 'received', 'processing', ?)")->execute([date('Y-m-d H:i:s')]);
    $pdo->prepare('INSERT INTO client_order VALUES (1, 1, ?), (2, 3, ?)')->execute([$status, Model_ClientOrder::STATUS_CANCELED]);

    $models = [];
    foreach ([1, 2, 3, 4, 5] as $id) {
        $models[$id] = new Model_Invoice();
        $models[$id]->loadBean(new Tests\Helpers\DummyBean());
        $models[$id]->id = $id;
    }
    $dbMock = Mockery::mock(ClientFence\Database::class);
    $dbMock->shouldReceive('find')->once()->andReturnUsing(function (string $model, string $conditions, array $bindings) use ($pdo, $models): array {
        $query = $pdo->prepare('SELECT * FROM invoice WHERE ' . $conditions);
        foreach ($bindings as $index => $value) {
            $query->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $query->execute();

        return array_map(fn (array $row): Model_Invoice => $models[(int) $row['id']], $query->fetchAll(PDO::FETCH_ASSOC));
    });

    $di = container();
    $di['db'] = $dbMock;
    $service = new Service();
    $service->setDi($di);

    expect($service->findUnpaidOlderThan(30))->toBe([$models[2], $models[3]]);
})->with([Model_ClientOrder::STATUS_ACTIVE, Model_ClientOrder::STATUS_SUSPENDED]);

test('gets buyer', function (): void {
    $service = new Service();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->buyer_first_name = 'John';
    $invoiceModel->buyer_last_name = 'Doe';
    $invoiceModel->buyer_email = 'john@example.com';

    $result = $service->getBuyer($invoiceModel);
    expect($result)->toBeArray();
    expect($result)->toHaveKey('first_name');
    expect($result)->toHaveKey('last_name');
    expect($result)->toHaveKey('email');
    expect($result['first_name'])->toBe('John');
    expect($result['last_name'])->toBe('Doe');
    expect($result['email'])->toBe('john@example.com');
});

test('checks if invoice type is deposit', function (): void {
    $service = new Service();
    $di = container();

    $modelInvoiceItem = new Model_InvoiceItem();
    $modelInvoiceItem->loadBean(new Tests\Helpers\DummyBean());
    $modelInvoiceItem->type = Model_InvoiceItem::TYPE_DEPOSIT;

    $invoiceItems = [$modelInvoiceItem];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($invoiceItems);

    $di['db'] = $dbMock;

    $modelInvoice = new Model_Invoice();
    $modelInvoice->loadBean(new Tests\Helpers\DummyBean());

    $service->setDi($di);
    $result = $service->isInvoiceTypeDeposit($modelInvoice);
    expect($result)->toBeTrue();
});

test('returns false when invoice type is not deposit', function (): void {
    $service = new Service();
    $di = container();

    $modelInvoiceItem = new Model_InvoiceItem();
    $modelInvoiceItem->loadBean(new Tests\Helpers\DummyBean());
    $modelInvoiceItem->type = Model_InvoiceItem::TYPE_ORDER;

    $invoiceItems = [$modelInvoiceItem];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($invoiceItems);

    $di['db'] = $dbMock;
    $service->setDi($di);

    $modelInvoice = new Model_Invoice();
    $modelInvoice->loadBean(new Tests\Helpers\DummyBean());

    $result = $service->isInvoiceTypeDeposit($modelInvoice);
    expect($result)->toBeFalse();
});

test('returns false when checking deposit with empty items', function (): void {
    $service = new Service();
    $di = container();

    $invoiceItems = [];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($invoiceItems);

    $di['db'] = $dbMock;
    $service->setDi($di);

    $modelInvoice = new Model_Invoice();
    $modelInvoice->loadBean(new Tests\Helpers\DummyBean());

    $result = $service->isInvoiceTypeDeposit($modelInvoice);
    expect($result)->toBeFalse();
});

function paymentAmountService(bool $deposit = false, ?object $logger = null): Service
{
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->type = $deposit ? Model_InvoiceItem::TYPE_DEPOSIT : 'order';
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('find')->with('InvoiceItem', 'invoice_id = ?', Mockery::any())->andReturn([$item]);
    $di = container();
    $di['db'] = $db;
    if ($logger) {
        $di['logger'] = $logger;
    }
    $service = new Service();
    $service->setDi($di);

    return $service;
}

function paymentAmountInvoice(): Model_Invoice
{
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 7;

    return $invoice;
}

test('validatePaymentAmount passes an exact match, one within a cent, and a part payment (WHMCS)', function (float $received): void {
    paymentAmountService()->validatePaymentAmount($received, 50.00, paymentAmountInvoice());
    expect(true)->toBeTrue();
})->with(['exact' => [50.00], 'within a cent' => [49.99], 'part payment' => [40.00]]);

test('validatePaymentAmount refuses a short payment of an Add funds invoice, and a payment of nothing', function (bool $deposit, float $received): void {
    expect(fn () => paymentAmountService($deposit)->validatePaymentAmount($received, 50.00, paymentAmountInvoice()))
        ->toThrow(ClientFence\Exception::class);
})->with(['Add funds, short' => [true, 40.00], 'nothing received' => [false, 0.0]]);

test('validatePaymentAmount logs warning on significant overpayment', function (): void {
    $logger = new Tests\Helpers\TestLogger();
    paymentAmountService(false, $logger)->validatePaymentAmount(60.00, 50.00, paymentAmountInvoice());

    $warnings = array_filter($logger->calls, fn ($c): bool => $c['method'] === 'warning');
    expect($warnings)->not->toBeEmpty();
});

test('validatePaymentAmount does not warn for minor overpayment within tolerance', function (): void {
    $logger = new Tests\Helpers\TestLogger();
    paymentAmountService(false, $logger)->validatePaymentAmount(50.50, 50.00, paymentAmountInvoice());

    $warnings = array_filter($logger->calls, fn ($c): bool => $c['method'] === 'warning');
    expect($warnings)->toBeEmpty();
});

test('generateRenewalInvoiceForSubscriptionPayment returns null when subscription not found', function (): void {
    $service = new Service();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->with('Subscription', 'sid = :sid', Mockery::any())
        ->andReturn(null);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->generateRenewalInvoiceForSubscriptionPayment('I-TEST123', 1);
    expect($result)->toBeNull();
});

test('generateRenewalInvoiceForSubscriptionPayment returns null when original order is not active', function (): void {
    $service = new Service();

    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->rel_type = 'invoice';
    $subscription->rel_id = 82;

    $invoiceItem = new Model_InvoiceItem();
    $invoiceItem->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItem->rel_id = 82;

    $originalOrder = new Model_ClientOrder();
    $originalOrder->loadBean(new Tests\Helpers\DummyBean());
    $originalOrder->status = Model_ClientOrder::STATUS_PENDING_SETUP;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->with('Subscription', 'sid = :sid', Mockery::any())
        ->andReturn($subscription);
    $dbMock->shouldReceive('findOne')
        ->with('InvoiceItem', Mockery::any(), Mockery::any())
        ->andReturn($invoiceItem);
    $dbMock->shouldReceive('load')
        ->with('ClientOrder', 82)
        ->andReturn($originalOrder);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->generateRenewalInvoiceForSubscriptionPayment('I-TEST123', 1);
    expect($result)->toBeNull();
});

test('generateRenewalInvoiceForSubscriptionPayment uses the original order and not a product_id lookup, approving only a new invoice, never for a service ending at its period end', function (int $approved, bool $endsAtPeriodEnd = false): void {
    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->rel_type = 'invoice';
    $subscription->rel_id = 82;

    $invoiceItem = new Model_InvoiceItem();
    $invoiceItem->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItem->rel_id = 82;

    $originalOrder = new Model_ClientOrder();
    $originalOrder->loadBean(new Tests\Helpers\DummyBean());
    $originalOrder->status = Model_ClientOrder::STATUS_ACTIVE;
    $originalOrder->product_id = 1;

    $renewalInvoice = new Model_Invoice();
    $renewalInvoice->loadBean(new Tests\Helpers\DummyBean());
    $renewalInvoice->id = 99;
    // The cron's renewal invoice is approved (and emailed) already: approving it again sent "Invoice Created" twice.
    $renewalInvoice->approved = $approved;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->with('Subscription', 'sid = :sid', Mockery::any())
        ->andReturn($subscription);
    $dbMock->shouldReceive('findOne')
        ->with('InvoiceItem', Mockery::any(), Mockery::any())
        ->andReturn($invoiceItem);
    $dbMock->shouldReceive('load')
        ->with('ClientOrder', 82)
        ->andReturn($originalOrder);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('generateForOrder')
        ->with(Mockery::on(fn ($order): bool => $order === $originalOrder))
        ->times($endsAtPeriodEnd ? 0 : 1)
        ->andReturn($renewalInvoice);
    $serviceMock->shouldReceive('approveInvoice')
        ->times($approved || $endsAtPeriodEnd ? 0 : 1);

    $di = container();
    $di['db'] = $dbMock;
    // A PayPal payment PayPal still takes after an accepted End of billing period cancellation goes to credit.
    $di['dbal']->shouldReceive('fetchOne')->with(Mockery::pattern('/FROM client_order_meta/'), Mockery::any())->andReturn($endsAtPeriodEnd ? '1' : false);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $result = $serviceMock->generateRenewalInvoiceForSubscriptionPayment('I-TEST123', 1);

    if ($endsAtPeriodEnd) {
        expect($result)->toBeNull();

        return;
    }
    expect($result)->toBeInstanceOf(Model_Invoice::class);
    expect($result->id)->toBe(99);
})->with(['new invoice' => [0], 'the cron made and approved it' => [1], 'set to end at its period end' => [0, true]]);

test('generateRenewalInvoiceForSubscriptionPayment still renews an order the batch-suspend cron already suspended', function (string $status): void {
    // A gateway's subscription-payment IPN can legitimately arrive after the
    // batch-suspend cron has already suspended the order for missing its
    // expiry, or after a prior renewal attempt left it failed_renew.
    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->rel_type = 'invoice';
    $subscription->rel_id = 82;

    $invoiceItem = new Model_InvoiceItem();
    $invoiceItem->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItem->rel_id = 82;

    $originalOrder = new Model_ClientOrder();
    $originalOrder->loadBean(new Tests\Helpers\DummyBean());
    $originalOrder->status = $status;
    $originalOrder->product_id = 1;

    $renewalInvoice = new Model_Invoice();
    $renewalInvoice->loadBean(new Tests\Helpers\DummyBean());
    $renewalInvoice->id = 99;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->with('Subscription', 'sid = :sid', Mockery::any())
        ->andReturn($subscription);
    $dbMock->shouldReceive('findOne')
        ->with('InvoiceItem', Mockery::any(), Mockery::any())
        ->andReturn($invoiceItem);
    $dbMock->shouldReceive('load')
        ->with('ClientOrder', 82)
        ->andReturn($originalOrder);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('generateForOrder')
        ->with(Mockery::on(fn ($order): bool => $order === $originalOrder))
        ->once()
        ->andReturn($renewalInvoice);
    $serviceMock->shouldReceive('approveInvoice')
        ->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal']->shouldReceive('fetchOne')->with(Mockery::pattern('/FROM client_order_meta/'), Mockery::any())->andReturn(false);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $result = $serviceMock->generateRenewalInvoiceForSubscriptionPayment('I-TEST123', 1);

    expect($result)->toBeInstanceOf(Model_Invoice::class);
    expect($result->id)->toBe(99);
})->with([
    'suspended' => Model_ClientOrder::STATUS_SUSPENDED,
    'failed renew' => Model_ClientOrder::STATUS_FAILED_RENEW,
]);

test('markAsPaid transitions a deposit invoice to paid status', function (string $paidSeries): void {
    $service = new Service();

    $depositInvoice = new Model_Invoice();
    $depositInvoice->loadBean(new Tests\Helpers\DummyBean());
    $depositInvoice->id = 89;
    $depositInvoice->status = Model_Invoice::STATUS_UNPAID;
    $depositInvoice->approved = true;
    $depositInvoice->currency = 'USD';
    $depositInvoice->serie = 'PROFORMA-';

    $depositItem = new Model_InvoiceItem();
    $depositItem->loadBean(new Tests\Helpers\DummyBean());
    $depositItem->id = 96;
    $depositItem->type = Model_InvoiceItem::TYPE_DEPOSIT;
    $depositItem->task = 'void';
    $depositItem->charged = 1;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->with('InvoiceItem', 'invoice_id = ?', [89])
        ->andReturn([$depositItem]);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_series_paid')
        ->andReturn($paidSeries);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('toBaseCurrency')
        ->andReturn(30.0);
    $currencyRepo = Mockery::mock(CurrencyRepository::class);
    $currencyRepo->shouldReceive('getRateByCode')
        ->with('USD')
        ->andReturn(1.0);
    $currencyService->shouldReceive('getCurrencyRepository')
        ->andReturn($currencyRepo);

    $invoiceItemService = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemService->shouldReceive('markAsPaid')
        ->atLeast()->once();
    $invoiceItemService->shouldReceive('getTotal')
        ->andReturn(30.0);
    $invoiceItemService->shouldReceive('executeTask')->once()->with($depositItem);

    $eventsManager = Mockery::mock('ClientFence\EventManager');
    $eventsManager->shouldReceive('fire')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $productService = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['system', ''] => $systemService,
        ['currency', ''] => $currencyService,
        ['Invoice', 'InvoiceItem'] => $invoiceItemService,
        ['Product', ''], ['product', ''] => $productService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['events_manager'] = $eventsManager;
    $service->setDi($di);

    $result = $service->markAsPaid($depositInvoice);

    expect($result)->toBeTrue();
    expect($depositInvoice->status)->toBe(Model_Invoice::STATUS_PAID);
    expect($depositInvoice->paid_at)->not->toBeNull();
    // The paid prefix replaces the invoice prefix, an empty one included (issue #4).
    expect($depositInvoice->serie)->toBe($paidSeries);
})->with(['paid prefix' => 'CF', 'no paid prefix' => '']);

test('getInvoicePdfAttachment returns null when the setting is disabled', function (): void {
    $service = new Service();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->atLeast()->once()
        ->andReturn(false);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'system' => $systemService,
        default => throw new RuntimeException("Unexpected service: {$name}"),
    });
    $service->setDi($di);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    expect($service->getInvoicePdfAttachment($invoiceModel))->toBeNull();
});

test('getInvoicePdfAttachment builds a sanitized PDF attachment when enabled', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'system' => $systemService,
        default => throw new RuntimeException("Unexpected service: {$name}"),
    });
    $serviceMock->setDi($di);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock->shouldReceive('toApiArray')
        ->once()
        ->with($invoiceModel, false)
        ->andReturn(['serie_nr' => 'BB/2026/00042']);
    $serviceMock->shouldReceive('renderInvoicePdfContent')
        ->once()
        ->with($invoiceModel, ['serie_nr' => 'BB/2026/00042'])
        ->andReturn('%PDF-1.4 fake invoice contents');

    $result = $serviceMock->getInvoicePdfAttachment($invoiceModel);

    expect($result)->toBe([
        'content' => '%PDF-1.4 fake invoice contents',
        'name' => 'BB-2026-00042.pdf',
        'mime' => 'application/pdf',
    ]);
});

test('getInvoicePdfAttachment returns null and logs when PDF generation fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'system' => $systemService,
        default => throw new RuntimeException("Unexpected service: {$name}"),
    });
    $logger = new Tests\Helpers\TestLogger();
    $di['logger'] = $logger;
    $serviceMock->setDi($di);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock->shouldReceive('toApiArray')
        ->once()
        ->andThrow(new Exception('boom'));

    $result = $serviceMock->getInvoicePdfAttachment($invoiceModel);

    expect($result)->toBeNull();
    $errors = array_filter($logger->calls, fn ($c): bool => $c['method'] === 'error');
    expect($errors)->not->toBeEmpty();
});

test('exportCSV strips hash from numeric-array headers', function (): void {
    $service = new Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV(['hash', 'id', 'buyer_email']);

    expect($capturedHeaders)->not->toContain('hash')
        ->and($capturedHeaders)->toContain('id')
        ->and($capturedHeaders)->toContain('buyer_email');
});

test('exportCSV falls back to defaults when only hash is requested', function (): void {
    $service = new Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV(['hash']);

    expect($capturedHeaders)->toContain('id')
        ->and($capturedHeaders)->toContain('buyer_email')
        ->and($capturedHeaders)->not->toContain('hash');
});

test('a paid invoice cannot be deleted', function (string $status): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->status = $status;
    $service = new Service();
    $di = container();
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $service->setDi($di);

    expect(fn () => $service->deleteInvoiceByAdmin($invoice))->toThrow(ClientFence\InformationException::class);
})->with([Model_Invoice::STATUS_PAID, Model_Invoice::STATUS_REFUNDED]);

test('staff cannot delete an unpaid invoice while its bank payment clears', function (): void {
    $invoice = Tests\Helpers\model(Model_Invoice::class, ['id' => 5, 'client_id' => 7, 'status' => Model_Invoice::STATUS_UNPAID]);
    $di = container();
    $di['dbal']->shouldReceive('fetchAssociative')
        ->with(Mockery::pattern("/txn_status = 'processing'/"), [5, ClientFence\Mod\Invoice\MassPay::TASK . 5])
        ->andReturn(['amount' => 10, 'currency' => 'USD', 'created_at' => date('Y-m-d H:i:s')]);
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->deleteInvoiceByAdmin($invoice))->toThrow(ClientFence\InformationException::class, 'A payment of this invoice is still clearing.');
});

test('a refused line leaves no new line behind on an unpaid invoice', function (): void {
    $lines = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $lines->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, title TEXT)');
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('transaction')->andReturnUsing(static fn (callable $work): mixed => $lines->transactional(static fn (): mixed => $work()));
    $db->shouldReceive('load')->with('InvoiceItem', 7)->andReturn(Tests\Helpers\model(Model_InvoiceItem::class, ['id' => 7, 'invoice_id' => 5, 'price' => '10.00', 'quantity' => 1]));
    $items = Mockery::mock(ServiceInvoiceItem::class);
    $items->shouldReceive('addNew')->once()->andReturnUsing(static fn (): int => (int) $lines->insert('invoice_item', ['title' => 'Extra']));
    $items->shouldReceive('update')->once()->andThrow(new ClientFence\InformationException('Price must be a valid number.'));
    $di = container();
    $di['db'] = $db;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $items);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);
    $invoice = Tests\Helpers\model(Model_Invoice::class, ['id' => 5, 'client_id' => 3, 'status' => Model_Invoice::STATUS_UNPAID]);

    expect(fn () => $service->updateInvoice($invoice, ['new_item' => ['title' => 'Extra', 'price' => '3'], 'items' => [7 => ['price' => 'abc']]]))->toThrow(ClientFence\InformationException::class, 'Price must be')
        ->and((int) $lines->fetchOne('SELECT COUNT(*) FROM invoice_item'))->toBe(0);
});

test('a line marked for removal is deleted with the save', function (string $status, string $task, int $fees): void {
    $line = Tests\Helpers\model(Model_InvoiceItem::class, ['id' => 7, 'invoice_id' => 5, 'price' => '10.00', 'quantity' => 1, 'task' => $task]);
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('transaction')->andReturnUsing(static fn (callable $work): mixed => $work());
    $db->shouldReceive('load')->with('InvoiceItem', 7)->andReturn($line);
    $db->shouldReceive('store');
    $items = Mockery::mock(ServiceInvoiceItem::class);
    $items->shouldReceive('remove')->times($status === 'unpaid' ? 1 : 0)->with($line)->andReturn(true);
    $items->shouldReceive('update')->never();
    $di = container();
    $di['db'] = $db;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $items);
    $di['logger'] = new Tests\Helpers\TestLogger();
    // The gateway fee follows the new amount (GatewayFees::apply() reads this), not when staff delete the fee line itself.
    $di['dbal']->shouldReceive('fetchAssociative')->times($fees)->with('SELECT status, gateway_id FROM invoice WHERE id = ?', [5])->andReturn(false);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->andReturn([]);
    $service->setDi($di);
    $invoice = Tests\Helpers\model(Model_Invoice::class, ['id' => 5, 'client_id' => 3, 'status' => $status]);
    $save = fn () => $service->updateInvoice($invoice, ['items' => [7 => ['price' => '10.00', 'quantity' => 1, 'remove' => '1']]]);

    $status === 'paid' ? expect($save)->toThrow(ClientFence\InformationException::class, 'cannot be changed') : expect($save())->toBeTrue();
})->with([
    'unpaid' => ['unpaid', 'void', 1],
    'its gateway fee line' => ['unpaid', ClientFence\Mod\Invoice\GatewayFees::TASK, 0],
    'paid' => ['paid', 'void', 0],
]);

test('a paid invoice keeps its amount but its other details can change', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 5;
    $invoice->status = Model_Invoice::STATUS_PAID;
    $invoice->taxrate = '19';

    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->invoice_id = 5;
    $item->price = '10.00';
    $item->quantity = 2;
    $item->taxed = 1;

    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('transaction')->andReturnUsing(static fn (callable $work): mixed => $work());
    $db->shouldReceive('load')->with('InvoiceItem', 7)->andReturn($item);
    $db->shouldReceive('store');
    $di = container();
    $di['db'] = $db;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->andReturn([]);
    $service->setDi($di);

    expect(fn () => $service->updateInvoice($invoice, ['taxrate' => '24']))->toThrow(ClientFence\InformationException::class)
        ->and(fn () => $service->updateInvoice($invoice, ['items' => [7 => ['price' => '9.00', 'quantity' => 2, 'taxed' => 1]]]))->toThrow(ClientFence\InformationException::class)
        // The status cannot undo the payment (then lines could change, or the invoice be deleted).
        ->and(fn () => $service->updateInvoice($invoice, ['status' => 'unpaid']))->toThrow(ClientFence\InformationException::class, 'keeps its status')
        ->and(fn () => $service->updateInvoice($invoice, ['status' => 'canceled']))->toThrow(ClientFence\InformationException::class, 'keeps its status')
        ->and($service->updateInvoice($invoice, ['buyer_city' => 'Cairo', 'status' => 'paid', 'taxrate' => '19', 'items' => [7 => ['title' => 'New title', 'price' => '10', 'quantity' => 2, 'taxed' => 1]]]))->toBeTrue();
});

test('a save loaded before a credit payment cannot reopen the invoice that payment paid', function (): void {
    // The form was loaded while unpaid; a credit payment paid the invoice before the save arrived.
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 5;
    $invoice->client_id = 3;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $invoice->paid_at = null;

    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('store')->never();
    $di = container();
    $di['db'] = $db;
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('fetchAssociative')->with('SELECT status, paid_at FROM invoice WHERE id = ?', [5])
        ->andReturn(['status' => Model_Invoice::STATUS_PAID, 'paid_at' => '2026-10-20 21:00:00']);
    $di['dbal'] = $dbal;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->updateInvoice($invoice, ['status' => 'unpaid', 'paid_at' => '']))->toThrow(ClientFence\InformationException::class, 'keeps its status')
        ->and($invoice->status)->toBe(Model_Invoice::STATUS_PAID);
});

test('wallet top-up limits are converted to the client currency', function (): void {
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('funds_min_amount', null)->andReturn('10');
    $systemService->shouldReceive('getParamValue')->with('funds_max_amount', null)->andReturn('200');
    $currencyRepository = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->with('EGP')->andReturn(51.8);
    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => $name === 'currency' ? $currencyService : $systemService);
    $service = new Service();
    $service->setDi($di);

    expect($service->fundsLimits('EGP'))->toBe(['min' => 518.0, 'max' => 10360.0])
        ->and($service->fundsLimits())->toBe(['min' => 10.0, 'max' => 200.0]);
});

test('wallet amount buttons are staff\'s list or the defaults converted and rounded, within the limits (CF-211)', function (?string $min, ?string $max, ?string $own, string $currency, float $rate, array $expected): void {
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('funds_min_amount', null)->andReturn($min);
    $systemService->shouldReceive('getParamValue')->with('funds_max_amount', null)->andReturn($max);
    $systemService->shouldReceive('getParamValue')->with('funds_presets_' . strtolower($currency), '')->andReturn($own ?? '');
    $currencyRepository = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->with($currency)->andReturn($rate);
    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => $name === 'currency' ? $currencyService : $systemService);
    $service = new Service();
    $service->setDi($di);

    expect($service->walletAmounts($currency))->toBe($expected);
})->with([
    'USD, no limits: as before' => [null, null, null, 'USD', 1.0, ['min' => 1.0, 'max' => 1000.0, 'presets' => [10.0, 25.0, 50.0, 100.0, 200.0]]],
    'EUR at 0.92: not scaled down' => [null, null, null, 'EUR', 0.92, ['min' => 1.0, 'max' => 1000.0, 'presets' => [10.0, 25.0, 50.0, 100.0, 200.0]]],
    'USD in an EGP store, no maximum: as before' => ['10', null, null, 'USD', 0.0193, ['min' => 0.19, 'max' => 1000.0, 'presets' => [10.0, 25.0, 50.0, 100.0, 200.0]]],
    'limits converted down to 0 fall back' => ['10', '50', null, 'USD', 0.000062, ['min' => 1.0, 'max' => 1000.0, 'presets' => [10.0, 25.0, 50.0, 100.0, 200.0]]],
    'a minimum above the unset maximum' => ['1500', null, null, 'USD', 1.0, ['min' => 1500.0, 'max' => 1500.0, 'presets' => []]],
    'EGP at 51.8, limits 10 to 200' => ['10', '200', null, 'EGP', 51.8, ['min' => 518.0, 'max' => 10360.0, 'presets' => [1000.0, 2500.0, 5000.0, 10000.0]]],
    'ARS at 1450, no limits' => [null, null, null, 'ARS', 1450.0, ['min' => 1.0, 'max' => 2000000.0, 'presets' => [20000.0, 50000.0, 100000.0, 200000.0, 250000.0]]],
    'ARS staff list, cut to the limits' => ['10', '200', '5000, 10000, 20000, 50000, 500000', 'ARS', 1450.0, ['min' => 14500.0, 'max' => 290000.0, 'presets' => [20000.0, 50000.0]]],
    'a broken stored list falls back to the defaults' => [null, null, '5.000', 'USD', 1.0, ['min' => 1.0, 'max' => 1000.0, 'presets' => [10.0, 25.0, 50.0, 100.0, 200.0]]],
]);

test('wallet preset lists are read as plain numbers (CF-211)', function (mixed $value, ?array $expected): void {
    expect(Service::parseFundsPresets($value))->toBe($expected);
})->with([
    'commas, spaces and semicolons, sorted' => ['50000, 10000 5000;20000', [5000.0, 10000.0, 20000.0, 50000.0]],
    'blank' => ['  ', []],
    'decimals and duplicates' => ['2.5, 10, 10', [2.5, 10.0]],
    'thousands dot' => ['5.000, 10.000', null],
    'thousands comma' => ['5,000, 10,000', null],
    'zero or negative' => ['0, -5', null],
    'words' => ['ten', null],
    'more than ten' => ['1 2 3 4 5 6 7 8 9 10 11', null],
    'not text' => [['10'], null],
]);

test('credit set aside for another unpaid invoice does not pay this one', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;
    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->once()->with($client)->andReturn(4.0);
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID);
    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('load')->once()->with('Client', 20)->andReturn($client);
    $db->shouldNotReceive('dispense', 'store');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(3.0);
    // A 4.00 part payment of another invoice waits for it (tester item 11b).
    $service->shouldReceive('getReservedCredit')->once()->with(20, 10)->andReturn(4.0);
    $service->shouldNotReceive('markAsPaid');
    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $balanceService);
    $service->shouldReceive('getAmountPaid')->once()->with($invoice)->andReturn(0.0);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('a card payment pays its own invoice when an old debt holds the balance below zero', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;
    $balanceService = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    // -5.00 of old debt, then the 10.00 card payment of this invoice.
    $balanceService->shouldReceive('getClientBalance')->once()->with($client)->andReturn(5.0);
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectCreditPaymentLock($dbalMock, 20, Model_Invoice::STATUS_UNPAID);
    $debit = new Model_ClientBalance();
    $debit->loadBean(new Tests\Helpers\DummyBean());
    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('load')->once()->with('Client', 20)->andReturn($client);
    $db->shouldReceive('dispense')->once()->with('ClientBalance')->andReturn($debit);
    $db->shouldReceive('find')->once()->with('InvoiceItem', 'invoice_id = ?', [10])->andReturn([]);
    $db->shouldReceive('store')->once()->with($debit);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(10.0);
    $service->shouldReceive('getAmountPaid')->once()->with($invoice)->andReturn(10.0);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturnTrue();
    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbalMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue()->and($debit->amount)->toBe(-10.0);
});

test('apply credit takes up to the free credit and the balance due, and pays a covered invoice', function (float $amount, float $due, ?string $error, bool $pays): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;
    $client->currency = 'USD';
    $di = container();
    $di['dbal']->shouldReceive('fetchAssociative')->with('SELECT * FROM invoice WHERE id = ?', [10])->andReturn(['id' => 10, 'client_id' => 20, 'status' => 'unpaid', 'currency' => 'USD']);
    $di['db']->shouldReceive('getExistingModelById')->with('Client', 20, Mockery::any())->andReturn($client);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
    $service->shouldReceive('getBalanceDue')->andReturn($due);
    $service->shouldReceive('getFreeCredit')->with(20)->andReturn(5.0);
    if ($error !== null) {
        $di['dbal']->shouldNotReceive('insert');
    } else {
        $di['dbal']->shouldReceive('insert')->once()->with('invoice_credit', Mockery::on(fn (array $row): bool => $row['invoice_id'] === 10 && $row['amount'] === $amount));
    }
    $service->shouldReceive('tryPayWithCredits')->times($pays ? 1 : 0);
    $service->setDi($di);

    if ($error !== null) {
        expect(fn () => $service->applyCredit($invoice, $amount))->toThrow(ClientFence\InformationException::class, $error);
    } else {
        expect($service->applyCredit($invoice, $amount))->toBeTrue();
    }
})->with([
    'part of the credit' => [3.0, 15.0, null, false],
    'more than the free credit' => [6.0, 15.0, 'You can apply at most', false],
    'more than the balance due' => [5.0, 4.0, 'You can apply at most', false],
    'the whole balance due' => [4.0, 4.0, null, true],
]);

// CF-291: credit that covers the invoice is set aside and pays it in one transaction, the account-credit payment's own one
// nested in it: a failed payment keeps nothing, puts no fee back and leaves the caller's invoice unpaid; the paid event
// fires once, with no transaction open.
test('apply credit that covers the invoice keeps nothing when paying it fails, and fires the paid event after the commit', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->getNativeConnection()->sqliteCreateFunction('GET_LOCK', fn (): int => 1, 2);
    $dbal->getNativeConnection()->sqliteCreateFunction('RELEASE_LOCK', fn (): int => 1, 1);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, currency TEXT, gateway_id INTEGER, approved INTEGER, nr TEXT)');
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, currency TEXT, status TEXT, txn_status TEXT, created_at TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, task TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_credit (id INTEGER PRIMARY KEY, invoice_id INTEGER, client_id INTEGER, amount REAL, created_at TEXT)');
    $dbal->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, amount REAL)');
    $dbal->insert('invoice', ['id' => 10, 'client_id' => 20, 'status' => 'unpaid', 'currency' => 'USD', 'gateway_id' => 5, 'approved' => 1]);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 20, 'gateway_id' => 5, 'status' => 'unpaid'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 20;
    $client->currency = 'USD';
    $balance = Mockery::mock(ClientFence\Mod\Client\ServiceBalance::class);
    $balance->shouldReceive('getClientBalance')->with($client)->andReturn(5.0);
    $di = container();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('getExistingModelById')->with('Client', 20, Mockery::any())->andReturn($client);
    $di['db']->shouldReceive('load')->with('Client', 20)->andReturn($client);
    // Only a fee put back after the failure would read the payment method.
    $di['db']->shouldReceive('load')->with('PayGateway', Mockery::any())->never();
    $di['db']->shouldReceive('dispense')->with('ClientBalance')->andReturnUsing(function (): Model_ClientBalance {
        $debit = new Model_ClientBalance();
        $debit->loadBean(new Tests\Helpers\DummyBean());

        return $debit;
    });
    $di['db']->shouldReceive('store')->andReturnUsing(function (Model_ClientBalance $debit) use ($dbal): int {
        $dbal->insert('client_balance', ['client_id' => $debit->client_id, 'type' => $debit->type, 'rel_id' => (string) $debit->rel_id, 'amount' => $debit->amount]);

        return (int) $dbal->lastInsertId();
    });
    $levels = [];
    $events = Mockery::mock('ClientFence\EventManager');
    $events->shouldReceive('fire')->andReturnUsing(function () use ($dbal, &$levels): void {
        $levels[] = $dbal->getTransactionNestingLevel();
    });
    $di['events_manager'] = $events;
    $di['mod_service'] = $di->protect(moduleService(['client:balance' => $balance]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
    $service->shouldReceive('getBalanceDue')->andReturn(4.0);
    $service->shouldReceive('getFreeCredit')->with(20)->andReturn(5.0);
    $service->shouldReceive('getTotalWithTax')->andReturn(4.0);
    $service->shouldReceive('getReservedCredit')->andReturn(0.0);
    // The real account-credit payment runs; the paid status is written as markAsPaid() does, and fails the first time.
    $tries = 0;
    $service->shouldReceive('markAsPaid')->twice()->with($invoice, false, false, true)->andReturnUsing(function (Model_Invoice $model) use ($dbal, &$tries): bool {
        $dbal->update('invoice', ['status' => 'paid'], ['id' => 10]);
        $model->status = Model_Invoice::STATUS_PAID;
        if (++$tries === 1) {
            throw new RuntimeException('Deadlock found when trying to get lock');
        }

        return true;
    });
    $service->setDi($di);

    expect(fn () => $service->applyCredit($invoice, 4.0))->toThrow(RuntimeException::class, 'Deadlock');
    expect($dbal->isTransactionActive())->toBeFalse()
        ->and($invoice->status)->toBe(Model_Invoice::STATUS_UNPAID)
        ->and($dbal->fetchOne('SELECT status FROM invoice WHERE id = 10'))->toBe('unpaid')
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM invoice_credit'))->toBe(0)
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM client_balance'))->toBe(0)
        ->and($levels)->toBe([]);

    expect($service->applyCredit($invoice, 4.0))->toBeTrue()
        ->and($dbal->fetchOne('SELECT status FROM invoice WHERE id = 10'))->toBe('paid')
        ->and((float) $dbal->fetchOne('SELECT SUM(amount) FROM invoice_credit WHERE invoice_id = 10'))->toBe(4.0)
        ->and((float) $dbal->fetchOne('SELECT SUM(amount) FROM client_balance WHERE client_id = 20'))->toBe(-4.0)
        ->and($levels)->toBe([0]);
});

test('a part refund keeps the invoice paid, can go to credit, the last part marks it refunded, and the client gets a refund email', function (float $refunded, ?float $amount, bool $toCredit, ?string $error, string $status): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 20, 'status' => 'paid', 'currency' => 'USD', 'serie' => 'CF', 'nr' => 7, 'taxrate' => '0', 'paid_at' => '2026-10-01 00:00:00'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $di = container();
    $di['dbal']->shouldReceive('fetchOne')->with('SELECT status FROM invoice WHERE id = ?', [10])->andReturn('paid');
    $di['dbal']->shouldReceive('fetchOne')->with('SELECT refund FROM invoice WHERE id = ?', [10])->andReturn($refunded);
    $di['db']->shouldReceive('getCell')->andReturn(false);
    $system = Mockery::mock(SystemService::class);
    $system->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $system->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn('5');
    // As WHMCS "Invoice Refund Confirmation": one email per refund, for the credit note's amount.
    $sent = [];
    $email = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->andReturnUsing(function (array $mail) use (&$sent): bool {
        $sent[] = $mail;

        return true;
    });
    $di['mod_service'] = $di->protect(moduleService(['system' => $system, 'email' => $email]));
    $creditNote = new Model_Invoice();
    $creditNote->loadBean(new Tests\Helpers\DummyBean());
    $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 10)->andReturn($invoice);
    $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 99)->andReturn($creditNote);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->andReturnUsing(fn (Model_Invoice $i): float => $i === $creditNote ? -($amount ?? 15.0 - $refunded) : 15.0);
    $service->shouldReceive('toApiArray')->andReturn(['id' => 10, 'serie_nr' => 'CF7', 'client' => []]);
    $service->shouldReceive('getTax')->andReturn(0.0);
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
    $service->shouldReceive('countIncome', 'addNote');
    if ($error !== null) {
        $service->shouldNotReceive('creditNote');
    } else {
        $service->shouldReceive('creditNote')->once()->with(10, 'Refund of invoice CF00007', $amount ?? 15.0 - $refunded, false, Mockery::any(), null, $amount ?? 15.0 - $refunded)->andReturn(99);
    }
    if ($toCredit && $error === null) {
        $di['dbal']->shouldReceive('insert')->once()->with('client_balance', Mockery::on(fn (array $row): bool => $row['amount'] === $amount && $row['rel_id'] === '99' && $row['client_id'] === 20));
        // CF-476: noted on the invoice, so its income keeps what went back to credit.
        $di['dbal']->shouldReceive('insert')->once()->with('extension_meta', Mockery::on(fn (array $row): bool => $row['rel_id'] === '10' && $row['meta_key'] === Service::REFUND_TO_CREDIT && $row['meta_value'] === (string) $amount));
    } else {
        $di['dbal']->shouldNotReceive('insert');
    }
    $service->setDi($di);

    if ($error !== null) {
        expect(fn () => $service->refundInvoice($invoice, null, $amount, $toCredit))->toThrow(ClientFence\InformationException::class, $error);
    } else {
        expect($service->refundInvoice($invoice, null, $amount, $toCredit))->toBe(99)
            ->and($invoice->refund)->toBe(round($refunded + ($amount ?? 15.0 - $refunded), 2))
            ->and($sent)->toHaveCount(1)
            ->and($sent[0]['code'])->toBe('mod_invoice_refunded')
            ->and($sent[0]['to_client'])->toBe(20)
            ->and($sent[0]['refund'])->toBe(['amount' => $amount ?? 15.0 - $refunded, 'to_credit' => $toCredit]);
    }
    expect($invoice->status)->toBe($status);
})->with([
    'part to credit' => [0.0, 5.0, true, null, 'paid'],
    'more than is left' => [10.0, 6.0, false, 'You can refund at most 5.00 USD', 'paid'],
    'the rest' => [10.0, null, false, null, 'refunded'],
]);

test('a full Add funds refund the client has spent is refused before anything is written', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 7, 'status' => 'paid', 'currency' => 'USD'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->type = Model_InvoiceItem::TYPE_DEPOSIT;
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('getTotalWithTax')->andReturn(10.0);
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturn(true);
    // 6.00 of the 10.00 it added is spent or applied to another invoice.
    $service->shouldReceive('getFreeCredit')->with(7)->andReturn(4.0);
    $service->shouldReceive('toApiArray')->andReturn([]);
    $itemService = Mockery::mock(ServiceInvoiceItem::class);
    $itemService->shouldReceive('getTotalWithTax')->andReturn(10.0);
    $system = Mockery::mock(SystemService::class);
    $system->shouldReceive('getParamValue')->andReturn('credit_note');
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('find')->andReturn([$item]);
    $db->shouldReceive('getAll')->andReturn([]);
    $db->shouldNotReceive('dispense', 'store');
    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): Mockery\MockInterface => $sub === 'InvoiceItem' ? $itemService : $system);
    $events = Mockery::mock(ClientFence\EventManager::class);
    $events->shouldReceive('fire');
    $di['events_manager'] = $events;
    $service->setDi($di);

    expect(fn () => $service->refundInvoice($invoice))->toThrow(ClientFence\InformationException::class, 'the client has spent it');
});

test('a refund sent back through PayPal notes its refund ID, and a refused one records nothing and emails no one', function (bool $accepted, string $adapterClass = Payment_Adapter_PayPalEmail::class, string $gateway = 'PayPal', string $label = 'PayPal'): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 10, 'client_id' => 20, 'status' => 'paid', 'currency' => 'USD', 'serie' => 'CF', 'nr' => 7, 'taxrate' => '0', 'paid_at' => '2026-10-01 00:00:00'] as $key => $value) {
        $invoice->{$key} = $value;
    }
    $di = container();
    $di['dbal']->shouldReceive('fetchOne')->with('SELECT status FROM invoice WHERE id = ?', [10])->andReturn('paid');
    $di['dbal']->shouldReceive('fetchOne')->with('SELECT refund FROM invoice WHERE id = ?', [10])->andReturn(0.0);
    // The credit note is written inside this transaction, so a refused refund rolls it back.
    $di['dbal']->shouldReceive('transactional')->once()->andReturnUsing(fn (callable $work): mixed => $work());
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db']->shouldReceive('getCell')->andReturn(false);
    $system = Mockery::mock(SystemService::class);
    $system->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $system->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn('5');
    $email = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->times($accepted ? 1 : 0)->andReturnTrue();
    $di['mod_service'] = $di->protect(moduleService(['system' => $system, 'email' => $email]));
    $creditNote = new Model_Invoice();
    $creditNote->loadBean(new Tests\Helpers\DummyBean());
    $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 10)->andReturn($invoice);
    $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 99)->andReturn($creditNote);
    $adapter = Mockery::mock($adapterClass);
    $refund = $adapter->shouldReceive('refundPayment')->once()->with('97452580WT6535333', 5.0, 'USD');
    $accepted ? $refund->andReturn('1JU08902781691411') : $refund->andThrow(new ClientFence\InformationException('PayPal did not refund payment 97452580WT6535333: refused'));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('gatewayRefundPayment')->with($invoice, 5.0)->andReturn(['transaction' => '97452580WT6535333', 'adapter' => $adapter, 'gateway' => $gateway]);
    $service->shouldReceive('getTotalWithTax')->andReturnUsing(fn (Model_Invoice $i): float => $i === $creditNote ? -5.0 : 15.0);
    $service->shouldReceive('toApiArray')->andReturn(['id' => 10, 'serie_nr' => 'CF7', 'client' => []]);
    $service->shouldReceive('getTax')->andReturn(0.0);
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
    $service->shouldReceive('countIncome');
    $service->shouldReceive('creditNote')->once()->andReturn(99);
    $service->shouldReceive('addNote')->times($accepted ? 1 : 0)->with($creditNote, $label . ' refund 1JU08902781691411 of payment 97452580WT6535333.');
    $service->setDi($di);

    expect(fn () => $service->refundInvoice($invoice, null, 5.0, true, true))->toThrow(ClientFence\InformationException::class, 'cannot also be sent back');
    if ($accepted) {
        expect($service->refundInvoice($invoice, null, 5.0, false, true))->toBe(99);
    } else {
        expect(fn () => $service->refundInvoice($invoice, null, 5.0, false, true))->toThrow(ClientFence\InformationException::class, 'PayPal did not refund payment');
    }
})->with([
    'accepted' => [true],
    'refused' => [false],
    'PayPal renamed by staff' => [true, Payment_Adapter_PayPalAutoPay::class, 'Cards'],
    'another gateway' => [true, Payment_Adapter_Mollie::class, 'Mollie', 'Mollie'],
]);

test('a gateway refund goes against a payment with enough left, as WHMCS refunds a transaction', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $di = container();
    // Two PayPal payments, the newest (4.00) already refunded in full from ClientFence.
    $di['dbal']->shouldReceive('fetchAllAssociative')->andReturn([
        ['id' => 2, 'txn_id' => 'NEWEST00000001', 'gateway_id' => 7, 'amount' => '4.00'],
        ['id' => 1, 'txn_id' => 'OLDEST00000001', 'gateway_id' => 7, 'amount' => '6.00'],
    ]);
    $di['dbal']->shouldReceive('fetchFirstColumn')->with('SELECT id FROM invoice WHERE notes LIKE ?', ['% of payment NEWEST00000001.%'])->andReturn([50]);
    $di['dbal']->shouldReceive('fetchFirstColumn')->with('SELECT id FROM invoice WHERE notes LIKE ?', ['% of payment OLDEST00000001.%'])->andReturn([]);
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->id = 7;
    $gateway->name = 'PayPal';
    $creditNote = new Model_Invoice();
    $creditNote->loadBean(new Tests\Helpers\DummyBean());
    $di['db']->shouldReceive('load')->with('PayGateway', 7)->andReturn($gateway);
    $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 50)->andReturn($creditNote);
    $adapter = new Payment_Adapter_PayPalEmail(['email' => 'merchant@example.com', 'test_mode' => false, 'api_client_id' => 'id', 'api_secret' => 'secret']);
    $payGateway = Mockery::mock(ServicePayGateway::class);
    $payGateway->shouldReceive('getPaymentAdapter')->andReturn($adapter);
    $di['mod_service'] = $di->protect(fn () => $payGateway);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->with($creditNote)->andReturn(-4.0);
    $service->setDi($di);

    expect($service->gatewayRefundPayment($invoice, 6.0))->toMatchArray(['transaction' => 'OLDEST00000001', 'left' => 6.0])
        ->and($service->gatewayRefundPayment($invoice, 6.01))->toBeNull()
        ->and($service->gatewayRefundPayment($invoice))->toMatchArray(['transaction' => 'OLDEST00000001', 'gateway' => 'PayPal', 'left' => 6.0]);
});

test('a Stripe payment can be refunded only with a successful provider status', function (string $status, string $transactionId, bool $refundable): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, notes TEXT)');
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, txn_id TEXT, gateway_id INTEGER, status TEXT, txn_status TEXT, amount REAL)');
    // Keep the local status processed to test the provider status filter on its own.
    $db->executeStatement("INSERT INTO `transaction` VALUES (1, 10, ?, 7, 'processed', ?, 12.50)", [$transactionId, $status]);
    $di = container();
    $di['dbal'] = $db;
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->id = 7;
    $gateway->name = 'Stripe';
    $di['db']->allows('load')->with('PayGateway', 7)->andReturn($gateway);
    $adapter = Mockery::mock(Payment_Adapter_Stripe::class);
    $payGateway = Mockery::mock(ServicePayGateway::class);
    $payGateway->allows('getPaymentAdapter')->with($gateway)->andReturn($adapter);
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $payGateway]));
    $service = new Service();
    $service->setDi($di);

    expect($service->gatewayRefundPayment($invoice))->toBe($refundable ? ['transaction' => $transactionId, 'adapter' => $adapter, 'gateway' => 'Stripe', 'left' => 12.5] : null);
})->with([
    'succeeded' => ['succeeded', 'pi_1Example', true],
    'invoice.paid' => ['invoice.paid', 'in_1Example', true],
    'invoice.payment_succeeded' => ['invoice.payment_succeeded', 'in_1Example', true],
    'invoice_payment.paid' => ['invoice_payment.paid', 'in_1Example', true],
    'processing' => ['processing', 'pi_1Example', false],
    'payment_intent.payment_failed' => ['payment_intent.payment_failed', 'pi_1Example', false],
]);

test('a list of statuses finds those invoices of the client only, and only real statuses reach the SQL', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, approved INTEGER)');
    $db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER)');
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY)');
    foreach ([[1, 1, 'canceled'], [2, 1, 'refunded'], [3, 1, 'paid'], [4, 1, 'unpaid'], [5, 2, 'canceled'], [6, 2, 'refunded']] as [$id, $clientId, $status]) {
        $db->insert('invoice', ['id' => $id, 'client_id' => $clientId, 'status' => $status, 'approved' => 1]);
    }
    $service = new Service();
    $service->setDi(container());

    // The client list call's filters (Invoice\Api\Client::get_list): the signed-in client and approved invoices.
    [$sql, $params] = $service->getSearchQuery(['client_id' => 1, 'approved' => true, 'status' => ['canceled', 'refunded', "x') OR ('1"]]);

    expect($db->fetchFirstColumn($sql, $params))->toEqual([2, 1]);
});

test('the dashboard overdue filter lists and counts only issued overdue invoices once', function (): void {
    $db = new PDO('sqlite::memory:');
    $db->sqliteCreateFunction('CURDATE', fn (): string => '2026-12-14', 0);
    $db->exec('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, approved INTEGER, due_at TEXT)');
    $db->exec('CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, task TEXT)');
    $db->exec('CREATE TABLE client (id INTEGER PRIMARY KEY)');
    $db->exec("INSERT INTO invoice VALUES
        (1, 1, 'unpaid', 1, '2026-12-13 23:59:59'),
        (2, 1, 'unpaid', 1, '2026-12-15'),
        (3, 1, 'paid', 1, '2026-12-13'),
        (4, 1, 'unpaid', 0, '2026-12-13'),
        (5, 1, 'unpaid', 1, NULL),
        (6, 1, 'unpaid', 1, '2026-12-13'),
        (7, 1, 'unpaid', 1, '2026-12-14 00:00:00'),
        (8, 1, 'unpaid', 1, '2026-12-13'),
        (9, 1, 'unpaid', 1, '2026-12-13'),
        (10, 1, 'unpaid', 1, '2026-12-13'),
        (11, 1, 'unpaid', 1, '2026-12-13')"); // 7 is due today: overdue from tomorrow (CF-775)
    $db->exec("INSERT INTO invoice_item VALUES (1, 'order', ''), (1, 'order', ''), (6, 'deposit', 'mass_pay:1'), (10, 'deposit', 'mass_pay:9')");
    // CF-810: a payment still clearing on #8, and on the Mass Pay invoice (#10) that lists #9; the one on #11 failed.
    $db->exec('CREATE TABLE "transaction" (invoice_id INTEGER, status TEXT, txn_status TEXT, created_at TEXT)');
    $db->exec("INSERT INTO \"transaction\" VALUES (8, 'received', 'processing', datetime('now')), (10, 'received', 'processing', datetime('now')), (11, 'error', 'failed', datetime('now'))");
    [$sql, , $count] = (new Service())->getSearchQuery(['status' => 'overdue']);

    expect($db->query($sql)->fetchAll(PDO::FETCH_COLUMN))->toEqualCanonicalizing([1, 11])
        ->and($db->query($count)->fetchColumn())->toBe(2);
});

test('keeps a purchase order number short and empty as none (GitHub #31)', function (): void {
    expect(Service::poNumber('  PO 12  '))->toBe('PO 12')
        ->and(Service::poNumber('   '))->toBeNull()
        ->and(Service::poNumber(null))->toBeNull()
        ->and(mb_strlen((string) Service::poNumber(str_repeat('é', 70))))->toBe(64);
});

/** CF-179: an approved, unpaid invoice #4 of client #7, the extension_meta table in SQLite and the emails sent. */
function notSentSetup(array &$sent): array
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, client_id INTEGER, extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT, meta_value TEXT, created_at TEXT, updated_at TEXT)');
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 4;
    $invoice->client_id = 7;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    $email = Mockery::mock(EmailService::class);
    $email->shouldReceive('sendTemplate')->andReturnUsing(function (array $e) use (&$sent): bool {
        $sent[] = $e['code'];

        return true;
    });
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->andReturn(['id' => 4]);
    $service->shouldReceive('getInvoicePdfAttachment')->andReturnNull();
    $service->shouldReceive('extendInvoiceHashLifetime');
    $di = container();
    $di['dbal'] = $db;
    $di['db']->shouldReceive('load')->with('Invoice', 4)->andReturn($invoice);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(moduleService(['invoice' => $service, 'email' => $email]));
    $service->setDi($di);

    return [$di, $service, $invoice];
}

test('an invoice approved without its email is not sent until Send invoice sends the created email once (CF-179)', function (): void {
    $sent = [];
    [$di, $service, $invoice] = notSentSetup($sent);
    $event = Mockery::mock(ClientFence\Event::class);
    $event->shouldReceive('getDi')->andReturn($di);
    $event->shouldReceive('getParameters')->andReturn(['id' => 4, 'total' => 50, 'status' => 'unpaid', 'client' => ['id' => 7], 'skip_email' => true]);

    Service::onAfterAdminInvoiceApprove($event);
    expect($sent)->toBe([])
        ->and($service->isInvoiceNotSent($invoice))->toBeTrue();

    expect($service->sendInvoice($invoice))->toBeTrue()
        ->and($sent)->toBe(['mod_invoice_created'])
        ->and($service->isInvoiceNotSent($invoice))->toBeFalse();
});

test('Send invoice refuses a draft or a paid invoice (CF-179)', function (int $approved, string $status): void {
    $sent = [];
    [, $service, $invoice] = notSentSetup($sent);
    $invoice->approved = $approved;
    $invoice->status = $status;

    expect(fn () => $service->sendInvoice($invoice))->toThrow(ClientFence\InformationException::class);
    expect($sent)->toBe([]);
})->with([
    'draft' => [0, Model_Invoice::STATUS_UNPAID],
    'paid' => [1, Model_Invoice::STATUS_PAID],
]);

test('an unpaid invoice lowered to what was paid on it is paid from those payments', function (string $status, float $paid, float $due, bool $pays): void {
    $service = Mockery::mock(ClientFence\Mod\Invoice\Service::class)->makePartial();
    $service->allows('getAmountPaid')->andReturn($paid);
    $service->allows('getBalanceDue')->andReturn($due);
    $service->shouldReceive('tryPayWithCredits')->times($pays ? 1 : 0)->andReturnTrue();
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->status = $status;

    $service->payIfCovered($invoice);
})->with([
    'covered by its payments' => ['unpaid', 80.0, 0.0, true],
    'still due' => ['unpaid', 30.0, 20.0, false],
    'nothing paid on it' => ['unpaid', 0.0, 0.0, false],
    'already paid' => ['paid', 60.0, 0.0, false],
]);

test('a renewal invoice takes the free credit that does not cover it', function (float $free, ?float $applied, bool $refused): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 10;
    $invoice->client_id = 20;
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getBalanceDue')->andReturn(10.0);
    $service->shouldReceive('getFreeCredit')->with(20)->andReturn($free);
    if ($applied === null) {
        $service->shouldNotReceive('applyCredit');
    } else {
        $call = $service->shouldReceive('applyCredit')->once()->with($invoice, $applied);
        $refused ? $call->andThrow(new ClientFence\InformationException('another currency')) : $call->andReturnTrue();
    }

    (new ReflectionMethod(Service::class, 'applyPartCreditToRenewal'))->invoke($service, $invoice);
})->with([
    'part of the invoice' => [4.0, 4.0, false],
    'covers it: paid from credit on approval' => [12.0, null, false],
    'no credit' => [0.0, null, false],
    'old debt' => [-5.0, null, false],
    'credit in another currency' => [4.0, 4.0, true],
]);

test('the invoice PDF has its title and signature in the PDF\'s language and the seller\'s name in the client\'s (forum #181)', function (): void {
    $system = Mockery::mock(SystemService::class);
    $system->expects('getCompany')->with(null)->andReturn(['name' => 'Northstar Hosting Ltd', 'invoice_title' => 'Tax Invoice', 'signature' => 'Thanks']);
    $system->expects('getCompany')->with('de_DE')->andReturn(['name' => 'Nordstern Hosting', 'invoice_title' => 'Steuerrechnung', 'signature' => 'Danke']);
    $system->allows('getParamValue')->andReturn('A4');
    $tax = Mockery::mock(ClientFence\Mod\Invoice\ServiceTax::class);
    $tax->allows('displayName')->andReturn('');
    $twig = Mockery::mock(Twig\Environment::class);
    $twig->allows('setLoader');
    // The footer the template gets, then stop.
    $twig->allows('render')->andReturnUsing(fn (string $template, array $vars): never => throw new RuntimeException(json_encode([$vars['footer']['company_name'], $vars['footer']['invoice_title'], $vars['footer']['signature']], JSON_UNESCAPED_UNICODE)));
    $factory = Mockery::mock(ClientFence\Twig\TwigFactory::class);
    $factory->allows('createBaseEnvironment')->andReturn($twig);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $sub === 'Tax' ? $tax : $system);
    $di['twig_factory'] = $factory;
    $pdf = Mockery::mock(Dompdf\Dompdf::class)->shouldIgnoreMissing();
    $pdf->allows('getOptions')->andReturn(new Dompdf\Options());
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->setDi($di);
    $service->allows('getPdfTemplate')->andReturn('custom-invoice.twig');
    $service->allows('getPdfCss')->andReturn('');
    $service->allows('createPdfGenerator')->andReturn($pdf);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->currency = 'EUR';

    expect(fn () => (new ReflectionMethod(Service::class, 'renderInvoicePdfContent'))->invoke($service, $invoice, ['client' => ['lang' => '']], 'de_DE'))
        ->toThrow(RuntimeException::class, '["Northstar Hosting Ltd","Steuerrechnung","Danke"]');
});

test('a new tax rate that is no number is refused before the invoice changes; one kept from before does not block the save (CF-852)', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows(['pricesIncludeTax' => false, 'toApiArray' => []]);
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->allows('transaction')->andReturnUsing(static fn (callable $work): mixed => $work());
    $di['db']->shouldReceive('store')->once();
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $service->setDi($di);
    $invoice = Tests\Helpers\model(Model_Invoice::class, ['id' => 5, 'client_id' => 3, 'status' => Model_Invoice::STATUS_UNPAID, 'taxrate' => '7.5']);
    $save = fn (array $data) => (new ReflectionMethod(Service::class, 'updateInvoiceLocked'))->invoke($service, $invoice, $data);

    expect(fn () => $save(['taxrate' => '7,5']))->toThrow(ClientFence\InformationException::class, 'Tax Rate must be a valid number.')
        ->and(fn () => $save(['taxrate' => '101']))->toThrow(ClientFence\InformationException::class, 'The tax rate must be a number from 0 to 100.')
        ->and($invoice->taxrate)->toBe('7.5');
    $invoice->taxrate = '20%';
    $save(['taxrate' => '20%', 'notes' => 'Changed']);
    expect($invoice->notes)->toBe('Changed');
});
