<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Order\Api\Admin;
use ClientFence\Mod\Order\Repository\OrderRepository;
use ClientFence\Mod\Order\Service;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;

test('gets an order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $apiMock->setService($serviceMock);

    $data = ['id' => 1];
    $result = $apiMock->get($data);

    expect($result)->toBeArray();
});

test('an order whose invoice was cancelled on the invoice page has no unpaid invoice, so staff can issue another (CF-895)', function (string $status, ?int $unpaid): void {
    $api = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $api->shouldAllowMockingProtectedMethods();
    $api->shouldReceive('_getOrder')->andReturn(createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 5]));
    $service = Mockery::mock(Service::class);
    $service->shouldReceive('toApiArray')->andReturn(['id' => 5, 'unpaid_invoice_id' => 30]);
    $api->setService($service);
    $api->getDi()['dbal']->shouldReceive('fetchOne')->with(Mockery::type('string'), [30])->andReturn($status);

    expect($api->get(['id' => 5])['unpaid_invoice_id'])->toBe($unpaid);
})->with([['canceled', null], ['unpaid', 30]]);

test('gets a domain order with its next renewal and other orders without it (CF-477)', function (string $type, bool $renewal): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 5]);
    $legacy = Tests\Helpers\model(Model_ClientOrder::class, ['id' => 5]);
    $api = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $api->shouldAllowMockingProtectedMethods();
    $api->shouldReceive('_getOrder')->andReturn($order);
    $service = Mockery::mock(Service::class);
    $service->shouldReceive('toApiArray')->andReturn(['id' => 5, 'service_type' => $type]);
    $service->shouldReceive('renewalWaitsUntil')->times((int) $renewal)->with(5)->andReturn('2027-11-26 14:14:36');
    $api->setService($service);
    $di = $api->getDi();
    $di['db']->shouldReceive('load')->times((int) $renewal)->with('ClientOrder', 5)->andReturn($legacy);
    $invoices = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoices->shouldReceive('domainRenewal')->times((int) $renewal)->with($legacy)->andReturn(['amount' => 27.0, 'years' => 1, 'free' => false]);
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['invoice' => $invoices]));

    $result = $api->get(['id' => 5]);

    expect(array_key_exists('domain_renewal', $result))->toBe($renewal);
    if ($renewal) {
        expect($result['domain_renewal'])->toBe(['amount' => 27.0, 'years' => 1, 'free' => false])
            ->and($result['renewal_waits_until'])->toBe('2027-11-26 14:14:36');
    }
})->with([['domain', true], ['hosting', false]]);

test('gets list of orders', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getSearchQuery')->atLeast()->once()->andReturn(['query', []]);
    $serviceMock->shouldReceive('getBatchForApi')->atLeast()->once()->andReturn([]);

    $paginatorMock = Mockery::mock(ClientFence\Pagination::class);
    $paginatorMock->shouldReceive('getPaginatedResultSet')->atLeast()->once()->andReturn(['list' => []]);

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getConfig')->atLeast()->once()->andReturn(['show_addons' => 0]);

    $di = container();
    $di['pager'] = $paginatorMock;
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $modMock);

    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->get_list([]);

    expect($result)->toBeArray();
});

test('creates an order', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createOrder')->atLeast()->once()->andReturn(1);

    $productModel = new ClientFence\Mod\Product\Entity\Product();
    $productServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($productModel);

    $clientEntity = new ClientFence\Mod\Client\Entity\Client();

    $clientRepoMock = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('find')->with(1)->once()->andReturn($clientEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Client\Entity\Client::class)
        ->once()
        ->andReturn($clientRepoMock);

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'product' => $productServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $api->setDi($di);
    $api->setService($serviceMock);

    $data = ['client_id' => 1, 'product_id' => 1];
    $result = $api->create($data);

    expect($result)->toBeInt();
    expect($result)->toBe(1);
});

test('rejects marking an order invoice paid when staff have invoice access without management permission', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createOrder')->never();

    $staffServiceMock = Mockery::mock(ClientFence\Mod\Staff\Service::class)->makePartial();
    $staffServiceMock->shouldReceive('hasPermission')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('hasPermission')
        ->with(Mockery::any(), 'invoice', 'manage_invoices', null)
        ->andReturn(false);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'staff' => $staffServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->create([
        'client_id' => 1,
        'product_id' => 1,
        'invoice_option' => 'issue-invoice',
        'mark_invoice_paid' => 1,
        'gateway_id' => 5,
    ]))->toThrow(ClientFence\InformationException::class, 'invoice.manage_invoices');
});

