<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

use ClientFence\Mod\Cart\Entity\Cart;
use ClientFence\Mod\Cart\Entity\CartProduct;
use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Currency\Entity\Currency;
use ClientFence\Mod\Order\Entity\Order;
use ClientFence\Mod\Order\Entity\OrderMeta;
use ClientFence\Mod\Order\Entity\OrderStatus;
use ClientFence\Mod\Product\Entity\Product;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Tools\SchemaTool;
use ClientFence\Doctrine\DriverManagerFactory;
use RedBeanPHP\Facade;

beforeEach(function (): void {
    $this->previousToolboxes = Facade::$toolboxes;
    $this->previousDatabase = Facade::$currentDB;
    Facade::$toolboxes = [];
    $this->sharedProperty = new ReflectionProperty(DriverManagerFactory::class, 'sharedConnection');
    $this->previousConnection = $this->sharedProperty->getValue();
    $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->sharedProperty->setValue(null, $this->connection);
    $this->di = require PATH_ROOT . '/di.php';

    // The production PDO factory also initializes MySQL session settings.
    // Use the shared native PDO for this isolated SQLite fixture.
    $this->di['pdo'] = $this->connection->getNativeConnection();
    $this->di['logger'] = new \ClientFence\Log();
    $this->di['events_manager'] = Mockery::mock(\ClientFence\EventManager::class)->shouldIgnoreMissing();
    $this->db = $this->di['db'];
    Facade::freeze(false);
    $this->em = $this->di['em'];
    $schema = (new SchemaTool($this->em))->getSchemaFromMetadata(array_map(
        fn (string $class) => $this->em->getClassMetadata($class),
        [Order::class, OrderMeta::class, OrderStatus::class, Currency::class, Cart::class, CartProduct::class],
    ));
    // MySQL permits duplicate index names across tables; SQLite does not.
    foreach ($schema->getTables() as $table) {
        foreach ($table->getIndexes() as $index) {
            if (!$index->isPrimary()) {
                $table->renameIndex($index->getName(), $table->getName() . '_' . $index->getName());
            }
        }
    }
    foreach ($schema->toSql($this->connection->getDatabasePlatform()) as $sql) {
        $this->connection->executeStatement($sql);
    }
    $this->connection->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, client_limit INTEGER, is_addon INTEGER)');
    $this->connection->executeStatement('CREATE TABLE client_order_upgrade (id INTEGER PRIMARY KEY, order_id INTEGER, client_id INTEGER, from_product_id INTEGER, to_product_id INTEGER, invoice_id INTEGER, status TEXT)');
    $this->connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
});

afterEach(function (): void {
    Facade::close();
    $this->connection->close();
    $this->sharedProperty->setValue(null, $this->previousConnection);
    Facade::$toolboxes = $this->previousToolboxes;
    Facade::$currentDB = '';
    if ($this->previousDatabase !== '') {
        Facade::selectDatabase($this->previousDatabase);
    }
});

test('database services share the entity manager transaction', function (): void {
    expect($this->di['dbal'])->toBe($this->em->getConnection());
    $order = new Order();
    $order->setStatus(Order::STATUS_PENDING_SETUP);
    $this->em->wrapInTransaction(function () use ($order): void {
        $this->em->persist($order);
        $this->em->flush();
        expect($this->db->getExistingModelById('ClientOrder', $order->getId())->status)
            ->toBe(Order::STATUS_PENDING_SETUP);
    });
});

// ClientFence core patch (di.php): the console (where these tests run) gets the shared connection
// itself; only web requests trace their queries for the debug bar.
test('the PDO factory hands the console the shared connection, untraced', function (): void {
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('setAttribute')->with(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC)->once()->andReturn(true);
    $pdo->shouldReceive('setAttribute')->with(PDO::ATTR_STATEMENT_CLASS, Mockery::type('array'))->andReturn(true);
    $pdo->shouldReceive('exec')->andReturn(0);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getNativeConnection')->once()->andReturn($pdo);
    $this->sharedProperty->setValue(null, $connection);
    $di = require PATH_ROOT . '/di.php';
    $wrapper = $di['pdo'];
    expect($wrapper)->not->toBeInstanceOf(DebugBar\DataCollector\PDO\TraceablePDO::class)
        ->and($wrapper)->toBe($pdo)
        ->and($di['dbal'])->toBe($connection);
});

