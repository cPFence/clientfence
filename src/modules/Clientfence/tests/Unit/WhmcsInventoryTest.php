<?php

declare(strict_types=1);

/**
 * ClientFence: the WHMCS import plan (Whmcs\Inventory) on a small invented WHMCS database in
 * SQLite: WHMCS's column names only, no WHMCS code or data.
 */

use ClientFence\Mod\Clientfence\Pro;
use ClientFence\Mod\Clientfence\Whmcs\Import;
use ClientFence\Mod\Clientfence\Whmcs\Inventory;
use ClientFence\Mod\Clientfence\Whmcs\Source;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

function whmcsFixture(string $version = '9.0.4-release.1'): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE tblconfiguration (setting TEXT, value TEXT)',
        'CREATE TABLE tblcurrencies (id INTEGER PRIMARY KEY, code TEXT)',
        'CREATE TABLE tblclients (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, email TEXT, status TEXT, currency INTEGER, credit REAL)',
        'CREATE TABLE tblinvoices (id INTEGER PRIMARY KEY, userid INTEGER, total REAL, status TEXT, paymentmethod TEXT)',
        'CREATE TABLE tblproducts (id INTEGER PRIMARY KEY, type TEXT, servertype TEXT)',
        'CREATE TABLE tblhosting (id INTEGER PRIMARY KEY, packageid INTEGER, domainstatus TEXT, paymentmethod TEXT)',
        'CREATE TABLE tbltickets (id INTEGER PRIMARY KEY, status TEXT)',
        'CREATE TABLE tbladdonmodules (module TEXT, setting TEXT, value TEXT)',
        'CREATE TABLE tblpaymentgateways (gateway TEXT, setting TEXT, value TEXT)',
        'CREATE TABLE mod_licensing (id INTEGER PRIMARY KEY)',
        'CREATE TABLE mod_licensinglog (id INTEGER PRIMARY KEY)',
        'CREATE TABLE WordpressManager_Jobs (id INTEGER PRIMARY KEY)',
        'CREATE TABLE WordpressManager_Logger (id INTEGER PRIMARY KEY)',
        'CREATE TABLE rsthemes_html_cache (id INTEGER PRIMARY KEY)',
    ] as $sql) {
        $db->executeStatement($sql);
    }
    $db->insert('tblconfiguration', ['setting' => 'Version', 'value' => $version]);
    $db->insert('tblcurrencies', ['id' => 1, 'code' => 'USD']);
    $db->insert('tblcurrencies', ['id' => 2, 'code' => 'EGP']);
    foreach ([[1, 'Active', 1, 10.5], [2, 'Active', 1, 0], [3, 'Inactive', 2, 100], [4, 'Closed', 1, 0]] as [$id, $status, $currency, $credit]) {
        $db->insert('tblclients', ['id' => $id, 'firstname' => 'Client', 'lastname' => (string) $id, 'email' => "c{$id}@example.com", 'status' => $status, 'currency' => $currency, 'credit' => $credit]);
    }
    foreach ([[1, 20, 'Paid', 'paypal'], [1, 5.25, 'Unpaid', 'paypal'], [2, 30, 'Paid', 'banktransfer'], [3, 900, 'Unpaid', 'banktransfer'], [4, 7, 'Cancelled', 'paypal']] as [$client, $total, $status, $gateway]) {
        $db->insert('tblinvoices', ['userid' => $client, 'total' => $total, 'status' => $status, 'paymentmethod' => $gateway]);
    }
    $db->insert('tblproducts', ['id' => 1, 'type' => 'other', 'servertype' => 'licensing']);
    $db->insert('tblproducts', ['id' => 2, 'type' => 'hostingaccount', 'servertype' => 'cpanel']);
    $db->insert('tblproducts', ['id' => 3, 'type' => 'other', 'servertype' => '']);
    foreach ([[1, 'Active', 'paypal'], [1, 'Active', 'paypal'], [1, 'Suspended', 'banktransfer'], [2, 'Cancelled', 'paypal']] as [$product, $status, $gateway]) {
        $db->insert('tblhosting', ['packageid' => $product, 'domainstatus' => $status, 'paymentmethod' => $gateway]);
    }
    $db->insert('tbltickets', ['status' => 'Closed']);
    $db->insert('tbladdonmodules', ['module' => 'licensing', 'setting' => 'version', 'value' => '3.2']);
    $db->insert('tbladdonmodules', ['module' => 'WordpressManager', 'setting' => 'version', 'value' => '1.0']);
    $db->insert('tbladdonmodules', ['module' => 'project_management', 'setting' => 'version', 'value' => '2.0']);
    $db->insert('tbladdonmodules', ['module' => 'old_thing', 'setting' => 'access', 'value' => '1']);
    foreach (['paypal' => 'PayPal', 'banktransfer' => 'Bank transfer', 'unused' => 'Unused'] as $gateway => $name) {
        $db->insert('tblpaymentgateways', ['gateway' => $gateway, 'setting' => 'name', 'value' => $name]);
    }
    foreach (range(1, 3) as $id) {
        $db->insert('mod_licensing', ['id' => $id]);
    }
    $db->insert('mod_licensinglog', ['id' => 1]);
    $db->insert('WordpressManager_Jobs', ['id' => 1]);

    return $db;
}

