<?php

declare(strict_types=1);

/**
 * ClientFence: the daily domain sync and transfer tracking (Servicedomain\DomainSync), on an
 * in-memory SQLite copy of the tables they read. Staff #1 gets the notifications; the registrar
 * is a fake whose answers each test sets.
 */

use ClientFence\Mod\Clientfence\Notifications;
use ClientFence\Mod\Order\ActionFailures;
use ClientFence\Mod\Servicedomain\DomainSync;
use ClientFence\Mod\Servicedomain\Service;
use Doctrine\DBAL\Connection;

use function Tests\Helpers\container;

final class DomainSyncFakeRegistrar
{
    /** @var array<int, string> domain id => the registrar's expiry date; a missing id fails */
    public array $expiry = [];

    /** @var array{status: string, message: string}|null */
    public ?array $transfer = ['status' => Registrar_TransferStatus::PENDING, 'message' => ''];

    /** @var list<int> */
    public array $synced = [];

    public int $transfers = 0;

    public function syncExpirationDate(Model_ServiceDomain $model): void
    {
        $this->synced[] = (int) $model->id;
        $model->expires_at = $this->expiry[(int) $model->id] ?? throw new Registrar_Exception('Domain not found at the registrar');
    }

    public function synchronizeDomain(Model_ServiceDomain $model): void
    {
        $this->syncExpirationDate($model);
    }

    public ?string $fail = null;

    public function transferStatus(Model_ServiceDomain $model): ?array
    {
        return $this->fail === null ? $this->transfer : throw new Registrar_Exception($this->fail);
    }

    public function transferAgain(Model_ServiceDomain $model): void
    {
        ++$this->transfers;
    }

    public function toApiArray(Model_ServiceDomain $model): array
    {
        return ['domain' => $model->sld . $model->tld];
    }
}

/**
 * Domain #N belongs to order #N (client 5). Rows: [id, action, order status, order expires_at, synced_at, transfer_since].
 *
 * @return array{0: Pimple\Container, 1: Connection, 2: DomainSyncFakeRegistrar, 3: ArrayObject}
 */
