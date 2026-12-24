<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;

test('getDi returns dependency injection container', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toEqual($di);
});

/**
 * ClientFence: a client table and the email confirmation tokens on SQLite.
 */
function confirmEmailService(string $email, ?string $tokenEmail, string $createdAt): array
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, email_approved INTEGER)');
    $db->executeStatement('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, client_id INTEGER, extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT, meta_value TEXT, created_at TEXT, updated_at TEXT)');
    $db->insert('client', ['id' => 2, 'email' => $email, 'email_approved' => 0]);
    foreach (['token-one', 'token-two'] as $i => $token) {
        $db->insert('extension_meta', [
            'id' => $i + 1,
            'client_id' => 2,
            'extension' => 'mod_client',
            'rel_type' => $tokenEmail === null ? null : ClientFence\Mod\Client\Service::emailConfirmationTag($tokenEmail),
            'meta_key' => 'confirm_email',
            'meta_value' => $token,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
    $di = container();
    $di['dbal'] = $db;
    $service = new ClientFence\Mod\Client\Service();
    $service->setDi($di);

    return [$service, $db];
}

test('a gateway payment counts as credited once its credit row exists', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, type TEXT, rel_id TEXT)');
    $db->insert('client_balance', ['type' => 'Mollie', 'rel_id' => 'tr_1']);

    expect(ClientFence\Mod\Client\Service::hasGatewayCredit($db, 'Mollie', 'tr_1'))->toBeTrue()
        ->and(ClientFence\Mod\Client\Service::hasGatewayCredit($db, 'Mollie', 'tr_2'))->toBeFalse()
        ->and(ClientFence\Mod\Client\Service::hasGatewayCredit($db, 'PayPal', 'tr_1'))->toBeFalse();
});

test('approveClientEmailByHash confirms the email the link was sent to', function (): void {
    [$service, $db] = confirmEmailService('Owner@Example.com', 'owner@example.com ', date('Y-m-d H:i:s', time() - 3600));

    expect($service->approveClientEmailByHash('token-one'))->toBeTrue();
    expect((int) $db->fetchOne('SELECT email_approved FROM client WHERE id = 2'))->toBe(1);
    expect((int) $db->fetchOne('SELECT COUNT(*) FROM extension_meta'))->toBe(0);
});

test('the staff welcome email carries no confirmation link; the separate confirmation email follows when required', function (bool $required, bool $approved, int $confirmations): void {
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 5, 'email_approved' => $approved]);
    $emailService = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailService->shouldReceive('sendTemplate')->once()
        ->with(Mockery::on(fn (array $email): bool => $email['code'] === 'mod_client_signup_admin' && $email['require_email_confirmation'] === false && !isset($email['email_confirmation_link'])));

    $service = Mockery::mock(ClientFence\Mod\Client\Service::class)->makePartial();
    $service->shouldReceive('createPasswordResetRequestForClient')->andReturn('hash');
    $service->shouldReceive('sendEmailConfirmationForClient')->times($confirmations)->with($client);
    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $emailService);
    $di['mod_config'] = $di->protect(fn (): array => ['require_email_confirmation' => $required]);
    $service->setDi($di);

    $service->sendAdminCreatedWelcomeEmailForClient($client);
})->with([
    'confirmation required' => [true, false, 1],
    'address already confirmed' => [true, true, 0],
    'confirmation off' => [false, false, 0],
]);

test('approveClientEmailByHash refuses a link sent before the email changed, an old link or one without an email', function (string $tokenEmail, int $age): void {
    [$service, $db] = confirmEmailService('victim@example.com', $tokenEmail === '' ? null : $tokenEmail, date('Y-m-d H:i:s', time() - $age));

    expect(fn () => $service->approveClientEmailByHash('token-one'))->toThrow(ClientFence\InformationException::class);
    expect((int) $db->fetchOne('SELECT email_approved FROM client WHERE id = 2'))->toBe(0);
})->with([
    'sent to the old email' => ['attacker@example.com', 3600],
    'expired' => ['victim@example.com', 8 * 86400],
    'from before ClientFence bound links' => ['', 3600],
]);

test('an email change sends a link that confirms the new address, not the saved one', function (): void {
    // The profile update sends the link before it saves the new email.
    [$service, $db] = confirmEmailService('attacker@example.com', null, date('Y-m-d H:i:s'));
    $db->executeStatement('DELETE FROM extension_meta');
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 2]);
    $client->setEmail('victim@example.com');

    $tools = Mockery::mock(ClientFence\Tools::class);
    $tools->shouldReceive('generatePassword')->andReturn('NEWTOKEN');
    $tools->shouldReceive('url')->andReturnUsing(fn (string $path): string => $path);
    $emailService = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailService->shouldReceive('sendTemplate')->once()->andReturn(true);
    $di = $service->getDi();
    $di['tools'] = $tools;
    $di['mod_service'] = $di->protect(fn (string $name): object => $emailService);

    $service->sendEmailConfirmationForClient($client);

    expect($db->fetchOne('SELECT rel_type FROM extension_meta WHERE meta_value = ?', ['newtoken']))
        ->toBe(ClientFence\Mod\Client\Service::emailConfirmationTag('victim@example.com'));
});

test('approveClientEmailByHash throws exception for invalid hash', function (): void {
    [$service] = confirmEmailService('owner@example.com', 'owner@example.com', date('Y-m-d H:i:s'));

    $service->approveClientEmailByHash('unknown');
})->throws(ClientFence\Exception::class, 'Invalid email confirmation link');

test('generateEmailConfirmationLink returns string', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $model = createEntity(ClientFence\Mod\Extension\Entity\ExtensionMeta::class);

    $toolsMock = Mockery::mock(ClientFence\Tools::class);
    $toolsMock->shouldReceive('url')
        ->atLeast()->once()
        ->andReturn('clientfence.com/index.php/client/confirm-email/');
    $toolsMock->shouldReceive('generatePassword')
        ->atLeast()->once()
        ->andReturn('randomhash123456789012345678901234567890');

    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('transactional')->andReturnUsing(fn ($work) => $work());
    $dbal->shouldReceive('executeStatement')->andReturn(1);
    $dbal->shouldReceive('delete')->once();
    $dbal->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $dbal->shouldReceive('fetchOne')->once()->andReturn('Owner@Example.com');
    $dbal->shouldReceive('insert')->once()->with('extension_meta', Mockery::on(fn (array $row): bool => $row['rel_type'] === ClientFence\Mod\Client\Service::emailConfirmationTag('owner@example.com')))->andReturn(1);

    $di = container();
    $di['tools'] = $toolsMock;
    $di['dbal'] = $dbal;

    $service->setDi($di);

    $clientId = 1;
    $result = $service->generateEmailConfirmationLink($clientId);

    expect($result)->toBeString();
    expect(str_contains((string) $result, '/client/confirm-email/'))->toBeTrue();
});

