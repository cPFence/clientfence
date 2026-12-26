<?php

declare(strict_types=1);

use ClientFence\Database;
use ClientFence\InformationException;
use ClientFence\Mod\Client\Users;
use ClientFence\Mod\Support\Api\Admin;
use ClientFence\Mod\Support\Api\Guest;
use ClientFence\Mod\Support\Entity\Helpdesk;
use ClientFence\Mod\Support\Entity\SupportTicket;
use ClientFence\Mod\Support\Entity\SupportTicketMessage;
use ClientFence\Mod\Support\Service;
use ClientFence\Mod\Support\TicketBulk;
use ClientFence\Mod\Support\TicketCc;
use ClientFence\Mod\Support\TicketFeedback;
use ClientFence\Mod\Support\TicketFiles;
use ClientFence\Mod\Support\TicketMerge;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Tests\Helpers\TestLogger;

use function Tests\Helpers\container;

beforeEach(function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $config = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/../../Entity'], true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('ClientFence\\Tests\\DoctrineProxies');
    $em = new EntityManager($db, $config);
    (new SchemaTool($em))->createSchema(array_map($em->getClassMetadata(...), [Helpdesk::class, SupportTicket::class, SupportTicketMessage::class]));
    foreach ([
        'ALTER TABLE support_ticket ADD COLUMN site TEXT',
        'CREATE TABLE support_ticket_secret (ticket_id INTEGER)',
        'CREATE TABLE support_ticket_secret_event (ticket_id INTEGER)',
        'CREATE TABLE support_ticket_author (message_id INTEGER PRIMARY KEY, ticket_id INTEGER, client_id INTEGER, user_id INTEGER, name TEXT, created_at TEXT)',
        'CREATE TABLE support_ticket_file (id INTEGER PRIMARY KEY, ticket_id INTEGER, message_id INTEGER, client_id INTEGER, token TEXT, removed_at TEXT, name TEXT, mime TEXT)',
        'CREATE TABLE support_ticket_cc (ticket_id INTEGER, email TEXT, created_at TEXT, PRIMARY KEY (ticket_id, email))',
        'CREATE TABLE ' . TicketFeedback::REQUESTS . ' (ticket_id INTEGER PRIMARY KEY, token TEXT, answered_at TEXT)',
        'CREATE TABLE ' . TicketMerge::TABLE . ' (ticket_id INTEGER PRIMARY KEY, merged_into INTEGER, access_hash TEXT)',
        'CREATE TABLE admin (email TEXT)',
        'CREATE TABLE support_helpdesk_mail (username TEXT)',
        'CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, first_name TEXT, last_name TEXT, site TEXT)',
        'CREATE TABLE client_user (id INTEGER PRIMARY KEY, own_client_id INTEGER, email TEXT NOT NULL)',
        'CREATE TABLE client_user_account (user_id INTEGER, client_id INTEGER)',
        'CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER)',
    ] as $sql) {
        $db->executeStatement($sql);
    }
    $db->insert('client', ['id' => 5, 'email' => 'old@example.test', 'first_name' => 'Old', 'last_name' => 'Owner']);
    $db->insert('client', ['id' => 6, 'email' => 'new@example.test']);
    $db->insert('client_order', ['id' => 3, 'client_id' => 5]);
    $db->insert('support_ticket', [
        'id' => 10, 'client_id' => 5, 'rel_type' => 'order', 'rel_id' => 3,
        'rel_task' => 'cancel', 'rel_status' => 'pending', 'updated_at' => '2026-10-01 10:00:00',
    ]);
    $db->insert('support_ticket', ['id' => 20, 'client_id' => null]);

    $clients = Mockery::mock(Database::class)->makePartial();
    $clients->allows('load')->with('Client', 5)->andReturn(new Model_Client());
    $clients->allows('load')->with('Client', 6)->andReturn(new Model_Client());
    $clients->allows('load')->with('Client', 99)->andReturnNull();
    $di = container();
    $di['em'] = $em;
    $di['dbal'] = $db;
    $di['db'] = $clients;
    $di['logger'] = new TestLogger();
    $di['request_cache'] = new ArrayObject(['site.providers' => []]);
    $identity = new Model_Admin();
    $di['mod_service']('Staff')->expects('checkPermissionsAndThrowException')->with('support', 'manage_tickets', null, $identity);
    $di['mod_service']('Staff')->allows('checkPermissionsAndThrowException')->with('client', 'view', null, $identity);
    $api = new Admin();
    $api->setDi($di);
    $api->setIdentity($identity);

    $this->api = $api;
    $this->db = $db;
});

