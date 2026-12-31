<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Order\Service as OrderService;
use ClientFence\Mod\Servicedomain\DomainSync;
use ClientFence\Mod\Servicedomain\Service;
use ClientFence\Mod\System\Service as SystemService;

use function Tests\Helpers\container;
use function Tests\Helpers\model;

class ServicedomainServiceSyncProbe extends Service
{
    public function syncWhoisPublic(Model_ServiceDomain $model, Model_ClientOrder $order): void
    {
        $this->syncWhois($model, $order);
    }
}

afterEach(function (): void {
    Mockery::close();
});

test('gets dependency injection container', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toBe($di);
});

test('gets cart product title', function (array $data, string $expected): void {
    $service = new Service();
    $service->setDi(container());
    $product = (new ClientFence\Mod\Product\Entity\Product())->setTitle('Example.com Registration');

    $result = $service->getCartProductTitle($product, $data);

    expect($result)->toBe($expected);
})->with([
    [
        [
            'action' => 'register',
            'register_tld' => '.com',
            'register_sld' => 'example',
        ],
        'Domain example.com registration',
    ],
    [
        [
            'action' => 'transfer',
            'transfer_tld' => '.com',
            'transfer_sld' => 'example',
        ],
        'Domain example.com transfer',
    ],
    [
        [],
        'Example.com Registration',
    ],
]);

test('throws exception for invalid order data action', function (): void {
    $service = new Service();
    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')
        ->atLeast()->once();

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $data = [
        'action' => 'NonExistingAction',
    ];

    expect(fn () => $service->validateOrderData($data))
        ->toThrow(ClientFence\Exception::class);
});

test('cart domain products refuse own domains while hosting accepts them', function (): void {
    $domainService = new Service();
    $hostingService = new ClientFence\Mod\Servicehosting\Service();
    $productService = new ClientFence\Mod\Product\Service();
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): object => $domainService);
    $validator = Mockery::mock(ClientFence\Validate::class)->shouldIgnoreMissing();
    $validator->shouldReceive('isSldValid')->andReturn(true);
    $validator->shouldReceive('isTldValid')->andReturn(true);
    $di['validator'] = $validator;
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $di['db']->shouldReceive('getExistingModelById')->with('ServiceHostingServer', 1, Mockery::any())->andReturn($server);
    $domainService->setDi($di);
    $hostingService->setDi($di);
    $productService->setDi($di);

    $domainProduct = (new ClientFence\Mod\Product\Entity\Product())->setType('domain');
    $domainConfig = ['action' => 'owndomain', 'owndomain_sld' => 'example', 'owndomain_tld' => '.com'];

    expect(fn () => $productService->prepareCartProductConfig($domainProduct, $domainConfig))
        ->toThrow(ClientFence\InformationException::class, 'Domain products must be registered or transferred.');

    $hostingProduct = (new ClientFence\Mod\Product\Entity\Product())
        ->setType('hosting')->setConfig('{"server_id":1,"hosting_plan_id":2}');
    $hostingConfig = ['domain' => $domainConfig];

    expect($hostingService->getDomainProductFromConfig($hostingProduct, $hostingConfig))->toBeFalse()
        ->and($hostingConfig['sld'])->toBe('example')
        ->and($hostingConfig['tld'])->toBe('.com');
});

test('throws exception for transfer order data with invalid tld', function (array $data, array $isSldValidArr, array $tldFindOneByTldArr, array $canBeTransferred): void {
    $service = new Service();
    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->{$isSldValidArr['called']}()
        ->andReturn($isSldValidArr['returns']);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')
        ->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->{$tldFindOneByTldArr['called']}()
        ->andReturn($tldFindOneByTldArr['returns']);
    $serviceMock->shouldReceive('canBeTransferred')
        ->{$canBeTransferred['called']}()
        ->andReturn($canBeTransferred['returns']);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->validateOrderData($data))
        ->toThrow(ClientFence\Exception::class);
})->with(function () {
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = '.com';
    $tldModel->active = true;

    return [
        [
            [
                'action' => 'transfer',
                'transfer_sld' => 'example',
                'transfer_tld' => '.com',
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => null],
            ['called' => 'never', 'returns' => true],
        ],
        [
            [
                'action' => 'transfer',
                'transfer_sld' => 'example',
                'transfer_tld' => '.com',
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => $tldModel],
            ['called' => 'atLeast', 'returns' => false],
        ],
    ];
});

test('throws exception when a tld requires a transfer code and none is provided', function (?string $transferCode): void {
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = '.com';
    $tldModel->active = true;
    $tldModel->require_transfer_code = true;

    $data = [
        'action' => 'transfer',
        'transfer_sld' => 'example',
        'transfer_tld' => '.com',
    ];
    if ($transferCode !== null) {
        $data['transfer_code'] = $transferCode;
    }

    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')->atLeast()->once()->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->atLeast()->once()->andReturn($tldModel);
    $serviceMock->shouldReceive('canBeTransferred')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->validateOrderData($data))
        ->toThrow(ClientFence\InformationException::class, 'A transfer code (EPP/auth code) is required to transfer example.com');
})->with([
    'missing entirely' => [null],
    'blank string' => [''],
    'whitespace only' => ['   '],
]);

test('a standardised .co.uk transfer requires a code even when the saved flag is off', function (): void {
    // Isolate the registrar alias from tests that load the real adapter.
    $script = <<<'PHP'
<?php
require 'src/vendor/autoload.php';
require 'tests/Helpers/Container.php';
require 'tests/Helpers/DummyBean.php';
define('DEBUG', false);
Mockery::mock('alias:ClientFence\Config')->shouldReceive('getProperty')->andReturn(false);
Mockery::mock('alias:Registrar_Adapter_Nominet')->shouldReceive('ukStandardised')->andReturnTrue();

$tld = new Model_Tld();
$tld->loadBean(new Tests\Helpers\DummyBean());
$tld->tld = '.co.uk';
$tld->active = true;
$tld->require_transfer_code = 0;
$service = Mockery::mock(ClientFence\Mod\Servicedomain\Service::class)->makePartial();
$service->shouldReceive('tldFindOneByTld')->with('.co.uk')->andReturn($tld);
$service->shouldReceive('canBeTransferred')->with($tld, 'example')->andReturnTrue();
$service->setDi(Tests\Helpers\container());
$data = ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.co.uk'];
try {
    $service->validateOrderData($data);
} catch (ClientFence\InformationException $e) {
    echo json_encode([$service->tldToApiArray($tld)['require_transfer_code'], $e->getMessage()]);
}
Mockery::close();
PHP;
    $process = new Symfony\Component\Process\PhpProcess($script, dirname(PATH_ROOT));
    $process->mustRun();

    expect(json_decode($process->getOutput(), true))->toBe([true, 'A transfer code (EPP/auth code) is required to transfer example.co.uk']);
});

test('a transfer takes the TLD shortest term', function (?string $periods, ?int $minYears, string $expected): void {
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = '.gr';
    $tldModel->active = true;
    $tldModel->periods = $periods;
    $tldModel->min_years = $minYears;

    $data = ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.gr'];

    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->andReturn($tldModel);
    $serviceMock->shouldReceive('canBeTransferred')->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    $serviceMock->validateOrderData($data);

    expect($data['period'])->toBe($expected);
})->with([
    'period list' => ['4,2,6', 1, '2Y'],
    'minimum years' => [null, 2, '2Y'],
    'any term' => [null, null, '1Y'],
]);

test('accepts a transfer order data when the transfer code requirement is satisfied', function (bool $requireTransferCode, ?string $transferCode): void {
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = '.com';
    $tldModel->active = true;
    $tldModel->require_transfer_code = $requireTransferCode;

    $data = [
        'action' => 'transfer',
        'transfer_sld' => 'example',
        'transfer_tld' => '.com',
    ];
    if ($transferCode !== null) {
        $data['transfer_code'] = $transferCode;
    }

    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')->atLeast()->once()->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->atLeast()->once()->andReturn($tldModel);
    $serviceMock->shouldReceive('canBeTransferred')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    $serviceMock->validateOrderData($data);

    expect($data['period'])->toBe('1Y');
})->with([
    'code required and provided' => [true, 'EPPCODE123'],
    'code not required and omitted' => [false, null],
]);

test('throws exception for register order data with invalid tld', function (array $data, array $isSldValidArr, array $tldFindOneByTldArr, array $isDomainAvailable): void {
    $service = new Service();
    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->{$isSldValidArr['called']}()
        ->andReturn($isSldValidArr['returns']);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')
        ->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->{$tldFindOneByTldArr['called']}()
        ->andReturn($tldFindOneByTldArr['returns']);
    $serviceMock->shouldReceive('isDomainAvailable')
        ->{$isDomainAvailable['called']}()
        ->andReturn($isDomainAvailable['returns']);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->validateOrderData($data))
        ->toThrow(ClientFence\Exception::class);
})->with(function () {
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = '.com';
    $tldModel->min_years = 2;
    $tldModel->active = true;

    return [
        [
            [
                'action' => 'register',
                'register_sld' => 'example',
                'register_years' => 2,
                'register_tld' => '.com',
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => null],
            ['called' => 'never', 'returns' => true],
        ],
        [
            [
                'action' => 'register',
                'register_sld' => 'example',
                'register_years' => $tldModel->min_years - 1,
                'register_tld' => '.com',
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => $tldModel],
            ['called' => 'never', 'returns' => true],
        ],
        [
            [
                'action' => 'register',
                'register_sld' => 'example',
                'register_tld' => '.com',
                'register_years' => 2,
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => $tldModel],
            ['called' => 'atLeast', 'returns' => false],
        ],
    ];
});

test('rejects a registration period outside the tld allowed periods list', function (): void {
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = '.com';
    $tldModel->min_years = 1;
    $tldModel->periods = '1,2,5';
    $tldModel->active = true;

    $data = [
        'action' => 'register',
        'register_sld' => 'example',
        'register_years' => 3,
        'register_tld' => '.com',
    ];

    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')->atLeast()->once()->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->atLeast()->once()->andReturn($tldModel);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->validateOrderData($data))
        ->toThrow(ClientFence\Exception::class);
});

test('rejects a registration longer than ten years, the registries\' ceiling', function (?string $periods): void {
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = '.com';
    $tldModel->min_years = 1;
    $tldModel->periods = $periods;
    $tldModel->active = true;

    $data = ['action' => 'register', 'register_sld' => 'example', 'register_years' => 11, 'register_tld' => '.com'];

    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->andReturn($tldModel);
    $serviceMock->shouldReceive('isDomainAvailable')->never();

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->validateOrderData($data))->toThrow(ClientFence\InformationException::class, 'at most');
})->with(['no periods set' => [null], 'eleven years listed' => ['1,11']]);

test('accepts a registration period within the tld allowed periods list', function (): void {
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = '.com';
    $tldModel->min_years = 1;
    $tldModel->periods = '1,2,10';
    $tldModel->active = true;

    $data = [
        'action' => 'register',
        'register_sld' => 'example',
        'register_years' => 10,
        'register_tld' => '.com',
    ];

    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')->atLeast()->once()->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->atLeast()->once()->andReturn($tldModel);
    $serviceMock->shouldReceive('isDomainAvailable')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    $serviceMock->validateOrderData($data);

    expect($data['period'])->toBe('10Y');
});

test('rejects a crafted order for an inactive tld before contacting the registrar', function (string $action): void {
    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->atLeast()->once();
    $validatorMock->shouldReceive('isSldValid')->once()->andReturnTrue();

    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->tld = '.com';
    $tld->active = false;
    $tld->min_years = 1;

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('tldFindOneByTld')->once()->andReturn($tld);
    $service->shouldReceive('isDomainAvailable')->never();
    $service->shouldReceive('canBeTransferred')->never();

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $data = $action === 'register'
        ? ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com', 'register_years' => 1]
        : ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com'];

    expect(fn () => $service->validateOrderData($data))
        ->toThrow(ClientFence\InformationException::class, 'TLD is not active');
})->with(['register', 'transfer']);

