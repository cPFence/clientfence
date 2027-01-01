<?php

declare(strict_types=1);

use ClientFence\InformationException;
use ClientFence\Mod\Client\Users;
use ClientFence\Mod\Servicehosting\Panel\Panels;
use ClientFence\Mod\Servicehosting\Service;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;

/**
 * Servers: 1 Whm, 2 and 3 a module's mail server, 4 Enhance. $orders: the server and status of each hosting order,
 * #1 on, of client #1 on example.com. $added: what modules answer to onServicehostingPanels.
 */
function modulePanelsDi(array $orders = [], ?array $added = ['post' => ['label' => 'Post', 'manager' => 'Post', 'class' => 'Server_Manager_Post', 'features' => ['email', 'dns']]], bool $enhance = false): Pimple\Container
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->getNativeConnection()->sqliteCreateFunction('CONCAT', static fn (...$parts): string => implode('', $parts));
    foreach ([
        'CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, title TEXT, status TEXT, service_type TEXT, service_id INTEGER, expires_at TEXT)',
        'CREATE TABLE client_order_meta (client_order_id INTEGER, name TEXT, value TEXT)',
        'CREATE TABLE service_hosting (id INTEGER PRIMARY KEY, service_hosting_server_id INTEGER, service_hosting_hp_id INTEGER, sld TEXT, tld TEXT)',
        'CREATE TABLE service_hosting_hp (id INTEGER PRIMARY KEY, name TEXT, max_pop TEXT)',
        'CREATE TABLE service_hosting_server (id INTEGER PRIMARY KEY, manager TEXT)',
        "INSERT INTO service_hosting_server VALUES (1, 'Whm'), (2, 'Post'), (3, 'Post'), (4, 'Enhance'), (5, 'OpenPanel')",
    ] as $sql) {
        $db->executeStatement($sql);
    }
    foreach ($orders as $i => [$server, $status]) {
        $db->insert('service_hosting', ['id' => $i + 1, 'service_hosting_server_id' => $server, 'sld' => 'example', 'tld' => '.com']);
        $db->insert('client_order', ['id' => $i + 1, 'client_id' => 1, 'title' => 'Hosting', 'status' => $status, 'service_type' => 'hosting', 'service_id' => $i + 1]);
    }
    $di = container();
    $di['mod_config'] = $di->protect(fn (): array => ['panel_enhance' => $enhance ? '1' : '0']);
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldReceive('getConnection')->andReturn($db)->getMock();
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->shouldReceive('getCell')->andReturnUsing(static function (string $sql, array $params) use ($db): mixed {
        $query = $db->getNativeConnection()->prepare($sql);
        $query->execute($params);

        return $query->fetchColumn();
    });
    $di['events_manager'] = Mockery::mock(ClientFence\EventManager::class);
    $di['events_manager']->shouldReceive('fire')->andReturnUsing(fn (array $data): ?array => $data['event'] === 'onServicehostingPanels' ? $added : null);

    return $di;
}

test('the panel settings are each panel switch and its options', function (): void {
    expect(Panels::settingKeys())->toBe(['panel_enhance', 'enhance_global_webmail']);
});

test('panels read their switches from the Servicehosting settings', function (array $config, bool $on, bool $webmail): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (string $name): array => $name === 'servicehosting' ? $config : ['panel_enhance' => '1', 'enhance_global_webmail' => '1']);

    expect(Panels::on($di, 'enhance'))->toBe($on)
        ->and(Panels::option($di, 'enhance', 'enhance_global_webmail'))->toBe($webmail);
})->with([
    'off by default' => [[], false, false],
    'on' => [['panel_enhance' => '1'], true, false],
    'option needs the panel on' => [['panel_enhance' => '0', 'enhance_global_webmail' => '1'], false, false],
    'on with option' => [['panel_enhance' => '1', 'enhance_global_webmail' => '1'], true, true],
]);

test('authorized users reach the hosting calls with the products permissions', function (): void {
    expect(Users::CALLS['servicehosting']['accounts'])->toBe('products')
        ->and(Users::CALLS['servicehosting']['email_create'])->toBe('manageproducts')
        ->and(Users::CALLS['servicehosting']['email_webmail'])->toBe('productsso')
        ->and(Users::CALLS['servicehosting']['change_password'])->toBe('manageproducts')
        ->and(array_filter(array_keys(Users::CALLS['client']), static fn (string $call): bool => str_starts_with($call, 'hosting_')))->toBe([]);
});

