<?php

declare(strict_types=1);

use ClientFence\Mod\Cart\Api\Guest as CartGuest;
use ClientFence\Mod\Cart\Entity\Cart;
use ClientFence\Mod\Cart\Repository\CartRepository;
use ClientFence\Mod\Cart\Service as CartService;
use ClientFence\Mod\Currency\Entity\Currency;
use ClientFence\Mod\Currency\Repository\CurrencyRepository;
use ClientFence\Mod\Currency\Service as CurrencyService;
use ClientFence\Mod\Order\Controller\Client;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Tests\Helpers\TestLogger;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\offeringSite;

test('a category store link checks the category through the guest API before rendering', function (): void {
    $di = container();
    $di['api_guest'] = Mockery::mock()
        ->shouldReceive('product_category_get')->once()->with(['slug' => 'missing'])
        ->andThrow(new ClientFence\InformationException('Category not found', null, 404))->getMock();
    $app = Mockery::mock(ClientFence\App::class);
    $app->shouldNotReceive('render');
    $controller = new Client();
    $controller->setDi($di);

    expect(fn () => $controller->get_category($app, 'missing'))->toThrow(ClientFence\InformationException::class, 'Category not found');
});

test('a product order link renders prices in the selected cart currency', function (string $code, int $expected, ?int $clientId, bool $setsCurrency = true): void {
    $di = container();
    $di['request'] = Request::create('/order/starter-hosting?period=1Y&promo=SAVE&currency=' . $code);
    $di['session']->allows('getId')->andReturn('order-session');
    $di['session']->allows('get')->with('client_id')->andReturn($clientId);
    $di['logger'] = new TestLogger();

    $cart = createEntity(Cart::class, ['id' => 1, 'currency_id' => 1]);
    $carts = Mockery::mock(CartRepository::class);
    $carts->allows('findBySessionId')->with('order-session')->andReturn($cart);
    $di['em'] = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['em']->allows('getRepository')->with(Cart::class)->andReturn($carts);

    $usd = createEntity(Currency::class, ['id' => 1, 'code' => 'USD']);
    $eur = createEntity(Currency::class, ['id' => 2, 'code' => 'EUR']);
    $gbp = createEntity(Currency::class, ['id' => 3, 'code' => 'GBP']);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->allows('findOneByCode')->andReturnUsing(fn (string $code): ?Currency => ['USD' => $usd, 'EUR' => $eur, 'GBP' => $gbp][$code] ?? null);
    $currencies->allows('find')->with(1)->andReturn($usd);
    $currencies->allows('getClientCurrencyCode')->with(42)->andReturn('USD');
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->allows('getCurrencyRepository')->andReturn($currencies);
    $cartService = new CartService();
    $cartService->setDi($di);
    $di['mod_service'] = $di->protect(fn (string $name) => ['currency' => $currencyService, 'cart' => $cartService][$name]);
    offeringSite($di, ['currency' => ['USD', 'EUR']]);

    $cartApi = new CartGuest();
    $cartApi->setDi($di);
    $cartApi->setService($cartService);
    $api = Mockery::mock();
    if ($setsCurrency) {
        $api->expects('cart_set_currency')->with(['currency' => $code])->andReturnUsing($cartApi->set_currency(...));
    } else {
        $api->shouldNotReceive('cart_set_currency');
    }
    $api->allows('product_get')->with(['slug' => 'starter-hosting'])->andReturnUsing(fn (): array => [
        'type' => 'hosting',
        'price_starting_from' => $cart->getCurrencyId() * 10,
    ]);
    $api->allows('system_template_exists')->andReturn(false);
    $di['api_guest'] = $api;
    $app = Mockery::mock(ClientFence\App::class);
    $app->expects('render')->with('mod_order_product', ['product' => [
        'type' => 'hosting',
        'price_starting_from' => $expected * 10,
    ]])->andReturn('order page');
    $controller = new Client();
    $controller->setDi($di);

    expect($controller->get_configure_product_by_slug($app, 'starter-hosting'))->toBe('order page');
})->with([
    'offered' => ['EUR', 2, null],
    'not offered' => ['GBP', 1, null],
    'unknown' => ['ZZZ', 1, null],
    'already selected' => ['USD', 1, null, false],
    'signed-in account currency' => ['EUR', 1, 42, false],
]);

test('a missing product order link leaves the cart currency alone', function (string $route, string $key, string $value): void {
    $di = container();
    $di['request'] = Request::create('/order/' . $value . '?currency=EUR');
    $api = Mockery::mock();
    $api->expects('product_get')->with([$key => $value])->andThrow(new ClientFence\InformationException('Product not found', null, 404));
    $api->shouldNotReceive('cart_set_currency');
    $di['api_guest'] = $api;
    $app = Mockery::mock(ClientFence\App::class);
    $controller = new Client();
    $controller->setDi($di);

    expect(fn () => $controller->$route($app, $value))->toThrow(ClientFence\InformationException::class, 'Product not found');
})->with([
    'by ID' => ['get_configure_product', 'id', '999'],
    'by slug' => ['get_configure_product_by_slug', 'slug', 'missing'],
]);
