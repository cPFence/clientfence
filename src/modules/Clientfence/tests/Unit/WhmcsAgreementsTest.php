<?php

declare(strict_types=1);

/**
 * ClientFence: the WHMCS import's PayPal billing agreements (Whmcs/Money.php, step agreements): a live WHMCS
 * agreement of the PayPal Billing Agreements gateway becomes the client's saved PayPal Auto-Pay method, only when the
 * import setting asks for it. In-memory SQLite for WHMCS and ClientFence.
 */

use ClientFence\Mod\Clientfence\Whmcs\Cipher;
use ClientFence\Mod\Clientfence\Whmcs\Map;
use ClientFence\Mod\Clientfence\Whmcs\Money;
use ClientFence\Mod\Clientfence\Whmcs\Run;
use ClientFence\Mod\Clientfence\Whmcs\Source;
use ClientFence\Mod\Invoice\SavedCards;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

function whmcsAgreementsRun(bool $setting): array
{
    $whmcs = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $whmcs->executeStatement('CREATE TABLE tblpaymethods (id INTEGER PRIMARY KEY, userid INTEGER, gateway_name TEXT, deleted_at TEXT)');
    $whmcs->executeStatement('CREATE TABLE mod_lcwsoftpaypalbillingagreements (userid INTEGER, agreementID TEXT)');
    $whmcs->insert('tblpaymethods', ['id' => 1, 'userid' => 12, 'gateway_name' => Money::AGREEMENT_GATEWAY]);
    $whmcs->insert('tblpaymethods', ['id' => 2, 'userid' => 13, 'gateway_name' => Money::AGREEMENT_GATEWAY]);
    // Removed in WHMCS, and another gateway's card: neither is brought.
    $whmcs->insert('tblpaymethods', ['id' => 3, 'userid' => 14, 'gateway_name' => Money::AGREEMENT_GATEWAY, 'deleted_at' => '2026-11-01 00:00:00']);
    $whmcs->insert('tblpaymethods', ['id' => 4, 'userid' => 12, 'gateway_name' => 'stripe']);
    $whmcs->insert('mod_lcwsoftpaypalbillingagreements', ['userid' => 12, 'agreementID' => 'B-12']);
    $whmcs->insert('mod_lcwsoftpaypalbillingagreements', ['userid' => 13, 'agreementID' => 'B-13OLD']);
    $whmcs->insert('mod_lcwsoftpaypalbillingagreements', ['userid' => 13, 'agreementID' => 'B-13NEW']);
    $whmcs->insert('mod_lcwsoftpaypalbillingagreements', ['userid' => 14, 'agreementID' => 'B-14']);

    $target = whmcsPaymentMethodsTarget();
    // Still in test mode while importing: WHMCS's agreements are live ones all the same.
    $target->insert('pay_gateway', ['id' => 4, 'gateway' => 'PayPalAutoPay', 'name' => 'PayPal', 'test_mode' => 1]);
    $map = new Map($target);
    foreach ([12, 13, 14] as $client) {
        $map->put('client', $client, $client + 100);
    }
    $money = new Money(new Source($whmcs), $target, $map, '2026-11-08 12:00:00', $setting);
    [$after] = $money->batch('agreements', 0, 50);

    return [$target, $money, $after];
}

function whmcsPaymentMethodsTarget(): Connection
{
    $target = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $target->executeStatement('CREATE TABLE ' . Map::TABLE . ' (source TEXT, entity TEXT, source_id TEXT, target_id INTEGER, created_at TEXT, PRIMARY KEY (source, entity, source_id))');
    $target->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, gateway TEXT, name TEXT, test_mode INTEGER)');
    $target->executeStatement('CREATE TABLE pay_gateway_customer (id INTEGER PRIMARY KEY, pay_gateway_id INTEGER, client_id INTEGER, test_mode INTEGER, external_customer_id TEXT, saved_cards INTEGER DEFAULT 0, default_payment_method TEXT, default_card TEXT, auto_pay_at TEXT, created_at TEXT, updated_at TEXT)');

    return $target;
}

test('brings live WHMCS billing agreements as saved PayPal Auto-Pay methods when asked', function (): void {
    [$target, $money] = whmcsAgreementsRun(true);

    expect($target->fetchAllKeyValue('SELECT client_id, default_payment_method FROM pay_gateway_customer WHERE pay_gateway_id = 4 AND saved_cards = 1 AND test_mode = 0 ORDER BY client_id'))
        ->toBe([112 => 'B-12', 113 => 'B-13NEW'])
        ->and($money->total('agreements'))->toBe(2)
        ->and(implode(' ', $money->warnings()))->toContain('Client #13 had 2 PayPal billing agreements in WHMCS: the newest, ending 3NEW, was kept.');
    // The invoices of WHMCS's gateway go to PayPal Auto-Pay.
    expect((fn () => $this->gateway(Money::AGREEMENT_GATEWAY))->call($money))->toBe(4);
});