test('create_many refuses to mark an invoice paid without its permission or without an invoice', function (bool $canPay, array $data, string $message): void {
    $api = apiEndpoint(new Admin());
    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('staffOrder')->never();
    $staffServiceMock = Mockery::mock(ClientFence\Mod\Staff\Service::class)->makePartial();
    $staffServiceMock->shouldReceive('hasPermission')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('hasPermission')->with(Mockery::any(), 'invoice', 'manage_invoices', null)->andReturn($canPay);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'staff' => $staffServiceMock,
        'cart' => $cartServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });
    $api->setDi($di);

    expect(fn () => $api->create_many(['client_id' => 1, 'items' => [['product_id' => 1]], 'mark_invoice_paid' => 1, 'gateway_id' => 5] + $data))
        ->toThrow(ClientFence\InformationException::class, $message);
})->with([
    'no permission' => [false, [], 'invoice.manage_invoices'],
    'no invoice' => [true, ['invoice' => 0], 'requires the order to issue an invoice'],
]);

test('uses invoice service to validate mark paid request when permission granted', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createOrder')
        ->once()
        ->with(
            Mockery::type(ClientFence\Mod\Client\Entity\Client::class),
            Mockery::type(ClientFence\Mod\Product\Entity\Product::class),
            Mockery::on(fn (array $data): bool => $data['gateway_id'] === 5
                && $data['invoice_option'] === 'issue-invoice'
                && $data['mark_invoice_paid'] === true)
        )
        ->andReturn(55);

    $staffServiceMock = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffServiceMock->shouldReceive('hasPermission')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->byDefault()
        ->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('invoice', 'manage_invoices', null, Mockery::any());

    $payGateway = new Model_PayGateway();
    $payGateway->loadBean(new Tests\Helpers\DummyBean());

    $invoiceServiceMock = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('validateAdminMarkAsPaidRequest')
        ->once()
        ->with(Mockery::on(fn (array $data): bool => $data['gateway_id'] === 5
            && $data['invoice_option'] === 'issue-invoice'
            && $data['mark_invoice_paid'] === true))
        ->andReturn($payGateway);

    $productModel = new ClientFence\Mod\Product\Entity\Product();

    $productServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($productModel);

    $clientEntity = new ClientFence\Mod\Client\Entity\Client();

    $clientRepoMock = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('find')->with(1)->once()->andReturn($clientEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Client\Entity\Client::class)
        ->once()
        ->andReturn($clientRepoMock);

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'staff' => $staffServiceMock,
        'invoice' => $invoiceServiceMock,
        'product' => $productServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->create([
        'client_id' => 1,
        'product_id' => 1,
        'invoice_option' => 'issue-invoice',
        'mark_invoice_paid' => 1,
        'gateway_id' => 5,
    ]);

    expect($result)->toBe(55);
});

test('rejects invalid invoice payment payload before order creation', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createOrder')->never();

    $staffServiceMock = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffServiceMock->shouldReceive('hasPermission')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->byDefault()
        ->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('invoice', 'manage_invoices', null, Mockery::any());

    $invoiceServiceMock = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('validateAdminMarkAsPaidRequest')
        ->once()
        ->andThrow(new ClientFence\InformationException('Transaction ID is required when using the Custom payment gateway.'));

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'staff' => $staffServiceMock,
        'invoice' => $invoiceServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->create([
        'client_id' => 1,
        'product_id' => 1,
        'invoice_option' => 'issue-invoice',
        'mark_invoice_paid' => 1,
        'gateway_id' => 5,
    ]))->toThrow(ClientFence\InformationException::class, 'Transaction ID is required when using the Custom payment gateway.');
});

test('updates an order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('updateOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = ['client_id' => 1, 'product_id' => 1];
    $result = $apiMock->update($data);

    expect($result)->toBeTrue();
});

test('activates an order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('activateOrder')->once()->with($order, ['by_staff' => true, 'client_id' => 1, 'product_id' => 1])->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = ['client_id' => 1, 'product_id' => 1];
    $result = $apiMock->activate($data);

    expect($result)->toBeTrue();
});

