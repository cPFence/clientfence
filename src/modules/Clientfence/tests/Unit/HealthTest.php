<?php

declare(strict_types=1);

/**
 * ClientFence system health (Health.php): the admin area address check, the core patch check and
 * the speed settings (OPcache, cache backend).
 */

use ClientFence\Mod\Clientfence\Health;

test('the default admin address is spotted', function (): void {
    expect(Health::isDefaultAdminPath('/admin'))->toBeTrue()
        ->and(Health::isDefaultAdminPath('/Admin/'))->toBeTrue()
        ->and(Health::isDefaultAdminPath('admin'))->toBeTrue()
        ->and(Health::isDefaultAdminPath(''))->toBeTrue()
        ->and(Health::isDefaultAdminPath('/'))->toBeTrue()
        ->and(Health::isDefaultAdminPath('/team-7k2'))->toBeFalse()
        ->and(Health::isDefaultAdminPath('/administrator'))->toBeFalse()
        ->and(Health::isDefaultAdminPath('/staff/admin'))->toBeFalse();
});

test('core patches in the installer count only while install/ is there', function (): void {
    $root = sys_get_temp_dir() . '/cf-health-' . bin2hex(random_bytes(4));
    mkdir($root . '/library', 0o777, true);
    file_put_contents($root . '/library/App.php', '<?php // ClientFence core patch: app');
    $patches = [
        ['file' => 'library/App.php', 'done' => 'ClientFence core patch: app'],
        ['file' => 'install/result.html', 'done' => 'ClientFence core patch: setup'],
    ];

    try {
        // After setup or an update the installer is removed: nothing is missing.
        expect(Health::undonePatches($patches, $root))->toBe([]);

        // While the installer is there, its patch must be in place.
        mkdir($root . '/install');
        file_put_contents($root . '/install/result.html', 'stock');
        expect(Health::undonePatches($patches, $root))->toBe(['install/result.html']);

        // A core file without its patch is always reported.
        file_put_contents($root . '/library/App.php', '<?php // stock');
        expect(Health::undonePatches($patches, $root))->toBe(['library/App.php', 'install/result.html']);
    } finally {
        @unlink($root . '/install/result.html');
        @rmdir($root . '/install');
        @unlink($root . '/library/App.php');
        @rmdir($root . '/library');
        @rmdir($root);
    }
});

test('speed reports OPcache and the cache in use, and the cron reads what the web server saw', function (): void {
    $di = new Pimple\Container();
    $di['cache'] = new Symfony\Component\Cache\Adapter\FilesystemAdapter('health-test', 0, sys_get_temp_dir() . '/cf-health-' . bin2hex(random_bytes(4)));
    $speed = Health::speed($di);
    expect($speed['cache'])->toBe('filesystem')
        ->and($speed['opcache'])->toBe(extension_loaded('Zend OPcache') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN));

    // A Redis pool that fell back to files: in use is files, chosen is Redis.
    $di['cache']->save($di['cache']->getItem('clientfence_web_speed')->set(['opcache' => false, 'cache' => 'filesystem', 'cache_configured' => 'redis']));
    $web = (new ReflectionMethod(Health::class, 'webSpeed'))->invoke(null, $di);
    expect($web)->toBe(['opcache' => false, 'cache' => 'filesystem', 'cache_configured' => 'redis']);
    $di['cache']->clear();
});

test('without a web snapshot the cron does not report its own cache fallback', function (): void {
    $di = new Pimple\Container();
    $di['cache'] = new Symfony\Component\Cache\Adapter\FilesystemAdapter('health-test', 0, sys_get_temp_dir() . '/cf-health-' . bin2hex(random_bytes(4)));
    $web = (new ReflectionMethod(Health::class, 'webSpeed'))->invoke(null, $di);
    expect($web['cache'])->toBe($web['cache_configured']);
    $di['cache']->clear();
});

// ClientFence (QA r3 O-01): settings saved with another install's info.salt are reported, not read as empty in silence.
test('settings encrypted with another salt are reported', function (): void {
    $crypt = new ClientFence\Crypt();
    $rows = [
        ['extension' => 'mod_email', 'meta_value' => $crypt->encrypt('{"mailer":"smtp"}', ClientFence\Config::getProperty('info.salt'))],
        ['extension' => 'mod_order', 'meta_value' => $crypt->encrypt('{"store":"open"}', 'another-install-salt')],
    ];
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllAssociative')->andReturn($rows);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['crypt'] = $crypt;

    expect(Health::unreadableSettings($di))->toBe(['mod_order']);
});

