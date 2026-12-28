<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Entity\ProductCategory;
use ClientFence\Mod\Product\Entity\ProductPayment;
use ClientFence\Mod\Product\Entity\Promo;
use ClientFence\Mod\Product\Entity\PromoRedemption;
use ClientFence\Mod\Product\Repository\ProductCategoryRepository;
use ClientFence\Mod\Product\Repository\ProductPaymentRepository;
use ClientFence\Mod\Product\Repository\ProductRepository;
use ClientFence\Mod\Product\Repository\PromoRedemptionRepository;
use ClientFence\Mod\Product\Repository\PromoRepository;
use ClientFence\Mod\Product\Service;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\extensionServiceWithoutClientfence;
use function Tests\Helpers\moduleService;

function productTestCreateProductEntity(int $id): Product
{
    $product = new Product();
    $reflection = new ReflectionProperty($product, 'id');
    $reflection->setValue($product, $id);

    return $product;
}

function productTestCreatePromoEntity(int $id): Promo
{
    $promo = new Promo();
    $reflection = new ReflectionProperty($promo, 'id');
    $reflection->setValue($promo, $id);

    return $promo;
}

function productTestCreateProductCategoryEntity(int $id): ProductCategory
{
    $category = new ProductCategory();
    $reflection = new ReflectionProperty($category, 'id');
    $reflection->setValue($category, $id);

    return $category;
}

function productTestCreateProductPaymentEntity(int $id): ProductPayment
{
    $productPayment = new ProductPayment();
    $reflection = new ReflectionProperty($productPayment, 'id');
    $reflection->setValue($productPayment, $id);

    return $productPayment;
}

function productTestCreateTldModel(array $properties = []): Model_Tld
{
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    foreach ($properties as $name => $value) {
        $tld->$name = $value;
    }

    return $tld;
}

function productTestCreateInvoiceModel(int $id): Model_Invoice
{
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = $id;

    return $invoice;
}

test('a period-restricted promotion does not apply to a one-time cart line', function (): void {
    $promo = productTestCreatePromoEntity(1)->setPeriods('["1M"]');
    $product = productTestCreateProductEntity(5);

    expect((new Service())->isPromoApplicableToProduct($promo, $product, ['quantity' => 1]))->toBeFalse();
});

function productTestCreateEntityManagerWithRepositories(
    ?ProductRepository $productRepo = null,
    ?ProductPaymentRepository $paymentRepo = null,
    ?Product $persistedProduct = null,
    ?ProductPayment $persistedPayment = null,
    ?ProductCategoryRepository $categoryRepo = null,
    ?ProductCategory $persistedCategory = null,
): object {
    return new class($productRepo, $paymentRepo, $persistedProduct, $persistedPayment, $categoryRepo, $persistedCategory) {
        public int $flushCalls = 0;

        public function __construct(
            private readonly ?ProductRepository $productRepo,
            private readonly ?ProductPaymentRepository $paymentRepo,
            private readonly ?Product $persistedProduct,
            private readonly ?ProductPayment $persistedPayment,
            private readonly ?ProductCategoryRepository $categoryRepo,
            private readonly ?ProductCategory $persistedCategory,
        ) {
        }

        public function getRepository(string $class): object
        {
            return match ($class) {
                Product::class => $this->productRepo ?? throw new RuntimeException('Product repository not configured'),
                ProductPayment::class => $this->paymentRepo ?? throw new RuntimeException('ProductPayment repository not configured'),
                ProductCategory::class => $this->categoryRepo ?? throw new RuntimeException('ProductCategory repository not configured'),
                default => throw new RuntimeException('Unexpected repository ' . $class),
            };
        }

        public function persist(object $entity): void
        {
            if ($entity instanceof Product && $this->persistedProduct instanceof Product) {
                $reflection = new ReflectionProperty($entity, 'id');
                $reflection->setValue($entity, $this->persistedProduct->getId());
            }

            if ($entity instanceof ProductPayment && $this->persistedPayment instanceof ProductPayment) {
                $reflection = new ReflectionProperty($entity, 'id');
                $reflection->setValue($entity, $this->persistedPayment->getId());
            }

            if ($entity instanceof ProductCategory && $this->persistedCategory instanceof ProductCategory) {
                $reflection = new ReflectionProperty($entity, 'id');
                $reflection->setValue($entity, $this->persistedCategory->getId());
            }
        }

        public function remove(object $entity): void
        {
        }

        public function flush(): void
        {
            ++$this->flushCalls;
        }

        public function refresh(object $entity): void
        {
            // Stock is decremented with a direct UPDATE, so nothing to re-read in the stub.
        }
    };
}

function productTestCreateProductPaymentEntityManager(ProductPaymentRepository $paymentRepo): object
{
    return new class($paymentRepo) {
        public int $flushCalls = 0;

        public function __construct(private readonly ProductPaymentRepository $paymentRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->paymentRepo;
        }

        public function persist(object $entity): void
        {
        }

        public function flush(): void
        {
            ++$this->flushCalls;
        }
    };
}

function productTestCreateDomainPricingDbalConnection(): Connection
{
    $connection = DriverManager::getConnection([
        'driver' => 'pdo_sqlite',
        'memory' => true,
    ]);

    $connection->executeStatement('CREATE TABLE tld_registrar (id INTEGER PRIMARY KEY, name TEXT)');
    $connection->executeStatement('CREATE TABLE tld (
        id INTEGER PRIMARY KEY,
        tld_registrar_id INTEGER,
        tld TEXT,
        price_registration NUMERIC,
        price_renew NUMERIC,
        price_transfer NUMERIC,
        allow_register INTEGER,
        allow_transfer INTEGER,
        active INTEGER,
        min_years INTEGER,
        periods TEXT
    )');
    $connection->executeStatement("INSERT INTO tld_registrar (id, name) VALUES (1, 'Registrar A')");
    $connection->executeStatement("INSERT INTO tld (id, tld_registrar_id, tld, price_registration, price_renew, price_transfer, allow_register, allow_transfer, active, min_years, periods) VALUES (1, 1, '.com', 10.00, 12.00, 14.00, 1, 1, 1, 1, '1,2,5')");
    $connection->executeStatement("INSERT INTO tld (id, tld_registrar_id, tld, price_registration, price_renew, price_transfer, allow_register, allow_transfer, active, min_years, periods) VALUES (2, 1, '.net', 11.00, 13.00, 15.00, 1, 1, 0, 1, NULL)");
    $connection->executeStatement("INSERT INTO tld (id, tld_registrar_id, tld, price_registration, price_renew, price_transfer, allow_register, allow_transfer, active, min_years, periods) VALUES (3, 1, '.org', 9.00, 11.00, 13.00, 1, 1, 1, 1, NULL)");

    return $connection;
}

function productTestCreateProductOrderDbalConnection(): Connection
{
    $connection = DriverManager::getConnection([
        'driver' => 'pdo_sqlite',
        'memory' => true,
    ]);

    $connection->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, product_id INTEGER)');
    $connection->executeStatement('INSERT INTO client_order (id, product_id) VALUES (11, 7)');
    $connection->executeStatement('INSERT INTO client_order (id, product_id) VALUES (12, 8)');

    return $connection;
}

function productTestCreateDomainTldServiceMock(Model_Tld $tld): Mockery\MockInterface
{
    $tldService = Mockery::mock(ClientFence\Mod\Servicedomain\ServiceTld::class);
    $tldService->shouldReceive('findOneByTld')->atLeast()->once()->with('.com')->andReturn($tld);

    return $tldService;
}

test('get pairs', function (): void {
    $service = new Service();
    $data = [
        'type' => 'domain',
        'products_only' => true,
        'active_only' => true,
    ];

    $execArray = [
        [
            'id' => 1,
            'title' => 'title4test',
        ],
    ];

    $expectArray = [
        '1' => 'title4test',
    ];

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('getPairs')->once()->with($data)->andReturn($expectArray);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);

    $service->setDi($di);

    $result = $service->getPairs($data);
    expect($result)->toBeArray();
    expect($result)->toEqual($expectArray);
});

test('to api array', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getStartingFromPrice')->atLeast()->once();
    $serviceMock->shouldReceive('getUpgradablePairs')->atLeast()->once();
    $productPaymentArray = [
        'type' => 'free',
        ProductPayment::FREE => ['price' => 0, 'setup' => 0],
        ProductPayment::ONCE => ['price' => 1, 'setup' => 10],
        ProductPayment::RECURRENT => [],
    ];
    $serviceMock->shouldReceive('toProductPaymentApiArray')->atLeast()->once()->andReturn($productPaymentArray);

    $model = productTestCreateProductEntity(1)
        ->setProductCategoryId(1)
        ->setProductPaymentId(2)
        ->setConfig('{}');

    $modelProductCategory = productTestCreateProductCategoryEntity(1)->setTitle('Category');

    $modelProductPayment = new ProductPayment();

    $paymentRepo = Mockery::mock(ProductPaymentRepository::class);
    $paymentRepo->shouldReceive('find')->once()->with(2)->andReturn($modelProductPayment);

    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('findById')->once()->with(1)->andReturn($modelProductCategory);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, $paymentRepo, null, null, $categoryRepo);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $serviceMock);

    $serviceMock->setDi($di);

    $result = $serviceMock->toApiArray($model, true, createEntity(ClientFence\Mod\Staff\Entity\Admin::class));
    expect($result)->toBeArray();
});

test('a paused add-on is hidden from the store and visible to staff', function (): void {
    $product = productTestCreateProductEntity(1)->setType(Service::HOSTING)->setProductPaymentId(1)->setAddons('[2]');
    $addon = productTestCreateProductEntity(2)->setType(Service::CUSTOM)->setProductPaymentId(2)->setIsAddon(true);
    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('findAddonsByIds')->andReturn([$addon]);
    $paymentRepo = Mockery::mock(ProductPaymentRepository::class);
    $paymentRepo->shouldReceive('find')->andReturn((new ProductPayment())->setType(ProductPayment::FREE));
    $custom = Mockery::mock();
    $custom->shouldReceive('orderable')->once()->andReturn(false);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo, $paymentRepo);
    $di['request_cache'] = new ArrayObject(['module_manifests' => ['servicecustom' => ['service' => ['orderable' => true]]]]);
    $di['mod_service'] = $di->protect(moduleService(['servicecustom' => $custom]));
    $service = new Service();
    $service->setDi($di);

    expect($service->toApiArray($product)['addons'])->toBe([])
        ->and(array_column($service->toApiArray($product, true, createEntity(ClientFence\Mod\Staff\Entity\Admin::class))['addons'], 'id'))->toBe([2]);
});

test('a product type of one unit per order offers no quantity selection', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getStartingFromPrice');
    $serviceMock->shouldReceive('toProductPaymentApiArray')->andReturn(['type' => 'free']);
    $paymentRepo = Mockery::mock(ProductPaymentRepository::class);
    $paymentRepo->shouldReceive('find')->andReturn(new ProductPayment());
    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, $paymentRepo);
    $serviceMock->setDi($di);

    $model = productTestCreateProductEntity(1)->setProductPaymentId(2)->setConfig('{}')->setAllowQuantitySelect(true);

    expect($serviceMock->toApiArray($model->setType('dnshosting'))['allow_quantity_select'])->toBeFalse()
        ->and($serviceMock->toApiArray($model->setType('custom'))['allow_quantity_select'])->toBeTrue();
});

test('get types', function (): void {
    $service = new Service();
    $modArray = [
        'servicecustomtest',
    ];

    $expectedArray = [
        'custom' => 'Custom',
        'license' => 'License',
        'downloadable' => 'Downloadable',
        'hosting' => 'Hosting',
        'domain' => 'Domain',
        'dnshosting' => 'DNS hosting',
    ];

    $expectedArray['customtest'] = 'Customtest';

    $extensionServiceMock = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $extensionServiceMock->shouldReceive('getInstalledMods')->atLeast()->once()->andReturn($modArray);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $extensionServiceMock);
    // Built-in service modules are labelled with the name in their manifest; an unreadable manifest falls back to the ID.
    $di['mod'] = $di->protect(function (string $id): Mockery\MockInterface {
        $module = Mockery::mock(ClientFence\Module::class);
        $id === 'servicednshosting'
            ? $module->shouldReceive('getManifest')->andReturn(['name' => 'DNS hosting'])
            : $module->shouldReceive('getManifest')->andThrow(new ClientFence\InformationException('Missing manifest file for the :mod module.'));

        return $module;
    });

    $service->setDi($di);
    $result = $service->getTypes();
    expect($result)->toBeArray();
    expect($result)->toEqual($expectedArray);
});

test('get main domain product', function (): void {
    $service = new Service();
    $model = productTestCreateProductEntity(1);
    $model->setType(Service::DOMAIN);

    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('findMainDomainProduct')->once()->andReturn($model);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);

    $service->setDi($di);

    $result = $service->getMainDomainProduct();
    expect($result)->toBeInstanceOf(Product::class);
});

test('get cart product title uses product service specific title', function (): void {
    $service = new Service();
    $productService = new class {
        public function getCartProductTitle(Product $product, array $config): string
        {
            return $product->getTitle() . ' ' . ($config['suffix'] ?? '');
        }
    };

    $product = productTestCreateProductEntity(1)->setType(Service::CUSTOM)->setTitle('Example');

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicecustom' => $productService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);
    expect($service->getCartProductTitle($product, ['suffix' => 'Title']))->toBe('Example Title');
});

test('get cart product title falls back to product title', function (): void {
    $service = new Service();
    $productService = new stdClass();
    $product = productTestCreateProductEntity(1)->setType(Service::CUSTOM)->setTitle('Example');

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicecustom' => $productService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);
    expect($service->getCartProductTitle($product, []))->toBe('Example');
});

/** An entity manager whose connection holds German texts of product 1 and category 1 (Product/Translations.php). */
function productTestTranslationsEm(): Doctrine\ORM\EntityManagerInterface
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE product_translation (id INTEGER PRIMARY KEY, kind TEXT, ref_id INTEGER, lang TEXT, title TEXT, description TEXT, created_at TEXT, updated_at TEXT)');
    $db->insert('product_translation', ['kind' => 'product', 'ref_id' => 1, 'lang' => 'de_DE', 'title' => 'Beispiel', 'description' => null]);
    $db->insert('product_translation', ['kind' => 'category', 'ref_id' => 1, 'lang' => 'de_DE', 'title' => 'Pakete', 'description' => 'Alle Pakete']);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);

    return $em;
}

