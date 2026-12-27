<?php

declare(strict_types=1);

use ClientFence\Site;
use Symfony\Component\HttpFoundation\Request;

use function Tests\Helpers\container;

/** A test module's service that answers site() with `$answer($host)` and remembers the hosts it was asked. */
function siteProvider(callable $answer): object
{
    return new class($answer) {
        /** @var list<string> */
        public array $asked = [];

        public function __construct(private readonly mixed $answer)
        {
        }

        public function site(string $host): mixed
        {
            $this->asked[] = $host;

            return ($this->answer)($host);
        }
    };
}

/**
 * A container whose switched-on modules are `$providers` (they declare "sites": true) and `$others` (they do not),
 * name => service.
 */
function siteDi(array $providers, array $others = []): Pimple\Container
{
    $di = container();
    $modules = $providers + $others;
    ksort($modules);
    $extension = Mockery::mock();
    $extension->shouldReceive('getCoreAndActiveModules')->andReturn(array_keys($modules));
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'extension' ? $extension : $modules[$name]);
    $di['mod'] = $di->protect(function (string $name) use ($providers): object {
        $mod = Mockery::mock(ClientFence\Module::class);
        $mod->shouldReceive('hasManifest')->andReturn(true);
        $mod->shouldReceive('getManifest')->andReturn(['id' => $name] + (isset($providers[$name]) ? ['sites' => true] : []));
        $mod->shouldReceive('cannotRun')->andReturn(null);

        return $mod;
    });

    return $di;
}

function shopSite(string $key = 'shop'): Site
{
    return new Site('https://shop.example.test/', 'shop.example.test', $key);
}

/** shopSite() as the core keeps it: its key names the module that answered. */
function servedShop(string $module = 'shop', string $key = 'shop'): Site
{
    return shopSite($module . '/' . $key);
}

test('the primary site is the portal URL: in the console, on the portal host and on a host no module serves', function (): void {
    $shop = siteProvider(fn (string $host): ?Site => $host === 'shop.example.test' ? shopSite() : null);
    $di = siteDi(['shop' => $shop]);
    $malformed = Request::create(SYSTEM_URL);
    $malformed->headers->set('HOST', 'bad host!');
    $primary = Site::primary();

    expect([$primary->url, $primary->host, $primary->key])->toBe([SYSTEM_URL, parse_url(SYSTEM_URL, PHP_URL_HOST), null])
        ->and(Site::current(null))->toEqual($primary)
        ->and(Site::current(container()))->toEqual($primary)
        ->and(Site::ofRequest(null))->toEqual($primary)
        ->and(Site::ofRequest(container()))->toEqual($primary)
        ->and(Site::resolve($di, null))->toEqual($primary)
        ->and(Site::resolve($di, Request::create(SYSTEM_URL . 'order')))->toEqual($primary)
        ->and(Site::resolve($di, $malformed))->toEqual($primary)
        ->and($shop->asked)->toBe([])
        ->and(Site::resolve($di, Request::create('https://unknown.example.test/')))->toEqual($primary)
        ->and($shop->asked)->toBe(['unknown.example.test'])
        ->and($di['logger']->calls)->toBe([]);
});

test('a switched-on module that declares "sites" serves its host; a module that does not declare it is not asked', function (): void {
    $other = siteProvider(fn (): never => throw new LogicException('asked'));
    $di = siteDi(['shop' => siteProvider(fn (string $host): ?Site => $host === 'shop.example.test' ? shopSite() : null)], ['client' => $other]);

    expect(Site::resolve($di, Request::create('https://SHOP.example.test/cart')))->toEqual(servedShop())
        ->and(Site::resolve($di, Request::create('http://shop.example.test/')))->toEqual(servedShop())
        ->and($other->asked)->toBe([])
        ->and($di['logger']->calls)->toBe([]);
});

test('a switched-on module with a broken manifest is left out; the other modules still answer', function (): void {
    $di = siteDi(['shop' => siteProvider(fn (string $host): ?Site => $host === 'shop.example.test' ? shopSite() : null)], ['broken' => siteProvider(fn (): never => throw new LogicException('asked'))]);
    $mod = $di['mod'];
    $di['mod'] = $di->protect(function (string $name) use ($mod): object {
        if ($name !== 'broken') {
            return $mod($name);
        }
        $broken = Mockery::mock(ClientFence\Module::class);
        $broken->shouldReceive('hasManifest')->andReturn(true);
        $broken->shouldReceive('cannotRun')->andReturn(null);
        $broken->shouldReceive('getManifest')->andThrow(new ClientFence\InformationException('Invalid manifest file for the :mod module', [':mod' => $name]));

        return $broken;
    });

    expect(Site::resolve($di, Request::create('https://www.example.test/')))->toEqual(Site::primary())
        ->and(Site::resolve($di, Request::create('https://shop.example.test/')))->toEqual(servedShop());
});

test('a module that fails to load is skipped, even with the unavailable exception: only site() can say a host is unavailable', function (): void {
    $di = siteDi(['alpha' => siteProvider(fn (): never => throw new LogicException('asked')), 'beta' => siteProvider(fn (): Site => shopSite('beta'))]);
    $load = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'alpha' ? throw new ClientFence\SiteUnavailableException('cannot load') : $load($name));

    expect(Site::resolve($di, Request::create('https://shop.example.test/'))->key)->toBe('beta/beta');
});

test('the first module by name that serves the host wins', function (): void {
    $gamma = siteProvider(fn (): Site => shopSite('gamma'));
    $di = siteDi(['gamma' => $gamma, 'beta' => siteProvider(fn (): Site => shopSite('beta')), 'alpha' => siteProvider(fn (): ?Site => null)]);

    expect(Site::resolve($di, Request::create('https://shop.example.test/'))->key)->toBe('beta/beta')
        ->and($gamma->asked)->toBe([]);
});

test('a module that fails or answers with a site that is not on the host is skipped, with a warning', function (Closure $answer, string $why): void {
    $di = siteDi(['alpha' => siteProvider($answer), 'beta' => siteProvider(fn (): Site => shopSite('beta'))]);

    expect(Site::resolve($di, Request::create('https://shop.example.test/'))->key)->toBe('beta/beta')
        ->and($di['logger']->calls)->toHaveCount(1)
        ->and($di['logger']->calls[0]['method'])->toBe('warning')
        ->and($di['logger']->calls[0]['params'][0])->toBe('The alpha module could not answer for the host shop.example.test: ' . $why);
})->with([
    'it throws' => [fn (): never => throw new RuntimeException('the database is down'), 'the database is down'],
    'another host' => [fn (): Site => new Site('https://other.example.test/', 'other.example.test', 'x'), 'it answered with a site that is not on that host'],
    'a URL on another host' => [fn (): Site => new Site('https://other.example.test/', 'shop.example.test', 'x'), 'it answered with a site that is not on that host'],
    'a URL on another port' => [fn (): Site => new Site('https://shop.example.test:8443/', 'shop.example.test', 'x'), 'it answered with a site that is not on that host'],
    'not http(s)' => [fn (): Site => new Site('ftp://shop.example.test/', 'shop.example.test', 'x'), 'it answered with a site that is not on that host'],
    'no trailing slash' => [fn (): Site => new Site('https://shop.example.test', 'shop.example.test', 'x'), 'it answered with a site that is not on that host'],
    'no key' => [fn (): Site => new Site('https://shop.example.test/', 'shop.example.test'), 'it answered with a site that is not on that host'],
    'not a site' => [fn (): string => 'https://shop.example.test/', 'it answered with a site that is not on that host'],
    'a fragment in the URL' => [fn (): Site => new Site('https://shop.example.test/#preview/', 'shop.example.test', 'x'), 'it answered with a site that is not on that host'],
    'a query in the URL' => [fn (): Site => new Site('https://shop.example.test/?a=/', 'shop.example.test', 'x'), 'it answered with a site that is not on that host'],
    'a backslash before the host' => [fn (): Site => new Site('https://other.example.test\\@shop.example.test/', 'shop.example.test', 'x'), 'it answered with a site that is not on that host'],
    'user info before the host' => [fn (): Site => new Site('https://other.example.test@shop.example.test/', 'shop.example.test', 'x'), 'it answered with a site that is not on that host'],
    'a key over 50 characters' => [fn (): Site => shopSite(str_repeat('k', 51)), 'it answered with a site that is not on that host'],
    'a key with an upper-case letter' => [fn (): Site => shopSite('Shop'), 'it answered with a site that is not on that host'],
    'a key with a slash' => [fn (): Site => shopSite('a/b'), 'it answered with a site that is not on that host'],
    'a key with a space' => [fn (): Site => shopSite('my shop'), 'it answered with a site that is not on that host'],
    'a key ending in a line break' => [fn (): Site => shopSite("shop\n"), 'it answered with a site that is not on that host'],
]);

test('the origin is the lower-case scheme and the host, without the default port, for any host name', function (): void {
    $di = siteDi(['shop' => siteProvider(fn (): Site => new Site('HTTPS://SHOP.example.test/', 'shop.example.test', 'shop'))]);

    expect(Site::resolve($di, Request::create('https://shop.example.test/'))->origin())->toBe('https://shop.example.test')
        ->and((new Site('https://bücher.example/', 'bücher.example', 'x'))->origin())->toBe('https://bücher.example')
        ->and((new Site('http://shop.example.test:8080/', 'shop.example.test:8080', 'x'))->origin())->toBe('http://shop.example.test:8080');
});

test('without the module list (the database is down) a request keeps the primary site', function (): void {
    $di = siteDi([]);
    $extension = Mockery::mock();
    $extension->shouldReceive('getCoreAndActiveModules')->andThrow(new RuntimeException('the database is down'));
    $di['mod_service'] = $di->protect(fn (): object => $extension);

    expect(Site::resolve($di, Request::create('https://www.example.test/invoice/payment-return')))->toEqual(Site::primary());
});

test('$di[\'site\'] is worked out once, on the web only, and links are built on its base', function (): void {
    $source = (string) file_get_contents(PATH_ROOT . '/di.php');
    $block = static function (string $start, string $end) use ($source): string {
        $at = strpos($source, $start);

        return substr($source, $at, strpos($source, $end, $at) + strlen($end) - $at);
    };
    $siteService = str_replace('Environment::', '\ClientFence\Environment::', $block("\$di['site'] =", ";\n"));
    $urlService = $block("\$di['url'] =", "\n};");
    $shop = siteProvider(fn (): Site => shopSite());

    // The web: the suite itself runs in the console.
    $di = siteDi(['shop' => $shop]);
    $di['request'] = Request::create('https://shop.example.test/invoice');
    eval(str_replace('\ClientFence\Environment::isCLI()', 'false', $siteService));
    eval($urlService);
    $tools = new ClientFence\Tools();
    $tools->setDi($di);

    expect($di['site'])->toEqual(servedShop())
        ->and($di['site'])->toBe($di['site'])
        ->and($shop->asked)->toBe(['shop.example.test'])
        ->and($di['url']->link('invoice/abc', ['status' => 'ok']))->toBe('https://shop.example.test/invoice/abc?status=ok')
        ->and($tools->url('/order'))->toBe('https://shop.example.test/order');

    // The console (cron, the command line): the primary site.
    $di = siteDi(['shop' => $shop]);
    $di['request'] = Request::create('https://shop.example.test/invoice');
    eval($siteService);
    eval($urlService);

    expect($di['site'])->toEqual(Site::primary())
        ->and($di['url']->link('order'))->toBe(SYSTEM_URL . 'order');
});

test('the site the portal works for is, for now, the site the browser is on', function (): void {
    $di = container();
    $di['site'] = servedShop();

    expect(Site::ofRequest($di))->toBe($di['site'])
        ->and(Site::current($di))->toBe($di['site']);
});