test('the plan counts each area with its statuses, and the money per currency', function (): void {
    $plan = Inventory::plan(new Source(whmcsFixture()));

    expect($plan)->toMatchArray(['version' => '9.0.4-release.1', 'major' => 9, 'supported' => true, 'warnings' => []])
        ->and($plan['areas']['clients'])->toMatchArray(['group' => 'clients', 'rows' => 4, 'by_status' => ['Active' => 2, 'Closed' => 1, 'Inactive' => 1]])
        ->and($plan['areas']['services']['by_status'])->toBe(['Active' => 2, 'Cancelled' => 1, 'Suspended' => 1])
        // Tables this WHMCS lacks count 0.
        ->and($plan['areas']['domains'])->toMatchArray(['rows' => 0, 'by_status' => []])
        ->and($plan['money'])->toBe([
            ['currency' => 'USD', 'unpaid_invoices' => 5.25, 'client_credit' => 10.5, 'paid_invoices' => 50.0],
            ['currency' => 'EGP', 'unpaid_invoices' => 900.0, 'client_credit' => 100.0, 'paid_invoices' => 0.0],
        ])
        // CF-136: the clients with credit, highest first, so a wrong imported balance shows before the import.
        ->and($plan['credit_clients'])->toBe([
            ['id' => 3, 'name' => 'Client 3', 'email' => 'c3@example.com', 'currency' => 'EGP', 'credit' => 100.0],
            ['id' => 1, 'name' => 'Client 1', 'email' => 'c1@example.com', 'currency' => 'USD', 'credit' => 10.5],
        ]);
});

test('add-on modules: mapped ones are imported, the others archived with their tables', function (): void {
    $modules = array_column(Inventory::plan(new Source(whmcsFixture()))['modules'], null, 'module');

    expect($modules['licensing'])->toMatchArray(['handling' => 'import', 'active' => true, 'rows' => 4, 'tables' => [['table' => 'mod_licensing', 'rows' => 3], ['table' => 'mod_licensinglog', 'rows' => 1]]])
        ->and($modules['wordpressmanager'])->toMatchArray(['label' => 'WordpressManager', 'handling' => 'archive', 'active' => true, 'rows' => 1])
        ->and(array_column($modules['wordpressmanager']['tables'], 'table'))->toBe(['WordpressManager_Jobs', 'WordpressManager_Logger'])
        // Switched on without tables: its settings are all it has.
        ->and($modules['project_management'])->toMatchArray(['handling' => 'settings', 'active' => true, 'tables' => []])
        // Caches are not data.
        ->and(isset($modules['rsthemes']))->toBeFalse()
        ->and(array_key_first($modules))->toBe('licensing');
});

test('gateways and server modules are listed with what uses them', function (): void {
    $plan = Inventory::plan(new Source(whmcsFixture()));

    expect($plan['gateways'])->toBe([
        ['gateway' => 'paypal', 'label' => 'PayPal', 'services' => 3, 'invoices' => 3],
        ['gateway' => 'banktransfer', 'label' => 'Bank transfer', 'services' => 1, 'invoices' => 2],
        ['gateway' => 'unused', 'label' => 'Unused', 'services' => 0, 'invoices' => 0],
    ])->and($plan['server_modules'])->toBe([
        ['module' => 'licensing', 'products' => 1, 'services' => 3],
        ['module' => 'cpanel', 'products' => 1, 'services' => 1],
    ]);
});

test('the page adds one Pro warning for the missing adapters used by the source', function (): void {
    $db = whmcsFixture();
    $db->executeStatement('CREATE TABLE tbldomains (registrar TEXT)');
    foreach (['GoDaddy', 'GoDaddy', 'tppwregistrar', '', null] as $registrar) {
        $db->insert('tbldomains', ['registrar' => $registrar]);
    }
    foreach (['virtualmin', 'VIRTUALMIN', 'virtualmin_extra'] as $module) {
        $db->insert('tblproducts', ['type' => 'hostingaccount', 'servertype' => $module]);
    }
    $db->insert('tblpaymentgateways', ['gateway' => 'tco', 'setting' => 'name', 'value' => '2CheckOut']);
    $db->insert('tblpaymentgateways', ['gateway' => 'RAZORPAY', 'setting' => 'name', 'value' => 'Razorpay']);
    $plan = Inventory::plan(new Source($db));

    $db->executeStatement('CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY, value TEXT)');
    $db->insert('mod_clientfence_state', ['name' => Import::PLAN, 'value' => json_encode($plan)]);
    $db->insert('mod_clientfence_state', ['name' => Import::SETTINGS, 'value' => json_encode(['blesta' => 1])]);
    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;
    $di['loggedin_admin'] = (object) ['id' => 1];
    $services = Mockery::mock();
    $services->shouldReceive('isSuperAdministrator')->with(1)->andReturn(true);
    $services->shouldReceive('getModuleAdapterFiles')->andReturn([]);
    $di['mod_service'] = $di->protect(fn (string $name) => $services);

    expect($plan['registrars'])->toBe([
        ['registrar' => 'GoDaddy', 'domains' => 2],
        ['registrar' => 'tppwregistrar', 'domains' => 1],
    ])->and(Import::forStaff($di)['plan']['warnings'])->toBe([
        'Your Blesta uses these, which ClientFence Pro adds: Virtualmin, 2Checkout, Razorpay, GoDaddy, TPP Wholesale. Install Pro and set them up before the import: ' . Pro::SALES_URL,
    ])->and(Import::state($di, Import::PLAN)['warnings'])->toBe([]);

    unset($plan['registrars']);
    $plan['server_modules'] = [['module' => 'virtualmin_extra', 'products' => 1, 'services' => 0]];
    $plan['gateways'] = [];
    $db->update('mod_clientfence_state', ['value' => json_encode($plan)], ['name' => Import::PLAN]);
    expect(Import::forStaff($di)['plan']['warnings'])->toBe([]);
});