test('the order title is written in the page language', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setType(Service::CUSTOM)->setTitle('Example');
    $di = container();
    $di['em'] = productTestTranslationsEm();
    $di['mod_service'] = $di->protect(fn (): object => new stdClass());
    $service->setDi($di);

    expect(ClientFence\Translate::with('de_DE', fn (): string => $service->getCartProductTitle($product, [])))->toBe('Beispiel')
        ->and(ClientFence\Translate::with('fr_FR', fn (): string => $service->getCartProductTitle($product, [])))->toBe('Example');
});

test('clients read a category in the page language, staff the default texts', function (?object $identity, array $expected): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getCategoryProducts')->andReturn([]);
    $di = container();
    $di['em'] = productTestTranslationsEm();
    $service->setDi($di);
    $category = productTestCreateProductCategoryEntity(1)->setTitle('Packages')->setDescription('All packages');

    $result = ClientFence\Translate::with('de_DE', fn (): array => $service->toProductCategoryApiArray($category, true, $identity));

    expect([$result['title'], $result['description']])->toBe($expected);
})->with([
    'a guest' => [null, ['Pakete', 'Alle Pakete']],
    'staff' => [fn (): object => createEntity(ClientFence\Mod\Staff\Entity\Admin::class), ['Packages', 'All packages']],
]);

test('get related product discount returns zero for non domain products', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setType(Service::CUSTOM);

    $service->setDi(container());
    expect($service->getRelatedProductDiscount($product, [['id' => 1]], ['period' => '1Y']))->toBe(0.0);
});

test('get selected addons for cart returns prepared addon items', function (): void {
    $parentProduct = productTestCreateProductEntity(10);
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setType(Service::CUSTOM)->setIsAddon(true);

    $validator = Mockery::mock(ClientFence\Validate::class);
    $validator->shouldNotReceive('checkRequiredParamsForArray');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);
    $serviceMock->shouldReceive('isRecurrentProductPricing')->once()->with($addon)->andReturn(false);

    $di = container();
    $di['validator'] = $validator;
    $serviceMock->setDi($di);

    $result = $serviceMock->getSelectedAddonsForCart($parentProduct, [
        20 => ['selected' => true],
    ]);

    expect($result)->toHaveCount(1);
    expect($result[0]['product'])->toBe($addon);
    expect($result[0]['config']['parent_id'])->toBe(10);
});

test('get selected addons for cart keeps quantity when addon allows it', function (): void {
    $parentProduct = productTestCreateProductEntity(10);
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setType(Service::CUSTOM)->setIsAddon(true)->setAllowQuantitySelect(true);

    $validator = Mockery::mock(ClientFence\Validate::class);
    $validator->shouldNotReceive('checkRequiredParamsForArray');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);
    $serviceMock->shouldReceive('isRecurrentProductPricing')->once()->with($addon)->andReturn(false);

    $di = container();
    $di['validator'] = $validator;
    $serviceMock->setDi($di);

    $result = $serviceMock->getSelectedAddonsForCart($parentProduct, [
        20 => ['selected' => true, 'quantity' => 3],
    ]);

    expect($result)->toHaveCount(1);
    expect($result[0]['config']['quantity'])->toBe(3);
    expect($result[0]['config']['parent_id'])->toBe(10);
});

test('get selected addons for cart coerces quantity to one when addon disallows it', function (): void {
    $parentProduct = productTestCreateProductEntity(10);
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setType(Service::CUSTOM)->setIsAddon(true)->setAllowQuantitySelect(false);

    $validator = Mockery::mock(ClientFence\Validate::class);
    $validator->shouldNotReceive('checkRequiredParamsForArray');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);
    $serviceMock->shouldReceive('isRecurrentProductPricing')->once()->with($addon)->andReturn(false);

    $di = container();
    $di['validator'] = $validator;
    $serviceMock->setDi($di);

    $result = $serviceMock->getSelectedAddonsForCart($parentProduct, [
        20 => ['selected' => true, 'quantity' => 5],
    ]);

    expect($result)->toHaveCount(1);
    expect($result[0]['config']['quantity'])->toBe(1);
});

test('validate selected addons rejects quantity for addons without quantity selection', function (): void {
    $parentProduct = productTestCreateProductEntity(10)->setAddons(json_encode([20]));
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setIsAddon(true)->setAllowQuantitySelect(false);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);
    $serviceMock->setDi(container());

    expect(fn () => $serviceMock->validateSelectedAddonsForProduct($parentProduct, [
        20 => ['selected' => true, 'quantity' => 3],
    ]))->toThrow(ClientFence\InformationException::class, 'invalid for the associated product');
});

test('validate selected addons allows quantity for addons with quantity selection', function (): void {
    $parentProduct = productTestCreateProductEntity(10)->setAddons(json_encode([20]));
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setIsAddon(true)->setAllowQuantitySelect(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);
    $serviceMock->setDi(container());

    expect(fn () => $serviceMock->validateSelectedAddonsForProduct($parentProduct, [
        20 => ['selected' => true, 'quantity' => 3],
    ]))->not->toThrow(Throwable::class);
});

test('reduce stock decrements atomically rather than writing back a read value', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setStockControl(true)
        ->setQuantityInStock(5);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('decrementStockIfAvailable')
        ->once()
        ->with(1, 2, Mockery::type(DateTimeInterface::class))
        ->andReturnUsing(function () use ($product): int {
            // Stand in for the UPDATE ... WHERE quantity_in_stock >= ? applying to the row.
            $product->setQuantityInStock(3);

            return 1;
        });

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $service->setDi($di);

    $result = $service->reduceStock($product, 2);

    expect($result)->toBeTrue();
    expect($product->getQuantityInStock())->toBe(3);
});

test('reduce stock ignores non-positive quantities rather than inflating stock', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setStockControl(true)
        ->setQuantityInStock(5);

    $productRepo = Mockery::mock(ProductRepository::class);
    // Subtracting a negative would increase stock, so the decrement must not be reached.
    $productRepo->shouldNotReceive('decrementStockIfAvailable');

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $service->setDi($di);

    expect($service->reduceStock($product, -5))->toBeTrue();
    expect($service->reduceStock($product, 0))->toBeTrue();
    expect($product->getQuantityInStock())->toBe(5);
});

test('reduce stock throws when the atomic decrement finds insufficient stock', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setStockControl(true)
        ->setQuantityInStock(1);

    $productRepo = Mockery::mock(ProductRepository::class);
    // Zero rows updated: another order took the remaining stock first.
    $productRepo->shouldReceive('decrementStockIfAvailable')
        ->once()
        ->with(1, 2, Mockery::type(DateTimeInterface::class))
        ->andReturn(0);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $service->setDi($di);

    expect(fn (): bool => $service->reduceStock($product, 2))
        ->toThrow(ClientFence\InformationException::class);
});

test('is stock available uses doctrine product state', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setStockControl(true)
        ->setQuantityInStock(1);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $service->setDi($di);

    expect($service->isStockAvailable($product, 2))->toBeFalse();
});

test('get product pricing array uses product payment implementation', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setType(Service::CUSTOM)
        ->setProductPaymentId(15);

    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::ONCE)
        ->setOncePrice(20.0)
        ->setOnceSetupPrice(5.0);

    $paymentRepo = Mockery::mock(ProductPaymentRepository::class);
    $paymentRepo->shouldReceive('find')->once()->with(15)->andReturn($productPayment);

    $di = container();
    $di['em'] = productTestCreateProductPaymentEntityManager($paymentRepo);
    $service->setDi($di);

    $pricing = $service->getProductPricingArray($product);

    expect($pricing['type'])->toBe(ProductPayment::ONCE);
    expect($pricing[ProductPayment::ONCE]['price'])->toBe(20.0);
    expect($pricing[ProductPayment::ONCE]['setup'])->toBe(5.0);
});

test('get product unit returns configured unit for non domain products', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setType(Service::CUSTOM)
        ->setUnit('license');

    $service->setDi(container());

    expect($service->getProductUnit($product))->toBe('license');
});

test('get product order line config uses product payment pricing for recurring products', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(9)
        ->setType(Service::CUSTOM)
        ->setProductPaymentId(15);

    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::RECURRENT)
        ->setPeriodPricing('a', 20.0, 5.0, true);

    $paymentRepo = Mockery::mock(ProductPaymentRepository::class);
    $paymentRepo->shouldReceive('find')->twice()->with(15)->andReturn($productPayment);

    $di = container();
    $di['em'] = productTestCreateProductPaymentEntityManager($paymentRepo);
    $service->setDi($di);

    $line = $service->getProductOrderLineConfig($product, ['period' => '1Y', 'quantity' => 2]);

    expect($line)->toBe(['price' => 20.0, 'quantity' => 2, 'setup_price' => 5.0]);
});

test('get product renewal line config uses generic pricing implementation', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(9)
        ->setType(Service::CUSTOM)
        ->setProductPaymentId(15);

    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::RECURRENT)
        ->setPeriodPricing('a', 20.0, 5.0, true);

    $paymentRepo = Mockery::mock(ProductPaymentRepository::class);
    $paymentRepo->shouldReceive('find')->twice()->with(15)->andReturn($productPayment);

    $di = container();
    $di['em'] = productTestCreateProductPaymentEntityManager($paymentRepo);
    $service->setDi($di);

    $line = $service->getProductRenewalLineConfig($product, ['period' => '1Y', 'quantity' => 2]);

    expect($line)->toBe(['price' => 20.0, 'quantity' => 2, 'setup_price' => 5.0]);
});

test('get related product discount uses domain pricing implementation', function (): void {
    $service = new Service();
    $tld = productTestCreateTldModel([
        'tld' => '.com',
        'price_registration' => 13,
        'price_renew' => 20,
        'price_transfer' => 15,
    ]);

    $tldService = productTestCreateDomainTldServiceMock($tld);

    $di = container();
    $di['period'] = $di->protect(fn (string $period): \ClientFence\Period => new \ClientFence\Period($period));
    $di['mod_service'] = $di->protect(function (string $serviceName, ?string $sub = null) use ($tldService) {
        if ($serviceName === 'servicedomain' && $sub === 'Tld') {
            return $tldService;
        }

        throw new RuntimeException('Unexpected service request');
    });
    $service->setDi($di);

    $hosting = productTestCreateProductEntity(7)->setType(Service::HOSTING)->setConfig(json_encode(['free_domain' => true, 'free_domain_periods' => ['2Y']]));
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('find')->with(7)->andReturn($hosting);
    $productRepository->shouldReceive('find')->with(1)->andReturn(productTestCreateProductEntity(1)->setType(Service::DOMAIN));
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);

    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);
    $domainConfig = [
        'action' => 'register',
        'register_sld' => 'example',
        'register_tld' => '.com',
        'period' => '2Y',
    ];
    $hostingItem = ['product_id' => 7, 'config' => [
        'domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        'period' => '2Y',
    ]];

    expect($service->getRelatedProductDiscount($product, [$hostingItem], $domainConfig))->toBe(33.0);

    // CF-757: a ticked period in months makes one year free, whatever the domain's term; periods in years as before, an unticked one none.
    $hosting->setConfig(json_encode(['free_domain' => true, 'free_domain_periods' => ['1M', '3M', '1Y', '2Y']]));
    $discounts = [];
    foreach (['1M', '2M', '3M', '1Y', '2Y'] as $period) {
        foreach (['1Y', '2Y'] as $term) {
            $discounts[$period][$term] = $service->getRelatedProductDiscount($product, [array_replace_recursive($hostingItem, ['config' => ['period' => $period]])], ['period' => $term] + $domainConfig);
        }
    }
    expect($discounts)->toBe([
        '1M' => ['1Y' => 13.0, '2Y' => 13.0],
        '2M' => ['1Y' => 0.0, '2Y' => 0.0],
        '3M' => ['1Y' => 13.0, '2Y' => 13.0],
        '1Y' => ['1Y' => 13.0, '2Y' => 13.0],
        '2Y' => ['1Y' => 13.0, '2Y' => 33.0],
    ]);

    // What the client sends never makes a domain free: free_* keys on the domain item itself, or on
    // a hosting item whose product gives no free domain.
    $forged = ['free_domain' => true, 'free_transfer' => true, 'free_domain_periods' => ['2Y'], 'domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']];
    expect($service->getRelatedProductDiscount($product, [['product_id' => 1, 'config' => $domainConfig + $forged]], $domainConfig))->toBe(0.0);
    $hosting->setConfig(json_encode([]));
    expect($service->getRelatedProductDiscount($product, [['product_id' => 7, 'config' => $forged + ['period' => '2Y']]], $domainConfig))->toBe(0.0);
});