test('a module that cannot serve its host now gets that request a 503, never the primary site; the next module is not asked', function (): void {
    $why = new ClientFence\SiteUnavailableException('the site is switched off');
    $later = siteProvider(fn (): ?Site => null);
    $di = siteDi(['alpha' => siteProvider(fn (string $host): ?Site => $host === 'shop.example.test' ? throw $why : null), 'beta' => $later]);
    $answer = static function (string $url) use ($di): ?Symfony\Component\HttpFoundation\Response {
        $request = Request::create($url);
        unset($di['site']);
        $di['site'] = static fn (): Site => Site::resolve($di, $request);

        return Site::unavailable($di, $request);
    };

    expect(fn () => Site::resolve($di, Request::create('https://shop.example.test/')))->toThrow(ClientFence\SiteUnavailableException::class, 'the site is switched off')
        ->and($later->asked)->toBe([])
        ->and($di['logger']->calls)->toHaveCount(1)
        ->and($di['logger']->calls[0]['method'])->toBe('warning')
        ->and($di['logger']->calls[0]['params'][0])->toBe('The alpha module cannot serve the host shop.example.test now: the site is switched off');

    $page = $answer('https://shop.example.test/order');
    $api = $answer('https://shop.example.test/api/client/profile/get');
    $viaIndex = $answer('https://shop.example.test/index.php?_url=/api/guest/system/company');

    expect($page?->getStatusCode())->toBe(503)
        ->and($page?->headers->get('Content-Type'))->toBe('text/html; charset=utf-8')
        ->and($page?->getContent())->toContain('This site is not available right now.')
        ->and($page?->getContent())->not->toContain(Site::primary()->host)
        ->and([$api?->getStatusCode(), json_decode((string) $api?->getContent(), true)])->toBe([503, ['result' => null, 'error' => ['message' => 'This site is not available right now. Please try again later.', 'code' => 503]]])
        ->and($viaIndex?->getStatusCode())->toBe(503)
        ->and(json_decode((string) $viaIndex?->getContent(), true)['error']['code'] ?? null)->toBe(503)
        // The other hosts keep their site: the primary one, and one no module serves.
        ->and($answer(SYSTEM_URL . 'order'))->toBeNull()
        ->and($answer('https://www.example.test/'))->toBeNull()
        ->and($di['site'])->toEqual(Site::primary());
});

/** A site module's service with these sites, by its own key: site() answers for their hosts, siteByKey() for their keys. */
function keyedSites(Site ...$sites): object
{
    return new class($sites) {
        /** @param list<Site> $sites */
        public function __construct(private readonly array $sites)
        {
        }

        public function site(string $host): ?Site
        {
            foreach ($this->sites as $site) {
                if ($site->host === $host) {
                    return $site;
                }
            }

            return null;
        }

        public function siteByKey(string $key): ?Site
        {
            foreach ($this->sites as $site) {
                if ($site->key === $key) {
                    return $site;
                }
            }

            return null;
        }
    };
}

/**
 * Sites B and C of the module "shop" (keys "shop/b", "shop/c"), or the module `$shop`, on a database with a site column
 * on every record table.
 */
function recordSiteDi(?object $shop = null): Pimple\Container
{
    $di = siteDi(['shop' => $shop ?? keyedSites(new Site('https://b.example.test/', 'b.example.test', 'b'), new Site('https://c.example.test/', 'c.example.test', 'c'))]);
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach (['client', 'client_order', 'invoice', 'invoice_quote', 'support_ticket', 'email_queue'] as $table) {
        $db->executeStatement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)");
    }
    $di['dbal'] = $db;
    $di['request_cache'] = new ArrayObject();
    $url = new ClientFence\Url();
    $url->setDi($di);
    $di['url'] = $url;

    return $di;
}

function siteB(): Site
{
    return new Site('https://b.example.test/', 'b.example.test', 'shop/b');
}

function siteC(): Site
{
    return new Site('https://c.example.test/', 'c.example.test', 'shop/c');
}

