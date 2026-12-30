<?php

declare(strict_types=1);

/**
 * ClientFence: the migration runner (Mod\Clientfence\Migrations) on an in-memory SQLite `setting`
 * table, and how the list fits a fresh install.
 */

use ClientFence\Mod\Clientfence\Branding;
use ClientFence\Mod\Clientfence\Migrations;
use Symfony\Component\Filesystem\Path;

function migrationsPdo(?string $level = null): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT, public INTEGER, category TEXT, hash TEXT, created_at TEXT, updated_at TEXT)');
    if ($level !== null) {
        $pdo->prepare("INSERT INTO setting (param, value, public, created_at, updated_at) VALUES (?, ?, 0, '2026-10-01', '2026-10-01')")->execute([Migrations::SETTING, $level]);
    }

    return $pdo;
}

/** The tables migration 40 reads (the invoice table too, unless the test makes its own). */
function migration40Tables(Doctrine\DBAL\Connection $db, bool $invoice = true): void
{
    if ($invoice) {
        $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, refund REAL, notes TEXT, base_income REAL)');
    }
    $db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, task TEXT, price REAL, quantity REAL)');
    $db->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, amount REAL, description TEXT)');
    // With 38's client_id (its MySQL DDL then finds it there).
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, txn_id TEXT, client_id INTEGER)');
    $db->executeStatement('CREATE TABLE mod_clientfence_import_map (source TEXT, entity TEXT, source_id TEXT, target_id INTEGER, created_at TEXT)');
}

test('pending migrations run in order and the level is recorded after each', function (): void {
    $pdo = migrationsPdo();
    $log = [];
    $steps = [3 => function () use (&$log): void { $log[] = 3; }, 1 => function () use (&$log): void { $log[] = 1; }, 2 => function () use (&$log): void { $log[] = 2; }];

    expect(Migrations::current($pdo))->toBe(0)
        ->and(Migrations::run($pdo, $steps))->toBe([1, 2, 3])
        ->and($log)->toBe([1, 2, 3])
        ->and(Migrations::current($pdo))->toBe(3)
        ->and((int) $pdo->query("SELECT COUNT(*) FROM setting WHERE param = 'clientfence_patch'")->fetchColumn())->toBe(1)
        // A second run has nothing left to do.
        ->and(Migrations::run($pdo, $steps))->toBe([])
        ->and($log)->toBe([1, 2, 3]);
});

test('only the migrations above the recorded level run', function (): void {
    $pdo = migrationsPdo('2');
    $log = [];
    $steps = [1 => function () use (&$log): void { $log[] = 1; }, 2 => function () use (&$log): void { $log[] = 2; }, 3 => function () use (&$log): void { $log[] = 3; }];

    expect(Migrations::run($pdo, $steps))->toBe([3])
        ->and($log)->toBe([3])
        ->and(Migrations::current($pdo))->toBe(3);
});

test('a failed migration stops the run at the last one that finished', function (): void {
    $pdo = migrationsPdo();
    $steps = [1 => function (): void {}, 2 => function (): void { throw new RuntimeException('disk full'); }, 3 => function (): void {}];

    expect(fn () => Migrations::run($pdo, $steps))->toThrow(RuntimeException::class, 'disk full')
        ->and(Migrations::current($pdo))->toBe(1);
});

test('the pending count compares the recorded level with the list', function (): void {
    expect(Migrations::pending(migrationsPdo()))->toBe(count((new ReflectionClassConstant(Migrations::class, 'LIST'))->getValue()))
        ->and(Migrations::pending(migrationsPdo((string) Migrations::latest())))->toBe(0);
});

test('the migrations are numbered without a gap, and each one exists', function (): void {
    $list = (new ReflectionClassConstant(Migrations::class, 'LIST'))->getValue();

    expect(array_keys($list))->toBe(range(1, Migrations::latest()));
    foreach ($list as $method) {
        expect(method_exists(Migrations::class, $method))->toBeTrue();
    }
});

test('fresh installs start at the latest ClientFence migration', function (): void {
    $content = (string) file_get_contents(Path::join(PATH_ROOT, 'install', 'sql', 'content.sql'));
    preg_match("/'clientfence_patch','(\\d+)'/", $content, $matches);

    expect((int) ($matches[1] ?? 0))->toBe(Migrations::latest());
});

test('every ClientFence table is also created by a fresh install', function (): void {
    $structure = (string) file_get_contents(Path::join(PATH_ROOT, 'install', 'sql', 'structure.sql'));
    $missing = array_filter(array_keys(ClientFence\Mod\Clientfence\Service::tables()), static fn (string $table): bool => !str_contains($structure, "CREATE TABLE `{$table}`") && !str_contains($structure, "CREATE TABLE IF NOT EXISTS `{$table}`"));

    expect(array_values($missing))->toBe([]);
});

