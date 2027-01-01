<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Extension\Entity\Extension;
use ClientFence\Mod\Extension\Entity\ExtensionMeta;
use ClientFence\Mod\Extension\Repository\ExtensionMetaRepository;
use ClientFence\Mod\Extension\Repository\ExtensionRepository;
use ClientFence\Mod\Extension\Service;

use function Tests\Helpers\container;
use function Tests\Helpers\setEntityId;

class ExtensionPdoMock extends PDO
{
    public function __construct()
    {
    }
}

class ExtensionPdoStatementsMock extends PDOStatement
{
    public function __construct()
    {
    }
}

function extensionCreateEntity(int $id, string $type = 'mod', string $name = 'extensionName', string $status = 'installed', ?string $version = '1'): Extension
{
    $entity = new Extension();
    setEntityId($entity, $id);
    $entity->setType($type);
    $entity->setName($name);
    $entity->setStatus($status);
    $entity->setVersion($version);

    return $entity;
}

function extensionCreateExtensionMetaEntity(int $id, string $extensionName = 'extensionName', string $metaKey = 'config', ?string $metaValue = null): ExtensionMeta
{
    $entity = new ExtensionMeta();
    setEntityId($entity, $id);
    $entity->setExtension($extensionName);
    $entity->setMetaKey($metaKey);
    $entity->setMetaValue($metaValue);

    return $entity;
}

/**
 * Build a partial Mockery EntityManager that returns the right repository mock
 * for each entity class requested.
 */
function extensionBuildEm(?ExtensionRepository $extensionRepository = null, ?ExtensionMetaRepository $metaRepository = null, bool $ignoreMissing = true): Doctrine\ORM\EntityManagerInterface&Mockery\MockInterface
{
    $extensionRepository ??= Mockery::mock(ExtensionRepository::class)->shouldIgnoreMissing();
    $metaRepository ??= Mockery::mock(ExtensionMetaRepository::class)->shouldIgnoreMissing();

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    if ($ignoreMissing) {
        $em->shouldIgnoreMissing();
    }
    $em->shouldReceive('getRepository')->andReturnUsing(static fn (string $class): object => match ($class) {
        Extension::class => $extensionRepository,
        ExtensionMeta::class => $metaRepository,
        default => $metaRepository,
    });

    return $em;
}

test('getDi returns the dependency injection container', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toBe($di);
});

test('isCoreModule checks if module is core module', function (): void {
    $service = new Service();
    $coreModules = ['extension', 'cron', 'staff'];
    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn($coreModules);

    $di = container();
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);

    $service->setDi($di);

    $result = $service->isCoreModule('extension');
    expect($result)->toBeBool();
    expect($result)->toBeTrue();

    $result = $service->isCoreModule('Extension');
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('isExtensionActive returns false when module not found', function (): void {
    $service = new Service();
    $coreModules = ['extension', 'cron', 'staff'];
    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn($coreModules);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('existsActiveByTypeAndName')
        ->atLeast()
        ->once()
        ->andReturn(false);

    $em = extensionBuildEm($extensionRepository);

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);

    $service->setDi($di);

    $result = $service->isExtensionActive('mod', 'ModDoesNotExists');
    expect($result)->toBeBool();
    expect($result)->toBeFalse();
});

test('removeNotExistingModules removes non-existing modules', function (): void {
    $service = new Service();
    $ext = extensionCreateEntity(1, 'mod', 'extensionName');

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getManifest')->andThrow(new Exception());

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('findByType')
        ->with(Extension::TYPE_MOD)
        ->atLeast()
        ->once()
        ->andReturn([$ext]);

    $em = extensionBuildEm($extensionRepository);
    $em->shouldReceive('remove')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);

    $service->setDi($di);

    $result = $service->removeNotExistingModules();
    expect($result)->toBeInt();
    expect($result > 0)->toBeTrue();
});

test('getSearchQueryBuilder returns a QueryBuilder', function (): void {
    $service = new Service();

    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $qb->shouldReceive('andWhere')->andReturnSelf();
    $qb->shouldReceive('setParameter')->andReturnSelf();
    $qb->shouldReceive('orderBy')->andReturnSelf();
    $qb->shouldReceive('addOrderBy')->andReturnSelf();

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('getSearchQueryBuilder')
        ->atLeast()
        ->once()
        ->andReturn($qb);

    $em = extensionBuildEm($extensionRepository);

    $di = container();
    $di['em'] = $em;

    $service->setDi($di);

    $result = $service->getExtensionRepository()->getSearchQueryBuilder([]);
    expect($result)->toBeInstanceOf(Doctrine\ORM\QueryBuilder::class);
});

test('getExtensionsList returns filtered extensions list', function (): void {
    $service = new Service();
    $data = [
        'has_settings' => true,
        'active' => true,
    ];

    $ext = extensionCreateEntity(1, 'mod', 'extensionName', 'installed', '1');

    $query = Mockery::mock(Doctrine\ORM\Query::class);
    $query->shouldReceive('getResult')->andReturn([$ext]);

    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $qb->shouldReceive('andWhere')->andReturnSelf();
    $qb->shouldReceive('setParameter')->andReturnSelf();
    $qb->shouldReceive('getQuery')->andReturn($query);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('getSearchQueryBuilder')->andReturn($qb);
    $extensionRepository->shouldReceive('findByType')->andReturn([]);

    $em = extensionBuildEm($extensionRepository);
    $em->shouldReceive('remove')->andReturnNull();
    $em->shouldReceive('flush')->andReturnNull();

    $coreModules = ['extension', 'cron', 'staff'];
    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn($coreModules);
    $modMock->shouldReceive('getManifest')
        ->atLeast()
        ->once()
        ->andReturn([]);
    $modMock->shouldReceive('hasSettingsPage')
        ->atLeast()
        ->once()
        ->andReturn(true);

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);

    $service->setDi($di);

    $result = $service->getExtensionsList($data);
    expect($result)->toBeArray();
});

