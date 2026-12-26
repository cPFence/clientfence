<?php

declare(strict_types=1);

/**
 * ClientFence: the settings the admin Ctrl+K search finds (Mod\Clientfence\SettingsIndex): the
 * committed index matches the templates, and what a staff member may see of it.
 */

use ClientFence\Mod\Clientfence\SettingsIndex;

test('settings-index.json is up to date (run php tools/build-settings-index.php)', function (): void {
    $built = SettingsIndex::build(dirname(__DIR__, 3));

    expect(json_decode((string) file_get_contents(SettingsIndex::FILE), true))->toBe($built)
        ->and($built)->toContain(['mod' => 'security', 'tab' => 'tab-signin', 'kind' => 'field', 'label' => 'Ask for an email PIN'])
        ->and($built)->toContain(['mod' => 'security', 'tab' => 'tab-signin', 'kind' => 'field', 'label' => 'IP addresses, one per line'])
        ->and($built)->toContain(['mod' => 'security', 'tab' => 'tab-proxies', 'kind' => 'field', 'label' => 'Trust these proxies']);
});

test('every extra word names a page or tab of the index', function (): void {
    $keys = [];
    foreach (json_decode((string) file_get_contents(SettingsIndex::FILE), true) as $entry) {
        $key = $entry['address'] ?? $entry['mod'];
        $keys[$key] = true;
        $keys[$key . '#' . $entry['tab']] = true;
    }

    expect(array_diff(array_keys(SettingsIndex::WORDS), array_keys($keys)))->toBe([]);
});

test('tabs, sections and fields are read with their tab; pop-ups and list filters are not', function (): void {
    $dir = sys_get_temp_dir() . '/settings-index-' . bin2hex(random_bytes(4));
    mkdir($dir . '/Demo/templates/admin', 0o777, true);
    file_put_contents($dir . '/Demo/templates/admin/mod_demo_settings.html.twig', <<<'TWIG'
        <a class="nav-link" href="#tab-one" data-bs-toggle="tab">{{ 'First'|trans }}</a>
        <button class="nav-link" data-bs-target="#tab-two" data-bs-toggle="tab" type="button"><svg class="icon"></svg> {{ 'Second'|trans }}</button>
        <div class="tab-pane fade{% if x %} show{% endif %}" id="tab-one">
            <h3 class="card-title">{{ 'Section'|trans }}</h3>
            <form method="get"><label class="form-label">{{ 'Filter'|trans }}</label></form>
            <div class="mb-3"><label class="form-label" for="a">{{ 'It\'s a field'|trans }}</label></div>
            {{ include('mod_demo_part.html.twig') }}
        </div>
        <div class="tab-pane" id="tab-two"><span class="form-check-label">{{ 'Switch'|trans }}</span></div>
        <label class="form-label">{{ 'From %ip%'|trans }}</label>
        <div class="modal fade"><label class="form-label">{{ 'New record'|trans }}</label></div>
        <label class="form-label">{{ 'Below the tabs'|trans }}</label>
        TWIG);
    file_put_contents($dir . '/Demo/templates/admin/mod_demo_part.html.twig', '<div><label class="col-form-label">{{ \'Included\'|trans }}</label></div>');

    try {
        expect(SettingsIndex::build($dir))->toBe([
            ['mod' => 'demo', 'tab' => 'tab-one', 'kind' => 'tab', 'label' => 'First'],
            ['mod' => 'demo', 'tab' => 'tab-two', 'kind' => 'tab', 'label' => 'Second'],
            ['mod' => 'demo', 'tab' => 'tab-one', 'kind' => 'section', 'label' => 'Section'],
            ['mod' => 'demo', 'tab' => 'tab-one', 'kind' => 'field', 'label' => 'It\'s a field'],
            ['mod' => 'demo', 'tab' => 'tab-one', 'kind' => 'field', 'label' => 'Included'],
            ['mod' => 'demo', 'tab' => 'tab-two', 'kind' => 'field', 'label' => 'Switch'],
            ['mod' => 'demo', 'tab' => '', 'kind' => 'field', 'label' => 'Below the tabs'],
        ]);
    } finally {
        array_map(unlink(...), glob($dir . '/Demo/templates/admin/*') ?: []);
        rmdir($dir . '/Demo/templates/admin');
        rmdir($dir . '/Demo/templates');
        rmdir($dir . '/Demo');
        rmdir($dir);
    }
});

test('staff see only the settings pages they may open', function (): void {
    $di = new Pimple\Container();
    $di['mod_service'] = $di->protect(fn () => new class {
        public function isExtensionActive(string $type, string $id): bool
        {
            return $id !== 'cron';
        }

        public function hasPermission(mixed $member, string $module, ?string $key = null): bool
        {
            return true;
        }

        public function hasManagePermission(string $module): void
        {
            if ($module === 'email') {
                throw new ClientFence\InformationException('No');
            }
        }
    });
    $di['mod'] = $di->protect(fn (string $name) => new class($name) {
        public function __construct(private readonly string $name)
        {
        }

        public function getManifest(): array
        {
            return ['name' => ucfirst($this->name) . ' module'];
        }
    });

    $index = SettingsIndex::forAdmin($di);

    expect(array_filter($index, fn (array $e): bool => str_starts_with($e['url'], 'extension/settings/email') || str_starts_with($e['url'], 'extension/settings/cron')))->toBe([])
        ->and($index)->toContain([
            'label' => 'Ask for an email PIN',
            'kind' => 'field',
            'page' => 'Security module',
            'tab' => 'Sign-in',
            'words' => SettingsIndex::WORDS['security#tab-signin'],
            'url' => 'extension/settings/security#tab-signin',
        ]);
});

