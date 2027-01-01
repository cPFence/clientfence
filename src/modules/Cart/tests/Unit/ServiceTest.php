<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Cart\Entity\Cart;
use ClientFence\Mod\Cart\Entity\CartProduct;
use ClientFence\Mod\Cart\Repository\CartProductRepository;
use ClientFence\Mod\Cart\Repository\CartRepository;
use ClientFence\Mod\Cart\Service;
use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Currency\Entity\Currency;
use ClientFence\Mod\Currency\Repository\CurrencyRepository;
use ClientFence\Mod\Currency\Service as CurrencyService;
use ClientFence\Mod\Order\Entity\Order;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Entity\Promo;
use ClientFence\Mod\Product\Entity\PromoRedemption;
use ClientFence\Mod\Product\Service as ProductService;
use Symfony\Component\HttpFoundation\Request;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\extensionServiceWithoutClientfence;

function createProductEntity(?int $id = null, ?string $type = null, ?string $config = null): Product
{
    $product = new Product();
    if ($id !== null) {
        $reflection = new ReflectionProperty($product, 'id');
        $reflection->setValue($product, $id);
    }
    if ($type !== null) {
        $product->setType($type);
    }
    if ($config !== null) {
        $product->setConfig($config);
    }

    return $product;
}

function createPromoEntity(int $id): Promo
{
    $promo = new Promo();
    $reflection = new ReflectionProperty($promo, 'id');
    $reflection->setValue($promo, $id);

    return $promo;
}

function cartServiceCreateLegacyClient(): Model_Client
{
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());

    return $client;
}

function cartServiceResolveFamilyGroupId(Cart $cart, array $item, mixed $token, array &$groupIds, array &$lastByProduct, int &$index): string
{
    $method = new ReflectionMethod(Service::class, 'resolveFamilyGroupId');

    return $method->invokeArgs(new Service(), [$cart, $item, $token, &$groupIds, &$lastByProduct, &$index]);
}

test('gets dependency injection container', function (): void {
    $service = new Service();

    $di = container();
    $db = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();

    $di['db'] = $db;
    $service->setDi($di);
    $result = $service->getDi();
    expect($result)->toEqual($di);
});

test('gets search query', function (): void {
    $service = new Service();
    $result = $service->getSearchQuery([]);
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();
    expect(strpos((string) $result[0], 'SELECT cart.id FROM cart'))->not->toBeFalse();
});

test('getSessionCart returns existing cart', function (): void {
    $service = new Service();

    $session_id = 'rrcpqo7tkjh14d2vmf0car64k7';

    $cart = new Cart();
    $reflection = new ReflectionProperty($cart, 'id');
    $reflection->setValue($cart, 1);
    $cart->setSessionId($session_id);

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('findBySessionId')->atLeast()->once()->with($session_id)->andReturn($cart);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);

    $sessionMock = Mockery::mock(ClientFence\Session::class)->shouldIgnoreMissing();
    $sessionMock->shouldReceive('getId')->atLeast()->once()->andReturn($session_id);

    $di = container();
    $di['em'] = $emMock;
    $di['session'] = $sessionMock;
    $service->setDi($di);

    $result = $service->getSessionCart();

    expect($result)->toBeInstanceOf(Cart::class);
    expect($result->getSessionId())->toEqual($session_id);
});

test('countSessionCartItems counts the products and creates no cart', function (?int $cartId, int $products, int $expected): void {
    $cart = null;
    if ($cartId !== null) {
        $cart = new Cart();
        (new ReflectionProperty($cart, 'id'))->setValue($cart, $cartId);
    }

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('findBySessionId')->once()->with('s1')->andReturn($cart);
    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    if ($cart === null) {
        $cartProductRepo->shouldNotReceive('count');
    } else {
        $cartProductRepo->shouldReceive('count')->once()->with(['cartId' => $cartId])->andReturn($products);
    }
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);
    $em->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');
    $session = Mockery::mock(ClientFence\Session::class);
    $session->shouldReceive('getId')->andReturn('s1');

    $di = container();
    $di['em'] = $em;
    $di['session'] = $session;
    $service = new Service();
    $service->setDi($di);

    expect($service->countSessionCartItems())->toBe($expected);
})->with([
    'no cart' => [null, 0, 0],
    'a cart with two products' => [5, 2, 2],
]);

test('a cart started before signing in follows the client\'s profile currency', function (?string $profileCurrency, int $expected): void {
    $cart = new Cart();
    (new ReflectionProperty($cart, 'id'))->setValue($cart, 1);
    $cart->setSessionId('s1');
    $cart->setCurrencyId(2);
    $usd = new Currency('USD');
    (new ReflectionProperty($usd, 'id'))->setValue($usd, 1);

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('findBySessionId')->with('s1')->andReturn($cart);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);
    $session = Mockery::mock(ClientFence\Session::class);
    $session->shouldReceive('getId')->andReturn('s1');
    $session->shouldReceive('get')->with('client_id')->andReturn(7);
    $currencyRepo = Mockery::mock(CurrencyRepository::class);
    $currencyRepo->shouldReceive('getClientCurrencyCode')->with(7)->andReturn($profileCurrency);
    $currencyRepo->shouldReceive('findOneByCode')->with('USD')->andReturn($usd);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepo);

    $di = container();
    $di['em'] = $em;
    $di['session'] = $session;
    $di['mod_service'] = $di->protect(fn () => $currencyService);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    expect($service->getSessionCart()->getCurrencyId())->toBe($expected);
})->with([
    'profile currency' => ['USD', 1],
    'no profile currency yet: the chosen one stays' => [null, 2],
]);

test('getSessionCart creates a new cart when one does not exist', function (?int $sessionGetWillReturn, string $getCurrencyByClientIdExpects, string $getDefaultExpects): void {
    $service = new Service();

    $currencyModel = Mockery::mock(Currency::class)->shouldIgnoreMissing();
    $currencyId = random_int(0, 1000);
    $currencyModel->shouldReceive('getId')->andReturn($currencyId);

    $session_id = 'rrcpqo7tkjh14d2vmf0car64k7';

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('findBySessionId')->atLeast()->once()->with($session_id)->andReturn(null);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $sessionMock = Mockery::mock(ClientFence\Session::class)->shouldIgnoreMissing();
    $sessionMock->shouldReceive('getId')->atLeast()->once()->andReturn($session_id);
    $sessionMock->shouldReceive('get')->atLeast()->once()->andReturn($sessionGetWillReturn);

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->makePartial();
    if ($sessionGetWillReturn === null) {
        $currencyRepositoryMock->shouldReceive('findDefault')->atLeast()->once()->andReturn($currencyModel);
    } else {
        $currencyRepositoryMock->shouldNotReceive('findDefault');
    }

    // ClientFence: the signed-in client's own currency, read from the repository (no system default for them here).
    if ($getCurrencyByClientIdExpects === 'atLeastOnce') {
        $currencyRepositoryMock->shouldReceive('getClientCurrencyCode')->atLeast()->once()->with(100)->andReturn('USD');
        $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->with('USD')->andReturn($currencyModel);
    } else {
        $currencyRepositoryMock->shouldNotReceive('getClientCurrencyCode');
    }
    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial();
    $currencyServiceMock->shouldNotReceive('getCurrencyByClientId');
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $di = container();
    $di['em'] = $emMock;
    $di['session'] = $sessionMock;
    $di['mod_service'] = $di->protect(fn () => $currencyServiceMock);
    $service->setDi($di);

    $result = $service->getSessionCart();

    expect($result)->toBeInstanceOf(Cart::class);
    expect($result->getSessionId())->toEqual($session_id);
    expect($result->getCurrencyId())->toEqual($currencyId);
})->with([
    [100, 'atLeastOnce', 'never'],
    [null, 'never', 'atLeastOnce'],
]);

test('getSessionCart reloads the existing cart after a concurrent insert wins', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();

    $sessionId = 'rrcpqo7tkjh14d2vmf0car64k7';
    $currency = createEntity(Currency::class, ['id' => 1]);
    $winningCart = createEntity(Cart::class, ['id' => 2, 'session_id' => $sessionId]);

    $initialRepository = Mockery::mock(CartRepository::class);
    $initialRepository->shouldReceive('findBySessionId')->once()->with($sessionId)->andReturn(null);

    $winningRepository = Mockery::mock(CartRepository::class);
    $winningRepository->shouldReceive('findBySessionId')->once()->with($sessionId)->andReturn($winningCart);

    $driverException = new class extends Exception implements Doctrine\DBAL\Driver\Exception {
        public function getSQLState(): ?string
        {
            return '23000';
        }
    };
    $duplicateKeyException = new Doctrine\DBAL\Exception\UniqueConstraintViolationException($driverException, null);

    $initialEntityManager = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $initialEntityManager->shouldReceive('getRepository')->once()->with(Cart::class)->andReturn($initialRepository);
    $initialEntityManager->shouldReceive('persist')->once();
    $initialEntityManager->shouldReceive('flush')->once()->andThrow($duplicateKeyException);

    $winningEntityManager = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $winningEntityManager->shouldReceive('getRepository')->once()->with(Cart::class)->andReturn($winningRepository);

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('findDefault')->once()->andReturn($currency);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $session = Mockery::mock(ClientFence\Session::class);
    $session->shouldReceive('getId')->once()->andReturn($sessionId);
    $session->shouldReceive('get')->once()->with('client_id')->andReturn(null);

    $di = container();
    $di['em'] = $initialEntityManager;
    $di['session'] = $session;
    $di['mod_service'] = $di->protect(fn () => $currencyService);
    $serviceMock->shouldReceive('resetEntityManager')->once()->andReturnUsing(function () use ($di, $winningEntityManager): void {
        unset($di['em']);
        $di['em'] = $winningEntityManager;
    });
    $serviceMock->setDi($di);

    expect($serviceMock->getSessionCart())->toBe($winningCart);
});

test('isStockAvailable returns false when product out of stock', function (): void {
    $product = createProductEntity();
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('isStockAvailable')->once()->with($product, 6)->andReturn(false);

    $di = container();
    $di['mod_service'] = $di->protect(static fn () => $productService);
    $service = new Service();
    $service->setDi($di);
    $result = $service->isStockAvailable($product, 6);
    expect($result)->toBeFalse();
});

test('isStockAvailable returns true when product in stock', function (): void {
    $product = createProductEntity();
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('isStockAvailable')->once()->with($product, 6)->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(static fn () => $productService);
    $service = new Service();
    $service->setDi($di);
    $result = $service->isStockAvailable($product, 6);
    expect($result)->toBeTrue();
});