// CF-760: a free transfer follows the plan's free TLDs and billing periods; an empty list limits nothing.
test('a transfer is free only for the TLDs and billing periods the plan gives free', function (array $settings, float $discount): void {
    $tldService = Mockery::mock(ClientFence\Mod\Servicedomain\ServiceTld::class);
    $tldService->allows('findOneByTld')->with('.com')->andReturn(productTestCreateTldModel(['tld' => '.com', 'price_registration' => 13, 'price_renew' => 20, 'price_transfer' => 15]));
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('find')->with(7)->andReturn(productTestCreateProductEntity(7)->setType(Service::HOSTING)->setConfig(json_encode($settings)));
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $tldService);
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);
    $service = new Service();
    $service->setDi($di);
    $names = ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com'];

    expect($service->getRelatedProductDiscount(productTestCreateProductEntity(1)->setType(Service::DOMAIN), [['product_id' => 7, 'config' => ['domain' => $names, 'period' => '1Y']]], $names + ['period' => '1Y']))->toBe($discount);
})->with([
    'both ticked' => [['free_transfer' => '1', 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']], 15.0],
    'TLD not ticked' => [['free_transfer' => '1', 'free_tlds' => ['.net'], 'free_domain_periods' => ['1Y']], 0.0],
    'period not ticked' => [['free_transfer' => '1', 'free_tlds' => ['.com'], 'free_domain_periods' => ['2Y']], 0.0],
    'nothing ticked, free registration off' => [['free_domain' => '0', 'free_transfer' => '1'], 15.0],
    'free transfer off' => [['free_domain' => '1', 'free_transfer' => '0', 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']], 0.0],
]);

test('get domain pricing array returns active tlds', function (): void {
    $service = new Service();
    $connection = productTestCreateDomainPricingDbalConnection();

    $di = container();
    $di['dbal'] = $connection;
    $service->setDi($di);

    $result = $service->getDomainPricingArray();

    expect($result)->toHaveKey('.com');
    expect($result)->not->toHaveKey('.net');
    expect($result['.com']['price_registration'])->toEqual(10.0);
    expect($result['.com']['registrar']['title'])->toBe('Registrar A');
    expect($result['.com']['periods'])->toBe([1, 2, 5]);

    expect($result)->toHaveKey('.org');
    expect($result['.org']['periods'])->toBeNull();
});

test('get product pricing array uses domain pricing implementation', function (): void {
    $service = new Service();
    $connection = productTestCreateDomainPricingDbalConnection();

    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $di = container();
    $di['dbal'] = $connection;
    $service->setDi($di);

    $result = $service->getProductPricingArray($product);

    expect($result)->toHaveKey('.com');
    expect($result['.com']['price_registration'])->toEqual(10.0);
});

test('get product unit uses domain unit', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $service->setDi(container());

    expect($service->getProductUnit($product))->toBe('year');
});

test('get product order line config uses domain pricing implementation', function (): void {
    $service = new Service();
    $tld = productTestCreateTldModel([
        'tld' => '.com',
        'price_registration' => 13,
        'price_renew' => 20,
        'price_transfer' => 15,
    ]);

    $tldService = productTestCreateDomainTldServiceMock($tld);

    $di = container();
    $di['period'] = $di->protect(fn (string $period): \ClientFence\Period => new \ClientFence\Period($period));
    $di['mod_service'] = $di->protect(function (string $serviceName, ?string $sub = null) use ($tldService) {
        if ($serviceName === 'servicedomain' && $sub === 'Tld') {
            return $tldService;
        }

        throw new RuntimeException('Unexpected service request');
    });
    $service->setDi($di);

    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $line = $service->getProductOrderLineConfig($product, [
        'action' => 'register',
        'register_tld' => '.com',
        'register_years' => 2,
        'period' => '2Y',
    ]);

    expect($line)->toBe(['price' => 33.0, 'quantity' => 1, 'setup_price' => 0.0]);
});

test('get product renewal line config uses domain pricing implementation', function (): void {
    $service = new Service();
    $tld = productTestCreateTldModel([
        'tld' => '.com',
        'price_registration' => 13,
        'price_renew' => 20,
        'price_transfer' => 15,
    ]);

    $tldService = productTestCreateDomainTldServiceMock($tld);

    $di = container();
    $di['period'] = $di->protect(fn (string $period): \ClientFence\Period => new \ClientFence\Period($period));
    $di['mod_service'] = $di->protect(function (string $serviceName, ?string $sub = null) use ($tldService) {
        if ($serviceName === 'servicedomain' && $sub === 'Tld') {
            return $tldService;
        }

        throw new RuntimeException('Unexpected service request');
    });
    $service->setDi($di);

    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $line = $service->getProductRenewalLineConfig($product, [
        'action' => 'register',
        'register_tld' => '.com',
        'register_years' => 2,
        'period' => '2Y',
    ]);

    expect($line)->toBe(['price' => 20.0, 'quantity' => 2]);
});

test('get orders for product uses product order repository', function (): void {
    $service = new Service();
    $connection = productTestCreateProductOrderDbalConnection();

    $di = container();
    $di['dbal'] = $connection;
    $service->setDi($di);

    $product = productTestCreateProductEntity(7);
    $rows = $service->getOrdersForProduct($product);

    expect($rows)->toHaveCount(1);
    expect((int) $rows[0]['id'])->toBe(11);
    expect((int) $rows[0]['product_id'])->toBe(7);
});

test('get payment types', function (): void {
    $service = new Service();
    $expected = [
        'free' => 'Free',
        'once' => 'One time',
        'recurrent' => 'Recurrent',
    ];

    $result = $service->getPaymentTypes();
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('create product', function (): void {
    $service = new Service();

    $newProductId = 1;

    $toolMock = Mockery::mock(ClientFence\Tools::class);
    $toolMock->shouldReceive('slug')->atLeast()->once()->andReturn('title');

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('getMaxPriority')->once()->andReturn(0);
    $productRepo->shouldReceive('findOneBy')->once()->with(['slug' => 'title'])->andReturn(null);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo, null, productTestCreateProductEntity($newProductId), productTestCreateProductPaymentEntity(1));
    $di['tools'] = $toolMock;
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);
    $result = $service->createProduct('title', 'domain');
    expect($result)->toBeInt();
    expect($result)->toEqual($newProductId);
});

test('update product missing pricing type', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $typesArr = [
        'free' => 'Free',
        'once' => 'One time',
        'recurrent' => 'Recurrent',
    ];
    $serviceMock->shouldReceive('getPaymentTypes')->atLeast()->once()->andReturn($typesArr);

    $data = [
        'pricing' => [],
    ];

    $modelProduct = productTestCreateProductEntity(1);

    expect(fn () => $serviceMock->updateProduct($modelProduct, $data))
        ->toThrow(ClientFence\Exception::class, 'Pricing type is required');
});

test('update product', function (): void {
    $modelProduct = productTestCreateProductEntity(1);

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $typesArr = [
        'free' => 'Free',
        'once' => 'One time',
        'recurrent' => 'Recurrent',
    ];
    $serviceMock->shouldReceive('getPaymentTypes')->atLeast()->once()->andReturn($typesArr);

    $data = [
        'pricing' => [
            'type' => ProductPayment::RECURRENT,
            ProductPayment::RECURRENT => [
                [
                    '1W' => [
                        'setup' => '',
                        'price' => '',
                        'enabled' => true,
                    ],
                ],
            ],
        ],
        'config' => [],
        'product_category_id' => 1,
        'form_id' => 10,
        'icon_url' => 'http://www.google.com',
        'status' => false,
        'hidden' => 0,
        'slug' => 'product/0',
        'setup' => 'test',
        'upgrades' => [],
        'addons' => [],
        'title' => 'new Title',
        'stock_control' => false,
        'allow_quantity_select' => false,
        'quantity_in_stock' => 0,
        'client_limit' => '2',
        'description' => 'Product description',
        'plugin' => 'plug in',
    ];

    $modelProduct->setProductPaymentId(1);

    $productPayment = productTestCreateProductPaymentEntity(1);

    $paymentRepo = Mockery::mock(ProductPaymentRepository::class);
    $paymentRepo->shouldReceive('find')->once()->with($productPayment->getId())->andReturn($productPayment);

    $di = container();
    $di['em'] = productTestCreateProductPaymentEntityManager($paymentRepo);
    $di['logger'] = new \ClientFence\Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->updateProduct($modelProduct, $data);
    expect($result)->toBeTrue()->and($modelProduct->getClientLimit())->toBe(2);
    foreach (['0', ''] as $value) {
        $serviceMock->updateProduct($modelProduct->setClientLimit(2), ['client_limit' => $value]);
        expect($modelProduct->getClientLimit())->toBeNull();
    }
});

test('update priority', function (): void {
    $service = new Service();
    $data = [
        'priority' => [
            1 => 10,
            5 => 1,
        ],
    ];

    $productA = productTestCreateProductEntity(1);
    $productB = productTestCreateProductEntity(5);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('find')->twice()->andReturnUsing(fn ($id): Product => match ($id) {
        1 => $productA,
        5 => $productB,
    });

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);

    $result = $service->updatePriority($data);
    expect($result)->toBeTrue();
});

test('update config', function (): void {
    $service = new Service();
    $modelProduct = productTestCreateProductEntity(1)->setConfig('{"settings":5,"max":"10"}');

    $data = [
        'config' => [
            'settings' => 3,
            'max' => '',
        ],
        'new_config_name' => 'newParam',
        'new_config_value' => 'newValue',
    ];

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);

    $result = $service->updateConfig($modelProduct, $data);
    expect($result)->toBeTrue();
});

test('a Configuration tab save keeps the prorata and affiliate settings of the General tab', function (): void {
    $service = new Service();
    $modelProduct = productTestCreateProductEntity(1)->setConfig('{"server_id":1,"reseller":"1","prorata_day":1,"prorata_charge_next":20,"affiliate_payout":"percentage","affiliate_amount":"10","affiliate_onetime":"1"}');
    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new \ClientFence\Log();
    $service->setDi($di);

    // The hosting Configuration form posts only its own fields; an unticked box drops its key as before.
    $service->updateConfig($modelProduct, ['config' => ['server_id' => 2]]);

    expect(json_decode($modelProduct->getConfig(), true))->toBe(['server_id' => 2, 'prorata_day' => 1, 'prorata_charge_next' => 20, 'affiliate_payout' => 'percentage', 'affiliate_amount' => '10', 'affiliate_onetime' => '1']);
});

test('get addons', function (): void {
    $service = new Service();
    $expected = [
        1 => 'testTitle',
    ];

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('getAddonPairs')->once()->andReturn($expected);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);

    $result = $service->getAddons();
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('create addon', function (): void {
    $service = new Service();
    $newProductId = 1;

    $dbMock = Mockery::mock('ClientFence\Database')->shouldIgnoreMissing();

    $toolMock = Mockery::mock(ClientFence\Tools::class);
    $toolMock->shouldReceive('slug')->atLeast()->once()->andReturn('title');

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('findOneBy')->once()->with(['slug' => 'title'])->andReturn(null);

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo, null, productTestCreateProductEntity($newProductId), productTestCreateProductPaymentEntity(1));
    $di['logger'] = new \ClientFence\Log();
    $di['tools'] = $toolMock;

    $service->setDi($di);

    $result = $service->createAddon('title');
    expect($result)->toBeInt();
    expect($result)->toEqual($newProductId);
});

test('delete product active order exception', function (): void {
    $service = new Service();
    $model = productTestCreateProductEntity(1);

    $orderServiceMock = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('productHasOrders')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);

    expect(fn (): bool => $service->deleteProduct($model))
        ->toThrow(ClientFence\Exception::class, 'Cannot remove a product that has orders.');
});

test('get product category pairs', function (): void {
    $service = new Service();
    $expectArray = [
        '1' => 'title4test',
    ];

    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('getPairs')->once()->andReturn($expectArray);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo);

    $service->setDi($di);
    $result = $service->getProductCategoryPairs();
    expect($result)->toBeArray();
    expect($result)->toEqual($expectArray);
});

test('update category', function (): void {
    $service = new Service();
    $model = productTestCreateProductCategoryEntity(1);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);

    $result = $service->updateCategory($model, 'title', 'description', 'http://urltoimg.com/img.jpg');
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('create category', function (): void {
    $service = new Service();
    $newCategoryId = 1;

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, null, productTestCreateProductCategoryEntity($newCategoryId));
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);

    $result = $service->createCategory('title', store: ['slug' => 'title']);

    expect($result)->toBeInt();
    expect($result)->toEqual($newCategoryId);
});

test('remove product category category has products exception', function (): void {
    $service = new Service();
    $modelProductCategory = productTestCreateProductCategoryEntity(1);
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('hasProductsInCategory')->once()->with((int) $modelProductCategory->getId())->andReturn(true);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);

    $service->setDi($di);

    expect(fn (): bool => $service->removeProductCategory($modelProductCategory))
        ->toThrow(ClientFence\Exception::class, 'Cannot remove product category with products');
});

test('remove product category', function (): void {
    $service = new Service();
    $modelProductCategory = productTestCreateProductCategoryEntity(1);
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('hasProductsInCategory')->once()->with((int) $modelProductCategory->getId())->andReturn(false);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);
    $di['logger'] = new \ClientFence\Log();

    $service->setDi($di);

    $result = $service->removeProductCategory($modelProductCategory);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('create promo', function (): void {
    $service = new Service();

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'code'])->andReturn(null);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }

        public function persist(object $entity): void
        {
            $reflection = new ReflectionProperty($entity, 'id');
            $reflection->setValue($entity, 1);
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new \ClientFence\Log();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->createPromo('code', 'percentage', 50, [], [], [], []);
    expect($result)->toBeInt();
    expect($result)->toEqual(1);
});

test('a promo discount is 0 to 100 percent or a positive amount', function (string $type, float $value): void {
    $service = new Service();
    $service->setDi(container());

    expect(fn () => $service->createPromo('code', $type, $value, [], [], [], []))
        ->toThrow(ClientFence\InformationException::class, 'from 0 to 100 percent');
})->with([['percentage', 150], ['percentage', -5], ['absolute', -1]]);

test('duplicate promo', function (): void {
    $service = new Service();

    $promoEntity = productTestCreatePromoEntity(1)
        ->setCode('PROMO')
        ->setDescription('desc')
        ->setType('percentage')
        ->setValue(50)
        ->setActive(true)
        ->setFreeSetup(true)
        ->setOncePerClient(true)
        ->setRecurring(true)
        ->setUsed(5)
        ->setMaxUses(10)
        ->setProducts('[1]')
        ->setPeriods('["1M"]')
        ->setClientGroups('[2]')
        ->setStartAt(new DateTime('2012-01-01'))
        ->setEndAt(new DateTime('2012-01-02'));

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'PROMO-COPY'])->andReturn(null);

    $emMock = new class($promoRepo) {
        public ?Promo $captured = null;

        public function __construct(private readonly object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }

        public function persist(object $entity): void
        {
            $reflection = new ReflectionProperty($entity, 'id');
            $reflection->setValue($entity, 2);
            $this->captured = $entity;
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new \ClientFence\Log();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->duplicatePromo($promoEntity);

    expect($result)->toBeInt();
    expect($result)->toEqual(2);
    expect($emMock->captured)->not->toBeNull();
    expect($emMock->captured->getCode())->toBe('PROMO-COPY');
    expect($emMock->captured->getDescription())->toBe('desc');
    expect($emMock->captured->isActive())->toBeFalse();
    expect($emMock->captured->getUsed())->toBe(0);
    expect($emMock->captured->getMaxUses())->toBe(10);
    expect($emMock->captured->isFreeSetup())->toBeTrue();
    expect($emMock->captured->isOncePerClient())->toBeTrue();
    expect($emMock->captured->isRecurring())->toBeTrue();
    expect($emMock->captured->getProducts())->toBe('[1]');
    expect($emMock->captured->getPeriods())->toBe('["1M"]');
    expect($emMock->captured->getClientGroups())->toBe('[2]');
});

test('duplicate promo generates alternate code when copy code already exists', function (): void {
    $service = new Service();

    $promoEntity = productTestCreatePromoEntity(1)->setCode('PROMO');
    $existingCopy = productTestCreatePromoEntity(2)->setCode('PROMO-COPY');

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'PROMO-COPY'])->andReturn($existingCopy);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'PROMO-COPY-2'])->andReturn(null);

    $emMock = new class($promoRepo) {
        public ?Promo $captured = null;

        public function __construct(private readonly object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }

        public function persist(object $entity): void
        {
            $reflection = new ReflectionProperty($entity, 'id');
            $reflection->setValue($entity, 3);
            $this->captured = $entity;
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new \ClientFence\Log();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->duplicatePromo($promoEntity);

    expect($result)->toEqual(3);
    expect($emMock->captured->getCode())->toBe('PROMO-COPY-2');
});

