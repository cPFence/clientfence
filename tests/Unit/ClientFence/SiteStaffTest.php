<?php

declare(strict_types=1);

use ClientFence\InformationException;
use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Client\StaffSignIn;
use ClientFence\Site;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function Tests\Helpers\container;

/**
 * A site module "shop" that serves site B (b.example.test, stored key shop/b) and names it; `$refused` client ids
 * may not use it (clientSiteAccess). Its records: client 5 on site B, client 6 on the primary site; order 1 and
 * invoice 1 of client 5 (no own site), order 2 of client 6 made on site B; ticket 1 of client 5, ticket 2 of client
 * 6. Staff are on the primary site.
 */
function staffSites(array $refused = []): object
{
    $world = new stdClass();
    $world->shop = new class($refused) {
        public array $asked = [];

        /** strictRecords(): whether the primary site keeps its records apart. */
        public bool $strict = false;

        /** Called each time strictRecords() is asked. */
        public ?Closure $onAsk = null;

        public function __construct(private readonly array $refused)
        {
        }

        public function strictRecords(Site $site): bool
        {
            $this->onAsk?->__invoke();

            return $this->strict;
        }

        public function site(string $host): ?Site
        {
            return $host === 'b.example.test' ? new Site('https://b.example.test/', 'b.example.test', 'b') : null;
        }

        /** staffSiteAccess(): the answer for a stored key and operation; null asks nothing of it (no limit). */
        public ?Closure $staff = null;

        /** Whether site B cannot be served now (siteByKey() has none). */
        public bool $down = false;

        public function siteByKey(string $own): ?Site
        {
            return $own === 'b' && !$this->down ? new Site('https://b.example.test/', 'b.example.test', 'b') : null;
        }

        public function staffSiteAccess(int $staffId, Site $site, string $operation): ?bool
        {
            $this->asked[] = [$staffId, $site->key, $operation];

            return $this->staff === null ? null : ($this->staff)($site->key, $operation);
        }

        public function siteNames(): array
        {
            // Only "b" is a valid entry.
            return ['b' => ' Shop B ', 'Not a key' => 'X', 'c' => ''];
        }

        public function clientSiteAccess(int $clientId, Site $site, string $operation): ?bool
        {
            $this->asked[] = [$clientId, $site->key, $operation];

            return in_array($clientId, $this->refused, true) ? false : null;
        }
    };
    $world->system = new class {
        public array $messages = [];

        public function setPendingMessage(string $message): bool
        {
            $this->messages[] = $message;

            return true;
        }
    };
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT, first_name TEXT, last_name TEXT)');
    foreach (['client_order', 'invoice', 'support_ticket'] as $table) {
        $db->executeStatement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)");
    }
    $db->insert('client', ['id' => 5, 'site' => 'shop/b']);
    $db->insert('client', ['id' => 6, 'site' => null]);
    $db->insert('client_order', ['id' => 1, 'client_id' => 5]);
    $db->insert('client_order', ['id' => 2, 'client_id' => 6, 'site' => 'shop/b']);
    $db->insert('invoice', ['id' => 1, 'client_id' => 5]);
    $db->insert('support_ticket', ['id' => 1, 'client_id' => 5]);
    $db->insert('support_ticket', ['id' => 2, 'client_id' => 6]);
    $world->db = $db;

    $di = container();
    $di['dbal'] = $db;
    $di['cache'] = new ArrayAdapter();
    $di['request_cache'] = new ArrayObject();
    $di['site'] = Site::primary();
    $url = new ClientFence\Url();
    $url->setDi($di);
    $di['url'] = $url;
    $extension = Mockery::mock();
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => match (strtolower($name)) {
        'extension' => $extension,
        'shop' => $world->shop,
        'system' => $world->system,
        default => $services($name, $sub),
    });
    $modules = $di['mod'];
    $di['mod'] = $di->protect(function (string $name) use ($modules): object {
        if ($name !== 'shop') {
            return $modules($name);
        }
        $mod = Mockery::mock(ClientFence\Module::class);
        $mod->allows('hasManifest')->andReturn(true);
        $mod->allows('getManifest')->andReturn(['id' => 'shop', 'sites' => true]);
        $mod->allows('cannotRun')->andReturn(null);

        return $mod;
    });
    $world->di = $di;

    return $world;
}

/** A Doctrine entity manager on `$db` (client and ticket queries only read the id). */
function staffSitesEm(Doctrine\DBAL\Connection $db): EntityManager
{
    $root = dirname(__DIR__, 3) . '/src/modules';
    $config = ORMSetup::createAttributeMetadataConfig([$root . '/Client/Entity', $root . '/Support/Entity', $root . '/Email/Entity'], true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('ClientFence\\Tests\\DoctrineProxies');

    return new EntityManager($db, $config);
}

test('without a site module staff see no sites, lists are not narrowed and rows stay as they are', function (): void {
    $di = container();
    $rows = [['id' => 1, 'title' => 'A']];
    $api = new ClientFence\Mod\Clientfence\Api\Admin();
    $api->setDi($di);

    expect(Site::names($di))->toBe([])
        ->and($api->sites())->toBe([])
        ->and(Site::staffFilter($di, 'shop/b'))->toBeNull()
        ->and(Site::staffFilter($di, Site::PRIMARY))->toBeNull()
        ->and(Site::named($di, 'order', $rows))->toBe($rows)
        ->and(Site::filtered($di, null, 'client', fn (): string => 'ran'))->toBe('ran')
        ->and(Site::onClientSite($di, 5, '', fn (): ?string => Site::current($di)->key))->toBeNull();
});

test('a site module names its sites for staff: the stored key, the primary site first; bad entries are left out', function (): void {
    $world = staffSites();
    $api = new ClientFence\Mod\Clientfence\Api\Admin();
    $api->setDi($world->di);

    expect(Site::names($world->di))->toBe(['shop/b' => 'Shop B'])
        ->and($api->sites())->toBe([Site::PRIMARY => 'Main site', 'shop/b' => 'Shop B']);
});

test('the staff site filter: every site, the primary site, a named site; any other value is refused', function (): void {
    $world = staffSites();

    expect(Site::staffFilter($world->di, ''))->toBeNull()
        ->and(Site::staffFilter($world->di, null))->toBeNull()
        ->and(Site::staffFilter($world->di, Site::PRIMARY))->toBe(['key' => null])
        ->and(Site::staffFilter($world->di, 'shop/b'))->toBe(['key' => 'shop/b'])
        ->and(fn () => Site::staffFilter($world->di, 'shop/c'))->toThrow(InformationException::class, 'This site is not available.')
        ->and(fn () => Site::staffFilter($world->di, ['shop/b']))->toThrow(InformationException::class, 'This site is not available.');
});

test('the order and invoice lists are narrowed to a site in their own query, a row without its own site by its client\'s', function (): void {
    $world = staffSites();
    $world->db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id INTEGER, title TEXT)');
    // Order 3 and invoice 2 of client 6, on the primary site.
    $world->db->insert('client_order', ['id' => 3, 'client_id' => 6]);
    $world->db->insert('invoice', ['id' => 2, 'client_id' => 6]);
    $orders = new ClientFence\Mod\Order\Service();
    $orders->setDi($world->di);
    $invoices = new ClientFence\Mod\Invoice\Service();
    $invoices->setDi($world->di);
    // The core's own queries, run on the records above.
    $ids = fn (array $query): array => array_map(intval(...), $world->db->fetchFirstColumn($query[0], $query[1]));
    $plain = $orders->getSearchQuery([]);

    expect($plain[0])->not->toContain('site')
        ->and($orders->getSearchQuery([Site::FILTER => 'shop/b']))->toBe($plain)
        ->and($ids($plain))->toBe([3, 2, 1])
        ->and($ids($orders->getSearchQuery([Site::FILTER => ['key' => 'shop/b']])))->toBe([2, 1])
        ->and($ids($orders->getSearchQuery([Site::FILTER => ['key' => null]])))->toBe([3])
        ->and($invoices->getSearchQuery([])[0])->not->toContain('site')
        ->and($ids($invoices->getSearchQuery([Site::FILTER => ['key' => 'shop/b']])))->toBe([1])
        ->and($ids($invoices->getSearchQuery([Site::FILTER => ['key' => null]])))->toBe([2]);
});

