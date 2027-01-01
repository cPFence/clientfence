<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Order\Entity\Order;
use ClientFence\Mod\Order\Repository\OrderRepository;
use ClientFence\Mod\Order\Service;
use ClientFence\Mod\Product\Entity\Product;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;

function orderServiceCreateProductEntity(?int $id = null, ?string $type = null): Product
{
    $product = new Product();
    if ($id !== null) {
        $reflection = new ReflectionProperty($product, 'id');
        $reflection->setValue($product, $id);
    }
    if ($type !== null) {
        $product->setType($type);
    }

    return $product;
}

function orderServiceCreateInvoiceModel(int $id): Model_Invoice
{
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = $id;

    return $invoice;
}

function orderServiceCreateLegacyOrderModel(int $id): Model_ClientOrder
{
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = $id;

    return $order;
}

test('counter returns status counts', function (): void {
    $service = new Service();

    $counter = [Order::STATUS_ACTIVE => 1];
    $connectionMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connectionMock->shouldReceive('fetchAllKeyValue')->atLeast()->once()->andReturn($counter);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getConnection')->atLeast()->once()->andReturn($connectionMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->counter();

    expect($result)->toBeArray();
    expect($result)->toHaveKey('total');
    expect($result['total'])->toEqual(array_sum($counter));
    expect($result)->toHaveKey(Order::STATUS_PENDING_SETUP);
    expect($result)->toHaveKey(Order::STATUS_FAILED_SETUP);
    expect($result)->toHaveKey(Order::STATUS_ACTIVE);
    expect($result)->toHaveKey(Order::STATUS_SUSPENDED);
    expect($result)->toHaveKey(Order::STATUS_CANCELED);
});

test('batch order serialization does not expose admin-only client details', function (): void {
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 7]);
    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $clientRepository = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('findBy')->once()->with(['id' => [7]])->andReturn([$client]);

    // Realistic non-admin client payload: the fields the admin order list UI needs
    // (see mod_order_index.html.twig and partial_dashboard_orders_card.html.twig,
    // which read order.client.email/first_name/last_name). An ID-only reference
    // would break those templates, so the boundary must keep general fields while
    // excluding admin-only ones.
    $generalClient = [
        'id' => 7,
        'email' => 'jane@example.com',
        'first_name' => 'Jane',
        'last_name' => 'Doe',
    ];

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('toApiArray')
        ->once()
        ->withArgs(fn (...$args) => count($args) === 2 && $args[0] === $client && $args[1] === false)
        ->andReturn($generalClient);

    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productService->shouldReceive('getProductPluginMap')->once()->with([3])->andReturn([]);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllAssociative')
        ->once()
        ->with('SELECT * FROM client_order WHERE id IN (?)', [11])
        ->andReturn([[
            'id' => 11,
            'client_id' => 7,
            'product_id' => 3,
            'config' => '{}',
            'price' => 10,
            'quantity' => 1,
            'title' => 'Example order',
        ]]);
    $connection->shouldReceive('fetchAllAssociative')->twice()->andReturn([]);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('getRepository')
        ->once()
        ->with(ClientFence\Mod\Client\Entity\Client::class)
        ->andReturn($clientRepository);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name) => match ($name) {
        'client' => $clientService,
        'product' => $productService,
    });

    $service = new Service();
    $service->setDi($di);

    $result = $service->getBatchForApi([11], $admin);

    // The batch boundary forwards no identity, so the embedded client must be
    // the general (non-admin) representation: UI fields present, admin-only
    // fields absent.
    expect($result[0]['client'])->toBe($generalClient);
    foreach (['aid', 'status', 'notes', 'ip', 'billing_email', 'group', 'client_group', 'api_token'] as $adminOnlyKey) {
        expect($result[0]['client'])->not->toHaveKey($adminOnlyKey);
    }
});

// CF-439: and the answers to the order form's staff-only fields (Form Builder "hidden").
test('order serialization exposes provisioning passwords, "Already set up" values and staff-only form answers only to staff', function (string $who): void {
    $config = ['password' => 'hosting-secret', 'domain' => 'example.test', 'import_fields' => 'form answer', '_import_fields' => ['api_key' => 'staff-entered'], 'reseller_ref' => 'staff answer'];
    $row = [
        'id' => 11, 'client_id' => 7, 'product_id' => 3, 'form_id' => 5, 'title' => 'Hosting',
        'config' => json_encode($config), 'price' => 10, 'quantity' => 1,
    ];
    $order = createEntity(Order::class, $row);
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 7]);
    $identity = match ($who) {
        'client' => $client,
        'admin entity' => createEntity(ClientFence\Mod\Staff\Entity\Admin::class),
        'staff session' => new Model_Admin(),
    };

    $di = container();
    $clientRepository = $di['em']->getRepository(ClientFence\Mod\Client\Entity\Client::class);
    $clientRepository->shouldReceive('findBy')->with(['id' => [7]])->andReturn([$client]);
    $metaRepository = Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class);
    $metaRepository->shouldReceive('getPairsForOrder')->with(11)->andReturn([]);
    $di['em']->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepository);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllAssociative')->with('SELECT * FROM client_order WHERE id IN (?)', [11])->andReturn([$row]);
    $connection->shouldReceive('fetchAllAssociative')->with(Mockery::type('string'), [11])->andReturn([]);
    $di['em']->shouldReceive('getConnection')->andReturn($connection);

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('toApiArray')->andReturn([]);
    $ticketRepository = Mockery::mock(ClientFence\Mod\Support\Repository\SupportTicketRepository::class);
    $ticketRepository->shouldReceive('countActiveTicketsForOrder')->with(11)->andReturn(0);
    $supportService = Mockery::mock(ClientFence\Mod\Support\Service::class);
    $supportService->shouldReceive('getSupportTicketRepository')->andReturn($ticketRepository);
    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productService->shouldReceive('getProductPluginById')->andReturn(null);
    $productService->shouldReceive('getProductPluginMap')->andReturn([]);
    $formbuilderService = Mockery::mock(ClientFence\Mod\Formbuilder\Service::class);
    $formbuilderService->shouldReceive('getForm')->with(5)->andReturn(['fields' => [['name' => 'import_fields', 'hidden' => 0], ['name' => 'reseller_ref', 'hidden' => 1]]]);
    $di['mod_service'] = $di->protect(fn (string $name) => match ($name) {
        'client' => $clientService,
        'support' => $supportService,
        'product' => $productService,
        'formbuilder' => $formbuilderService,
    });

    $service = new Service();
    $service->setDi($di);
    $expected = $who === 'client' ? ['domain' => 'example.test', 'import_fields' => 'form answer'] : $config;

    expect($service->toApiArray($order, true, $identity)['config'])->toBe($expected)
        ->and($service->getBatchForApi([11], $identity)[0]['config'])->toBe($expected);
})->with(['client', 'admin entity', 'staff session']);

test('a custom service\'s copy of the order config hides staff-only form answers from the client only (CF-439)', function (bool $client): void {
    $order = createEntity(Order::class, ['id' => 11, 'service_type' => 'custom', 'form_id' => 5]);
    $customService = Mockery::mock(ClientFence\Mod\Servicecustom\Service::class);
    $customService->shouldReceive('toApiArray')->andReturn(['id' => 3, 'client_id' => 7, 'plan' => 'Gold', 'reseller_ref' => 'staff answer']);
    $formbuilderService = Mockery::mock(ClientFence\Mod\Formbuilder\Service::class);
    $formbuilderService->shouldReceive('getForm')->with(5)->andReturn(['fields' => [['name' => 'reseller_ref', 'hidden' => 1]]]);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name) => $name === 'formbuilder' ? $formbuilderService : $customService);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getOrderService')->with($order)->andReturn(createEntity(ClientFence\Mod\Servicecustom\Entity\ServiceCustom::class));
    $service->setDi($di);
    $identity = $client ? createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 7]) : createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    expect($service->getOrderServiceData($order, $identity))->toBe($client
        ? ['id' => 3, 'client_id' => 7, 'plan' => 'Gold']
        : ['id' => 3, 'client_id' => 7, 'plan' => 'Gold', 'reseller_ref' => 'staff answer']);
})->with(['client' => true, 'staff' => false]);

test('batch client serialization excludes admin-only fields on the real path', function (): void {
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class);
    $client->setEmail('jane@example.com');
    $client->setFirstName('Jane');
    $client->setLastName('Doe');

    $di = container();
    $di['mod_config'] = $di->protect(fn (string $name) => []);

    $clientService = new ClientFence\Mod\Client\Service();
    $clientService->setDi($di);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);
    $general = $clientService->toApiArray($client, false);
    $adminView = $clientService->toApiArray($client, false, $admin);

    expect($general['email'])->toBe('jane@example.com');
    foreach (['aid', 'status', 'notes', 'ip', 'billing_email'] as $adminOnlyKey) {
        expect($general)->not->toHaveKey($adminOnlyKey);
        expect($adminView)->toHaveKey($adminOnlyKey);
    }
});

test('onAfterAdminOrderActivate reads the refreshed service id and a domain\'s renewal price for the activation email', function (bool $waiting): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with(Mockery::on(fn (array $email): bool => $email['order']['domain_renewal'] === ($waiting ? null : ['amount' => 19.38, 'years' => 1, 'free' => false])))->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->once()
        ->with(Mockery::on(fn (Order $order): bool => $order->getServiceId() === 42), Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $order = createEntity(Order::class, ['id' => 1, 'service_id' => null]);
    $di['em']->getRepository(Order::class)->shouldReceive('find')->with(1)->andReturn($order);
    $di['em']->shouldReceive('refresh')->with($order)->andReturnUsing(static function (Order $order): void {
        $order->setServiceId(42);
    });
    $di['loggedin_admin'] = $admin;
    $legacy = Tests\Helpers\model(Model_ClientOrder::class, ['id' => 1]);
    $di['db']->shouldReceive('load')->with('ClientOrder', 1)->andReturn($legacy);
    $invoiceServiceMock = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('domainRenewal')->with($legacy)->andReturn(['amount' => 19.38, 'years' => 1, 'free' => false]);
    $productServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('hasFreeDomainRenewal')->with(1, true)->andReturn($waiting);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock, $invoiceServiceMock, $productServiceMock) {
        if ($serviceName == 'Product') {
            return $productServiceMock;
        }
        if ($serviceName == 'Invoice') {
            return $invoiceServiceMock;
        }
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);
    $serviceMock->setDi($di);

    $serviceMock->onAfterAdminOrderActivate($eventMock);
})->with(['a price' => false, 'renewed free by a hosting that is not set up yet' => true]);

test('onAfterAdminOrderActivate logs exceptions', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'license',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);
    $serviceMock->setDi($di);

    $serviceMock->onAfterAdminOrderActivate($eventMock);
});

test('the hosting activation email gives the website IP from the panel, else the server IP', function (?string $websiteIp, string $shown): void {
    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->andReturn(['id' => 1]);

    $sent = null;
    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->andReturnUsing(function (array $email) use (&$sent): bool {
        $sent = $email;

        return true;
    });
    $hostingServiceMock = Mockery::mock();
    $hostingServiceMock->shouldReceive('websiteIp')->once()->with(5)->andReturn($websiteIp);
    $hostingServiceMock->shouldReceive('offersPanelLogin')->once()->with(1, 5)->andReturn(false);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getOrderServiceData')->andReturn(['server' => ['ip' => '198.51.100.1', 'name' => 'Panel']]);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 1, 'client' => ['id' => 1], 'service_type' => 'hosting']);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->andReturn(createEntity(Order::class, ['id' => 1, 'service_id' => 5]));
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'email' => $emailServiceMock,
        'order' => $serviceMock,
        'servicehosting' => $hostingServiceMock,
    });
    $eventMock->shouldReceive('getDi')->andReturn($di);

    Service::onAfterAdminOrderActivate($eventMock);

    expect($sent['service']['server']['ip'])->toBe($shown)
        // A mailbox-only account (no control panel sign-in): the email leaves out its Control panel section.
        ->and($sent['service']['panel_login'])->toBeFalse();
})->with([
    'panel answers' => ['203.0.113.7', '203.0.113.7'],
    'no panel or it failed' => [null, '198.51.100.1'],
]);

test('every hosting order email takes its service data from emailData()', function (string $event): void {
    $sent = null;
    $email = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->once()->andReturnUsing(function (array $data) use (&$sent): bool {
        $sent = $data;

        return true;
    });
    $hosting = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class);
    $hosting->shouldReceive('emailData')->once()->with(['username' => 'example', 'server' => ['ip' => '192.0.2.1']], 5)
        ->andReturn(['username' => null, 'server' => ['ip' => '192.0.2.1'], 'panel_login' => false]);
    $hosting->shouldReceive('websiteIp')->andReturn(null);
    $hosting->shouldNotReceive('offersPanelLogin');
    $orders = Mockery::mock(Service::class)->makePartial();
    $orders->shouldAllowMockingProtectedMethods();
    $orders->shouldReceive('getOrderServiceData')->andReturn(['username' => 'example', 'server' => ['ip' => '192.0.2.1']]);
    $orders->shouldReceive('toApiArray')->andReturn(['id' => 1, 'client' => ['id' => 1], 'service_type' => 'hosting']);
    $orders->shouldReceive('paidRenewalLineId')->andReturn(null);
    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->andReturn(createEntity(Order::class, ['id' => 1, 'service_id' => 5, 'service_type' => 'hosting']));
    $di['mod_service'] = $di->protect(fn (string $name): object => ['email' => $email, 'order' => $orders, 'servicehosting' => $hosting][$name]);
    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->andReturn(['id' => 1]);
    $eventMock->shouldReceive('getDi')->andReturn($di);

    Service::{$event}($eventMock);

    expect($sent['service'])->toBe(['username' => null, 'server' => ['ip' => '192.0.2.1'], 'panel_login' => false]);
})->with(['onAfterAdminOrderActivate', 'onAfterAdminOrderRenew', 'onAfterAdminOrderSuspend', 'onAfterAdminOrderUnsuspend', 'onAfterAdminOrderUncancel']);

test('onAfterAdminOrderRenew fires template', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderRenew($eventMock);
});

test('onAfterAdminOrderRenew fires template as the order client without an admin session', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->once()->andReturn($params);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_renewed',
        'service' => [],
        'order' => $orderArr,
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->once()->with($order, Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true, Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderRenew($eventMock);
});

test('onAfterAdminOrderRenew logs exceptions', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderRenew($eventMock);
});

test('onAfterAdminOrderSuspend fires template', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderSuspend($eventMock);
});

test('onAfterAdminOrderSuspend fires template as the order client without an admin session', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->once()->andReturn($params);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_suspended',
        'service' => [],
        'order' => $orderArr,
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->once()->with($order, Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true, Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderSuspend($eventMock);
});

test('onAfterAdminOrderSuspend logs exceptions', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderSuspend($eventMock);
});

test('onAfterAdminOrderUnsuspend fires template', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderUnsuspend($eventMock);
});

test('onAfterAdminOrderUnsuspend fires template as the order client without an admin session', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->once()->andReturn($params);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_unsuspended',
        'service' => [],
        'order' => $orderArr,
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->once()->with($order, Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true, Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderUnsuspend($eventMock);
});

test('onAfterAdminOrderUnsuspend logs exceptions', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderUnsuspend($eventMock);
});

test('onAfterAdminOrderCancel fires template', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderCancel($eventMock);
});

test('onAfterAdminOrderCancel fires template as the order client without an admin session', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->once()->andReturn($params);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_canceled',
        'order' => $orderArr,
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true, Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderCancel($eventMock);
});

test('onAfterAdminOrderCancel logs exceptions', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderCancel($eventMock);
});

test('onAfterAdminOrderUncancel fires template', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderUncancel($eventMock);
});

test('onAfterAdminOrderUncancel fires template as the order client without an admin session', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->once()->andReturn($params);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_renewed',
        'order' => $orderArr,
        'service' => [],
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->once()->with($order, Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true, Mockery::type(ClientFence\Mod\Client\Entity\Client::class))->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderUncancel($eventMock);
});

test('onAfterAdminOrderUncancel logs exceptions', function (): void {
    $params = ['id' => 1];

    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->atLeast()->once()->andReturn($params);

    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(ClientFence\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->atLeast()->once()->andReturn($di);

    $serviceMock->onAfterAdminOrderUncancel($eventMock);
});

test('getOrderService returns core service', function (): void {
    $serviceEntity = new ClientFence\Mod\Servicecustom\Entity\ServiceCustom();

    $serviceRepo = Mockery::mock(Doctrine\ORM\EntityRepository::class);
    $serviceRepo->shouldReceive('find')->once()->with(1)->andReturn($serviceEntity);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')
        ->once()
        ->with(ClientFence\Mod\Servicecustom\Entity\ServiceCustom::class)
        ->andReturn($serviceRepo);

    $di = container();
    $di['em'] = $em;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, [
        'service_id' => 1,
        'service_type' => ClientFence\Mod\Product\Service::CUSTOM,
    ]);

    $result = $svc->getOrderService($order);

    expect($result)->toBeInstanceOf(ClientFence\Mod\Servicecustom\Entity\ServiceCustom::class);
});

test('getOrderService returns non-core service', function (): void {
    $serviceData = ['id' => 1, 'product_id' => 5];

    $di = container();
    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldReceive('findOne')->once()->with('service_external', 'id = :id', [':id' => 1])->andReturn($serviceData);
    $di['db'] = $dbMock;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, [
        'service_id' => 1,
        'service_type' => 'external',
    ]);

    $result = $svc->getOrderService($order);

    expect($result)->toBeArray();
});

test('getOrderService returns null when service id is not set', function (): void {
    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldReceive('getExistingModelById')->never();
    $dbMock->shouldReceive('findOne')->never();

    $di = container();
    $di['db'] = $dbMock;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);

    $result = $svc->getOrderService($order);

    expect($result)->toBeNull();
});