test('to promo api array', function (): void {
    $service = new Service();
    $model = productTestCreatePromoEntity(1)
        ->setProducts('{}')
        ->setPeriods('{}');

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('countByPromoId')->once()->with(1)->andReturn(0);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('countLinkedOrdersByPromoId')->once()->with(1)->andReturn(0);

    $emMock = new readonly class($promoRepo, $repoMock) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }
    };

    $di = container();
    $di['tools'] = Mockery::mock(ClientFence\Tools::class)->shouldIgnoreMissing();
    $di['em'] = $emMock;

    $service->setDi($di);

    $result = $service->toPromoApiArray($model);
    expect($result)->toBeArray();
});

test('to promo api array includes usage stats for deep requests', function (): void {
    $service = new Service();
    $model = productTestCreatePromoEntity(1)
        ->setUsed(5)
        ->setMaxUses(10)
        ->setProducts('{}')
        ->setPeriods('{}');

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('getUsageStatsByPromoId')->once()->with(1)->andReturn([
        'recorded_applications' => 7,
        'checkout_applications' => 5,
        'renewal_applications' => 2,
        'active_checkout_applications' => 4,
        'reserved_applications' => 1,
        'committed_applications' => 5,
        'released_applications' => 1,
        'distinct_clients' => 3,
        'orders_using_promo' => 4,
    ]);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldNotReceive('countLinkedOrdersByPromoId');

    $emMock = new readonly class($promoRepo, $repoMock) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }
    };

    $di = container();
    $di['tools'] = Mockery::mock(ClientFence\Tools::class)->shouldIgnoreMissing();
    $di['em'] = $emMock;

    $service->setDi($di);

    $result = $service->toPromoApiArray($model, true);
    expect($result['redemption_count'])->toBe(7);
    expect($result['usage_stats']['operational_use_count'])->toBe(5);
    expect($result['usage_stats']['max_uses'])->toBe(10);
    expect($result['usage_stats']['remaining_operational_uses'])->toBe(5);
    expect($result['usage_stats']['checkout_applications'])->toBe(5);
    expect($result['usage_stats']['renewal_applications'])->toBe(2);
    expect($result['usage_stats']['active_checkout_applications'])->toBe(4);
    expect($result['usage_stats']['reserved_applications'])->toBe(1);
    expect($result['usage_stats']['committed_applications'])->toBe(5);
    expect($result['usage_stats']['released_applications'])->toBe(1);
    expect($result['usage_stats']['distinct_clients'])->toBe(3);
    expect($result['usage_stats']['orders_using_promo'])->toBe(4);
});

test('client has active promo application', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(5);

    $client = createEntity(Client::class, ['id' => 9]);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('clientHasActiveCheckoutApplication')->once()->with(5, 9)->andReturn(true);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect($service->clientHasActivePromoApplication($client, $promo))->toBeTrue();
});

test('client has active promo application for update skips the lock when promo is not once per client', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(5)->setOncePerClient(false);

    $client = createEntity(Client::class, ['id' => 9]);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldNotReceive('clientHasActiveCheckoutApplicationForUpdate');

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect($service->clientHasActivePromoApplicationForUpdate($client, $promo))->toBeFalse();
});

test('client has active promo application for update delegates to the locking repository method', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(5)->setOncePerClient(true);

    $client = createEntity(Client::class, ['id' => 9]);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('clientHasActiveCheckoutApplicationForUpdate')->once()->with(5, 9)->andReturn(true);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect($service->clientHasActivePromoApplicationForUpdate($client, $promo))->toBeTrue();
});

test('promo can be applied', function (Promo $promo, bool $expectedResult): void {
    $service = new Service();
    expect($service->promoCanBeApplied($promo))->toBe($expectedResult);
})->with([
    'inactive' => [fn (): Promo => productTestCreatePromoEntity(1)->setActive(false), false],
    'max uses reached' => [fn (): Promo => productTestCreatePromoEntity(2)->setActive(true)->setMaxUses(5)->setUsed(5), false],
    'not yet started' => [fn (): Promo => productTestCreatePromoEntity(3)->setActive(true)->setMaxUses(10)->setUsed(5)->setStartAt(new DateTime('tomorrow')), false],
    'already ended' => [fn (): Promo => productTestCreatePromoEntity(4)->setActive(true)->setMaxUses(10)->setUsed(5)->setStartAt(new DateTime('yesterday'))->setEndAt(new DateTime('yesterday')), false],
    'within window' => [fn (): Promo => productTestCreatePromoEntity(5)->setActive(true)->setMaxUses(10)->setUsed(5)->setStartAt(new DateTime('yesterday'))->setEndAt(new DateTime('tomorrow')), true],
]);

test('the refusal of a promotion names its reason', function (Promo $promo, bool $group, bool $new, string $reason): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows(['isPromoAvailableForClientGroup' => $group, 'isNewClient' => $new]);

    expect($service->promoRefusal(createEntity(Client::class), $promo))->toBe($reason);
})->with([
    'no uses left' => [fn (): Promo => productTestCreatePromoEntity(1)->setActive(true)->setMaxUses(2)->setUsed(2), true, true, 'This promo code has reached its maximum number of uses.'],
    'ended' => [fn (): Promo => productTestCreatePromoEntity(2)->setActive(true)->setEndAt(new DateTime('yesterday')), true, true, 'The promo code has expired or does not exist'],
    'another client group' => [fn (): Promo => productTestCreatePromoEntity(3)->setActive(true), false, true, 'This promotion is not for the client group of this client.'],
    'new clients only' => [fn (): Promo => productTestCreatePromoEntity(4)->setActive(true)->setNewClientsOnly(true), true, false, 'This promotion is for new clients only.'],
    'used once already' => [fn (): Promo => productTestCreatePromoEntity(5)->setActive(true)->setOncePerClient(true), true, true, 'This client has already used this promotion.'],
]);

test('can client use promo returns false when promo cannot be applied', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('promoCanBeApplied')->once()->andReturn(false);

    $promo = productTestCreatePromoEntity(1);

    $client = createEntity(Client::class);

    expect($serviceMock->canClientUsePromo($client, $promo))->toBeFalse();
});

test('can client use promo returns true when promo is not once per client', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('promoCanBeApplied')->once()->andReturn(true);
    $serviceMock->shouldNotReceive('clientHasActivePromoApplication');

    $promo = productTestCreatePromoEntity(1)
        ->setOncePerClient(false);

    $client = createEntity(Client::class);

    expect($serviceMock->canClientUsePromo($client, $promo))->toBeTrue();
});

test('can client use promo returns false when client already has active promo application', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('promoCanBeApplied')->once()->andReturn(true);

    $promo = productTestCreatePromoEntity(1)
        ->setOncePerClient(true);

    $client = createEntity(Client::class);

    $serviceMock->shouldReceive('clientHasActivePromoApplication')->once()->with($client, $promo)->andReturn(true);

    expect($serviceMock->canClientUsePromo($client, $promo))->toBeFalse();
});

// CF-428: "New clients only" refuses a client who paid an invoice or had an order activated; switched off, anyone may use it.
test('a new clients only promotion is refused once the client has paid or had an order activated', function (string $history, bool $newClientsOnly, bool $expected): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, activated_at TEXT)');
    // Another client's history never counts.
    $db->insert('invoice', ['client_id' => 8, 'status' => 'paid']);
    match ($history) {
        'unpaid order' => [$db->insert('client_order', ['client_id' => 7, 'status' => 'cancelled']), $db->insert('invoice', ['client_id' => 7, 'status' => 'unpaid'])],
        'paid invoice' => $db->insert('invoice', ['client_id' => 7, 'status' => 'paid']),
        'activated order' => $db->insert('client_order', ['client_id' => 7, 'status' => 'cancelled', 'activated_at' => '2026-01-01 00:00:00']),
        default => null,
    };
    $di = container();
    $di['dbal'] = $db;
    $service = new Service();
    $service->setDi($di);
    $promo = productTestCreatePromoEntity(1)->setActive(true)->setNewClientsOnly($newClientsOnly);

    expect($service->canClientUsePromo(createEntity(Client::class, ['id' => 7]), $promo))->toBe($expected);
})->with([
    'new client' => ['none', true, true],
    'only an unpaid, cancelled order' => ['unpaid order', true, true],
    'an earlier paid invoice' => ['paid invoice', true, false],
    'an order activated before (a free trial too)' => ['activated order', true, false],
    'switched off' => ['paid invoice', false, true],
]);

test('use promo', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(12);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('incrementUsageIfAvailable')->once()->with(12, Mockery::type(DateTimeInterface::class))->andReturn(1);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $service->usePromo($promo);
    expect(true)->toBeTrue();
});

test('use promo limit reached', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(12);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('incrementUsageIfAvailable')->once()->andReturn(0);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect(fn () => $service->usePromo($promo))
        ->toThrow(ClientFence\InformationException::class, 'This promo code has reached its maximum number of uses.');
});

test('reserve promo for order', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(1)
        ->setRecurring(true);

    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('usePromo')->once()->with($promo);

    $di = container();
    $di['em'] = new readonly class {
        public function persist(object $entity): void
        {
        }

        public function flush(): void
        {
        }
    };
    $serviceMock->setDi($di);

    $serviceMock->reservePromoForOrder($promo, $order);

    expect($order->isPromoRecurring())->toBeTrue();
    expect($order->getPromoUsed())->toBe(1);
});

test('create checkout promo redemptions persists each order and flushes once', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(4);

    $client = createEntity(Client::class, ['id' => 8]);

    $invoice = productTestCreateInvoiceModel(16);

    $firstOrder = createEntity(ClientFence\Mod\Order\Entity\Order::class, [
        'id' => 11,
        'discount' => 5.0,
        'currency' => 'USD',
        'created_at' => '2026-01-01 12:00:00',
    ]);

    $secondOrder = createEntity(ClientFence\Mod\Order\Entity\Order::class, [
        'id' => 12,
        'discount' => 7.0,
        'currency' => 'USD',
        'created_at' => '2026-01-01 12:05:00',
    ]);

    $emMock = new class {
        public array $persisted = [];
        public int $flushCalls = 0;

        public function persist(object $entity): void
        {
            $this->persisted[] = $entity;
        }

        public function flush(): void
        {
            ++$this->flushCalls;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);
    $service->createCheckoutPromoRedemptions(
        $promo,
        $client,
        [$firstOrder, $secondOrder],
        $invoice,
        PromoRedemption::STATUS_RESERVED,
    );

    expect($emMock->persisted)->toHaveCount(2);
    expect($emMock->flushCalls)->toBe(1);
    expect($emMock->persisted[0]->getClientOrderId())->toBe(11);
    expect($emMock->persisted[1]->getClientOrderId())->toBe(12);
});

test('find active promo by code', function (): void {
    $service = new Service();
    $promoEntity = new Promo();
    $promoEntity->setCode('CODE');
    $reflection = new ReflectionProperty($promoEntity, 'id');
    $reflection->setValue($promoEntity, 14);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findActiveByCode')->once()->with('CODE')->andReturn($promoEntity);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect($service->findActivePromoByCode('CODE'))->toBe($promoEntity);
});

test('get promo discount title', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(1)
        ->setCode('PROMO')
        ->setType(Promo::ABSOLUTE)
        ->setValue(5.0);

    $apiGuest = new class {
        public function currency_format(array $data): string
        {
            return $data['code'] . ' ' . $data['price'];
        }
    };

    $di = container();
    $di['api_guest'] = $apiGuest;
    $service->setDi($di);

    expect($service->getPromoDiscountTitle($promo, 'USD'))
        ->toBe('Promotional Code: PROMO - USD 5 Discount');
});

test('get renewal promo adjustment for domain order', function (): void {
    $service = new Service();
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, [
        'promo_id' => 15,
        'promo_recurring' => true,
        'product_id' => 17,
        'discount' => 2.0,
        'currency' => 'EUR',
        'config' => json_encode(['period' => '1Y']),
    ]);

    // The Order entity uses isPromoRecurring() but production code accesses ->promo_recurring.
    // The proxy __get can't find getPromoRecurring(), so set the _extra fallback.
    $ref = new ReflectionProperty($order, '_extra');
    $extra = $ref->getValue($order);
    $extra['promo_recurring'] = true;
    $ref->setValue($order, $extra);

    $product = productTestCreateProductEntity(17)->setType(Service::DOMAIN);

    $promoEntity = productTestCreatePromoEntity(15)
        ->setCode('PROMO')
        ->setType(Promo::ABSOLUTE)
        ->setValue(5.0)
        ->setActive(true);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldNotReceive('find');

    $currencyRepository = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->once()->with('EUR')->andReturn(2.0);

    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $apiGuest = new class {
        public function currency_format(array $data): string
        {
            return $data['code'] . ' ' . $data['price'];
        }
    };

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('findPromoById')->once()->with(15)->andReturn($promoEntity);
    $serviceMock->shouldReceive('findProductById')->once()->with((int) $order->product_id)->andReturn($product);
    $serviceMock->shouldReceive('getRenewalProductDiscount')->once()->with($product, $promoEntity, ['period' => '1Y'])->andReturn(5.0);

    $di = container();
    $di['api_guest'] = $apiGuest;
    $di['em'] = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return match ($class) {
                Promo::class => $this->promoRepo,
                default => throw new RuntimeException('Unexpected repository ' . $class),
            };
        }
    };
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);
    $serviceMock->setDi($di);

    $result = $serviceMock->getRenewalPromoAdjustment($order, 20.0, 1.0);

    expect($result['promo'])->toBe($promoEntity);
    expect($result['discount_amount'])->toBe(10.0);
    expect($result['title'])->toBe('Promotional Code: PROMO - EUR 5 Discount');
    expect($result['currency'])->toBe('EUR');
});

test('get renewal promo adjustment ignores missing promo for non-domain order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, [
        'promo_id' => 15,
        'promo_recurring' => true,
        'product_id' => 17,
        'discount' => 2.0,
        'currency' => 'EUR',
    ]);
    $product = productTestCreateProductEntity(17)->setType('service');

    $serviceMock->shouldReceive('findProductById')->once()->with(17)->andReturn($product);
    $serviceMock->shouldReceive('findPromoById')
        ->once()
        ->with(15)
        ->andThrow(new ClientFence\InformationException('Promo not found'));

    expect($serviceMock->getRenewalPromoAdjustment($order, 20.0, 1.0))->toBeNull();
});

test('a disabled recurring promotion stops at the next renewal', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, ['promo_id' => 15, 'promo_recurring' => true, 'product_id' => 17, 'discount' => 2.0, 'currency' => 'EUR']);
    $serviceMock->allows('findProductById')->andReturn(productTestCreateProductEntity(17)->setType('service'));
    $serviceMock->allows('findPromoById')->andReturn(productTestCreatePromoEntity(15)->setActive(false));

    expect($serviceMock->getRenewalPromoAdjustment($order, 20.0, 1.0))->toBeNull();
    // What the current period was paid (plan-change proration) still counts it.
    $serviceMock->allows('getPromoDiscountTitle')->andReturn('PROMO');
    expect($serviceMock->getRenewalPromoAdjustment($order, 20.0, 1.0, true)['discount_amount'])->toBe(2.0);
});

