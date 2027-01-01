<?php

declare(strict_types=1);

/**
 * ClientFence: the Pro choices shown greyed out in staff lists (ProChoices::missing()): only for Super Administrators
 * without a saved Pro key, and without the choices a module already brings.
 */

use ClientFence\Mod\Clientfence\Pro;
use ClientFence\Mod\Clientfence\ProChoices;

function proChoices(string $list, bool $superAdmin = true, ?string $key = null, array $adapters = []): array
{
    $services = new class($superAdmin, $adapters) {
        public function __construct(private bool $superAdmin, private array $adapters)
        {
        }

        public function isSuperAdministrator(int $id): bool
        {
            return $this->superAdmin;
        }

        public function getModuleAdapterFiles(string $dir): array
        {
            return $this->adapters[$dir] ?? [];
        }

        public function getTypes(): array
        {
            return ['hosting' => 'Hosting', 'vps' => 'VPS'];
        }

        public function getProviderNames(): array
        {
            return ['cloudflare' => 'Cloudflare', 'bunny' => 'Bunny DNS'];
        }
    };
    $di = new Pimple\Container();
    $di['loggedin_admin'] = (object) ['id' => 1];
    $di['mod_service'] = $di->protect(fn (string $name) => $services);
    $pro = Mockery::mock(Pro::class);
    $pro->shouldReceive('key')->andReturn($key);

    return ProChoices::missing($di, $pro, $list);
}

test('Super Administrators without a Pro key see what Pro adds', function (): void {
    expect(proChoices('panels'))->toBe(ProChoices::PANELS)
        ->and(proChoices('gateways'))->toBe(ProChoices::GATEWAYS)
        ->and(proChoices('registrars'))->toBe(ProChoices::REGISTRARS)
        ->and(proChoices('orders'))->toBe(['stop_cancellation' => 'Stop'])
        ->and(proChoices('unknown'))->toBe([]);
});

test('other staff and a shop with a key see none', function (): void {
    foreach (['panels', 'gateways', 'registrars', 'product_types', 'dns_providers'] as $list) {
        expect(proChoices($list, superAdmin: false))->toBe([])
            ->and(proChoices($list, key: 'saved'))->toBe([]);
    }
});

test('a choice a module already brings is left out', function (): void {
    expect(proChoices('panels', adapters: ['Server/Manager' => ['ISPConfig' => 'file']]))->toBe(array_diff_key(ProChoices::PANELS, ['ISPConfig' => 1]))
        ->and(proChoices('product_types'))->toBe(array_diff_key(ProChoices::PRODUCT_TYPES, ['vps' => 1]))
        ->and(proChoices('dns_providers'))->toBe(['route53' => 'Amazon Route 53']);
});