test('onAfterClientSignUp returns true', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $eventParams = [
        'password' => 'testPassword',
        'id' => 1,
    ];

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn($eventParams);

    $emailService = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailService->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $emailService);
    $di['mod_config'] = $di->protect(fn ($name): array => ['require_email_confirmation' => false]);

    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $service->setDi($di);
    $result = $service->onAfterClientSignUp($eventMock);

    expect($result)->toBeTrue();
});

test('onAfterClientSignUp with email confirmation required sends no confirmation link', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $eventMock = Mockery::mock('ClientFence\Event');
    $eventParams = [
        'password' => 'testPassword',
        'id' => 1,
        'require_email_confirmation' => true,
    ];

    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn($eventParams);

    $emailService = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailService->shouldReceive('sendTemplate')
        ->once()
        ->with(Mockery::on(fn (array $email): bool => $email['require_email_confirmation'] === false && !isset($email['email_confirmation_link'])))
        ->andReturn(true);

    $clientServiceMock = Mockery::mock(ClientFence\Mod\Client\Service::class)->makePartial();
    $clientServiceMock->shouldReceive('generateEmailConfirmationLink')->never();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $clientServiceMock) {
        if ($serviceName == 'email') {
            return $emailService;
        }
        if ($serviceName == 'client') {
            return $clientServiceMock;
        }
    });
    $di['mod_config'] = $di->protect(fn ($name): array => ['require_email_confirmation' => true]);
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $result = $service->onAfterClientSignUp($eventMock);

    expect($result)->toBeTrue();
});

test('onAfterClientSignUp handles exception gracefully', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $eventParams = [
        'password' => 'testPassword',
        'id' => 1,
    ];

    $eventMock = Mockery::mock('ClientFence\Event');
    $eventMock->shouldReceive('getParameters')
        ->atLeast()->once()
        ->andReturn($eventParams);

    $emailService = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailService->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('exception created in unit test'));

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $emailService);
    $di['mod_config'] = $di->protect(function ($name): void {
        ['require_email_confirmation' => false];
    });
    $eventMock->shouldReceive('getDi')
        ->atLeast()->once()
        ->andReturn($di);

    $service->setDi($di);
    $result = $service->onAfterClientSignUp($eventMock);

    expect($result)->toBeTrue();
});

dataset('searchQueryData', [
    [[], 'SELECT c.id, c.aid', []],
    [
        ['id' => 1],
        '(c.id = :client_id OR c.aid = :alt_client_id)',
        [':client_id' => 1, ':alt_client_id' => 1],
    ],
    [
        ['name' => 'test'],
        '(c.first_name LIKE :first_name or c.last_name LIKE :last_name )',
        [':first_name' => '%test%', ':last_name' => '%test%'],
    ],
    [
        ['email' => 'test@example.com'],
        'c.email LIKE :email',
        [':email' => '%test@example.com%'],
    ],
    [
        ['company' => 'LTD company'],
        'c.company LIKE :company',
        [':company' => '%LTD company%'],
    ],
    [
        ['status' => 'TEST status'],
        'c.status = :status',
        [':status' => 'TEST status'],
    ],
    [
        ['group_id' => '1'],
        'EXISTS (SELECT 1 FROM client_group_members cgm WHERE cgm.client_id = c.id AND cgm.client_group_id = :group_id)',
        [':group_id' => '1'],
    ],
    [
        ['created_at' => '2012-12-12'],
        "DATE_FORMAT(c.created_at, '%Y-%m-%d') = :created_at",
        [':created_at' => '2012-12-12'],
    ],
    [
        ['date_from' => '2012-12-10'],
        'UNIX_TIMESTAMP(c.created_at) >= :date_from',
        [':date_from' => 1355097600],
    ],
    [
        ['date_to' => '2012-12-11'],
        'UNIX_TIMESTAMP(c.created_at) <= :date_to',
        [':date_to' => strtotime('2012-12-11 23:59:59')],
    ],
    [
        ['search' => '2'],
        '(c.id = :cid OR c.aid = :caid)',
        [':cid' => '2', ':caid' => '2'],
    ],
    [
        ['search' => 'Keyword'],
        "(c.company LIKE :s_company OR c.first_name LIKE :s_first_name OR c.last_name LIKE :s_last_name OR c.email LIKE :s_email OR CONCAT(c.first_name,  ' ', c.last_name ) LIKE  :full_name)",
        [':s_company' => '%Keyword%',
            ':s_first_name' => '%Keyword%',
            ':s_last_name' => '%Keyword%',
            ':s_email' => '%Keyword%',
            ':full_name' => '%Keyword%',
        ],
    ],
]);

test('getSearchQuery returns correct query and params', function ($data, $expectedStr, $expectedParams): void {
    $service = new ClientFence\Mod\Client\Service();
    $result = $service->getSearchQuery($data);
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();

    expect(str_contains((string) $result[0], (string) $expectedStr))->toBeTrue($result[0]);
    expect(array_diff_key($result[1], $expectedParams))->toEqual([]);
})->with('searchQueryData');

test('getSearchQuery with custom select statement', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $data = [];
    $selectStmt = 'c.id, CONCAT(c.first_name, c.last_name) as full_name';
    $result = $service->getSearchQuery($data, $selectStmt);
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();

    expect(str_contains((string) $result[0], $selectStmt))->toBeTrue($result[0]);
});

test('getSearchQuery never selects sensitive client columns', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    [$query] = $service->getSearchQuery([]);

    expect(str_contains($query, '*'))->toBeFalse($query);
    foreach (['pass', 'salt', 'api_token', 'hash', 'config'] as $sensitiveColumn) {
        expect(preg_match('/\b' . preg_quote($sensitiveColumn, '/') . '\b/', $query))->toBe(0, "Query unexpectedly selects '$sensitiveColumn': $query");
    }
});

test('getPairs returns array', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $data = [];

    $di = container();

    $service->setDi($di);
    $result = $service->getPairs($data);
    expect($result)->toBeArray();
});

