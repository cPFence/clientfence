<?php

declare(strict_types=1);

/**
 * ClientFence: the store's queries keep only the products a site offers (visible_ids, ClientFence\Site::visible()),
 * before paginating; null keeps every product, an empty list none.
 */

use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Entity\ProductCategory;
use ClientFence\Mod\Product\Repository\ProductCategoryRepository;
use ClientFence\Mod\Product\Repository\ProductRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

/** A store with category "Hosting" (products 1 and 2) and category "Mail" (product 3), in SQLite. */
function siteProductsStore(): EntityManager
{
    $config = ORMSetup::createAttributeMetadataConfig(paths: [dirname(__DIR__, 3) . '/Entity'], isDevMode: true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('ClientFenceTestProxies');
    $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
    (new SchemaTool($em))->createSchema([$em->getClassMetadata(Product::class), $em->getClassMetadata(ProductCategory::class)]);
    foreach (['Hosting', 'Mail'] as $title) {
        $em->persist((new ProductCategory())->setTitle($title));
    }
    $em->flush();
    foreach ([['Small', 1], ['Large', 1], ['Mailbox', 2]] as $i => [$title, $category]) {
        $em->persist((new Product())->setTitle($title)->setProductCategoryId($category)->setPriority($i)->setType('custom'));
    }
    $em->flush();

    return $em;
}

test('the store list and pairs keep only the products the site offers; without a limit every product', function (?array $offered, array $titles): void {
    $em = siteProductsStore();
    $products = new ProductRepository($em, $em->getClassMetadata(Product::class));
    $filters = ['status' => 'enabled', 'show_hidden' => false, 'visible_ids' => $offered];

    $listed = array_map(fn (Product $p): string => (string) $p->getTitle(), $products->getSearchQueryBuilder($filters)->getQuery()->getResult());

    expect($listed)->toBe($titles)
        ->and(array_values($products->getPairs($filters + ['products_only' => true, 'active_only' => true])))->toBe($titles);
})->with([
    'no site module' => [null, ['Small', 'Large', 'Mailbox']],
    'site B offers 2 and 3' => [[2, 3], ['Large', 'Mailbox']],
    'a site that offers none' => [[], []],
]);

test('the pairs answer a search by title or number', function (?string $search, array $titles): void {
    $em = siteProductsStore();

    expect(array_values((new ProductRepository($em, $em->getClassMetadata(Product::class)))->getPairs(['search' => $search])))->toBe($titles);
})->with([[null, ['Small', 'Large', 'Mailbox']], ['ma', ['Small', 'Mailbox']], ['2', ['Large']], ['2 cores', []], ['box mail', ['Mailbox']]]);

test('the store categories are those with a product the site offers', function (?array $offered, array $titles): void {
    $em = siteProductsStore();
    $categories = new ProductCategoryRepository($em, $em->getClassMetadata(ProductCategory::class));

    $listed = array_map(fn (ProductCategory $c): string => (string) $c->getTitle(), $categories->getEnabledVisibleSearchQueryBuilder($offered)->getQuery()->getResult());

    expect($listed)->toBe($titles);
})->with([
    'no site module' => [null, ['Hosting', 'Mail']],
    'site B offers only the mailbox' => [[3], ['Mail']],
    'a site that offers none' => [[], []],
]);

test('category links are generated from the title, including the empty-slug fallback', function (): void {
    $di = Tests\Helpers\container();
    $di['logger'] = new ClientFence\Log();
    $di['em'] = siteProductsStore();
    $service = new ClientFence\Mod\Product\Service();
    $service->setDi($di);

    $first = $service->createCategory('Web - Hosting!');
    $second = $service->createCategory('!!!');

    expect($service->findProductCategoryById($first)->getSlug())->toBe('web-hosting')
        ->and($service->findProductCategoryById($second)->getSlug())->toBe('category-' . $second);
});

test('duplicate generated category links get a numeric suffix', function (): void {
    $di = Tests\Helpers\container();
    $di['logger'] = new ClientFence\Log();
    $di['em'] = siteProductsStore();
    $service = new ClientFence\Mod\Product\Service();
    $service->setDi($di);
    $service->createCategory('Web Hosting');
    $id = $service->createCategory('Web Hosting');

    expect($service->findProductCategoryById($id)->getSlug())->toBe('web-hosting-2');
});

test('changing a category title keeps its link until staff edits the link', function (): void {
    $di = Tests\Helpers\container();
    $di['logger'] = new ClientFence\Log();
    $di['em'] = siteProductsStore();
    $service = new ClientFence\Mod\Product\Service();
    $service->setDi($di);
    $category = $service->findProductCategoryById($service->createCategory('Hosting'));
    $service->updateCategory($category, 'New title');
    expect($category->getSlug())->toBe('hosting');
    $service->updateCategory($category, store: ['slug' => 'new-link']);
    expect($service->findProductCategoryBySlug('hosting'))->toBeNull()
        ->and($service->findProductCategoryBySlug('new-link'))->toBe($category);
});

test('an invalid category link is refused', function (string $slug, string $message): void {
    $di = Tests\Helpers\container();
    $di['logger'] = new ClientFence\Log();
    $di['em'] = siteProductsStore();
    $service = new ClientFence\Mod\Product\Service();
    $service->setDi($di);
    $service->createCategory('Hosting');

    expect(fn () => $service->createCategory('Other', store: ['slug' => $slug]))
        ->toThrow(ClientFence\InformationException::class, $message);
})->with([
    'malformed' => ['a--b', 'Use up to 255 lowercase letters or digits separated by single hyphens for the category link.'],
    'taken' => ['hosting', 'This category link is already in use.'],
]);

test('hidden categories are absent from both guest lists and open by link', function (): void {
    $di = Tests\Helpers\container();
    $di['logger'] = new ClientFence\Log();
    $di['em'] = siteProductsStore();
    $di['pager'] = new class {
        public function paginateMappedQuery($query, $options, $map): array
        {
            return ['list' => array_map($map, $query->getQuery()->getResult())];
        }
    };
    $service = Mockery::mock(ClientFence\Mod\Product\Service::class)->makePartial();
    $service->allows('toApiArray')->andReturnUsing(static fn (Product $product): array => ['id' => $product->getId()]);
    $di['em']->find(Product::class, 1)->setHidden(true);
    $service->setDi($di);
    $service->updateCategory($service->findProductCategoryById(1), store: ['slug' => 'hosting', 'hidden' => true]);
    $api = new ClientFence\Mod\Product\Api\Guest();
    $api->setDi($di);
    $api->setService($service);

    $category = $api->category_get(['slug' => 'hosting']);
    expect(array_column($api->category_get_list([])['list'], 'title'))->toBe(['Mail'])
        ->and($api->category_get_pairs([]))->toBe([2 => 'Mail'])
        ->and($category['hidden'])->toBeTrue()
        ->and(array_column($category['products'], 'id'))->toBe([2]);
});

test('category storefront text is saved and translated with ordered features and field fallback', function (): void {
    $di = Tests\Helpers\container();
    $di['logger'] = new ClientFence\Log();
    $em = siteProductsStore();
    $di['em'] = $em;
    $em->getConnection()->executeStatement('CREATE TABLE product_translation (kind TEXT, ref_id INTEGER, lang TEXT, title TEXT, description TEXT, headline TEXT, tagline TEXT, features TEXT, created_at TEXT, updated_at TEXT)');
    $service = new ClientFence\Mod\Product\Service();
    $service->setDi($di);
    $id = $service->createCategory('Hosting plans', store: [
        'headline' => 'Hosting',
        'tagline' => 'Ready to go',
        'features' => [' Backups ', '', 'Support'],
    ]);
    $em->clear();
    $category = $service->findProductCategoryById($id);
    ClientFence\Mod\Product\Translations::save($di, 'category', $id, [
        'de_DE' => ['headline' => 'Webhosting', 'tagline' => '', 'features' => ['Hilfe', ' ', 'Sicherung']],
    ]);
    $keys = array_flip(['headline', 'tagline', 'features']);
    $read = fn () => array_intersect_key($service->toProductCategoryApiArray($category), $keys);

    expect(ClientFence\Translate::with('fr_FR', $read))->toBe(['headline' => 'Hosting', 'tagline' => 'Ready to go', 'features' => ['Backups', 'Support']])
        ->and(ClientFence\Translate::with('de_DE', $read))->toBe(['headline' => 'Webhosting', 'tagline' => 'Ready to go', 'features' => ['Hilfe', 'Sicherung']])
        ->and(ClientFence\Mod\Product\Translations::forItem($di, 'category', $id)['de_DE']['features'])->toBe(['Hilfe', 'Sicherung']);
});

test('the store lists categories in the order staff set; while every order is 0 the order stays as before (CF-419)', function (): void {
    $di = Tests\Helpers\container();
    $di['logger'] = new ClientFence\Log();
    $em = siteProductsStore();
    $di['em'] = $em;
    $service = new ClientFence\Mod\Product\Service();
    $service->setDi($di);
    $categories = new ProductCategoryRepository($em, $em->getClassMetadata(ProductCategory::class));
    $listed = fn (): array => array_map(fn (ProductCategory $c): string => (string) $c->getTitle(), $categories->getEnabledVisibleSearchQueryBuilder()->getQuery()->getResult());
    expect($listed())->toBe(['Hosting', 'Mail']);

    $hosting = $service->findProductCategoryById(1);
    $service->updateCategory($hosting, store: ['sort_order' => '2', 'store_cycle' => '1Y']);

    expect($listed())->toBe(['Mail', 'Hosting'])
        ->and($categories->getPairs())->toBe([2 => 'Mail', 1 => 'Hosting'])
        ->and([$hosting->getSortOrder(), $hosting->getStoreCycle()])->toBe([2, '1Y'])
        ->and(fn () => $service->updateCategory($hosting, store: ['store_cycle' => '7X']))->toThrow(ClientFence\InformationException::class)
        // The store shows cycles up to three years only.
        ->and(fn () => $service->updateCategory($hosting, store: ['store_cycle' => '5Y']))->toThrow(ClientFence\InformationException::class)
        ->and(fn () => $service->updateCategory($hosting, store: ['sort_order' => 'first']))->toThrow(ClientFence\InformationException::class);

    $service->updateCategory($hosting, store: ['sort_order' => '', 'store_cycle' => '']);
    expect([$hosting->getSortOrder(), $hosting->getStoreCycle()])->toBe([0, null])
        ->and($listed())->toBe(['Hosting', 'Mail']);
});