function domainSyncFixture(array $rows, array $params = []): array
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE service_domain (id INTEGER PRIMARY KEY, sld TEXT, tld TEXT, action TEXT, expires_at TEXT, synced_at TEXT, sync_error TEXT, transfer_since TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, title TEXT, status TEXT, service_id INTEGER, service_type TEXT, expires_at TEXT, config TEXT)');
    $db->executeStatement('CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $db->executeStatement('CREATE TABLE ' . ActionFailures::TABLE . " (id INTEGER PRIMARY KEY AUTOINCREMENT, client_order_id INTEGER NOT NULL, action TEXT NOT NULL, message TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'open', first_failed_at TEXT NOT NULL, last_failed_at TEXT NOT NULL, resolved_at TEXT, resolved_by INTEGER)");
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT)');
    $db->executeStatement("CREATE TABLE admin (id INTEGER PRIMARY KEY, status TEXT, system_name TEXT)");
    $db->executeStatement("INSERT INTO admin VALUES (1, 'active', NULL)");
    $db->executeStatement('CREATE TABLE ' . Notifications::TABLE . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, audience TEXT NOT NULL, recipient_id INTEGER NOT NULL, kind TEXT NOT NULL, params TEXT NOT NULL, url TEXT NOT NULL, dedupe TEXT, created_at TEXT NOT NULL, read_at TEXT, UNIQUE (audience, recipient_id, dedupe))');
    foreach ($rows as [$id, $action, $status, $due, $synced, $since]) {
        $db->insert('service_domain', ['id' => $id, 'sld' => 'site' . $id, 'tld' => '.test', 'action' => $action, 'synced_at' => $synced, 'transfer_since' => $since]);
        $db->insert('client_order', ['id' => $id, 'client_id' => 5, 'title' => 'site' . $id . '.test', 'status' => $status, 'service_id' => $id, 'service_type' => 'domain', 'expires_at' => $due]);
    }

    $registrar = new DomainSyncFakeRegistrar();
    $log = new ArrayObject(['notes' => [], 'emails' => []]);
    $domain = static function (int $id) use ($db): Model_ServiceDomain {
        $model = new Model_ServiceDomain();
        $model->loadBean(new Tests\Helpers\DummyBean());
        foreach ($db->fetchAssociative('SELECT * FROM service_domain WHERE id = ?', [$id]) as $k => $v) {
            $model->{$k} = $v;
        }

        return $model;
    };
    $order = static function (int $id) use ($db): Model_ClientOrder {
        $model = new Model_ClientOrder();
        $model->loadBean(new Tests\Helpers\DummyBean());
        foreach ($db->fetchAssociative('SELECT * FROM client_order WHERE id = ?', [$id]) as $k => $v) {
            $model->{$k} = $v;
        }

        return $model;
    };
    $orders = Mockery::mock();
    $orders->shouldReceive('getServiceOrder')->andReturnUsing(static fn (Model_ServiceDomain $m) => $order((int) $m->id));
    $orders->shouldReceive('getOrderService')->andReturnUsing(static fn (Model_ClientOrder $o) => $domain((int) $o->service_id));
    $orders->shouldReceive('getConfig')->andReturnUsing(static fn (Model_ClientOrder $o) => json_decode($o->config ?? '', true) ?? []);
    $orders->shouldReceive('saveStatusChange')->andReturnUsing(static function (Model_ClientOrder $o, string $note) use ($log): void {
        $log['notes'] = [...$log['notes'], $note];
    });
    $orders->shouldReceive('toApiArray')->andReturnUsing(static fn (Model_ClientOrder $o) => ['id' => (int) $o->id]);
    $email = Mockery::mock();
    $email->shouldReceive('sendTemplate')->andReturnUsing(static function (array $data) use ($log): bool {
        $log['emails'] = [...$log['emails'], $data];

        return true;
    });
    $system = Mockery::mock();
    $system->shouldReceive('getParamValue')->andReturnUsing(static fn (string $key, $default = null) => $params[$key] ?? $default);
    $staff = Mockery::mock();
    $staff->shouldReceive('hasPermission')->andReturn(true);

    $invoices = Mockery::mock();
    $invoices->shouldReceive('domainRenewal')->andReturn(['amount' => 19.38, 'years' => 1, 'free' => false]);
    $products = Mockery::mock();
    $products->shouldReceive('hasFreeDomainRenewal')->byDefault()->andReturn(false);

    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;
    $rb = Mockery::mock();
    $rb->shouldReceive('load')->andReturnUsing(static fn (string $type, int $id) => match ($type) {
        'ServiceDomain' => $domain($id),
        'ClientOrder' => $order($id),
        'Admin' => new Model_Admin(),
    });
    $rb->shouldReceive('getExistingModelById')->andReturnUsing(static fn (string $type, int $id) => $order($id));
    $rb->shouldReceive('store')->andReturnUsing(static function (Model_ClientOrder $o) use ($db): int {
        $db->update('client_order', ['expires_at' => $o->expires_at], ['id' => (int) $o->id]);

        return (int) $o->id;
    });
    $di['db'] = $rb;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $url = Mockery::mock(ClientFence\Url::class);
    $url->shouldReceive('adminLink')->andReturnUsing(fn (string $path): string => 'https://billing.test/admin/' . $path);
    $di['url'] = $url;
    $di['mod_service'] = $di->protect(static fn (string $name) => match ($name) {
        'servicedomain' => $registrar,
        'order' => $orders,
        'email' => $email,
        'system' => $system,
        'staff' => $staff,
        'Invoice' => $invoices,
        'Product' => $products,
    });

    return [$di, $db, $registrar, $log];
}

function domainSyncNotices(Connection $db, string $kind): array
{
    return $db->fetchFirstColumn('SELECT params FROM ' . Notifications::TABLE . ' WHERE kind = ? ORDER BY id', [$kind]);
}