test('isRecurrentPricing returns true', function (): void {
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('isRecurrentProductPricing')->once()->with(Mockery::type(Product::class))->andReturn(true);

    $productModelMock = createProductEntity();

    $di = container();
    $di['mod_service'] = $di->protect(static fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    $result = $service->isRecurrentPricing($productModelMock);

    expect($result)->toBeTrue();
});

test('isPeriodEnabledForProduct returns false', function (): void {
    $enabled = false;
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('isProductPeriodEnabled')->once()->with(Mockery::type(Product::class), 'monthly')->andReturn($enabled);

    $productModelMock = createProductEntity();

    $di = container();
    $di['mod_service'] = $di->protect(static fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    $result = $service->isPeriodEnabledForProduct($productModelMock, 'monthly');

    expect($result)->toBeBool();
    expect($result)->toEqual($enabled);
});

test('isPeriodEnabledForProduct returns true', function (): void {
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('isProductPeriodEnabled')->once()->with(Mockery::type(Product::class), 'monthly')->andReturn(true);

    $productModelMock = createProductEntity();

    $di = container();
    $di['mod_service'] = $di->protect(static fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    $result = $service->isPeriodEnabledForProduct($productModelMock, 'monthly');

    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('removing a plan keeps the add-on of another line with the same plan', function (): void {
    $cartProduct = new CartProduct();
    $cartProductId = 1;
    $cartId = 10;
    $reflection = new ReflectionProperty($cartProduct, 'id');
    $reflection->setValue($cartProduct, $cartProductId);
    $cartProduct->setProductId(5);
    $cartProduct->setConfig(json_encode([Service::CART_FAMILY_KEY => 'a']));
    $own = createEntity(CartProduct::class, ['id' => 2, 'config' => json_encode(['parent_id' => 5, Service::CART_FAMILY_KEY => 'a'])]);
    $other = createEntity(CartProduct::class, ['id' => 3, 'config' => json_encode(['parent_id' => 5, Service::CART_FAMILY_KEY => 'b'])]);

    $cart = new Cart();
    $cartReflection = new ReflectionProperty($cart, 'id');
    $cartReflection->setValue($cart, $cartId);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findOneByCartAndId')->atLeast()->once()->with($cartId, $cartProductId)->andReturn($cartProduct);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->with($cartId)->andReturn([$cartProduct, $own, $other]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);
    $emMock->shouldReceive('remove')->once()->with($own);
    $emMock->shouldReceive('remove')->once()->with($cartProduct);
    $emMock->shouldNotReceive('remove')->with($other);
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    $result = $service->removeProduct($cart, $cartProductId);
    expect($result)->toBeTrue();
});

test('removeProduct throws exception when cart product not found', function (): void {
    $cart = new Cart();
    $cartReflection = new ReflectionProperty($cart, 'id');
    $cartReflection->setValue($cart, 1);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findOneByCartAndId')->atLeast()->once()->andReturn(null);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    expect(fn (): bool => $service->removeProduct($cart, 1))->toThrow(ClientFence\Exception::class);
});

test('changeCartCurrency returns true', function (): void {
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $cart = new Cart();
    $reflection = new ReflectionProperty($cart, 'id');
    $reflection->setValue($cart, 1);

    $currency = Mockery::mock(Currency::class)->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    $result = $service->changeCartCurrency($cart, $currency);
    expect($result)->toBeTrue();
});

test('resetCart returns true', function (): void {
    $cart = new Cart();
    $cartReflection = new ReflectionProperty($cart, 'id');
    $cartReflection->setValue($cart, 1);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->with(1)->andReturn([new CartProduct(), new CartProduct()]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);
    $emMock->shouldReceive('remove')->atLeast()->once();
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    $result = $service->resetCart($cart);
    expect($result)->toBeTrue();
});

test('removePromo returns true', function (): void {
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $cart = new Cart();
    $reflection = new ReflectionProperty($cart, 'id');
    $reflection->setValue($cart, 1);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    $result = $service->removePromo($cart);
    expect($result)->toBeTrue();
});

test('applyPromo returns true', function (): void {
    $cart = new Cart();
    $cartReflection = new ReflectionProperty($cart, 'id');
    $cartReflection->setValue($cart, 1);
    $cart->setPromoId(1);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->with(1)->andReturn([new CartProduct(), new CartProduct()]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $promo = createPromoEntity(2);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    $result = $service->applyPromo($cart, $promo);
    expect($result)->toBeTrue();
});

test('applyPromo returns true when already applied', function (): void {
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldNotReceive('persist');

    $promo = createPromoEntity(5);

    $cart = new Cart();
    $cartReflection = new ReflectionProperty($cart, 'id');
    $cartReflection->setValue($cart, 1);
    $cart->setPromoId(5);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    $result = $service->applyPromo($cart, $promo);
    expect($result)->toBeTrue();
});

test('applyPromo throws exception when cart is empty', function (): void {
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldNotReceive('persist');

    $promo = createPromoEntity(2);

    $cart = new Cart();
    $cartReflection = new ReflectionProperty($cart, 'id');
    $cartReflection->setValue($cart, 1);
    $cart->setPromoId(1);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->with(1)->andReturn([]);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    expect(fn (): bool => $service->applyPromo($cart, $promo))->toThrow(ClientFence\Exception::class);
});

test('rm returns true', function (): void {
    $cart = new Cart();
    $cartReflection = new ReflectionProperty($cart, 'id');
    $cartReflection->setValue($cart, 1);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->with(1)->andReturn([new CartProduct()]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);
    $emMock->shouldReceive('remove')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);

    $result = $service->rm($cart);
    expect($result)->toBeTrue();
});

test('isClientAbleToUsePromo returns false when client cannot use promo', function (): void {
    $promo = createPromoEntity(1)
        ->setOncePerClient(true);

    $client = createEntity(Client::class);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('canClientUsePromo')->once()->with($client, $promo)->andReturn(false);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $productService);

    $serviceMock = new Service();
    $serviceMock->setDi($di);

    $result = $serviceMock->isClientAbleToUsePromo($client, $promo);
    expect($result)->toBeFalse();
});

test('clientHadUsedPromo returns true', function (): void {
    $promo = createPromoEntity(1);

    $client = createEntity(Client::class);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('clientHasActivePromoApplication')->once()->with($client, $promo)->andReturn(true);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    $reflection = new ReflectionObject($service);
    $method = $reflection->getMethod('clientHadUsedPromo');
    $result = $method->invoke($service, $client, $promo);

    expect($result)->toBeTrue();
});

test('isClientAbleToUsePromo returns true once per client', function (): void {
    $promo = createPromoEntity(1);

    $client = createEntity(Client::class);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('canClientUsePromo')->once()->with($client, $promo)->andReturn(true);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $productService);

    $serviceMock = new Service();
    $serviceMock->setDi($di);

    $result = $serviceMock->isClientAbleToUsePromo($client, $promo);
    expect($result)->toBeTrue();
});

test('isClientAbleToUsePromo returns false when promo cannot be applied', function (): void {
    $promo = createPromoEntity(1);

    $client = createEntity(Client::class);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('canClientUsePromo')->once()->with($client, $promo)->andReturn(false);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $productService);

    $serviceMock = new Service();
    $serviceMock->setDi($di);

    $result = $serviceMock->isClientAbleToUsePromo($client, $promo);
    expect($result)->toBeFalse();
});

test('promoCanBeApplied returns expected result', function (Promo $promo, bool $expectedResult): void {
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('promoCanBeApplied')->once()->with($promo)->andReturn($expectedResult);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    $result = $service->promoCanBeApplied($promo);
    expect($result)->toEqual($expectedResult);
})->with([
    [createPromoEntity(1)->setActive(false), false],
    [createPromoEntity(2)->setActive(true)->setMaxUses(5)->setUsed(5), false],
    [createPromoEntity(3)->setActive(true)->setMaxUses(10)->setUsed(5)->setStartAt(new DateTime('tomorrow')), false],
    [createPromoEntity(4)->setActive(true)->setMaxUses(10)->setUsed(5)->setStartAt(new DateTime('yesterday'))->setEndAt(new DateTime('yesterday')), false],
    [createPromoEntity(5)->setActive(true)->setMaxUses(10)->setUsed(5)->setStartAt(new DateTime('yesterday'))->setEndAt(new DateTime('tomorrow')), true],
]);

test('getCartProducts returns array of cart products', function (): void {
    $cart = new Cart();
    $cartReflection = new ReflectionProperty($cart, 'id');
    $cartReflection->setValue($cart, 1);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->with(1)->andReturn([new CartProduct()]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $di = container();
    $di['em'] = $emMock;
    $service = new Service();
    $service->setDi($di);

    $result = $service->getCartProducts($cart);
    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(CartProduct::class);
});

test('checkoutCart returns the order details and payment setup link for a free order that renews', function (bool $payTabs, string $path): void {
    $cart = createEntity(Cart::class);
    $cart->promo_id = 1;

    $order = createEntity(Order::class, ['id' => 99, 'period' => '1M']);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('createFromCart')->atLeast()->once()->andReturn([$order, null, [99, 100]]);
    $serviceMock->shouldReceive('isClientAbleToUsePromo')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('rm')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('isPromoAvailableForClientGroup')->atLeast()->once()->andReturn(true);

    $promo = new Promo();

    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    // ClientFence core patch (CF-466): a second eligible provider makes the setup link a choice.
    $gateways = Mockery::mock();
    foreach (['PayPalAutoPay' => true, 'PayTabs' => $payTabs] as $code => $freeOrders) {
        $gateway = new Model_PayGateway();
        $dbMock->allows('findOne')->with('PayGateway', Mockery::any(), [$code])->andReturn($gateway);
        $adapter = Mockery::mock('Payment_Adapter_' . $code);
        $adapter->allows('option')->andReturnUsing(fn (string $key): bool => $key !== 'free_orders' || $freeOrders);
        $adapter->allows('savedCard')->andReturnNull();
        $gateways->allows('getPaymentAdapter')->with($gateway)->andReturn($adapter);
    }

    $client = createEntity(Client::class);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findPromoById')->once()->with(1)->andReturn($promo);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['request'] = new Request();
    $di['url'] = new ClientFence\Url();
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['product' => $productService, 'invoice:paygateway' => $gateways]));
    // ClientFence: ID documents off (Client/IdDocuments.php); the fraud check is off in config.php.
    $di['mod_config'] = $di->protect(fn (): array => []);

    $serviceMock->setDi($di);
    $result = $serviceMock->checkoutCart($cart, $client);

    expect($result)->toBeArray();
    expect($result)->toHaveKey('gateway_id');
    expect($result)->toHaveKey('invoice_hash');
    expect($result)->toHaveKey('order_id');
    expect($result)->toHaveKey('orders');
    expect($result['redirect'])->toBe($path . '?next=order%2Fservice%2Fmanage%2F99');
    // ClientFence: the client's checkout event once, and each order's own event (ClientFence\Site).
    $events = array_column($di['events_manager']->events, 'event');
    expect(array_count_values($events)['onAfterClientOrderCreate'] ?? 0)->toBe(1)
        ->and(array_values(array_filter($di['events_manager']->events, static fn (array $e): bool => $e['event'] === 'onAfterOrderCreate')))
        ->toBe([['event' => 'onAfterOrderCreate', 'params' => ['id' => 99, 'client_id' => 0], 'isolated' => true], ['event' => 'onAfterOrderCreate', 'params' => ['id' => 100, 'client_id' => 0], 'isolated' => true]]);
})->with([
    'one provider' => [false, 'payment-methods/paypal-autopay'],
    'two providers' => [true, 'payment-methods'],
]);

test('checkout uses the offered category methods and the final balance to decide whether to take payment', function (int $total, float $credit, array $categoryGateways, string $gatewayCurrency, ?int $gatewayId, ?string $error): void {
    $cart = createEntity(Cart::class, ['id' => 3, 'currency_id' => 2]);
    $client = createEntity(Client::class, ['id' => 9, 'currency' => 'USD']);
    $line = createEntity(CartProduct::class, ['id' => 13]);
    $item = [
        'product_id' => 5, 'form_id' => null, 'title' => 'Example product', 'type' => 'service',
        'unit' => 'service', 'period' => null, 'quantity' => 1, 'price' => $total,
        'discount_price' => 0, 'setup_price' => 0, 'discount_setup' => 0, 'recurring_price' => 0, 'recurring_discount' => 0,
    ];
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('toApiArray')->andReturn(['items' => [$item], 'total' => $total]);
    $service->allows('getCartProducts')->andReturn([$line]);
    $service->allows('cartProductToApiArray')->andReturn($item);
    if ($total > 0) {
        $service->shouldReceive('cartCategoryGateways')->once()->andReturn($categoryGateways);
    } else {
        $service->shouldReceive('cartCategoryGateways')->never();
    }
    $service->allows('isStockAvailable')->andReturn(true);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->allows('find')->with(2)->andReturn(createEntity(Currency::class, ['code' => 'USD', 'conversion_rate' => 1.0]));
    $currency = Mockery::mock(CurrencyService::class);
    $currency->allows('getCurrencyRepository')->andReturn($currencies);
    $products = Mockery::mock(ProductService::class);
    $products->allows('findProductById')->with(5)->andReturn(createEntity(Product::class, ['id' => 5, 'status' => 'enabled', 'type' => 'service', 'setup' => 'manual']));
    $orders = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orders->allows('saveStatusChange');
    $orders->allows('toApiArray')->andReturn(['product_id' => 5, 'total' => $total, 'discount' => 0]);
    $clients = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clients->allows('isClientTaxable')->andReturn(false);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 456;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $invoices = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoices->allows('prepareInvoice')->andReturnUsing(function (Model_Client $client, array $data) use ($invoice): Model_Invoice {
        $invoice->gateway_id = $data['gateway_id'];

        return $invoice;
    });
    $invoices->allows('getFreeCredit')->andReturn($credit);
    $invoices->allows('getBalanceDue')->with($invoice)->andReturn(20.0);
    $invoices->shouldReceive('approveInvoice')->times($credit > 0 ? 1 : 0)->andReturnUsing(function (Model_Invoice $model): bool {
        $model->status = Model_Invoice::STATUS_PAID;

        return true;
    });
    // CF-430: the payment from credit's event and tasks run once, after the checkout's transaction.
    $invoices->shouldReceive('firePaymentReceivedEvent')->times($credit > 0 ? 1 : 0)->with($invoice);
    $invoices->shouldReceive('executeInvoiceItemTasks')->times($credit > 0 ? 1 : 0)->with($invoice);
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->id = 8;
    $gateway->gateway = 'Stripe';
    $gateway->allow_single = true;
    $gateway->accepted_currencies = json_encode([$gatewayCurrency]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('wrapInTransaction')->andReturnUsing(fn (Closure $work) => $work());
    $em->allows('persist')->andReturnUsing(function (Order $order): void {
        (new ReflectionProperty($order, 'id'))->setValue($order, 99);
    });
    $em->allows('flush');
    $di = container();
    $di['db']->allows('find')->with('PayGateway', 'enabled = 1 ORDER BY position, id')->andReturn([$gateway]);
    $di['db']->allows('getExistingModelById')->andReturn(cartServiceCreateLegacyClient());
    $di['em'] = $em;
    $gatewayService = new ClientFence\Mod\Invoice\ServicePayGateway();
    $gatewayService->setDi($di);
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => match ($name) {
        'currency' => $currency,
        'Invoice' => $sub === 'PayGateway' ? $gatewayService : $invoices,
        'client' => $clients,
        'order', 'Order' => $orders,
        'Product' => $products,
        'extension' => extensionServiceWithoutClientfence(),
    });
    $service->setDi($di);

    if ($error !== null) {
        expect(fn () => $service->createFromCart($client, $gatewayId, $cart))
            ->toThrow(ClientFence\InformationException::class, $error);
    } else {
        $result = $service->createFromCart($client, $gatewayId, $cart);
        expect($result[1])->toBe($total > 0 ? $invoice : null)
            ->and($result[1]?->gateway_id)->toBeNull();
    }
    // Module tests are outside the Mockery integration of tests/Unit, so the call counts are checked here.
    $service->mockery_verify();
    $invoices->mockery_verify();
})->with([
    'paid cart with no shared category payment method' => [100, 0.0, [], 'USD', null, 'These products cannot be paid with the same payment method. Please order them separately.'],
    'no category method offered in the cart currency' => [100, 0.0, [8], 'EUR', null, 'These products cannot be paid with the same payment method. Please order them separately.'],
    'credit covers the final invoice balance despite a submitted gateway' => [100, 20.0, [8], 'EUR', 8, null],
    'free cart without a gateway' => [0, 0.0, [], 'EUR', null, null],
    'forged gateway still refused on a free cart' => [0, 0.0, [], 'EUR', 99999999, 'Payment method not found'],
]);

test('bundled add-ons use the main cart product category', function (array $main, array $config): void {
    $addon = createEntity(Product::class, ['id' => 2, 'is_addon' => true]);
    $products = Mockery::mock(ProductService::class);
    $products->allows('findProductById')->with(2)->andReturn($addon);
    $db = Mockery::mock(Doctrine\DBAL\Connection::class);
    $db->shouldReceive('fetchFirstColumn')->with(Mockery::type('string'), [[1]], Mockery::type('array'))->once()->andReturn(['[8]']);
    $di = container();
    $di['dbal'] = $db;
    $di['mod_service'] = $di->protect(fn () => $products);
    $service = new Service();
    $service->setDi($di);

    expect($service->cartCategoryGateways(new Cart(), [
        ['product_id' => 1] + $main,
        ['product_id' => 2] + $config,
    ]))->toBe([8]);
})->with([
    'family token' => [[Service::CART_FAMILY_KEY => 'family'], [Service::CART_FAMILY_KEY => 'family']],
    'legacy parent product' => [[], ['parent_id' => 1]],
]);

test('checkoutCart throws exception when client is not able to use promo', function (): void {
    $cart = createEntity(Cart::class);
    $cart->promo_id = 1;

    $order = createEntity(Order::class);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isClientAbleToUsePromo')->atLeast()->once()->andReturn(false);

    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $promo = new Promo();
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findPromoById')->once()->with(1)->andReturn($promo);

    $client = createEntity(Client::class);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $productService);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->checkoutCart($cart, $client))->toThrow(ClientFence\Exception::class);
});