test('creates a transfer service with one year despite client-supplied registration years', function (array $own, ?string $ns5): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld_registrar_id = 1;
    $tldModel->tld = '.com';
    $tldModel->active = true;

    $data = [
        'action' => 'transfer',
        'transfer_sld' => 'example',
        'transfer_tld' => '.com',
        'register_years' => 5,
    ] + $own;

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getConfig')
        ->atLeast()->once()
        ->andReturn($data);

    $nameservers = [
        'nameserver_1' => 'ns1.example.com',
        'nameserver_2' => 'ns2.example.com',
        'nameserver_3' => 'ns3.example.com',
        'nameserver_4' => 'ns4.example.com',
        'nameserver_5' => 'ns5.example.com',
    ];
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getNameservers')
        ->atLeast()->once()
        ->andReturn($nameservers);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn($tldModel);
    $serviceMock->shouldReceive('canBeTransferred')->once()->andReturnTrue();
    $serviceMock->shouldReceive('tldDomainFields')->andReturn([]);

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->first_name = 'first_name';
    $client->last_name = 'last_name';
    $client->email = 'email';
    $client->company = 'company';
    $client->address_1 = 'address_1';
    $client->address_2 = 'address_2';
    $client->country = 'country';
    $client->city = 'city';
    $client->state = 'state';
    $client->postcode = 'postcode';
    $client->phone_cc = 'phone_cc';
    $client->phone = 'phone';

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturn($client);
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($serviceDomainModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $di['mod_service'] = $di->protect(function ($name) use ($orderServiceMock, $systemServiceMock) {
        if ($name == 'order') {
            return $orderServiceMock;
        }

        return $systemServiceMock;
    });
    $di['db'] = $dbMock;

    $serviceMock->setDi($di);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->client_id = 1;

    $result = $serviceMock->action_create($order);
    expect($result)->toBeInstanceOf(Model_ServiceDomain::class)
        ->and($result->period)->toBe(1)
        ->and($result->ns5)->toBe($ns5);
})->with([
    'portal nameservers' => [[], 'ns5.example.com'],
    // An order with its own four nameservers (placed before the fifth existed) does not get the portal's fifth.
    'own nameservers' => [['ns1' => 'a.test', 'ns2' => 'b.test', 'ns3' => 'c.test', 'ns4' => 'd.test'], null],
]);

test('a domain ordered with hosting uses the nameservers shared by its hosting servers, not those of a mail server', function (?bool $shared, string $manager = 'Enhance'): void {
    $own = $shared !== false && $manager !== 'Post';
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld_registrar_id = 1;
    $tldModel->tld = '.com';
    $tldModel->active = true;

    $data = [
        'action' => 'transfer',
        'transfer_sld' => 'example',
        'transfer_tld' => '.com',
        'register_years' => 5,
    ];

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getConfig')
        ->atLeast()->once()
        ->andReturn($data);

    $systemServiceMock = Mockery::mock(SystemService::class);
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $nameservers = ['ns1' => 'ns1.server-a.test', 'ns2' => 'ns2.server-a.test', 'ns3' => null, 'ns4' => 'ns4.server-a.test', 'ns5' => 'ns5.server-a.test'];
    $dbalMock->allows('fetchOne')->with(Mockery::pattern('/FROM extension_meta/'), [1])->andReturn(false);
    $dbalMock->shouldReceive('fetchAssociative')->once()
        ->with(Mockery::pattern('/FROM client_order o/'), ['c9_1', 1, 7])
        ->andReturn(['config' => $shared === null ? '{"server_id":"4"}' : '{"server_id":"4","server_group_id":3}', 'service_hosting_server_id' => null]);
    if ($shared === null) {
        $dbalMock->shouldReceive('fetchAssociative')->once()
            ->with(Mockery::pattern('/ns4, ns5 FROM service_hosting_server/'), [4])
            ->andReturn($nameservers);
    } else {
        $dbalMock->expects('fetchOne')->with(Mockery::pattern('/FROM service_hosting_server_group/'), [3])->andReturn('[4,5]');
        $dbalMock->expects('fetchAllAssociative')->with(Mockery::pattern('/ns4, ns5 FROM service_hosting_server /'), [[4, 5]], [Doctrine\DBAL\ArrayParameterType::INTEGER])
            ->andReturn([$nameservers, ['ns1' => ' NS1.server-a.test ', 'ns2' => 'ns2.server-a.test', 'ns3' => '', 'ns4' => 'NS4.server-a.test', 'ns5' => $shared ? 'NS5.server-a.test' : 'ns5.server-b.test']]);
    }
    $dbalMock->allows('fetchOne')->with(Mockery::pattern('/SELECT manager FROM service_hosting_server/'), [4])->andReturn($manager);
    if (!$own) {
        $systemServiceMock->expects('getNameservers')->andReturn(['nameserver_1' => 'ns1.default.test', 'nameserver_2' => 'ns2.default.test', 'nameserver_3' => '', 'nameserver_4' => '', 'nameserver_5' => 'ns5.default.test']);
    } else {
        $systemServiceMock->shouldNotReceive('getNameservers');
    }

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn($tldModel);
    $serviceMock->shouldReceive('canBeTransferred')->once()->andReturnTrue();
    $serviceMock->shouldReceive('tldDomainFields')->andReturn([]);

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->first_name = 'first_name';
    $client->last_name = 'last_name';
    $client->email = 'email';
    $client->company = 'company';
    $client->address_1 = 'address_1';
    $client->address_2 = 'address_2';
    $client->country = 'country';
    $client->city = 'city';
    $client->state = 'state';
    $client->postcode = 'postcode';
    $client->phone_cc = 'phone_cc';
    $client->phone = 'phone';

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->andReturn($client);
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($serviceDomainModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $di['mod_service'] = $di->protect(function ($name) use ($orderServiceMock, $systemServiceMock) {
        if ($name == 'order') {
            return $orderServiceMock;
        }

        return $systemServiceMock;
    });
    $di['db'] = $dbMock;
    $di['dbal'] = $dbalMock;
    $di['events_manager'] = Mockery::mock(ClientFence\EventManager::class);
    $di['events_manager']->allows('fire')->andReturn(['post' => ['label' => 'Post', 'manager' => 'Post', 'class' => 'Server_Manager_Post', 'features' => ['email', 'dns']]]);

    $serviceMock->setDi($di);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->client_id = 1;
    $order->id = 7;
    $order->group_id = 'c9_1';

    $result = $serviceMock->action_create($order);
    expect([$result->ns1, $result->ns2, $result->ns3, $result->ns4, $result->ns5])->toBe($own
        ? ['ns1.server-a.test', 'ns2.server-a.test', '', 'ns4.server-a.test', 'ns5.server-a.test']
        : ['ns1.default.test', 'ns2.default.test', '', '', 'ns5.default.test']);
})->with(['single server' => [null], 'group with different nameservers' => [false], 'group with matching nameservers' => [true], 'mail server' => [null, 'Post'], 'group of mail servers' => [true, 'Post']]);

test('throws exception when creating action with missing nameservers', function (): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld_registrar_id = 1;

    $data = [
        'action' => 'register',
        'register_sld' => 'example',
        'register_tld' => '.com',
        'register_years' => 2,
    ];

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getConfig')
        ->atLeast()->once()
        ->andReturn($data);

    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getNameservers')
        ->atLeast()->once()
        ->andReturn([]);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('validateOrderData')
        ->atLeast()->once();

    $di = container();
    $di['mod_service'] = $di->protect(function ($name) use ($orderServiceMock, $systemServiceMock) {
        if ($name == 'order') {
            return $orderServiceMock;
        }

        return $systemServiceMock;
    });
    $serviceMock->setDi($di);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->client_id = 1;

    expect(fn () => $serviceMock->action_create($order))
        ->toThrow(ClientFence\Exception::class);
});

test('activates action', function (string $action, string $registerDomainCalled, string $transferDomainCalled): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld_registrar_id = 1;

    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $domainModel->tld_registrar_id = 1;
    $domainModel->action = $action;

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn($domainModel);
    $orderServiceMock->shouldReceive('getConfig')->andReturn([]);

    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('registerDomain')
        ->{$registerDomainCalled}()->andReturn(true);
    $registrarAdapterMock->shouldReceive('transferDomain')
        ->{$transferDomainCalled}()->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);
    $serviceMock->shouldReceive('syncWhois')
        ->atLeast()->once()
        ->andReturn(null);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);
    $dbMock->shouldReceive('getExistingModelById')->andReturn(model(Model_Client::class));

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $di['db'] = $dbMock;
    $serviceMock->setDi($di);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->client_id = 1;
    $result = $serviceMock->action_activate($order);
    expect($result)->toBeInstanceOf(Model_ServiceDomain::class);
})->with([
    ['register', 'atLeast', 'never'],
    ['transfer', 'never', 'atLeast'],
]);

test('rejected domain activation keeps its registrar action for retry', function (string $action): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $domainModel->action = $action;
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrderService')->once()->with($order)->andReturn($domainModel);
    $orderService->shouldReceive('getConfig')->andReturn([]);
    $domain = new Registrar_Domain();
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive($action . 'Domain')->once()->with($domain)->andReturn(false);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->once()->with($domainModel)->andReturn([$domain, $adapter]);
    $service->shouldNotReceive('syncWhois');

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): OrderService => $orderService);
    $di['db']->shouldReceive('getExistingModelById')->andReturn(model(Model_Client::class));
    $di['db']->shouldNotReceive('store');
    $service->setDi($di);

    expect(fn () => $service->action_activate($order))->toThrow(Registrar_Exception::class)
        ->and($domainModel->action)->toBe($action);
})->with(['register', 'transfer']);

test('a registration retry sends the corrected client profile to the registrar', function (): void {
    $order = model(Model_ClientOrder::class, ['status' => Model_ClientOrder::STATUS_FAILED_SETUP]);
    $domain = model(Model_ServiceDomain::class, ['client_id' => 1, 'tld_registrar_id' => 2, 'action' => 'register', 'contact_state' => 'Haryana']);
    $client = model(Model_Client::class, ['state' => 'Haryana']);
    $registrar = model(Model_TldRegistrar::class);
    $orders = Mockery::mock(OrderService::class)->makePartial();
    $orders->shouldReceive('getOrderService')->with($order)->andReturn($domain);
    $orders->shouldReceive('getServiceOrder')->with($domain)->andReturn($order);
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('registerDomain')->once()
        ->with(Mockery::on(fn (Registrar_Domain $request): bool => $request->getContactRegistrar()->getState() === 'Haryana'))
        ->andThrow(new Registrar_Exception('Invalid contact data'));
    $adapter->shouldReceive('registerDomain')->once()
        ->with(Mockery::on(fn (Registrar_Domain $request): bool => $request->getContactRegistrar()->getState() === 'HR'))
        ->andReturn(true);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('registrarGetRegistrarAdapter')->with($registrar, $order)->andReturn($adapter);
    $service->shouldReceive('syncWhois')->once();
    $di = container();
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'order' ? $orders : $services($name));
    $di['db']->shouldReceive('getExistingModelById')->with('Client', 1, 'Client not found')->andReturn($client);
    $di['db']->shouldReceive('load')->with('Client', 1)->andReturn($client);
    $di['db']->shouldReceive('load')->with('TldRegistrar', 2)->andReturn($registrar);
    $di['db']->shouldReceive('store')->once()->with($domain);
    $service->setDi($di);

    expect(fn () => $service->action_activate($order))->toThrow(Registrar_Exception::class, 'Invalid contact data');
    $client->state = 'HR';

    expect($service->action_activate($order))->toBe($domain)
        ->and($domain->contact_state)->toBe('HR');
});

test('throws exception when activating without order service', function (): void {
    $service = new Service();
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $service->setDi($di);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->client_id = 1;

    expect(fn () => $service->action_activate($order))
        ->toThrow(ClientFence\Exception::class);
});

test('renewal retries recognize an advanced registrar expiry after a lost reply', function (bool $lostReply): void {
    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $metaOrder = Tests\Helpers\createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 7]);
    $expiry = strtotime('2030-06-15 00:00:00');
    $storedMeta = null;
    $repository = Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class);
    $repository->shouldReceive('findOneByOrderIdAndName')->times($lostReply ? 4 : 3)
        ->with(7, 'domain_renewal_expiry')
        ->andReturnUsing(function () use (&$storedMeta) {
            return $storedMeta;
        });
    $repository->shouldReceive('findOneByOrderIdAndName')->once()->with(7, 'domain_renewal_from')->andReturnNull();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getReference')->times($lostReply ? 2 : 1)
        ->with(ClientFence\Mod\Order\Entity\Order::class, 7)->andReturn($metaOrder);
    $em->shouldReceive('persist')->times(3)->andReturnUsing(function ($entity) use (&$storedMeta): void {
        $storedMeta = $entity->getName() === 'domain_renewal_expiry' ? $entity : $storedMeta;
    });
    $em->shouldReceive('flush')->twice();
    $orderService = Mockery::mock(OrderService::class)->makePartial();
    $orderService->shouldReceive('getOrderService')->andReturn($domainModel);
    $orderService->shouldReceive('getOrderMetaRepository')->andReturn($repository);

    $domain = new Registrar_Domain();
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')->times($lostReply ? 2 : 1)->with($domain)
        ->andReturnUsing(function () use (&$expiry): Registrar_Domain {
            return (new Registrar_Domain())->setExpirationTime($expiry);
        });
    $adapter->shouldReceive('renewDomain')->once()->with($domain)
        ->andReturnUsing(function () use (&$expiry, $lostReply): bool {
            $expiry = strtotime('2031-06-15 00:00:00');
            if ($lostReply) {
                throw new RuntimeException('Renewal reply timed out');
            }

            return true;
        });
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->andReturn([$domain, $adapter]);
    $service->shouldReceive('syncWhois')->once()->with($domainModel, $order);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): OrderService => $orderService);
    $orderService->setDi($di);
    $service->setDi($di);

    if ($lostReply) {
        expect(fn () => $service->action_renew($order))->toThrow(RuntimeException::class, 'Renewal reply timed out');
        expect($storedMeta->getValue())->toBe(date('Y-m-d H:i:s', strtotime('2030-06-15 00:00:00')) . '|');
    }
    expect($service->action_renew($order))->toBeTrue()
        ->and($storedMeta->getValue())->toBeNull();
})->with(['normal renewal' => [false], 'lost reply and retry' => [true]]);

