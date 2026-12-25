<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Invoice\ServiceTransaction;

use function Tests\Helpers\container;

test('gets dependency injection container', function (): void {
    $service = new ServiceTransaction();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toBe($di);
});

test('updates a transaction', function (): void {
    $service = new ServiceTransaction();
    $eventsMock = Mockery::mock('ClientFence\EventManager');
    $eventsMock->shouldReceive('fire')
        ->atLeast()->once();

    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['events_manager'] = $eventsMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $data = [
        'invoice_id' => 1,
        'txn_id' => 2,
        'txn_status' => '',
        'gateway_id' => 1,
        'amount' => '',
        'currency' => '',
        'type' => '',
        'note' => '',
        'status' => '',
        'validate_ipn' => '',
    ];
    $result = $service->update($transactionModel, $data);
    expect($result)->toBeTrue()
        ->and($transactionModel->invoice_id)->toBe(1);

    // A payment without an invoice (imported from WHMCS): the edit form's empty invoice saves as none (CF-414).
    $service->update($transactionModel, ['invoice_id' => ''] + $data);
    expect($transactionModel->invoice_id)->toBeNull();
});

test('throws exception when creating transaction with missing invoice id', function (): void {
    $service = new ServiceTransaction();
    $eventsMock = Mockery::mock('ClientFence\EventManager');
    $eventsMock->shouldReceive('fire')
        ->atLeast()->once();

    $di = container();
    $di['events_manager'] = $eventsMock;

    $service->setDi($di);

    $data = [
        'skip_validation' => false,
    ];

    expect(fn () => $service->create($data))
        ->toThrow(ClientFence\Exception::class, 'Transaction invoice ID is missing');
});

test('throws exception when creating transaction with missing gateway id', function (): void {
    $service = new ServiceTransaction();
    $eventsMock = Mockery::mock('ClientFence\EventManager');
    $eventsMock->shouldReceive('fire')
        ->atLeast()->once();

    $di = container();
    $di['events_manager'] = $eventsMock;

    $service->setDi($di);

    $data = [
        'skip_validation' => false,
        'invoice_id' => 2,
    ];

    expect(fn () => $service->create($data))
        ->toThrow(ClientFence\Exception::class, 'Payment gateway ID is missing');
});

test('deletes a transaction', function (): void {
    $service = new ServiceTransaction();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('trash')
        ->atLeast()->once();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());

    $result = $service->delete($transactionModel);
    expect($result)->toBeTrue();
});

test('converts to api array', function (): void {
    $service = new ServiceTransaction();
    $dbMock = Mockery::mock('ClientFence\Database');
    $payGatewayModel = new Model_PayGateway();
    $payGatewayModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturn($payGatewayModel);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $expected = [
        'id' => null,
        'invoice_id' => null,
        'txn_id' => null,
        'txn_status' => null,
        'gateway_id' => 1,
        'gateway' => null,
        'amount' => 0.0,
        'currency' => null,
        'type' => null,
        'status' => null,
        'ip' => null,
        'validate_ipn' => null,
        'error' => null,
        'error_code' => null,
        'note' => null,
        'created_at' => null,
        'updated_at' => null,
    ];

    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->gateway_id = 1;

    $result = $service->toApiArray($transactionModel, false);
    expect($result)->toBeArray();
    expect($result)->toBe($expected);
});

test('converts a transaction search result without database access', function (): void {
    $service = new ServiceTransaction();
    $di = container();
    $di['db'] = static function (): never {
        throw new RuntimeException('Search result conversion must not access the database');
    };
    $service->setDi($di);

    $result = $service->searchResultToApiArray([
        'id' => 12,
        'invoice_id' => 34,
        'txn_id' => 'txn_123',
        'txn_status' => 'complete',
        'gateway_id' => 2,
        'gateway' => 'Stripe',
        'amount' => '19.95',
        'currency' => 'USD',
        'type' => 'payment',
        'status' => 'processed',
        'ip' => '192.0.2.1',
        'validate_ipn' => 1,
        'error' => null,
        'error_code' => null,
        'note' => 'Test payment',
        'created_at' => '2026-07-19 10:00:00',
        'updated_at' => '2026-07-19 10:01:00',
    ]);

    expect($result)->toMatchArray([
        'id' => 12,
        'gateway' => 'Stripe',
        'amount' => 19.95,
        'status' => 'processed',
    ]);
});

