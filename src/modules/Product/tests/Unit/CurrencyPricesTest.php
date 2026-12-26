<?php

declare(strict_types=1);

/**
 * ClientFence: fixed currency prices (Product\CurrencyPrices) on an in-memory SQLite database.
 *
 * Currencies: USD (default), EGP (rate 51.81), EUR (rate 0.92, no fixed prices). Product 10 costs
 * 10 USD a month (setup 5) and 100 a year; it has a fixed EGP monthly price of 500 (setup 250).
 */

use ClientFence\InformationException;
use ClientFence\Mod\Currency\Entity\Currency;
use ClientFence\Mod\Currency\Repository\CurrencyRepository;
use ClientFence\Mod\Invoice\Api\Admin;
use ClientFence\Mod\Order\Upgrades;
use ClientFence\Mod\Product\CurrencyPrices;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Entity\ProductPayment;
use ClientFence\Mod\Product\Repository\ProductPaymentRepository;
use ClientFence\Mod\Product\Repository\ProductRepository;
use ClientFence\Mod\Product\Service;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\sitePrices;

function currencyPricesDb(): Connection
{
    CurrencyPrices::reset();
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE currency (id INTEGER PRIMARY KEY, code TEXT NOT NULL, conversion_rate REAL NOT NULL, is_default INTEGER NOT NULL DEFAULT 0)');
    $db->executeStatement('CREATE TABLE product_currency_price (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, ref_id INTEGER NOT NULL, currency TEXT NOT NULL, period TEXT NOT NULL,'
        . ' price REAL NULL, setup_price REAL NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (kind, ref_id, currency, period))');
    $db->insert('currency', ['code' => 'USD', 'conversion_rate' => 1, 'is_default' => 1]);
    $db->insert('currency', ['code' => 'EGP', 'conversion_rate' => 51.81]);
    $db->insert('currency', ['code' => 'EUR', 'conversion_rate' => 0.92]);

    return $db;
}

function currencyPricesService(Connection $db): Service
{
    $payment = new ProductPayment();
    $payment->setType(ProductPayment::RECURRENT);
    $payment->setPeriodPricing('m', 10.0, 5.0, true);
    $payment->setPeriodPricing('a', 100.0, 0.0, true);
    foreach (['w', 'q', 'b', 'bia', 'tria'] as $key) {
        $payment->setPeriodPricing($key, 0.0, 0.0, false);
    }
    $repo = Mockery::mock(ProductPaymentRepository::class);
    $repo->shouldReceive('find')->andReturn($payment);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $em->shouldReceive('getRepository')->with(ProductPayment::class)->andReturn($repo);
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['dbal'] = $db;
    $service = new Service();
    $service->setDi($di);

    return $service;
}

function currencyPricesProduct(int $id = 10): Product
{
    $product = (new Product())->setType(Service::CUSTOM)->setProductPaymentId(1);
    (new ReflectionProperty($product, 'id'))->setValue($product, $id);

    return $product;
}