test('getExtensionsList returns only installed extensions', function (): void {
    $service = new Service();
    $data = [
        'installed' => true,
    ];

    $ext = extensionCreateEntity(1, 'mod', 'extensionName', 'installed', '1');

    $query = Mockery::mock(Doctrine\ORM\Query::class);
    $query->shouldReceive('getResult')->andReturn([$ext]);

    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $qb->shouldReceive('andWhere')->andReturnSelf();
    $qb->shouldReceive('setParameter')->andReturnSelf();
    $qb->shouldReceive('getQuery')->andReturn($query);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('getSearchQueryBuilder')->andReturn($qb);
    $extensionRepository->shouldReceive('findByType')->andReturn([]);

    $em = extensionBuildEm($extensionRepository);
    $em->shouldReceive('remove')->andReturnNull();
    $em->shouldReceive('flush')->andReturnNull();

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getManifest')
        ->atLeast()
        ->once()
        ->andReturn([]);
    $modMock->shouldReceive('hasSettingsPage')
        ->atLeast()
        ->once()
        ->andReturn(true);

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);

    $service->setDi($di);

    $result = $service->getExtensionsList($data);
    expect($result)->toBeArray();
});

test('getExtensionsList gives icon URLs with one slash after the site URL', function (): void {
    $service = new Service();
    $query = Mockery::mock(Doctrine\ORM\Query::class);
    $query->shouldReceive('getResult')->andReturn([extensionCreateEntity(1, 'mod', 'extensionName', 'installed', '1')]);
    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $qb->shouldReceive('getQuery')->andReturn($query);
    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('getSearchQueryBuilder')->andReturn($qb);
    $extensionRepository->shouldReceive('findByType')->andReturn([]);
    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getManifest')->andReturn(['icon_url' => '/modules/Example/icon.svg']);
    $modMock->shouldReceive('hasSettingsPage')->andReturn(false);

    $di = container();
    $di['em'] = extensionBuildEm($extensionRepository);
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);
    $service->setDi($di);

    expect($service->getExtensionsList(['installed' => true])[0]['icon_url'])->toBe(rtrim(SYSTEM_URL, '/') . '/modules/Example/icon.svg');
});

test('getAdminNavigation returns admin navigation', function (): void {
    $service = new Service();
    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')->once()->andReturn([]);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('findInstalledNamesByType')
        ->once()
        ->with(Extension::TYPE_MOD)
        ->andReturn([]);

    $di = container();
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);
    $di['tools'] = new ClientFence\Tools();
    $di['em'] = extensionBuildEm($extensionRepository);

    $service->setDi($di);
    $result = $service->getAdminNavigation(new Model_Admin());
    expect($result)->toBeArray();
});

test('getAdminNavigation drops a group left without entries and keeps one another module fills', function (bool $news): void {
    $service = new Service();
    $support = new class {
        public function fetchNavigation(): array
        {
            return ['group' => ['location' => 'support', 'index' => 500, 'label' => 'Support', 'class' => 'headset'], 'subpages' => []];
        }
    };
    $newsNav = new class($news) {
        public function __construct(private readonly bool $on)
        {
        }

        public function fetchNavigation(): array
        {
            return $this->on ? ['subpages' => [['location' => 'support', 'label' => 'Announcements', 'uri' => '/admin/news', 'index' => 600, 'class' => '']]] : [];
        }
    };
    $mods = [];
    foreach (['support' => $support, 'news' => $newsNav] as $name => $controller) {
        $mods[$name] = Mockery::mock(ClientFence\Module::class);
        $mods[$name]->shouldReceive('getAdminController')->andReturn($controller);
        $mods[$name]->shouldReceive('cannotRun')->andReturn(null);
    }
    $mods['extension'] = Mockery::mock(ClientFence\Module::class);
    $mods['extension']->shouldReceive('getCoreModules')->andReturn(['support', 'news']);
    $staff = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staff->shouldReceive('hasPermission')->andReturn(true);
    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('findInstalledNamesByType')->andReturn([]);

    $di = container();
    $di['mod'] = $di->protect(fn ($name) => $mods[$name]);
    $di['mod_service'] = $di->protect(fn () => $staff);
    $di['tools'] = new ClientFence\Tools();
    $di['em'] = extensionBuildEm($extensionRepository);
    $service->setDi($di);

    $nav = $service->getAdminNavigation(new Model_Admin());
    expect(isset($nav['support']))->toBe($news);
    if ($news) {
        expect(array_column($nav['support']['subpages'], 'label'))->toBe(['Announcements']);
    }
})->with(['Announcements fills it' => [true], 'nothing left' => [false]]);

