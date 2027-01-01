<?php

declare(strict_types=1);

/**
 * ClientFence: the paid plans (Mod\Clientfence\Pro): the licence answers and their files, the install's refusals and
 * its rollback, the licence emails and the notice of a newer release, in a temporary folder standing in for the site, with a fake licensing server.
 * The database dump and the extension manager are stand-ins here; the dev site runs the real ones.
 */

use ClientFence\InformationException;
use ClientFence\Mod\Clientfence\Notifications;
use ClientFence\Mod\Clientfence\Pro;
use PhpZip\ZipFile;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Pro with the server-bound parts replaced: the Loader, the signing key, the database dump and the extension manager. */
final class ProTestInstaller extends Pro
{
    public ?string $loader = Pro::LOADER_MIN;
    public string $publicKey = '';
    public ?string $failOn = null;
    public array $calls = [];

    protected function loaderVersion(): ?string
    {
        return $this->loader;
    }

    protected function publicKey(): string
    {
        return $this->publicKey;
    }

    protected function dumpDatabase(string $file): void
    {
        file_put_contents($file, 'dump');
        $this->calls[] = 'dump';
    }

    protected function restoreDatabase(string $file): void
    {
        $this->calls[] = 'restore ' . basename($file);
    }

    protected function activate(string $name): void
    {
        $this->calls[] = 'activate ' . $name;
        if ($name === $this->failOn) {
            throw new RuntimeException('activation failed');
        }
        $this->di['mod_service']('extension')->on[] = strtolower($name);
    }
}

final class ProTestWorld
{
    /** The licence status the fake server signs, 'stale' (an answer to another check) or a raw reply. */
    public string|MockResponse $answer = 'Active';
    public array $info;
    public string $zip;
    public string $secret;
    public array $mails = [];
    public array $requests = [];
    public string $root;
    public Pimple\Container $di;
    public ProTestInstaller $pro;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/cf-pro-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/site/data', 0o755, true);
        mkdir($this->root . '/site/modules', 0o755, true);
        putenv('CLIENTFENCE_BACKUP_DIR=' . $this->root . '/backups');
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->pack([
            'pro.json' => json_encode(['version' => '1.0.3', 'min_core' => '1.0.0', 'modules' => ['Foo' => '1.0.3', 'Bar' => '1.0.3'], 'default_on' => ['Foo', 'Bar']]),
            'modules/Foo/manifest.json' => '{"name": "Foo", "version": "1.0.3"}',
            'modules/Foo/Service.php' => 'new foo',
            'modules/Bar/manifest.json' => '{"name": "Bar", "version": "1.0.3"}',
            'modules/Other/Service.php' => 'not named in pro.json',
        ]);