test('old WHMCS versions are warned about or refused', function (string $version, bool $supported, string $warning): void {
    $plan = Inventory::plan(new Source(whmcsFixture($version)));

    expect($plan['supported'])->toBe($supported)
        ->and($plan['warnings'])->toBe($warning === '' ? [] : [$warning]);
})->with([
    '8.x' => ['8.13.1-release.1', true, ''],
    '7.x best effort' => ['7.10.2-release.1', false, 'WHMCS :version imports on a best effort basis: check the result carefully, or update WHMCS to 8 or later first.'],
    '6.x too old' => ['6.3.2-release.1', false, 'WHMCS :version is too old to import: update it to 8 or later first.'],
]);

test('a database without WHMCS tables is not WHMCS', function (): void {
    $source = new Source(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));

    expect($source->isWhmcs())->toBeFalse()
        ->and($source->version())->toBe('')
        ->and(Inventory::plan($source)['warnings'])->toBe(['The WHMCS version is unknown.']);
});

test('an import needs a fresh install', function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach (['client', 'client_order', 'invoice', 'support_ticket'] as $table) {
        $db->executeStatement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY)");
    }
    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;

    expect(Import::target($di))->toBe(['fresh' => true, 'counts' => ['clients' => 0, 'orders' => 0, 'invoices' => 0, 'tickets' => 0]]);
    $db->insert('invoice', ['id' => 1]);
    expect(Import::target($di))->toBe(['fresh' => false, 'counts' => ['clients' => 0, 'orders' => 0, 'invoices' => 1, 'tickets' => 0]]);
});

test('the page names what the install has in texts the catalogue holds, each count kept with its word', function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach (['client', 'client_order', 'invoice', 'support_ticket'] as $table) {
        $db->executeStatement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY)");
    }
    $db->insert('client', ['id' => 1]);
    $db->insert('invoice', ['id' => 1]);
    $db->insert('invoice', ['id' => 2]);
    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;

    expect(Import::forStaff($di)['target']['text'])->toBe("\u{2068}1 client\u{2069}, \u{2068}0 orders\u{2069}, \u{2068}2 invoices\u{2069}, \u{2068}0 tickets\u{2069}");
    $catalogue = (string) file_get_contents(PATH_THEMES . '/palisade/locale/clientfence.pot');
    foreach (['client', 'order', 'invoice', 'ticket'] as $word) {
        expect($catalogue)->toContain("msgid \":count {$word}\"\nmsgid_plural \":count {$word}s\"");
    }
});

test('the page has a translated name for every step, also for the rows its script adds', function (): void {
    $panel = (string) file_get_contents(PATH_MODS . '/Clientfence/templates/admin/mod_clientfence_whmcs_panel.html.twig');
    $labels = substr($panel, (int) strpos($panel, '{% set step_labels = {'));
    $labels = substr($labels, 0, (int) strpos($labels, '} %}'));
    foreach (ClientFence\Mod\Clientfence\Whmcs\Run::steps() as $step => [$label]) {
        expect($labels)->toContain(" {$step}: '{$label}'|trans");
    }
});

test('settings for the page never carry the password or the encryption key', function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
    $db->insert('mod_clientfence_state', ['name' => Import::SETTINGS, 'value' => json_encode(['host' => 'db.example', 'username' => 'reader', 'password' => 'ENCRYPTED', 'encryption_key' => 'ENCRYPTED-TOO']), 'updated_at' => '2026-10-18']);
    foreach (['client', 'client_order', 'invoice', 'support_ticket'] as $table) {
        $db->executeStatement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY)");
    }
    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;

    $page = Import::forStaff($di);
    expect($page['settings'])->toMatchArray(['host' => 'db.example', 'port' => 3306, 'username' => 'reader', 'has_password' => true, 'has_encryption_key' => true])
        ->and($page['settings'])->not->toHaveKey('password')
        ->and($page['settings'])->not->toHaveKey('encryption_key')
        ->and(json_encode($page))->not->toContain('ENCRYPTED');
});