test('gets search query with various parameters', function (array $data, array $expectedParams, string $expectedStringPart): void {
    $service = new ServiceTransaction();
    $di = container();

    $service->setDi($di);
    $result = $service->getSearchQuery($data);
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();

    expect(str_contains((string) $result[0], $expectedStringPart))->toBeTrue();
    expect($result[1])->toBe($expectedParams);
})->with([
    [
        [], [], 'LEFT JOIN pay_gateway as pg on m.gateway_id = pg.id',
    ],
    [
        ['search' => 'keyword'], ['note' => '%keyword%', 'search_invoice_id' => '%keyword%', 'search_txn_id' => '%keyword%', 'ipn' => '%keyword%'], 'AND (m.note LIKE :note OR m.invoice_id LIKE :search_invoice_id OR m.txn_id LIKE :search_txn_id OR m.ipn LIKE :ipn)',
    ],
    [
        ['invoice_hash' => 'hashString'], ['hash' => 'hashString'], 'AND i.hash = :hash',
    ],
    [
        ['invoice_id' => '1'], ['invoice_id' => '1'], 'AND m.invoice_id = :invoice_id',
    ],
    [
        ['gateway_id' => '2'], ['gateway_id' => '2'], 'AND m.gateway_id = :gateway_id',
    ],
    [
        ['client_id' => '3'], ['client_id' => '3', 'tx_client_id' => '3'], 'AND (m.invoice_id IN (SELECT id FROM invoice WHERE client_id = :client_id) OR (m.invoice_id IS NULL AND m.client_id = :tx_client_id))',
    ],
    [
        ['status' => 'active'], ['status' => 'active'], 'AND m.status = :status',
    ],
    [
        ['currency' => 'Eur'], ['currency' => 'Eur'], 'AND m.currency = :currency',
    ],
    [
        ['type' => 'payment'], ['type' => 'payment'], 'AND m.type = :type',
    ],
    [
        ['txn_id' => 'longTxn_id'], ['txn_id' => 'longTxn_id'], 'AND m.txn_id = :txn_id',
    ],
    [
        ['date_from' => '2012-12-12'], ['date_from' => strtotime('2012-12-12 00:00:00 UTC')], 'AND UNIX_TIMESTAMP(m.created_at) >= :date_from',
    ],
    [
        ['date_to' => '2012-12-12'], ['date_to' => strtotime('2012-12-12 23:59:59')], 'AND UNIX_TIMESTAMP(m.created_at) <= :date_to',
    ],
]);