test('usePromo returns null', function (): void {
    $promo = createPromoEntity(1);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('usePromo')->once()->with($promo);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    $result = $service->usePromo($promo);

    expect($result)->toBeNull();
});

test('createFromCart uses database transaction', function (): void {
    $cart = createEntity(Cart::class);
    $cart->currency_id = 2;

    $client = createEntity(Client::class);
    $client->currency = 'USD';

    $currency = Mockery::mock(Currency::class)->makePartial();
    $currency->shouldReceive('getCode')->once()->andReturn('USD');

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->with(2)->andReturn($currency);
    $currencyRepository->shouldNotReceive('findDefault');

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);

    $order = new Order();
    $orderIdReflection = new ReflectionProperty($order, 'id');
    $orderIdReflection->setValue($order, 99);

    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn(cartServiceCreateLegacyClient());

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('wrapInTransaction')->once()->with(Mockery::type(Closure::class))->andReturn([$order, null, [99]]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->once()->andReturn($cart);
    $serviceMock->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn([
        'items' => [['id' => 1]],
        'total' => 0,
    ]);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($currencyService, $clientService) {
        if ($serviceName === 'currency') {
            return $currencyService;
        }
        if ($serviceName === 'client') {
            return $clientService;
        }
    });

    $serviceMock->setDi($di);
    $result = $serviceMock->createFromCart($client);

    expect($result)->toBe([$order, null, [99]]);
});

test('createFromCart refuses an item added only to price it (CF-427)', function (): void {
    $cart = createEntity(Cart::class);
    $client = createEntity(Client::class);
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn([
        'items' => [['id' => 1, Service::CART_QUOTE_KEY => true]],
        'total' => 0,
    ]);
    $di = container();
    $di['mod_service'] = $di->protect(fn () => throw new RuntimeException('No service is reached'));
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->createFromCart($client, null, $cart))
        ->toThrow(ClientFence\InformationException::class, 'Answer the order questions on the product page');
});

test('createFromCart with promo entity uses product promo service', function (float $discount, int $uses): void {
    $cart = createEntity(Cart::class);
    $cart->id = 3;
    $cart->currency_id = 2;
    $cart->promo_id = 7;

    $client = createEntity(Client::class);
    $client->id = 9;
    $client->currency = 'USD';

    $currency = Mockery::mock(Currency::class)->makePartial();
    $currency->shouldReceive('getCode')->once()->andReturn('USD');
    $currency->shouldReceive('getConversionRate')->atLeast()->once()->andReturn(1.0);

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->with(2)->andReturn($currency);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);

    $promo = new Promo();
    $promo->setCode('PROMO');
    $promoIdReflection = new ReflectionProperty($promo, 'id');
    $promoIdReflection->setValue($promo, 7);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findPromoById')->once()->with(7)->andReturn($promo);
    $productService->shouldReceive('clientHasActivePromoApplicationForUpdate')->once()->with($client, $promo)->andReturn(false);
    // A line the promo does not discount uses none of its uses.
    $productService->shouldReceive('reservePromoForOrder')->times($uses)->with($promo, Mockery::type(Order::class), false);
    $productService->shouldReceive('createCheckoutPromoRedemptions')->once()->with(
        $promo,
        $client,
        Mockery::on(fn (array $orders): bool => count($orders) === $uses),
        null,
        PromoRedemption::STATUS_COMMITTED
    );

    $product = new Product();
    $productIdReflection = new ReflectionProperty($product, 'id');
    $productIdReflection->setValue($product, 5);
    $product->setStatus('enabled');
    $product->setType('service');
    $product->setSetup('manual');

    $cartProduct = createEntity(CartProduct::class);
    $cartProduct->id = 13;

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class)->makePartial();
    $orderService->shouldReceive('saveStatusChange')->once()->with(Mockery::type(Order::class), 'Order Created');
    $orderService->shouldReceive('toApiArray')->once()->with(Mockery::type(Order::class), false, $client)->andReturn([
        'product_id' => 5,
        'total' => 0,
        'discount' => 0,
    ]);

    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn(cartServiceCreateLegacyClient());

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('wrapInTransaction')->once()->with(Mockery::type(Closure::class))->andReturnUsing(fn (Closure $callback) => $callback());
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->once()->andReturn($cart);
    $serviceMock->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn([
        'items' => [['id' => 1]],
        'total' => 0,
    ]);
    $serviceMock->shouldReceive('getCartProducts')->once()->with($cart)->andReturn([$cartProduct]);
    $serviceMock->shouldReceive('cartProductToApiArray')->once()->with($cartProduct, Mockery::any(), null, 'USD')->andReturn([
        'product_id' => 5,
        'form_id' => null,
        'title' => 'Example product',
        'type' => 'service',
        'unit' => 'service',
        'period' => '1M',
        'quantity' => 1,
        'price' => 0,
        'discount_price' => 0,
        'setup_price' => 0,
        'discount_setup' => 0,
        'discount' => $discount,
        'promo_line' => true, // a line the typed code discounts (CF-146)
        'notes' => null,
    ]);
    $serviceMock->shouldReceive('isStockAvailable')->once()->with($product, 1)->andReturn(true);

    $productService->shouldReceive('findProductById')->twice()->with(5)->andReturn($product);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn ($serviceName, $sub = '') => match ($serviceName) {
        'currency' => $currencyService,
        'client' => $clientService,
        'Product' => $productService,
        'order', 'Order' => $orderService,
        'extension' => extensionServiceWithoutClientfence(),
        default => null,
    });

    $serviceMock->setDi($di);
    $result = $serviceMock->createFromCart($client);

    expect($result[0])->toBeInstanceOf(Order::class);
    expect($result[1])->toBeNull();
    expect($result[2])->toBeArray();
    expect(count($result[2]))->toBe(1);
})->with([
    'a discounted line' => [1.0, 1],
    'a line the promo does not discount' => [0.0, 0],
]);

test('a product and its add-ons take one use of the promotion at checkout, separate products one each (CF-845)', function (array $lines, array $shares, int $uses): void {
    $cart = createEntity(Cart::class, ['id' => 3, 'currency_id' => 2, 'promo_id' => 7]);
    $client = createEntity(Client::class, ['id' => 9, 'currency' => 'USD']);
    $currency = Mockery::mock(Currency::class, ['getCode' => 'USD', 'getConversionRate' => 1.0]);
    $currencyService = Mockery::mock(CurrencyService::class, ['getCurrencyRepository' => Mockery::mock(CurrencyRepository::class, ['find' => $currency])]);
    $promo = new Promo();
    (new ReflectionProperty($promo, 'id'))->setValue($promo, 7);

    $productService = Mockery::mock(ProductService::class, ['findPromoById' => $promo, 'clientHasActivePromoApplicationForUpdate' => false]);
    $productService->allows('findProductById')->andReturnUsing(static function (int $id): Product {
        $product = (new Product())->setStatus('enabled')->setType('custom')->setSetup('manual')->setIsAddon($id >= 20);
        (new ReflectionProperty($product, 'id'))->setValue($product, $id);

        return $product;
    });
    $seen = [];
    $productService->allows('reservePromoForOrder')->andReturnUsing(static function (Promo $promo, Order $order, bool $sharesUse) use (&$seen): void {
        $seen[] = $sharesUse;
    });
    // Stops the checkout after the uses are taken: what it has to give back is what it took.
    $productService->allows('createCheckoutPromoRedemptions')->andThrow(new RuntimeException('stop'));
    $productService->expects('compensateCheckoutPromoFailure')->with($promo, Mockery::on(static fn (array $ids): bool => count($ids) === count($shares)), $uses);

    $db = Mockery::mock(ClientFence\Database::class)->shouldIgnoreMissing();
    $db->allows('getExistingModelById')->andReturn(cartServiceCreateLegacyClient());
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class, ['persist' => null, 'flush' => null]);
    $em->allows('wrapInTransaction')->andReturnUsing(fn (Closure $callback) => $callback());
    $items = [];
    foreach ($lines as $i => [$productId, $family, $discount, $type]) {
        $items[$i] = createEntity(CartProduct::class, ['id' => $i + 1]);
    }
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows(['getSessionCart' => $cart, 'toApiArray' => ['items' => [['id' => 1]], 'total' => 0], 'getCartProducts' => $items, 'isStockAvailable' => true]);
    $service->allows('cartProductToApiArray')->andReturnUsing(static function (CartProduct $line) use ($lines, $items): array {
        [$productId, $family, $discount, $type] = $lines[array_search($line, $items, true)];

        return ['product_id' => $productId, 'form_id' => null, 'title' => 'Line', 'type' => $type, 'unit' => 'service', 'period' => '1M', 'quantity' => 1, 'price' => 0, 'discount_price' => 0,
            'setup_price' => 0, 'discount_setup' => 0, 'discount' => $discount, 'promo_line' => true, 'notes' => null, 'recurring_price' => 0, 'recurring_discount' => 0, Service::CART_FAMILY_KEY => $family];
    });
    $di = container();
    $di['db'] = $db;
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name) => match (strtolower($name)) {
        'currency' => $currencyService,
        'client' => Mockery::mock(ClientFence\Mod\Client\Service::class, ['isClientTaxable' => false]),
        'product' => $productService,
        'order' => Mockery::mock(ClientFence\Mod\Order\Service::class, ['saveStatusChange' => null]),
        'extension' => extensionServiceWithoutClientfence(),
        default => null,
    });
    $service->setDi($di);

    expect(fn () => $service->createFromCart($client))->toThrow(RuntimeException::class, 'stop')
        ->and($seen)->toBe($shares);
})->with([
    'product and two add-ons' => [[[5, 'a', 1.0, 'custom'], [20, 'a', 1.0, 'custom'], [21, 'a', 1.0, 'custom']], [false, true, true], 1],
    'two products, one with an add-on' => [[[5, 'a', 1.0, 'custom'], [20, 'a', 1.0, 'custom'], [5, 'b', 1.0, 'custom']], [false, true, false], 2],
    'only the add-ons are discounted' => [[[5, 'a', 0.0, 'custom'], [20, 'a', 1.0, 'custom'], [21, 'a', 1.0, 'custom']], [false, true], 1],
    'a domain ordered with its hosting is a use of its own' => [[[5, 'a', 1.0, 'custom'], [6, 'a', 1.0, 'domain'], [20, 'a', 1.0, 'custom']], [false, false, true], 2],
]);

test('createFromCart aborts inside the transaction when the once-per-client guard trips', function (): void {
    $cart = createEntity(Cart::class);
    $cart->id = 3;
    $cart->currency_id = 2;
    $cart->promo_id = 7;

    $client = createEntity(Client::class);
    $client->id = 9;
    $client->currency = 'USD';

    $currency = Mockery::mock(Currency::class)->makePartial();
    $currency->shouldReceive('getCode')->once()->andReturn('USD');

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->with(2)->andReturn($currency);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);

    $promo = new Promo();
    $promo->setCode('PROMO');
    $promoIdReflection = new ReflectionProperty($promo, 'id');
    $promoIdReflection->setValue($promo, 7);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findPromoById')->once()->with(7)->andReturn($promo);
    // A concurrent checkout committed first: the in-transaction guard sees it.
    $productService->shouldReceive('clientHasActivePromoApplicationForUpdate')->once()->with($client, $promo)->andReturn(true);
    $productService->shouldNotReceive('reservePromoForOrder');
    $productService->shouldNotReceive('createCheckoutPromoRedemptions');

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('wrapInTransaction')->once()->with(Mockery::type(Closure::class))->andReturnUsing(fn (Closure $callback) => $callback());

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->once()->andReturn($cart);
    $serviceMock->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn([
        'items' => [['id' => 1]],
        'total' => 0,
    ]);
    // The guard runs first inside the transaction: no order is ever created.
    $serviceMock->shouldNotReceive('getCartProducts');

    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn(cartServiceCreateLegacyClient());

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn ($serviceName, $sub = '') => match ($serviceName) {
        'currency' => $currencyService,
        'client' => $clientService,
        'Product' => $productService,
        default => null,
    });

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->createFromCart($client))
        ->toThrow(ClientFence\InformationException::class, 'You have already used this promo code. Please remove the promo code and checkout again.');
});