test('Nameservers search opens the Domain Registration tab, for staff who may read the system settings', function (bool $system): void {
    $di = new Pimple\Container();
    $extension = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $extension->shouldReceive('isExtensionActive')->andReturnUsing(fn (string $type, string $mod): bool => $mod === 'servicedomain');
    // Domain Registration has no manage_settings permission: the page needs what its lists need, three tabs the system settings (CF-860).
    $extension->shouldNotReceive('hasManagePermission');
    $staff = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staff->shouldReceive('checkPermissionsAndThrowException')->with('servicedomain', 'manage_tlds')->once();
    $staff->shouldReceive('checkPermissionsAndThrowException')->with('servicedomain', 'manage_registrars')->once();
    $staff->shouldReceive('hasPermission')->with(null, 'system', 'manage_settings')->andReturn($system);
    $module = Mockery::mock(ClientFence\Module::class);
    $module->shouldReceive('getManifest')->andReturn(['name' => 'Domain product type']);
    $di['mod_service'] = $di->protect(fn (string $name) => $name === 'staff' ? $staff : $extension);
    $di['mod'] = $di->protect(fn () => $module);

    $entries = SettingsIndex::forAdmin($di);
    if (!$system) {
        expect(array_unique(array_column($entries, 'url')))->each->toBeIn(['servicedomain', 'servicedomain#tab-tlds', 'servicedomain#tab-registrars'])
            ->and(array_column($entries, 'label'))->toContain('Registrars');

        return;
    }
    $nameservers = array_values(array_filter($entries, fn (array $entry): bool => $entry['kind'] === 'tab' && $entry['label'] === 'Nameservers'));

    expect($nameservers)->toHaveCount(1)
        ->and($nameservers[0]['url'])->toBe('servicedomain#tab-nameservers')
        ->and($nameservers[0]['page'])->toBe('Domain Registration')
        ->and(explode(' ', $nameservers[0]['words']))->toContain('nameserver')
        ->and($nameservers[0]['words'])->toEndWith('Domain product type');
})->with([true, false]);

test('a switched-on module added after the release is read from its own settings template, through the cache', function (bool $active, bool $broken = false): void {
    $dir = sys_get_temp_dir() . '/settings-index-' . bin2hex(random_bytes(4));
    mkdir($dir . '/Demo/templates/admin', 0o777, true);
    file_put_contents($dir . '/Demo/templates/admin/mod_demo_settings.html.twig', '<div class="tab-pane" id="tab-api"><label class="form-label">{{ \'API token\'|trans }}</label></div>');
    $di = new Pimple\Container();
    $di['mod_service'] = $di->protect(fn () => new class($active) {
        public function __construct(private readonly bool $active)
        {
        }

        public function isExtensionActive(string $type, string $id): bool
        {
            return $id !== 'demo' || $this->active;
        }

        public function hasPermission(mixed $member, string $module, ?string $key = null): bool
        {
            return true;
        }

        public function hasManagePermission(string $module): void
        {
        }
    });
    $di['mod'] = $di->protect(fn (string $name) => new class($name, $broken) {
        public function __construct(private readonly string $name, private readonly bool $broken)
        {
        }

        public function getManifest(): array
        {
            if ($this->broken && $this->name === 'demo') {
                throw new RuntimeException('manifest.json is not valid JSON');
            }

            return ['name' => ucfirst($this->name) . ' module', 'version' => '1.2.0'];
        }
    });
    $di['cache'] = new class {
        public array $keys = [];

        public function get(string $key, callable $make): array
        {
            $this->keys[] = $key;

            return $make();
        }
    };

    try {
        $all = SettingsIndex::forAdmin($di, $dir);
        $demo = array_values(array_filter($all, fn (array $e): bool => str_starts_with($e['url'], 'extension/settings/demo')));
        expect($all)->not->toBeEmpty()
            ->and($demo)->toBe($active && !$broken ? [['label' => 'API token', 'kind' => 'field', 'page' => 'Demo module', 'tab' => '', 'words' => '', 'url' => 'extension/settings/demo#tab-api']] : [])
            ->and(count($di['cache']->keys))->toBe($active && !$broken ? 1 : 0);
    } finally {
        unlink($dir . '/Demo/templates/admin/mod_demo_settings.html.twig');
        rmdir($dir . '/Demo/templates/admin');
        rmdir($dir . '/Demo/templates');
        rmdir($dir . '/Demo');
        rmdir($dir);
    }
})->with(['switched on' => [true], 'switched off' => [false], 'switched on with a broken manifest' => [true, true]]);
