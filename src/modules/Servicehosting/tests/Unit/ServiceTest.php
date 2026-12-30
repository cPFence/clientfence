<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Servicehosting\Service;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;

/** ClientFence: a stand-in for the install's encryption (ServerSecrets.php). */
function hostingTestCrypt(): object
{
    return new class {
        public function encrypt(string $text): string
        {
            return 'enc(' . $text . ')';
        }

        public function decrypt(?string $text): string|false
        {
            // Like ClientFence\Crypt, the result is trimmed.
            return is_string($text) && str_starts_with($text, 'enc(') ? trim(substr($text, 4, -1)) : false;
        }
    };
}

test('batch enriches hosting accounts with orders and clients', function (): void {
    $service = new Service();
    $account = [
        'id' => 10,
        'sld' => 'example',
        'tld' => '.com',
        'client_id' => 7,
        'service_hosting_server_id' => 2,
        'service_hosting_hp_id' => 3,
        'reseller' => 0,
        'ip' => '192.0.2.10',
        'username' => 'example',
        'created_at' => '2026-07-19 10:00:00',
        'updated_at' => '2026-07-19 10:01:00',
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->once()
        ->with(Mockery::pattern('/FROM client_order/'), ['hosting', 10])
        ->andReturn([['id' => 50, 'service_id' => 10]]);
    $dbMock->shouldNotReceive('findOne');
    $dbMock->shouldNotReceive('dispense');

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getBatchForApi')
        ->once()
        ->with([50], Mockery::type(Model_Admin::class))
        ->andReturn([[
            'id' => 50,
            'service_id' => 10,
            'title' => 'Example hosting',
            'client' => ['id' => 7, 'email' => 'client@example.com'],
        ]]);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(moduleService(['order' => $orderService]));
    $service->setDi($di);

    $admin = new Model_Admin();
    $admin->loadBean(new Tests\Helpers\DummyBean());
    $result = $service->getAccountsBatchForApi([$account], $admin);

    expect($result[0])
        ->toMatchArray([
            'id' => 10,
            'server_id' => 2,
            'plan_id' => 3,
            'client' => ['id' => 7, 'email' => 'client@example.com'],
            'order' => ['id' => 50, 'service_id' => 10, 'title' => 'Example hosting'],
        ])
        ->and($result[0]['order'])->not->toHaveKey('client');
});

test('batch returns hosting accounts without orders', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->once()->andReturn([]);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getAccountsBatchForApi([[
        'id' => 10,
        'sld' => 'example',
        'tld' => '.com',
        'client_id' => 7,
        'service_hosting_server_id' => 2,
        'service_hosting_hp_id' => 3,
        'reseller' => 0,
    ]]);

    expect($result[0]['order'])->toBeNull()
        ->and($result[0])->not->toHaveKey('client');
});

test('validate order data', function (string $field, string $exceptionMessage, int $excCode): void {
    $service = new Service();
    $data = [
        'server_id' => 1,
        'hosting_plan_id' => 2,
        'sld' => 'great',
        'tld' => 'com',
    ];

    unset($data[$field]);

    try {
        $service->validateOrderData($data);
        expect(true)->toBeFalse('Expected ClientFence\Exception was not thrown.');
    } catch (ClientFence\Exception $e) {
        expect($e->getMessage())->toBe($exceptionMessage);
        expect($e->getCode())->toBe($excCode);
    }
})->with([
    ['server_id', 'Hosting product is not configured completely. Configure server for hosting product.', 701],
    ['hosting_plan_id', 'Hosting product is not configured completely. Configure hosting plan for hosting product.', 702],
    ['sld', 'Domain name is invalid.', 703],
    ['tld', 'Domain extension is invalid.', 704],
]);

test('action create', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $confArr = [
        'server_id' => 1,
        'hosting_plan_id' => 2,
        'sld' => 'great',
        'tld' => 'com',
    ];
    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getConfig')->atLeast()->once()->andReturn($confArr);

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = $confArr['server_id'];
    $hostingPlansModel = new Model_ServiceHostingHp();
    $hostingPlansModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingPlansModel->id = $confArr['hosting_plan_id'];
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn($hostingServerModel, $hostingPlansModel);
    $dbMock->shouldReceive('getCell')->once()->andReturn(0);

    $servhostingModel = new Model_ServiceHosting();
    $servhostingModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock->shouldReceive('dispense')->atLeast()->once()->andReturn($servhostingModel);

    $newserviceHostingId = 4;
    $dbMock->shouldReceive('store')->atLeast()->once()->andReturn($newserviceHostingId);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    $service->action_create($orderModel);

    expect($servhostingModel->service_hosting_server_id)->toBe($confArr['server_id']);
    expect($servhostingModel->service_hosting_hp_id)->toBe($confArr['hosting_plan_id']);
    expect($servhostingModel->sld)->toBe($confArr['sld']);
    expect($servhostingModel->tld)->toBe($confArr['tld']);
});

test('action create uses the product server if the group is missing', function (bool $groupExists, int $serverId): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $plan = new Model_ServiceHostingHp();
    $plan->loadBean(new Tests\Helpers\DummyBean());
    $plan->id = 3;
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = $serverId;
    $server->max_accounts = 1;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $di = container();
    $db = $di['db'] = Mockery::mock(ClientFence\Database::class);
    $db->expects('getCell')->andReturn(0);
    $db->expects('getExistingModelById')->with('ServiceHostingHp', 3, Mockery::any())->andReturn($plan);
    if ($groupExists) {
        $db->expects('load')->with('ServiceHostingServer', $serverId)->andReturn($server);
        $di['dbal']->expects('fetchOne')->with(Mockery::any(), [$serverId])->andReturn(0);
    } else {
        $db->expects('getExistingModelById')->with('ServiceHostingServer', $serverId, Mockery::any())->andReturn($server);
    }
    $db->expects('dispense')->with('ServiceHosting')->andReturn($model);
    $db->expects('store')->with($model);
    $di['dbal']->expects('fetchAssociative')->with('SELECT fill_type, servers FROM service_hosting_server_group WHERE id = ?', [4])
        ->andReturn($groupExists ? ['fill_type' => 'least', 'servers' => '[2]'] : false);
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->expects('getConfig')->with($order)->andReturn(['server_id' => 1, 'server_group_id' => 4, 'hosting_plan_id' => 3, 'sld' => 'site', 'tld' => '.example']);
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service = new Service();
    $service->setDi($di);

    expect($service->action_create($order)->service_hosting_server_id)->toBe($serverId);
})->with([
    'group exists' => [true, 2],
    'group missing' => [false, 1],
]);

test('action create refuses a plan bound to another server after its group is deleted', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = 1;
    $server->active = 1;
    $plan = new Model_ServiceHostingHp();
    $plan->loadBean(new Tests\Helpers\DummyBean());
    $plan->id = 3;
    $plan->config = '{"server_id":2}';

    $di = container();
    $db = $di['db'] = Mockery::mock(ClientFence\Database::class);
    $db->expects('getCell')->andReturn(0);
    $db->expects('getExistingModelById')->with('ServiceHostingServer', 1, Mockery::any())->andReturn($server);
    $db->expects('getExistingModelById')->with('ServiceHostingHp', 3, Mockery::any())->andReturn($plan);
    $db->shouldNotReceive('store');
    $di['dbal']->expects('fetchAssociative')->with('SELECT fill_type, servers FROM service_hosting_server_group WHERE id = ?', [4])->andReturn(false);
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->expects('getConfig')->with($order)->andReturn(['server_id' => 1, 'server_group_id' => 4, 'hosting_plan_id' => 3, 'sld' => 'site', 'tld' => '.example']);
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->action_create($order))->toThrow(ClientFence\InformationException::class, 'This hosting plan belongs to another server.');
});

test('action create accepts a full active direct server and refuses an inactive one', function (int $active): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = 1;
    $server->active = $active;
    $server->max_accounts = 2;
    $plan = new Model_ServiceHostingHp();
    $plan->loadBean(new Tests\Helpers\DummyBean());
    $plan->id = 2;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getConfig')->once()->with($order)->andReturn(['server_id' => 1, 'hosting_plan_id' => 2, 'sld' => 'site', 'tld' => 'test']);
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getCell')->once()->andReturn(0);
    $db->shouldReceive('getExistingModelById')->once()->with('ServiceHostingServer', 1, Mockery::any())->andReturn($server);
    $db->shouldReceive('getExistingModelById')->with('ServiceHostingHp', 2, Mockery::any())->andReturn($plan);
    $db->shouldReceive('dispense')->times($active)->with('ServiceHosting')->andReturn($model);
    $db->shouldReceive('store')->times($active)->with($model);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchOne')->with(Mockery::any(), [1])->andReturn(2);

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service = new Service();
    $service->setDi($di);

    if ($active === 0) {
        expect(fn () => $service->action_create($order))->toThrow(ClientFence\InformationException::class, 'This hosting plan cannot be ordered right now. Please contact us.');
    } else {
        expect($service->action_create($order)->service_hosting_server_id)->toBe(1);
    }
})->with(['inactive server' => 0, 'full active server' => 1]);

// ClientFence: "already set up" (Add New Order, Orders > Move services) links an existing account: a full or switched-off server takes it.
test('action create stores an already set up account on an inactive or full server', function (int $active, int $maxAccounts): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->client_id = 5;
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = 1;
    $server->active = $active;
    $server->max_accounts = $maxAccounts;
    $hp = new Model_ServiceHostingHp();
    $hp->loadBean(new Tests\Helpers\DummyBean());
    $hp->id = 2;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getConfig')->once()->with($order)->andReturn(['server_id' => 1, 'hosting_plan_id' => 2, 'sld' => 'site', 'tld' => 'test', 'import' => true]);
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getCell')->once()->andReturn(0);
    $db->shouldReceive('getExistingModelById')->andReturn($server, $hp);
    $db->shouldReceive('dispense')->once()->andReturn($model);
    $db->shouldReceive('store')->once()->andReturn(4);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchOne')->andReturn(2);

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service = new Service();
    $service->setDi($di);

    expect($service->action_create($order))->toBe($model)
        ->and($model->service_hosting_server_id)->toBe(1);
})->with([
    'inactive server' => [0, 0],
    'full server' => [1, 2],
]);