/** A Doctrine entity manager on $di's database with the site listener, as EntityManagerFactory::create($di) has it. */
function siteEntityManager(Pimple\Container $di): Doctrine\ORM\EntityManager
{
    $config = Doctrine\ORM\ORMSetup::createAttributeMetadataConfig(array_map(static fn (string $m): string => PATH_MODS . '/' . $m . '/Entity', ['Client', 'Order', 'Support', 'Email']), true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('ClientFence\\Tests\\SiteProxies');
    $em = new Doctrine\ORM\EntityManager($di['dbal'], $config);
    $em->getEventManager()->addEventListener([Doctrine\ORM\Events::postPersist, Doctrine\ORM\Events::postUpdate, Doctrine\ORM\Events::postRemove, Doctrine\ORM\Events::postFlush], new ClientFence\Doctrine\SiteStamp($di));
    $classes = [ClientFence\Mod\Client\Entity\Client::class, ClientFence\Mod\Order\Entity\Order::class, ClientFence\Mod\Support\Entity\SupportTicket::class, ClientFence\Mod\Support\Entity\Helpdesk::class, ClientFence\Mod\Email\Entity\QueuedEmail::class];
    $metadata = array_map($em->getClassMetadata(...), $classes);
    $metadata[0]->fieldMappings['gender']['columnDefinition'] = null;
    $metadata[0]->fieldMappings['gender']['type'] = 'string';
    foreach (['client', 'client_order', 'support_ticket', 'email_queue'] as $table) {
        $di['dbal']->executeStatement("DROP TABLE {$table}");
    }
    (new Doctrine\ORM\Tools\SchemaTool($em))->createSchema($metadata);
    foreach (['client', 'client_order', 'support_ticket', 'email_queue'] as $table) {
        $di['dbal']->executeStatement("ALTER TABLE {$table} ADD COLUMN site TEXT DEFAULT NULL");
    }

    return $em;
}

/** ClientFence\Database on $di's database: a new bean gets the next id, an old one is updated. */
function siteDatabase(Pimple\Container $di): ClientFence\Database
{
    $orm = new class($di['dbal']) {
        public function __construct(private readonly Doctrine\DBAL\Connection $db)
        {
        }

        public function store(RedBeanPHP\OODBBean $bean): int
        {
            if ($bean->id) {
                $this->db->update($bean->getMeta('type'), ['client_id' => $bean->client_id], ['id' => $bean->id]);

                return (int) $bean->id;
            }
            $this->db->insert($bean->getMeta('type'), ['client_id' => $bean->client_id]);

            return $bean->id = (int) $this->db->lastInsertId();
        }
    };
    $database = new ClientFence\Database();
    $database->setDi($di);
    $database->setDataMapper($orm);

    return $database;
}

function siteBean(string $type, int $clientId): RedBeanPHP\OODBBean
{
    $bean = new RedBeanPHP\OODBBean();
    $bean->initializeForDispense($type);
    $bean->client_id = $clientId;

    return $bean;
}

test('without a site module no record gets a site: nothing is read or written, and links stay on the primary site', function (): void {
    $di = siteDi([]);
    $db = Mockery::mock(Doctrine\DBAL\Connection::class);
    $db->shouldNotReceive('fetchOne', 'update', 'executeStatement', 'insert');
    $di['dbal'] = $db;
    $url = new ClientFence\Url();
    $url->setDi($di);
    $di['url'] = $url;
    $orm = Mockery::mock();
    $orm->allows('store')->andReturn(5);
    $database = new ClientFence\Database();
    $database->setDi($di);
    $database->setDataMapper($orm);

    foreach (Site::RECORDS + ['queue' => 'email_queue'] as $table) {
        Site::stamp($di, $table, 5);
    }
    $link = Site::within($di, Site::forRecord($di, 'invoice', 5), fn (): string => $di['url']->link('invoice/abc'));
    $di['site'] = $request = siteB();
    $on = Site::on($di, 'order', 6, fn (): array => [Site::current($di), $database->store(siteBean('invoice', 7))]);
    unset($di['site']);

    expect($database->store(siteBean('invoice', 7)))->toBe(5)
        ->and($on)->toBe([$request, 5])
        ->and([Site::active($di), Site::storedKey($di, 'order', 6)])->toBe([false, null])
        ->and(Site::forRecord($di, 'client', 7))->toEqual(Site::primary())
        ->and(Site::byKey($di, null))->toEqual(Site::primary())
        ->and($link)->toBe(SYSTEM_URL . 'invoice/abc')
        ->and($di['url']->link('invoice/abc'))->toBe(SYSTEM_URL . 'invoice/abc')
        ->and($di['logger']->calls)->toBe([]);
});

test('without a site module the switched-on modules are read once, not per request, and again after an extension changes or a failed read', function (): void {
    $cache = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $reads = 0;
    $fail = false;
    $request = function () use ($cache, &$reads, &$fail): Pimple\Container {
        $di = siteDi([]);
        $extension = Mockery::mock();
        $extension->allows('getCoreAndActiveModules')->andReturnUsing(function () use (&$reads, &$fail): array {
            ++$reads;

            return $fail ? throw new RuntimeException('database down') : ['client', 'invoice'];
        });
        $di['mod_service'] = $di->protect(fn (): object => $extension);
        $di['cache'] = $cache;
        $di['request_cache'] = new ArrayObject();
        // Nothing is read or written for the records.
        $di['dbal'] = Mockery::mock(Doctrine\DBAL\Connection::class);

        return $di;
    };
    $work = static function (Pimple\Container $di): void {
        Site::stamp($di, 'invoice', 5);
        Site::stamp($di, 'client', 7);
        Site::forRecord($di, 'order', 6);
        expect($di['logger']->calls)->toBe([]);
    };
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $changed = static function (Pimple\Container $di, string $event) use ($em): void {
        $listener = new ClientFence\Doctrine\SiteStamp($di);
        $listener->{$event}(new Doctrine\ORM\Event\PostUpdateEventArgs(new ClientFence\Mod\Extension\Entity\Extension(), $em));
        $listener->postFlush(new Doctrine\ORM\Event\PostFlushEventArgs($em));
    };

    $work($request());
    $work($di = $request());
    $once = $reads;
    // A module is upgraded (or activated): the next request reads the list again.
    $changed($di, 'postUpdate');
    $work($request());
    $afterUpdate = $reads;
    // Deactivated (its row removed), with the database down for the next read: that answer is not kept.
    $changed($di, 'postRemove');
    $fail = true;
    $work($request());
    $fail = false;
    $work($request());
    $work($request());

    expect([$once, $afterUpdate, $reads])->toBe([1, 2, 4]);
});

test('a client who signs up on site B, and what is made for them later by cron or staff, are on B; a request on another site wins', function (): void {
    $di = recordSiteDi();
    $db = $di['dbal'];
    $em = siteEntityManager($di);
    $database = siteDatabase($di);
    $site = static fn (string $table, int $id): mixed => $db->fetchOne("SELECT site FROM {$table} WHERE id = ?", [$id]);

    // The sign-up, in a request on B.
    $di['site'] = siteB();
    $client = (new ClientFence\Mod\Client\Entity\Client())->setEmail('b@example.test');
    $em->persist($client);
    $em->flush();
    $clientId = (int) $client->getId();

    // Cron and the console (and staff on the primary site): the primary site, so each record takes its client's.
    unset($di['site']);
    $order = new ClientFence\Mod\Order\Entity\Order();
    $order->setClientId($clientId);
    $ticket = (new ClientFence\Mod\Support\Entity\SupportTicket())->setClientId($clientId)->setSubject('From email piping');
    $em->persist($order);
    $em->persist($ticket);
    $em->flush();
    $renewal = (int) $database->store(siteBean('invoice', $clientId));
    $creditNote = (int) $database->store(siteBean('invoice', $clientId));
    $db->insert('invoice_quote', ['client_id' => $clientId]);
    Site::stamp($di, 'invoice_quote', $quote = (int) $db->lastInsertId());
    // A queued email keeps the site it was built on: none outside within().
    $queued = static fn (): ClientFence\Mod\Email\Entity\QueuedEmail => (new ClientFence\Mod\Email\Entity\QueuedEmail())->setRecipient('b@example.test')->setSender('billing@example.test')->setSubject('Invoice')->setContent('Body');
    $em->persist($plain = $queued());
    $em->flush();
    Site::within($di, siteB(), static function () use ($em, $queued, &$built): void {
        $em->persist($built = $queued());
        $em->flush();
    });

    expect([$site('client', $clientId), $site('client_order', (int) $order->getId()), $site('support_ticket', (int) $ticket->getId()), $site('invoice', $renewal), $site('invoice', $creditNote), $site('invoice_quote', $quote)])
        ->toBe(array_fill(0, 6, 'shop/b'))
        ->and([$site('email_queue', (int) $built->getId()), $site('email_queue', (int) $plain->getId())])->toBe(['shop/b', null]);

    // An order the client places in a request on C is on C; storing an invoice again never changes its site.
    $di['site'] = siteC();
    $other = new ClientFence\Mod\Order\Entity\Order();
    $other->setClientId($clientId);
    $em->persist($other);
    $em->flush();
    $again = siteBean('invoice', $clientId);
    $again->id = $renewal;
    $database->store($again);
    // A client with no site, on the primary site: nothing is written.
    unset($di['site']);
    $db->insert('client', ['id' => 50]);
    $primaryOrder = new ClientFence\Mod\Order\Entity\Order();
    $primaryOrder->setClientId(50);
    $em->persist($primaryOrder);
    $em->flush();

    expect([$site('client_order', (int) $other->getId()), $site('invoice', $renewal), $site('client_order', (int) $primaryOrder->getId())])->toBe(['shop/c', 'shop/b', null])
        ->and($di['logger']->calls)->toBe([]);
});

test('a record\'s site is its own key, else its client\'s; a key the module does not serve now gives the primary site, logged once per request', function (): void {
    $di = recordSiteDi();
    $db = $di['dbal'];
    $db->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $db->insert('client', ['id' => 8, 'site' => 'gone/b']);
    $db->insert('client', ['id' => 9, 'site' => 'shop/zz']);
    $db->insert('invoice', ['id' => 5, 'client_id' => 7]);
    $db->insert('invoice', ['id' => 6, 'client_id' => 7, 'site' => 'shop/c']);
    $db->insert('invoice_quote', ['id' => 3]);
    $db->insert('support_ticket', ['id' => 4, 'client_id' => 8]);

    expect(Site::forRecord($di, 'invoice', 5))->toEqual(siteB())
        ->and(Site::forRecord($di, 'invoice', 6))->toEqual(siteC())
        ->and(Site::forRecord($di, 'client', 7))->toEqual(siteB())
        ->and(Site::forRecord($di, 'quote', 3))->toEqual(Site::primary())
        ->and(Site::forRecord($di, 'invoice', 404))->toEqual(Site::primary())
        ->and(Site::forRecord($di, 'payment', 5))->toEqual(Site::primary())
        // A switched-off or unknown module, and a key the module does not answer.
        ->and(Site::forRecord($di, 'ticket', 4))->toEqual(Site::primary())
        ->and(Site::forRecord($di, 'client', 8))->toEqual(Site::primary())
        ->and(Site::forRecord($di, 'client', 9))->toEqual(Site::primary())
        ->and(array_column(array_column($di['logger']->calls, 'params'), 0))->toBe([
            'The site gone/b is not available, the primary site is used: its module is not switched on or serves no sites',
            'The site shop/zz is not available, the primary site is used: its module answered with no valid site',
        ]);
});

test('a stored key gives the primary site when its module cannot run or answers with a site it does not serve', function (Closure $answer, ?string $reason): void {
    $di = siteDi(['shop' => new class($answer) {
        public function __construct(private readonly Closure $answer)
        {
        }

        public function siteByKey(string $key): mixed
        {
            return ($this->answer)($key);
        }
    }]);
    $mod = $di['mod'];
    $di['mod'] = $di->protect(function (string $name) use ($mod, $reason): object {
        $module = $mod($name);
        if ($reason !== null) {
            $module = Mockery::mock(ClientFence\Module::class);
            $module->allows('hasManifest')->andReturn(true);
            $module->allows('getManifest')->andReturn(['sites' => true]);
            $module->allows('cannotRun')->andReturn([$reason, []]);
        }

        return $module;
    });

    expect(Site::byKey($di, 'shop/b'))->toEqual(Site::primary())
        ->and($di['logger']->calls)->toHaveCount(1);
})->with([
    'it cannot run here' => [fn (): Site => new Site('https://b.example.test/', 'b.example.test', 'b'), 'needs another PHP'],
    'another key' => [fn (): Site => new Site('https://b.example.test/', 'b.example.test', 'c'), null],
    'a host not in its URL' => [fn (): Site => new Site('https://b.example.test/', 'other.example.test', 'b'), null],
    'not http(s)' => [fn (): Site => new Site('ftp://b.example.test/', 'b.example.test', 'b'), null],
    'it throws' => [fn (): never => throw new RuntimeException('down'), null],
    'no hook' => [fn (): string => 'https://b.example.test/', null],
]);

test('within() names the site links are built for, only for the call: restored after it, also when it throws, and nested; the request\'s site never changes', function (): void {
    $di = recordSiteDi();
    $di['site'] = siteB();
    $seen = [];

    $result = Site::within($di, siteC(), function () use ($di, &$seen): string {
        $seen[] = [Site::current($di)->key, Site::ofRequest($di)->key, $di['url']->link('a')];
        $seen[] = Site::within($di, Site::primary(), fn (): array => [Site::current($di)->key, Site::ofRequest($di)->key, $di['url']->link('a')]);
        $seen[] = [Site::current($di)->key, Site::ofRequest($di)->key, $di['url']->link('a')];

        return 'done';
    });

    expect($result)->toBe('done')
        ->and($seen)->toBe([['shop/c', 'shop/b', 'https://c.example.test/a'], [null, 'shop/b', SYSTEM_URL . 'a'], ['shop/c', 'shop/b', 'https://c.example.test/a']])
        ->and(fn () => Site::within($di, siteC(), fn (): never => throw new RuntimeException('failed')))->toThrow(RuntimeException::class, 'failed')
        ->and(Site::current($di))->toEqual(siteB())
        ->and($di['url']->link('a'))->toBe('https://b.example.test/a')
        ->and(isset($di['site_within']))->toBeFalse();
});

test('on() works on the site of a record, also from cron, and what is made inside takes that record\'s stored key, also while its module is switched off; restored after it and nested', function (): void {
    $di = recordSiteDi();
    $db = $di['dbal'];
    $database = siteDatabase($di);
    $site = static fn (int $id): mixed => $db->fetchOne('SELECT site FROM invoice WHERE id = ?', [$id]);
    // Client #7 is on B; order #6 on C, #8 has no site of its own, #9 on a site whose module is switched off.
    $db->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $db->insert('client_order', ['id' => 6, 'client_id' => 7, 'site' => 'shop/c']);
    $db->insert('client_order', ['id' => 8, 'client_id' => 7]);
    $db->insert('client_order', ['id' => 9, 'client_id' => 7, 'site' => 'gone/c']);
    $make = static fn (): array => [Site::current($di)->key, Site::ofRequest($di)->key, $di['url']->link('a'), (int) $database->store(siteBean('invoice', 7))];

    // Cron: the primary site.
    $cron = Site::on($di, 'order', 6, $make);
    // A request on B, with on() and within() nested in on().
    $di['site'] = siteB();
    $nested = Site::on($di, 'order', 9, fn (): array => [$make(), Site::on($di, 'order', 8, $make), Site::within($di, siteC(), $make), $make()]);
    $failed = fn () => Site::on($di, 'order', 6, fn (): never => throw new RuntimeException('failed'));

    expect($cron)->toBe(['shop/c', null, 'https://c.example.test/a', 1])
        ->and($site(1))->toBe('shop/c')
        // The switched-off module's site is the primary one, but its key is kept.
        ->and($nested[0])->toBe([null, 'shop/b', SYSTEM_URL . 'a', 2])
        ->and($site(2))->toBe('gone/c')
        // An order with no site of its own: its client's.
        ->and($nested[1])->toBe(['shop/b', 'shop/b', 'https://b.example.test/a', 3])
        ->and($site(3))->toBe('shop/b')
        // within() names another site: the current-site rule.
        ->and($nested[2])->toBe(['shop/c', 'shop/b', 'https://c.example.test/a', 4])
        ->and($site(4))->toBe('shop/c')
        ->and($nested[3][3])->toBe(5)
        ->and($site(5))->toBe('gone/c')
        ->and($failed)->toThrow(RuntimeException::class, 'failed')
        ->and(Site::current($di))->toEqual(siteB())
        ->and(isset($di['site_within']) || isset($di['site_on']))->toBeFalse()
        ->and($make()[3])->toBe(6)
        ->and($site(6))->toBe('shop/b');
});

/**
 * The email service on $di (recordSiteDi()) with any template enabled; each email sent is added to the returned list as
 * [address, body (a link the template builds), the site it is queued with], and its [sender, sender name, subject] to
 * `$headers`.
 */
function siteEmailService(Pimple\Container $di, ?ArrayObject $headers = null): array
{
    $templates = Mockery::mock(ClientFence\Mod\Email\Repository\EmailTemplateRepository::class);
    $templates->allows('findOneByActionCode')->andReturnUsing(fn (string $code): ClientFence\Mod\Email\Entity\EmailTemplate => (new ClientFence\Mod\Email\Entity\EmailTemplate($code))->setEnabled(true)->setIsCustom(true)->setSubject('Invoice')->setContent('Body'));
    $admins = Mockery::mock(ClientFence\Mod\Staff\Repository\AdminRepository::class);
    $admins->allows('find')->andReturn(Tests\Helpers\createEntity(ClientFence\Mod\Staff\Entity\Admin::class, ['id' => 1, 'email' => 'staff@example.test', 'name' => 'Staff', 'signature' => '', 'timezone' => 'UTC']));
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->allows('getConnection')->andReturn($di['dbal']);
    $em->allows('getRepository')->andReturnUsing(fn (string $class): object => match ($class) {
        ClientFence\Mod\Email\Entity\EmailTemplate::class => $templates,
        ClientFence\Mod\Staff\Entity\Admin::class => $admins,
        default => Mockery::mock(str_replace('\\Entity\\', '\\Repository\\', $class) . 'Repository')->shouldIgnoreMissing(),
    });
    $di['em'] = $em;
    $di['crypt'] = Mockery::mock(ClientFence\Crypt::class)->shouldIgnoreMissing();
    // The body as the template renders it: with a link.
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $system->allows('renderEmailTplString')->andReturnUsing(fn (): string => $di['url']->link('invoice/abc'));
    // The subject as typed; a broken one fails as a template with a syntax error does.
    $system->allows('renderEmailSubjectString')->andReturnUsing(fn (string $subject): string => $subject === '{% broken' ? throw new ClientFence\InformationException('Email template syntax error') : $subject);
    $system->allows('getParamValue')->andReturn('billing@example.test');
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => strtolower($name) === 'system' ? $system : $sites($name));
    $modules = $di['mod'];
    $emailModule = Mockery::mock(ClientFence\Module::class);
    $emailModule->allows('getConfig')->andReturn([]);
    $di['mod'] = $di->protect(fn (string $name): object => $name === 'email' ? $emailModule : $modules($name));
    $sent = new ArrayObject();
    $service = Mockery::mock(ClientFence\Mod\Email\Service::class)->makePartial();
    $service->allows('sendMail')->andReturnUsing(function ($to, $from, $subject, $content, $toName = null, $fromName = null) use ($di, $sent, $headers): bool {
        // The queue row takes this site (Site::stamp()).
        $sent[] = [$to, $content, Site::current($di)->key];
        $headers?->append([$from, $fromName, $subject]);

        return true;
    });
    $service->setDi($di);

    return [$service, $sent];
}

test('a client\'s email is built on the site of its record, also from cron, and queued there; a staff email on the primary site', function (): void {
    $di = recordSiteDi();
    $di['dbal']->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $di['dbal']->insert('invoice', ['id' => 5, 'client_id' => 7]);
    [$service, $sent] = siteEmailService($di);
    $email = ['code' => 'mod_invoice_created', 'to' => 'b@example.test', 'invoice' => ['id' => 5]];

    // In a request on the primary site (staff send it), from cron (the console), and for staff in a request on B.
    $di['site'] = Site::primary();
    $service->sendTemplate($email);
    unset($di['site']);
    $service->sendTemplate($email);
    $di['site'] = siteB();
    $service->sendTemplate(['code' => 'mod_invoice_created', 'to_admin' => 1, 'invoice' => ['id' => 5]]);

    expect($sent->getArrayCopy())->toBe([
        ['b@example.test', 'https://b.example.test/invoice/abc', 'shop/b'],
        ['b@example.test', 'https://b.example.test/invoice/abc', 'shop/b'],
        ['staff@example.test', SYSTEM_URL . 'invoice/abc', null],
    ])->and(Site::current($di))->toEqual(siteB());
});

