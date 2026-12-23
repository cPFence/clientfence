<?php

declare(strict_types=1);

/**
 * ClientFence: the dashboard card order (Api\Admin::dashboardLayout()), saved or default.
 */

use ClientFence\Mod\Clientfence\Api\Admin;

function cfDashboardLayout(?array $cols): array
{
    return (new ReflectionMethod(Admin::class, 'dashboardLayout'))->invoke(null, $cols);
}

test('a card a saved order lacks joins its default column after the card it follows there', function (): void {
    $saved = [['orders', 'income', 'billing', 'activity'], ['clients', 'products', 'health', 'invoices']];

    expect(cfDashboardLayout($saved))->toBe([['orders', 'income', 'billing', 'paypal', 'activity'], ['clients', 'products', 'health', 'modules', 'invoices']]);
});

test('without a saved order the PayPal balance card sits under Billing and the cards of modules under System health', function (): void {
    expect(cfDashboardLayout(null))->toBe([['income', 'billing', 'paypal', 'orders', 'activity'], ['products', 'health', 'modules', 'invoices', 'clients']]);
});

test('dashboard totals and hourly figures narrow to the selected site within staff scope', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->getNativeConnection()->sqliteCreateFunction('CURDATE', static fn (): string => '2026-11-29', 0);
    $db->getNativeConnection()->sqliteCreateFunction('HOUR', static fn (string $date): int => (int) substr($date, 11, 2), 1);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT, status TEXT)');
    $db->executeStatement("INSERT INTO client VALUES (1, 'multibrand/alpha', 'active'), (2, 'multibrand/beta', 'active'), (3, '', 'active')");
    $db->executeStatement("CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT, status TEXT, price INTEGER,
        quantity INTEGER DEFAULT 1, product_id INTEGER DEFAULT 1, currency TEXT DEFAULT 'USD', invoice_option TEXT DEFAULT 'issue-invoice',
        period TEXT DEFAULT '1M', expires_at TEXT DEFAULT '2027-01-01', created_at TEXT DEFAULT '2026-11-29 00:00:00')");
    $db->executeStatement("INSERT INTO client_order (client_id, site, status, price) VALUES
        (2, 'multibrand/alpha', 'pending_setup', 0), (1, 'multibrand/beta', 'pending_setup', 0),
        (1, NULL, 'active', 20), (1, 'multibrand/beta', 'active', 40), (3, NULL, 'active', 100)");
    $db->executeStatement('CREATE TABLE client_order_meta (client_order_id INTEGER, name TEXT, value TEXT)');
    $db->executeStatement("CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT, status TEXT, base_income INTEGER,
        base_refund INTEGER, currency TEXT DEFAULT 'USD', taxrate INTEGER DEFAULT 0, tax_adjust INTEGER DEFAULT 0,
        approved INTEGER DEFAULT 1, paid_at TEXT DEFAULT '2026-11-29 00:00:00')");
    $db->executeStatement("INSERT INTO invoice (id, client_id, site, status, base_income, base_refund) VALUES
        (1, 2, 'multibrand/alpha', 'paid', 20, 1), (2, 1, NULL, 'refunded', 5, 2), (3, 1, 'multibrand/beta', 'paid', 30, 0),
        (4, 3, NULL, 'paid', 100, 0), (5, 2, 'multibrand/alpha', 'unpaid', 0, 0), (6, 1, 'multibrand/beta', 'unpaid', 0, 0)");
    $db->executeStatement('CREATE TABLE invoice_item (invoice_id INTEGER, price INTEGER, quantity INTEGER, taxed INTEGER, type TEXT, task TEXT)');
    $db->executeStatement("INSERT INTO invoice_item VALUES (5, 11, 1, 0, 'service', NULL), (6, 30, 1, 0, 'service', NULL)");

    $di = Tests\Helpers\container();
    $auth = Mockery::mock();
    $auth->allows('isAdminLoggedIn')->andReturn(true);
    $di['auth'] = $auth;
    $admin = Mockery::mock();
    $admin->id = 42;
    $admin->allows('isCron')->andReturn(false);
    $di['loggedin_admin'] = $admin;
    $di['request_cache'] = new ArrayObject([
        'site.providers' => ['multibrand'],
        'site.names' => ['multibrand/alpha' => 'Alpha', 'multibrand/beta' => 'Beta'],
        'site.staff.view' => ['multibrand/alpha', 'multibrand/beta'],
        'site.apart.' => false,
    ]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getConnection')->andReturn($db);
    $di['em'] = $em;
    $orders = Mockery::mock(ClientFence\Database::class);
    $orders->allows('find')->andReturnUsing(static function (string $model, string $where, array $params) use ($db): array {
        return array_map(static fn (array $row): object => (object) $row, $db->fetchAllAssociative('SELECT * FROM client_order WHERE ' . $where, $params));
    });
    $di['db'] = $orders;
    $staff = $di['mod_service']('Staff');
    $currency = Mockery::mock();
    $currency->allows('toBaseCurrency')->andReturnUsing(static fn (string $code, float $amount): float => $amount);
    $product = Mockery::mock();
    $product->allows('findProductById')->andReturn((new ClientFence\Mod\Product\Entity\Product())->setType('hosting'));
    $product->allows('getRenewalPromoAdjustment')->andReturn([]);
    $di['mod_service'] = $di->protect(static fn (string $module): object => match ($module) {
        'Staff' => $staff,
        'currency' => $currency,
        'product' => $product,
    });

    $api = new Admin();
    $api->setDi($di);
    $site = ['site' => 'multibrand/alpha'];
    expect($api->dashboard_totals($site))->toBe(['active_clients' => 1, 'pending_orders' => 1, 'unpaid' => 11.0, 'mrr' => 20.0, 'mrr_orders' => 1])
        ->and($api->dashboard_totals())->toBe(['active_clients' => 2, 'pending_orders' => 2, 'unpaid' => 41.0, 'mrr' => 60.0, 'mrr_orders' => 2])
        ->and($api->dashboard_today($site)[0][1])->toBe(22.0)
        ->and($api->dashboard_today([])[0][1])->toBe(52.0)
        ->and($api->dashboard_today(['metric' => 'orders'] + $site)[0][1])->toBe(2)
        ->and($api->dashboard_today(['metric' => 'orders'])[0][1])->toBe(4);
});