test('renew applies a waiting paid renewal line instead of renewing again', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 7, 'status' => 'failed_renew']);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->andReturn($order);
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('applyPaidRenewal')->once()->with(7)->andReturn(true);
    $serviceMock->shouldNotReceive('renewOrder');
    $apiMock->setService($serviceMock);

    expect($apiMock->renew([]))->toBeTrue()
        ->and($apiMock->getDi()['events_manager']->events)->toBe([['event' => 'onBeforeStaffOrderRenew', 'params' => ['id' => 7]]]);
});

test('renews an order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('applyPaidRenewal')->once()->andReturn(false);
    $serviceMock->shouldReceive('renewOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);
    // QA r6 U-04: a renewal with no paid invoice is marked as time staff added without a payment.
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER, name TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($dbal);
    $apiMock->getDi()['em'] = $em;

    $data = [];
    $result = $apiMock->renew($data);

    expect($result)->toBeTrue()
        ->and($dbal->fetchOne('SELECT name FROM client_order_meta'))->toBeFalse();
});

test('renewing a pending setup order delegates to activate', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, ['status' => ClientFence\Mod\Order\Entity\Order::STATUS_PENDING_SETUP]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);
    $apiMock->shouldReceive('activate')->atLeast()->once()->andReturn(true);

    $data = [];
    $result = $apiMock->renew($data);

    expect($result)->toBeTrue()
        ->and($apiMock->getDi()['events_manager']->events)->toBeEmpty();
});

test('suspends an order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('suspendFromOrder')->atLeast()->once()->andReturn(true);

    $di = container();
    $apiMock->setDi($di);
    $apiMock->setService($serviceMock);

    $data = [];
    $result = $apiMock->suspend($data);

    expect($result)->toBeTrue();
});

test('unsuspends a suspended order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, ['status' => ClientFence\Mod\Order\Entity\Order::STATUS_SUSPENDED]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('applyPaidRenewal')->once()->andReturn(false);
    $serviceMock->shouldReceive('unsuspendFromOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];
    $result = $apiMock->unsuspend($data);

    expect($result)->toBeTrue();
});

test('throws exception when unsuspending non-suspended order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, ['status' => ClientFence\Mod\Order\Entity\Order::STATUS_ACTIVE]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('unsuspendFromOrder')->never()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];

    expect(fn () => $apiMock->unsuspend($data))->toThrow(ClientFence\Exception::class);
});

test('cancels an order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('scheduleCancellationFromOrder')
        ->once()
        ->with($order, 'Customer request')
        ->andReturn(true);

    $di = container();
    $apiMock->setDi($di);
    $apiMock->setService($serviceMock);

    $data = ['reason' => 'Customer request', 'cancel_at_period_end' => '1'];
    $result = $apiMock->cancel($data);

    expect($result)->toBeTrue();
});

test('cancels an order immediately when cancellation timing is omitted', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $api = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $api->shouldAllowMockingProtectedMethods();
    $api->shouldReceive('_getOrder')->once()->andReturn($order);

    $service = Mockery::mock(Service::class);
    $service->shouldReceive('cancelFromOrder')
        ->once()
        ->with($order, 'Customer request', false, true)
        ->andReturn(true);

    $api->setService($service);

    expect($api->cancel(['reason' => 'Customer request']))->toBeTrue();
});

test('checks whether an order supports cancellation at period end', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $api = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $api->shouldAllowMockingProtectedMethods();
    $api->shouldReceive('_getOrder')->once()->andReturn($order);

    $legacyOrder = new Model_ClientOrder();
    $legacyOrder->loadBean(new Tests\Helpers\DummyBean(['id' => 1]));
    $service = Mockery::mock(Service::class);
    $service->shouldReceive('getLegacyOrder')->once()->with($order)->andReturn($legacyOrder);
    $service->shouldReceive('canCancelAtPeriodEnd')->once()->with($legacyOrder)->andReturn(true);

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->once()->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $module) => $staffService);
    $api->setDi($di);
    $api->setService($service);

    expect($api->can_cancel_at_period_end(['id' => 1]))->toBeTrue();
});

test('uncancels a canceled order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 7, 'status' => ClientFence\Mod\Order\Entity\Order::STATUS_CANCELED]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('uncancelFromOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);
    // QA r10 C-1: the new period from today is time no invoice paid for.
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER, name TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($dbal);
    $apiMock->getDi()['em'] = $em;

    $data = [];
    $result = $apiMock->uncancel($data);

    expect($result)->toBeTrue()
        ->and($dbal->fetchFirstColumn('SELECT name FROM client_order_meta WHERE client_order_id = 7'))->toBe([]);
});