test('toSessionArray returns array with expected keys', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $expectedArrayKeys = [
        'id' => 1,
        'email' => 'email@example.com',
        'name' => 'John Smith',
        'role' => 'admin',
    ];

    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class);
    $result = $service->toSessionArray($model);

    expect($result)->toBeArray();
    expect(array_diff_key($result, $expectedArrayKeys))->toEqual([]);
});

test('emailAlreadyRegistered returns boolean', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $email = 'test@example.com';
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $di = container();

    $service->setDi($di);

    $result = $service->emailAlreadyRegistered($email);
    expect($result)->toBeBool();
});

test('emailAlreadyRegistered with model returns false for same email', function (string $email): void {
    $service = new ClientFence\Mod\Client\Service();
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['email' => 'test@example.com']);

    $result = $service->emailAlreadyRegistered($email, $model);
    expect($result)->toBeBool();
    expect($result)->toBeFalse();
})->with(['test@example.com', 'Test@Example.com']);

test('canChangeCurrency returns true when no invoices exist', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $currency = 'EUR';
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 1, 'currency' => 'USD']);

    $di = container();
    $di['em']->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Invoice\Entity\Invoice::class)
        ->andReturnUsing(function () {
            $repo = Mockery::mock(ClientFence\Mod\Invoice\Repository\InvoiceRepository::class);
            $repo->shouldReceive('findOneBy')
                ->with(['clientId' => 1])
                ->andReturn(null);

            return $repo;
        });
    $di['em']->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Order\Entity\Order::class)
        ->andReturnUsing(function () {
            $repo = Mockery::mock(ClientFence\Mod\Order\Repository\OrderRepository::class);
            $repo->shouldReceive('findOneBy')
                ->with(['clientId' => 1])
                ->andReturn(null);

            return $repo;
        });

    $service->setDi($di);
    $result = $service->canChangeCurrency($model, $currency);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('canChangeCurrency returns true when model currency is not set', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $currency = 'EUR';
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $database = Mockery::mock('ClientFence\Database');
    $database->shouldReceive('findOne')->never();

    $result = $service->canChangeCurrency($model, $currency);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('canChangeCurrency returns false when currencies are identical', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $currency = 'EUR';
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => $currency]);

    $database = Mockery::mock('ClientFence\Database');
    $database->shouldReceive('findOne')->never();

    $result = $service->canChangeCurrency($model, $currency);
    expect($result)->toBeBool();
    expect($result)->toBeFalse();
});

test('canChangeCurrency throws exception when client has invoices', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $currency = 'EUR';
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 1, 'currency' => 'USD']);

    $di = container();
    $di['dbal']->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT 1 FROM invoice WHERE client_id = :client_id LIMIT 1', ['client_id' => 1])
        ->andReturn(1);

    $service->setDi($di);

    $service->canChangeCurrency($model, $currency);
})->throws(ClientFence\InformationException::class, 'Currency cannot be changed. Client already has invoices issued.');

test('canChangeCurrency throws exception when client has account credit', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 1, 'currency' => 'EGP']);

    $di = container();
    $di['dbal']->shouldReceive('fetchOne')
        ->with('SELECT 1 FROM invoice WHERE client_id = :client_id LIMIT 1', ['client_id' => 1])->andReturn(false);
    $di['dbal']->shouldReceive('fetchOne')
        ->with('SELECT 1 FROM client_order WHERE client_id = :client_id LIMIT 1', ['client_id' => 1])->andReturn(false);
    $di['dbal']->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT 1 FROM client_balance WHERE client_id = :client_id LIMIT 1', ['client_id' => 1])
        ->andReturn(1);
    $service->setDi($di);

    $service->canChangeCurrency($model, 'USD');
})->throws(ClientFence\InformationException::class, 'Currency cannot be changed. Client already has account credit.');

dataset('searchBalanceQueryData', [
    [[], 'FROM client_balance as m', []],
    [
        ['id' => 1],
        'm.id = :id',
        [':id' => 1],
    ],
    [
        ['client_id' => 1],
        'm.client_id = :client_id',
        [':client_id' => 1],
    ],
    [
        ['date_from' => '2012-12-10'],
        'm.created_at >= :date_from',
        [':date_from' => '2012-12-10 00:00:00'],
    ],
    [
        ['date_to' => '2012-12-11'],
        'm.created_at <= :date_to',
        [':date_to' => '2012-12-11 23:59:59'],
    ],
]);

test('getBalanceSearchQuery returns correct query and params', function ($data, $expectedStr, $expectedParams): void {
    $service = new ClientFence\Mod\Client\Service();
    $di = container();

    $clientBalanceService = new ClientFence\Mod\Client\ServiceBalance();
    $clientBalanceService->setDi($di);
    [$sql, $params] = $clientBalanceService->getSearchQuery($data);
    expect($sql)->not->toBeEmpty();
    expect($sql)->toBeString();
    expect($params)->toBeArray();

    expect(str_contains((string) $sql, (string) $expectedStr))->toBeTrue($sql);
    expect(array_diff_key($params, $expectedParams))->toEqual([]);
    expect($params)->toEqual($expectedParams);
})->with('searchBalanceQueryData');

test('addFunds returns true', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $model = createEntity(ClientFence\Mod\Client\Entity\ClientBalance::class);

    $amount = '2.22';
    $description = 'test description';

    $di = container();

    $service->setDi($di);

    $result = $service->addFunds($modelClient, $amount, $description);
    expect($result)->toBeTrue();
});

test('addFunds throws exception when currency is not defined', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $amount = '2.22';
    $description = 'test description';

    $service->addFunds($modelClient, $amount, $description);
})->throws(ClientFence\Exception::class, "You must define the client's currency before adding funds.");

test('addFunds throws exception when amount is missing', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $amount = null;
    $description = '';

    $service->addFunds($modelClient, $amount, $description);
})->throws(ClientFence\Exception::class, 'Funds amount is invalid');

test('addFunds throws exception when description is invalid', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $modelClient = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $amount = '2.22';
    $description = null;

    $service->addFunds($modelClient, $amount, $description);
})->throws(ClientFence\Exception::class, 'Funds description is invalid');

test('getExpiredPasswordReminders returns array', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $di = container();

    $service->setDi($di);

    $result = $service->getExpiredPasswordReminders();
    expect($result)->toBeArray();
});

