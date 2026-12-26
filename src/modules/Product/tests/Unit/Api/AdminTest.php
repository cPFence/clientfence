<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Product\Api\Admin;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Entity\ProductCategory;
use ClientFence\Mod\Product\Entity\Promo;
use ClientFence\Mod\Product\Service;

use function Tests\Helpers\container;

test('gets dependency injection container', function (): void {
    $api = apiEndpoint(new Admin());
    $di = container();
    $api->setDi($di);
    expect($api->getDi())->toBe($di);
});

test('gets product list', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getPaginatedProducts')->once()->with([], null)->andReturn(['list' => []]);

    $api->setService($serviceMock);
    $api->setDi(container());
    expect($api->get_list([]))->toBeArray();
});

test('gets product pairs', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getPairs')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);
    expect($api->get_pairs([]))->toBeArray();
});

test('gets a product', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new Product();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('toApiArray')->once()->andReturn([]);

    $api->setDi(container());
    $api->setService($serviceMock);
    expect($api->get($data))->toBeArray();
});

test('gets product types', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getTypes')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);
    expect($api->get_types())->toBeArray();
});

test('throws exception when preparing domain product already created', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['title' => 'testTitle', 'type' => 'domain'];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getMainDomainProduct')->atLeast()->once()->andReturn((new Product())->setType('domain'));

    $api->setDi(container());
    $api->setService($serviceMock);

    expect(fn (): int => $api->prepare($data))
        ->toThrow(ClientFence\Exception::class, 'You have already created domain product');
});

test('throws exception when preparing unrecognized product type', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['title' => 'testTitle', 'type' => 'customForTestException'];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getTypes')->atLeast()->once()->andReturn(['license' => 'License', 'domain' => 'Domain']);

    $api->setDi(container());
    $api->setService($serviceMock);

    expect(fn (): int => $api->prepare($data))
        ->toThrow(ClientFence\Exception::class, "Product type {$data['type']} is not registered.");
});

test('prepares a product', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['title' => 'testTitle', 'type' => 'license'];
    $newProductId = 1;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getTypes')->atLeast()->once()->andReturn(['license' => 'License', 'domain' => 'Domain']);
    $serviceMock->shouldReceive('createProduct')->atLeast()->once()->andReturn($newProductId);

    $api->setDi(container());
    $api->setService($serviceMock);

    expect($api->prepare($data))->toBe($newProductId);
});

test('updates a product', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new Product();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('updateProduct')->once()->andReturn(true);

    $api->setDi(container());
    $api->setService($serviceMock);

    expect($api->update($data))->toBeTrue();
});

test('throws exception when updating priority without priority param', function (): void {
    $api = apiEndpoint(new Admin());
    $api->setDi(container());

    expect(fn () => $api->update_priority([]))
        ->toThrow(ClientFence\Exception::class, 'priority params is missing');
});

test('updates priority', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('updatePriority')->atLeast()->once()->andReturn(true);

    $api->setService($serviceMock);
    expect($api->update_priority(['priority' => []]))->toBeTrue();
});

test('updates product config', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new Product();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('updateConfig')->once()->andReturn(true);

    $api->setDi(container());
    $api->setService($serviceMock);

    expect($api->update_config($data))->toBeTrue();
});

test('gets addon pairs', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getAddons')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);
    expect($api->addon_get_pairs([]))->toBeArray();
});

test('creates an addon', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['title' => 'Title4test'];
    $newAddonId = 1;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createAddon')->atLeast()->once()->andReturn($newAddonId);

    $api->setDi(container());
    $api->setService($serviceMock);

    expect($api->addon_create($data))->toBe($newAddonId);
});

test('gets an addon', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];

    $model = new Product();
    $reflection = new ReflectionProperty($model, 'isAddon');
    $reflection->setValue($model, true);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('toApiArray')->once()->andReturn([]);

    $api->setDi(container());
    $api->setService($serviceMock);

    expect($api->addon_get($data))->toBeArray();
});

test('updates an addon', function (): void {
    $data = ['id' => 1];

    $apiMock = apiEndpoint(Mockery::mock(Admin::class . '[update]'));
    $apiMock->shouldReceive('update')->atLeast()->once()->andReturn([]);

    $model = new Product();
    $reflection = new ReflectionProperty($model, 'isAddon');
    $reflection->setValue($model, true);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($model);

    $di = container();
    $di['logger'] = new \ClientFence\Log();

    $apiMock->setService($serviceMock);
    $apiMock->setDi($di);

    expect($apiMock->addon_update($data))->toBeArray();
});

test('deletes an addon, never a main product', function (): void {
    $apiMock = apiEndpoint(Mockery::mock(Admin::class . '[delete]'));
    $apiMock->shouldReceive('delete')->once()->with(['id' => 1])->andReturn(true);

    $addon = (new Product())->setIsAddon(true);
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductById')->with(1)->andReturn($addon);
    $serviceMock->shouldReceive('findProductById')->with(2)->andReturn(new Product());
    $apiMock->setService($serviceMock);

    expect($apiMock->addon_delete(['id' => 1]))->toBeTrue()
        ->and(fn () => $apiMock->addon_delete(['id' => 2]))->toThrow(ClientFence\InformationException::class, 'Addon not found');
});