test('migration 10 gives every client but the first a new PIN where PINs are shared, then makes PINs unique', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT, public INTEGER, category TEXT, hash TEXT, created_at TEXT, updated_at TEXT)');
    $db->insert('setting', ['param' => Migrations::SETTING, 'value' => '9', 'public' => 0, 'created_at' => '2026-10-01', 'updated_at' => '2026-10-01']);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE client_support_pin (client_id INTEGER PRIMARY KEY, pin TEXT NOT NULL)');
    foreach ([3 => '11111111', 5 => '22222222', 8 => '11111111', 9 => '11111111', 12 => '22222222', 20 => '33333333'] as $clientId => $pin) {
        $db->insert('client', ['id' => $clientId]);
        $db->insert('client_support_pin', ['client_id' => $clientId, 'pin' => $pin]);
    }
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $di['pdo'] = $db->getNativeConnection();

    // Migration 10 alone: the later ones need tables this test does not create.
    expect(Migrations::run($di['pdo'], [10 => fn () => (new ReflectionMethod(Migrations::class, 'm10SupportPinUnique'))->invoke(null, $di)]))->toBe([10]);
    $pins = $db->fetchAllKeyValue('SELECT client_id, pin FROM client_support_pin ORDER BY client_id');
    expect(array_keys($pins))->toBe([3, 5, 8, 9, 12, 20])
        // The oldest client keeps a shared PIN and a PIN nobody shared is kept.
        ->and([$pins[3], $pins[5], $pins[20]])->toBe(['11111111', '22222222', '33333333'])
        ->and(array_unique($pins))->toHaveCount(6)
        ->and(array_filter($pins, static fn ($pin): bool => preg_match('/^\d{8}$/', (string) $pin) !== 1))->toBe([])
        ->and(fn () => $db->insert('client_support_pin', ['client_id' => 30, 'pin' => '33333333']))->toThrow(Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);

    // Run again (an interrupted update repeats it): the unique key is there, nothing changes.
    (new ReflectionMethod(Migrations::class, 'm10SupportPinUnique'))->invoke(null, $di);
    expect($db->fetchAllKeyValue('SELECT client_id, pin FROM client_support_pin ORDER BY client_id'))->toBe($pins);
});

test('migration 11 makes each client\'s group their group list and adds the automatic promotion switch', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT, public INTEGER, category TEXT, hash TEXT, created_at TEXT, updated_at TEXT)');
    $db->insert('setting', ['param' => Migrations::SETTING, 'value' => '10', 'public' => 0, 'created_at' => '2026-10-01', 'updated_at' => '2026-10-01']);
    $db->executeStatement('CREATE TABLE client_group (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, client_group_id INTEGER)');
    $db->executeStatement('CREATE TABLE client_group_members (client_id INTEGER NOT NULL, client_group_id INTEGER NOT NULL, PRIMARY KEY (client_id, client_group_id))');
    $db->executeStatement('CREATE TABLE promo (id INTEGER PRIMARY KEY, code TEXT)');
    $db->executeStatement('INSERT INTO client_group (id) VALUES (1), (2)');
    // Client 3 has no group, client 4's group was deleted.
    $db->executeStatement('INSERT INTO client (id, client_group_id) VALUES (1, 1), (2, 2), (3, NULL), (4, 9)');
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $di['pdo'] = $db->getNativeConnection();

    // Migration 11 alone: the later ones need tables this test does not create.
    expect(Migrations::run($di['pdo'], [11 => fn () => (new ReflectionMethod(Migrations::class, 'm11GroupsAutoPromos'))->invoke(null, $di)]))->toBe([11])
        ->and($db->fetchAllNumeric('SELECT client_id, client_group_id FROM client_group_members ORDER BY client_id'))->toBe([[1, 1], [2, 2]])
        ->and(array_map(static fn ($c): string => $c->getName(), $db->createSchemaManager()->listTableColumns('promo')))->toContain('auto_apply');

    // Run again (an interrupted update repeats it): nothing is added twice.
    (new ReflectionMethod(Migrations::class, 'm11GroupsAutoPromos'))->invoke(null, $di);
    expect((int) $db->fetchOne('SELECT COUNT(*) FROM client_group_members'))->toBe(2);
});

