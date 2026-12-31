<?php

declare(strict_types=1);

use ClientFence\Crypt;
use ClientFence\InformationException;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Service as ProductService;
use ClientFence\Mod\Servicednshosting\Api\Admin;
use ClientFence\Mod\Servicednshosting\Api\Client;
use ClientFence\Mod\Servicednshosting\Entity\ServiceDns;
use ClientFence\Mod\Servicednshosting\Provider\Cloudflare;
use ClientFence\Mod\Servicednshosting\Provider\DigitalOcean;
use ClientFence\Mod\Servicednshosting\Provider\DnsHostingProviderInterface;
use ClientFence\Mod\Servicednshosting\Provider\ProxyProviderInterface;
use ClientFence\Mod\Servicednshosting\Provider\ZoneSourceInterface;
use ClientFence\Mod\Servicednshosting\Service;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function Tests\Helpers\container;

function dnsServiceFixture(DnsHostingProviderInterface $provider, array $modules = [], array $orderConfig = [], array $productConfig = []): array
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 2) . '/Entity'], true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('DnsTestProxies');
    $em = new EntityManager($db, $config);
    (new SchemaTool($em))->createSchema([$em->getClassMetadata(ServiceDns::class)]);
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, product_id INTEGER, service_id INTEGER, service_type TEXT, status TEXT, config TEXT, unpaid_invoice_id INTEGER)');
    $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, config TEXT)');
    $db->executeStatement('CREATE TABLE tld (id INTEGER PRIMARY KEY, tld TEXT)');
    $di = container();
    $di['dbal'] = $db;
    $di['em'] = $em;
    $crypt = new Crypt();
    $crypt->setDi($di);
    $di['crypt'] = $crypt;
    $service = new class($provider) extends Service {
        public function __construct(private readonly DnsHostingProviderInterface $fake)
        {
        }

        protected function provider(ServiceDns $zone): DnsHostingProviderInterface
        {
            return $this->fake;
        }
    };
    $service->setDi($di);
    $product = (new Product())->setType('dnshosting');
    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productService->shouldReceive('findProductById')->with(4)->andReturn($product);
    $extension = Mockery::mock(ClientFence\Mod\Extension\Service::class, ['getCoreAndActiveModules' => array_keys($modules)]);
    $di['mod_service'] = $di->protect(static fn (string $name) => $name === 'extension' ? $extension : $productService);
    $di['mod'] = $di->protect(static fn (string $name) => Mockery::mock(ClientFence\Module::class, [
        'hasService' => true, 'cannotRun' => null, 'getService' => $modules[$name],
    ]));
    $di['request_cache'] = new ArrayObject();
    $product->setConfig(json_encode(['dns' => $service->prepareProductConfig($productConfig + [
        'provider' => 'digitalocean', 'token' => 'test-private-token',
    ], [])], JSON_THROW_ON_ERROR));
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 5;
    $order->product_id = 4;
    $order->client_id = 6;
    $order->service_type = 'dnshosting';
    $order->config = json_encode($orderConfig + ['domain_name' => 'example.com'], JSON_THROW_ON_ERROR);
    $zone = $service->action_create($order);
    $db->insert('client_order', ['id' => 5, 'client_id' => 6, 'product_id' => 4, 'service_id' => $zone->getId(), 'service_type' => 'dnshosting', 'status' => 'active']);
    $db->insert('product', ['id' => 4, 'config' => $product->getConfig()]);

    return [$service, $order, $zone, $db, $product, $di];
}

function dnsZoneSourceModule(ZoneSourceInterface $source): object
{
    return new class($source) {
        public function __construct(private readonly ZoneSourceInterface $source)
        {
        }

        public function dnsZoneSource(): ZoneSourceInterface
        {
            return $this->source;
        }
    };
}

function dnsClientApi(Service $service, int $id): Client
{
    $api = new Client();
    $api->setService($service);
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = $id;
    $api->setIdentity($client);

    return $api;
}

test('Servicednshosting repeat activation creates the zone once', function (): void {
    $provider = Mockery::mock(DnsHostingProviderInterface::class);
    $provider->shouldReceive('createZone')->once()->with('example.com')->andReturn(['id' => 'remote-zone', 'nameservers' => ['ns.example.org']]);
    [$service, $order, $zone, $db] = dnsServiceFixture($provider);

    expect($service->action_activate($order))->toBeTrue()
        ->and($service->action_activate($order))->toBeTrue()
        ->and($service->toApiArray($zone)['nameservers'])->toBe(['ns.example.org'])
        ->and($db->fetchOne('SELECT zone_id FROM service_dnshosting'))->toBe('remote-zone');
});

