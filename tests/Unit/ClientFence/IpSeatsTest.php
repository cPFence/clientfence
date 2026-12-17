<?php

declare(strict_types=1);

/**
 * ClientFence: the client IP seat rules of licences and API keys (IpSeats, CF-56).
 */

use ClientFence\InformationException;
use ClientFence\IpSeats;

/** Seats with these product settings and IPs; `$added`: ip => seconds ago (IPs not named count as added long ago). */
function ipSeatsFixture(array $product, array $ips = [], array $added = [], array $state = []): IpSeats
{
    $now = time();
    $state['added'] = array_map(static fn (int $ago): int => $now - $ago, $added);

    return IpSeats::of($product, true, $ips, json_encode(['ip_state' => $state]));
}

test('a client adds IP addresses into free places only, single addresses only', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 2]);

    expect($seats->act(IpSeats::ADD, '2001:DB8::1', '', time())['done'])->toBeTrue()
        ->and($seats->ips)->toBe(['2001:db8::1'])
        ->and(fn () => $seats->act(IpSeats::ADD, '2001:db8::1', '', time()))->toThrow(InformationException::class, 'already on the list')
        ->and(fn () => $seats->act(IpSeats::ADD, '10.0.0.0/8', '', time()))->toThrow(InformationException::class, 'not a single IP address');

    $seats->act(IpSeats::ADD, '198.51.100.2', '', time());
    expect(fn () => $seats->act(IpSeats::ADD, '198.51.100.3', '', time()))->toThrow(InformationException::class, 'All 2 places are in use');
});

test('a removal is one change, free for an IP added in the last 24 hours, and the cap refuses the next one', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 3, 'ip_changes' => 1], ['198.51.100.1', '198.51.100.2', '198.51.100.3'], ['198.51.100.3' => 3600]);

    $seats->act(IpSeats::REMOVE, '198.51.100.1', '', time());
    expect($seats->view(time())['changes_left'])->toBe(0)
        ->and(fn () => $seats->act(IpSeats::REMOVE, '198.51.100.2', '', time()))->toThrow(InformationException::class, 'You have used your 1 IP changes for 30 days. The next one is free on');

    $seats->act(IpSeats::REMOVE, '198.51.100.3', '', time());
    expect($seats->ips)->toBe(['198.51.100.2'])
        ->and($seats->view(time())['next_free_change'])->not->toBeNull();
});

test('an IP a check has used is not free to remove, even within 24 hours', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 2, 'ip_changes' => 1], ['198.51.100.1'], ['198.51.100.1' => 60]);
    $seats->check('198.51.100.1', time());
    $seats->check('198.51.100.2', time());

    $seats->act(IpSeats::REMOVE, '198.51.100.2', '', time());
    expect($seats->view(time())['changes_used'])->toBe(1)
        ->and(fn () => $seats->act(IpSeats::REMOVE, '198.51.100.1', '', time()))->toThrow(InformationException::class, 'You have used your 1 IP changes');
});

test('a reset clears the list and counts as one change', function (): void {
    $seats = ipSeatsFixture(['ip_changes' => 1], ['198.51.100.1']);

    expect($seats->act(IpSeats::RESET, '', '', time()))->toMatchArray(['event' => 'applied', 'done' => true])
        ->and($seats->ips)->toBe([])
        ->and(fn () => $seats->act(IpSeats::RESET, '', '', time()))->toThrow(InformationException::class, 'You have used your 1 IP changes');
});

test('with 0 IP changes only staff remove or reset, while adding into a free place still works', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 2, 'ip_changes' => '0'], ['198.51.100.1'], ['198.51.100.1' => 60]);

    expect(fn () => $seats->act(IpSeats::REMOVE, '198.51.100.1', '', time()))->toThrow(InformationException::class, 'Only our staff')
        ->and(fn () => $seats->act(IpSeats::RESET, '', '', time()))->toThrow(InformationException::class, 'Only our staff')
        ->and($seats->act(IpSeats::ADD, '198.51.100.2', '', time())['done'])->toBeTrue();
});