// CF-860: staff with "View VPS servers" and no System right had no System menu, so no way to their page.
test('getAdminNavigation shows the group of a refused module with the entries the staff member may see', function (array $rights, array $menu): void {
    $service = new Service();
    $entry = static fn (string $location, string $page, array $more = []): array => ['location' => $location, 'label' => $page, 'uri' => '/admin/' . $page, 'index' => 1, 'class' => ''] + $more;
    $navs = [
        'system' => ['group' => ['location' => 'system', 'index' => 600, 'label' => 'System', 'uri' => '/admin/system', 'class' => 'settings'], 'subpages' => [$entry('system', 'system')]],
        'activity' => ['group' => ['location' => 'activity', 'index' => 700, 'label' => 'Activity', 'class' => 'chart-bar'], 'subpages' => [$entry('activity', 'activity')]],
        'email' => ['subpages' => [$entry('activity', 'email/history')]],
        'demo' => ['subpages' => [$entry('system', 'demo', ['permission' => 'view'])]],
        'servicedomain' => ['subpages' => [$entry('system', 'servicedomain', ['permission' => ['manage_tlds', 'manage_registrars']])]],
    ];
    $mods = [];
    foreach ($navs as $name => $nav) {
        $mods[$name] = Mockery::mock(ClientFence\Module::class);
        $mods[$name]->shouldReceive('getAdminController')->andReturn(new class($nav) {
            public function __construct(private readonly array $nav)
            {
            }

            public function fetchNavigation(): array
            {
                return $this->nav;
            }
        });
        $mods[$name]->shouldReceive('cannotRun')->andReturn(null);
    }
    // An added module without the right is not even asked: a chat module's own count was refused and took every admin page with it.
    $mods['chat'] = Mockery::mock(ClientFence\Module::class);
    $mods['chat']->shouldNotReceive('getAdminController');
    $mods['extension'] = Mockery::mock(ClientFence\Module::class);
    $mods['extension']->shouldReceive('getCoreModules')->andReturn(array_keys($navs));
    $staff = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staff->shouldReceive('hasPermission')->andReturnUsing(static fn (mixed $member, string $mod, ?string $key = null): bool => isset($rights[$mod]) && ($key === null || in_array($key, $rights[$mod], true)));
    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('findInstalledNamesByType')->andReturn(['chat']);

    $di = container();
    $di['mod'] = $di->protect(fn ($name) => $mods[$name]);
    $di['mod_service'] = $di->protect(fn () => $staff);
    $di['tools'] = new ClientFence\Tools();
    $di['em'] = extensionBuildEm($extensionRepository);
    $service->setDi($di);

    $nav = $service->getAdminNavigation(new Model_Admin());
    expect(array_map(static fn (array $group): array => [$group['uri'], ...array_column($group['subpages'], 'label')], array_column($nav, null, 'label')))->toBe($menu);
})->with([
    'the group links to the one page they have' => [['demo' => ['view']], ['System' => ['/admin/demo', 'demo']]],
    'no group without an entry' => [['demo' => []], []],
    'a page that needs two rights' => [['servicedomain' => ['manage_tlds', 'manage_registrars']], ['System' => ['/admin/servicedomain', 'servicedomain']]],
    'one of the two rights is not enough' => [['servicedomain' => ['manage_tlds']], []],
    'Activity stays hidden for limited roles' => [['email' => []], []],
    'with the System right its own link and page stay' => [['system' => [], 'demo' => ['view']], ['System' => ['/admin/system', 'system', 'demo']]],
]);

test('getAdminNavigation puts an added module\'s manifest badge on its entries, not on the core group', function (): void {
    $service = new Service();
    $core = new class {
        public function fetchNavigation(): array
        {
            return ['group' => ['location' => 'system', 'index' => 900, 'label' => 'System', 'class' => 'settings'], 'subpages' => [['location' => 'system', 'label' => 'Settings', 'uri' => '/admin/system', 'index' => 1, 'class' => '']]];
        }
    };
    $added = new class {
        public function fetchNavigation(): array
        {
            return ['subpages' => [['location' => 'system', 'label' => 'Brands', 'uri' => '/admin/brands', 'index' => 2, 'class' => '']]];
        }
    };
    $mods = [];
    foreach (['system' => $core, 'example' => $added] as $name => $controller) {
        $mods[$name] = Mockery::mock(ClientFence\Module::class);
        $mods[$name]->shouldReceive('getAdminController')->andReturn($controller);
        $mods[$name]->shouldReceive('cannotRun')->andReturn(null);
    }
    $mods['example']->shouldReceive('getManifest')->andReturn(['badge' => 'Pro']);
    $mods['extension'] = Mockery::mock(ClientFence\Module::class);
    $mods['extension']->shouldReceive('getCoreModules')->andReturn(['system']);
    $staff = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staff->shouldReceive('hasPermission')->andReturn(true);
    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('findInstalledNamesByType')->andReturn(['example']);

    $di = container();
    $di['mod'] = $di->protect(fn ($name) => $mods[$name]);
    $di['mod_service'] = $di->protect(fn () => $staff);
    $di['tools'] = new ClientFence\Tools();
    $di['em'] = extensionBuildEm($extensionRepository);
    $service->setDi($di);

    $nav = $service->getAdminNavigation(new Model_Admin());
    expect(isset($nav['system']['badge']))->toBeFalse()
        ->and(array_column($nav['system']['subpages'], 'badge', 'label'))->toBe(['Brands' => 'Pro']);
});

test('findExtension finds an extension', function (): void {
    $service = new Service();
    $ext = extensionCreateEntity(1);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('findOneByTypeAndName')
        ->atLeast()
        ->once()
        ->andReturn($ext);

    $em = extensionBuildEm($extensionRepository);

    $di = container();
    $di['em'] = $em;

    $service->setDi($di);
    $result = $service->getExtensionRepository()->findOneByTypeAndName('mod', 'id');
    expect($result)->toBeInstanceOf(Extension::class);
});

test('update throws exception for extensions that need manual update', function (): void {
    $service = new Service();
    $ext = extensionCreateEntity(1, 'mod', 'testExtension', 'installed', '2');

    $extensionStub = Mockery::mock(ClientFence\ExtensionManager::class);

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->atLeast()->once();

    $di = container();
    $di['extension_manager'] = $extensionStub;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffService);

    $service->setDi($di);

    expect(fn () => $service->update($ext))
        ->toThrow(ClientFence\Exception::class, 'Visit the extension directory for more information on updating this extension.');
});

function extensionExpectWidgetRefresh(Pimple\Container $di): void
{
    $widgets = Mockery::mock(ClientFence\Mod\Widgets\Service::class);
    $widgets->shouldReceive('invalidateCache')->once();
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(static fn (string $name): object => strtolower($name) === 'widgets' ? $widgets : $services($name));
}