test('get product discount uses product order line config', function (): void {
    $service = new Service();
    $promo = new Promo();
    $promo->setType(Promo::PERCENTAGE);
    $promo->setValue(10);

    $product = productTestCreateProductEntity(5)->setIsAddon(false);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getProductOrderLineConfig')->once()->with($product, ['period' => '1Y'])->andReturn([
        'price' => 100.0,
        'quantity' => 2,
    ]);

    expect($serviceMock->getProductDiscount($product, $promo, ['period' => '1Y']))->toBe(20.0);
});

test('get renewal product discount uses product renewal line config', function (): void {
    $service = new Service();
    $promo = new Promo();
    $promo->setType(Promo::PERCENTAGE);
    $promo->setValue(25);

    $product = productTestCreateProductEntity(5)->setIsAddon(false);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getProductRenewalLineConfig')->once()->with($product, ['period' => '1Y'])->andReturn([
        'price' => 40.0,
        'quantity' => 2,
    ]);

    expect($serviceMock->getRenewalProductDiscount($product, $promo, ['period' => '1Y']))->toBe(20.0);
});

// ClientFence: a client in several groups gets a promotion of any of them (Client/Groups.php).
test('is promo available for client group', function (array $promoGroups, ?array $clientGroups, bool $expectedResult): void {
    $service = new Service();
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client_group_members (client_id INTEGER NOT NULL, client_group_id INTEGER NOT NULL, PRIMARY KEY (client_id, client_group_id))');
    foreach ($clientGroups ?? [] as $groupId) {
        $db->insert('client_group_members', ['client_id' => 7, 'client_group_id' => $groupId]);
    }
    $di = container();
    $di['dbal'] = $db;
    $di['loggedin_client'] = $clientGroups === null ? null : createEntity(Client::class, ['id' => 7]);
    $service->setDi($di);

    expect($service->isPromoAvailableForClientGroup(productTestCreatePromoEntity(1)->setClientGroups(json_encode($promoGroups))))->toBe($expectedResult);
})->with([
    'no restrictions' => [[], [], true],
    'restricted and no client group' => [[1, 2], [], false],
    'restricted and wrong client group' => [[1, 2], [3], false],
    'restricted and matching client group' => [[1, 2], [2], true],
    'restricted and one of several client groups matching' => [[1, 2], [3, 2], true],
    'no restrictions and no client' => [[], null, true],
    'restricted and no client' => [[1, 2], null, false],
]);

// ClientFence: automatic promotions (Promo "Apply automatically").
test('the automatic promotion is the usable one that takes the most off the lines, the oldest on a tie', function (array $usable, array $discounts, ?int $expected): void {
    $promos = [productTestCreatePromoEntity(1), productTestCreatePromoEntity(2), productTestCreatePromoEntity(3)];
    $repository = Mockery::mock(PromoRepository::class);
    $repository->shouldReceive('findBy')->once()->with(['active' => true, 'autoApply' => true], ['id' => 'ASC'])->andReturn($promos);
    $client = createEntity(Client::class, ['id' => 7]);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getPromoRepository')->andReturn($repository);
    // Usable: the client's groups match and the promotion can be used (dates, uses, once per client).
    $service->shouldReceive('isPromoAvailableForClientGroup')->andReturnUsing(fn (Promo $p): bool => in_array($p->getId(), $usable, true));
    $service->shouldReceive('canClientUsePromo')->andReturnTrue();
    // Each line's discount: 0 where the promotion does not cover its product or period.
    $service->shouldReceive('getProductDiscountById')->andReturnUsing(fn (int $productId, Promo $p): float => $discounts[$p->getId()][$productId] ?? 0.0);
    $service->setDi(container());

    $lines = [['product_id' => 10, 'config' => ['period' => '1M']], ['product_id' => 11, 'config' => []]];

    expect($service->findAutoPromo($client, $lines)?->getId())->toBe($expected);
})->with([
    'the biggest discount over all lines' => [[1, 2, 3], [1 => [10 => 5.0], 2 => [10 => 3.0, 11 => 4.0], 3 => [11 => 6.0]], 2],
    'a promotion the client cannot use is skipped' => [[1, 3], [1 => [10 => 5.0], 2 => [10 => 9.0], 3 => [11 => 6.0]], 3],
    'a tie keeps the oldest' => [[1, 2, 3], [1 => [10 => 5.0], 2 => [11 => 5.0]], 1],
    'none discounts the lines' => [[1, 2, 3], [], null],
]);

test('a free-setup automatic promotion is ranked on the setup it waives: the options\' only when it covers them', function (bool $coversOptions, int $expected): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE product_option_group_product (id INTEGER PRIMARY KEY)');
    $db->executeStatement('CREATE TABLE promo_option (promo_id INTEGER, include_options INTEGER, updated_at TEXT)');
    if ($coversOptions) {
        $db->insert('promo_option', ['promo_id' => 2, 'include_options' => 1]);
    }
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getConnection')->andReturn($db);
    $repository = Mockery::mock(PromoRepository::class);
    // 1: 60 off the product; 2: free setup only.
    $repository->allows('findBy')->andReturn([productTestCreatePromoEntity(1), productTestCreatePromoEntity(2)->setFreeSetup(true)]);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('getPromoRepository')->andReturn($repository);
    $service->allows(['isPromoAvailableForClientGroup' => true, 'canClientUsePromo' => true, 'isPromoApplicableToProductById' => true]);
    $service->allows('getProductDiscountById')->andReturnUsing(fn (int $productId, Promo $p): float => $p->getId() === 1 ? 60.0 : 0.0);
    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    // Setup 70: 20 for the product, 50 for its options.
    $lines = [['product_id' => 10, 'config' => [], 'setup' => 70.0, 'options_setup' => 50.0]];
    expect($service->findAutoPromo(createEntity(Client::class, ['id' => 7]), $lines)?->getId())->toBe($expected);
})->with([
    'options not covered: saves 20, the 60 off wins' => [false, 1],
    'options covered: saves 70' => [true, 2],
]);

test('a once-per-client automatic promotion is skipped once the client used it on any order, at checkout or renewal', function (?string $status, bool $offered): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE promo_redemption (id INTEGER PRIMARY KEY, promo_id INTEGER, client_id INTEGER, phase TEXT, status TEXT)');
    if ($status !== null) {
        // A renewal of another order (canClientUsePromo() counts checkout ones only).
        $db->insert('promo_redemption', ['promo_id' => 1, 'client_id' => 7, 'phase' => PromoRedemption::PHASE_RENEWAL, 'status' => $status]);
    }
    $repository = Mockery::mock(PromoRepository::class);
    $repository->allows('findBy')->andReturn([productTestCreatePromoEntity(1)->setOncePerClient(true)]);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('getPromoRepository')->andReturn($repository);
    $service->allows(['isPromoAvailableForClientGroup' => true, 'canClientUsePromo' => true, 'getProductDiscountById' => 5.0]);
    $di = container();
    $di['dbal'] = $db;
    $service->setDi($di);

    expect($service->findAutoPromo(createEntity(Client::class, ['id' => 7]), [['product_id' => 10, 'config' => []]]) !== null)->toBe($offered);
})->with([
    'never used' => [null, true],
    'used at a renewal' => [PromoRedemption::STATUS_COMMITTED, false],
    'reserved on an unpaid renewal' => [PromoRedemption::STATUS_RESERVED, false],
    'released (cancelled invoice)' => [PromoRedemption::STATUS_RELEASED, true],
]);

test('an automatic promotion with fewer uses left than the lines it would discount is skipped', function (int $used, bool $offered): void {
    $repository = Mockery::mock(PromoRepository::class);
    // 3 uses, 2 discounted lines (the third line is not covered).
    $repository->allows('findBy')->andReturn([productTestCreatePromoEntity(1)->setMaxUses(3)->setUsed($used)]);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('getPromoRepository')->andReturn($repository);
    $service->allows(['isPromoAvailableForClientGroup' => true, 'canClientUsePromo' => true]);
    $service->allows('getProductDiscountById')->andReturnUsing(fn (int $productId): float => $productId === 12 ? 0.0 : 5.0);
    $service->setDi(container());

    $lines = [['product_id' => 10, 'config' => []], ['product_id' => 11, 'config' => []], ['product_id' => 12, 'config' => []]];
    expect($service->findAutoPromo(createEntity(Client::class, ['id' => 7]), $lines) !== null)->toBe($offered);
})->with([
    'two uses left' => [1, true],
    'one use left' => [2, false],
]);

test('an automatic promotion with one use left covers a product with its add-on, not two products (CF-845)', function (array $uses, bool $offered): void {
    $repository = Mockery::mock(PromoRepository::class);
    $repository->allows('findBy')->andReturn([productTestCreatePromoEntity(1)->setMaxUses(1)]);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('getPromoRepository')->andReturn($repository);
    $service->allows(['isPromoAvailableForClientGroup' => true, 'canClientUsePromo' => true, 'getProductDiscountById' => 5.0]);
    $service->setDi(container());

    $lines = array_map(static fn (?string $use): array => ['product_id' => 10, 'config' => [], 'use' => $use], $uses);
    expect($service->findAutoPromo(createEntity(Client::class, ['id' => 7]), $lines) !== null)->toBe($offered);
})->with([
    'product and add-on' => [['a', 'a'], true],
    'two products' => [['a', 'b'], false],
    'hosting and its domain' => [['a', null], false],
]);

test('competing automatic promotions are ranked by what they take off: a free setup counts at checkout, the order\'s own price at renewal', function (array $line, int $expected): void {
    // Promotion 1: 5 off the catalog price. Promotion 2: free setup, and 50% of an order's own price.
    $promos = [productTestCreatePromoEntity(1), productTestCreatePromoEntity(2)->setFreeSetup(true)];
    $repository = Mockery::mock(PromoRepository::class);
    $repository->allows('findBy')->andReturn($promos);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('getPromoRepository')->andReturn($repository);
    $service->allows(['isPromoAvailableForClientGroup' => true, 'canClientUsePromo' => true, 'isPromoApplicableToProductById' => true, 'findProductById' => Mockery::mock(Product::class)]);
    $service->allows('getProductDiscountById')->andReturnUsing(fn (int $productId, Promo $p): float => $p->getId() === 1 ? 5.0 : 0.0);
    $service->allows('getOrderPromoDiscount')->andReturnUsing(fn ($product, Promo $p, $config, float $price): float => $p->getId() === 2 ? $price / 2 : 1.0);
    $service->setDi(container());

    expect($service->findAutoPromo(createEntity(Client::class, ['id' => 7]), [['product_id' => 10, 'config' => []] + $line])?->getId())->toBe($expected);
})->with([
    'checkout without a setup fee: the 5 off' => [[], 1],
    'checkout with a setup fee of 20: the free setup' => [['setup' => 20.0], 2],
    'renewal of an order priced 10: 5 off its own price beats 1' => [['order' => ['price' => 10.0, 'quantity' => 1.0, 'rate' => 1.0]], 2],
]);

test('a fixed automatic promotion counts at most the price of the line, as the cart takes it off (CF-897)', function (): void {
    $repository = Mockery::mock(PromoRepository::class);
    $repository->allows('findBy')->andReturn([productTestCreatePromoEntity(1), productTestCreatePromoEntity(2)]);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('getPromoRepository')->andReturn($repository);
    $service->allows(['isPromoAvailableForClientGroup' => true, 'canClientUsePromo' => true]);
    // Promotion 1: 50 off the add-on that costs 5. Promotion 2: 8 off the product.
    $service->allows('getProductDiscountById')->andReturnUsing(fn (int $productId, Promo $p): float => [1 => [11 => 50.0], 2 => [10 => 8.0]][$p->getId()][$productId] ?? 0.0);
    $service->setDi(container());

    $lines = [['product_id' => 10, 'config' => [], 'price' => 100.0], ['product_id' => 11, 'config' => [], 'price' => 5.0]];
    expect($service->findAutoPromo(createEntity(Client::class, ['id' => 7]), $lines)?->getId())->toBe(2);
});

test('a renewal without a recurring promotion gets the recurring automatic one, then carries it like a code', function (bool $orderRecurring, ?float $expected, bool $preview = false): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, promo_id INTEGER, promo_recurring INTEGER, promo_used INTEGER, discount REAL, updated_at TEXT)');
    $db->insert('client_order', ['id' => 9, 'promo_recurring' => (int) $orderRecurring, 'discount' => 0]);
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 9, 'product_id' => 2, 'config' => '{}', 'period' => '1M', 'currency' => 'USD', 'promo_recurring' => (int) $orderRecurring] as $key => $value) {
        $order->{$key} = $value;
    }
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 7;
    // 25% of the order's own 50.00 (not the catalog price).
    $promo = productTestCreatePromoEntity(4)->setRecurring(true)->setType(Promo::PERCENTAGE)->setValue(25);
    $product = Mockery::mock(Product::class);
    $product->allows('getType')->andReturn('custom');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('findProductById')->andReturn($product);
    // Renewals ask for a recurring one only; the period comes from the order.
    // Ranked on the order's own price, not the catalog's.
    $service->shouldReceive('findAutoPromo')->with($client, [['product_id' => 2, 'config' => ['period' => '1M'], 'order' => ['price' => 50.0, 'quantity' => 1.0, 'rate' => 1.0]]], true, Mockery::type(\ClientFence\Site::class))->andReturn($promo);
    $service->allows('isPromoApplicableToProduct')->andReturnTrue();
    $service->shouldNotReceive('getRenewalProductDiscount');
    $preview ? $service->shouldNotReceive('usePromo') : $service->allows('usePromo');
    $service->allows('getPromoDiscountTitle')->andReturn('AUTO');
    $rates = Mockery::mock();
    $rates->allows('getRateByCode')->andReturn(1.0);
    $currency = Mockery::mock();
    $currency->allows('getCurrencyRepository')->andReturn($rates);
    $di = container();
    $di['dbal'] = $db;
    $di['mod_service'] = $di->protect(fn (): object => $currency);
    $service->setDi($di);

    $adjustment = $service->getAutoRenewalPromoAdjustment($order, $client, 50.0, 1.0, $preview);

    expect($adjustment['discount_amount'] ?? null)->toBe($expected)
        // Its first use on the order counted a use: a release gives it back (phase checkout).
        ->and($adjustment['phase'] ?? null)->toBe($expected === null || $preview ? null : PromoRedemption::PHASE_CHECKOUT);
    // Recorded on the order: the next renewals take it through getRenewalPromoAdjustment(), as with a code. A preview stores nothing.
    expect($db->fetchAssociative('SELECT promo_id, promo_recurring, discount FROM client_order WHERE id = 9'))
        ->toEqual(match (true) {
            $preview => ['promo_id' => null, 'promo_recurring' => 0, 'discount' => 0.0],
            $expected === null => ['promo_id' => null, 'promo_recurring' => 1, 'discount' => 0.0],
            default => ['promo_id' => 4, 'promo_recurring' => 1, 'discount' => 12.5],
        });
})->with([
    'no recurring promotion on the order' => [false, 12.5],
    'the order carries a recurring promotion: nothing more' => [true, null],
    'a preview (the domain page): the discount, nothing stored or used' => [false, 12.5, true],
]);