test('a check binds a new IP until the places are full, and only with binding on', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 2], ['198.51.100.1']);

    expect($seats->check('198.51.100.1', time()))->toBeTrue()
        ->and($seats->check('198.51.100.2', time()))->toBeTrue()
        ->and($seats->check('198.51.100.3', time()))->toBeNull()
        ->and($seats->check('198.51.100.1', time()))->toBeFalse()
        ->and($seats->ips)->toBe(['198.51.100.1', '198.51.100.2'])
        ->and(ipSeatsFixture(['ip_seats' => 2, 'ip_bind' => '0'])->check('198.51.100.1', time()))->toBeNull();
});

test('a list over the limit keeps passing, binds nothing, and its removals are free', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 1, 'ip_changes' => 1], ['198.51.100.1', '198.51.100.2']);

    expect($seats->check('198.51.100.2', time()))->toBeTrue()
        ->and($seats->check('198.51.100.3', time()))->toBeNull()
        ->and(fn () => $seats->act(IpSeats::ADD, '198.51.100.3', '', time()))->toThrow(InformationException::class, 'All 1 places are in use');

    $seats->act(IpSeats::REMOVE, '198.51.100.1', '', time());
    expect($seats->view(time())['changes_used'])->toBe(0);
});

test('with approval a change waits, one at a time, until staff approve or refuse it', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 2, 'ip_approval' => '1'], ['198.51.100.1']);

    expect($seats->act(IpSeats::ADD, '198.51.100.2', '', time()))->toMatchArray(['event' => 'asked', 'done' => false])
        ->and($seats->ips)->toBe(['198.51.100.1'])
        ->and($seats->view(time())['pending'])->toMatchArray(['type' => 'add', 'ip' => '198.51.100.2'])
        ->and(fn () => $seats->act(IpSeats::REMOVE, '198.51.100.1', '', time()))->toThrow(InformationException::class, 'already waiting for approval');

    expect($seats->act('approve', '', '', time()))->toMatchArray(['event' => 'approved', 'done' => true])
        ->and($seats->ips)->toBe(['198.51.100.1', '198.51.100.2'])
        ->and($seats->pending)->toBeNull();

    $seats->act(IpSeats::REMOVE, '198.51.100.1', '', time());
    expect($seats->act('refuse', '', ' Not yours ', time()))->toMatchArray(['event' => 'refused', 'done' => false, 'reason' => 'Not yours'])
        ->and($seats->ips)->toBe(['198.51.100.1', '198.51.100.2'])
        ->and(fn () => $seats->act('withdraw', '', '', time()))->toThrow(InformationException::class, 'no IP address request waiting');
});

test('an approval that can no longer be applied is refused with the reason', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 2, 'ip_approval' => '1'], ['198.51.100.1']);
    $seats->act(IpSeats::ADD, '198.51.100.2', '', time());
    $seats->check('198.51.100.3', time());

    expect($seats->act('approve', '', '', time()))->toMatchArray(['event' => 'refused', 'done' => false])
        ->and($seats->ips)->toBe(['198.51.100.1', '198.51.100.3']);
});

test('staff changes never count, staff may exceed the limit and clear the count', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 1, 'ip_changes' => 2], [], [], ['changes' => [time() - 60]]);

    $seats->setList(['198.51.100.1', '198.51.100.2'], time());
    expect($seats->ips)->toBe(['198.51.100.1', '198.51.100.2'])
        ->and($seats->view(time())['changes_used'])->toBe(1);

    $seats->act('clear', '', '', time());
    $saved = IpSeats::of(['ip_seats' => 1, 'ip_changes' => 2], true, $seats->ips, $seats->config('{"length": 32}'));
    expect($saved->view(time()))->toMatchArray(['changes_used' => 0, 'changes_left' => 2])
        ->and($saved->view(time())['ips'][0]['added_at'])->not->toBeNull()
        ->and(json_decode($seats->config('{"length": 32}'), true)['length'])->toBe(32);
});