        $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        // #1 is a Super Administrator, #2 is not, #3 is inactive, #4 is the cron's own account.
        $db->executeStatement('CREATE TABLE admin (id INTEGER PRIMARY KEY, status TEXT, system_name TEXT)');
        $db->executeStatement("INSERT INTO admin VALUES (1, 'active', NULL), (2, 'active', NULL), (3, 'inactive', NULL), (4, 'active', 'cron')");
        $db->executeStatement('CREATE TABLE ' . Notifications::TABLE . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, audience TEXT NOT NULL, recipient_id INTEGER NOT NULL, kind TEXT NOT NULL, params TEXT NOT NULL, url TEXT NOT NULL, dedupe TEXT, created_at TEXT NOT NULL, read_at TEXT, UNIQUE (audience, recipient_id, dedupe))');
        $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($db);
        $world = $this;
        $email = new class($world) {
            public function __construct(private readonly ProTestWorld $world)
            {
            }

            public function sendTemplate(array $data): bool
            {
                $this->world->mails[] = $data;

                return true;
            }

            public function templateBatchGenerate(): bool
            {
                $this->world->pro->calls[] = 'list email templates';

                return true;
            }
        };
        $staff = new class {
            public function isSuperAdministrator(int $id): bool
            {
                return $id !== 2;
            }

            // #1 and #2 may update the system (Updates::mayUpdate()); #2 is no Super Administrator.
            public function hasPermission(object $member, string $module, ?string $key = null): bool
            {
                return in_array((int) $member->id, [1, 2], true);
            }
        };
        $extension = new class {
            /** The modules switched on (ProTestInstaller::activate() adds to it). */
            public array $on = [];

            public function isExtensionActive(string $type, string $mod): bool
            {
                return in_array($mod, $this->on, true);
            }

            public function isCoreModule(string $mod): bool
            {
                return in_array(strtolower($mod), ['clientfence', 'system', 'extension'], true);
            }
        };
        $crypt = Mockery::mock();
        $crypt->shouldReceive('encrypt')->andReturnUsing(fn (string $p): string => 'enc:' . strrev($p));
        $crypt->shouldReceive('decrypt')->andReturnUsing(fn (string $p): string => strrev(substr($p, 4)));
        $this->di = new Pimple\Container();
        $this->di['em'] = $em;
        $this->di['crypt'] = $crypt;
        $this->di['db'] = new class {
            public function getExistingModelById(string $type, int $id): object
            {
                return (object) ['id' => $id];
            }

            public function load(string $type, int $id): Model_Admin
            {
                $admin = new Model_Admin();
                $admin->loadBean(new Tests\Helpers\DummyBean());
                $admin->id = $id;

                return $admin;
            }
        };
        $this->di['url'] = new class {
            public function adminLink(string $path): string
            {
                return 'https://example.test/admin/' . $path;
            }
        };
        $this->di['logger'] = new class {
            public function __call(string $name, array $args): void
            {
            }
        };
        $this->di['mod_service'] = $this->di->protect(fn (string $name) => match (strtolower($name)) {
            'email' => $email,
            'staff' => $staff,
            'extension' => $extension,
        });
        $this->di['http_client'] = new MockHttpClient(function (string $method, string $url, array $options) use ($world): MockResponse {
            parse_str(is_string($options['body'] ?? null) ? $options['body'] : '', $form);
            $world->requests[] = [$url, $form];
            return match ($form['action'] ?? '') {
                'check' => $world->answer instanceof MockResponse ? $world->answer : new MockResponse(in_array($world->answer, [...Pro::STATUSES, 'stale'], true)
                    ? (string) json_encode(['blob' => self::blob($world->answer === 'stale' ? 'Active' : $world->answer, $world->answer === 'stale' ? '1700000000abc' : (string) $form['check_token'])])
                    : $world->answer),
                'info' => new MockResponse((string) json_encode($world->info)),
                'download' => new MockResponse($world->zip),
                default => new MockResponse('{"error": "Not allowed"}', ['http_code' => 403]),
            };
        });
        $this->pro = new ProTestInstaller($this->di, $this->root . '/site/data/pro', $this->root . '/site');
        $this->pro->publicKey = base64_encode(sodium_crypto_sign_publickey($pair));
    }

    /** A signed licence answer as the endpoint sends it (the core never checks the signature). */
    public static function blob(string $status, string $token): string
    {
        $payload = ['v' => 2, 'issued' => time(), 'token' => $token, 'status' => $status, 'productid' => 7, 'productname' => 'ClientFence Pro', 'validdomain' => 'example.com',
            'validdirectory' => '', 'nextduedate' => '2027-11-30', 'billingcycle' => 'Annually', 'domain' => 'example.com', 'dir' => '/site'];

        return base64_encode((string) json_encode(['p' => base64_encode((string) json_encode($payload)), 's' => base64_encode('signature')]));
    }

    /** The archive the fake server sends, and its release info signed with the test key. */
    public function pack(array $files): void
    {
        $zip = new ZipFile();
        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $this->zip = $zip->outputAsString();
        $zip->close();
        $sha = hash('sha256', $this->zip);
        $this->info = ['version' => '1.0.3', 'min_core' => '1.0.0', 'size' => strlen($this->zip), 'sha256' => $sha, 'signature' => base64_encode(sodium_crypto_sign_detached($sha, $this->secret)), 'modules' => ['Foo' => '1.0.3', 'Bar' => '1.0.3']];
    }

    public function file(string $name): ?string
    {
        $value = @file_get_contents($this->root . '/site/data/pro/' . $name);

        return $value === false ? null : $value;
    }

    public function state(): array
    {
        return json_decode((string) $this->file('state.json'), true);
    }
}