test('an email to a client shared by all sites can name its site or explicitly use the primary site', function (): void {
    $di = recordSiteDi();
    $di['dbal']->insert('client', ['id' => 7, 'site' => null]);
    $di['dbal']->insert('client_order', ['id' => 6, 'client_id' => 7, 'site' => 'shop/c']);
    $clients = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clients->allows('get')->andReturn(Tests\Helpers\createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 7]));
    $clients->allows('toApiArray')->andReturn(['id' => 7, 'email' => 'client@example.test', 'first_name' => '', 'last_name' => '']);
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'client' ? $clients : $sites($name));
    [$service, $sent] = siteEmailService($di);
    $email = ['code' => 'mod_client_welcome', 'to_client' => 7];

    $service->sendTemplate($email + ['site' => 'shop/b']);
    $service->sendTemplate($email + ['site' => null, 'order_id' => 6]);

    expect(array_column($sent->getArrayCopy(), 2))->toBe(['shop/b', null]);
});

test('the email\'s record is found in every shape its callers give it; a staff template to a plain address is on the primary site', function (): void {
    $di = recordSiteDi();
    $di['dbal']->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $di['dbal']->insert('client_order', ['id' => 6, 'client_id' => 7, 'site' => 'shop/c']);
    // A guest's ticket, opened on B.
    $di['dbal']->insert('support_ticket', ['id' => 9, 'site' => 'shop/b']);
    [$service, $sent] = siteEmailService($di);
    $di['site'] = Site::primary();

    foreach ([
        // A flat id, as Order\Upgrades::cancelSubscriptions() gives it (there with to_client: the order's site wins).
        ['code' => 'mod_order_subscription_stopped', 'to' => 'a@example.test', 'order_id' => 6],
        // Order\Holds: a list of orders.
        ['code' => 'mod_order_held', 'to' => 'a@example.test', 'orders' => [['id' => 6, 'title' => 'Hosting']]],
        // A guest's own ticket, and the "not imported" reply to its sender (Support\MailImport).
        ['code' => 'mod_support_ticket_open', 'to' => 'guest@example.test', 'ticket' => ['id' => 9]],
        ['code' => 'mod_support_mail_rejected', 'to' => 'guest@example.test', 'ticket_id' => 9],
        // Staff templates to a plain address: a help desk's email, the test email.
        ['code' => 'mod_support_helpdesk_ticket_open', 'to' => 'desk@example.test', 'ticket' => ['id' => 9]],
        ['code' => 'mod_email_test', 'to' => 'staff@example.test', 'order_id' => 6],
    ] as $email) {
        $service->sendTemplate($email);
    }

    // A sign-in PIN is rendered without sendTemplate() (Clientfence\SignInSecurity): staff and a client signing in on B.
    $di['site'] = siteB();
    $pins = [$service->renderTemplate('mod_staff_clientfence_signin_pin', [])[1], $service->renderTemplate('mod_client_clientfence_signin_pin', [])[1]];

    expect(array_column($sent->getArrayCopy(), 2))->toBe(['shop/c', 'shop/c', 'shop/b', 'shop/b', null, null])
        ->and($pins)->toBe([SYSTEM_URL . 'invoice/abc', 'https://b.example.test/invoice/abc']);
});

test('the invoice PDF is built on the invoice\'s site', function (): void {
    $di = recordSiteDi();
    $di['dbal']->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $di['dbal']->insert('invoice', ['id' => 5, 'client_id' => 7]);
    // The company's addresses, read while the PDF is built.
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $system->allows('getCompany')->andReturnUsing(fn (): never => throw new RuntimeException('built on ' . $di['url']->link('')));
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => strtolower($name) === 'system' ? $system : $sites($name));
    $service = new ClientFence\Mod\Invoice\Service();
    $service->setDi($di);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 5;

    expect(fn () => (new ReflectionMethod(ClientFence\Mod\Invoice\Service::class, 'renderInvoicePdfContent'))->invoke($service, $invoice, ['client' => ['lang' => '']], 'en_US'))
        ->toThrow(RuntimeException::class, 'built on https://b.example.test/');
});

test('a cron run started through another site\'s host builds its links on the primary site', function (): void {
    $di = recordSiteDi();
    $di['site'] = siteB();
    $seen = null;
    $finalization = Mockery::mock();
    $finalization->allows('isRequired')->andReturnUsing(function () use ($di, &$seen): bool {
        $seen = $di['url']->link('invoice/abc');

        return true;
    });
    $di['update_finalization'] = $finalization;
    $service = new ClientFence\Mod\Cron\Service();
    $service->setDi($di);

    expect(fn () => $service->runCrons())->toThrow(ClientFence\InformationException::class)
        ->and($seen)->toBe(SYSTEM_URL . 'invoice/abc')
        ->and($di['url']->link('invoice/abc'))->toBe('https://b.example.test/invoice/abc');
});

test('links made for an email before it is built: a client\'s on the client\'s site, a staff member\'s on the primary site', function (): void {
    $di = recordSiteDi();
    $db = $di['dbal'];
    $db->executeStatement('ALTER TABLE client ADD COLUMN email TEXT');
    $db->executeStatement('ALTER TABLE client ADD COLUMN email_approved INTEGER');
    $db->executeStatement('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, extension TEXT, client_id INTEGER, rel_type TEXT, meta_key TEXT, meta_value TEXT, created_at TEXT, updated_at TEXT)');
    foreach (['subject TEXT', 'status TEXT', 'priority INTEGER', 'support_helpdesk_id INTEGER'] as $column) {
        $db->executeStatement('ALTER TABLE support_ticket ADD COLUMN ' . $column);
    }
    $db->executeStatement('CREATE TABLE support_helpdesk (id INTEGER PRIMARY KEY, name TEXT)');
    $db->insert('client', ['id' => 7, 'site' => 'shop/b', 'email' => 'b@example.test']);
    $db->insert('support_ticket', ['id' => 4, 'client_id' => 7, 'subject' => 'Help', 'status' => 'open', 'priority' => 50, 'support_helpdesk_id' => 1]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->allows('getConnection')->andReturn($db);
    $em->allows('getRepository')->andReturnUsing(fn (string $class): object => Mockery::mock(str_replace('\\Entity\\', '\\Repository\\', $class) . 'Repository')->shouldIgnoreMissing());
    $di['em'] = $em;
    $tools = new ClientFence\Tools();
    $tools->setDi($di);
    unset($di['tools']);
    $di['tools'] = $tools;
    $mail = new class {
        public array $sent = [];

        public function sendTemplate(array $email): bool
        {
            $this->sent[] = $email;

            return true;
        }
    };
    // The staff email layout, as rendered.
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $system->allows('renderEmailTplString')->andReturnUsing(fn (): string => $di['url']->link(''));
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => match (strtolower($name)) {
        'email' => $mail,
        'system' => $system,
        default => $sites($name),
    });
    $modules = $di['mod'];
    $emailModule = Mockery::mock(ClientFence\Module::class);
    $emailModule->allows('getConfig')->andReturn([]);
    $di['mod'] = $di->protect(fn (string $name): object => $name === 'email' ? $emailModule : $modules($name));
    $emailService = new ClientFence\Mod\Email\Service();
    $emailService->setDi($di);

    // Staff on the primary site send the client of B the confirmation link again.
    $di['site'] = Site::primary();
    $client = new ClientFence\Mod\Client\Service();
    $client->setDi($di);
    $confirm = $client->generateEmailConfirmationLink(7);
    // The ticket of B's client is assigned in a request on B; a staff email's layout is built there too.
    $di['site'] = siteB();
    (new ReflectionMethod(ClientFence\Mod\Support\TicketAssign::class, 'notify'))->invoke(null, $di, 4, 1, null);

    expect($confirm)->toStartWith('https://b.example.test/client/confirm-email/')
        ->and($mail->sent[0]['ticket']['url'])->toStartWith(SYSTEM_URL)->toEndWith('/support/ticket/4')
        ->and($emailService->renderHtmlInLayout('<p>Backup</p>', 'staff'))->toBe(SYSTEM_URL)
        ->and($emailService->renderHtmlInLayout('<p>Hello</p>'))->toBe('https://b.example.test/');
});

/** A site module's service that offers the optional capability "seriesFor" (answering `$answer`), or not. */
function capableSites(?string $answer, bool $offers = true): object
{
    return $offers
        ? new class($answer) {
            public function __construct(public readonly ?string $answer)
            {
            }

            public function seriesFor(): ?string
            {
                return $this->answer;
            }
        }
        : new class {
        };
}

test('without a site module no capability is asked: the core keeps its own behaviour', function (): void {
    $di = siteDi([], ['client' => capableSites('client')]);

    expect(Site::capability($di, null, 'seriesFor'))->toBeNull()
        ->and(Site::capability($di, 'client/b', 'seriesFor'))->toBeNull()
        ->and($di['logger']->calls)->toBe([]);
});

test('a stored key is answered by the module it names, only when it has the method; a switched-off module\'s key gets the core\'s behaviour', function (): void {
    $alpha = capableSites('alpha');
    $di = siteDi(['alpha' => $alpha, 'beta' => capableSites(null, false)], ['client' => capableSites('client')]);

    expect(Site::capability($di, 'alpha/b', 'seriesFor'))->toBe($alpha)
        // The module that owns the key, never another one that has the method.
        ->and(Site::capability($di, 'beta/b', 'seriesFor'))->toBeNull()
        // Switched off, or a module that serves no sites: no answer, while the record keeps its key.
        ->and(Site::capability($di, 'gone/b', 'seriesFor'))->toBeNull()
        ->and(Site::capability($di, 'client/b', 'seriesFor'))->toBeNull()
        ->and(Site::capability($di, 'alpha/b', 'otherDecision'))->toBeNull()
        ->and($di['logger']->calls)->toBe([]);
});

test('the primary site and an old record without a key are answered by the one site module with the method; with two, by none', function (): void {
    $alpha = capableSites('alpha');
    $one = siteDi(['alpha' => $alpha, 'beta' => capableSites(null, false)]);
    $two = siteDi(['alpha' => $alpha, 'beta' => capableSites('beta')]);

    expect(Site::capability($one, null, 'seriesFor'))->toBe($alpha)
        ->and($one['logger']->calls)->toBe([])
        ->and(Site::capability($two, null, 'seriesFor'))->toBeNull()
        ->and(array_column(array_column($two['logger']->calls, 'params'), 0))->toBe(['More than one site module answers seriesFor for the primary site: none is asked'])
        // A key still names its own module.
        ->and(Site::capability($two, 'beta/b', 'seriesFor')?->seriesFor())->toBe('beta');
});

test('a module that cannot run here is an error for its own key, never the core\'s behaviour; for the primary site it is left out', function (): void {
    $beta = capableSites('beta');
    $di = siteDi(['alpha' => capableSites('alpha'), 'beta' => $beta]);
    $mod = $di['mod'];
    $di['mod'] = $di->protect(function (string $name) use ($mod): object {
        if ($name !== 'alpha') {
            return $mod($name);
        }
        $module = Mockery::mock(ClientFence\Module::class);
        $module->allows('hasManifest')->andReturn(true);
        $module->allows('getManifest')->andReturn(['sites' => true]);
        $module->allows('cannotRun')->andReturn(['needs PHP :version', [':version' => '9.0']]);

        return $module;
    });

    expect(fn () => Site::capability($di, 'alpha/b', 'seriesFor'))->toThrow(ClientFence\SiteUnavailableException::class, 'needs PHP 9.0')
        ->and(Site::capability($di, null, 'seriesFor'))->toBe($beta)
        ->and(array_column(array_column($di['logger']->calls, 'params'), 0))->toBe(['The alpha module cannot answer seriesFor: needs PHP 9.0']);
});

test('staff can make a client on a site they choose; a key no switched-on module serves now is refused before anything is made', function (): void {
    $di = recordSiteDi();
    $em = siteEntityManager($di);
    $made = 0;
    $make = static function () use ($em, &$made): int {
        $client = (new ClientFence\Mod\Client\Entity\Client())->setEmail('staff' . ++$made . '@example.test');
        $em->persist($client);
        $em->flush();

        return (int) $client->getId();
    };
    $site = static fn (int $id): mixed => $di['dbal']->fetchOne('SELECT site FROM client WHERE id = ?', [$id]);
    $refused = static fn (Pimple\Container $di, string $key): Closure => static fn (): mixed => Site::onKey($di, $key, static fn (): never => throw new LogicException('made'));

    // Staff on the primary site choose C; staff working in a request on B choose nothing.
    $onC = Site::onKey($di, 'shop/c', $make);
    $di['site'] = siteB();
    $chosenNone = [Site::onKey($di, null, $make), Site::onKey($di, '', $make)];

    expect([$site($onC), $site($chosenNone[0]), $site($chosenNone[1])])->toBe(['shop/c', 'shop/b', 'shop/b'])
        ->and(Site::current($di))->toEqual(siteB())
        // A switched-off module's key, a site its module does not serve, and any key without a site module.
        ->and($refused($di, 'gone/c'))->toThrow(ClientFence\InformationException::class, 'This site is not available.')
        ->and($refused($di, 'shop/zz'))->toThrow(ClientFence\InformationException::class, 'This site is not available.')
        ->and($refused(siteDi([]), 'shop/b'))->toThrow(ClientFence\InformationException::class, 'This site is not available.')
        ->and($made)->toBe(3);
});