test('an approval counts the change as it is then: an IP a check used while it waited is not free', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 1, 'ip_changes' => 2, 'ip_approval' => '1'], ['198.51.100.1'], ['198.51.100.1' => 60]);
    $seats->act(IpSeats::REMOVE, '198.51.100.1', '', time());
    $seats->check('198.51.100.1', time());

    expect($seats->act('approve', '', '', time())['done'])->toBeTrue()
        ->and($seats->view(time())['changes_used'])->toBe(1);
});

test('one IPv6 address in any spelling is one place, from staff, clients and checks', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 1]);
    $seats->setList(['2001:0DB8:0:0:0:0:0:1'], time());

    expect($seats->ips)->toBe(['2001:db8::1'])
        ->and($seats->check('2001:db8::1', time()))->toBeTrue()
        ->and(fn () => $seats->act(IpSeats::ADD, '2001:db8:0::1', '', time()))->toThrow(InformationException::class, 'already on the list');
});

test('an approval that would pass the change cap is refused', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 2, 'ip_changes' => 1, 'ip_approval' => '1'], ['198.51.100.1', '198.51.100.2'], ['198.51.100.2' => 60], ['changes' => [time() - 3600]]);
    $seats->act(IpSeats::REMOVE, '198.51.100.2', '', time());

    expect($seats->act('approve', '', '', time() + 86400))->toMatchArray(['event' => 'refused', 'done' => false])
        ->and($seats->ips)->toBe(['198.51.100.1', '198.51.100.2']);
});

test('after the allowance is lowered, the next free change waits until enough changes leave the 30 days', function (): void {
    $now = time();
    $seats = ipSeatsFixture(['ip_seats' => 2, 'ip_changes' => 1], ['198.51.100.1'], [], ['changes' => [$now - 20 * 86400, $now - 10 * 86400]]);

    expect($seats->view($now)['next_free_change'])->toBe(date('Y-m-d H:i:s', $now + 20 * 86400));
});


test('an approval that became a refusal tells staff why instead of "Done"', function (): void {
    $seats = ipSeatsFixture(['ip_seats' => 2, 'ip_approval' => '1'], ['198.51.100.1']);
    $seats->act(IpSeats::ADD, '198.51.100.2', '', time());
    $seats->check('198.51.100.3', time());

    expect(fn () => IpSeats::approved('approve', $seats->act('approve', '', '', time())))->toThrow(InformationException::class, 'so it was refused and the client was told: All 2 places are in use')
        ->and(IpSeats::approved('refuse', ['done' => false]))->toBeTrue()
        ->and(IpSeats::approved(IpSeats::ADD, ['done' => false]))->toBeTrue();
});

test('the servers staff set for one order win over the product, also over a product without a limit (CF-559)', function (): void {
    $own = static fn (array $product, mixed $seats): IpSeats => IpSeats::of($product, true, [], json_encode(['ip_state' => [], IpSeats::OWN => $seats]));

    expect($own(['ip_seats' => 10], 18)->view(time()))->toMatchArray(['ip_seats' => 18, 'ip_seats_order' => 18, 'ip_seats_product' => 10])
        ->and($own([], 32)->limited())->toBeTrue()
        ->and($own([], 32)->seats)->toBe(32)
        ->and(ipSeatsFixture(['ip_seats' => 10])->view(time()))->toMatchArray(['ip_seats' => 10, 'ip_seats_order' => null, 'ip_seats_product' => 10])
        ->and($own(['ip_seats' => 10], 0)->seats)->toBe(10);
});

/**
 * CF-567: licence order #1 (servers `$limit`, the licence's config `$config`, its IPs `$ips`) and its add-on order #2,
 * which adds 1 server per unit, ordered twice with the IP addresses `$ordered`. Returns the container (its `notes`:
 * [order id, note]), the add-on and the licence; `$set_up` false: the licence is not set up yet.
 */
