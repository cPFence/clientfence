<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Cart\Api\Guest;
use ClientFence\Mod\Cart\Service;
use ClientFence\Mod\Currency\Entity\Currency;
use ClientFence\Mod\Currency\Repository\CurrencyRepository;
use ClientFence\Mod\Currency\Service as CurrencyService;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Entity\Promo;
use ClientFence\Mod\Product\Service as ProductService;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;

function getAllowedRateLimiter(): object
{
    return new class {
        public function consumeOrThrow(string $policy, string $subject, int $tokens = 1): ClientFence\Security\RateLimitResult
        {
            return new ClientFence\Security\RateLimitResult($policy, false, 10, 9);
        }
    };
}

test('get returns array', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn(createEntity(ClientFence\Mod\Cart\Entity\Cart::class));
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $guestApi->setService($serviceMock);

    $result = $guestApi->get();

    expect($result)->toBeArray();
});

test('reset returns true', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn(createEntity(ClientFence\Mod\Cart\Entity\Cart::class));
    $serviceMock->shouldReceive('resetCart')->atLeast()->once()->andReturn(true);

    $guestApi->setService($serviceMock);

    $result = $guestApi->reset();

    expect($result)->toBeTrue();
});

test('setCurrency returns true', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn(createEntity(ClientFence\Mod\Cart\Entity\Cart::class));
    $serviceMock->shouldReceive('changeCartCurrency')->atLeast()->once()->andReturn(true);

    $validatorMock = Mockery::mock(ClientFence\Validate::class)->shouldIgnoreMissing();

    $currencyMock = Mockery::mock(Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->makePartial();
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyMock);

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $di = container();
    $di['validator'] = $validatorMock;
    $di['mod_service'] = $di->protect(fn () => $currencyServiceMock);
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'currency' => 'EUR',
    ];
    $result = $guestApi->set_currency($data);

    expect($result)->toBeTrue();
});

test('setCurrency throws exception when currency is not found', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldNotReceive('getSessionCart');
    $serviceMock->shouldNotReceive('changeCartCurrency');

    $validatorMock = Mockery::mock(ClientFence\Validate::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->makePartial();
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn(null);

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $di = container();
    $di['validator'] = $validatorMock;
    $di['mod_service'] = $di->protect(fn () => $currencyServiceMock);
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'currency' => 'EUR',
    ];

    expect(fn () => $guestApi->set_currency($data))->toThrow(ClientFence\InformationException::class, 'Currency not found');
});

test('getCurrency returns array when currency found', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn($cart);

    $currencyMock = Mockery::mock(Currency::class)->makePartial();
    $currencyMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->makePartial();
    $currencyRepositoryMock->shouldReceive('find')->atLeast()->once()->andReturn($currencyMock);
    $currencyRepositoryMock->shouldNotReceive('findDefault');

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $currencyServiceMock);
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $result = $guestApi->get_currency();

    expect($result)->toBeArray();
});

test('getCurrency returns default currency array when currency not found', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn($cart);

    $currencyMock = Mockery::mock(Currency::class)->makePartial();
    $currencyMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->makePartial();
    $currencyRepositoryMock->shouldReceive('find')->atLeast()->once()->andReturn(null);
    $currencyRepositoryMock->shouldReceive('findDefault')->atLeast()->once()->andReturn($currencyMock);

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $currencyServiceMock);
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $result = $guestApi->get_currency();

    expect($result)->toBeArray();
});

test('applyPromo returns true', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;
    $promo = new Promo();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn($cart);
    $serviceMock->shouldReceive('applyPromo')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('findActivePromoByCode')->atLeast()->once()->andReturn($promo);
    $serviceMock->shouldReceive('promoCanBeApplied')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('isPromoAvailableForClientGroup')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['rate_limiter'] = getAllowedRateLimiter();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'promocode' => 'CODE',
    ];
    $result = $guestApi->apply_promo($data);

    expect($result)->toBeTrue();
});

test('applyPromo throws exception when promo not found', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldNotReceive('getSessionCart');
    $serviceMock->shouldNotReceive('applyPromo');
    $serviceMock->shouldReceive('findActivePromoByCode')->atLeast()->once()->andReturn(null);
    $serviceMock->shouldNotReceive('promoCanBeApplied');
    $serviceMock->shouldNotReceive('isPromoAvailableForClientGroup');

    $di = container();
    $di['rate_limiter'] = getAllowedRateLimiter();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'promocode' => 'CODE',
    ];

    expect(fn () => $guestApi->apply_promo($data))
        ->toThrow(ClientFence\InformationException::class, 'The promo code has expired or does not exist');
});