test('a check text with a plural form is read in the form its count needs', function (int $count, string $text): void {
    $check = ['title' => 'Database updates', 'state' => 'bad', 'detail' => Health::msgs(':count update pending', ':count updates pending'), 'params' => [':count' => $count]];

    expect(Health::summarize(['checks' => [$check]])['checks'][0]['detail'])->toBe($text);
})->with([[1, '1 update pending'], [2, '2 updates pending']]);

test('a recent health run from another version is refreshed', function (): void {
    // The cron keeps the last web result of the proxy check untranslated, so staff read it in their language.
    $proxy = ['group' => 'security', 'id' => 'sec_proxy', 'title' => 'Visitor addresses', 'state' => 'ok', 'detail' => 'Read from the trusted proxy at :ip.', 'params' => [':ip' => '203.0.113.9']];
    $saved = ['ran_at' => date('Y-m-d H:i:s', time() - 60), 'version' => '0.0.0', 'checks' => [$proxy]];
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchOne')->with('SELECT value FROM mod_clientfence_state WHERE name = ?', [Health::STATE])->andReturn(json_encode($saved));
    $connection->shouldReceive('executeStatement')->andReturnUsing(function (string $sql, array $params) use (&$saved): int {
        $saved = json_decode($params[1], true);

        return 1;
    });
    $schema = Mockery::mock(Doctrine\DBAL\Schema\AbstractSchemaManager::class);
    $schema->shouldReceive('listTableNames')->andReturn(array_keys(ClientFence\Mod\Clientfence\Service::tables()));
    $connection->shouldReceive('createSchemaManager')->andReturn($schema);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $service = Mockery::mock();
    $service->shouldReceive('getAllChecks', 'getMessages')->andReturn([]);
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn () => $service);

    Health::runIfDue($di);

    expect($saved['version'])->toBe(ClientFence\Version::CLIENTFENCE)
        ->and(array_column($saved['checks'], 'detail', 'id')['fb_update'])->toBe('ClientFence :version. New versions come as ClientFence releases.')
        ->and(array_column($saved['checks'], 'params', 'id')['fb_update'])->toBe([':version' => ClientFence\Version::CLIENTFENCE])
        ->and(array_column($saved['checks'], 'detail', 'id')['sec_proxy'])->toBe($proxy['detail'])
        ->and(array_column($saved['checks'], 'params', 'id')['sec_proxy'])->toBe($proxy['params']);
});

test('a CLI health run keeps the saved web results for PHP settings', function (): void {
    $memory = ['group' => 'server', 'id' => 'srv_memory', 'title' => 'PHP memory limit', 'state' => 'ok', 'detail' => 'PHP memory limit :limit.', 'url' => '', 'params' => [':limit' => '512M'], 'web' => true];
    $debug = ['group' => 'security', 'id' => 'sec_debug', 'title' => 'Debug and error display', 'state' => 'ok', 'detail' => 'Debug and PHP error display are off.', 'url' => '', 'params' => [], 'web' => true];
    $php = ['group' => 'server', 'id' => 'srv_php', 'title' => 'PHP version', 'state' => 'bad', 'detail' => 'PHP :version: ClientFence needs a newer PHP.', 'url' => '', 'params' => [':version' => '8.0.0']];
    $saved = ['ran_at' => date('Y-m-d H:i:s'), 'checks' => [$memory, $debug, $php]];
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchOne')->with('SELECT value FROM mod_clientfence_state WHERE name = ?', [Health::STATE])->andReturnUsing(function () use (&$saved): string|false {
        return $saved === null ? false : json_encode($saved);
    });
    $connection->shouldReceive('executeStatement')->andReturnUsing(function (string $sql, array $params) use (&$saved): int {
        $saved = json_decode($params[1], true);

        return 1;
    });
    $schema = Mockery::mock(Doctrine\DBAL\Schema\AbstractSchemaManager::class);
    $schema->shouldReceive('listTableNames')->andReturn(array_keys(ClientFence\Mod\Clientfence\Service::tables()));
    $connection->shouldReceive('createSchemaManager')->andReturn($schema);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $service = Mockery::mock();
    $service->shouldReceive('getAllChecks', 'getMessages')->andReturn([]);
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn () => $service);

    $original = ClientFence\Config::getConfig();
    try {
        ClientFence\Config::setProperty('debug_and_monitoring.debug', false, false);
        Health::run($di);
        $checks = array_column($saved['checks'], null, 'id');
        expect($checks['srv_memory'])->toBe($memory + ['fails' => 0])
            ->and($checks['sec_debug'])->toBe($debug + ['fails' => 0])
            ->and($checks['srv_php']['params'])->toBe([':version' => PHP_VERSION]);

        ClientFence\Config::setProperty('debug_and_monitoring.debug', true, false);
        Health::run($di);
        $checks = array_column($saved['checks'], null, 'id');
        expect($checks['sec_debug']['state'])->toBe('bad');

        $saved['checks'] = [$checks['sec_debug'] + ['web' => true]];
        ClientFence\Config::setProperty('debug_and_monitoring.debug', false, false);
        $debugState = filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN) ? 'warn' : 'ok';
        Health::run($di);
        $checks = array_column($saved['checks'], null, 'id');
        expect($checks['sec_debug']['state'])->toBe($debugState)
            ->and($checks['sec_debug']['fails'])->toBe(0);

        $saved = null;
        Health::run($di);
        $checks = array_column($saved['checks'], null, 'id');
        expect($checks['sec_debug']['state'])->toBe($debugState)
            ->and($checks['srv_php']['params'])->toBe([':version' => PHP_VERSION])
            ->and($checks['srv_memory']['params'])->toBe([':limit' => ini_get('memory_limit')]);
    } finally {
        ClientFence\Config::setConfig($original, false);
    }
});

