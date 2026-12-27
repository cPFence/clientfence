<?php

declare(strict_types=1);

/**
 * ClientFence (CF-845): a product and the add-ons ordered with it take one use of a promotion together, given back with
 * the last of them. The real services and queries on SQLite, orders made as Cart\Service::createFromCart() makes them.
 */

use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Order\Entity\Order;
use ClientFence\Mod\Product\Entity\Promo;
use ClientFence\Mod\Product\Entity\PromoRedemption;
use ClientFence\Mod\Product\Service;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;

/**
 * Orders of client 7 with promotion 1 (10 uses taken before), reserved on invoice 5 (null: a free checkout held for review).
 *
 * @param array<int, array{0: string, 1: string}> $orders id => [group, service type]
 *
 * @return array{service: Service, db: Connection, order: Closure(int): Order, used: Closure(): int}
 */
function promoUses(array $orders, ?int $invoiceId = 5, string $task = 'activate'): array
{
    $config = ORMSetup::createAttributeMetadataConfig(paths: [dirname(__DIR__, 2) . '/Entity'], isDevMode: true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('ClientFenceTestProxies');
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->getNativeConnection()->sqliteCreateFunction('GREATEST', max(...));
    $em = new EntityManager($db, $config);
    (new SchemaTool($em))->createSchema([$em->getClassMetadata(Promo::class), $em->getClassMetadata(PromoRedemption::class)]);
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, group_id TEXT, service_type TEXT)');
    $db->executeStatement('CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, task TEXT, rel_id INTEGER)');
    $promo = (new Promo())->setCode('SAVE')->setUsed(10);
    $em->persist($promo);
    $em->flush();

    $di = container();
    $di['em'] = $em;
    $service = new Service();
    $service->setDi($di);
    $invoice = $invoiceId === null ? null : new Model_Invoice();
    if ($invoice !== null) {
        $invoice->loadBean(new Tests\Helpers\DummyBean());
        $invoice->id = $invoiceId;
    }
    $order = static fn (int $id): Order => createEntity(Order::class, ['id' => $id, 'discount' => 5.0, 'currency' => 'USD', 'created_at' => '2026-12-01 10:00:00']);
    foreach ($orders as $id => [$group, $type]) {
        $db->insert('client_order', ['id' => $id, 'group_id' => $group, 'service_type' => $type]);
        if ($invoiceId !== null) {
            $db->insert('invoice_item', ['invoice_id' => $invoiceId, 'type' => 'order', 'task' => $task, 'rel_id' => $id]);
        }
    }
    $service->createCheckoutPromoRedemptions($promo, createEntity(Client::class, ['id' => 7]), array_map($order, array_keys($orders)), $invoice, PromoRedemption::STATUS_RESERVED);

    return ['service' => $service, 'db' => $db, 'order' => $order, 'used' => static fn (): int => (int) $db->fetchOne('SELECT used FROM promo WHERE id = 1')];
}

test('a use is given back once, with the last order that shares it', function (array $orders, ?int $invoice, array $usedAfterEach): void {
    ['service' => $service, 'order' => $order, 'used' => $used] = promoUses($orders, $invoice);
    $seen = [];
    foreach (array_keys($orders) as $id) {
        $service->releaseReservedPromoRedemptionsForOrder($order($id), 'order_canceled');
        // A second cancellation or the deletion of the order gives nothing back again.
        $service->releaseReservedPromoRedemptionsForOrder($order($id), 'order_deleted');
        $seen[] = $used();
    }

    expect($seen)->toBe($usedAfterEach);
})->with([
    'product, then its add-on' => [[1 => ['3_1', 'hosting'], 2 => ['3_1', 'custom']], 5, [10, 9]],
    'add-on, then its product' => [[2 => ['3_1', 'custom'], 1 => ['3_1', 'hosting']], 5, [10, 9]],
    'two add-ons, the product not discounted' => [[2 => ['3_1', 'custom'], 3 => ['3_1', 'custom']], 5, [10, 9]],
    'two products are two uses' => [[1 => ['3_1', 'hosting'], 2 => ['3_2', 'hosting']], 5, [9, 8]],
    'a domain beside its hosting is a use of its own' => [[1 => ['3_1', 'hosting'], 2 => ['3_1', 'domain']], 5, [9, 8]],
    'a free checkout refused after review' => [[1 => ['3_1', 'hosting'], 2 => ['3_1', 'custom']], null, [10, 9]],
    'orders without a group' => [[1 => ['', 'hosting'], 2 => ['', 'custom']], 5, [9, 8]],
]);