test('uncancel of an already set up order accepts a full active server and refuses an inactive one', function (int $active): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->service_hosting_server_id = 2;
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = 2;
    $server->active = $active;
    $server->max_accounts = 2;

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getConfig')->once()->with($order)->andReturn(['server_id' => 1, 'hosting_plan_id' => 2, 'sld' => 'site', 'tld' => 'test', 'import' => true]);
    $orderService->shouldReceive('getOrderService')->once()->with($order)->andReturn($model);
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getCell')->once()->andReturn(0);
    $db->shouldReceive('getExistingModelById')->with('ServiceHostingServer', 2, 'Server not found')->andReturn($server);
    $db->shouldNotReceive('dispense');
    $db->shouldReceive('store')->times($active)->with($model);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchOne')->with(Mockery::any(), [2])->andReturn(2);

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $manager = Mockery::mock(Server_Manager_Custom::class);
    $manager->shouldReceive('getPasswordLength')->andReturn(12);
    $manager->shouldReceive('createAccount')->times($active)->andReturn(true);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerManager')->with($server)->andReturn($manager);
    $service->shouldReceive('_getAM')->with($model, null, false)->andReturn([$manager, new Server_Account()]);
    $service->setDi($di);

    if ($active === 0) {
        expect(fn () => $service->action_uncancel($order))->toThrow(ClientFence\InformationException::class, 'This hosting plan cannot be ordered right now. Please contact us.');
    } else {
        expect($service->action_uncancel($order))->toBeTrue();
    }
})->with(['inactive server' => 0, 'full active server' => 1]);

test('action renew', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $hostingServiceModel = new Model_ServiceHosting();
    $hostingServiceModel->loadBean(new Tests\Helpers\DummyBean());
    // A provisioned account: it has its login on the server.
    $hostingServiceModel->username = 'client1';

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($hostingServiceModel);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    $result = $service->action_renew($orderModel);
    expect($result)->toBeTrue();
});

test('action renew refuses an account that was never created on the server', function (): void {
    // ClientFence: renewing it would mark the order active with nothing provisioned.
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 7;

    $hostingServiceModel = new Model_ServiceHosting();
    $hostingServiceModel->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($hostingServiceModel);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('store');

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    expect(fn (): bool => $service->action_renew($orderModel))
        ->toThrow(ClientFence\Exception::class, 'Order 7 has no hosting account on the server yet. Activate the order first.');
});

test('action renew order without active service', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 1;

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    expect(fn (): bool => $service->action_renew($orderModel))
        ->toThrow(ClientFence\Exception::class, sprintf('Order %d has no active service', $orderModel->id));
});

test('action activate requires a username for imports on managers without account lookup', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->service_hosting_server_id = 1;
    $model->sld = 'site';
    $model->tld = '.example';
    $server = new Model_ServiceHostingServer();

    $di = container();
    $db = $di['db'] = Mockery::mock(ClientFence\Database::class);
    $db->expects('getExistingModelById')->with('ServiceHostingServer', 1, 'Server not found')->andReturn($server);
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->expects('getOrderService')->with($order)->andReturn($model);
    $orderService->expects('getConfig')->with($order)->andReturn(['import' => true]);
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $manager = Mockery::mock(Server_Manager_Custom::class);
    $manager->expects('getPasswordLength')->andReturn(12);
    $manager->shouldNotReceive('generateUsername');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->expects('getServerManager')->with($server)->andReturn($manager);
    $service->setDi($di);

    expect(fn () => $service->action_activate($order))
        ->toThrow(ClientFence\InformationException::class, 'Enter the username of this hosting account first (Server and Username on its hosting tab).');
});

test('action activate stores the created panel subscription id', function (): void {
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->sld = 'example';
    $model->tld = '.com';

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);
    $orderServiceMock->shouldReceive('getConfig')->atLeast()->once()->andReturn([]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->with('ServiceHostingServer', Mockery::any(), Mockery::any())->andReturn($hostingServerModel);
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('getPasswordLength')->atLeast()->once()->andReturn(12);
    $serverManagerMock->shouldReceive('generateUsername')->atLeast()->once()->with('example.com')->andReturn('example');

    $adapterMock = Mockery::mock('\Server_Manager_Custom');
    $adapterMock->shouldReceive('createAccount')->once()->andReturnUsing(function (Server_Account $account): bool {
        $account->setPanelOrgId('B')->setPanelSubscriptionId(7);

        return true;
    });

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);
    $serviceMock->shouldReceive('_getAM')->once()->andReturn([$adapterMock, new Server_Account()]);
    $serviceMock->setDi($di);

    $result = $serviceMock->action_activate($orderModel);

    expect($result)->toBe(['username' => 'example'])
        ->and($model->username)->toBe('example')
        ->and($model->panel_subscription_id)->toBe(7)
        ->and($model->panel_org_id)->toBe('B');
});

// A failed Enhance create leaves the login it made; the order records it so a retry trusts that login.
test('action activate records the panel login a failed create made', function (?string $created): void {
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 12;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->sld = 'example';
    $model->tld = '.com';

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->andReturn($model);
    $orderServiceMock->shouldReceive('getConfig')->andReturn([]);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')->andReturn(new Model_ServiceHostingServer());
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $created === null
        ? $dbal->shouldNotReceive('insert')
        : $dbal->shouldReceive('insert')->once()->with('client_order_meta', Mockery::on(fn (array $row): bool => $row['client_order_id'] === 12 && $row['name'] === Service::META_PANEL_LOGIN && $row['value'] === 'n@example.test'));
    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('getPasswordLength')->andReturn(12);
    $serverManagerMock->shouldReceive('generateUsername')->andReturn('example');
    $adapterMock = Mockery::mock(Server_Manager_Enhance::class);
    $adapterMock->shouldReceive('createAccount')->once()->andThrow(new Server_Exception('plan limit'));
    $adapterMock->shouldReceive('createdLogin')->andReturn($created);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getServerManager')->andReturn($serverManagerMock);
    $serviceMock->shouldReceive('_getAM')->once()->andReturn([$adapterMock, new Server_Account()]);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->action_activate($orderModel))->toThrow(Server_Exception::class, 'plan limit');
})->with(['a login it made' => ['N@example.test'], 'no login made' => [null]]);

test('a listener refuses a new hosting account before the server is asked', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 12;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 3;

    $di = container();
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->shouldReceive('getExistingModelById')->andReturn(new Model_ServiceHostingServer());
    $di['db']->shouldNotReceive('store');
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getOrderService')->andReturn($model);
    $orderService->shouldReceive('getConfig')->andReturn([]);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $di['events_manager'] = Mockery::mock(ClientFence\EventManager::class);
    $di['events_manager']->shouldReceive('fire')->once()
        ->with(['event' => 'onBeforeServicehostingAccountCreate', 'params' => ['order_id' => 12, 'service_id' => 3]])
        ->andThrow(new ClientFence\InformationException('Not now.'));
    $manager = Mockery::mock(Server_Manager_Custom::class);
    $manager->shouldReceive('getPasswordLength')->andReturn(12);
    $manager->shouldReceive('generateUsername')->andReturn('example');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerManager')->andReturn($manager);
    $service->shouldNotReceive('_getAM');
    $service->setDi($di);

    expect(fn () => $service->action_activate($order))->toThrow(ClientFence\InformationException::class, 'Not now.');
});

abstract class OneCustomerManager extends Server_Manager
{
    public const true ONE_CUSTOMER_PER_CLIENT = true;
}

test('a panel with one customer per client gets the customer of the client\'s earlier account on the server', function (string $class, ?string $given): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 12;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 5;
    $model->client_id = 7;
    $model->service_hosting_server_id = 2;
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());

    $di = container();
    $di['dbal'] = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $di['dbal']->executeStatement('CREATE TABLE service_hosting (id INTEGER PRIMARY KEY, client_id INTEGER, service_hosting_server_id INTEGER, panel_org_id TEXT)');
    // This client's two accounts, one on another server, another client's account, and the new order.
    foreach ([[1, 7, 2, '31'], [2, 7, 3, '32'], [3, 8, 2, '33'], [5, 7, 2, null]] as $row) {
        $di['dbal']->insert('service_hosting', array_combine(['id', 'client_id', 'service_hosting_server_id', 'panel_org_id'], $row));
    }
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->shouldReceive('getExistingModelById')->andReturn($server);
    $di['db']->shouldReceive('store')->once();
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getOrderService')->andReturn($model);
    $orderService->shouldReceive('getConfig')->andReturn([]);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $di['events_manager'] = Mockery::mock(ClientFence\EventManager::class);
    $di['events_manager']->shouldReceive('fire')->once();
    $manager = Mockery::mock($class);
    $manager->shouldReceive('getPasswordLength')->andReturn(12);
    $manager->shouldReceive('generateUsername')->andReturn('example');
    $manager->shouldReceive('createAccount')->once()->andReturnUsing(function (Server_Account $account) use ($given): bool {
        expect($account->getPanelOrgId())->toBe($given);
        $account->setUsername('billing@example.test');

        return true;
    });
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerManager')->andReturn($manager);
    $service->shouldReceive('_getAM')->andReturn([$manager, (new Server_Account())->setUsername('example')]);
    $service->setDi($di);

    expect($service->action_activate($order))->toBe(['username' => 'billing@example.test'])
        ->and($model->panel_org_id)->toBe($given);
})->with([
    'one customer per client' => [OneCustomerManager::class, '31'],
    'one customer per account' => [Server_Manager_Custom::class, null],
]);