dataset('searchHistoryQueryData', [
    [[], 'SELECT ach.*, c.first_name, c.last_name, c.email', []],
    [
        ['search' => 'sameValue'],
        '(c.first_name LIKE :first_name OR c.last_name LIKE :last_name OR c.email LIKE :email OR c.id LIKE :id)',
        [
            ':first_name' => '%sameValue%',
            ':last_name' => '%sameValue%',
            ':email' => '%sameValue%',
            ':id' => 'sameValue'],
    ],
    [
        ['client_id' => '1'],
        'ach.client_id = :client_id',
        [':client_id' => '1'],
    ],
]);

test('getHistorySearchQuery returns correct query and params', function ($data, $expectedStr, $expectedParams): void {
    $service = new ClientFence\Mod\Client\Service();
    $di = container();

    $service->setDi($di);
    [$sql, $params] = $service->getHistorySearchQuery($data);
    expect($sql)->not->toBeEmpty();
    expect($sql)->toBeString();
    expect($params)->toBeArray();

    expect(str_contains((string) $sql, (string) $expectedStr))->toBeTrue($sql);
    expect(array_diff_key($params, $expectedParams))->toEqual([]);
})->with('searchHistoryQueryData');

test('counter returns array', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $di = container();
    $di['em']->getRepository(ClientFence\Mod\Client\Entity\Client::class)
        ->shouldReceive('getStatusCounts')
        ->once()
        ->andReturn(['active' => 0, 'suspended' => 0, 'canceled' => 0]);

    $service->setDi($di);

    $result = $service->counter();
    expect($result)->toBeArray();

    $expected = [
        'total' => 0,
        ClientFence\Mod\Client\Entity\Client::ACTIVE => 0,
        ClientFence\Mod\Client\Entity\Client::SUSPENDED => 0,
        ClientFence\Mod\Client\Entity\Client::CANCELED => 0,
    ];

    expect($result)->toMatchArray($expected);
});

test('getGroupPairs returns array', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $di = container();

    $service->setDi($di);

    $result = $service->getGroupPairs();
    expect($result)->toBeArray();
});

test('clientAlreadyExists returns true when client exists', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $di = container();
    $di['dbal']->shouldReceive('fetchAllAssociative')->andReturn([['id' => 1, 'email_scope' => '', 'site' => null]]);

    $service->setDi($di);

    $result = $service->clientAlreadyExists('email@example.com');
    expect($result)->toBeTrue();
});

test('getByLoginDetails returns Client', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $clientRepoMock = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('findOneBy')
        ->atLeast()->once()
        ->with(['email' => 'email@example.com', 'pass' => 'password', 'status' => ['active', 'inactive']])
        ->andReturn($model);

    $di = container();
    $di['em']->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Client\Entity\Client::class)
        ->andReturn($clientRepoMock);

    $service->setDi($di);

    $result = $service->getByLoginDetails('email@example.com', 'password');
    expect($result)->toBeInstanceOf(ClientFence\Mod\Client\Entity\Client::class);
});

dataset('getProvider', [
    ['id', 1],
    ['email', 'test@email.com'],
]);

test('get returns Client', function ($fieldName, $fieldValue): void {
    $service = new ClientFence\Mod\Client\Service();

    $di = container();

    $service->setDi($di);

    $data = [$fieldName => $fieldValue];
    $result = $service->get($data);
    expect($result)->toBeInstanceOf(ClientFence\Mod\Client\Entity\Client::class);
})->with('getProvider');

test('get throws exception when client not found', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $repoMock = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class)->shouldIgnoreMissing();
    $repoMock->shouldReceive('find')->andReturn(null);
    $repoMock->shouldReceive('findOneByEmail')->andReturn(null);

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(ClientFence\Mod\Client\Entity\Client::class)->andReturn($repoMock);

    $service->setDi($di);

    $data = ['id' => 0];
    $service->get($data);
})->throws(ClientFence\InformationException::class, 'Client not found');

test('getClientBalance returns numeric', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $di = container();

    $service->setDi($di);

    $result = $service->getClientBalance($model);
    expect($result)->toBeNumeric();
});

test('remove wraps client cleanup and flush in one transaction', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 1]);
    $legacyClient = Mockery::mock(Model_Client::class);
    $reset = createEntity(ClientFence\Mod\Client\Entity\ClientPasswordReset::class, ['client_id' => 1]);

    $db = container()['db'];
    $db->shouldReceive('getExistingModelById')->once()->with('Client', 1)->andReturn($legacyClient);

    $services = [];
    foreach (['order', 'invoice', 'support', 'email'] as $module) {
        $moduleService = Mockery::mock();
        $moduleService->shouldReceive('rmByClient')->once()->with($legacyClient);
        $services[$module] = $moduleService;
    }

    $balanceService = Mockery::mock();
    $balanceService->shouldReceive('rmByClient')->once()->with($client);
    $services['client:balance'] = $balanceService;

    $activityService = Mockery::mock();
    $activityService->shouldReceive('rmByClient')->once()->with($legacyClient);
    $services['activity'] = $activityService;

    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(moduleService($services));

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('delete')->once()->with('client_note', ['client_id' => 1])->andReturn(1);
    $connection->shouldReceive('delete')->once()->with('client_group_members', ['client_id' => 1])->andReturn(1);
    $connection->shouldReceive('delete')->once()->with('client_file', ['client_id' => 1])->andReturn(1);
    $connection->shouldReceive('delete')->once()->with('client_id_document', ['client_id' => 1])->andReturn(1);
    $connection->shouldReceive('delete')->once()->with('client_order_hold', ['client_id' => 1])->andReturn(1);
    $filesystem = Mockery::mock(Symfony\Component\Filesystem\Filesystem::class);
    $filesystem->shouldReceive('remove')->once()->with(ClientFence\Mod\Client\Files::dir() . '/1');
    $filesystem->shouldReceive('remove')->once()->with(ClientFence\Mod\Client\IdDocuments::dir() . '/1');
    $di['filesystem'] = $filesystem;
    $query = Mockery::mock(Doctrine\DBAL\Query\QueryBuilder::class);
    $query->shouldReceive('delete')->once()->with('extension_meta')->andReturnSelf();
    $query->shouldReceive('where')->once()->with('client_id = :id')->andReturnSelf();
    $query->shouldReceive('setParameter')->once()->with('id', 1)->andReturnSelf();
    $query->shouldReceive('executeStatement')->once()->andReturn(1);
    $connection->shouldReceive('executeStatement')->once()
        ->with('DELETE FROM activity_client_history WHERE client_id = :id', ['id' => 1])
        ->andReturn(1);
    $connection->shouldReceive('createQueryBuilder')->once()->andReturn($query);
    // Affiliates::clientRemoved(): pending commissions of the client are cancelled; it is no affiliate.
    $connection->shouldReceive('executeStatement')->once()
        ->with(Mockery::pattern("/^UPDATE client_affiliate_entry SET status = 'cancelled'/"), Mockery::on(fn (array $params): bool => $params[1] === 1))
        ->andReturn(0);
    $connection->shouldReceive('fetchOne')->once()->with('SELECT id FROM client_affiliate WHERE client_id = ?', [1])->andReturn(false);
    // Its quotes with their lines, support PIN, marketing opt-out and saved gateway customers go too (they were left behind).
    $connection->shouldReceive('executeStatement')->once()
        ->with('DELETE FROM invoice_quote_item WHERE quote_id IN (SELECT id FROM invoice_quote WHERE client_id = ?)', [1])
        ->andReturn(1);
    foreach (['invoice_quote', 'client_support_pin', 'client_marketing_optout', 'pay_gateway_customer'] as $table) {
        $connection->shouldReceive('delete')->once()->with($table, ['client_id' => 1])->andReturn(1);
    }

    $passwordRepository = Mockery::mock(ClientFence\Mod\Client\Repository\ClientPasswordResetRepository::class);
    $passwordRepository->shouldReceive('findBy')->once()->with(['clientId' => 1])->andReturn([$reset]);

    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(ClientFence\Mod\Client\Entity\ClientPasswordReset::class)->andReturn($passwordRepository);
    $em->shouldReceive('getConnection')->once()->andReturn($connection);
    $em->shouldReceive('beginTransaction')->once();
    $em->shouldReceive('remove')->once()->with($reset);
    $em->shouldReceive('remove')->once()->with($client);
    $em->shouldReceive('flush')->once();
    $em->shouldReceive('commit')->once();

    $service->setDi($di);
    $service->remove($client);
});