function domainSyncFailures(Connection $db): array
{
    return $db->fetchAllAssociative('SELECT action, status, message FROM ' . ActionFailures::TABLE . ' ORDER BY id');
}

function domainSyncLoad(Pimple\Container $di, int $id): Model_ServiceDomain
{
    return $di['db']->load('ServiceDomain', $id);
}

test('only an opted-in registrar lookup can supply a fresh billing date', function (): void {
    [$di] = domainSyncFixture([]);
    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $domain = (new Registrar_Domain())->setExpirationTime(1800000000);
    $adapter = Mockery::mock(Registrar_Adapter_Namecheap::class);
    expect(DomainSync::prepareDueSync($di, $model, $domain, $adapter))->toBeNull()
        ->and($domain->getExpirationTime())->toBe(1800000000);

    [$di] = domainSyncFixture([], [DomainSync::SYNC_DUE => '1']);
    expect(DomainSync::prepareDueSync($di, $model, $domain, Mockery::mock(Registrar_Adapter_Custom::class)))->toBeNull()
        ->and(DomainSync::prepareDueSync($di, $model, $domain, Mockery::mock(Registrar_Adapter_Email::class)))->toBeNull();
    $model->action = DomainSync::PENDING;
    expect(DomainSync::prepareDueSync($di, $model, $domain, $adapter))->toBeNull();
    $model->action = null;
    expect(DomainSync::prepareDueSync($di, $model, $domain, $adapter))->toBe(0)
        ->and($domain->getExpirationTime())->toBeNull();
});

test('a registrar sync adjusts the billing day once and respects existing commitments', function (int $days, string $guard, string $expected): void {
    [$di, $db, , $log] = domainSyncFixture([[1, null, 'active', '2028-01-01 10:11:12', null, null]]);
    $db->executeStatement("ALTER TABLE client_order ADD period TEXT DEFAULT '1Y'");
    $db->executeStatement('ALTER TABLE client_order ADD updated_at TEXT');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER, status TEXT)');
    $db->executeStatement('CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, rel_id TEXT, task TEXT, status TEXT)');
    $db->executeStatement('CREATE TABLE client_order_cancel_request (id INTEGER, client_order_id INTEGER, status TEXT)');
    $db->executeStatement('CREATE TABLE client_order_meta (client_order_id INTEGER, name TEXT, value TEXT)');
    $subscription = Mockery::mock();
    $subscription->allows('hasGatewaySubscriptionForOrder')->andReturn($guard === 'subscription');
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(static fn (string $name) => $name === 'Invoice' ? $subscription : $services($name));
    if ($guard === 'unpaid' || $guard === 'paid') {
        $db->insert('invoice', ['id' => 3, 'status' => $guard]);
        $db->executeStatement("INSERT INTO invoice_item VALUES (3, 'order', '1', 'renew', 'pending_payment')");
    } elseif ($guard === 'cancellation') {
        $db->executeStatement("INSERT INTO client_order_cancel_request VALUES (1, 1, 'pending')");
    } elseif ($guard === 'suspended') {
        $db->update('client_order', ['status' => 'suspended'], ['id' => 1]);
    }

    $model = domainSyncLoad($di, 1);
    $model->expires_at = '2028-03-01 00:00:00';
    DomainSync::syncDueDate($di, $model, $days);
    DomainSync::syncDueDate($di, $model, $days);
    expect($db->fetchOne('SELECT expires_at FROM client_order'))->toBe($expected . ' 10:11:12')
        ->and($log['notes'])->toHaveCount($guard === '' ? 1 : 0);
})->with([
    'same day' => [0, '', '2028-03-01'],
    'leap day' => [1, '', '2028-02-29'],
    'earlier billing date' => [90, '', '2027-12-02'],
    'unpaid invoice' => [0, 'unpaid', '2028-01-01'],
    'paid renewal pending execution' => [0, 'paid', '2028-01-01'],
    'active subscription' => [0, 'subscription', '2028-01-01'],
    'pending cancellation' => [0, 'cancellation', '2028-01-01'],
    'suspended' => [0, 'suspended', '2028-01-01'],
]);