test('fixed prices are saved per currency and period; blank converts; the default currency is never fixed', function (): void {
    $db = currencyPricesDb();
    CurrencyPrices::save($db, 'product', 10, ['egp' => ['1M' => ['price' => '500', 'setup_price' => '250'], '1Y' => ['price' => '', 'setup_price' => '']]]);

    expect(CurrencyPrices::forItem($db, 'product', 10, 'EGP'))->toBe(['1M' => ['price' => 500.0, 'setup_price' => 250.0]])
        ->and(CurrencyPrices::rate($db, 'EGP'))->toBe(51.81)
        // No fixed price in EUR, and USD is the default: both convert.
        ->and(CurrencyPrices::rate($db, 'EUR'))->toBeNull()
        ->and(CurrencyPrices::rate($db, 'USD'))->toBeNull()
        ->and(CurrencyPrices::base($db, 'product', 10, 'EGP', '1M', 'price', 10.0) * 51.81)->toEqualWithDelta(500.0, 1e-9)
        ->and(CurrencyPrices::base($db, 'product', 10, 'EGP', '1Y', 'price', 100.0))->toBe(100.0)
        ->and(CurrencyPrices::base($db, 'product', 10, 'USD', '1M', 'price', 10.0))->toBe(10.0);

    $page = CurrencyPrices::page($db, 'product', 10);
    expect($page['default'])->toBe('USD')
        ->and(array_column($page['currencies'], 'code'))->toBe(['EGP', 'EUR'])
        ->and($page['currencies'][0]['prices'])->toBe(['1M' => ['price' => 500.0, 'setup_price' => 250.0]]);

    // Saving a currency again replaces its rows; a currency left out keeps them.
    CurrencyPrices::save($db, 'product', 10, ['EGP' => ['1Y' => ['price' => '4800']]]);
    CurrencyPrices::save($db, 'product', 10, ['EUR' => []]);
    expect(CurrencyPrices::forItem($db, 'product', 10, 'EGP'))->toBe(['1Y' => ['price' => 4800.0, 'setup_price' => null]]);

    expect(fn () => CurrencyPrices::save($db, 'product', 10, ['USD' => ['1M' => ['price' => '9']]]))->toThrow(InformationException::class)
        ->and(fn () => CurrencyPrices::save($db, 'product', 10, ['GBP' => ['1M' => ['price' => '9']]]))->toThrow(InformationException::class)
        ->and(fn () => CurrencyPrices::save($db, 'product', 10, ['EGP' => ['5Y' => ['price' => '9']]]))->toThrow(InformationException::class)
        ->and(fn () => CurrencyPrices::save($db, 'product', 10, ['EGP' => ['1M' => ['price' => '-1']]]))->toThrow(InformationException::class)
        ->and(fn () => CurrencyPrices::save($db, 'tld', 3, ['EGP' => ['1M' => ['price' => '9']]]))->toThrow(InformationException::class)
        ->and(fn () => CurrencyPrices::save($db, 'option', 3, []))->toThrow(InformationException::class);
    // A failed save changes nothing.
    expect(CurrencyPrices::forItem($db, 'product', 10, 'EGP'))->toBe(['1Y' => ['price' => 4800.0, 'setup_price' => null]]);

    CurrencyPrices::forget($db, 'product', 10);
    expect(CurrencyPrices::forItem($db, 'product', 10, 'EGP'))->toBe([]);
});

test('a TLD has a fixed price per action, without setup fees; a deleted currency drops its prices', function (): void {
    $db = currencyPricesDb();
    CurrencyPrices::save($db, 'tld', 3, ['EGP' => ['register' => ['price' => '950', 'setup_price' => '7'], 'renew' => ['price' => '1000']]]);

    $tld = CurrencyPrices::tld($db, 'EGP', ['id' => 3, 'tld' => '.com', 'price_registration' => '19.00', 'price_renew' => '19.00', 'price_transfer' => '19.00']);
    expect(round($tld['price_registration'] * 51.81, 2))->toBe(950.0)
        ->and(round($tld['price_renew'] * 51.81, 2))->toBe(1000.0)
        ->and($tld['price_transfer'])->toBe(19.0)
        ->and(CurrencyPrices::forItem($db, 'tld', 3, 'EGP')['register']['setup_price'])->toBeNull()
        ->and(CurrencyPrices::tld($db, 'USD', ['id' => 3, 'price_registration' => '19.00'])['price_registration'])->toBe('19.00');

    CurrencyPrices::forgetCurrency($db, 'EGP');
    expect(CurrencyPrices::rate($db, 'EGP'))->toBeNull();
});

test('a product priced in a currency lands on its fixed prices after conversion', function (): void {
    $db = currencyPricesDb();
    CurrencyPrices::save($db, 'product', 10, ['EGP' => ['1M' => ['price' => '500', 'setup_price' => '250']]]);
    $service = currencyPricesService($db);
    $product = currencyPricesProduct();

    // The default currency and a currency without fixed prices keep the service as it is.
    expect($service->inCurrency('USD'))->toBe($service)
        ->and($service->inCurrency('EUR'))->toBe($service)
        ->and($service->inCurrency(null))->toBe($service);

    $egp = $service->inCurrency('egp');
    $monthly = $egp->getProductOrderLineConfig($product, ['period' => '1M']);
    expect(round($monthly['price'] * 51.81, 2))->toBe(500.0)
        ->and(round($monthly['setup_price'] * 51.81, 2))->toBe(250.0)
        // A period without a fixed price converts.
        ->and($egp->getProductOrderLineConfig($product, ['period' => '1Y'])['price'])->toBe(100.0)
        // The service itself is unchanged.
        ->and($service->getProductOrderLineConfig($product, ['period' => '1M'])['price'])->toBe(10.0);

    // The store's pricing and lowest price in that currency.
    $pricing = $egp->getProductPricingArray($product);
    expect(round($pricing['recurrent']['1M']['price'] * 51.81, 2))->toBe(500.0)
        ->and(round($pricing['recurrent']['1M']['setup'] * 51.81, 2))->toBe(250.0)
        ->and($pricing['recurrent']['1Y']['price'])->toBe(100.0)
        ->and(round($egp->getStartingFromPrice($product) * 51.81, 2))->toBe(500.0)
        ->and($service->getProductPricingArray($product)['recurrent']['1M']['price'])->toBe(10.0);

    // The fixed price stays when the rate changes.
    $db->update('currency', ['conversion_rate' => 60.0], ['code' => 'EGP']);
    CurrencyPrices::reset();
    $line = $service->inCurrency('EGP')->getProductOrderLineConfig($product, ['period' => '1M']);
    expect(round($line['price'] * 60.0, 2))->toBe(500.0);
});

