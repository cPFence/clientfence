<?php

declare(strict_types=1);

/**
 * ClientFence: the staff domain renewal reminder (Clientfence\Service::remindDomainRenewals()) on an in-memory SQLite
 * install: the staff template mod_staff_domain_renewals to the staff who may manage orders, one email per site, each
 * stage once.
 */

use ClientFence\Mod\Clientfence\Service;
use Doctrine\DBAL\DriverManager;

/** @return array{0: Pimple\Container, 1: Doctrine\DBAL\Connection, 2: ArrayObject} the container, the database and the email service calls */
function domainRenewalsFixture(?Closure $send = null): array
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, company TEXT, site TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, service_id INTEGER, service_type TEXT, status TEXT, price REAL, currency TEXT, invoice_option TEXT, period TEXT, site TEXT)');
    $db->executeStatement('CREATE TABLE service_domain (id INTEGER PRIMARY KEY, sld TEXT, tld TEXT, expires_at TEXT, tld_registrar_id INTEGER)');
    $db->executeStatement('CREATE TABLE tld_registrar (id INTEGER PRIMARY KEY, name TEXT)');
    $db->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, client_order_id INTEGER, name TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $db->insert('client', ['id' => 1, 'first_name' => 'Jane', 'last_name' => 'Doe', 'company' => 'Acme']);
    $db->insert('tld_registrar', ['id' => 1, 'name' => 'Main registrar']);
    // Order id, domain, days to expiry (+1 hour), price, invoice option.
    foreach ([[10, 'soon', 5, 12.5, 'issue-invoice'], [11, 'gone', -2, 0.0, 'no-invoice'], [12, 'later', 60, 12.5, 'issue-invoice']] as [$id, $sld, $days, $price, $invoice]) {
        $db->insert('service_domain', ['id' => $id, 'sld' => $sld, 'tld' => '.com', 'expires_at' => date('Y-m-d H:i:s', time() + $days * 86400 + 3600), 'tld_registrar_id' => $id === 11 ? null : 1]);
        $db->insert('client_order', ['id' => $id, 'client_id' => 1, 'service_id' => $id, 'service_type' => 'domain', 'status' => 'active', 'price' => $price, 'currency' => 'USD', 'invoice_option' => $invoice, 'period' => '1Y']);
    }

    $calls = new ArrayObject();
    $email = new class($calls, $send) {
        public function __construct(private ArrayObject $calls, private ?Closure $send)
        {
        }

        public function __call(string $method, array $args): mixed
        {
            $this->calls[] = [$method, $args[0] ?? null];

            return $this->send ? ($this->send)() : true;
        }
    };
    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $di['url'] = new class {
        public function adminLink(string $path): string
        {
            return 'https://example.test/admin/' . $path;
        }
    };
    $di['mod_service'] = $di->protect(static fn (string $name) => $name === 'email' ? $email : throw new RuntimeException('No ' . $name . ' service here'));

    return [$di, $db, $calls];
}

test('domain reminders go to order staff through the staff template, with the domains as variables, each stage once', function (): void {
    [$di, $db, $calls] = domainRenewalsFixture();

    expect(Service::remindDomainRenewals($di))->toBe(2)
        ->and($calls)->toHaveCount(1)
        ->and($calls[0][0])->toBe('sendTemplate');
    $email = $calls[0][1];
    expect($email)->toMatchArray([
        'to_staff' => true,
        'to_staff_permission' => ['order', 'manage'],
        'to_staff_record' => ['order', 11],
        'code' => 'mod_staff_domain_renewals',
    ])->not->toHaveKeys(['to', 'to_admin'])
        ->and(array_column($email['domains'], 'domain'))->toBe(['gone.com', 'soon.com'])
        ->and($email['domains'][0])->toMatchArray(['days_left' => -2, 'client' => 'Jane Doe', 'company' => 'Acme', 'registrar' => '', 'renewal_invoice' => false, 'order_id' => 11])
        ->and($email['domains'][1])->toMatchArray([
            'days_left' => 5, 'registrar' => 'Main registrar', 'renewal_invoice' => true, 'amount' => 12.5, 'currency' => 'USD',
            'url' => 'https://example.test/admin/order/manage/10',
        ])
        ->and($db->fetchFirstColumn('SELECT client_order_id FROM client_order_meta ORDER BY client_order_id'))->toBe([10, 11]);

    expect(Service::remindDomainRenewals($di))->toBe(0)->and($calls)->toHaveCount(1);
});

test('domain reminders send one email per site, each kept to the staff of that site', function (): void {
    [$di, $db, $calls] = domainRenewalsFixture();
    $db->update('client_order', ['site' => 'brand'], ['id' => 10]);

    Service::remindDomainRenewals($di);

    expect(array_map(static fn (array $call): array => [$call[1]['to_staff_record'], array_column($call[1]['domains'], 'domain')], (array) $calls))
        ->toEqualCanonicalizing([[['order', 11], ['gone.com']], [['order', 10], ['soon.com']]]);
});

test('a domain reminder that could not be handed over is not recorded as sent', function (): void {
    [$di, $db] = domainRenewalsFixture(static fn () => throw new RuntimeException('mail down'));

    expect(fn () => Service::remindDomainRenewals($di))->toThrow(RuntimeException::class, 'mail down')
        ->and($db->fetchOne('SELECT COUNT(*) FROM client_order_meta'))->toEqual(0);
});

test('a domain whose paid renewal waits for its day is not in the reminder, and is again after it (CF-827)', function (string $from, int $domains): void {
    [$di, $db] = domainRenewalsFixture();
    $db->insert('client_order_meta', ['client_order_id' => 10, 'name' => 'domain_renewal_from', 'value' => date('Y-m-d H:i:s', strtotime($from))]);

    expect(Service::remindDomainRenewals($di, false))->toBe($domains);
})->with([['+1 day', 1], ['-1 hour', 2]]);
