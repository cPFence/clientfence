<?php

declare(strict_types=1);

/**
 * ClientFence: what the WHMCS import checks before it writes anything (Whmcs\Preflight): the PHP
 * memory limit, the folders it writes and their free space, the attachments folder.
 */

use ClientFence\InformationException;
use ClientFence\Mod\Clientfence\Whmcs\Import;
use ClientFence\Mod\Clientfence\Whmcs\Preflight;
use ClientFence\Mod\Clientfence\Whmcs\Source;
use Doctrine\DBAL\DriverManager;

/** A container whose import settings name $attachments, with the folders it writes under $root. */
function whmcsPreflightDi(string $root, string $attachments = ''): Pimple\Container
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
    $db->insert('mod_clientfence_state', ['name' => ClientFence\Mod\Clientfence\Whmcs\Import::SETTINGS, 'value' => json_encode(['attachments_dir' => $attachments]), 'updated_at' => '2026-10-19 00:00:00']);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di = new Pimple\Container();
    $di['em'] = $em;
    putenv('CLIENTFENCE_TICKET_FILES_DIR=' . $root . '/ticket-files');
    putenv('CLIENTFENCE_BACKUP_DIR=' . $root . '/backups');

    return $di;
}

/** Preflight::checks() as staff read them (its texts are saved in English with their values). */
function whmcsPreflightChecks(Pimple\Container $di, ?Source $source = null, bool $starting = true): array
{
    return Preflight::localize(Preflight::checks($di, $source, $starting));
}

function whmcsPreflightRoot(): string
{
    $dir = sys_get_temp_dir() . '/cf-whmcs-preflight-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    register_shutdown_function(static function () use ($dir): void {
        exec('chmod -R u+w ' . escapeshellarg($dir) . '; rm -rf ' . escapeshellarg($dir));
    });

    return $dir;
}

afterEach(function (): void {
    putenv('CLIENTFENCE_TICKET_FILES_DIR');
    putenv('CLIENTFENCE_BACKUP_DIR');
});

test('php.ini sizes are read as bytes', function (): void {
    expect(Preflight::bytes('128M'))->toBe(134217728)
        ->and(Preflight::bytes('1G'))->toBe(1073741824)
        ->and(Preflight::bytes('512k'))->toBe(524288)
        ->and(Preflight::bytes('1048576'))->toBe(1048576)
        ->and(Preflight::bytes('-1'))->toBeNull();
});

test('a low memory limit fails its check, naming the fix for the console or the website', function (): void {
    [$console, $web] = Preflight::localize([Preflight::memory('128M', true), Preflight::memory('128M', false)]);
    expect($console['ok'])->toBeFalse()
        ->and($console['detail'])->toContain('128 MB')->toContain('the console\'s PHP')
        ->and($console['fix'])->toContain('php -d memory_limit=512M')
        ->and($web['fix'])->toContain('this site\'s PHP settings')
        ->and(Preflight::memory('256M', true)['ok'])->toBeTrue()
        ->and(Preflight::memory('-1', false)['ok'])->toBeTrue();
});

// A plan is saved in English with its values and read in the reader's language (__trans() is a stub in tests).
test('a check is saved in English with its values, and filled in when read', function (): void {
    $check = Preflight::memory('-1', false);
    expect($check)->toMatchArray(['check' => 'PHP memory limit', 'detail' => ':size (:where).', 'params' => [':size' => ['Unlimited'], ':where' => ['the website\'s PHP']]])
        ->and(Preflight::localize([$check])[0])->toMatchArray(['check' => 'PHP memory limit', 'detail' => 'Unlimited (the website\'s PHP).', 'fix' => '']);
});

test('a failed check stops the import before it starts; passing ones let it start', function (): void {
    $root = whmcsPreflightRoot();
    mkdir($root . '/attachments');
    $di = whmcsPreflightDi($root, $root . '/no-such-folder');
    expect(fn () => Preflight::assert($di))->toThrow(InformationException::class, 'The import did not start');

    // (this process's memory limit is the test runner's: only the folder checks are judged here)
    $checks = array_filter(whmcsPreflightChecks(whmcsPreflightDi($root, $root . '/attachments')), static fn (array $c): bool => $c['check'] !== 'PHP memory limit');
    expect(array_column($checks, 'ok'))->each->toBeTrue();
});

