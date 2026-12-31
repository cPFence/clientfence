<?php

declare(strict_types=1);

/**
 * ClientFence: the Pro Tools menu group (Controller\Admin::fetchNavigation()): a teaser per tool for Super
 * Administrators, left out once the tool's own module is switched on; other staff get only the empty group.
 */

use ClientFence\Mod\Clientfence\Controller\Admin;

function proToolsMenu(bool $superAdmin, array $active = []): array
{
    $services = new class($superAdmin, $active) {
        public function __construct(private bool $superAdmin, private array $active)
        {
        }

        public function isSuperAdministrator(int $id): bool
        {
            return $this->superAdmin;
        }

        public function isExtensionActive(string $type, string $id): bool
        {
            return in_array($id, $this->active, true);
        }
    };
    $di = new Pimple\Container();
    $di['loggedin_admin'] = (object) ['id' => 1];
    $di['mod_service'] = $di->protect(fn (string $name) => $services);
    $di['url'] = Mockery::mock(ClientFence\Url::class);
    $di['url']->shouldReceive('adminLink')->andReturnUsing(fn (string $path, array $params = []): string => '/admin/' . $path . '?' . http_build_query($params));
    $controller = new Admin();
    $controller->setDi($di);

    return $controller->fetchNavigation();
}

test('Super Administrators see a Pro teaser for each tool whose module is not switched on', function (): void {
    $nav = proToolsMenu(true, ['tasks']);

    expect($nav['group'])->toMatchArray(['location' => 'protools', 'label' => 'Pro Tools'])
        ->and(array_column($nav['subpages'], 'uri', 'label'))->toBe([
            'Reminders' => '/admin/clientfence/pro?tool=reminders',
            'Bulk domain editor' => '/admin/clientfence/pro?tool=bulkdomains',
            'Import DNS zones' => '/admin/clientfence/pro?tool=dnsproviders',
        ])
        ->and(array_unique(array_column($nav['subpages'], 'badge')))->toBe(['Pro'])
        ->and(array_unique(array_column($nav['subpages'], 'location')))->toBe(['protools']);
    expect(array_column(proToolsMenu(true)['subpages'], 'label'))->toBe(['To-do tasks', 'Reminders', 'Bulk domain editor', 'Import DNS zones']);
});

test('other staff get no teasers, so the group is left out unless a module adds a page', function (): void {
    $nav = proToolsMenu(false);

    expect($nav['group']['location'])->toBe('protools')
        ->and($nav['subpages'])->toBe([]);
});