test('legacy transactions cannot commit the outer Doctrine transaction', function (): void {
    $this->connection->executeStatement('CREATE TABLE transaction_probe (id INTEGER PRIMARY KEY)');
    expect(fn () => $this->em->wrapInTransaction(function (): void {
        $order = new Order();
        $order->setStatus(Order::STATUS_PENDING_SETUP);
        $this->em->persist($order);
        $this->em->flush();
        $this->db->transaction(function (): void {
            $this->db->exec('INSERT INTO transaction_probe VALUES (1)');
        });
        expect($this->connection->getTransactionNestingLevel())->toBe(1);

        throw new RuntimeException('Roll back checkout');
    }))->toThrow(RuntimeException::class, 'Roll back checkout');
    expect((int) $this->connection->fetchOne('SELECT COUNT(*) FROM transaction_probe'))->toBe(0);
    expect((int) $this->connection->fetchOne('SELECT COUNT(*) FROM client_order'))->toBe(0);
});

test('a failed nested legacy transaction rolls back to its savepoint', function (): void {
    $this->connection->executeStatement('CREATE TABLE transaction_probe (id INTEGER PRIMARY KEY)');
    $this->connection->transactional(function (): void {
        $this->db->exec('INSERT INTO transaction_probe VALUES (1)');
        expect(fn () => $this->db->transaction(function (): void {
            $this->db->exec('INSERT INTO transaction_probe VALUES (2)');

            throw new RuntimeException('Nested failure');
        }))->toThrow(RuntimeException::class, 'Nested failure');
        expect($this->connection->getTransactionNestingLevel())->toBe(1);
    });
    expect($this->connection->fetchFirstColumn('SELECT id FROM transaction_probe'))->toBe([1]);
});

test('checkout counts the first cart after sign-in and lets staff exceed the limit', function (bool $staff): void {
    $this->connection->executeStatement('INSERT INTO product VALUES (5, 1, 0)');
    $client = $this->db->dispense('Client');
    $client->currency = 'USD';
    $this->db->store($client);
    $product = Tests\Helpers\createEntity(Product::class, ['id' => 5, 'status' => 'enabled', 'type' => 'custom', 'setup' => 'manual']);
    $product->setClientLimit(1);
    $products = Mockery::mock(ClientFence\Mod\Product\Service::class)->makePartial();
    $products->setDi($this->di);
    $products->allows('findProductById')->with(5)->andReturn($product);
    $products->allows('getProductModuleService')->andReturn(new stdClass());
    $products->allows('isRecurrentProductPricing')->andReturn(false);
    $products->allows('prepareCartProductConfig')->andReturn([]);
    $currency = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currency->allows('getCurrencyRepository->find')->andReturn(new Currency('USD'));
    $orders = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orders->allows('saveStatusChange');
    $orders->allows('toApiArray')->andReturn(['product_id' => 5]);
    $this->di['session'] = Mockery::mock(ClientFence\Session::class)->shouldIgnoreMissing();
    $this->di['session']->allows('get')->with('client_id')->andReturnNull();
    $this->di['mod_service'] = $this->di->protect(Tests\Helpers\moduleService([
        'product' => $products, 'currency' => $currency, 'order' => $orders,
        'client' => Mockery::mock(['isClientTaxable' => false]),
    ]));
    $service = Mockery::mock(ClientFence\Mod\Cart\Service::class)->makePartial();
    $service->setDi($this->di);
    $service->allows('toApiArray')->andReturn(['items' => [['id' => 1]], 'total' => 0]);
    $service->allows('cartProductToApiArray')->andReturn([
        'product_id' => 5, 'form_id' => null, 'title' => 'Free', 'type' => 'custom', 'quantity' => 1,
        'price' => 0, 'discount_price' => 0, 'setup_price' => 0, 'discount_setup' => 0,
    ]);
    $first = Tests\Helpers\createEntity(Cart::class, ['id' => 1, 'currencyId' => 2]);
    $second = Tests\Helpers\createEntity(Cart::class, ['id' => 2, 'currencyId' => 2]);
    expect(fn () => $service->addItem($first, $product, ['quantity' => 2]))->toThrow(ClientFence\InformationException::class, 'limit');
    $service->addItem($first, $product, []);
    $service->addItem($second, $product, []);
    expect(fn () => $service->addItem($first, $product, []))->toThrow(ClientFence\InformationException::class, 'limit');

    $service->createFromCart($client, null, $first);
    if ($staff) {
        $service->createFromCart($client, null, $second, ['invoice' => false]);
    } else {
        expect(fn () => $service->createFromCart($client, null, $second))->toThrow(ClientFence\InformationException::class, 'limit');
    }
    expect((int) $this->connection->fetchOne('SELECT COUNT(*) FROM client_order'))->toBe($staff ? 2 : 1);
})->with([false, true]);