test('migration 12 adds the sign-in details to both login histories, once', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT, public INTEGER, category TEXT, hash TEXT, created_at TEXT, updated_at TEXT)');
    $db->insert('setting', ['param' => Migrations::SETTING, 'value' => '11', 'public' => 0, 'created_at' => '2026-10-01', 'updated_at' => '2026-10-01']);
    // Migrations 13 to 17 (MySQL DDL) then find their tables there; 18 adds columns to the gateway, client and invoice tables.
    $db->executeStatement('CREATE TABLE client_order_hold (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE client_passkey (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE client_id_document (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE activity_api (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE client_balance_alert (client_id INTEGER PRIMARY KEY)');
    // So is 27's counter table.
    $db->executeStatement('CREATE TABLE invoice_number_counter (prefix TEXT PRIMARY KEY)');
    // And 33's ticket CC table.
    $db->executeStatement('CREATE TABLE support_ticket_cc (ticket_id INTEGER, email TEXT)');
    $db->executeStatement('CREATE TABLE support_ticket_secret (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, gateway TEXT)');
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, refund REAL, notes TEXT, base_income REAL)');
    $db->executeStatement('CREATE TABLE service_domain (id INTEGER PRIMARY KEY, ns4 TEXT, ns5 TEXT)');
    // 40 reads the invoices, their lines, balance rows and payments, and the import's map.
    migration40Tables($db, false);
    $db->executeStatement('CREATE TABLE service_hosting_server (id INTEGER PRIMARY KEY, ns4 TEXT, ns5 TEXT, active INTEGER)');
    $db->executeStatement('CREATE TABLE service_hosting (id INTEGER PRIMARY KEY, service_hosting_server_id INTEGER, created_at TEXT)');
    // 19 adds the client profile switches and checks the import's state.
    $db->executeStatement('CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
    // 20 adds the service's payment method.
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, service_type TEXT, service_id INTEGER)');
    $db->executeStatement('CREATE TABLE activity_client_history (id INTEGER PRIMARY KEY, client_id INTEGER, ip TEXT, created_at TEXT)');
    $db->executeStatement('CREATE TABLE activity_admin_history (id INTEGER PRIMARY KEY, admin_id INTEGER, ip TEXT, created_at TEXT)');
    $db->insert('activity_client_history', ['client_id' => 7, 'ip' => '203.0.113.7', 'created_at' => '2026-11-01 10:00:00']);
    $db->executeStatement('CREATE TABLE product_category (id INTEGER PRIMARY KEY, title TEXT)');
    $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE product_translation (id INTEGER PRIMARY KEY)');
    // 36 and 37 add a column to the currency and promotion tables.
    $db->executeStatement('CREATE TABLE currency (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE promo (id INTEGER PRIMARY KEY, end_at TEXT)');
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $di['pdo'] = $db->getNativeConnection();
    $columns = static fn (string $table): array => array_map(static fn ($c): string => $c->getName(), array_values($db->createSchemaManager()->listTableColumns($table)));
    $details = ['country', 'asn', 'network', 'browser', 'session_id'];

    // 21 adds the invoice's copy of the custom client fields shown on it; 24 (and 25) the RP ID each passkey was made for;
    // 26 the site of each record (the tables this database lacks are left out); 27 the counters of the number series;
    // 28 the site of each notice and logged email; 29 finds no email column on this client table.
    expect(Migrations::apply($di))->toBe(range(12, 49))
        ->and($columns('product'))->toBe(['id', 'client_limit'])
        ->and($columns('support_ticket_secret'))->toBe(['id', 'added_by_admin_id'])
        ->and($columns('service_hosting_server'))->toBe(['id', 'ns4', 'ns5', 'active', 'held'])
        ->and($columns('client_order'))->toBe(['id', 'service_type', 'service_id', 'gateway_id', 'site'])
        ->and($columns('client_passkey'))->toBe(['id', 'rp_id'])
        ->and([$columns('pay_gateway'), $columns('client'), $columns('invoice')])->toBe([['id', 'gateway', 'position'], ['id', 'po_number', 'overdue_notices', 'separate_invoices', 'auto_charge', 'allow_sso', 'status_update', 'site'], ['id', 'client_id', 'status', 'refund', 'notes', 'base_income', 'po_number', 'buyer_custom', 'site']])
        ->and($columns('activity_client_history'))->toBe(['id', 'client_id', 'ip', 'created_at', 'user_id', ...$details])
        ->and($columns('activity_admin_history'))->toBe(['id', 'admin_id', 'ip', 'created_at', ...$details])
        ->and($db->createSchemaManager()->listTableIndexes('activity_client_history'))->toHaveKey('user_id_idx')
        // Rows already there get no details.
        ->and($db->fetchAssociative('SELECT client_id, user_id, country, session_id FROM activity_client_history'))->toBe(['client_id' => 7, 'user_id' => null, 'country' => null, 'session_id' => null]);

    // Run again (an interrupted update repeats it): nothing is added twice.
    (new ReflectionMethod(Migrations::class, 'm12SignInHistory'))->invoke(null, $di);
    (new ReflectionMethod(Migrations::class, 'm18GatewayOrderPoNumber'))->invoke(null, $di);
    (new ReflectionMethod(Migrations::class, 'm20OrderPaymentMethod'))->invoke(null, $di);
    (new ReflectionMethod(Migrations::class, 'm21InvoiceCustomFields'))->invoke(null, $di);
    (new ReflectionMethod(Migrations::class, 'm24PasskeyRpId'))->invoke(null, $di);
    expect($columns('client_passkey'))->toBe(['id', 'rp_id'])
        ->and($columns('activity_client_history'))->toBe(['id', 'client_id', 'ip', 'created_at', 'user_id', ...$details])
        ->and($columns('invoice'))->toBe(['id', 'client_id', 'status', 'refund', 'notes', 'base_income', 'po_number', 'buyer_custom', 'site'])
        ->and($columns('client_order'))->toBe(['id', 'service_type', 'service_id', 'gateway_id', 'site']);
});

test('migration 26 adds the site of each record as an empty column, once', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $tables = ['client', 'client_order', 'invoice', 'invoice_quote', 'support_ticket', 'email_queue'];
    foreach ($tables as $table) {
        $db->executeStatement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, client_id INTEGER)");
        $db->insert($table, ['id' => 1, 'client_id' => 7]);
    }
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $migration = new ReflectionMethod(Migrations::class, 'm26RecordSite');

    // Run twice (an interrupted update repeats it).
    $migration->invoke(null, $di);
    $migration->invoke(null, $di);
    foreach ($tables as $table) {
        $site = array_values(array_filter($db->createSchemaManager()->listTableColumns($table), static fn ($c): bool => $c->getName() === 'site'));
        expect(array_map(static fn ($c): string => $c->getName(), array_values($db->createSchemaManager()->listTableColumns($table))))->toBe(['id', 'client_id', 'site'])
            ->and($site[0]->getNotnull())->toBeFalse()
            ->and($site[0]->getDefault())->toBeNull()
            // Rows already there stay on the primary site.
            ->and($db->fetchAssociative("SELECT * FROM {$table}"))->toBe(['id' => 1, 'client_id' => 7, 'site' => null]);
    }
});