beforeEach(function (): void {
    $this->world = new ProTestWorld();
});

afterEach(function (): void {
    putenv('CLIENTFENCE_BACKUP_DIR');
    (new Filesystem())->remove($this->world->root);
});

test('a check answer is kept as it came for the licence code, and read for the page', function (): void {
    $world = $this->world;
    $blob = ProTestWorld::blob('Active', 'tok');
    expect(Pro::payload($blob))->toMatchArray(['status' => 'Active', 'productid' => 7, 'productname' => 'ClientFence Pro', 'token' => 'tok'])
        ->and(Pro::issued($blob))->toBeGreaterThan(time() - 60)
        ->and(Pro::payload('not a blob'))->toBe([])
        ->and(Pro::payload(null))->toBe([]);

    $world->pro->saveKey(' KEY-123 ');
    [$url, $form] = $world->requests[0];
    $answer = $world->file('answer');
    expect($url)->toBe(Pro::SERVER . '/clientfencepro/download.php')
        ->and($form)->toMatchArray(['action' => 'check', 'licensekey' => 'KEY-123', 'domain' => parse_url(SYSTEM_URL, PHP_URL_HOST), 'dir' => $world->root . '/site'])
        ->and($world->file('key'))->toBe('enc:' . strrev('KEY-123'))
        ->and(Pro::payload($answer))->toMatchArray(['status' => 'Active', 'token' => $form['check_token']])
        ->and($world->file('good'))->toBe($answer)
        ->and(decoct(fileperms($world->root . '/site/data/pro') & 0o777))->toBe('700')
        ->and(decoct(fileperms($world->root . '/site/data/pro/answer') & 0o777))->toBe('600')
        ->and($world->state())->toMatchArray(['status' => 'Active', 'reachable' => true, 'bad_since' => null, 'available' => ['version' => '1.0.3', 'modules' => ['Foo' => '1.0.3', 'Bar' => '1.0.3'], 'min_core' => '1.0.0', 'notes' => '']]);

    // A later bad answer is kept as the latest; the last Active one stays.
    $world->answer = 'Suspended';
    $world->pro->check();
    expect(Pro::payload($world->file('answer'))['status'])->toBe('Suspended')
        ->and($world->file('good'))->toBe($answer)
        ->and($world->state())->toMatchArray(['status' => 'Suspended', 'reachable' => true])
        ->and($world->pro->view())->toMatchArray(['has_key' => true, 'problem' => true, 'plan' => 'ClientFence Pro', 'owned' => false, 'due' => '2027-11-30', 'days_left' => 2]);
});

test('an Active answer past the 7 days shows a problem, with the features stopped', function (): void {
    $world = $this->world;
    $world->pro->saveKey('KEY-123');
    $old = json_decode(base64_decode((string) $world->file('answer')), true);
    $payload = ['issued' => time() - 8 * 86400] + json_decode(base64_decode($old['p']), true);
    $blob = base64_encode((string) json_encode(['p' => base64_encode((string) json_encode($payload)), 's' => $old['s']]));
    file_put_contents($world->root . '/site/data/pro/answer', $blob);
    file_put_contents($world->root . '/site/data/pro/good', $blob);
    file_put_contents($world->root . '/site/data/pro/state.json', json_encode(['installed' => ['version' => '1.0.3', 'modules' => ['Foo']]] + $world->state()));

    expect($world->pro->view())->toMatchArray(['problem' => true, 'stopped' => true, 'days_left' => 0])
        ->and($world->pro->activeVersion())->toBeNull();

    // Without a check on record (state.json missing), a stopped licence is still a problem.
    unlink($world->root . '/site/data/pro/state.json');
    expect($world->pro->view())->toMatchArray(['problem' => true, 'stopped' => true]);
});

test('a key the licence server does not answer Active for is not saved', function (string|MockResponse $answer, string $message): void {
    $world = $this->world;
    $world->answer = $answer;

    expect(fn () => $world->pro->saveKey('KEY-123'))->toThrow(InformationException::class, $message)
        ->and($world->file('key'))->toBeNull()
        ->and($world->file('answer'))->toBeNull();
})->with([
    'invalid' => ['Invalid', 'Invalid'],
    'unreachable' => [new MockResponse('', ['http_code' => 502]), 'could not be reached'],
    'not a licence answer' => ['<html>Maintenance</html>', 'could not be reached'],
    'an answer to another check' => ['stale', 'could not be reached'],
]);