function ipSeatsAddon(?int $limit, array $config = [], array $ips = [], string $ordered = '', bool $setUp = true): array
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, config TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, product_id INTEGER, group_id TEXT, group_master INTEGER, service_type TEXT, service_id INTEGER, quantity INTEGER, status TEXT)');
    $db->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER, name TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $db->insert('product', ['id' => 10, 'config' => json_encode(['ip_seats' => $limit])]);
    $db->insert('product', ['id' => 11, 'config' => json_encode([IpSeats::ADDON_SEATS => 1])]);
    $db->insert('client_order', ['id' => 1, 'client_id' => 5, 'product_id' => 10, 'group_id' => 'g1', 'group_master' => 1, 'service_type' => 'license', 'service_id' => 7, 'quantity' => 1, 'status' => 'active']);
    $db->insert('client_order', ['id' => 2, 'client_id' => 5, 'product_id' => 11, 'group_id' => 'g1', 'group_master' => 0, 'service_type' => 'custom', 'service_id' => 8, 'quantity' => 2, 'status' => 'active']);

    $licence = (new ClientFence\Mod\Servicelicense\Entity\ServiceLicense())->setConfig(json_encode($config))->setIps(json_encode($ips));
    $master = new ClientFence\Mod\Order\Entity\Order();
    Tests\Helpers\setEntityId($master, 1);
    $master->setServiceType('license');
    $addon = new ClientFence\Mod\Order\Entity\Order();
    Tests\Helpers\setEntityId($addon, 2);
    $addon->setQuantity(2);
    $addon->setConfig(json_encode($ordered === '' ? [] : [IpSeats::ADDON_IPS => $ordered]));

    $di = new Pimple\Container();
    $di['dbal'] = $db;
    $repository = Mockery::mock(Doctrine\ORM\EntityRepository::class);
    $repository->shouldReceive('find')->with(1)->andReturn($master);
    $repository->shouldReceive('find')->with(2)->andReturn($addon);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('getConnection')->andReturn($db);
    $em->shouldReceive('getRepository')->andReturn($repository);
    $di['em'] = $em;
    // A failure is logged: thrown here so the test shows it.
    $di['logger'] = new class {
        public function warning(string $message, mixed ...$args): void
        {
            throw new RuntimeException(sprintf($message, ...$args));
        }
    };
    $notes = new ArrayObject();
    $di['notes'] = $notes;
    $di['set_up'] = new ArrayObject(['licence' => $setUp ? $licence : null]);
    $orders = new class($di['set_up'], $notes) {
        public function __construct(private readonly ArrayObject $setUp, private readonly ArrayObject $notes)
        {
        }

        public function getOrderService(object $order): ?object
        {
            return $this->setUp['licence'];
        }

        public function getConfig(object $order): array
        {
            return json_decode((string) $order->getConfig(), true) ?: [];
        }

        public function saveStatusChange(object $order, ?string $note = null): void
        {
            $this->notes->append([$order->getId(), $note]);
        }
    };
    // The real module (its staff list path, update()), with the product's limit (`plan`: a plan change sets another).
    $di['plan'] = new ArrayObject(['ip_seats' => $limit]);
    $licences = new class($di['plan']) extends ClientFence\Mod\Servicelicense\Service {
        public function __construct(private readonly ArrayObject $plan)
        {
        }

        public function ipSeats(ClientFence\Mod\Servicelicense\Entity\ServiceLicense $model): IpSeats
        {
            return IpSeats::of($this->plan->getArrayCopy(), true, $model->getAllowedIps(), $model->getConfig());
        }
    };
    $licences->setDi($di);
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'order' ? $orders : $licences);

    return [$di, $addon, $licence];
}