test('a completed registration or transfer leaves pending once: history, client email, earlier due date, failure closed', function (string $action, string $kind, string $code): void {
    [$di, $db, $registrar, $log] = domainSyncFixture([[1, DomainSync::PENDING, 'active', '2027-09-01 10:00:00', null, date('Y-m-d H:i:s', time() - 86400)]]);
    $db->update('client_order', ['config' => json_encode(['action' => $action])], ['id' => 1]);
    ActionFailures::record($db, 1, DomainSync::ACTION, 'stuck', '2026-11-05 10:00:00');
    $registrar->transfer = ['status' => Registrar_TransferStatus::COMPLETED, 'message' => ''];
    $registrar->expiry[1] = '2027-06-30 00:00:00';

    expect(DomainSync::checkOne($di, domainSyncLoad($di, 1)))->toBe(Registrar_TransferStatus::COMPLETED)
        ->and($db->fetchAssociative('SELECT action, transfer_since FROM service_domain WHERE id = 1'))->toBe(['action' => null, 'transfer_since' => null])
        ->and($db->fetchOne('SELECT expires_at FROM client_order WHERE id = 1'))->toBe('2027-06-30 10:00:00')
        ->and($log['notes'])->toHaveCount(1)
        ->and($log['notes'][0])->toContain('Domain ' . $kind . ' completed')->toContain('2027-06-30')->toContain('moved from 2027-09-01')
        ->and(array_column($log['emails'], 'code'))->toContain($code)
        ->and(array_column($log['emails'], 'order')[0]['domain_renewal']['amount'])->toBe(19.38)
        ->and(domainSyncFailures($db)[0]['status'])->toBe(ActionFailures::STATUS_RESOLVED)
        ->and(domainSyncNotices($db, 'transfer_completed'))->toHaveCount(1);

    // A second check of the same model (another cron) does nothing more.
    $stale = domainSyncLoad($di, 1);
    $stale->action = DomainSync::PENDING;
    DomainSync::checkOne($di, $stale);
    expect($log['notes'])->toHaveCount(1)
        ->and(array_column($log['emails'], 'code'))->toHaveCount(1);
})->with([['transfer', 'transfer', 'mod_servicedomain_transfer_completed'], ['register', 'registration', 'mod_servicedomain_activated']]);

test('the transfer completed email omits the renewal price while the hosting that renews it free awaits setup', function (): void {
    [$di, , $registrar, $log] = domainSyncFixture([[1, DomainSync::PENDING, 'active', '2027-03-01 10:00:00', null, date('Y-m-d H:i:s')]]);
    $di['mod_service']('Product')->shouldReceive('hasFreeDomainRenewal')->once()->with(1, true)->andReturn(true);
    $registrar->transfer = ['status' => Registrar_TransferStatus::COMPLETED, 'message' => ''];
    $registrar->expiry[1] = '2028-03-01 00:00:00';

    DomainSync::checkOne($di, domainSyncLoad($di, 1));

    expect($log['emails'])->toHaveCount(1)
        ->and($log['emails'][0]['order'])->toMatchArray(['domain_renewal' => null]);
});

test('a completed transfer never moves the next due date later', function (): void {
    [$di, $db, $registrar] = domainSyncFixture([[1, DomainSync::PENDING, 'active', '2027-03-01 10:00:00', null, date('Y-m-d H:i:s', time() - 86400)]]);
    $registrar->transfer = ['status' => Registrar_TransferStatus::COMPLETED, 'message' => ''];
    $registrar->expiry[1] = '2028-03-01 00:00:00';

    DomainSync::checkOne($di, domainSyncLoad($di, 1));
    expect($db->fetchOne('SELECT expires_at FROM client_order WHERE id = 1'))->toBe('2027-03-01 10:00:00');
});