test('the install names the lock file it cannot open', function (): void {
    $world = $this->world;
    $lockFile = $world->root . '/site/data/update.flock';
    mkdir($lockFile);

    expect(fn () => $world->pro->install())->toThrow(InformationException::class, 'cannot write ' . $lockFile);
});

test('the install refuses and changes nothing', function (Closure $break, string $message): void {
    $world = $this->world;
    mkdir($world->root . '/site/modules/Foo');
    file_put_contents($world->root . '/site/modules/Foo/Service.php', 'old foo');
    $world->pro->saveKey('KEY-123');
    $break($world);

    expect(fn () => $world->pro->install())->toThrow(InformationException::class, $message)
        ->and(file_get_contents($world->root . '/site/modules/Foo/Service.php'))->toBe('old foo')
        ->and($world->pro->calls)->toBe([])
        ->and(is_file($world->root . '/site/data/pro/download.zip'))->toBeFalse()
        ->and(is_dir($world->root . '/backups'))->toBeFalse()
        ->and($world->pro->progress()['error'])->toContain($message);
})->with([
    'bad signature' => [function (ProTestWorld $w): void {
        $w->info['signature'] = base64_encode(sodium_crypto_sign_detached($w->info['sha256'], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
    }, 'signature'],
    'wrong sha256' => [function (ProTestWorld $w): void {
        $w->info['sha256'] = hash('sha256', 'another archive');
        $w->info['signature'] = base64_encode(sodium_crypto_sign_detached($w->info['sha256'], $w->secret));
    }, 'checksum'],
    'missing Loader' => [function (ProTestWorld $w): void {
        $w->pro->loader = null;
    }, 'Install the ionCube Loader 15.0 or newer for PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION],
    'older Loader' => [function (ProTestWorld $w): void {
        $w->pro->loader = '14.4';
    }, 'Install the ionCube Loader 15.0 or newer'],
    'min_core newer' => [function (ProTestWorld $w): void {
        $w->info['min_core'] = '999.0.0';
    }, '999.0.0'],
    'a core module in pro.json' => [function (ProTestWorld $w): void {
        $w->pack(['pro.json' => '{"modules": ["System"]}', 'modules/System/Service.php' => 'x']);
    }, 'System'],
]);

test('an install writes only the modules pro.json names and switches each on', function (): void {
    $world = $this->world;
    mkdir($world->root . '/site/modules/Foo');
    file_put_contents($world->root . '/site/modules/Foo/Dropped.php', 'a file the new release no longer has');
    $world->pro->saveKey('KEY-123');
    expect($world->pro->activeVersion())->toBeNull();

    expect($world->pro->install())->toBe(['version' => '1.0.3', 'modules' => ['Foo', 'Bar']])
        ->and($world->pro->activeVersion())->toBe('1.0.3')
        ->and(file_get_contents($world->root . '/site/modules/Foo/Service.php'))->toBe('new foo')
        ->and(is_file($world->root . '/site/modules/Foo/Dropped.php'))->toBeFalse()
        ->and(is_dir($world->root . '/site/modules/Other'))->toBeFalse()
        ->and(is_file($world->root . '/site/pro.json'))->toBeFalse()
        ->and(is_file($world->root . '/site/.update-lock'))->toBeFalse()
        ->and($world->pro->calls)->toBe(['dump', 'activate Foo', 'activate Bar', 'list email templates'])
        ->and($world->pro->progress())->toBe(['step' => Pro::STEPS + 1, 'error' => null])
        ->and(glob($world->root . '/backups/update-*-to-pro-1.0.3-*/database.sql.gz'))->toHaveCount(1)
        ->and(array_column($world->pro->view()['modules'], 'version', 'name'))->toBe(['Foo' => '1.0.3', 'Bar' => '1.0.3']);
});

test('a first install switches on only the modules the pack marks default_on; the others get their files and stay off', function (?array $defaultOn, array $calls, array $on): void {
    $world = $this->world;
    $meta = ['version' => '1.0.3', 'min_core' => '1.0.0', 'modules' => ['Alpha' => '1.0.3', 'Beta' => '1.0.3', 'Gamma' => '1.0.3']];
    $world->pack(['pro.json' => json_encode($meta + ($defaultOn === null ? [] : ['default_on' => $defaultOn])),
        'modules/Alpha/manifest.json' => '{"name": "Alpha", "version": "1.0.3"}',
        'modules/Beta/manifest.json' => '{"name": "Beta", "version": "1.0.3"}',
        'modules/Gamma/manifest.json' => '{"name": "Gamma", "version": "1.0.3"}']);
    $world->pro->saveKey('KEY-123');

    expect($world->pro->install()['modules'])->toBe(['Alpha', 'Beta', 'Gamma'])
        ->and($world->pro->calls)->toBe(['dump', ...$calls, 'list email templates'])
        ->and(is_file($world->root . '/site/modules/Beta/manifest.json'))->toBeTrue()
        // The page also lists the release on offer (Foo and Bar, not installed here).
        ->and(array_column($world->pro->view()['modules'], 'on', 'name'))->toMatchArray($on);
})->with([
    'default_on' => [['Alpha', 'Gamma', 'Other', ['Beta']], ['activate Alpha', 'activate Gamma'], ['Alpha' => true, 'Beta' => false, 'Gamma' => true]],
    'no default_on (an older pack)' => [null, [], ['Alpha' => false, 'Beta' => false, 'Gamma' => false]],
]);

test('an update upgrades the modules that are on, and leaves off a module staff switched off or one new in the pack', function (): void {
    $world = $this->world;
    $world->pro->saveKey('KEY-123');
    $world->pro->install();
    // Staff switched Bar off.
    $world->di['mod_service']('extension')->on = ['foo'];
    $world->pro->calls = [];
    $world->pack(['pro.json' => json_encode(['version' => '1.0.4', 'min_core' => '1.0.0', 'modules' => ['Foo' => '1.0.4', 'Bar' => '1.0.4', 'Baz' => '1.0.4'], 'default_on' => ['Foo', 'Bar', 'Baz']]),
        'modules/Foo/manifest.json' => '{"name": "Foo", "version": "1.0.4"}',
        'modules/Bar/manifest.json' => '{"name": "Bar", "version": "1.0.4"}',
        'modules/Baz/manifest.json' => '{"name": "Baz", "version": "1.0.4"}']);

    expect($world->pro->install()['modules'])->toBe(['Foo', 'Bar', 'Baz'])
        ->and($world->pro->calls)->toBe(['dump', 'activate Foo', 'list email templates'])
        ->and(file_get_contents($world->root . '/site/modules/Bar/manifest.json'))->toContain('1.0.4')
        ->and(is_file($world->root . '/site/modules/Baz/manifest.json'))->toBeTrue()
        ->and(array_column($world->pro->view()['modules'], 'on', 'name'))->toBe(['Foo' => true, 'Bar' => false, 'Baz' => false]);
});

test('the page shows whether the ionCube Loader meets the minimum before the install', function (?string $loader, bool $ok, string $detail): void {
    $world = $this->world;
    $world->pro->loader = $loader;

    expect($world->pro->view()['requirements'][1])->toMatchArray(['name' => 'ionCube Loader', 'ok' => $ok, 'detail' => $detail]);
})->with([
    'older' => ['14.0', false, 'Version 14.0 loaded; 15.0 or newer is needed for PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.'],
    'none' => [null, false, 'Not loaded; 15.0 or newer is needed for PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.'],
    'minimum' => ['15.0', true, 'Version 15.0 loaded; 15.0 or newer is needed for PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.'],
]);

test('each installed module links to the staff page its manifest names, else to its settings page, else to its guide', function (string $manifest, bool $settings, ?string $page, bool $open, ?string $guide = null, bool $off = false): void {
    $world = $this->world;
    $world->pro->saveKey('KEY-123');
    $world->pro->install();
    $world->di['mod_service']('extension')->on = $off ? ['bar'] : ['foo', 'bar'];
    file_put_contents($world->root . '/site/modules/Foo/manifest.json', $manifest);
    if ($settings) {
        mkdir($world->root . '/site/modules/Foo/templates/admin', 0o755, true);
        touch($world->root . '/site/modules/Foo/templates/admin/mod_foo_settings.html.twig');
    }

    expect($world->pro->view()['modules'][0])->toMatchArray(['name' => 'Foo', 'page' => $page, 'open' => $open, 'guide' => $guide])
        ->and($world->pro->view()['modules'][1])->toMatchArray(['name' => 'Bar', 'page' => null]);
})->with([
    'named page, Open' => ['{"name": "Foo", "version": "1.0.3", "admin_page": "foo/list_2", "admin_page_label": "open"}', true, 'foo/list_2', true],
    'module switched off, its guide' => ['{"name": "Foo", "version": "1.0.3", "admin_page": "foo/list_2", "project_url": "https://example.com/docs/foo/"}', true, null, false, 'https://example.com/docs/foo/', true],
    'no field, settings page' => ['{"name": "Foo", "version": "1.0.3"}', true, 'extension/settings/foo', false],
    'no field, no settings page' => ['{"name": "Foo", "version": "1.0.3"}', false, null, false],
    'leading slash' => ['{"name": "Foo", "version": "1.0.3", "admin_page": "/foo"}', false, null, false],
    'parent folder' => ['{"name": "Foo", "version": "1.0.3", "admin_page": "foo/../system"}', true, 'extension/settings/foo', false],
    'other site' => ['{"name": "Foo", "version": "1.0.3", "admin_page": "https://example.com"}', false, null, false],
    'not a string' => ['{"name": "Foo", "version": "1.0.3", "admin_page": ["foo"]}', false, null, false],
    'no page, its guide' => ['{"name": "Foo", "version": "1.0.3", "project_url": "https://example.com/docs/foo/"}', false, null, false, 'https://example.com/docs/foo/'],
    'a page wins over the guide' => ['{"name": "Foo", "version": "1.0.3", "project_url": "https://example.com/docs/foo/"}', true, 'extension/settings/foo', false],
    'guide not https' => ['{"name": "Foo", "version": "1.0.3", "project_url": "javascript:alert(1)"}', false, null, false],
]);

test('an update that ships fewer modules keeps the others listed, so Remove still finds them', function (): void {
    $world = $this->world;
    $world->pro->saveKey('KEY-123');
    $world->pro->install();
    $world->pack(['pro.json' => '{"modules": ["Foo"]}', 'modules/Foo/manifest.json' => '{"name": "Foo", "version": "1.0.4"}']);

    expect($world->pro->install()['modules'])->toBe(['Foo', 'Bar'])
        ->and(is_dir($world->root . '/site/modules/Bar'))->toBeTrue();
});

test('a later module still in use stops removal before the first module is switched off or deleted', function (): void {
    $world = $this->world;
    $world->pro->saveKey('KEY-123');
    $world->pro->install();
    $extension = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $extension->allows('isCoreModule')->andReturnFalse();
    $extension->allows('isExtensionActive')->andReturnTrue();
    $extension->expects('assertModuleAdaptersUnused')->with('foo');
    $extension->expects('assertModuleAdaptersUnused')->with('bar')->andThrow(new InformationException('Still installed'));
    $world->di['mod_service'] = $world->di->protect(fn () => $extension);
    $world->di['api_admin'] = Mockery::mock();
    $world->di['api_admin']->shouldNotReceive('extension_deactivate');

    expect(fn () => $world->pro->remove())->toThrow(InformationException::class, 'Still installed')
        ->and(is_dir($world->root . '/site/modules/Foo'))->toBeTrue();
});

test('a failing activation puts the modules and the database back', function (): void {
    $world = $this->world;
    mkdir($world->root . '/site/modules/Foo');
    file_put_contents($world->root . '/site/modules/Foo/Service.php', 'old foo');
    $world->pro->saveKey('KEY-123');
    $world->pro->failOn = 'Bar';

    expect(fn () => $world->pro->install())->toThrow(InformationException::class, 'were put back')
        ->and(file_get_contents($world->root . '/site/modules/Foo/Service.php'))->toBe('old foo')
        ->and(is_file($world->root . '/site/modules/Foo/manifest.json'))->toBeFalse()
        ->and(is_dir($world->root . '/site/modules/Bar'))->toBeFalse()
        ->and(is_file($world->root . '/site/.update-lock'))->toBeFalse()
        ->and($world->pro->calls)->toBe(['dump', 'activate Foo', 'activate Bar', 'restore database.sql.gz'])
        ->and($world->state()['installed'])->toBeNull();
});

test('the licence email goes out when it turns bad, daily while bad, and once when active again', function (): void {
    $world = $this->world;
    $world->pro->saveKey('KEY-123');
    expect($world->mails)->toBe([]);

    $world->answer = 'Suspended';
    $world->pro->check();
    $since = $world->state()['bad_since'];
    expect($world->mails)->toHaveCount(1)
        ->and($world->mails[0])->toMatchArray(['code' => 'mod_clientfence_pro_licence', 'to_admin' => 1, 'ok' => false, 'status' => 'Suspended'])
        ->and($world->mails[0]['stops_at'])->not->toBe('')
        ->and($since)->toBeInt();

    // Again within the day, and unreachable: no new email; the problem started at the first bad check.
    $world->pro->check();
    $world->answer = new MockResponse('', ['http_code' => 500]);
    $world->pro->check();
    expect($world->mails)->toHaveCount(1)
        ->and($world->state())->toMatchArray(['reachable' => false, 'status' => 'Suspended', 'bad_since' => $since]);

    // A day after the last email: another one.
    $state = $world->state();
    $state['alerted_at'] -= Pro::ALERT_EVERY;
    file_put_contents($world->root . '/site/data/pro/state.json', json_encode($state));
    $world->pro->check();
    expect($world->mails)->toHaveCount(2)
        ->and($world->mails[1])->toMatchArray(['ok' => false, 'status' => '']);

    $world->answer = 'Active';
    $world->pro->check();
    $world->pro->check();
    expect($world->mails)->toHaveCount(3)
        ->and($world->mails[2])->toMatchArray(['to_admin' => 1, 'ok' => true])
        ->and($world->state())->toMatchArray(['bad_since' => null, 'alerted_at' => null]);
});

test('Super Administrators are told once about a newer release of the installed modules, by email and the bell', function (): void {
    $world = $this->world;
    $bell = fn (): array => Notifications::latest($world->di, Notifications::STAFF, 1, fn (string $path): string => $path);

    // Without the modules installed, a release on offer is no notice.
    $world->pro->saveKey('KEY-123');
    $world->pro->check();
    expect($world->mails)->toBe([])
        ->and($world->pro->pendingVersion())->toBeNull();

    // Installed and the same release on offer: none either.
    $world->pro->install();
    $world->pro->check();
    expect($world->mails)->toBe([])
        ->and($bell())->toBe([]);

    // A newer release this core cannot install yet: no notice.
    $world->info = ['version' => '1.0.4', 'min_core' => '999.0.0', 'modules' => ['Foo' => '1.0.4', 'Bar' => '1.0.3']] + $world->info;
    $world->pro->check();
    expect($world->mails)->toBe([])
        ->and($world->pro->pendingVersion())->toBeNull();

    // Once it can: one email and one bell notice, not repeated by the next checks.
    $world->info['min_core'] = '1.0.0';
    $world->info['notes'] = '- Updated **Foo**';
    $world->pro->check();
    $world->pro->check();
    expect($world->mails)->toHaveCount(1)
        ->and($world->mails[0])->toMatchArray(['code' => 'mod_staff_clientfence_pro_update', 'to_admin' => 1, 'version' => '1.0.4', 'notes' => '- Updated **Foo**', 'update_url' => 'https://example.test/admin/clientfence/pro', 'send_now' => true])
        ->and($bell())->toHaveCount(1)
        ->and($bell()[0])->toMatchArray(['kind' => 'pro_update_ready', 'text' => 'ClientFence Pro 1.0.4 is ready to install', 'url' => 'clientfence/pro'])
        ->and(Notifications::unread($world->di, Notifications::STAFF, 2))->toBe(0)
        ->and($world->pro->pendingVersion())->toBe('1.0.4');
});