test('moving a ticket updates ownership only when its files can move', function (bool $blocked): void {
    $db = $this->db;
    $db->insert('support_ticket_message', ['id' => 100, 'support_ticket_id' => 10, 'client_id' => 5]);
    $db->insert('support_ticket_message', ['id' => 101, 'support_ticket_id' => 10, 'admin_id' => 2]);
    $db->insert('support_ticket_author', ['message_id' => 100, 'ticket_id' => 10, 'client_id' => 5, 'user_id' => 8]);
    $db->insert('support_ticket_secret', ['ticket_id' => 10]);
    $db->insert('support_ticket_secret_event', ['ticket_id' => 10]);
    $token = str_repeat('a', 32);
    $db->insert('support_ticket_file', ['id' => 1, 'ticket_id' => 10, 'message_id' => 101, 'client_id' => 5, 'token' => $token, 'name' => 'example.txt', 'mime' => 'text/plain']);
    $db->insert('support_ticket_file', ['id' => 2, 'ticket_id' => 10, 'message_id' => 100, 'client_id' => 5, 'token' => str_repeat('b', 32), 'removed_at' => '2026-10-01 11:00:00']);

    $di = $this->api->getDi();
    $dir = sys_get_temp_dir() . '/ticket-move-' . bin2hex(random_bytes(8));
    $previous = getenv('CLIENTFENCE_TICKET_FILES_DIR');
    putenv('CLIENTFENCE_TICKET_FILES_DIR=' . $dir);
    try {
        $oldPath = TicketFiles::path(5, $token);
        $di['filesystem']->dumpFile($oldPath, 'Attachment contents');
        if ($blocked) {
            $di['filesystem']->dumpFile($dir . '/6', 'Cannot create the destination directory');
            expect(fn () => $this->api->ticket_client_set(['id' => 10, 'client_id' => 6]))
                ->toThrow(InformationException::class, 'Ticket attachments could not be moved.');
            expect($db->fetchNumeric('SELECT client_id, rel_id FROM support_ticket WHERE id = 10'))->toBe([5, 3])
                ->and($db->fetchOne('SELECT client_id FROM support_ticket_message WHERE id = 100'))->toBe(5)
                ->and($db->fetchOne('SELECT client_id FROM support_ticket_author'))->toBe(5)
                ->and($db->fetchFirstColumn('SELECT client_id FROM support_ticket_file ORDER BY id'))->toBe([5, 5])
                ->and($di['filesystem']->exists($oldPath))->toBeTrue()
                ->and($di['logger']->calls)->toBe([]);

            return;
        }

        expect($this->api->ticket_client_set(['id' => 10, 'client_id' => 6]))->toBeTrue();

        $ticket = $db->fetchAssociative('SELECT * FROM support_ticket WHERE id = 10');
        expect($ticket)->toMatchArray(['client_id' => 6, 'rel_type' => null, 'rel_id' => null, 'rel_task' => null, 'rel_status' => null])
            ->and($db->fetchOne('SELECT COUNT(*) FROM support_ticket_secret'))->toBe(0)
            ->and($db->fetchOne('SELECT COUNT(*) FROM support_ticket_secret_event'))->toBe(0)
            ->and($ticket['updated_at'])->not->toBe('2026-10-01 10:00:00')
            ->and($db->fetchAllNumeric('SELECT client_id, admin_id FROM support_ticket_message ORDER BY id'))->toBe([[5, null], [null, 2]])
            ->and($db->fetchNumeric('SELECT client_id, user_id FROM support_ticket_author'))->toBe([6, 8])
            ->and($db->fetchFirstColumn('SELECT client_id FROM support_ticket_file ORDER BY id'))->toBe([6, 6])
            ->and($di['filesystem']->exists($oldPath))->toBeFalse()
            ->and($di['logger']->calls)->toBe([['method' => 'info', 'params' => ['Moved ticket #%s from client #%s to client #%s', 10, 5, 6]]]);
        $file = TicketFiles::find($di, $token);
        expect((int) $file['client_id'])->toBe(6)
            ->and(TicketFiles::response($file)->getContent())->toBe('Attachment contents');
    } finally {
        putenv($previous === false ? 'CLIENTFENCE_TICKET_FILES_DIR' : 'CLIENTFENCE_TICKET_FILES_DIR=' . $previous);
        $di['filesystem']->remove($dir);
    }
})->with(['files can move' => [false], 'destination is blocked' => [true]]);