// CF-414: an imported payment whose invoice is gone keeps its client in transaction.client_id.
test('staff see a client\'s payments without an invoice, with the client\'s name, in the list and the totals; the client area does not', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, gateway_id INTEGER, client_id INTEGER, txn_id TEXT, ipn TEXT, txn_status TEXT, error TEXT, currency TEXT DEFAULT \'USD\', amount REAL, type TEXT, status TEXT DEFAULT \'processed\')');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, hash TEXT, currency TEXT)');
    $db->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, name TEXT)');
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT)');
    $db->insert('client', ['id' => 3, 'first_name' => 'Ada', 'last_name' => 'Lee']);
    $db->insert('invoice', ['id' => 9, 'client_id' => 3]);
    $db->insert('client', ['id' => 4, 'first_name' => 'Bo', 'last_name' => 'Kim']);
    // 1: on client 3's invoice; 2: client 3's without an invoice; 3: client 4's without an invoice;
    // 4: client 4's, later put on client 3's invoice (its client_id is left over).
    $db->insert('"transaction"', ['id' => 1, 'invoice_id' => 9, 'amount' => 10]);
    $db->insert('"transaction"', ['id' => 2, 'client_id' => 3, 'amount' => 20]);
    $db->insert('"transaction"', ['id' => 3, 'client_id' => 4, 'amount' => 40]);
    $db->insert('"transaction"', ['id' => 4, 'invoice_id' => 9, 'client_id' => 4, 'amount' => 80]);
    $di = container();
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->allows('getAll')->andReturnUsing(fn (string $sql, array $params): array => $db->fetchAllAssociative(str_replace('FROM transaction as m', 'FROM "transaction" as m', $sql), $params));
    $service = new ServiceTransaction();
    $service->setDi($di);
    $api = fn (array $row): array => $service->searchResultToApiArray($row + ['txn_id' => null, 'txn_status' => null, 'amount' => 0, 'currency' => 'USD', 'type' => 'payment', 'status' => 'processed', 'ip' => null, 'validate_ipn' => 0, 'error' => null, 'error_code' => null, 'note' => null, 'created_at' => null, 'updated_at' => null]);
    $rows = function (int $clientId, bool $clientArea) use ($service, $db, $api): array {
        [$sql, $params] = $service->getSearchQuery(['client_id' => $clientId], $clientArea);

        return array_map($api, $db->fetchAllAssociative(str_replace('FROM transaction as m', 'FROM "transaction" as m', $sql), $params));
    };
    $who = fn (array $rows): array => array_map(fn (array $row): array => [$row['id'], $row['client_id'], $row['client_name']], $rows);

    // Only a payment without an invoice names its own client; the one on an invoice is the invoice's client's.
    expect($who($rows(3, false)))->toEqual([[4, null, null], [2, 3, 'Ada Lee'], [1, null, null]])
        ->and($who($rows(3, true)))->toEqual([[4, null, null], [1, null, null]])
        ->and($who($rows(4, false)))->toEqual([[3, 4, 'Bo Kim']])
        ->and(array_column($service->getClientTotals(3), 'in'))->toBe([110.0])
        ->and(array_column($service->getClientTotals(4), 'in'))->toBe([40.0]);
});

test('a declined payment that came with the return and with the notice is listed and counted once', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, gateway_id INTEGER, client_id INTEGER, txn_id TEXT, ipn TEXT, status TEXT, error TEXT, type TEXT, txn_status TEXT)');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, hash TEXT)');
    $db->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, name TEXT)');
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT)');
    [$return, $notice] = [json_encode(['source' => 'paytabs_return', 'get' => []]), json_encode(['source' => 'ipn', 'get' => [], 'http_raw_post_data' => '{"redirect":1}'])];
    $hop = json_encode(['source' => 'ipn', 'get' => ['redirect' => '1']]);
    foreach ([
        [1, 9, 4, 'A', $return, 'error'], [2, 9, 4, 'A', $notice, 'error'], // one decline, both ways
        [3, 9, 4, 'B', $notice, 'error'], [4, 9, 4, 'B', $return, 'error'], // the notice came first
        [5, 9, 4, 'C', $notice, 'error'], [6, 9, 4, 'C', $notice, 'error'], // two tries with one reference
        [7, 9, 4, 'D', $return, 'error'], [8, 9, 4, 'D', $notice, 'processed'], // paid after all
        [9, 9, 5, 'A', $notice, 'error'], [10, 9, 4, null, $return, 'error'], [11, 9, 4, null, $notice, 'error'], [12, 9, 4, 'A', null, 'error'],
        [13, 9, 6, 'E', $hop, 'error'], [14, 9, 6, 'E', $notice, 'error'], // the return came to ipn.php
        [15, 9, 6, 'F', $hop, 'error', 'Declined'], [16, 9, 6, 'F', $notice, 'error', 'Expired card'], // another reason: another try
        [17, 9, 6, 'G', $hop, 'error', 'Abgelehnt', 'paymob', 'failed'], [18, 9, 6, 'G', $notice, 'error', 'Declined', 'paymob', 'failed'], // the client's language
        [19, 9, 6, 'H', $hop, 'error', 'No'], [20, 9, 6, 'H', $notice, 'error', 'No'], [21, 9, 6, 'H', $hop, 'error', 'No'], [22, 9, 6, 'H', $notice, 'error', 'No'], // two whole tries
        [23, 9, 6, 'I', $notice, 'error', null, 'pagbank', 'DECLINED'], [24, 9, 6, 'I', $hop, 'error', null, 'pagbank', 'DECLINED'], [25, 9, 6, 'I', $notice, 'error', 'Declined', 'pagbank', 'DECLINED'], // waited first
    ] as $row) {
        $db->insert('"transaction"', array_combine(['id', 'invoice_id', 'gateway_id', 'txn_id', 'ipn', 'status', 'error', 'type', 'txn_status'], $row + [6 => null, null, null]));
    }
    $all = fn (string $sql, array $params = []): array => $db->fetchAllAssociative(str_replace(['FROM transaction as m', 'FROM transaction m'], 'FROM "transaction" as m', $sql), $params);
    $di = container();
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->allows('getAll')->andReturnUsing($all);
    $service = new ServiceTransaction();
    $service->setDi($di);

    expect(array_column($all(...$service->getSearchQuery([])), 'id'))->toBe([24, 21, 19, 17, 16, 15, 13, 12, 11, 10, 9, 8, 7, 6, 5, 4, 1])
        ->and(array_column($all(...$service->getSearchQuery(['id' => 2])), 'id'))->toBe([2])
        ->and($service->counter())->toMatchArray(['total' => 17, 'error' => 16, 'processed' => 1]);
});

