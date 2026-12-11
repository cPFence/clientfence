<?php

declare(strict_types=1);

/**
 * ClientFence: the cart on a site that limits its products and currencies (ClientFence\Site::visible()): a cart filled
 * before is checked again at checkout, the currency switcher takes only the site's currencies, and a new cart starts in
 * one the site offers.
 */

use ClientFence\Mod\Cart\Entity\Cart;
use ClientFence\Mod\Cart\Entity\CartProduct;
use ClientFence\Mod\Cart\Repository\CartRepository;
use ClientFence\Mod\Cart\Service;
use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Currency\Entity\Currency;
use ClientFence\Mod\Currency\Repository\CurrencyRepository;
use ClientFence\Mod\Currency\Service as CurrencyService;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Service as ProductService;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\offeringSite;

/** Checks out a USD cart holding product 5 for a client whose own currency is `$clientCurrency`, on a site offering `$offers`. */
function siteOffersCheckout(?string $clientCurrency, array $offers): void
{
    $cart = createEntity(Cart::class, ['id' => 3, 'currency_id' => 2]);
    $client = createEntity(Client::class, ['id' => 9, 'currency' => $clientCurrency]);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->allows('find')->with(2)->andReturn(createEntity(Currency::class, ['code' => 'USD', 'conversion_rate' => 1.0]));
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->allows('getCurrencyRepository')->andReturn($currencies);
    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->allows('isClientTaxable')->andReturn(false);
    $products = Mockery::mock(ProductService::class);
    $products->allows('findProductById')->with(5)->andReturn(createEntity(Product::class, ['id' => 5, 'status' => 'enabled', 'type' => 'custom']));
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->allows('wrapInTransaction')->andReturnUsing(fn (Closure $work) => $work());
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('getSessionCart')->andReturn($cart);
    $service->allows('toApiArray')->andReturn(['items' => [['id' => 13]], 'total' => 10]);
    $service->allows('getCartProducts')->andReturn([createEntity(CartProduct::class, ['id' => 13])]);
    $service->allows('cartProductToApiArray')->andReturn([
        'product_id' => 5, 'form_id' => null, 'title' => 'Mailbox', 'type' => 'custom', 'unit' => 'service', 'period' => '1M',
        'quantity' => 1, 'price' => 10, 'discount_price' => 0, 'setup_price' => 0, 'discount_setup' => 0, 'notes' => null,
        'recurring_price' => 10, 'recurring_discount' => 0,
    ]);
    $legacy = new Model_Client();
    $legacy->loadBean(new Tests\Helpers\DummyBean());
    $legacy->currency = $clientCurrency;
    $di = container();
    $di['db']->allows('getExistingModelById')->andReturn($legacy);
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => match (strtolower($name)) {
        'currency' => $currencyService,
        'client' => $clientService,
        'product' => $products,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });
    offeringSite($di, $offers);
    $service->setDi($di);

    $service->createFromCart($client);
}

test('a checkout refuses a cart filled before with a product the site no longer offers', function (): void {
    expect(fn () => siteOffersCheckout('USD', ['product' => [9]]))
        ->toThrow(ClientFence\InformationException::class, 'Unable to complete order. One or more of the selected products are invalid.');
});

test('a checkout refuses a currency the site does not offer, unless it is the client\'s own', function (?string $clientCurrency, string $error): void {
    expect(fn () => siteOffersCheckout($clientCurrency, ['currency' => ['EUR'], 'product' => []]))
        ->toThrow(ClientFence\InformationException::class, $error);
})->with([
    'a new client' => [null, 'Currency not found'],
    // The client's own currency passes; the product check after it stops the checkout here.
    'a client who orders in USD' => ['USD', 'Unable to complete order. One or more of the selected products are invalid.'],
]);

test('the currency switcher takes only a currency the site offers', function (): void {
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->allows('findOneByCode')->with('USD')->andReturn(createEntity(Currency::class, ['code' => 'USD']));
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->allows('getCurrencyRepository')->andReturn($currencies);
    $cart = Mockery::mock(Service::class);
    $cart->shouldNotReceive('changeCartCurrency');
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name) => $currencyService);
    offeringSite($di, ['currency' => ['EUR']]);
    $api = new ClientFence\Mod\Cart\Api\Guest();
    $api->setDi($di);
    $api->setService($cart);

    expect(fn () => $api->set_currency(['currency' => 'USD']))->toThrow(ClientFence\InformationException::class, 'Currency not found');
});

