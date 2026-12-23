<?php

declare(strict_types=1);

use ClientFence\InformationException;
use ClientFence\Mod\Order\Service as OrderService;
use ClientFence\Mod\Servicedomain\Api\Client;
use ClientFence\Mod\Servicedomain\Service;
use ClientFence\Pagination;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\client;
use function Tests\Helpers\container;
use function Tests\Helpers\model;
use function Tests\Helpers\order;

beforeEach(function (): void {
    $this->di = container();
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $this->db->insert('client', ['id' => 7]);
    $this->db->executeStatement('CREATE TABLE extension_meta (client_id INTEGER, extension TEXT, meta_key TEXT, meta_value TEXT, created_at TEXT, updated_at TEXT)');
    $this->di['dbal'] = $this->db;
    $orders = new OrderService();
    $orders->setDi($this->di);
    $this->invoices = Mockery::mock();
    $this->invoices->allows('domainRenewal')->andReturnUsing(fn (Model_ClientOrder $order): ?array => $order->id === 2 ? ['amount' => 15.0, 'years' => 1, 'free' => false] : null);
    $this->di['mod_service'] = $this->di->protect(fn (string $module = '') => strtolower($module) === 'invoice' ? $this->invoices : $orders);
    $this->service = new Service();
    $this->service->setDi($this->di);
    $this->api = new Client();
    $this->api->setDi($this->di);
    $this->api->setService($this->service);
    $this->api->setIdentity(client(['id' => 7]));
});

function seedClientDomainOrders(Pimple\Container $di): void
{
    $db = $di['dbal'];
    $pdo = $db->getNativeConnection();
    $pdo->sqliteCreateFunction('NOW', static fn () => '2026-03-10 12:00:00', 0);
    $pdo->sqliteCreateFunction('DATEDIFF', static fn ($end, $start) => $end === null ? null : (int) (new DateTimeImmutable(substr($start, 0, 10)))->diff(new DateTimeImmutable(substr($end, 0, 10)))->format('%r%a'), 2);
    $pdo->sqliteCreateFunction('CONCAT', static fn (...$parts) => in_array(null, $parts, true) ? null : implode('', $parts));
    // SQLite's JSON_EXTRACT already returns unquoted strings.
    $pdo->sqliteCreateFunction('JSON_UNQUOTE', static fn ($value) => $value, 1);
    $di['request_cache'] = new ArrayObject(['site.providers' => ['shop'], 'site.apart.' => true]);
    $db->executeStatement("CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER DEFAULT 7, service_id INTEGER, service_type TEXT DEFAULT 'domain',
        group_master INTEGER DEFAULT 1, site TEXT, config TEXT, title TEXT, status TEXT DEFAULT 'active', expires_at TEXT, price REAL DEFAULT 10, quantity INTEGER DEFAULT 1, discount REAL, currency TEXT DEFAULT 'USD', period TEXT DEFAULT '1Y')");
    $db->executeStatement('CREATE TABLE service_domain (id INTEGER PRIMARY KEY, sld TEXT, tld TEXT, registered_at TEXT, expires_at TEXT)');
    $db->executeStatement('CREATE TABLE client_order_meta (client_order_id INTEGER, name TEXT, value TEXT)');
    $db->executeStatement('CREATE TABLE currency (code TEXT, conversion_rate REAL)');
    $db->executeStatement('CREATE TABLE tld (tld TEXT, price_renew REAL)');
    $db->insert('tld', ['tld' => '.net', 'price_renew' => 5]);
    $db->insert('service_domain', ['id' => 11, 'sld' => 'Zulu', 'tld' => '.COM', 'registered_at' => '2025-03-04', 'expires_at' => '2026-04-09 12:00:00']);
    $db->insert('service_domain', ['id' => 12, 'sld' => 'Ada', 'tld' => '.net', 'registered_at' => '2025-08-01', 'expires_at' => '2026-03-09 23:59:59']);
    foreach ([
        ['id' => 1, 'service_id' => 11, 'expires_at' => '2026-04-09 12:00:00', 'price' => 20, 'config' => '{"action":"transfer"}'],
        ['id' => 2, 'service_id' => 12, 'expires_at' => '2026-03-09 23:59:59', 'price' => 30],
        ['id' => 3, 'status' => 'pending_setup', 'price' => 10, 'quantity' => 2, 'discount' => 5, 'config' => '{"action":"register","register_sld":"Alpha","register_tld":".co.uk"}'],
        ['id' => 4, 'status' => 'pending_setup', 'config' => '{"action":"transfer","transfer_sld":"Beta","transfer_tld":".com","register_tld":".org"}'],
        ['id' => 5, 'status' => 'suspended', 'title' => 'Legacy order'],
        ['id' => 6, 'status' => 'canceled', 'expires_at' => '2026-03-01'],
        ['id' => 7, 'expires_at' => '2026-04-09 12:00:01'],
        ['id' => 8, 'client_id' => 8], ['id' => 9, 'site' => 'shop/other'],
        ['id' => 10, 'group_master' => 0], ['id' => 11, 'service_type' => 'hosting'],
    ] as $row) {
        $db->insert('client_order', $row);
    }
    $di['db']->allows('getAll')->andReturnUsing($db->fetchAllAssociative(...));
    $di['db']->allows('getCell')->andReturnUsing($db->fetchOne(...));
    $di['db']->allows('load')->andReturnUsing(static fn (string $type, int $id) => model(Model_ClientOrder::class, ['id' => $id]));
    $di['pager'] = new Pagination();
    $di['pager']->setDi($di);
}