test('throws exception when uncanceling non-canceled order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, ['status' => ClientFence\Mod\Order\Entity\Order::STATUS_ACTIVE]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('uncancelFromOrder')->never()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];

    expect(fn () => $apiMock->uncancel($data))->toThrow(ClientFence\Exception::class);
});

test('deletes an order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('deleteFromOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];
    $result = $apiMock->delete($data);

    expect($result)->toBeTrue();
});

test('deletes an order with addons', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('deleteFromOrder')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('getOrderAddonsList')->atLeast()->once()->andReturn([createEntity(ClientFence\Mod\Order\Entity\Order::class)]);

    $apiMock->setService($serviceMock);

    $data = ['delete_addons' => true];
    $result = $apiMock->delete($data);

    expect($result)->toBeTrue();
});

test('batch suspends expired orders', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('batchSuspendExpired')->atLeast()->once()->andReturn(true);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->batch_suspend_expired($data);

    expect($result)->toBeTrue();
});

test('batch cancels suspended orders', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('batchCancelSuspended')->atLeast()->once()->andReturn(true);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->batch_cancel_suspended($data);

    expect($result)->toBeTrue();
});

test('batch cancels unpaid orders', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('batchCancelUnpaid')->atLeast()->once()->andReturn(true);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->batch_cancel_unpaid($data);

    expect($result)->toBeTrue();
});

test('updates order config', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('updateOrderConfig')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = ['config' => []];
    $result = $apiMock->update_config($data);

    expect($result)->toBeTrue();
});

test('throws exception when config is not set', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('updateOrderConfig')->never()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];

    expect(fn () => $apiMock->update_config($data))->toThrow(ClientFence\Exception::class);
});

test('gets order service', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);

    $admin = new Model_Admin();
    $admin->loadBean(new Tests\Helpers\DummyBean(['id' => 1]));

    $apiMock->setService($serviceMock);
    $apiMock->setIdentity($admin);

    $data = ['id' => 1];
    $result = $apiMock->service($data);

    expect($result)->toBeArray();
});

test('gets order status history', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getOrderStatusSearchQuery')->atLeast()->once()->andReturn(['query', []]);

    $paginatorMock = Mockery::mock(ClientFence\Pagination::class);
    $paginatorMock->shouldReceive('getPaginatedResultSet')->atLeast()->once()->andReturn([]);

    $di = container();
    $di['pager'] = $paginatorMock;

    $apiMock->setDi($di);
    $apiMock->setService($serviceMock);

    $result = $apiMock->status_history_get_list([]);

    expect($result)->toBeArray();
});

test('adds order status history', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('orderStatusAdd')->atLeast()->once()->andReturn(true);

    $di = container();
    $apiMock->setDi($di);
    $apiMock->setService($serviceMock);

    $data = ['status' => ClientFence\Mod\Order\Entity\Order::STATUS_ACTIVE];
    $result = $apiMock->status_history_add($data);

    expect($result)->toBeTrue();
});

test('deletes order status history', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('orderStatusRm')->atLeast()->once()->andReturn(true);

    $di = container();
    $api->setDi($di);
    $api->setService($serviceMock);

    $data = ['id' => 1];
    $result = $api->status_history_delete($data);

    expect($result)->toBeTrue();
});

test('gets statuses', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('counter')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);

    $result = $api->get_statuses();

    expect($result)->toBeArray();
});

test('gets invoice options', function (): void {
    $api = apiEndpoint(new Admin());
    $result = $api->get_invoice_options([]);

    expect($result)->toBeArray();
});

test('gets status pairs', function (): void {
    $api = apiEndpoint(new Admin());
    $result = $api->get_status_pairs([]);

    expect($result)->toBeArray();
});

test('gets addons for an order', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getOrderAddonsList')->atLeast()->once()->andReturn([createEntity(ClientFence\Mod\Order\Entity\Order::class)]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $apiMock->setService($serviceMock);

    $data = ['status' => ClientFence\Mod\Order\Entity\Order::STATUS_ACTIVE];
    $result = $apiMock->addons($data);

    expect($result)->toBeArray();
    expect($result[0])->toBeArray();
});