test('counts transactions', function (): void {
    $service = new ServiceTransaction();
    $queryResult = [['status' => Model_Transaction::STATUS_RECEIVED, 'counter' => 1]];
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->atLeast()->once()
        ->andReturn($queryResult);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->counter();
    expect($result)->toBeArray();
});

test('createAndProcess marks transaction as error when processing throws', function (): void {
    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->id = 1;
    $transactionModel->status = Model_Transaction::STATUS_RECEIVED;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->with('Transaction', 1)
        ->andReturn($transactionModel);
    $dbMock->shouldReceive('load')
        ->with('Transaction', 1)
        ->andReturn($transactionModel);
    $dbMock->shouldReceive('store')
        ->with($transactionModel)
        ->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service = Mockery::mock(ServiceTransaction::class)->makePartial();
    $service->shouldReceive('create')->once()->andReturn(1);
    $service->shouldReceive('processTransaction')
        ->with(1)
        ->once()
        ->andThrow(new RuntimeException('Processing failed', 1234));
    $service->setDi($di);

    $thrown = null;

    try {
        $service->createAndProcess([]);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($thrown->getMessage())->toBe('Processing failed')
        ->and($transactionModel->status)->toBe(Model_Transaction::STATUS_ERROR)
        ->and($transactionModel->error)->toBe('Processing failed')
        ->and($transactionModel->error_code)->toBe(1234);
});

test('failed ipn requests of one gateway make one staff bell notice an hour', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement("CREATE TABLE admin (id INTEGER PRIMARY KEY, status TEXT, system_name TEXT)");
    $db->executeStatement("INSERT INTO admin VALUES (1, 'active', NULL)");
    $db->executeStatement('CREATE TABLE ' . ClientFence\Mod\Clientfence\Notifications::TABLE . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, audience TEXT NOT NULL, recipient_id INTEGER NOT NULL, kind TEXT NOT NULL, params TEXT NOT NULL, url TEXT NOT NULL, dedupe TEXT, created_at TEXT NOT NULL, read_at TEXT, UNIQUE (audience, recipient_id, dedupe))');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);

    $txs = [];
    foreach ([1, 2, 3] as $id) {
        $txs[$id] = new Model_Transaction();
        $txs[$id]->loadBean(new Tests\Helpers\DummyBean());
        $txs[$id]->id = $id;
        $txs[$id]->gateway_id = $id === 3 ? 6 : 5;
        $txs[$id]->status = Model_Transaction::STATUS_RECEIVED;
    }
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')->andReturnUsing(fn ($type, $id) => $txs[$id]);
    $dbMock->shouldReceive('load')->andReturnUsing(fn ($type, $id) => $type === 'Admin' ? new Model_Admin() : $txs[$id]);
    $dbMock->shouldReceive('store');
    $staff = Mockery::mock();
    $staff->shouldReceive('hasPermission')->andReturnTrue();

    $di = container();
    $di['db'] = $dbMock;
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $staff);

    $service = Mockery::mock(ServiceTransaction::class)->makePartial();
    $service->shouldReceive('create')->andReturn(1, 2, 3);
    $service->shouldReceive('processTransaction')->andThrow(new RuntimeException('Invalid signature'));
    $service->setDi($di);
    foreach ([1, 2, 3] as $ignored) {
        try {
            $service->createAndProcess([]);
        } catch (RuntimeException) {
        }
    }

    expect($txs[2]->status)->toBe(Model_Transaction::STATUS_ERROR)
        ->and(ClientFence\Mod\Clientfence\Notifications::unread($di, ClientFence\Mod\Clientfence\Notifications::STAFF, 1))->toBe(2);
});