test('the client and ticket lists are narrowed in their Doctrine query; a ticket follows its client; the filter is lifted after', function (): void {
    $world = staffSites();
    $world->db->update('support_ticket', ['site' => 'shop/b'], ['id' => 2]);
    $world->db->insert('support_ticket', ['id' => 3, 'client_id' => 6]);
    $em = staffSitesEm($world->db);
    $world->di['em'] = $em;
    $clients = fn (): array => array_map(intval(...), array_column($em->createQuery('SELECT c.id FROM ' . Client::class . ' c ORDER BY c.id')->getScalarResult(), 'id'));
    // As the ticket search: clients matched in a subquery are not narrowed themselves.
    $tickets = fn (): array => array_map(intval(...), array_column($em->createQuery('SELECT t.id FROM ' . ClientFence\Mod\Support\Entity\SupportTicket::class . ' t WHERE t.clientId IN (SELECT s.id FROM ' . Client::class . ' s) ORDER BY t.id')->getScalarResult(), 'id'));

    expect(Site::filtered($world->di, ['key' => 'shop/b'], 'client', $clients))->toBe([5])
        ->and(Site::filtered($world->di, ['key' => null], 'client', $clients))->toBe([6])
        ->and(Site::filtered($world->di, ['key' => 'shop/b'], 'ticket', $tickets))->toBe([1, 2])
        ->and(Site::filtered($world->di, ['key' => null], 'ticket', $tickets))->toBe([3])
        ->and($clients())->toBe([5, 6])
        ->and($em->getFilters()->isEnabled(ClientFence\Doctrine\SiteFilter::NAME))->toBeFalse();
});

test('staff list rows get their site and its name; a key no module names now is shown as stored', function (): void {
    $world = staffSites();
    $world->db->insert('client_order', ['id' => 3, 'client_id' => 6, 'site' => 'gone/x']);

    expect(Site::named($world->di, 'order', [['id' => 1], ['id' => 2], ['id' => 3]]))->toBe([
        ['id' => 1, 'site' => 'shop/b', 'site_name' => 'Shop B'],
        ['id' => 2, 'site' => 'shop/b', 'site_name' => 'Shop B'],
        ['id' => 3, 'site' => 'gone/x', 'site_name' => 'gone/x'],
    ])->and(Site::named($world->di, 'client', [['id' => 6]]))->toBe([['id' => 6, 'site' => null, 'site_name' => 'Main site']]);
});

test('while the primary site keeps its records apart, staff filters and labels count a row without its own site as the primary site\'s', function (): void {
    $world = staffSites();
    $world->shop->strict = true;
    $world->db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id INTEGER, title TEXT)');
    $world->di['em'] = $em = staffSitesEm($world->db);
    $orders = new ClientFence\Mod\Order\Service();
    $orders->setDi($world->di);
    $invoices = new ClientFence\Mod\Invoice\Service();
    $invoices->setDi($world->di);
    $ids = fn (array $query): array => array_map(intval(...), $world->db->fetchFirstColumn($query[0], $query[1]));
    $tickets = fn (): array => array_map(intval(...), array_column($em->createQuery('SELECT t.id FROM ' . ClientFence\Mod\Support\Entity\SupportTicket::class . ' t ORDER BY t.id')->getScalarResult(), 'id'));

    // Order 1, invoice 1 and ticket 1 of client 5 (site B) have no site of their own: the primary site's.
    expect($ids($orders->getSearchQuery([Site::FILTER => ['key' => 'shop/b']])))->toBe([2])
        ->and($ids($orders->getSearchQuery([Site::FILTER => ['key' => null]])))->toBe([1])
        ->and($ids($invoices->getSearchQuery([Site::FILTER => ['key' => 'shop/b']])))->toBe([])
        ->and($ids($invoices->getSearchQuery([Site::FILTER => ['key' => null]])))->toBe([1])
        ->and(Site::filtered($world->di, ['key' => 'shop/b'], 'ticket', $tickets))->toBe([])
        ->and(Site::filtered($world->di, ['key' => null], 'ticket', $tickets))->toBe([1, 2])
        ->and(Site::named($world->di, 'order', [['id' => 1], ['id' => 2]]))->toBe([
            ['id' => 1, 'site' => null, 'site_name' => 'Main site'],
            ['id' => 2, 'site' => 'shop/b', 'site_name' => 'Shop B'],
        ]);
});

test('the primary site\'s keep-apart answer is asked before a staff ticket filter narrows Doctrine', function (): void {
    $world = staffSites();
    $world->shop->strict = true;
    $world->di['em'] = $em = staffSitesEm($world->db);
    $filterOn = [];
    $world->shop->onAsk = function () use ($em, &$filterOn): void {
        $filterOn[] = $em->getFilters()->isEnabled(ClientFence\Doctrine\SiteFilter::NAME);
    };

    Site::filtered($world->di, ['key' => 'shop/b'], 'ticket', fn (): array => []);

    expect($filterOn)->toBe([false]);
});

test('staff make an order or a ticket on a site the client may use; another site is refused before anything is made', function (): void {
    $world = staffSites([6]);
    $on = fn (int $clientId, mixed $key): ?string => Site::onClientSite($world->di, $clientId, $key, fn (): ?string => Site::current($world->di)->key);

    expect($on(5, 'shop/b'))->toBe('shop/b')
        ->and($world->shop->asked)->toBe([[5, 'shop/b', 'staff']])
        // No choice: the client's own site.
        ->and($on(6, null))->toBeNull()
        ->and($on(5, ''))->toBe('shop/b')
        ->and(fn () => $on(6, 'shop/b'))->toThrow(InformationException::class, 'The client cannot use this site.')
        ->and(fn () => $on(5, 'shop/c'))->toThrow(InformationException::class, 'The client cannot use this site.')
        ->and(Site::namesFor($world->di, 5))->toBe(['shop/b' => 'Shop B'])
        ->and(Site::namesFor($world->di, 6))->toBe([]);
});