test('activating a module refreshes widgets even before hooks are connected', function (): void {
    $service = new Service();
    $ext = extensionCreateEntity(1, 'mod', 'testExtension', 'deactivated');

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->atLeast()->once();

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getManifest')
        ->atLeast()
        ->once()
        ->andReturn(['version' => 1]);
    $modMock->shouldReceive('hasAdminController')
        ->atLeast()
        ->once()
        ->andReturn(true);
    $modMock->shouldReceive('hasSettingsPage')
        ->atLeast()
        ->once()
        ->andReturn(true);
    $modMock->shouldReceive('isCore')
        ->atLeast()
        ->once()
        ->andReturn(false);
    $modMock->shouldReceive('install')
        ->atLeast()
        ->once();
    // A list that cannot be refreshed never stops the activation.
    $staffService->shouldReceive('templateBatchGenerate')->once()->andThrow(new RuntimeException('no table'));
    $modMock->shouldReceive('cannotRun')->andReturn(null);

    $em = extensionBuildEm();
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffService);

    extensionExpectWidgetRefresh($di);
    $service->setDi($di);
    $result = $service->activate($ext);
    expect($result)->toBeArray();
    expect($result['id'])->toBe('testExtension');
    expect($result['type'])->toBe('mod');
    expect($result['redirect'])->toBeTrue();
    expect($result['has_settings'])->toBeTrue();
});

test('deactivating a module refreshes widgets even before hooks are connected', function (): void {
    $service = new Service();
    $ext = extensionCreateEntity(1, 'mod', 'extensionTest', 'installed');

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->atLeast()->once();

    $em = extensionBuildEm();
    $em->shouldReceive('remove')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffService);

    extensionExpectWidgetRefresh($di);
    $service->setDi($di);

    $result = $service->deactivate($ext);
    expect($result)->toBeTrue();
});

test('deactivate throws exception for core modules', function (): void {
    $service = new Service();
    $ext = extensionCreateEntity(1, 'mod', 'extensionTest', 'installed');

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn([$ext->getName()]);

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->atLeast()->once();

    $em = extensionBuildEm();

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffService);

    $service->setDi($di);

    expect(fn (): bool => $service->deactivate($ext))
        ->toThrow(ClientFence\Exception::class, 'Core modules are an integral part of the ClientFence system and cannot be deactivated.');
});

test('deactivate deactivates hook extension', function (): void {
    $ext = extensionCreateEntity(1, 'hook', 'extensionTest', 'installed');

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->atLeast()->once();

    $filesystemMock = Mockery::mock(Symfony\Component\Filesystem\Filesystem::class);
    $filesystemMock->shouldReceive('exists')->atLeast()->once()->andReturn(true);
    $filesystemMock->shouldReceive('remove')->atLeast()->once();

    $service = new Service($filesystemMock);

    $em = extensionBuildEm();
    $em->shouldReceive('remove')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffService);

    $service->setDi($di);
    $result = $service->deactivate($ext);
    expect($result)->toBeTrue();
});

test('deactivate deactivates module', function (): void {
    $ext = extensionCreateEntity(1, 'mod', 'extensionTest', 'installed');

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->atLeast()->once();

    $em = extensionBuildEm();
    $em->shouldReceive('remove')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffService);

    extensionExpectWidgetRefresh($di);
    $service = new Service();
    $service->setDi($di);

    $result = $service->deactivate($ext);
    expect($result)->toBeTrue();
});

test('uninstall uninstalls an extension', function (): void {
    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $modMock->shouldReceive('cannotRun')->andReturn(null);
    $modMock->shouldReceive('uninstall')
        ->atLeast()
        ->once()
        ->andReturn(true);

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->atLeast()->once();

    $di = container();

    $filesystemMock = Mockery::mock(Symfony\Component\Filesystem\Filesystem::class);
    $filesystemMock->shouldReceive('exists')
        ->atLeast()
        ->once()
        ->andReturn(true);
    $filesystemMock->shouldReceive('remove')
        ->atLeast()
        ->once();

    $tmpDir = sys_get_temp_dir() . '/fb_test_ext_' . uniqid();
    mkdir($tmpDir, 0o755, true);

    $serviceMock = Mockery::mock(Service::class . '[getExtensionPath]', [$filesystemMock]);
    $serviceMock->shouldReceive('getExtensionPath')
        ->atLeast()
        ->once()
        ->andReturn($tmpDir);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('existsActiveByTypeAndName')->andReturn(false);

    $em = extensionBuildEm($extensionRepository);

    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn ($name): Mockery\MockInterface => $modMock);

    $di['mod_service'] = $di->protect(function ($name) use ($staffService) {
        if ($name === 'Staff') {
            return $staffService;
        }

        return null;
    });

    $serviceMock->setDi($di);

    $result = $serviceMock->uninstall('mod', 'TestExtension');
    expect($result)->toBeTrue();

    if (is_dir($tmpDir)) {
        rmdir($tmpDir);
    }

    $result = $serviceMock->uninstall('mod', 'Oldextension');
    expect($result)->toBeTrue();
});

test('uninstall refuses an inactive service module while orders of its type exist', function (): void {
    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')->andReturn([]);
    $modMock->shouldReceive('cannotRun')->andReturn(null);
    $modMock->shouldReceive('uninstall')->never();

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->once();

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('existsActiveByTypeAndName')->with('mod', 'Serviceapikey')->andReturn(false);

    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('fetchOne')->once()
        ->with('SELECT 1 FROM client_order WHERE service_type = ? LIMIT 1', ['apikey'])
        ->andReturn(1);

    $di = container();
    $di['em'] = extensionBuildEm($extensionRepository);
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffService);
    $di['dbal'] = $dbal;

    $service = new Service();
    $service->setDi($di);

    expect(fn (): bool => $service->uninstall('mod', 'Serviceapikey'))
        ->toThrow(ClientFence\InformationException::class, 'Orders of this product type still exist. Delete them before uninstalling the module.');
});

test('getExtensionPath rejects unsafe extension IDs', function (string $type, string $id): void {
    $service = new Service();

    expect(fn (): string => $service->getExtensionPath($type, $id))
        ->toThrow(ClientFence\InformationException::class, 'Extension ID contains invalid characters.');
})->with([
    [ClientFence\ExtensionManager::TYPE_MOD, '..'],
    [ClientFence\ExtensionManager::TYPE_THEME, '../admin_default'],
    [ClientFence\ExtensionManager::TYPE_TRANSLATION, '/tmp/language'],
    [ClientFence\ExtensionManager::TYPE_PG, 'Paypal/../../Adapter'],
]);