test('folders it cannot write, or an attachments folder it cannot read, stop it', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('root writes every folder');
    }
    $root = whmcsPreflightRoot();
    mkdir($root . '/backups', 0500);
    $di = whmcsPreflightDi($root, $root . '/no-such-folder');
    $checks = array_column(whmcsPreflightChecks($di), null, 'check');
    expect($checks['Ticket files folder']['ok'])->toBeTrue()
        ->and($checks['Backups folder (add-on module archive)']['ok'])->toBeFalse()
        ->and($checks['Backups folder (add-on module archive)']['detail'])->toContain('cannot be written')
        ->and($checks['WHMCS attachments folder']['ok'])->toBeFalse();
});

test('WHMCS tickets with attachments need the attachments folder, or an empty one on purpose', function (): void {
    $root = whmcsPreflightRoot();
    $whmcs = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $whmcs->executeStatement("CREATE TABLE tbltickets (id INTEGER PRIMARY KEY, attachment TEXT DEFAULT '')");
    $whmcs->insert('tbltickets', ['id' => 1, 'attachment' => '123456_file.png']);

    $checks = array_column(whmcsPreflightChecks(whmcsPreflightDi($root), new Source($whmcs)), null, 'check');
    expect($checks['WHMCS attachments folder']['ok'])->toBeFalse()
        ->and($checks['WHMCS attachments folder']['fix'])->toContain('An empty folder imports the messages without their files');

    mkdir($root . '/attachments');
    file_put_contents($root . '/attachments/123456_file.png', str_repeat('x', 2048));
    $checks = array_column(whmcsPreflightChecks(whmcsPreflightDi($root, $root . '/attachments'), new Source($whmcs)), null, 'check');
    expect($checks['WHMCS attachments folder']['ok'])->toBeTrue()
        ->and($checks['Ticket files folder']['ok'])->toBeTrue();
});

test('free disk space is judged before a run starts, not while it goes on', function (): void {
    $root = whmcsPreflightRoot();
    mkdir($root . '/attachments');
    // More bytes to copy than the disk has: refused before a run starts, not judged while it goes on.
    $di = whmcsPreflightDi($root, $root . '/attachments');
    $free = (int) disk_free_space($root);
    $reflection = new ReflectionMethod(Preflight::class, 'folder');
    $starting = $reflection->invoke(null, 'Ticket files folder', $root . '/ticket-files', $free + 1);
    $going = $reflection->invoke(null, 'Ticket files folder', $root . '/ticket-files', null);
    expect($starting['ok'])->toBeFalse()
        ->and($starting['detail'])->toContain('needed')
        ->and($going['ok'])->toBeTrue()
        ->and(array_column(array_filter(whmcsPreflightChecks($di, null, false), static fn (array $c): bool => $c['check'] !== 'PHP memory limit'), 'ok'))->each->toBeTrue();
});

// ClientFence (QA r4 W-04): a currency without a three-letter code stops the import (its invoices' pages failed).
test('a WHMCS currency without a three-letter code stops it', function (): void {
    $root = whmcsPreflightRoot();
    mkdir($root . '/attachments');
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE tblcurrencies (id INTEGER PRIMARY KEY, code TEXT)');
    $db->insert('tblcurrencies', ['id' => 1, 'code' => 'usd']);
    $checks = array_column(whmcsPreflightChecks(whmcsPreflightDi($root, $root . '/attachments'), new Source($db)), null, 'check');
    expect($checks['WHMCS currency codes']['ok'])->toBeTrue();

    $db->insert('tblcurrencies', ['id' => 2, 'code' => 'CA$']);
    $checks = array_column(whmcsPreflightChecks(whmcsPreflightDi($root, $root . '/attachments'), new Source($db)), null, 'check');
    expect($checks['WHMCS currency codes'])->toMatchArray(['ok' => false, 'detail' => 'Not a three-letter code: #2 "CA$".'])
        ->and($checks)->not->toHaveKey('WHMCS table encoding')->not->toHaveKey('WHMCS text encoding');
});