test('a guest can reopen the order page after signing in with the last unit in the cart', function (): void {
    $this->connection->executeStatement('INSERT INTO product VALUES (5, 1, 0)');
    $this->connection->insert('cart', ['id' => 1, 'session_id' => 'shop']);
    $this->connection->insert('cart_product', ['cart_id' => 1, 'product_id' => 5, 'config' => '{}']);
    $this->di['session'] = Mockery::mock(ClientFence\Session::class, ['getId' => 'shop']);
    $this->di['session']->allows('get')->with('client_id')->andReturn(null, 1);
    $cart = Mockery::mock(ClientFence\Mod\Cart\Service::class)->makePartial();
    $cart->setDi($this->di);
    $cart->allows('sessionCurrencyCode')->andReturnNull();
    $this->di['mod_service'] = $this->di->protect(Tests\Helpers\moduleService(['cart' => $cart]));
    $product = Tests\Helpers\createEntity(Product::class, ['id' => 5, 'client_limit' => 1]);
    $products = Mockery::mock(ClientFence\Mod\Product\Service::class)->makePartial();
    $products->setDi($this->di);
    $products->allows('findOneActiveById')->with(5)->andReturn($product);
    $products->allows('toApiArray')->andReturn(['type' => 'custom']);
    $api = new ClientFence\Mod\Product\Api\Guest();
    $api->setDi($this->di);
    $api->setService($products);
    $this->di['api_guest'] = Mockery::mock(['system_template_exists' => false]);
    $this->di['api_guest']->allows('product_get')->andReturnUsing($api->get(...));
    $this->di['request'] = Symfony\Component\HttpFoundation\Request::create('/order/5');
    $controller = new ClientFence\Mod\Order\Controller\Client();
    $controller->setDi($this->di);
    $app = Mockery::mock(ClientFence\App::class);
    $app->shouldReceive('render')->twice()->with('mod_order_product', ['product' => ['type' => 'custom']])->andReturn('order page');

    expect($controller->get_configure_product($app, 5))->toBe('order page')
        ->and($products->productsAtLimit())->toBe([5])
        ->and($controller->get_configure_product($app, 5))->toBe('order page');

    $this->connection->insert('client_order', ['client_id' => 1, 'product_id' => 5, 'status' => 'active', 'quantity' => 1]);
    $app->expects('render')->with('mod_order_index', ['limit_message' => 'You have reached the limit for this product.'])->andReturn('store');
    expect($controller->get_configure_product($app, 5))->toBe('store');
});