test('a cancelled invoice gives back its promotion uses and reopening counts each use again', function (): void {
    ['service' => $service, 'used' => $used] = promoUses([1 => ['3_1', 'hosting'], 2 => ['3_1', 'custom'], 3 => ['3_1', 'custom'], 4 => ['3_2', 'hosting']]);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 5;
    $client = createEntity(Client::class, ['id' => 7]);
    $promo = $service->findPromoById(1)->setActive(true)->setOncePerClient(true);
    $service->releaseReservedPromoRedemptionsForInvoice($invoice, 'invoice_canceled');

    expect($used())->toBe(8)
        ->and($service->canClientUsePromo($client, $promo))->toBeTrue();

    $service->restoreReservedPromoRedemptionsForInvoice($invoice);
    $service->restoreReservedPromoRedemptionsForInvoice($invoice);

    expect($used())->toBe(10)
        ->and($service->canClientUsePromo($client, $promo))->toBeFalse();
});

test('after the product is deleted its add-ons, then in no group of their own, still give back one use', function (): void {
    ['service' => $service, 'db' => $db, 'order' => $order, 'used' => $used] = promoUses([1 => ['3_1', 'hosting'], 2 => ['3_1', 'custom'], 3 => ['3_1', 'custom']]);
    $service->releaseReservedPromoRedemptionsForOrder($order(1), 'order_deleted');
    // Order\Service::rmOrder()
    $db->executeStatement("UPDATE client_order SET group_id = '0' WHERE id <> 1");
    $db->executeStatement('DELETE FROM client_order WHERE id = 1');
    $service->releaseReservedPromoRedemptionsForOrder($order(2), 'order_deleted');
    expect($used())->toBe(10);
    $service->releaseReservedPromoRedemptionsForOrder($order(3), 'order_deleted');
    expect($used())->toBe(9);
});

test('automatic promotions first given on one renewal invoice took a use each, and give each back', function (): void {
    ['service' => $service, 'order' => $order, 'used' => $used] = promoUses([1 => ['3_1', 'hosting'], 2 => ['3_1', 'custom']], task: 'renew');
    $service->releaseReservedPromoRedemptionsForOrder($order(1), 'order_canceled');

    expect($used())->toBe(9);
});

test('an order added to its product\'s use counts no use, and a failed checkout gives back only the uses it took', function (): void {
    ['service' => $service, 'db' => $db, 'used' => $used] = promoUses([1 => ['3_1', 'hosting'], 2 => ['3_1', 'custom']]);
    $promo = $service->findPromoById(1)->setMaxUses(10);
    $addon = new Model_ClientOrder();
    $addon->loadBean(new Tests\Helpers\DummyBean());
    $service->getDi()['db'] = Mockery::mock(ClientFence\Database::class, ['store' => 3]);
    $service->reservePromoForOrder($promo->setRecurring(true), $addon, true);

    // The add-on's order still keeps its own promotion flags.
    expect($addon->promo_recurring)->toBe(1)
        ->and($addon->promo_used)->toBe(1)
        ->and($used())->toBe(10);

    $service->compensateCheckoutPromoFailure($promo, [1, 2], 1);
    expect($used())->toBe(9)
        ->and((int) $db->fetchOne('SELECT COUNT(*) FROM promo_redemption'))->toBe(0);
});