test('brings no billing agreements unless the import setting asks for them', function (): void {
    [$target, $money, $after] = whmcsAgreementsRun(false);

    expect((int) $target->fetchOne('SELECT COUNT(*) FROM pay_gateway_customer'))->toBe(0)
        ->and($after)->toBeNull()
        ->and($money->total('agreements'))->toBe(0);
});

test('imports only the preferred saved method per provider and keeps the overall preference across batches', function (bool $enabled): void {
    $whmcs = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $whmcs->executeStatement('CREATE TABLE tblpaymethods (id INTEGER PRIMARY KEY, userid INTEGER, gateway_name TEXT, order_preference INTEGER, deleted_at TEXT)');
    $whmcs->executeStatement('CREATE TABLE tblcreditcards (pay_method_id INTEGER PRIMARY KEY, card_data TEXT)');
    $key = 'test-whmcs-key';
    $paypal = static fn (string $token): array => ['vaultId' => $token, 'customerId' => 'paypal-customer'];
    $stripe = static fn (string $token): array => ['method' => $token, 'customer' => 'cus_stripe'];
    foreach ([
        [1, 12, 'paypal_ppcpv', 1, $paypal('vault-old-tie')],
        [2, 12, 'paypal_ppcpv', 2, $paypal('vault-old-later')],
        [3, 12, 'paypal_ppcpv', 1, $paypal('vault-preferred')],
        [4, 12, 'stripe', 2, $stripe('pm_secondary')],
        [5, 13, 'stripe', 1, $stripe('pm_refused')],
        [6, 14, 'stripe', 1, $stripe('pm_unmapped')],
        [7, 15, 'paypal_ppcpv', 1, ['vaultId' => 'vault-incomplete']],
        [8, 15, 'stripe', 1, null],
        [9, 12, 'stripe', 0, $stripe('pm_deleted'), '2026-10-19'],
        [10, 12, 'paypal_acdc', 0, $paypal('vault_other')],
    ] as $fixture) {
        [$id, $userId, $gateway, $order, $token] = $fixture;
        $whmcs->insert('tblpaymethods', ['id' => $id, 'userid' => $userId, 'gateway_name' => $gateway, 'order_preference' => $order, 'deleted_at' => $fixture[5] ?? null]);
        $iv = $gateway === 'stripe' ? str_repeat('a', 16) : str_repeat("\0", 16);
        $encrypted = $token === null ? 'invalid' : bin2hex(openssl_encrypt(json_encode(['remoteToken' => json_encode($token)]), 'aes-256-cbc', md5($key . $userId), OPENSSL_RAW_DATA, $iv));
        $whmcs->insert('tblcreditcards', ['pay_method_id' => $id, 'card_data' => ($gateway === 'stripe' && $token !== null ? bin2hex($iv) . '.' : '') . $encrypted]);
    }

    $source = new Source($whmcs);
    $target = whmcsPaymentMethodsTarget();
    $map = new Map($target);
    foreach ([12, 13, 15] as $client) {
        $map->put('client', $client, $client + 100);
    }
    $di = new Pimple\Container(['dbal' => $target]);
    $asked = [];
    $import = static function (string $gateway, int $clientId, string $customerId, string $methodId) use ($di, &$asked): ?int {
        $asked[] = [$clientId, $customerId, $methodId];
        if ($methodId === 'pm_refused') {
            return null;
        }
        $gatewayId = $gateway === 'paypal_ppcpv' ? 1 : 2;
        SavedCards::remember($di, $gatewayId, false, $clientId, $customerId, $methodId, $gateway);

        return $gatewayId;
    };
    $warnings = [];
    $done = 0;
    for ($after = 0; $after !== null;) {
        $now = $after >= 3 ? '2026-10-19 00:01:00' : '2026-10-19 00:00:00';
        $money = new Money($source, $target, $map, $now, cipher: Cipher::withKey($key), importSavedMethod: $enabled ? $import : null);
        [$after, $count] = $money->batch('savedmethods', $after, 3);
        $done += $count;
        array_push($warnings, ...$money->warnings());
    }
    expect(Run::start($source, savedMethods: $enabled)['steps']['savedmethods']['total'])->toBe($enabled ? 8 : 0)
        ->and($done)->toBe($enabled ? 2 : 0)
        ->and($map->count('savedmethod'))->toBe($done);
    if (!$enabled) {
        expect($asked)->toBe([])->and($warnings)->toBe([]);

        return;
    }
    expect($asked)->toBe([[112, 'paypal-customer', 'vault-preferred'], [112, 'cus_stripe', 'pm_secondary'], [113, 'cus_stripe', 'pm_refused']])
        ->and($target->fetchFirstColumn('SELECT default_payment_method FROM pay_gateway_customer ORDER BY auto_pay_at DESC'))->toBe(['vault-preferred', 'pm_secondary'])
        ->and($warnings)->toHaveCount(5)
        ->and(implode("\n", $warnings))->toContain('Client #12 had 3', 'did not accept', 'client #14 was not imported: its client', 'could not be read')
        ->not->toContain('vault-', 'pm_', 'paypal-customer', 'cus_stripe');
})->with([true, false]);