test('New Invoice suggests the first enabled price in the client currency on the client site', function (?string $code, float $rate, float $expected, bool $brand): void {
    $db = currencyPricesDb();
    CurrencyPrices::save($db, 'product', 10, ['EGP' => ['1M' => ['price' => '500']]]);
    $products = currencyPricesService($db);
    $di = $products->getDi();
    $repo = Mockery::mock(ProductRepository::class);
    $repo->allows('find')->with(10)->andReturn(currencyPricesProduct());
    $di['em']->allows('getRepository')->with(Product::class)->andReturn($repo);
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->allows('findDefault')->andReturn((new Currency('USD'))->setConversionRate(1.0));
    $currency = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currency->allows('getCurrencyRepository')->andReturn($currencies);
    $services = ['product' => $products, 'currency' => $currency];
    $data = ['product_id' => 10];
    if ($code !== null) {
        $data['client_id'] = 7;
        $di['db'] = Mockery::mock();
        $di['db']->allows('getExistingModelById')->with('Client', 7, 'Client not found')->andReturn(Tests\Helpers\client(['id' => 7, 'currency' => $code]));
        $currencies->allows('findOneByCode')->with($code)->andReturn((new Currency($code))->setConversionRate($rate));
    }
    if ($brand) {
        $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
        $db->insert('client', ['id' => 7, 'site' => 'shop/c']);
        $services['shop'] = sitePrices($di, fn (string $resource, int $id, string $period, string $field, string $currency): ?float => [$period, $field, $currency] === ['1M', 'price', 'EGP'] ? 475.0 : null);
        $services['extension'] = $di['mod_service']('extension');
    }
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService($services));
    $api = new Admin();
    $api->setDi($di);

    expect($api->product_price($data))->toBe(['currency' => $code ?? 'USD', 'price' => $expected]);
    if ($brand) {
        expect(array_unique(array_column($services['shop']->asked, 5)))->toBe(['shop/c']);
    }
})->with([
    'fixed' => ['EGP', 51.81, 500.0, false],
    'converted' => ['EUR', 0.92, 9.2, false],
    'brand overrides fixed' => ['EGP', 51.81, 475.0, true],
    'default' => ['USD', 1.0, 10.0, false],
    'before choosing a client' => [null, 1.0, 10.0, false],
]);

test('upgrades and bulk price updates read the fixed prices of the order currency', function (): void {
    $db = currencyPricesDb();
    $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, product_category_id INTEGER, title TEXT, type TEXT, status TEXT, is_addon INTEGER, config TEXT, upgrades TEXT, product_payment_id INTEGER)');
    $columns = implode(', ', array_map(fn (string $k): string => "{$k}_price REAL NOT NULL DEFAULT 0, {$k}_enabled INTEGER NOT NULL DEFAULT 0", array_keys(Upgrades::PERIODS)));
    $db->executeStatement("CREATE TABLE product_payment (id INTEGER PRIMARY KEY, type TEXT, {$columns})");
    $db->insert('product_payment', ['id' => 1, 'type' => 'recurrent', 'm_price' => 10, 'm_enabled' => 1, 'a_price' => 100, 'a_enabled' => 1]);
    $db->insert('product', ['id' => 10, 'title' => 'Licence', 'type' => 'license', 'status' => 'enabled', 'is_addon' => 0, 'config' => '{}', 'upgrades' => '[]', 'product_payment_id' => 1]);
    CurrencyPrices::save($db, 'product', 10, ['EGP' => ['1Y' => ['price' => '4800']]]);

    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;
    $egp = Upgrades::catalog($di, 10, true, 'EGP');
    expect($egp['prices']['1M'])->toBe(10.0)
        ->and(round($egp['prices']['1Y'] * 51.81, 2))->toBe(4800.0)
        ->and(Upgrades::catalog($di, 10)['prices'])->toBe(['1M' => 10.0, '1Y' => 100.0]);
});