test('createFromCart normalizes legacy invoice id before setting it on the order', function (): void {
    // Regression test for https://github.com/FOSSBilling/FOSSBilling/issues/4191:
    // RedBeanPHP returns Model_Invoice::id as a numeric string, but the Doctrine
    // Order entity's setUnpaidInvoiceId() is strictly typed ?int. Without the cast,
    // this test would fail with a TypeError instead of an assertion failure.
    $cart = createEntity(Cart::class);
    $cart->id = 3;
    $cart->currency_id = 2;

    $client = createEntity(Client::class);
    $client->id = 9;
    $client->currency = 'USD';

    $currency = Mockery::mock(Currency::class)->makePartial();
    $currency->shouldReceive('getCode')->once()->andReturn('USD');
    $currency->shouldReceive('getConversionRate')->atLeast()->once()->andReturn(1.0);

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->with(2)->andReturn($currency);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);

    $product = new Product();
    $productIdReflection = new ReflectionProperty($product, 'id');
    $productIdReflection->setValue($product, 5);
    $product->setStatus('enabled');
    $product->setType('service');
    $product->setSetup('manual');

    $cartProduct = createEntity(CartProduct::class);
    $cartProduct->id = 13;

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->twice()->with(5)->andReturn($product);

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class)->makePartial();
    $orderService->shouldReceive('saveStatusChange')->once()->with(Mockery::type(Order::class), 'Order Created');
    $orderService->shouldReceive('toApiArray')->once()->with(Mockery::type(Order::class), false, $client)->andReturn([
        'product_id' => 5,
        'total' => 100,
        'discount' => 0,
    ]);

    // Simulate a legacy RedBeanPHP-backed invoice whose id comes back as a numeric string.
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = '456';
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $invoiceService = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceService->shouldReceive('prepareInvoice')->once()->andReturn($invoiceModel);
    // The credit check belongs to tryPayWithCredits(): the cart total (default currency) is not compared with the balance.
    $invoiceService->shouldReceive('approveInvoice')->once()->with($invoiceModel, Mockery::on(fn (array $data): bool => $data['use_credits'] === true), true)->andReturn(true);


    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn(cartServiceCreateLegacyClient());

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('wrapInTransaction')->once()->with(Mockery::type(Closure::class))->andReturnUsing(fn (Closure $callback) => $callback());
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->once()->andReturn($cart);
    $serviceMock->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn([
        'items' => [['id' => 1]],
        'total' => 100,
    ]);
    $serviceMock->shouldReceive('getCartProducts')->once()->with($cart)->andReturn([$cartProduct]);
    $serviceMock->shouldReceive('cartProductToApiArray')->once()->with($cartProduct, Mockery::any(), null, 'USD')->andReturn([
        'product_id' => 5,
        'form_id' => null,
        'title' => 'Example product',
        'type' => 'service',
        'unit' => 'service',
        'period' => '1M',
        'quantity' => 1,
        'price' => 100,
        'discount_price' => 0,
        'setup_price' => 0,
        'discount_setup' => 0,
        'notes' => null,
    ]);
    $serviceMock->shouldReceive('isStockAvailable')->once()->with($product, 1)->andReturn(true);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn ($serviceName, $sub = '') => match (true) {
        $serviceName === 'currency' => $currencyService,
        $serviceName === 'client' => $clientService,
        $serviceName === 'Product' => $productService,
        $serviceName === 'order' || $serviceName === 'Order' => $orderService,
        $serviceName === 'Invoice' => $invoiceService,
        $serviceName === 'extension' => extensionServiceWithoutClientfence(),
        default => null,
    });

    $serviceMock->setDi($di);
    $result = $serviceMock->createFromCart($client);

    expect($result[1])->toBe($invoiceModel);
    expect($result[0])->toBeInstanceOf(Order::class);
    expect($result[0]->getUnpaidInvoiceId())->toBe(456);
});

test('createFromCart leaves a held order\'s invoice a draft, sets nothing up and records the hold', function (): void {
    // ClientFence: Order/Holds.php; the client cannot pay the draft and no credit is taken until staff approve.
    $cart = createEntity(Cart::class);
    $cart->id = 3;
    $cart->currency_id = 2;

    $client = createEntity(Client::class);
    $client->id = 9;
    $client->currency = 'USD';

    $currency = Mockery::mock(Currency::class)->makePartial();
    $currency->shouldReceive('getCode')->once()->andReturn('USD');
    $currency->shouldReceive('getConversionRate')->atLeast()->once()->andReturn(1.0);

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->with(2)->andReturn($currency);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);

    $product = new Product();
    $productIdReflection = new ReflectionProperty($product, 'id');
    $productIdReflection->setValue($product, 5);
    $product->setStatus('enabled');
    $product->setType('service');
    $product->setSetup('manual');

    $cartProduct = createEntity(CartProduct::class);
    $cartProduct->id = 13;

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->once()->with(5)->andReturn($product);

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class)->makePartial();
    $orderService->shouldReceive('saveStatusChange')->once()->with(Mockery::type(Order::class), 'Order Created');
    $orderService->shouldReceive('toApiArray')->never();
    $orderService->shouldReceive('activateOrder')->never();

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->id = '456';
    $invoiceModel->status = Model_Invoice::STATUS_UNPAID;

    $invoiceService = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceService->shouldReceive('prepareInvoice')->once()->andReturn($invoiceModel);
    $invoiceService->shouldReceive('approveInvoice')->never();


    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn(cartServiceCreateLegacyClient());

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('wrapInTransaction')->once()->with(Mockery::type(Closure::class))->andReturnUsing(fn (Closure $callback) => $callback());
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('insert')->once()->with('client_order_hold', Mockery::on(fn (array $row): bool => $row['client_id'] === 9 && $row['invoice_id'] === 456
        && $row['reason'] === 'network' && $row['note'] === 'HETZNER-AS (AS24940)' && $row['status'] === 'held'));
    $emMock->shouldReceive('getConnection')->andReturn($connection);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->once()->andReturn($cart);
    $serviceMock->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn([
        'items' => [['id' => 1]],
        'total' => 100,
    ]);
    $serviceMock->shouldReceive('getCartProducts')->once()->with($cart)->andReturn([$cartProduct]);
    $serviceMock->shouldReceive('cartProductToApiArray')->once()->with($cartProduct, Mockery::any(), null, 'USD')->andReturn([
        'product_id' => 5,
        'form_id' => null,
        'title' => 'Example product',
        'type' => 'service',
        'unit' => 'service',
        'period' => '1M',
        'quantity' => 1,
        'price' => 100,
        'discount_price' => 0,
        'setup_price' => 0,
        'discount_setup' => 0,
        'notes' => null,
    ]);
    $serviceMock->shouldReceive('isStockAvailable')->once()->with($product, 1)->andReturn(true);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn ($serviceName, $sub = '') => match (true) {
        $serviceName === 'currency' => $currencyService,
        $serviceName === 'client' => $clientService,
        $serviceName === 'Product' => $productService,
        $serviceName === 'order' || $serviceName === 'Order' => $orderService,
        $serviceName === 'Invoice' => $invoiceService,
        $serviceName === 'extension' => extensionServiceWithoutClientfence(),
        default => null,
    });

    $serviceMock->setDi($di);
    $result = $serviceMock->createFromCart($client, null, null, null, ['reason' => 'network', 'note' => 'HETZNER-AS (AS24940)']);

    expect($result[1])->toBe($invoiceModel)
        ->and($result[0]->getUnpaidInvoiceId())->toBeNull();
});

test('createFromCart links the setup fee invoice line to its order', function (?string $locale, string $title): void {
    $cart = createEntity(Cart::class, ['id' => 3, 'currency_id' => 2]);
    $client = createEntity(Client::class, ['id' => 9, 'currency' => 'USD']);
    $currency = createEntity(Currency::class, ['code' => 'USD', 'conversion_rate' => 1.0]);
    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->with(2)->andReturn($currency);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);
    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);
    $product = createEntity(Product::class, ['id' => 5, 'status' => 'enabled', 'type' => 'service', 'setup' => 'manual']);
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->twice()->with(5)->andReturn($product);
    $cartProduct = createEntity(CartProduct::class, ['id' => 13]);
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('saveStatusChange')->once();
    $orderService->shouldReceive('toApiArray')->once()->andReturn(['product_id' => 5, 'total' => 10, 'discount' => 0]);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 456;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $invoiceService = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceService->shouldReceive('prepareInvoice')->once()->with(Mockery::type(Model_Client::class), Mockery::on(
        fn (array $data): bool => $data['items'][1]['price'] === 10.0 && ($data['items'][1]['rel_id'] ?? null) === 99
            // CF-863: a staff order's setup line is in the client's language, not in the staff area's.
            && $data['items'][1]['title'] === $title
    ))->andReturn($invoice);
    $invoiceService->shouldReceive('approveInvoice')->once()->andReturn(true);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (Closure $work) => $work());
    $em->shouldReceive('persist')->with(Mockery::type(Order::class))->andReturnUsing(function (Order $order): void {
        (new ReflectionProperty($order, 'id'))->setValue($order, 99);
    });
    $em->shouldReceive('flush');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getSessionCart')->once()->andReturn($cart);
    $service->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn(['items' => [['id' => 13]], 'total' => 10]);
    $service->shouldReceive('getCartProducts')->once()->with($cart)->andReturn([$cartProduct]);
    $service->shouldReceive('cartProductToApiArray')->once()->andReturn([
        'product_id' => 5, 'form_id' => null, 'title' => 'Example product', 'type' => 'service',
        'unit' => 'service', 'period' => '1M', 'quantity' => 1, 'price' => 0,
        'discount_price' => 0, 'setup_price' => 10, 'discount_setup' => 0, 'notes' => null,
    ]);
    $service->shouldReceive('isStockAvailable')->once()->with($product, 1)->andReturn(true);
    $di = container();
    $di['db']->shouldReceive('getExistingModelById')->andReturn(cartServiceCreateLegacyClient());
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => match ($name) {
        'currency' => $currencyService,
        'client' => $clientService,
        'Product' => $productService,
        'order', 'Order' => $orderService,
        'Invoice' => $invoiceService,
        'extension' => extensionServiceWithoutClientfence(),
    });
    $service->setDi($di);

    (new ReflectionProperty(Service::class, 'staffOrderLocale'))->setValue($service, $locale);

    expect(Tests\Helpers\withCatalogues(static fn (): array => $service->createFromCart($client))[1])->toBe($invoice);
})->with(['checkout' => [null, 'Example product setup'], 'staff order' => ['de_DE', 'Einrichtung: Example product']]);

test('createFromCart refuses a DNS zone taken since it was added, or ordered twice in one checkout', function (array $domains, bool $taken, string $message): void {
    $cart = createEntity(Cart::class, ['id' => 3, 'currency_id' => 2]);
    $client = createEntity(Client::class, ['id' => 9, 'currency' => 'USD']);
    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->with(2)->andReturn(createEntity(Currency::class, ['code' => 'USD', 'conversion_rate' => 1.0]));
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);
    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->andReturn(false);
    $product = createEntity(Product::class, ['id' => 5, 'status' => 'enabled', 'type' => 'dnshosting', 'setup' => 'manual']);
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->with(5)->andReturn($product);
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class)->shouldIgnoreMissing();
    $dnsService = Mockery::mock(ClientFence\Mod\Servicednshosting\Service::class);
    $check = $dnsService->shouldReceive('validateOrderData');
    if ($taken) {
        $check->andThrow(new ClientFence\InformationException('This DNS zone, or a zone above or below it, already has an order.'));
    }
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (Closure $work) => $work());
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getSessionCart')->andReturn($cart);
    $service->shouldReceive('toApiArray')->andReturn(['items' => [['id' => 13], ['id' => 14]], 'total' => 20]);
    $service->shouldReceive('getCartProducts')->andReturn([createEntity(CartProduct::class, ['id' => 13]), createEntity(CartProduct::class, ['id' => 14])]);
    $item = [
        'product_id' => 5, 'form_id' => null, 'title' => 'DNS hosting', 'type' => 'dnshosting', 'unit' => 'service', 'period' => '1Y',
        'quantity' => 1, 'price' => 10, 'discount_price' => 0, 'setup_price' => 0, 'discount_setup' => 0, 'notes' => null,
    ];
    $service->shouldReceive('cartProductToApiArray')->andReturn(...array_map(fn (string $domain): array => $item + ['domain_name' => $domain], $domains));
    $service->shouldReceive('isStockAvailable')->andReturn(true);
    $di = container();
    $di['db']->shouldReceive('getExistingModelById')->andReturn(cartServiceCreateLegacyClient());
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => match ($name) {
        'currency' => $currencyService,
        'client' => $clientService,
        'Product' => $productService,
        'servicednshosting' => $dnsService,
        'extension' => extensionServiceWithoutClientfence(),
        default => $orderService,
    });
    $service->setDi($di);

    expect(fn () => $service->createFromCart($client))->toThrow(ClientFence\InformationException::class, $message);
})->with([
    'the same zone twice' => [['example.com', 'example.com'], false, 'This domain is already in the cart.'],
    'a zone and one below it' => [['example.com', 'www.example.com'], false, 'This domain is already in the cart.'],
    'a zone another order took since' => [['example.com'], true, 'This DNS zone, or a zone above or below it, already has an order.'],
]);

test('createFromCart compensates promo usage on transaction failure', function (): void {
    $cart = createEntity(Cart::class);
    $cart->id = 3;
    $cart->currency_id = 2;
    $cart->promo_id = 7;

    $client = createEntity(Client::class);
    $client->id = 9;
    $client->currency = 'USD';

    $currency = Mockery::mock(Currency::class)->makePartial();
    $currency->shouldReceive('getCode')->once()->andReturn('USD');
    $currency->shouldReceive('getConversionRate')->atLeast()->once()->andReturn(1.0);

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->with(2)->andReturn($currency);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);

    $promo = new Promo();
    $promo->setCode('PROMO');
    $promoIdReflection = new ReflectionProperty($promo, 'id');
    $promoIdReflection->setValue($promo, 7);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findPromoById')->once()->with(7)->andReturn($promo);
    $productService->shouldReceive('clientHasActivePromoApplicationForUpdate')->once()->with($client, $promo)->andReturn(false);
    $productService->shouldReceive('reservePromoForOrder')->once()->with($promo, Mockery::type(Order::class), false);

    // Simulate Doctrine-side failure during redemption creation.
    $productService->shouldReceive('createCheckoutPromoRedemptions')
        ->andThrow(new RuntimeException('Doctrine flush failed'));

    // The compensating method must be invoked.
    $productService->shouldReceive('compensateCheckoutPromoFailure')
        ->once()
        ->with($promo, Mockery::any(), Mockery::any());

    $product = new Product();
    $productIdReflection = new ReflectionProperty($product, 'id');
    $productIdReflection->setValue($product, 5);
    $product->setStatus('enabled');
    $product->setType('service');
    $product->setSetup('manual');

    $cartProduct = createEntity(CartProduct::class);
    $cartProduct->id = 13;

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class)->makePartial();
    $orderService->shouldReceive('saveStatusChange')->once()->with(Mockery::type(Order::class), 'Order Created');

    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn(cartServiceCreateLegacyClient());

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('wrapInTransaction')->once()->with(Mockery::type(Closure::class))->andReturnUsing(fn (Closure $callback) => $callback());
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->once()->andReturn($cart);
    $serviceMock->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn([
        'items' => [['id' => 1]],
        'total' => 0,
    ]);
    $serviceMock->shouldReceive('getCartProducts')->once()->with($cart)->andReturn([$cartProduct]);
    $serviceMock->shouldReceive('cartProductToApiArray')->once()->with($cartProduct, Mockery::any(), null, 'USD')->andReturn([
        'product_id' => 5,
        'form_id' => null,
        'title' => 'Example product',
        'type' => 'service',
        'unit' => 'service',
        'period' => '1M',
        'quantity' => 1,
        'price' => 0,
        'discount_price' => 0,
        'setup_price' => 0,
        'discount_setup' => 0,
        'discount' => 1.0,
        'promo_line' => true, // a line the typed code discounts (CF-146)
        'notes' => null,
    ]);
    $serviceMock->shouldReceive('isStockAvailable')->once()->with($product, 1)->andReturn(true);

    $productService->shouldReceive('findProductById')->once()->with(5)->andReturn($product);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(fn ($serviceName, $sub = '') => match ($serviceName) {
        'currency' => $currencyService,
        'client' => $clientService,
        'Product' => $productService,
        'order', 'Order' => $orderService,
        'extension' => extensionServiceWithoutClientfence(),
        default => null,
    });

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->createFromCart($client))
        ->toThrow(RuntimeException::class, 'Doctrine flush failed');
});