test('a promotion on an existing order takes its share of the order\'s own price, not the catalog\'s', function (string $type, float $value, float $price, bool $applies, float $expected): void {
    $promo = productTestCreatePromoEntity(4)->setType($type)->setValue($value);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('isPromoApplicableToProduct')->andReturn($applies);
    // The catalog price (say 20.00) is never read.
    $service->shouldNotReceive('getRenewalProductDiscount', 'getProductDiscount');

    // Rate 2: one base-currency unit is 2 in the order's currency.
    expect($service->getOrderPromoDiscount(Mockery::mock(Product::class), $promo, ['period' => '1M'], $price, 1.0, 2.0))->toBe($expected);
})->with([
    '50% of an order priced 10.00 below the catalog' => [Promo::PERCENTAGE, 50, 10.0, true, 5.0],
    'a fixed 3.00 in the order\'s currency' => [Promo::ABSOLUTE, 3, 10.0, true, 6.0],
    'a fixed amount stops at the order\'s price' => [Promo::ABSOLUTE, 30, 10.0, true, 10.0],
    'not for this product or period' => [Promo::PERCENTAGE, 50, 10.0, false, 0.0],
]);

test('repricing an order updates only its recurring percentage discount', function (string $type, bool $recurring, string $period, float $expected): void {
    $order = createEntity(ClientFence\Mod\Order\Entity\Order::class, [
        'product_id' => 17, 'promo_id' => 4, 'promo_recurring' => $recurring,
        'discount' => 6.0, 'period' => $period, 'config' => '{"period":"1M"}', 'quantity' => 2, 'currency' => 'EUR',
    ]);
    $promo = productTestCreatePromoEntity(4)->setType($type)->setValue(25)->setPeriods('["1M"]');
    $rates = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $rates->allows('getRateByCode')->with('EUR')->andReturn(2.0);
    $currency = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currency->allows('getCurrencyRepository')->andReturn($rates);
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['currency' => $currency]));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->setDi($di);
    $service->allows('findPromoById')->with(4)->andReturn($promo);
    $service->allows('findProductById')->with(17)->andReturn(productTestCreateProductEntity(17)->setType(Service::CUSTOM));

    expect($service->repricedDiscount($order, 24.0))->toBe($expected);
})->with([
    'recurring percentage' => [Promo::PERCENTAGE, true, '1M', 12.0],
    'an order stored with a lower-case cycle' => [Promo::PERCENTAGE, true, '1m', 12.0],
    'now a cycle the promotion does not cover' => [Promo::PERCENTAGE, true, '1Y', 0.0],
    'recurring fixed amount' => [Promo::ABSOLUTE, true, '1M', 6.0],
    'no recurring promotion' => [Promo::PERCENTAGE, false, '1M', 6.0],
]);

test('a promotion on an existing order leaves the order\'s options out unless it covers them', function (bool $covers, float $expected): void {
    // Product 10 + an option of 5 in the default currency (10 at rate 2): the order is 20, quantity 2.
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE product_option_group_product (group_id INTEGER, product_id INTEGER)');
    $db->executeStatement('CREATE TABLE promo_option (promo_id INTEGER PRIMARY KEY, include_options INTEGER NOT NULL, updated_at TEXT NOT NULL)');
    $db->insert('promo_option', ['promo_id' => 4, 'include_options' => (int) $covers, 'updated_at' => '2026-11-14 00:00:00']);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getConnection')->andReturn($db);
    $di = container();
    $di['dbal'] = $db;
    $di['em'] = $em;
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('isPromoApplicableToProduct')->andReturnTrue();
    $service->setDi($di);
    $config = ['period' => '1M', 'option_lines' => [['title' => 'RAM', 'price' => 5.0]]];

    expect($service->getOrderPromoDiscount(Mockery::mock(Product::class), productTestCreatePromoEntity(4)->setType(Promo::PERCENTAGE)->setValue(50), $config, 20.0, 2.0, 2.0))->toBe($expected);
})->with([
    '50% of the product part only (2 x 10)' => [false, 10.0],
    'options included: 50% of the whole 2 x 20' => [true, 20.0],
]);

test('release reserved promo redemptions for invoice releases reservations and decrements operational counter', function (): void {
    $service = new Service();
    $invoice = productTestCreateInvoiceModel(11);

    $checkoutRedemption = (new PromoRedemption())
        ->setPromoId(7)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_RESERVED);
    $secondCheckoutRedemption = (new PromoRedemption())
        ->setPromoId(7)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_RESERVED);
    $renewalRedemption = (new PromoRedemption())
        ->setPromoId(7)
        ->setPhase(PromoRedemption::PHASE_RENEWAL)
        ->setStatus(PromoRedemption::STATUS_RESERVED);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('findBy')->once()->with([
        'invoiceId' => 11,
        'status' => PromoRedemption::STATUS_RESERVED,
    ])->andReturn([$checkoutRedemption, $secondCheckoutRedemption, $renewalRedemption]);
    $repoMock->allows('sharesUse')->andReturnFalse();

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('decrementUsage')->once()->with(7, 2, Mockery::type(DateTimeInterface::class));

    $di = container();
    $di['em'] = new class($promoRepo, $repoMock) {
        public int $flushCalls = 0;

        public function __construct(private readonly object $promoRepo, private readonly object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }

        public function flush(): void
        {
            ++$this->flushCalls;
        }
    };

    $service->setDi($di);
    $service->releaseReservedPromoRedemptionsForInvoice($invoice, 'invoice_deleted');

    expect($checkoutRedemption->getStatus())->toBe(PromoRedemption::STATUS_RELEASED);
    expect($renewalRedemption->getStatus())->toBe(PromoRedemption::STATUS_RELEASED);
    expect($checkoutRedemption->getReleaseReason())->toBe('invoice_deleted');
    expect($di['em']->flushCalls)->toBe(1);
});

test('compensateCheckoutPromoFailure deletes orphaned redemptions and decrements usage', function (): void {
    $service = new Service();

    $promo = productTestCreatePromoEntity(7)->setCode('COMPENSATE');

    $redemption = new PromoRedemption();
    $redemption->setPromoId(7);
    $redemption->setClientOrderId(42);
    $redemption->setStatus(PromoRedemption::STATUS_COMMITTED);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with(['promoId' => 7, 'clientOrderId' => [42, 43]])
        ->andReturn([$redemption]);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('decrementUsage')
        ->once()
        ->with(7, 1, Mockery::type(DateTimeInterface::class));

    $emMock = new class($promoRepo, $redemptionRepo) {
        public int $removeCalls = 0;

        public function __construct(
            private readonly object $promoRepo,
            private readonly object $redemptionRepo,
        ) {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }

        public function remove(object $entity): void
        {
            ++$this->removeCalls;
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);
    $service->compensateCheckoutPromoFailure($promo, [42, 43], 2);

    expect($emMock->removeCalls)->toBe(1);
});

test('update promo', function (string $endAt, ?string $stored): void {
    $service = new Service();
    $data = [
        'code' => 'GO',
        'type' => 'absolute',
        'value' => 10,
        'active' => true,
        'freesetup' => true,
        'once_per_client' => true,
        'recurring' => false,
        'maxuses' => '1',
        'used' => '0',
        'start_at' => '2012-01-01',
        'products' => 'domain',
        'periods' => [],
    ];

    $promoEntity = new Promo();
    $promoEntity->setCode('OLD');
    $promoEntity->setStartAt(new DateTime('2011-01-01'))->setEndAt(new DateTime('2011-01-31'));
    $reflection = new ReflectionProperty($promoEntity, 'id');
    $reflection->setValue($promoEntity, 1);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'GO'])->andReturn(null);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new \ClientFence\Log();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->updatePromo($promoEntity, ['end_at' => $endAt] + $data);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
    expect($promoEntity->getStartAt()->format('Y-m-d H:i:s'))->toBe('2012-01-01 00:00:00');
    expect($promoEntity->getEndAt()?->format('Y-m-d H:i:s'))->toBe($stored);

    // CF-765: an empty date clears the stored one, a date that is not sent stays.
    $service->updatePromo($promoEntity, ['start_at' => '']);
    expect($promoEntity->getStartAt())->toBeNull();
    expect($promoEntity->getEndAt()?->format('Y-m-d H:i:s'))->toBe($stored);
})->with([
    // CF-761: an end date lasts through its day; one with a time stays as given.
    'a date' => ['2012-01-02', '2012-01-02 23:59:59'],
    'a date and time' => ['2012-01-02 15:30:00', '2012-01-02 15:30:00'],
    'midnight as given' => ['2012-01-02 00:00:00', '2012-01-02 00:00:00'],
    'no end' => ['', null],
]);

test('delete promo', function (): void {
    $service = new Service();
    $promoEntity = productTestCreatePromoEntity(1)
        ->setCode('PROMO');

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('countByPromoId')->once()->with(1)->andReturn(0);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('countLinkedOrdersByPromoId')->once()->with(1)->andReturn(0);

    $emMock = new readonly class($promoRepo, $redemptionRepo) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }

        public function remove(object $entity): void
        {
            assert($entity instanceof Promo);
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database')->shouldIgnoreMissing();
    $di['logger'] = new \ClientFence\Log();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->deletePromo($promoEntity);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('delete promo blocks deletion when redemption history exists', function (): void {
    $service = new Service();
    $promoEntity = productTestCreatePromoEntity(1);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('countByPromoId')->once()->with(1)->andReturn(1);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldNotReceive('countLinkedOrdersByPromoId');

    $emMock = new readonly class($promoRepo, $redemptionRepo) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }
    };

    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database')->shouldIgnoreMissing();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect(fn (): bool => $service->deletePromo($promoEntity))
        ->toThrow(ClientFence\InformationException::class, 'Promotions with redemption history cannot be deleted. Disable the promotion instead.');
});

test('delete promo blocks deletion when linked orders exist without ledger history', function (): void {
    $service = new Service();
    $promoEntity = productTestCreatePromoEntity(1);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('countByPromoId')->once()->with(1)->andReturn(0);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('countLinkedOrdersByPromoId')->once()->with(1)->andReturn(1);

    $emMock = new readonly class($promoRepo, $redemptionRepo) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect(fn (): bool => $service->deletePromo($promoEntity))
        ->toThrow(ClientFence\InformationException::class, 'Promotions with redemption history cannot be deleted. Disable the promotion instead.');
});

test('is promo linked to tld returns true when promo has no product restrictions', function (): void {
    $service = new Service();
    $promo = new Promo();

    $tld = productTestCreateTldModel(['id' => 1]);

    expect($service->isPromoLinkedToTld($promo, $tld))->toBeTrue();
});