test('moving a ticket refuses invalid ownership changes', function (int $id, int $clientId, string $message): void {
    expect(fn () => $this->api->ticket_client_set(['id' => $id, 'client_id' => $clientId]))->toThrow(InformationException::class, $message);
    expect($this->db->fetchFirstColumn('SELECT client_id FROM support_ticket ORDER BY id'))->toBe([5, null]);
})->with([
    'unknown client' => [10, 99, 'Client not found.'],
    'same client' => [10, 5, 'The ticket already belongs to this client.'],
]);

test('moving a guest ticket transfers its replies and attachment and keeps the guest on CC', function (?int $guestClientId): void {
    $db = $this->db;
    $di = $this->api->getDi();
    $hash = str_repeat('a', 48);
    $db->update('support_ticket', ['client_id' => $guestClientId, 'access_hash' => $hash, 'author_name' => 'Guest Name', 'author_email' => 'Guest@Example.Test'], ['id' => 20]);
    $db->insert(TicketMerge::TABLE, ['ticket_id' => 21, 'merged_into' => 20, 'access_hash' => str_repeat('b', 48)]);
    $db->insert('support_ticket_message', ['id' => 200, 'support_ticket_id' => 20, 'client_id' => null]);
    $db->insert('support_ticket_message', ['id' => 201, 'support_ticket_id' => 20, 'client_id' => 0]);
    $db->insert('support_ticket_message', ['id' => 202, 'support_ticket_id' => 20, 'admin_id' => 2]);
    $token = str_repeat('c', 32);
    $db->insert('support_ticket_file', ['id' => 1, 'ticket_id' => 20, 'message_id' => 200, 'client_id' => 0, 'token' => $token, 'name' => 'guest.txt', 'mime' => 'text/plain']);
    $service = new Service();
    $service->setDi($di);
    $guest = new Guest();
    $guest->setService($service);
    if ($guestClientId === null) {
        expect($service->findOneByHash($hash)->getId())->toBe(20);
    }

    $dir = sys_get_temp_dir() . '/ticket-move-' . bin2hex(random_bytes(8));
    $previous = getenv('CLIENTFENCE_TICKET_FILES_DIR');
    putenv('CLIENTFENCE_TICKET_FILES_DIR=' . $dir);
    try {
        $oldPath = TicketFiles::path(0, $token);
        $di['filesystem']->dumpFile($oldPath, 'Guest attachment');

        expect($this->api->ticket_client_set(['id' => 20, 'client_id' => 6]))->toBeTrue();

        expect($db->fetchNumeric('SELECT client_id, access_hash, author_name, author_email FROM support_ticket WHERE id = 20'))
            ->toBe([6, null, 'Guest Name', 'Guest@Example.Test'])
            ->and($db->fetchNumeric('SELECT merged_into, access_hash FROM ' . TicketMerge::TABLE . ' WHERE ticket_id = 21'))->toBe([20, null])
            ->and($db->fetchAllNumeric('SELECT client_id, admin_id FROM support_ticket_message ORDER BY id'))->toBe([[null, null], [0, null], [null, 2]])
            ->and(TicketCc::list($di, 20))->toBe(['guest@example.test'])
            ->and($di['filesystem']->exists($oldPath))->toBeFalse();
        $file = TicketFiles::find($di, $token);
        expect((int) $file['client_id'])->toBe(6)
            ->and(TicketFiles::response($file)->getContent())->toBe('Guest attachment');
        expect(fn () => $guest->ticket_get(['hash' => $hash]))->toThrow(ClientFence\Exception::class, 'Guest ticket not found');
    } finally {
        putenv($previous === false ? 'CLIENTFENCE_TICKET_FILES_DIR' : 'CLIENTFENCE_TICKET_FILES_DIR=' . $previous);
        $di['filesystem']->remove($dir);
    }
})->with(['null client' => [null], 'zero client' => [0]]);