test('gets an order via getOrder', function (): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 1]);
    $orderRepository = Mockery::mock(OrderRepository::class);
    $orderRepository->shouldReceive('find')->once()->with(1)->andReturn($order);

    $api = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $api->shouldAllowMockingProtectedMethods();
    $api->shouldReceive('getOrderRepository')->once()->andReturn($orderRepository);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);

    $data = ['id' => 1];
    $api->get($data);
});

test('batch deletes orders', function (): void {
    $api = apiEndpoint(new Admin());

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('delete')->atLeast()->once()->andReturn(true);

    $di = container();
    $apiMock->setDi($di);

    $result = $apiMock->batch_delete(['ids' => [1, 2, 3]]);

    expect($result)->toBeTrue();
});

test('export_csv requires both view and export permissions', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('exportCSV')->never();

    $di = container();
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('order', 'view', null, Mockery::any())
        ->andThrow(new ClientFence\InformationException('You need the "order.view" permission to perform this action', [], 403));

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->export_csv(['headers' => ['id']]))
        ->toThrow(ClientFence\InformationException::class);
});

test('export_csv delegates to service when permissions granted', function (): void {
    $api = apiEndpoint(new Admin());

    $response = new Symfony\Component\HttpFoundation\Response('id,status', 200, ['Content-Type' => 'text/csv']);
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('exportCSV')
        ->once()
        ->with(['id'])
        ->andReturn($response);

    $di = container();
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('order', 'view', null, Mockery::any())
        ->andReturn(true)
        ->ordered();
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('order', 'export', null, Mockery::any())
        ->andReturn(true)
        ->ordered();

    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->export_csv(['headers' => ['id']]);

    expect($result)->toBeInstanceOf(Symfony\Component\HttpFoundation\Response::class);
});

test('first payment is the service lines on its first invoice: price, setup fee and discount, with tax when prices include it', function (bool $inclusive, float $amount, float $three, float $six, float $hundred): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT)');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, currency TEXT, taxrate TEXT, tax_adjust REAL DEFAULT 0)');
    $db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id TEXT, price REAL, quantity INTEGER, taxed INTEGER)');
    $db->executeStatement("INSERT INTO setting (param, value) VALUES ('tax_enabled', '1'), ('tax_inclusive', ?)", [$inclusive ? '1' : '0']);
    $db->executeStatement("INSERT INTO invoice VALUES (10, 'EUR', '20', 0), (11, 'EUR', '20', 0), (12, 'EUR', '20', 0), (13, 'EUR', '19', 0.59)");
    // The order line and its discount are taxed, the setup fee not; another service and a later renewal are left out.
    $db->executeStatement("INSERT INTO invoice_item (invoice_id, type, rel_id, price, quantity, taxed) VALUES
        (10, 'order', '7', 20, 1, 1), (10, 'custom', '7', -2, 1, 1), (10, 'custom', '7', 5, 1, 0), (10, 'order', '8', 99, 1, 1), (11, 'order', '7', 20, 1, 1)");
    // Three at 10.00 and three at 20.00 with the tax in it, on one invoice: 8.33 and 16.67 net each.
    $db->executeStatement("INSERT INTO invoice_item (invoice_id, type, rel_id, price, quantity, taxed) VALUES (12, 'order', '20', 8.33, 3, 1), (12, 'order', '21', 16.67, 3, 1)");
    // A hundred at 9.99 with 19% in it: 8.39 net each (9.98 with tax), and the invoice's 0.59 of rounding makes 999.00.
    $db->executeStatement("INSERT INTO invoice_item (invoice_id, type, rel_id, price, quantity, taxed) VALUES (13, 'order', '22', 8.39, 100, 1)");
    $api = apiEndpoint(new Admin());
    $di = $api->getDi();
    $di['dbal'] = $db;
    $invoices = new ClientFence\Mod\Invoice\Service();
    $invoices->setDi($di);
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => $name === 'Invoice' ? $invoices : $services($name, $sub));
    $api->setDi($di);

    expect($api->first_payment(['id' => 7]))->toBe(['amount' => $amount, 'currency' => 'EUR', 'invoice_id' => 10])
        ->and($api->first_payment(['id' => 20])['amount'])->toBe($three)
        ->and($api->first_payment(['id' => 21])['amount'])->toBe($six)
        ->and($api->first_payment(['id' => 22])['amount'])->toBe($hundred)
        ->and($api->first_payment(['id' => 9]))->toBeNull();
})->with(['tax on top' => [false, 23.0, 24.99, 50.01, 839.0], 'prices include tax' => [true, 26.6, 30.0, 60.0, 999.0]]);
