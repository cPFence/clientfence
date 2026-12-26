<?php

declare(strict_types=1);

/**
 * ClientFence: a product the site does not offer (ClientFence\Site::visible()) is not found by id or slug (store pages,
 * the cart's add, the order form's options), and the store list asks only for the site's products.
 */

use ClientFence\Mod\Product\Api\Guest;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Repository\ProductRepository;
use ClientFence\Mod\Product\Service;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\offeringSite;

test('a product by id or slug is found only on a site that offers it; without a site module as before', function (?array $offered, bool $found, ?array $categories = null): void {
    $product = createEntity(Product::class, ['id' => 5, 'type' => 'custom', 'status' => 'enabled', 'productCategoryId' => 2]);
    $repo = Mockery::mock(ProductRepository::class);
    $repo->allows('findActiveById')->with(5)->andReturn($product);
    $repo->allows('findActiveBySlug')->with('mailbox')->andReturn($product);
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
    if ($offered !== null) {
        offeringSite($di, ['product' => $offered, 'product_category' => $categories]);
    }
    $service = new Service();
    $service->setDi($di);

    expect($service->findOneActiveById(5))->toBe($found ? $product : null)
        ->and($service->findOneActiveBySlug('mailbox'))->toBe($found ? $product : null);
})->with([
    'no site module' => [null, true],
    'offered on site B' => [[5, 6], true],
    'not offered on site B' => [[6], false],
    'product offered but its category is hidden' => [[5], false, [3]],
]);

test('the store list and pairs ask only for the site\'s products', function (): void {
    $service = Mockery::mock(Service::class);
    $service->allows('inCurrency')->andReturnSelf();
    $service->expects('getPaginatedProducts')->with(Mockery::on(fn (array $data): bool => $data['visible_ids'] === [5]))->andReturn(['list' => []]);
    $service->expects('productsAtLimit')->andReturn([]);
    $service->expects('getPairs')->with(Mockery::on(fn (array $data): bool => $data['visible_ids'] === [5]))->andReturn([]);
    $di = container();
    offeringSite($di, ['product' => [5]]);
    $api = new Guest();
    $api->setDi($di);
    $api->setService($service);

    // A visitor cannot widen the list with their own visible_ids.
    expect($api->get_list(['visible_ids' => null]))->toBe(['list' => []])
        ->and($api->get_pairs(['visible_ids' => [1, 2]]))->toBe([]);
});