test('is promo linked to tld uses main domain product linkage', function (): void {
    $service = new Service();
    $promo = new Promo();
    $promo->setProducts(json_encode([10]));

    $domainProduct = productTestCreateProductEntity(10)
        ->setIsAddon(false);

    $tld = productTestCreateTldModel(['id' => 1]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getMainDomainProduct')->once()->andReturn($domainProduct);

    expect($serviceMock->isPromoLinkedToTld($promo, $tld))->toBeTrue();
});

test('is promo linked to tld returns false when domain product is not linked', function (): void {
    $service = new Service();
    $promo = new Promo();
    $promo->setProducts(json_encode([25]));

    $domainProduct = productTestCreateProductEntity(10)
        ->setIsAddon(false);

    $tld = productTestCreateTldModel(['id' => 1]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getMainDomainProduct')->once()->andReturn($domainProduct);

    expect($serviceMock->isPromoLinkedToTld($promo, $tld))->toBeFalse();
});

test('get product search query', function (): void {
    $service = new Service();
    $data = [
        'search' => 'keyword',
        'type' => 'domain',
        'status' => 'active',
        'show_hidden' => true,
    ];

    $di = container();

    $service->setDi($di);

    $repo = Mockery::mock(ProductRepository::class);
    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class)->shouldIgnoreMissing();
    $repo->shouldReceive('getSearchQueryBuilder')->once()->with($data)->andReturn($qb);

    $di = container();
    $di['em'] = new readonly class($repo) {
        public function __construct(private ProductRepository $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $service->setDi($di);

    $result = $service->getProductSearchQueryBuilder($data);

    expect($result)->toBe($qb);
});

test('to product category api array', function (): void {
    $service = new Service();
    $model = productTestCreateProductCategoryEntity(1)
        ->setTitle('Category')
        ->setDescription('Description')
        ->setIconUrl('http://urltoimg.com/img.jpg');

    $modelProduct = productTestCreateProductEntity(1)->setType('custom');
    $categoryProductsArr = [
        $modelProduct,
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serviceMock->shouldReceive('getCategoryProducts')->atLeast()->once()->andReturn($categoryProductsArr);

    $apiArrayResult = [
        'price_starting_from' => 1,
    ];
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($apiArrayResult);

    $serviceMock->setDi(container());
    $result = $serviceMock->toProductCategoryApiArray($model);
    expect($result)->toBeArray();
});

test('category products with a switched-off service module are visible only to staff', function (?object $identity, array $expected): void {
    $category = productTestCreateProductCategoryEntity(1);
    $unavailable = productTestCreateProductEntity(1)->setType('example');
    $available = productTestCreateProductEntity(2)->setType(Service::CUSTOM);
    $repo = Mockery::mock(ProductRepository::class);
    $repo->shouldReceive('findEnabledVisibleByCategoryId')->once()->with(1)->andReturn([$unavailable, $available]);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($repo);
    $di['request_cache'] = new ArrayObject(['module_manifests' => ['serviceexample' => [], 'servicecustom' => []]]);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->andReturnUsing(fn (Product $product): array => ['id' => $product->getId()]);
    $service->setDi($di);

    expect(array_column($service->toProductCategoryApiArray($category, true, $identity)['products'], 'id'))->toBe($expected);
})->with([
    'a guest' => [null, [2]],
    'staff' => [fn (): object => createEntity(ClientFence\Mod\Staff\Entity\Admin::class), [1, 2]],
]);

test('to product category api array starting from value not zero', function (): void {
    $service = new Service();
    $model = productTestCreateProductCategoryEntity(1);

    $modelProduct = productTestCreateProductEntity(1)->setType('custom');
    $categoryProductsArr = [
        $modelProduct,
        $modelProduct,
        $modelProduct,
        $modelProduct,
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serviceMock->shouldReceive('getCategoryProducts')->atLeast()->once()->andReturn($categoryProductsArr);

    $min = 1;

    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn(
        ['price_starting_from' => 4],
        ['price_starting_from' => 5],
        ['price_starting_from' => 2],
        ['price_starting_from' => $min],
    );

    $serviceMock->setDi(container());
    $result = $serviceMock->toProductCategoryApiArray($model);
    expect($result)->toBeArray();
    expect($result['price_starting_from'])->toEqual($min);
});

test('find one active by id', function (): void {
    $service = new Service();
    $model = productTestCreateProductEntity(1);

    $repo = Mockery::mock(ProductRepository::class);
    $repo->shouldReceive('findActiveById')->once()->with(1)->andReturn($model);

    $di = container();
    $di['em'] = new readonly class($repo) {
        public function __construct(private ProductRepository $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $service->setDi($di);
    $result = $service->findOneActiveById(1);
    expect($result)->toBeInstanceOf(Product::class);
});

test('find one active by id excludes a product with a switched-off service module', function (): void {
    $product = productTestCreateProductEntity(1)->setType('example');
    $repo = Mockery::mock(ProductRepository::class);
    $repo->shouldReceive('findActiveById')->once()->with(1)->andReturn($product);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($repo);
    $di['request_cache'] = new ArrayObject(['module_manifests' => ['serviceexample' => []]]);
    $service = new Service();
    $service->setDi($di);

    expect($service->findOneActiveById(1))->toBeNull();
});

test('find one active by slug', function (): void {
    $service = new Service();
    $model = productTestCreateProductEntity(1);

    $repo = Mockery::mock(ProductRepository::class);
    $repo->shouldReceive('findActiveBySlug')->once()->with('product/1')->andReturn($model);

    $di = container();
    $di['em'] = new readonly class($repo) {
        public function __construct(private ProductRepository $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $service->setDi($di);
    $result = $service->findOneActiveBySlug('product/1');
    expect($result)->toBeInstanceOf(Product::class);
});

test('get product category search query builder', function (): void {
    $service = new Service();
    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class)->shouldIgnoreMissing();
    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('getEnabledVisibleSearchQueryBuilder')->once()->andReturn($qb);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo);

    $service->setDi($di);
    $result = $service->getProductCategorySearchQueryBuilder([]);
    expect($result)->toBe($qb);
});

test('get starting from price type free', function (): void {
    $service = new Service();
    $productModel = productTestCreateProductEntity(1)->setProductPaymentId(1);

    $productPaymentModel = productTestCreateProductPaymentEntity(1)
        ->setType(ProductPayment::FREE);

    $paymentRepo = Mockery::mock(ProductPaymentRepository::class);
    $paymentRepo->shouldReceive('find')->once()->with(1)->andReturn($productPaymentModel);

    $di = container();
    $di['em'] = productTestCreateProductPaymentEntityManager($paymentRepo);

    $service->setDi($di);
    $result = $service->getStartingFromPrice($productModel);

    expect($result)->toBeInt();
    expect($result)->toEqual('0');
});

test('get starting from price payment not defined', function (): void {
    $service = new Service();
    $productModel = productTestCreateProductEntity(1);

    $result = $service->getStartingFromPrice($productModel);

    expect($result)->toBeNull();
});

test('get starting from price domain type', function (): void {
    $service = new Service();
    $productModel = productTestCreateProductEntity(1)
        ->setType(Service::DOMAIN)
        ->setProductPaymentId(1);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getStartingDomainPrice')->atLeast()->once()->andReturn(10.00);
    $serviceMock->shouldNotReceive('getStartingPrice');

    $result = $serviceMock->getStartingFromPrice($productModel);
    expect($result)->not->toBeNull();
});

test('get upgradable pairs', function (): void {
    $service = new Service();
    $productModel = productTestCreateProductEntity(1)->setUpgrades('{}');

    $expected = [];

    $result = $service->getUpgradablePairs($productModel);
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('get product titles by ids', function (): void {
    $service = new Service();
    $ids = ['1', '2'];
    $expected = [
        1 => 'test',
        2 => 'Another',
    ];
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('findByIds')->once()->with([1, 2])->andReturn([
        productTestCreateProductEntity(1)->setTitle('test'),
        productTestCreateProductEntity(2)->setTitle('Another'),
    ]);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);

    $service->setDi($di);

    $result = $service->getProductTitlesByIds($ids);
    expect($result)->toBeArray();
    expect($result)->toBe($expected);
});

test('get category products', function (): void {
    $service = new Service();
    $productCategoryModel = productTestCreateProductCategoryEntity(1);

    $productModel = productTestCreateProductEntity(1);
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('findEnabledVisibleByCategoryId')->once()->with((int) $productCategoryModel->getId())->andReturn([$productModel]);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);

    $service->setDi($di);
    $result = $service->getCategoryProducts($productCategoryModel);
    expect($result)->toBeArray();
});

test('to product payment api array', function (): void {
    $service = new Service();
    $productPaymentModel = productTestCreateProductPaymentEntity(1);

    $result = $service->toProductPaymentApiArray($productPaymentModel);
    expect($result)->toBeArray();
});

test('get starting price', function (): void {
    $service = new Service();
    $productPaymentModel = productTestCreateProductPaymentEntity(1)
        ->setType(ProductPayment::RECURRENT);

    $minPrice = 1;

    $productPaymentModel->setPeriodPricing('w', 2, 0, true);
    $productPaymentModel->setPeriodPricing('m', 4, 0, true);
    $productPaymentModel->setPeriodPricing('q', 8, 0, true);
    $productPaymentModel->setPeriodPricing('b', $minPrice, 0, true);
    $productPaymentModel->setPeriodPricing('a', 10, 0, true);
    $productPaymentModel->setPeriodPricing('bia', 12, 0, true);
    $productPaymentModel->setPeriodPricing('tria', 14, 0, true);

    $result = $service->getStartingPrice($productPaymentModel);
    expect($result)->toBeNumeric();
    expect($result)->toEqual($minPrice);
});

test('can upgrade to returns true', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getUpgradablePairs')->atLeast()->once()->andReturn(['2' => 'Hosting']);

    $productModel = productTestCreateProductEntity(1);
    $newProductModel = productTestCreateProductEntity(2);

    $result = $serviceMock->canUpgradeTo($productModel, $newProductModel);
    expect($result)->toBeTrue();
});

test('can upgrade to upgrade is impossible', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getUpgradablePairs')->atLeast()->once()->andReturn(['4' => 'Domain']);

    $productModel = productTestCreateProductEntity(1);
    $newProductModel = productTestCreateProductEntity(2);

    $result = $serviceMock->canUpgradeTo($productModel, $newProductModel);
    expect($result)->toBeFalse();
});

test('can upgrade to same products', function (): void {
    $service = new Service();
    $productModel = productTestCreateProductEntity(1);
    $newProductModel = productTestCreateProductEntity(1);

    $result = $service->canUpgradeTo($productModel, $newProductModel);
    expect($result)->toBeFalse();
});

test('assert upgrade allowed by ids throws helpful exception', function (): void {
    $service = new Service();
    $currentProduct = productTestCreateProductEntity(1)
        ->setTitle('Starter');
    $upgradeProduct = productTestCreateProductEntity(2)
        ->setTitle('Pro');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getUpgradablePairsByProductId')->once()->with(1)->andReturn([]);
    $serviceMock->shouldReceive('findProductById')->twice()->andReturnUsing(fn ($id): Product => match ($id) {
        1 => $currentProduct,
        2 => $upgradeProduct,
    });

    expect(fn () => $serviceMock->assertUpgradeAllowedByIds(1, 2))
        ->toThrow(ClientFence\InformationException::class, 'Sorry, but "Starter" is not allowed to be upgraded to "Pro"');
});

test('prepareCartProductConfig strips client-supplied admin-controlled keys', function (): void {
    $service = new Service();

    $product = productTestCreateProductEntity(1)
        ->setType('hosting')
        ->setConfig('{"hosting_plan_id":1,"server_id":2,"allow_domain_register":true}');

    // Real class implementing the contract. Using stdClass + a closure property
    // would NOT satisfy method_exists(), which is how the central filter detects
    // the allowlist. An anonymous class is the smallest vehicle that does.
    $hostingService = new class {
        public function clientSettableConfigKeys(): array
        {
            return ['period', 'domain', 'quantity'];
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicehosting' => $hostingService,
        'extension' => extensionServiceWithoutClientfence(),
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);

    $clientConfig = [
        'period' => '1M',
        'domain' => ['action' => 'owndomain', 'owndomain_sld' => 'example', 'owndomain_tld' => '.com'],
        'quantity' => 1,
        'hosting_plan_id' => 999,   // injected - should be stripped
        'server_id' => 999,         // injected - should be stripped
        'reseller' => true,         // injected - should be stripped
    ];

    $result = $service->prepareCartProductConfig($product, $clientConfig);

    // Allowlisted client fields pass through.
    expect($result)->toHaveKey('period');
    expect($result)->toHaveKey('domain');
    expect($result)->toHaveKey('quantity');

    // Client-injected admin-controlled fields are stripped. Any values for
    // those fields present in the result must come from attachOrderConfig's
    // own merge with the product config, not from the client input. Since
    // our stub here has no attachOrderConfig, no merge happens - so the
    // injected keys must be absent entirely.
    expect($result)->not->toHaveKey('hosting_plan_id');
    expect($result)->not->toHaveKey('server_id');
    expect($result)->not->toHaveKey('reseller');
});

test('prepareCartProductConfig keeps staff fields and skips the order form check for a staff order', function (bool $staff): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setType('custom')->setConfig('{}');
    $customService = new class {
        public int $formChecks = 0;

        public function clientSettableConfigKeys(): array
        {
            return ['period'];
        }

        public function validateCustomForm(array $config, array $product): void
        {
            ++$this->formChecks;
        }
    };
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicecustom' => $customService,
        'extension' => extensionServiceWithoutClientfence(),
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });
    $service->setDi($di);

    $result = $service->prepareCartProductConfig($product, ['period' => '1M', 'import' => 1, 'username' => 'old'], $staff);

    expect(isset($result['import'], $result['username']))->toBe($staff)
        ->and($customService->formChecks)->toBe($staff ? 0 : 1);
})->with(['staff order' => [true], 'client cart' => [false]]);

test('prepareCartProductConfig preserves all allowlisted client keys', function (): void {
    $service = new Service();

    $product = productTestCreateProductEntity(1)
        ->setType('hosting')
        ->setConfig('{"hosting_plan_id":1}');

    $hostingService = new class {
        public function clientSettableConfigKeys(): array
        {
            return ['period', 'domain', 'quantity', 'multiple'];
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicehosting' => $hostingService,
        'extension' => extensionServiceWithoutClientfence(),
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);

    $clientConfig = [
        'period' => '1Y',
        'domain' => ['action' => 'owndomain', 'owndomain_sld' => 'example', 'owndomain_tld' => '.com'],
        'quantity' => 2,
        'multiple' => 1,
    ];

    $result = $service->prepareCartProductConfig($product, $clientConfig);

    expect($result['period'])->toBe('1Y');
    expect($result['quantity'])->toBe(2);
    expect($result['multiple'])->toBe(1);
    expect($result['domain'])->toHaveKey('action', 'owndomain');
});

test('prepareCartProductConfig does not filter when service has no clientSettableConfigKeys', function (): void {
    $service = new Service();

    // A custom service that does NOT implement the contract.
    $product = productTestCreateProductEntity(1)
        ->setType('custom')
        ->setConfig('{"some_admin_field":"admin_value"}');

    $customService = new stdClass();

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicecustom' => $customService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);

    $clientConfig = [
        'period' => '1M',
        'arbitrary_field' => 'attacker_value',
        'another_field' => 12345,
    ];

    $result = $service->prepareCartProductConfig($product, $clientConfig);

    // Backward-compat: nothing is stripped when the contract is unimplemented.
    expect($result)->toHaveKey('arbitrary_field', 'attacker_value');
    expect($result)->toHaveKey('another_field', 12345);
    expect($result)->toHaveKey('period', '1M');
});

// CF-440: the hosting module's domain check reads the quote stamp, which a client cannot set itself.
test('prepareCartProductConfig shows a quote to the module check (CF-440)', function (bool $quote): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setType('hosting')->setConfig('{}');
    $hostingService = new class {
        public array $checked = [];

        public function clientSettableConfigKeys(): array
        {
            return ['period'];
        }

        public function validateOrderData(array &$data, $product = null): void
        {
            $this->checked = $data;
        }
    };
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicehosting' => $hostingService,
        'extension' => extensionServiceWithoutClientfence(),
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });
    $service->setDi($di);

    $service->prepareCartProductConfig($product, ['period' => '1M', ClientFence\Mod\Cart\Service::CART_QUOTE_KEY => true], false, $quote);

    expect(isset($hostingService->checked[ClientFence\Mod\Cart\Service::CART_QUOTE_KEY]))->toBe($quote);
})->with(['quote' => [true], 'client cart' => [false]]);

test('prepareCartProductConfig checks a hosting domain for the client of a staff order', function (): void {
    $hosting = Mockery::mock(ClientFence\Mod\Servicehosting\Service::class);
    $hosting->shouldReceive('attachOrderConfig')->andReturnArg(1);
    $hosting->shouldReceive('validateOrderData')->once()->with(Mockery::type('array'), Mockery::type(Product::class), 5);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'servicehosting' ? $hosting : extensionServiceWithoutClientfence());
    $service = new Service();
    $service->setDi($di);

    $service->prepareCartProductConfig(productTestCreateProductEntity(1)->setType('hosting')->setConfig('{}'), ['period' => '1M'], true, false, 5);
});