function ipSeatsAdded(Pimple\Container $di): mixed
{
    return $di['dbal']->fetchOne('SELECT value FROM client_order_meta WHERE client_order_id = 2 AND name = ?', [IpSeats::ADDON_ADDED]);
}

test('an add-on adds its IP addresses times its quantity once, on its first activation, on top of the limit (CF-567)', function (): void {
    [$di, $addon, $licence] = ipSeatsAddon(3);

    IpSeats::addon($di, $addon, true, true);
    IpSeats::addon($di, $addon, true, true);

    expect(IpSeats::extra($licence->getConfig()))->toBe(2)
        ->and(IpSeats::own($licence->getConfig()))->toBeNull()
        ->and($di['mod_service']('servicelicense')->ipSeats($licence)->view(time()))->toMatchArray(['ip_seats' => 5, 'ip_seats_order' => null, 'ip_seats_product' => 3, 'ip_seats_extra' => 2])
        ->and(ipSeatsAdded($di))->toBe('2')
        ->and($di['notes']->getArrayCopy())->toBe([[1, 'IP addresses: 3 to 5 (add-on order #2)'], [2, 'IP addresses: 3 to 5 (add-on order #2)']]);

    // The number staff set for the order stays theirs, the add-on's on top; its end leaves it as it was.
    [$di, $addon, $licence] = ipSeatsAddon(3, [IpSeats::OWN => 1]);
    IpSeats::addon($di, $addon, true, true);
    expect(IpSeats::own($licence->getConfig()))->toBe(1)
        ->and($di['mod_service']('servicelicense')->ipSeats($licence)->seats)->toBe(3);
    IpSeats::addon($di, $addon, false);
    expect(IpSeats::own($licence->getConfig()))->toBe(1)
        ->and(IpSeats::extra($licence->getConfig()))->toBe(0);
});

test('the add-ons add places to a limit only, on top of whichever plan the service is on (CF-567)', function (): void {
    $config = json_encode([IpSeats::EXTRA => 2]);

    expect(IpSeats::of(['ip_seats' => 5], true, [], $config)->seats)->toBe(7)
        ->and(IpSeats::of(['ip_seats' => 20], true, [], $config)->seats)->toBe(22)
        ->and(IpSeats::of([], true, [], $config)->limited())->toBeFalse()
        ->and(IpSeats::of([], true, [], json_encode([IpSeats::EXTRA => 2, IpSeats::OWN => 4]))->seats)->toBe(6);
});

test('the IP addresses ordered with the add-on go on the list, those already there or not fitting are skipped (CF-567)', function (): void {
    [$di, $addon, $licence] = ipSeatsAddon(1, [], ['198.51.100.1'], "198.51.100.2\n198.51.100.1\n2001:DB8::1\n198.51.100.3");

    IpSeats::addon($di, $addon, true, true);

    $note = 'IP addresses of add-on order #2 on the list: added 198.51.100.2, 2001:db8::1; skipped 198.51.100.1 (already on the list), 198.51.100.3 (no free place)';
    expect($licence->getAllowedIps())->toBe(['198.51.100.1', '198.51.100.2', '2001:db8::1'])
        ->and(array_slice($di['notes']->getArrayCopy(), 2))->toBe([[1, $note], [2, $note]]);

    // Cancelled, the servers come off but the IP addresses stay; uncancelled, nothing is added twice.
    IpSeats::addon($di, $addon, false);
    IpSeats::addon($di, $addon, true);
    expect($licence->getAllowedIps())->toBe(['198.51.100.1', '198.51.100.2', '2001:db8::1'])
        ->and($di['notes'][5])->toBe([2, 'IP addresses: 3 to 1 (add-on order #2 ended; its IP addresses stay on the list)'])
        ->and(count($di['notes']))->toBe(8);
});