test('failed renewal attempts retain the saved expiry mark', function (bool $lookupFails): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $order->expires_at = '2030-06-15 00:00:00';
    $metaOrder = Tests\Helpers\createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 7]);
    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $saved = '2030-06-15 00:00:00|' . $order->expires_at;
    $mark = new ClientFence\Mod\Order\Entity\OrderMeta();
    $mark->setValue($saved);
    $repository = Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class);
    $repository->shouldReceive('findOneByOrderIdAndName')->once()->with(7, 'domain_renewal_expiry')->andReturn($mark);
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrderService')->once()->with($order)->andReturn($domainModel);
    $orderService->shouldReceive('getOrderMetaRepository')->once()->andReturn($repository);
    $orderService->shouldNotReceive('updateOrderMeta');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getReference')->once()->with(ClientFence\Mod\Order\Entity\Order::class, 7)->andReturn($metaOrder);

    $domain = (new Registrar_Domain())->setExpirationTime(strtotime('2030-06-15 00:00:00'));
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $lookup = $adapter->shouldReceive('getDomainDetails')->once()->with($domain);
    if ($lookupFails) {
        $lookup->andThrow(new RuntimeException('Expiry lookup failed'));
        $adapter->shouldNotReceive('renewDomain');
    } else {
        $lookup->andReturn($domain);
        $adapter->shouldReceive('renewDomain')->once()->with($domain)->andReturn(false);
    }
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->once()->with($domainModel)->andReturn([$domain, $adapter]);
    $service->shouldNotReceive('syncWhois');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): OrderService => $orderService);
    $service->setDi($di);

    expect(fn () => $service->action_renew($order))->toThrow(Registrar_Exception::class)
        ->and($mark->getValue())->toBe($saved);
})->with(['expiry lookup fails' => [true], 'registrar rejects renewal' => [false]]);

test('a renewal mark left by an earlier renewal does not skip the registrar renewal', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $order->expires_at = '2027-06-15 00:00:00';
    $metaOrder = Tests\Helpers\createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 7]);
    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    // Last year's renewal failed and was settled by hand: its mark names last year's order expiry.
    $mark = Mockery::mock(ClientFence\Mod\Order\Entity\OrderMeta::class);
    $mark->shouldReceive('getValue')->andReturn('2026-06-15 00:00:00|2026-06-15 00:00:00');
    $repository = Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class);
    $repository->shouldReceive('findOneByOrderIdAndName')->once()->with(7, 'domain_renewal_expiry')->andReturn($mark);
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrderService')->once()->with($order)->andReturn($domainModel);
    $orderService->shouldReceive('getOrderMetaRepository')->once()->andReturn($repository);
    $orderService->shouldReceive('updateOrderMeta')->once()->with($metaOrder, ['domain_renewal_expiry' => '2027-06-15 00:00:00|2027-06-15 00:00:00'])->andReturn(1);
    $orderService->shouldReceive('updateOrderMeta')->once()->with($metaOrder, ['domain_renewal_expiry' => null, 'domain_renewal_from' => null])->andReturn(1);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getReference')->once()->with(ClientFence\Mod\Order\Entity\Order::class, 7)->andReturn($metaOrder);

    $domain = new Registrar_Domain();
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')->with($domain)->andReturn((new Registrar_Domain())->setExpirationTime(strtotime('2027-06-15 00:00:00')));
    $adapter->shouldReceive('renewDomain')->once()->with($domain)->andReturn(true);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->andReturn([$domain, $adapter]);
    $service->shouldReceive('syncWhois')->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): OrderService => $orderService);
    $service->setDi($di);

    expect($service->action_renew($order))->toBeTrue();
});

test('renewal succeeds when the registrar renews but the WHOIS refresh fails', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $metaOrder = Tests\Helpers\createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 7]);
    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrderService')->once()->with($order)->andReturn($domainModel);
    $repository = Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class);
    $repository->shouldReceive('findOneByOrderIdAndName')->once()->with(7, 'domain_renewal_expiry')->andReturnNull();
    $orderService->shouldReceive('getOrderMetaRepository')->once()->andReturn($repository);
    $orderService->shouldReceive('updateOrderMeta')->once()->with($metaOrder, ['domain_renewal_expiry' => null, 'domain_renewal_from' => null])->andReturn(2);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getReference')->once()->with(ClientFence\Mod\Order\Entity\Order::class, 7)->andReturn($metaOrder);

    $domain = new Registrar_Domain();
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')->once()->with($domain)->ordered()->andReturn(new Registrar_Domain());
    $adapter->shouldReceive('renewDomain')->once()->with($domain)->ordered()->andReturn(true);
    $adapter->shouldReceive('getDomainDetails')->once()->with($domain)->ordered()->andThrow(new RuntimeException('WHOIS refresh failed'));
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->twice()->with($domainModel)->andReturn([$domain, $adapter]);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): OrderService => $orderService);
    $service->setDi($di);

    expect($service->action_renew($order))->toBeTrue();
});

test('throws exception when renewing without order service', function (): void {
    $service = new Service();
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $service->setDi($di);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 1;
    $order->client_id = 1;

    expect(fn (): bool => $service->action_renew($order))
        ->toThrow(ClientFence\Exception::class);
});

test('suspends action', function (): void {
    $service = new Service();
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $result = $service->action_suspend($order);
    expect($result)->toBeTrue();
});

test('unsuspends action', function (): void {
    $service = new Service();
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $result = $service->action_unsuspend($order);
    expect($result)->toBeTrue();
});

test('cancels action', function (): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld_registrar_id = 1;

    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $domainModel->tld_registrar_id = 1;
    $domainModel->action = 'register';

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn($domainModel);

    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('deleteDomain')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $serviceMock->setDi($di);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->client_id = 1;
    $result = $serviceMock->action_cancel($order);

    expect($result)->toBeTrue();
});

test('throws exception when canceling without order service', function (): void {
    $service = new Service();
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $service->setDi($di);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 1;
    $order->client_id = 1;

    expect(fn (): bool => $service->action_cancel($order))
        ->toThrow(ClientFence\Exception::class);
});

// ClientFence: activating again sends nothing to the registrar, so an uncancel is refused, never shown as active.
test('refuses to uncancel a domain', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('action_activate');

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    expect(fn (): bool => $serviceMock->action_uncancel($order))
        ->toThrow(ClientFence\InformationException::class, 'cannot be brought back here');
});

test('deletes action', function (): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld_registrar_id = 1;

    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $domainModel->tld_registrar_id = 1;
    $domainModel->action = 'register';

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn($domainModel);

    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('deleteDomain')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('trash')
        ->atLeast()->once()
        ->andReturn(null);
    $dbMock->shouldReceive('load')->with('TldRegistrar', Mockery::any())->andReturn(model(Model_TldRegistrar::class));

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $di['db'] = $dbMock;
    $serviceMock->setDi($di);

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = Model_ClientOrder::STATUS_ACTIVE;
    $result = $serviceMock->action_delete($order);

    expect($result)->toBeNull();
});

test('a domain without a registrar record is deleted without a call to a registrar', function (): void {
    $domainModel = model(Model_ServiceDomain::class, ['tld_registrar_id' => 9]);
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')->andReturn($domainModel);
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('_getD');
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')->with('TldRegistrar', 9)->andReturnNull();
    $dbMock->shouldReceive('trash')->once()->with($domainModel);
    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $di['db'] = $dbMock;
    $serviceMock->setDi($di);
    $order = model(Model_ClientOrder::class, ['status' => Model_ClientOrder::STATUS_ACTIVE]);

    $serviceMock->action_delete($order);
});

test('a domain action without a registrar record says so instead of a type error', function (): void {
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getServiceOrder')->andReturnNull();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')->with('TldRegistrar', 9)->andReturnNull();
    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $di['db'] = $dbMock;
    $service = new Service();
    $service->setDi($di);
    $domainModel = model(Model_ServiceDomain::class, ['tld_registrar_id' => 9]);

    expect(fn () => (fn () => $this->_getD($domainModel))->call($service))
        ->toThrow(ClientFence\InformationException::class, 'This domain has no registrar.');
});

test('updates nameservers', function (): void {
    $service = new Service();
    $domain = new Registrar_Domain();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('modifyNs')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([$domain, $registrarAdapterMock]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $data = [
        'ns1' => 'ns1.example.com',
        'ns2' => 'ns2.example.com',
        'ns3' => 'ns3.example.com',
        'ns4' => 'ns4.example.com',
        'ns5' => 'ns5.example.com',
    ];

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());
    $result = $serviceMock->updateNameservers($serviceDomainModel, $data);

    expect($result)->toBeTrue()
        ->and([$serviceDomainModel->ns5, $domain->getNs5()])->toBe(['ns5.example.com', 'ns5.example.com'])
        // Staff may clear Nameserver 1 and keep two others (a registrar drops the blank slot).
        ->and($serviceMock->updateNameservers($serviceDomainModel, ['ns1' => '', 'ns2' => 'ns2.example.com', 'ns3' => 'ns3.example.com']))->toBeTrue()
        ->and($serviceMock->updateNameservers($serviceDomainModel, ['ns1' => 'первичный.домен.рф', 'ns2' => 'резервный.домен.рф']))->toBeTrue();
});

test('throws exception when updating nameservers with missing ns1 or ns2', function (array $data): void {
    $service = new Service();
    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());

    expect(fn (): bool => $service->updateNameservers($serviceDomainModel, $data))
        ->toThrow(ClientFence\Exception::class);
})->with([
    [['ns2' => 'ns2.example.com']],
    [['ns1' => 'ns1.example.com']],
    [['ns1' => '', 'ns2' => 'ns2.example.com']],
    [['ns1' => 'ns1.example.com', 'ns2' => ' ', 'ns3' => '']],
    [['ns1' => "\u{00A0}\u{202F}\u{3164}", 'ns2' => 'ns2.example.com']],
]);

test('updates contacts', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('modifyContact')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')
        ->zeroOrMoreTimes();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    $data = [
        'contact' => [
            'first_name' => 'first_name',
            'last_name' => 'last_name',
            'email' => 'email',
            'company' => 'company',
            'address1' => 'address1',
            'address2' => 'address2',
            'country' => 'country',
            'city' => 'city',
            'state' => 'state',
            'postcode' => 'postcode',
            'phone_cc' => 'phone_cc',
            'phone' => 'phone',
        ],
    ];
    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());
    $result = $serviceMock->updateContacts($serviceDomainModel, $data);

    expect($result)->toBeTrue();
});

test('updates contacts without the optional company and address2', function (): void {
    $adapter = Mockery::mock('Registrar_Adapter_Custom');
    $adapter->shouldReceive('modifyContact')->once();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')->andReturn([new Registrar_Domain(), $adapter]);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->once()->andReturn(1);
    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $contact = array_fill_keys(['first_name', 'last_name', 'email', 'address1', 'country', 'city', 'state', 'postcode', 'phone_cc', 'phone'], 'x');
    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->contact_company = 'Old Ltd';

    set_error_handler(static function (int $number, string $message): never {
        throw new ErrorException($message, 0, $number);
    }, E_WARNING);
    try {
        $result = $serviceMock->updateContacts($model, ['contact' => $contact]);
    } finally {
        restore_error_handler();
    }

    expect($result)->toBeTrue()
        ->and($model->contact_company)->toBeNull()
        ->and($model->contact_address2)->toBeNull();
});

test('gets transfer code', function (): void {
    $service = new Service();
    $epp = 'EPPCODE';

    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('getEpp')
        ->atLeast()->once()
        ->andReturn($epp);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());
    $result = $serviceMock->getTransferCode($serviceDomainModel);

    expect($result)->toBeString();
    expect($result)->toBe($epp);
});

test('returns the transfer code result in the requested format', function (string $epp, bool $details, string|array $expected): void {
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('getEpp')
        ->once()
        ->andReturn($epp);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());

    expect($serviceMock->getTransferCode($serviceDomainModel, $details))->toBe($expected);
})->with([
    'emailed message' => [Registrar_AdapterAbstract::EPP_EMAILED, false, 'The registrar has emailed the transfer code to the domain contact.'],
    'emailed details' => [Registrar_AdapterAbstract::EPP_EMAILED, true, ['code' => '', 'emailed' => true]],
    'transfer code details' => ['EPPCODE', true, ['code' => 'EPPCODE', 'emailed' => false]],
]);

test('throws when the registrar returns an empty transfer code', function (): void {
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('getEpp')
        ->once()
        ->andReturn('');

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());

    expect(fn () => $serviceMock->getTransferCode($serviceDomainModel))
        ->toThrow(Registrar_Exception::class, 'The transfer code could not be retrieved automatically. Please contact support to receive it.');
});

test('locks domain', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('lock')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());
    $result = $serviceMock->lock($serviceDomainModel);

    expect($result)->toBeTrue();
});

test('unlocks domain', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('unlock')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());
    $result = $serviceMock->unlock($serviceDomainModel);

    expect($result)->toBeTrue();
});