test('Servicednshosting links the exact zone selected by staff', function (array $ids, string $choice, ?string $expected, ?string $error): void {
    $source = Mockery::mock(ZoneSourceInterface::class);
    $source->shouldReceive('zones')->once()->with('digitalocean', Mockery::subset(['token' => 'test-private-token']), 'example.com')
        ->andReturn(array_map(static fn (string $id): array => [
            'id' => $id, 'name' => 'example.com', 'nameservers' => $id === 'first' ? ['ns.example.org'] : [], 'account' => '',
        ], $ids));
    [$service, $order, $zone, $db] = dnsServiceFixture(
        Mockery::mock(DnsHostingProviderInterface::class),
        ['example' => dnsZoneSourceModule($source)],
        ['import' => true, '_import_fields' => ['zone' => $choice]],
        ['nameservers' => 'ns.product.example'],
    );

    if ($error !== null) {
        expect(fn () => $service->action_activate($order))->toThrow(InformationException::class, $error)
            ->and($db->fetchOne('SELECT zone_id FROM service_dnshosting'))->toBeNull();
    } else {
        expect($service->action_activate($order))->toBeTrue()
            ->and($db->fetchOne('SELECT zone_id FROM service_dnshosting'))->toBe($expected)
            ->and($service->toApiArray($zone, true, new Model_Admin())['linked'])->toBeTrue()
            ->and($zone->nameservers)->toBe($expected === 'first' ? ['ns.example.org'] : []);
    }
})->with([
    'one matching zone' => [['first'], '', 'first', null],
    'no zone' => [[], '', null, 'The zone example.com was not found at the DNS provider.'],
    'several zones' => [['first', 'second'], '', null, 'Several zones named example.com were found. Choose one from the list.'],
    'chosen ID' => [['first', 'second'], 'second', 'second', null],
    'chosen ID disappeared' => [['first'], 'second', null, 'The zone example.com was not found at the DNS provider.'],
]);

test('Servicednshosting rejects staff zone or account selections without a source', function (array $selection): void {
    [$service, , , , $product] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));
    $data = ['domain_name' => 'other.example'] + $selection;

    expect(fn () => $service->validateOrderData($data, $product))
        ->toThrow(InformationException::class, 'Existing DNS zones and other accounts cannot be used here.');
})->with([
    'import' => [['import' => true]],
    'account' => [['account_id' => 'chosen-account']],
]);

test('Servicednshosting applies the current cancellation policy to created and linked zones', function (?string $policy, bool $linked, bool $deleted, string $action): void {
    $provider = Mockery::mock(DnsHostingProviderInterface::class);
    $remote = ['id' => 'remote-zone', 'name' => 'example.com', 'nameservers' => ['ns.example.org'], 'account' => ''];
    $provider->shouldReceive('createZone')->times((int) !$linked)->with('example.com')->andReturn($remote);
    $provider->shouldReceive('deleteZone')->times((int) $deleted)->with($remote['id']);
    $source = Mockery::mock(ZoneSourceInterface::class);
    $source->shouldReceive('zones')->times((int) $linked + (int) !$deleted)->with('digitalocean', Mockery::type('array'), 'example.com')
        ->andReturn([$remote]);
    [$service, $order, $zone, $db, $product] = dnsServiceFixture(
        $provider, ['example' => dnsZoneSourceModule($source)], $linked ? ['import' => true] : [],
    );
    if ($policy !== null) {
        $settings = json_decode($product->getConfig(), true, flags: JSON_THROW_ON_ERROR);
        $settings['dns'] = $service->prepareProductConfig(['provider' => 'digitalocean', 'on_cancel' => $policy], $settings['dns']);
        $db->update('product', ['config' => json_encode($settings, JSON_THROW_ON_ERROR)], ['id' => 4]);
    }
    $service->action_activate($order);
    $service->$action($order);
    $service->$action($order);
    if ($action === 'action_cancel') {
        expect($db->fetchOne('SELECT zone_id FROM service_dnshosting'))->toBeNull()
            ->and($zone->nameservers)->toBe([]);
        if ($deleted) {
            expect(json_decode($db->fetchOne('SELECT config FROM service_dnshosting'), true))->not->toHaveKey('linked');
        } else {
            expect(json_decode($db->fetchOne('SELECT config FROM service_dnshosting'), true)['linked'])->toBe($remote['id'])
                ->and($service->action_uncancel($order))->toBeTrue()
                ->and($db->fetchOne('SELECT zone_id FROM service_dnshosting'))->toBe($remote['id']);
        }
    }
    $service->action_delete($order);

    expect($db->fetchOne('SELECT id FROM service_dnshosting'))->toBeFalse();
})->with([
    'default deletes a created zone' => [null, false, true, 'action_delete'],
    'created deletes a created zone' => ['created', false, true, 'action_cancel'],
    'created keeps a linked zone' => ['created', true, false, 'action_cancel'],
    'keep keeps a created zone' => ['keep', false, false, 'action_cancel'],
    'keep keeps a linked zone' => ['keep', true, false, 'action_cancel'],
    'all deletes a created zone' => ['all', false, true, 'action_cancel'],
    'all deletes a linked zone' => ['all', true, true, 'action_cancel'],
]);