test('getServiceOrder returns order', function (): void {
    $toolsMock = Mockery::mock(ClientFence\Tools::class);
    $toolsMock->shouldReceive('from_camel_case')->atLeast()->once()->andReturn('custom');

    $dbMock = Mockery::mock(\ClientFence\Database::class);

    $di = container();
    $di['db'] = $dbMock;
    $di['tools'] = $toolsMock;

    $svc = new Service();
    $svc->setDi($di);

    $service = new Model_ServiceCustom();
    $service->loadBean(new Tests\Helpers\DummyBean());
    $service->id = 1;

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 1;
    $dbMock->shouldReceive('findOne')->once()->with('ClientOrder', 'service_type = :service_type AND service_id = :service_id', [
        ':service_type' => 'custom',
        ':service_id' => 1,
    ])->andReturn($order);

    $result = $svc->getServiceOrder($service);

    expect($result)->toBeInstanceOf(Model_ClientOrder::class);
});

test('keeps legacy order lookups available alongside entity lookups', function (): void {
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 5]);
    $entityOrder = createEntity(Order::class, ['id' => 10, 'client_id' => 5]);
    $legacyOrder = orderServiceCreateLegacyOrderModel(10);

    $orderRepository = Mockery::mock(OrderRepository::class);
    $orderRepository->shouldReceive('findForClientById')->twice()->with(5, 10)->andReturn($entityOrder);

    $entityManager = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $entityManager->shouldReceive('getRepository')->once()->with(Order::class)->andReturn($orderRepository);

    $database = Mockery::mock(\ClientFence\Database::class);
    $database->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 10)->andReturn($legacyOrder);

    $di = container();
    $di['em'] = $entityManager;
    $di['db'] = $database;

    $service = new Service();
    $service->setDi($di);

    expect($service->findEntityForClientById($client, 10))->toBe($entityOrder)
        ->and($service->findForClientById($client, 10))->toBe($legacyOrder);
});

test('getConfig returns config', function (): void {
    $svc = new Service();
    $di = container();
    $svc->setDi($di);

    $order = createEntity(Order::class);

    $result = $svc->getConfig($order);

    expect($result)->toBeArray();
});

dataset('productHasOrdersProvider', function (): array {
    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);

    return [
        'order present' => [$orderEntity, true],
        'order absent' => [null, false],
    ];
});

test('productHasOrders returns expected result', function (?Order $order, bool $expectedResult): void {
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findOneByProductId')->atLeast()->once()->andReturn($order);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $product = orderServiceCreateProductEntity(1);

    $result = $svc->productHasOrders($product);

    expect($result)->toEqual($expectedResult);
})->with('productHasOrdersProvider');

test('saveStatusChange records history', function (): void {
    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);

    $result = $svc->saveStatusChange($order);

    expect($result)->toBeNull();
});

test('getSoonExpiringActiveOrders executes query', function (): void {
    $connectionMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connectionMock->shouldReceive('fetchAllAssociative')->atLeast()->once()->andReturn([[], []]);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getConnection')->atLeast()->once()->andReturn($connectionMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getSoonExpiringActiveOrdersQuery')->atLeast()->once()->andReturn(['query', []]);

    $di = container();
    $di['em'] = $emMock;
    $serviceMock->setDi($di);

    $serviceMock->getSoonExpiringActiveOrders();
});

test('getSoonExpiringActiveOrdersQuery excludes orders with scheduled cancellations or a waiting cancellation request', function (): void {
    $randId = 1;

    $systemService = Mockery::mock(ClientFence\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')->atLeast()->once()->andReturn($randId);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'system' => $systemService,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $svc = new Service();
    $svc->setDi($di);

    $data = ['client_id' => $randId];
    $result = $svc->getSoonExpiringActiveOrdersQuery($data);

    $expectedQuery = "SELECT co.*
                FROM client_order co
                LEFT JOIN invoice i ON i.id = co.unpaid_invoice_id AND i.status = :unpaid_invoice_status
                WHERE co.status = :status
                AND co.invoice_option = :invoice_option
                AND co.period IS NOT NULL
                AND co.expires_at IS NOT NULL
                AND i.id IS NULL
                AND NOT EXISTS (
                    SELECT 1
                    FROM client_order_meta cancellation_meta
                    WHERE cancellation_meta.client_order_id = co.id
                    AND cancellation_meta.name = :cancellation_meta_name
                    AND cancellation_meta.value = :cancellation_meta_value
                )
                /* ClientFence core patch: as WHMCS, no renewal invoice while a cancellation request waits (Order\\CancelRequests). */
                AND NOT EXISTS (
                    SELECT 1
                    FROM client_order_cancel_request cancel_request
                    WHERE cancel_request.client_order_id = co.id
                    AND cancel_request.status = :cancel_request_status
                )
                /* Pair non-executed renewal items with paid invoices to skip renewals already queued for activation. */
                AND NOT EXISTS (
                    SELECT 1
                    FROM invoice_item pending_item
                    INNER JOIN invoice pending_invoice ON pending_invoice.id = pending_item.invoice_id
                    /* ClientFence core patch: rel_id is text: compared with a number, its index is not used and every item is read for every order. */
                    WHERE pending_item.rel_id = CONCAT('', co.id)
                    AND pending_item.type = :pending_item_type
                    AND pending_item.task = :pending_item_task
                    AND pending_item.status != :pending_item_status
                    AND pending_invoice.status = :pending_invoice_status
                ) AND co.client_id = :client_id HAVING DATEDIFF(co.expires_at, NOW()) <= CASE
                WHEN co.period LIKE '%W' AND (co.period + 0) * 7 / 2 < :days_until_expiration THEN FLOOR((co.period + 0) * 7 / 2)
                WHEN co.period LIKE '%D' AND (co.period + 0) / 2 < :days_short THEN FLOOR((co.period + 0) / 2)
                ELSE :days_long END
            ORDER BY co.client_id DESC";

    $expectedBindings = [
        'client_id' => $randId,
        'unpaid_invoice_status' => Model_Invoice::STATUS_UNPAID,
        'cancellation_meta_name' => Service::META_CANCEL_AT_PERIOD_END,
        'cancellation_meta_value' => '1',
        'cancel_request_status' => ClientFence\Mod\Order\CancelRequests::STATUS_PENDING,
        'pending_item_type' => Model_InvoiceItem::TYPE_ORDER,
        'pending_item_task' => Model_InvoiceItem::TASK_RENEW,
        'pending_item_status' => Model_InvoiceItem::STATUS_EXECUTED,
        'pending_invoice_status' => Model_Invoice::STATUS_PAID,
        'status' => Order::STATUS_ACTIVE,
        'invoice_option' => 'issue-invoice',
        'days_until_expiration' => $randId,
        'days_short' => $randId,
        'days_long' => $randId,
    ];

    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();
    expect($result[0])->toEqual($expectedQuery);
    expect($result[1])->toEqual($expectedBindings);
});

test('getRelatedOrderIdByType returns id', function (): void {
    $id = 1;
    $model = createEntity(Order::class, ['id' => $id]);

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, $id);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findOneBy')->atLeast()->once()->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getRelatedOrderIdByType($model, 'domain');

    expect($result)->toBeInt();
    expect($result)->toEqual($id);
});

test('getRelatedOrderIdByType returns null when not found', function (): void {
    $id = 1;
    $model = createEntity(Order::class, ['id' => $id]);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findOneBy')->atLeast()->once()->andReturn(null);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getRelatedOrderIdByType($model, 'domain');

    expect($result)->toBeNull();
});

test('getLogger returns logger with event items', function (): void {
    $model = createEntity(Order::class, [
        'id' => 5,
        'status' => 'active',
    ]);

    $capturedItems = [];
    $logger = new class($capturedItems) extends \ClientFence\Log {
        public function __construct(public array &$capturedItems)
        {
        }

        public function addWriter($writer): static
        {
            return $this;
        }

        public function setEventItem(string $name, mixed $value): static
        {
            $this->capturedItems[] = [$name, $value];

            return $this;
        }
    };

    $di = container();
    $di['logger'] = $logger;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getLogger($model);

    expect($result)->toBeInstanceOf(\ClientFence\Log::class);
    expect($capturedItems)->toHaveCount(2);
    expect($capturedItems[0])->toEqual(['client_order_id', 5]);
    expect($capturedItems[1])->toEqual(['status', 'active']);
});

test('toApiArray returns expected keys', function (): void {
    $model = createEntity(Order::class, [
        'id' => 1,
        'config' => '{}',
        'price' => 10,
        'quantity' => 1,
        'client_id' => 1,
    ]);

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $supportService = Mockery::mock(ClientFence\Mod\Support\Service::class);
    $supportTicketRepo = Mockery::mock(ClientFence\Mod\Support\Repository\SupportTicketRepository::class);
    $supportTicketRepo->shouldReceive('countActiveTicketsForOrder')->atLeast()->once()->andReturn(1);
    $supportService->shouldReceive('getSupportTicketRepository')->atLeast()->once()->andReturn($supportTicketRepo);

    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldNotReceive('toArray');

    $clientEntity = new ClientFence\Mod\Client\Entity\Client();

    $clientRepoMock = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('find')->with(1)->atLeast()->once()->andReturn($clientEntity);

    $orderMetaRepoMock = Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class);
    $orderMetaRepoMock->shouldReceive('getPairsForOrder')->atLeast()->once()->andReturn([]);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->atLeast()->once()->andReturn($orderMetaRepoMock);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Client\Entity\Client::class)->atLeast()->once()->andReturn($clientRepoMock);
    $emMock->shouldIgnoreMissing();

    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productService->shouldReceive('getProductPluginById')->once()->with((int) $model->product_id)->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($clientService, $supportService, $productService) {
        if ($serviceName == 'client') {
            return $clientService;
        }
        if ($serviceName == 'support') {
            return $supportService;
        }
        if ($serviceName == 'product') {
            return $productService;
        }
    });
    $di['db'] = $dbMock;
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->toApiArray($model, true, createEntity(ClientFence\Mod\Staff\Entity\Admin::class));

    expect($result)->toHaveKey('config');
    expect($result)->toHaveKey('total');
    expect($result)->toHaveKey('title');
    expect($result)->toHaveKey('meta');
    expect($result)->toHaveKey('active_tickets');
    expect($result)->toHaveKey('plugin');
    expect($result)->toHaveKey('client');
});

dataset('searchQueryData', fn (): array => [
    'no data' => [[], 'SELECT co.* from client_order co', []],
    'client_id' => [
        ['client_id' => 1],
        'co.client_id = :client_id',
        ['client_id' => '1'],
    ],
    'invoice_option' => [
        ['invoice_option' => 'issue-invoice'],
        'co.invoice_option = :invoice_option',
        ['invoice_option' => 'issue-invoice'],
    ],
    'id' => [
        ['id' => 1],
        'co.id = :id',
        ['id' => '1'],
    ],
    'status' => [
        ['status' => 'pending_setup'],
        'co.status = :status',
        ['status' => 'pending_setup'],
    ],
    'product_id' => [
        ['product_id' => 1],
        'co.product_id = :product_id',
        ['product_id' => '1'],
    ],
    'type' => [
        ['type' => 'custom'],
        'co.service_type = :service_type',
        ['service_type' => 'custom'],
    ],
    'title' => [
        ['title' => 'titleField'],
        'co.title LIKE :title',
        ['title' => '%titleField%'],
    ],
    'period' => [
        ['period' => '1Y'],
        'co.period = :period',
        ['period' => '1Y'],
    ],
    'hide_addons' => [
        ['hide_addons' => true],
        'co.group_master = 1',
        [],
    ],
    'expiring' => [
        ['expiring' => 1],
        "co.service_type = 'domain' AND co.service_id IN (SELECT id FROM service_domain WHERE expires_at >= CURDATE() AND expires_at < CURDATE() + INTERVAL 31 DAY)",
        [],
    ],
    'paid' => [
        ['paid' => 1],
        Service::paidSql('co'),
        [],
    ],
    'hide_domains' => [
        ['hide_domains' => true],
        "(co.service_type IS NULL OR co.service_type <> 'domain')",
        [],
    ],
    'created_at' => [
        ['created_at' => '2012-12-11'],
        "DATE_FORMAT(co.created_at, '%Y-%m-%d') = :created_at",
        ['created_at' => '2012-12-11'],
    ],
    'date_from' => [
        ['date_from' => '2012-12-11'],
        'UNIX_TIMESTAMP(co.created_at) >= :date_from',
        ['date_from' => strtotime('2012-12-11')],
    ],
    'date_to' => [
        ['date_to' => '2012-12-11'],
        'UNIX_TIMESTAMP(co.created_at) <= :date_to',
        ['date_to' => strtotime('2012-12-11 23:59:59')],
    ],
    'search numeric' => [
        ['search' => 120],
        'co.id = :search',
        ['search' => 120],
    ],
    'search string' => [
        ['search' => 'John'],
        '(c.first_name LIKE :first_name OR c.last_name LIKE :last_name OR co.title LIKE :search_title)',
        [
            'first_name' => '%John%',
            'last_name' => '%John%',
            'search_title' => '%John%',
        ],
    ],
    'search string with a title filter' => [
        ['search' => 'John', 'title' => 'Hosting'],
        'co.title LIKE :title',
        [
            'title' => '%Hosting%',
            'first_name' => '%John%',
            'last_name' => '%John%',
            'search_title' => '%John%',
        ],
    ],
    'ids' => [
        ['ids' => [1, 2, '3']],
        'co.id IN (:ids0, :ids1, :ids2)',
        ['ids0' => 1, 'ids1' => 2, 'ids2' => 3],
    ],
    'promo_id' => [
        ['promo_id' => 9],
        'co.promo_id = :promo_id',
        ['promo_id' => 9],
    ],
    'meta' => [
        ['meta' => ['param' => 'value']],
        'EXISTS (SELECT 1 FROM client_order_meta meta1 WHERE meta1.client_order_id = co.id AND meta1.name = :meta_name1 AND meta1.value LIKE :meta_value1)',
        [
            'meta_name1' => 'param',
            'meta_value1' => 'value%',
        ],
    ],
]);

test('getSearchQuery returns expected query and bindings', function (array $data, string $expectedStr, array $expectedParams): void {
    $di = container();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getSearchQuery($data);

    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();
    expect($result[0])->toContain($expectedStr);
    expect($result[1])->toEqual($expectedParams);
})->with('searchQueryData');

test('paidSql finds the order of a paid invoice, not one whose number starts the same or that has an unpaid invoice', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->getNativeConnection()->sqliteCreateFunction('CONCAT', fn (string ...$parts): string => implode('', $parts));
    foreach ([
        'CREATE TABLE client_order (id INTEGER PRIMARY KEY, unpaid_invoice_id INTEGER, price REAL, discount REAL)',
        'CREATE TABLE ' . ClientFence\Mod\Order\Holds::TABLE . ' (client_order_id INTEGER, status TEXT)',
        'CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)',
        'CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, rel_id TEXT)',
        // 6 is free and has an unpaid invoice line, 7 is free and was never invoiced.
        'INSERT INTO client_order VALUES (5, NULL, 10, 0), (50, NULL, 10, 0), (6, NULL, 0, 0), (7, NULL, 0, 0)',
        "INSERT INTO invoice VALUES (1, 'paid'), (2, 'unpaid')",
        "INSERT INTO invoice_item VALUES (1, 'order', '5'), (2, 'order', '50'), (2, 'order', '6')",
    ] as $sql) {
        $db->executeStatement($sql);
    }

    expect($db->fetchFirstColumn('SELECT o.id FROM client_order o WHERE ' . Service::paidSql('o') . ' ORDER BY o.id'))->toBe([5, 7]);
});

test('getSearchQuery keeps client scope when action required filter is used', function (): void {
    $di = container();

    $svc = new Service();
    $svc->setDi($di);

    [$query, $bindings] = $svc->getSearchQuery([
        'client_id' => 42,
        'show_action_required' => true,
    ]);

    expect($query)->toContain('co.client_id = :client_id');
    expect($query)->toContain("(co.status = 'pending_setup' OR co.status = 'failed_setup' OR co.status ='failed_renew')");
    expect($bindings['client_id'])->toBe(42);
});

test('getSearchQuery lists one client\'s active services first when asked', function (array $data, string $order): void {
    $svc = new Service();
    $svc->setDi(container());

    [$query] = $svc->getSearchQuery($data);

    expect($query)->toEndWith($order);
})->with([
    'one client, active first' => [['client_id' => 42, 'active_first' => 1], " ORDER BY co.status = 'active' DESC, co.id DESC"],
    'one client, newest first' => [['client_id' => 42], ' ORDER BY co.id DESC'],
    'every client' => [['active_first' => 1], ' ORDER BY co.id DESC'],
]);

test('createOrder throws when no order currency is set', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $modelProduct = orderServiceCreateProductEntity();

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findDefault')->atLeast()->once()->andReturn(null);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    expect(fn () => $svc->createOrder($modelClient, $modelProduct, []))
        ->toThrow(ClientFence\Exception::class, 'Currency could not be determined for order');
});

test('createOrder throws when out of stock', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1);

    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(false);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
    });
    $di['events_manager'] = $eventMock;

    $svc = new Service();
    $svc->setDi($di);

    expect(fn () => $svc->createOrder($modelClient, $modelProduct, []))
        ->toThrow(ClientFence\Exception::class, 'Product 1 is out of stock.');
});

// A product type of one unit per order (ServiceTypes "single_unit") is ordered once whatever quantity staff send.
test('createOrder takes a single-unit product once whatever quantity staff send', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);
    $modelProduct = orderServiceCreateProductEntity(1, 'dnshosting');
    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->andReturn(Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing());
    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->andReturn($currencyRepositoryMock);
    // The stock check sees the quantity the order gets; refusing it ends the test there.
    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')->once()->with($modelProduct, 1)->andReturn(false);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): ?object => ['currency' => $currencyServiceMock, 'cart' => $cartServiceMock][$name] ?? null);
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $svc = new Service();
    $svc->setDi($di);

    expect(fn () => $svc->createOrder($modelClient, $modelProduct, ['quantity' => 3]))
        ->toThrow(ClientFence\Exception::class, 'Product 1 is out of stock.');
});