test('remove rolls back and rethrows cleanup failures', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 1]);
    $legacyClient = Mockery::mock(Model_Client::class);
    $exception = new RuntimeException('cleanup failed');

    $db = container()['db'];
    $db->shouldReceive('getExistingModelById')->once()->with('Client', 1)->andReturn($legacyClient);

    $orderService = Mockery::mock();
    $orderService->shouldReceive('rmByClient')->once()->with($legacyClient)->andThrow($exception);

    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(moduleService(['order' => $orderService]));

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('isTransactionActive')->once()->andReturnTrue();

    $em = $di['em'];
    $em->shouldReceive('getConnection')->once()->andReturn($connection);
    $em->shouldReceive('beginTransaction')->once();
    $em->shouldReceive('rollback')->once();
    $em->shouldReceive('commit')->never();

    $service->setDi($di);

    expect(fn () => $service->remove($client))->toThrow($exception);
});

test('toApiArray returns array', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class, [
        'client_group_id' => 1,
        'custom_1' => 'custom field',
        'billing_email' => 'billing@example.com',
    ]);

    $clientGroup = createEntity(ClientFence\Mod\Client\Entity\ClientGroup::class, ['id' => 1, 'title' => 'Group Title']);

    $di = container();
    $clientGroupRepository = Mockery::mock(ClientFence\Mod\Client\Repository\ClientGroupRepository::class);
    $clientGroupRepository->shouldReceive('find')->with(1)->andReturn($clientGroup);
    $di['em']->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Client\Entity\ClientGroup::class)
        ->andReturn($clientGroupRepository);

    $service->setDi($di);

    $result = $service->toApiArray($model, true, createEntity(ClientFence\Mod\Staff\Entity\Admin::class));
    expect($result)->toBeArray();
    expect($result['billing_email'])->toBe('billing@example.com');
    expect($result['group'])->toBe('Group Title');
    expect($result['client_group'])->toMatchArray(['id' => 1, 'title' => 'Group Title']);

    $publicResult = $service->toApiArray($model);
    expect($publicResult)->not->toHaveKey('billing_email');
});

test('toApiArray includes custom fields beyond the original cap of 10', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $model = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $clientGroup = createEntity(ClientFence\Mod\Client\Entity\ClientGroup::class, ['title' => 'Group Title']);

    $di = container();

    $service->setDi($di);

    $result = $service->toApiArray($model, true, createEntity(ClientFence\Mod\Staff\Entity\Admin::class));
    expect($result)->toBeArray();
    expect($result['custom_1'])->toBeNull();
});

dataset('isClientTaxableProvider', [
    [
        false,
        false,
        false,
    ],
    [
        true,
        true,
        false,
    ],
    [
        true,
        false,
        true,
    ],
]);

test('isClientTaxable returns correct value', function ($getParamValueReturn, $tax_exempt, $expected): void {
    $service = new ClientFence\Mod\Client\Service();
    $systemService = Mockery::mock(ClientFence\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn($getParamValueReturn);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service->setDi($di);

    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['tax_exempt' => $tax_exempt]);

    $result = $service->isClientTaxable($client);
    expect($result)->toEqual($expected);
})->with('isClientTaxableProvider');

test('adminCreateClient gives a client made by staff the default currency when none is chosen', function (array $data, ?string $saved, ?string $site = null): void {
    $service = new ClientFence\Mod\Client\Service();
    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire');
    $modMock = Mockery::mock(ClientFence\Module::class)->makePartial();
    $modMock->shouldReceive('getConfig')->andReturn([]);
    $modMock->shouldReceive('cannotRun')->andReturnNull();
    $repo = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $repo->shouldReceive('findDefault')->andReturn(createEntity(ClientFence\Mod\Currency\Entity\Currency::class, ['code' => 'EUR']));
    $currencyService = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($repo);

    $di = container();
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $modMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);
    $di['password'] = Mockery::mock(ClientFence\PasswordManager::class)->shouldIgnoreMissing();
    // ClientFence: $site set means a site module is switched on, and the client is made on that site ('' the primary).
    $di['request_cache'] = new ArrayObject(['site.providers' => $site === null ? [] : ['shop']]);
    $client = null;
    $di['em']->shouldReceive('persist')->andReturnUsing(function (object $persisted) use (&$client): void {
        $client ??= $persisted;
    });
    $service->setDi($di);

    $create = fn (): int => $service->adminCreateClient(['password' => uniqid(), 'email' => 'test@unit.vm', 'first_name' => 'test', 'send_welcome_email' => false] + $data);
    in_array($site, [null, ''], true) ? $create() : ClientFence\Site::within($di, new ClientFence\Site('https://shop.example.test/', 'shop.example.test', $site), $create);
    expect($client->getCurrency())->toBe($saved);
})->with([
    'empty choice' => [['currency' => ''], 'EUR'],
    'no currency sent' => [[], 'EUR'],
    'a chosen currency' => [['currency' => 'USD'], 'USD'],
    'site module, made on the primary site' => [[], 'EUR', ''],
    'site module, made on a brand' => [[], null, 'shop/brand'],
]);