test('createFromCart does not roll back order creation when synchronous activation fails', function (): void {
    // A $0-total order is activated synchronously, inside the same
    // transaction that creates it. The recovery path used to record the
    // failure with the literal status 'error', which isn't a valid Order
    // status - InformationException would escape and roll back the whole
    // checkout, not just fail this one order.
    $cart = createEntity(Cart::class);
    $cart->id = 3;
    $cart->currency_id = 2;

    $client = createEntity(Client::class);
    $client->id = 9;
    $client->currency = 'USD';

    $currency = Mockery::mock(Currency::class)->makePartial();
    $currency->shouldReceive('getCode')->once()->andReturn('USD');
    $currency->shouldReceive('getConversionRate')->atLeast()->once()->andReturn(1.0);

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->with(2)->andReturn($currency);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);

    $product = new Product();
    $productIdReflection = new ReflectionProperty($product, 'id');
    $productIdReflection->setValue($product, 5);
    $product->setStatus('enabled');
    $product->setType('service');
    $product->setSetup(ProductService::SETUP_AFTER_PAYMENT);

    $cartProduct = createEntity(CartProduct::class);
    $cartProduct->id = 13;

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class)->makePartial();
    $orderService->shouldReceive('saveStatusChange')->once()->with(Mockery::type(Order::class), 'Order Created');
    $orderService->shouldReceive('toApiArray')->once()->with(Mockery::type(Order::class), false, $client)->andReturn([
        'product_id' => 5,
        'total' => 0,
        'discount' => 0,
    ]);
    // An \Error (not an \Exception) to prove the catch was widened to
    // \Throwable - a narrower catch (\Exception) would miss this and let it
    // escape wrapInTransaction(), rolling back the whole checkout.
    $orderService->shouldReceive('activateOrder')->once()->andThrow(new Error('Simulated provisioning failure'));

    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn(cartServiceCreateLegacyClient());

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('wrapInTransaction')->once()->with(Mockery::type(Closure::class))->andReturnUsing(fn (Closure $callback) => $callback());
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getSessionCart')->once()->andReturn($cart);
    $serviceMock->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn([
        'items' => [['id' => 1]],
        'total' => 0,
    ]);
    $serviceMock->shouldReceive('getCartProducts')->once()->with($cart)->andReturn([$cartProduct]);
    $serviceMock->shouldReceive('cartProductToApiArray')->once()->with($cartProduct, Mockery::any(), null, 'USD')->andReturn([
        'product_id' => 5,
        'form_id' => null,
        'title' => 'Example product',
        'type' => 'service',
        'unit' => 'service',
        'period' => '1M',
        'quantity' => 1,
        'price' => 0,
        'discount_price' => 0,
        'setup_price' => 0,
        'discount_setup' => 0,
        'notes' => null,
    ]);
    $serviceMock->shouldReceive('isStockAvailable')->once()->with($product, 1)->andReturn(true);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->twice()->with(5)->andReturn($product);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $emMock;
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(fn ($serviceName, $sub = '') => match ($serviceName) {
        'currency' => $currencyService,
        'client' => $clientService,
        'Product' => $productService,
        'order', 'Order' => $orderService,
        'extension' => extensionServiceWithoutClientfence(),
        default => null,
    });

    $orderService->setDi($di);
    $serviceMock->setDi($di);

    $result = $serviceMock->createFromCart($client);

    expect($result[0])->toBeInstanceOf(Order::class);
});

test('createFromCart sets up the orders and runs the credit payment\'s tasks after the transaction commits (CF-430)', function (bool $noteFails): void {
    // A slow panel during checkout kept the invoice number row locked and other checkouts waiting.
    $committed = false;
    $calls = [];
    $cart = createEntity(Cart::class, ['id' => 3, 'currency_id' => 2]);
    $client = createEntity(Client::class, ['id' => 9, 'currency' => 'USD']);
    $line = createEntity(CartProduct::class, ['id' => 13]);
    $item = [
        'product_id' => 5, 'form_id' => null, 'title' => 'Example product', 'type' => 'service', 'unit' => 'service',
        'period' => '1M', 'quantity' => 1, 'price' => 100, 'discount_price' => 0, 'setup_price' => 0, 'discount_setup' => 0, 'notes' => null,
    ];
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('getSessionCart')->andReturn($cart);
    $service->allows('toApiArray')->andReturn(['items' => [['id' => 1]], 'total' => 100]);
    $service->allows('getCartProducts')->andReturn([$line]);
    $service->allows('cartProductToApiArray')->andReturn($item);
    $service->allows('isStockAvailable')->andReturn(true);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->allows('find')->with(2)->andReturn(createEntity(Currency::class, ['code' => 'USD', 'conversion_rate' => 1.0]));
    $currency = Mockery::mock(CurrencyService::class);
    $currency->allows('getCurrencyRepository')->andReturn($currencies);
    $clients = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clients->allows('isClientTaxable')->andReturn(false);
    $products = Mockery::mock(ProductService::class);
    $products->allows('findProductById')->with(5)->andReturn(createEntity(Product::class, ['id' => 5, 'status' => 'enabled', 'type' => 'service', 'setup' => ProductService::SETUP_AFTER_ORDER]));
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 456;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $invoices = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoices->allows('prepareInvoice')->andReturn($invoice);
    $record = function (string $call) use (&$calls, &$committed): void {
        $calls[] = [$call, $committed];
    };
    // Paid in full from credit inside the transaction; its paid event and tasks are left for after the commit.
    $invoices->shouldReceive('approveInvoice')->once()->with($invoice, Mockery::type('array'), true)->andReturnUsing(function (Model_Invoice $model) use ($record): bool {
        $record('approveInvoice');
        $model->status = Model_Invoice::STATUS_PAID;

        return true;
    });
    $invoices->shouldReceive('firePaymentReceivedEvent')->once()->with($invoice)->andReturnUsing(fn () => $record('firePaymentReceivedEvent'));
    $invoices->shouldReceive('executeInvoiceItemTasks')->once()->with($invoice)->andReturnUsing(fn () => $record('executeInvoiceItemTasks'));
    $orders = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orders->allows('saveStatusChange');
    $orders->allows('toApiArray')->andReturn(['product_id' => 5, 'total' => 100, 'discount' => 0]);
    $orders->shouldReceive('activateOrder')->once()->andReturnUsing(function () use ($record): never {
        $record('activateOrder');

        throw new ClientFence\Exception('The panel timed out');
    });
    $orders->shouldReceive('orderStatusAdd')->once()
        ->with(Mockery::type(Order::class), Order::STATUS_FAILED_SETUP, 'Order could not be activated after checkout due to error: The panel timed out.')
        ->andReturnUsing(function () use ($record, $noteFails): bool {
            $record('orderStatusAdd');
            // A closed entity manager after a failed flush: checkout must still return, so the cart is removed.
            return $noteFails ? throw new RuntimeException('The EntityManager is closed.') : true;
        });
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('wrapInTransaction')->andReturnUsing(function (Closure $work) use (&$committed): mixed {
        $result = $work();
        $committed = true;

        return $result;
    });
    $em->allows('persist')->andReturnUsing(function (object $entity): void {
        if ($entity instanceof Order) {
            (new ReflectionProperty($entity, 'id'))->setValue($entity, 99);
        }
    });
    $em->allows('flush');
    $di = container();
    $di['db']->allows('getExistingModelById')->andReturn(cartServiceCreateLegacyClient());
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => match ($name) {
        'currency' => $currency,
        'Invoice' => $invoices,
        'client' => $clients,
        'order', 'Order' => $orders,
        'Product' => $products,
        'extension' => extensionServiceWithoutClientfence(),
    });
    $service->setDi($di);

    $result = $service->createFromCart($client);

    // The checkout returns as before; only the approval (with the credit payment) ran inside the transaction.
    expect($result[1])->toBe($invoice)
        ->and($result[2])->toBe([99])
        ->and($calls)->toBe([
            ['approveInvoice', false],
            ['firePaymentReceivedEvent', true],
            ['executeInvoiceItemTasks', true],
            ['activateOrder', true],
            ['orderStatusAdd', true],
        ]);
    $service->mockery_verify();
    $invoices->mockery_verify();
    $orders->mockery_verify();
})->with(['the note is saved' => [false], 'the note cannot be saved' => [true]]);

test('usePromo throws exception when limit reached', function (): void {
    $promo = createPromoEntity(1);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('usePromo')->once()->with($promo)->andThrow(new ClientFence\InformationException('This promo code has reached its maximum number of uses.'));

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->usePromo($promo))->toThrow(ClientFence\InformationException::class);
});

test('findActivePromoByCode returns promo', function (): void {
    $promo = new Promo();

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findActivePromoByCode')->once()->with('CODE')->andReturn($promo);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    $result = $service->findActivePromoByCode('CODE');

    expect($result)->toBeInstanceOf(Promo::class);
});

test('addItem throws exception when recurring payment period param missing', function (): void {
    $cartModel = createEntity(Cart::class);

    $productModel = createProductEntity(type: 'Custom');

    $data = [];

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();
    $serviceHostingServiceMock = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldIgnoreMissing();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(true);

    $productService = new ProductService();
    $di = container();
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceHostingServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }
        if ($name === 'extension') {
            return extensionServiceWithoutClientfence();
        }

        return $serviceHostingServiceMock;
    });
    $validatorMock = Mockery::mock(ClientFence\Validate::class)->shouldIgnoreMissing();
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->andThrow(new ClientFence\Exception('Period parameter not passed'));
    $di['validator'] = $validatorMock;
    $productService->setDi($di);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->addItem($cartModel, $productModel, $data))
        ->toThrow(ClientFence\Exception::class, 'Period parameter not passed');
});

test('addItem events never take staff_order from the client\'s cart data', function (): void {
    $productModel = createProductEntity(type: 'Custom');
    $eventMock = Mockery::mock(\ClientFence\EventManager::class);
    $eventMock->shouldReceive('fire')->once()->with(Mockery::on(fn (array $e): bool => $e['event'] === 'onBeforeProductAddedToCart' && $e['params']['staff_order'] === false));

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isRecurrentPricing')->once()->andReturn(true);
    $productService = new ProductService();
    $di = container();
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(fn ($name) => $name === 'Product' ? $productService : Mockery::mock(ClientFence\Mod\Servicecustom\Service::class)->shouldIgnoreMissing());
    $validatorMock = Mockery::mock(ClientFence\Validate::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->andThrow(new ClientFence\Exception('Period parameter not passed'));
    $di['validator'] = $validatorMock;
    $productService->setDi($di);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->addItem(createEntity(Cart::class), $productModel, ['staff_order' => true]))
        ->toThrow(ClientFence\Exception::class, 'Period parameter not passed');
});

test('addItem throws exception when recurring payment period is not enabled', function (): void {
    $cartModel = createEntity(Cart::class);

    $productModel = createProductEntity(type: 'hosting');

    $data = ['period' => '1W'];

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $serviceHostingServiceMock = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldIgnoreMissing();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('isPeriodEnabledForProduct')->atLeast()->once()->andReturn(false);

    $productService = new ProductService();
    $di = container();
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceHostingServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }
        if ($name === 'extension') {
            return extensionServiceWithoutClientfence();
        }

        return $serviceHostingServiceMock;
    });
    $validatorMock = Mockery::mock(ClientFence\Validate::class)->shouldIgnoreMissing();
    $di['validator'] = $validatorMock;
    $productService->setDi($di);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->addItem($cartModel, $productModel, $data))
        ->toThrow(ClientFence\Exception::class, 'Selected billing period is invalid');
});

test('addItem throws exception when out of stock', function (): void {
    $cartModel = new Cart();
    $cartReflection = new ReflectionProperty($cartModel, 'id');
    $cartReflection->setValue($cartModel, 1);

    $productModel = createProductEntity(type: 'hosting');

    $data = [];

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $serviceHostingServiceMock = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldIgnoreMissing();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(false);
    $serviceMock->shouldReceive('isStockAvailable')->atLeast()->once()->andReturn(false);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $productService = new ProductService();
    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceHostingServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }
        if ($name === 'extension') {
            return extensionServiceWithoutClientfence();
        }

        return $serviceHostingServiceMock;
    });

    $productService->setDi($di);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->addItem($cartModel, $productModel, $data))
        ->toThrow(ClientFence\Exception::class, 'This item is currently out of stock');
});

test('addItem rejects cumulative stock overflow', function (): void {
    $cartModel = new Cart();
    $cartReflection = new ReflectionProperty($cartModel, 'id');
    $cartReflection->setValue($cartModel, 10);

    $productModel = createProductEntity(id: 7, type: 'hosting');
    $productModel->setStockControl(true);
    $productModel->setQuantityInStock(1);

    $existingCartProduct = createEntity(CartProduct::class);
    $existingCartProduct->product_id = 7;
    $existingCartProduct->config = json_encode(['quantity' => 1]);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $serviceHostingServiceMock = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldIgnoreMissing();
    $productServiceMock = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $productServiceMock->shouldReceive('isStockAvailable')->once()->with($productModel, 2)->andReturn(false);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->andReturn([$existingCartProduct]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(false);

    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceHostingServiceMock, $productServiceMock) {
        if ($name === 'Product') {
            return $productServiceMock;
        }

        return $serviceHostingServiceMock;
    });

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->addItem($cartModel, $productModel, ['quantity' => 1]))
        ->toThrow(ClientFence\Exception::class, 'This item is currently out of stock');
});