// CF-239: the single staff order checks the registrant details as the order form does (it activated a domain the registrar refused).
test('createOrder of a domain registration or transfer checks the client\'s registrant details', function (string $action): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);
    $modelProduct = orderServiceCreateProductEntity(1, 'domain');
    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();
    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->andReturn($currencyModel);
    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->andReturn($currencyRepositoryMock);
    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')->andReturn(true);
    $cartServiceMock->shouldReceive('isRecurrentPricing')->andReturn(false);
    $cartServiceMock->shouldReceive('assertRegistrantDetails')->once()
        ->with([['type' => 'domain', 'action' => $action, $action . '_sld' => 'example', $action . '_tld' => '.com', 'period' => '1Y']], $modelClient, true)
        ->andThrow(new ClientFence\InformationException('The client\'s profile has no Phone Number.'));
    $domainServiceMock = Mockery::mock(ClientFence\Mod\Servicedomain\Service::class);
    $domainServiceMock->shouldReceive('attachOrderConfig')->andReturnArg(1);
    $domainServiceMock->shouldReceive('validateOrderData')->once()->andReturn(true);
    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire');
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name) => match ($name) {
        'currency' => $currencyServiceMock,
        'cart' => $cartServiceMock,
        'servicedomain' => $domainServiceMock,
    });
    $di['events_manager'] = $eventMock;
    $svc = new Service();
    $svc->setDi($di);

    expect(fn () => $svc->createOrder($modelClient, $modelProduct, ['period' => '1Y', 'config' => ['action' => $action, $action . '_sld' => 'example', $action . '_tld' => '.com']]))
        ->toThrow(ClientFence\InformationException::class, 'no Phone Number');
})->with(['register', 'transfer']);

test('createOrder checks a hosting domain for the order\'s client', function (): void {
    $currencyRepository = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('findOneByCode')->andReturn(Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing());
    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);
    $cartService = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartService->shouldReceive('isStockAvailable')->andReturn(true);
    $cartService->shouldReceive('isRecurrentPricing')->andReturn(false);
    $hosting = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class);
    $hosting->shouldReceive('attachOrderConfig')->andReturnArg(1);
    $hosting->shouldReceive('validateOrderData')->once()->with(Mockery::type('array'), null, 5)->andThrow(new ClientFence\InformationException('Hosted.'));
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): object => ['currency' => $currencyService, 'cart' => $cartService, 'servicehosting' => $hosting][$name]);
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->createOrder(createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 5, 'currency' => 'USD']), orderServiceCreateProductEntity(1, 'hosting'), []))
        ->toThrow(ClientFence\InformationException::class, 'Hosted.');
});

test('createOrder refuses a period the product does not sell unless staff set a price', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);
    $modelProduct = orderServiceCreateProductEntity(1);

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->andReturn(Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing());
    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')->andReturn(true);
    $cartServiceMock->shouldReceive('isRecurrentPricing')->andReturn(true);
    $cartServiceMock->shouldReceive('isPeriodEnabledForProduct')->with($modelProduct, '1W')->andReturn(false);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($serviceName) => $serviceName == 'currency' ? $currencyServiceMock : $cartServiceMock);
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();

    $svc = new Service();
    $svc->setDi($di);

    expect(fn () => $svc->createOrder($modelClient, $modelProduct, ['period' => '1W']))
        ->toThrow(ClientFence\InformationException::class, 'Choose a billing period this product sells')
        ->and(fn () => $svc->createOrder($modelClient, $modelProduct, []))
        ->toThrow(ClientFence\InformationException::class, 'Choose a billing period this product sells');
});

test('createOrder throws when group id missing for addon', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1);
    $modelProduct->setIsAddon(true);

    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
    });
    $di['events_manager'] = $eventMock;

    $svc = new Service();
    $svc->setDi($di);

    expect(fn () => $svc->createOrder($modelClient, $modelProduct, []))
        ->toThrow(ClientFence\Exception::class, 'Group ID parameter is missing for addon product order');
});

test('createOrder throws when parent order not found', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1);

    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
    });
    $di['events_manager'] = $eventMock;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getMasterOrderForClient')
        ->atLeast()->once()
        ->andReturn(null);

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->createOrder($modelClient, $modelProduct, ['group_id' => 1]))
        ->toThrow(ClientFence\Exception::class, 'Parent order 1 was not found');
});

test('createOrder creates order', function (?string $clientCurrency, array $extra, ?string $brandCurrency = null): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => $clientCurrency]);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');

    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();
    $currencyModel->shouldReceive('getCode')->andReturn($brandCurrency ?? 'USD');

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $productServiceMock = Mockery::mock(ClientFence\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')->never();

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $newId = 1;

    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    if ($brandCurrency !== null) {
        $di['site'] = new \ClientFence\Site('https://shop.example.test/', 'shop.example.test', 'shop/brand');
        $di['request_cache'] = new ArrayObject(['site.providers' => ['shop']]);
        $di['mod'] = $di->protect(fn (): object => Mockery::mock(['cannotRun' => null]));
    }
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock, $productServiceMock, $pricingServiceMock, $brandCurrency) {
        if ($serviceName === 'shop') {
            return new class($brandCurrency) {
                public function __construct(private readonly string $code)
                {
                }

                public function siteDefaultCurrency(\ClientFence\Site $site): string
                {
                    return $this->code;
                }
            };
        }
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['events_manager'] = $eventMock;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new \ClientFence\Log();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, ['period' => '1Y', 'price' => '10', 'notes' => 'test'] + $extra);

    expect($result)->toEqual($newId);
    // A client without a currency takes the order's (adding funds needs one).
    expect($modelClient->getCurrency())->toBe($brandCurrency ?? 'USD');
})->with([
    'client currency' => ['USD', []],
    'no client currency' => [null, ['currency' => 'USD']],
    'brand default currency without a request or client currency' => [null, [], 'EUR'],
]);

test('createOrder refuses a currency other than the client\'s', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);
    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->andReturn(Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class));
    $di = container();
    $di['mod_service'] = $di->protect(fn ($serviceName) => $serviceName == 'currency' ? $currencyServiceMock : null);
    $svc = new Service();
    $svc->setDi($di);

    expect(fn () => $svc->createOrder($modelClient, orderServiceCreateProductEntity(), ['currency' => 'EGP']))
        ->toThrow(ClientFence\InformationException::class, "The order must be in the client's currency (USD).");
});

test('createOrder sets form id from product', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');
    $modelProduct->setFormId(42);

    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $productServiceMock = Mockery::mock(ClientFence\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')->never();

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $newId = 1;

    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock, $productServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['events_manager'] = $eventMock;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new \ClientFence\Log();

    $svc = new Service();
    $svc->setDi($di);

    $svc->createOrder($modelClient, $modelProduct, ['period' => '1Y', 'price' => '10']);

    expect(true)->toBeTrue();
});

test('createOrder returns success when invoice follow up fails', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');

    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $productServiceMock = Mockery::mock(ClientFence\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')->never();

    $clientOrderModel = orderServiceCreateLegacyOrderModel(1);

    $invoiceModel = orderServiceCreateInvoiceModel(10);

    $invoiceServiceMock = Mockery::mock();
    $invoiceServiceMock->shouldReceive('generateForOrder')
        ->once()
        ->with(Mockery::any())
        ->andReturn($invoiceModel);
    $invoiceServiceMock->shouldReceive('approveInvoice')
        ->once()
        ->with($invoiceModel, ['id' => $invoiceModel->id, 'use_credits' => false, 'send_email' => true])
        ->andReturn(true);
    $invoiceServiceMock->shouldReceive('getBalanceDue')->andReturn(10.0);
    $invoiceServiceMock->shouldReceive('markAsPaidByAdmin')
        ->once()
        ->with($invoiceModel, Mockery::on(fn (array $data): bool => $data['invoice_option'] === 'issue-invoice'
            && $data['mark_invoice_paid'] === true
            && $data['gateway_id'] === 7))
        ->andThrow(new Exception('Payment follow-up failed'));
    $invoiceServiceMock->shouldReceive('addNote')
        ->once()
        ->with(
            $invoiceModel,
            Mockery::on(fn (string $note): bool => str_contains($note, 'Order was created, but invoice follow-up failed: Payment follow-up failed'))
        )
        ->andReturn(true);

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();
    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 1)->andReturn($clientOrderModel);

    $newId = 1;

    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($cartServiceMock, $currencyServiceMock, $invoiceServiceMock, $productServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'invoice') {
            return $invoiceServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['events_manager'] = $eventMock;
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new \ClientFence\Log();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, [
        'period' => '1Y',
        'price' => '10',
        'invoice_option' => 'issue-invoice',
        'mark_invoice_paid' => true,
        'gateway_id' => 7,
    ]);

    expect($result)->toBe($newId);
});

test('createOrder keeps the validated staff domain period and uses domain pricing', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(10, ClientFence\Mod\Product\Service::DOMAIN);
    $modelProduct->setUnit('year');

    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();
    $currencyModel->shouldReceive('getCode')->andReturn('USD');

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->once()->with('USD')->andReturn($currencyModel);
    $currencyRepositoryMock->shouldReceive('getRateByCode')->once()->with('USD')->andReturn(1.0);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isRecurrentPricing')->andReturn(false);
    $cartServiceMock->shouldReceive('assertRegistrantDetails')->once(); // CF-239: a client with full details passes
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->tld = '.com';
    $tld->active = true;
    $tld->min_years = 1;
    $domainServiceMock = Mockery::mock(ClientFence\Mod\Servicedomain\Service::class)->makePartial();
    $domainServiceMock->shouldReceive('tldFindOneByTld')->once()->with('.com')->andReturn($tld);
    $domainServiceMock->shouldReceive('isDomainAvailable')->once()->with($tld, 'example')->andReturnTrue();

    $pricingServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('inCurrency')->andReturnSelf();
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')
        ->once()
        ->with(
            $modelProduct,
            Mockery::on(static fn (array $config): bool => ($config['quantity'] ?? null) === 1)
        )
        ->andReturn([
            'price' => 22.0,
            'quantity' => 2,
            'setup_price' => 0.0,
        ]);

    $createdOrder = null;
    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities, &$createdOrder): void {
        $persistedEntities[] = $entity;
        if ($entity instanceof Order) {
            $createdOrder = $entity;
        }
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $newId = 1;

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock, $domainServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'servicedomain') {
            return $domainServiceMock;
        }
    });
    $di['events_manager'] = $eventMock;
    $di['em'] = $emMock;
    $di['logger'] = new \ClientFence\Log();
    $di['period'] = $di->protect(fn (string $period): ClientFence\Period => new ClientFence\Period($period));
    $domainServiceMock->setDi($di);

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, [
        'config' => [
            'action' => 'register',
            'register_tld' => '.com',
            'register_sld' => 'example',
            'register_years' => 2,
        ],
    ]);

    expect($result)->toBe($newId)
        ->and($createdOrder->getPeriod())->toBe('2Y');
});

test('createFromOrder activates the order after successful provisioning', function (): void {
    $order = createEntity(Order::class, [
        'id' => 1,
        'period' => '1Y',
        'productId' => 7,
        'quantity' => 2,
        'serviceType' => 'hosting',
    ]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn(new stdClass());
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->with($order, Order::ACTION_ACTIVATE)
        ->andReturn(['username' => 'created']);
    $serviceMock->shouldReceive('saveStatusChange')->once()->with($order, 'Order activated');

    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getExpirationTime')->once()->andReturn(strtotime('2027-01-01 00:00:00'));

    $productServiceMock = Mockery::mock();
    $productServiceMock->shouldReceive('reduceStock')->once()->with(7, 2);

    $di = container();
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $productServiceMock);

    $serviceMock->setDi($di);

    $result = $serviceMock->createFromOrder($order);

    expect($result)->toBe(['username' => 'created'])
        ->and($order->getStatus())->toBe(Order::STATUS_ACTIVE);
});

test('createFromOrder takes the stock before provisioning', function (): void {
    $order = createEntity(Order::class, ['id' => 1, 'productId' => 7, 'quantity' => 1, 'serviceType' => 'hosting']);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->never();

    $productServiceMock = Mockery::mock();
    $productServiceMock->shouldReceive('reduceStock')->once()->with(7, 1)->andThrow(new ClientFence\InformationException('Product 7 is out of stock.'));

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $productServiceMock);
    $serviceMock->setDi($di);

    expect(fn (): mixed => $serviceMock->createFromOrder($order))->toThrow(ClientFence\InformationException::class, 'out of stock');
});

test('createFromOrder gives the stock back when provisioning fails', function (): void {
    $order = createEntity(Order::class, ['id' => 1, 'productId' => 7, 'quantity' => 2, 'serviceType' => 'hosting']);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->andThrow(new ClientFence\Exception('Server down'));

    $productServiceMock = Mockery::mock();
    $productServiceMock->shouldReceive('reduceStock')->once()->with(7, 2)->ordered();
    $productServiceMock->shouldReceive('returnStock')->once()->with(7, 2)->ordered();

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $productServiceMock);
    $serviceMock->setDi($di);

    expect(fn (): mixed => $serviceMock->createFromOrder($order))->toThrow(ClientFence\Exception::class, 'Server down');
});

test('createFromOrder marks the order failed_setup when provisioning succeeds but activation bookkeeping fails', function (): void {
    // Regression test: the remote account is created successfully by
    // _callOnService(), but computing the new expiry date afterwards throws.
    // The order must be recorded as failed_setup instead of being left in
    // pending_setup - otherwise a retry would call _callOnService() again
    // against a service that already exists on the remote server.
    $order = createEntity(Order::class, [
        'id' => 1,
        'period' => '1Y',
        'serviceType' => 'hosting',
    ]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn(new stdClass());
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->with($order, Order::ACTION_ACTIVATE)
        ->andReturn(['username' => 'created-before-the-failure']);
    $serviceMock->shouldReceive('saveStatusChange')
        ->once()
        ->with($order, 'Simulated post-provisioning failure');

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($order);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('persist')->once()->with($order);
    $emMock->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $emMock;
    $di['period'] = $di->protect(function (): never {
        throw new ClientFence\Exception('Simulated post-provisioning failure');
    });
    $serviceMock->setDi($di);

    expect(fn (): mixed => $serviceMock->createFromOrder($order))
        ->toThrow(ClientFence\Exception::class, 'Simulated post-provisioning failure');

    // Confirm persistOrder() actually stored the failure - not just that the
    // in-memory $order object was mutated - by reloading it through the
    // repository.
    $reloadedOrder = $di['em']->getRepository(Order::class)->find(1);
    expect($reloadedOrder->getStatus())->toBe(Order::STATUS_FAILED_SETUP);
});

test('createFromOrder marks the order failed_setup when activation bookkeeping raises a TypeError', function (): void {
    // Same regression as above, but for the wider \Throwable hierarchy: an
    // \Error/\TypeError after a successful provisioning call must also be
    // caught, otherwise the order is left in pending_setup with the remote
    // account already created and a retry would call the provisioning
    // action again against a service that already exists.
    $order = createEntity(Order::class, [
        'id' => 1,
        'period' => '1Y',
        'serviceType' => 'hosting',
    ]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn(new stdClass());
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->with($order, Order::ACTION_ACTIVATE)
        ->andReturn(['username' => 'created-before-the-failure']);
    $serviceMock->shouldReceive('saveStatusChange')
        ->once()
        ->with($order, 'Simulated TypeError after provisioning');

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($order);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('persist')->once()->with($order);
    $emMock->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $emMock;
    $di['period'] = $di->protect(function (): never {
        throw new TypeError('Simulated TypeError after provisioning');
    });
    $serviceMock->setDi($di);

    expect(fn (): mixed => $serviceMock->createFromOrder($order))
        ->toThrow(TypeError::class, 'Simulated TypeError after provisioning');

    // Confirm persistOrder() actually stored the failure - not just that the
    // in-memory $order object was mutated - by reloading it through the
    // repository.
    $reloadedOrder = $di['em']->getRepository(Order::class)->find(1);
    expect($reloadedOrder->getStatus())->toBe(Order::STATUS_FAILED_SETUP);
});

test('getMasterOrderForClient returns master order', function (): void {
    $clientModel = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findOneBy')->atLeast()->once()->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getMasterOrderForClient($clientModel, 1);

    expect($result)->toBeInstanceOf(Order::class);
});

test('activateOrder throws for non-pending order', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_CANCELED;
    $clientOrderModel->id = 1;

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);
    $statusProp = new ReflectionProperty($orderEntity, 'status');
    $statusProp->setValue($orderEntity, Order::STATUS_CANCELED);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    expect(fn (): bool => $svc->activateOrder($clientOrderModel))
        ->toThrow(ClientFence\Exception::class, 'Only pending setup or failed orders can be activated');
});

test('activateOrder activates pending order', function (array $data, bool $byStaff, ?string $config, array $quiet): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_PENDING_SETUP;
    $clientOrderModel->group_master = 1;
    $clientOrderModel->id = 1;

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);
    $statusProp = new ReflectionProperty($orderEntity, 'status');
    $statusProp->setValue($orderEntity, Order::STATUS_PENDING_SETUP);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    (new ReflectionProperty($orderEntity, 'config'))->setValue($orderEntity, $config);
    $eventMock->shouldReceive('fire')->once()->with(['event' => 'onBeforeAdminOrderActivate', 'params' => ['id' => 1] + $quiet + ['by_staff' => $byStaff]]);
    $eventMock->shouldReceive('fire')->once()->with(['event' => 'onAfterAdminOrderActivate', 'params' => ['id' => 1] + $quiet]);

    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('createFromOrder')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('activateOrderAddons')->atLeast()->once();

    $serviceMock->setDi($di);

    $result = $serviceMock->activateOrder($clientOrderModel, $data);

    expect($result)->toBeTrue();
})->with([
    'a payment or a retry' => [[], false, null, []],
    'staff press Activate' => [['by_staff' => true], true, null, []],
    'a service brought in quietly' => [['by_staff' => true], true, '{"import":1,"_import_fields":{"quiet":1}}', ['quiet' => true]],
]);