test('action activate does not recreate an account that was already provisioned', function (): void {
    // Regression test: if a previous activation attempt already created the
    // account on the server (its username was persisted), retrying must not
    // call createAccount() again - the account already exists remotely and
    // doing so only fails with a duplicate-account server error.
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->sld = 'example';
    $model->tld = '.com';
    $model->username = 'example';

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);
    $orderServiceMock->shouldReceive('getConfig')->atLeast()->once()->andReturn([]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->with('ServiceHostingServer', Mockery::any(), Mockery::any())->andReturn($hostingServerModel);
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('getPasswordLength')->atLeast()->once()->andReturn(12);
    $serverManagerMock->shouldNotReceive('generateUsername');

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);
    $serviceMock->shouldNotReceive('_getAM');
    $serviceMock->setDi($di);

    $result = $serviceMock->action_activate($orderModel);

    expect($result)->toBe(['username' => 'example']);
});

test('action suspend', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('suspendAccount')->atLeast()->once();
    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $serviceMock->setDi($di);
    $result = $serviceMock->action_suspend($orderModel);
    expect($result)->toBeTrue();
});

test('action suspend order without active service', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 1;

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    expect(fn (): bool => $service->action_suspend($orderModel))
        ->toThrow(ClientFence\Exception::class, sprintf('Order %d has no active service', $orderModel->id));
});

test('action unsuspend', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('unsuspendAccount')->atLeast()->once();
    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $serviceMock->setDi($di);
    $result = $serviceMock->action_unsuspend($orderModel);
    expect($result)->toBeTrue();
});

test('action unsuspend order without active service', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 1;

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    expect(fn (): bool => $service->action_unsuspend($orderModel))
        ->toThrow(ClientFence\Exception::class, sprintf('Order %d has no active service', $orderModel->id));
});

test('action cancel', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->username = 'example';

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('cancelAccount')->atLeast()->once();
    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $serviceMock->setDi($di);
    $result = $serviceMock->action_cancel($orderModel);
    expect($result)->toBeTrue();
});

test('suspend, unsuspend and cancel on an inactive server reach the manager unless the server is held', function (bool $held): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = Model_ClientOrder::STATUS_ACTIVE;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->sld = 'site';
    $model->tld = '.example';
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->email_approved = 1;
    $plan = new Model_ServiceHostingHp();
    $plan->loadBean(new Tests\Helpers\DummyBean());
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->active = '0';
    $server->held = $held ? '1' : '0';

    $manager = Mockery::mock(Server_Manager_Custom::class);
    $di = container();
    $db = $di['db'] = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->with('ServiceHostingHp', Mockery::any(), Mockery::any())->andReturn($plan);
    $db->shouldReceive('getExistingModelById')->with('ServiceHostingServer', Mockery::any(), Mockery::any())->andReturn($server);
    $db->shouldReceive('getExistingModelById')->with('Client', Mockery::any(), Mockery::any())->andReturn($client);
    $db->shouldReceive('store')->times($held ? 0 : 3)->with($model);
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getOrderService')->with($order)->andReturn($model);
    $orderService->shouldReceive('getServiceOrder')->with($model)->andReturnNull();
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerManager')->with($server)->times($held ? 0 : 3)->andReturn($manager);
    $service->setDi($di);

    foreach (['suspend', 'unsuspend', 'cancel'] as $action) {
        $method = 'action_' . $action;
        if ($held) {
            expect(fn () => $service->{$method}($order))->toThrow(Server_Exception::class, 'This hosting server was imported and has not been switched on yet, so nothing was sent to it.');
        } else {
            $manager->expects($action . 'Account')->with(Mockery::type(Server_Account::class))->andReturn(true);
            expect($service->{$method}($order))->toBeTrue();
        }
    }
})->with(['held' => true, 'switched off by staff' => false]);

test('saving an OpenPanel username does not look up the account on a held server', function (): void {
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->service_hosting_server_id = 1;
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->manager = 'OpenPanel';
    $server->held = 1;

    $di = container();
    $di['db']->expects('load')->with('ServiceHostingServer', 1)->andReturn($server);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('getServerManager');
    $service->setDi($di);

    expect(fn () => $service->update($model, ['username' => 'example']))->toThrow(Server_Exception::class, 'This hosting server was imported and has not been switched on yet, so nothing was sent to it.');
});

test('action cancel keeps the panel account id the server manager looked up', function (): void {
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->username = 'imported';

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->andReturn($model);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->once();
    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $account = new Server_Account();
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('cancelAccount')->once()->andReturnUsing(fn (Server_Account $a): bool => (bool) $a->setPanelOrgId('customer-9'));
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('_getAM')->andReturn([$serverManagerMock, $account]);
    $serviceMock->setDi($di);

    expect($serviceMock->action_cancel($orderModel))->toBeTrue()
        ->and($model->panel_org_id)->toBe('customer-9');
});

test('action cancel order without active service', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 1;

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    expect(fn (): bool => $service->action_cancel($orderModel))
        ->toThrow(ClientFence\Exception::class, sprintf('Order %d has no active service', $orderModel->id));
});

test('action delete', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->status = 'active';

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('trash')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('action_cancel')->atLeast()->once();

    $serviceMock->setDi($di);
    $serviceMock->action_delete($orderModel);
});

test('change account plan', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $modelHp = new Model_ServiceHostingHp();
    $modelHp->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountPackage')->atLeast()->once();
    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);
    $serviceMock->shouldReceive('getServerPackage')->atLeast()->once()->andReturn(new Server_Package());

    $serviceMock->setDi($di);
    $result = $serviceMock->changeAccountPlan($orderModel, $model, $modelHp);
    expect($result)->toBeTrue();
});

test('change account plan reaches the panel of suspended accounts and saves pending setup plans', function (string $status, bool $onPanel): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = $status;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->service_hosting_hp_id = 7;
    $hp = new Model_ServiceHostingHp();
    $hp->loadBean(new Tests\Helpers\DummyBean());
    $hp->id = 8;
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('store')->once()->with($model);
    $di = container();
    $di['db'] = $db;
    $di['logger'] = new ClientFence\Log();
    $service = Mockery::mock(Service::class)->makePartial();
    $manager = Mockery::mock('\Server_Manager_Custom');
    $manager->shouldReceive('changeAccountPackage')->times($onPanel ? 1 : 0);
    $service->shouldReceive('_getAM')->times($onPanel ? 1 : 0)->andReturn([$manager, new Server_Account()]);
    $service->shouldReceive('getServerPackage')->times($onPanel ? 1 : 0)->andReturn(new Server_Package());
    $service->setDi($di);

    expect($service->changeAccountPlan($order, $model, $hp))->toBeTrue()
        ->and($model->service_hosting_hp_id)->toBe(8);
})->with([
    'suspended' => [Model_ClientOrder::STATUS_SUSPENDED, true],
    'pending setup' => [Model_ClientOrder::STATUS_PENDING_SETUP, false],
]);