test('Servicednshosting validates the staff account against the product and uses it to create the zone', function (): void {
    $source = Mockery::mock(ZoneSourceInterface::class);
    $source->shouldReceive('accounts')->twice()
        ->with('cloudflare', Mockery::subset(['token' => 'test-private-token', 'account_id' => str_repeat('a', 32)]))
        ->andReturn(['chosen-account' => 'Chosen account']);
    [, $order, , , $product, $di] = dnsServiceFixture(
        Mockery::mock(DnsHostingProviderInterface::class),
        ['example' => dnsZoneSourceModule($source)],
        ['account_id' => 'chosen-account'],
        ['provider' => 'cloudflare', 'account_id' => str_repeat('a', 32)],
    );
    $service = new Service();
    $service->setDi($di);
    $data = ['domain_name' => 'other.example', 'account_id' => 'unknown'];
    expect(fn () => $service->validateOrderData($data, $product))->toThrow(InformationException::class, 'Choose an account from the list.');
    $data['account_id'] = 'chosen-account';
    $service->validateOrderData($data, $product);

    $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
        $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        expect($method)->toBe('POST')
            ->and($body['account'])->toBe(['id' => 'chosen-account']);

        return new MockResponse('{"success":true,"result":{"id":"created-zone"}}');
    });
    $di['http_client'] = $http;
    expect($service->action_activate($order))->toBeTrue()
        ->and($http->getRequestsCount())->toBe(1);
});

test('Servicednshosting client cart strips staff keys even on a custom form', function (): void {
    [$service, , , , $product] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));
    $product->setFormId(2);
    $form = new class {
        public function getForm(int $id): array
        {
            return ['fields' => [['name' => 'account_id']]];
        }
    };
    $di = container();
    $di['mod_service'] = $di->protect(static fn (string $name): object => $name === 'formbuilder' ? $form : $service);
    $products = new ProductService();
    $products->setDi($di);

    expect($products->prepareCartProductConfig($product, [
        'domain_name' => 'other.example', 'import' => true, '_import_fields' => ['zone' => 'remote-zone'], 'account_id' => 'other-account',
    ]))->toBe(['domain_name' => 'other.example', 'quantity' => 1]);
});

test('Servicednshosting refuses invalid record data before changing the provider', function (string $type, string $value, string $operation, string $name = 'www'): void {
    $provider = Mockery::mock(DnsHostingProviderInterface::class);
    $provider->shouldReceive('createZone')->once()->andReturn(['id' => 'remote-zone', 'nameservers' => []]);
    $provider->shouldReceive('records')->with('remote-zone', 'example.com')->andReturn([
        ['id' => 'rec', 'type' => $type, 'name' => 'www', 'value' => 'old', 'ttl' => 3600, 'priority' => 10],
    ]);
    [$service, $order] = dnsServiceFixture($provider);
    $service->action_activate($order);
    $api = dnsClientApi($service, 6);

    expect(fn () => $api->$operation([
        'order_id' => 5, 'record_id' => 'rec', 'record_name' => $name,
        'record_type' => $type, 'record_value' => $value, 'record_priority' => 10,
    ]))->toThrow(InformationException::class);
})->with([
    'A on add' => ['A', '2001:db8::1', 'add'],
    'AAAA on update' => ['AAAA', '192.0.2.1', 'update'],
    'MX on add' => ['MX', 'mx host.example.com', 'add'],
    'TXT on update' => ['TXT', "invalid\ntext", 'update'],
    'SRV with an invalid target' => ['SRV', '5 5060 192.0.2.1', 'add', '_sip._tcp'],
    'SRV at the apex' => ['SRV', '5 5060 sip.example.com', 'add', '@'],
    'CAA with a value over 255 bytes' => ['CAA', '0 issue "' . str_repeat('é', 128) . '"', 'add'],
]);