test('the store counts open units and only the add-ons of the selected service', function (): void {
    $this->connection->executeStatement('INSERT INTO product VALUES (5, 6, 0), (6, 2, 1)');
    foreach (['active', 'suspended', 'failed_setup', 'pending_setup', 'canceled'] as $status) {
        $this->connection->insert('client_order', ['client_id' => 1, 'product_id' => 5, 'status' => $status, 'quantity' => $status === 'active' ? 2 : 1]);
    }
    $this->connection->insert('client_order', ['client_id' => 1, 'product_id' => 6, 'status' => 'active', 'quantity' => 1, 'group_id' => 'a', 'group_master' => 0]);
    $this->connection->insert('cart', ['id' => 1, 'session_id' => 'shop']);
    $this->connection->insert('cart_product', ['cart_id' => 1, 'product_id' => 5, 'config' => '{}']);
    $this->connection->insert('cart_product', ['cart_id' => 1, 'product_id' => 6, 'config' => '{"__cart_addon_for":1}']);
    $this->di['session'] = Mockery::mock(ClientFence\Session::class, ['get' => 1, 'getId' => 'shop']);
    $cart = new ClientFence\Mod\Cart\Service();
    $cart->setDi($this->di);
    $orders = new ClientFence\Mod\Order\Service();
    $orders->setDi($this->di);
    $this->di['mod_service'] = $this->di->protect(Tests\Helpers\moduleService(['order' => $orders, 'cart' => $cart]));
    $products = new ClientFence\Mod\Product\Service();
    $products->setDi($this->di);
    $parent = $this->db->load('ClientOrder', 1);
    $parent->group_id = 'a';
    $other = $this->db->load('ClientOrder', 2);
    $other->group_id = 'b';

    expect($products->remainingClientLimits(1))->toBe([5 => 1])
        ->and($products->productsAtLimit())->toBe([5])
        ->and($products->productsAtLimit($parent))->toBe([6])
        ->and($products->productsAtLimit($other))->toBe([]);
});