test('addItem rejects duplicate domain register', function (): void {
    $cartModel = new Cart();
    $cartReflection = new ReflectionProperty($cartModel, 'id');
    $cartReflection->setValue($cartModel, 1);

    $productModel = createProductEntity(type: 'domain');

    // An existing cart item already holds example.com via register keys.
    $existingCartProduct = createEntity(CartProduct::class);
    $existingCartProduct->config = json_encode(['register_sld' => 'example', 'register_tld' => '.com']);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->andReturn([$existingCartProduct]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(false);

    $serviceHostingServiceMock = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldIgnoreMissing();

    $productService = new ProductService();
    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceHostingServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }
        if ($name === 'extension') {
            return extensionServiceWithoutClientfence();
        }

        return $serviceHostingServiceMock;
    });
    $productService->setDi($di);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->addItem($cartModel, $productModel, ['register_sld' => 'example', 'register_tld' => '.com']))
        ->toThrow(ClientFence\InformationException::class, 'This domain is already in the cart.');
});

test('addItem rejects duplicate domain transfer', function (): void {
    $cartModel = new Cart();
    $cartReflection = new ReflectionProperty($cartModel, 'id');
    $cartReflection->setValue($cartModel, 2);

    $productModel = createProductEntity(type: 'domain');

    // An existing cart item holds example.net via transfer keys.
    $existingCartProduct = createEntity(CartProduct::class);
    $existingCartProduct->config = json_encode(['transfer_sld' => 'example', 'transfer_tld' => '.net']);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->andReturn([$existingCartProduct]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(false);

    $serviceHostingServiceMock = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldIgnoreMissing();

    $productService = new ProductService();
    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceHostingServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }
        if ($name === 'extension') {
            return extensionServiceWithoutClientfence();
        }

        return $serviceHostingServiceMock;
    });
    $productService->setDi($di);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->addItem($cartModel, $productModel, ['transfer_sld' => 'example', 'transfer_tld' => '.net']))
        ->toThrow(ClientFence\InformationException::class, 'This domain is already in the cart.');
});

test('addItem rejects overlapping DNS hosting zones and accepts a different zone', function (): void {
    $cartModel = createEntity(Cart::class, ['id' => 2]);
    $productModel = createProductEntity(id: 7, type: ProductService::DNS);
    $existingCartProduct = createEntity(CartProduct::class, [
        'product_id' => 8,
        'config' => json_encode(['domain_name' => ' Example.COM. ']),
    ]);
    $idnCartProduct = createEntity(CartProduct::class, [
        'product_id' => 9,
        'config' => json_encode(['domain_name' => 'xn--strae-oqa.de']),
    ]);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->with(2)->andReturn([$existingCartProduct, $idnCartProduct]);
    $productRepo = Mockery::mock(\ClientFence\Mod\Product\Repository\ProductRepository::class);
    $productRepo->shouldReceive('find')->with(8)->andReturn(createProductEntity(id: 8, type: ProductService::DNS));
    $productRepo->shouldReceive('find')->with(9)->andReturn(createProductEntity(id: 9, type: ProductService::DNS));

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);
    $emMock->shouldReceive('persist')->once()->with(Mockery::type(CartProduct::class));
    $emMock->shouldReceive('flush')->once();

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('getProductRepository')->andReturn($productRepo);
    $productService->shouldReceive('getProductModuleService')->with($productModel)->andReturn(new ClientFence\Mod\Servicednshosting\Service());
    $productService->shouldReceive('isRecurrentProductPricing')->with($productModel)->andReturn(false);
    $productService->shouldReceive('isStockAvailable')->with($productModel, 1)->andReturn(true);
    $productService->shouldReceive('prepareCartProductConfig')->with($productModel, ['domain_name' => 'example.net'], false, false, null)
        ->andReturn(['domain_name' => 'example.net']);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new \ClientFence\Log();
    $di['mod_service'] = $di->protect(fn ($name) => $productService);
    $service = new Service();
    $service->setDi($di);

    foreach (['example.com', ' WWW.Example.com. ', 'straße.de'] as $zone) {
        expect(fn () => $service->addItem($cartModel, $productModel, ['domain_name' => $zone]))
            ->toThrow(ClientFence\InformationException::class, 'This domain is already in the cart.');
    }
    expect($service->addItem($cartModel, $productModel, ['domain_name' => 'example.net']))->toBeTrue();

    // An empty domain reaches the module's own check instead of a PHP error from idn_to_ascii().
    $productService->shouldReceive('prepareCartProductConfig')->with($productModel, ['domain_name' => ' . '], false, false, null)
        ->andThrow(new ClientFence\InformationException('Enter a valid domain name.'));
    expect(fn () => $service->addItem($cartModel, $productModel, ['domain_name' => ' . ']))
        ->toThrow(ClientFence\InformationException::class, 'Enter a valid domain name.');
});

test('addItem rejects duplicate domain nested', function (): void {
    $cartModel = new Cart();
    $cartReflection = new ReflectionProperty($cartModel, 'id');
    $cartReflection->setValue($cartModel, 3);

    $productModel = createProductEntity(type: 'hosting');

    // An existing hosting cart item stores the domain under the nested 'domain' key.
    $existingCartProduct = createEntity(CartProduct::class);
    $existingCartProduct->config = json_encode([
        'domain' => ['register_sld' => 'mysite', 'register_tld' => '.org'],
    ]);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->andReturn([$existingCartProduct]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(false);

    $serviceHostingServiceMock = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldIgnoreMissing();

    $productService = new ProductService();
    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceHostingServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }
        if ($name === 'extension') {
            return extensionServiceWithoutClientfence();
        }

        return $serviceHostingServiceMock;
    });
    $productService->setDi($di);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->addItem($cartModel, $productModel, [
        'domain' => ['register_sld' => 'mysite', 'register_tld' => '.org'],
    ]))->toThrow(ClientFence\InformationException::class, 'This domain is already in the cart.');
});

// CF-440: a quote's hosting plan reaches the module's domain check stamped as a quote; a client cannot stamp it.
test('addItem for hosting type returns true', function (array $data, bool $quote): void {
    $cartModel = new Cart();
    $cartReflection = new ReflectionProperty($cartModel, 'id');
    $cartReflection->setValue($cartModel, 1);

    $productModel = createProductEntity(type: 'hosting');

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $productDomainModel = createProductEntity(type: 'domain');
    $domainProduct = ['config' => [], 'product' => $productDomainModel];

    $serviceHostingServiceMock = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->shouldIgnoreMissing();
    $serviceHostingServiceMock->shouldReceive('getDomainProductFromConfig')->atLeast()->once()
        ->with($productModel, Mockery::on(fn (array $config): bool => !empty($config[Service::CART_QUOTE_KEY]) === $quote), null)->andReturn($domainProduct);
    $serviceHostingServiceMock->shouldReceive('attachOrderConfig')->atLeast()->once()->andReturn([]);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(false);
    $serviceMock->shouldReceive('isStockAvailable')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('addProduct')->atLeast()->once();

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $productService = new ProductService();
    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceHostingServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }
        if ($name === 'extension') {
            return extensionServiceWithoutClientfence();
        }

        return $serviceHostingServiceMock;
    });
    $di['logger'] = new \ClientFence\Log();

    $productService->setDi($di);
    $serviceMock->setDi($di);
    $result = $serviceMock->addItem($cartModel, $productModel, $data);
    expect($result)->toBeTrue();
})->with([
    'order' => [[], false],
    'quote' => [['_quote' => 1], true],
    'stamp sent by the client' => [[Service::CART_QUOTE_KEY => true], false],
]);

test('addItem for license type returns true', function (): void {
    $cartModel = new Cart();
    $cartReflection = new ReflectionProperty($cartModel, 'id');
    $cartReflection->setValue($cartModel, 1);

    $productModel = createProductEntity(type: 'license');

    $data = [];

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $serviceLicenseServiceMock = Mockery::mock(ClientFence\Mod\Servicelicense\Service::class)->shouldIgnoreMissing();
    $serviceLicenseServiceMock->shouldReceive('attachOrderConfig')->atLeast()->once()->andReturn([]);
    $serviceLicenseServiceMock->shouldReceive('validateOrderData')->atLeast()->once()->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(false);
    $serviceMock->shouldReceive('isStockAvailable')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('addProduct')->atLeast()->once();

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $productService = new ProductService();
    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceLicenseServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }
        if ($name === 'extension') {
            return extensionServiceWithoutClientfence();
        }

        return $serviceLicenseServiceMock;
    });
    $di['logger'] = new \ClientFence\Log();

    $productService->setDi($di);
    $serviceMock->setDi($di);
    $result = $serviceMock->addItem($cartModel, $productModel, $data);
    expect($result)->toBeTrue();
});

test('addItem refuses a wrong IP address of a licence add-on before anything is in the cart (CF-567)', function (): void {
    $cartModel = new Cart();
    (new ReflectionProperty($cartModel, 'id'))->setValue($cartModel, 1);
    $licence = createProductEntity(1, 'license');
    $addon = createProductEntity(2, 'custom', json_encode([ClientFence\IpSeats::ADDON_SEATS => 1]));

    $serviceLicenseServiceMock = Mockery::mock(ClientFence\Mod\Servicelicense\Service::class)->shouldIgnoreMissing();
    $productService = Mockery::mock(ProductService::class)->makePartial();
    $productService->shouldReceive('getSelectedAddonsForCart')->andReturn([['product' => $addon, 'config' => ['quantity' => 1, 'server_ips' => '198.51.100.300']]]);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('isRecurrentPricing')->andReturn(false);
    $serviceMock->shouldNotReceive('addProduct');

    $di = container();
    $di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'Product' => $productService,
        'extension' => extensionServiceWithoutClientfence(),
        default => $serviceLicenseServiceMock,
    });
    $productService->setDi($di);
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->addItem($cartModel, $licence, ['addons' => [2 => ['selected' => 1, 'server_ips' => '198.51.100.300']]]))
        ->toThrow(ClientFence\InformationException::class, 'This is not a single IP address: 198.51.100.300');
});

test('addItem for custom type returns true', function (): void {
    $cartModel = new Cart();
    $cartReflection = new ReflectionProperty($cartModel, 'id');
    $cartReflection->setValue($cartModel, 1);

    $productModel = createProductEntity(type: 'custom');

    $data = [];

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $serviceCustomServiceMock = Mockery::mock(ClientFence\Mod\Servicecustom\Service::class);
    $serviceCustomServiceMock->shouldReceive('validateCustomForm')->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(false);
    $serviceMock->shouldReceive('isStockAvailable')->atLeast()->once()->andReturn(true);

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $productService = new ProductService();
    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceCustomServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }

        return $serviceCustomServiceMock;
    });
    $di['logger'] = new \ClientFence\Log();

    $productService->setDi($di);
    $serviceMock->setDi($di);
    $result = $serviceMock->addItem($cartModel, $productModel, $data);
    expect($result)->toBeTrue();
});

test('toApiArray returns expected structure', function (): void {
    $cartModel = createEntity(Cart::class);

    $cartProductModel = createEntity(CartProduct::class);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getCartProducts')->atLeast()->once()->andReturn([$cartProductModel]);
    $cartProductApiArray = [
        'total' => 1,
        'setup_price' => 0,
        'discount' => 0,
        'period' => '1M',
    ];
    $serviceMock->shouldReceive('cartProductToApiArray')
        ->once()
        ->with($cartProductModel, $cartModel, [$cartProductModel])
        ->andReturn($cartProductApiArray);

    $currencyService = Mockery::mock(CurrencyService::class)->shouldIgnoreMissing();

    $dbMock = Mockery::mock(\ClientFence\Database::class)->shouldIgnoreMissing();
    $currencyModel = Mockery::mock(Currency::class)->shouldIgnoreMissing();
    $currencyModel->shouldReceive('toApiArray')->andReturn([]);

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->makePartial();
    $currencyRepositoryMock->shouldReceive('find')->atLeast()->once()->andReturn($currencyModel);

    $currencyService->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $di = new Pimple\Container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn () => $currencyService);

    $serviceMock->setDi($di);

    $result = $serviceMock->toApiArray($cartModel);

    $expected = [
        'promocode' => null,
        'auto_promo' => null,
        'promo_recurring' => false,
        'discount' => 0,
        'total' => 1,
        'items' => [$cartProductApiArray],
        'currency' => [],
        'subtotal' => 1,
        'subscribable' => true,
    ];
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('cart is not subscribable when items use different billing periods', function (): void {
    $cartModel = createEntity(Cart::class);

    $cartProducts = [createEntity(CartProduct::class), createEntity(CartProduct::class)];
    foreach ($cartProducts as $cartProduct) {
    }

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getCartProducts')->once()->andReturn($cartProducts);
    $serviceMock->shouldReceive('cartProductToApiArray')->andReturn(
        ['total' => 10, 'setup_price' => 0, 'discount' => 0, 'period' => '1M'],
        ['total' => 10, 'setup_price' => 0, 'discount' => 0, 'period' => '1Y'],
    );

    $currency = Mockery::mock(Currency::class);
    $currency->shouldReceive('toApiArray')->once()->andReturn([]);
    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->andReturn($currency);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $currencyService);
    $serviceMock->setDi($di);

    expect($serviceMock->toApiArray($cartModel)['subscribable'])->toBeFalse();
});