test('a site\'s own prices are shown and billed: in the currency asked, else the default one, else the core\'s', function (): void {
    $db = currencyPricesDb();
    CurrencyPrices::save($db, 'product', 10, ['EGP' => ['1M' => ['price' => '500']]]);
    $service = currencyPricesService($db);
    $shop = sitePrices($service->getDi(), fn (string $resource, int $id, string $period, string $field, string $currency): ?float => [
        'product.1M.price.EUR' => 9.0, 'product.1Y.price.USD' => 90.0, 'tld.renew.price.EUR' => 18.4,
    ]["{$resource}.{$period}.{$field}.{$currency}"] ?? null);
    $product = currencyPricesProduct();
    $eur = $service->inCurrency('EUR');

    expect(round($eur->getProductOrderLineConfig($product, ['period' => '1M'])['price'] * 0.92, 2))->toBe(9.0)
        ->and(round($eur->getProductPricingArray($product)['recurrent']['1M']['price'] * 0.92, 2))->toBe(9.0)
        // No EUR price: the site's USD price, converted.
        ->and($eur->getProductOrderLineConfig($product, ['period' => '1Y'])['price'])->toBe(90.0)
        ->and($eur->getProductPricingArray($product)['recurrent']['1Y']['price'])->toBe(90.0)
        // No site price at all: the core's own, fixed currency prices included.
        ->and($eur->getProductOrderLineConfig($product, ['period' => '1M'])['setup_price'])->toBe(5.0)
        ->and(round($service->inCurrency('EGP')->getProductOrderLineConfig($product, ['period' => '1M'])['price'] * 51.81, 2))->toBe(500.0)
        ->and(round(CurrencyPrices::tld($db, 'EUR', ['id' => 3, 'price_renew' => 15.0, 'price_transfer' => 12.0], $service->getDi())['price_renew'] * 0.92, 2))->toBe(18.4)
        ->and(CurrencyPrices::tld($db, 'EUR', ['id' => 3, 'price_renew' => 15.0, 'price_transfer' => 12.0], $service->getDi())['price_transfer'])->toBe(12.0);

    // An order's work is priced on the order's site, whatever site the request is on.
    $shop->asked = [];
    $service->inCurrency('USD', new ClientFence\Site('https://c.example.test/', 'c.example.test', 'shop/c'))->getProductPrice($product, ['period' => '1M']);
    expect($shop->asked)->toBe([['product', 10, '1M', 'price', 'USD', 'shop/c']]);
});

test('a site module that fails or answers no amount makes the item unavailable, never the core\'s price', function (mixed $answer): void {
    $db = currencyPricesDb();
    $service = currencyPricesService($db);
    sitePrices($service->getDi(), fn (): mixed => $answer instanceof Throwable ? throw $answer : $answer);

    expect(fn () => $service->getProductPrice(currencyPricesProduct(), ['period' => '1M']))->toThrow(ClientFence\SiteUnavailableException::class)
        ->and(fn () => $service->getProductPricingArray(currencyPricesProduct()))->toThrow(ClientFence\SiteUnavailableException::class);
})->with([
    'an exception' => [new RuntimeException('database down')],
    'a negative amount' => [-1.0],
    'a text' => ['9.99'],
    'not finite' => [INF],
    'not a number' => [NAN],
]);

test('upgrades read the prices of the site they are given', function (): void {
    $db = currencyPricesDb();
    $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, product_category_id INTEGER, title TEXT, type TEXT, status TEXT, is_addon INTEGER, config TEXT, upgrades TEXT, product_payment_id INTEGER)');
    $columns = implode(', ', array_map(fn (string $k): string => "{$k}_price REAL NOT NULL DEFAULT 0, {$k}_enabled INTEGER NOT NULL DEFAULT 0", array_keys(Upgrades::PERIODS)));
    $db->executeStatement("CREATE TABLE product_payment (id INTEGER PRIMARY KEY, type TEXT, {$columns})");
    $db->insert('product_payment', ['id' => 1, 'type' => 'recurrent', 'm_price' => 10, 'm_enabled' => 1, 'a_price' => 100, 'a_enabled' => 1]);
    $db->insert('product', ['id' => 10, 'title' => 'Licence', 'type' => 'license', 'status' => 'enabled', 'is_addon' => 0, 'config' => '{}', 'upgrades' => '[]', 'product_payment_id' => 1]);
    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;
    $di['dbal'] = $db;
    $shop = sitePrices($di, fn (string $resource, int $id, string $period): ?float => $period === '1Y' ? 80.0 : null);
    $order = new ClientFence\Site('https://c.example.test/', 'c.example.test', 'shop/c');

    expect(Upgrades::catalog($di, 10, true, 'USD', $order)['prices'])->toBe(['1M' => 10.0, '1Y' => 80.0])
        ->and(array_unique(array_column($shop->asked, 5)))->toBe(['shop/c']);
});

