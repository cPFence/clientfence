<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;

test('checkout processes cart and returns result array', function (): void {
    $clientApi = apiEndpoint(new ClientFence\Mod\Cart\Api\Client());
    $api = apiEndpoint(new ClientFence\Mod\Cart\Api\Client());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);

    $serviceMock = Mockery::mock(ClientFence\Mod\Cart\Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()
         ->andReturn($cart);

    $checkOutCartResult = [
        'gateway_id' => 1,
        'invoice_hash' => null,
        'order_id' => 1,
        'orders' => 1,
    ];
    $serviceMock
    ->shouldReceive('checkoutCart')
    ->atLeast()->once()
    ->andReturn($checkOutCartResult);

    $clientApi->setService($serviceMock);

    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $clientApi->setIdentity($client);

    $data = [
        'id' => 1,
    ];
    $di = container();

    $clientApi->setDi($di);
    $result = $clientApi->checkout($data);

    expect($result)->toBeArray();
});

test('checkout reports agreement for all orders only with an explicit checkbox and a tick', function (array $data, string $setting, bool $accepted): void {
    $di = container();
    $theme = Mockery::mock(ClientFence\Mod\Theme\Model\Theme::class);
    $themes = Mockery::mock(ClientFence\Mod\Theme\Service::class);
    $themes->allows('getCurrentClientAreaTheme')->andReturn($theme);
    $themes->allows('getThemeSettings')->with($theme)->andReturn(['checkout_tos' => $setting]);
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['theme' => $themes]));

    $service = Mockery::mock(ClientFence\Mod\Cart\Service::class)->makePartial();
    $service->setDi($di);
    $service->allows('getSessionCart')->andReturn(new ClientFence\Mod\Cart\Entity\Cart());
    $service->allows('createFromCart')->andReturn([createEntity(ClientFence\Mod\Order\Entity\Order::class, ['id' => 99]), null, [99, 100]]);
    $service->allows('rm')->andReturnTrue();
    $api = new ClientFence\Mod\Cart\Api\Client();
    $api->setDi($di);
    $api->setService($service);
    $api->setIdentity(createEntity(ClientFence\Mod\Client\Entity\Client::class));
    $api->checkout($data);

    $params = array_column($di['events_manager']->events, 'params', 'event')['onAfterClientOrderCreate'];
    expect($params['orders'])->toBe([99, 100])->and($params['terms_accepted'])->toBe($accepted);
})->with([
    'checked in form' => [['terms' => '1'], 'explicit', true],
    'checked in JSON' => [['terms' => 1], 'explicit', true],
    'unchecked' => [['terms' => 0], 'explicit', false],
    'omitted' => [[], 'explicit', false],
    'implicit' => [['terms' => 1], 'implicit', false],
]);