test('createAndProcess skips processing when transaction is already processed', function (): void {
    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->id = 1;
    $transactionModel->status = Model_Transaction::STATUS_PROCESSED;
    $transactionModel->error = null;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->with('Transaction', 1)
        ->andReturn($transactionModel);
    $dbMock->shouldNotReceive('store');

    $di = container();
    $di['db'] = $dbMock;

    $service = Mockery::mock(ServiceTransaction::class)->makePartial();
    $service->shouldReceive('create')->once()->andReturn(1);
    $service->shouldNotReceive('processTransaction');
    $service->setDi($di);

    $result = $service->createAndProcess([]);

    expect($result)->toBe(1);
});

test('preProcessTransaction marks error on a generic exception', function (): void {
    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->id = 5;
    $transactionModel->status = Model_Transaction::STATUS_PROCESSING;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->with('Transaction', 5)
        ->andReturn($transactionModel);
    $dbMock->shouldReceive('store')
        ->with($transactionModel)
        ->once();

    $eventsMock = Mockery::mock('ClientFence\EventManager');
    $eventsMock->shouldNotReceive('fire');

    $di = container();
    $di['db'] = $dbMock;
    $di['events_manager'] = $eventsMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service = Mockery::mock(ServiceTransaction::class)->makePartial();
    $service->shouldReceive('processTransaction')
        ->with(5)
        ->once()
        ->andThrow(new RuntimeException('Unexpected DB error'));
    $service->setDi($di);

    $thrown = null;

    try {
        $service->preProcessTransaction($transactionModel);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($transactionModel->status)->toBe(Model_Transaction::STATUS_ERROR)
        ->and($transactionModel->error)->toBe('Unexpected DB error');
});

test('Process Again asks the gateway again only for a payment not recorded yet', function (string $status, string $txnStatus, int $times, ?string $error = null): void {
    $transaction = new Model_Transaction();
    $transaction->loadBean(new Tests\Helpers\DummyBean());
    foreach (['id' => 5, 'gateway_id' => 3, 'invoice_id' => null, 'status' => $status, 'txn_status' => $txnStatus, 'error' => $error, 'ipn' => null] as $key => $value) {
        $transaction->{$key} = $value;
    }
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $adapter = Mockery::mock(Payment_Adapter_PayPalAutoPay::class);
    $adapter->shouldReceive('processTransaction')->times($times);
    $gateways = Mockery::mock(ClientFence\Mod\Invoice\ServicePayGateway::class);
    $gateways->allows('getPaymentAdapter')->andReturn($adapter);
    $di = container();
    $di['db'] = Mockery::mock('ClientFence\Database');
    $di['db']->allows('load')->andReturnUsing(fn (string $type): object => $type === 'Transaction' ? $transaction : $gateway);
    $di['dbal']->allows('fetchOne')->andReturn(1);
    $di['api_system'] = (new ReflectionClass(ClientFence\Api\Proxy::class))->newInstanceWithoutConstructor();
    $di['mod_service'] = $di->protect(fn (): object => $gateways);
    $service = new ServiceTransaction();
    $service->setDi($di);
    $service->processTransaction(5);
    expect($transaction->status)->toBe($status);
})->with([
    'recorded payment' => ['processed', 'Completed', 0],
    'recorded with an error' => ['processed', 'Completed', 1, 'Invoice not found'],
    'waiting payment' => ['received', 'processing', 1],
    'payment interrupted before it was applied' => ['received', 'Completed', 1],
    'other processed notice' => ['processed', 'Pending', 1],
]);

// CF-144: a payment staff reversed is a record only: "Process" would credit money that never came, and is refused
// without turning it into an error transaction (those can be processed).
test('preProcessTransaction refuses a reversed payment and leaves it reversed', function (): void {
    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->id = 5;
    $transactionModel->status = Model_Transaction::STATUS_REVERSED;
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldNotReceive('store');
    $di = container();
    $di['db'] = $dbMock;
    $service = Mockery::mock(ServiceTransaction::class)->makePartial();
    $service->shouldNotReceive('processTransaction');
    $service->setDi($di);

    expect(fn () => $service->preProcessTransaction($transactionModel))->toThrow(ClientFence\InformationException::class, 'reversed')
        ->and($transactionModel->status)->toBe(Model_Transaction::STATUS_REVERSED);
});

test('claimForProcessing includes error status in claim query', function (): void {
    $service = new ServiceTransaction();

    $execArgs = [];
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('exec')
        ->withArgs(function (string $sql, array $bindings) use (&$execArgs): bool {
            $execArgs = ['sql' => $sql, 'bindings' => $bindings];

            return true;
        })
        ->once()
        ->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->claimForProcessing(7);

    expect($result)->toBeTrue()
        ->and($execArgs['bindings'])->toContain(Model_Transaction::STATUS_ERROR)
        ->and($execArgs['bindings'])->toContain(Model_Transaction::STATUS_RECEIVED)
        ->and($execArgs['bindings'])->toContain(Model_Transaction::STATUS_PROCESSING)
        ->and($execArgs['sql'])->toContain('IN (?, ?)');
});

test('markTransactionError does not clobber an already processed transaction', function (): void {
    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->id = 3;
    $transactionModel->status = Model_Transaction::STATUS_PROCESSED;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->with('Transaction', 3)
        ->andReturn($transactionModel);
    $dbMock->shouldNotReceive('store');

    $di = container();
    $di['db'] = $dbMock;

    $service = new ServiceTransaction();
    $service->setDi($di);

    $refl = new ReflectionClass($service);
    $method = $refl->getMethod('markTransactionError');
    $method->invoke($service, 3, new RuntimeException('late error'));

    expect($transactionModel->status)->toBe(Model_Transaction::STATUS_PROCESSED);
});

test('refund handling reuses the invoice refund routine', function (): void {
    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());
    $invoiceModel->currency = 'USD';

    $transactionModel = new Model_Transaction();
    $transactionModel->loadBean(new Tests\Helpers\DummyBean());
    $transactionModel->id = 5;
    $transactionModel->status = Model_Transaction::STATUS_APPROVED;
    $transactionModel->invoice_id = 7;
    $transactionModel->currency = 'USD';
    $transactionModel->txn_status = 'complete';

    $invoiceServiceMock = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('refundInvoice')
        ->once()
        ->with($invoiceModel, Mockery::type('string'))
        ->andReturn(9);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('load')
        ->with('Invoice', 7)
        ->andReturn($invoiceModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoiceServiceMock);

    $service = new ServiceTransaction();
    $service->setDi($di);

    $refl = new ReflectionClass($service);
    $method = $refl->getMethod('_refund');
    $result = $method->invoke($service, $transactionModel);

    expect($result)->toBe($transactionModel);
    expect($transactionModel->status)->toBe(Model_Transaction::STATUS_PROCESSED);
});