test('Servicednshosting normalizes valid record data before adding it', function (string $type, string $value, string $stored, string $name = 'selector1._domainkey', ?int $priority = null): void {
    $provider = Mockery::mock(DnsHostingProviderInterface::class);
    $provider->shouldReceive('createZone')->once()->andReturn(['id' => 'remote-zone', 'nameservers' => []]);
    $provider->shouldReceive('addRecord')->once()->with('remote-zone', 'example.com', Mockery::subset(['name' => $name, 'value' => $stored, 'priority' => $priority]));
    [$service, $order] = dnsServiceFixture($provider);
    $service->action_activate($order);

    dnsClientApi($service, 6)->add(['order_id' => 5, 'record_name' => $name === '' ? '@' : $name, 'record_type' => $type, 'record_value' => $value, 'record_priority' => $priority === null ? '' : (string) $priority]);
})->with([
    'Microsoft 365 DKIM CNAME' => ['CNAME', 'selector1-example-com._domainkey.example.onmicrosoft.com', 'selector1-example-com._domainkey.example.onmicrosoft.com'],
    'DKIM key pasted as two strings' => ['TXT', '"v=DKIM1; k=rsa; " "p=' . str_repeat('A', 392) . '"', 'v=DKIM1; k=rsa; p=' . str_repeat('A', 392)],
    'SRV target and priority' => ['SRV', '005  5060 SIP.Example.COM.', '5 5060 sip.example.com.', '_sip._tcp', 10],
    'CAA unquoted value and uppercase tag' => ['CAA', '000 ISSUE letsencrypt.org', '0 issue "letsencrypt.org"', ''],
    'CAA issuemail' => ['CAA', '0 ISSUEMAIL "digicert.com"', '0 issuemail "digicert.com"', ''],
    'CAA issuevmc' => ['CAA', '0 ISSUEVMC "digicert.com"', '0 issuevmc "digicert.com"', ''],
]);

test('Servicednshosting changes only a record identified in the selected zone', function (): void {
    $provider = Mockery::mock(DnsHostingProviderInterface::class);
    $old = ['id' => 'rec', 'type' => 'A', 'name' => 'www', 'value' => '192.0.2.1', 'ttl' => 3600, 'priority' => null];
    $new = ['type' => 'A', 'name' => 'www', 'value' => '192.0.2.2', 'ttl' => 3600, 'priority' => null];
    $provider->shouldReceive('createZone')->once()->andReturn(['id' => 'remote-zone', 'nameservers' => []]);
    $provider->shouldReceive('records')->times(3)->with('remote-zone', 'example.com')->andReturn([$old]);
    $provider->shouldReceive('addRecord')->once()->with('remote-zone', 'example.com', Mockery::subset($new));
    $provider->shouldReceive('updateRecord')->once()->with('remote-zone', 'example.com', $old, Mockery::subset($new));
    $provider->shouldReceive('deleteRecord')->once()->with('remote-zone', 'example.com', $old);
    [$service, $order] = dnsServiceFixture($provider);
    $service->action_activate($order);
    $api = dnsClientApi($service, 6);
    $data = ['order_id' => 5, 'record_id' => 'rec', 'record_name' => 'www', 'record_type' => 'A', 'record_value' => '192.0.2.2'];

    expect($api->add($data))->toBeTrue()
        ->and($api->update(array_replace($data, ['record_name' => 'changed', 'record_type' => 'TXT'])))->toBeTrue()
        ->and($api->del($data))->toBeTrue()
        ->and(fn () => $api->del(array_replace($data, ['record_id' => 'other-record'])))->toThrow(InformationException::class, 'DNS record not found.');
});

