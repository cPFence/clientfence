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
use ClientFence\Mod\Invoice\Service as InvoiceService;
use ClientFence\Mod\Invoice\ServiceInvoiceItem;
use ClientFence\Mod\Order\Service as OrderService;
use ClientFence\Mod\Product\Service as ProductService;

use function Tests\Helpers\container;
use function Tests\Helpers\model;
use function Tests\Helpers\moduleService;

test('gets dependency injection container', function (): void {
    $service = new ServiceInvoiceItem();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toBe($di);
});

test('marks item as paid', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('creditInvoiceItem')
        ->atLeast()->once();
    $serviceMock->shouldReceive('getOrderId')
        ->atLeast()->once()
        ->andReturn(1);

    $clientOrder = new Model_ClientOrder();
    $clientOrder->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('unsetUnpaidInvoice')
        ->with($clientOrder);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once();
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($clientOrder);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);
    $serviceMock->setDi($di);

    $serviceMock->markAsPaid($invoiceItemModel);
});

test('returns true when executing task on already executed item', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->status = Model_InvoiceItem::STATUS_EXECUTED;

    $result = $service->executeTask($invoiceItemModel);
    expect($result)->toBeTrue();
});

test('records failure when executing task for order type with client order not found', function (): void {
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->type = Model_InvoiceItem::TYPE_ORDER;
    $invoiceItemModel->status = Model_InvoiceItem::STATUS_PENDING_SETUP;
    $invoiceItemModel->attempts = 0;
    $orderId = 22;

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderId')
        ->atLeast()->once()
        ->andReturn($orderId);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn(null);
    // A single failed attempt doesn't reach MAX_TASK_ATTEMPTS, so the item stays pending, just
    // with its attempt counter incremented -- the exception is caught, not propagated.
    $dbMock->shouldReceive('store')->once();

    $di = container();
    $di['db'] = $dbMock;
    $serviceMock->setDi($di);

    $serviceMock->executeTask($invoiceItemModel);

    expect($invoiceItemModel->attempts)->toBe(1)
        ->and($invoiceItemModel->status)->toBe(Model_InvoiceItem::STATUS_PENDING_SETUP);
});

test('an order line another run already executed is not run again', function (): void {
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->id = 30;
    $item->type = Model_InvoiceItem::TYPE_ORDER;
    $item->task = Model_InvoiceItem::TASK_RENEW;
    $item->rel_id = 22;
    $item->status = Model_InvoiceItem::STATUS_FAILED;

    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('fetchOne')->with('SELECT status FROM invoice_item WHERE id = ?', [30])->andReturn(Model_InvoiceItem::STATUS_EXECUTED);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('load');
    $dbMock->shouldNotReceive('store');
    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbal;
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    expect($service->executeTask($item))->toBeTrue()
        ->and($item->status)->toBe(Model_InvoiceItem::STATUS_EXECUTED);
});

test('a paid renewal never renews a cancelled order', function (): void {
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->type = Model_InvoiceItem::TYPE_ORDER;
    $invoiceItemModel->task = Model_InvoiceItem::TASK_RENEW;
    $invoiceItemModel->status = Model_InvoiceItem::STATUS_PENDING_SETUP;
    $invoiceItemModel->attempts = 0;

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = Model_ClientOrder::STATUS_CANCELED;

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderId')->andReturn(22);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')->with('ClientOrder', 22)->andReturn($order);
    $dbMock->shouldReceive('store')->once();
    $orderService = Mockery::mock();
    $orderService->shouldReceive('saveStatusChange')->once()->with($order, Mockery::pattern('/order is cancelled/'));
    $orderService->shouldNotReceive('renewOrder');
    $orderService->shouldNotReceive('unsuspendFromOrder');

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $serviceMock->setDi($di);

    $serviceMock->executeTask($invoiceItemModel);

    expect($invoiceItemModel->attempts)->toBe(1)
        ->and($invoiceItemModel->status)->toBe(Model_InvoiceItem::STATUS_PENDING_SETUP);
});