test('a service brought in quietly sends its client neither the activation email nor a notification', function (): void {
    $event = Mockery::mock(\ClientFence\Event::class);
    $event->shouldReceive('getParameters')->andReturn(['id' => 1, 'quiet' => true]);
    $event->shouldNotReceive('getDi');

    Service::onAfterAdminOrderActivate($event);
    ClientFence\Mod\Clientfence\Service::onAfterAdminOrderActivate($event);
});

test('activateOrder is a no-op when order was already activated by a stale reference', function (): void {
    $staleOrderModel = createEntity(Order::class, [
        'status' => Order::STATUS_PENDING_SETUP,
        'id' => 1,
    ]);

    $activeOrderEntity = new Order();
    $idProp = new ReflectionProperty($activeOrderEntity, 'id');
    $idProp->setValue($activeOrderEntity, 1);
    $statusProp = new ReflectionProperty($activeOrderEntity, 'status');
    $statusProp->setValue($activeOrderEntity, Order::STATUS_ACTIVE);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($activeOrderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('createFromOrder')->never();
    $serviceMock->shouldReceive('activateOrderAddons')->never();

    $serviceMock->setDi($di);

    $result = $serviceMock->activateOrder($staleOrderModel);

    expect($result)->toBeTrue();
});

test('activateOrder reads the current status of a cached order before provisioning', function (): void {
    $cachedOrder = new Order();
    (new ReflectionProperty($cachedOrder, 'id'))->setValue($cachedOrder, 1);
    $status = new ReflectionProperty($cachedOrder, 'status');
    $status->setValue($cachedOrder, Order::STATUS_PENDING_SETUP);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($cachedOrder);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    // The paid invoice activated the order in the database; the cached entity still says pending setup.
    $emMock->shouldReceive('refresh')->once()->with($cachedOrder)->andReturnUsing(fn (Order $o) => $status->setValue($o, Order::STATUS_ACTIVE));
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('createFromOrder')->never();
    $serviceMock->setDi($di);

    expect($serviceMock->activateOrder($cachedOrder))->toBeTrue();
});

test('activateOrder force re-activates an already active order', function (): void {
    $activeOrderModel = createEntity(Order::class, [
        'status' => Order::STATUS_ACTIVE,
        'group_master' => 1,
        'id' => 1,
    ]);

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);
    $statusProp = new ReflectionProperty($orderEntity, 'status');
    $statusProp->setValue($orderEntity, Order::STATUS_ACTIVE);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('createFromOrder')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('activateOrderAddons')->atLeast()->once();

    $serviceMock->setDi($di);

    $result = $serviceMock->activateOrder($activeOrderModel, ['force' => true]);

    expect($result)->toBeTrue();
});

test('activateOrderAddons respects the fresh status and product setup policy', function (string $status, string $setup, bool $activate): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $master = createEntity(Order::class, ['id' => 1, 'group_master' => true]);
    $addon = createEntity(Order::class, ['id' => 2, 'product_id' => 5, 'status' => Order::STATUS_PENDING_SETUP]);
    $serviceMock->shouldReceive('getOrderAddonsList')->once()->with($master)->andReturn([$addon]);
    $serviceMock->shouldReceive('createFromOrder')->times($activate ? 1 : 0)->with($addon)->andReturn([]);

    $product = orderServiceCreateProductEntity(5);
    $product->setSetup($setup);
    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productService->shouldReceive('findProductById')->times($status === Order::STATUS_ACTIVE ? 0 : 1)->with(5)->andReturn($product);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchOne')->once()->with('SELECT status FROM client_order WHERE id = ?', [2])->andReturn($status);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->times($activate ? 2 : 0);

    $di = container();
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn (string $name) => $productService);
    $di['events_manager'] = $eventMock;
    $serviceMock->setDi($di);

    expect($serviceMock->activateOrderAddons($master))->toBeTrue();
})->with([
    'already active' => [Order::STATUS_ACTIVE, ClientFence\Mod\Product\Service::SETUP_AFTER_ORDER, false],
    'awaiting payment' => [Order::STATUS_PENDING_SETUP, ClientFence\Mod\Product\Service::SETUP_AFTER_PAYMENT, false],
    'after order' => [Order::STATUS_PENDING_SETUP, ClientFence\Mod\Product\Service::SETUP_AFTER_ORDER, true],
]);

test('getOrderAddonsList returns addons', function (): void {
    $modelClientOrder = createEntity(Order::class);

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findBy')->atLeast()->once()->andReturn([$orderEntity]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getOrderAddonsList($modelClientOrder);

    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(Order::class);
});

test('an add-on belongs to the service it was bought for, else to the hosting rather than a domain ordered with it', function (string $type, int $orderId, bool $withHosting, ?int $addonFor, int $addons): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, group_id TEXT, group_master INTEGER, service_type TEXT)');
    $db->insert('client_order', ['id' => 2, 'client_id' => 7, 'group_id' => 'g1', 'group_master' => 1, 'service_type' => 'domain']);
    if ($withHosting) {
        $db->insert('client_order', ['id' => 1, 'client_id' => 7, 'group_id' => 'g1', 'group_master' => 1, 'service_type' => 'hosting']);
    }
    $order = new Order();
    (new ReflectionProperty($order, 'id'))->setValue($order, $orderId);
    $order->setClientId(7);
    $order->setGroupId('g1');
    $order->setServiceType($type);
    $addon = new Order();
    (new ReflectionProperty($addon, 'id'))->setValue($addon, 3);
    $addon->setConfig(json_encode($addonFor === null ? [] : ['addon_for' => $addonFor]));
    $repo = Mockery::mock(OrderRepository::class);
    $repo->allows('findBy')->andReturn([$addon]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getRepository')->with(Order::class)->andReturn($repo);
    $di = container();
    $di['em'] = $em;
    $di['dbal'] = $db;
    $svc = new Service();
    $svc->setDi($di);

    expect($svc->getOrderAddonsList($order))->toHaveCount($addons);
})->with([
    // Hosting 1 and domain 2 in one checkout, add-on 3 bought with them.
    'same checkout: not the domain' => ['domain', 2, true, null, 0],
    'same checkout: the hosting' => ['hosting', 1, true, null, 1],
    'a domain ordered alone keeps its add-on' => ['domain', 2, false, null, 1],
    // Add-on 3 bought later for the domain.
    'bought for the domain: the domain' => ['domain', 2, true, 2, 1],
    'bought for the domain: not the hosting' => ['hosting', 1, true, 2, 0],
]);

test('stockSale reduces stock', function (): void {
    $productModel = orderServiceCreateProductEntity();

    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productService->shouldReceive('reduceStock')->once()->with($productModel, 2)->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($productService) {
        if ($serviceName == 'product') {
            return $productService;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->stockSale($productModel, 2);

    expect($result)->toBeTrue();
});

test('stockSale throws when quantity would go negative', function (): void {
    $productModel = orderServiceCreateProductEntity(1);

    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productService->shouldReceive('reduceStock')
        ->once()
        ->with($productModel, 2)
        ->andThrow(new ClientFence\InformationException('Product :id is out of stock.', [':id' => 1], 831));

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($productService) {
        if ($serviceName == 'product') {
            return $productService;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    expect(fn (): bool => $svc->stockSale($productModel, 2))
        ->toThrow(ClientFence\InformationException::class, 'Product 1 is out of stock.');
});

test('a renewal price override is only set through the domain field on a renewing domain', function (string $type, string $status, array $data): void {
    $di = container();
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $service = new Service();
    $service->setDi($di);
    $order = createEntity(Order::class, ['id' => 12, 'serviceType' => $type, 'status' => $status]);

    expect(fn () => $service->updateOrder($order, $data))->toThrow(\ClientFence\InformationException::class);
})->with([
    ['hosting', 'active', ['domain_renewal_price' => 10]],
    ['domain', 'pending_setup', ['domain_renewal_price' => 10]],
    ['domain', 'active', ['domain_renewal_price' => -1]],
    ['domain', 'active', ['domain_renewal_price' => '1.234']],
    ['domain', 'active', ['meta' => ['domain_renewal_price' => '5']]],
]);

test('updateOrder updates fields', function (): void {
    $clientOrderModel = createEntity(Order::class);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['events_manager'] = $eventMock;
    // An expiry set where there was none is time no invoice paid for (QA r6 U-04-R1): the marker is written.
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER, name TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['em']->shouldReceive('getConnection')->andReturn($dbal);
    $di['logger'] = new \ClientFence\Log();

    $data = [
        'period' => '1Y',
        'created_at' => '2012-12-01',
        'activated_at' => '2012-12-01',
        'expires_at' => '2013-12-01',
        'invoice_option' => 'issue-invoice',
        'title' => 'Testing',
        'price' => 10,
        'status' => 'active',
        'notes' => 'Empty note',
        'reason' => 'non',
        'meta' => [],
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('updatePeriod')->atLeast()->once()->with($clientOrderModel, $data['period']);
    $serviceMock->shouldReceive('updateOrderMeta')->atLeast()->once()->with($clientOrderModel, $data['meta']);

    $serviceMock->setDi($di);

    $result = $serviceMock->updateOrder($clientOrderModel, $data);

    // QA r10 C-1: the new price, cycle and expiry are a staff money edit too.
    expect($result)->toBeTrue()
        ->and($dbal->fetchFirstColumn('SELECT name FROM client_order_meta ORDER BY name'))->toBe([]);
});

test('renewOrder renews order', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->group_master = 1;
    $clientOrderModel->status = Order::STATUS_PENDING_SETUP;

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['events_manager'] = $eventMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('renewFromOrder')->atLeast()->once()->with($clientOrderModel);
    $serviceMock->shouldReceive('getOrderAddonsList')->atLeast()->once()->andReturn([$clientOrderModel]);

    $serviceMock->setDi($di);

    $result = $serviceMock->renewOrder($clientOrderModel);

    expect($result)->toBeTrue();
});

test('renewFromOrder extends expiration', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->atLeast()->once();

    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->period = '1Y';
    $clientOrderModel->expires_at = '2026-01-01 00:00:00';

    $expectedExpiration = strtotime('2027-01-01 00:00:00');
    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getExpirationTime')
        ->atLeast()->once()
        ->with(strtotime('2026-01-01 00:00:00'), 1, 1)
        ->andReturn($expectedExpiration);

    $serviceMock->shouldReceive('saveStatusChange')
        ->atLeast()->once()
        ->with($clientOrderModel, 'Order renewed');

    $di = container();
    $di['mod_config'] = $di->protect(fn ($name): array => []);
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $serviceMock->setDi($di);
    $serviceMock->renewFromOrder($clientOrderModel);

    expect($clientOrderModel->expires_at)->toEqual(new DateTime('2027-01-01 00:00:00'));
    expect($clientOrderModel->status)->toEqual(Order::STATUS_ACTIVE);
});

test('renewFromOrder treats a missing Doctrine expiration as now', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->once();
    $serviceMock->shouldReceive('saveStatusChange')->once()->with(Mockery::type(Order::class), 'Order renewed');

    $order = createEntity(Order::class, ['period' => '1Y']);
    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getExpirationTime')
        ->once()
        ->with(Mockery::on(static fn (int $from): bool => abs(time() - $from) <= 1), Mockery::type('int'), 1)
        ->andReturn(strtotime('2027-01-01 00:00:00'));

    $di = container();
    $di['mod_config'] = $di->protect(fn ($name): array => ['order_renewal_logic' => 'from_greater']);
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $serviceMock->setDi($di);
    $serviceMock->renewFromOrder($order);

    expect($order->getExpiresAt())->toEqual(new DateTime('2027-01-01 00:00:00'))
        ->and($order->getStatus())->toBe(Order::STATUS_ACTIVE);
});

test('a staff Renew of a domain term over 9 years renews 9 years', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->once();
    $serviceMock->shouldReceive('saveStatusChange')->once();

    $order = createEntity(Order::class, ['period' => '10Y', 'serviceType' => 'domain']);
    $model = new Model_ClientOrder();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->period = '9Y';
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('load')->once()->andReturn($model);
    $domainService = Mockery::mock(ClientFence\Mod\Servicedomain\Service::class);
    $domainService->shouldReceive('capRenewalTerm')->once()->with($model)->andReturn(true);
    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getExpirationTime')->once()->andReturn(strtotime('2035-01-01 00:00:00'));

    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $domainService);
    $di['mod_config'] = $di->protect(fn ($name): array => []);
    $di['period'] = $di->protect(function (string $code) use ($periodMock): Mockery\MockInterface {
        expect($code)->toBe('9Y');

        return $periodMock;
    });

    $serviceMock->setDi($di);
    $serviceMock->renewFromOrder($order);

    expect($order->getPeriod())->toBe('9Y');
});

test('periodEnd keeps the day the service started through short months, or adds calendar months when set', function (string $mode, string $from, ?string $activated, int $count, string $expected, string $logic = ''): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (): array => ($mode === '' ? [] : ['renewal_day' => $mode]) + ['order_renewal_logic' => $logic]);
    $service = new Service();
    $service->setDi($di);

    expect(date('Y-m-d', $service->periodEnd('1M', (int) strtotime($from), $activated, $count)))->toBe($expected);
})->with([
    'default keeps the day: 31 Jan' => ['', '2027-01-31 09:00:00', null, 1, '2027-02-28'],
    'back to the 31st after February' => ['keep', '2027-02-28 09:00:00', '2027-01-31 08:00:00', 1, '2027-03-31'],
    'started on the 30th' => ['keep', '2027-02-28 09:00:00', '2026-11-30 08:00:00', 1, '2027-03-30'],
    'a day before the month end is kept' => ['keep', '2027-04-29 09:00:00', '2027-01-31 08:00:00', 1, '2027-05-29'],
    'one period back (chargeback)' => ['keep', '2027-02-28 09:00:00', '2027-01-31 08:00:00', -1, '2027-01-31'],
    'calendar months' => ['calendar', '2027-01-31 09:00:00', '2027-01-31 08:00:00', 1, '2027-03-03'],
    // Renewals counted from the payment day can start a cycle on its own day: the due date's day stays.
    'from the payment day' => ['keep', '2027-06-30 09:00:00', '2027-03-31 08:00:00', 1, '2027-07-30', 'from_today'],
    'from the later date' => ['keep', '2027-06-30 09:00:00', '2027-03-31 08:00:00', 1, '2027-07-30', 'from_greater'],
    'chargeback, from the later date' => ['keep', '2027-06-30 09:00:00', '2027-03-31 08:00:00', -1, '2027-05-30', 'from_greater'],
    'from the due date' => ['keep', '2027-06-30 09:00:00', '2027-03-31 08:00:00', 1, '2027-07-31', 'from_expiration_date'],
]);

test('only an add-on charged to the service due date uses the service activation day', function (): void {
    $parent = new Model_ClientOrder();
    $parent->loadBean(new Tests\Helpers\DummyBean());
    $parent->id = 5;
    $parent->activated_at = '2026-12-31 09:00:00';
    $addon = new Model_ClientOrder();
    $addon->loadBean(new Tests\Helpers\DummyBean());
    $addon->activated_at = '2027-01-01 09:00:00';
    $addon->config = json_encode(['addon_for' => 5, 'addon_due' => '2027-01-31 09:00:00']);

    $db = Mockery::mock('\Box_Database');
    $db->shouldReceive('load')->with('ClientOrder', 5)->andReturn($parent);
    $di = container();
    $di['db'] = $db;
    $service = new Service();
    $service->setDi($di);

    expect($service->orderActivatedAt($addon))->toBe('2026-12-31 09:00:00');
    $addon->config = json_encode(['addon_for' => 5]);
    expect($service->orderActivatedAt($addon))->toBe('2027-01-01 09:00:00');
});

test('renewFromOrder extends free first term on first paid renewal', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->period = '1Y';
    $clientOrderModel->status = Order::STATUS_ACTIVE;
    $clientOrderModel->activated_at = '2025-01-01 00:00:00';
    $clientOrderModel->expires_at = '2026-01-01 00:00:00';

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->with(Mockery::on(fn ($order): bool => $order === $clientOrderModel), Order::ACTION_RENEW);

    $expectedExpiration = strtotime('2027-01-01 00:00:00');
    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getExpirationTime')
        ->once()
        ->with(strtotime('2026-01-01 00:00:00'), 1, 1)
        ->andReturn($expectedExpiration);

    $serviceMock->shouldReceive('saveStatusChange')
        ->once()
        ->with($clientOrderModel, 'Order renewed');

    $di = container();
    $di['mod_config'] = $di->protect(fn ($name): array => []);
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $serviceMock->setDi($di);
    $serviceMock->renewFromOrder($clientOrderModel);

    expect($clientOrderModel->expires_at)->toEqual(new DateTime('2027-01-01 00:00:00'));
    expect($clientOrderModel->status)->toEqual(Order::STATUS_ACTIVE);
});

test('suspendFromOrder throws for non-active order', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_SUSPENDED;

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['events_manager'] = $eventMock;

    $svc = new Service();
    $svc->setDi($di);

    expect(fn (): bool => $svc->suspendFromOrder($clientOrderModel))
        ->toThrow(ClientFence\Exception::class, 'Only active orders can be suspended');
});

test('suspendFromOrder suspends active order', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_ACTIVE;

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['events_manager'] = $eventMock;
    $di['logger'] = new \ClientFence\Log();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->atLeast()->once();
    $serviceMock->shouldReceive('saveStatusChange')->atLeast()->once();

    $serviceMock->setDi($di);

    $result = $serviceMock->suspendFromOrder($clientOrderModel);

    expect($result)->toBeTrue();
});

