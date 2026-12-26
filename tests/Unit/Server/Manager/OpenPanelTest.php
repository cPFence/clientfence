<?php

declare(strict_types=1);

use ClientFence\Mod\Servicehosting\Service;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

beforeEach(function (): void {
    $this->previousDi = $GLOBALS['di'] ?? null;
    $di = $GLOBALS['di'] = new Pimple\Container();
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $di['crypt'] = new ClientFence\Crypt();
});

afterEach(function (): void {
    $GLOBALS['di'] = $this->previousDi;
});

function openPanelManager(MockHttpClient $http): Server_Manager_OpenPanel
{
    return new class($http) extends Server_Manager_OpenPanel {
        public function __construct(private readonly HttpClientInterface $http)
        {
            parent::__construct(['host' => 'panel.example.com', 'port' => '8443', 'secure' => true, 'username' => 'admin', 'password' => 'api-password']);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->http;
        }
    };
}

test('OpenPanel creates the user before the domain and resumes a failed domain', function (string $reply, string $reason): void {
    $http = new MockHttpClient([
        new MockResponse('{"access_token":"session-token"}'),
        new MockResponse('{"plans":[{"id":7,"name":"Starter"}]}'),
        $create = new MockResponse('Successfully added user customer'),
        $domain = new MockResponse($reply),
        new MockResponse('{"user":{"user":{"username":"customer"},"domains":[]}}'),
        $retry = new MockResponse('{"returncode":0}'),
    ]);
    $manager = openPanelManager($http);
    $account = (new Server_Account())->setUsername('Customer')->setDomain('site.example')->setPassword('account-password')
        ->setClient((new Server_Client())->setEmail('client@example.com'))
        ->setPackage((new Server_Package())->setName('Starter (West)')->setCustomValue('plan_id', '7'));

    expect(fn () => $manager->createAccount($account))->toThrow(Server_Exception::class, $reason)
        ->and($manager->createdLogin())->toBe('customer')
        ->and($create->getRequestOptions()['timeout'])->toEqual(600)
        ->and($create->getRequestMethod())->toBe('POST')
        ->and($create->getRequestUrl())->toEndWith('/api/users')
        ->and(json_decode($create->getRequestOptions()['body'], true))->toEqual(['username' => 'customer', 'password' => 'account-password', 'plan_name' => 'Starter', 'email' => 'client@example.com'])
        ->and($domain->getRequestUrl())->toEndWith('/api/domains/new')
        ->and(json_decode($domain->getRequestOptions()['body'], true))->toEqual(['username' => 'customer', 'domain' => 'site.example'])
        ->and($manager->resumeDomain($account))->toBeTrue()
        ->and($retry->getRequestUrl())->toBe($domain->getRequestUrl());
})->with([
    ['{"returncode":1,"stderr":"Already owned"}', 'Already owned'],
    ['{"success":true}', 'did not confirm'],
]);