test('a paid renewal the registrar takes only later stays queued, also one that had failed (CF-827)', function (): void {
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->type = Model_InvoiceItem::TYPE_ORDER;
    $item->task = Model_InvoiceItem::TASK_RENEW;
    $item->status = Model_InvoiceItem::STATUS_FAILED;
    $item->attempts = 4;
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = Model_ClientOrder::STATUS_FAILED_RENEW;

    $service = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('getOrderId')->andReturn(22);
    $service->shouldNotReceive('markAsExecuted');
    $service->shouldNotReceive('recordTaskFailure');
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('load')->with('ClientOrder', 22)->andReturn($order);
    $db->shouldReceive('store')->twice();
    $orderService = Mockery::mock();
    $orderService->shouldReceive('renewOrder')->once()->andThrow(new ClientFence\InformationException('Only from 2027-11-26.', [], Registrar_Adapter_Openprovider::TOO_EARLY));
    $orderService->shouldReceive('saveStatusChange')->once()->with($order, 'Only from 2027-11-26.');
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    // The failed action of an earlier try is closed.
    $dbal->shouldReceive('executeStatement')->once()->with(Mockery::pattern('/client_order_action_failure/'), Mockery::on(fn (array $p): bool => in_array(22, $p, true) && in_array('renew', $p, true)))->andReturn(1);
    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $service->setDi($di);

    $service->executeTask($item);

    expect($item->status)->toBe(Model_InvoiceItem::STATUS_PENDING_SETUP)
        ->and($item->attempts)->toBe(0)
        ->and($order->status)->toBe(Model_ClientOrder::STATUS_ACTIVE);
});

test('a paid renewal lifts the suspension and renews the order', function (): void {
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->type = Model_InvoiceItem::TYPE_ORDER;
    $invoiceItemModel->task = Model_InvoiceItem::TASK_RENEW;
    $invoiceItemModel->status = Model_InvoiceItem::STATUS_PENDING_SETUP;

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = Model_ClientOrder::STATUS_SUSPENDED;

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderId')->andReturn(22);
    $serviceMock->shouldReceive('markAsExecuted')->once();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')->with('ClientOrder', 22)->andReturn($order);
    $orderService = Mockery::mock();
    $orderService->shouldReceive('unsuspendFromOrder')->once()->with($order);
    $orderService->shouldReceive('renewOrder')->once()->with($order);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $serviceMock->setDi($di);

    $serviceMock->executeTask($invoiceItemModel);
});

// CF-144: a service suspended when its first payment was reversed comes back when the invoice is paid again (not set up twice).
test('a paid activation lifts the suspension a reversed payment left', function (): void {
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->type = Model_InvoiceItem::TYPE_ORDER;
    $invoiceItemModel->task = Model_InvoiceItem::TASK_ACTIVATE;
    $invoiceItemModel->status = Model_InvoiceItem::STATUS_PENDING_SETUP;

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = Model_ClientOrder::STATUS_SUSPENDED;

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderId')->andReturn(22);
    $serviceMock->shouldReceive('markAsExecuted')->once();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')->with('ClientOrder', 22)->andReturn($order);
    $orderService = Mockery::mock();
    $orderService->shouldReceive('unsuspendFromOrder')->once()->with($order);
    $orderService->shouldNotReceive('activateOrder');

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $serviceMock->setDi($di);

    $serviceMock->executeTask($invoiceItemModel);
});

test('a failed activation note ends with one full stop', function (): void {
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->type = Model_InvoiceItem::TYPE_ORDER;
    $invoiceItemModel->task = Model_InvoiceItem::TASK_ACTIVATE;
    $invoiceItemModel->status = Model_InvoiceItem::STATUS_PENDING_SETUP;

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = Model_ClientOrder::STATUS_PENDING_SETUP;
    $order->product_id = 5;

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderId')->andReturn(22);
    $serviceMock->shouldReceive('recordTaskFailure')->once();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')->with('ClientOrder', 22)->andReturn($order);
    $product = Mockery::mock();
    $product->shouldReceive('getSetup')->andReturn(ClientFence\Mod\Product\Service::SETUP_AFTER_PAYMENT);
    $service = Mockery::mock();
    $service->shouldReceive('findProductById')->with(5)->andReturn($product);
    $service->shouldReceive('activateOrder')->andThrow(new Exception('The registrar refused the domain.'));
    $service->shouldReceive('saveStatusChange')->once()->with($order, 'Order could not be activated due to error: The registrar refused the domain.');

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $service);
    $serviceMock->setDi($di);

    $serviceMock->executeTask($invoiceItemModel);
});