test('deletes a product', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new Product();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('deleteProduct')->once()->andReturn(true);

    $api->setService($serviceMock);
    $api->setDi(container());

    expect($api->delete($data))->toBeTrue();
});

test('gets category pairs', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getProductCategoryPairs')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);
    expect($api->category_get_pairs([]))->toBeArray();
});

test('updates a category', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new ProductCategory();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductCategoryById')->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('updateCategory')->once()->andReturn(true);

    $api->setService($serviceMock);
    $api->setDi(container());

    expect($api->category_update($data))->toBeTrue();
});

test('a category\'s names and descriptions per language are saved with it and read back for its page', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE product_translation (id INTEGER PRIMARY KEY, kind TEXT, ref_id INTEGER, lang TEXT, title TEXT, description TEXT, headline TEXT, tagline TEXT, features TEXT, created_at TEXT, updated_at TEXT)');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di = container();
    $di['em'] = $em;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductCategoryById')->with(3)->andReturn(Tests\Helpers\createEntity(ProductCategory::class, ['id' => 3]));
    $serviceMock->shouldReceive('updateCategory')->andReturn(true);
    $api = apiEndpoint(new Admin());
    $api->setService($serviceMock);
    $api->setDi($di);

    expect($api->category_update(['id' => 3, 'translations' => ['de_DE' => ['title' => 'Pakete', 'description' => '']]]))->toBeTrue()
        ->and($api->translations_get(['kind' => 'category', 'id' => 3])['translations'])->toBe(['de_DE' => ['title' => 'Pakete', 'description' => null, 'headline' => null, 'tagline' => null, 'features' => null]])
        ->and(fn () => $api->translations_get(['kind' => 'tld', 'id' => 3]))->toThrow(ClientFence\InformationException::class, 'Unknown item.');
});

test('a tax rule\'s names per language are read with Manage tax rules, as its page (forum #172)', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE product_translation (id INTEGER PRIMARY KEY, kind TEXT, ref_id INTEGER, lang TEXT, title TEXT, description TEXT, headline TEXT, tagline TEXT, features TEXT, created_at TEXT, updated_at TEXT)');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $staff = Mockery::mock();
    $staff->shouldReceive('checkPermissionsAndThrowException')->once()->with('invoice', 'manage_tax', null, Mockery::any());
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $staff);
    $api = apiEndpoint(new Admin());
    $api->setDi($di);

    expect($api->translations_get(['kind' => 'tax', 'id' => 3])['translations'])->toBe([]);
});

test('gets a category', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new ProductCategory();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductCategoryById')->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('toProductCategoryApiArray')->once()->andReturn([]);

    // ClientFence: reading a category needs the view permission, as reading a product.
    $di = container();
    $di['mod_service']('staff')->shouldReceive('checkPermissionsAndThrowException')->once()->with('product', 'view', null, Mockery::any());
    $api->setService($serviceMock);
    $api->setDi($di);

    expect($api->category_get($data))->toBeArray();
});

test('creates a category', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['title' => 'test Title'];
    $newCategoryId = 1;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createCategory')->atLeast()->once()->andReturn($newCategoryId);

    $api->setDi(container());
    $api->setService($serviceMock);

    expect($api->category_create($data))->toBe($newCategoryId);
});

test('deletes a category', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new ProductCategory();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findProductCategoryById')->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('removeProductCategory')->once()->andReturn(true);

    $api->setService($serviceMock);
    $api->setDi(container());

    expect($api->category_delete($data))->toBeTrue();
});

test('gets promo list', function (): void {
    $api = apiEndpoint(new Admin());
    $qbMock = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $promo = ['id' => 1];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getPromoSearchQueryBuilder')->atLeast()->once()->andReturn($qbMock);
    $serviceMock->shouldReceive('enrichPromoApiArray')->once()->with($promo)->andReturn(['id' => 1]);

    $pagerMock = Mockery::mock(ClientFence\Pagination::class);
    $pagerMock->shouldReceive('paginateDoctrineQuery')->atLeast()->once()->andReturn(['list' => [$promo]]);

    $di = container();
    $di['pager'] = $pagerMock;

    $api->setService($serviceMock);
    $api->setDi($di);
    expect($api->promo_get_list([]))->toBeArray();
});

test('creates a promo', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'code' => 'test',
        'type' => 'addon',
        'value' => '10',
        'products' => [],
        'periods' => [],
    ];
    $newPromoId = 1;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createPromo')->atLeast()->once()->andReturn($newPromoId);

    $api->setDi(container());
    $api->setService($serviceMock);

    expect($api->promo_create($data))->toBe($newPromoId);
});

test('gets a promo without explicit id delegates to service', function (): void {
    $api = apiEndpoint(new Admin());
    $promo = new Promo();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findPromoById')->atLeast()->once()->andReturn($promo);
    $serviceMock->shouldReceive('toPromoApiArray')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);
    $api->setDi(container());

    expect($api->promo_get([]))->toBeArray();
});