test('Add New Order and its summary run on the chosen site; New Client Ticket too', function (): void {
    $world = staffSites();
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 5;
    $world->di['db']->allows('getExistingModelById')->andReturn($client);
    $seen = [];
    $cart = Mockery::mock();
    $cart->allows('staffOrder')->andReturnUsing(function () use ($world, &$seen): array {
        $seen[] = Site::current($world->di)->key;

        return ['order_ids' => [9], 'invoice_id' => null];
    });
    $mod = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'cart' ? $cart : $mod($name, $sub));
    $orders = new ClientFence\Mod\Order\Api\Admin();
    $orders->setDi($world->di);

    $helpdesk = new ClientFence\Mod\Support\Entity\Helpdesk();
    $helpdesks = Mockery::mock(ClientFence\Mod\Support\Repository\HelpdeskRepository::class);
    $helpdesks->allows('find')->andReturn($helpdesk);
    $support = Mockery::mock(ClientFence\Mod\Support\Service::class);
    $support->allows('getHelpdeskRepository')->andReturn($helpdesks);
    $support->allows('ticketCreateForAdmin')->andReturnUsing(function () use ($world, &$seen): int {
        $seen[] = Site::current($world->di)->key;

        return 4;
    });
    $tickets = new ClientFence\Mod\Support\Api\Admin();
    $tickets->setDi($world->di);
    // A signed-in staff member, as the API call has (ticketCreateForAdmin() takes the identity).
    $tickets->setIdentity(new Model_Admin());
    $tickets->setService($support);

    $orders->quote(['client_id' => 5, 'items' => [], 'site' => 'shop/b']);
    $orders->create_many(['client_id' => 5, 'items' => [], 'site' => 'shop/b']);
    $orders->create_many(['client_id' => 5, 'items' => []]);
    $tickets->ticket_create(['client_id' => 5, 'support_helpdesk_id' => 1, 'subject' => 'S', 'content' => 'C', 'site' => 'shop/b']);

    // Without a choice, client 5's own site B.
    expect($seen)->toBe(['shop/b', 'shop/b', 'shop/b', 'shop/b'])
        ->and(fn () => $orders->create_many(['client_id' => 5, 'items' => [], 'site' => 'shop/c']))->toThrow(InformationException::class, 'The client cannot use this site.');
});

test('staff on a site host still save what the forms say: "Main site" is the primary site, "The client\'s site" the client\'s own', function (): void {
    $world = staffSites();
    $world->db->insert('client', ['id' => 7, 'site' => null]);
    $world->db->insert('client', ['id' => 8, 'site' => null]);
    $world->di['site'] = new Site('https://b.example.test/', 'b.example.test', 'shop/b');
    $onClient = fn (int $clientId): ?string => Site::onClientSite($world->di, $clientId, '', fn (): ?string => Site::current($world->di)->key);
    // New Client: a new client row is stamped on the site it is made on (Client\Api\Admin::create()).
    Site::onKey($world->di, Site::PRIMARY, fn () => Site::stamp($world->di, 'client', 7));
    Site::onKey($world->di, '', fn () => Site::stamp($world->di, 'client', 8));

    expect($world->db->fetchOne('SELECT site FROM client WHERE id = 7'))->toBeNull()
        ->and($world->db->fetchOne('SELECT site FROM client WHERE id = 8'))->toBe('shop/b')
        // New Order and New Ticket without a choice: client 6 is on the primary site, client 5 on site B.
        ->and($onClient(6))->toBeNull()
        ->and($onClient(5))->toBe('shop/b');
});

test('the staff sign-in page is a core client page of the client module, so its route is registered', function (): void {
    $routes = [];
    $app = Mockery::mock(ClientFence\App::class);
    $app->allows('get')->andReturnUsing(function (string $path) use (&$routes): void {
        $routes[] = $path;
    });
    $app->allows('post');
    $controller = new ClientFence\Mod\Client\Controller\Client();
    $controller->register($app);

    expect(ClientFence\AppClient::CORE_PAGES['staff-sign-in'] ?? null)->toBe('client')
        ->and($routes)->toContain('/staff-sign-in/:code');
});

test('"Log in as client" for a client of another host: a one-time address there, used once, on that host only', function (): void {
    $world = staffSites();
    $client = new Client();
    (new ReflectionProperty(Client::class, 'id'))->setValue($client, 5);
    $clients = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class);
    $clients->allows('find')->with(5)->andReturn($client);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getRepository')->with(Client::class)->andReturn($clients);
    $world->di['em'] = $em;
    // The app's logger takes printf arguments, as StaffSignIn's log line does.
    $world->di['logger'] = new ClientFence\Log();
    $world->di['session']->shouldReceive('set')->with('client_id', 5)->once();

    $link = StaffSignIn::link($world->di, 5, 1, '/invoice');
    $code = substr((string) $link, strlen('https://b.example.test/staff-sign-in/'));
    // On the staff host (the primary site) the code works not.
    $other = StaffSignIn::link($world->di, 5, 1, '/');
    $otherCode = substr((string) $other, -64);
    $onPrimary = StaffSignIn::redeem($world->di, $otherCode);
    $ownHost = StaffSignIn::link($world->di, 6, 1, '/');
    $world->di['site'] = new Site('https://b.example.test/', 'b.example.test', 'shop/b');

    expect($link)->toStartWith('https://b.example.test/staff-sign-in/')
        ->and($code)->toMatch('/^[a-f0-9]{64}$/')
        ->and($ownHost)->toBeNull()
        ->and($onPrimary)->toBeNull()
        // Refused once is used up.
        ->and(StaffSignIn::redeem($world->di, $otherCode))->toBeNull()
        ->and(StaffSignIn::redeem($world->di, $code))->toBe('/invoice')
        ->and(StaffSignIn::redeem($world->di, $code))->toBeNull();
});

test('"Log in as client" stays on this host without a site module, for a client of this host, and (said) when the client\'s site is not served', function (): void {
    $world = staffSites();
    $world->db->update('client', ['site' => 'shop/c'], ['id' => 5]);

    expect(StaffSignIn::link(container(), 5, 1, '/'))->toBeNull()
        ->and(StaffSignIn::link($world->di, 6, 1, '/'))->toBeNull()
        ->and($world->system->messages)->toBe([])
        ->and(StaffSignIn::link($world->di, 5, 1, '/'))->toBeNull()
        ->and($world->system->messages)->toBe(['The client\'s site is not available now, so you are signed in as the client on this site.'])
        ->and(StaffSignIn::redeem(container(), str_repeat('a', 64)))->toBeNull();
});

test('a one-time sign-in address no longer works after its time', function (): void {
    $world = staffSites();
    $code = substr((string) StaffSignIn::link($world->di, 5, 1, '/'), -64);
    $item = $world->di['cache']->getItem('staff_sign_in.' . hash('sha256', $code));
    $item->set(['expires' => time() - 1] + $item->get());
    $world->di['cache']->save($item);
    $world->di['site'] = new Site('https://b.example.test/', 'b.example.test', 'shop/b');

    expect(StaffSignIn::redeem($world->di, $code))->toBeNull();
});

test('only whole path segments of the admin prefix are the admin area', function (string $path, bool $admin): void {
    expect(ADMIN_PREFIX)->toBe('/admin')
        // index.php first sends another spelling on to the page's own address.
        ->and(ClientFence\Url::inAdminArea(ClientFence\Url::ownPath($path) ?? $path))->toBe($admin);
})->with([
    'the prefix' => ['/admin', true],
    'a page under it' => ['/admin/client/manage/5', true],
    'a query on it' => ['/admin?x=1', true],
    'another case' => ['/ADMIN/order', true],
    'a client page that starts with it' => ['/admin-sign-in/abc', false],
    'a longer word' => ['/administrator', false],
    'a client page' => ['/order', false],
]);