test('a later activation finishes the original OpenPanel login before saving the service', function (): void {
    $manager = openPanelManager(new MockHttpClient([
        new MockResponse('{"access_token":"session-token"}'),
        new MockResponse('{"plans":[{"id":7,"name":"Starter"}]}'),
        new MockResponse('{"success":true}'),
        new MockResponse('{"returncode":1,"stderr":"Domain unavailable"}'),
        new MockResponse('{"user":{"user":{"username":"original"},"domains":[{"domain_url":"site.example"}]}}'),
    ]));
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 4;
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->service_hosting_server_id = 2;
    $di = Tests\Helpers\container();
    $db = $di['dbal'] = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client_order_meta (client_order_id INTEGER, name TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $orders = Mockery::mock();
    $orders->allows('getOrderService')->andReturn($model);
    $orders->allows('getConfig')->andReturn(['username' => 'Original'], ['username' => 'another']);
    $di['mod_service'] = $di->protect(fn () => $orders);
    $di['db']->allows('getExistingModelById')->andReturn(new Model_ServiceHostingServer());
    $di['db']->expects('store')->with($model)->once();
    $service = Mockery::mock(Service::class)->makePartial();
    $service->setDi($di);
    $service->allows('getServerManager')->andReturn($manager);
    $service->allows('_getAM')->andReturnUsing(fn ($model) => [$manager, (new Server_Account())->setDomain('site.example')
        ->setUsername($model->username)->setClient((new Server_Client())->setEmail('client@example.com'))->setPackage((new Server_Package())->setName('Starter'))]);

    expect(fn () => $service->action_activate($order))->toThrow(Server_Exception::class, 'Domain unavailable');
    $model->username = null;
    $order->status = Model_ClientOrder::STATUS_FAILED_SETUP;
    expect(fn () => $service->action_delete($order))->toThrow(ClientFence\InformationException::class, 'original was created without its domain');
    expect($service->action_activate($order))->toBe(['username' => 'original'])
        ->and($model->pass)->toBe('********')
        ->and($db->fetchOne('SELECT COUNT(*) FROM client_order_meta'))->toBe(0);
});

test('OpenPanel generates a letter first for numeric domains', function (): void {
    expect(openPanelManager(new MockHttpClient())->generateUsername('123.example'))->toMatch('/^[a-z]/');
});

test('OpenPanel checks identity and state before :dataset', function (string $operation, array $args, bool $suspended, string $verb, ?array $payload): void {
    $account = (new Server_Account())->setUsername('Customer')->setDomain('site.example');
    $name = $suspended ? 'SUSPENDED_20260101120000_customer' : 'customer';
    $http = new MockHttpClient([
        new MockResponse('{"access_token":"session-token"}'),
        $lookup = new MockResponse(json_encode(['user' => ['user' => ['username' => $name], 'domains' => []]])),
        ...($suspended ? [new MockResponse(json_encode(['users' => [['username' => $name]]]))] : []),
        ...($verb === 'PUT' ? [new MockResponse('{"plans":[{"id":8,"name":"Plus"}]}')] : []),
        $write = new MockResponse('{"success":true}'),
        new MockResponse('{"user":{"user":{"username":"SUSPENDED_123_othercustomer"}}}'),
    ]);
    $manager = openPanelManager($http);
    expect($manager->$operation($account, ...$args))->toBeTrue()
        ->and($lookup->getRequestMethod())->toBe('GET')
        ->and($lookup->getRequestUrl())->toBe('https://panel.example.com:8443/api/users/customer')
        ->and($write->getRequestUrl())->toBe($lookup->getRequestUrl())
        ->and($write->getRequestOptions()['timeout'])->toEqual($verb === 'DELETE' ? 600 : 60)
        ->and($write->getRequestMethod())->toBe($verb)
        ->and(json_decode($write->getRequestOptions()['body'] ?? '', true))->toEqual($payload)
        ->and(fn () => $manager->$operation($account, ...$args))->toThrow(Server_Exception::class, 'verify');
})->with([
    'suspend' => ['suspendAccount', [], false, 'PATCH', ['action' => 'suspend']],
    'resume' => ['unsuspendAccount', [], true, 'PATCH', ['action' => 'unsuspend']],
    'delete suspended' => ['cancelAccount', [], true, 'DELETE', null],
    'plan change' => ['changeAccountPackage', [(new Server_Package())->setName('Local')->setCustomValue('plan_id', '8')], false, 'PUT', ['plan_name' => 'Plus']],
    'password change' => ['changeAccountPassword', ['new-password'], false, 'PATCH', ['password' => 'new-password']],
]);

test('OpenPanel refuses :dataset before writing', function (string $operation, array $args, string $name, string $domain, string $reason): void {
    $account = (new Server_Account())->setUsername('shop')->setDomain('site.example');
    $manager = openPanelManager(new MockHttpClient([
        new MockResponse('{"access_token":"session-token"}'),
        new MockResponse(json_encode(['user' => ['user' => ['username' => $name], 'domains' => [['domain_url' => $domain]]]])),
        new MockResponse('{"users":[{"username":"SUSPENDED_123_myshop"}]}'),
    ]));

    expect(fn () => $manager->$operation($account, ...$args))->toThrow(Server_Exception::class, $reason);
})->with([
    'ambiguous deletion' => ['cancelAccount', [], 'shop', 'site.example', 'SUSPENDED_123_myshop'],
    'ambiguous resume' => ['unsuspendAccount', [], 'SUSPENDED_456_shop', 'site.example', 'SUSPENDED_123_myshop'],
    'deletion of a replacement account' => ['cancelAccount', [], 'shop', 'other.example', 'does not contain site.example'],
    'suspended password change' => ['changeAccountPassword', ['new-password'], 'SUSPENDED_456_shop', 'site.example', 'Resume OpenPanel'],
    'suspended plan change' => ['changeAccountPackage', [new Server_Package()], 'SUSPENDED_456_shop', 'site.example', 'Resume OpenPanel'],
]);

test('OpenPanel skips writes when already in the requested state', function (): void {
    $account = (new Server_Account())->setUsername('customer');
    $manager = openPanelManager(new MockHttpClient([
        new MockResponse('{"access_token":"session-token"}'),
        new MockResponse('{"user":{"user":{"username":"SUSPENDED_123_customer"}}}'),
        new MockResponse('{"user":{"user":{"username":"customer"}}}'),
        new MockResponse('{"user":{"user":{"username":"customer"},"plan":{"name":"Plus"}}}'),
        new MockResponse('{"plans":[{"id":8,"name":"Plus"}]}'),
        new MockResponse('{"error":"User not found"}', ['http_code' => 404]),
    ]));

    expect($manager->suspendAccount($account))->toBeTrue()
        ->and($manager->unsuspendAccount($account))->toBeTrue()
        ->and($manager->changeAccountPackage($account, (new Server_Package())->setName('Plus')))->toBeTrue()
        ->and($manager->cancelAccount($account))->toBeTrue();
});

test('OpenPanel tests authenticated plan access and refreshes a rejected cached token once', function (): void {
    $http = new MockHttpClient([
        $login = new MockResponse('{"access_token":"session-token"}'),
        $read = new MockResponse('{"plans":[]}'),
        new MockResponse('', ['http_code' => 401]),
        new MockResponse('{"access_token":"replacement"}'),
        $retry = new MockResponse('{"error":"Access denied"}', ['http_code' => 401]),
    ]);

    expect(openPanelManager($http)->testConnection())->toBeTrue()
        ->and($login->getRequestMethod())->toBe('POST')
        ->and($login->getRequestUrl())->toBe('https://panel.example.com:8443/api/')
        ->and(json_decode($login->getRequestOptions()['body'], true))->toEqual(['username' => 'admin', 'password' => 'api-password'])
        ->and($read->getRequestUrl())->toEndWith('/api/plans')
        ->and($read->getRequestOptions()['headers'])->toContain('Authorization: Bearer session-token');

    $GLOBALS['di'] = new Pimple\Container(['cache' => $GLOBALS['di']['cache'], 'crypt' => $GLOBALS['di']['crypt']]);
    expect(fn () => openPanelManager($http)->testConnection())->toThrow(Server_Exception::class, 'Access denied')
        ->and($retry->getRequestOptions()['headers'])->toContain('Authorization: Bearer replacement');
});

test('staff import selected OpenPanel plans and list accounts on the chosen server', function (): void {
    $manager = openPanelManager(new MockHttpClient([
        new MockResponse('{"access_token":"session-token"}'),
        new MockResponse('{"plans":[{"id":7,"name":"Starter","disk_limit":"10 GB","db_limit":0,"ftp_limit":2},{"id":8,"name":"Plus"}]}'),
        new MockResponse('{"users":[{"username":"SUSPENDED_123_customer","email":"client@example.com","plan":"Starter"}]}'),
    ]));
    $di = $GLOBALS['di'];
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = 2;
    $server->manager = 'OpenPanel';
    $di['db'] = Mockery::mock();
    $di['db']->allows('load')->with('ServiceHostingServer', 2)->andReturn($server);
    $di['em'] = Mockery::mock();
    $di['em']->allows('getConnection')->andReturn(Mockery::mock(['fetchAllAssociative' => [], 'fetchFirstColumn' => [], 'fetchAllKeyValue' => [], 'fetchOne' => 0]));
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $hosting = Mockery::mock();
    $hosting->allows('getServerManager')->andReturn($manager);
    $hosting->expects('createHp')->with('Starter', ['config' => ['plan_id' => '7', 'server_id' => '2'], 'quota' => '10000', 'bandwidth' => '', 'max_ftp' => '2', 'max_sql' => 'unlimited']);
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['servicehosting' => $hosting]));
    $api = new ClientFence\Mod\Servicehosting\Api\Admin();
    $api->setDi($di);
    $data = ['panel' => 'openpanel', 'server_id' => 2];

    expect($api->panel_plans_import($data + ['plan_ids' => ['7']])['created'])->toBe(1)
        ->and($api->panel_accounts($data))->toBe([['username' => 'customer', 'email' => 'client@example.com', 'plan' => 'Starter', 'suspended' => true]]);
});