test('migration 27 adds the number series counters and an empty number to each quote, once', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice_quote (id INTEGER PRIMARY KEY, site TEXT)');
    $db->insert('invoice_quote', ['id' => 1]);
    // The table as the MySQL statement makes it (SQLite cannot run that one).
    $db->executeStatement('CREATE TABLE invoice_number_counter (prefix TEXT PRIMARY KEY, next_nr INTEGER NOT NULL, updated_at TEXT NOT NULL)');
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $migration = new ReflectionMethod(Migrations::class, 'm27NumberSeries');

    // Run twice (an interrupted update repeats it).
    $migration->invoke(null, $di);
    $migration->invoke(null, $di);

    expect(array_map(static fn ($c): string => $c->getName(), array_values($db->createSchemaManager()->listTableColumns('invoice_quote'))))->toBe(['id', 'site', 'serie', 'nr'])
        // Quotes already there keep the core's number, their id.
        ->and($db->fetchAssociative('SELECT * FROM invoice_quote'))->toBe(['id' => 1, 'site' => null, 'serie' => null, 'nr' => null])
        ->and(ClientFence\Mod\Clientfence\Service::tables()['invoice_number_counter'])->toStartWith('CREATE TABLE IF NOT EXISTS `invoice_number_counter` (`prefix` varchar(50) NOT NULL');
});

test('migration 28 adds the site of each client notice and logged email as an empty column, once', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $tables = ['mod_clientfence_notification', 'activity_client_email'];
    foreach ($tables as $table) {
        $db->executeStatement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, client_id INTEGER)");
        $db->insert($table, ['id' => 1, 'client_id' => 7]);
    }
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $migration = new ReflectionMethod(Migrations::class, 'm28NoticeSite');

    // Run twice (an interrupted update repeats it).
    $migration->invoke(null, $di);
    $migration->invoke(null, $di);
    foreach ($tables as $table) {
        $site = array_values(array_filter($db->createSchemaManager()->listTableColumns($table), static fn ($c): bool => $c->getName() === 'site'));
        expect(array_map(static fn ($c): string => $c->getName(), array_values($db->createSchemaManager()->listTableColumns($table))))->toBe(['id', 'client_id', 'site'])
            ->and($site[0]->getNotnull())->toBeFalse()
            ->and($site[0]->getDefault())->toBeNull()
            // Rows already there keep no site.
            ->and($db->fetchAssociative("SELECT * FROM {$table}"))->toBe(['id' => 1, 'client_id' => 7, 'site' => null]);
    }
});

test('migration 29 puts every client in the shared pool of accounts and keeps an email unique once per pool, once', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    // The keys as structure.sql made them before: the email, and a Google account, once in the whole portal.
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT)');
    $db->executeStatement('CREATE UNIQUE INDEX email ON client (email)');
    $db->executeStatement('CREATE TABLE client_google (id INTEGER PRIMARY KEY, kind TEXT, subject_id INTEGER, google_sub TEXT)');
    $db->executeStatement('CREATE UNIQUE INDEX google ON client_google (google_sub)');
    $db->insert('client', ['id' => 1, 'email' => 'same@example.test']);
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $migration = new ReflectionMethod(Migrations::class, 'm29ClientEmailScope');

    // Run twice (an interrupted update repeats it).
    $migration->invoke(null, $di);
    $migration->invoke(null, $di);
    $db->insert('client', ['id' => 2, 'email' => 'same@example.test', 'email_scope' => 'shop/b']);
    $db->insert('client_google', ['kind' => 'client', 'subject_id' => 1, 'google_sub' => 'g1']);
    $db->insert('client_google', ['kind' => 'client', 'subject_id' => 2, 'google_sub' => 'g1']);

    expect($db->fetchAllKeyValue('SELECT id, email_scope FROM client ORDER BY id'))->toBe([1 => '', 2 => 'shop/b'])
        ->and(array_keys($db->createSchemaManager()->listTableIndexes('client')))->toContain('email_scope')->not->toContain('email')
        ->and(array_keys($db->createSchemaManager()->listTableIndexes('client_google')))->toContain('google_sub')->not->toContain('google')
        ->and(fn () => $db->insert('client', ['id' => 3, 'email' => 'same@example.test']))->toThrow(Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
});

test('migration 30 adds the fifth nameserver columns and default once', function (): void {
    $db = Mockery::mock(Doctrine\DBAL\Connection::class);
    $schema = Mockery::mock(Doctrine\DBAL\Schema\AbstractSchemaManager::class);
    $db->allows('createSchemaManager')->andReturn($schema);
    $column = new Doctrine\DBAL\Schema\Column('ns5', Doctrine\DBAL\Types\Type::getType('string'));
    foreach (['service_domain' => 255, 'service_hosting_server' => 100] as $table => $length) {
        $schema->allows('listTableColumns')->with($table)->andReturn([], [$column]);
        $db->expects('executeStatement')->with("ALTER TABLE `{$table}` ADD COLUMN `ns5` varchar({$length}) DEFAULT NULL AFTER `ns4`")->andReturn(1);
    }
    $db->allows('fetchOne')->with('SELECT 1 FROM setting WHERE param = ?', ['nameserver_5'])->andReturn(false, 1);
    $db->expects('insert')->with('setting', Mockery::subset(['param' => 'nameserver_5', 'value' => null]))->andReturn(1);
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $migration = new ReflectionMethod(Migrations::class, 'm30NameserverFive');

    $migration->invoke(null, $di);
    $migration->invoke(null, $di);
});