test('enables privacy protection', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('enablePrivacyProtection')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());
    $result = $serviceMock->enablePrivacyProtection($serviceDomainModel);

    expect($result)->toBeTrue();
});

test('disables privacy protection', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('disablePrivacyProtection')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());
    $result = $serviceMock->disablePrivacyProtection($serviceDomainModel);

    expect($result)->toBeTrue();
});

test('checks if domain can be transferred', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('isDomaincanBeTransferred')
        ->atLeast()->once()
        ->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('registrarValidateConfiguration')->once();
    $serviceMock->shouldReceive('registrarGetRegistrarAdapter')
        ->once()
        ->andReturn($registrarAdapterMock);

    $tldRegistrar = new Model_TldRegistrar();
    $tldRegistrar->loadBean(new Tests\Helpers\DummyBean());
    $tldRegistrar->tld_registrar_id = 1;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->with('TldRegistrar', 1, 'Registrar not found')
        ->andReturn($tldRegistrar);

    $di = container();
    $di['db'] = $dbMock;
    $serviceMock->setDi($di);

    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->allow_transfer = true;
    $tld->tld = '.com';
    $tld->tld_registrar_id = 1;

    $result = $serviceMock->canBeTransferred($tld, 'example');

    expect($result)->toBeTrue();
});

test('throws exception when checking transfer with empty sld', function (): void {
    $service = new Service();
    expect(fn () => $service->canBeTransferred(new Model_Tld(), ''))
        ->toThrow(ClientFence\Exception::class);
});

test('throws exception when checking transfer not allowed', function (): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->allow_transfer = false;

    expect(fn () => $service->canBeTransferred($tldModel, 'example'))
        ->toThrow(ClientFence\Exception::class);
});

test('checks if domain is available', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('isDomainAvailable')
        ->atLeast()->once()
        ->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('registrarValidateConfiguration')->once();
    $serviceMock->shouldReceive('registrarGetRegistrarAdapter')
        ->once()
        ->andReturn($registrarAdapterMock);

    $tldRegistrar = new Model_TldRegistrar();
    $tldRegistrar->loadBean(new Tests\Helpers\DummyBean());
    $tldRegistrar->tld_registrar_id = 1;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->atLeast()->once()
        ->with('TldRegistrar', 1, 'Registrar not found')
        ->andReturn($tldRegistrar);

    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['db'] = $dbMock;
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->allow_register = true;
    $tld->tld = '.com';
    $tld->tld_registrar_id = 1;

    $result = $serviceMock->isDomainAvailable($tld, 'example');

    expect($result)->toBeTrue();
});

test('a name that waits at the registrar is not sold again', function (string $method, string $action, string $status, bool $asks): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE service_domain (id INTEGER, sld TEXT, tld TEXT, action TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER, service_id INTEGER, service_type TEXT, status TEXT)');
    $db->insert('service_domain', ['id' => 5, 'sld' => 'example', 'tld' => '.it', 'action' => $action]);
    $db->insert('client_order', ['id' => 9, 'service_id' => 5, 'service_type' => 'domain', 'status' => $status]);

    $adapter = Mockery::mock('Registrar_Adapter_Custom');
    $adapter->shouldReceive($method === 'isDomainAvailable' ? $method : 'isDomaincanBeTransferred')->times($asks ? 1 : 0)->andReturn(true);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->allows('registrarValidateConfiguration');
    $service->allows('registrarGetRegistrarAdapter')->andReturn($adapter);
    $di = container();
    $di['dbal'] = $db;
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->allows('getExistingModelById')->andReturn(new Model_TldRegistrar());
    $di['validator'] = Mockery::mock(ClientFence\Validate::class);
    $di['validator']->allows('isSldValid')->andReturn(true);
    $service->setDi($di);
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->allow_register = $tld->allow_transfer = true;
    $tld->tld = '.it';

    expect($service->$method($tld, 'example'))->toBe($asks);
})->with([
    'registration waits' => ['isDomainAvailable', DomainSync::PENDING, 'active', false],
    'transfer waits' => ['canBeTransferred', DomainSync::PENDING, 'active', false],
    'the waiting order was canceled' => ['isDomainAvailable', DomainSync::PENDING, 'canceled', true],
    'nothing waits' => ['isDomainAvailable', 'register', 'active', true],
]);

test('throws exception when checking availability with empty sld', function (): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());

    expect(fn () => $service->isDomainAvailable($tldModel, ''))
        ->toThrow(ClientFence\Exception::class);
});

test('throws exception when checking availability with invalid sld', function (): void {
    $service = new Service();
    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(false);

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());

    expect(fn () => $service->isDomainAvailable($tldModel, 'example'))
        ->toThrow(ClientFence\Exception::class);
});

test('throws exception when checking availability not allowed to register', function (): void {
    $service = new Service();
    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $model = new Model_Tld();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->allow_register = false;

    expect(fn () => $service->isDomainAvailable($model, 'example'))
        ->toThrow(ClientFence\Exception::class);
});

test('syncs expiration date from the registrar', function (): void {
    $whois = new Registrar_Domain();
    $whois->setExpirationTime((new DateTime('2030-06-15 00:00:00', new DateTimeZone('UTC')))->getTimestamp());

    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')
        ->once()
        ->andReturn($whois);

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')
        ->once()
        ->andReturn([new Registrar_Domain(), $adapter]);

    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('store')->once()->with($model);

    $di = container();
    $di['db'] = $db;
    $service->setDi($di);

    $service->syncExpirationDate($model);

    expect($model->expires_at)->toBe('2030-06-15 00:00:00');
});

test('preserves the existing expiration date when the registrar has none', function (): void {
    $whois = new Registrar_Domain();

    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')
        ->once()
        ->andReturn($whois);

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')
        ->once()
        ->andReturn([new Registrar_Domain(), $adapter]);

    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->expires_at = '2030-06-15 00:00:00';

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('store')->once()->with($model);

    $di = container();
    $di['db'] = $db;
    $service->setDi($di);

    $service->syncExpirationDate($model);

    expect($model->expires_at)->toBe('2030-06-15 00:00:00');
});

test('expiry sync saves registrar fields and the refresh notice while keeping the stored contact if the email is blank', function (string $email, string $expectedName, string $expectedEmail, bool $contactRefreshFailed, ?string $expectedNotice): void {
    $model = model(Model_ServiceDomain::class, ['contact_first_name' => 'Stored', 'contact_email' => 'stored@example.com']);
    $order = model(Model_ClientOrder::class, ['config' => json_encode([
        'domain_fields' => ['registrant_name' => 'Old name', 'eligibility_type' => 'Company'],
    ])]);
    $originalConfig = $order->config;
    $contact = (new Registrar_Domain_Contact())->setFirstName('Registrar')->setEmail($email);
    $whois = (new Registrar_Domain())->setContactRegistrar($contact)->setContactRefreshFailed($contactRefreshFailed)
        ->setFields(['registrant_name' => 'New name', 'registrant_id' => '123456789']);
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')->twice()->andReturn($whois);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->twice()->andReturn([new Registrar_Domain(), $adapter]);

    $orderService = Mockery::mock(OrderService::class)->makePartial();
    $orderService->shouldReceive('getServiceOrder')->once()->with($model)->andReturn($order);
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('store')->once()->with($model)->ordered();
    $db->shouldReceive('store')->once()->with($order)->ordered();
    $db->shouldReceive('store')->once()->with($model)->ordered();
    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service->setDi($di);

    $service->syncExpirationDate($model);
    expect([$model->contact_first_name, $model->contact_email, $order->config])->toBe(['Stored', 'stored@example.com', $originalConfig]);

    $model->sync_error = 'Previous sync error';
    $service->syncExpirationDate($model, true);
    expect($model->contact_first_name)->toBe($expectedName)
        ->and($model->contact_email)->toBe($expectedEmail)
        ->and($model->sync_error)->toBe($expectedNotice)
        ->and($orderService->getConfig($order)['domain_fields'])->toBe([
            'registrant_name' => 'New name', 'eligibility_type' => 'Company', 'registrant_id' => '123456789',
        ]);
})->with([
    'registrar email' => ['registrar@example.com', 'Registrar', 'registrar@example.com', false, null],
    'blank registrar email' => ['', 'Stored', 'stored@example.com', true, 'Contacts could not be refreshed from the registrar; the last known contact was kept.'],
    'failed lookup with nonempty fallback email' => ['fallback@example.com', 'Stored', 'stored@example.com', true, 'Contacts could not be refreshed from the registrar; the last known contact was kept.'],
]);

test('domain sync only saves the original request contact if the adapter refreshed it', function (bool $daily, bool $refreshed): void {
    $model = model(Model_ServiceDomain::class, [
        'contact_first_name' => 'Stored', 'contact_email' => 'stored@example.com', 'contact_company' => '',
    ]);
    $order = model(Model_ClientOrder::class, ['config' => '{}']);
    $requestContact = (new Registrar_Domain_Contact())->setFirstName('Stored')->setEmail('stored@example.com')->setCompany('Client profile company');
    $domain = (new Registrar_Domain())->setContactRegistrar($requestContact);
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')->once()->with($domain)->andReturnUsing(function ($domain) use ($refreshed) {
        if ($refreshed) {
            $domain->getContactRegistrar()->setCompany('Registrar company');
        }

        return $domain;
    });
    $service = Mockery::mock(ServicedomainServiceSyncProbe::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->once()->andReturn([$domain, $adapter]);

    $orderService = Mockery::mock(OrderService::class)->makePartial();
    $orderService->shouldReceive('getServiceOrder')->with($model)->andReturn($order);
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('store')->once()->with($model);
    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service->setDi($di);

    if ($daily) {
        $service->syncExpirationDate($model, true);
    } else {
        $service->syncWhoisPublic($model, $order);
    }

    expect($model->contact_company)->toBe($refreshed ? 'Registrar company' : '')->and($model->contact_email)->toBe('stored@example.com');
})->with(['scheduled fallback' => [true, false], 'manual fallback' => [false, false], 'refreshed in place' => [true, true]]);

test('syncWhois replaces stored nameservers with the registrar nameservers', function (): void {
    $domain = new Registrar_Domain();
    foreach (range(1, 5) as $index) {
        $domain->{'setNs' . $index}('ns' . $index . '.stored.example');
    }
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')->once()->with($domain)
        ->andReturnUsing(fn (Registrar_Domain $domain) => $domain
            ->setNs1('ns1.registrar.example')->setNs2('ns2.registrar.example')
            ->setContactRegistrar(new Registrar_Domain_Contact()));
    $service = Mockery::mock(ServicedomainServiceSyncProbe::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->once()->andReturn([$domain, $adapter]);

    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());
    foreach (range(1, 5) as $index) {
        $model->{'ns' . $index} = 'ns' . $index . '.stored.example';
    }
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('store')->once()->with($model);
    $di = container();
    $di['db'] = $db;
    $service->setDi($di);

    $service->syncWhoisPublic($model, $order);

    expect([$model->ns1, $model->ns2, $model->ns3, $model->ns4, $model->ns5])
        ->toBe(['ns1.registrar.example', 'ns2.registrar.example', '', '', '']);
});

test('syncWhois merges registrar fields and records contact refresh failures', function (bool $contactRefreshFailed, ?string $syncError): void {
    $model = model(Model_ServiceDomain::class, ['sync_error' => 'Previous sync error']);
    $order = model(Model_ClientOrder::class, ['config' => json_encode([
        'action' => 'register',
        'domain_fields' => ['registrant_name' => 'Old name', 'eligibility_type' => 'Company'],
    ])]);
    $whois = (new Registrar_Domain())->setContactRegistrar(new Registrar_Domain_Contact())
        ->setContactRefreshFailed($contactRefreshFailed)
        ->setFields(['registrant_name' => 'New name', 'registrant_id' => '123456789']);
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')->once()->andReturn($whois);
    $service = Mockery::mock(ServicedomainServiceSyncProbe::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->once()->andReturn([new Registrar_Domain(), $adapter]);

    $orderService = new OrderService();
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('store')->once()->with($order);
    $db->shouldReceive('store')->once()->withArgs(fn ($stored) => $stored === $model && $stored->sync_error === $syncError);
    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service->setDi($di);

    $service->syncWhoisPublic($model, $order);

    expect($orderService->getConfig($order))->toBe([
        'action' => 'register',
        'domain_fields' => ['registrant_name' => 'New name', 'eligibility_type' => 'Company', 'registrant_id' => '123456789'],
    ]);
})->with([
    'contact lookup failed' => [true, 'Contacts could not be refreshed from the registrar; the last known contact was kept.'],
    'contact lookup succeeded' => [false, null],
]);

test('syncWhois stores null dates when registrar dates are unavailable', function (): void {
    $whois = new Registrar_Domain();
    $contact = new Registrar_Domain_Contact();
    $contact->setName('Test User')
        ->setEmail('test@example.com')
        ->setCompany('Example')
        ->setAddress1('Address 1')
        ->setAddress2('Address 2')
        ->setCountry('US')
        ->setCity('City')
        ->setState('State')
        ->setZip('12345')
        ->setTelCc('1')
        ->setTel('5551234567');
    $whois->setContactRegistrar($contact);

    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')
        ->once()
        ->andReturn($whois);

    $service = Mockery::mock(ServicedomainServiceSyncProbe::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')
        ->once()
        ->andReturn([new Registrar_Domain(), $adapter]);

    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('store')
        ->once()
        ->with($model);

    $di = container();
    $di['db'] = $db;
    $service->setDi($di);

    $service->syncWhoisPublic($model, $order);

    expect($model->expires_at)->toBeNull()
        ->and($model->registered_at)->toBeNull()
        ->and($model->synced_at)->not->toBeNull();

    // A registrar without a registration date (Enom) keeps the stored one.
    $model->registered_at = '2024-01-02 10:00:00';
    $service->shouldReceive('_getD')->andReturn([new Registrar_Domain(), $adapter]);
    $adapter->shouldReceive('getDomainDetails')->andReturn($whois);
    $db->shouldReceive('store');
    $service->syncWhoisPublic($model, $order);
    expect($model->registered_at)->toBe('2024-01-02 10:00:00');
});

test('synchronizes domain with registrar', function (): void {
    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getServiceOrder')
        ->once()
        ->with($model)
        ->andReturn($order);

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('syncWhois')
        ->once()
        ->with($model, $order, true);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name): Mockery\MockInterface => $orderServiceMock);
    $service->setDi($di);

    $service->synchronizeDomain($model);
});