test('a cancelled add-on takes back its share, also after a plan change, and adds it again when uncancelled (CF-567)', function (): void {
    [$di, $addon, $licence] = ipSeatsAddon(3);
    IpSeats::addon($di, $addon, true, true);

    IpSeats::addon($di, $addon, false);
    expect(IpSeats::extra($licence->getConfig()))->toBe(0)
        ->and(json_decode((string) $licence->getConfig(), true))->not->toHaveKey(IpSeats::EXTRA)
        ->and(ipSeatsAdded($di))->toBe('0')
        ->and($di['notes'][3])->toBe([2, 'IP addresses: 5 to 3 (add-on order #2 ended)']);

    IpSeats::addon($di, $addon, false);
    expect(count($di['notes']))->toBe(4);

    IpSeats::addon($di, $addon, true);
    expect(IpSeats::extra($licence->getConfig()))->toBe(2);

    // An upgrade to 20 keeps the add-on on top (22); its end takes back only its share, the plan's stay.
    $di['plan']['ip_seats'] = 20;
    IpSeats::addon($di, $addon, false);
    expect($di['notes'][7])->toBe([2, 'IP addresses: 22 to 20 (add-on order #2 ended)'])
        ->and(IpSeats::own($licence->getConfig()))->toBeNull();
});

test('an add-on without the record of what it added is never touched (CF-567)', function (): void {
    [$di, $addon, $licence] = ipSeatsAddon(3, [IpSeats::OWN => 6]);

    // Activated again (not its first activation), cancelled: its servers were set by hand.
    IpSeats::addon($di, $addon, true);
    IpSeats::addon($di, $addon, false);

    expect(IpSeats::own($licence->getConfig()))->toBe(6)
        ->and(IpSeats::extra($licence->getConfig()))->toBe(0)
        ->and($di['notes']->getArrayCopy())->toBe([])
        ->and($di['dbal']->fetchOne('SELECT COUNT(*) FROM client_order_meta'))->toBe(0);
});

test('an add-on of a licence without a limit changes nothing and says so (CF-567)', function (): void {
    [$di, $addon, $licence] = ipSeatsAddon(null);

    IpSeats::addon($di, $addon, true, true);

    expect(IpSeats::extra($licence->getConfig()))->toBe(0)
        ->and($di['notes']->getArrayCopy())->toBe([[2, 'IP addresses: no licence or API key with a limit to raise']])
        ->and($di['dbal']->fetchOne('SELECT COUNT(*) FROM client_order_meta'))->toBe(0);
});

test('an add-on activated before its licence is set up (one checkout) applies when the licence is (CF-567)', function (): void {
    [$di, $addon, $licence] = ipSeatsAddon(3, [], [], '198.51.100.7', false);

    IpSeats::addon($di, $addon, true, true);
    expect(ipSeatsAdded($di))->toBe('wait')
        ->and($di['notes']->getArrayCopy())->toBe([[2, 'IP addresses: added when the main order is set up']]);

    $di['set_up']['licence'] = $licence;
    $master = $di['em']->getRepository(ClientFence\Mod\Order\Entity\Order::class)->find(1);
    IpSeats::waiting($di, $master);
    expect(IpSeats::extra($licence->getConfig()))->toBe(2)
        ->and($licence->getAllowedIps())->toBe(['198.51.100.7'])
        ->and(ipSeatsAdded($di))->toBe('2');
});

test('the IP addresses of an add-on order are single addresses, as many as it adds (CF-567)', function (): void {
    expect(IpSeats::addonIps(" 198.51.100.1\n2001:DB8::1\n\n198.51.100.1 ", 2))->toBe("198.51.100.1\n2001:db8::1")
        ->and(IpSeats::addonIps('', 2))->toBe('')
        ->and(fn () => IpSeats::addonIps('10.0.0.0/8', 2))->toThrow(InformationException::class, 'This is not a single IP address: 10.0.0.0/8')
        ->and(fn () => IpSeats::addonIps("198.51.100.1\n198.51.100.2\n198.51.100.3", 2))->toThrow(InformationException::class, 'Enter up to 2 IP addresses.');
});
