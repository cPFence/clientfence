<?php

declare(strict_types=1);

use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Client\Repository\ClientRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;

use function Tests\Helpers\createEntity;

test('builds a Doctrine client search with the legacy filters', function (): void {
    $where = [];
    $parameters = [];

    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('andWhere')->times(10)->andReturnUsing(function (string $clause) use (&$where, $queryBuilder) {
        $where[] = $clause;

        return $queryBuilder;
    });
    $queryBuilder->shouldReceive('setParameter')->times(11)->andReturnUsing(function (string $name, mixed $value) use (&$parameters, $queryBuilder) {
        $parameters[$name] = $value;

        return $queryBuilder;
    });
    $queryBuilder->shouldReceive('orderBy')->once()->with('c.createdAt', 'DESC')->andReturn($queryBuilder);

    $repository = Mockery::mock(ClientRepository::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $repository->shouldReceive('createQueryBuilder')->once()->with('c')->andReturn($queryBuilder);
    // ClientFence: the group filter finds every client in the group (Client/Groups.php).
    $repository->shouldReceive('getEntityManager->getConnection->fetchFirstColumn')->twice()->andReturn([7, 8], []);

    $result = $repository->getSearchQueryBuilder([
        'id' => '7',
        'name' => 'Ada',
        'email' => 'ada@example.com',
        'company' => 'Analytical',
        'status' => 'active',
        'group_id' => 3,
        'created_at' => '2026-07-19',
        'date_from' => '2026-07-01',
        'date_to' => '2026-07-31',
        'search' => 'Lovelace',
    ]);

    expect($result)->toBe($queryBuilder)
        ->and($where)->toContain(
            '(c.id = :id OR c.aid = :id)',
            '(c.firstName LIKE :name OR c.lastName LIKE :name)',
            'c.createdAt >= :created_from AND c.createdAt < :created_to',
            'c.id IN (:group_members)',
            "(c.company LIKE :search OR c.firstName LIKE :search OR c.lastName LIKE :search OR c.email LIKE :search OR CONCAT(CONCAT(c.firstName, ' '), c.lastName) LIKE :search)",
        )
        ->and($parameters['group_members'])->toBe([7, 8])
        ->and($parameters['name'])->toBe('%Ada%')
        ->and($parameters['search'])->toBe('%Lovelace%')
        ->and($parameters['created_from'])->toBeInstanceOf(DateTimeImmutable::class);
});

test('finds client accounts by authorized user email or full name', function (): void {
    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('andWhere')->once()->with("(c.company LIKE :search OR c.firstName LIKE :search OR c.lastName LIKE :search OR c.email LIKE :search OR CONCAT(CONCAT(c.firstName, ' '), c.lastName) LIKE :search OR c.id IN (:user_clients))")->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('setParameter')->once()->with('user_clients', [12], ArrayParameterType::INTEGER)->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('setParameter')->once()->with('search', '%jane@example.com%')->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('orderBy')->once()->andReturn($queryBuilder);

    $repository = Mockery::mock(ClientRepository::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $repository->shouldReceive('createQueryBuilder')->once()->with('c')->andReturn($queryBuilder);
    $repository->shouldReceive('getEntityManager->getConnection->fetchFirstColumn')->once()->with(
        "SELECT DISTINCT a.client_id FROM client_user_account a JOIN client_user u ON u.id = a.user_id WHERE u.own_client_id IS NULL AND (u.email LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ?)",
        ['%jane@example.com%', '%jane@example.com%'],
    )->andReturn([12]);

    expect($repository->getSearchQueryBuilder(['search' => 'jane@example.com']))->toBe($queryBuilder);
});

test('uses exact id matching for a numeric smart search', function (): void {
    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('andWhere')->once()->with('(c.id = :search_id OR c.aid = :search_id)')->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('setParameter')->once()->with('search_id', '42')->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('orderBy')->once()->andReturn($queryBuilder);

    $repository = Mockery::mock(ClientRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->once()->andReturn($queryBuilder);

    expect($repository->getSearchQueryBuilder(['search' => '42']))->toBe($queryBuilder);
});

test('a numeric smart search also matches the client found by Support PIN', function (): void {
    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('andWhere')->once()->with('(c.id = :search_id OR c.aid = :search_id OR c.id = :pin_client_id)')->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('setParameter')->once()->with('search_id', '12345678')->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('setParameter')->once()->with('pin_client_id', 7)->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('orderBy')->once()->andReturn($queryBuilder);

    $repository = Mockery::mock(ClientRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->once()->andReturn($queryBuilder);

    expect($repository->getSearchQueryBuilder(['search' => '12345678'], 7))->toBe($queryBuilder);
});

test('builds filtered client name pairs from entities', function (): void {
    $query = Mockery::mock(Doctrine\ORM\Query::class);
    $query->shouldReceive('getResult')->once()->andReturn([
        createEntity(Client::class, ['id' => 7, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'company' => 'Analytical Engines']),
        createEntity(Client::class, ['id' => 9, 'first_name' => 'Grace', 'last_name' => 'Hopper']),
    ]);

    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('setMaxResults')->once()->with(30)->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('getQuery')->once()->andReturn($query);

    $repository = Mockery::mock(ClientRepository::class)->makePartial();
    $repository->shouldReceive('getSearchQueryBuilder')->once()->with(['search' => 'Ada'])->andReturn($queryBuilder);

    expect($repository->getIdNamePairs(['search' => 'Ada']))->toBe([
        7 => 'Ada Lovelace (Analytical Engines)',
        9 => 'Grace Hopper',
    ]);
});

test('loads list balances and group titles in one batch', function (): void {
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllAssociative')
        ->once()
        ->with(
            Mockery::pattern('/FROM client c/'),
            ['ids' => [7, 9]],
            ['ids' => ArrayParameterType::INTEGER],
        )
        ->andReturn([
            ['id' => '7', 'balance' => '12.50'],
            ['id' => '9', 'balance' => '0.00'],
        ]);
    // ClientFence: all the client's groups (Client/Groups.php).
    $connection->shouldReceive('fetchAllAssociative')
        ->once()
        ->with(
            Mockery::pattern('/FROM client_group_members m/'),
            ['ids' => [7, 9]],
            ['ids' => ArrayParameterType::INTEGER],
        )
        ->andReturn([
            ['client_id' => '7', 'title' => 'Charity'],
            ['client_id' => '7', 'title' => 'VIP'],
        ]);

    $entityManager = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $entityManager->shouldReceive('getConnection')->twice()->andReturn($connection);
    $metadata = Mockery::mock(Doctrine\ORM\Mapping\ClassMetadata::class);
    $metadata->name = Client::class;
    $repository = new ClientRepository($entityManager, $metadata);

    expect($repository->getListContext([7, 9]))->toBe([
        7 => ['balance' => 12.5, 'group' => 'Charity, VIP'],
        9 => ['balance' => 0.0, 'group' => null],
    ]);
});