test('downloadAndExtract throws exception when download URL is missing', function (): void {
    $service = new Service();
    $extensionMock = Mockery::mock(ClientFence\ExtensionManager::class);

    $extensionMock->shouldReceive('getLatestExtensionRelease')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->atLeast()->once();

    $di = container();
    $di['extension_manager'] = $extensionMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffService);

    $service->setDi($di);

    expect(fn (): bool => $service->downloadAndExtract('mod', 'extensionId'))
        ->toThrow(Exception::class, 'Couldn\'t find a valid download URL for the extension.');
});

test('getInstalledMods returns installed modules', function (): void {
    $service = new Service();

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('findInstalledNamesByType')
        ->once()
        ->with(Extension::TYPE_MOD)
        ->andReturn([]);

    $di = new Pimple\Container();
    $di['filesystem'] = new Symfony\Component\Filesystem\Filesystem();
    $di['em'] = extensionBuildEm($extensionRepository);

    $service->setDi($di);
    $result = $service->getInstalledMods();
    expect($result)->toBe([]);
});

test('activateExistingExtension activates existing extension', function (): void {
    $data = [
        'id' => 'extensionId',
        'type' => 'extensionType',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('activate')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('findOneByTypeAndName')
        ->atLeast()
        ->once()
        ->andReturn(null);

    $em = extensionBuildEm($extensionRepository);
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['events_manager'] = $eventMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $result = $serviceMock->activateExistingExtension($data);
    expect($result)->toBeArray();
});

test('activateExistingExtension throws exception on activation failure', function (): void {
    $data = [
        'id' => 'extensionId',
        'type' => 'extensionType',
    ];

    $model = extensionCreateEntity(1);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('activate')
        ->atLeast()
        ->once()
        ->andThrow(new Exception());

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('findOneByTypeAndName')
        ->atLeast()
        ->once()
        ->andReturn($model);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $em = extensionBuildEm($extensionRepository);

    $di = container();
    $di['em'] = $em;
    $di['events_manager'] = $eventMock;

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->activateExistingExtension($data))
        ->toThrow(Exception::class);
});

test('getConfig returns extension config', function (): void {
    $service = new Service();
    $data = [
        'ext' => 'extensionName',
    ];

    $meta = extensionCreateExtensionMetaEntity(1, 'extensionName', 'config', 'encryptedConfig');

    $metaRepo = Mockery::mock(ExtensionMetaRepository::class);
    $metaRepo->shouldReceive('findOneByExtensionAndScope')
        ->atLeast()
        ->once()
        ->andReturn($meta);

    $cryptMock = Mockery::mock(\ClientFence\Crypt::class);
    $cryptMock->shouldReceive('decrypt')->atLeast()->once();

    $em = extensionBuildEm(null, $metaRepo);

    $di = container();
    $di['em'] = $em;
    $di['crypt'] = $cryptMock;
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();

    $service->setDi($di);

    $result = $service->getConfig($data['ext']);
    expect($result)->toBeArray();
});

test('getConfig reads missing settings without writing metadata', function (): void {
    $service = new Service();
    $data = [
        'ext' => 'extensionName',
    ];

    $metaRepo = Mockery::mock(ExtensionMetaRepository::class);
    $metaRepo->shouldReceive('findOneByExtensionAndScope')
        ->atLeast()
        ->once()
        ->andReturn(null);

    $em = extensionBuildEm(null, $metaRepo);
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');

    $di = container();
    $di['em'] = $em;
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();

    $service->setDi($di);
    $result = $service->getConfig($data['ext']);

    expect($result)->toBeArray();
    expect($result)->toBe(['ext' => 'extensionName']);
});