test('throws when synchronizing a domain without an order', function (): void {
    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getServiceOrder')
        ->once()
        ->with($model)
        ->andReturn(null);

    $service = new Service();
    $di = container();
    $di['mod_service'] = $di->protect(fn ($name): Mockery\MockInterface => $orderServiceMock);
    $service->setDi($di);

    expect(fn () => $service->synchronizeDomain($model))
        ->toThrow(ClientFence\Exception::class);
});

test('converts to api array', function (?Model_Admin $identity, string $dbLoadCalled): void {
    $service = new Service();
    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $model->sld = 'sld';
    $model->tld = 'tld';
    $model->ns1 = 'ns1.example.com';
    $model->ns2 = 'ns2.example.com';
    $model->ns3 = 'ns3.example.com';
    $model->ns4 = 'ns4.example.com';
    $model->ns5 = 'ns5.example.com';
    $model->period = 'period';
    $model->privacy = 'privacy';
    $model->locked = 'locked';
    $model->registered_at = date('Y-m-d H:i:s');
    $model->expires_at = date('Y-m-d H:i:s');
    $model->synced_at = date('Y-m-d H:i:s');

    $model->contact_first_name = 'first_name';
    $model->contact_last_name = 'last_name';
    $model->contact_email = 'email';
    $model->contact_company = 'company';
    $model->contact_address1 = 'address1';
    $model->contact_address2 = 'address2';
    $model->contact_country = 'country';
    $model->contact_city = 'city';
    $model->contact_state = 'state';
    $model->contact_postcode = 'postcode';
    $model->contact_phone_cc = 'phone_cc';
    $model->contact_phone = 'phone';
    $model->transfer_code = 'EPPCODE';
    $model->tld_registrar_id = 1;

    $tldRegistrar = new Model_TldRegistrar();
    $tldRegistrar->loadBean(new Tests\Helpers\DummyBean());
    $tldRegistrar->name = 'ResellerClub';
    $tldRegistrar->registrar = 'Porkbun';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->{$dbLoadCalled}()
        ->andReturn($tldRegistrar);
    $dbMock->shouldReceive('getAssoc')->andReturn([2 => 'INWX', 1 => 'ResellerClub']);

    // "Use the client's details" off: the client's Contact tab says the form is the owner (registrant) contact.
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $system->shouldReceive('getParamValue')->with(Service::USE_CLIENT_DETAILS, '1')->andReturn('0');
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->config = '{"action":"register"}';
    $orders = Mockery::mock(ClientFence\Mod\Order\Service::class)->makePartial();
    $orders->shouldReceive('getServiceOrder')->with($model)->andReturn($order);
    $di = container();
    $di['db'] = $dbMock;
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name): object => match (strtolower($name)) {
        'system' => $system,
        'order' => $orders,
        default => $services($name),
    });
    $service->setDi($di);

    $result = $service->toApiArray($model, true, $identity);

    expect($result)->toBeArray();
    expect($result['company_contact'])->toBeTrue();
    expect($result['registration'])->toBeTrue();
    // The registrar's unsupported actions drive the disabled buttons.
    expect($result['unsupported_actions'])->toBe(Registrar_Adapter_Porkbun::getUnsupportedActions());
    expect($result)->toHaveKey('domain');
    expect($result)->toHaveKey('sld');
    expect($result)->toHaveKey('tld');
    expect($result)->toHaveKey('ns1');
    expect($result)->toHaveKey('ns2');
    expect($result)->toHaveKey('ns3');
    expect($result)->toHaveKey('ns4');
    expect($result)->toHaveKey('period');
    expect($result)->toHaveKey('privacy');
    expect($result)->toHaveKey('locked');
    expect($result)->toHaveKey('registered_at');
    expect($result)->toHaveKey('expires_at');
    expect($result)->toHaveKey('synced_at');
    expect($result)->toHaveKey('contact');

    $contact = $result['contact'];
    expect($contact)->toBeArray();
    expect($contact)->toHaveKey('first_name');
    expect($contact)->toHaveKey('last_name');
    expect($contact)->toHaveKey('email');
    expect($contact)->toHaveKey('company');
    expect($contact)->toHaveKey('address1');
    expect($contact)->toHaveKey('address2');
    expect($contact)->toHaveKey('country');
    expect($contact)->toHaveKey('city');
    expect($contact)->toHaveKey('state');
    expect($contact)->toHaveKey('postcode');
    expect($contact)->toHaveKey('phone_cc');
    expect($contact)->toHaveKey('phone');

    expect($result['domain'])->toBe($model->sld . $model->tld);
    expect($result['sld'])->toBe($model->sld);
    expect($result['tld'])->toBe($model->tld);
    expect($result['ns1'])->toBe($model->ns1);
    expect($result['ns2'])->toBe($model->ns2);
    expect($result['ns3'])->toBe($model->ns3);
    expect($result['ns4'])->toBe($model->ns4);
    expect($result['ns5'])->toBe($model->ns5);
    expect($result['period'])->toBe($model->period);
    expect($result['privacy'])->toBe($model->privacy);
    expect($result['locked'])->toBe($model->locked);
    expect($result['registered_at'])->toBe($model->registered_at);
    expect($result['expires_at'])->toBe($model->expires_at);
    expect($result['synced_at'])->toBe($model->synced_at);

    expect($contact['first_name'])->toBe($model->contact_first_name);
    expect($contact['last_name'])->toBe($model->contact_last_name);
    expect($contact['email'])->toBe($model->contact_email);
    expect($contact['company'])->toBe($model->contact_company);
    expect($contact['address1'])->toBe($model->contact_address1);
    expect($contact['address2'])->toBe($model->contact_address2);
    expect($contact['country'])->toBe($model->contact_country);
    expect($contact['city'])->toBe($model->contact_city);
    expect($contact['state'])->toBe($model->contact_state);
    expect($contact['postcode'])->toBe($model->contact_postcode);
    expect($contact['phone_cc'])->toBe($model->contact_phone_cc);
    expect($contact['phone'])->toBe($model->contact_phone);

    if ($identity instanceof Model_Admin) {
        expect($result)->toHaveKey('transfer_code');
        expect($result)->toHaveKey('registrar');
        expect($result['transfer_code'])->toBe($model->transfer_code);
        expect($result['registrar'])->toBe($tldRegistrar->name);
        expect($result['registrars'])->toBe([2 => 'INWX', 1 => 'ResellerClub']);
    } else {
        expect($result)->not->toHaveKey('registrars');
    }
})->with([
    [function () {
        $model = new Model_Admin();
        $model->loadBean(new Tests\Helpers\DummyBean());

        return $model;
    }, 'atLeast'],
    [null, 'once'],
]);

test('handles on before admin cron run event', function (): void {
    $service = new Service();
    $di = container();
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('batchSyncExpirationDates')
        ->atLeast()->once()
        ->andReturn(true);
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')->with(DomainSync::DAILY, '0')->andReturn('0');
    $di['mod_service'] = $di->protect(fn ($serviceName): Mockery\MockInterface => $serviceName === 'system' ? $systemServiceMock : $serviceMock);

    $boxEventMock = Mockery::mock('ClientFence\Event');
    $boxEventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $result = $service->onBeforeAdminCronRun($boxEventMock);

    expect($result)->toBeTrue();
});

test('batch syncs expiration dates', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('syncExpirationDate')
        ->atLeast()->once();

    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(null);
    $systemServiceMock->shouldReceive('setParamValue')
        ->atLeast()->once();

    $domains = [
        new Model_ServiceDomain(),
        new Model_ServiceDomain(),
        new Model_ServiceDomain(),
        new Model_ServiceDomain(),
    ];
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($domains);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $systemServiceMock);
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $result = $serviceMock->batchSyncExpirationDates();

    expect($result)->toBeTrue();
});

test('advances the last sync marker when a domain sync fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('syncExpirationDate')
        ->once()
        ->andThrow(new Exception('registrar unavailable'));

    $lastSync = null;
    $systemServiceMock = Mockery::mock(SystemService::class);
    // The daily sync (DomainSync.php) is off: the monthly run below.
    $systemServiceMock->shouldReceive('getParamValue')->with(DomainSync::DAILY, '0')->andReturn('0');
    $systemServiceMock->shouldReceive('getParamValue')
        ->twice()
        ->andReturnUsing(static function () use (&$lastSync): ?string {
            return $lastSync;
        });
    $systemServiceMock->shouldReceive('setParamValue')
        ->once()
        ->with('servicedomain_last_sync', Mockery::type('string'))
        ->andReturnUsing(static function (string $key, string $value) use (&$lastSync): bool {
            $lastSync = $value;

            return true;
        });

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([new Model_ServiceDomain()]);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $systemServiceMock);
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $firstResult = $serviceMock->batchSyncExpirationDates();
    $secondResult = $serviceMock->batchSyncExpirationDates();

    expect($firstResult)->toBeTrue()
        ->and($secondResult)->toBeFalse();
});

test('returns false when batch sync already run today', function (): void {
    $service = new Service();
    $systemServiceMock = Mockery::mock(SystemService::class);
    // The daily sync (DomainSync.php) is off: the monthly run below.
    $systemServiceMock->shouldReceive('getParamValue')->with(DomainSync::DAILY, '0')->andReturn('0');
    $systemServiceMock->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(date('Y-m-d H:i:s'));
    $systemServiceMock->shouldReceive('setParamValue')
        ->never();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->never()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $systemServiceMock);
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->batchSyncExpirationDates();

    expect($result)->toBeFalse();
});

test('gets tld search query', function (array $data, string $expectedQuery, array $expectedBindings): void {
    $service = new Service();
    $di = container();

    $service->setDi($di);
    [$query, $bindings] = $service->tldGetSearchQuery($data);

    expect($query)->toBe($expectedQuery);
    expect($bindings)->toBeArray();
    expect($bindings)->toBe($expectedBindings);
})->with([
    [
        [],
        'SELECT * FROM tld ORDER BY id ASC',
        [],
    ],
    [
        ['hide_inactive' => true],
        'SELECT * FROM tld WHERE active = 1 ORDER BY id ASC',
        [],
    ],
    [
        ['allow_register' => true],
        'SELECT * FROM tld WHERE allow_register = 1 ORDER BY id ASC',
        [],
    ],
    [
        ['allow_transfer' => true],
        'SELECT * FROM tld WHERE allow_transfer = 1 ORDER BY id ASC',
        [],
    ],
    [
        ['hide_inactive' => true, 'allow_register' => true, 'allow_transfer' => true],
        'SELECT * FROM tld WHERE active = 1 AND allow_register = 1 AND allow_transfer = 1 ORDER BY id ASC',
        [],
    ],
]);

test('finds all active tlds', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->tldFindAllActive();

    expect($result)->toBeArray();
});

test('finds one active tld by id', function (): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->atLeast()->once()
        ->andReturn($tldModel);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->tldFindOneActiveById(1);

    expect($result)->toBeInstanceOf(Model_Tld::class);
});

test('gets tld pairs', function (): void {
    $service = new Service();
    $returns = [
        0 => '.com',
    ];
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAssoc')
        ->atLeast()->once()
        ->andReturn($returns);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->tldGetPairs();

    expect($result)->toBeArray();
    expect($result)->toBe($returns);
});

test('checks if tld is already registered', function (): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->atLeast()->once()
        ->andReturn($tldModel);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->tldAlreadyRegistered('.com');

    expect($result)->toBeTrue();
});

test('checks if tld is not registered', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->tldAlreadyRegistered('.com');

    expect($result)->toBeFalse();
});

test('removes tld', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('trash')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Model_Tld();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 1;

    $result = $service->tldRm($model);

    expect($result)->toBeTrue();
});

