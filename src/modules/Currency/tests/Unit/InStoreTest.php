<?php

declare(strict_types=1);

/**
 * ClientFence (CF-420): a currency staff keep for payments only ("Offer in the store and client area" off) is left out
 * of what guests and clients are offered (ClientFence\Site::visible(): the store's currency picker, a new cart, the
 * cart's currency switch and the checkout); the default currency is always offered.
 */

use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;

test('a currency kept for payments only is not offered to guests and clients; the default always is (CF-420)', function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE currency (code TEXT, is_default INTEGER, in_store INTEGER NOT NULL DEFAULT 1)');
    $db->executeStatement("INSERT INTO currency (code, is_default, in_store) VALUES ('USD', 1, 0), ('EUR', 0, 1), ('EGP', 0, 0)");
    $di = container();
    $di['dbal'] = $db;

    expect(ClientFence\Site::visible($di, 'currency'))->toBe(['USD', 'EUR'])
        ->and(ClientFence\Site::shows($di, 'currency', 'EGP'))->toBeFalse()
        ->and(ClientFence\Site::shows($di, 'currency', 'EUR'))->toBeTrue()
        ->and(ClientFence\Mod\Currency\Service::inStore($di, ['EGP', 'EUR']))->toBe(['EUR']);

    $db->executeStatement('UPDATE currency SET in_store = 1');
    expect(ClientFence\Site::visible($di, 'currency'))->toBeNull();
});