test('only another spelling of a page is sent on to its own address', function (string $path, ?string $own): void {
    expect(ClientFence\Url::ownPath($path))->toBe($own);
})->with([
    ['/admin', null], ['/admin/order', null], ['/order', null], ['/', null], ['/ad', null], ['/ADMINISTRATOR', null], ['/Admin-sign-in/abc', null], ['/index.php', null],
    ['/Admin', '/admin'], ['/ADMIN/Order/5', '/admin/Order/5'], ['/index.php/invoice', '/invoice'], ['/index.php//evil.test', '//evil.test'],
]);

/** Signs staff member #3 in (a Super Administrator with `$super`): the site module may limit its sites (Site::staffSites()). */
function staffSignedIn(object $world, bool $super = false): void
{
    $admin = new Model_Admin();
    $admin->loadBean(new Tests\Helpers\DummyBean());
    $admin->id = 3;
    $auth = Mockery::mock();
    $auth->allows('isAdminLoggedIn')->andReturn(true);
    $staff = Mockery::mock();
    $staff->allows('isSuperAdministrator')->with(3)->andReturn($super);
    $staff->allows('checkPermissionsAndThrowException');
    // A second sign-in in one test replaces the first (Pimple keeps a service it has handed out unless it is unset).
    unset($world->di['auth'], $world->di['loggedin_admin']);
    $world->di['auth'] = $auth;
    $world->di['loggedin_admin'] = $admin;
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'staff' ? $staff : $services($name, $sub));
}

test('staff kept to site B: the order and invoice lists and their counts keep to its records, before pagination', function (): void {
    $world = staffSites();
    $world->db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id INTEGER, title TEXT)');
    // Order 3 and invoice 2 of client 6, on the primary site.
    $world->db->insert('client_order', ['id' => 3, 'client_id' => 6]);
    $world->db->insert('invoice', ['id' => 2, 'client_id' => 6]);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $orders = new ClientFence\Mod\Order\Service();
    $orders->setDi($world->di);
    $invoices = new ClientFence\Mod\Invoice\Service();
    $invoices->setDi($world->di);
    $ids = fn (array $query): array => array_map(intval(...), $world->db->fetchFirstColumn($query[0], $query[1]));
    $filter = fn (mixed $value): array => [Site::FILTER => Site::staffFilter($world->di, $value)];

    expect(Site::staffSites($world->di, 'view'))->toBe(['shop/b'])
        ->and($world->shop->asked)->toBe([[3, null, 'view'], [3, 'shop/b', 'view']])
        ->and($ids($orders->getSearchQuery($filter(null))))->toBe([2, 1])
        ->and($ids($orders->getSearchQuery($filter(Site::PRIMARY))))->toBe([])
        ->and($ids($invoices->getSearchQuery($filter(null))))->toBe([1])
        // The status counts: only site B's two orders and one invoice.
        ->and(array_map(intval(...), $world->db->fetchFirstColumn('SELECT id FROM client_order WHERE ' . Site::staffSql($world->di, 'order', 'client_order') . ' ORDER BY id')))->toBe([1, 2])
        ->and(array_map(intval(...), $world->db->fetchFirstColumn('SELECT id FROM client WHERE ' . Site::staffSql($world->di, 'client', 'client'))))->toBe([5]);
});

test('no limit for staff the module answers null for, for Super Administrators and without staff; a failing module closes the site', function (): void {
    $world = staffSites();
    staffSignedIn($world);
    $none = Site::staffSites($world->di, 'view');
    $world->di['request_cache'] = new ArrayObject();
    $world->shop->staff = fn (?string $key): bool => throw new RuntimeException('down');
    $failing = Site::staffSites($world->di, 'act');
    $world->di['request_cache'] = new ArrayObject();
    staffSignedIn($world, super: true);

    expect($none)->toBeNull()
        ->and($failing)->toBe([])
        ->and(Site::staffSites($world->di, 'view'))->toBeNull()
        ->and(Site::staffSites(staffSites()->di, 'view'))->toBeNull()
        ->and(Site::staffFilter($world->di, null))->toBeNull();
});

test('a site that cannot be served now (retired) is still asked by its key: the staff member\'s rights decide', function (): void {
    $world = staffSites();
    $world->shop->down = true;
    staffSignedIn($world);
    $open = Site::staffSites($world->di, 'view');
    $world->di['request_cache'] = new ArrayObject();
    $world->shop->asked = [];
    // Rights on the primary site only, none on the retired site B.
    $world->shop->staff = fn (?string $key): bool => $key === null;

    expect($open)->toBeNull()
        ->and(Site::staffSites($world->di, 'view'))->toBe([null])
        ->and($world->shop->asked)->toBe([[3, null, 'view'], [3, 'shop/b', 'view']])
        ->and(Site::staffMayOpen($world->di, 'order', 1, 'view'))->toBeFalse();
});

test('an admin call on a record of a closed site is refused; a shared client is viewed through its site B records, not changed', function (): void {
    $world = staffSites();
    $world->db->insert('client_order', ['id' => 3, 'client_id' => 6]);
    // View on site B only, act nowhere.
    $world->shop->staff = fn (?string $key, string $operation): bool => $key === 'shop/b' && $operation === 'view';
    staffSignedIn($world);
    $check = fn (string $mod, string $method, array $data): bool => (function () use ($world, $mod, $method, $data): bool {
        try {
            ClientFence\Api\StaffSiteCheck::check($world->di, $mod, $method, $data);

            return true;
        } catch (InformationException) {
            return false;
        }
    })();

    expect($check('order', 'get', ['id' => 2]))->toBeTrue()
        ->and($check('order', 'get', ['id' => 3]))->toBeFalse()
        ->and($check('order', 'update', ['id' => 2]))->toBeFalse()
        // Client 6 is the primary site's, with order 2 on site B.
        ->and($check('client', 'get', ['id' => 6]))->toBeTrue()
        ->and($check('order', 'get_list', ['client_id' => 6]))->toBeTrue()
        ->and($check('servicehosting', 'account_get', ['order_id' => 3]))->toBeFalse()
        ->and($check('support', 'batch_delete', ['ids' => [1]]))->toBeFalse()
        ->and($check('support', 'ticket_get', ['id' => 1]))->toBeTrue()
        ->and($check('order', 'export_csv', []))->toBeFalse()
        ->and($check('order', 'batch_suspend_expired', []))->toBeFalse()
        // Order 9 does not exist: its own lookup says so.
        ->and($check('order', 'get', ['id' => 9]))->toBeTrue();
});

