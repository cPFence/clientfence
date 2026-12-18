<?php

declare(strict_types=1);

/**
 * ClientFence: add-ons ordered for a client's service (Order\AddonOrders): which add-ons the service offers, and the
 * part of a period the first invoice charges (to the service's due date).
 */

use ClientFence\Mod\Order\AddonOrders;
use ClientFence\Mod\Product\Entity\Product;

use function Tests\Helpers\container;
use function Tests\Helpers\moduleService;

/**
 * A service on product 1 with add-on 2 (monthly), 3 (yearly only) and 4 (one time). `$siteMonthly`: add-on 2's monthly
 * price (or what pricing it throws) on the site with that key, as Site::current() has it.
 */
function addonOrdersDi(bool $parentIsAddon = false, array $siteMonthly = []): Pimple\Container
{
    $di = container();
    $product = fn (int $id, bool $addon = false): Product => Mockery::mock(Product::class, [
        'getId' => $id,
        'getProductCategoryId' => 1,
        'isAddon' => $addon,
        'getType' => $id === 4 ? 'example' : 'custom',
    ]);
    [$monthly, $yearly, $once] = [$product(2, true), $product(3, true), $product(4, true)];
    $products = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $products->shouldReceive('findProductById')->with(1)->andReturn($product(1, $parentIsAddon));
    $products->shouldReceive('getProductAddons')->andReturn([$monthly, $yearly, $once]);
    $products->shouldReceive('isRecurrentProductPricing')->andReturnUsing(fn (Product $p): bool => $p !== $once);
    $products->shouldReceive('isProductPeriodEnabled')->andReturnUsing(fn (Product $p, string $period): bool => $p === $monthly ? $period === '1M' : $period === '1Y');
    $products->shouldReceive('inCurrency')->andReturnSelf();
    $products->shouldReceive('toAddonArray')->andReturnUsing(function (Product $p) use ($once, $di, $siteMonthly): array {
        $monthly = $siteMonthly[ClientFence\Site::current($di)->key] ?? 10;
        if ($monthly instanceof Throwable) {
            throw $monthly;
        }

        return ['title' => 'Add-on ' . $p->getId(), 'description' => '', 'pricing' => $p === $once
            ? ['type' => 'once', 'once' => ['price' => 4, 'setup' => 0]]
            : ['type' => 'recurrent', 'recurrent' => ['1M' => ['price' => $monthly, 'setup' => 1]]]];
    });
    // Prices come in default-currency terms; the service is billed in EGP at 50.
    $currencies = Mockery::mock(['getCurrencyRepository' => Mockery::mock(['getRateByCode' => 50.0])]);

    $db = Mockery::mock(Doctrine\DBAL\Connection::class);
    $db->shouldReceive('fetchAssociative')->andReturn(false); // no plan change: periods count from the due date
    $di['em'] = Mockery::mock(['getConnection' => $db]);
    $di['mod_service'] = $di->protect(moduleService(['currency' => $currencies, 'product' => $products]));

    return $di;
}

function addonOrdersService(string $status = 'active', string $expires = '+15 days'): Model_ClientOrder
{
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $order->product_id = 1;
    $order->status = $status;
    $order->period = '1M';
    $order->currency = 'EGP';
    $order->expires_at = date('Y-m-d 12:00:00', strtotime($expires));
    $order->activated_at = null;

    return $order;
}

test('a service offers its add-ons priced for its cycle or once, and only while it runs', function (): void {
    expect(array_keys(AddonOrders::products(addonOrdersDi(), addonOrdersService())))->toBe([2, 4])
        ->and(AddonOrders::products(addonOrdersDi(), addonOrdersService('suspended')))->toBe([])
        ->and(AddonOrders::products(addonOrdersDi(), addonOrdersService('active', '-1 day')))->toBe([])
        // An add-on is not offered add-ons of its own.
        ->and(AddonOrders::products(addonOrdersDi(true), addonOrdersService()))->toBe([])
        ->and(fn () => AddonOrders::offered(addonOrdersDi(), addonOrdersService(), 3))
        ->toThrow(ClientFence\InformationException::class, 'This add-on cannot be ordered for this service.');
});

test('a service on a Free product takes the add-ons priced once or free, not the recurring ones', function (): void {
    // CF-585 (GitHub #159): no cycle or due date to bill a recurring add-on to.
    $di = addonOrdersDi();
    $di['em']->getConnection()->shouldReceive('fetchOne')->andReturn('free');
    $order = addonOrdersService();
    $order->period = null;
    $order->expires_at = null;

    expect(array_keys(AddonOrders::products($di, $order)))->toBe([4])
        ->and(AddonOrders::offers($di, $order))->toMatchArray([['id' => 4, 'title' => 'Add-on 4', 'description' => '', 'period' => null, 'price' => 200.0, 'setup' => 0.0, 'now' => 200.0, 'due' => null, 'servers' => 0]]);
});