test('converts tld to api array', function (): void {
    $service = new Service();
    $tldRegistrar = new Model_TldRegistrar();
    $tldRegistrar->loadBean(new Tests\Helpers\DummyBean());
    $tldRegistrar->name = 'ResellerClub';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($tldRegistrar);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $model = new Model_Tld();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->tld = '.com';
    $model->price_registration = 1;
    $model->price_renew = 1;
    $model->price_transfer = 1;
    $model->active = 1;
    $model->allow_register = 1;
    $model->allow_transfer = 1;
    $model->require_transfer_code = 1;
    $model->min_years = 2;
    $model->periods = '5,2,2,10';
    $model->tld_registrar_id = 1;

    $result = $service->tldToApiArray($model, new Model_Admin());
    expect($result)->toBeArray();

    expect($result)->toHaveKey('tld');
    expect($result)->toHaveKey('price_registration');
    expect($result)->toHaveKey('price_renew');
    expect($result)->toHaveKey('price_transfer');
    expect($result)->toHaveKey('active');
    expect($result)->toHaveKey('allow_register');
    expect($result)->toHaveKey('allow_transfer');
    expect($result)->toHaveKey('require_transfer_code');
    expect($result)->toHaveKey('min_years');
    expect($result)->toHaveKey('periods');
    expect($result)->toHaveKey('registrar');

    $registrar = $result['registrar'];
    expect($registrar)->toBeArray();
    expect($registrar)->toHaveKey('id');
    expect($registrar)->toHaveKey('title');

    expect($result['tld'])->toBe($model->tld);
    expect($result['price_registration'])->toBe($model->price_registration);
    expect($result['price_renew'])->toBe($model->price_renew);
    expect($result['price_transfer'])->toBe($model->price_transfer);
    expect($result['active'])->toBe($model->active);
    expect($result['allow_register'])->toBe($model->allow_register);
    expect($result['allow_transfer'])->toBe($model->allow_transfer);
    expect($result['require_transfer_code'])->toBe((bool) $model->require_transfer_code);
    expect($result['min_years'])->toBe($model->min_years);
    expect($result['periods'])->toBe([2, 5, 10]);

    expect($registrar['id'])->toBe($model->tld_registrar_id);
    expect($registrar['title'])->toBe($tldRegistrar->name);
});

test('finds one tld by tld', function (): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = 'com';
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->once()
        ->with('Tld', 'tld = ? ORDER by id ASC', ['.com'])
        ->andReturn(null);
    $dbMock->shouldReceive('findOne')
        ->once()
        ->with('Tld', 'tld = ? ORDER by id ASC', ['com'])
        ->andReturn($tldModel);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->tldFindOneByTld(' COM. ');

    expect($result)->toBeInstanceOf(Model_Tld::class);
    expect($result->tld)->toBe('.com');
});

test('finds a non-canonical legacy tld as a compatibility fallback', function (): void {
    $service = new Service();
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = ' .COM. ';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')->twice()->andReturnNull();
    $dbMock->shouldReceive('findOne')
        ->once()
        ->with(
            'Tld',
            "LOWER(TRIM(TRAILING '.' FROM TRIM(tld))) IN (?, ?) ORDER by id ASC",
            ['.com', 'com'],
        )
        ->andReturn($tldModel);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->tldFindOneByTld('.com');

    expect($result)->toBe($tldModel);
    expect($result->tld)->toBe('.com');
});

test('normalizes tlds', function (string $input, string $expected): void {
    $service = new Service();

    expect($service->normalizeTld($input))->toBe($expected);
})->with([
    'leading dot' => ['.com', '.com'],
    'missing leading dot' => ['com', '.com'],
    'case and whitespace' => [' .COM.UA. ', '.com.ua'],
    'internationalized tld' => ['.рф', '.xn--p1ai'],
]);

test('keeps a malformed legacy tld accessible when finding it by id', function (): void {
    $service = new Service();
    $model = new Model_Tld();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->tld = 'not a valid tld';

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')->once()->andReturn($model);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect($service->tldFindOneById(1))->toBe($model);
    expect($model->tld)->toBe('not a valid tld');
});

test('rejects invalid tlds', function (string $input): void {
    $service = new Service();

    expect(fn (): string => $service->normalizeTld($input))
        ->toThrow(ClientFence\InformationException::class, 'TLD is invalid');
})->with([
    'empty' => '',
    'only dots' => '..',
    'empty label' => '.com..ua',
    'whitespace within label' => '.com ua',
    'leading hyphen' => '.-com',
    'trailing hyphen' => '.com-',
]);

test('gets registrar search query', function (): void {
    $service = new Service();
    [$query, $bindings] = $service->registrarGetSearchQuery([]);

    expect($query)->toBe('SELECT * FROM tld_registrar ORDER BY name ASC');
    expect($bindings)->toBeArray();
    expect($bindings)->toBe([]);
});

test('gets available registrars', function (): void {
    $service = new Service();
    $registrars = [
        'Resellerclub' => 'Reseller Club',
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAssoc')
        ->atLeast()->once()
        ->with('SELECT registrar, MIN(name) FROM tld_registrar GROUP BY registrar')
        ->andReturn($registrars);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->registrarGetAvailable();
    expect($result)->toBeArray()
        ->not->toContain('Resellerclub')
        ->toContain('Custom');
});

test('gets registrar pairs', function (): void {
    $service = new Service();
    $registrars = [
        1 => 'Resellerclub',
        2 => 'Email',
        3 => 'Custom',
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAssoc')
        ->atLeast()->once()
        ->andReturn($registrars);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->registrarGetPairs();

    expect($result)->toBeArray();
    expect($result)->toHaveCount(3);
});

test('gets active registrar', function (): void {
    $service = new Service();
    $tldRegistrarModel = new Model_TldRegistrar();
    $tldRegistrarModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')
        ->atLeast()->once()
        ->andReturn($tldRegistrarModel);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->registrarGetActiveRegistrar();

    expect($result)->toBeInstanceOf(Model_TldRegistrar::class);
});

test('gets registrar configuration', function (): void {
    $service = new Service();
    $config = [
        'config_param' => 'config_value',
    ];

    $di = container();
    $service->setDi($di);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->config = json_encode($config);

    $result = $service->registrarGetConfiguration($model);

    expect($result)->toBeArray();
    expect($result)->toBe($config);
});

test('an older registrar config keeps its use_whois switch as use_rdap', function (): void {
    $service = new Service();
    $service->setDi(container());
    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->config = json_encode(['email' => 'ops@example.com', 'use_whois' => '1']);

    expect($service->registrarGetConfiguration($model))->toBe(['email' => 'ops@example.com', 'use_whois' => '1', 'use_rdap' => '1']);
});

test('gets registrar adapter config', function (): void {
    $service = new Service();
    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->registrar = 'Custom';

    $result = $service->registrarGetRegistrarAdapterConfig($model);
    expect($result)->toBeArray();
});

test('throws exception when getting registrar adapter config for non-existing registrar', function (): void {
    $service = new Service();
    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->registrar = 'NonExisting';
    $service->setDi(container());

    expect(fn () => $service->registrarGetRegistrarAdapterConfig($model))
        ->toThrow(ClientFence\Exception::class);
});

test('gets registrar adapter', function (): void {
    $service = new Service();
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);
    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->registrar = 'Custom';

    $result = $service->registrarGetRegistrarAdapter($model);

    expect($result)->toBeInstanceOf('Registrar_Adapter_' . $model->registrar);
});

test('validates required registrar fields even when the adapter constructor does not', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarGetConfiguration')->once()->andReturn([]);
    $service->shouldReceive('registrarGetRegistrarAdapterConfig')->once()->andReturn([
        'form' => [
            'host' => ['text', ['label' => 'EPP host', 'required' => true]],
        ],
    ]);
    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->name = 'Namingo EPP';
    $model->registrar = 'Namingo';
    $model->test_mode = false;

    expect(fn () => $service->registrarValidateConfiguration($model))
        ->toThrow(Registrar_Exception::class, 'missing required configuration');
});

test('throws exception when getting registrar adapter for non-existing registrar', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('registrarGetConfiguration')
        ->atLeast()->once()
        ->andReturn([]);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->registrar = 'NonExisting';

    expect(fn () => $serviceMock->registrarGetRegistrarAdapter($model))
        ->toThrow(Error::class);
});

test('removes registrar', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([]);
    $dbMock->shouldReceive('trash')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    // The registrar's price list and fetch state go with it.
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('delete')->once()->with('tld_registrar_cost', ['tld_registrar_id' => 1])->andReturn(1);
    foreach (['tld_prices_1', 'tld_sync_1', 'tld_sync_mail_1'] as $name) {
        $dbal->shouldReceive('delete')->once()->with('mod_clientfence_state', ['name' => $name])->andReturn(1);
    }
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($dbal);
    $di['em'] = $em;
    $service->setDi($di);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 1;
    $model->name = 'ResellerClub';

    $result = $service->registrarRm($model);

    expect($result)->toBeTrue();
});

test('throws exception when removing registrar with domains', function (): void {
    $service = new Service();
    $serviceDomainModel = new Model_ServiceDomain();
    $serviceDomainModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('find')
        ->with('ServiceDomain', 'tld_registrar_id = :registrar_id AND ' . Service::HAS_ORDER, [':registrar_id' => 1])
        ->atLeast()->once()
        ->andReturn([$serviceDomainModel]);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 1;

    expect(fn (): bool => $service->registrarRm($model))
        ->toThrow(ClientFence\InformationException::class, 'Registrar is used by 1 domains');
});

test('converts registrar to api array', function (): void {
    $service = new Service();
    $config = [
        'label' => 'Label',
        'form' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('registrarGetRegistrarAdapterConfig')
        ->atLeast()->once()
        ->andReturn($config);
    $serviceMock->shouldReceive('registrarGetConfiguration')
        ->atLeast()->once()
        ->andReturn(['param1' => 'value1']);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 1;
    $model->name = 'ResellerClub';
    $model->test_mode = true;

    $serviceMock->registrarToApiArray($model);
});

test('converts registrar to api array masks secrets for an admin', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 1;
    $model->name = 'Namecheap';
    $model->registrar = 'Namecheap';
    $model->test_mode = false;
    $model->config = json_encode([
        'api-user-id' => 'reseller-id',
        'api-key' => 'super-secret-key',
        'username' => 'my-username',
    ]);

    $result = $service->registrarToApiArray($model);

    expect($result['secret_fields'])->toContain('api-key');
    expect($result['secret_fields'])->not->toContain('api-user-id');
    expect($result['secret_fields'])->not->toContain('username');
    expect($result['config']['api-user-id'])->toBe('reseller-id');
    expect($result['config']['api-key'])->toBeNull();
    expect($result['config']['api-key_set'])->toBeTrue();
});

test('registrarUpdate keeps the existing secret when the incoming value is blank', function (): void {
    $service = new Service();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['loggedin_admin'] = new Model_Admin();
    $service->setDi($di);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 1;
    $model->registrar = 'Namecheap';
    $model->config = json_encode([
        'api-user-id' => 'reseller-id',
        'api-key' => 'existing-secret',
        'username' => 'existing-username',
        'ip' => '127.0.0.1',
    ]);

    $result = $service->registrarUpdate($model, [
        'config' => [
            'api-key' => Service::REGISTRAR_CREDENTIAL_KEEP_SENTINEL,
            'api-user-id' => 'new-reseller-id',
        ],
    ]);

    expect($result)->toBeTrue();
    $stored = json_decode((string) $model->config, true);
    // The plaintext key from before is encrypted on this save; the other fields stay readable.
    expect($stored['api-key'])->toStartWith(ClientFence\Crypt::CURRENT_FORMAT_PREFIX);
    expect($service->registrarGetConfiguration($model)['api-key'])->toBe('existing-secret');
    expect($stored['api-user-id'])->toBe('new-reseller-id');
});

test('registrarUpdate rotates a secret when a new value is submitted', function (): void {
    $service = new Service();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['loggedin_admin'] = new Model_Admin();
    $service->setDi($di);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 1;
    $model->registrar = 'Namecheap';
    $model->config = json_encode([
        'api-user-id' => 'reseller-id',
        'api-key' => 'old-secret',
        'username' => 'existing-username',
        'ip' => '127.0.0.1',
    ]);

    $result = $service->registrarUpdate($model, ['config' => ['api-key' => 'new-secret']]);

    expect($result)->toBeTrue();
    expect(json_decode((string) $model->config, true)['api-key'])->not->toBe('new-secret')
        ->and($service->registrarGetConfiguration($model)['api-key'])->toBe('new-secret');
});

test('the registrar adapter gets encrypted and legacy plaintext secrets decrypted', function (): void {
    $service = new Service();
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);
    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->registrar = 'Namecheap';
    $model->config = json_encode(['api-key' => $di['crypt']->encrypt('super-secret-key'), 'username' => 'my-username', 'ip' => '127.0.0.1']);

    expect($service->registrarGetRegistrarAdapter($model)->config['api-key'])->toBe('super-secret-key');

    $model->config = json_encode(['api-key' => 'legacy-plain-key', 'username' => 'my-username', 'ip' => '127.0.0.1']);

    expect($service->registrarGetRegistrarAdapter($model)->config['api-key'])->toBe('legacy-plain-key');
});