test('getProductDiscount returns discount array', function (): void {
    $cartProductModel = new CartProduct();
    $cpReflection = new ReflectionProperty($cartProductModel, 'id');
    $cpReflection->setValue($cartProductModel, 1);

    $modelCart = new Cart();
    $cartReflection = new ReflectionProperty($modelCart, 'id');
    $cartReflection->setValue($modelCart, 1);
    $modelCart->setPromoId(1);

    $promoModel = new Promo();

    $discountPrice = 25;

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('find')->atLeast()->once()->with(Mockery::any())->andReturn($modelCart);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);

    $di = container();
    $di['em'] = $emMock;
    $productService = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $productService->shouldReceive('findPromoById')->once()->with(1)->andReturn($promoModel);
    $di['mod_service'] = $di->protect(fn () => $productService);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getRelatedItemsDiscount')->atLeast()->once()->andReturn(0);
    $serviceMock->shouldReceive('getItemPromoDiscount')->atLeast()->once()->andReturn($discountPrice);

    $serviceMock->setDi($di);
    $setupPrice = 0;
    $result = $serviceMock->getProductDiscount($cartProductModel, $setupPrice);

    expect($result)->toBeArray();
    expect($result[0])->toEqual($discountPrice);
    $discountSetup = 0;
    expect($result[1])->toEqual($discountSetup);
});

test('getProductDiscount returns zeros when no promo', function (): void {
    $cartProductModel = new CartProduct();
    $cpReflection = new ReflectionProperty($cartProductModel, 'id');
    $cpReflection->setValue($cartProductModel, 1);

    $modelCart = new Cart();
    $cartReflection = new ReflectionProperty($modelCart, 'id');
    $cartReflection->setValue($modelCart, 1);

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('find')->atLeast()->once()->with(Mockery::any())->andReturn($modelCart);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);

    $di = container();
    $di['em'] = $emMock;

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getRelatedItemsDiscount')->atLeast()->once()->andReturn(0);

    $serviceMock->setDi($di);
    $setupPrice = 0;
    $result = $serviceMock->getProductDiscount($cartProductModel, $setupPrice);

    expect($result)->toBeArray();
    expect($result[0])->toEqual(0);
    expect($result[1])->toEqual(0);
});

test('getProductDiscount returns free setup discount', function (): void {
    $cartProductModel = new CartProduct();
    $cpReflection = new ReflectionProperty($cartProductModel, 'id');
    $cpReflection->setValue($cartProductModel, 1);

    $modelCart = new Cart();
    $cartReflection = new ReflectionProperty($modelCart, 'id');
    $cartReflection->setValue($modelCart, 1);
    $modelCart->setPromoId(1);

    $promoModel = new Promo();
    $promoModel->setFreeSetup(true);

    $discountPrice = 25;

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('find')->atLeast()->once()->with(Mockery::any())->andReturn($modelCart);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);

    $di = container();
    $di['em'] = $emMock;
    $productService = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $productService->shouldReceive('findPromoById')->once()->with(1)->andReturn($promoModel);
    $productService->shouldReceive('isPromoApplicableToProductById')->atLeast()->once()->andReturn(true);
    $di['mod_service'] = $di->protect(fn () => $productService);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getRelatedItemsDiscount')->atLeast()->once()->andReturn(0);
    $serviceMock->shouldReceive('getItemPromoDiscount')->atLeast()->once()->andReturn($discountPrice);

    $serviceMock->setDi($di);
    $setupPrice = 25;
    $result = $serviceMock->getProductDiscount($cartProductModel, $setupPrice);

    expect($result)->toBeArray();
    expect($result[0])->toEqual($discountPrice);
    $discountSetup = $setupPrice;
    expect($result[1])->toEqual($discountSetup);
});

test('a free setup waives the setup fees of configurable options only when the promotion covers them', function (bool $covers, float $waived): void {
    $cartProductModel = new CartProduct();
    (new ReflectionProperty($cartProductModel, 'id'))->setValue($cartProductModel, 1);
    $modelCart = new Cart();
    (new ReflectionProperty($modelCart, 'id'))->setValue($modelCart, 1);
    $modelCart->setPromoId(7);
    $promoModel = new Promo();
    (new ReflectionProperty($promoModel, 'id'))->setValue($promoModel, 7);
    $promoModel->setFreeSetup(true);

    // The promotion's "Also discount configurable options" switch (promo_option).
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach (['product_option_group_product (group_id INTEGER, product_id INTEGER)', 'promo_option (promo_id INTEGER PRIMARY KEY, include_options INTEGER NOT NULL, updated_at TEXT NOT NULL)'] as $table) {
        $db->executeStatement('CREATE TABLE ' . $table);
    }
    $db->insert('promo_option', ['promo_id' => 7, 'include_options' => $covers ? 1 : 0, 'updated_at' => '2026-10-18 00:00:00']);

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('find')->andReturn($modelCart);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);
    $emMock->shouldReceive('getConnection')->andReturn($db);

    $di = container();
    $di['em'] = $emMock;
    $productService = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $productService->shouldReceive('findPromoById')->with(7)->andReturn($promoModel);
    $productService->shouldReceive('isPromoApplicableToProductById')->andReturn(true);
    $di['mod_service'] = $di->protect(fn () => $productService);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getRelatedItemsDiscount')->andReturn(0);
    $serviceMock->shouldReceive('getItemPromoDiscount')->andReturn(0);
    $serviceMock->setDi($di);

    // Setup 25: 10 for the product, 15 for its options.
    expect($serviceMock->getProductDiscount($cartProductModel, 25, null, null, 15.0)[1])->toEqual($waived);
})->with([
    'switch off: the options keep their setup fees' => [false, 10.0],
    'switch on: everything is waived' => [true, 25],
]);

test('getProductDiscount does not waive setup fee for a product the promo is not applicable to', function (): void {
    $cartProductModel = new CartProduct();
    $cpReflection = new ReflectionProperty($cartProductModel, 'id');
    $cpReflection->setValue($cartProductModel, 1);

    $modelCart = new Cart();
    $cartReflection = new ReflectionProperty($modelCart, 'id');
    $cartReflection->setValue($modelCart, 1);
    $modelCart->setPromoId(1);

    $promoModel = new Promo();
    $promoModel->setFreeSetup(true);

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('find')->atLeast()->once()->with(Mockery::any())->andReturn($modelCart);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);

    $di = container();
    $di['em'] = $emMock;
    $productService = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $productService->shouldReceive('findPromoById')->once()->with(1)->andReturn($promoModel);
    // Promo is restricted to a different product/period, so it does not apply here.
    $productService->shouldReceive('isPromoApplicableToProductById')->atLeast()->once()->andReturn(false);
    $di['mod_service'] = $di->protect(fn () => $productService);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getRelatedItemsDiscount')->atLeast()->once()->andReturn(0);
    // getItemPromoDiscount correctly returns 0 for a non-applicable product.
    $serviceMock->shouldReceive('getItemPromoDiscount')->atLeast()->once()->andReturn(0);

    $serviceMock->setDi($di);
    $setupPrice = 25;
    $result = $serviceMock->getProductDiscount($cartProductModel, $setupPrice);

    expect($result)->toBeArray();
    expect($result[0])->toEqual(0);
    expect($result[1])->toEqual(0);
});

test('isPromoAvailableForClientGroup returns expected result', function (Promo $promo, ?Client $client, bool $expectedResult): void {
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('isPromoAvailableForClientGroup')->once()->with($promo)->andReturn($expectedResult);

    $di = container();
    $di['loggedin_client'] = $client;
    $di['mod_service'] = $di->protect(fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    $result = $service->isPromoAvailableForClientGroup($promo);

    expect($result)->toEqual($expectedResult);
})->with(fn (): array => [
    [createPromoEntity(1)->setClientGroups(json_encode([])), createEntity(Client::class), true],
    [createPromoEntity(2)->setClientGroups(json_encode([1, 2])), createEntity(Client::class, ['clientGroupId' => null]), false],
    [createPromoEntity(3)->setClientGroups(json_encode([1, 2])), createEntity(Client::class, ['clientGroupId' => 3]), false],
    [createPromoEntity(4)->setClientGroups(json_encode([1, 2])), createEntity(Client::class, ['clientGroupId' => 2]), true],
    [createPromoEntity(5)->setClientGroups(json_encode([])), null, true],
    [createPromoEntity(6)->setClientGroups(json_encode([1, 2])), null, false],
]);

test('addItem strips client-injected hosting_plan_id', function (): void {
    // A client must not be able to override the admin-configured hosting_plan_id
    // by injecting it into the cart/add_item request. We assert this at the
    // attachOrderConfig boundary: by the time the payload reaches
    // Servicehosting::attachOrderConfig, the central filter in
    // Product\Service::prepareCartProductConfig must have stripped the
    // client-injected hosting_plan_id (and server_id).
    $cartModel = new Cart();
    $cartReflection = new ReflectionProperty($cartModel, 'id');
    $cartReflection->setValue($cartModel, 1);

    // Admin-configured product bound to hosting plan id 1.
    $productModel = createProductEntity(
        type: 'hosting',
        config: json_encode([
            'hosting_plan_id' => 1,
            'server_id' => 1,
            'allow_domain_own' => true,
        ]),
    );

    // Attacker payload injects premium hosting_plan_id (2), plus a
    // legitimate-looking domain action and billing period.
    $attackerPayload = [
        'period' => '1M',
        'domain' => [
            'action' => 'owndomain',
            'owndomain_sld' => 'evil',
            'owndomain_tld' => '.com',
        ],
        'hosting_plan_id' => 2,   // the CVE injection
        'server_id' => 99,        // additional injected admin field
        'multiple' => 1,
    ];

    $eventMock = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $productDomainModel = createProductEntity(type: 'domain');
    $domainProduct = ['config' => [], 'product' => $productDomainModel];

    // Partial mock of Servicehosting with the REAL clientSettableConfigKeys
    // (so the central filter actually runs), but stubbed attachOrderConfig to
    // capture the filtered payload it would receive.
    $serviceHostingServiceMock = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->makePartial();
    $serviceHostingServiceMock->shouldReceive('getDomainProductFromConfig')->atLeast()->once()->andReturn($domainProduct);
    $serviceHostingServiceMock->shouldReceive('validateOrderData')->atLeast()->once()->andReturn(null);

    $capturedAttachInputs = [];
    $serviceHostingServiceMock->shouldReceive('attachOrderConfig')
        ->atLeast()->once()
        ->andReturnUsing(function (Product $product, array $data) use (&$capturedAttachInputs): array {
            $capturedAttachInputs[] = $data;

            return $data;
        });

    $productService = new ProductService();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('isRecurrentPricing')->atLeast()->once()->andReturn(false);
    $serviceMock->shouldReceive('isStockAvailable')->atLeast()->once()->andReturn(true);
    $serviceMock->shouldReceive('addProduct')->atLeast()->once();

    $cartProductRepo = Mockery::mock(CartProductRepository::class);
    $cartProductRepo->shouldReceive('findByCartId')->atLeast()->once()->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(CartProduct::class)->andReturn($cartProductRepo);

    $di = container();
    $di['em'] = $emMock;
    $di['events_manager'] = $eventMock;
    $di['mod_service'] = $di->protect(function ($name) use ($serviceHostingServiceMock, $productService) {
        if ($name === 'Product') {
            return $productService;
        }
        if ($name === 'extension') {
            return extensionServiceWithoutClientfence();
        }

        return $serviceHostingServiceMock;
    });
    $di['logger'] = new \ClientFence\Log();

    $productService->setDi($di);
    $serviceHostingServiceMock->setDi($di);
    $serviceMock->setDi($di);

    $result = $serviceMock->addItem($cartModel, $productModel, $attackerPayload);
    expect($result)->toBeTrue();

    // The filter must have run (the call must have reached attachOrderConfig
    // at least once for the hosting product).
    expect($capturedAttachInputs)->not->toBeEmpty('attachOrderConfig was not called; test setup is broken');

    // attachOrderConfig is called once per item in the cart-add $list
    // (hosting product + domain product). Identify the hosting call by the
    // presence of the legitimate client payload keys (period / domain).
    $hostingCall = null;
    foreach ($capturedAttachInputs as $capturedAttachInput) {
        if (isset($capturedAttachInput['domain']) || isset($capturedAttachInput['period'])) {
            $hostingCall = $capturedAttachInput;

            break;
        }
    }
    expect($hostingCall)->not->toBeNull('hosting-item attachOrderConfig call not captured; test setup is broken');

    // The attacker-injected admin-controlled keys must NOT have survived the
    // filter. The admin-configured values for these keys will be merged back
    // inside attachOrderConfig itself (Servicehosting does array_merge with
    // the product config there); we are testing the filter boundary, so we
    // assert they were dropped from the client payload before that merge.
    expect($hostingCall)->not->toHaveKey('hosting_plan_id');
    expect($hostingCall)->not->toHaveKey('server_id');

    // Legitimate client-settable keys survive the filter and reach
    // attachOrderConfig intact.
    expect($hostingCall)->toHaveKey('period');
    expect($hostingCall)->toHaveKey('domain');
    expect($hostingCall)->toHaveKey('multiple');
    expect($hostingCall['domain'])->toHaveKey('action', 'owndomain');
});

describe('resolveFamilyGroupId', function (): void {
    test('items sharing a family token share one group id', function (): void {
        $cart = createEntity(Cart::class, ['id' => 5]);
        $groupIds = [];
        $lastByProduct = [];
        $index = 0;

        $first = cartServiceResolveFamilyGroupId($cart, ['product_id' => 1], 'token-a', $groupIds, $lastByProduct, $index);
        $second = cartServiceResolveFamilyGroupId($cart, ['product_id' => 1], 'token-a', $groupIds, $lastByProduct, $index);
        $other = cartServiceResolveFamilyGroupId($cart, ['product_id' => 2], 'token-b', $groupIds, $lastByProduct, $index);

        expect($first)->toBe('5_1')
            ->and($second)->toBe('5_1')
            ->and($other)->toBe('5_2');
    });

    test('addon items without a token rejoin the parent product family', function (): void {
        $cart = createEntity(Cart::class, ['id' => 5]);
        $groupIds = [];
        $lastByProduct = [];
        $index = 0;

        $parent = cartServiceResolveFamilyGroupId($cart, ['product_id' => 7], null, $groupIds, $lastByProduct, $index);
        $lastByProduct[7] = $parent;
        $addon = cartServiceResolveFamilyGroupId($cart, ['product_id' => 8, 'parent_id' => 7], null, $groupIds, $lastByProduct, $index);

        expect($parent)->toBe('5_1')
            ->and($addon)->toBe('5_1');
    });

    test('unmatched items each start their own family', function (): void {
        $cart = createEntity(Cart::class, ['id' => 5]);
        $groupIds = [];
        $lastByProduct = [];
        $index = 0;

        $first = cartServiceResolveFamilyGroupId($cart, ['product_id' => 1], null, $groupIds, $lastByProduct, $index);
        $second = cartServiceResolveFamilyGroupId($cart, ['product_id' => 2], null, $groupIds, $lastByProduct, $index);
        $orphanAddon = cartServiceResolveFamilyGroupId($cart, ['product_id' => 3, 'parent_id' => 99], null, $groupIds, $lastByProduct, $index);

        expect($first)->toBe('5_1')
            ->and($second)->toBe('5_2')
            ->and($orphanAddon)->toBe('5_3');
    });
});

test('a client cannot order a domain again while their earlier order for it waits for setup', function (): void {
    $service = new ClientFence\Mod\Cart\Service();
    $di = container();
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('getAll')->andReturn([
        ['config' => json_encode(['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'])],
        ['config' => json_encode(['action' => 'transfer', 'register_sld' => '', 'register_tld' => '.com', 'transfer_sld' => 'pending', 'transfer_tld' => '.net'])],
    ]);
    $di['db'] = $db;
    $service->setDi($di);
    $check = new ReflectionMethod($service, 'assertDomainNotPending');

    $check->invoke($service, 5, ['register_sld' => 'other', 'register_tld' => '.com']);
    // The order form sends both tabs: a transfer with an empty register field is another domain.
    $check->invoke($service, 5, ['action' => 'transfer', 'register_sld' => '', 'register_tld' => '.com', 'transfer_sld' => 'moving', 'transfer_tld' => '.com']);
    expect(fn () => $check->invoke($service, 5, ['register_sld' => 'example', 'register_tld' => '.com']))
        ->toThrow(ClientFence\InformationException::class, 'example.com is already in your orders');
});


test('a staff order line keeps a past start date, drops today and refuses a future or invalid one', function (string $date, ?string $kept, ?string $error): void {
    $run = fn (): array => Service::staffStartDate(['period' => '1M', '_start_date' => $date]);
    if ($error !== null) {
        expect($run)->toThrow(ClientFence\InformationException::class, $error);

        return;
    }
    expect($run())->toBe($kept === null ? ['period' => '1M'] : ['period' => '1M', '_start_date' => $kept]);
})->with([
    'past day' => ['2025-03-10', '2025-03-10', null],
    'today' => [date('Y-m-d'), null, null],
    'none' => ['', null, null],
    'future day' => [date('Y-m-d', strtotime('+1 day')), null, 'The start date cannot be in the future.'],
    'not a day' => ['2025-02-30', null, 'is not a valid date'],
]);

test('the add-ons of a backdated staff order start on its day (CF-1005)', function (): void {
    $addons = [5 => ['selected' => 1, 'period' => '1M'], 6 => ['selected' => 1, '_start_date' => '2020-01-01']];

    expect(Service::staffStartDate(['_start_date' => '2025-03-10', 'addons' => $addons])['addons'])
        ->toBe([5 => ['_start_date' => '2025-03-10', 'selected' => 1, 'period' => '1M'], 6 => ['_start_date' => '2025-03-10', 'selected' => 1]])
        ->and(Service::staffStartDate(['_start_date' => date('Y-m-d'), 'addons' => $addons])['addons'])->toBe($addons);
});

test('createFromCart dates a backdated staff order\'s invoice today, as WHMCS does (accounting sync sends it)', function (): void {
    $cart = createEntity(Cart::class, ['id' => 3, 'currency_id' => 2]);
    $client = createEntity(Client::class, ['id' => 9, 'currency' => 'USD']);
    $currency = createEntity(Currency::class, ['code' => 'USD', 'conversion_rate' => 1.0]);
    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('find')->once()->with(2)->andReturn($currency);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);
    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);
    $product = createEntity(Product::class, ['id' => 5, 'status' => 'enabled', 'type' => 'service', 'setup' => 'manual']);
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->twice()->with(5)->andReturn($product);
    $cartProduct = createEntity(CartProduct::class, ['id' => 13]);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 456;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('saveStatusChange')->once();
    $orderService->shouldReceive('toApiArray')->once()->andReturn(['product_id' => 5, 'total' => 10, 'discount' => 0]);
    $orderService->shouldReceive('approveStaffInvoice')->once()
        ->with(Mockery::on(fn (Model_Invoice $i): bool => $i === $invoice && !str_starts_with((string) $i->created_at, '2025-03-10')), Mockery::any());
    $invoiceService = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceService->shouldReceive('prepareInvoice')->once()->andReturn($invoice);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (Closure $work) => $work());
    $em->shouldReceive('persist')->with(Mockery::type(Order::class))->andReturnUsing(function (Order $order): void {
        (new ReflectionProperty($order, 'id'))->setValue($order, 99);
    });
    $em->shouldReceive('flush');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->once()->with($cart, false, $client)->andReturn(['items' => [['id' => 13]], 'total' => 10]);
    $service->shouldReceive('getCartProducts')->once()->with($cart)->andReturn([$cartProduct]);
    $service->shouldReceive('cartProductToApiArray')->once()->andReturn([
        'product_id' => 5, 'form_id' => null, 'title' => 'Example product', 'type' => 'service',
        'unit' => 'service', 'period' => '1M', 'quantity' => 1, 'price' => 10,
        'discount_price' => 0, 'setup_price' => 0, 'discount_setup' => 0, 'notes' => null, '_start_date' => '2025-03-10',
    ]);
    $service->shouldReceive('isStockAvailable')->once()->with($product, 1)->andReturn(true);
    $di = container();
    $di['db']->shouldReceive('getExistingModelById')->andReturn(cartServiceCreateLegacyClient());
    $di['dbal']->shouldNotReceive('update');
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => match ($name) {
        'currency' => $currencyService,
        'client' => $clientService,
        'Product' => $productService,
        'order', 'Order' => $orderService,
        'Invoice' => $invoiceService,
    });
    $service->setDi($di);

    expect($service->createFromCart($client, null, $cart, ['invoice' => true])[1])->toBe($invoice);
});

