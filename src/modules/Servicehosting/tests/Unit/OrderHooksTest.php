<?php

declare(strict_types=1);

use ClientFence\InformationException;
use ClientFence\Mod\Servicehosting\Api\Client;
use ClientFence\Mod\Servicehosting\Panel\Dns;
use ClientFence\Mod\Servicehosting\Panel\Mailboxes;
use ClientFence\Mod\Servicehosting\Panel\Panels;

use function Tests\Helpers\container;

/**
 * Client #1's active Enhance hosting order #7 (service #3), with $listener answering every event fired.
 */
function hostingHooksDi(callable $listener, ?Mailboxes $mailboxes = null, ?Server_Manager_Enhance $panel = null): Pimple\Container
{
    $di = container();
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $di['mod_config'] = $di->protect(fn (string $name): array => $name === 'servicehosting' ? ['panel_enhance' => '1'] : []);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAssociative')->andReturn(['id' => 7, 'client_id' => 1, 'product_id' => 2, 'status' => 'active', 'service_id' => 3, 'service_type' => 'hosting', 'title' => 'Hosting']);
    $connection->shouldReceive('fetchAllAssociative')->andReturn([['id' => 7, 'title' => 'Hosting', 'status' => 'active', 'expires_at' => null, 'ending' => 0, 'domain' => 'example.com', 'plan' => 'Basic', 'max_pop' => '5', 'manager' => 'Enhance']]);
    $connection->shouldReceive('fetchOne')->andReturn('Enhance');
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldReceive('getConnection')->andReturn($connection)->getMock();
    $service = new Model_ServiceHosting();
    $service->loadBean(new Tests\Helpers\DummyBean());
    $service->id = 3;
    $di['db'] = Mockery::mock(ClientFence\Database::class)->shouldReceive('load')->andReturn($service)->getMock();
    $manager = $panel ?? Mockery::mock(Server_Manager_Enhance::class)->shouldReceive('clientfenceMailboxes')->andReturn($mailboxes)->getMock();
    $di['mod_service'] = $di->protect(fn (): object => Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldReceive('_getAM')->andReturn([$manager, new Server_Account()])->getMock());
    $di['events_manager'] = new class($listener) {
        public function __construct(private $listener)
        {
        }

        public function fire(array $event): mixed
        {
            return ($this->listener)($event['event'], $event['params']);
        }
    };
    $di['rate_limit_cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();

    return $di;
}

function hostingHooksApi(Pimple\Container $di, Client $api = new Client()): Client
{
    $api->setDi($di);
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;
    $api->setIdentity($client);

    return $api;
}

test('a listener narrows the features of a hosting order and cannot add one', function (): void {
    $di = hostingHooksDi(fn (string $event, array $params): array => [...array_diff($params['features'], ['email', 'login']), 'shell']);

    expect(Panels::clientAccounts($di, 1)[0]['features'])->toBe(['usage', 'server', 'dns', 'backups'])
        ->and(Panels::forClientOrder($di, 7, 1, 'dns')['panel'])->toBe('enhance')
        ->and(fn () => Panels::forClientOrder($di, 7, 1, 'email'))->toThrow(InformationException::class, 'This hosting account does not offer this feature.');
    $di['session'] = Mockery::mock()->shouldReceive('get')->andReturn(null)->getMock();
    expect(fn () => hostingHooksApi($di)->restore(['order_id' => 7, 'website_id' => 'w1', 'backup_id' => 1, 'include_emails' => 1, 'confirm' => 1]))
        ->toThrow(InformationException::class, 'This hosting account does not offer this feature.');

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $service = new Model_ServiceHosting();
    $service->loadBean(new Tests\Helpers\DummyBean());
    $api = hostingHooksApi($di, Mockery::mock(Client::class)->makePartial());
    $api->shouldReceive('_getService')->andReturn([$order, $service]);
    $api->setService(Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldNotReceive('generateLoginUrl')->getMock());

    expect(fn () => $api->get_login_url(['order_id' => 7]))->toThrow(InformationException::class, 'This hosting account does not offer this feature.')
        ->and(fn () => $api->change_password(['order_id' => 7, 'password' => 'Aa1!aaaaaaaa']))->toThrow(InformationException::class, 'This hosting account does not offer this feature.');
});

test('the activation email asks the same order features as the Control panel button', function (bool $narrowed): void {
    $service = new ClientFence\Mod\Servicehosting\Service();
    $service->setDi(hostingHooksDi(fn (string $event, array $params): ?array => $narrowed ? array_diff($params['features'], ['login']) : null));

    expect($service->offersPanelLogin(7, 3))->toBe(!$narrowed);
})->with(['a listener takes the sign-in off' => [true], 'no listener answers' => [false]]);

test('a listener sets or refuses the size of a new mailbox', function (): void {
    $mailboxes = Mockery::mock(Mailboxes::class);
    $mailboxes->shouldReceive('allowance')->andReturn(['limit' => null, 'used' => 0]);
    $mailboxes->shouldReceive('create')->once()->with('d1', 'info', 'Aa1!aaaaaaaa', 500, [])->andReturn('info@example.com');
    $data = ['order_id' => 7, 'domain_id' => 'd1', 'username' => 'info', 'password' => 'Aa1!aaaaaaaa'];
    $seen = [];
    $api = hostingHooksApi(hostingHooksDi(function (string $event, array $params) use (&$seen): ?int {
        $seen[] = $params;

        return $event === 'onBeforeServicehostingMailboxWrite' ? 500 : null;
    }, $mailboxes));

    expect($api->email_create($data))->toBe(['address' => 'info@example.com'])
        ->and(end($seen))->toBe(['order_id' => 7, 'action' => 'create', 'quota_mb' => null]);

    // "00" is no size either: the mail server would take 0 as no limit.
    $mailboxes->shouldReceive('create')->once()->with('d1', 'info', 'Aa1!aaaaaaaa', Mockery::on(static fn (?int $size): bool => $size === null), [])->andReturn('info@example.com');
    hostingHooksApi(hostingHooksDi(fn (): mixed => null, $mailboxes))->email_create($data + ['quota_mb' => '00']);

    $api = hostingHooksApi(hostingHooksDi(fn (string $event): ?int => $event === 'onBeforeServicehostingMailboxWrite' ? throw new InformationException('Mailbox sizes are set by staff.') : null, $mailboxes));

    expect(fn () => $api->email_create($data))->toThrow(InformationException::class, 'Mailbox sizes are set by staff.');
});

test('the DNS answer has the records a mail server lists, and tells it when every required one is right', function (array $txt, array $statuses, int $told): void {
    $panel = new class extends Server_Manager_Enhance {
        public int $told = 0;

        public function __construct()
        {
        }

        public function clientfenceWebsites(Server_Account $account): array
        {
            return ['example.com'];
        }

        public function clientfenceDomains(Server_Account $account, string $website = ''): array
        {
            $record = ['type' => 'TXT', 'priority' => null];

            return ['domains' => [['domain' => 'example.com', 'kind' => 'primary']], 'web_ips' => [], 'mail_ips' => [], 'mail_host' => 'mail.example.net', 'records' => [
                ['name' => 'k1._domainkey.example.com', 'value' => 'v=DKIM1; p=KEY', 'purpose' => 'dkim', 'required' => true, 'match' => '/p=KEY$/'] + $record,
                ['name' => '_dmarc.example.com', 'value' => 'v=DMARC1; p=none', 'purpose' => 'dmarc', 'required' => false, 'match' => '/^v=DMARC1/'] + $record,
            ]];
        }

        public function clientfenceRecordsFound(Server_Account $account): void
        {
            ++$this->told;
        }
    };
    $di = hostingHooksDi(fn () => null, panel: $panel);
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $asked = [];
    Dns::$resolver = static function (string $name) use ($txt, &$asked): array {
        $asked[] = $name;

        return isset($txt[$name]) ? [['txt' => $txt[$name]]] : [];
    };
    try {
        $dns = hostingHooksApi($di)->domains(['order_id' => 7]);
    } finally {
        Dns::$resolver = null;
    }

    expect(array_column($dns['records'], 'status'))->toBe($statuses)
        ->and($panel->told)->toBe($told)
        // Only the records are looked up: the page shows no website or mail check of the domain.
        ->and($asked)->toBe(['k1._domainkey.example.com', '_dmarc.example.com'])
        ->and($dns['domains'])->toBe([['domain' => 'example.com', 'kind' => 'primary']]);
})->with([
    'key right, no DMARC' => [['k1._domainkey.example.com' => 'v=DKIM1; p=KEY'], ['ok', 'missing'], 1],
    'another key' => [['k1._domainkey.example.com' => 'v=DKIM1; p=OLD', '_dmarc.example.com' => 'v=DMARC1; p=reject'], ['different', 'ok'], 0],
]);