final class DnsTestProxyProvider extends Cloudflare implements ProxyProviderInterface
{
    public function proxyTypes(): array
    {
        return ['A'];
    }

    protected function mapRecord(string $domain, array $record): array
    {
        return parent::mapRecord($domain, $record) + ['proxied' => $record['proxied']];
    }

    protected function payload(string $domain, array $record): array
    {
        return $record;
    }
}

test('Servicednshosting offers proxy changes only for enabled products and supported record types', function (bool $offered, string $setting, ?bool $saved): void {
    $module = new class {
        public function dnsProxyProvider(string $provider): ?string
        {
            return match ($provider) {
                'cloudflare' => DnsTestProxyProvider::class,
                'digitalocean' => DigitalOcean::class,
                default => null,
            };
        }
    };
    $config = ['provider' => 'cloudflare', 'account_id' => str_repeat('a', 32), 'proxy' => $setting];
    [, , $zone, , , $di] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class), $offered ? ['example' => $module] : [], [], $config);
    $zone->zoneId = 'remote-zone';
    $sent = [];
    $di['http_client'] = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
        if ($method === 'GET') {
            return new MockResponse('{"success":true,"result":[{"id":"rec","name":"www.example.com","type":"A","content":"192.0.2.1","ttl":300,"proxied":false}]}');
        }
        $sent[] = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);

        return new MockResponse('{"success":true}');
    });
    $service = new Service();
    $service->setDi($di);
    $admin = new Admin();
    $admin->setService($service);
    $api = dnsClientApi($service, 6);
    $data = ['order_id' => 5, 'record_id' => 'rec', 'record_name' => 'www', 'record_type' => 'A', 'record_value' => '192.0.2.2'];
    $answer = $api->zone($data);
    expect($admin->proxy_providers())->toBe($offered ? ['cloudflare'] : [])
        ->and($zone->getConfig()['proxy'] ?? null)->toBe($saved)
        ->and($answer['proxy_types'])->toBe($saved ? ['A'] : [])
        ->and($answer['records'][0]['proxied'] ?? null)->toBe($saved ? false : null)
        ->and($service->getZone($data, null))->toBe($answer);

    $api->add($data + ['record_proxied' => true]);
    $api->update($data + ['record_proxied' => '0']);
    $api->update($data);
    $api->add(['record_type' => 'TXT', 'record_proxied' => '1'] + $data);
    expect($sent[0]['proxied'])->toBe((bool) $saved)
        ->and($sent[1]['proxied'] ?? null)->toBe($saved ? false : null)
        ->and($sent[2])->not->toHaveKey('proxied')
        ->and($sent[3]['proxied'])->toBeFalse();
})->with([
    'enabled' => [true, '1', true],
    'disabled' => [true, '0', false],
    'no module' => [false, '1', null],
]);

test('Servicednshosting rejects record access for a foreign client or suspended order', function (string $operation, int $client, string $status): void {
    $provider = Mockery::mock(DnsHostingProviderInterface::class);
    $provider->shouldReceive('createZone')->once()->andReturn(['id' => 'remote-zone', 'nameservers' => []]);
    [$service, $order, , $db] = dnsServiceFixture($provider);
    $service->action_activate($order);
    $db->update('client_order', ['status' => $status], ['id' => 5]);
    $api = dnsClientApi($service, $client);

    expect(fn () => $api->$operation(['order_id' => 5]))->toThrow(InformationException::class);
})->with([
    'foreign read' => ['zone', 7, 'active'],
    'foreign write' => ['add', 7, 'active'],
    'suspended read' => ['zone', 6, 'suspended'],
    'suspended write' => ['add', 6, 'suspended'],
]);

