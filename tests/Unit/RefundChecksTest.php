<?php

declare(strict_types=1);

use ClientFence\Mod\Clientfence\Notifications;
use ClientFence\Mod\Invoice\RefundChecks;
use ClientFence\Mod\Invoice\Service;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;
use function Tests\Helpers\moduleService;

test('a late refund failure adds one note and one staff notice without changing the amount refunded', function (string $txnStatus): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, notes TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, txn_id TEXT, gateway_id INTEGER, status TEXT, txn_status TEXT, amount REAL)');
    $db->executeStatement("INSERT INTO `transaction` VALUES (1, 7, 'tr_1', 3, 'processed', ?, 12.50), (2, 8, 'tr_2', 3, 'processed', 'Completed', 12.50)", [$txnStatus]);
    $db->executeStatement('CREATE TABLE admin (id INTEGER PRIMARY KEY, status TEXT, system_name TEXT)');
    $db->executeStatement("INSERT INTO admin VALUES (1, 'active', NULL)");
    $db->executeStatement('CREATE TABLE ' . Notifications::TABLE . ' (audience TEXT, recipient_id INTEGER, kind TEXT, params TEXT, url TEXT, dedupe TEXT, created_at TEXT, read_at TEXT, UNIQUE (audience, recipient_id, dedupe))');

    $now = date('Y-m-d H:i:s');
    $waiting = "$now: Mollie refund reX1abc! of payment tr_2.       \n";
    $accepted = "$now: Mollie refund re_1%! of payment tr_1.       \n";
    $db->insert('invoice', ['id' => 1, 'status' => 'refunded', 'notes' => $waiting, 'updated_at' => $now]);
    $db->insert('invoice', ['id' => 2, 'status' => 'refunded', 'notes' => $accepted, 'updated_at' => date('Y-m-d H:i:s', strtotime('-46 days'))]);

    $di = container();
    $di['dbal'] = $db;
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getConnection')->andReturn($db);
    $di['em'] = $em;
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->id = 3;
    $gateway->name = 'Mollie';
    $di['db']->allows('load')->with('PayGateway', 3)->andReturn($gateway);
    $di['db']->allows('load')->with('Admin', 1)->andReturn(new Model_Admin());
    $di['db']->allows('getExistingModelById')->with('Invoice', 2)->andReturnUsing(function () use ($db): Model_Invoice {
        $note = new Model_Invoice();
        $note->loadBean(new Tests\Helpers\DummyBean());
        $note->id = 2;
        $note->notes = $db->fetchOne('SELECT notes FROM invoice WHERE id = 2');

        return $note;
    });
    $di['db']->expects('store')->andReturnUsing(fn (Model_Invoice $note): int => $db->update('invoice', ['notes' => $note->notes], ['id' => $note->id]));

    $checkedOn = null;
    $system = Mockery::mock();
    $system->allows('getParamValue')->with('refunds_checked_on')->andReturnUsing(function () use (&$checkedOn): ?string {
        return $checkedOn;
    });
    $system->shouldReceive('setParamValue')->twice()->with('refunds_checked_on', date('Y-m-d'))->andReturnUsing(function (string $param, string $date) use (&$checkedOn): bool {
        $checkedOn = $date;

        return true;
    });
    $adapter = Mockery::mock(Payment_Adapter_Mollie::class);
    $adapter->allows('hasApiKeys')->andReturn(true);
    $adapter->expects('refundFailed')->with('re_1%!', 'tr_1')->andReturn('failed');
    $adapter->shouldReceive('refundFailed')->twice()->with('reX1abc!', 'tr_2')->andReturnNull();
    $gateways = Mockery::mock();
    $gateways->allows('getPaymentAdapter')->with($gateway)->andReturn($adapter);
    $invoices = Mockery::mock(Service::class)->makePartial();
    $invoices->allows('getTotalWithTax')->andReturn(-5.0);
    $invoices->expects('toApiArray')->andReturn(['serie_nr' => 'CN-00002']);
    $invoices->setDi($di);
    $staff = Mockery::mock();
    $staff->expects('hasPermission')->with(Mockery::type(Model_Admin::class), 'invoice')->andReturn(true);
    $di['mod_service'] = $di->protect(moduleService(['system' => $system, 'invoice' => $invoices, 'invoice:paygateway' => $gateways, 'staff' => $staff]));

    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 7;
    expect($invoices->gatewayRefundPayment($invoice)['left'])->toBe(7.5);

    RefundChecks::run($di);
    RefundChecks::run($di);
    $checkedOn = date('Y-m-d', strtotime('-1 day'));
    RefundChecks::run($di);
    RefundChecks::failed($di, 're_1%!', 'failed');

    $notes = $db->fetchOne('SELECT notes FROM invoice WHERE id = 2');
    $failure = 'Refund re_1%! failed at the payment gateway: failed. The client may not have the money: check it with the provider.';
    expect($notes)->toStartWith($accepted)
        ->and(substr_count($notes, $failure))->toBe(1)
        ->and($db->fetchOne('SELECT notes FROM invoice WHERE id = 1'))->toBe($waiting)
        ->and($db->fetchAllAssociative('SELECT audience, kind, params, url, dedupe FROM ' . Notifications::TABLE))->toBe([[
            'audience' => Notifications::STAFF, 'kind' => 'refund_failed', 'params' => '{"number":"CN-00002"}',
            'url' => 'invoice/manage/2', 'dedupe' => 'refund_failed:2',
        ]])
        ->and($invoices->gatewayRefundPayment($invoice)['left'])->toBe(7.5);
})->with(['Completed', 'succeeded']);