test('setConfig sets extension config', function (): void {
    $data = [
        'ext' => 'extensionName',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('hasManagePermission')
        ->with('extensionName')
        ->atLeast()
        ->once()
        ->andReturn(null);
    $serviceMock->shouldReceive('getConfig')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $toolsMock = Mockery::mock(ClientFence\Tools::class);

    $cryptMock = Mockery::mock(\ClientFence\Crypt::class);
    $cryptMock->shouldReceive('encrypt')
        ->atLeast()
        ->once()
        ->andReturn('encryptedConfig');

    $metaRepo = Mockery::mock(ExtensionMetaRepository::class);
    $metaRepo->shouldReceive('findOneByExtensionAndScope')
        ->atLeast()
        ->once()
        ->andReturn(null);

    $em = extensionBuildEm(null, $metaRepo);
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['tools'] = $toolsMock;
    $di['crypt'] = $cryptMock;
    $di['events_manager'] = $eventMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();

    $serviceMock->setDi($di);
    $result = $serviceMock->setConfig($data);

    expect($result)->toBeTrue();
});

test('setConfig keeps the ClientFence settings a module page saves with their own forms', function (string $ext, array $stored, array $sent, array $expected): void {
    // A page's main form sends its own fields only: the settings its other forms save stay.
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('hasManagePermission')->with($ext)->andReturn(null);
    $serviceMock->shouldReceive('getConfig')->with($ext)->andReturn($stored);

    $saved = null;
    $cryptMock = Mockery::mock(\ClientFence\Crypt::class);
    $cryptMock->shouldReceive('encrypt')->once()->andReturnUsing(function (string $config) use (&$saved): string {
        $saved = json_decode($config, true);

        return 'encryptedConfig';
    });

    $metaRepo = Mockery::mock(ExtensionMetaRepository::class);
    $metaRepo->shouldReceive('findOneByExtensionAndScope')->andReturn(null);
    $em = extensionBuildEm(null, $metaRepo);
    $em->shouldReceive('persist');
    $em->shouldReceive('flush');

    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire');

    $di = container();
    $di['em'] = $em;
    $di['crypt'] = $cryptMock;
    $di['events_manager'] = $eventMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $serviceMock->setDi($di);

    expect($serviceMock->setConfig($sent))->toBeTrue();
    expect($saved)->toBe($expected);
})->with([
    // show_addons is the main form's own: a form that leaves it out turns it off.
    'store settings' => [
        'mod_order',
        ['ext' => 'mod_order', 'show_addons' => '1', 'store_mode' => 'testers', 'store_title' => 'Shop'],
        ['ext' => 'mod_order', 'order_renewal_logic' => 'from_today'],
        ['ext' => 'mod_order', 'order_renewal_logic' => 'from_today', 'store_mode' => 'testers', 'store_title' => 'Shop'],
    ],
    // Forum #181: with the store title's language versions.
    'store title versions' => [
        'mod_order',
        ['ext' => 'mod_order', 'store_title' => 'Shop', 'store_title_de_de' => 'Laden', 'batch_suspend_reason_de_de' => 'Alt'],
        ['ext' => 'mod_order', 'batch_suspend_reason_de_de' => 'Neu'],
        ['ext' => 'mod_order', 'batch_suspend_reason_de_de' => 'Neu', 'store_title' => 'Shop', 'store_title_de_de' => 'Laden'],
    ],
    // The hosting panels' switches (Servicehosting\Panel\Panels::settingKeys()).
    'hosting panels' => [
        'mod_servicehosting',
        ['ext' => 'mod_servicehosting', 'panel_enhance' => '1', 'enhance_global_webmail' => '1', 'other' => 'x'],
        ['ext' => 'mod_servicehosting'],
        ['ext' => 'mod_servicehosting', 'panel_enhance' => '1', 'enhance_global_webmail' => '1'],
    ],
    // Google sign-in (Client\Google::DEFAULTS), saved with its own form on the Client settings page.
    'google sign-in' => [
        'mod_client',
        ['ext' => 'mod_client', 'google_signin' => '1', 'google_client_secret' => 's', 'disable_signup' => '1'],
        ['ext' => 'mod_client', 'disable_signup' => '0'],
        ['ext' => 'mod_client', 'disable_signup' => '0', 'google_signin' => '1', 'google_client_secret' => 's'],
    ],
    // The staff IP address rule, saved by Sign-in security, survives the Staff settings form.
    'staff ip rule' => [
        'mod_staff',
        ['ext' => 'mod_staff', 'check_ip' => 1, 'allowed_ips' => '203.0.113.5', 'public' => ['reset_pw' => '1']],
        ['ext' => 'mod_staff', 'public' => ['reset_pw' => '0']],
        ['ext' => 'mod_staff', 'public' => ['reset_pw' => '0'], 'check_ip' => 1, 'allowed_ips' => '203.0.113.5'],
    ],
]);

test('setConfig keeps the usual country names in English, whatever language staff save them in, and the whole list as none (#222)', function (?string $sent, string $expected): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('hasManagePermission')->andReturn(null);
    $serviceMock->shouldReceive('getConfig')->andReturn([]);
    $saved = null;
    $cryptMock = Mockery::mock(\ClientFence\Crypt::class);
    $cryptMock->shouldReceive('encrypt')->once()->andReturnUsing(function (string $config) use (&$saved): string {
        $saved = json_decode($config, true);

        return 'encryptedConfig';
    });
    $metaRepo = Mockery::mock(ExtensionMetaRepository::class);
    $metaRepo->shouldReceive('findOneByExtensionAndScope')->andReturn(null);
    $em = extensionBuildEm(null, $metaRepo);
    $em->shouldReceive('persist');
    $em->shouldReceive('flush');
    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire');
    $di = container();
    $di['em'] = $em;
    $di['crypt'] = $cryptMock;
    $di['events_manager'] = $eventMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $serviceMock->setDi($di);
    $locale = Locale::getDefault();

    try {
        Locale::setDefault('it_IT');
        $names = Symfony\Component\Intl\Countries::getNames();
        $serviceMock->setConfig(['ext' => 'mod_system', 'countries' => $sent ?? implode("\r\n", array_map(fn (string $code): string => $code . '=' . $names[$code], array_keys($names)))]);
    } finally {
        Locale::setDefault($locale);
    }

    expect($saved['countries'])->toBe($expected);
})->with([
    'a short list' => ["DE=Germania\r\nGB=Gran Bretagna\r\nFR=Francia", "DE=Germany\r\nGB=Gran Bretagna\r\nFR=France"],
    'the whole list' => [null, ''],
]);

test('setConfig reserves mail transport and email layout changes for super administrators', function (bool $isSuperAdministrator, array $stored, array $sentTransport, array $expectedTransport): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('hasManagePermission')->once()->with('mod_email')->andReturnNull();
    $service->shouldReceive('getConfig')->once()->with('mod_email')->andReturn($stored);

    $staffService = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffService->shouldReceive('isSuperAdministrator')->once()->andReturn($isSuperAdministrator);

    $saved = null;
    $crypt = Mockery::mock(ClientFence\Crypt::class);
    $crypt->shouldReceive('encrypt')->once()->andReturnUsing(function (string $config) use (&$saved): string {
        $saved = json_decode($config, true);

        return 'encryptedConfig';
    });

    $metaRepository = Mockery::mock(ExtensionMetaRepository::class);
    $metaRepository->shouldReceive('findOneByExtensionAndScope')->with('mod_email', 'config')->andReturn(new ExtensionMeta());
    $em = extensionBuildEm(null, $metaRepository);
    $em->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $em;
    $di['crypt'] = $crypt;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffService);
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $service->setDi($di);

    $fields = ['ext' => 'mod_email', 'from_name' => 'Updated sender'];
    expect($service->setConfig($fields + $sentTransport))->toBeTrue();
    expect($saved)->toBe($fields + $expectedTransport);
})->with(function (): iterable {
    $storedTransport = [
        'mailer' => 'smtp',
        'custom_dsn' => 'smtp://saved.test',
        'smtp_host' => 'saved.test',
        'smtp_port' => '587',
        'smtp_username' => 'saved-user',
        'smtp_password' => 'saved-password',
        'sendgrid_key' => 'saved-key',
        // The email layout wraps the sign-in link emails (Email\Layout, CF-234).
        'layout_footer' => '<p>Saved footer</p>',
    ];
    $sentTransport = [
        'mailer' => 'custom',
        'custom_dsn' => 'smtp://changed.test',
        'smtp_host' => 'changed.test',
        'smtp_port' => '465',
        'smtp_username' => 'changed-user',
        'smtp_password' => 'changed-password',
        'sendgrid_key' => 'changed-key',
        'layout_footer' => '<img src="https://attacker.test/{{ email_message|e(\'url\') }}">',
    ];

    yield 'staff cannot replace stored transport settings' => [false, $storedTransport, $sentTransport, $storedTransport];
    yield 'staff retain omitted transport settings' => [false, $storedTransport, [], $storedTransport];
    yield 'staff cannot add transport settings' => [false, [], $sentTransport, []];
    yield 'super administrators can change transport settings' => [true, $storedTransport, $sentTransport, $sentTransport];
});