test('adminCreateClient returns int', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $data = [
        'password' => uniqid(),
        'email' => 'test@unit.vm',
        'first_name' => 'test',
        'aid' => 'LEGACY-1001',
        'currency' => 'USD',
    ];

    $eventManagerMock = Mockery::mock('ClientFence\EventManager');
    $eventManagerMock->shouldReceive('fire')
        ->twice();

    $passwordMock = Mockery::mock(ClientFence\PasswordManager::class);
    $passwordMock->shouldReceive('hashIt')
        ->atLeast()->once()
        ->with($data['password']);

    $modMock = Mockery::mock(ClientFence\Module::class)->makePartial();
    $modMock->shouldReceive('getConfig')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['events_manager'] = $eventManagerMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $modMock);
    $di['password'] = $passwordMock;

    $service->setDi($di);

    $result = $service->adminCreateClient($data);
    expect($result)->toBeInt();
});

test('the answers to the sign-up fields of a module reach its listener', function (): void {
    $fired = [];
    $eventManager = Mockery::mock('ClientFence\EventManager');
    $eventManager->shouldReceive('fire')->andReturnUsing(function (array $event) use (&$fired): void {
        $fired[$event['event']] = $event['params'];
    });
    $di = container();
    $di['events_manager'] = $eventManager;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['em']->shouldReceive('persist');
    $di['em']->shouldReceive('flush');
    $service = new ClientFence\Mod\Client\Service();
    $service->setDi($di);
    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 7, 'email' => 'new@example.com']);
    $service->guestCreateClient($client, ['shop_news' => '1']);

    expect($fired['onAfterClientSignUp'])->toMatchArray(['id' => 7, 'email' => 'new@example.com', 'extra' => ['shop_news' => '1']]);
});

test('a new client who ticks the box refuses marketing email, only while the settings ask', function (array $config, array $extra, bool $refused): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client_marketing_optout (client_id INTEGER PRIMARY KEY, source TEXT, opted_out_at TEXT)');
    $fired = [];
    $eventManager = Mockery::mock('ClientFence\EventManager');
    $eventManager->shouldReceive('fire')->andReturnUsing(function (array $event) use (&$fired): void {
        $fired[$event['event']] = $event['params'];
    });
    $di = container();
    $di['events_manager'] = $eventManager;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_config'] = $di->protect(fn (): array => $config);
    $di['em']->shouldReceive('persist');
    $di['em']->shouldReceive('flush');
    $di['em']->shouldReceive('getConnection')->andReturn($db);
    $service = new ClientFence\Mod\Client\Service();
    $service->setDi($di);
    $service->guestCreateClient(createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 7, 'email' => 'new@example.com']), $extra);

    expect($db->fetchAllKeyValue('SELECT client_id, source FROM client_marketing_optout'))->toBe($refused ? [7 => 'signup'] : [])
        ->and(array_keys($fired))->toBe($refused ? ['onAfterClientSignUp', 'onAfterClientMarketingChange'] : ['onAfterClientSignUp'])
        ->and($fired['onAfterClientMarketingChange'] ?? null)->toBe($refused ? ['id' => 7, 'marketing' => false, 'source' => 'signup'] : null);
})->with([
    'ticked' => [['marketing_optout' => '1', 'marketing_optout_signup' => '1'], ['marketing_optout' => '1'], true],
    'ticked, by the API' => [['marketing_optout' => '1', 'marketing_optout_signup' => '1'], ['marketing_optout' => true], true],
    'not ticked' => [['marketing_optout' => '1', 'marketing_optout_signup' => '1'], ['marketing_optout' => '0'], false],
    'a form without the box' => [['marketing_optout' => '1', 'marketing_optout_signup' => '1'], [], false],
    'not asked' => [['marketing_optout' => '1'], ['marketing_optout' => '1'], false],
    'the opt-out is off' => [['marketing_optout' => '0', 'marketing_optout_signup' => '1'], ['marketing_optout' => '1'], false],
]);

/** The client a sign-up with these answers makes, on a German page. */
function signupClient(array $posted): ClientFence\Mod\Client\Entity\Client
{
    $eventManager = Mockery::mock('ClientFence\EventManager');
    $eventManager->shouldReceive('fire');
    $password = Mockery::mock(ClientFence\PasswordManager::class);
    $password->shouldReceive('hashIt')->andReturn('hash');
    $module = Mockery::mock(ClientFence\Module::class)->makePartial();
    $module->shouldReceive('getConfig')->andReturn([]);
    $di = container();
    $di['events_manager'] = $eventManager;
    $di['password'] = $password;
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $module);
    $di['request'] = fn (): Symfony\Component\HttpFoundation\Request => Symfony\Component\HttpFoundation\Request::create('http://localhost/', cookies: [ClientFence\Http\CookieNames::LOCALE => 'de_DE']);
    $service = new ClientFence\Mod\Client\Service();
    $service->setDi($di);

    return $service->prepareGuestClient(['email' => 'new@example.com', 'first_name' => 'New', 'password' => 'x'] + $posted);
}

test('a sign-up keeps the language of the page the client signed up on', function (array $posted, string $expected): void {
    expect(signupClient($posted)->getLang())->toBe($expected);
})->with([
    'the page language' => [[], 'de_DE'],
    'a language the form sent' => [['lang' => 'fr_FR'], 'fr_FR'],
]);

test('a sign-up form can ask for a phone number that is not required', function (): void {
    $empty = signupClient(['phone_cc' => '', 'phone' => '']);
    $given = signupClient(['phone_cc' => '44', 'phone' => '07700 900123']);

    expect([$empty->getPhoneCc(), $empty->getPhone()])->toBe([null, null])
        ->and([$given->getPhoneCc(), $given->getPhone()])->toBe(['44', '07700900123'])
        // Refused before the client is made: the form stays as it was filled in.
        ->and(fn (): ClientFence\Mod\Client\Entity\Client => signupClient(['phone_cc' => '44', 'phone' => 'none']))
        ->toThrow(ClientFence\InformationException::class, 'The provided phone number does not appear to be valid.');
});