test('free hosting checkout provisions once through the legacy service', function (string $setup, bool $fail): void {
    $legacyClient = $this->db->dispense('Client');
    $legacyClient->currency = 'USD';
    $clientId = $this->db->store($legacyClient);
    $client = new Client();
    (new ReflectionProperty($client, 'id'))->setValue($client, $clientId);
    $client->setCurrency('USD');

    $server = $this->db->dispense('ServiceHostingServer');
    $server->ip = '127.0.0.1';
    $serverId = $this->db->store($server);
    $plan = $this->db->dispense('ServiceHostingHp');
    $plan->name = 'test';
    $planId = $this->db->store($plan);
    // Create the legacy table before checkout, as on a real installation.
    $this->connection->executeStatement('CREATE TABLE service_hosting (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, service_hosting_server_id INTEGER, service_hosting_hp_id INTEGER, panel_org_id TEXT, panel_subscription_id INTEGER, sld TEXT, tld TEXT, ip TEXT, reseller INTEGER, username TEXT, pass TEXT, created_at TEXT, updated_at TEXT)');
    Facade::freeze(true);

    $product = new Product();
    (new ReflectionProperty($product, 'id'))->setValue($product, 5);
    $product->setStatus('enabled');
    $product->setType('hosting');
    $product->setSetup($setup);
    $productService = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $productService->shouldReceive('findProductById')->twice()->with(5)->andReturn($product);
    $productService->shouldReceive('reduceStock')->with(5, 1)->andReturn(true);

    $currency = new Currency('USD');
    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository->find')->with(2)->andReturn($currency);
    $clientService = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clientService->shouldReceive('isClientTaxable')->with($client)->andReturn(false);

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class)->makePartial();
    // API presentation is outside this regression; activation and persistence are real.
    $orderService->shouldReceive('toApiArray')->andReturn(['product_id' => 5, 'total' => 0, 'discount' => 0]);
    $adapter = Mockery::mock(Server_Manager::class);
    $adapter->shouldReceive('getPasswordLength')->andReturn(12);
    $adapter->shouldReceive('createAccount')->once()->andReturnUsing(function () use ($fail): void {
        // CF-430: the panel is called after the checkout committed, so its wait never holds the invoice number lock.
        expect($this->connection->isTransactionActive())->toBeFalse()
            ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM client_order'))->toBe(1);
        if ($fail) {
            throw new RuntimeException('Provisioning unavailable');
        }
    });
    $hostingService = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class)->makePartial();
    $hostingService->shouldReceive('getServerManager')->andReturn($adapter);
    $hostingService->shouldReceive('_getAM')->andReturn([$adapter, new Server_Account()]);
    $this->di['tools'] = new ClientFence\Tools();
    $this->di['mod_service'] = $this->di->protect(fn (string $name) => match (strtolower($name)) {
        'order' => $orderService,
        'product' => $productService,
        'currency' => $currencyService,
        'client' => $clientService,
        'servicehosting' => $hostingService,
        'extension' => Tests\Helpers\extensionServiceWithoutClientfence(),
        default => throw new RuntimeException('Unexpected module ' . $name),
    });
    // Order\Service also resolves the module before calling action_create.
    $module = Mockery::mock(\ClientFence\Module::class);
    $module->shouldReceive('getService')->andReturn($hostingService);
    $this->di['mod'] = $this->di->protect(fn () => $module);
    $orderService->setDi($this->di);
    $hostingService->setDi($this->di);

    $cart = new Cart();
    $cart->setId(3);
    $cart->setCurrencyId(2);
    $cartProduct = new CartProduct();
    $cartService = Mockery::mock(ClientFence\Mod\Cart\Service::class)->makePartial();
    $cartService->shouldReceive('getSessionCart')->andReturn($cart);
    $cartService->shouldReceive('toApiArray')->andReturn(['items' => [['id' => 1]], 'total' => 0]);
    $cartService->shouldReceive('getCartProducts')->andReturn([$cartProduct]);
    $cartService->shouldReceive('isStockAvailable')->andReturn(true);
    $cartService->shouldReceive('cartProductToApiArray')->andReturn([
        'product_id' => 5, 'form_id' => null, 'title' => 'Free hosting', 'type' => 'hosting',
        'unit' => 'service', 'period' => null, 'quantity' => 1, 'price' => 0,
        'discount_price' => 0, 'setup_price' => 0, 'discount_setup' => 0,
        'server_id' => $serverId, 'hosting_plan_id' => $planId, 'sld' => 'example',
        'tld' => '.test', 'username' => 'example',
    ]);
    $cartService->setDi($this->di);
    [$order, $invoice] = $cartService->createFromCart($client);

    expect($invoice)->toBeNull()
        ->and($order->getServiceId())->not->toBeNull()
        ->and($order->getStatus())->toBe($fail ? Order::STATUS_FAILED_SETUP : Order::STATUS_ACTIVE)
        ->and($this->connection->isTransactionActive())->toBeFalse();
    $this->em->clear();
    expect($this->em->find(Order::class, $order->getId())->getStatus())->toBe($order->getStatus());
    if (!$fail) {
        expect($this->db->getExistingModelById('ServiceHosting', $order->getServiceId())->username)->toBe('example');
    } else {
        // The failure is recorded on the committed order, as before.
        expect((int) $this->connection->fetchOne('SELECT COUNT(*) FROM client_order_status WHERE client_order_id = ? AND status = ? AND notes LIKE ?', [$order->getId(), Order::STATUS_FAILED_SETUP, 'Order could not be activated after checkout due to error: %']))
            ->toBe(1);
    }
})->with([
    'after order' => [ClientFence\Mod\Product\Service::SETUP_AFTER_ORDER, false],
    'after payment with zero total' => [ClientFence\Mod\Product\Service::SETUP_AFTER_PAYMENT, false],
    'provisioning failure' => [ClientFence\Mod\Product\Service::SETUP_AFTER_ORDER, true],
]);