test('change account username', function (): void {
    $service = new Service();
    $data = [
        'username' => 'u123456',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountUsername')->atLeast()->once();

    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->changeAccountUsername($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('change account username missing username', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $data = [];

    expect(fn (): bool => $service->changeAccountUsername($orderModel, $model, $data))
        ->toThrow(ClientFence\Exception::class, 'Account username is missing or is invalid');
});

test('change account ip', function (): void {
    $service = new Service();
    $data = [
        'ip' => '1.1.1.1',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountIp')->atLeast()->once();

    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->changeAccountIp($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('change account ip missing ip', function (): void {
    $service = new Service();
    $data = [];
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    expect(fn (): bool => $service->changeAccountIp($orderModel, $model, $data))
        ->toThrow(ClientFence\Exception::class, 'Account IP address is missing or is invalid');
});

test('change account domain', function (): void {
    $service = new Service();
    $data = [
        'tld' => 'com',
        'sld' => 'testingSld',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountDomain')->atLeast()->once();

    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->changeAccountDomain($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('change account domain missing params', function (): void {
    $service = new Service();
    $data = [];
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    expect(fn (): bool => $service->changeAccountDomain($orderModel, $model, $data))
        ->toThrow(ClientFence\Exception::class, 'Domain SLD or TLD is missing');
});

test('change account password', function (): void {
    $service = new Service();
    $data = [
        'password' => 'topsecret',
        'password_confirm' => 'topsecret',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountPassword')->atLeast()->once();

    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->changeAccountPassword($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('change account password missing params', function (): void {
    $service = new Service();
    $data = [];
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    expect(fn (): bool => $service->changeAccountPassword($orderModel, $model, $data))
        ->toThrow(ClientFence\Exception::class, 'Account password is missing or is invalid');
});

test('sync', function (): void {
    $service = new Service();
    $data = [
        'password' => 'topsecret',
        'password_confirm' => 'topsecret',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $accountObj = new Server_Account();
    $accountObj->setUsername('testUser1');
    $accountObj->setIp('1.1.1.1');

    $accountObj2 = new Server_Account();
    $accountObj2->setUsername('testUser2');
    $accountObj2->setIp('2.2.2.2');

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('synchronizeAccount')->atLeast()->once()->andReturn($accountObj2);

    $AMresultArray = [$serverManagerMock, $accountObj];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->sync($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('to api array', function (): void {
    $service = new Service();
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $hostingServer = new Model_ServiceHostingServer();
    $hostingServer->loadBean(new Tests\Helpers\DummyBean());
    $hostingServer->manager = 'Custom';
    $hostingHp = new Model_ServiceHostingHp();
    $hostingHp->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')->atLeast()->once()->andReturn($hostingServer, $hostingHp);

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getServiceOrder')->atLeast()->once();

    $serverManagerCustomMock = Mockery::mock('\Server_Manager_Custom')->shouldIgnoreMissing();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'extension' ? Tests\Helpers\extensionServiceWithoutClientfence() : $orderServiceMock);
    $di['server_manager'] = $di->protect(fn ($manager, $config) => $serverManagerCustomMock);

    $service->setDi($di);

    $result = $service->toApiArray($model, false, new Model_Admin());
    expect($result)->toBeArray();
});

test('update', function (): void {
    $service = new Service();
    $data = [
        'username' => 'testUser',
        'ip' => '1.1.1.1',
    ];
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->expects('load')->with('ServiceHostingServer', 0)->andReturn(null);
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $di['dbal']->expects('fetchOne')->andReturn(false);
    $service->setDi($di);

    $result = $service->update($model, $data);
    expect($result)->toBeTrue();
});

test('updating a username refuses one already used on the server', function (): void {
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 4;
    $model->service_hosting_server_id = 2;
    $di = container();
    $di['dbal']->expects('fetchOne')->with(Mockery::type('string'), [2, 'taken', 4, 4])->andReturn(7);
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->update($model, ['username' => 'taken']))
        ->toThrow(ClientFence\InformationException::class, 'Username taken is already used by order #7.');
});

test('only a client\'s services under one panel customer share a login', function (int $client, ?string $customer, bool $free): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE service_hosting (id INTEGER PRIMARY KEY, client_id INTEGER, service_hosting_server_id INTEGER, username TEXT, panel_org_id TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, service_type TEXT, service_id INTEGER, status TEXT)');
    foreach ([[1, 7, '31'], [2, $client, $customer]] as [$id, $owner, $org]) {
        $db->insert('service_hosting', ['id' => $id, 'client_id' => $owner, 'service_hosting_server_id' => 2, 'username' => 'billing@example.test', 'panel_org_id' => $org]);
        $db->insert('client_order', ['id' => 10 + $id, 'service_type' => 'hosting', 'service_id' => $id, 'status' => 'active']);
    }
    $check = expect(fn () => Service::assertUsernameAvailable($db, 2, 'billing@example.test', 2));
    $free ? $check->not->toThrow(ClientFence\InformationException::class) : $check->toThrow(ClientFence\InformationException::class, 'already used by order #11');
})->with([
    'the same customer' => [7, '31', true],
    'another customer' => [7, '32', false],
    'no customer' => [7, null, false],
    'another client' => [8, '31', false],
]);

test('updating an Enhance login skips the username uniqueness check', function (): void {
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 4;
    $model->service_hosting_server_id = 2;
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->manager = 'Enhance';
    $di = container();
    $di['db']->expects('load')->with('ServiceHostingServer', 2)->andReturn($server);
    $di['db']->expects('store')->with($model);
    $di['dbal']->shouldNotReceive('fetchOne');
    $di['logger'] = new \ClientFence\Log();
    $service = new Service();
    $service->setDi($di);

    expect($service->update($model, ['username' => 'customer@example.test']))->toBeTrue()
        ->and($model->username)->toBe('customer@example.test');
});

test('updating the server requires a suitable plan and the new account username', function (?string $planServer, ?string $username, ?string $reason): void {
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->service_hosting_server_id = 1;
    $model->service_hosting_hp_id = 3;
    $model->username = 'old-user';
    $model->ip = '192.0.2.1';
    $model->panel_org_id = 'O1';
    $model->panel_subscription_id = 71;
    $old = new Model_ServiceHostingServer();
    $old->loadBean(new Tests\Helpers\DummyBean());
    $old->ip = $model->ip;
    $new = new Model_ServiceHostingServer();
    $new->loadBean(new Tests\Helpers\DummyBean());
    $new->ip = '192.0.2.2';
    $new->manager = 'Custom';
    $plan = new Model_ServiceHostingHp();
    $plan->loadBean(new Tests\Helpers\DummyBean());
    $plan->config = json_encode(['server_id' => $planServer]);

    $di = container();
    $db = $di['db'] = Mockery::mock(ClientFence\Database::class);
    $db->expects('getExistingModelById')->with('ServiceHostingServer', 2, 'Server not found')->andReturn($new);
    $db->expects('load')->with('ServiceHostingHp', 3)->andReturn($plan);
    $di['logger'] = new ClientFence\Log();
    $service = new Service();
    $service->setDi($di);

    $data = ['server_id' => 2] + ($username === null ? [] : ['username' => $username]);
    if ($reason !== null) {
        expect(fn () => $service->update($model, $data))->toThrow(ClientFence\InformationException::class, $reason)
            ->and($model->username)->toBe('old-user')
            ->and($model->service_hosting_server_id)->toBe(1);

        return;
    }

    $di['dbal']->expects('fetchOne')->andReturn(false);
    $db->expects('load')->with('ServiceHostingServer', 1)->andReturn($old);
    $db->expects('store')->with($model);
    expect($service->update($model, $data))->toBeTrue()
        ->and($model->service_hosting_server_id)->toBe(2)
        ->and($model->username)->toBe($username)
        ->and($model->ip)->toBe('192.0.2.2')
        ->and($model->panel_org_id)->toBeNull()
        ->and($model->panel_subscription_id)->toBeNull();
})->with([
    'unbound plan with a username' => [null, 'new-user', null],
    'plan bound to the old server' => ['1', 'new-user', 'This hosting plan belongs to another server.'],
    'missing username' => [null, null, 'Enter the username of the account on the new server.'],
]);

test('get server managers', function (): void {
    $service = new Service();
    $service->setDi(container());
    $result = $service->getServerManagers();
    expect($result)->toBeArray();
});

test('get server manager config', function (): void {
    $service = new Service();
    $manager = 'Custom';

    $expected = [
        'label' => 'Custom Server Manager',
    ];

    $service->setDi(container());
    $result = $service->getServerManagerConfig($manager);
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('get server pairs', function (): void {
    $service = new Service();
    $expected = [
        '1' => 'name',
        '2' => 'ding',
    ];

    $queryResult = [
        [
            'id' => 1,
            'name' => 'name',
        ], [
            'id' => 2,
            'name' => 'ding',
        ],
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->atLeast()->once()->andReturn($queryResult);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getServerPairs();
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('get server search query', function (): void {
    $service = new Service();
    $result = $service->getServersSearchQuery([]);
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();
    expect($result[1])->toEqual([]);
});

test('create server', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock->shouldReceive('dispense')->atLeast()->once()->andReturn($hostingServerModel);

    $newId = 1;
    $dbMock->shouldReceive('store')->atLeast()->once()->andReturn($newId);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);

    $name = 'newSuperFastServer';
    $ip = '1.1.1.1';
    $manager = 'Custom';
    $data = ['max_accounts' => '  ', 'ns5' => 'ns5.testserver.eu'];
    $result = $service->createServer($name, $ip, $manager, $data);
    expect($result)->toBeInt();
    expect($result)->toBe($newId);
    expect($hostingServerModel->max_accounts)->toBeNull();
    expect($hostingServerModel->ns5)->toBe('ns5.testserver.eu');
});

test('delete server', function (): void {
    $service = new Service();
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('trash')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $service->setDi($di);

    $result = $service->deleteServer($hostingServerModel);
    expect($result)->toBeTrue();
});

test('update server', function (): void {
    $service = new Service();
    $data = [
        'name' => 'newName',
        'ip' => '1.1.1.1',
        'hostname' => 'unknownStar',
        'active' => 1,
        'status_url' => 'na',
        'max_accounts' => '',
        'ns1' => 'ns1.testserver.eu',
        'ns2' => 'ns2.testserver.eu',
        'ns3' => 'ns3.testserver.eu',
        'ns4' => 'ns4.testserver.eu',
        'ns5' => 'ns5.testserver.eu',
        'manager' => 'Custom',
        'username' => 'testingJohn',
        'password' => 'hardToGuess',
        'accesshash' => 'secret',
        'port' => '23',
        'secure' => 0,
    ];

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->max_accounts = 10;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $di['crypt'] = hostingTestCrypt();

    $service->setDi($di);

    $result = $service->updateServer($hostingServerModel, $data);
    expect($result)->toBeTrue()
        ->and($hostingServerModel->max_accounts)->toBeNull()
        ->and($hostingServerModel->ns5)->toBe('ns5.testserver.eu')
        // ClientFence: the password and API key are stored encrypted (ServerSecrets.php).
        ->and($hostingServerModel->password)->toBe('cfsecret:enc(' . base64_encode('hardToGuess') . ')')
        ->and($hostingServerModel->accesshash)->toBe('cfsecret:enc(' . base64_encode('secret') . ')')
        ->and($hostingServerModel->username)->toBe('testingJohn');
});

test('switching a held server on releases it even after staff switch it off again', function (): void {
    $model = new Model_ServiceHostingServer();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->manager = 'Custom';
    $model->active = 0;
    $model->held = 1;
    $di = container();
    $di['logger'] = new \ClientFence\Log();
    $di['db']->shouldReceive('store')->twice()->with($model);
    $service = new Service();
    $service->setDi($di);

    expect($service->updateServer($model, ['active' => '1']))->toBeTrue()
        ->and($model->held)->toBe(0)
        ->and($service->updateServer($model, ['active' => '0']))->toBeTrue()
        ->and($model->held)->toBe(0);
});

test('update server refuses an invalid maximum account count', function (string $value): void {
    $model = new Model_ServiceHostingServer();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $di = container();
    $di['db']->shouldNotReceive('store');
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->updateServer($model, ['max_accounts' => $value]))
        ->toThrow(ClientFence\InformationException::class, 'Maximum number of accounts must be a whole number of 1 or more, or empty for no limit.');
})->with(['zero' => '0', 'text' => 'abc']);

test('update server refuses to clear the account limit for a group member', function (): void {
    $model = new Model_ServiceHostingServer();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = '7';
    $model->name = 'Web 7';
    $model->max_accounts = 10;
    $di = container();
    $di['dbal']->expects('fetchAllAssociative')->andReturn([['name' => 'Primary', 'servers' => '[2,7]']]);
    $di['db']->shouldNotReceive('store');
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->updateServer($model, ['max_accounts' => '']))
        ->toThrow(ClientFence\InformationException::class, 'Server Web 7 is in server group Primary. Keep a maximum number of accounts, or take it out of the group first.');
});

test('get server manager', function (): void {
    $service = new Service();
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->manager = 'Custom';

    $serverManagerCustom = Mockery::mock('\Server_Manager_Custom')->shouldIgnoreMissing();

    $di = container();
    $di['server_manager'] = $di->protect(fn ($manager, $config) => $serverManagerCustom);
    $service->setDi($di);

    $result = $service->getServerManager($hostingServerModel);
    expect($result)->toBeInstanceOf('\Server_Manager_Custom');
});

test('get server manager manager not defined', function (): void {
    $service = new Service();
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());

    expect(fn () => $service->getServerManager($hostingServerModel))
        ->toThrow(ClientFence\Exception::class);
});

test('get server manager server manager invalid', function (): void {
    $service = new Service();
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->manager = 'Custom';

    $di = container();
    $di['server_manager'] = $di->protect(fn ($manager, $config): null => null);
    $service->setDi($di);

    expect(fn () => $service->getServerManager($hostingServerModel))
        ->toThrow(ClientFence\Exception::class, "Server manager {$hostingServerModel->manager} is invalid.");
});

test('test connection', function (): void {
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('testConnection')->atLeast()->once()->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);

    $hostingServerModel = new Model_ServiceHostingServer();
    $result = $serviceMock->testConnection($hostingServerModel);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('get hp pairs', function (): void {
    $service = new Service();
    $expected = [
        '1' => 'free',
        '2' => 'paid',
    ];

    $queryResult = [
        [
            'id' => 1,
            'name' => 'free',
        ], [
            'id' => 2,
            'name' => 'paid',
        ],
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->atLeast()->once()->andReturn($queryResult);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getHpPairs();
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('get hp search query', function (): void {
    $service = new Service();
    $result = $service->getHpSearchQuery([]);
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();
    expect($result[1])->toEqual([]);
});

test('delete hp', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('trash')->atLeast()->once();
    $dbMock->shouldReceive('getAll')->atLeast()->once()->andReturn([]);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $service->setDi($di);

    $result = $service->deleteHp($model);
    expect($result)->toBeTrue();
});

test('delete hp rejects orphaned accounts', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->atLeast()->once()->andReturn([['id' => 11]]);
    $dbMock->shouldNotReceive('trash');

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $service->setDi($di);

    expect(fn (): bool => $service->deleteHp($model))
        ->toThrow(ClientFence\InformationException::class, 'Cannot remove hosting plan which has orphaned accounts; detach them first');
});

test('server usage stats split active from orphaned usages', function (): void {
    $service = new Service();
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = 1;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->once()
        ->with('SELECT id FROM service_hosting WHERE service_hosting_server_id = ?', [1])
        ->andReturn([['id' => 11], ['id' => 12]]);
    $dbMock->shouldReceive('getAll')
        ->once()
        ->withArgs(function (string $sql, array $values): bool {
            return str_contains($sql, 'client_order')
                && $values === [ClientFence\Mod\Product\Service::HOSTING, 11, 12];
        })
        ->andReturn([['service_id' => 11]]);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $service->setDi($di);

    expect($service->getServerUsageStats($server))->toBe([
        'total' => 2,
        'active' => 1,
        'orphaned' => 1,
        'orphanedIds' => [12],
    ]);
});

test('detach orphaned server usages nulls the server link', function (): void {
    $service = new Service();
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = 1;

    $orphan = new Model_ServiceHosting();
    $orphan->loadBean(new Tests\Helpers\DummyBean());
    $orphan->id = 12;
    $orphan->service_hosting_server_id = 1;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->once()
        ->with('SELECT id FROM service_hosting WHERE service_hosting_server_id = ?', [1])
        ->andReturn([['id' => 12]]);
    $dbMock->shouldReceive('getAll')
        ->once()
        ->withArgs(function (string $sql, array $values): bool {
            return str_contains($sql, 'client_order')
                && $values === [ClientFence\Mod\Product\Service::HOSTING, 12];
        })
        ->andReturn([]);
    $dbMock->shouldReceive('load')->once()->with('ServiceHosting', 12)->andReturn($orphan);
    $dbMock->shouldReceive('store')->once()->with($orphan);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $service->setDi($di);

    expect($service->detachOrphanedServerUsages($server))->toBe(1);
    expect($orphan->service_hosting_server_id)->toBeNull();
});

test('to hosting hp api array', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $result = $service->toHostingHpApiArray($model);
    expect($result)->toBeArray();
});

test('update hp', function (): void {
    $service = new Service();
    $data = [
        'name' => 'firstPlan',
        'bandwidth' => '100000',
        'quota' => '1000',
        'max_addon' => '0',
        'max_ft' => '1',
        'max_sql' => '2',
        'max_pop' => '1',
        'max_sub' => '2',
        'max_park' => '1',
    ];

    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);

    $result = $service->updateHp($model, $data);
    expect($result)->toBeTrue();
});

test('create hp', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $newId = 1;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('dispense')->atLeast()->once()->andReturn($model);
    $dbMock->shouldReceive('store')->atLeast()->once()->andReturn($newId);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);

    $result = $service->createHp('Free Plan', ['config' => ['plan' => 'starter', 'unused' => '']]);
    expect($result)->toBeInt();
    expect($result)->toBe($newId);
    // ClientFence: the given config is kept (it was ignored), empty values left out.
    expect(json_decode((string) $model->config, true))->toBe(['plan' => 'starter']);
});

test('get server package', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->config = '{}';

    $di = container();

    $service->setDi($di);
    $result = $service->getServerPackage($model);
    expect($result)->toBeInstanceOf('\Server_Package');
});

test('get server manager with log', function (): void {
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->manager = 'Custom';

    $clientOrderModel = new Model_ClientOrder();
    $clientOrderModel->loadBean(new Tests\Helpers\DummyBean());

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom')->shouldIgnoreMissing();
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getLogger')->atLeast()->once()->andReturn(new \ClientFence\Log());

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock->setDi($di);
    $result = $serviceMock->getServerManagerWithLog($hostingServerModel, $clientOrderModel);
    expect($result)->toBeInstanceOf('\Server_Manager_Custom');
});

test('get manager urls', function (): void {
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->manager = 'Custom';

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('getLoginUrl')->atLeast()->once()->andReturn('/login');
    $serverManagerMock->shouldReceive('getResellerLoginUrl')->atLeast()->once()->andReturn('/admin/login');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);

    $result = $serviceMock->getManagerUrls($hostingServerModel);
    expect($result)->toBeArray();
    expect($result[0])->toBeString();
    expect($result[1])->toBeString();
});

test('get manager urls exception', function (): void {
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->manager = 'Custom';

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andThrow(new Exception('Controlled unit test exception'));
    $serviceMock->setDi(container());

    $result = $serviceMock->getManagerUrls($hostingServerModel);
    expect($result)->toBeArray();
    expect($result[0])->toBeFalse();
    expect($result[1])->toBeFalse();
});

test('get free tlds free tlds are not set', function (): void {
    $service = new Service();
    $di = container();

    $tldArray = ['tld' => '.com'];
    $serviceDomainServiceMock = Mockery::mock(ClientFence\Mod\Servicedomain\Service::class);
    $serviceDomainServiceMock->shouldReceive('tldToApiArray')->atLeast()->once()->andReturn($tldArray);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $serviceDomainServiceMock);

    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->atLeast()->once()->andReturn([$tldModel]);
    $di['db'] = $dbMock;

    $service->setDi($di);
    $product = new ClientFence\Mod\Product\Entity\Product();
    $result = $service->getFreeTlds($product);
    expect($result)->toBeArray();
});

test('get free tlds', function (): void {
    $service = new Service();
    $config = [
        'free_tlds' => ['.com'],
    ];
    $di = container();

    $service->setDi($di);
    $product = new ClientFence\Mod\Product\Entity\Product();
    $product->setConfig(json_encode($config));

    $result = $service->getFreeTlds($product);
    expect($result)->toBeArray();
    expect($result)->not->toBeEmpty();
});

// CF-760: the domain's order keeps whether the plan gave its transfer free, whatever the client sends (Product\Service::hasFreeDomainRenewal()).
test('a transferred domain is marked free only when the plan gives it free', function (string $period, bool $free): void {
    $domains = Mockery::mock(ClientFence\Mod\Servicedomain\Service::class);
    $domains->shouldReceive('validateOrderData')->once();
    $products = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $products->shouldReceive('getMainDomainProduct')->once()->andReturn(new ClientFence\Mod\Product\Entity\Product());
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => strtolower($name) === 'product' ? $products : $domains);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('validateOrderData')->once();
    $service->setDi($di);
    $product = (new ClientFence\Mod\Product\Entity\Product())->setConfig(json_encode(['allow_domain_transfer' => true, 'free_transfer' => '1', 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']]));
    $data = ['period' => $period, 'domain' => ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com', 'free_transfer' => !$free]];

    $line = $service->getDomainProductFromConfig($product, $data);

    expect($line['config']['free_transfer'])->toBe($free);
})->with(['period ticked' => ['1Y', true], 'period not ticked' => ['1M', false]]);

test('get server manager secret fields', function (string $manager, array $expected): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);

    $result = $service->getServerManagerSecretFields($manager);

    sort($expected);
    $sorted = $result;
    sort($sorted);

    expect($sorted)->toBe($expected);
})->with([
    'WHM' => ['Whm', ['username', 'accesshash', 'password']],
    'Hestia' => ['Hestia', ['username', 'accesshash', 'password']],
    'CWP' => ['CWP', ['accesshash', 'password']],
    'DirectAdmin' => ['Directadmin', ['username', 'password', 'accesshash']],
    'Plesk' => ['Plesk', ['username', 'password', 'accesshash']],
    'unknown manager' => ['DoesNotExist', ['password', 'accesshash']],
]);

test('to hosting server api array masks secrets for an admin', function (): void {
    $service = new Service();

    $identity = new Model_Admin();
    $identity->loadBean(new Tests\Helpers\DummyBean());

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 1;
    $hostingServerModel->name = 'Test';
    $hostingServerModel->hostname = 'host.example.com';
    $hostingServerModel->ns5 = 'ns5.example.com';
    $hostingServerModel->ip = '127.0.0.1';
    $hostingServerModel->manager = 'Whm';
    $hostingServerModel->held = '1';
    $hostingServerModel->username = 'real-admin';
    $hostingServerModel->accesshash = 'super-secret-hash';

    $di = container();
    $service->setDi($di);

    $result = $service->toHostingServerApiArray($hostingServerModel, true, $identity);

    expect($result['ns5'])->toBe($hostingServerModel->ns5);
    expect($result['held'])->toBeTrue();
    expect($result['username'])->toBeNull();
    expect($result['accesshash'])->toBeNull();
    expect($result['password'])->toBeNull();
    expect($result['username_set'])->toBeTrue();
    expect($result['accesshash_set'])->toBeTrue();
    expect($result['password_set'])->toBeFalse();
    expect($result['secret_fields'])->toContain('username');
    expect($result['secret_fields'])->toContain('accesshash');
});

test('the panel of a module offers Sync when its form says so', function (array $form, bool $sync): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerManagerConfig')->with('ZzPanel')->andReturn($form);
    $service->shouldReceive('getManagerUrls')->andReturn([false, false]);
    $service->setDi(container());
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->manager = 'ZzPanel';

    expect($service->toHostingServerApiArray($server, true, new Model_Admin())['can_sync'])->toBe($sync);
})->with([[['label' => 'Zz', 'sync' => true], true], [['label' => 'Zz'], false]]);

test('to hosting server api array does not leak secrets to non-admin callers', function (): void {
    $service = new Service();

    $identity = new Model_Client();
    $identity->loadBean(new Tests\Helpers\DummyBean());

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 1;
    $hostingServerModel->name = 'Test';
    $hostingServerModel->ip = '127.0.0.1';
    $hostingServerModel->manager = 'Whm';
    $hostingServerModel->held = 1;
    $hostingServerModel->accesshash = 'super-secret-hash';

    $di = container();
    $service->setDi($di);

    $result = $service->toHostingServerApiArray($hostingServerModel, true, $identity);

    expect($result)->not->toHaveKey('username');
    expect($result)->not->toHaveKey('password');
    expect($result)->not->toHaveKey('accesshash');
    expect($result)->not->toHaveKey('secret_fields');
    expect($result)->not->toHaveKey('held');
});

test('updateServer keeps the existing secret when the incoming value is blank', function (): void {
    $service = new Service();
    $data = [
        'name' => 'Test',
        'ip' => '127.0.0.1',
        'manager' => 'Whm',
        'username' => '',
        'accesshash' => Service::CREDENTIAL_KEEP_SENTINEL,
        'password' => '   ',
    ];

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 1;
    $hostingServerModel->name = 'Test';
    $hostingServerModel->ip = '127.0.0.1';
    $hostingServerModel->manager = 'Whm';
    $hostingServerModel->username = 'real-admin';
    $hostingServerModel->accesshash = 'super-secret-hash';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $di['loggedin_admin'] = (object) ['id' => 7];
    $di['crypt'] = hostingTestCrypt();
    $service->setDi($di);

    $result = $service->updateServer($hostingServerModel, $data);
    expect($result)->toBeTrue();
    // ClientFence: older plain secrets are kept, now encrypted (ServerSecrets.php); WHM marks its
    // username secret too.
    expect($hostingServerModel->username)->toBe('cfsecret:enc(' . base64_encode('real-admin') . ')');
    expect($hostingServerModel->accesshash)->toBe('cfsecret:enc(' . base64_encode('super-secret-hash') . ')');
    expect($hostingServerModel->password)->toBeNull();
});

test('updateServer replaces the stored secret when a new value is submitted', function (): void {
    $service = new Service();
    $data = [
        'name' => 'Test',
        'ip' => '127.0.0.1',
        'manager' => 'Whm',
        'username' => 'new-admin',
        'accesshash' => 'new-hash',
    ];

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 1;
    $hostingServerModel->name = 'Test';
    $hostingServerModel->ip = '127.0.0.1';
    $hostingServerModel->manager = 'Whm';
    $hostingServerModel->username = 'real-admin';
    $hostingServerModel->accesshash = 'old-hash';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $di['loggedin_admin'] = (object) ['id' => 7];
    $di['crypt'] = hostingTestCrypt();
    $service->setDi($di);

    $result = $service->updateServer($hostingServerModel, $data);
    expect($result)->toBeTrue();
    expect($hostingServerModel->username)->toBe('cfsecret:enc(' . base64_encode('new-admin') . ')');
    expect($hostingServerModel->accesshash)->toBe('cfsecret:enc(' . base64_encode('new-hash') . ')');
});

test('_performOnService applies changes to an expired active order on the panel', function (): void {
    $service = new Service();

    $reflection = new ReflectionMethod($service, '_performOnService');

    $expiredOrder = new Model_ClientOrder();
    $expiredOrder->loadBean(new Tests\Helpers\DummyBean());
    $expiredOrder->status = Model_ClientOrder::STATUS_ACTIVE;
    $expiredOrder->expires_at = date('Y-m-d H:i:s', time() - 3600);

    expect($reflection->invoke($service, $expiredOrder))->toBeTrue();
});

test('_performOnService applies changes to a suspended order on the panel', function (): void {
    $service = new Service();

    $reflection = new ReflectionMethod($service, '_performOnService');

    $suspendedOrder = new Model_ClientOrder();
    $suspendedOrder->loadBean(new Tests\Helpers\DummyBean());
    $suspendedOrder->status = Model_ClientOrder::STATUS_SUSPENDED;

    expect($reflection->invoke($service, $suspendedOrder))->toBeTrue();
});

test('_performOnService keeps changes local while the account is not set up or is canceled', function (string $status): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = $status;

    expect((new ReflectionMethod(Service::class, '_performOnService'))->invoke(new Service(), $order))->toBeFalse();
})->with([Model_ClientOrder::STATUS_PENDING_SETUP, Model_ClientOrder::STATUS_FAILED_SETUP, Model_ClientOrder::STATUS_CANCELED]);

test('_performOnService accepts active order with future expires_at', function (): void {
    $service = new Service();

    $reflection = new ReflectionMethod($service, '_performOnService');

    $activeOrder = new Model_ClientOrder();
    $activeOrder->loadBean(new Tests\Helpers\DummyBean());
    $activeOrder->status = Model_ClientOrder::STATUS_ACTIVE;
    $activeOrder->expires_at = date('Y-m-d H:i:s', time() + 86400);

    expect($reflection->invoke($service, $activeOrder))->toBeTrue();
});

test('_performOnService accepts one-time active order with null expires_at', function (): void {
    $service = new Service();

    $reflection = new ReflectionMethod($service, '_performOnService');

    $oneTimeOrder = new Model_ClientOrder();
    $oneTimeOrder->loadBean(new Tests\Helpers\DummyBean());
    $oneTimeOrder->status = Model_ClientOrder::STATUS_ACTIVE;
    $oneTimeOrder->expires_at = null;

    expect($reflection->invoke($service, $oneTimeOrder))->toBeTrue();
});

test('clientSettableConfigKeys returns the hosting allowlist', function (): void {
    $service = new Service();
    $allowed = $service->clientSettableConfigKeys();

    expect($allowed)->toBeArray();
    // Client may choose billing period, domain options, quantity, and
    // whether multiple items are allowed in a single cart-add. Admin-
    // controlled fields (hosting_plan_id, server_id, reseller, ...) are
    // deliberately absent and will be stripped by the central filter in
    // Product\Service::prepareCartProductConfig before attachOrderConfig runs.
    expect($allowed)->toContain('period');
    expect($allowed)->toContain('domain');
    expect($allowed)->toContain('quantity');
    expect($allowed)->toContain('multiple');
    expect($allowed)->not->toContain('hosting_plan_id');
    expect($allowed)->not->toContain('server_id');
    expect($allowed)->not->toContain('reseller');
});

test('validateOrderData rejects admin-controlled values differing from product config', function (string $field, mixed $injectedValue): void {
    $service = new Service();
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->shouldReceive('getCell')->andReturn(0);
    $service->setDi($di);
    $product = createEntity(ClientFence\Mod\Product\Entity\Product::class, [
        'config' => json_encode(['server_id' => 1, 'hosting_plan_id' => 2, 'reseller' => false]),
    ]);
    $data = [
        'server_id' => 1,
        'hosting_plan_id' => 2,
        'reseller' => false,
        'sld' => 'great',
        'tld' => 'com',
    ];

    $data[$field] = $injectedValue;

    try {
        $service->validateOrderData($data, $product);
        expect(true)->toBeFalse('Expected ClientFence\InformationException was not thrown.');
    } catch (ClientFence\InformationException $e) {
        expect($e->getMessage())->toBe('The requested configuration does not match the selected product.');
        expect($e->getCode())->toBe(705);
    }
})->with([
    ['hosting_plan_id', 999],
    ['server_id', 42],
    ['server_group_id', 42],
    ['reseller', true],
]);

// ClientFence: a domain hosted by a live order cannot be ordered again (the second order shared its website).
test('validateOrderData refuses a domain another live hosting order has', function (): void {
    $service = new Service();
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->shouldReceive('getCell')->once()->with(Mockery::type('string'), Mockery::on(fn (array $p): bool => $p[':domain'] === 'great.com'))->andReturn(1);
    $service->setDi($di);
    $data = ['server_id' => 1, 'hosting_plan_id' => 2, 'sld' => 'great', 'tld' => 'com', 'domain' => ['action' => 'owndomain']];

    expect(fn () => $service->validateOrderData($data))
        ->toThrow(ClientFence\InformationException::class, 'This domain is already hosted with us.');
});

// CF-440: a plan only priced (Cart\Service::addItem() `_quote`) before its domain is chosen; an order, or a quote with a domain, is checked.
test('validateOrderData asks no domain of a quote without one (CF-440)', function (array $extra, ?string $error): void {
    $service = new Service();
    $data = ['server_id' => 1, 'hosting_plan_id' => 2, ...$extra];
    $check = fn () => $service->validateOrderData($data);

    $error === null
        ? expect($check)->not->toThrow(ClientFence\InformationException::class)
        : expect($check)->toThrow(ClientFence\InformationException::class, $error);
})->with([
    'quote without a domain' => [[ClientFence\Mod\Cart\Service::CART_QUOTE_KEY => true], null],
    'order without a domain' => [[], 'Domain name is invalid.'],
    'quote with an unfinished domain' => [[ClientFence\Mod\Cart\Service::CART_QUOTE_KEY => true, 'domain' => ['action' => 'register']], 'Domain name is invalid.'],
]);

// ClientFence (QA r4 F-02): Unicode, punycode, case and outer dots are one domain for that check.
test('the domain check compares one ASCII spelling', function (string $sld, string $tld): void {
    $service = new Service();
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->shouldReceive('getCell')->once()->with(Mockery::type('string'), Mockery::on(fn (array $p): bool => $p[':domain'] === 'xn--bcher-kva.com'))->andReturn(1);
    $service->setDi($di);
    $data = ['server_id' => 1, 'hosting_plan_id' => 2, 'sld' => $sld, 'tld' => $tld, 'domain' => ['action' => 'owndomain']];

    expect(fn () => $service->validateOrderData($data))->toThrow(ClientFence\InformationException::class, 'This domain is already hosted with us.');
})->with([
    'unicode' => ['bücher', '.com'],
    'upper unicode' => ['BÜCHER', '.COM'],
    'leading dot' => ['.xn--bcher-kva', '.com'],
    'spaces and dots' => [' bücher. ', 'com.'],
]);

test('asciiDomain keeps ASCII names and strips outer dots', function (): void {
    expect(Service::asciiDomain('.Example.'))->toBe('example')
        ->and(Service::asciiDomain('münchen.de'))->toBe('xn--mnchen-3ya.de')
        ->and(Service::asciiDomain('Straße.de'))->toBe('xn--strae-oqa.de')
        ->and(Service::asciiDomain(''))->toBe('');
});

test('validateOrderData accepts values matching product config', function (): void {
    $service = new Service();
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->shouldReceive('getCell')->andReturn(0);
    $service->setDi($di);
    $product = createEntity(ClientFence\Mod\Product\Entity\Product::class, [
        'config' => json_encode(['server_id' => 1, 'hosting_plan_id' => 2, 'reseller' => false]),
    ]);
    $data = [
        'server_id' => 1,
        'hosting_plan_id' => 2,
        'reseller' => false,
        'sld' => 'great',
        'tld' => 'com',
    ];

    $service->validateOrderData($data, $product);
    expect(true)->toBeTrue();
});

test('getOrderableHpPairs returns only plans referenced by enabled products', function (): void {
    $service = new Service();

    $hostingProduct = createEntity(ClientFence\Mod\Product\Entity\Product::class, [
        'config' => json_encode(['server_id' => 1, 'hosting_plan_id' => 3]),
    ]);
    $unrelatedProduct = createEntity(ClientFence\Mod\Product\Entity\Product::class, [
        'config' => '{}',
    ]);

    $plan = new Model_ServiceHostingHp();
    $plan->loadBean(new Tests\Helpers\DummyBean());
    $plan->id = 3;
    $plan->name = 'Gold';

    $productRepo = Mockery::mock(ClientFence\Mod\Product\Repository\ProductRepository::class);
    $productRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'type' => ClientFence\Mod\Product\Service::HOSTING,
            'active' => true,
            'status' => 'enabled',
            'isAddon' => false,
        ])
        ->andReturn([$hostingProduct, $unrelatedProduct]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Product\Entity\Product::class)
        ->andReturn($productRepo);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->once()
        ->with('ServiceHostingHp', 'id IN (:hp_id_0)', ['hp_id_0' => 3])
        ->andReturn([$plan]);

    $di = container();
    $di['em'] = $emMock;
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect($service->getOrderableHpPairs())->toBe([3 => 'Gold']);
});

test('getOrderableHpPairs returns empty array when no products reference plans', function (): void {
    $service = new Service();

    $productRepo = Mockery::mock(ClientFence\Mod\Product\Repository\ProductRepository::class);
    $productRepo->shouldReceive('findBy')->once()->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Product\Entity\Product::class)
        ->andReturn($productRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect($service->getOrderableHpPairs())->toBe([]);
});

test('ServerSecrets: encrypted values open, older plain values read as they are, a bad one is refused', function (): void {
    $di = container();
    $di['crypt'] = hostingTestCrypt();

    $sealed = ClientFence\Mod\Servicehosting\ServerSecrets::seal($di, 'api-token');
    expect($sealed)->toBe('cfsecret:enc(' . base64_encode('api-token') . ')')
        // Spaces at either end survive (the install's decryption trims what it returns).
        ->and(ClientFence\Mod\Servicehosting\ServerSecrets::open($di, ClientFence\Mod\Servicehosting\ServerSecrets::seal($di, ' pass ')))->toBe(' pass ')
        ->and(ClientFence\Mod\Servicehosting\ServerSecrets::seal($di, $sealed))->toBe($sealed)
        ->and(ClientFence\Mod\Servicehosting\ServerSecrets::seal($di, ''))->toBe('')
        ->and(ClientFence\Mod\Servicehosting\ServerSecrets::seal($di, null))->toBeNull()
        ->and(ClientFence\Mod\Servicehosting\ServerSecrets::open($di, $sealed))->toBe('api-token')
        ->and(ClientFence\Mod\Servicehosting\ServerSecrets::open($di, 'plain-old'))->toBe('plain-old')
        ->and(fn () => ClientFence\Mod\Servicehosting\ServerSecrets::open($di, 'cfsecret:garbage'))->toThrow(ClientFence\InformationException::class);
});

test('getServerManager gives the server manager the plain credentials', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingServer();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->manager = 'Custom';
    $model->username = 'admin';
    $model->password = 'cfsecret:enc(' . base64_encode('pw') . ')';
    $model->accesshash = 'cfsecret:enc(' . base64_encode('token') . ')';

    $seen = null;
    $di = container();
    $di['crypt'] = hostingTestCrypt();
    $di['server_manager'] = $di->protect(function (string $manager, array $config) use (&$seen) {
        $seen = $config;

        return Mockery::mock('\Server_Manager_Custom')->shouldIgnoreMissing();
    });
    $service->setDi($di);

    $service->getServerManager($model);
    expect([$seen['username'], $seen['password'], $seen['accesshash']])->toBe(['admin', 'pw', 'token']);
});

test('updateServer replaces a stored key that cannot be read', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingServer();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 1;
    $model->name = 'Test';
    $model->ip = '127.0.0.1';
    $model->manager = 'Custom';
    $model->accesshash = 'cfsecret:unreadable';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();
    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $di['loggedin_admin'] = (object) ['id' => 7];
    $di['crypt'] = hostingTestCrypt();
    $service->setDi($di);

    expect($service->updateServer($model, ['accesshash' => 'fresh-key']))->toBeTrue()
        ->and(ClientFence\Mod\Servicehosting\ServerSecrets::open($di, $model->accesshash))->toBe('fresh-key');
    // Keeping it (blank) still says it must be entered again.
    $model->accesshash = 'cfsecret:unreadable';
    expect(fn () => $service->updateServer($model, ['accesshash' => '']))->toThrow(ClientFence\InformationException::class);
});

// ClientFence: a server hands over an existing login only for a trusted email (confirmed, or a stored hosting login
// of this client, this service's own included: an uncancel creates the account again).
test('_getAM trusts the client email by confirmation or a stored hosting login of the client', function (int $approved, int $logins, bool $trusted): void {
    $hp = new Model_ServiceHostingHp();
    $hp->loadBean(new Tests\Helpers\DummyBean());
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->email = 'b@example.test';
    $client->email_approved = $approved;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 4;
    $model->client_id = 9;
    $model->username = 'example';
    $model->panel_subscription_id = '7';
    $model->panel_org_id = 'B';

    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('getExistingModelById')->andReturn($hp, $server, $client);
    $db->shouldReceive('getCell')
        ->with(Mockery::on(fn (string $sql): bool => !str_contains($sql, 'id !=') && str_contains($sql, "s.manager = 'Enhance'")), [':client' => 9, ':email' => 'b@example.test', ':service' => 4, ':meta' => Service::META_PANEL_LOGIN])
        ->andReturn($logins);
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getServiceOrder')->andReturn(null);
    $di = container();
    $di['logger'] = new ClientFence\Log();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn () => $orderService);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerPackage')->andReturn(new Server_Package());
    $service->shouldReceive('getServerManager')->andReturn(Mockery::mock(Server_Manager::class));
    $service->setDi($di);

    [, $account] = $service->_getAM($model);
    expect($account->getClient()->isEmailTrusted())->toBe($trusted)
        ->and($account->getPanelSubscriptionId())->toBe(7)
        ->and($account->getPanelOrgId())->toBe('B');
})->with([
    'confirmed' => [1, 0, true],
    'a stored login' => [0, 1, true],
    'neither' => [0, 0, false],
]);

test('chosenOptions maps the order\'s option lines to option code => value code, else the value title', function (array $config, array $expected): void {
    expect(Service::chosenOptions($config))->toBe($expected);
})->with([
    'value code' => [['option_lines' => [['code' => 'enhance_server_group', 'value_code' => 'eu-1', 'value' => 'Europe']]], ['enhance_server_group' => 'eu-1']],
    'value title when no code' => [['option_lines' => [['code' => 'enhance_server_group', 'value_code' => '', 'value' => 'Europe']]], ['enhance_server_group' => 'Europe']],
    'option without code left out' => [['option_lines' => [['code' => '', 'value_code' => 'x', 'value' => 'X'], ['code' => 'disk', 'value_code' => '', 'value' => '10']]], ['disk' => '10']],
    'no options' => [[], []],
    'malformed lines' => [['option_lines' => 'none'], []],
]);

test('_getAM gives the server manager the options chosen on the order', function (): void {
    $hp = new Model_ServiceHostingHp();
    $hp->loadBean(new Tests\Helpers\DummyBean());
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->email = 'b@example.test';
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 4;
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());

    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('getExistingModelById')->andReturn($hp, $server, $client);
    $db->shouldReceive('getCell')->andReturn(0);
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getServiceOrder')->andReturn($order);
    $orderService->shouldReceive('getConfig')->with($order)->andReturn(['option_lines' => [['code' => Server_Manager_Enhance::SERVER_GROUP_OPTION, 'value_code' => 'eu-1', 'value' => 'Europe']]]);
    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn () => $orderService);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerPackage')->andReturn(new Server_Package());
    $service->shouldReceive('getServerManagerWithLog')->andReturn(Mockery::mock(Server_Manager::class));
    $service->setDi($di);

    [, $account] = $service->_getAM($model, null, false);
    expect($account->getOption(Server_Manager_Enhance::SERVER_GROUP_OPTION))->toBe('eu-1')
        ->and($account->getOption('disk'))->toBeNull();
});

test('_getAM persists an automatic panel link and leaves failed lookups unlinked', function (bool $found): void {
    $hp = new Model_ServiceHostingHp();
    $hp->loadBean(new Tests\Helpers\DummyBean());
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->email = 'b@example.test';
    $client->email_approved = 1;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 4;
    $model->client_id = 9;
    $model->sld = 'site';
    $model->tld = '.example';
    $model->username = 'b@example.test';

    // Mockery cannot mock the manager (its `never` methods), so a stand-in answers the lookup.
    $adapter = new class($found) extends Server_Manager_Enhance {
        public function __construct(private readonly bool $found)
        {
        }

        public function linkAccount(Server_Account $account): array
        {
            expect($account->getDomain())->toBe('site.example');

            return $this->found ? ['org' => 'B', 'subscription' => 7] : throw new Server_Exception('Panel unavailable');
        }
    };
    $logger = new class {
        public array $warnings = [];

        public function warning(string $message, mixed ...$args): void
        {
            $this->warnings[] = vsprintf($message, $args);
        }
    };
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->andReturn($hp, $server, $client);
    if ($found) {
        $db->shouldReceive('store')->once()->with(Mockery::on(fn ($m): bool => $m === $model && $m->panel_org_id === 'B' && $m->panel_subscription_id === 7));
    } else {
        $db->shouldNotReceive('store');
    }
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getServiceOrder')->andReturn(null);
    $di = container();
    $di['db'] = $db;
    $di['logger'] = $logger;
    $di['mod_service'] = $di->protect(fn () => $orderService);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerPackage')->andReturn(new Server_Package());
    $service->shouldReceive('getServerManager')->andReturn($adapter);
    $service->setDi($di);

    [, $account] = $service->_getAM($model);

    expect($logger->warnings)->toBe($found ? [] : ['Hosting account #4 could not be linked to its panel subscription: Panel unavailable'])
        ->and($model->panel_org_id)->toBe($found ? 'B' : null)
        ->and($model->panel_subscription_id)->toBe($found ? 7 : null)
        ->and($account->getPanelOrgId())->toBe($found ? 'B' : null)
        ->and($account->getPanelSubscriptionId())->toBe($found ? 7 : null);
})->with(['linked' => true, 'lookup failed' => false]);

test('get manager urls logs adapter failures and returns unavailable links', function (Throwable $error): void {
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 42;
    $hostingServerModel->manager = 'Custom';

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getServerManager')->once()->with($hostingServerModel)->andThrow($error);

    $di = container();
    $serviceMock->setDi($di);

    expect($serviceMock->getManagerUrls($hostingServerModel))->toBe([false, false]);
    $message = $di['logger']->calls[0]['params'][0];
    expect($message)->toContain('server #42 (Custom)', $error::class, $error->getFile())
        ->not->toContain('Adapter credentials: secret');
})->with([
    'exception' => [new Exception('Adapter credentials: secret')],
    'parse error' => [new ParseError('Adapter credentials: secret')],
    'type error' => [new TypeError('Adapter credentials: secret')],
]);

// ClientFence (GitHub #47): staff link an Enhance account by hand; the link is checked on the server, then stored and used.
function hostingPanelLinkSetup(bool $accepted, int $duplicates = 0): array
{
    $hp = new Model_ServiceHostingHp();
    $hp->loadBean(new Tests\Helpers\DummyBean());
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->email = 'b@example.test';
    $client->email_approved = 1;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 4;
    $model->client_id = 9;
    $model->sld = 'site';
    $model->tld = '.example';
    $model->username = 'b@example.test';

    // Mockery cannot mock the manager (its `never` methods), so a stand-in records what it is asked.
    $adapter = new class($accepted) extends Server_Manager_Enhance {
        public array $seen = [];

        public function __construct(private readonly bool $accepted)
        {
        }

        public function checkLink(Server_Account $account, string $loginEmail): void
        {
            $this->seen[] = ['check', $account->getPanelOrgId(), $account->getPanelSubscriptionId(), $loginEmail];
            if (!$this->accepted) {
                throw new Server_Exception('The panel subscription 7 belongs to another organization or vendor.');
            }
        }

        public function synchronizeAccount(Server_Account $account): Server_Account
        {
            $this->seen[] = ['sync', $account->getPanelOrgId(), $account->getPanelSubscriptionId(), $account->getUsername()];

            return clone $account;
        }
    };
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->andReturnUsing(fn (string $type): object => ['ServiceHostingHp' => $hp, 'ServiceHostingServer' => $server, 'Client' => $client][$type]);
    $db->shouldReceive('getCell')->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'panel_subscription_id = :subscription')), Mockery::any())->andReturn($duplicates);
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getServiceOrder')->andReturn(null);
    $di = container();
    $di['logger'] = new ClientFence\Log();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn () => $orderService);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerPackage')->andReturn(new Server_Package());
    $service->shouldReceive('getServerManager')->andReturn($adapter);
    $service->setDi($di);

    return [$service, $model, $adapter, $db, $di];
}