test('staff and the new client see the original message author after a ticket move', function (int $ticketId, ?int $clientId, string $name, string $role): void {
    $di = $this->api->getDi();
    $this->db->update('support_ticket', ['author_name' => 'Guest Name'], ['id' => 20]);
    $this->db->insert('support_ticket_message', ['id' => 100, 'support_ticket_id' => $ticketId, 'client_id' => $clientId]);

    expect($this->api->ticket_client_set(['id' => $ticketId, 'client_id' => 6]))->toBeTrue();
    $this->db->insert('client_user', ['id' => 9, 'email' => 'later@example.test']);
    $this->db->insert('support_ticket_message', ['id' => 101, 'support_ticket_id' => $ticketId, 'client_id' => 6]);
    $this->db->insert('support_ticket_author', ['message_id' => 101, 'ticket_id' => $ticketId, 'client_id' => 6, 'user_id' => 9, 'name' => 'Later Author']);

    $service = new Service();
    $service->setDi($di);
    $message = $service->getTicketMessageById(100);
    $staff = ['id' => $ticketId, 'messages' => [$service->messageToApiArray($message, true, $this->api->getIdentity())]];
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 6;
    $view = ['id' => $ticketId, 'client' => ['id' => 6], 'messages' => [$service->messageToApiArray($message, true, $client)]];

    expect(Users::filterAdminResult($di, 'support', 'ticket_get', $staff)['messages'][0]['author'])
        ->toMatchArray(['name' => $name, 'role' => $role])
        ->and(Users::filterResult($di, $client, 'support', 'ticket_get', $view)['messages'][0]['author'])
        ->toBe(['name' => $name, 'role' => ''])
        ->and(TicketBulk::senders($di, [$ticketId]))->toBe(['new@example.test']);
})->with([
    'client without a proxy link' => [10, 5, 'Old Owner', 'client'],
    'guest' => [20, null, 'Guest Name', 'guest'],
]);

test('a guest ticket moves to the client who has the guest address, without a CC', function (): void {
    $this->db->update('support_ticket', ['author_email' => 'New@Example.Test'], ['id' => 20]);

    expect($this->api->ticket_client_set(['id' => 20, 'client_id' => 6]))->toBeTrue()
        ->and($this->db->fetchOne('SELECT client_id FROM support_ticket WHERE id = 20'))->toBe(6)
        ->and(TicketCc::list($this->api->getDi(), 20))->toBe([]);
});