test('Servicednshosting encrypts credentials and excludes them from order config and client answers', function (): void {
    $provider = Mockery::mock(DnsHostingProviderInterface::class);
    $provider->shouldReceive('createZone')->once()->andReturn(['id' => 'remote-zone', 'nameservers' => []]);
    $provider->shouldReceive('records')->once()->andReturn([]);
    [$service, $order, $zone, $db, $product, $di] = dnsServiceFixture($provider);
    $service->action_activate($order);
    $ciphertext = json_decode($db->fetchOne('SELECT config FROM service_dnshosting'), true)['token'];

    expect($di['crypt']->decrypt($ciphertext))->toBe('test-private-token')
        ->and($product->getConfig())->not->toContain('test-private-token')
        ->and($service->attachOrderConfig($product, ['domain_name' => 'EXAMPLE.com.', 'dns' => $ciphertext, 'token' => 'test-private-token']))
        ->toBe(['domain_name' => 'example.com'])
        ->and($service->toApiArray($zone))->toBe(['id' => $zone->getId(), 'domain_name' => 'example.com', 'nameservers' => []])
        ->and($service->toApiArray($zone, true, new Model_Admin()))->toBe(['id' => $zone->getId(), 'domain_name' => 'example.com', 'nameservers' => [], 'linked' => false])
        ->and(dnsClientApi($service, 6)->zone(['order_id' => 5]))
        ->toBe(['nameservers' => [], 'types' => ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA'], 'proxy_types' => [], 'records' => [], 'id' => $zone->getId(), 'domain_name' => 'example.com']);
});

test('Servicednshosting refuses a zone held by another order, or one above or below it, until that order is cancelled', function (): void {
    [$service, , , $db, $product] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));
    $db->insert('client_order', ['id' => 9, 'client_id' => 7, 'service_type' => 'dnshosting', 'status' => 'pending_setup', 'config' => json_encode(['domain_name' => 'other.org'])]);

    foreach (['example.com', 'www.example.com', 'shop.other.org', 'other.org'] as $domain) {
        $data = ['domain_name' => $domain];
        expect(fn () => $service->validateOrderData($data, $product))->toThrow(InformationException::class, 'This DNS zone, or a zone above or below it, already has an order.');
    }
    $db->update('client_order', ['status' => 'canceled'], ['id' => 5]);
    $data = ['domain_name' => 'www.example.com', 'quantity' => 3];
    $service->validateOrderData($data, $product);
    // One order is one zone, so it is billed as one.
    expect($data['quantity'])->toBe(1);
});

test('Servicednshosting activation refuses a zone another order took since this one was placed', function (): void {
    [$service, $order, , $db] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class, ['createZone' => ['id' => 'remote-zone', 'nameservers' => []]]));
    $service->action_activate($order);
    $db->insert('client_order', ['id' => 9, 'client_id' => 7, 'service_type' => 'dnshosting', 'status' => 'pending_setup']);
    $db->insert('service_dnshosting', ['order_id' => 9, 'domain_name' => 'www.example.com', 'config' => '{}', 'nameservers' => '[]']);
    $second = clone $order;
    $second->id = 9;

    expect(fn () => $service->action_activate($second))->toThrow(InformationException::class, 'This DNS zone, or a zone above or below it, already has an order.');
});

test('Servicednshosting lets another client order a zone still awaiting its first payment', function (string $status, bool $hasZone): void {
    [$service, , , $db, $product] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));
    $data = ['domain_name' => 'other.org'];
    $db->insert('client_order', [
        'id' => 9, 'client_id' => 7, 'service_type' => 'dnshosting', 'status' => $status,
        'config' => json_encode($data), 'unpaid_invoice_id' => 12,
    ]);
    if ($hasZone) {
        $db->insert('service_dnshosting', ['order_id' => 9, 'domain_name' => 'other.org', 'config' => '{}', 'nameservers' => '[]']);
    }

    $service->validateOrderData($data, $product);

    expect($data['quantity'])->toBe(1);
})->with([
    'pending setup' => ['pending_setup', false],
    'failed setup with a zone row' => ['failed_setup', true],
]);

test('Servicednshosting refuses a public suffix as a zone', function (string $name): void {
    [$service, , , $db, $product] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));
    $db->insert('tld', ['tld' => '.co.uk']);
    $data = $service->attachOrderConfig($product, ['domain_name' => $name]);

    expect(fn () => $service->validateOrderData($data, $product))
        ->toThrow(InformationException::class, 'Enter your full domain name, such as example.com, not only its ending.');
})->with(['CO.UK.', "co.uk\u{3002}"]);

test('Servicednshosting refuses a one-label name ending in an ideographic full stop', function (): void {
    [$service, , , , $product] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));

    expect(fn () => $service->attachOrderConfig($product, ['domain_name' => "io\u{3002}"]))
        ->toThrow(InformationException::class, 'Enter a valid domain name.');
});

