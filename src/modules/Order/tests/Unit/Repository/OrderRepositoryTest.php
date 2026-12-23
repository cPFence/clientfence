<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Order\Entity\Order;
use ClientFence\Mod\Order\Repository\OrderRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;

test('stale unpaid orders are matched by pending-setup status, unpaid invoice overdue days, or an orphaned order past its own age', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('fetchFirstColumn')
        ->once()
        ->withArgs(function (string $sql, array $parameters): bool {
            $sql = preg_replace('/\s+/', ' ', $sql);
            $subqueryCount = substr_count($sql, 'FROM invoice i');

            return $parameters === [
                'status' => Order::STATUS_PENDING_SETUP,
                'item_type' => Model_InvoiceItem::TYPE_ORDER,
                'paid_status' => Model_Invoice::STATUS_PAID,
                'unpaid_status' => Model_Invoice::STATUS_UNPAID,
                'days' => 5,
            ]
                // Orders any paid invoice ever covered are never touched.
                && str_contains($sql, 'NOT EXISTS')
                && str_contains($sql, 'ii.rel_id = CONCAT(\'\', o.id) AND ii.type = :item_type AND pi.status = :paid_status')
                // Still linked to a live, overdue unpaid invoice - falling back to the
                // order's own creation date if that invoice has no due date set.
                && str_contains($sql, 'i.id = o.unpaid_invoice_id')
                && str_contains($sql, 'i.status = :unpaid_status')
                && str_contains($sql, 'DATEDIFF(NOW(), COALESCE(i.due_at, o.created_at)) > :days')
                // Or it no longer has one (removed, canceled, refunded, or never linked),
                // judged instead by the order's own age. Checked in a second subquery
                // against unpaid_invoice_id, distinct from the overdue-invoice one above.
                && $subqueryCount === 2
                && str_contains($sql, 'DATEDIFF(NOW(), o.created_at) > :days')
                // Orders held for review wait for staff (Order\Holds).
                && str_contains($sql, "NOT EXISTS (SELECT 1 FROM client_order_hold h WHERE h.client_order_id = o.id AND h.status = 'held')");
        })
        ->andReturn([]);

    $entityManager = Mockery::mock(EntityManagerInterface::class);
    $entityManager->shouldReceive('getConnection')->once()->andReturn($connection);

    $repository = new OrderRepository($entityManager, new ClassMetadata(Order::class));

    expect($repository->getStaleUnpaid(5))->toBe([]);
});

test('a free order that was never invoiced waits for staff and is not removed as unpaid', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $pdo = $db->getNativeConnection();
    $pdo->sqliteCreateFunction('CONCAT', fn (string ...$parts): string => implode('', $parts));
    // Every order here is old enough: in SQLite a text compares above the bound number of days.
    $pdo->sqliteCreateFunction('NOW', fn (): string => '');
    $pdo->sqliteCreateFunction('DATEDIFF', fn (): string => 'old');
    foreach ([
        'CREATE TABLE client_order (id INTEGER PRIMARY KEY, status TEXT, unpaid_invoice_id INTEGER, price REAL, discount REAL, created_at TEXT, client_id INTEGER DEFAULT 7, group_id TEXT)',
        'CREATE TABLE client_order_hold (client_order_id INTEGER, status TEXT)',
        'CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, due_at TEXT)',
        'CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, rel_id TEXT)',
        // 1 costs money, 2 is free, 3 is fully discounted, 4 costs nothing but has a line on an overdue invoice (a setup fee).
        "INSERT INTO client_order (id, status, unpaid_invoice_id, price, discount, created_at) VALUES (1, 'pending_setup', NULL, 10, 0, '2000-01-01'), (2, 'pending_setup', NULL, 0, NULL, '2000-01-01'),
            (3, 'pending_setup', NULL, 10, 10, '2000-01-01'), (4, 'pending_setup', 9, 0, 0, '2000-01-01')",
        // 5 is hosting whose unpaid invoice was deleted, 6 its free domain; 7 is paid and 8 its free add-on; 9 and 10 share only the group of taken off add-ons;
        // 11 has a new open invoice and 12 is its free domain.
        "INSERT INTO client_order VALUES (5, 'pending_setup', NULL, 10, 0, '2000-01-01', 7, 'a'), (6, 'pending_setup', NULL, 12, 12, '2000-01-01', 7, 'a'),
            (7, 'pending_setup', NULL, 10, 0, '2000-01-01', 7, 'b'), (8, 'pending_setup', NULL, 0, 0, '2000-01-01', 7, 'b'),
            (9, 'pending_setup', NULL, 10, 0, '2000-01-01', 7, '0'), (10, 'pending_setup', NULL, 0, 0, '2000-01-01', 7, '0'),
            (11, 'pending_setup', 11, 10, 0, '2000-01-01', 7, 'c'), (12, 'pending_setup', NULL, 12, 12, '2000-01-01', 7, 'c')",
        "INSERT INTO invoice VALUES (9, 'unpaid', '2000-01-01'), (10, 'paid', '2000-01-01'), (11, 'unpaid', '2000-01-01')",
        "INSERT INTO invoice_item VALUES (9, 'order', '4'), (10, 'order', '7'), (11, 'order', '11')",
    ] as $sql) {
        $db->executeStatement($sql);
    }

    $entityManager = Mockery::mock(EntityManagerInterface::class);
    $entityManager->shouldReceive('getConnection')->andReturn($db);
    $repository = Mockery::mock(OrderRepository::class, [$entityManager, new ClassMetadata(Order::class)])->makePartial();
    $repository->shouldReceive('findBy')->once()->with(['id' => [1, 4, 5, 6, 9, 11]])->andReturn([]);

    $repository->getStaleUnpaid(5);
});