test('a new record goes on a site the staff member may act on: the chosen one, else the client\'s own', function (): void {
    $world = staffSites();
    // Order 3 of client 6 on the primary site; cancellation requests 1 (order 3) and 2 (order 2, site B).
    $world->db->insert('client_order', ['id' => 3, 'client_id' => 6]);
    $world->db->executeStatement('CREATE TABLE client_order_cancel_request (id INTEGER PRIMARY KEY, client_order_id INTEGER)');
    $world->db->insert('client_order_cancel_request', ['id' => 1, 'client_order_id' => 3]);
    $world->db->insert('client_order_cancel_request', ['id' => 2, 'client_order_id' => 2]);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $check = fn (string $method, array $data): bool => (function () use ($world, $method, $data): bool {
        try {
            ClientFence\Api\StaffSiteCheck::check($world->di, explode('_', $method, 2)[0], explode('_', $method, 2)[1], $data);

            return true;
        } catch (InformationException) {
            return false;
        }
    })();

    // Client 6 is the primary site's; client 5 site B's.
    expect($check('order_create', ['client_id' => 6]))->toBeFalse()
        ->and($check('order_create', ['client_id' => 6, 'site' => 'shop/b']))->toBeTrue()
        ->and($check('order_create', ['client_id' => 5]))->toBeTrue()
        // The price New Invoice suggests is of the site the invoice goes on.
        ->and($check('invoice_product_price', ['product_id' => 1, 'client_id' => 6]))->toBeFalse()
        ->and($check('invoice_product_price', ['product_id' => 1, 'client_id' => 5]))->toBeTrue()
        ->and($check('support_ticket_create', ['client_id' => 5, 'site' => Site::PRIMARY]))->toBeFalse()
        ->and($check('client_create', ['site' => 'shop/b']))->toBeTrue()
        ->and($check('client_create', []))->toBeFalse()
        // Moving order 2 (site B) into a client changes that client: act on its own site.
        ->and($check('order_move_client', ['id' => 2, 'client_id' => 6]))->toBeFalse()
        ->and($check('order_move_client', ['id' => 2, 'client_id' => 5]))->toBeTrue()
        // A cancellation request is checked as its order.
        ->and($check('order_cancel_request_accept', ['id' => 1]))->toBeFalse()
        ->and($check('order_cancel_request_stop', ['id' => 2]))->toBeTrue()
        ->and($check('order_cancel_request_accept', ['id' => 9]))->toBeTrue()
        // Sending a client mail uses its site's sender: act on the client's own site.
        ->and($check('email_send', ['client_id' => 6, 'to' => 'x@example.test']))->toBeFalse()
        ->and($check('email_send', ['client_id' => 5, 'to' => 'x@example.test']))->toBeTrue();
});

test('staff cannot download a file belonging to a client outside their sites', function (string $table, string $files): void {
    $world = staffSites();
    $world->shop->staff = fn (?string $key): bool => $key === null;
    staffSignedIn($world);
    $world->db->executeStatement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, client_id INTEGER, stored_name TEXT, name TEXT)");
    $world->db->insert($table, ['id' => 1, 'client_id' => 5, 'stored_name' => 'stored', 'name' => 'file.pdf']);
    $filesystem = Mockery::mock(Symfony\Component\Filesystem\Filesystem::class);
    $filesystem->allows('exists')->andReturn(true);
    $world->di['filesystem'] = $filesystem;

    expect(fn () => $files::download($world->di, 1))->toThrow(function (InformationException $e): void {
        expect($e->getCode())->toBe(404)->and($e->getMessage())->toBe('File not found');
    });
})->with([
    'client file' => ['client_file', ClientFence\Mod\Client\Files::class],
    'ID document' => ['client_id_document', ClientFence\Mod\Client\IdDocuments::class],
]);

test('staff may send a template email only to a client on a site where they can act', function (): void {
    $world = staffSites();
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $send = fn (int $id) => ClientFence\Api\StaffSiteCheck::check($world->di, 'email', 'template_send', ['to_client' => $id]);

    expect(fn () => $send(6))->toThrow(InformationException::class, 'You cannot work on this site.')
        ->and($send(5))->toBeNull();
});

test('a waiting invoice has no move flag for staff restricted to some sites', function (): void {
    $world = staffSites();
    $world->shop->down = true;
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 1;
    $invoice->status = Model_Invoice::STATUS_CANCELED;
    $world->di['db']->allows('getExistingModelById')->with('Invoice', 1, 'Invoice was not found')->andReturn($invoice);
    $service = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $service->allows('toApiArray')->andReturn([]);
    $api = new ClientFence\Mod\Invoice\Api\Admin();
    $api->setDi($world->di);
    $api->setIdentity($world->di['loggedin_admin']);
    $api->setService($service);

    expect($api->get(['id' => 1])['site_waiting'])->toBeFalse();
});

test('the client and ticket lists keep to the staff member\'s sites in their Doctrine query', function (): void {
    $world = staffSites();
    $world->di['em'] = $em = staffSitesEm($world->db);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $clients = fn (): array => array_map(intval(...), array_column($em->createQuery('SELECT c.id FROM ' . Client::class . ' c ORDER BY c.id')->getScalarResult(), 'id'));
    $tickets = fn (): array => array_map(intval(...), array_column($em->createQuery('SELECT t.id FROM ' . ClientFence\Mod\Support\Entity\SupportTicket::class . ' t ORDER BY t.id')->getScalarResult(), 'id'));

    expect(Site::filtered($world->di, Site::staffFilter($world->di, null), 'client', $clients))->toBe([5])
        ->and(Site::filtered($world->di, Site::staffFilter($world->di, null), 'ticket', $tickets))->toBe([1])
        ->and(Site::filtered($world->di, Site::staffFilter($world->di, 'shop/b'), 'ticket', $tickets))->toBe([1])
        ->and(Site::filtered($world->di, Site::staffFilter($world->di, Site::PRIMARY), 'ticket', $tickets))->toBe([]);
});

test('the client picker offers the clients of the staff member\'s sites only', function (): void {
    $world = staffSites();
    $world->di['em'] = $em = staffSitesEm($world->db);
    $clients = new ClientFence\Mod\Client\Service();
    $clients->setDi($world->di);
    // The repository's own client query, reading the ids only (the test table has no other client columns).
    $repository = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class);
    $repository->allows('getIdNamePairs')->andReturnUsing(fn (): array => array_fill_keys(array_map(intval(...), array_column($em->createQuery('SELECT c.id FROM ' . Client::class . ' c ORDER BY c.id')->getScalarResult(), 'id')), ''));
    (new ReflectionProperty($clients, 'clientRepository'))->setValue($clients, $repository);
    $all = array_keys($clients->getPairs([]));
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);

    expect($all)->toBe([5, 6])
        ->and(array_keys($clients->getPairs([])))->toBe([5]);
});

test('the Stats figures count the staff member\'s sites only, a client once on its own site', function (): void {
    $world = staffSites();
    $world->db->executeStatement('ALTER TABLE client ADD COLUMN country TEXT');
    $world->db->update('client', ['country' => 'NL'], ['id' => 5]);
    $world->db->update('client', ['country' => 'DE'], ['id' => 6]);
    $stats = new ClientFence\Mod\Stats\Service();
    $stats->setDi($world->di);
    $all = $stats->getClientCountries([]);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);

    ksort($all);

    expect($all)->toEqual(['DE' => 1, 'NL' => 1])
        ->and($stats->getClientCountries([]))->toEqual(['NL' => 1]);
});