test('custom transfers only credit the client when the invoice is no longer unpaid', function (string $status, float $amount, bool $deposit): void {
    $tx = new Model_Transaction();
    $tx->loadBean(new Tests\Helpers\DummyBean());
    $tx->id = 8;
    $tx->invoice_id = 9;
    $tx->gateway_id = 1;
    $tx->status = Model_Transaction::STATUS_RECEIVED;
    $tx->amount = $amount;
    $tx->currency = 'USD';
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 9;
    $invoice->client_id = 5;
    $invoice->currency = 'USD';
    $invoice->status = $status;
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->name = 'Bank';
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());

    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->with('Transaction', 8)->andReturn($tx);
    $db->shouldReceive('getExistingModelById')->with('Invoice', 9)->andReturn($invoice);
    $db->shouldReceive('getCell')->with('SELECT currency FROM client WHERE id = :id', ['id' => 5])->andReturn('USD');
    $db->shouldReceive('load')->with('PayGateway', 1)->andReturn($gateway);
    $db->shouldReceive('store')->once()->with($tx)->andReturn(8);
    $clients = Mockery::mock();
    $clients->shouldReceive('get')->with(['id' => 5])->andReturn($client);
    $clients->shouldReceive('addFunds')->once()->with($client, $amount, Mockery::any(), ['type' => 'transaction', 'rel_id' => 8]);
    $invoices = Mockery::mock();
    $invoices->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(10.0);
    $invoices->shouldReceive('isInvoiceTypeDeposit')->with($invoice)->andReturn($deposit);
    $invoices->shouldNotReceive('markAsPaid');
    $invoices->shouldNotReceive('tryPayWithCredits');
    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn (string $name) => $name === 'Client' ? $clients : $invoices);
    $adapter = new Payment_Adapter_Custom([]);
    $adapter->setDi($di);

    expect($adapter->processTransaction((new ReflectionClass(ClientFence\Api\Proxy::class))->newInstanceWithoutConstructor(), 8, ['source' => 'admin'], 1))->toBe(8)
        ->and($invoice->status)->toBe($status)
        ->and($tx->status)->toBe(Model_Transaction::STATUS_PROCESSED)
        ->and($tx->amount)->toBe($amount);
})->with([Model_Invoice::STATUS_REFUNDED, Model_Invoice::STATUS_CANCELED, Model_Invoice::STATUS_PAID])
    ->with([6.0, 10.0])->with([false, true]);

