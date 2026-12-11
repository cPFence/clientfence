<?php

declare(strict_types=1);

use ClientFence\Mod\Clientfence\Service;
use ClientFence\Mod\Product\Entity\Product;

use function Tests\Helpers\container;

test('the cart asks the required order questions, never a staff-only one, and not for an item only priced (CF-426, CF-427)', function (array $answers, ?string $error): void {
    $product = (new Product())->setFormId(5);
    (new ReflectionProperty($product, 'id'))->setValue($product, 1);
    $repository = Mockery::mock(ClientFence\Mod\Product\Repository\ProductRepository::class);
    $repository->shouldReceive('find')->with(1)->andReturn($product);
    $products = Mockery::mock(ClientFence\Mod\Product\Service::class);
    $products->shouldReceive('getProductRepository')->andReturn($repository);
    $products->shouldReceive('getProductModuleService')->andReturn(new stdClass());
    $formbuilder = new class {
        public function getForm(int $id): array
        {
            return ['id' => $id, 'fields' => [
                ['id' => 1, 'name' => 'server_ip', 'label' => 'Server IP', 'type' => 'text', 'required' => '1', 'hidden' => '0'],
                ['id' => 2, 'name' => 'whmcs_field_9', 'label' => 'Per-website Billing', 'type' => 'text', 'required' => '1', 'hidden' => '1'],
            ]];
        }
    };
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'formbuilder' ? $formbuilder : $products);

    $check = fn () => Service::checkOrderForm($di, ['product_id' => 1] + $answers);
    $error === null ? expect($check())->toBeNull() : expect($check)->toThrow(ClientFence\InformationException::class, $error);
})->with([
    'answered, the staff-only question left out' => [['server_ip' => '192.0.2.1'], null],
    'a required question left' => [[], 'Server IP is missing'],
    'only priced (_quote)' => [['_quote' => true], null],
]);