test('Suspend all on a client suspends only the orders of the sites the staff member may act on', function (): void {
    $world = staffSites();
    $world->db->executeStatement('ALTER TABLE client_order ADD COLUMN title TEXT');
    $world->db->executeStatement("ALTER TABLE client_order ADD COLUMN status TEXT DEFAULT 'active'");
    $world->db->executeStatement('ALTER TABLE client_order ADD COLUMN group_master INTEGER DEFAULT 1');
    // Order 2 of client 6 is on site B, order 3 on the primary site.
    $world->db->insert('client_order', ['id' => 3, 'client_id' => 6]);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $done = [];
    $api = Mockery::mock(ClientFence\Mod\Order\Api\Admin::class)->makePartial();
    $api->setDi($world->di);
    $api->allows('suspend')->andReturnUsing(function (array $data) use (&$done): bool {
        $done[] = (int) $data['id'];

        return true;
    });

    $result = $api->client_services_action(['client_id' => 6, 'action' => 'suspend']);

    // Order 3 is left out, not named among the failures.
    expect($done)->toBe([2])
        ->and($result)->toBe(['done' => 1, 'failed' => []]);
});

test('the Ratings and Feedback report shows the tickets of the staff member\'s sites only', function (): void {
    $world = staffSites();
    $world->di['em'] = staffSitesEm($world->db);
    $world->db->executeStatement('ALTER TABLE support_ticket ADD COLUMN subject TEXT');
    $world->db->executeStatement('CREATE TABLE admin (id INTEGER PRIMARY KEY, name TEXT)');
    $world->db->executeStatement('CREATE TABLE ' . ClientFence\Mod\Support\TicketFeedback::RATINGS . ' (message_id INTEGER PRIMARY KEY, ticket_id INTEGER, admin_id INTEGER, rating INTEGER, rated_at TEXT)');
    $world->db->executeStatement('CREATE TABLE ' . ClientFence\Mod\Support\TicketFeedback::FEEDBACK . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, ticket_id INTEGER, admin_id INTEGER, rating INTEGER, comments TEXT, created_at TEXT)');
    $now = date('Y-m-d H:i:s');
    // Ticket 1 is on site B (client 5), ticket 2 on the primary site.
    foreach ([1, 2] as $ticket) {
        $world->db->insert(ClientFence\Mod\Support\TicketFeedback::RATINGS, ['message_id' => $ticket, 'ticket_id' => $ticket, 'admin_id' => 1, 'rating' => 5, 'rated_at' => $now]);
        $world->db->insert(ClientFence\Mod\Support\TicketFeedback::FEEDBACK, ['ticket_id' => $ticket, 'admin_id' => 1, 'rating' => 4, 'comments' => 'Ticket ' . $ticket, 'created_at' => $now]);
    }
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);

    $report = ClientFence\Mod\Support\TicketFeedback::report($world->di, '90');

    expect(array_column($report['comments'], 'ticket_id'))->toBe([1])
        ->and($report['ratings'][0]['total'])->toBe(1)
        ->and($report['feedback'][0]['total'])->toBe(1);
});

test('a shared client\'s summary counts the records of the staff member\'s sites only', function (): void {
    $world = staffSites();
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    // Worked out on the test tables, then the summary's own queries are caught.
    Site::staffSites($world->di, 'view');
    Site::staffSql($world->di, 'order', 'client_order');
    $queries = [];
    $db = Mockery::mock(Doctrine\DBAL\Connection::class);
    $db->allows('fetchAssociative')->andReturn(['currency' => 'USD']);
    $db->allows('fetchAllAssociative')->andReturnUsing(function (string $sql) use (&$queries): array {
        $queries[] = $sql;

        return [];
    });
    $db->allows('fetchOne')->andReturnUsing(function (string $sql) use (&$queries): int {
        $queries[] = $sql;

        return 0;
    });
    $world->di['dbal'] = $db;
    $product = Mockery::mock();
    $product->allows('getTypes')->andReturn([]);
    $invoice = Mockery::mock();
    $invoice->allows('getFreeCredit')->andReturn(0.0);
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $name = '', string $sub = ''): object => match (strtolower($name)) {
        'product' => $product,
        'invoice' => $invoice,
        default => $services($name, $sub),
    });
    $clients = new ClientFence\Mod\Client\Service();
    $clients->setDi($world->di);

    $clients->summary(6);

    // Invoices, services, recurring amounts, open quotes and open tickets.
    expect($queries)->toHaveCount(5)
        ->and(array_filter($queries, fn (string $sql): bool => !str_contains($sql, "IN ('shop/b')")))->toBe([]);
});

test('the payments, subscriptions and sent emails staff list keep to their sites (a client\'s tabs too)', function (): void {
    $world = staffSites();
    $world->di['em'] = $em = staffSitesEm($world->db);
    $world->db->insert('invoice', ['id' => 2, 'client_id' => 6]);
    $world->db->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, gateway_id INTEGER, txn_id TEXT, ipn TEXT, txn_status TEXT, error TEXT, currency TEXT, amount REAL, type TEXT, status TEXT, client_id INTEGER)');
    $world->db->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, name TEXT)');
    $world->db->executeStatement('CREATE TABLE subscription (id INTEGER PRIMARY KEY, client_id INTEGER, rel_type TEXT, rel_id INTEGER)');
    $world->db->executeStatement('CREATE TABLE activity_client_email (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    // Invoice 1 is on site B (client 5), invoice 2 on the primary site (client 6); so are their payment, subscription and email.
    foreach ([1, 2] as $id) {
        $world->db->executeStatement('INSERT INTO "transaction" (id, invoice_id, status) VALUES (?, ?, ?)', [$id, $id, 'processed']);
        $world->db->insert('subscription', ['id' => $id, 'client_id' => $id + 4, 'rel_type' => 'invoice', 'rel_id' => $id]);
    }
    // Payments 3 (client 5, site B), 4 (client 6, the primary site) and 5 (no client) have no invoice (CF-414).
    foreach ([3 => 5, 4 => 6, 5 => null] as $id => $client) {
        $world->db->executeStatement('INSERT INTO "transaction" (id, client_id, status) VALUES (?, ?, ?)', [$id, $client, 'processed']);
    }
    // Subscriptions 3 (client 5, site B) and 4 (client 6, the primary site) were made by staff without an invoice.
    $world->db->insert('subscription', ['id' => 3, 'client_id' => 5]);
    $world->db->insert('subscription', ['id' => 4, 'client_id' => 6]);
    $world->db->insert('activity_client_email', ['id' => 1, 'client_id' => 5, 'site' => 'shop/b']);
    $world->db->insert('activity_client_email', ['id' => 2, 'client_id' => 6]);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $transactions = new ClientFence\Mod\Invoice\ServiceTransaction();
    $transactions->setDi($world->di);
    $subscriptions = new ClientFence\Mod\Invoice\ServiceSubscription();
    $subscriptions->setDi($world->di);
    $ids = fn (array $query): array => array_map(intval(...), $world->db->fetchFirstColumn($query[0], $query[1]));
    $emails = fn (): array => array_map(intval(...), array_column($em->createQuery('SELECT e.id FROM ' . ClientFence\Mod\Email\Entity\ActivityClientEmail::class . ' e ORDER BY e.id')->getScalarResult(), 'id'));

    // SQLite needs the table name "transaction" quoted; MySQL does not.
    [$sql, $params] = $transactions->getSearchQuery([]);

    // The status counts of the Transactions page, run as the list.
    $counted = null;
    $world->di['db']->allows('getAll')->andReturnUsing(function (string $sql) use (&$counted): array {
        $counted = $sql;

        return [];
    });
    $transactions->counter();

    expect($ids([str_replace('FROM transaction as m', 'FROM "transaction" as m', $sql), $params]))->toBe([3, 1])
        ->and($world->db->fetchAllKeyValue(str_replace('FROM transaction m', 'FROM "transaction" m', (string) $counted)))->toEqual(['processed' => 2])
        ->and($ids($subscriptions->getSearchQuery([])))->toBe([3, 1])
        ->and(Site::filtered($world->di, Site::staffFilter($world->di, null), 'activity_client_email', $emails))->toBe([1]);
});