test('a module adds a panel, which is on without a switch and cannot replace a built-in one', function (): void {
    $post = ['label' => 'Post', 'manager' => 'Post', 'class' => 'Server_Manager_Post', 'features' => ['email', 'dns']];
    $di = modulePanelsDi(added: ['post' => $post, 'enhance' => $post]);

    expect(Panels::all($di))->toBe(Panels::PANELS + ['post' => $post])
        ->and(Panels::on($di, 'post'))->toBeTrue()
        ->and(Panels::on($di, 'enhance'))->toBeFalse()
        ->and(Panels::on($di, 'other'))->toBeFalse()
        ->and(Panels::panelNamed($di, 'Post'))->toBe('post')
        ->and(Panels::panelNamed($di, 'Whm'))->toBeNull()
        ->and(Panels::orderFeatures($di, 1, 'post'))->toBe(['email', 'dns', 'login'])
        ->and(Panels::mailServer($di, 'post'))->toBeTrue()
        ->and(Panels::mailServer($di, 'enhance'))->toBeFalse();
});

test('a suspended account is told that new mail still arrives on a mail server only, unless that one says it may not', function (int $server, array $says, bool $arrives): void {
    $post = ['label' => 'Post', 'manager' => 'Post', 'class' => 'Server_Manager_Post', 'features' => ['email', 'dns']];
    $di = modulePanelsDi([[$server, 'suspended']], ['post' => $post + $says], enhance: true);

    expect(array_column(Panels::clientAccounts($di, 1), 'suspended_mail'))->toBe([$arrives]);
})->with([
    'a mail server' => [2, [], true],
    'a mail server that may refuse it' => [2, ['suspended_mail' => false], false],
    'a hosting panel' => [4, [], false],
    'no panel' => [1, [], false],
]);

test('a hosting account says when its service is set to end', function (): void {
    $di = modulePanelsDi([[2, 'active'], [2, 'active']]);
    $di['em']->getConnection()->executeStatement("INSERT INTO client_order_meta VALUES (1, 'cancel_at_period_end', '1'), (2, 'cancel_at_period_end', '0')");

    expect(array_column(Panels::clientAccounts($di, 1), 'ending', 'order_id'))->toBe([1 => true, 2 => false]);
});

test('the order form asks for our nameservers, except for a product on a mail server', function (?string $config, bool $mail): void {
    $di = modulePanelsDi();
    $di['dbal'] = $di['em']->getConnection();
    $di['dbal']->executeStatement('CREATE TABLE service_hosting_server_group (id INTEGER PRIMARY KEY, servers TEXT)');
    $di['dbal']->executeStatement("INSERT INTO service_hosting_server_group VALUES (5, '[3,2]'), (6, '[1]')");
    $product = $config === null ? null : (new ClientFence\Mod\Product\Entity\Product())->setConfig($config);
    $di['mod_service'] = $di->protect(static fn (): object => Mockery::mock(['findProductById' => $product]));
    $api = new ClientFence\Mod\Servicehosting\Api\Guest();
    $api->setDi($di);

    expect($api->mail_server(['product_id' => 7]))->toBe($mail);
})->with([
    'a mail server' => ['{"server_id":"2"}', true],
    'a hosting server' => ['{"server_id":"1"}', false],
    'a group of mail servers' => ['{"server_id":"1","server_group_id":"5"}', true],
    'a group of hosting servers' => ['{"server_group_id":6}', false],
    'no server yet' => ['{}', false],
    'no product' => [null, false],
]);

test('the Hosting accounts page is there for the clients of a module\'s panel, with those accounts only, and for all with Enhance on', function (array $orders, bool $module, bool $enhance, bool $signedIn, bool $on, array $listed): void {
    $di = $module ? modulePanelsDi($orders, enhance: $enhance) : modulePanelsDi($orders, null, $enhance);
    $di['session'] = Mockery::mock()->shouldReceive('get')->with('client_id')->andReturn($signedIn ? 1 : null)->getMock();

    expect(Panels::anyOn($di))->toBe($on);
    // The menu asks this on every page, so it does not read the accounts' features.
    $di['events_manager']->shouldNotHaveReceived('fire', [Mockery::on(static fn (array $data): bool => $data['event'] === 'onServicehostingOrderFeatures')]);
    expect(array_column(Panels::clientAccounts($di, 1), 'mail_server', 'order_id'))->toBe($listed);
})->with([
    'with a mail account' => [[[1, 'active'], [2, 'suspended']], true, false, true, true, [2 => true]],
    'without one' => [[[1, 'active'], [2, 'canceled']], true, false, true, false, []],
    'signed out' => [[[2, 'active']], true, false, false, false, [1 => true]],
    'no module' => [[[1, 'active'], [2, 'active']], false, false, true, false, []],
    'Enhance on' => [[[1, 'active'], [2, 'active']], true, true, false, true, [1 => false, 2 => true]],
    'existing OpenPanel account without a switch' => [[[5, 'active'], [1, 'active']], false, false, true, true, [1 => false]],
    'Enhance off' => [[[4, 'active']], true, false, true, false, []],
]);