test('a reported completion whose sync fails stays pending', function (): void {
    [$di, $db, $registrar, $log] = domainSyncFixture([[1, DomainSync::PENDING, 'active', '2027-03-01 10:00:00', null, date('Y-m-d H:i:s', time() - 86400)]]);
    $registrar->transfer = ['status' => Registrar_TransferStatus::COMPLETED, 'message' => ''];

    expect(DomainSync::checkOne($di, domainSyncLoad($di, 1)))->toBe(Registrar_TransferStatus::PENDING)
        ->and($db->fetchOne('SELECT action FROM service_domain WHERE id = 1'))->toBe(DomainSync::PENDING)
        ->and($log['emails'])->toBe([]);
});

test('a failed transfer opens one Failed actions entry with the registrar words', function (): void {
    [$di, $db, $registrar] = domainSyncFixture([[1, DomainSync::PENDING, 'active', '2027-03-01 10:00:00', null, date('Y-m-d H:i:s', time() - 86400)]]);
    $registrar->transfer = ['status' => Registrar_TransferStatus::FAILED, 'message' => 'Wrong auth code'];

    expect(DomainSync::checkOne($di, domainSyncLoad($di, 1)))->toBe(Registrar_TransferStatus::FAILED)
        ->and($db->fetchOne('SELECT action FROM service_domain WHERE id = 1'))->toBe(DomainSync::FAILED)
        ->and(domainSyncFailures($db))->toBe([['action' => DomainSync::ACTION, 'status' => 'open', 'message' => 'Wrong auth code']])
        // No longer pending: not checked again.
        ->and(DomainSync::checkOne($di, domainSyncLoad($di, 1)))->toBeNull();
});

test('a transfer pending over 14 days opens one entry (a suspended order too), and none again after a dismiss', function (): void {
    $since = date('Y-m-d H:i:s', time() - 15 * 86400);
    [$di, $db] = domainSyncFixture([[1, DomainSync::PENDING, 'suspended', '2027-03-01 10:00:00', null, $since], [2, DomainSync::PENDING, 'active', '2027-03-01 10:00:00', null, date('Y-m-d H:i:s', time() - 3 * 86400)]]);

    DomainSync::checkTransfers($di, 30);
    DomainSync::checkTransfers($di, 30);
    $failures = domainSyncFailures($db);
    expect($failures)->toHaveCount(1)
        ->and($failures[0]['message'])->toContain('14 days');

    ActionFailures::dismiss($di, (int) $db->fetchOne('SELECT id FROM ' . ActionFailures::TABLE), 1);
    DomainSync::checkTransfers($di, 30);
    expect(domainSyncFailures($db))->toHaveCount(1);
});

test('a transfer the registrar keeps refusing to report on still reaches staff after 14 days', function (): void {
    [$di, $db, $registrar] = domainSyncFixture([[1, DomainSync::PENDING, 'active', '2027-03-01 10:00:00', null, date('Y-m-d H:i:s', time() - 15 * 86400)]]);
    $registrar->fail = 'Domain not found in the account';

    DomainSync::checkTransfers($di, 30);
    DomainSync::checkTransfers($di, 30);
    $failures = domainSyncFailures($db);
    expect($failures)->toHaveCount(1)
        ->and($failures[0]['message'])->toContain('14 days')->toContain('not found in the account')
        ->and($db->fetchOne('SELECT action FROM service_domain WHERE id = 1'))->toBe(DomainSync::PENDING);
});

test('a working expiry sync clears the daily sync error', function (): void {
    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->sync_error = 'Domain not found at the registrar';
    $domain = new Registrar_Domain();
    $domain->setExpirationTime(strtotime('2030-01-01'));
    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')->andReturn($domain);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')->andReturn([$domain, $adapter]);
    $di = container();
    $di['db']->shouldReceive('store')->once()->andReturn(1);
    $service->setDi($di);

    $service->syncExpirationDate($model);
    expect($model->sync_error)->toBeNull()
        ->and(substr((string) $model->expires_at, 0, 10))->toBe('2030-01-01');
});