test('a database at level 24 that ran its first form gets the RP ID from step 25, once', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT, public INTEGER, category TEXT, hash TEXT, created_at TEXT, updated_at TEXT)');
    $db->insert('setting', ['param' => Migrations::SETTING, 'value' => '24', 'public' => 0, 'created_at' => '2026-11-24', 'updated_at' => '2026-11-24']);
    // A copy that ran the first form of 24: a site key per passkey, NULL on the primary site.
    $db->executeStatement('CREATE TABLE client_passkey (id INTEGER PRIMARY KEY, name TEXT, site TEXT)');
    $db->insert('client_passkey', ['id' => 1, 'name' => 'primary']);
    $db->insert('client_passkey', ['id' => 2, 'name' => 'other host', 'site' => 'shop/shop']);
    $db->executeStatement('CREATE TABLE invoice_number_counter (prefix TEXT PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE service_domain (id INTEGER PRIMARY KEY, ns4 TEXT, ns5 TEXT)');
    $db->executeStatement('CREATE TABLE service_hosting_server (id INTEGER PRIMARY KEY, ns4 TEXT, ns5 TEXT, active INTEGER)');
    $db->executeStatement('CREATE TABLE service_hosting (id INTEGER PRIMARY KEY, service_hosting_server_id INTEGER, created_at TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, service_type TEXT, service_id INTEGER)');
    $db->executeStatement('CREATE TABLE support_ticket_cc (ticket_id INTEGER, email TEXT)');
    $db->executeStatement('CREATE TABLE support_ticket_secret (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE product_category (id INTEGER PRIMARY KEY, title TEXT)');
    $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE product_translation (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE currency (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE promo (id INTEGER PRIMARY KEY, end_at TEXT)');
    migration40Tables($db);
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $columns = static fn (): array => array_map(static fn ($c): string => $c->getName(), array_values($db->createSchemaManager()->listTableColumns('client_passkey')));
    // The steps as apply() runs them, through the level check.
    $steps = array_map(static fn (string $method): Closure => static fn () => (new ReflectionMethod(Migrations::class, $method))->invoke(null, $di), (new ReflectionClassConstant(Migrations::class, 'LIST'))->getValue());

    // (26, 28 and 29 then find none of their tables here, 27 its counter table, and 34 no brand color.)
    expect(Migrations::run($db->getNativeConnection(), $steps))->toBe([25, 26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49])
        ->and($columns())->toBe(['id', 'name', 'rp_id'])
        // The other host's passkey stays (it still counts for two-factor sign-in) with an RP ID no host has.
        ->and($db->fetchAllAssociative('SELECT * FROM client_passkey'))->toBe([['id' => 1, 'name' => 'primary', 'rp_id' => null], ['id' => 2, 'name' => 'other host', 'rp_id' => '']])
        ->and(Migrations::run($db->getNativeConnection(), $steps))->toBe([]);
});

test('migration 19 adds the profile switches once, and removes the opt-outs only a non-WHMCS import wrote by mistake', function (string $system, array $kept): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE mod_massmailer (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE client_marketing_optout (client_id INTEGER PRIMARY KEY, source TEXT, opted_out_at TEXT)');
    $db->insert('client', ['id' => 1]);
    $db->insert('mod_clientfence_state', ['name' => ClientFence\Mod\Clientfence\Whmcs\Run::STATE, 'value' => '{}']);
    $db->insert('mod_clientfence_state', ['name' => ClientFence\Mod\Clientfence\Whmcs\Import::SETTINGS, 'value' => json_encode([$system => 1])]);
    foreach ([[1, 'whmcs'], [2, 'profile'], [3, 'link']] as [$client, $source]) {
        $db->insert('client_marketing_optout', ['client_id' => $client, 'source' => $source, 'opted_out_at' => '2026-11-01']);
    }
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $di['em']->shouldReceive('getConnection')->andReturn($db);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $migration = new ReflectionMethod(Migrations::class, 'm19ClientProfileOptions');

    $migration->invoke(null, $di);
    $migration->invoke(null, $di);

    expect($db->fetchAllAssociative('SELECT * FROM client'))->toBe([['id' => 1, 'overdue_notices' => 1, 'separate_invoices' => 0, 'auto_charge' => 1, 'allow_sso' => 1, 'status_update' => 1]])
        ->and(array_map(static fn ($c): string => $c->getName(), array_values($db->createSchemaManager()->listTableColumns('mod_massmailer'))))->toBe(['id', 'marketing'])
        ->and($db->fetchFirstColumn('SELECT client_id FROM client_marketing_optout ORDER BY client_id'))->toBe($kept);
})->with([
    'a Blesta import' => ['blesta', [2, 3]],
    'a WHMCS import keeps its clients\' choices' => ['none', [1, 2, 3]],
]);

test('migration 31 adds category storefront columns and assigns unique links once', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE product_category (id INTEGER PRIMARY KEY, title TEXT)');
    $db->executeStatement('CREATE TABLE product_translation (id INTEGER PRIMARY KEY)');
    $db->executeStatement("INSERT INTO product_category VALUES (1, 'Web Hosting'), (2, 'Web hosting'), (3, '!!!')");
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $migration = new ReflectionMethod(Migrations::class, 'm31CategoryStore');
    $migration->invoke(null, $di);
    $migration->invoke(null, $di);

    $schema = $db->createSchemaManager();
    expect(array_keys($schema->listTableColumns('product_category')))->toBe(['id', 'title', 'slug', 'hidden', 'headline', 'tagline', 'features'])
        ->and(array_keys($schema->listTableColumns('product_translation')))->toBe(['id', 'headline', 'tagline', 'features'])
        ->and($schema->listTableIndexes('product_category')['slug']->isUnique())->toBeTrue()
        ->and($db->fetchFirstColumn('SELECT slug FROM product_category ORDER BY id'))->toBe(['web-hosting', 'web-hosting-2', 'category-3']);
});