test('a registrar or scheduled task failure emails only after two consecutive failed runs', function (): void {
    $saved = null;
    $emails = [];
    $failedTasks = null;
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchOne')->with('SELECT value FROM mod_clientfence_state WHERE name = ?', [Health::STATE])->andReturnUsing(function () use (&$saved): string {
        return json_encode($saved);
    });
    $connection->shouldReceive('executeStatement')->andReturnUsing(function (string $sql, array $params) use (&$saved): int {
        $saved = json_decode($params[1], true);

        return 1;
    });
    $connection->shouldReceive('fetchAssociative')->andReturn(['waiting' => 0, 'failed' => 0, 'oldest' => null]);
    $connection->shouldReceive('fetchAllAssociative')->andReturnUsing(static fn (string $sql): array => match (true) {
        str_contains($sql, 'tld_registrar') => [['id' => 1, 'name' => 'Main']],
        str_contains($sql, 'mod_clientfence_state') => [['name' => 'payment_notices_3']],
        default => [],
    });
    $connection->shouldReceive('fetchOne')->with('SELECT name FROM pay_gateway WHERE id = ?', [3])->andReturn('Stripe');
    $connection->shouldReceive('fetchFirstColumn')->andReturn([1]);
    $schema = Mockery::mock(Doctrine\DBAL\Schema\AbstractSchemaManager::class);
    $schema->shouldReceive('listTableNames')->andReturn(array_keys(ClientFence\Mod\Clientfence\Service::tables()));
    $connection->shouldReceive('createSchemaManager')->andReturn($schema);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('isOpen')->andReturnTrue();
    // A real method: Health checks method_exists(), which a plain mock does not pass.
    $adapter = new class () {
        public array $answers = [true, false, false, false];

        public function testConnection(): bool
        {
            return array_shift($this->answers);
        }
    };
    $service = Mockery::mock();
    $service->shouldReceive('getAllChecks', 'getMessages', 'getConfig')->andReturn([]);
    $service->shouldReceive('getParamValue')->andReturnUsing(function (string $param) use (&$failedTasks): ?string {
        return $param === 'last_cron_failed' ? $failedTasks : date('Y-m-d H:i:s');
    });
    $service->shouldReceive('registrarGetRegistrarAdapter')->andReturn($adapter);
    $service->shouldReceive('isSuperAdministrator')->andReturnTrue();
    $service->shouldReceive('sendTemplate')->andReturnUsing(function (array $data) use (&$emails): bool {
        $emails[] = $data;

        return true;
    });
    $di = new Pimple\Container();
    $di['is_cron'] = true;
    $di['em'] = $em;
    $di['db'] = Mockery::mock();
    $di['db']->shouldReceive('load')->andReturn(new stdClass());
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn () => $service);

    // Establish the other checks' states before the registrar connection fails.
    Health::run($di);
    expect($emails)->toHaveCount(1)
        ->and(array_column($emails[0]['checks'], 'title'))->toContain(__trans('Email delivery'))
        // Saved for staff runs, which clear the script reports read after this time (Api\Admin::health_run).
        ->and($saved['started_at'] <= $saved['ran_at'])->toBeTrue()
        // No cron run has saved its results yet.
        ->and(array_column($saved['checks'], 'id'))->not->toContain('svc_cron_tasks')
        // Refused payment notices (CF-807) are shown, never emailed.
        ->and(array_column($emails[0]['checks'], 'title'))->not->toContain('Payment notices: Stripe')
        ->and(array_intersect_key(array_column($saved['checks'], null, 'id')['svc_notices_3'], ['state' => 1, 'url' => 1, 'params' => 1]))->toBe(['state' => 'warn', 'url' => 'invoice/gateway/3', 'params' => [':name' => 'Stripe']]);
    $emails = [];

    $failedTasks = '';
    Health::run($di);
    expect($emails)->toBe([])
        ->and(array_column($saved['checks'], 'fails', 'id')['svc_registrar_1'])->toBe(1)
        ->and(array_column($saved['checks'], 'state', 'id')['svc_cron_tasks'])->toBe('ok');

    $failedTasks = 'invoice_batch_generate,email_batch_sendmail';
    Health::run($di);
    expect($emails)->toHaveCount(1)
        ->and($emails[0]['count'])->toBe(1)
        ->and(array_column($saved['checks'], 'fails', 'id')['svc_registrar_1'])->toBe(2)
        ->and(array_column($saved['checks'], 'state', 'id')['svc_cron_tasks'])->toBe('bad')
        ->and(array_column($saved['checks'], 'params', 'id')['svc_cron_tasks'])->toBe([':list' => 'invoice_batch_generate, email_batch_sendmail']);

    Health::run($di);
    expect($emails)->toHaveCount(2)
        ->and($emails[1]['send_now'])->toBeTrue()
        ->and(array_column($emails[1]['checks'], 'title'))->toBe([__trans('Scheduled task results')]);
});