test('a client takes one website order and one on a mail server for a domain', function (int $has, string $status, int $new, bool $refused, ?int $clientId = 1, ?int $signedIn = null, string $help = 'Manage it from its service, or contact us.'): void {
    $di = modulePanelsDi([[$has, $status]]);
    $di['session']->shouldReceive('get')->with('client_id')->andReturn($signedIn);
    $service = new Service();
    $service->setDi($di);
    $data = ['server_id' => $new, 'hosting_plan_id' => 1, 'sld' => 'example', 'tld' => '.com'];
    $check = fn () => $service->validateOrderData($data, null, $clientId);

    $refused
        ? expect($check)->toThrow(InformationException::class, 'This domain is already hosted with us. ' . $help)
        : expect($check)->not->toThrow(InformationException::class);
})->with([
    'website, then mail' => [1, 'active', 2, false],
    'mail, then website' => [2, 'suspended', 4, false],
    'two websites' => [1, 'active', 4, true],
    'two mail' => [2, 'active', 3, true],
    'canceled mail, then mail' => [2, 'canceled', 3, false],
    'another client\'s website, then mail' => [1, 'active', 2, true, 2],
    'another client\'s mail, then website' => [2, 'active', 1, true, 2],
    'another client\'s canceled website, then mail' => [1, 'canceled', 2, false, 2],
    'store, signed in' => [1, 'active', 2, false, null, 1],
    'store, another client signed in' => [1, 'active', 2, true, null, 2],
    'store, guest: mail for a website' => [1, 'active', 2, true, null, null, 'If it is yours, sign in first, then order.'],
    'store, guest: a second website' => [1, 'active', 4, true, null, null, 'If it is yours, sign in first, then order.'],
    'staff order while another client is signed in' => [1, 'active', 2, true, 2, 1],
]);

test('a guest is not told to sign in where no mail server exists: it would not help', function (): void {
    $di = modulePanelsDi([[1, 'active']], null);
    $service = new Service();
    $service->setDi($di);
    $data = ['server_id' => 4, 'hosting_plan_id' => 1, 'sld' => 'example', 'tld' => '.com'];

    expect(fn () => $service->validateOrderData($data))->toThrow(InformationException::class, 'Manage it from its service, or contact us.');
});

test('an email never gives the panel address, the username or the nameservers of a mail server', function (int $serverId, bool $given): void {
    $service = new Service();
    $service->setDi(modulePanelsDi([[$serverId, 'active']]));
    $nameservers = ['ns1' => 'ns1.example.net', 'ns2' => 'ns2.example.net', 'ns3' => 'ns3.example.net', 'ns4' => 'ns4.example.net', 'ns5' => 'ns5.example.net'];
    $data = ['username' => 'example', 'domain' => 'example.com', 'server' => ['ip' => '192.0.2.1', 'cpanel_url' => 'https://host.example.net/admin', 'reseller_cpanel_url' => 'https://host.example.net/admin'] + $nameservers];

    expect($service->emailData($data, 1))->toBe($given ? $data : ['username' => null, 'domain' => 'example.com', 'server' => ['ip' => '192.0.2.1', 'cpanel_url' => null, 'reseller_cpanel_url' => null] + array_fill_keys(array_keys($nameservers), null), 'panel_login' => false]);
})->with(['mail server' => [2, false], 'hosting server' => [1, true], 'Enhance' => [4, true]]);

test('activation checks the domain for the order\'s client', function (string $action): void {
    $di = modulePanelsDi([[1, 'active']]);
    $orders = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orders->shouldReceive('getConfig')->andReturn(['server_id' => 2, 'hosting_plan_id' => 1, 'sld' => 'example', 'tld' => '.com']);
    $di['mod_service'] = $di->protect(fn (): object => $orders);
    $di['session']->shouldReceive('get')->with('client_id')->andReturn(1);
    $service = new Service();
    $service->setDi($di);
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->client_id = 2;

    expect(fn () => $service->{$action}($order))->toThrow(InformationException::class, 'This domain is already hosted with us.');
})->with(['action_create', 'action_uncancel']);

test('the usage page of a panel without websites or bandwidth shows its disk and inodes', function (): void {
    $twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(PATH_MODS . '/Servicehosting/templates/client'), ['strict_variables' => true]);
    $twig->addFilter(new Twig\TwigFilter('trans', static fn (string $text, array $values = []): string => strtr($text, $values)));
    $twig->addFilter(new Twig\TwigFilter('format_date', 'strval'));
    $twig->addFunction(new Twig\TwigFunction('render_widgets', static fn (): string => ''));
    $client = new class {
        public function servicehosting_usage(): array
        {
            return ['suspended' => false, 'disk_used_mb' => 1280, 'disk_quota_mb' => 5000, 'counts' => ['inodes' => ['used' => 48211, 'limit' => 1000000]]];
        }
    };

    expect($twig->render('mod_servicehosting_account_usage.html.twig', ['client' => $client, 'order_id' => 1]))
        ->toContain('1.3 GB', 'of 5 GB', '48211', '1000000', 'Inodes')
        ->not->toContain('Bandwidth');
});