test('moving a ticket records the old owner as the linked user without replacing existing authors', function (): void {
    $db = $this->db;
    $db->insert('client_user', ['id' => 9, 'own_client_id' => 5, 'email' => 'owner-5@clientfence.invalid']);
    $db->insert('client_user_account', ['user_id' => 9, 'client_id' => 6]);
    $db->insert('support_ticket_message', ['id' => 100, 'support_ticket_id' => 10, 'client_id' => 5]);
    $db->insert('support_ticket_message', ['id' => 101, 'support_ticket_id' => 10, 'client_id' => 5]);
    $db->insert('support_ticket_author', ['message_id' => 101, 'ticket_id' => 10, 'client_id' => 5, 'user_id' => 8, 'name' => 'Existing Author']);

    expect($this->api->ticket_client_set(['id' => 10, 'client_id' => 6]))->toBeTrue()
        ->and($db->fetchAllNumeric('SELECT message_id, ticket_id, client_id, user_id, name FROM support_ticket_author ORDER BY message_id'))
        ->toBe([[100, 10, 6, 9, 'Old Owner'], [101, 10, 6, 8, 'Existing Author']]);
});

test('moving a ticket refuses a client on a different site', function (): void {
    $db = $this->db;
    $cache = $this->api->getDi()['request_cache'];
    $cache['site.providers'] = ['multibrand'];
    $cache['site.apart.'] = false;
    $db->update('support_ticket', ['site' => 'multibrand/one'], ['id' => 10]);
    $db->executeStatement('UPDATE client SET site = ?', ['multibrand/two']);

    expect(fn () => $this->api->ticket_client_set(['id' => 10, 'client_id' => 6]))
        ->toThrow(InformationException::class, 'The client is on a different site.');
    expect($db->fetchNumeric('SELECT client_id, site FROM support_ticket WHERE id = 10'))->toBe([5, 'multibrand/one']);
});

test('moving a ticket deletes its feedback link only when unanswered', function (?string $answeredAt): void {
    $db = $this->db;
    $token = str_repeat('d', 64);
    $db->insert(TicketFeedback::REQUESTS, ['ticket_id' => 10, 'token' => $token, 'answered_at' => $answeredAt]);

    expect($this->api->ticket_client_set(['id' => 10, 'client_id' => 6]))->toBeTrue()
        ->and($db->fetchFirstColumn('SELECT token FROM ' . TicketFeedback::REQUESTS))->toBe($answeredAt === null ? [] : [$token]);
    if ($answeredAt === null) {
        expect(fn () => TicketFeedback::page($this->api->getDi(), $token))
            ->toThrow(InformationException::class, 'This feedback link is not valid.');
    }
})->with(['unanswered' => [null], 'answered' => ['2026-10-01 11:00:00']]);

test('moving a ticket tries to restore every file after a reverse rename fails', function (): void {
    $filesystem = Mockery::mock(Filesystem::class);
    $this->api->getDi()['filesystem'] = $filesystem;
    $a = str_repeat('a', 32);
    $b = str_repeat('b', 32);
    $c = str_repeat('c', 32);
    foreach ([$a, $b, $c] as $index => $token) {
        $this->db->insert('support_ticket_file', ['id' => $index + 1, 'ticket_id' => 10, 'client_id' => 5, 'token' => $token]);
    }
    $filesystem->allows('mkdir');
    $filesystem->expects('rename')->with(TicketFiles::path(5, $a), TicketFiles::path(6, $a))->ordered();
    $filesystem->expects('rename')->with(TicketFiles::path(5, $b), TicketFiles::path(6, $b))->ordered();
    $filesystem->expects('rename')->with(TicketFiles::path(5, $c), TicketFiles::path(6, $c))->ordered()->andThrow(new RuntimeException('Move failed.'));
    $filesystem->expects('rename')->with(TicketFiles::path(6, $a), TicketFiles::path(5, $a))->ordered()->andThrow(new IOException('Restore failed.'));
    $filesystem->expects('rename')->with(TicketFiles::path(6, $b), TicketFiles::path(5, $b))->ordered();

    expect(fn () => $this->api->ticket_client_set(['id' => 10, 'client_id' => 6]))->toThrow(RuntimeException::class, 'Move failed.');
    expect($this->db->fetchOne('SELECT client_id FROM support_ticket WHERE id = 10'))->toBe(5);
});