test('hasManagePermission denies access when module does not declare manage_settings', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();

    $staffMock = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffMock->shouldReceive('hasPermission')
        ->with(null, 'support')
        ->atLeast()
        ->once()
        ->andReturn(true);

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn([]);
    $modMock->shouldReceive('cannotRun')->andReturn(null);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('existsActiveByTypeAndName')
        ->atLeast()
        ->once()
        ->andReturn(true);

    $em = extensionBuildEm($extensionRepository);

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffMock);

    $serviceMock->setDi($di);

    $serviceMock->shouldReceive('getSpecificModulePermissions')
        ->with('support')
        ->andReturn([
            'view' => [],
        ]);

    expect(fn () => $serviceMock->hasManagePermission('mod_support'))
        ->toThrow(new ClientFence\InformationException('You do not have permission to perform this action', [], 403));
});

test('hasManagePermission allows access when module declares manage_settings and user has it', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();

    $staffMock = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffMock->shouldReceive('hasPermission')
        ->with(null, 'email')
        ->atLeast()
        ->once()
        ->andReturn(true);
    $staffMock->shouldReceive('hasPermission')
        ->with(null, 'email', 'manage_settings')
        ->atLeast()
        ->once()
        ->andReturn(true);

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn([]);
    $modMock->shouldReceive('cannotRun')->andReturn(null);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('existsActiveByTypeAndName')
        ->atLeast()
        ->once()
        ->andReturn(true);

    $em = extensionBuildEm($extensionRepository);

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffMock);

    $serviceMock->setDi($di);

    $serviceMock->shouldReceive('getSpecificModulePermissions')
        ->with('email')
        ->andReturn([
            'view' => [],
            'manage_settings' => [],
        ]);

    expect(fn () => $serviceMock->hasManagePermission('mod_email'))
        ->not->toThrow(new ClientFence\InformationException('You do not have permission to perform this action', [], 403));
});

test('hasManagePermission denies configuration of inactive modules without the manage_extensions permission', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();

    $staffMock = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffMock->shouldReceive('checkPermissionsAndThrowException')
        ->with('extension', 'manage_extensions')
        ->atLeast()
        ->once()
        ->andThrow(new ClientFence\InformationException('You need the "extension.manage_extensions" permission to perform this action', [], 403));

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('existsActiveByTypeAndName')
        ->atLeast()
        ->once()
        ->andReturn(false);

    $em = extensionBuildEm($extensionRepository);

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffMock);

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->hasManagePermission('mod_support'))
        ->toThrow(new ClientFence\InformationException('You need the "extension.manage_extensions" permission to perform this action', [], 403));
});

test('hasManagePermission allows configuration of inactive modules with the manage_extensions permission', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();

    $staffMock = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffMock->shouldReceive('checkPermissionsAndThrowException')
        ->with('extension', 'manage_extensions')
        ->atLeast()
        ->once();

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('existsActiveByTypeAndName')
        ->atLeast()
        ->once()
        ->andReturn(false);

    $em = extensionBuildEm($extensionRepository);

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffMock);

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->hasManagePermission('mod_support'))
        ->not->toThrow(new ClientFence\InformationException('You need the "extension.manage_extensions" permission to perform this action', [], 403));
});

test('setConfig denies inactive module configuration without touching storage when the manage_extensions permission is missing', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();

    $staffMock = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staffMock->shouldReceive('checkPermissionsAndThrowException')
        ->with('extension', 'manage_extensions')
        ->atLeast()
        ->once()
        ->andThrow(new ClientFence\InformationException('You need the "extension.manage_extensions" permission to perform this action', [], 403));

    $metaRepository = Mockery::mock(ExtensionMetaRepository::class);
    $metaRepository->shouldNotReceive('findOneByExtensionAndScope');

    $modMock = Mockery::mock(ClientFence\Module::class);
    $modMock->shouldReceive('getCoreModules')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $extensionRepository = Mockery::mock(ExtensionRepository::class);
    $extensionRepository->shouldReceive('existsActiveByTypeAndName')
        ->atLeast()
        ->once()
        ->andReturn(false);

    $em = extensionBuildEm($extensionRepository, $metaRepository, ignoreMissing: false);

    $di = container();
    $di['em'] = $em;
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $staffMock);

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->setConfig(['ext' => 'mod_support']))
        ->toThrow(new ClientFence\InformationException('You need the "extension.manage_extensions" permission to perform this action', [], 403));
});

test('hasManagePermission refuses a name that is not an exact extension name', function (string $module): void {
    $service = new ClientFence\Mod\Extension\Service();
    $service->setDi(Tests\Helpers\container());

    expect(fn () => $service->hasManagePermission($module))->toThrow(ClientFence\InformationException::class, 'Unknown extension.');
})->with(['mod_email ', 'mod_email%', 'MOD_EMAIL', "mod_email\t", '']);