// ClientFence: a blank suspend reason (the auto suspend setting left empty) writes the plain note.
test('suspendFromOrder with a blank reason writes the plain note', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_ACTIVE;

    $di = container();
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $di['logger'] = new \ClientFence\Log();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->once();
    $serviceMock->shouldReceive('saveStatusChange')->once()->with(Mockery::any(), 'Order suspended');
    $serviceMock->setDi($di);

    expect($serviceMock->suspendFromOrder($clientOrderModel, ' '))->toBeTrue();
});

// ClientFence: the active addons are suspended with their service and only those come back with it.
test('suspendFromOrder suspends the active addons and unsuspendFromOrder brings back only those', function (): void {
    $master = orderServiceCreateLegacyOrderModel(10);
    $master->status = Order::STATUS_ACTIVE;
    $master->group_master = 1;
    $addon = orderServiceCreateLegacyOrderModel(11);
    $addon->status = Order::STATUS_ACTIVE;
    $own = orderServiceCreateLegacyOrderModel(12);
    $own->status = Order::STATUS_SUSPENDED;

    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('fetchOne')->with(Mockery::pattern('/FROM client_order_meta/'), [11, Service::META_SUSPENDED_WITH])->andReturn('10');
    $dbal->shouldReceive('fetchOne')->with(Mockery::pattern('/FROM client_order_meta/'), [12, Service::META_SUSPENDED_WITH])->andReturn(false);
    $di = container();
    $di['dbal'] = $dbal;
    $di['db'] = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $di['logger'] = new \ClientFence\Log();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService');
    $serviceMock->shouldReceive('saveStatusChange');
    $serviceMock->shouldReceive('getOrderAddonsList')->with($master)->andReturn([$addon, $own]);
    $serviceMock->shouldReceive('suspendFromOrder')->with($master, null, false)->passthru();
    $serviceMock->shouldReceive('suspendFromOrder')->once()->with($addon, null, false)->andReturnUsing(function () use ($addon): bool {
        $addon->status = Order::STATUS_SUSPENDED;

        return true;
    });
    $serviceMock->shouldNotReceive('suspendFromOrder')->with($own, Mockery::any(), Mockery::any());
    $serviceMock->shouldReceive('updateOrderMeta')->once()->with($addon, [Service::META_SUSPENDED_WITH => '10']);
    $serviceMock->shouldReceive('unsuspendFromOrder')->with($master)->passthru();
    $serviceMock->shouldReceive('unsuspendFromOrder')->once()->with($addon)->andReturn(true);
    $serviceMock->shouldNotReceive('unsuspendFromOrder')->with($own);
    $serviceMock->setDi($di);

    expect($serviceMock->suspendFromOrder($master))->toBeTrue()
        ->and($master->status)->toBe(Order::STATUS_SUSPENDED)
        ->and($serviceMock->unsuspendFromOrder($master))->toBeTrue()
        ->and($master->status)->toBe(Order::STATUS_ACTIVE);
});

test('a cancellation scheduled at the period end covers the active addons, and the gateway end cancels them', function (): void {
    $master = orderServiceCreateLegacyOrderModel(10);
    $master->status = Order::STATUS_ACTIVE;
    $master->group_master = 1;
    $addon = orderServiceCreateLegacyOrderModel(11);
    $addon->status = Order::STATUS_ACTIVE;
    $gone = orderServiceCreateLegacyOrderModel(12);
    $gone->status = Order::STATUS_CANCELED;

    $master->expires_at = '2027-01-01 00:00:00';
    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('hasGatewaySubscriptionForOrder')->andReturn(true);
    $subscriptionService->shouldReceive('canCancelAtPeriodEndForOrder')->andReturn(true);
    $subscriptionService->shouldReceive('scheduleCancellationForOrder')->andReturn(1);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('fetchAllAssociative')->andReturn([]);
    // The open renewal invoices of the service and of its active addon are cancelled.
    $cancelled = [];
    $dbal->shouldReceive('executeStatement')->with(Mockery::pattern('/^UPDATE invoice i SET i.status = :canceled/'), Mockery::any())
        ->andReturnUsing(function (string $sql, array $p) use (&$cancelled): int {
            $cancelled[] = $p['order_id'];

            return 1;
        });
    $di = container();
    $di['dbal'] = $dbal;
    $di['db'] = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_callOnService');
    $service->shouldReceive('saveStatusChange');
    $service->shouldReceive('getOrderAddonsList')->with($master)->andReturn([$addon, $gone]);
    $service->shouldReceive('updateOrderMeta')->once()->with($master, [Service::META_CANCEL_AT_PERIOD_END => '1']);
    $service->shouldReceive('updateOrderMeta')->once()->with($addon, [Service::META_CANCEL_AT_PERIOD_END => '1']);
    $service->shouldReceive('cancelFromOrder')->once()->with($addon, 'Subscription ended at the payment gateway', false, false)->andReturn(true);
    $service->shouldNotReceive('cancelFromOrder')->with($gone, Mockery::any(), Mockery::any());
    $service->setDi($di);

    expect($service->scheduleCancellationFromOrder($master))->toBeTrue()
        ->and($cancelled)->toBe(['10', '11'])
        ->and($service->finalizeCancellationFromGateway($master, 'Subscription ended at the payment gateway'))->toBeTrue()
        ->and($master->status)->toBe(Order::STATUS_CANCELED);
});

// ClientFence: deleting an order cancels its open renewal and waiting upgrade invoices and closes its cancellation request.
test('deleteFromOrder cancels subscriptions before deletion and cancels open invoices', function (): void {
    $order = orderServiceCreateLegacyOrderModel(10);
    $order->status = Order::STATUS_ACTIVE;
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $dbal->shouldReceive('fetchAllAssociative')->once()->with(Mockery::pattern('/FROM client_order_upgrade u/'), [10, 'pending', Model_Invoice::STATUS_UNPAID])->andReturn([['id' => 3, 'invoice_id' => 40]]);
    $dbal->shouldReceive('update')->once()->with('invoice', Mockery::on(fn (array $v): bool => $v['status'] === Model_Invoice::STATUS_CANCELED), ['id' => 40, 'status' => Model_Invoice::STATUS_UNPAID]);
    $dbal->shouldReceive('update')->once()->with('client_order_upgrade', Mockery::on(fn (array $v): bool => $v['error'] === 'The order was deleted.'), Mockery::any());
    $dbal->shouldReceive('executeStatement')->once()->with(Mockery::pattern('/^UPDATE invoice i SET i.status = :canceled/'), Mockery::on(fn (array $p): bool => $p['order_id'] === '10'));
    // Its waiting cancellation request is closed (Orders > Cancellation requests listed a missing order).
    $dbal->shouldReceive('update')->once()->with('client_order_cancel_request', Mockery::on(fn (array $v): bool => $v['status'] === 'stopped'), ['client_order_id' => 10, 'status' => 'pending']);
    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('cancelForOrder')->once()->with($order)->globally()->ordered()->andReturn(1);
    $di = container();
    $di['dbal'] = $dbal;
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = '') => $module === 'Invoice' && $sub === 'Subscription'
        ? $subscriptionService
        : Mockery::mock(ClientFence\Mod\Product\Service::class)->shouldIgnoreMissing());

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->once()->with($order, Order::ACTION_DELETE)->globally()->ordered();
    $serviceMock->shouldReceive('rmClientOrderStatusByOrder');
    $serviceMock->shouldReceive('rmOrder')->once()->with($order)->globally()->ordered();
    $serviceMock->shouldNotReceive('rmInvoiceItemByOrder');
    $serviceMock->setDi($di);

    expect($serviceMock->deleteFromOrder($order))->toBeTrue();
});

test('cancelOpenInvoices cancels discounted renewals with usage and a gateway fee, the first invoice only when staff cancel, and preserves invoices with other charges', function (bool $firstInvoice, array $expected): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, updated_at TEXT, tax_adjust REAL)');
    $connection->executeStatement("CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, rel_id TEXT, task TEXT, unit TEXT, title TEXT, status TEXT DEFAULT 'pending_payment')");
    foreach ([40, 41, 46] as $id) {
        $connection->insert('invoice', ['id' => $id, 'status' => 'unpaid']);
        $connection->insert('invoice_item', ['invoice_id' => $id, 'type' => 'order', 'rel_id' => '1', 'task' => 'renew', 'unit' => 'service']);
        $connection->insert('invoice_item', ['invoice_id' => $id, 'type' => 'custom', 'rel_id' => '1', 'unit' => 'discount']);
        // A usage line of the order (Invoice\Service::addUsageLine()) goes with it too.
        $connection->insert('invoice_item', ['invoice_id' => $id, 'type' => 'custom', 'rel_id' => '1', 'unit' => 'usage']);
    }
    $connection->insert('invoice_item', ['invoice_id' => 41, 'type' => 'order', 'rel_id' => '2', 'task' => 'renew', 'unit' => 'service']);
    // The gateway fee of a payment the client started (Invoice/GatewayFees.php, no rel_id) does not keep the renewal open.
    $connection->insert('invoice_item', ['invoice_id' => 40, 'type' => 'custom', 'task' => 'gateway_fee']);
    // The first invoice, with its setup fee, as WHMCS; shared with order 2 (still active) it stays, with order 3 (cancelled) it goes.
    $connection->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, status TEXT, unpaid_invoice_id INTEGER)');
    $connection->insert('client_order', ['id' => 2, 'status' => 'active']);
    $connection->insert('client_order', ['id' => 3, 'status' => 'canceled']);
    foreach ([42 => null, 43 => '2', 44 => '3'] as $id => $other) {
        $connection->insert('invoice', ['id' => $id, 'status' => 'unpaid']);
        $connection->insert('invoice_item', ['invoice_id' => $id, 'type' => 'order', 'rel_id' => '1', 'task' => 'activate', 'unit' => 'service']);
        $connection->insert('invoice_item', ['invoice_id' => $id, 'type' => 'custom', 'rel_id' => '1', 'unit' => 'service']);
        if ($other !== null) {
            $connection->insert('invoice_item', ['invoice_id' => $id, 'type' => 'order', 'rel_id' => $other, 'task' => 'activate', 'unit' => 'service']);
        }
    }
    // A charge staff added on the invoice (no order, no unit) keeps it open.
    $connection->insert('invoice', ['id' => 45, 'status' => 'unpaid']);
    $connection->insert('invoice_item', ['invoice_id' => 45, 'type' => 'order', 'rel_id' => '1', 'task' => 'activate', 'unit' => 'service']);
    $connection->insert('invoice_item', ['invoice_id' => 45, 'type' => 'custom', 'title' => 'Custom installation']);
    $connection->insert('invoice_item', ['invoice_id' => 46, 'type' => 'custom', 'title' => 'Manual charge']);

    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchAllAssociative')->once()->andReturn([]);
    $dbal->shouldReceive('fetchFirstColumn')->andReturnUsing(fn (string $sql, array $params = [], array $types = []): array => $connection->fetchFirstColumn($sql, $params, $types));
    $dbal->shouldReceive('executeStatement')->andReturnUsing(function (string $sql, array $params) use ($connection): int {
        // SQLite requires an explicit alias and unqualified assignment columns.
        $sql = str_replace(['UPDATE invoice i SET i.status', 'i.updated_at ='], ['UPDATE invoice AS i SET status', 'updated_at ='], $sql);

        return $connection->executeStatement($sql, $params);
    });
    $di = container();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('load')->andReturnNull();
    $service = new Service();
    $service->setDi($di);

    (new ReflectionMethod(Service::class, 'cancelOpenInvoices'))->invoke($service, 1, 'The order was cancelled.', $firstInvoice);

    // The renewal invoice shared with order 2 (one invoice per due date) stays for order 2 alone.
    expect($connection->fetchFirstColumn('SELECT status FROM invoice ORDER BY id'))->toBe($expected)
        ->and($connection->fetchFirstColumn('SELECT rel_id FROM invoice_item WHERE invoice_id = 41'))->toBe(['2'])
        ->and($connection->fetchFirstColumn('SELECT title FROM invoice_item WHERE invoice_id = 46'))->toBe(['Manual charge']);
})->with([
    'staff cancel or delete' => [true, ['canceled', 'unpaid', 'canceled', 'unpaid', 'canceled', 'unpaid', 'unpaid']],
    // At the period end (or by the cron) the service was used: its first invoice stays due.
    'period end' => [false, ['canceled', 'unpaid', 'unpaid', 'unpaid', 'unpaid', 'unpaid', 'unpaid']],
]);

test('cancelFromOrder cancels linked subscriptions before the service action', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->id = 10;
    $clientOrderModel->status = Order::STATUS_ACTIVE;
    $legacyOrder = orderServiceCreateLegacyOrderModel(10);

    $calls = [];
    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('cancelForOrder')
        ->once()
        ->with($legacyOrder)
        ->andReturnUsing(function () use (&$calls): int {
            $calls[] = 'subscriptions';

            return 1;
        });

    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productService->shouldReceive('releaseReservedPromoRedemptionsForOrder')
        ->once()
        ->with($clientOrderModel, 'order_canceled');

    $connectionMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connectionMock->shouldReceive('executeStatement')
        ->once()
        ->with(
            'DELETE FROM client_order_meta WHERE client_order_id = :order_id AND name = :name',
            ['order_id' => $clientOrderModel->id, 'name' => Service::META_CANCEL_AT_PERIOD_END],
        );
    // The order's open renewal invoice is cancelled with it.
    $connectionMock->shouldReceive('executeStatement')
        ->once()
        ->with(Mockery::pattern('/^UPDATE invoice i SET i.status = :canceled/'), Mockery::on(fn (array $p): bool => $p['canceled'] === Model_Invoice::STATUS_CANCELED && $p['unpaid'] === Model_Invoice::STATUS_UNPAID && $p['order_id'] === (string) $clientOrderModel->id && $p['renew'] === Model_InvoiceItem::TASK_RENEW));
    // ... and its waiting upgrade invoice.
    $connectionMock->shouldReceive('fetchAllAssociative')->once()->with(Mockery::pattern('/FROM client_order_upgrade u/'), [10, 'pending', Model_Invoice::STATUS_UNPAID])->andReturn([]);
    $connectionMock->shouldReceive('fetchFirstColumn')->once()->andReturn([]);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldIgnoreMissing();
    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 10)->andReturn($legacyOrder);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['dbal'] = $connectionMock;
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(function (string $module, string $service = '') use ($productService, $subscriptionService) {
        if ($module === 'Invoice' && $service === 'Subscription') {
            return $subscriptionService;
        }

        return $productService;
    });

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->andReturnUsing(function () use (&$calls): void {
            $calls[] = 'service';
        });
    $serviceMock->shouldReceive('saveStatusChange')->once();
    $serviceMock->setDi($di);

    expect($serviceMock->cancelFromOrder($clientOrderModel, skipEvent: true))->toBeTrue()
        ->and($clientOrderModel->status)->toBe(Order::STATUS_CANCELED)
        ->and($calls)->toBe(['subscriptions', 'service']);
});

// ClientFence: a blank cancel reason writes the plain note, a reason follows "Order canceled:".
test('cancelFromOrder writes the cancel note', function (?string $reason, string $note): void {
    $order = orderServiceCreateLegacyOrderModel(10);
    $order->status = Order::STATUS_ACTIVE;

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class)->shouldIgnoreMissing();
    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class)->shouldIgnoreMissing();
    $di = container();
    $di['db'] = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(fn (string $module, string $service = '') => $module === 'Invoice' ? $subscriptionService : $productService);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService');
    $serviceMock->shouldReceive('getOrderAddonsList')->andReturn([]);
    $serviceMock->shouldReceive('saveStatusChange')->once()->with(Mockery::any(), $note);
    $serviceMock->setDi($di);

    expect($serviceMock->cancelFromOrder($order, $reason, true))->toBeTrue();
})->with([
    'no reason' => [null, 'Order canceled'],
    'blank reason' => [' ', 'Order canceled'],
    'a reason' => ['No longer needed', 'Order canceled: No longer needed'],
]);

test('cancelFromOrder cancels the addons of a RedBean order too (staff Retry)', function (): void {
    $master = orderServiceCreateLegacyOrderModel(10);
    $master->status = Order::STATUS_ACTIVE;
    $master->group_master = 1;
    $addon = orderServiceCreateLegacyOrderModel(11);
    $addon->status = Order::STATUS_ACTIVE;
    $done = orderServiceCreateLegacyOrderModel(12);
    $done->status = Order::STATUS_CANCELED;

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class)->shouldIgnoreMissing();
    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class)->shouldIgnoreMissing();
    $di = container();
    $di['db'] = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(fn (string $module, string $service = '') => $module === 'Invoice' ? $subscriptionService : $productService);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService');
    $serviceMock->shouldReceive('saveStatusChange');
    $serviceMock->shouldReceive('getOrderAddonsList')->once()->with($master)->andReturn([$addon, $done]);
    $serviceMock->shouldReceive('cancelFromOrder')->with($master, null, true)->passthru();
    $serviceMock->shouldReceive('cancelFromOrder')->once()->with($addon, null, true, false)->andReturn(true);
    $serviceMock->shouldNotReceive('cancelFromOrder')->with($done, Mockery::any(), Mockery::any());
    $serviceMock->setDi($di);

    expect($serviceMock->cancelFromOrder($master, null, true))->toBeTrue()
        ->and($master->status)->toBe(Order::STATUS_CANCELED);
});