test('creates tld', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->once();
    $data = [
        'tld' => ' COM.UA. ',
        'tld_registrar_id' => 1,
        'price_registration' => 1,
        'price_renew' => 1,
        'price_transfer' => 1,
        'min_years' => random_int(1, 5),
        'periods' => '5,1,1,3',
        'allow_register' => 1,
        'allow_transfer' => 1,
        'require_transfer_code' => 1,
        'updated_at' => date('Y-m-d H:i:s'),
        'created_at' => date('Y-m-d H:i:s'),
    ];

    $randId = 1;

    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('TldRegistrar', 1, 'Registrar not found')
        ->andReturn(new Model_TldRegistrar());
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn($randId);
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($tldModel);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->tldCreate($data);

    expect($result)->toBeInt();
    expect($result)->toBe($randId);
    expect($tldModel->tld)->toBe('.com.ua');
    expect($tldModel->active)->toBeTruthy();
    expect($tldModel->periods)->toBe('1,3,5');
    expect($tldModel->require_transfer_code)->toBeTruthy();
});

test('defaults require transfer code to false when creating a tld', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->once();
    $data = [
        'tld' => '.com',
        'tld_registrar_id' => 1,
        'price_registration' => 1,
        'price_renew' => 1,
        'price_transfer' => 1,
    ];

    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('TldRegistrar', 1, 'Registrar not found')
        ->andReturn(new Model_TldRegistrar());
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($tldModel);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $service->tldCreate($data);

    expect($tldModel->require_transfer_code)->toBeFalsy();
});

test('updates tld', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->once();
    $data = [
        'tld' => '.com',
        'tld_registrar_id' => 1,
        'price_registration' => 1,
        'price_renew' => 1,
        'price_transfer' => 1,
        'min_years' => random_int(1, 5),
        'periods' => '10,2',
        'allow_register' => true,
        'allow_transfer' => true,
        'require_transfer_code' => true,
        'active' => true,
        'updated_at' => date('Y-m-d H:i:s'),
        'created_at' => date('Y-m-d H:i:s'),
    ];

    $randId = 1;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('TldRegistrar', 1, 'Registrar not found')
        ->andReturn(new Model_TldRegistrar());
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn($randId);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $model = new Model_Tld();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->tld = '.com';

    $result = $service->tldUpdate($model, $data);

    expect($result)->toBeTrue();
    expect($model->periods)->toBe('2,10');
    expect($model->require_transfer_code)->toBeTruthy();
});

test('preserves require transfer code when updating a tld without the field', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->never();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Model_Tld();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->tld = '.com';
    $model->require_transfer_code = true;

    $service->tldUpdate($model, ['tld' => '.com']);

    expect($model->require_transfer_code)->toBeTruthy();
});

test('clears tld periods when an empty value is provided', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->never();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Model_Tld();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->tld = '.com';
    $model->periods = '1,2,5';

    $result = $service->tldUpdate($model, ['tld' => '.com', 'periods' => '']);

    expect($result)->toBeTrue();
    expect($model->periods)->toBeNull();
});

test('rejects invalid tld pricing and minimum periods', function (array $data): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->never();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('getExistingModelById');

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect(fn () => $service->tldCreate(array_replace([
        'tld' => '.com',
        'tld_registrar_id' => 1,
        'price_registration' => 1,
        'price_renew' => 1,
        'price_transfer' => 1,
        'min_years' => 1,
    ], $data)))->toThrow(ClientFence\InformationException::class);
})->with([
    'negative registration price' => [['price_registration' => -1]],
    'non-numeric renewal price' => [['price_renew' => 'free']],
    'non-positive minimum period' => [['min_years' => 0]],
    'non-numeric period in periods list' => [['periods' => '1,2,five']],
    'non-positive period in periods list' => [['periods' => '1,0,3']],
]);

test('creates registrar', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($model);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->registrarCreate('ResellerClub');

    expect($result)->toBeTrue();
});

test('copies registrar', function (): void {
    $service = new Service();
    $newId = 1;
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn($newId);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($model);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->name = 'ResellerClub';
    $model->registrar = 'ResellerClub';
    $model->test_mode = 1;

    $result = $service->registrarCopy($model);

    expect($result)->toBeInt();
    expect($result)->toBe($newId);
});

test('updates registrar', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $data = [
        'title' => 'ResellerClub',
        'test_mode' => 1,
        'config' => [
            'param1' => 'value1',
        ],
    ];

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->registrar = 'Custom';

    $result = $service->registrarUpdate($model, $data);

    expect($result)->toBeTrue();
});

test('preserves registrar configuration fields omitted from an update', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarGetRegistrarAdapterConfig')
        ->once()
        ->andReturn(['form' => []]);
    $service->shouldReceive('registrarValidateConfiguration')->once();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->once()->andReturn(1);
    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->registrar = 'Custom';
    $model->config = json_encode(['existing' => 'value']);

    $service->registrarUpdate($model, ['config' => ['new' => 'value']]);

    expect(json_decode($model->config, true))->toBe([
        'existing' => 'value',
        'new' => 'value',
    ]);
});

test('allows registrar metadata updates with an incomplete existing configuration', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->never();

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->once()->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Model_TldRegistrar();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->name = 'Old name';
    $model->registrar = 'Custom';
    $model->config = null;

    expect($service->registrarUpdate($model, ['title' => 'New name']))->toBeTrue();
    expect($model->name)->toBe('New name');
});

test('updates domain', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $data = [
        'ns1' => 'ns1.example.com',
        'ns2' => 'ns2.example.com',
        'ns3' => 'ns3.example.com',
        'ns4' => 'ns4.example.com',
        'ns5' => 'ns5.example.com',
        'period' => 1,
        'privacy' => 1,
        'locked' => 1,
        'transfer_code' => 'EPPCODE',
    ];

    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->id = 1;

    $result = $service->updateDomain($model, $data);

    expect($result)->toBeTrue()
        ->and($model->ns5)->toBe('ns5.example.com');
});

test('handles domain sync failures without blocking other domains', function (Throwable $failure): void {
    $retryAfterFailure = $failure instanceof Error;
    $failedDomain = new Model_ServiceDomain();
    $healthyDomain = new Model_ServiceDomain();
    $failedDomain->loadBean(new Tests\Helpers\DummyBean());
    $healthyDomain->loadBean(new Tests\Helpers\DummyBean());
    $attempts = 0;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('syncExpirationDate')
        ->times($retryAfterFailure ? 2 : 1)
        ->with($failedDomain)
        ->andReturnUsing(static function () use (&$attempts, $failure): void {
            if (++$attempts === 1) {
                throw $failure;
            }
        });
    $serviceMock->shouldReceive('syncExpirationDate')
        ->times($retryAfterFailure ? 2 : 1)
        ->with($healthyDomain);

    $lastSync = null;
    $systemServiceMock = Mockery::mock(SystemService::class);
    // The daily sync (DomainSync.php) is off: the monthly run below.
    $systemServiceMock->shouldReceive('getParamValue')->with(DomainSync::DAILY, '0')->andReturn('0');
    $systemServiceMock->shouldReceive('getParamValue')
        ->times(3)
        ->andReturnUsing(static function () use (&$lastSync): ?string {
            return $lastSync;
        });
    $systemServiceMock->shouldReceive('setParamValue')
        ->once()
        ->with('servicedomain_last_sync', Mockery::type('string'))
        ->andReturnUsing(static function (string $key, string $value) use (&$lastSync): bool {
            $lastSync = $value;

            return true;
        });

    $dbMock = Mockery::mock(ClientFence\Database::class);
    $dbMock->shouldReceive('find')->with('ServiceDomain')->times($retryAfterFailure ? 2 : 1)->andReturn([$failedDomain, $healthyDomain]);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn ($name) => $systemServiceMock);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

        $firstResult = $serviceMock->batchSyncExpirationDates();
        expect($lastSync === null)->toBe($retryAfterFailure);

        $secondResult = $serviceMock->batchSyncExpirationDates();
        expect($lastSync)->not->toBeNull();

        $thirdResult = $serviceMock->batchSyncExpirationDates();

    expect($firstResult)->toBeTrue()
        ->and($secondResult)->toBe($retryAfterFailure)
        ->and($thirdResult)->toBeFalse();
})->with([
    'registrar exception' => [new Exception('registrar unavailable')],
    'adapter type error' => [new TypeError('broken registrar adapter')],
]);

test('the registrar domain fields of a registration are checked and kept in the order data', function (): void {
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->tld = '.com.au';
    $tldModel->min_years = 1;
    $tldModel->active = true;
    $fields = [
        'registrant_name' => ['label' => 'Registrant name', 'required' => true],
        'eligibility_type' => ['label' => 'Eligibility type', 'required' => true, 'options' => ['Company' => 'Company']],
        'registrant_id' => ['label' => 'Registrant ID'],
    ];

    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('isSldValid')->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray');
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->andReturn($tldModel);
    $serviceMock->shouldReceive('isDomainAvailable')->andReturn(true);
    $serviceMock->shouldReceive('tldDomainFields')->andReturnUsing(fn ($tld, string $action = 'register') => $action === 'register' ? $fields : ['registrant_name' => ['label' => 'Registrant name', 'required' => true]]);
    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);
    $order = fn (array $answers) => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com.au', 'register_years' => 1, 'domain_fields' => $answers];

    $data = $order(['registrant_name' => ' Example Pty Ltd ', 'eligibility_type' => 'Company', 'registrant_id' => '', 'price' => 0]);
    $serviceMock->validateOrderData($data);
    expect($data['domain_fields'])->toBe(['registrant_name' => 'Example Pty Ltd', 'eligibility_type' => 'Company']);

    foreach ([['eligibility_type' => 'Company'], ['registrant_name' => 'X', 'eligibility_type' => 'Citizen/Resident'], ['registrant_name' => str_repeat('x', 256), 'eligibility_type' => 'Company']] as $answers) {
        $data = $order($answers);
        expect(fn () => $serviceMock->validateOrderData($data))->toThrow(ClientFence\InformationException::class);
    }

    // A transfer is checked against its own fields: the form sends transfer_fields, the stored order keeps domain_fields.
    $data = ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com.au', 'transfer_fields' => ['registrant_name' => 'X', 'eligibility_type' => 'Company']];
    $serviceMock->shouldReceive('canBeTransferred')->andReturn(true);
    $serviceMock->validateOrderData($data);
    expect($data['domain_fields'])->toBe(['registrant_name' => 'X'])->and($data)->not->toHaveKey('transfer_fields');
    $serviceMock->validateOrderData($data);
    expect($data['domain_fields'])->toBe(['registrant_name' => 'X']);
    $data = ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com.au'];
    expect(fn () => $serviceMock->validateOrderData($data))->toThrow(ClientFence\InformationException::class, 'required to transfer');
});

test('blank .us registration answers are allowed when answers are optional', function (): void {
    $tld = model(Model_Tld::class, ['tld' => '.us']);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('tldDomainFields')->with($tld, 'register')->andReturn(Registrar_Adapter_Enom::getDomainFields('.us'));
    $answers = ['nexus_category' => '', 'app_purpose' => ''];

    expect(fn () => $service->checkDomainFields($tld, $answers))->toThrow(ClientFence\InformationException::class, 'required to register a .us domain')
        ->and($service->checkDomainFields($tld, $answers, requireAnswers: false))->toBe([]);
});

test('an answer that makes another domain field required refuses the order without it', function (string $action, string $message): void {
    $tld = model(Model_Tld::class, ['tld' => '.uk']);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('tldDomainFields')->with($tld, $action)->andReturn([
        'registrant_type' => ['label' => 'Registrant type', 'required' => true, 'options' => ['IND' => 'Individual', 'LTD' => 'Company']],
        'company_number' => ['label' => 'Company number', 'required_for' => ['registrant_type' => ['LTD']]],
    ]);

    expect(fn () => $service->checkDomainFields($tld, ['registrant_type' => 'LTD', 'company_number' => ' '], $action))->toThrow(ClientFence\InformationException::class, $message)
        ->and($service->checkDomainFields($tld, ['registrant_type' => 'LTD', 'company_number' => '01234567'], $action))->toBe(['registrant_type' => 'LTD', 'company_number' => '01234567'])
        ->and($service->checkDomainFields($tld, ['registrant_type' => 'IND'], $action))->toBe(['registrant_type' => 'IND'])
        ->and($service->checkDomainFields($tld, ['registrant_type' => 'LTD'], $action, requireAnswers: false))->toBe(['registrant_type' => 'LTD']);
})->with([
    ['register', 'Company number is required to register a .uk domain.'],
    ['transfer', 'Company number is required to transfer a .uk domain.'],
]);

test('staff saving a transferred domain are checked against the transfer fields, not the registration ones', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $orderService = Mockery::mock();
    $orderService->shouldReceive('getServiceOrder')->andReturn($order);
    $orderService->shouldReceive('getConfig')->andReturn(['action' => 'transfer']);
    $orderService->shouldReceive('updateOrderConfig')->once()->withArgs(fn ($o, array $config) => $config['domain_fields'] === []);
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database')->shouldReceive('store')->getMock();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('tldDomainFields')->andReturnUsing(fn ($m, string $action = 'register') => $action === 'register' ? ['registrant_name' => ['label' => 'Registrant name', 'required' => true]] : []);
    $service->setDi($di);
    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->tld = '.com.au';

    expect($service->updateDomain($model, ['period' => 1, 'domain_fields' => ['registrant_name' => '']]))->toBeTrue();
});