test('an old row without a site of its own follows its client\'s current site; a stored key stays, also while its module is switched off', function (): void {
    $di = recordSiteDi();
    $db = $di['dbal'];
    $db->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $db->insert('client', ['id' => 8]);
    // Order #6 is older than sites; invoice #5 was made on B; invoice #9 on a site whose module is now switched off.
    $db->insert('client_order', ['id' => 6, 'client_id' => 7]);
    $db->insert('invoice', ['id' => 5, 'client_id' => 7, 'site' => 'shop/b']);
    $db->insert('invoice', ['id' => 9, 'client_id' => 7, 'site' => 'gone/b']);
    $db->insert('support_ticket', ['id' => 4, 'client_id' => 8]);
    $before = [Site::forRecord($di, 'order', 6)->key, Site::forRecord($di, 'invoice', 5)->key];
    // The client's home site changes (a site module moves the client to C).
    $db->update('client', ['site' => 'shop/c'], ['id' => 7]);

    expect($before)->toBe(['shop/b', 'shop/b'])
        ->and([Site::forRecord($di, 'order', 6)->key, Site::forRecord($di, 'invoice', 5)->key])->toBe(['shop/c', 'shop/b'])
        // The switched-off module's key is kept as stored: its records are on the primary site, and no module decides for them.
        ->and([Site::storedKey($di, 'invoice', 9), Site::forRecord($di, 'invoice', 9)->key, Site::capability($di, 'gone/b', 'siteByKey')])->toBe(['gone/b', null, null])
        // A client and its records from before sites are on the primary site.
        ->and([Site::storedKey($di, 'ticket', 4), Site::forRecord($di, 'ticket', 4)])->toEqual([null, Site::primary()]);
});

/** A site module whose clientSiteAccess() answers `$answer` (or throws it) and keeps what it was asked. */
function siteAccessPolicy(mixed $answer): object
{
    return new class($answer) {
        public array $asked = [];

        public function __construct(public mixed $answer)
        {
        }

        public function clientSiteAccess(int $clientId, Site $site, string $operation): ?bool
        {
            $this->asked[] = [$clientId, $site->key, $operation];

            return $this->answer instanceof Throwable ? throw $this->answer : $this->answer;
        }
    };
}

test('a client may start a session on a site as its module answers, asked again every time; a failure refuses; nothing is asked without a site module', function (): void {
    $policy = siteAccessPolicy(true);
    $di = siteDi(['shop' => $policy]);
    $di['site'] = servedShop();
    $answers = [];
    foreach ([true, false, null, new RuntimeException('the database is down')] as $answer) {
        $policy->answer = $answer;
        $answers[] = Site::admitsClient($di, 7, 'sign-in');
    }
    // On the primary site the one site module with the method answers.
    unset($di['site']);
    $policy->answer = false;
    $answers[] = Site::admitsClient($di, 7, 'switch');
    $none = siteAccessPolicy(false);

    expect($answers)->toBe([true, false, true, false, false])
        ->and($policy->asked)->toBe([...array_fill(0, 4, [7, 'shop/shop', 'sign-in']), [7, null, 'switch']])
        ->and(array_column(array_column($di['logger']->calls, 'params'), 0))->toBe(['Client #7 was refused on shop.example.test: the database is down'])
        ->and(Site::admitsClient(siteDi([], ['shop' => $none]), 7, 'sign-in'))->toBeTrue()
        ->and($none->asked)->toBe([]);
});

test('only a public method offers a capability: a module\'s private helper of the same name does not hide another module\'s answer', function (): void {
    $alpha = capableSites('alpha');
    $helper = new class {
        public function check(): ?string
        {
            return $this->seriesFor();
        }

        private function seriesFor(): ?string
        {
            return 'helper';
        }
    };
    $di = siteDi(['alpha' => $alpha, 'beta' => $helper]);

    expect(Site::capability($di, null, 'seriesFor'))->toBe($alpha)
        ->and(Site::capability($di, 'beta/b', 'seriesFor'))->toBeNull()
        ->and($di['logger']->calls)->toBe([]);
});

/** The module "shop" serving site B (key "shop/b") whose sitePresentation() answers `$answer`; it keeps what it was asked. */
function identitySites(mixed $answer): object
{
    return new class($answer) {
        /** @var list<string|null> */
        public array $asked = [];

        public function __construct(private readonly mixed $answer)
        {
        }

        public function site(string $host): ?Site
        {
            return $host === 'b.example.test' ? new Site('https://b.example.test/', $host, 'b') : null;
        }

        public function siteByKey(string $key): ?Site
        {
            return $key === 'b' ? new Site('https://b.example.test/', 'b.example.test', 'b') : null;
        }

        public function sitePresentation(Site $site): mixed
        {
            $this->asked[] = $site->key;

            return $this->answer;
        }
    };
}

test('without a site module, and on the primary site, no identity is asked: the core\'s company, language and theme stay', function (): void {
    $none = siteDi([], ['client' => identitySites(['language' => 'de_DE'])]);
    $shop = identitySites(['company' => ['name' => 'Shop B']]);
    $primary = recordSiteDi($shop);

    expect(Site::presentation($none))->toBe([])
        ->and(Site::presentation($primary))->toBe([])
        ->and($shop->asked)->toBe([])
        ->and($none['logger']->calls)->toBe([]);
});

test('a page, document or email made for site B shows B\'s company values, in the language asked where B has them; the site\'s own address stays, and B is asked once per request', function (array $emailOverride, ?string $emailLogo): void {
    $shop = identitySites([
        'company' => ['name' => 'Shop B', 'vat_number' => 'VAT-B', 'logo_url' => 'https://b.example.test/logo.png', 'tel' => null, 'www' => 'https://elsewhere.example.test/', 'unknown' => 'x'] + $emailOverride,
        'company_locales' => ['de_DE' => ['name' => 'Shop B GmbH']],
        'theme' => 'palisade',
    ]);
    $di = recordSiteDi($shop);
    $di['dbal']->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    foreach (['company_name' => 'Acme', 'company_vat_number' => 'VAT-A', 'company_tel' => '+1 555', 'company_address_1' => 'Main 1', 'company_logo' => 'public/branding/logo.png', 'company_logo_dark' => 'public/uploads/brand/logo-dark-0123456789abcdef.png'] as $param => $value) {
        $di['dbal']->insert('setting', ['param' => $param, 'value' => $value]);
    }
    $system = new ClientFence\Mod\System\Service();
    $system->setDi($di);
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'system' ? $system : $sites($name));
    $fields = fn (array $company): array => array_intersect_key($company, array_flip(['www', 'name', 'vat_number', 'tel', 'address_1', 'logo_url', 'logo_url_email', 'unknown']));

    $b = Site::within($di, siteB(), fn (): array => $system->getCompany());
    $bGerman = Site::within($di, siteB(), fn (): array => $system->getCompany('de_DE'));

    expect($fields($b))->toEqual(['www' => 'https://b.example.test/', 'name' => 'Shop B', 'vat_number' => 'VAT-B', 'tel' => null, 'address_1' => 'Main 1', 'logo_url' => 'https://b.example.test/logo.png', 'logo_url_email' => $emailLogo])
        ->and($b['logo_url_dark'])->toBe('https://b.example.test/logo.png')
        ->and($b['logo_url_email_dark'])->toBeNull()
        ->and($system->getCompany()['logo_url_email_dark'])->toBe(SYSTEM_URL . 'public/uploads/brand/logo-dark-0123456789abcdef.png')
        ->and($bGerman['name'])->toBe('Shop B GmbH')
        ->and($fields($system->getCompany()))->toEqual(['www' => SYSTEM_URL, 'name' => 'Acme', 'vat_number' => 'VAT-A', 'tel' => '+1 555', 'address_1' => 'Main 1', 'logo_url' => SYSTEM_URL . 'public/branding/logo.png', 'logo_url_email' => SYSTEM_URL . 'public/branding/logo.png'])
        ->and($shop->asked)->toBe(['shop/b']);
})->with([
    'explicit SVG email logo' => [['logo_url_email' => 'https://b.example.test/mail.svg'], null],
    'site logo alone' => [[], 'https://b.example.test/logo.png'],
]);

test('a site\'s brand name reaches the company values, and the primary site has none', function (): void {
    $di = recordSiteDi(identitySites(['company' => ['name' => 'Shop B Ltd', 'brand_name' => 'Shop B']]));
    $di['dbal']->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $system = new ClientFence\Mod\System\Service();
    $system->setDi($di);
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'system' ? $system : $sites($name));

    $b = Site::within($di, siteB(), fn (): array => $system->getCompany());

    expect($b['brand_name'])->toBe('Shop B')
        ->and($b['name'])->toBe('Shop B Ltd')
        ->and($system->getCompany()['brand_name'])->toBeNull();
});

test('a site logo given as a path gives emails a full address on that site', function (): void {
    $di = recordSiteDi(identitySites(['company' => ['logo_url' => '/public/branding/b.png']]));
    $di['dbal']->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $system = new ClientFence\Mod\System\Service();
    $system->setDi($di);
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'system' ? $system : $sites($name));

    $b = Site::within($di, siteB(), fn (): array => $system->getCompany());

    expect($b['logo_url_email'])->toBe('https://b.example.test/public/branding/b.png')
        ->and($b['logo_url'])->toBe('/public/branding/b.png');
});

test('the seller an invoice keeps is that of the site the invoice is on, also when staff make it on the primary site', function (): void {
    $di = recordSiteDi();
    $di['dbal']->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $di['dbal']->insert('invoice', ['id' => 5, 'client_id' => 7]);
    $di['dbal']->insert('client', ['id' => 8]);
    $di['dbal']->insert('invoice', ['id' => 6, 'client_id' => 8]);
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    // The company of the site it is asked on.
    $system->allows('getCompany')->andReturnUsing(fn (): array => ['name' => Site::current($di)->key ?? 'primary']);
    $system->allows('getParamValue')->andReturn(1);
    $system->allows('reserveNextNumericParamValue')->andReturn(1);
    $system->allows('setParamValue');
    $clients = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clients->allows('toApiArray')->andReturn([]);
    $tax = Mockery::mock(ClientFence\Mod\Invoice\ServiceTax::class);
    $tax->allows('getTaxRateForClient');
    $db = Mockery::mock('ClientFence\Database');
    $db->allows('load')->andReturn($client);
    $db->allows('store');
    $di['db'] = $db;
    $di['mod_config'] = $di->protect(fn (): array => []);
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => match (true) {
        $sub === 'Tax' => $tax,
        $name === 'Client' => $clients,
        in_array($name, ['extension', 'shop'], true) => $sites($name),
        default => $system,
    });
    $service = new ClientFence\Mod\Invoice\Service();
    $service->setDi($di);
    $di['site'] = Site::primary();
    $sellers = [];
    foreach ([5 => 7, 6 => 8] as $id => $clientId) {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new Tests\Helpers\DummyBean());
        $invoice->id = $id;
        $invoice->client_id = $clientId;
        $service->setInvoiceDefaults($invoice);
        $sellers[] = $invoice->seller_company;
    }

    expect($sellers)->toBe(['shop/b', 'primary'])
        ->and(Site::current($di))->toEqual(Site::primary());
});