test('calls on a row of another table are checked as its record; whole-account and every-site calls are refused to staff kept to some sites', function (): void {
    $world = staffSites();
    $world->db->executeStatement('CREATE TABLE support_ticket_note (id INTEGER PRIMARY KEY, support_ticket_id INTEGER)');
    $world->db->executeStatement('CREATE TABLE subscription (id INTEGER PRIMARY KEY, rel_id INTEGER, sid TEXT, client_id INTEGER)');
    $world->db->executeStatement('CREATE TABLE activity_client_email (id INTEGER PRIMARY KEY, site TEXT)');
    // Note 1 on ticket 1 (site B), note 2 on ticket 2 (primary); email 1 built on site B, email 2 on the primary site.
    $world->db->insert('support_ticket_note', ['id' => 1, 'support_ticket_id' => 1]);
    $world->db->insert('support_ticket_note', ['id' => 2, 'support_ticket_id' => 2]);
    $world->db->insert('subscription', ['id' => 1, 'rel_id' => 1, 'sid' => 'sub_1']);
    // Without an invoice: subscription 2 of client 6 (the primary site), 3 of client 5 (site B).
    $world->db->insert('subscription', ['id' => 2, 'client_id' => 6]);
    $world->db->insert('subscription', ['id' => 3, 'client_id' => 5]);
    $world->db->insert('activity_client_email', ['id' => 1, 'site' => 'shop/b']);
    $world->db->insert('activity_client_email', ['id' => 2]);
    $world->db->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER)');
    $world->db->executeStatement('INSERT INTO "transaction" (id, invoice_id) VALUES (1, 1)');
    // Payment 2 is matched to no invoice: the primary site's.
    $world->db->executeStatement('INSERT INTO "transaction" (id, invoice_id) VALUES (2, NULL)');
    // Invoice 2 of client 6: the primary site's.
    $world->db->insert('invoice', ['id' => 2, 'client_id' => 6]);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $check = fn (string $mod, string $method, array $data): bool => (function () use ($world, $mod, $method, $data): bool {
        try {
            ClientFence\Api\StaffSiteCheck::check($world->di, $mod, $method, $data);

            return true;
        } catch (InformationException) {
            return false;
        }
    })();

    expect($check('support', 'note_delete', ['id' => 1]))->toBeTrue()
        ->and($check('support', 'note_delete', ['id' => 2]))->toBeFalse()
        ->and($check('email', 'email_get', ['id' => 1]))->toBeTrue()
        ->and($check('email', 'email_get', ['id' => 2]))->toBeFalse()
        ->and($check('email', 'batch_delete', ['ids' => [1, 2]]))->toBeFalse()
        ->and($check('invoice', 'subscription_get', ['id' => 1]))->toBeTrue()
        ->and($check('invoice', 'subscription_get', ['sid' => 'sub_1']))->toBeFalse()
        ->and($check('invoice', 'statement_pdf', ['client_id' => 5]))->toBeFalse()
        ->and($check('massmailer', 'get_list', []))->toBeFalse()
        ->and($check('client', 'login_history_get_list', ['client_id' => 5]))->toBeTrue()
        // The Transactions page: the list keeps to the sites in its SQL; a payment is checked as its invoice (1: site B).
        ->and($check('invoice', 'transaction_get_list', []))->toBeTrue()
        ->and($check('invoice', 'transaction_get', ['id' => 1]))->toBeTrue()
        ->and($check('invoice', 'transaction_process_all', []))->toBeFalse()
        ->and($check('invoice', 'transaction_get_statuses', []))->toBeTrue()
        ->and($check('invoice', 'transaction_get_statuses_pairs', []))->toBeTrue()
        ->and($check('invoice', 'transaction_get', ['id' => 2]))->toBeFalse()
        // Client 6 is the primary site's; its order 2 on site B opens its profile, not its own subscription.
        ->and($check('invoice', 'subscription_get', ['id' => 2]))->toBeFalse()
        ->and($check('invoice', 'subscription_get', ['id' => 3]))->toBeTrue()
        // A subscription without an invoice is changed by those who may act on its client's site.
        ->and($check('invoice', 'subscription_update', ['id' => 2]))->toBeFalse()
        ->and($check('invoice', 'subscription_update', ['id' => 3]))->toBeTrue()
        // Moving a waiting record to the main site takes it off the staff member's sites: open to all-site staff only.
        ->and($check('invoice', 'move_to_main_site', ['id' => 1]))->toBeFalse()
        ->and($check('invoice', 'move_to_main_site', ['id' => 2]))->toBeFalse()
        ->and($check('email', 'queue_move_to_main_site', ['id' => 1]))->toBeFalse();

    // Staff open to the primary site only may open and process the payment matched to no invoice.
    $world->di['request_cache'] = new ArrayObject();
    $world->shop->staff = fn (?string $key): bool => $key === null;
    expect($check('invoice', 'transaction_get', ['id' => 2]))->toBeTrue()
        ->and($check('invoice', 'transaction_process', ['id' => 2]))->toBeTrue()
        ->and($check('invoice', 'transaction_get', ['id' => 1]))->toBeFalse();
});

test('the dashboard\'s latest orders are the staff member\'s sites\' only', function (): void {
    $world = staffSites();
    $world->di['em'] = staffSitesEm($world->db);
    $world->db->executeStatement('ALTER TABLE client_order ADD COLUMN created_at TEXT');
    $world->db->executeStatement('ALTER TABLE client_order ADD COLUMN group_master INTEGER DEFAULT 1');
    // Order 3 of client 6 on the primary site.
    $world->db->insert('client_order', ['id' => 3, 'client_id' => 6]);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $orderModule = Mockery::mock();
    $orderModule->allows('getConfig')->andReturn(['show_addons' => true]);
    $modules = $world->di['mod'];
    $world->di['mod'] = $world->di->protect(fn (string $name): object => $name === 'order' ? $orderModule : $modules($name));
    $orders = Mockery::mock();
    $orders->allows('getBatchForApi')->andReturnUsing(fn (array $ids): array => $ids);
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'order' ? $orders : $services($name, $sub));
    $api = new ClientFence\Mod\Clientfence\Api\Admin();
    $api->setDi($world->di);

    expect($api->dashboard_latest_orders())->toBe([2, 1]);
});