test('OpenPanel exposes the API error for a refused change', function (): void {
    $manager = openPanelManager(new MockHttpClient([
        new MockResponse('{"access_token":"session-token"}'),
        new MockResponse('{"user":{"user":{"username":"customer"}}}'),
        new MockResponse('{"plans":[{"id":8,"name":"Plus"}]}'),
        new MockResponse('{"success":false,"error":"Unknown plan"}', ['http_code' => 422]),
    ]));

    expect(fn () => $manager->changeAccountPackage((new Server_Account())->setUsername('customer'), (new Server_Package())->setName('Plus')))
        ->toThrow(Server_Exception::class, 'OpenPanel refused the request: Unknown plan');
});

test('OpenPanel names the Enterprise requirement when authentication fails', function (): void {
    $http = new MockHttpClient(new MockResponse('{"error":"API disabled"}', ['http_code' => 403]));

    expect(fn () => openPanelManager($http)->testConnection())->toThrow(Server_Exception::class, 'Enable API access on OpenPanel Enterprise')
        ->and($http->getRequestsCount())->toBe(1);
});

test('OpenPanel discovers and syncs the account with the order domain', function (string $list): void {
    $manager = openPanelManager(new MockHttpClient([
        new MockResponse('{"access_token":"session-token"}'),
        $users = new MockResponse($list),
        $lookup = new MockResponse('{"user":{"user":{"username":"SUSPENDED_123_customer"},"domains":[{"domain_url":"Site.example"}]}}'),
        $ips = new MockResponse('{"customer":"192.0.2.1"}'),
        new MockResponse('{"user":{"user":{"username":"customer"},"domains":[{"domain_url":"other.example"}]}}'),
    ]));
    $account = (new Server_Account())->setDomain('site.example')->setClient((new Server_Client())->setEmail('client@example.com'));
    $synced = $manager->synchronizeAccount($account);

    expect($users->getRequestUrl())->toEndWith('/api/users')
        ->and($lookup->getRequestUrl())->toEndWith('/api/users/customer')
        ->and($ips->getRequestUrl())->toEndWith('/api/ips')
        ->and($synced->getUsername())->toBe('customer')
        ->and($synced->getIp())->toBe('192.0.2.1')
        ->and(fn () => $manager->linkAccount($synced))->toThrow(Server_Exception::class, 'does not contain site.example');
})->with([
    ['{"users":[{"username":"SUSPENDED_123_customer","email":"client@example.com","plan":"Starter","suspended":true}]}'],
    ['[{"username":"customer","email":"client@example.com","plan_name":"Starter"}]'],
]);