test('a saved check is read with its values filled in', function (): void {
    $report = Health::summarize(['checks' => [
        ['group' => 'services', 'id' => 'svc_cron', 'title' => 'Scheduled tasks (cron)', 'state' => 'ok', 'detail' => 'Last run :ago ago.', 'params' => [':ago' => 300]],
        ['group' => 'server', 'id' => 'srv_db_backup', 'title' => 'Registrar: :name', 'state' => 'ok', 'detail' => 'Sent :time by :methods.', 'params' => [':name' => 'Main', ':time' => '2026-11-03 04:00:00', ':methods' => ['SFTP/FTP', 'email']]],
        // Saved before the texts had values.
        ['group' => 'server', 'id' => 'srv_php', 'title' => 'PHP version', 'state' => 'ok', 'detail' => 'PHP 8.4.1.'],
    ]]);

    // The plural form comes from the loaded catalog, so only the number is checked.
    expect($report['checks'][0]['detail'])->toMatch('/^Last run 5 minutes? ago\.$/')
        ->and(array_column(array_slice($report['checks'], 1), 'detail'))->toBe(['Sent 2026-11-03 04:00:00 by SFTP/FTP, email.', 'PHP 8.4.1.'])
        ->and($report['checks'][1]['title'])->toBe('Registrar: Main');
});

test('the proxy check warns only when the forwarded address is not the connecting one', function (string $remote, array $headers, string $state, string $detail): void {
    Symfony\Component\HttpFoundation\Request::setTrustedProxies([], -1);
    $request = Symfony\Component\HttpFoundation\Request::create('/', server: ['REMOTE_ADDR' => $remote]);
    $request->headers->add($headers);

    $check = Health::proxyState($request);

    expect($check['state'])->toBe($state)->and($check['detail'])->toStartWith($detail);
})->with([
    'no proxy' => ['203.0.113.9', [], 'ok', 'Visitors connect directly'],
    'web server already resolved it' => ['203.0.113.9', ['X-Forwarded-For' => '203.0.113.9', 'CF-Connecting-IP' => '203.0.113.9'], 'ok', 'The web server already reads'],
    'untrusted proxy' => ['10.0.0.5', ['X-Forwarded-For' => '203.0.113.9'], 'warn', 'Requests come through a proxy'],
]);