test('Servicednshosting orders a Unicode domain under its nontransitional name', function (): void {
    [$service, , , , $product] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));

    expect($service->attachOrderConfig($product, ['domain_name' => 'straße.de'])['domain_name'])->toBe('xn--strae-oqa.de');
});

test('Servicednshosting keeps its zones in the table client deletion clears for its type', function (): void {
    [, , , , , $di] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));

    expect($di['em']->getClassMetadata(ServiceDns::class)->getTableName())->toBe('service_' . ClientFence\Mod\Product\Service::DNS);
});

test('Servicednshosting uses the product\'s current provider credentials for an existing zone', function (): void {
    [$fixture, $order, , $db, $product, $di] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class, ['createZone' => ['id' => 'remote-zone', 'nameservers' => []]]));
    $fixture->action_activate($order);
    $service = new Service();
    $service->setDi($di);
    $db->update('product', ['config' => json_encode(['dns' => $service->prepareProductConfig(['provider' => 'digitalocean', 'token' => 'rotated-token'], [])])], ['id' => 4]);
    $auth = [];
    $di['http_client'] = new Symfony\Component\HttpClient\MockHttpClient(function (string $method, string $url, array $options) use (&$auth): Symfony\Component\HttpClient\Response\MockResponse {
        $auth[] = implode(' ', array_filter($options['headers'], static fn (string $h): bool => str_starts_with($h, 'Authorization')));

        return new Symfony\Component\HttpClient\Response\MockResponse('{"domain_records":[],"links":{}}');
    });

    $service->getZone(['order_id' => 5], 6);
    expect($auth[0])->toBe('Authorization: Bearer rotated-token');
});

test('Servicednshosting accepts a provider from an installed module and preserves built-in keys', function (): void {
    $provider = Mockery::mock(DnsHostingProviderInterface::class);
    $module = new class {
        public string $providerClass;

        public function dnsHostingProviders(): array
        {
            $entry = ['name' => 'Extension DNS', 'class' => $this->providerClass, 'types' => ['CAA', 'SRV', 'NAPTR']];

            return ['extension_dns' => $entry, 'digitalocean' => $entry];
        }
    };
    $module->providerClass = $provider::class;
    [, , $builtInZone, , , $di] = dnsServiceFixture($provider, ['example' => $module]);
    $di['http_client'] = new Symfony\Component\HttpClient\MockHttpClient();
    $service = new Service();
    $service->setDi($di);
    $config = $service->prepareProductConfig(['provider' => 'extension_dns', 'token' => 'test-token'], []);
    $zone = Mockery::mock(ServiceDns::class, ['getConfig' => $config]);
    $zone->orderId = $builtInZone->orderId;
    $build = new ReflectionMethod($service, 'provider');

    $types = new ReflectionMethod($service, 'recordTypes');

    expect($build->invoke($service, $zone))->toBeInstanceOf($provider::class)
        ->and($build->invoke($service, $builtInZone))->toBeInstanceOf(DigitalOcean::class)
        ->and($types->invoke($service, 'extension_dns'))->toBe(['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA']);
});

test('Servicednshosting refuses a provider when no installed module offers it', function (): void {
    [$service] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));

    expect(fn () => $service->prepareProductConfig(['provider' => 'extension_dns', 'token' => 'test-token'], []))
        ->toThrow(InformationException::class, 'Choose a DNS provider.');
});

test('Servicednshosting keeps the cancellation policy and same-provider proxy setting without a module', function (): void {
    [$service] = dnsServiceFixture(Mockery::mock(DnsHostingProviderInterface::class));
    $data = ['provider' => 'digitalocean', 'token' => 'test-token', 'on_cancel' => 'all', 'proxy' => '0'];
    $changed = $service->prepareProductConfig($data, ['provider' => 'cloudns', 'on_cancel' => 'keep', 'proxy' => true]);

    expect($changed['on_cancel'])->toBe('keep')
        ->and($changed)->not->toHaveKey('proxy')
        ->and($service->prepareProductConfig($data, ['provider' => 'digitalocean', 'proxy' => true])['proxy'])->toBeTrue()
        ->and($service->prepareProductConfig($data, []))->not->toHaveKey('on_cancel');
});