test('a service excludes an add-on with a switched-off service module', function (): void {
    $di = addonOrdersDi();
    $di['request_cache'] = new ArrayObject(['module_manifests' => ['serviceexample' => [], 'servicecustom' => []]]);

    expect(array_keys(AddonOrders::products($di, addonOrdersService())))->toBe([2]);
});

test('a service offers only the add-ons its client\'s site offers (ClientFence\\Site::visible())', function (): void {
    $di = addonOrdersDi();
    Tests\Helpers\offeringSite($di, ['product' => [1, 4]]);

    expect(array_keys(AddonOrders::products($di, addonOrdersService())))->toBe([4]);
});

test('the first invoice charges the days left to the service due date', function (): void {
    $order = addonOrdersService();
    // The month that ends on the due date, keeping its day (31 March starts on 28 February).
    $expiry = new DateTimeImmutable(substr((string) $order->expires_at, 0, 10));
    $start = $expiry->modify('first day of last month');
    $start = $start->setDate((int) $start->format('Y'), (int) $start->format('m'), min((int) $expiry->format('d'), (int) $start->format('t')));
    $days = (int) $start->diff($expiry)->days;

    expect(AddonOrders::factor(addonOrdersDi(), $order))->toBe(15 / $days);
});

test('a service renewed ahead charges its add-on for every day to the due date, beyond one period', function (): void {
    // The renewal was paid early: the add-on runs 45 days to the service's due date, so it is charged for 45 days.
    $order = addonOrdersService('active', '+45 days');
    $expiry = new DateTimeImmutable(substr((string) $order->expires_at, 0, 10));
    $start = $expiry->modify('first day of last month');
    $start = $start->setDate((int) $start->format('Y'), (int) $start->format('m'), min((int) $expiry->format('d'), (int) $start->format('t')));

    expect(AddonOrders::factor(addonOrdersDi(), $order))->toBe(45 / (int) $start->diff($expiry)->days);
});

test('offers are priced in the service currency, the first charge to its due date', function (): void {
    $order = addonOrdersService();
    $factor = AddonOrders::factor(addonOrdersDi(), $order);
    $offers = AddonOrders::offers(addonOrdersDi(), $order);

    expect(array_column($offers, 'price', 'id'))->toBe([2 => 500.0, 4 => 200.0])
        ->and(array_column($offers, 'setup', 'id'))->toBe([2 => 50.0, 4 => 0.0])
        ->and(array_column($offers, 'now', 'id'))->toBe([2 => round(500 * $factor, 2), 4 => 200.0]);
});

test('an add-on of a prorata service is charged over the period from the prorata day', function (): void {
    // CF-145: day 31, due 30 April: the period is 31 March to 30 April (30 days), not from 30 March.
    $order = addonOrdersService();
    $order->expires_at = '2027-04-30 12:00:00';
    $order->activated_at = '2027-01-15 12:00:00';
    $order->config = json_encode(['prorata_day' => 31]);
    $anchor = ClientFence\Mod\Order\Upgrades::anchorFor(addonOrdersDi(), $order);

    expect($anchor)->toBe('2027-03-31')
        ->and(ClientFence\Mod\Order\Proration::daysTotal('1M', (string) $order->expires_at, $anchor, true))->toBe(30);
});

test('staff see the add-on prices of the client\'s site, where create_many bills them; none while it cannot price them', function (): void {
    $priced = function (array $siteMonthly): array {
        $di = addonOrdersDi(false, $siteMonthly);
        Tests\Helpers\offeringSite($di, []);
        // The client's own site is site B.
        $di['dbal'] = Mockery::mock(['fetchOne' => 'shop/b']);
        $order = addonOrdersService();
        $order->client_id = 5;
        $di['db'] = Mockery::mock(['getExistingModelById' => $order]);
        $api = new ClientFence\Mod\Order\Api\Admin();
        $api->setDi($di);

        return array_column($api->addon_offers(['id' => 7]), 'price', 'id');
    };

    expect($priced(['shop/b' => 12]))->toBe([2 => 600.0, 4 => 200.0])
        ->and($priced(['shop/b' => new ClientFence\SiteUnavailableException('no price')]))->toBe([]);
});