test('prepareCartProductConfig drops staff-only order form fields from a client cart only (CF-426)', function (bool $staff): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setType('custom')->setConfig('{}')->setFormId(5);
    $formbuilder = new class {
        public function getForm(int $id): array
        {
            return ['id' => $id, 'fields' => [
                ['id' => 1, 'name' => 'server_ip', 'hidden' => '0'],
                ['id' => 2, 'name' => 'whmcs_field_9', 'hidden' => '1'],
                // A hidden field named as an order key never drops the client's own key.
                ['id' => 3, 'name' => 'period', 'hidden' => '1'],
            ]];
        }
    };
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicecustom' => new stdClass(),
        'formbuilder' => $formbuilder,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });
    $service->setDi($di);

    $result = $service->prepareCartProductConfig($product, ['period' => '1M', 'server_ip' => '192.0.2.1', 'whmcs_field_9' => ['on']], $staff);

    expect($result['period'])->toBe('1M')
        ->and($result['server_ip'])->toBe('192.0.2.1')
        ->and(isset($result['whmcs_field_9']))->toBe($staff);
})->with(['staff order' => [true], 'client cart' => [false]]);

test('prepareCartProductConfig keeps "Already set up" and "Start date" for staff only, also without clientSettableConfigKeys', function (bool $staff): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setType('custom')->setConfig('{}');
    $di = container();
    $di['request_cache'] = new ArrayObject(['module_manifests' => [
        'servicecustom' => ['service' => ['import' => true, 'import_fields' => [['key' => 'account_id', 'label' => 'Account ID']]]],
    ]]);
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicecustom' => new stdClass(),
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });
    $service->setDi($di);

    $importFields = ['account_id' => 'a1'];
    $result = $service->prepareCartProductConfig($product, ['period' => '1M', 'import' => 1, 'import_fields' => 'form answer', '_import_fields' => $importFields, '_start_date' => '2025-03-10'], $staff);

    expect(isset($result['import']))->toBe($staff)
        ->and($result['_import_fields'] ?? null)->toBe($staff ? $importFields : null)
        ->and($result['import_fields'])->toBe('form answer')
        ->and(isset($result['_start_date']))->toBe($staff)
        ->and($result['period'])->toBe('1M');
})->with(['staff order' => [true], 'client cart' => [false]]);

test('enrich promo redemption builds invoice serie_nr from serie and nr', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('findInvoiceSummary')->once()->with(10)->andReturn([
        'id' => 10,
        'serie' => 'INV-',
        'nr' => '42',
        'status' => 'paid',
        'created_at' => '2026-09-01 00:00:00',
    ]);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $systemService = Mockery::mock(ClientFence\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')->once()->with('invoice_number_padding')->andReturn('5');

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $result = $service->enrichPromoRedemptionApiArray(['id' => 1, 'invoice_id' => 10]);

    expect($result['invoice'])->toMatchArray([
        'id' => 10,
        'serie_nr' => 'INV-00042',
        'status' => 'paid',
    ]);
});

test('enrich promo redemption falls back to invoice id for non-numeric nr', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('findInvoiceSummary')->once()->with(10)->andReturn([
        'id' => 10,
        'serie' => 'INV-',
        'nr' => '0042-A',
        'status' => 'unpaid',
        'created_at' => '2026-09-01 00:00:00',
    ]);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $systemService = Mockery::mock(ClientFence\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')->once()->with('invoice_number_padding')->andReturn('5');

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $result = $service->enrichPromoRedemptionApiArray(['id' => 1, 'invoice_id' => 10]);

    expect($result['invoice']['serie_nr'])->toBe('INV-00010');
});

test('enrich promo redemption leaves invoice serie_nr null when invoice is missing', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('findInvoiceSummary')->once()->with(10)->andReturn(null);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $systemService = Mockery::mock(ClientFence\Mod\System\Service::class);
    $systemService->shouldNotReceive('getParamValue');

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $result = $service->enrichPromoRedemptionApiArray(['id' => 1, 'invoice_id' => 10]);

    expect($result['invoice'])->toMatchArray([
        'id' => 10,
        'serie_nr' => null,
        'status' => null,
    ]);
});

test('partial category updates retain omitted fields and allow explicit clearing', function (): void {
    $category = (new ProductCategory())->setTitle('Saved')->setDescription('Description')->setIconUrl('icon.svg');
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);
    $service->updateCategory($category, description: '');
    expect($category->getTitle())->toBe('Saved')->and($category->getIconUrl())->toBe('icon.svg')
        ->and($category->getDescription())->toBe('')->and($category->getUpdatedAt())->not->toBeNull();
});

test('the upgrades "whole category" switch is saved in the upgrades list and kept when a save leaves it out (CF-107)', function (): void {
    $service = new Service();
    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new \ClientFence\Log();
    $service->setDi($di);
    $product = productTestCreateProductEntity(1);
    $saved = fn (): ?array => json_decode($product->getUpgrades() ?? 'null', true);

    $service->updateProduct($product, ['upgrades' => ['', '5'], 'upgrades_category' => '1']);
    expect($saved())->toBe([ClientFence\Mod\Order\Upgrades::CATEGORY, '5']);

    // New ticks without the switch field (API callers, old forms): the switch stays on.
    $service->updateProduct($product, ['upgrades' => ['', '6']]);
    expect($saved())->toBe([ClientFence\Mod\Order\Upgrades::CATEGORY, '6']);
    $service->updateProduct($product, ['title' => 'Renamed']);
    expect($saved())->toBe([ClientFence\Mod\Order\Upgrades::CATEGORY, '6']);

    // Off keeps the ticks; off with no ticks clears the list.
    $service->updateProduct($product, ['upgrades_category' => '0']);
    expect($saved())->toBe(['6']);
    $service->updateProduct($product, ['upgrades' => [''], 'upgrades_category' => '0']);
    expect($product->getUpgrades())->toBeNull();
});

test('Prorata Billing days are saved as numbers and checked (CF-145)', function (): void {
    $service = new Service();
    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new \ClientFence\Log();
    $service->setDi($di);
    $product = productTestCreateProductEntity(1)->setConfig(json_encode(['affiliate_payout' => 'none']));
    $config = fn (): array => json_decode((string) $product->getConfig(), true);

    $service->updateProduct($product, ['config' => ['prorata_day' => '31', 'prorata_charge_next' => '']]);
    expect($config())->toBe(['affiliate_payout' => 'none', 'prorata_day' => 31, 'prorata_charge_next' => 0]);

    foreach (['32', '-1', '1.5', 'x'] as $bad) {
        expect(fn () => $service->updateProduct($product, ['config' => ['prorata_day' => $bad]]))
            ->toThrow(ClientFence\InformationException::class, 'The prorata day must be a day of the month from 1 to 31.');
    }
    expect($config()['prorata_day'])->toBe(31);
});

test('a product shows clients its free domain terms but never its server settings (CF-146)', function (): void {
    $config = [
        'allow_domain_register' => true, 'free_domain' => '1', 'free_transfer' => '0', 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y', '2Y'],
        'free_domain_renewals' => '1', 'server_id' => 2, 'hosting_plan_id' => 3, 'reseller' => true,
    ];

    // The one-page checkout prices the plan's free domain with them (checkout.js), as the cart does, and says
    // whether the domain renews free (CF-165).
    expect((new ReflectionMethod(Service::class, 'getPublicConfig'))->invoke(new Service(), $config))->toBe([
        'allow_domain_register' => true, 'free_domain' => '1', 'free_transfer' => '0', 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y', '2Y'],
        'free_domain_renewals' => '1',
    ]);
});

test('renewals skip an automatic promotion when the stored brand excludes it or is unavailable', function (bool $available): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT, promo_id INTEGER, promo_recurring INTEGER, promo_used INTEGER, discount REAL, updated_at TEXT)');
    $db->insert('client_order', ['id' => 9, 'client_id' => 7, 'site' => 'brand/shop']);
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 9, 'product_id' => 2, 'config' => '{}', 'period' => '1M', 'currency' => 'USD'] as $key => $value) {
        $order->{$key} = $value;
    }
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 7;

    $service = Mockery::mock(Service::class)->makePartial();
    $promo = productTestCreatePromoEntity(4)->setRecurring(true);
    $product = Mockery::mock(Product::class);
    $product->allows('getType')->andReturn('custom');
    $repo = Mockery::mock(PromoRepository::class);
    $repo->allows('findBy')->andReturn([$promo]);
    $service->allows('getPromoRepository')->andReturn($repo);
    $service->allows('findProductById')->andReturn($product);
    $service->allows(['isPromoAvailableForClientGroup' => true, 'canClientUsePromo' => true, 'getOrderPromoDiscount' => 5.0, 'getPromoDiscountTitle' => 'AUTO']);
    $service->allows('usePromo');
    $rates = Mockery::mock();
    $rates->allows('getRateByCode')->andReturn(1.0);
    $currency = Mockery::mock();
    $currency->allows('getCurrencyRepository')->andReturn($rates);
    $brand = new class($available) {
        public function __construct(private bool $available)
        {
        }

        public function siteByKey(string $key): ?\ClientFence\Site
        {
            return $this->available ? new \ClientFence\Site('https://shop.example.test/', 'shop.example.test', $key) : null;
        }

        public function visibility(string $resource, \ClientFence\Site $site): ?array
        {
            return $site->key === 'brand/shop' ? [] : null;
        }
    };
    $extension = Mockery::mock();
    $extension->allows('getCoreAndActiveModules')->andReturn(['brand']);
    $mod = Mockery::mock(\ClientFence\Module::class);
    $mod->allows(['hasManifest' => true, 'getManifest' => ['sites' => true], 'cannotRun' => null]);
    $di = container();
    $di['dbal'] = $db;
    $di['request'] = \Symfony\Component\HttpFoundation\Request::create(SYSTEM_URL . ($available ? 'api/admin/invoice/renewal' : ''));
    $di['mod'] = $di->protect(fn () => $mod);
    $di['mod_service'] = $di->protect(fn (string $name) => match (strtolower($name)) {
        'extension' => $extension,
        'brand' => $brand,
        'currency' => $currency,
    });
    $service->setDi($di);

    expect($service->getAutoRenewalPromoAdjustment($order, $client, 50.0, 1.0))->toBeNull()
        ->and($db->fetchOne('SELECT promo_id FROM client_order WHERE id = 9'))->toBeNull();
})->with(['staff renewal on a brand that excludes the promo' => [true], 'renewal on an unavailable brand' => [false]]);

test('the promotion pages show the saved days, whatever the time zone of the viewer (CF-761)', function (string $page): void {
    $html = (string) file_get_contents(PATH_MODS . "/Product/templates/admin/$page.html.twig");
    preg_match_all('/promo\.(?:start|end)_at\|[a-z_]+(?:\([^)]*\))?/', $html, $shown);

    expect($shown[0])->not->toBeEmpty()->each->toMatch("/\\|(?:format_date\\(timezone=false\\)|date\\('Y-m-d', false\\))$/");
})->with(['mod_product_promos', 'mod_product_promo']);

test('a typed price that is no number is refused before anything of the product is saved (CF-852)', function (array $data, string $field): void {
    $service = new Service();
    $di = container();
    $payment = productTestCreateProductPaymentEntity(1)->setType(ProductPayment::FREE);
    $paymentRepo = Mockery::mock(ProductPaymentRepository::class);
    $paymentRepo->allows('find')->andReturn($payment);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getRepository')->andReturn($paymentRepo);
    $em->shouldNotReceive('flush');
    $di['em'] = $em;
    $service->setDi($di);
    $product = productTestCreateProductEntity(1)->setProductPaymentId(1);

    expect(fn () => $service->updateProduct($product, $data))->toThrow(ClientFence\InformationException::class, $field . ' must be a valid number.')
        ->and($payment->getType())->toBe(ProductPayment::FREE)
        ->and($payment->getPeriodPrice('m'))->toBe(0.0);
})->with([
    'one-time price' => [['pricing' => ['type' => 'once', 'once' => ['price' => '1,234.50', 'setup' => '']]], 'Price'],
    'one-time setup' => [['pricing' => ['type' => 'once', 'once' => ['price' => '5', 'setup' => '19,99']]], 'Setup Price'],
    'the second period' => [['pricing' => ['type' => 'recurrent', 'recurrent' => ['1M' => ['price' => '10', 'setup' => '0', 'enabled' => 1], '1Y' => ['price' => '99,90']]]], 'Price'],
    'the affiliate amount' => [['pricing' => ['type' => 'once', 'once' => ['price' => '5']], 'config' => ['affiliate_amount' => '2,5']], 'Amount'],
]);

test('an amount below zero of a product is refused (CF-862)', function (string $key, string $field): void {
    expect(fn () => Service::checkPrices(['config' => [$key => '-1']]))->toThrow(ClientFence\InformationException::class, $field . ' cannot be negative.');
})->with([['affiliate_amount', 'Amount'], ['unit_price', 'Price per unit a month'], ['unit_minimum', 'Minimum a month']]);

test('a price or setup price below zero is refused (CF-871)', function (string $key, string $field): void {
    expect(fn () => Service::checkPrices(['pricing' => ['type' => 'recurrent', 'recurrent' => ['1M' => [$key => '-5']]]]))->toThrow(ClientFence\InformationException::class, $field . ' cannot be negative.');
})->with([['price', 'Price'], ['setup', 'Setup Price']]);

test('an empty price stays 0 and the other pricing type is not checked (CF-852)', function (): void {
    Service::checkPrices(['pricing' => ['type' => 'once', 'once' => ['price' => '', 'setup' => null], 'recurrent' => ['1M' => ['price' => '1,5']]], 'config' => ['unit_price' => '']]);
    Service::checkPrices(['pricing' => ['type' => 'free', 'once' => ['price' => '19,99']]]);
    expect(fn () => (new Service())->updateConfig(productTestCreateProductEntity(1), ['config' => ['unit_price' => '0,25']]))
        ->toThrow(ClientFence\InformationException::class, 'Price per unit a month must be a valid number.');
});

test('a discount that is no number is refused when a promotion is made and changed (CF-852)', function (): void {
    $service = new Service();
    $service->setDi(container());
    $promo = productTestCreatePromoEntity(1)->setCode('SAVE')->setType(Promo::ABSOLUTE)->setValue(5.0);

    expect(fn () => $service->createPromo('code', 'absolute', '19,99', [], [], [], []))->toThrow(ClientFence\InformationException::class, 'Discount Value must be a valid number.')
        ->and(fn () => $service->updatePromo($promo, ['value' => '1,234.50']))->toThrow(ClientFence\InformationException::class, 'Discount Value must be a valid number.')
        ->and($promo->getValue())->toBe(5.0);
});

test('a promotion that only makes the setup free is named by its code alone (CF-856)', function (string $type): void {
    $promo = productTestCreatePromoEntity(1)->setCode('NOSETUP')->setType($type)->setValue(0.0)->setFreeSetup(true);
    $service = new Service();
    $di = container();
    $di['api_guest'] = Mockery::mock();
    $service->setDi($di);

    expect($service->getPromoDiscountTitle($promo, 'USD'))->toBe('Promotional Code: NOSETUP');
})->with([Promo::PERCENTAGE, Promo::ABSOLUTE]);