test('a served data folder shows under private paths (Nginx without the rules), and private folders that cannot be made in one line', function (): void {
    $saved = null;
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchOne')->andReturn(false);
    $connection->shouldReceive('executeStatement')->andReturnUsing(function (string $sql, array $params) use (&$saved): int {
        $saved = json_decode($params[1], true);

        return 1;
    });
    $connection->shouldReceive('fetchAssociative')->andReturn(['waiting' => 0, 'failed' => 0, 'oldest' => null]);
    $connection->shouldReceive('fetchAllAssociative')->andReturn([]);
    $connection->shouldReceive('fetchFirstColumn')->andReturn([1]);
    $schema = Mockery::mock(Doctrine\DBAL\Schema\AbstractSchemaManager::class);
    $schema->shouldReceive('listTableNames')->andReturn(array_keys(ClientFence\Mod\Clientfence\Service::tables()));
    $connection->shouldReceive('createSchemaManager')->andReturn($schema);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('isOpen')->andReturnTrue();
    $service = Mockery::mock();
    $service->shouldReceive('getAllChecks', 'getMessages', 'getConfig')->andReturn([]);
    $service->shouldReceive('getParamValue')->andReturn(date('Y-m-d H:i:s'));
    $service->shouldReceive('isSuperAdministrator')->andReturnTrue();
    $service->shouldReceive('sendTemplate')->andReturnTrue();
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['db'] = Mockery::mock();
    $di['db']->shouldReceive('load')->andReturn(new stdClass());
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn () => $service);
    $di['http_client'] = new Symfony\Component\HttpClient\MockHttpClient(static fn (string $method, string $url): Symfony\Component\HttpClient\Response\MockResponse => new Symfony\Component\HttpClient\Response\MockResponse('', ['http_code' => str_ends_with($url, '/data/index.html') ? 200 : 404]));

    // Nobody may make a folder in /sys: two of the private folders cannot be made, the others can.
    putenv('CLIENTFENCE_ID_DOCUMENT_DIR=/sys/id-documents');
    putenv('CLIENTFENCE_BACKUP_DIR=/sys/backups/site');
    try {
        Health::run($di);
        $checks = array_column($saved['checks'], null, 'id');
    } finally {
        putenv('CLIENTFENCE_ID_DOCUMENT_DIR');
        putenv('CLIENTFENCE_BACKUP_DIR');
    }

    expect($checks['sec_private_paths']['state'])->toBe('bad')
        ->and($checks['sec_private_paths']['params'][':list'])->toBe('/data/index.html')
        ->and($checks['sec_private_folders']['state'])->toBe('bad')
        ->and($checks['sec_private_folders']['params'][':list'])->toBe('/sys/id-documents, /sys/backups/site');

    Health::run($di);
    expect(array_column($saved['checks'], 'id'))->not->toContain('sec_private_folders');
});

test('a changed or deleted release file counts, but not the root .htaccess, the install folder, the cache and log folders or an uninstalled extension', function (): void {
    $root = sys_get_temp_dir() . '/cf-health-deleted-' . bin2hex(random_bytes(4));
    mkdir($root . '/modules/Seo', 0o755, true);
    try {
        expect(Health::counted(['.htaccess', 'library/ClientFence/Update.php'], [
            '.htaccess',
            'install/index.php',
            'data/cache/.gitkeep',
            'data/log/index.html',
            'data/.htaccess',
            'modules/Seo/Service.php',
            'modules/Embed/Service.php',
            'locale/de_DE/LC_MESSAGES/messages.mo',
            'library/ClientFence/Session.php',
        ], $root))->toBe(['library/ClientFence/Update.php', 'data/.htaccess', 'modules/Seo/Service.php', 'library/ClientFence/Session.php']);
    } finally {
        (new Symfony\Component\Filesystem\Filesystem())->remove($root);
    }
});

test('an error message keeps no secret: key=value, an Authorization header or a bearer token', function (string $message, string $safe): void {
    expect((new ReflectionMethod(Health::class, 'safe'))->invoke(null, $message))->toBe($safe);
})->with([
    'key=value' => ['Login failed: api_key=S3cret&x=1', 'Login failed: api_key=***'],
    'Authorization header' => ['401 (Authorization: Bearer abc.def)', '401 (Authorization: ***'],
    'Authorization in JSON' => ['sent {"Authorization":"Basic dXNlcjpwYXNz"}', 'sent {"Authorization: ***"}'],
    'bearer token alone' => ['token rejected: bearer xyz123 expired', 'token rejected: bearer *** expired'],
    'nothing secret' => ['Connection refused', 'Connection refused'],
]);