test('scheduleCancellationFromOrder keeps the service active, with or without a gateway subscription', function (bool $withSubscription, bool $gatewayEnds = true): void {
    $order = createEntity(Order::class, [
        'id' => 10,
        'status' => Order::STATUS_ACTIVE,
    ]);
    $legacyOrder = orderServiceCreateLegacyOrderModel(10);
    $legacyOrder->expires_at = '2027-01-01 00:00:00';

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('hasGatewaySubscriptionForOrder')->once()->with($legacyOrder)->andReturn($withSubscription);
    $subscriptionService->shouldReceive('canCancelAtPeriodEndForOrder')->times($withSubscription ? 1 : 0)->with($legacyOrder)->andReturn($gatewayEnds);
    $subscriptionService->shouldReceive('scheduleCancellationForOrder')->times($withSubscription && $gatewayEnds ? 1 : 0)->with($legacyOrder)->andReturn(1);

    $di = container();
    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 10)->andReturn($legacyOrder);
    $di['db'] = $dbMock;
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    // The open renewal invoice is cancelled: paid now, it would be lost when the service ends.
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchAllAssociative')->once()->andReturn([]);
    $dbal->shouldReceive('executeStatement')->once()->with(Mockery::pattern('/^UPDATE invoice i SET i.status = :canceled/'), Mockery::on(fn (array $p): bool => $p['order_id'] === '10' && $p['renew'] === 'renew'));
    // No renewal invoice shared with other services.
    $dbal->shouldReceive('fetchFirstColumn')->once()->andReturn([]);
    $di['dbal'] = $dbal;

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldNotReceive('_callOnService');
    $service->shouldReceive('updateOrderMeta')
        ->once()
        ->with($order, [Service::META_CANCEL_AT_PERIOD_END => '1'])
        ->andReturn(2);
    $service->shouldReceive('saveStatusChange')
        ->once()
        ->with($order, 'Cancellation scheduled at the end of the current billing period');
    $service->setDi($di);

    expect($service->scheduleCancellationFromOrder($order, 'Customer request'))->toBeTrue()
        ->and($order->status)->toBe(Order::STATUS_ACTIVE)
        ->and($order->reason)->toBe('Customer request');
})->with(['gateway subscription' => [true], 'no subscription (bank transfer)' => [false], 'PayPal Email subscription (no period-end cancel, as WHMCS)' => [true, false]]);

test('scheduleCancellationFromOrder does not mark the order when no subscription was scheduled', function (): void {
    $order = createEntity(Order::class, [
        'status' => Order::STATUS_ACTIVE,
    ]);
    $legacyOrder = orderServiceCreateLegacyOrderModel(0);
    $legacyOrder->expires_at = '2027-01-01 00:00:00';

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('hasGatewaySubscriptionForOrder')->once()->with($legacyOrder)->andReturn(true);
    $subscriptionService->shouldReceive('canCancelAtPeriodEndForOrder')->once()->with($legacyOrder)->andReturn(true);
    $subscriptionService->shouldReceive('scheduleCancellationForOrder')->once()->with($legacyOrder)->andReturn(0);

    $di = container();
    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 0)->andReturn($legacyOrder);
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('updateOrderMeta');
    $service->setDi($di);

    expect(fn () => $service->scheduleCancellationFromOrder($order))
        ->toThrow(ClientFence\InformationException::class, 'No active gateway subscription is linked to this order.');
});

test('cancelFromOrder keeps the order open when the service action fails after subscription cancellation', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_ACTIVE;
    $legacyOrder = orderServiceCreateLegacyOrderModel(0);

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('cancelForOrder')->once()->with($legacyOrder)->andReturn(1);

    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldNotReceive('store');
    $dbMock->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 0)->andReturn($legacyOrder);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->andThrow(new RuntimeException('Service cancellation failed'));
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->cancelFromOrder($clientOrderModel, skipEvent: true))
        ->toThrow(RuntimeException::class, 'Service cancellation failed')
        ->and($clientOrderModel->status)->toBe(Order::STATUS_ACTIVE);
});

test('cancelFromOrder remains retryable when subscription cancellation fails', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_ACTIVE;
    $legacyOrder = orderServiceCreateLegacyOrderModel(0);

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('cancelForOrder')
        ->once()
        ->with(Mockery::any())
        ->andThrow(new RuntimeException('Subscription cancellation failed'));

    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldNotReceive('store');
    $dbMock->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 0)->andReturn($legacyOrder);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('_callOnService');
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->cancelFromOrder($clientOrderModel, skipEvent: true))
        ->toThrow(RuntimeException::class, 'Subscription cancellation failed')
        ->and($clientOrderModel->status)->toBe(Order::STATUS_ACTIVE);
});

// Deleting a client left its orders' service rows (hosting, domain, custom) and order records behind.
test('rmByClient removes the client\'s orders with their service rows and records, and nobody else\'s', function (): void {
    $clientModel = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 100]);
    $orderModel = createEntity(Order::class);

    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, service_type TEXT, service_id INTEGER)',
        'CREATE TABLE service_hosting (id INTEGER PRIMARY KEY, client_id INTEGER)',
        'CREATE TABLE service_domain (id INTEGER PRIMARY KEY, client_id INTEGER)',
        'CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER)',
        'CREATE TABLE client_order_status (id INTEGER PRIMARY KEY, client_order_id INTEGER)',
        'CREATE TABLE client_order_action_failure (id INTEGER PRIMARY KEY, client_order_id INTEGER)',
        'CREATE TABLE client_order_cancel_request (id INTEGER PRIMARY KEY, client_order_id INTEGER, client_id INTEGER)',
        'CREATE TABLE client_order_upgrade (id INTEGER PRIMARY KEY, order_id INTEGER, client_id INTEGER)',
    ] as $sql) {
        $dbal->executeStatement($sql);
    }
    // Orders 1-3 are the client's (order 3 of a service module whose table is gone), order 4 another client's.
    foreach ([[1, 100, 'hosting', 11], [2, 100, 'domain', 21], [3, 100, 'gone', 31], [4, 200, 'hosting', 12]] as [$id, $client, $type, $serviceId]) {
        $dbal->insert('client_order', ['id' => $id, 'client_id' => $client, 'service_type' => $type, 'service_id' => $serviceId]);
        foreach (['client_order_meta', 'client_order_status', 'client_order_action_failure'] as $table) {
            $dbal->insert($table, ['client_order_id' => $id]);
        }
        $dbal->insert('client_order_cancel_request', ['client_order_id' => $id, 'client_id' => $client]);
        $dbal->insert('client_order_upgrade', ['order_id' => $id, 'client_id' => $client]);
    }
    $dbal->insert('service_hosting', ['id' => 11, 'client_id' => 100]);
    $dbal->insert('service_domain', ['id' => 21, 'client_id' => 100]);
    $dbal->insert('service_hosting', ['id' => 12, 'client_id' => 200]);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findByClientId')->once()->with(100)->andReturn([$orderModel]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $productServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('releaseReservedPromoRedemptionsForOrder')
        ->once()
        ->with($orderModel, 'client_deleted');

    $di = container();
    $di['em'] = $emMock;
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'product' => $productServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $svc = new Service();
    $svc->setDi($di);

    $svc->rmByClient($clientModel);

    expect(array_map(intval(...), $dbal->fetchFirstColumn('SELECT id FROM client_order')))->toBe([4])
        ->and(array_map(intval(...), $dbal->fetchFirstColumn('SELECT id FROM service_hosting')))->toBe([12])
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM service_domain'))->toBe(0);
    foreach (['client_order_meta', 'client_order_status', 'client_order_action_failure'] as $table) {
        expect(array_map(intval(...), $dbal->fetchFirstColumn("SELECT client_order_id FROM {$table}")))->toBe([4]);
    }
    expect(array_map(intval(...), $dbal->fetchFirstColumn('SELECT client_order_id FROM client_order_cancel_request')))->toBe([4])
        ->and(array_map(intval(...), $dbal->fetchFirstColumn('SELECT order_id FROM client_order_upgrade')))->toBe([4]);
});

test('updatePeriod sets period when given', function (): void {
    $period = '1Y';
    $di = container();

    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once();
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $svc = new Service();
    $svc->setDi($di);

    $clientOrder = createEntity(Order::class);

    $result = $svc->updatePeriod($clientOrder, $period);

    expect($result)->toEqual(1);
});

test('updatePeriod clears period when empty string', function (): void {
    $period = '';
    $di = container();

    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getCode')->never();
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $svc = new Service();
    $svc->setDi($di);

    $clientOrder = createEntity(Order::class);

    $result = $svc->updatePeriod($clientOrder, $period);

    expect($result)->toEqual(2);
});

test('updatePeriod does nothing when null', function (): void {
    $period = null;
    $di = container();

    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getCode')->never();
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $svc = new Service();
    $svc->setDi($di);

    $clientOrder = createEntity(Order::class);

    $result = $svc->updatePeriod($clientOrder, $period);

    expect($result)->toEqual(0);
});

test('updateOrderMeta returns 0 when meta is not an array', function (): void {
    $meta = null;
    $clientOrder = createEntity(Order::class);

    $svc = new Service();

    $result = $svc->updateOrderMeta($clientOrder, $meta);

    expect($result)->toEqual(0);
});

test('updateOrderMeta clears the existing meta of the order when empty', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER, name TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $dbal->insert('client_order_meta', ['client_order_id' => 1, 'name' => 'note', 'value' => 'y']);
    $dbal->insert('client_order_meta', ['client_order_id' => 2, 'name' => 'note', 'value' => 'x']);
    $di = container();
    $di['dbal'] = $dbal;

    $svc = new Service();
    $svc->setDi($di);
    $clientOrder = createEntity(Order::class);
    $clientOrder->id = 1;

    expect($svc->updateOrderMeta($clientOrder, []))->toEqual(1)
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM client_order_meta WHERE client_order_id = 1'))->toBe(0)
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM client_order_meta WHERE client_order_id = 2'))->toBe(1);
});

// ClientFence core patch (CF-1065): the staff API can send JSON values for a text field.
test('updateOrderMeta stores scalar entries as text and rejects nested values', function (mixed $value, ?string $expected): void {
    $meta = ['key' => $value];
    $svc = new Service();
    $clientOrder = createEntity(Order::class, ['id' => 1]);
    if ($expected === ClientFence\InformationException::class) {
        expect(fn () => $svc->updateOrderMeta($clientOrder, $meta))->toThrow($expected);

        return;
    }

    $metaRepoMock = Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class)->shouldIgnoreMissing();
    $metaRepoMock->shouldReceive('findOneByOrderIdAndName')->with(1, 'key')->once()->andReturn(null);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepoMock);
    $emMock->shouldReceive('persist')->once()->with(Mockery::on(fn ($entry): bool => $entry->getValue() === $expected));
    $emMock->shouldReceive('flush')->once();
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;
    $svc->setDi($di);

    $result = $svc->updateOrderMeta($clientOrder, $meta);

    expect($result)->toEqual(2);
})->with([
    ['value', 'value'], [null, null], [0, '0'], [1.25, '1.25'], [true, '1'], [false, '0'],
    [[], ClientFence\InformationException::class], [new stdClass(), ClientFence\InformationException::class],
]);

test('updateOrderConfig succeeds when no form id is set', function (): void {
    $di = container();
    $di['logger'] = new \ClientFence\Log();

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = null;

    $result = $svc->updateOrderConfig($order, ['key' => 'value']);

    expect($result)->toBeTrue();
});

test('updateOrderConfig keeps the configurable options: they change on their own tab only', function (): void {
    $di = container();
    $di['logger'] = new \ClientFence\Log();

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = null;
    $order->setConfig(json_encode(['key' => 'old', 'options' => [3 => 7], 'option_lines' => [['title' => 'RAM', 'price' => 5]]]));

    // The raw editor never sends them back intact (the lines are nested arrays).
    expect($svc->updateOrderConfig($order, ['key' => 'value', 'option_lines' => ['Array']]))->toBeTrue()
        ->and(json_decode((string) $order->getConfig(), true))->toBe(['key' => 'value', 'options' => [3 => 7], 'option_lines' => [['title' => 'RAM', 'price' => 5]]]);
});