test('saved payment methods need a WHMCS key and live gateways for the providers in the source', function (): void {
    $di = whmcsPreflightDi(whmcsPreflightRoot());
    $target = $di['em']->getConnection();
    $target->update('mod_clientfence_state', ['value' => json_encode(['saved_methods' => 1])], ['name' => Import::SETTINGS]);
    $whmcs = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    Preflight::assert($di, new Source($whmcs));

    $whmcs->executeStatement('CREATE TABLE tblpaymethods (id INTEGER PRIMARY KEY, gateway_name TEXT, deleted_at TEXT)');
    $whmcs->executeStatement('CREATE TABLE tblcreditcards (pay_method_id INTEGER PRIMARY KEY)');
    $whmcs->executeStatement("INSERT INTO tblpaymethods (id, gateway_name) VALUES (1, 'paypal_ppcpv'), (2, 'stripe')");
    $whmcs->executeStatement('INSERT INTO tblcreditcards (pay_method_id) VALUES (1), (2)');
    $source = new Source($whmcs);
    $db = Mockery::mock();
    $db->allows('findOne')->with('PayGateway', Mockery::any(), ['PayPalEmail'])->andReturnNull();
    $db->allows('findOne')->with('PayGateway', Mockery::any(), ['Stripe'])->andReturn(Tests\Helpers\model(Model_PayGateway::class, ['id' => 2]));
    $di['db'] = $db;
    $stripe = Mockery::mock(Payment_Adapter_Stripe::class);
    $stripe->allows('testMode')->andReturn(true, false);
    $stripe->shouldReceive('savedMethodAccepted')->never();
    $service = Mockery::mock();
    $service->allows('getPaymentAdapter')->andReturn($stripe);
    $di['mod_service'] = $di->protect(static fn () => $service);

    expect(fn () => Preflight::assert($di, $source))->toThrow(InformationException::class,
        'The WHMCS encryption key is missing. Enter the WHMCS encryption key, or set “Saved payment methods” to “Do not import”. | PayPal for saved payment methods: The live gateway is not ready. Enable PayPal in live mode, configure its REST API keys and turn on Saved PayPal accounts, or set “Saved payment methods” to “Do not import”. | Stripe for saved payment methods: The live gateway is not ready.');

    $whmcs->update('tblpaymethods', ['deleted_at' => '2026-10-19'], ['id' => 1]);
    $target->update('mod_clientfence_state', ['value' => json_encode(['saved_methods' => 1, 'encryption_key' => 'encrypted-key'])], ['name' => Import::SETTINGS]);
    $di['crypt'] = Mockery::mock()->allows('decrypt')->with('encrypted-key')->andReturn('test-whmcs-key')->getMock();
    $checks = array_column(whmcsPreflightChecks($di, $source), null, 'check');
    expect($checks)->not->toHaveKey('Saved payment methods')->not->toHaveKey('PayPal for saved payment methods')
        ->and($checks['Stripe for saved payment methods']['ok'])->toBeTrue();
    Preflight::assert($di, $source, starting: false);
});