// ClientFence: automatic promotions (Promo "Apply automatically") in the cart.
test('an automatic promotion discounts only a cart line it covers, where it takes off at least the line\'s own discount', function (bool $covers, float $related, array $expected): void {
    $cartProduct = new CartProduct();
    (new ReflectionProperty($cartProduct, 'id'))->setValue($cartProduct, 1);
    $cart = new Cart();
    (new ReflectionProperty($cart, 'id'))->setValue($cart, 1);
    $promo = new Promo();
    $promo->setFreeSetup(true);

    $productService = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $productService->shouldNotReceive('findPromoById');
    $productService->shouldReceive('isPromoApplicableToProductById')->andReturn($covers);
    $di = container();
    $di['mod_service'] = $di->protect(fn () => $productService);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getRelatedItemsDiscount')->andReturn($related);
    $serviceMock->shouldReceive('getItemPromoDiscount')->andReturn($covers ? 10.0 : 0.0);
    $serviceMock->setDi($di);
    (new ReflectionProperty(Service::class, 'autoPromo'))->setValue($serviceMock, $promo);

    expect($serviceMock->getProductDiscount($cartProduct, 5, $cart))->toEqual($expected);
})->with([
    'covered: the promotion\'s discount and free setup' => [true, 0.0, [10.0, 5, true]],
    'not covered: the line keeps its own discount' => [false, 3.0, [3.0, 0, false]],
    'covered, but the line\'s own discount is bigger' => [true, 15.0, [15.0, 0, false]],
]);

test('a cart with a code or without a client gets no automatic promotion', function (bool $code, bool $client): void {
    $cart = new Cart();
    (new ReflectionProperty($cart, 'id'))->setValue($cart, 1);
    if ($code) {
        $cart->setPromoId(3);
    }
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldNotReceive('findAutoPromo');
    $di = container();
    $di['mod_service'] = $di->protect(fn () => $productService);
    $service = new Service();
    $service->setDi($di);

    $autoPromo = new ReflectionMethod(Service::class, 'autoPromo');
    expect($autoPromo->invoke($service, $cart, $client ? createEntity(Client::class, ['id' => 7]) : null))->toBeNull();
})->with([
    'a code' => [true, true],
    'no client' => [false, false],
]);

test('the automatic promotion is told which cart lines take one use together (CF-845)', function (): void {
    $cart = new Cart();
    (new ReflectionProperty($cart, 'id'))->setValue($cart, 1);
    $lines = [
        ['hosting', [Service::CART_FAMILY_KEY => 'a']], ['custom', [Service::CART_FAMILY_KEY => 'a']], ['domain', [Service::CART_FAMILY_KEY => 'a']],
        // Two add-ons for a service the client has, and a line of an old cart.
        ['custom', [Service::CART_FAMILY_KEY => 'b', Service::CART_ADDON_FOR_KEY => 8]], ['custom', [Service::CART_FAMILY_KEY => 'c', Service::CART_ADDON_FOR_KEY => 8]], ['custom', []],
    ];
    $items = array_map(static fn (array $line): CartProduct => createEntity(CartProduct::class, ['product_id' => 5, 'config' => json_encode($line[1])]), $lines);
    $products = Mockery::mock(ProductService::class);
    $products->allows('getCartProductViewData')->andReturnUsing(static fn (CartProduct $p): array => ['price' => 2.5, 'quantity' => 2, 'setup_price' => 0, 'options_setup_price' => 0.0, 'type' => $lines[array_search($p, $items, true)][0]]);
    $products->allows('getRelatedProductDiscountByProductId')->andReturn(0.0);
    $seen = [];
    $products->allows('findAutoPromo')->andReturnUsing(static function (Client $client, array $lines) use (&$seen): null {
        $seen = array_column($lines, 'use');
        expect($lines[0]['price'])->toBe(5.0);

        return null;
    });
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getRepository')->with(CartProduct::class)->andReturn(Mockery::mock(ClientFence\Mod\Cart\Repository\CartProductRepository::class, ['findByCartId' => $items]));
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn () => $products);
    $service = new Service();
    $service->setDi($di);
    (new ReflectionMethod(Service::class, 'autoPromo'))->invoke($service, $cart, createEntity(Client::class, ['id' => 7]));

    expect($seen)->toBe(['a', 'a', null, 'order8', 'order8', null]);
});

// ClientFence core patch: an already free domain contributes no saving to automatic promotion ranking.
test('an automatic hosting discount beats a promotion covering the price of an already free domain', function (): void {
    $cart = createEntity(Cart::class, ['id' => 1]);
    $hosting = createEntity(CartProduct::class, ['id' => 1, 'product_id' => 10]);
    $domain = createEntity(CartProduct::class, ['id' => 2, 'product_id' => 11]);
    $promos = Mockery::mock(ClientFence\Mod\Product\Repository\PromoRepository::class);
    $promos->allows('findBy')->andReturn([createPromoEntity(1), createPromoEntity(2)]);
    $products = Mockery::mock(ProductService::class)->makePartial();
    $products->allows('getPromoRepository')->andReturn($promos);
    $products->allows(['isPromoAvailableForClientGroup' => true, 'canClientUsePromo' => true]);
    $products->allows('getCartProductViewData')->with($hosting)->andReturn(['type' => 'hosting', 'price' => 100, 'quantity' => 1, 'setup_price' => 0, 'options_setup_price' => 0.0]);
    $products->allows('getCartProductViewData')->with($domain)->andReturn(['type' => 'domain', 'price' => 20, 'quantity' => 1, 'setup_price' => 0, 'options_setup_price' => 0.0]);
    $products->allows('getRelatedProductDiscountByProductId')->with(11, Mockery::type('array'), [])->andReturn(20.0);
    $products->allows('getProductDiscountById')->andReturnUsing(fn (int $productId, Promo $promo): float => [1 => [11 => 20.0], 2 => [10 => 5.0]][$promo->getId()][$productId] ?? 0.0);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getRepository')->with(CartProduct::class)->andReturn(Mockery::mock(CartProductRepository::class, ['findByCartId' => [$hosting, $domain]]));
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['product' => $products]));
    $products->setDi($di);
    $service = new Service();
    $service->setDi($di);

    expect((new ReflectionMethod(Service::class, 'autoPromo'))->invoke($service, $cart, createEntity(Client::class, ['id' => 7]))?->getId())->toBe(2);
});

test('a typed promo code never takes away a larger free domain (CF-146)', function (float $promoDiscount, bool $applies, float $expected, bool $promoLine): void {
    $cartProductModel = new CartProduct();
    (new ReflectionProperty($cartProductModel, 'id'))->setValue($cartProductModel, 1);
    $modelCart = new Cart();
    (new ReflectionProperty($modelCart, 'id'))->setValue($modelCart, 1);
    $modelCart->setPromoId(1);

    $cartRepo = Mockery::mock(CartRepository::class);
    $cartRepo->shouldReceive('find')->andReturn($modelCart);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Cart::class)->andReturn($cartRepo);
    $di = container();
    $di['em'] = $emMock;
    $productService = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $productService->shouldReceive('findPromoById')->with(1)->andReturn(new Promo());
    $productService->shouldReceive('isPromoApplicableToProductById')->andReturn($applies);
    $di['mod_service'] = $di->protect(fn () => $productService);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    // The domain line's free domain: 1 of 2 years of an 11.99 .com.
    $serviceMock->shouldReceive('getRelatedItemsDiscount')->andReturn(11.99);
    $serviceMock->shouldReceive('getItemPromoDiscount')->andReturn($promoDiscount);
    $serviceMock->setDi($di);

    $result = $serviceMock->getProductDiscount($cartProductModel, 0);

    expect($result[0])->toEqual($expected)
        ->and($result[2])->toBe($promoLine);
})->with([
    'a 10% code keeps the free year' => [2.40, true, 11.99, false],
    'a code for the plan only keeps the free year' => [0.0, false, 11.99, false],
    'a bigger code replaces it' => [15.0, true, 15.0, true],
]);