test('linkPanelAccount checks the link on the server, stores it, and Sync then uses it', function (): void {
    [$service, $model, $adapter, $db] = hostingPanelLinkSetup(true);
    $db->shouldReceive('store')->twice();

    expect($service->linkPanelAccount($model, ['panel_org_id' => 'org-B', 'panel_subscription_id' => '7', 'username' => 'Owner@Example.test']))->toBeTrue()
        ->and($model->panel_org_id)->toBe('org-B')
        ->and($model->panel_subscription_id)->toBe(7)
        ->and($model->username)->toBe('owner@example.test');

    $service->sync(new Model_ClientOrder(), $model);
    expect($adapter->seen)->toBe([
        ['check', 'org-B', 7, 'owner@example.test'],
        ['sync', 'org-B', 7, 'owner@example.test'],
    ]);
});

test('linkPanelAccount refuses a subscription the server does not confirm and keeps the old link', function (): void {
    [$service, $model, $adapter, $db] = hostingPanelLinkSetup(false);
    $model->panel_org_id = 'org-A';
    $model->panel_subscription_id = 3;
    $db->shouldNotReceive('store');

    expect(fn () => $service->linkPanelAccount($model, ['panel_org_id' => 'org-B', 'panel_subscription_id' => 7]))
        ->toThrow(Server_Exception::class, 'belongs to another organization or vendor')
        ->and($adapter->seen)->toBe([['check', 'org-B', 7, '']])
        ->and($model->panel_org_id)->toBe('org-A')
        ->and($model->panel_subscription_id)->toBe(3)
        ->and($model->username)->toBe('b@example.test');
});

