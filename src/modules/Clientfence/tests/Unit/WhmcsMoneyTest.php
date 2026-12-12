<?php

declare(strict_types=1);

/**
 * ClientFence: the WHMCS import's money step (Whmcs/Money.php): a payment whose WHMCS invoice is gone keeps its client
 * (CF-414), and invoices take WHMCS's company as their seller (CF-424). In-memory SQLite for WHMCS and ClientFence.
 */

use ClientFence\Mod\Clientfence\Whmcs\Map;
use ClientFence\Mod\Clientfence\Whmcs\Money;
use ClientFence\Mod\Clientfence\Whmcs\Source;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * @param array<string, string> $configuration WHMCS's tblconfiguration
 *
 * @return array{0: Connection, 1: Money}
 */
function whmcsMoney(array $configuration = []): array
{
    $whmcs = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $whmcs->executeStatement('CREATE TABLE tblconfiguration (setting TEXT, value TEXT)');
    foreach ($configuration as $setting => $value) {
        $whmcs->insert('tblconfiguration', ['setting' => $setting, 'value' => $value]);
    }

    $target = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE ' . Map::TABLE . ' (source TEXT, entity TEXT, source_id TEXT, target_id INTEGER, created_at TEXT, PRIMARY KEY (source, entity, source_id))',
        'CREATE TABLE setting (id INTEGER PRIMARY KEY AUTOINCREMENT, param TEXT UNIQUE, value TEXT)',
        'CREATE TABLE currency (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE, is_default INTEGER DEFAULT 0)',
        'CREATE TABLE client (id INTEGER PRIMARY KEY, currency TEXT)',
        'CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, currency TEXT)',
        'CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, gateway TEXT, name TEXT, enabled INTEGER)',
        'CREATE TABLE "transaction" (id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id INTEGER, gateway_id INTEGER, txn_id TEXT, txn_status TEXT, amount TEXT, currency TEXT, type TEXT, status TEXT, validate_ipn INTEGER, note TEXT, client_id INTEGER, created_at TEXT, updated_at TEXT)',
    ] as $sql) {
        $target->executeStatement($sql);
    }
    // The installer's sample company, as before the company is saved.
    $target->insert('setting', ['param' => 'company_name', 'value' => 'Company Name']);
    $target->insert('setting', ['param' => 'company_address_1', 'value' => 'Demo address line 1']);
    $target->insert('currency', ['code' => 'USD', 'is_default' => 1]);
    $target->insert('client', ['id' => 105, 'currency' => 'USD']);
    $target->insert('invoice', ['id' => 78, 'client_id' => 105, 'currency' => 'USD']);
    $map = new Map($target);
    $map->put('client', 5, 105);
    $map->put('invoice', 78, 78);

    return [$target, new Money(new Source($whmcs), $target, $map, '2026-12-01 00:00:00')];
}

test('a payment whose WHMCS invoice is gone keeps its client; one on an imported invoice belongs to its invoice', function (): void {
    [$target, $money] = whmcsMoney();
    $row = ['userid' => 5, 'currency' => 0, 'gateway' => '', 'date' => '2026-01-02 00:00:00', 'description' => 'Payment', 'amountin' => 10, 'fees' => 0, 'amountout' => 0, 'transid' => ''];
    foreach ([1 => 77, 2 => 78, 3 => 0] as $id => $invoice) {
        (fn (array $r): int => $this->transaction($r))->call($money, ['id' => $id, 'invoiceid' => $invoice] + $row);
    }

    expect($target->fetchAllNumeric('SELECT invoice_id, client_id FROM "transaction" ORDER BY id'))->toBe([[null, 105], [78, null], [null, 105]]);
});

test('invoices take WHMCS\'s company, Pay To and email as the seller, else this install\'s company', function (): void {
    $seller = fn (Money $money): array => (fn (): array => $this->seller())->call($money);

    expect($seller(whmcsMoney(['CompanyName' => 'Example Hosting', 'InvoicePayTo' => "Example Hosting\n1 Main Street", 'Email' => 'billing@example.test'])[1]))->toBe([
        'seller_company' => 'Example Hosting', 'seller_company_vat' => null, 'seller_company_number' => null,
        'seller_address' => "Example Hosting\n1 Main Street", 'seller_phone' => null, 'seller_email' => 'billing@example.test',
    ])
        ->and($seller(whmcsMoney()[1]))->toMatchArray(['seller_company' => 'Company Name', 'seller_address' => 'Demo address line 1']);
});
