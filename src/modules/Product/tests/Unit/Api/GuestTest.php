<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Product\Api\Guest;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Service;

use function Tests\Helpers\container;

test('gets dependency injection container', function (): void {
    $api = apiEndpoint(new Guest());
    $di = container();
    $api->setDi($di);
    $getDi = $api->getDi();
    expect($getDi)->toBe($di);
});

test('gets product with id', function (): void {
    $api = apiEndpoint(new Guest());
    $data = ['id' => 1];

    $model = new Product();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('inCurrency')->andReturnSelf();
    $serviceMock->shouldReceive('findOneActiveById')->atLeast()->once()->andReturn($model);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $di = container();
    $api->setDi($di);
    $api->setService($serviceMock);
    $result = $api->get($data);
    expect($result)->toBeArray();
});

test('gets product with slug', function (): void {
    $api = apiEndpoint(new Guest());
    $data = ['slug' => 'product/1'];

    $model = new Product();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('inCurrency')->andReturnSelf();
    $serviceMock->shouldReceive('findOneActiveBySlug')->atLeast()->once()->andReturn($model);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $di = container();
    $api->setDi($di);
    $api->setService($serviceMock);
    $result = $api->get($data);
    expect($result)->toBeArray();
});

test('throws exception when product not found', function (): void {
    $api = apiEndpoint(new Guest());
    $data = ['slug' => 'product/1'];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('inCurrency')->andReturnSelf();
    $serviceMock->shouldReceive('findOneActiveBySlug')->atLeast()->once()->andReturn(null);

    $di = container();
    $api->setDi($di);
    $api->setService($serviceMock);

    // ClientFence: 404, so the product page answers "not found".
    expect(fn () => $api->get($data))
        ->toThrow(fn (ClientFence\InformationException $e) => expect([$e->getMessage(), $e->getCode()])->toBe(['Product not found', 404]));
});

test('gets paginated product list', function (): void {
    $api = apiEndpoint(new Guest());
    $api->getDi()['request_cache'] = new ArrayObject(['module_manifests' => []]);
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('inCurrency')->andReturnSelf();
    $serviceMock->shouldReceive('getPaginatedProducts')
        ->once()
        ->with(['status' => 'enabled', 'exclude_types' => [], 'show_hidden' => false, 'visible_ids' => null, 'visible_category_ids' => null])
        ->andReturn(['list' => []]);

    $api->setService($serviceMock);
    $result = $api->get_list([]);
    expect($result)->toBeArray();
});

test('gets category list', function (): void {
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('inCurrency')->andReturnSelf();
    $serviceMock->shouldReceive('getPaginatedProductCategories')
        ->once()
        ->with(['status' => 'enabled', 'visible_ids' => null, 'visible_category_ids' => null], null, true)
        ->andReturn(['list' => []]);

    $api->setService($serviceMock);
    $result = $api->category_get_list([]);
    expect($result)->toBeArray();
});

test('gets category pairs', function (): void {
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('inCurrency')->andReturnSelf();
    $serviceMock->shouldReceive('getProductCategoryPairs')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);
    $result = $api->category_get_pairs([]);
    expect($result)->toBeArray();
});

test('the store pairs list only enabled, visible products', function (): void {
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('productsAtLimit')->andReturn([2]);
    $serviceMock->shouldReceive('getPairs')->once()
        ->with(Mockery::on(fn (array $data): bool => $data['status'] === 'enabled' && $data['show_hidden'] === false && $data['active_only'] === true))
        ->andReturn([1 => 'Hosting', 2 => 'Limited']);
    $api->setService($serviceMock);

    expect($api->get_pairs(['status' => 'disabled', 'show_hidden' => true]))->toBe([1 => 'Hosting']);
});