test('the dashboard alerts count the staff member\'s sites only', function (): void {
    $world = staffSites();
    foreach (['status TEXT', 'unpaid_invoice_id INTEGER', 'group_master INTEGER DEFAULT 1', 'price REAL', 'discount REAL'] as $column) {
        $world->db->executeStatement("ALTER TABLE client_order ADD COLUMN {$column}");
    }
    $world->db->executeStatement('ALTER TABLE invoice ADD COLUMN status TEXT');
    $world->db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id TEXT)');
    $world->db->executeStatement('CREATE TABLE client_order_hold (id INTEGER PRIMARY KEY, client_order_id INTEGER, status TEXT)');
    // Site B, all pending setup: order 1 paid (counted), order 2 with its invoice unpaid, order 4 an add-on, order 5
    // waiting for review, order 6 whose invoice was deleted, order 7 whose invoice was refunded, order 8 free (counted);
    // order 3 waiting for review on the primary site.
    $world->db->executeStatement("UPDATE client_order SET status = 'pending_setup', price = 10");
    $world->db->update('client_order', ['unpaid_invoice_id' => 1], ['id' => 2]);
    foreach ([3 => ['client_id' => 6], 4 => ['group_master' => 0], 5 => [], 6 => [], 7 => [], 8 => ['price' => 5, 'discount' => 5]] as $id => $row) {
        $world->db->insert('client_order', $row + ['id' => $id, 'client_id' => 5, 'status' => 'pending_setup', 'price' => 10]);
    }
    $world->db->insert('invoice', ['id' => 10, 'client_id' => 5, 'status' => 'paid']);
    $world->db->insert('invoice', ['id' => 11, 'client_id' => 5, 'status' => 'refunded']);
    $world->db->insert('invoice_item', ['invoice_id' => 10, 'type' => 'order', 'rel_id' => '1']);
    $world->db->insert('invoice_item', ['invoice_id' => 11, 'type' => 'order', 'rel_id' => '7']);
    $world->db->insert('client_order_hold', ['client_order_id' => 5, 'status' => 'held']);
    $world->db->insert('client_order_hold', ['client_order_id' => 3, 'status' => 'held']);
    $world->db->insert('client_order_hold', ['client_order_id' => 1, 'status' => 'approved']);
    // Order 6 of site B waits to be cancelled (counted), order 7 was stopped, order 3 is on the primary site.
    $world->db->executeStatement('CREATE TABLE client_order_cancel_request (id INTEGER PRIMARY KEY, client_order_id INTEGER, status TEXT)');
    foreach ([6 => 'pending', 7 => 'stopped', 3 => 'pending'] as $id => $status) {
        $world->db->insert('client_order_cancel_request', ['client_order_id' => $id, 'status' => $status]);
    }
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);
    $queries = [];
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    // The order counts run on the SQLite tables; the other counts use MySQL date functions.
    $connection->allows('fetchOne')->andReturnUsing(function (string $sql) use (&$queries, $world): int {
        $queries[] = $sql;

        return str_contains($sql, 'client_order_hold') || str_contains($sql, 'client_order_cancel_request') ? (int) $world->db->fetchOne($sql) : 0;
    });
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getConnection')->andReturn($connection);
    $world->di['em'] = $em;
    $system = Mockery::mock();
    $system->allows('getParamValue')->andReturn(null);
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'system' ? $system : $services($name, $sub));
    $api = new ClientFence\Mod\Clientfence\Api\Admin();
    $api->setDi($world->di);

    $out = $api->dashboard_get();

    // Expiring domains, orders to set up, orders waiting for review, cancellation requests and overdue invoices; the email queue count is the install's.
    expect($queries)->toHaveCount(6)
        ->and($queries[0])->toContain("IN ('shop/b')")
        ->and($queries[1])->toContain("IN ('shop/b')")
        ->and($queries[2])->toContain("IN ('shop/b')")
        ->and($queries[3])->toContain("IN ('shop/b')")
        ->and($out['orders_to_setup'])->toBe(2)
        ->and($out['orders_held'])->toBe(1)
        ->and($out['orders_cancel_requests'])->toBe(1);

    // The Billing card adds up site B's invoices only, and the PayPal balance, one for all sites, is not shown.
    $connection->shouldReceive('fetchAssociative')->once()->with(Mockery::pattern("/FROM invoice\b.*IN \('shop\/b'\)/s"))->andReturn([]);
    $invoices = new ClientFence\Mod\Invoice\Api\Admin();
    $invoices->setDi($world->di);
    expect($api->dashboard_billing()['total'])->toBe(0.0)
        ->and($invoices->paypal_balances())->toBe([]);
});

test('the Orders page can list holds on the staff member’s sites only', function (): void {
    $world = staffSites();
    $world->di['em'] = staffSitesEm($world->db);
    foreach (['email'] as $column) {
        $world->db->executeStatement("ALTER TABLE client ADD COLUMN {$column} TEXT");
    }
    $world->db->executeStatement('ALTER TABLE client_order ADD COLUMN title TEXT');
    $world->db->executeStatement('CREATE TABLE client_order_hold (id INTEGER PRIMARY KEY, client_order_id INTEGER, client_id INTEGER, status TEXT)');
    $world->db->insert('client_order', ['id' => 3, 'client_id' => 6]);
    $world->db->insert('client_order_hold', ['id' => 1, 'client_order_id' => 2, 'client_id' => 6, 'status' => 'held']);
    $world->db->insert('client_order_hold', ['id' => 2, 'client_order_id' => 3, 'client_id' => 6, 'status' => 'held']);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);

    ClientFence\Api\StaffSiteCheck::check($world->di, 'order', 'hold_list', []);

    expect(array_map(intval(...), array_column(ClientFence\Mod\Order\Holds::heldList($world->di), 'id')))->toBe([1]);
});

test('a site viewer can read the support PIN on a shared client profile', function (): void {
    $world = staffSites();
    $world->shop->staff = fn (?string $key, string $operation): bool => $key === 'shop/b' && $operation === 'view';
    staffSignedIn($world);

    expect(fn () => ClientFence\Api\StaffSiteCheck::check($world->di, 'client', 'support_pin', ['id' => 6]))->not->toThrow(InformationException::class);
});

test('a site viewer can open the DNS zone and licence log of an order on that site', function (string $mod, string $method): void {
    $world = staffSites();
    $world->shop->staff = fn (?string $key, string $operation): bool => $key === 'shop/b' && $operation === 'view';
    staffSignedIn($world);

    expect(fn () => ClientFence\Api\StaffSiteCheck::check($world->di, $mod, $method, ['order_id' => 2]))->not->toThrow(InformationException::class);
})->with([['servicednshosting', 'zone'], ['servicelicense', 'check_log']]);

test('an export stays refused even when it names an open site’s client', function (): void {
    $world = staffSites();
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);

    expect(fn () => ClientFence\Api\StaffSiteCheck::check($world->di, 'client', 'export_csv', ['client_id' => 5]))->toThrow(InformationException::class);
});

test('staff cannot delete a balance line of a closed site’s client', function (): void {
    $world = staffSites();
    $world->db->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER)');
    $world->db->insert('client_balance', ['id' => 1, 'client_id' => 6]);
    $world->shop->staff = fn (?string $key): bool => $key === 'shop/b';
    staffSignedIn($world);

    expect(fn () => ClientFence\Api\StaffSiteCheck::check($world->di, 'client', 'balance_delete', ['id' => 1]))->toThrow(InformationException::class);
});