test('Failed actions retry sends the transfer again and tracks it from now', function (): void {
    [$di, $db, $registrar, $log] = domainSyncFixture([[1, DomainSync::FAILED, 'active', '2027-03-01 10:00:00', null, '2026-10-01 10:00:00']]);
    $id = ActionFailures::record($db, 1, DomainSync::ACTION, 'Wrong auth code', '2026-10-20 10:00:00');

    expect(ActionFailures::retry($di, (int) $id, 1))->toBeTrue()
        ->and($registrar->transfers)->toBe(1)
        ->and($db->fetchOne('SELECT action FROM service_domain WHERE id = 1'))->toBe(DomainSync::PENDING)
        ->and(strtotime((string) $db->fetchOne('SELECT transfer_since FROM service_domain WHERE id = 1')))->toBeGreaterThan(time() - 60)
        ->and(domainSyncFailures($db)[0]['status'])->toBe(ActionFailures::STATUS_RESOLVED)
        ->and($log['notes'])->toHaveCount(1);

    $db->update('service_domain', ['action' => null], ['id' => 1]);
    expect(fn () => DomainSync::retryTransfer($di, 1))->toThrow(ClientFence\InformationException::class);
});

test('the daily batch syncs a share, oldest first, only active and suspended domains that are not tracked transfers', function (): void {
    $rows = [];
    for ($i = 1; $i <= 25; ++$i) {
        $rows[] = [$i, null, 'active', '2027-03-01 10:00:00', sprintf('2026-10-%02d 10:00:00', $i), null];
    }
    $rows[] = [26, null, 'active', '2027-03-01 10:00:00', null, null];
    $rows[] = [27, null, 'suspended', '2027-03-01 10:00:00', '2026-09-01 10:00:00', null];
    $rows[] = [28, null, 'canceled', '2027-03-01 10:00:00', null, null];
    $rows[] = [29, DomainSync::PENDING, 'active', '2027-03-01 10:00:00', null, date('Y-m-d H:i:s', time() - 86400)];
    [$di, $db, $registrar] = domainSyncFixture($rows);
    $registrar->expiry = array_fill(1, 29, '2027-03-01 00:00:00');
    unset($registrar->expiry[3]);

    // 27 domains to sync: the minimum of 20 a day.
    expect(DomainSync::batch($di, 30))->toBe(20)
        ->and(array_slice($registrar->synced, 0, 3))->toBe([26, 27, 1])
        ->and($registrar->synced)->not->toContain(28)->not->toContain(29)
        ->and(DomainSync::batch($di, 30))->toBe(0)
        ->and($db->fetchOne('SELECT sync_error FROM service_domain WHERE id = 3'))->toContain('not found')
        ->and($db->fetchOne('SELECT synced_at FROM service_domain WHERE id = 3'))->toStartWith(date('Y-m-d'))
        ->and($db->fetchOne('SELECT COUNT(*) FROM service_domain WHERE sync_error IS NOT NULL'))->toBe(1)
        ->and($db->fetchOne("SELECT COUNT(DISTINCT expires_at) FROM client_order"))->toBe(1);
});

test('a registrar expiry before the next due date tells staff once per domain and date', function (): void {
    [$di, $db, $registrar] = domainSyncFixture([[1, null, 'active', '2027-03-01 10:00:00', null, null], [2, null, 'active', '2027-03-01 10:00:00', null, null]]);
    $registrar->expiry = [1 => '2027-01-15 00:00:00', 2 => '2027-03-01 00:00:00'];

    DomainSync::batch($di, 30);
    $db->executeStatement('DELETE FROM mod_clientfence_state');
    DomainSync::batch($di, 30);
    $notices = domainSyncNotices($db, 'domain_expires_early');
    expect($notices)->toHaveCount(1)
        ->and(json_decode($notices[0], true))->toBe(['domain' => 'site1.test', 'date' => '2027-01-15', 'due' => '2027-03-01'])
        ->and($db->fetchOne('SELECT expires_at FROM client_order WHERE id = 1'))->toBe('2027-03-01 10:00:00');
});