test('domain price sorting includes annual overrides before pagination', function (): void {
    seedClientDomainOrders($this->di);
    $this->db->insert('client_order_meta', ['client_order_id' => 2, 'name' => 'domain_renewal_price', 'value' => '25.00']);
    $page = $this->api->get_list(['status' => 'active', 'sort' => 'price_desc', 'per_page' => 1]);

    expect(array_column($page['list'], 'order_id'))->toBe([2]);
});

test('the domain list filters and sorts the scoped orders before pagination', function (array $filters, array $ids): void {
    seedClientDomainOrders($this->di);
    $page = $this->api->get_list($filters + ['client_id' => 8]);

    expect(array_column($page['list'], 'order_id'))->toBe($ids);
    if (isset($filters['page'])) {
        expect($page['total'])->toBe(7)->and($page['pages'])->toBe(4);
    }
})->with([
    'case-insensitive substring from pending config' => [['search' => 'PHa.CO'], [3]],
    'exact hosting domain ignores case' => [['domain' => 'ADA.Net'], [2]],
    'hosting domain excludes partial matches' => [['domain' => 'da.net'], []],
    'pending order title' => [['search' => 'legacy order'], [5]],
    'exact TLD and domain name order' => [['tld' => '.COM', 'sort' => 'name'], [4, 1]],
    'ordinary order status' => [['status' => 'pending_setup'], [4, 3]],
    'expiring' => [['status' => 'expiring'], [1]],
    'attention' => [['status' => 'attention', 'sort' => 'due'], [2, 5]],
    'renewal price descending: the TLD price, else the order price' => [['status' => 'active', 'sort' => 'price_desc'], [1, 7, 2]],
    'renewal price ascending' => [['status' => 'active', 'sort' => 'price_asc'], [2, 7, 1]],
    'registration date then newest order' => [['sort' => 'recent'], [2, 1, 7, 6, 5, 4, 3]],
    'a failed status filters too' => [['status' => 'failed_setup'], []],
    'unknown status and sort use the default' => [['status' => 'other', 'sort' => 'other', 'page' => 2, 'per_page' => 2], [1, 6]],
]);

test('expiring domains include all of today and the last day of the window', function (): void {
    seedClientDomainOrders($this->di);
    $this->db->update('service_domain', ['expires_at' => '2026-03-10 00:00:00'], ['id' => 12]);
    $this->db->update('service_domain', ['expires_at' => '2026-04-09 23:59:59'], ['id' => 11]);
    $list = $this->api->get_list(['status' => 'expiring', 'sort' => 'due'])['list'];
    expect(array_column($list, 'days_left'))->toBe([0, 30])
        ->and($this->api->stats())->toMatchArray(['expiring' => 2, 'attention' => 1]);
});

test('each domain shows what it renews at, as its own page', function (): void {
    seedClientDomainOrders($this->di);
    $list = array_column($this->api->get_list(['status' => 'active'])['list'], 'renewal', 'order_id');

    expect($list[2])->toBe(['amount' => 15.0, 'years' => 1, 'free' => false])
        ->and([$list[1], $list[7]])->toBe([null, null]);
});

test('a domain without a renewal shows what its order cost after the discount, as its own page', function (): void {
    seedClientDomainOrders($this->di);
    $item = array_column($this->api->get_list(['status' => 'pending_setup'])['list'], null, 'order_id')[3];

    expect([(float) $item['price'], $item['renewal']])->toBe([15.0, null]);
});

test('a past billing date alone does not mark a domain as expired', function (): void {
    seedClientDomainOrders($this->di);
    $this->db->update('service_domain', ['expires_at' => null], ['id' => 12]);
    $domain = $this->api->get_list(['search' => 'ada.net'])['list'][0];

    expect($domain['expires_at'])->toBeNull()
        ->and($domain['days_left'])->toBeNull()
        ->and($this->api->stats()['attention'])->toBe(1);
});