test('linkPanelAccount refuses bad input and a subscription another order uses without asking the server', function (array $data, int $duplicates, string $reason): void {
    [$service, $model, $adapter, $db] = hostingPanelLinkSetup(true, $duplicates);
    $db->shouldNotReceive('store');

    expect(fn () => $service->linkPanelAccount($model, $data))->toThrow(ClientFence\InformationException::class, $reason)
        ->and($adapter->seen)->toBe([]);
})->with([
    'a path in the organization ID' => [['panel_org_id' => '../M', 'panel_subscription_id' => 7], 0, 'Enter both the organization ID'],
    'no subscription number' => [['panel_org_id' => 'org-B', 'panel_subscription_id' => 'x'], 0, 'Enter both the organization ID'],
    'only the organization ID' => [['panel_org_id' => 'org-B', 'panel_subscription_id' => ''], 0, 'or leave both empty to remove the link'],
    'only the subscription ID' => [['panel_org_id' => ' ', 'panel_subscription_id' => 7], 0, 'or leave both empty to remove the link'],
    'a login that is not an email' => [['panel_org_id' => 'org-B', 'panel_subscription_id' => 7, 'username' => 'bob'], 0, 'must be an email address'],
    'linked to another order' => [['panel_org_id' => 'org-B', 'panel_subscription_id' => 7], 1, 'Another hosting order is already linked'],
]);