test('an existing domain gets no registrar action and takes its expiry from the registrar', function (bool $registrarTells): void {
    // Staff Add New Order "Existing domain" (import): recorded active, never registered or transferred.
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $domainModel->action = 'register';
    $domainModel->period = 2;

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrderService')->once()->with($order)->andReturn($domainModel);
    $orderService->shouldReceive('getConfig')->with($order)->andReturn(['import' => 1, '_start_date' => '2025-03-10']);
    $orderService->shouldReceive('startTime')->once()->with($order)->andReturn((int) strtotime('2025-03-10 12:00:00'));
    $orderService->shouldReceive('periodEnd')->once()->with('2Y', (int) strtotime('2025-03-10 12:00:00'))->andReturn((int) strtotime('2027-03-10 12:00:00'));
    $orderService->shouldReceive('saveStatusChange')->times($registrarTells ? 0 : 1);

    $whois = new Registrar_Domain();
    $whois->setExpirationTime((int) strtotime('2027-05-20 00:00:00'));
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldNotReceive('registerDomain');
    $adapter->shouldNotReceive('transferDomain');
    $registrarTells
        ? $adapter->shouldReceive('getDomainDetails')->once()->andReturn($whois)
        : $adapter->shouldReceive('getDomainDetails')->once()->andThrow(new Registrar_Exception('Domain not found in this account'));
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->once()->with($domainModel)->andReturn([new Registrar_Domain(), $adapter]);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): OrderService => $orderService);
    $di['db']->shouldReceive('store')->with($domainModel)->andReturn(1);
    $service->setDi($di);

    expect($service->action_activate($order))->toBe($domainModel)
        ->and($domainModel->action)->toBeNull()
        ->and($domainModel->expires_at)->toBe($registrarTells ? '2027-05-20 00:00:00' : '2027-03-10 12:00:00');
})->with(['the registrar tells' => [true], 'the registrar cannot tell' => [false]]);

test('an existing .us domain can be imported with blank eligibility answers', function (): void {
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->tld = '.us';
    $tld->min_years = 1;
    $tld->active = true;
    $validator = Mockery::mock(ClientFence\Validate::class);
    $validator->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();
    $validator->shouldReceive('isSldValid')->andReturn(true);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('tldFindOneByTld')->andReturn($tld);
    $service->shouldReceive('tldDomainFields')->andReturn(Registrar_Adapter_Enom::getDomainFields('.us'));
    $service->shouldNotReceive('isDomainAvailable');
    $di = container();
    $di['validator'] = $validator;
    $service->setDi($di);

    $data = ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.us', 'register_years' => 1, 'import' => 1,
        'domain_fields' => ['nexus_category' => '', 'app_purpose' => '']];
    $service->validateOrderData($data);

    expect($data['period'])->toBe('1Y')->and($data['domain_fields'])->toBe([]);
});

// CF-195: a subdomain is an own domain too (WHMCS takes one); each label of the name is checked.
test('an own domain may be a subdomain', function (string $sld, bool $valid): void {
    $service = new Service();
    $di = container();
    $validator = Mockery::mock(ClientFence\Validate::class)->makePartial();
    $validator->shouldReceive('checkRequiredParamsForArray')->andReturnNull();
    $validator->shouldReceive('isTldValid')->andReturn(true);
    $di['validator'] = $validator;
    $service->setDi($di);
    $data = ['action' => 'owndomain', 'owndomain_sld' => $sld, 'owndomain_tld' => '.com'];

    $valid ? expect(fn () => $service->validateOrderData($data))->not->toThrow(Exception::class)
        : expect(fn () => $service->validateOrderData($data))->toThrow(ClientFence\InformationException::class, 'is invalid');
})->with([
    'domain' => ['example', true],
    'subdomain' => ['shop.example', true],
    'two levels' => ['eu.shop.example', true],
    'empty label' => ['shop..example', false],
    'bad label' => ['-shop.example', false],
    'name with the extension' => ['example.com', false],
    'name ending in the extension' => ['shop.example.com', false],
    'name equal to the extension (com.com)' => ['com', true],
]);

test('a domain term over 9 years renews as 9 years: order, billing settings and registrar term', function (string $period, bool $changed, string $expected): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->period = $period;
    $order->config = json_encode(['action' => 'register', 'period' => $period]);
    $domain = new Model_ServiceDomain();
    $domain->loadBean(new Tests\Helpers\DummyBean());
    $domain->period = (int) $period;

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('getOrderService')->times($changed ? 1 : 0)->with($order)->andReturn($domain);
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('store')->times($changed ? 2 : 0);

    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $service = new Service();
    $service->setDi($di);

    expect($service->capRenewalTerm($order))->toBe($changed)
        ->and($order->period)->toBe($expected)
        ->and(json_decode($order->config, true)['period'])->toBe($expected)
        ->and($domain->period)->toBe((int) $expected);
})->with([
    'ten years' => ['10Y', true, '9Y'],
    'nine years' => ['9Y', false, '9Y'],
    'one year' => ['1Y', false, '1Y'],
]);

test('a renewal Openprovider refuses as too early waits for the day it accepts it; another refusal or registrar fails (CF-827)', function (string $registrar, int $code, string $expires, ?string $from): void {
    $expiry = strtotime($expires);
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $metaOrder = Tests\Helpers\createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 7]);
    $saved = [];
    $repository = Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class);
    $repository->shouldReceive('findOneByOrderIdAndName')->andReturnNull();
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrderService')->andReturn($domainModel);
    $orderService->shouldReceive('getOrderMetaRepository')->andReturn($repository);
    $orderService->shouldReceive('updateOrderMeta')->andReturnUsing(function ($o, array $meta) use (&$saved): int {
        $saved = array_merge($saved, $meta);

        return 2;
    });
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getReference')->andReturn($metaOrder);
    $adapter = Mockery::mock($registrar);
    $adapter->shouldReceive('getDomainDetails')->andReturn((new Registrar_Domain())->setExpirationTime($expiry));
    $adapter->shouldReceive('renewDomain')->once()->andThrow(new Registrar_Exception('Refused', [], $code));
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->andReturn([new Registrar_Domain(), $adapter]);
    $service->shouldNotReceive('syncWhois');
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): OrderService => $orderService);
    $service->setDi($di);

    try {
        $service->action_renew($order);
        $error = null;
    } catch (Exception $e) {
        $error = $e;
    }

    expect($error)->not->toBeNull()
        ->and(OrderService::renewalTooEarly($error))->toBe($from !== null)
        ->and($error instanceof Registrar_Exception)->toBe($from === null)
        ->and(substr((string) ($saved['domain_renewal_from'] ?? ''), 0, 10))->toBe($from === null ? '' : date('Y-m-d', strtotime($from, $expiry)));
})->with([
    'too early' => [Registrar_Adapter_Openprovider::class, 19307, '+300 days', '-28 days'],
    'too close to the expiry' => [Registrar_Adapter_Openprovider::class, 19307, '+6 days', null],
    'another refusal' => [Registrar_Adapter_Openprovider::class, 0, '+300 days', null],
    'the same code from another registrar' => [Registrar_Adapter_Inwx::class, 19307, '+300 days', null],
]);

test('a renewal waits until 28 days before the expiry, then a day at a time, and never in the last 7 days (CF-827)', function (?string $expiry, string $now, ?string $from): void {
    expect(Service::renewalFrom($expiry, strtotime($now)))->toBe($from);
})->with([
    'months ahead' => ['2027-12-24 14:14:36', '2026-12-25 10:00:00', '2027-11-26 14:14:36'],
    'the window is open, still refused' => ['2027-12-24 14:14:36', '2027-11-26 14:20:00', '2027-11-27 14:20:00'],
    'a day before the last week' => ['2027-12-24 14:14:36', '2027-12-16 14:20:00', '2027-12-17 14:20:00'],
    'the last week' => ['2027-12-24 14:14:36', '2027-12-17 14:20:00', null],
    'expired' => ['2027-12-24 14:14:36', '2027-12-30 00:00:00', null],
    'no expiry from the registrar' => [null, '2026-12-25 10:00:00', null],
]);

test('a registrar date that moved a little while a renewal waited is not taken for a renewal (CF-827)', function (string $now, bool $sent): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $order->expires_at = '2027-06-15 00:00:00';
    $domainModel = new Model_ServiceDomain();
    $domainModel->loadBean(new Tests\Helpers\DummyBean());
    $mark = new ClientFence\Mod\Order\Entity\OrderMeta();
    $mark->setValue('2027-06-15 00:00:00|2027-06-15 00:00:00');
    $repository = Mockery::mock(ClientFence\Mod\Order\Repository\OrderMetaRepository::class);
    $repository->shouldReceive('findOneByOrderIdAndName')->andReturn($mark);
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrderService')->andReturn($domainModel);
    $orderService->shouldReceive('getOrderMetaRepository')->andReturn($repository);
    $orderService->shouldReceive('updateOrderMeta')->once()->andReturn(2);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getReference')->andReturn(Tests\Helpers\createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 7]));
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')->andReturn((new Registrar_Domain())->setExpirationTime(strtotime($now)));
    $adapter->shouldReceive('renewDomain')->times($sent ? 1 : 0)->andReturn(true);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->andReturn([new Registrar_Domain(), $adapter]);
    $service->shouldReceive('syncWhois')->once();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): OrderService => $orderService);
    $service->setDi($di);

    expect($service->action_renew($order))->toBeTrue();
})->with(['one day later' => ['2027-06-16 00:00:00', true], 'renewed at the registrar' => ['2028-06-15 00:00:00', false]]);

test('nameservers corrected before a retry are checked, then stored (CF-855)', function (): void {
    $service = new Service();
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->shouldReceive('store')->once()->andReturn(1);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);
    $domain = model(Model_ServiceDomain::class, ['id' => 1, 'ns1' => 'ns1.old.com', 'ns2' => 'ns2.old.com', 'period' => 1]);
    $form = ['ns1' => 'ns1.new.com', 'ns2' => 'ns2.new.com', 'ns3' => '', 'ns4' => '', 'ns5' => ''];

    expect(fn () => $service->updateDomain($domain, ['ns1' => ' ', 'period' => 3] + $form))->toThrow(ClientFence\InformationException::class, 'At least two name servers are required.')
        ->and(fn () => $service->updateDomain($domain, ['ns3' => 'not a host', 'period' => 3] + $form))->toThrow(ClientFence\InformationException::class, 'Invalid nameserver hostname')
        ->and([$domain->ns1, (int) $domain->period])->toBe(['ns1.old.com', 1])
        ->and($service->updateDomain($domain, $form))->toBeTrue()
        ->and([$domain->ns1, $domain->ns2, (string) $domain->ns3])->toBe(['ns1.new.com', 'ns2.new.com', '']);
});

test('an emptied first nameserver moves the others up (CF-871)', function (): void {
    $service = new Service();
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->shouldReceive('store')->once()->andReturn(1);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);
    $domain = model(Model_ServiceDomain::class, ['id' => 1, 'ns1' => 'ns1.old.com', 'ns2' => 'ns2.old.com', 'ns3' => 'ns3.old.com', 'period' => 1]);

    expect($service->updateDomain($domain, ['ns1' => '', 'ns2' => 'ns2.old.com', 'ns3' => 'ns3.old.com', 'ns4' => '', 'ns5' => '']))->toBeTrue()
        ->and([$domain->ns1, $domain->ns2, $domain->ns3])->toBe(['ns2.old.com', 'ns3.old.com', '']);
});

test('a refused transfer without nameservers takes a new code (CF-855)', function (): void {
    $service = new Service();
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->shouldReceive('store')->once()->andReturn(1);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);
    $domain = model(Model_ServiceDomain::class, ['id' => 1, 'ns1' => null, 'ns2' => null, 'transfer_code' => 'old', 'period' => 1]);

    expect($service->updateDomain($domain, ['transfer_code' => 'new', 'ns1' => '', 'ns2' => '', 'ns3' => '', 'ns4' => '', 'ns5' => '']))->toBeTrue()
        ->and($domain->transfer_code)->toBe('new');
});

test('only a domain that still has its order counts as using its extension or registrar (CF-855)', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE service_domain (id INTEGER PRIMARY KEY, tld_registrar_id INTEGER)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, service_type TEXT, service_id INTEGER)');
    foreach ([1, 2, 3] as $id) {
        $db->insert('service_domain', ['id' => $id, 'tld_registrar_id' => 1]);
    }
    $db->insert('client_order', ['service_type' => 'domain', 'service_id' => 2]);
    $db->insert('client_order', ['service_type' => 'hosting', 'service_id' => 3]);

    expect($db->fetchFirstColumn('SELECT service_domain.id FROM service_domain WHERE tld_registrar_id = 1 AND ' . Service::HAS_ORDER))->toBe([2]);
});