test('executes task for hook call type', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->type = Model_InvoiceItem::TYPE_HOOK_CALL;
    $invoiceItemModel->rel_id = '{}';

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsExecuted')
        ->atLeast()->once();

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->atLeast()->once();

    $di = container();
    $di['events_manager'] = $eventManagerMock;
    $serviceMock->setDi($di);

    $serviceMock->executeTask($invoiceItemModel);
});

test('executes task for deposit type', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->type = Model_InvoiceItem::TYPE_DEPOSIT;

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());

    $di = container();
    $dbMock = Mockery::mock('ClientFence\Database');
    $di['db'] = $dbMock;

    $clientServiceMock = Mockery::mock(ClientService::class);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($clientServiceMock) {
        if ($serviceName == 'Client') {
            return $clientServiceMock;
        }
    });

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsExecuted')
        ->atLeast()->once();
    $serviceMock->setDi($di);

    $serviceMock->executeTask($invoiceItemModel);
});

test('executes task for custom type', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->type = Model_InvoiceItem::TYPE_CUSTOM;

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsExecuted')
        ->atLeast()->once();

    $serviceMock->executeTask($invoiceItemModel);
});

test('adds new item', function (): void {
    $service = new ServiceInvoiceItem();
    $data = [
        'title' => 'Discount',
        'price' => -10,
    ];
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $newId = 1;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($invoiceItemModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn($newId);

    $periodMock = Mockery::mock('ClientFence\Period');

    $di = container();
    $di['db'] = $dbMock;

    $service->setDi($di);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $result = $service->addNew($invoiceModel, $data);
    expect($result)->toBeInt()->toBe($newId);
    expect($invoiceItemModel->price)->toBe(-10.0);
});

test('adds new item rejects deposit line types', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('dispense', 'store');

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect(fn (): int => $service->addNew($invoiceModel, ['title' => 'Add funds', 'price' => 10, 'type' => Model_InvoiceItem::TYPE_DEPOSIT]))
        ->toThrow(ClientFence\InformationException::class, 'Add Funds flow');
});

test('gets total', function (): void {
    $service = new ServiceInvoiceItem();
    $price = 5;
    $quantity = 3;
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->price = $price;
    $invoiceItemModel->quantity = $quantity;

    $expected = $price * $quantity;

    $result = $service->getTotal($invoiceItemModel);
    expect($result)->toBeFloat();
    expect($result)->toEqual($expected);
});

test('gets tax', function (): void {
    $service = new ServiceInvoiceItem();
    $rate = 0.21;
    $price = 12;
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->invoice_id = 2;
    $invoiceItemModel->taxed = true;
    $invoiceItemModel->price = $price;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getCell')
        ->atLeast()->once()
        ->andReturn($rate);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getTax($invoiceItemModel);
    $expected = round($price * $rate / 100, 2);
    expect($result)->toBeFloat();
    expect($result)->toBe($expected);
});

test('gets tax when price is an empty string', function (): void {
    // RedBean hands back an empty string, not null, for an unset float column.
    // getTax() must not choke on that with a "non-numeric value" warning.
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->invoice_id = 2;
    $invoiceItemModel->taxed = true;
    $invoiceItemModel->price = '';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getCell')
        ->never();

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getTax($invoiceItemModel);
    expect($result)->toBe(0);
});

test('returns zero tax when the price is not numeric', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->invoice_id = 2;
    $invoiceItemModel->taxed = true;
    $invoiceItemModel->price = 'not-a-number';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getCell')
        ->never();

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getTax($invoiceItemModel);
    expect($result)->toBe(0);
});

test('returns zero tax when the tax rate is not numeric', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->invoice_id = 2;
    $invoiceItemModel->taxed = true;
    $invoiceItemModel->price = 12;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getCell')
        ->atLeast()->once()
        ->andReturn('not-a-number');

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getTax($invoiceItemModel);
    expect($result)->toBe(0);
});