test('site B\'s pages use its client theme, never an admin theme; a theme that is not there gives the core\'s fallback; the primary site keeps the setting', function (mixed $theme, string $expected): void {
    $di = recordSiteDi(identitySites($theme === null ? null : ['theme' => $theme]));
    $db = Mockery::mock('ClientFence\Database');
    $db->allows('getCell')->andReturn('admin_default');
    $di['db'] = $db;
    ClientFence\Mod\Theme\Service::clearThemeCache();
    $themes = new ClientFence\Mod\Theme\Service();
    $themes->setDi($di);

    try {
        expect(Site::within($di, siteB(), fn (): string => $themes->getCurrentClientAreaThemeCode()))->toBe($expected)
            // A stored admin theme stays as the core keeps it today, on the primary site.
            ->and($themes->getCurrentClientAreaThemeCode())->toBe('admin_default');
    } finally {
        ClientFence\Mod\Theme\Service::clearThemeCache();
    }
})->with([
    'its own theme' => ['palisade', 'palisade'],
    'an admin theme' => ['admin_default', 'palisade'],
    'a theme that is not there' => ['gone_theme', 'palisade'],
    'no theme of its own' => [null, 'admin_default'],
]);

test('a site module that answers its identity with values of the wrong shape fails what shows it, never shows another site\'s', function (mixed $answer): void {
    $di = recordSiteDi(identitySites($answer));

    expect(fn () => Site::presentation($di, siteB()))->toThrow(UnexpectedValueException::class, 'The site shop/b answered sitePresentation');
})->with([
    'not a list of values' => ['Shop B'],
    'company values that are not text' => [['company' => ['name' => ['Shop B']]]],
    'a language list that is not text' => [['company_locales' => ['de_DE' => 'Shop B GmbH']]],
    'a theme that is not text' => [['theme' => 42]],
    'a Terms address that is not a web address' => [['terms_url' => 'ftp://b.example.test/terms']],
    'a Privacy Policy address that is too long' => [['privacy_url' => 'https://b.example.test/' . str_repeat('p', 300)]],
]);

test('site B\'s pages, checkout and Google sign-up link its own Terms and Privacy Policy; the primary site keeps its pages and the Google settings\' addresses', function (): void {
    $di = recordSiteDi(identitySites(['terms_url' => 'https://b.example.test/terms', 'privacy_url' => 'https://b.example.test/privacy']));
    $di['dbal']->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $di['mod_config'] = $di->protect(fn (string $name): array => $name === 'client' ? ['google_terms_url' => 'https://acme.example.test/terms', 'google_privacy_url' => 'https://acme.example.test/privacy'] : []);
    $system = new ClientFence\Mod\System\Service();
    $system->setDi($di);
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'system' ? $system : $sites($name));
    $links = fn (): array => [
        array_intersect_key($system->getCompany(), ['terms_url' => true, 'privacy_url' => true]),
        array_intersect_key(ClientFence\Mod\Client\Google::config($di), ['google_terms_url' => true, 'google_privacy_url' => true]),
    ];

    // The templates link guest.system_company.terms_url, else 'tos'|url (palisade mod_cart_index, mod_order_product, mod_invoice_quote, mod_page_signup).
    expect(Site::within($di, siteB(), $links))->toBe([
        ['terms_url' => 'https://b.example.test/terms', 'privacy_url' => 'https://b.example.test/privacy'],
        ['google_terms_url' => 'https://b.example.test/terms', 'google_privacy_url' => 'https://b.example.test/privacy'],
    ])
        ->and($links())->toBe([[], ['google_terms_url' => 'https://acme.example.test/terms', 'google_privacy_url' => 'https://acme.example.test/privacy']]);
});

/**
 * The module "shop" serving site B (key "shop/b"; it no longer knows C) with the email capabilities: B's identity
 * `$look` (sitePresentation(): its sender and company values), B's version of mod_invoice_created (a broken one of mod_invoice_paid, one of the wrong shape
 * of mod_bad_shape) and B's mailer `$dsn`. It keeps what it was asked.
 */
function mailSites(mixed $dsn = 'null://null', mixed $look = ['from_email' => 'hello@b.example.test', 'from_name' => 'Shop B', 'company' => ['name' => 'Shop B', 'signature' => '<p>Team B</p>', 'logo_url_email' => 'https://b.example.test/logo.png', 'unknown' => 'x']]): object
{
    return new class($dsn, $look) {
        /** @var list<array<int, mixed>> */
        public array $asked = [];

        public function __construct(private readonly mixed $dsn, private readonly mixed $look)
        {
        }

        public function site(string $host): ?Site
        {
            return $host === 'b.example.test' ? new Site('https://b.example.test/', $host, 'b') : null;
        }

        public function siteByKey(string $key): ?Site
        {
            return $key === 'b' ? new Site('https://b.example.test/', 'b.example.test', 'b') : null;
        }

        public function sitePresentation(Site $site): mixed
        {
            $this->asked[] = ['sitePresentation', $site->key];

            return $this->look;
        }

        public function mailTemplate(Site $site, string $code, string $locale): mixed
        {
            $this->asked[] = ['mailTemplate', $site->key, $code, $locale];

            return match ($code) {
                'mod_invoice_created' => ['subject' => 'B: invoice {{ invoice.id }}', 'content' => 'B body'],
                'mod_bad_shape' => ['subject' => 'B: only a subject'],
                default => null,
            };
        }

        public function mailTransport(Site $site): mixed
        {
            $this->asked[] = ['mailTransport', $site->key];

            return $this->dsn;
        }
    };
}

test('without a site module, and on the primary site, an email with no stored site keeps the Email settings', function (): void {
    $settings = ['mailer' => 'smtp', 'smtp_host' => 'mail.example.test'];
    $none = siteDi([], ['client' => mailSites()]);
    $none['dbal'] = Mockery::mock(Doctrine\DBAL\Connection::class);
    $none['dbal']->expects('fetchOne')->with('SELECT site FROM email_queue WHERE id = ?', [1])->andReturnNull();
    $shop = mailSites();
    $primary = recordSiteDi($shop);
    $primary['dbal']->insert('email_queue', ['id' => 1]);

    foreach ([$none, $primary] as $di) {
        expect(ClientFence\Mod\Email\SiteMail::presentation($di))->toBe([])
            ->and(ClientFence\Mod\Email\SiteMail::template($di, 'mod_invoice_created', 'en_US'))->toBeNull()
            ->and(ClientFence\Mod\Email\SiteMail::transport($di, null, $settings))->toBe($settings)
            ->and(ClientFence\Mod\Email\SiteMail::transport($di, 1, $settings))->toBe($settings)
            ->and($di['logger']->calls)->toBe([]);
    }
    expect($shop->asked)->toBe([]);
});

test('a client\'s email on site B has B\'s sender and B\'s version of its template in the email\'s language; a caller\'s own sender and staff emails keep theirs', function (): void {
    $shop = mailSites();
    $di = recordSiteDi($shop);
    $di['dbal']->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $di['dbal']->insert('invoice', ['id' => 5, 'client_id' => 7]);
    $headers = new ArrayObject();
    [$service] = siteEmailService($di, $headers);
    $di['site'] = Site::primary();

    $service->sendTemplate(['code' => 'mod_invoice_created', 'to' => 'b@example.test', 'invoice' => ['id' => 5]]);
    $service->sendTemplate(['code' => 'mod_invoice_created', 'to' => 'b@example.test', 'invoice' => ['id' => 5], 'from' => 'own@example.test', 'from_name' => 'Own']);
    $service->sendTemplate(['code' => 'mod_invoice_created', 'to_admin' => 1, 'invoice' => ['id' => 5]]);

    expect($headers->getArrayCopy())->toBe([
        ['hello@b.example.test', 'Shop B', 'B: invoice {{ invoice.id }}'],
        ['own@example.test', 'Own', 'B: invoice {{ invoice.id }}'],
        ['billing@example.test', 'billing@example.test', 'Invoice'],
    ])
        // The identity is asked once per site in a request; the staff email asks nothing.
        ->and(array_column($shop->asked, 0))->toBe(['mailTemplate', 'sitePresentation', 'mailTemplate'])
        ->and(array_unique(array_column($shop->asked, 1)))->toBe(['shop/b'])
        ->and($shop->asked[0][3])->toBe($service->recipientLocale(null));
});

test('Send Email to a client of site B without a named sender sends from site B\'s sender', function (): void {
    $di = recordSiteDi(mailSites());
    $di['dbal']->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $api = new ClientFence\Mod\Email\Api\Admin();
    $api->setDi($di);
    $service = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $service->shouldReceive('renderHtmlInLayout')->andReturn('<html>x</html>');
    $service->shouldReceive('sendMail')->once()->with('b@example.test', 'hello@b.example.test', 'Hi', '<html>x</html>', 'B', 'Shop B', 7)->andReturn(true);
    $api->setService($service);
    $mods = $di->raw('mod');
    $di['mod'] = $di->protect(fn (string $name): object => $name === 'email' ? Mockery::mock(['getConfig' => ['from_email' => 'settings@example.test']]) : $mods($name));
    $modules = $di->raw('mod_service');
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Staff' ? Mockery::mock(['checkPermissionsAndThrowException' => null]) : $modules($name));

    expect($api->send(['client_id' => 7, 'to' => 'b@example.test', 'to_name' => 'B', 'subject' => 'Hi', 'content' => 'Hello']))->toBeTrue();
});

test('Send Email without a named sender refuses when no sender address is set anywhere', function (): void {
    $api = apiEndpoint(new ClientFence\Mod\Email\Api\Admin());
    $di = $api->getDi();
    $di['mod'] = $di->protect(fn (string $name): object => Mockery::mock(['getConfig' => []]));
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $system->shouldReceive('getParamValue')->andReturn('');
    $modules = $di->raw('mod_service');
    $di['mod_service'] = $di->protect(fn (string $name): object => strtolower($name) === 'system' ? $system : $modules($name));
    $service = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $service->shouldReceive('renderHtmlInLayout')->andReturn('<html>x</html>');
    $service->shouldNotReceive('sendMail');
    $api->setService($service);

    expect(fn () => $api->send(['to' => 'b@example.test', 'to_name' => 'B', 'subject' => 'Hi', 'content' => 'Hello']))->toThrow(ClientFence\InformationException::class, 'The "from" email address cannot be empty');
});

test('a site without a sender of its own sends from its company email and name, before the Email settings\' sender', function (): void {
    $di = recordSiteDi(mailSites(look: ['company' => ['email' => 'desk@b.example.test', 'name' => 'Shop B']]));

    expect(Site::within($di, siteB(), fn (): array => ClientFence\Mod\Email\SiteMail::presentation($di)))->toBe(['from_email' => 'desk@b.example.test', 'from_name' => 'Shop B']);
});

test('a signature of the email\'s site comes before the Email settings\' one; without one, and on the primary site, the Email settings\' signature stays', function (): void {
    $signatureOf = function (Pimple\Container $di, ?Site $site): string {
        $system = Mockery::mock();
        $system->allows('getCompany')->andReturnUsing(fn (): array => Site::current($di)->key === null ? ['name' => 'Acme', 'signature' => 'Acme team'] : ['name' => 'Shop B', 'signature' => '<p>Team B</p>']);
        $sites = $di['mod_service'];
        $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'system' ? $system : $sites($name));
        $modules = $di['mod'];
        $emailModule = Mockery::mock(ClientFence\Module::class);
        $emailModule->allows('getConfig')->andReturn(['signature' => 'The Acme team']);
        $di['mod'] = $di->protect(fn (string $name): object => $name === 'email' ? $emailModule : $modules($name));
        $render = fn (): string => (string) (new ClientFence\Twig\TwigFactory($di))->createEmailEnvironment('UTC', 'en_US')->getGlobals()['guest']['system_email']['signature'];

        return $site === null ? $render() : Site::within($di, $site, $render);
    };

    expect($signatureOf(recordSiteDi(mailSites()), siteB()))->toBe('<p>Team B</p>')
        ->and($signatureOf(recordSiteDi(mailSites()), null))->toBe('The Acme team')
        ->and($signatureOf(recordSiteDi(mailSites(look: ['company' => ['name' => 'Shop B']])), siteB()))->toBe('The Acme team');
});