test('deleteGroup returns true', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $model = createEntity(ClientFence\Mod\Client\Entity\ClientGroup::class);
    $result = $service->deleteGroup($model);
    expect($result)->toBeTrue();
});

test('deleteGroup throws exception when group has clients', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $di = container();
    // ClientFence: a client in the group, whichever of their groups it is (Client/Groups.php).
    $di['dbal']->shouldReceive('fetchOne')->with('SELECT 1 FROM client_group_members WHERE client_group_id = ?', [1])->andReturn(1);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $model = createEntity(ClientFence\Mod\Client\Entity\ClientGroup::class, ['id' => 1]);

    $service->deleteGroup($model);
})->throws(ClientFence\Exception::class, 'Cannot remove groups with clients');

test('authorizeClient returns null when email not found', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $email = 'example@fossbilling.vm';
    $password = '123456';

    $authMock = Mockery::mock('ClientFence\Authorization');
    $authMock->shouldReceive('authorizeUser')
        ->atLeast()->once()
        ->with(null, $password)
        ->andReturn(null);

    $di = container();
    $di['auth'] = $authMock;

    $service->setDi($di);

    $result = $service->authorizeClient($email, $password);
    expect($result)->toBeNull();
});

test('authorizeClient returns Client', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $email = 'example@fossbilling.vm';
    $password = '123456';

    $clientModel = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $clientRepoMock = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->with(1)
        ->andReturn($clientModel);

    $authMock = Mockery::mock('ClientFence\Authorization');
    $authMock->shouldReceive('authorizeUser')
        ->atLeast()->once()
        ->with($clientModel, $password)
        ->andReturn($clientModel);

    $di = container();
    $di['em']->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Client\Entity\Client::class)
        ->andReturn($clientRepoMock);
    $di['dbal']->shouldReceive('fetchAllAssociative')
        ->with('SELECT id, email_scope, site FROM client WHERE email = ? AND status IN (?, ?)', [$email, 'active', 'inactive'])
        ->andReturn([['id' => 1, 'email_scope' => '', 'site' => null]]);
    $di['auth'] = $authMock;
    $di['mod_config'] = $di->protect(fn ($name): array => ['require_email_confirmation' => false]);

    $service->setDi($di);

    $result = $service->authorizeClient($email, $password);
    expect($result)->toBeInstanceOf(ClientFence\Mod\Client\Entity\Client::class);
});

test('authorizeClient with confirmed email returns Client', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $email = 'example@fossbilling.vm';
    $password = '123456';

    $clientModel = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['email_approved' => 1]);

    $clientRepoMock = Mockery::mock(ClientFence\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->with(1)
        ->andReturn($clientModel);

    $authMock = Mockery::mock('ClientFence\Authorization');
    $authMock->shouldReceive('authorizeUser')
        ->atLeast()->once()
        ->with($clientModel, $password)
        ->andReturn($clientModel);

    $di = container();
    $di['em']->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Client\Entity\Client::class)
        ->andReturn($clientRepoMock);
    $di['dbal']->shouldReceive('fetchAllAssociative')
        ->with('SELECT id, email_scope, site FROM client WHERE email = ? AND status IN (?, ?)', [$email, 'active', 'inactive'])
        ->andReturn([['id' => 1, 'email_scope' => '', 'site' => null]]);
    $di['auth'] = $authMock;
    $di['mod_config'] = $di->protect(fn ($name): array => ['require_email_confirmation' => true]);

    $service->setDi($di);

    $result = $service->authorizeClient($email, $password);
    expect($result)->toBeInstanceOf(ClientFence\Mod\Client\Entity\Client::class);
});

test('canChangeEmail returns true', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $clientModel = createEntity(ClientFence\Mod\Client\Entity\Client::class);
    $email = 'client@clientfence.com';

    $config = [
        'disable_change_email' => false,
    ];

    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);
    $service->setDi($di);

    $result = $service->canChangeEmail($clientModel, $email);
    expect($result)->toBeTrue();
});

test('canChangeEmail returns true when emails are the same', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $email = 'client@clientfence.com';
    $clientModel = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['email' => $email]);

    $config = [
        'disable_change_email' => false,
    ];

    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);
    $service->setDi($di);

    $result = $service->canChangeEmail($clientModel, $email);
    expect($result)->toBeTrue();
});

test('canChangeEmail returns true with empty config', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $clientModel = createEntity(ClientFence\Mod\Client\Entity\Client::class);
    $email = 'client@clientfence.com';

    $config = [];

    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);
    $service->setDi($di);

    $result = $service->canChangeEmail($clientModel, $email);
    expect($result)->toBeTrue();
});

test('canChangeEmail throws exception when email change is disabled', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $clientModel = createEntity(ClientFence\Mod\Client\Entity\Client::class);
    $email = 'client@clientfence.com';

    $config = [
        'disable_change_email' => true,
    ];

    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);
    $service->setDi($di);

    $service->canChangeEmail($clientModel, $email);
})->throws(ClientFence\Exception::class, 'Email address cannot be changed');

test('checkExtraRequiredFields throws exception for missing field', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $required = ['id'];
    $data = [];

    $config['required'] = $required;
    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);

    $service->setDi($di);
    $service->checkExtraRequiredFields($data);
})->throws(ClientFence\Exception::class, 'Field Id cannot be empty');

test('Birthday and Gender leave the required fields only while Clients > Settings hides them', function (bool $hidden): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (): array => ['required' => ['birthday', 'gender', 'city'], 'hide_birthday_gender' => $hidden]);
    $service = new ClientFence\Mod\Client\Service();
    $service->setDi($di);

    expect(ClientFence\Mod\Client\Service::requiredFields($di))->toBe($hidden ? ['city'] : ['birthday', 'gender', 'city']);
    $check = fn () => $service->checkExtraRequiredFields(['city' => 'Austin']);
    $hidden ? $check() : expect($check)->toThrow(ClientFence\Exception::class, 'Field Birthday cannot be empty');
})->with(['shown' => false, 'hidden' => true]);

test('checkCustomFields throws exception for required field', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $custom_field = [
        'custom_1' => [
            'active' => true,
            'required' => true,
            'title' => 'custom_field_title',
        ],
    ];
    $config['custom_fields'] = $custom_field;
    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);

    $data = [];
    $service->setDi($di);
    $service->checkCustomFields($data);
})->throws(ClientFence\Exception::class, 'Field custom_field_title cannot be empty');