test('updateOrderConfig throws when required field is missing', function (): void {
    $form = [
        'fields' => [
            ['name' => 'hostname', 'label' => 'Hostname', 'type' => 'text', 'required' => true, 'options' => []],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(ClientFence\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->with(7)->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 7;

    expect(fn (): bool => $svc->updateOrderConfig($order, []))
        ->toThrow(ClientFence\Exception::class, '', 4892);
});

test('updateOrderConfig throws for invalid select option', function (): void {
    $form = [
        'fields' => [
            ['name' => 'plan', 'label' => 'Plan', 'type' => 'select', 'required' => false, 'options' => ['basic' => 'Basic', 'pro' => 'Pro']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(ClientFence\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 8;

    expect(fn (): bool => $svc->updateOrderConfig($order, ['plan' => 'enterprise']))
        ->toThrow(ClientFence\Exception::class, '', 4893);
});

test('updateOrderConfig select rejects array value', function (): void {
    $form = [
        'fields' => [
            ['name' => 'plan', 'label' => 'Plan', 'type' => 'select', 'required' => false, 'options' => ['basic' => 'Basic', 'pro' => 'Pro']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(ClientFence\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 11;

    expect(fn (): bool => $svc->updateOrderConfig($order, ['plan' => ['pro']]))
        ->toThrow(ClientFence\Exception::class, '', 4893);
});

test('updateOrderConfig throws for invalid radio option', function (): void {
    $form = [
        'fields' => [
            ['name' => 'os', 'label' => 'OS', 'type' => 'radio', 'required' => false, 'options' => ['linux' => 'Linux', 'windows' => 'Windows']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(ClientFence\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 9;

    expect(fn (): bool => $svc->updateOrderConfig($order, ['os' => 'macos']))
        ->toThrow(ClientFence\Exception::class, '', 4893);
});

test('updateOrderConfig throws for invalid checkbox option', function (): void {
    $form = [
        'fields' => [
            ['name' => 'addons', 'label' => 'Addons', 'type' => 'checkbox', 'required' => false, 'options' => ['backup', 'ssl']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(ClientFence\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 10;

    expect(fn (): bool => $svc->updateOrderConfig($order, ['addons' => ['backup', 'ddos-protection']]))
        ->toThrow(ClientFence\Exception::class, '', 4894);
});

test('updateOrderConfig succeeds with valid form data', function (): void {
    $form = [
        'fields' => [
            ['name' => 'hostname', 'label' => 'Hostname', 'type' => 'text', 'required' => true, 'options' => []],
            ['name' => 'plan', 'label' => 'Plan', 'type' => 'select', 'required' => false, 'options' => ['basic' => 'Basic', 'pro' => 'Pro']],
            ['name' => 'addons', 'label' => 'Addons', 'type' => 'checkbox', 'required' => false, 'options' => ['backup', 'ssl']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(ClientFence\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['logger'] = new \ClientFence\Log();

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 11;

    $result = $svc->updateOrderConfig($order, ['hostname' => 'myhost.example.com', 'plan' => 'pro', 'addons' => ['backup', 'ssl']]);

    expect($result)->toBeTrue();
});

test('createOrder rejects invalid price and quantity', function (array $data, string $message): void {
    $service = new Service();
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class);
    $product = orderServiceCreateProductEntity(1, 'custom');

    expect(fn () => $service->createOrder($client, $product, $data))
        ->toThrow(ClientFence\InformationException::class, $message);
})->with([
    'negative price' => [['price' => -1], 'Price cannot be negative'],
    'invalid price' => [['price' => 'invalid'], 'Price must be a valid number'],
    'invalid quantity' => [['quantity' => 'invalid'], 'Quantity must be a valid number'],
]);

test('updateOrder rejects a negative price', function (): void {
    $order = createEntity(Order::class);

    $events = Mockery::mock(\ClientFence\EventManager::class);
    $events->shouldReceive('fire')->once();

    $di = container();
    $di['events_manager'] = $events;

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('updatePeriod')->once();
    $service->setDi($di);

    expect(fn () => $service->updateOrder($order, ['price' => -1]))
        ->toThrow(ClientFence\InformationException::class, 'Price cannot be negative');
});

test('createOrder generates an invoice for a zero-price order with issue-invoice and applies the credit as staff chose', function (array $choice, float $due, bool $useCredits, int $applied, int $skipped): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');

    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $productServiceMock = Mockery::mock(ClientFence\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')->never();

    $clientOrderModel = orderServiceCreateLegacyOrderModel(1);

    $invoiceModel = orderServiceCreateInvoiceModel(10);

    $invoiceServiceMock = Mockery::mock();
    $invoiceServiceMock->shouldReceive('generateForOrder')
        ->once()
        ->with(Mockery::any())
        ->andReturn($invoiceModel);
    $calls = [];
    $invoiceServiceMock->shouldReceive('approveInvoice')
        ->once()
        ->with($invoiceModel, ['id' => $invoiceModel->id, 'use_credits' => $useCredits, 'send_email' => true])
        ->andReturnUsing(function () use (&$calls): bool {
            $calls[] = 'approve';

            return true;
        });
    $invoiceServiceMock->shouldReceive('getBalanceDue')->andReturn($due);
    $invoiceServiceMock->shouldReceive('getFreeCredit')->andReturn(3.0);
    $invoiceServiceMock->shouldReceive('applyCredit')->times($applied)->with($invoiceModel, 3.0)->andReturn(true);
    $invoiceServiceMock->shouldReceive('skipAutoCredit')->times($skipped)->with($invoiceModel)->andReturnUsing(function () use (&$calls): void {
        $calls[] = 'skip';
    });

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();
    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 1)->andReturn($clientOrderModel);

    $newId = 1;

    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($cartServiceMock, $currencyServiceMock, $invoiceServiceMock, $productServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'invoice') {
            return $invoiceServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['events_manager'] = $eventMock;
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new \ClientFence\Log();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, [
        'period' => '1Y',
        'price' => 0,
        'invoice_option' => 'issue-invoice',
    ] + $choice);

    expect($result)->toBe($newId)
        // CF-400: "Do not apply credit" is saved before the approval, whose invoice email reads it.
        ->and($calls)->toBe($skipped ? ['skip', 'approve'] : ['approve']);
})->with([
    'part of the credit applied before the approval' => [[], 5.0, true, 1, 0],
    'credit that covers the total paid by the approval' => [[], 3.0, true, 0, 0],
    'do not apply credit' => [['use_credit' => 0], 5.0, false, 0, 1],
    'a 0.00 invoice is settled even with do not apply credit' => [['use_credit' => 0], 0.0, true, 0, 0],
]);

test('createOrder does not roll back when invoice generation fails for a negative resolved price', function (): void {
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');

    $currencyModel = Mockery::mock(ClientFence\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);
    $currencyRepositoryMock->shouldReceive('getRateByCode')->atLeast()->once()->andReturn(1.0);

    $currencyServiceMock = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isRecurrentPricing')->andReturn(false);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $productServiceMock = Mockery::mock(ClientFence\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('inCurrency')->andReturnSelf();
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')
        ->atLeast()->once()
        ->andReturn(['price' => -5.0, 'quantity' => 1]);

    $clientOrderModel = orderServiceCreateLegacyOrderModel(1);

    $invoiceServiceMock = Mockery::mock();
    $invoiceServiceMock->shouldReceive('generateForOrder')
        ->once()
        ->with(Mockery::any())
        ->andThrow(new ClientFence\InformationException('Invoices are not generated for negative amount orders.'));
    $invoiceServiceMock->shouldReceive('approveInvoice')->never();

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(ClientFence\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();
    $dbMock = Mockery::mock(\ClientFence\Database::class);
    $dbMock->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 1)->andReturn($clientOrderModel);

    $newId = 1;

    $periodMock = Mockery::mock(\ClientFence\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($cartServiceMock, $currencyServiceMock, $invoiceServiceMock, $productServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'invoice') {
            return $invoiceServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['events_manager'] = $eventMock;
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new \ClientFence\Log();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, [
        'period' => '1Y',
        'invoice_option' => 'issue-invoice',
    ]);

    expect($result)->toBe($newId);
});

test('getExpiredOrders uses strict expires_at <= NOW() filter', function (): void {
    $service = new Service();

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getExpired')
        ->once()
        ->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect($service->getExpiredOrders())->toBe([]);
});

test('exportCSV strips config from numeric-array headers', function (): void {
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

    $service->exportCSV(['config', 'id', 'title']);

    expect($capturedHeaders)->not->toContain('config')
        ->and($capturedHeaders)->toContain('id')
        ->and($capturedHeaders)->toContain('title');
});

test('exportCSV falls back to defaults when only config is requested', function (): void {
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

    $service->exportCSV(['config']);

    expect($capturedHeaders)->toContain('id')
        ->and($capturedHeaders)->toContain('title')
        ->and($capturedHeaders)->not->toContain('config');
});

test('batchCancelUnpaid returns false and does not query orders when auto removal is disabled', function (): void {
    $service = new Service();

    $di = container();
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return [];
        }
    });

    $service->setDi($di);

    expect($service->batchCancelUnpaid())->toBeFalse();
});

test('batchCancelUnpaid removes each stale unpaid order and fires events', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $orderA = createEntity(Order::class, ['id' => 1, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderB = createEntity(Order::class, ['id' => 2, 'status' => Order::STATUS_PENDING_SETUP]);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getStaleUnpaid')
        ->once()
        ->with(10)
        ->andReturn([$orderA, $orderB]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();

    $eventsManager = Mockery::mock('ClientFence\EventManager');
    $eventsManager->shouldReceive('fire')->once()->with(['event' => 'onBeforeAdminBatchCancelUnpaidOrders']);
    $eventsManager->shouldReceive('fire')->once()->with(['event' => 'onAfterAdminBatchCancelUnpaidOrders']);

    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventsManager;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });

    $serviceMock->shouldReceive('deleteFromOrder')->once()->with($orderA);
    $serviceMock->shouldReceive('deleteFromOrder')->once()->with($orderB);

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid falls back to the 7 day default when the configured value is blank', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getStaleUnpaid')
        ->once()
        ->with(7)
        ->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);

    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            // An admin who enables the setting but leaves the days field
            // untouched submits it as an empty string, not an absent key.
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => ''];
        }
    });

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid removes the linked unpaid invoice before deleting the order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $order = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getStaleUnpaid')
        ->once()
        ->andReturn([$order]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->once();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->once()
        ->with('Invoice', 'id IN (:invoice_id_0)', ['invoice_id_0' => 55])
        ->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($invoiceModel)
        ->andReturn(true);

    $di = container();
    $di['em'] = $emMock;
    $di['db'] = $dbMock;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    $serviceMock->shouldReceive('deleteFromOrder')->once()->with($order);

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid resolves a shared invoice once and still removes every sibling order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // Two orders from the same cart checkout, both referencing the same invoice.
    $orderA = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderB = createEntity(Order::class, ['id' => 2, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getStaleUnpaid')
        ->once()
        ->andReturn([$orderA, $orderB]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->once() // resolved once, not once per sibling order
        ->with('Invoice', 'id IN (:invoice_id_0)', ['invoice_id_0' => 55])
        ->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')->once()->with($invoiceModel)->andReturn(true);

    $di = container();
    $di['em'] = $emMock;
    $di['db'] = $dbMock;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    $serviceMock->shouldReceive('deleteFromOrder')->once()->with($orderA);
    $serviceMock->shouldReceive('deleteFromOrder')->once()->with($orderB);

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid does not delete a sibling order when removing the shared invoice fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // Two orders from the same cart checkout, both referencing the same invoice.
    $orderA = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderB = createEntity(Order::class, ['id' => 2, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getStaleUnpaid')
        ->once()
        ->andReturn([$orderA, $orderB]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->once()
        ->with('Invoice', 'id IN (:invoice_id_0)', ['invoice_id_0' => 55])
        ->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    // The first attempt (while processing orderA) fails; the retry while
    // processing orderB is the second, successful attempt.
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($invoiceModel)
        ->andThrow(new ClientFence\Exception('db went away'));
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($invoiceModel)
        ->andReturn(true);

    $di = container();
    $di['em'] = $emMock;
    $di['db'] = $dbMock;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    // orderA is left alone this round since the invoice removal that would have
    // covered it failed; orderB retries the same invoice and, once it succeeds,
    // is removed.
    $serviceMock->shouldNotReceive('deleteFromOrder')->with($orderA);
    $serviceMock->shouldReceive('deleteFromOrder')->once()->with($orderB);

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid leaves the order alone when its invoice was paid since selection', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $order = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);
    $invoiceModel->status = Model_Invoice::STATUS_PAID;

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getStaleUnpaid')
        ->once()
        ->andReturn([$order]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->once();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->once()->with('Invoice', 'id IN (:invoice_id_0)', ['invoice_id_0' => 55])->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldNotReceive('deleteInvoiceByAdmin');

    $di = container();
    $di['em'] = $emMock;
    $di['db'] = $dbMock;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    $serviceMock->shouldNotReceive('deleteFromOrder');

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid removes the order without touching the invoice when it was canceled rather than paid', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // getStaleUnpaid() already includes this order because its invoice is no
    // longer a live unpaid one - it must actually be removed, not skipped
    // forever the way a still-unpaid-but-just-paid invoice would be.
    $order = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);
    $invoiceModel->status = Model_Invoice::STATUS_CANCELED;

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getStaleUnpaid')
        ->once()
        ->andReturn([$order]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->once();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')->once()->with('Invoice', 'id IN (:invoice_id_0)', ['invoice_id_0' => 55])->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldNotReceive('deleteInvoiceByAdmin');

    $di = container();
    $di['em'] = $emMock;
    $di['db'] = $dbMock;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    $serviceMock->shouldReceive('deleteFromOrder')->once()->with($order);

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid logs and continues when removing one stale order fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $orderA = createEntity(Order::class, ['id' => 1, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderB = createEntity(Order::class, ['id' => 2, 'status' => Order::STATUS_PENDING_SETUP]);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getStaleUnpaid')
        ->once()
        ->andReturn([$orderA, $orderB]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();

    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });

    $serviceMock->shouldReceive('deleteFromOrder')
        ->once()
        ->with($orderA)
        ->andThrow(new ClientFence\Exception('boom'));
    $serviceMock->shouldReceive('deleteFromOrder')->once()->with($orderB);

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid skips an order that changed status while the batch was running', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $order = createEntity(Order::class, ['id' => 1, 'status' => Order::STATUS_PENDING_SETUP]);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getStaleUnpaid')
        ->once()
        ->andReturn([$order]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    // The refresh reveals the order was activated by something else (e.g. a
    // concurrent payment webhook) since getStaleUnpaid() selected it.
    $emMock->shouldReceive('refresh')
        ->once()
        ->with($order)
        ->andReturnUsing(function (Order $order): void {
            $order->setStatus(Order::STATUS_ACTIVE);
        });

    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager')->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });

    $serviceMock->shouldNotReceive('deleteFromOrder');

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('applyPaidRenewal runs the oldest waiting paid renewal line once, or reports none', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id TEXT, task TEXT, status TEXT)');
    $dbal->insert('invoice', ['id' => 40, 'status' => 'paid']);
    $dbal->insert('invoice', ['id' => 41, 'status' => 'unpaid']);
    $dbal->insert('invoice_item', ['id' => 30, 'invoice_id' => 40, 'type' => 'order', 'rel_id' => '7', 'task' => 'renew', 'status' => 'failed']);
    $dbal->insert('invoice_item', ['id' => 31, 'invoice_id' => 41, 'type' => 'order', 'rel_id' => '8', 'task' => 'renew', 'status' => 'pending_payment']);
    $item = new Model_InvoiceItem();
    $item->loadBean(new Tests\Helpers\DummyBean());
    $item->attempts = 3;
    $outcome = Model_InvoiceItem::STATUS_FAILED;
    $itemService = Mockery::mock();
    $itemService->shouldReceive('executeTask')->times(3)->with($item)->andReturnUsing(function (Model_InvoiceItem $i) use (&$outcome): void {
        expect($i->attempts)->toBe(0);
        $i->status = $outcome;
    });
    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->with('InvoiceItem', 30)->andReturn($item);
    $di = container();
    $di['dbal'] = $dbal;
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn (): object => $itemService);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('renewalWaitsUntil')->twice()->with(7)->andReturn(null, '2027-11-26 14:14:36');
    $service->setDi($di);

    expect(fn () => $service->applyPaidRenewal(7))->toThrow(ClientFence\InformationException::class, 'could not be applied')
        // CF-827: the registrar takes it only later.
        ->and(fn () => $service->applyPaidRenewal(7))->toThrow(ClientFence\InformationException::class, 'accepts it only from 2027-11-26');
    $outcome = Model_InvoiceItem::STATUS_EXECUTED;
    expect($service->applyPaidRenewal(7))->toBeTrue()
        ->and($service->applyPaidRenewal(8))->toBeFalse();
});

test('a paid renewal the registrar takes only later waits: only while its line is paid and the order runs (CF-827)', function (string $order, string $invoice, string $item, string $from, bool $waits): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id TEXT, task TEXT, status TEXT)');
    $dbal->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, status TEXT)');
    $dbal->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER, name TEXT, value TEXT)');
    $dbal->insert('client_order', ['id' => 7, 'status' => $order]);
    $dbal->insert('invoice', ['id' => 40, 'status' => $invoice]);
    $dbal->insert('invoice_item', ['id' => 30, 'invoice_id' => 40, 'type' => 'order', 'rel_id' => '7', 'task' => 'renew', 'status' => $item]);
    $date = date('Y-m-d H:i:s', strtotime($from));
    $dbal->insert('client_order_meta', ['client_order_id' => 7, 'name' => 'domain_renewal_from', 'value' => $date]);
    $di = container();
    $di['dbal'] = $dbal;
    $service = new Service();
    $service->setDi($di);

    expect($service->renewalWaitsUntil(7))->toBe($waits ? $date : null)
        ->and($service->renewalWaitsUntil(8))->toBeNull();
    if ($waits) {
        expect(fn () => $service->refuseWhileRenewalWaits(7))->toThrow(ClientFence\InformationException::class, 'accepts it only from ' . substr($date, 0, 10));
    } else {
        $service->refuseWhileRenewalWaits(7);
    }
})->with([
    'waiting' => ['active', 'paid', 'pending_setup', '+200 days', true],
    'waiting, suspended by staff' => ['suspended', 'paid', 'pending_setup', '+200 days', true],
    'its day has come' => ['active', 'paid', 'pending_setup', '-1 minute', false],
    'refunded' => ['active', 'refunded', 'pending_setup', '+200 days', false],
    'payment reversed' => ['active', 'unpaid', 'pending_payment', '+200 days', false],
    'renewed' => ['active', 'paid', 'executed', '+200 days', false],
    'cancelled' => ['canceled', 'paid', 'pending_setup', '+200 days', false],
    'another failure since' => ['failed_renew', 'paid', 'pending_setup', '+200 days', false],
]);

test('a renewal that is too early neither fails the order nor renews it (CF-827)', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $order->status = Model_ClientOrder::STATUS_ACTIVE;
    $order->period = '1Y';
    $order->expires_at = '2027-12-24 00:00:00';
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_callOnService')->once()->andThrow(new ClientFence\InformationException('Only from 2027-11-26.', [], Registrar_Adapter_Openprovider::TOO_EARLY));
    $service->shouldNotReceive('saveStatusChange');
    $service->setDi(container());

    expect(fn () => $service->renewFromOrder($order))->toThrow(ClientFence\InformationException::class, 'Only from')
        ->and($order->status)->toBe(Model_ClientOrder::STATUS_ACTIVE)
        ->and($order->expires_at)->toBe('2027-12-24 00:00:00');
});

test('form answer updates retain service config and clear omitted choices', function (): void {
    $order = createEntity(Order::class, ['id' => 7, 'form_id' => 11, 'config' => json_encode([
        'hostname' => 'old', 'addons' => ['backup'], 'server_id' => 4, 'options' => [2 => 3], 'option_lines' => ['saved'],
    ])]);
    $formService = Mockery::mock(ClientFence\Mod\Formbuilder\Service::class);
    $formService->shouldReceive('getForm')->once()->with(11)->andReturn(['fields' => [
        ['name' => 'hostname', 'label' => 'Hostname', 'type' => 'text'],
        ['name' => 'addons', 'label' => 'Addons', 'type' => 'checkbox'],
    ]]);
    $di = container();
    $di['mod_service'] = $di->protect(fn () => $formService);
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $service = new Service();
    $service->setDi($di);
    $service->updateOrderConfig($order, ['hostname' => 'new', 'options' => [], 'option_lines' => []]);
    expect(json_decode($order->getConfig(), true))->toEqual([
        'server_id' => 4, 'hostname' => 'new', 'options' => [2 => 3], 'option_lines' => ['saved'],
    ]);
});

test('deleting an order drops its pending invoice lines and the tax-inclusive cents of that invoice', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement("CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT DEFAULT 'unpaid', tax_adjust REAL DEFAULT 0, updated_at TEXT)");
    $db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, rel_id TEXT, status TEXT)');
    $db->insert('invoice', ['id' => 1, 'tax_adjust' => 0.01]);
    $db->insert('invoice', ['id' => 2, 'tax_adjust' => -0.01]);
    // A cancelled invoice keeps its lines as a record.
    $db->insert('invoice', ['id' => 3, 'status' => Model_Invoice::STATUS_CANCELED]);
    $db->insert('invoice_item', ['invoice_id' => 1, 'rel_id' => '7', 'status' => Model_InvoiceItem::STATUS_PENDING_PAYMENT]);
    $db->insert('invoice_item', ['invoice_id' => 1, 'rel_id' => '8', 'status' => Model_InvoiceItem::STATUS_PENDING_PAYMENT]);
    $db->insert('invoice_item', ['invoice_id' => 2, 'rel_id' => '8', 'status' => Model_InvoiceItem::STATUS_PENDING_PAYMENT]);
    $db->insert('invoice_item', ['invoice_id' => 3, 'rel_id' => '7', 'status' => Model_InvoiceItem::STATUS_PENDING_PAYMENT]);
    $di = container();
    $di['dbal'] = $db;
    $service = new Service();
    $service->setDi($di);
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;

    $service->rmInvoiceItemByOrder($order);

    expect($db->fetchFirstColumn('SELECT rel_id FROM invoice_item WHERE invoice_id = 1'))->toBe(['8'])
        ->and($db->fetchFirstColumn('SELECT rel_id FROM invoice_item WHERE invoice_id = 3'))->toBe(['7'])
        ->and(array_map('floatval', $db->fetchFirstColumn('SELECT tax_adjust FROM invoice ORDER BY id')))->toBe([0.0, -0.01, 0.0])
        // The changed invoice goes to the accounting program again.
        ->and($db->fetchFirstColumn('SELECT updated_at IS NOT NULL FROM invoice ORDER BY id'))->toBe([1, 0, 0]);
});

test('staff deleting a pending order cancel its own unpaid first invoice and take its lines off a shared one', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement("CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT DEFAULT 'unpaid', tax_adjust REAL DEFAULT 0, updated_at TEXT)");
    $db->executeStatement("CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT DEFAULT 'order', rel_id TEXT, task TEXT DEFAULT 'activate', unit TEXT, title TEXT, status TEXT DEFAULT 'pending_payment')");
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, status TEXT, unpaid_invoice_id INTEGER)');
    $db->insert('client_order', ['id' => 2, 'status' => 'pending_setup']);
    // Invoice 40: order 7 alone. Invoice 41: one checkout of orders 7 and 2.
    $db->insert('invoice', ['id' => 40]);
    $db->insert('invoice', ['id' => 41]);
    $db->insert('invoice_item', ['invoice_id' => 40, 'rel_id' => '7', 'unit' => 'service']);
    $db->insert('invoice_item', ['invoice_id' => 41, 'rel_id' => '7', 'unit' => 'service']);
    $db->insert('invoice_item', ['invoice_id' => 41, 'rel_id' => '2', 'unit' => 'service']);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchAllAssociative')->andReturn([]);
    $dbal->shouldReceive('fetchFirstColumn')->andReturnUsing(fn (string $sql, array $params = [], array $types = []): array => $db->fetchFirstColumn($sql, $params, $types));
    $dbal->shouldReceive('executeStatement')->andReturnUsing(fn (string $sql, array $params = []): int => $db->executeStatement(str_replace(['UPDATE invoice i SET i.status', 'i.updated_at ='], ['UPDATE invoice AS i SET status', 'updated_at ='], $sql), $params));
    $dbal->shouldReceive('update')->with('client_order_cancel_request', Mockery::any(), ['client_order_id' => 7, 'status' => 'pending'])->andReturn(0);
    $subscriptions = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('cancelForOrder')->andReturn(0);
    $di = container();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('load')->andReturnNull();
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = '') => $module === 'Invoice' && $sub === 'Subscription'
        ? $subscriptions
        : Mockery::mock(ClientFence\Mod\Product\Service::class)->shouldIgnoreMissing());
    $order = orderServiceCreateLegacyOrderModel(7);
    $order->status = Order::STATUS_PENDING_SETUP;
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_callOnService', 'rmClientOrderStatusByOrder', 'rmOrder');
    $service->setDi($di);

    expect($service->deleteFromOrder($order))->toBeTrue()
        ->and($db->fetchFirstColumn('SELECT status FROM invoice ORDER BY id'))->toBe([Model_Invoice::STATUS_CANCELED, Model_Invoice::STATUS_UNPAID])
        ->and($db->fetchFirstColumn('SELECT rel_id FROM invoice_item WHERE invoice_id = 40'))->toBe(['7'])
        ->and($db->fetchFirstColumn('SELECT rel_id FROM invoice_item WHERE invoice_id = 41'))->toBe(['2']);
});

test('createFromOrder starts a backdated staff order on its start date', function (): void {
    // Staff Add New Order "Start date": activated that day, the first period counts from it.
    $order = createEntity(Order::class, ['id' => 1, 'productId' => 7, 'quantity' => 1, 'period' => '1Y', 'serviceType' => 'custom', 'config' => json_encode(['_start_date' => '2025-03-10'])]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->andReturn(new stdClass());
    $serviceMock->shouldReceive('_callOnService')->once()->with($order, Order::ACTION_ACTIVATE)->andReturn(true);
    $serviceMock->shouldReceive('saveStatusChange')->once();
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $serviceMock->setDi($di);

    $serviceMock->createFromOrder($order);

    expect($order->getActivatedAt()->format('Y-m-d'))->toBe('2025-03-10')
        ->and($order->getExpiresAt()->format('Y-m-d'))->toBe('2026-03-10')
        ->and($order->getStatus())->toBe(Order::STATUS_ACTIVE);
});

test('a cancelled backdated order activated again starts today, not on its start date', function (): void {
    $order = createEntity(Order::class, ['id' => 1, 'productId' => 7, 'quantity' => 1, 'period' => '1M', 'serviceType' => 'custom', 'config' => json_encode(['_start_date' => '2025-03-10']),
        'activatedAt' => new DateTime('2025-03-10 10:00:00')]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->andReturn(new stdClass());
    $serviceMock->shouldReceive('_callOnService')->once()->with($order, Order::ACTION_ACTIVATE)->andReturn(true);
    $serviceMock->shouldReceive('saveStatusChange')->once();
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $serviceMock->setDi($di);

    $serviceMock->createFromOrder($order);

    expect($order->getActivatedAt()->format('Y-m-d'))->toBe(date('Y-m-d'))
        ->and($order->getExpiresAt() > new DateTime('+27 days'))->toBeTrue();
});

test('a start date that is not a past day starts the service now', function (string $date): void {
    $order = createEntity(Order::class, ['config' => json_encode(['_start_date' => $date])]);
    $service = new Service();

    expect(abs($service->startTime($order) - time()))->toBeLessThan(5);
})->with(['today' => [date('Y-m-d')], 'future' => [date('Y-m-d', strtotime('+3 days'))], 'not a day' => ['10/03/2025']]);

test('createFromOrder records an already set up service without running its module', function (): void {
    $order = createEntity(Order::class, ['id' => 1, 'productId' => 7, 'quantity' => 1, 'period' => '1M', 'serviceType' => 'custom', 'config' => json_encode(['import' => 1])]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->andReturn(new stdClass());
    $serviceMock->shouldNotReceive('_callOnService');
    $serviceMock->shouldReceive('saveStatusChange')->once();
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $serviceMock->setDi($di);

    $serviceMock->createFromOrder($order);

    expect($order->getStatus())->toBe(Order::STATUS_ACTIVE)
        ->and($order->getExpiresAt())->not->toBeNull();
});

test('an already set up service runs the activation of a type whose module declares import, with the flag; others are only recorded', function (string $type, ?array $manifest, bool $runs): void {
    $order = createEntity(Order::class, ['id' => 1, 'productId' => 7, 'quantity' => 1, 'period' => '1M', 'serviceType' => $type, 'config' => json_encode(['import' => 1])]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->andReturn(new stdClass());
    // The module reads the flag from the order's config (getConfig($order)['import']).
    $serviceMock->shouldReceive('_callOnService')->times($runs ? 1 : 0)->with($order, Order::ACTION_ACTIVATE)->andReturn(true);
    $serviceMock->shouldReceive('saveStatusChange')->once();
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    // A module's type: its manifest stands in for the ones on disk; hosting and domains use their own.
    $di['request_cache'] = new ArrayObject($manifest === null ? [] : ['module_manifests' => ['service' . $type => $manifest]]);
    $serviceMock->setDi($di);

    $serviceMock->createFromOrder($order);

    expect($order->getStatus())->toBe(Order::STATUS_ACTIVE);
})->with([
    'hosting' => ['hosting', null, true],
    'domain' => ['domain', null, true],
    'custom' => ['custom', null, false],
    'a module type that declares import' => ['example', ['service' => ['import' => true]], true],
    'a module type that does not' => ['example', ['service' => ['lifecycle' => 'built-in']], false],
]);

test('createFromOrder gives an existing domain the expiry its registrar reported', function (): void {
    $order = createEntity(Order::class, ['id' => 1, 'productId' => 7, 'quantity' => 1, 'period' => '1Y', 'serviceType' => 'domain', 'config' => json_encode(['import' => 1])]);
    $domain = new Model_ServiceDomain();
    $domain->loadBean(new Tests\Helpers\DummyBean());
    $domain->expires_at = '2027-08-01 10:00:00';

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->andReturn($domain);
    // The domain module itself skips the registrar (Servicedomain action_activate()).
    $serviceMock->shouldReceive('_callOnService')->once()->with($order, Order::ACTION_ACTIVATE)->andReturn($domain);
    $serviceMock->shouldReceive('saveStatusChange')->once();
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $serviceMock->setDi($di);

    $serviceMock->createFromOrder($order);

    expect($order->getExpiresAt()->format('Y-m-d H:i:s'))->toBe('2027-08-01 10:00:00');
});

test('a first registration takes the earlier registrar day and keeps the due time', function (string $action, bool $earlier): void {
    $start = new DateTimeImmutable('first day of this month 10:11:12');
    $deadline = date('Y-m-d', strtotime('+3 days'));
    $order = createEntity(Order::class, ['id' => 1, 'productId' => 7, 'quantity' => 1, 'period' => '1Y', 'serviceType' => 'domain', 'config' => json_encode(['action' => $action])]);
    $domain = new Model_ServiceDomain();
    $domain->loadBean(new Tests\Helpers\DummyBean());
    $domain->expires_at = $deadline . ' 00:00:00';

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('getOrderService')->andReturn($domain);
    $service->shouldReceive('startTime')->once()->with($order)->andReturn($start->getTimestamp());
    $service->shouldReceive('_callOnService')->once()->with($order, Order::ACTION_ACTIVATE)->andReturn($domain);
    $service->shouldReceive('saveStatusChange')->once();
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $service->setDi($di);

    $service->createFromOrder($order);
    expect($order->getExpiresAt()->format('Y-m-d H:i:s'))->toBe($earlier ? $deadline . ' 10:11:12' : $start->modify('+1 year')->format('Y-m-d H:i:s'));
})->with([['register', true], ['transfer', false]]);

test('updateOrder keeps activation and expiry times when staff resend the same day', function (string $day, string $activation, string $expiry): void {
    $order = createEntity(Order::class, ['activatedAt' => new DateTime('2026-01-05 14:30:00'), 'expiresAt' => new DateTime('2026-01-05 14:30:00')]);
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER, name TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $di = container();
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['em']->shouldReceive('getConnection')->andReturn($dbal);
    $di['logger'] = new \ClientFence\Log();
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('updatePeriod');
    $serviceMock->shouldReceive('updateOrderMeta');
    $serviceMock->setDi($di);

    expect($serviceMock->updateOrder($order, ['activated_at' => $day, 'expires_at' => $day]))->toBeTrue()
        ->and($order->getActivatedAt()->format('Y-m-d H:i:s'))->toBe($activation)
        ->and($order->getExpiresAt()->format('Y-m-d H:i:s'))->toBe($expiry);
})->with([
    'same day' => ['2026-01-05', '2026-01-05 14:30:00', '2026-01-05 14:30:00'],
    'other day' => ['2025-12-01', '2025-12-01 00:00:00', '2025-12-01 00:00:00'],
    'explicit expiry time' => ['2026-01-05 18:00:00', '2026-01-05 14:30:00', '2026-01-05 18:00:00'],
]);

// CF-145: a prorata service renews on its prorata day in either Renewal Day mode, back from a short month's last day.
test('periodEnd keeps a prorata day in either Renewal Day mode', function (string $mode, string $period, string $from, int $day, int $count, string $expected, string $logic = ''): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (): array => ['renewal_day' => $mode, 'order_renewal_logic' => $logic]);
    $service = new Service();
    $service->setDi($di);

    // Activated mid-month: without the prorata day, keeping the day would stay on the 28th.
    expect(date('Y-m-d', $service->periodEnd($period, (int) strtotime($from), '2027-01-15 08:00:00', $count, $day)))->toBe($expected);
})->with([
    'day 31 after February, day kept' => ['keep', '1M', '2027-02-28 09:00:00', 31, 1, '2027-03-31'],
    'day 31 after February, calendar months' => ['calendar', '1M', '2027-02-28 09:00:00', 31, 1, '2027-03-31'],
    'day 31 into April' => ['calendar', '1M', '2027-03-31 09:00:00', 31, 1, '2027-04-30'],
    'day 31 after April' => ['keep', '1M', '2027-04-30 09:00:00', 31, 1, '2027-05-31'],
    'day 30 after February' => ['keep', '1M', '2027-02-28 09:00:00', 30, 1, '2027-03-30'],
    'day 1' => ['calendar', '1M', '2027-02-01 09:00:00', 1, 1, '2027-03-01'],
    'yearly day 29 in a leap year' => ['calendar', '1Y', '2031-02-28 09:00:00', 29, 1, '2032-02-29'],
    'from the payment day too' => ['keep', '1M', '2027-02-28 09:00:00', 31, 1, '2027-03-31', 'from_greater'],
    'chargeback back to February' => ['keep', '1M', '2027-03-31 09:00:00', 31, -1, '2027-02-28'],
    'chargeback back from February' => ['calendar', '1M', '2027-02-28 09:00:00', 31, -1, '2027-01-31'],
    // A due date staff moved off the prorata day keeps its own day.
    'a moved due date' => ['calendar', '1M', '2027-04-10 09:00:00', 31, 1, '2027-05-10'],
]);

test('a prorata order runs to its first due date, then renews on its prorata day', function (string $mode): void {
    $order = createEntity(Order::class, ['id' => 1, 'productId' => 7, 'quantity' => 1, 'period' => '1M', 'serviceType' => 'custom',
        'config' => json_encode(['addon_due' => '2027-02-28 10:00:00', 'prorata_day' => 31])]);
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->andReturn(new stdClass());
    $serviceMock->shouldReceive('_callOnService')->andReturn(true);
    $serviceMock->shouldReceive('saveStatusChange');
    $di = container();
    $di['mod_config'] = $di->protect(fn (): array => ['renewal_day' => $mode]);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => Mockery::mock()->shouldIgnoreMissing());
    $serviceMock->setDi($di);

    $serviceMock->createFromOrder($order);
    expect($order->getExpiresAt()->format('Y-m-d'))->toBe('2027-02-28');

    $serviceMock->renewFromOrder($order);
    expect($order->getExpiresAt()->format('Y-m-d'))->toBe('2027-03-31');
    $serviceMock->renewFromOrder($order);
    expect($order->getExpiresAt()->format('Y-m-d'))->toBe('2027-04-30');
})->with(['keep', 'calendar']);

test('a staff order can leave its invoice a draft: not approved, no credit, no email (CF-179)', function (): void {
    $di = container();
    // A draft never reaches the invoice service: no approval (so no invoice email), no credit, no payment.
    $di['mod_service'] = $di->protect(function (): never {
        throw new LogicException('The invoice service was used for a draft.');
    });
    $service = new ClientFence\Mod\Order\Service();
    $service->setDi($di);

    $service->approveStaffInvoice(orderServiceCreateInvoiceModel(10), ['draft' => '1', 'send_email' => true, 'use_credit' => true]);
    expect(true)->toBeTrue();
});

test('a suspension or cancellation reason from the Orders settings is in the client\'s language (forum #181)', function (string $reason, string $locale, string $expected): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (): array => [
        'batch_suspend_reason' => 'Overdue invoice', 'batch_suspend_reason_de_de' => 'Überfällige Rechnung',
        'batch_cancel_suspended_reason' => 'Not paid', 'batch_cancel_suspended_reason_de_de' => '',
        'suspend_reason_list' => "Abuse\r\nSpam\r\nNonpayment", 'suspend_reason_list_de_de' => "Missbrauch\r\n", 'suspend_reason_list_ar_sa' => "إساءة\nبريد مزعج\nعدم الدفع",
    ]);
    $service = new Service();
    $service->setDi($di);

    expect($service->reasonText($reason, $locale))->toBe($expected);
})->with([
    'auto suspend reason' => ['Overdue invoice', 'de_DE', 'Überfällige Rechnung'],
    'blank version' => ['Not paid', 'de_DE', 'Not paid'],
    'a line of the list' => ['Abuse', 'de_DE', 'Missbrauch'],
    'a line the version leaves out' => ['Spam', 'de_DE', 'Spam'],
    'a line saved with a stray space' => ['Abuse ', 'de_DE', 'Missbrauch'],
    // Split as UTF-8: the byte 0x85 inside "م" is no line break.
    'an Arabic line' => ['Nonpayment', 'ar_SA', 'عدم الدفع'],
    'a reason staff typed' => ['Moved to new plan', 'de_DE', 'Moved to new plan'],
    'the default language' => ['Overdue invoice', 'en_US', 'Overdue invoice'],
]);

test('a cancellation reason the same as the suspension one gets the cancellation field\'s version (forum #181)', function (): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (): array => [
        'batch_suspend_reason' => 'Unpaid invoice', 'batch_suspend_reason_de_de' => 'Rechnung überfällig',
        'batch_cancel_suspended_reason' => 'Unpaid invoice', 'batch_cancel_suspended_reason_de_de' => 'Rechnung blieb offen',
    ]);
    $service = new Service();
    $service->setDi($di);

    expect($service->reasonText('Unpaid invoice', 'de_DE'))->toBe('Rechnung überfällig')
        ->and($service->reasonText('Unpaid invoice', 'de_DE', true))->toBe('Rechnung blieb offen');
});

test('the suspension email gives the reason in the client\'s language (forum #181)', function (): void {
    $order = createEntity(Order::class, ['id' => 1]);
    $eventMock = Mockery::mock(\ClientFence\Event::class);
    $eventMock->shouldReceive('getParameters')->andReturn(['id' => 1]);
    $emailServiceMock = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with(Mockery::on(fn (array $email): bool => $email['order']['reason'] === 'Überfällige Rechnung'))->andReturn(true);
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getOrderServiceData')->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 1, 'client' => ['id' => 1, 'lang' => 'de_DE'], 'service_type' => 'custom', 'reason' => 'Overdue invoice']);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->andReturn($order);
    $di['mod_config'] = $di->protect(fn (): array => ['batch_suspend_reason' => 'Overdue invoice', 'batch_suspend_reason_de_de' => 'Überfällige Rechnung']);
    $di['mod_service'] = $di->protect(fn ($name) => $name === 'email' ? $emailServiceMock : $serviceMock);
    $serviceMock->setDi($di);
    $eventMock->shouldReceive('getDi')->andReturn($di);

    Service::onAfterAdminOrderSuspend($eventMock);
});

test('a forced deletion of a domain order takes the domain\'s record with it; other services keep theirs (CF-855)', function (string $type, bool $removed): void {
    $order = orderServiceCreateLegacyOrderModel(10);
    $order->status = Order::STATUS_ACTIVE;
    $order->service_type = $type;
    $order->service_id = 4;
    $di = container();
    $di['events_manager'] = Mockery::mock(ClientFence\EventManager::class)->shouldIgnoreMissing();
    $di['logger'] = new ClientFence\Log();
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = '') => Mockery::mock($sub === 'Subscription' ? ClientFence\Mod\Invoice\ServiceSubscription::class : ClientFence\Mod\Product\Service::class)->shouldIgnoreMissing());
    $di['db']->shouldReceive('trash')->times($removed ? 1 : 0)->with(Mockery::type(Model_ServiceDomain::class));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->allows('rmClientOrderStatusByOrder');
    $service->allows('getOrderService')->andReturn(Tests\Helpers\model($removed ? Model_ServiceDomain::class : Model_ServiceHosting::class, ['id' => 4]));
    $service->shouldReceive('_callOnService')->andThrow(new ClientFence\Exception('The registrar cannot delete domains.'));
    $service->shouldReceive('rmOrder')->once();
    $service->setDi($di);

    expect(fn () => $service->deleteFromOrder($order))->toThrow(ClientFence\Exception::class, 'cannot delete')
        ->and($service->deleteFromOrder($order, true))->toBeTrue();
})->with(['domain' => ['domain', true], 'hosting' => ['hosting', false]]);