test('the cron runs the daily batch only with its switch on', function (bool $on): void {
    [$di, , $registrar] = domainSyncFixture([[1, null, 'active', '2027-03-01 10:00:00', null, null]], [DomainSync::DAILY => $on ? '1' : '0']);
    $registrar->expiry[1] = '2027-03-01 00:00:00';

    DomainSync::runIfDue($di);
    expect($registrar->synced)->toBe($on ? [1] : []);
})->with([true, false]);

function domainSyncActivation(bool $track, ?string $action = 'transfer', bool $canTell = true): array
{
    $model = new Model_ServiceDomain();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->action = $action;
    $orders = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orders->shouldReceive('getOrderService')->andReturn($model);
    $orders->shouldReceive('getConfig')->andReturn(['action' => $action]);
    $system = Mockery::mock();
    $system->shouldReceive('getParamValue')->atMost()->times($action === 'register' ? 0 : 1)->andReturn($track ? '1' : '0');
    $adapter = $action === 'register' ? Mockery::mock(Registrar_Adapter_Openprovider::class)
        : ($canTell ? Mockery::mock('Registrar_Adapter_Custom, Registrar_TransferStatus') : Mockery::mock(Registrar_Adapter_Custom::class));
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $service->shouldReceive('_getD')->andReturn([new Registrar_Domain(), $adapter, $order]);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name) => $name === 'system' ? $system : $orders);
    $di['db']->shouldReceive('getExistingModelById')->times((int) in_array($action, ['register', 'transfer'], true))
        ->andReturn(Tests\Helpers\model(Model_Client::class));
    $di['db']->shouldReceive('store')->andReturn(1);
    $service->setDi($di);

    return [$service, $adapter, $model, $order];
}

test('with tracking on, an accepted transfer waits as pending without the full sync', function (): void {
    [$service, $adapter, $model, $order] = domainSyncActivation(true);
    $adapter->shouldReceive('transferDomain')->once()->andReturn(true);
    $service->shouldNotReceive('syncWhois');

    $service->action_activate($order);
    expect($model->action)->toBe(DomainSync::PENDING)
        ->and($model->transfer_since)->not->toBeEmpty();
});

test('a pending registration waits with transfer tracking off and can be sent again (CF-903)', function (): void {
    [$service, $adapter, $model, $order] = domainSyncActivation(false, 'register');
    $adapter->shouldReceive('registerDomain')->twice()->andReturnNull();
    $service->shouldNotReceive('syncWhois');

    $service->action_activate($order);
    $service->transferAgain($model);
    expect($model->action)->toBe(DomainSync::PENDING)
        ->and($model->transfer_since)->not->toBeEmpty();
});

test('with tracking off or a registrar that cannot tell, a transfer completes on acceptance as before', function (bool $track, bool $canTell): void {
    [$service, $adapter, $model, $order] = domainSyncActivation($track, 'transfer', $canTell);
    $adapter->shouldReceive('transferDomain')->once()->andReturn(true);
    $service->shouldReceive('syncWhois')->once();

    $service->action_activate($order);
    expect($model->action)->toBeNull();
})->with([[false, true], [true, false]]);

test('a second activation of a tracked transfer does not send it again', function (): void {
    foreach ([DomainSync::PENDING, DomainSync::FAILED] as $action) {
        [$service, $adapter, $model, $order] = domainSyncActivation(true, $action);
        $adapter->shouldNotReceive('transferDomain');
        $service->shouldNotReceive('syncWhois');

        expect($service->action_activate($order))->toBe($model)
            ->and($model->action)->toBe($action);
    }
});