test('migration 34 writes the brand stylesheet again for a saved custom color only, keeping the color and sign-in style', function (?string $color, string $css, bool $written): void {
    $saved = [Branding::COLOR => $color, Branding::LOGIN_STYLE => 'brand', Branding::CSS => $css];
    $system = Mockery::mock();
    $system->allows('getParamValue')->andReturnUsing(fn (string $param) => $saved[$param] ?? null);
    $di = new Pimple\Container();
    $di['mod_service'] = $di->protect(fn () => $system);
    $path = null;
    if ($written) {
        $system->expects('setParamValue')->with(Branding::COLOR, $color);
        $system->expects('setParamValue')->with(Branding::LOGIN_STYLE, 'brand');
        $system->expects('setParamValue')->with(Branding::CSS, Mockery::on(function (string $value) use (&$path): bool {
            $path = $value;

            return true;
        }));
        $di['cache'] = Mockery::mock()->expects('clear')->getMock();
    } else {
        $system->shouldNotReceive('setParamValue');
    }

    try {
        (new ReflectionMethod(Migrations::class, 'm34BrandStylesheet'))->invoke(null, $di);
        if ($written) {
            expect($path)->toMatch('#\A' . preg_quote(Branding::DIR, '#') . '/brand-[a-f0-9]{12}\.css\z#')
                ->and((string) file_get_contents(PATH_ROOT . '/' . $path))->toBe(Branding::css($color));
        }
    } finally {
        Branding::forget();
        if ($path !== null && is_file(PATH_ROOT . '/' . $path)) {
            unlink(PATH_ROOT . '/' . $path);
        }
    }
})->with([
    'a saved custom color' => ['#0c0b0b', 'public/uploads/brand/brand-000000000000.css', true],
    'no color saved' => [null, '', false],
    'the default color' => ['#0e5a7a', '', false],
    'the default before 1.0.56, saved without a stylesheet' => ['#2672e3', '', false],
]);