test('checkCustomFields returns null when field is not required', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $custom_field = [
        'custom_1' => [
            'active' => true,
            'required' => false,
            'title' => 'custom_field_title',
        ],
    ];
    $config['custom_fields'] = $custom_field;
    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);

    $data = [];
    $service->setDi($di);
    $result = $service->checkCustomFields($data);
    expect($result)->toBeNull();
});

test('resolveDocumentNumber returns first active custom field matching a document keyword', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $config = [
        'custom_fields' => [
            'custom_1' => ['active' => true, 'title' => 'Identity Card'],
            'custom_2' => ['active' => true, 'title' => 'Passport Number'],
            'custom_3' => ['active' => true, 'title' => 'VAT Number'],
        ],
    ];
    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);

    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['custom_1' => 'ID-1', 'custom_2' => 'P-2', 'custom_3' => 'VAT-3']);

    $service->setDi($di);
    expect($service->resolveDocumentNumber($client))->toBe('ID-1');
});

test('resolveDocumentNumber returns null when no custom field is active or matches a keyword', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $config = [
        'custom_fields' => [
            'custom_1' => ['active' => true, 'title' => 'VAT Number'],
            'custom_2' => ['active' => false, 'title' => 'Passport Number'],
        ],
    ];
    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);

    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['custom_1' => 'VAT-1', 'custom_2' => 'P-2']);

    $service->setDi($di);
    expect($service->resolveDocumentNumber($client))->toBeNull();
});

test('resolveDocumentNumber returns null when matching custom field value is empty', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $config = [
        'custom_fields' => [
            'custom_1' => ['active' => true, 'title' => 'Document Number'],
        ],
    ];
    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);

    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['custom_1' => null]);

    $service->setDi($di);
    expect($service->resolveDocumentNumber($client))->toBeNull();
});

test('resolveDocumentNumber matches a custom field beyond the original cap of 10', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $config = [
        'custom_fields' => [
            'custom_15' => ['active' => true, 'title' => 'Passport Number'],
        ],
    ];
    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => $config);

    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class, ['custom_15' => 'P-15']);

    $service->setDi($di);
    expect($service->resolveDocumentNumber($client))->toBe('P-15');
});

test('resolveDocumentNumber returns null when no custom_fields config exists', function (): void {
    $service = new ClientFence\Mod\Client\Service();
    $di = container();
    $di['mod_config'] = $di->protect(fn ($modName): array => []);

    $client = createEntity(ClientFence\Mod\Client\Entity\Client::class);

    $service->setDi($di);
    expect($service->resolveDocumentNumber($client))->toBeNull();
});

test('i18n::validateTimezone returns null for null and empty input', function (): void {
    expect(ClientFence\i18n::validateTimezone(null))->toBeNull();
    expect(ClientFence\i18n::validateTimezone(''))->toBeNull();
});

test('i18n::validateTimezone returns the value when it is a known IANA identifier', function (): void {
    expect(ClientFence\i18n::validateTimezone('America/New_York'))->toBe('America/New_York');
    expect(ClientFence\i18n::validateTimezone('Europe/Berlin'))->toBe('Europe/Berlin');
    expect(ClientFence\i18n::validateTimezone('UTC'))->toBe('UTC');
});

test('i18n::validateTimezone throws InformationException for an unknown identifier', function (): void {
    expect(fn (): ?string => ClientFence\i18n::validateTimezone('Mars/Olympus_Mons'))->toThrow(ClientFence\InformationException::class);
});

test('exportCSV uses default columns when no headers are provided', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV([]);

    expect($capturedHeaders)->toBe(['id', 'email', 'status', 'first_name', 'last_name', 'phone_cc', 'phone', 'company', 'company_vat', 'company_number', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'currency']);
});

test('exportCSV strips pass, salt, and api_token from numeric-array headers', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    // Simulates: headers[]=pass&headers[]=salt&headers[]=api_token&headers[]=email
    $service->exportCSV(['pass', 'salt', 'api_token', 'email']);

    expect($capturedHeaders)->not->toContain('pass')
        ->and($capturedHeaders)->not->toContain('salt')
        ->and($capturedHeaders)->not->toContain('api_token')
        ->and($capturedHeaders)->toContain('email');
});

test('exportCSV preserves allowlisted columns beyond the default set', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV(['email', 'created_at', 'custom_1']);

    expect($capturedHeaders)->toHaveCount(3)
        ->and($capturedHeaders)->toContain('email')
        ->and($capturedHeaders)->toContain('created_at')
        ->and($capturedHeaders)->toContain('custom_1');
});

test('exportCSV falls back to defaults when only sensitive columns are requested', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV(['pass', 'salt', 'api_token']);

    expect($capturedHeaders)->toBe(['id', 'email', 'status', 'first_name', 'last_name', 'phone_cc', 'phone', 'company', 'company_vat', 'company_number', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'currency']);
});

test('exportCSV silently drops unknown column names', function (): void {
    $service = new ClientFence\Mod\Client\Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV(['email', 'totally_fake_column', 'id']);

    expect($capturedHeaders)->toBe(['id', 'email'])
        ->and($capturedHeaders)->not->toContain('totally_fake_column');
});

test('resending an email confirmation revokes earlier links', function (): void {
    [$service, $db] = confirmEmailService('owner@example.com', 'owner@example.com', date('Y-m-d H:i:s'));
    $di = $service->getDi();
    $tools = Mockery::mock(ClientFence\Tools::class);
    $tools->shouldReceive('generatePassword')->andReturn('replacement');
    $tools->shouldReceive('url')->andReturnUsing(fn ($path) => $path);
    $di['tools'] = $tools;
    $service->generateEmailConfirmationLink(2);
    expect(fn () => $service->approveClientEmailByHash('token-one'))->toThrow(ClientFence\InformationException::class);
    expect($service->approveClientEmailByHash('replacement'))->toBeTrue();
});

test('email approval rolls back when consuming its confirmation fails', function (): void {
    [$service, $db] = confirmEmailService('owner@example.com', 'owner@example.com', date('Y-m-d H:i:s'));
    $db->executeStatement("CREATE TRIGGER fail_confirmation_delete BEFORE DELETE ON extension_meta BEGIN SELECT RAISE(ABORT, 'test storage failure'); END");
    expect(fn () => $service->approveClientEmailByHash('token-one'))->toThrow(Exception::class, 'test storage failure');
    expect((int) $db->fetchOne('SELECT email_approved FROM client WHERE id = 2'))->toBe(0);
});