test('sums a client\'s processed payments and refunds per currency', function (): void {
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getAll')
        ->once()
        ->with(Mockery::type('string'), [5, 5, 'processed'])
        ->andReturn([
            ['cur' => 'EUR', 'total_in' => null, 'total_out' => '0.00'],
            ['cur' => 'USD', 'total_in' => '105.00', 'total_out' => '0.01'],
        ]);
    $di = container();
    $di['db'] = $db;
    $service = new ServiceTransaction();
    $service->setDi($di);

    expect($service->getClientTotals(5))->toBe([
        ['currency' => 'EUR', 'in' => 0.0, 'out' => 0.0, 'balance' => 0.0],
        ['currency' => 'USD', 'in' => 105.0, 'out' => 0.01, 'balance' => 104.99],
    ]);
});

// CF-177: Mark as Paid's record (post[invoice_id]) on a reversed invoice has the same notice hash as the reversed one; a staff
// record is never matched by hash, so the invoice can be marked paid again.
test('a staff transaction is not deduplicated by notice hash', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, ipn_hash TEXT)');
    $dbal->executeStatement('CREATE INDEX transaction_ipn_hash_idx ON "transaction" (ipn_hash)');
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $new = new Model_Transaction();
    $new->loadBean(new Tests\Helpers\DummyBean());
    $di = container();
    $di['dbal'] = $dbal;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['events_manager'] = Mockery::mock('ClientFence\EventManager');
    $di['events_manager']->shouldReceive('fire');
    $di['db']->shouldReceive('getExistingModelById')->andReturn($gateway);
    $di['db']->shouldNotReceive('findOne');
    $di['db']->shouldReceive('dispense')->with('Transaction')->andReturn($new);
    $di['db']->shouldReceive('store')->once()->with($new)->andReturn(8);
    $service = new ServiceTransaction();
    $service->setDi($di);

    expect($service->create(['invoice_id' => 10, 'gateway_id' => 6, 'source' => 'admin', 'status' => 'received', 'post' => ['invoice_id' => 10, 'txn_id' => ''], 'txn_id' => '']))->toBe(8)
        ->and($new->ipn_hash)->not->toBeNull();
});

// CF-291: only an empty reference is no reference: "0" is looked up as any other, so a retry does not record it twice.
test('create returns the processed transaction that already has the reference "0" on the method', function (): void {
    $existing = new Model_Transaction();
    $existing->loadBean(new Tests\Helpers\DummyBean());
    $existing->id = 3;
    $existing->status = Model_Transaction::STATUS_PROCESSED;
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db']->shouldReceive('findOne')->once()->with('Transaction', 'txn_id = ? AND gateway_id = ?', ['0', 6])->andReturn($existing);
    $di['db']->shouldNotReceive('dispense');
    $service = new ServiceTransaction();
    $service->setDi($di);

    expect($service->create(['invoice_id' => 10, 'gateway_id' => 6, 'source' => 'admin', 'txn_id' => '0']))->toBe(3);
});