test('gets a promo', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $promo = new Promo();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findPromoById')->atLeast()->once()->with(1)->andReturn($promo);
    $serviceMock->shouldReceive('toPromoApiArray')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);
    $api->setDi(container());

    expect($api->promo_get($data))->toBeArray();
});

test('duplicates a promo', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new Promo();
    $newPromoId = 2;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findPromoById')->atLeast()->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('duplicatePromo')->atLeast()->once()->with($model)->andReturn($newPromoId);

    $api->setDi(container());
    $api->setService($serviceMock);
    expect($api->promo_duplicate($data))->toBe($newPromoId);
});

test('a promotion\'s copy keeps "Also discount add-ons", and deleting it removes the switch (CF-845)', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE product_option_group_product (group_id INTEGER, product_id INTEGER)');
    $db->executeStatement('CREATE TABLE promo_option (promo_id INTEGER PRIMARY KEY, include_options INTEGER NOT NULL DEFAULT 0, include_addons INTEGER NOT NULL DEFAULT 0, updated_at TEXT)');
    $db->insert('promo_option', ['promo_id' => 1, 'include_addons' => 1]);
    $promo = new Promo();
    (new ReflectionProperty($promo, 'id'))->setValue($promo, 1);
    $di = container();
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class, ['getConnection' => $db]);
    $api = apiEndpoint(new Admin());
    $api->setDi($di);
    $api->setService(Mockery::mock(Service::class, ['findPromoById' => $promo, 'duplicatePromo' => 2, 'deletePromo' => true, 'toPromoApiArray' => []]));

    expect($api->promo_get(['id' => 1]))->toBe(['include_options' => false, 'include_addons' => true]);
    $api->promo_duplicate(['id' => 1]);
    $api->promo_delete(['id' => 1]);
    expect($db->fetchAllAssociative('SELECT promo_id, include_options, include_addons FROM promo_option'))->toBe([['promo_id' => 2, 'include_options' => 0, 'include_addons' => 1]]);
});

test('gets promo redemption list', function (): void {
    $api = apiEndpoint(new Admin());
    $qbMock = Mockery::mock(Doctrine\ORM\QueryBuilder::class);

    $repoMock = Mockery::mock(ClientFence\Mod\Product\Repository\PromoRedemptionRepository::class);
    $repoMock->shouldReceive('getSearchQueryBuilder')->atLeast()->once()->andReturn($qbMock);

    $serviceMock = Mockery::mock(Service::class . '[getPromoRedemptionRepository,enrichPromoRedemptionApiArray]');
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->atLeast()->once()->andReturn($repoMock);
    $serviceMock->shouldReceive('enrichPromoRedemptionApiArray')->atLeast()->once()->andReturn([]);

    $pagerMock = Mockery::mock(ClientFence\Pagination::class);
    $pagerMock->shouldReceive('paginateDoctrineQuery')->atLeast()->once()->andReturn(['list' => [[]]]);

    $di = container();
    $di['pager'] = $pagerMock;
    $staffServiceMock = $di['mod_service']('staff');
    foreach ([
        ['product', 'view'],
        ['client', 'view'],
        ['order', 'view'],
        ['invoice', 'view'],
    ] as [$module, $permission]) {
        $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
            ->once()
            ->with($module, $permission, null, Mockery::any())
            ->andReturn(true)
            ->ordered();
    }

    $api->setService($serviceMock);
    $api->setDi($di);

    expect($api->promo_redemption_get_list(['promo_id' => 1]))->toBeArray();
});

test('promo redemption list requires permission to view enriched client data', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->never();

    $di = container();
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('client', 'view', null, Mockery::any())
        ->andThrow(new ClientFence\InformationException('You need the "client.view" permission to perform this action', [], 403));

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->promo_redemption_get_list(['promo_id' => 1]))
        ->toThrow(ClientFence\InformationException::class);
});

test('updates a promo', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new Promo();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findPromoById')->atLeast()->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('updatePromo')->atLeast()->once()->with($model, $data)->andReturn(true);

    $api->setDi(container());
    $api->setService($serviceMock);
    expect($api->promo_update($data))->toBeTrue();
});

test('deletes a promo', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];
    $model = new Promo();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findPromoById')->atLeast()->once()->with(1)->andReturn($model);
    $serviceMock->shouldReceive('deletePromo')->atLeast()->once()->with($model)->andReturn(true);

    $api->setDi(container());
    $api->setService($serviceMock);
    expect($api->promo_delete($data))->toBeTrue();
});

test('product mutations reject missing IDs during API validation', function (string $method, string $message, array $data): void {
    $dispatcher = new ClientFence\Api\Dispatcher();

    expect(fn () => $dispatcher->validateRequiredParams(new Admin(), $method, $data))
        ->toThrow(ClientFence\InformationException::class, $message);
})->with([
    ['update', 'Product ID was not passed'],
    ['update_config', 'Product ID was not passed'],
    ['delete', 'Product ID was not passed'],
    ['addon_delete', 'Addon ID was not passed'],
])->with([
    'omitted' => [[]],
    'null' => [['id' => null]],
    'blank' => [['id' => '   ']],
]);