test('guest settings ignore inactive modules and normalize active module names', function (string $extension, bool $active): void {
    $service = Mockery::mock(Service::class);
    $service->shouldReceive('getCoreAndActiveModules')->andReturn(['client']);
    if ($active) {
        $service->shouldReceive('getConfig')->once()->with('mod_client')->andReturn(['public' => ['enabled' => true]]);
    } else {
        $service->shouldNotReceive('getConfig');
    }
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Guest());
    $api->setService($service);
    expect($api->settings(['ext' => $extension]))->toBe($active ? ['enabled' => true] : []);
})->with([['MOD_CLIENT', true], ['mod_inactive', false]]);

function extensionVersionedModule(array $manifest, ?object $service = null): Mockery\MockInterface
{
    $mod = Mockery::mock(ClientFence\Module::class);
    $mod->shouldReceive('isCore')->andReturn(false);
    $mod->shouldReceive('getManifest')->andReturn($manifest);
    $mod->shouldReceive('install')->andReturn(true);
    $mod->shouldReceive('hasAdminController')->andReturn(false);
    $mod->shouldReceive('hasSettingsPage')->andReturn(false);
    $mod->shouldReceive('cannotRun')->andReturn(null);
    $mod->shouldReceive('hasService')->andReturn($service !== null);
    if ($service !== null) {
        $mod->shouldReceive('getService')->andReturn($service);
    }

    return $mod;
}

function extensionVersionedService(Mockery\MockInterface $mod): Service
{
    $di = container();
    $di['em'] = extensionBuildEm();
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $mod);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    return $service;
}

test('a module is checked against the ClientFence release and the FOSSBilling base, not the version placeholder', function (array $manifest, ?string $refused): void {
    $service = extensionVersionedService(extensionVersionedModule(['version' => '1.0.0', ...$manifest]));
    $activate = fn (): array => $service->activate(extensionCreateEntity(1, 'mod', 'hello', 'deactivated'));

    if ($refused === null) {
        expect($activate())->toBeArray();
    } else {
        expect($activate)->toThrow(ClientFence\InformationException::class, $refused);
    }
})->with([
    'FOSSBilling extension for 0.6' => [['minimum_fossbilling_version' => '0.6.0'], null],
    'needs a newer FOSSBilling' => [['minimum_fossbilling_version' => '0.9.0'], 'It requires FOSSBilling 0.9.0 or later'],
    'needs this ClientFence' => [['minimum_clientfence_version' => '1.0.0'], null],
    'needs a newer ClientFence' => [['minimum_clientfence_version' => '99.0.0'], 'It requires ClientFence 99.0.0 or later'],
]);

test('a module with newer files runs its upgrade from the installed version, once', function (): void {
    $moduleService = new class {
        public array $from = [];

        public function upgrade(string $from): void
        {
            $this->from[] = $from;
        }
    };
    $service = extensionVersionedService(extensionVersionedModule(['version' => '1.2.0'], $moduleService));
    extensionExpectWidgetRefresh($service->getDi());
    $ext = extensionCreateEntity(1, 'mod', 'hello', 'installed', '1.0.0');

    expect($service->upgradeModule($ext))->toBeTrue()
        ->and($ext->getVersion())->toBe('1.2.0')
        ->and($service->upgradeModule($ext))->toBeFalse()
        ->and($moduleService->from)->toBe(['1.0.0']);
});

test('modules can ship their own payment gateways, registrars and server managers', function (): void {
    $dir = PATH_MODS . '/Zzadaptertest/Payment/Adapter';
    mkdir($dir, 0o755, true);
    touch($dir . '/ZzPay.php');

    try {
        $repository = Mockery::mock(ExtensionRepository::class);
        $repository->shouldReceive('findInstalledNamesByType')->with(Extension::TYPE_MOD)->andReturn(['zzadaptertest'], []);
        $di = container();
        $di['em'] = extensionBuildEm($repository);
        $service = new Service();
        $service->setDi($di);

        expect($service->getModuleAdapterFiles('Payment/Adapter'))->toBe(['ZzPay' => $dir . '/ZzPay.php'])
            ->and($service->getModuleAdapterFiles('Payment/Adapter'))->toBe([]);
    } finally {
        unlink($dir . '/ZzPay.php');
        rmdir($dir);
        rmdir(dirname($dir));
        rmdir(dirname($dir, 2));
    }
});

test('a module stays active while a gateway it ships is still installed', function (array $installed, bool $refused): void {
    $dir = PATH_MODS . '/Zzdeactivatetest/Payment/Adapter';
    mkdir($dir, 0o755, true);
    touch($dir . '/ZzPay.php');

    try {
        $db = Mockery::mock(ClientFence\Database::class);
        $db->shouldReceive('getAll')->with('SELECT gateway AS name FROM pay_gateway')->andReturn($installed);
        $mod = Mockery::mock(ClientFence\Module::class);
        $mod->shouldReceive('getCoreModules')->andReturn([]);
        $di = container();
        $di['em'] = extensionBuildEm();
        $di['db'] = $db;
        $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $mod);
        $service = new Service();
        $service->setDi($di);
        $deactivate = fn (): bool => $service->deactivate(extensionCreateEntity(1, 'mod', 'zzdeactivatetest', 'installed'));

        if ($refused) {
            expect($deactivate)->toThrow(ClientFence\InformationException::class, 'This module provides ZzPay, which is still installed.');
        } else {
            expect($deactivate())->toBeTrue();
        }
    } finally {
        unlink($dir . '/ZzPay.php');
        rmdir($dir);
        rmdir(dirname($dir));
        rmdir(dirname($dir, 2));
    }
})->with([
    'gateway installed' => [[['name' => 'ZzPay'], ['name' => 'Custom']], true],
    'gateway removed' => [[['name' => 'Custom']], false],
]);