test('updates an item', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->quantity = 3;

    $data = [
        'title' => 'New Engine',
        'price' => 12,
        'taxed' => true,
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;

    $service->setDi($di);

    $service->update($invoiceItemModel, $data);

    expect($invoiceItemModel->quantity)->toBe(3);
});

test('removes an item', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->invoice_id = 5;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('trash')
        ->atLeast()->once();
    // The invoice changed, so the accounting sync sends it again.
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->expects('executeStatement')->with('UPDATE invoice SET updated_at = ? WHERE id = ?', Mockery::on(fn (array $p): bool => $p[1] === 5));

    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbal;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->remove($invoiceItemModel);
    expect($result)->toBeTrue();
});

test('deleting a promotion discount line gives its reserved use back, and the order\'s first use takes the promotion off the order', function (bool $firstUse, float $setupWaived): void {
    $service = new ServiceInvoiceItem();
    $line = new Model_InvoiceItem();
    $line->loadBean(new Tests\Helpers\DummyBean());
    $line->invoice_id = 5;
    $line->rel_id = 9;
    $line->unit = 'discount';

    $db = Mockery::mock('ClientFence\Database');
    $db->allows('trash');
    $products = Mockery::mock();
    // A free setup checkout waived in the setup line keeps the promotion given: nothing is released.
    $products->expects('releaseReservedPromoRedemptionsForInvoiceLine')->times($setupWaived > 0 ? 0 : 1)->with(5, 9, 'discount line deleted')->andReturn($firstUse);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->allows('executeStatement');
    $dbal->allows('fetchOne')->with('SELECT config FROM client_order WHERE id = ?', [9])->andReturn(json_encode(['discount_setup' => $setupWaived]));
    $dbal->expects('update')->times($firstUse && $setupWaived <= 0 ? 1 : 0)->with('client_order', Mockery::on(fn (array $v): bool => $v['promo_id'] === null && $v['discount'] === 0), ['id' => 9]);

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbal;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (): object => $products);
    $service->setDi($di);

    expect($service->remove($line))->toBeTrue();
})->with(['the order\'s first use' => [true, 0.0], 'a renewal\'s' => [false, 0.0], 'a checkout free setup in the setup line' => [true, 20.0]]);