test('migration 40 counts again the income of paid Add funds invoices and of invoices paid with credit, never imported ones', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    migration40Tables($db);
    $db->executeStatement('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, client_id INTEGER, extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT, meta_value TEXT, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE currency (code TEXT)');
    $db->insert('currency', ['code' => 'USD']);
    $recounted = [];
    $invoices = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoices->shouldReceive('countIncome')->andReturnUsing(function (Model_Invoice $invoice, ?float $rate) use (&$recounted): void {
        $recounted[(int) $invoice->id] = $rate;
    });
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoices);
    $di['db']->shouldReceive('getExistingModelById')->andReturnUsing(function (string $model, int $id): Model_Invoice {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new Tests\Helpers\DummyBean());
        $invoice->id = $id;
        // #4 was paid in a currency at 0.5 to the default one; #2 and #14, credit notes, have no rate stored, and #14's
        // currency was deleted since.
        $invoice->currency_rate = [1 => '1.000000', 4 => '0.500000', 7 => '1.000000', 8 => '1.000000', 15 => '1.000000'][$id] ?? null;
        $invoice->currency = $id === 14 ? 'XYZ' : 'USD';

        return $invoice;
    });
    $migration = new ReflectionMethod(Migrations::class, 'm40IncomeWhenReceived');

    // An install without such invoices: nothing to count again.
    $migration->invoke(null, $di);
    expect($recounted)->toBe([]);

    // [id, status, refund, lines, balance rows of the invoice]
    $rows = [
        [1, 'paid', null, ['deposit'], []],                                 // Add funds
        [2, 'refunded', null, ['deposit'], []],                             // the credit note of a refunded Add funds
        [3, 'paid', null, ['deposit'], []],                                 // an imported Add funds
        [4, 'paid', null, ['order'], [['invoice', '4', -50]]],              // paid from earlier credit
        [5, 'paid', null, ['order'], [['transaction', '1', 50], ['invoice', '5', -50]]], // by a gateway, through the balance
        [6, 'paid', null, ['deposit:mass_pay:4'], []],                      // a Mass Pay invoice
        [7, 'refunded', null, ['order'], [['invoice', '7', -50]]],          // paid from credit, refunded in full (paid out)
        [8, 'refunded', 20.0, ['order'], [['invoice', '8', -50]]],          // paid from credit, refunded in parts
        [9, 'paid', null, ['order'], [['invoice', '9', -50]]],              // an imported invoice (a WHMCS 9 note)
        [10, 'unpaid', null, ['order'], [['invoice', '10', -50]]],
        [14, 'refunded', null, ['deposit'], []],                            // an Add funds credit note in a deleted currency
    ];
    foreach ($rows as [$id, $status, $refund, $lines, $balance]) {
        $db->insert('invoice', ['id' => $id, 'client_id' => 7, 'status' => $status, 'refund' => $refund]);
        foreach ($lines as $line) {
            [$type, $task] = explode(':', $line, 2) + [1 => null];
            $db->insert('invoice_item', ['invoice_id' => $id, 'type' => $type, 'task' => $task, 'price' => 50, 'quantity' => 1]);
        }
        foreach ($balance as [$type, $rel, $amount]) {
            $db->insert('client_balance', ['client_id' => 7, 'type' => $type, 'rel_id' => $rel, 'amount' => $amount]);
        }
    }
    // #11 paid by a bank transfer before 1.0.58 (a "gift" row named after its transaction): its own money, left as it is.
    $db->insert('invoice', ['id' => 11, 'client_id' => 7, 'status' => 'paid', 'base_income' => 100]);
    $db->insert('invoice_item', ['invoice_id' => 11, 'type' => 'order', 'price' => 100, 'quantity' => 1]);
    $db->insert('`transaction`', ['id' => 2, 'invoice_id' => 11, 'txn_id' => 'BANK-1']);
    $db->insert('client_balance', ['client_id' => 7, 'type' => 'gift', 'amount' => 100, 'description' => 'Bank transfer transaction No: BANK-1']);
    $db->insert('client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '11', 'amount' => -100]);
    // #12 the credit note of a full refund to account credit, #13 of a part refund to credit (no income of its own).
    $db->insert('invoice', ['id' => 12, 'client_id' => 7, 'status' => 'refunded', 'base_income' => -60]);
    $db->insert('invoice', ['id' => 13, 'client_id' => 7, 'status' => 'refunded']);
    foreach (['12', '13'] as $note) {
        $db->insert('client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => $note, 'amount' => 60, 'description' => 'Refund of invoice CF00007 to account credit']);
    }
    $db->insert('`transaction`', ['id' => 1, 'invoice_id' => 5]);
    // #15 paid 100 by a gateway, then 30 refunded to account credit before the upgrade (credit note #16): not noted apart then.
    $db->insert('invoice', ['id' => 15, 'client_id' => 7, 'status' => 'paid', 'refund' => 30, 'notes' => '2026-11-03 10:00:00: Refunded 30.00 USD to account credit, credit note #16.       ']);
    $db->insert('invoice_item', ['invoice_id' => 15, 'type' => 'order', 'price' => 100, 'quantity' => 1]);
    $db->insert('`transaction`', ['id' => 3, 'invoice_id' => 15]);
    $db->insert('client_balance', ['client_id' => 7, 'type' => 'transaction', 'rel_id' => '3', 'amount' => 100]);
    $db->insert('client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '15', 'amount' => -100]);
    $db->insert('invoice', ['id' => 16, 'client_id' => 7, 'status' => 'refunded']);
    $db->insert('invoice_item', ['invoice_id' => 16, 'type' => 'custom', 'price' => -30, 'quantity' => 1]);
    $db->insert('client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => '16', 'amount' => 30, 'description' => 'Refund of invoice CF00015 to account credit']);
    $db->insert('mod_clientfence_import_map', ['source' => 'whmcs', 'entity' => 'invoice', 'source_id' => '33', 'target_id' => 3]);
    $db->insert('mod_clientfence_import_map', ['source' => 'whmcs', 'entity' => 'note', 'source_id' => '2', 'target_id' => 9]);

    $migration->invoke(null, $di);

    // Each at the rate it was paid at, not today's; the credit note at today's; #14 (no rate, its currency gone) left.
    expect($recounted)->toBe([1 => 1.0, 2 => null, 4 => 0.5, 7 => 1.0, 8 => 1.0, 15 => 1.0])
        // The money kept on a full refund to credit stays income; a part refund's note had none.
        ->and($db->fetchAllKeyValue('SELECT id, base_income FROM invoice WHERE id IN (11, 12, 13) ORDER BY id'))->toBe([11 => 100.0, 12 => 0.0, 13 => null])
        // #15's old part refund to credit is noted, so its recount keeps that money as income.
        ->and($db->fetchAllAssociative("SELECT rel_id, meta_value FROM extension_meta WHERE meta_key = 'refund_to_credit'"))->toBe([['rel_id' => '15', 'meta_value' => '30']]);

    // Run again (an interrupted update repeats it): the note is not written twice.
    $migration->invoke(null, $di);
    expect((int) $db->fetchOne('SELECT COUNT(*) FROM extension_meta'))->toBe(1);
});

test('migration 42 expires TLD price fetches and keeps the applied costs and mail state', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE tld_registrar_cost (id INTEGER PRIMARY KEY, applied_register INTEGER)');
    $db->executeStatement('CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY)');
    $db->insert('tld_registrar_cost', ['id' => 1, 'applied_register' => 218]);
    foreach (['tld_prices_1', 'tld_sync_1', 'tld_sync_mail_1'] as $name) {
        $db->insert('mod_clientfence_state', ['name' => $name]);
    }
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;

    (new ReflectionMethod(Migrations::class, 'm42RegistrarMinimumTerm'))->invoke(null, $di);

    expect($db->fetchAllAssociative('SELECT * FROM tld_registrar_cost'))->toBe([['id' => 1, 'applied_register' => 218, 'min_years' => null]])
        ->and($db->fetchFirstColumn('SELECT name FROM mod_clientfence_state'))->toBe(['tld_sync_mail_1']);
});

test('migration 43 makes a promotion last through its end date, once', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE promo (id INTEGER PRIMARY KEY, start_at TEXT, end_at TEXT)');
    foreach ([1 => '2027-01-31 00:00:00', 2 => '2027-01-31 15:00:00', 3 => '2027-01-31 23:59:59', 4 => null] as $id => $end) {
        $db->insert('promo', ['id' => $id, 'start_at' => '2027-01-01 00:00:00', 'end_at' => $end]);
    }
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $migration = new ReflectionMethod(Migrations::class, 'm43PromoEndOfDay');

    foreach ([1, 2] as $run) {
        $migration->invoke(null, $di);
        expect($db->fetchAllKeyValue('SELECT id, end_at FROM promo ORDER BY id'))->toBe([1 => '2027-01-31 23:59:59', 2 => '2027-01-31 15:00:00', 3 => '2027-01-31 23:59:59', 4 => null])
            ->and($db->fetchFirstColumn('SELECT DISTINCT start_at FROM promo'))->toBe(['2027-01-01 00:00:00']);
    }
});