test('a queued email leaves through the mailer of the site it was queued for; only an old row without a site or a site without its own mailer uses the Email settings', function (): void {
    $settings = ['mailer' => 'smtp', 'smtp_host' => 'mail.example.test'];
    $di = recordSiteDi(mailSites());
    foreach ([1 => 'shop/b', 2 => null, 3 => 'shop/c', 4 => 'gone/b'] as $id => $key) {
        $di['dbal']->insert('email_queue', ['id' => $id, 'site' => $key]);
    }
    $none = recordSiteDi(mailSites(null));
    $none['dbal']->insert('email_queue', ['id' => 1, 'site' => 'shop/b']);
    $transport = fn (?int $id): array => ClientFence\Mod\Email\SiteMail::transport($di, $id, $settings);
    $siteB = ['mailer' => 'custom', 'custom_dsn' => 'null://null'] + $settings;

    expect($transport(1))->toBe($siteB)
        ->and($transport(2))->toBe($settings)
        // Sent at once (a sign-in email): on the site it is built on.
        ->and(Site::within($di, siteB(), fn (): array => $transport(null)))->toBe($siteB)
        ->and($transport(null))->toBe($settings)
        ->and(ClientFence\Mod\Email\SiteMail::transport($none, 1, $settings))->toBe($settings);
    expect(fn () => $transport(3))->toThrow(ClientFence\SiteUnavailableException::class)
        // A switched-off site module means no sites: its mail leaves with the Email settings.
        ->and($transport(4))->toBe($settings);
});

test('on() refuses the work of a record whose site is lapsed or retired, unless not strict; a switched-off module\'s record runs on the primary site', function (): void {
    $di = recordSiteDi(mailSites());
    $di['dbal']->insert('client_order', ['id' => 1, 'site' => 'shop/c']);
    $di['dbal']->insert('client_order', ['id' => 2, 'site' => 'gone/b']);

    expect(fn () => Site::on($di, 'order', 1, fn (): string => 'ran'))->toThrow(ClientFence\SiteUnavailableException::class)
        ->and(Site::on($di, 'order', 1, fn (): ?string => Site::current($di)->key, false))->toBeNull()
        ->and(Site::on($di, 'order', 2, fn (): ?string => Site::current($di)->key))->toBeNull();
});

test('a document of a record whose site is lapsed or retired waits with a 503 message; a switched-off module\'s is made on the primary site', function (): void {
    $di = recordSiteDi(mailSites());
    $di['dbal']->insert('invoice', ['id' => 1, 'site' => 'shop/c']);
    $di['dbal']->insert('invoice', ['id' => 2, 'site' => 'gone/b']);

    expect(fn () => Site::forDocument($di, 'invoice', 1))->toThrow(ClientFence\InformationException::class, 'This site is not available.')
        ->and(Site::forDocument($di, 'invoice', 2)->key)->toBeNull();
});

test('a record stamped on the primary site (an empty site) resolves to the primary site in a strict lookup', function (): void {
    expect(Site::byKeyStrict(recordSiteDi(mailSites()), '')->key)->toBeNull();
});

test('a failed stored-site read blocks queued delivery', function (): void {
    $di = siteDi([], []);
    $di['dbal'] = Mockery::mock(Doctrine\DBAL\Connection::class);
    $di['dbal']->expects('fetchOne')->with('SELECT site FROM email_queue WHERE id = ?', [1])
        ->andThrow(new RuntimeException('Database unavailable'));

    expect(fn () => ClientFence\Mod\Email\SiteMail::transport($di, 1, []))
        ->toThrow(ClientFence\SiteUnavailableException::class);
});

test('the queue and a client\'s sign-in email send through the site\'s mailer, a staff member\'s through the Email settings', function (): void {
    $di = recordSiteDi(mailSites());
    $di['dbal']->insert('email_queue', ['id' => 1, 'site' => 'shop/b']);
    $di['dbal']->insert('email_queue', ['id' => 2]);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->allows('executeStatement')->andReturn(1);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->allows('getConnection')->andReturn($connection);
    // The Email service keeps its typed repositories (setDi()).
    $em->allows('getRepository')->andReturnUsing(fn (string $class): object => Mockery::mock(str_replace('\\Entity\\', '\\Repository\\', $class) . 'Repository')->shouldIgnoreMissing());
    $di['em'] = $em;
    $di['mod_service']('extension')->allows('isExtensionActive')->andReturn(false);
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $system->allows('getParamValue')->andReturn('company@example.test');
    $sites = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'system' ? $system : $sites($name));
    // The Email settings' mailer cannot send: only an email through the site's mailer (null://, sends nothing) leaves.
    $modules = $di['mod'];
    $emailModule = Mockery::mock(ClientFence\Module::class);
    $emailModule->allows('getConfig')->andReturn(['mailer' => 'unknown', 'cancel_after' => 5]);
    $di['mod'] = $di->protect(fn (string $name): object => $name === 'email' ? $emailModule : $modules($name));
    $service = new ClientFence\Mod\Email\Service();
    $service->setDi($di);
    $queued = [];
    foreach ([1, 2] as $id) {
        $queue = (new ClientFence\Mod\Email\Entity\QueuedEmail())->setSubject('Invoice')->setSender('hello@b.example.test')->setRecipient('b@example.test')->setContent('Body');
        Tests\Helpers\setEntityId($queue, $id);
        $queued[$id] = $queue;
    }
    $mailNow = fn (bool $client) => (new ReflectionMethod(ClientFence\Mod\Clientfence\SignInSecurity::class, 'mailNow'))->invoke(null, $di, 'b@example.test', 'B', 'PIN', '<p>PIN</p>', $client);

    withAppEnv('prod', function () use ($service, $queued): void {
        foreach ($queued as $queue) {
            (new ReflectionMethod($service, '_sendFromQueue'))->invoke($service, $queue);
        }
    });

    expect($queued[1]->getStatus())->toBe('sending')
        ->and($queued[2]->getStatus())->toBe(ClientFence\Mod\Email\Entity\QueuedEmail::STATUS_FAILED)
        ->and(withAppEnv('prod', fn () => Site::within($di, siteB(), fn () => $mailNow(true))))->toBeNull()
        ->and(fn () => withAppEnv('prod', fn () => Site::within($di, siteB(), fn () => $mailNow(false))))->toThrow(ClientFence\InformationException::class, 'Unknown mail transport')
        ->and(fn () => withAppEnv('prod', fn () => $mailNow(true)))->toThrow(ClientFence\InformationException::class, 'Unknown mail transport');
});

test('a site module that answers with values of the wrong shape fails the email, never sends it as another site\'s', function (mixed $dsn, mixed $look, string $ask): void {
    $di = recordSiteDi(mailSites($dsn, $look));
    $call = match ($ask) {
        'presentation' => fn () => ClientFence\Mod\Email\SiteMail::presentation($di),
        'template' => fn () => ClientFence\Mod\Email\SiteMail::template($di, 'mod_bad_shape', 'en_US'),
        'transport' => fn () => ClientFence\Mod\Email\SiteMail::transport($di, null, []),
    };

    expect(fn () => Site::within($di, siteB(), $call))->toThrow(UnexpectedValueException::class, 'The site shop/b answered ');
})->with([
    'a sender that is not an address' => [null, ['from_email' => 'not an address'], 'presentation'],
    'company values that are not text' => [null, ['company' => ['name' => ['Shop B']]], 'presentation'],
    'not a list of values' => [null, 'Shop B', 'presentation'],
    'a template without its content' => [null, null, 'template'],
    'a mailer that is not a DSN' => [42, null, 'transport'],
]);