test('applyPromo throws exception when promo cannot be applied', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;
    $promo = new Promo();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldNotReceive('getSessionCart');
    $serviceMock->shouldNotReceive('applyPromo');
    $serviceMock->shouldReceive('findActivePromoByCode')->atLeast()->once()->andReturn($promo);
    $serviceMock->shouldReceive('isPromoAvailableForClientGroup')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('promoCanBeApplied')->atLeast()->once()->andReturn(false);

    $di = container();
    $di['rate_limiter'] = getAllowedRateLimiter();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'promocode' => 'CODE',
    ];

    expect(fn () => $guestApi->apply_promo($data))
        ->toThrow(ClientFence\InformationException::class, 'The promo code has expired or does not exist');
});

test('applyPromo throws exception when promo cannot be applied for user', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;
    $promo = new Promo();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldNotReceive('getSessionCart');
    $serviceMock->shouldNotReceive('applyPromo');
    $serviceMock->shouldReceive('findActivePromoByCode')->atLeast()->once()->andReturn($promo);
    $serviceMock->shouldReceive('isPromoAvailableForClientGroup')->atLeast()->once()->andReturn(false);

    $di = container();
    $di['rate_limiter'] = getAllowedRateLimiter();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'promocode' => 'CODE',
    ];

    expect(fn () => $guestApi->apply_promo($data))
        ->toThrow(ClientFence\InformationException::class, 'Promo code cannot be applied to your account');
});

test('removePromo returns true', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn($cart);
    $serviceMock->shouldReceive('removePromo')->atLeast()->once()->andReturn(true);

    $guestApi->setService($serviceMock);

    $result = $guestApi->remove_promo();

    expect($result)->toBeTrue();
});

test('removeItem returns true', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn($cart);
    $serviceMock->shouldReceive('removeProduct')->atLeast()->once()->andReturn(true);

    $di = container();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'id' => 1,
    ];

    $result = $guestApi->remove_item($data);

    expect($result)->toBeTrue();
});

test('addItem returns true when multiple is true', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;
    $product = new Product();
    $product->setIsAddon(false);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn($cart);
    $serviceMock->shouldReceive('addItem')->atLeast()->once()->andReturn(true);

    $productServiceMock = Mockery::mock(ProductService::class);
    $productServiceMock->shouldReceive('findOneActiveById')->once()->with(1)->andReturn($product);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $productServiceMock);

    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'id' => 1,
        'multiple' => true,
    ];

    $result = $guestApi->add_item($data);

    expect($result)->toBeTrue();
});

test('addItem returns true when multiple is false', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $cart = createEntity(ClientFence\Mod\Cart\Entity\Cart::class);
    $cart->currency_id = 1;
    $product = new Product();
    $product->setIsAddon(false);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->atLeast()->once()->andReturn($cart);
    $serviceMock->shouldReceive('addItem')->atLeast()->once()->andReturn(true);

    $apiMock = apiEndpoint(Mockery::mock(Guest::class)->makePartial());
    $apiMock->shouldReceive('reset')->atLeast()->once()->andReturn(true);

    $productServiceMock = Mockery::mock(ProductService::class);
    $productServiceMock->shouldReceive('findOneActiveById')->once()->with(1)->andReturn($product);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $productServiceMock);
    $apiMock->setDi($di);

    $apiMock->setService($serviceMock);

    $data = [
        'id' => 1,
        'multiple' => false, // should reset cart before adding
    ];

    $result = $apiMock->add_item($data);

    expect($result)->toBeTrue();
});

test('a new-clients-only code is refused at once for a signed-in client who is not new; a guest keeps it until checkout', function (bool $signedIn, bool $new, bool $applied): void {
    $guestApi = apiEndpoint(new Guest());
    $promo = (new Promo())->setNewClientsOnly(true);
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->allows('findActivePromoByCode')->andReturn($promo);
    $serviceMock->allows('promoCanBeApplied')->andReturn(true);
    $serviceMock->allows('isPromoAvailableForClientGroup')->andReturn(true);
    $serviceMock->allows('getSessionCart')->andReturn(createEntity(ClientFence\Mod\Cart\Entity\Cart::class));
    $serviceMock->shouldReceive('applyPromo')->times($applied ? 1 : 0)->andReturn(true);
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $products = Mockery::mock(ProductService::class);
    $products->allows('isNewClient')->with($client)->andReturn($new);
    $auth = Mockery::mock(ClientFence\Authorization::class);
    $auth->allows('isClientLoggedIn')->andReturn($signedIn);
    $di = container();
    $di['rate_limiter'] = getAllowedRateLimiter();
    $di['auth'] = $auth;
    $di['loggedin_client'] = $client;
    $di['mod_service'] = $di->protect(fn (string $name) => $products);
    $guestApi->setDi($di);
    $guestApi->setService($serviceMock);

    $apply = fn () => $guestApi->apply_promo(['promocode' => 'NEW']);
    $applied ? expect($apply())->toBeTrue() : expect($apply)->toThrow(ClientFence\InformationException::class, 'This promo code is for new clients only.');
})->with([
    'a guest' => [false, false, true],
    'a new client' => [true, true, true],
    'a client who is not new' => [true, false, false],
]);