test('migration 44 adds the longest term to the registrar costs and has the price lists fetched again', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE tld_registrar_cost (id INTEGER PRIMARY KEY, min_years INTEGER)');
    $db->executeStatement('CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY)');
    $db->insert('tld_registrar_cost', ['id' => 1, 'min_years' => 2]);
    foreach (['tld_prices_1', 'tld_sync_1', 'tld_sync_mail_1'] as $name) {
        $db->insert('mod_clientfence_state', ['name' => $name]);
    }
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $migration = new ReflectionMethod(Migrations::class, 'm44RegistrarMaximumTerm');

    foreach ([1, 2] as $run) {
        $migration->invoke(null, $di);
        expect($db->fetchAllAssociative('SELECT * FROM tld_registrar_cost'))->toBe([['id' => 1, 'min_years' => 2, 'max_years' => null]])
            ->and($db->fetchFirstColumn('SELECT name FROM mod_clientfence_state'))->toBe(['tld_sync_mail_1']);
    }
});

test('migration 45 adds the add-ons switch to the promotions, off (CF-845)', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE promo_option (promo_id INTEGER PRIMARY KEY, include_options INTEGER)');
    $db->insert('promo_option', ['promo_id' => 3, 'include_options' => 1]);
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;

    foreach ([1, 2] as $run) {
        (new ReflectionMethod(Migrations::class, 'm45PromoAddons'))->invoke(null, $di);
        expect($db->fetchAllAssociative('SELECT * FROM promo_option'))->toBe([['promo_id' => 3, 'include_options' => 1, 'include_addons' => 0]]);
    }
});

test('migration 49 holds inactive WHMCS servers with no locally created hosting accounts', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT, updated_at TEXT)');
    $db->insert('setting', ['param' => Migrations::SETTING, 'value' => '48']);
    $db->executeStatement('CREATE TABLE service_hosting_server (id INTEGER PRIMARY KEY, active INTEGER)');
    $db->executeStatement('CREATE TABLE service_hosting (id INTEGER PRIMARY KEY, service_hosting_server_id INTEGER, created_at TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, service_type TEXT, service_id INTEGER)');
    $db->executeStatement("CREATE TABLE mod_clientfence_import_map (source TEXT, entity TEXT, target_id INTEGER, created_at TEXT DEFAULT '2026-12-01 12:00:00')");
    $db->executeStatement('INSERT INTO service_hosting_server VALUES (1, 0), (2, 0), (3, 0), (4, 1), (5, 0), (6, 0)');
    $db->executeStatement("INSERT INTO service_hosting VALUES (10, 1, '2026-12-01 12:00:00'), (11, 3, '2026-12-01 11:59:59'), (12, 3, '2026-12-02 12:00:00'), (13, 6, '2026-12-02 12:00:00')");
    $db->executeStatement("INSERT INTO client_order VALUES (20, 'hosting', 10), (21, 'hosting', 11), (22, 'hosting', 12), (23, 'hosting', 13)");
    $db->executeStatement("INSERT INTO mod_clientfence_import_map (source, entity, target_id) VALUES
        ('whmcs', 'server', 1), ('whmcs', 'server', 3), ('whmcs', 'server', 4), ('whmcs', 'server', 5), ('whmcs', 'server', 6),
        ('whmcs', 'service', 20), ('whmcs', 'service', 21), ('whmcs', 'service', 23)");

    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $di['pdo'] = $db->getNativeConnection();
    $holds = 'SELECT held FROM service_hosting_server ORDER BY id';

    expect(Migrations::apply($di))->toBe([49])
        ->and($db->fetchFirstColumn($holds))->toBe([1, 0, 0, 0, 1, 1]);

    (new ReflectionMethod(Migrations::class, 'm49HostingServerHold'))->invoke(null, $di);
    expect($db->fetchFirstColumn($holds))->toBe([1, 0, 0, 0, 1, 1]);

    // Staff switched server 1 on to release it, then off again.
    $db->update('service_hosting_server', ['held' => 0], ['id' => 1]);
    expect(Migrations::apply($di))->toBe([])
        ->and($db->fetchFirstColumn($holds))->toBe([0, 0, 0, 0, 1, 1]);
});

test('migration 49 adds the hold column when there is no import map', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE service_hosting_server (id INTEGER PRIMARY KEY, active INTEGER)');
    $db->executeStatement('INSERT INTO service_hosting_server VALUES (1, 0)');
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;

    (new ReflectionMethod(Migrations::class, 'm49HostingServerHold'))->invoke(null, $di);
    expect($db->fetchOne('SELECT held FROM service_hosting_server WHERE id = 1'))->toBe(0);
});