test('preflight verifies up to three of the newest eligible saved methods before starting', function (string $code, array $answers, ?string $problem): void {
    $paypal = $code === 'PayPalEmail';
    $di = whmcsPreflightDi(whmcsPreflightRoot());
    $di['em']->getConnection()->update('mod_clientfence_state', ['value' => json_encode(['saved_methods' => 1, 'encryption_key' => 'encrypted-key'])], ['name' => Import::SETTINGS]);
    $key = 'test-whmcs-key';
    $di['crypt'] = Mockery::mock()->allows('decrypt')->with('encrypted-key')->andReturn($answers === [] ? 'wrong-key' : $key)->getMock();

    $whmcs = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $whmcs->executeStatement('CREATE TABLE tblpaymethods (id INTEGER PRIMARY KEY, userid INTEGER, gateway_name TEXT, deleted_at TEXT)');
    $whmcs->executeStatement('CREATE TABLE tblcreditcards (pay_method_id INTEGER PRIMARY KEY, card_data TEXT)');
    foreach (range(1, 5) as $id) {
        $whmcs->insert('tblpaymethods', ['id' => $id, 'userid' => 12, 'gateway_name' => $paypal ? 'paypal_ppcpv' : 'stripe', 'deleted_at' => $id === 5 ? '2026-10-19' : null]);
        $token = $paypal ? ['customerId' => 'remote-customer', 'vaultId' => 'remote-' . $id] : ['customer' => 'remote-customer', 'method' => 'remote-' . $id];
        $encrypted = openssl_encrypt(json_encode(['remoteToken' => json_encode($token)]), 'aes-256-cbc', md5($key . '12'), OPENSSL_RAW_DATA, str_repeat("\0", 16));
        $whmcs->insert('tblcreditcards', ['pay_method_id' => $id, 'card_data' => bin2hex($encrypted)]);
    }

    $di['db'] = Mockery::mock()->allows('findOne')->with('PayGateway', Mockery::any(), [$code])->andReturn(Tests\Helpers\model(Model_PayGateway::class, ['id' => 1]))->getMock();
    $adapter = Mockery::mock($paypal ? Payment_Adapter_PayPalEmail::class : Payment_Adapter_Stripe::class);
    $adapter->allows('testMode')->andReturn(false);
    if ($paypal) {
        $adapter->allows('canVault')->andReturn(true);
    }
    $service = Mockery::mock()->allows('getPaymentAdapter')->andReturn($adapter)->getMock();
    $di['mod_service'] = $di->protect(static fn () => $service);
    foreach ($answers as $index => $answer) {
        $method = 'remote-' . (4 - $index);
        $ask = $adapter->shouldReceive('savedMethodAccepted')->once()->ordered()->withArgs($paypal ? [$method] : ['remote-customer', $method]);
        if ($answer === null) {
            $ask->andThrow(new InformationException('Could not verify the saved payment method.'));
        } else {
            $ask->andReturn($answer);
        }
    }

    $start = fn () => Preflight::assert($di, new Source($whmcs));
    if ($problem === null) {
        expect($start)->not->toThrow(InformationException::class);
    } else {
        expect($start)->toThrow(InformationException::class, $problem . ', or set “Saved payment methods” to “Do not import”.');
    }
})->with([
    'all PayPal accounts refused' => ['PayPalEmail', [false, false, false], 'PayPal did not accept the accounts saved in WHMCS. Use the REST API client ID and secret of the PayPal app WHMCS uses, and check that saving payment methods (Vault) is on for it'],
    'unclear Stripe response' => ['Stripe', [false, null, false], 'Stripe did not accept the cards saved in WHMCS. Use the API keys of the Stripe account WHMCS uses'],
    'one Stripe card accepted' => ['Stripe', [false, false, true], null],
    'wrong key' => ['Stripe', [], 'The WHMCS encryption key does not fit. Enter the WHMCS encryption key'],
]);

test('a Blesta import checks the attachments its read copied, not the folder setting', function (): void {
    $root = whmcsPreflightRoot();
    $di = whmcsPreflightDi($root);
    $di['em']->getConnection()->update('mod_clientfence_state', ['value' => json_encode(['blesta' => 1, 'attachments_dir' => ''])], ['name' => ClientFence\Mod\Clientfence\Whmcs\Import::SETTINGS]);
    $snapshot = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $snapshot->executeStatement("CREATE TABLE tbltickets (id INTEGER PRIMARY KEY, attachment TEXT DEFAULT '')");
    $snapshot->insert('tbltickets', ['id' => 1, 'attachment' => '7_shot.png']);

    // Blesta on this server: no folder entered, and none needed.
    expect(array_column(whmcsPreflightChecks($di, new Source($snapshot)), null, 'check'))->not->toHaveKey('Blesta attachments folder');

    $copies = ClientFence\Mod\Clientfence\Blesta\Snapshot::files();
    mkdir($copies, 0700, true);
    file_put_contents($copies . '/7_shot.png', 'PNG');
    $checks = array_column(whmcsPreflightChecks($di, new Source($snapshot)), null, 'check');
    expect($checks['Blesta attachments folder']['ok'])->toBeTrue()
        ->and($checks['Blesta attachments folder']['detail'])->toContain($copies)
        // Named for the system read, not for WHMCS.
        ->and(json_encode($checks))->not->toContain('WHMCS');
});