test('an upgrade offers a cycle the site prices though the core\'s amount is 0, as checkout does', function (): void {
    $db = currencyPricesDb();
    $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, product_category_id INTEGER, title TEXT, type TEXT, status TEXT, is_addon INTEGER, config TEXT, upgrades TEXT, product_payment_id INTEGER)');
    $columns = implode(', ', array_map(fn (string $k): string => "{$k}_price REAL NOT NULL DEFAULT 0, {$k}_enabled INTEGER NOT NULL DEFAULT 0", array_keys(Upgrades::PERIODS)));
    $db->executeStatement("CREATE TABLE product_payment (id INTEGER PRIMARY KEY, type TEXT, {$columns})");
    $db->insert('product_payment', ['id' => 1, 'type' => 'recurrent', 'm_price' => 10, 'm_enabled' => 1, 'q_price' => 0, 'q_enabled' => 1, 'a_price' => 0, 'a_enabled' => 1]);
    $db->insert('product', ['id' => 10, 'title' => 'Licence', 'type' => 'license', 'status' => 'enabled', 'is_addon' => 0, 'config' => '{}', 'upgrades' => '[]', 'product_payment_id' => 1]);
    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;
    $di['dbal'] = $db;
    sitePrices($di, fn (string $resource, int $id, string $period): ?float => $period === '1Y' ? 80.0 : null);

    // 3M stays out: 0 at the core and no site price.
    expect(Upgrades::catalog($di, 10, true, 'USD', new ClientFence\Site('https://c.example.test/', 'c.example.test', 'shop/c'))['prices'])->toBe(['1M' => 10.0, '1Y' => 80.0])
        ->and(Upgrades::catalog($di, 10, true, 'USD')['prices'])->toBe(['1M' => 10.0]);
});

test('a fixed price with a comma is refused, not saved as 1.23 (CF-852)', function (string $price): void {
    $db = currencyPricesDb();

    expect(fn () => CurrencyPrices::save($db, 'product', 10, ['EGP' => ['1M' => ['price' => $price]]]))->toThrow(InformationException::class, 'Enter a price of 0 or more')
        ->and(CurrencyPrices::forItem($db, 'product', 10, 'EGP'))->toBe([]);
})->with(['1,234', '19,99', '1,234.50']);

test('a refused price of the TLD or product itself saves none of the fixed prices sent with it (CF-852)', function (): void {
    $db = currencyPricesDb();
    // CurrencyPrices::ensure() makes the missing tables, in MySQL's SQL.
    $tables = json_decode((string) file_get_contents(PATH_MODS . '/Clientfence/schema.json'), true);
    foreach (array_diff(array_keys($tables['tables'] ?? $tables), ['product_currency_price']) as $table) {
        $db->executeStatement('CREATE TABLE ' . $table . ' (id INTEGER)');
    }
    $di = Tests\Helpers\container();
    $di['em'] = Mockery::mock(['getConnection' => $db]);
    $di['mod_service'] = $di->protect(fn (): object => Mockery::mock()->shouldIgnoreMissing());
    $tld = Tests\Helpers\model(Model_Tld::class, ['id' => 3, 'tld' => '.com']);
    $domains = Mockery::mock(ClientFence\Mod\Servicedomain\Service::class)->makePartial();
    $domains->allows('tldFindOneByTld')->andReturn($tld);
    $domains->setDi($di);
    $domainApi = apiEndpoint(new ClientFence\Mod\Servicedomain\Api\Admin());
    $domainApi->setDi($di);
    $domainApi->setService($domains);
    $products = Mockery::mock(Service::class)->makePartial();
    $products->allows('findProductById')->andReturn(Tests\Helpers\createEntity(Product::class, ['id' => 10]));
    $productApi = apiEndpoint(new ClientFence\Mod\Product\Api\Admin());
    $productApi->setDi($di);
    $productApi->setService($products);

    expect(fn () => $domainApi->tld_update(['tld' => '.com', 'price_registration' => '19,99', 'currency_prices' => ['EGP' => ['register' => ['price' => '500']]]]))
        ->toThrow(InformationException::class, 'Domain price must be a non-negative number')
        ->and(fn () => $productApi->update(['id' => 10, 'pricing' => ['type' => 'once', 'once' => ['price' => '19,99']], 'currency_prices' => ['EGP' => ['once' => ['price' => '500']]]]))
        ->toThrow(InformationException::class, 'Price must be a valid number.')
        ->and((int) $db->fetchOne('SELECT COUNT(*) FROM product_currency_price'))->toBe(0);
});