test('shows the paid period on renewal invoice lines', function (string $task, string $expectedTitle, array $domain = [], ?string $licenceIps = null, bool $overridden = false): void {
    $invoice = model(Model_Invoice::class, ['id' => 10]);
    $client = model(Model_Client::class, ['id' => 7, 'lang' => 'en_US']);
    $order = model(Model_ClientOrder::class, [
        'id' => 22,
        'client_id' => 7,
        'title' => 'example.it',
        'period' => '2Y',
        'expires_at' => '2026-12-01 00:00:00',
        'activated_at' => '2025-12-01 00:00:00',
        'quantity' => 1,
        'service_type' => $domain ? 'domain' : ($licenceIps !== null ? 'license' : 'custom'),
        'service_id' => $domain || $licenceIps !== null ? 5 : null,
    ]);
    $item = model(Model_InvoiceItem::class);

    $di = container();
    if ($domain) {
        $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbal->allows('fetchAssociative')->with('SELECT sld, tld FROM service_domain WHERE id = ?', [5])->andReturn($domain);
        $di['dbal'] = $dbal;
    }
    if ($licenceIps !== null) {
        $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbal->expects('fetchOne')->with('SELECT ips FROM service_license WHERE id = ?', [5])->andReturn($licenceIps);
        $di['dbal'] = $dbal;
    }
    $db = $di['db'];
    $db->allows('load')->with('Client', 7)->andReturn($client);
    $db->allows('dispense')->with('InvoiceItem')->andReturn($item);
    $db->expects('store')->with($item)->andReturnUsing(function (Model_InvoiceItem $stored) use ($expectedTitle): int {
        expect($stored->title)->toBe($expectedTitle);

        return 1;
    });
    $orderService = Mockery::mock(OrderService::class);
    $orderService->allows('setUnpaidInvoice');
    $orderService->allows('orderActivatedAt')->with($order)->andReturn($order->activated_at);
    $orderService->allows('prorataDay')->with($order)->andReturn(0);
    $orderService->allows('periodEnd')->with('1Y', strtotime($order->expires_at), $order->activated_at, 1, 0)
        ->andReturn(strtotime('2027-12-01 00:00:00'));
    $clientService = Mockery::mock(ClientService::class);
    $clientService->allows('isClientTaxable')->andReturn(false);
    $productService = Mockery::mock(ProductService::class);
    if ($overridden) {
        $productService->shouldNotReceive('getRenewalPromoAdjustment', 'getAutoRenewalPromoAdjustment');
    } else {
        $productService->allows(['getRenewalPromoAdjustment' => null, 'getAutoRenewalPromoAdjustment' => null]);
    }
    $di['mod_service'] = $di->protect(moduleService(['order' => $orderService, 'client' => $clientService, 'product' => $productService]));
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->generateFromOrder($invoice, $order, $task, 10.0, ['period' => '1Y', 'overridden' => $overridden]);
})->with([
    'renewal' => [Model_InvoiceItem::TASK_RENEW, 'example.it (Dec 1, 2026 - Nov 30, 2027)'],
    'activation' => [Model_InvoiceItem::TASK_ACTIVATE, 'example.it'],
    // Forum #196: a domain ordered as a registration renews as a renewal.
    'domain renewal' => [Model_InvoiceItem::TASK_RENEW, 'Domain example.it renewal (Dec 1, 2026 - Nov 30, 2027)', ['sld' => 'example', 'tld' => '.it']],
    'domain renewal at an agreed price' => [Model_InvoiceItem::TASK_RENEW, 'Domain example.it renewal (Dec 1, 2026 - Nov 30, 2027)', ['sld' => 'example', 'tld' => '.it'], null, true],
    // CF-457: a licence's line names its server IPs, so two alike licences can be told apart.
    'licence renewal with IPs' => [Model_InvoiceItem::TASK_RENEW, 'example.it, Server IP: 1.2.3.4, 5.6.7.8 (Dec 1, 2026 - Nov 30, 2027)', [], '["1.2.3.4","5.6.7.8"]'],
    'licence renewal without IPs' => [Model_InvoiceItem::TASK_RENEW, 'example.it (Dec 1, 2026 - Nov 30, 2027)', [], '[]'],
    'licence renewal whose IPs do not fit' => [Model_InvoiceItem::TASK_RENEW, 'example.it (Dec 1, 2026 - Nov 30, 2027)', [], json_encode(array_fill(0, 20, '2001:db8::1234:5678'))],
]);

test('generates for add funds', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $amount = 11;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();
    // CF-863: in the client's language.
    $dbMock->shouldReceive('load')->andReturn(model(Model_Client::class, ['id' => 7, 'lang' => 'de_DE']));

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    Tests\Helpers\withCatalogues(static fn () => $service->generateForAddFunds($invoiceModel, $amount));
    expect($invoiceModel->title)->toBe('Guthaben zum Konto hinzufügen');
});

test('credits invoice item', function (): void {
    $service = new ServiceInvoiceItem();
    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotalWithTax')
        ->atLeast()->once()
        ->andReturn(11.2);

    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $clientBalanceModel = new Model_Client();
    $clientBalanceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $callCount = 0;
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturnUsing(function () use ($invoiceModel, $clientModel, &$callCount) {
            return ++$callCount === 1 ? $invoiceModel : $clientModel;
        });
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($clientBalanceModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('addNote')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoiceServiceMock);

    $serviceMock->setDi($di);
    $serviceMock->creditInvoiceItem($invoiceItemModel);
});