test('visitor pricing uses an enabled site default and refuses an unavailable selection', function (mixed $answer, ?array $offered, ?string $expected): void {
    $shop = new class($answer, $offered) {
        public function __construct(private readonly mixed $answer, private readonly ?array $offered)
        {
        }

        public function siteDefaultCurrency(Site $site): mixed
        {
            if ($this->answer instanceof Throwable) {
                throw $this->answer;
            }

            return $this->answer;
        }

        public function visibility(string $resource, Site $site): ?array
        {
            return $this->offered;
        }
    };
    $repo = Mockery::mock(\ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $repo->shouldReceive('findOneByCode')->with('EUR')->andReturn(new \ClientFence\Mod\Currency\Entity\Currency('EUR'));
    $repo->shouldReceive('findOneByCode')->with('XYZ')->andReturnNull();
    $currency = Mockery::mock(\ClientFence\Mod\Currency\Service::class);
    $currency->shouldReceive('getCurrencyRepository')->andReturn($repo);
    $di = siteDi(['shop' => $shop], ['currency' => $currency]);
    $di['site'] = servedShop();
    $session = Mockery::mock(\ClientFence\Session::class);
    $session->shouldReceive('getId')->andReturn('visitor');
    $session->shouldReceive('get')->with('client_id')->andReturnNull();
    $di['session'] = $session;
    $cartRepo = Mockery::mock(\ClientFence\Mod\Cart\Repository\CartRepository::class);
    $cartRepo->shouldReceive('findBySessionId')->with('visitor')->andReturnNull();
    $em = Mockery::mock(\Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(\ClientFence\Mod\Cart\Entity\Cart::class)->andReturn($cartRepo);
    $em->shouldReceive('getConnection')->andReturn(Mockery::mock(\Doctrine\DBAL\Connection::class));
    $di['em'] = $em;
    $cart = new \ClientFence\Mod\Cart\Service();
    $cart->setDi($di);

    if ($expected === null) {
        expect($cart->sessionCurrencyCode(...))->toThrow(\ClientFence\InformationException::class, 'Currency selection is unavailable on this site.');
    } else {
        expect($cart->sessionCurrencyCode())->toBe($expected);
    }
})->with([
    'brand preference with base also offered' => ['EUR', ['USD', 'EUR'], 'EUR'],
    'hidden currency' => ['EUR', ['USD'], null],
    'unknown currency' => ['XYZ', ['XYZ'], null],
    'no choices even without a preference' => [null, [], null],
    'failed hook' => [new RuntimeException('provider failed'), ['USD'], null],
]);

/** A site module's service that answers taxSettings() with `$answer` (a Throwable is thrown). */
function taxSite(mixed $answer): object
{
    return new class($answer) {
        public function __construct(private readonly mixed $answer)
        {
        }

        public function taxSettings(Site $site): mixed
        {
            if ($this->answer instanceof Throwable) {
                throw $this->answer;
            }

            return $this->answer;
        }
    };
}

function taxClient(?string $country, ?string $state, bool $exempt = false): Model_Client
{
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 7;
    $client->country = $country;
    $client->state = $state;
    $client->tax_exempt = $exempt;

    return $client;
}

test('a site\'s own tax policy replaces the Tax settings and rules, found by state, then country, then for every country', function (): void {
    $rules = [
        ['name' => 'Everywhere', 'rate' => '5', 'country' => null, 'state' => null],
        ['name' => 'Germany', 'rate' => '19', 'country' => 'DE', 'state' => ''],
        ['name' => 'Bavaria', 'rate' => '7.5', 'country' => 'de', 'state' => 'BY'],
    ];
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $system->shouldNotReceive('getParamValue');
    $di = siteDi(['shop' => taxSite(['enabled' => true, 'inclusive' => true, 'rules' => $rules])], ['system' => $system]);
    $di['site'] = servedShop();
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldNotReceive('findOne');
    $di['db'] = $db;
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldNotReceive('fetchOne');
    $di['dbal'] = $dbal;
    $clients = new ClientFence\Mod\Client\Service();
    $clients->setDi($di);
    $tax = new ClientFence\Mod\Invoice\ServiceTax();
    $tax->setDi($di);
    $invoices = new ClientFence\Mod\Invoice\Service();
    $invoices->setDi($di);
    $rate = function (Model_Client $client) use ($tax): array {
        $title = '';

        return [$tax->getLocationTaxRate($client, $title), $title];
    };

    expect($rate(taxClient('DE', 'by')))->toBe(['7.5', 'Bavaria'])
        ->and($rate(taxClient('DE', 'HH')))->toBe(['19', 'Germany'])
        ->and($rate(taxClient('FR', 'BY')))->toBe(['5', 'Everywhere'])
        ->and($clients->isClientTaxable(taxClient('DE', null)))->toBeTrue()
        ->and($clients->isClientTaxable(taxClient('DE', null, true)))->toBeFalse()
        ->and($invoices->pricesIncludeTax(7))->toBeTrue();
});

test('a site with an empty rule list charges no tax; a failed or invalid answer stops the calculation, never using the installation\'s rules', function (mixed $answer, ?string $error): void {
    $di = siteDi(['shop' => taxSite($answer)]);
    $di['site'] = servedShop();
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldNotReceive('findOne');
    $di['db'] = $db;
    $tax = new ClientFence\Mod\Invoice\ServiceTax();
    $tax->setDi($di);

    if ($error === null) {
        expect($tax->getLocationTaxRate(taxClient('DE', null)))->toBe(0);
    } else {
        expect(fn () => $tax->getLocationTaxRate(taxClient('DE', null)))->toThrow(ClientFence\InformationException::class, $error);
    }
})->with([
    'no rules' => [['enabled' => true, 'inclusive' => false, 'rules' => []], null],
    'failed hook' => [new RuntimeException('provider failed'), 'Tax cannot be calculated on this site right now.'],
    'a rate above 100' => [['enabled' => true, 'inclusive' => false, 'rules' => [['name' => 'VAT', 'rate' => 150, 'country' => 'DE', 'state' => null]]], 'Tax cannot be calculated on this site right now.'],
    'no inclusive switch' => [['enabled' => true, 'rules' => []], 'Tax cannot be calculated on this site right now.'],
]);

test('a prospect\'s quote is taxed by the rules of the quote\'s site for its country', function (): void {
    $di = siteDi(['shop' => taxSite(['enabled' => true, 'inclusive' => false, 'rules' => [
        ['name' => 'Shop VAT', 'rate' => '21', 'country' => 'NL', 'state' => null],
        ['name' => 'Shop rest', 'rate' => '10', 'country' => null, 'state' => null],
    ]])]);
    $di['site'] = servedShop();
    $rule = new ReflectionMethod(ClientFence\Mod\Invoice\Quotes::class, 'taxRule');

    expect($rule->invoke(null, $di, null, 'NL'))->toBe(['Shop VAT', 21.0])
        ->and($rule->invoke(null, $di, null, 'BE'))->toBe(['Shop rest', 10.0]);
});

test('the tax of work for a site that cannot be served now (lapsed, retired) stops, never using the primary site\'s policy', function (): void {
    $shop = new class {
        public function siteByKey(string $key): ?Site
        {
            return null;
        }

        public function taxSettings(Site $site): array
        {
            return ['enabled' => true, 'inclusive' => false, 'rules' => [['name' => 'Main VAT', 'rate' => '20', 'country' => null, 'state' => null]]];
        }
    };
    $di = siteDi(['shop' => $shop]);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchOne')->andReturn('shop/lapsed');
    $di['dbal'] = $dbal;
    $tax = new ClientFence\Mod\Invoice\ServiceTax();
    $tax->setDi($di);
    $message = 'Tax cannot be calculated on this site right now.';

    // A renewal or staff work on the record's site waits at on() itself; a main-site checkout for the site's client stops at the tax.
    expect(fn () => Site::on($di, 'client', 7, fn () => $tax->getLocationTaxRate(taxClient('DE', null))))->toThrow(ClientFence\SiteUnavailableException::class)
        ->and(fn () => $tax->getLocationTaxRate(taxClient('DE', null)))->toThrow(ClientFence\InformationException::class, $message);
});

test('inside a lenient on() (money already moved, a staff read) the tax of a lapsed site follows that on(): the primary site\'s policy', function (string $type, Closure $work, mixed $expected): void {
    $shop = new class {
        public function siteByKey(string $key): ?Site
        {
            return null;
        }

        public function taxSettings(Site $site): ?array
        {
            return $site->key === null ? ['enabled' => true, 'inclusive' => true, 'rules' => [['name' => 'Main VAT', 'rate' => '20', 'country' => null, 'state' => null]]] : null;
        }
    };
    $di = siteDi(['shop' => $shop]);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchOne')->andReturn('shop/lapsed');
    $di['dbal'] = $dbal;

    expect(Site::on($di, $type, 7, fn (): mixed => $work($di), false))->toBe($expected);
})->with([
    'the staff order page\'s first-payment read' => ['invoice', function (Pimple\Container $di): bool {
        $invoices = new ClientFence\Mod\Invoice\Service();
        $invoices->setDi($di);

        return $invoices->pricesIncludeTax();
    }, true],
    'a gateway subscription payment\'s renewal invoice' => ['order', function (Pimple\Container $di): mixed {
        $tax = new ClientFence\Mod\Invoice\ServiceTax();
        $tax->setDi($di);

        return $tax->getLocationTaxRate(taxClient('DE', null));
    }, '20'],
]);
/** A site module whose clientEmailScope() answers `$answer` (or throws it) and keeps the sites it was asked for. */
function emailPools(mixed $answer): object
{
    return new class($answer) {
        public array $asked = [];

        public function __construct(private readonly mixed $answer)
        {
        }

        public function siteByKey(string $key): ?Site
        {
            return $key === 'b' ? new Site('https://b.example.test/', 'b.example.test', 'b') : null;
        }

        public function clientEmailScope(Site $site): mixed
        {
            $this->asked[] = $site->key;

            return $this->answer instanceof Closure ? ($this->answer)($site) : ($this->answer instanceof Throwable ? throw $this->answer : $this->answer);
        }
    };
}

test('a site\'s pool of accounts is its module\'s answer kept under the module\'s name, the shared pool for null or without a site module; any other answer blocks', function (mixed $answer, ?string $expected): void {
    $shop = emailPools($answer);
    $di = siteDi(['shop' => $shop]);
    $di['site'] = siteB();

    if ($expected === null) {
        expect(fn () => Site::emailScope($di))->toThrow(ClientFence\InformationException::class, 'Accounts on this site are not available right now. Please try again later.')
            ->and($di['logger']->calls)->toHaveCount(1);
    } else {
        expect(Site::emailScope($di))->toBe($expected)
            ->and($di['logger']->calls)->toBe([]);
    }
    expect($shop->asked)->toBe(['shop/b'])
        ->and(Site::emailScope(siteDi([], ['shop' => $shop]), siteB()))->toBe('')
        ->and($shop->asked)->toBe(['shop/b']);
})->with([
    'its own pool' => ['b', 'shop/b'],
    'the shared pool' => [null, ''],
    'not an identifier' => ['B b', null],
    'not text' => [42, null],
    'a failure' => [new RuntimeException('the database is down'), null],
]);

test('the same email is one account in each pool of accounts: a site\'s sign-up, sign-in and email checks look only in its pool', function (): void {
    $di = recordSiteDi(emailPools(static fn (Site $site): ?string => $site->key === 'shop/b' ? 'b' : null));
    $em = siteEntityManager($di);
    $di['em'] = $em;
    $auth = Mockery::mock(ClientFence\Authorization::class);
    $auth->allows('authorizeUser')->andReturnUsing(static fn (?object $client): ?object => $client);
    $di['auth'] = $auth;
    $make = static function (string $email, string $scope) use ($em): ClientFence\Mod\Client\Entity\Client {
        $client = (new ClientFence\Mod\Client\Entity\Client())->setEmail($email)->setEmailScope($scope);
        $em->persist($client);
        $em->flush();

        return $client;
    };
    $service = new ClientFence\Mod\Client\Service();
    $service->setDi($di);
    $shared = $make('same@example.test', '');
    $other = $make('other@example.test', 'shop/b');
    $di['dbal']->update('client', ['site' => 'shop/b'], ['id' => $other->getId()]);

    // On site B the shared account is not there: B signs up an account of its own with the same email.
    $di['site'] = siteB();
    expect($service->clientAlreadyExists('same@example.test'))->toBeFalse()
        ->and($service->authorizeClient('same@example.test', 'secret'))->toBeNull()
        ->and($service->emailAlreadyRegistered('same@example.test', $other))->toBeFalse();
    $own = $make('same@example.test', 'shop/b');
    expect($service->clientAlreadyExists('same@example.test'))->toBeTrue()
        ->and($service->authorizeClient('same@example.test', 'secret')?->getId())->toBe($own->getId())
        ->and($service->emailAlreadyRegistered('same@example.test', $other))->toBeTrue();

    // The primary site keeps the shared account; staff there check a new client in the shared pool.
    unset($di['site']);
    expect($service->authorizeClient('same@example.test', 'secret')?->getId())->toBe($shared->getId())
        ->and($service->emailAlreadyRegistered('same@example.test'))->toBeTrue()
        ->and($service->emailAlreadyRegistered('other@example.test'))->toBeFalse()
        // The database keeps the email once per pool.
        ->and(fn () => $make('same@example.test', 'shop/b'))->toThrow(Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
});

test('on the primary site an account of a site that is down is found by its email too; elsewhere only the site\'s own pool', function (): void {
    // Site B is served; site "gone" is not (retired, a lapsed licence: siteByKey() has no site for it).
    $di = siteDi(['shop' => emailPools(static fn (Site $site): ?string => $site->key === null ? null : substr($site->key, 5))]);
    $row = static fn (int $id, string $scope, ?string $site): array => ['id' => $id, 'email_scope' => $scope, 'site' => $site];
    [$shared, $up, $down] = [$row(1, '', null), $row(2, 'shop/b', 'shop/b'), $row(3, 'shop/gone', 'shop/gone')];

    expect(Site::emailAccounts($di, [$up, $down]))->toBe([$down])
        ->and(Site::emailAccounts($di, [$shared, $up]))->toBe([$shared])
        // The email in two pools the primary site may pick: the caller picks none.
        ->and(Site::emailAccounts($di, [$shared, $down]))->toBe([$shared, $down]);
    $di['site'] = siteB();
    expect(Site::emailAccounts($di, [$shared, $up, $down]))->toBe([$up])
        // With the site module switched off every stored key is the primary site's.
        ->and(Site::emailAccounts(siteDi([]), [$shared, $up]))->toBe([$shared, $up]);
});

test('on the primary site the email of an account of a site that is down is taken; a served site\'s pool and other sites keep their own', function (): void {
    $di = recordSiteDi(emailPools(static fn (Site $site): ?string => $site->key === 'shop/b' ? 'b' : null));
    $em = siteEntityManager($di);
    $di['em'] = $em;
    $make = static function (string $email, string $scope) use ($di, $em): void {
        $client = (new ClientFence\Mod\Client\Entity\Client())->setEmail($email)->setEmailScope($scope);
        $em->persist($client);
        $em->flush();
        $di['dbal']->update('client', ['site' => $scope], ['id' => $client->getId()]);
    };
    // Site "gone" is down (its module has no site for it): its client signs in on the primary site. Site B is served.
    $make('gone@example.test', 'shop/gone');
    $make('b@example.test', 'shop/b');
    $service = new ClientFence\Mod\Client\Service();
    $service->setDi($di);

    expect($service->clientAlreadyExists('gone@example.test'))->toBeTrue()
        ->and($service->emailAlreadyRegistered('gone@example.test'))->toBeTrue()
        ->and($service->clientAlreadyExists('b@example.test'))->toBeFalse();
    $di['site'] = siteB();
    expect($service->clientAlreadyExists('gone@example.test'))->toBeFalse()
        ->and($service->clientAlreadyExists('b@example.test'))->toBeTrue();
});

test('a new client or email change never takes an email of its own pool, nor one the primary site would then pick twice', function (string $email, string $scope, ?string $siteKey, int $except, ?int $takenBy): void {
    // Site B keeps its own accounts and S shares the primary site's; both are served. Site "gone" is down.
    $shop = new class {
        public function siteByKey(string $key): ?Site
        {
            return in_array($key, ['b', 's'], true) ? new Site('https://' . $key . '.example.test/', $key . '.example.test', $key) : null;
        }

        public function clientEmailScope(Site $site): ?string
        {
            return $site->key === 'shop/b' ? 'b' : null;
        }
    };
    $di = siteDi(['shop' => $shop]);
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement("CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, email_scope TEXT NOT NULL DEFAULT '', site TEXT)");
    $db->executeStatement("INSERT INTO client VALUES (1, 'gone@example.test', 'shop/gone', 'shop/gone'), (2, 'main@example.test', '', NULL), (3, 'b@example.test', 'shop/b', 'shop/b')");

    expect(Site::emailTakenBy($di, $db, $email, $scope, $siteKey, $except))->toBe($takenBy);
})->with([
    'sign-up on the shared site S with a down site\'s email' => ['gone@example.test', '', 'shop/s', 0, 1],
    'sign-up on the primary site with a down site\'s email' => ['gone@example.test', '', null, 0, 1],
    'sign-up on B with a down site\'s email' => ['gone@example.test', 'shop/b', 'shop/b', 0, null],
    'sign-up on B with a B email' => ['b@example.test', 'shop/b', 'shop/b', 0, 3],
    'sign-up on the primary site with a B email' => ['b@example.test', '', null, 0, null],
    'a down site\'s client changing to a primary email' => ['main@example.test', 'shop/gone', 'shop/gone', 1, 2],
    'a B client changing to a primary email' => ['main@example.test', 'shop/b', 'shop/b', 3, null],
    'a client keeping their own email' => ['main@example.test', '', null, 2, null],
]);