test('OpenPanel reports disk and inode usage without traffic', function (): void {
    $manager = openPanelManager(new MockHttpClient([
        new MockResponse('{"access_token":"session-token"}'),
        new MockResponse('{"user":{"user":{"username":"customer"},"domains":[{"domain_url":"site.example"}]}}'),
        $usage = new MockResponse('{"customer":{"diskusage":2048,"disklimit":5120,"inodesusage":40,"inodeslimit":0,"bwusage":0,"bwlimit":0}}'),
    ]));

    expect($manager->clientfenceUsage((new Server_Account())->setUsername('customer')->setDomain('site.example')))->toBe([
        'suspended' => false, 'disk_used_mb' => 2, 'disk_quota_mb' => 5, 'counts' => ['inodes' => ['used' => 40, 'limit' => null]],
    ])->and($usage->getRequestUrl())->toEndWith('/api/usage/disk');
});

test('OpenPanel refuses :dataset', function (string $method, array $arguments, string $action): void {
    $http = new MockHttpClient([]);

    expect(fn () => openPanelManager($http)->$method(new Server_Account(), ...$arguments))
        ->toThrow(Server_Exception::class, 'OpenPanel does not support ' . $action)
        ->and($http->getRequestsCount())->toBe(0);
})->with([
    'username changes' => ['changeAccountUsername', ['new-user'], 'username changes'],
    'domain changes' => ['changeAccountDomain', ['new.example.com'], 'changing the account domain'],
    'IP changes' => ['changeAccountIp', ['192.0.2.2'], 'changing the account IP'],
]);