test('a new cart on a site that does not offer the default currency starts in the first one it offers', function (?array $offered, string $code): void {
    $currency = fn (int $id, string $code): Currency => createEntity(Currency::class, ['id' => $id, 'code' => $code]);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->allows('findDefault')->andReturn($currency(1, 'USD'));
    $currencies->allows('findOneByCode')->andReturnUsing(fn (string $code): ?Currency => ['EUR' => $currency(2, 'EUR'), 'GBP' => $currency(3, 'GBP')][$code] ?? null);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->allows('getCurrencyRepository')->andReturn($currencies);
    $carts = Mockery::mock(CartRepository::class);
    $carts->allows('findBySessionId')->andReturn(null);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->allows('getRepository')->with(Cart::class)->andReturn($carts);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name) => $currencyService);
    if ($offered !== null) {
        offeringSite($di, ['currency' => $offered]);
    }
    $service = new Service();
    $service->setDi($di);

    expect($service->getSessionCart('session-1')->getCurrencyId())->toBe(['USD' => 1, 'EUR' => 2, 'GBP' => 3][$code]);
})->with([
    'no site module' => [null, 'USD'],
    'a site that offers the default' => [['GBP', 'USD'], 'USD'],
    'a site without it' => [['CAD', 'EUR', 'GBP'], 'EUR'],
]);

test('a signed-in client without a currency of their own starts a new cart in the site\'s currency, as a guest does', function (?string $own, string $code): void {
    $currency = fn (int $id, string $code): Currency => createEntity(Currency::class, ['id' => $id, 'code' => $code]);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->allows('findDefault')->andReturn($currency(1, 'USD'));
    $currencies->allows('getClientCurrencyCode')->with(9)->andReturn($own);
    $currencies->allows('findOneByCode')->andReturnUsing(fn (string $code): ?Currency => ['EUR' => $currency(2, 'EUR'), 'GBP' => $currency(3, 'GBP')][$code] ?? null);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->allows('getCurrencyRepository')->andReturn($currencies);
    $carts = Mockery::mock(CartRepository::class);
    $carts->allows('findBySessionId')->andReturn(null);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->allows('getRepository')->with(Cart::class)->andReturn($carts);
    $di = container();
    $di['em'] = $em;
    $di['session']->allows('get')->with('client_id')->andReturn(9);
    $di['mod_service'] = $di->protect(fn (string $name) => $currencyService);
    offeringSite($di, ['currency' => ['EUR']]);
    $service = new Service();
    $service->setDi($di);

    expect($service->getSessionCart('session-1')->getCurrencyId())->toBe(['EUR' => 2, 'GBP' => 3][$code]);
})->with([
    'no currency of their own' => [null, 'EUR'],
    'their own currency' => ['GBP', 'GBP'],
]);

test('a cart in a currency staff since keep for payments only moves to the default one, unless it is the client\'s own (CF-420)', function (?string $own, int $expected): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE currency (code TEXT, is_default INTEGER, in_store INTEGER NOT NULL DEFAULT 1)');
    $db->executeStatement("INSERT INTO currency (code, is_default, in_store) VALUES ('USD', 1, 1), ('EGP', 0, 0)");
    $currency = fn (int $id, string $code): Currency => createEntity(Currency::class, ['id' => $id, 'code' => $code]);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->allows('find')->with(2)->andReturn($currency(2, 'EGP'));
    $currencies->allows('findDefault')->andReturn($currency(1, 'USD'));
    $currencies->allows('getClientCurrencyCode')->with(9)->andReturn($own);
    $currencies->allows('findOneByCode')->with('EGP')->andReturn($currency(2, 'EGP'));
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->allows('getCurrencyRepository')->andReturn($currencies);
    $carts = Mockery::mock(CartRepository::class);
    $carts->allows('findBySessionId')->andReturn(createEntity(Cart::class, ['id' => 3, 'currency_id' => 2]));
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->allows('getRepository')->with(Cart::class)->andReturn($carts);
    $di = container();
    $di['dbal'] = $db;
    $di['em'] = $em;
    $di['session']->allows('get')->with('client_id')->andReturn($own === null ? null : 9);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (string $name) => $currencyService);
    $service = new Service();
    $service->setDi($di);

    expect($service->getSessionCart('session-1')->getCurrencyId())->toBe($expected);
})->with([
    'a guest' => [null, 1],
    'a client who orders in it' => ['EGP', 2],
]);