test('linkPanelAccount with both IDs empty removes the link without asking the server and logs the old values', function (string $login, string $username): void {
    [$service, $model, $adapter, $db, $di] = hostingPanelLinkSetup(true);
    $model->panel_org_id = 'org-A';
    $model->panel_subscription_id = 3;
    $logger = new class {
        public array $infos = [];

        public function info(string $message, mixed ...$args): void
        {
            $this->infos[] = vsprintf($message, $args);
        }
    };
    $di['logger'] = $logger;
    $db->shouldReceive('store')->once()->with($model);

    expect($service->linkPanelAccount($model, ['panel_org_id' => '', 'panel_subscription_id' => '', 'username' => $login]))->toBeTrue()
        ->and($model->panel_org_id)->toBeNull()
        ->and($model->panel_subscription_id)->toBeNull()
        ->and($model->username)->toBe($username)
        ->and($adapter->seen)->toBe([])
        ->and($logger->infos)->toBe(["Removed the panel link of hosting account #4, login {$username} (was org-A, 3, b@example.test)"]);
})->with([
    'login kept' => ['', 'b@example.test'],
    'login given' => ['New@Example.test', 'new@example.test'],
]);

// CF-196: a plan change lists only the plans the account's server can take; plans that do not record a server stay.
test('the plan pairs of one server leave out plans made from another server', function (): void {
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->andReturn([
        ['id' => 1, 'name' => 'Basic (A)', 'config' => '{"plan_id":"1","server_id":"1"}'],
        ['id' => 2, 'name' => 'Basic (B)', 'config' => '{"plan_id":"1","server_id":"2"}'],
        ['id' => 3, 'name' => 'cPanel plan', 'config' => null],
    ]);
    $service = new Service();
    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect($service->getHpPairs(2))->toBe([2 => 'Basic (B)', 3 => 'cPanel plan'])
        ->and($service->getHpPairs())->toBe([1 => 'Basic (A)', 2 => 'Basic (B)', 3 => 'cPanel plan']);
});