test('a synced domain shows the registrar\'s expiry, not the order\'s due date', function (): void {
    seedClientDomainOrders($this->di);
    $this->db->update('service_domain', ['expires_at' => '2026-05-01 00:00:00'], ['id' => 12]);

    expect(array_column($this->api->get_list(['status' => 'attention'])['list'], 'order_id'))->not->toContain(2)
        ->and(array_column($this->api->get_list(['search' => 'ada.net'])['list'], 'expires_at'))->toBe(['2026-05-01 00:00:00']);
});

test('domain stats share the scoped orders and count both expiry boundaries', function (): void {
    seedClientDomainOrders($this->di);

    expect($this->api->stats())->toBe(['total' => 7, 'active' => 3, 'expiring' => 1, 'attention' => 2, 'tlds' => ['.co.uk', '.com', '.net']]);
});

test('client nameserver defaults require two valid hosts or an empty set', function (): void {
    $ns = ['ns1' => ' NS1.Example.COM ', 'ns2' => 'ns2.example.com'];
    expect($this->api->nameservers_set($ns))->toBeTrue()
        ->and($this->api->nameservers_get())->toBe(['ns1' => 'ns1.example.com', 'ns2' => 'ns2.example.com', 'ns3' => '', 'ns4' => '', 'ns5' => ''])
        ->and(fn () => $this->api->nameservers_set(['ns1' => 'ns1.example.com']))->toThrow(InformationException::class)
        ->and(fn () => $this->api->nameservers_set(['ns2' => 'ns2.example.com']))->toThrow(InformationException::class)
        ->and(fn () => $this->api->nameservers_set($ns + ['ns3' => 'bad host.example']))->toThrow(InformationException::class)
        ->and(fn () => $this->api->nameservers_set(['ns1' => 'ns1.example.com', 'ns2' => 'NS1.example.com ']))->toThrow(InformationException::class)
        ->and(fn () => $this->api->nameservers_set(['ns1' => 'ns1.example.com', 'ns2' => 'ns1.example.com.']))->toThrow(InformationException::class);
    $this->api->nameservers_set(['ns1' => ' ']);
    expect($this->api->nameservers_get())->toBe(['ns1' => '', 'ns2' => '', 'ns3' => '', 'ns4' => '', 'ns5' => '']);
});

test('domain creation takes client nameservers only after order and hosting nameservers', function (array $own, ?string $group, string $first, ?string $fifth): void {
    $this->api->nameservers_set(['ns1' => 'a.client.test', 'ns2' => 'b.client.test', 'ns5' => 'e.client.test']);
    if ($group !== null) {
        $this->db->executeStatement('CREATE TABLE client_order (id INTEGER, client_id INTEGER, group_id TEXT, service_type TEXT, service_id INTEGER, config TEXT)');
        $this->db->executeStatement('CREATE TABLE service_hosting (id INTEGER, service_hosting_server_id INTEGER)');
        $this->db->executeStatement('CREATE TABLE service_hosting_server (manager TEXT, id INTEGER, ns1 TEXT, ns2 TEXT, ns3 TEXT, ns4 TEXT, ns5 TEXT)');
        $this->db->insert('client_order', ['id' => 1, 'client_id' => 7, 'group_id' => $group, 'service_type' => 'hosting', 'config' => '{"server_id":8}']);
        $this->db->insert('service_hosting_server', ['id' => 8, 'ns1' => 'a.host.test', 'ns2' => 'b.host.test', 'ns5' => 'e.host.test']);
    }
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('validateOrderData');
    $service->allows('tldFindOneByTld')->andReturn(model(Model_Tld::class));
    $service->setDi($this->di);
    $this->di['db']->allows('dispense')->with('ServiceDomain')->andReturn(model(Model_ServiceDomain::class));
    $this->di['db']->allows('getExistingModelById')->andReturn(client(['id' => 7, 'email' => 'ann@example.com']));
    $config = $own + ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'];
    $domain = $service->action_create(order(['id' => 2, 'client_id' => 7, 'group_id' => $group, 'config' => json_encode($config)]));

    expect([$domain->ns1, $domain->ns5, $domain->contact_email])->toBe([$first, $fifth, 'ann@example.com']);
})->with([
    'client only' => [[], null, 'a.client.test', 'e.client.test'],
    'hosting before client' => [[], 'family', 'a.host.test', 'e.host.test'],
    'order before both' => [['ns1' => 'a.order.test', 'ns2' => 'b.order.test'], 'family', 'a.order.test', null],
]);