test('credits invoice item is idempotent on a duplicate credit', function (): void {
    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotalWithTax')
        ->atLeast()->once()
        ->andReturn(11.2);

    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());
    $clientBalanceModel = new Model_Client();
    $clientBalanceModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $callCount = 0;
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturnUsing(function () use ($invoiceModel, $clientModel, &$callCount) {
            return ++$callCount === 1 ? $invoiceModel : $clientModel;
        });
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($clientBalanceModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andThrow(new RedBeanPHP\RedException('Duplicate entry for uniq_invoice_item_credit'));

    // A prior attempt already credited this item, so the retry must not add a second note.
    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('addNote')->never();

    $loggerMock = Mockery::mock();
    $loggerMock->shouldReceive('setChannel')->with('billing')->andReturnSelf();
    $loggerMock->shouldReceive('info')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = $loggerMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoiceServiceMock);

    $serviceMock->setDi($di);
    $serviceMock->creditInvoiceItem($invoiceItemModel);
});

test('gets total with tax', function (): void {
    $service = new ServiceInvoiceItem();
    $total = 5.0;
    $tax = 0.5;
    $quantity = 3;
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->quantity = $quantity;

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')
        ->atLeast()->once()
        ->andReturn($total);
    $serviceMock->shouldReceive('getTax')
        ->atLeast()->once()
        ->andReturn($tax);

    $result = $serviceMock->getTotalWithTax($invoiceItemModel);
    expect($result)->toBeFloat();
    $expected = $total + $tax * $quantity;
    expect($result)->toBe($expected);
});

test('gets order id', function (): void {
    $service = new ServiceInvoiceItem();
    $orderId = 2;
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceItemModel->rel_id = $orderId;
    $invoiceItemModel->type = Model_InvoiceItem::TYPE_ORDER;

    $result = $service->getOrderId($invoiceItemModel);
    expect($result)->toBeInt()->toBe($orderId);
});

test('returns zero when invoice item type is not order', function (): void {
    $service = new ServiceInvoiceItem();
    $invoiceItemModel = new Model_InvoiceItem();
    $invoiceItemModel->loadBean(new Tests\Helpers\DummyBean());

    $result = $service->getOrderId($invoiceItemModel);
    expect($result)->toBeInt()->toBe(0);
});

test('gets all not execute paid items excluding executed and failed', function (): void {
    $service = new ServiceInvoiceItem();
    $di = container();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->withArgs(fn (string $sql, array $bindings): bool => str_contains($sql, 'NOT IN (:status_executed, :status_failed)')
            && $bindings[':status_executed'] === Model_InvoiceItem::STATUS_EXECUTED
            && $bindings[':status_failed'] === Model_InvoiceItem::STATUS_FAILED)
        ->once()
        ->andReturn([]);

    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getAllNotExecutePaidItems();
    expect($result)->toBeArray();
});

test('gets failed items', function (): void {
    $service = new ServiceInvoiceItem();
    $di = container();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->withArgs(fn (string $sql, array $bindings): bool => str_contains($sql, 'WHERE status = :status')
            && $bindings[':status'] === Model_InvoiceItem::STATUS_FAILED)
        ->once()
        ->andReturn([['id' => 5, 'status' => Model_InvoiceItem::STATUS_FAILED, 'attempts' => 3]]);

    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getFailedItems();
    expect($result)->toBe([['id' => 5, 'status' => Model_InvoiceItem::STATUS_FAILED, 'attempts' => 3]]);
});

test('requeues a failed item, resetting status and attempts', function (): void {
    $service = new ServiceInvoiceItem();
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->id = 7;
    $item->status = Model_InvoiceItem::STATUS_FAILED;
    $item->attempts = 3;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('InvoiceItem', 7, Mockery::any())
        ->andReturn($item);
    $dbMock->shouldReceive('store')->once();

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->requeueItem(7);

    expect($result->status)->toBe(Model_InvoiceItem::STATUS_PENDING_SETUP)
        ->and($result->attempts)->toBe(0);
});

test('requeueItem throws when the item is not in a failed state', function (): void {
    $service = new ServiceInvoiceItem();
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->id = 8;
    $item->status = Model_InvoiceItem::STATUS_PENDING_SETUP;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('InvoiceItem', 8, Mockery::any())
        ->andReturn($item);
    $dbMock->shouldNotReceive('store');

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect(fn (): Model_InvoiceItem => $service->requeueItem(8))
        ->toThrow(ClientFence\InformationException::class, 'Invoice item is not in a failed state');
});
