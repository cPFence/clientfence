<?php

declare(strict_types=1);

/**
 * ClientFence (CF-579): a reply from a ticket page (staff, client or guest) is held when a message came in after the
 * newest one the page showed (last_message_id), unless post_anyway is set; callers without last_message_id are unchanged.
 */

use ClientFence\InformationException;
use ClientFence\Mod\Support\Entity\SupportTicket;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;

/**
 * A Support service on ticket 7 with messages 1 (client), 2 (staff) and 3 (client), and message 4 on ticket 8;
 * the real hold check runs, $replies counts saved replies.
 */
function ticketReplyHoldService(int &$replies): Mockery\MockInterface
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE support_ticket_message (id INTEGER PRIMARY KEY, support_ticket_id INTEGER, admin_id INTEGER)');
    foreach ([[1, 7, null], [2, 7, 1], [3, 7, null], [4, 8, 1]] as [$id, $ticketId, $adminId]) {
        $db->insert('support_ticket_message', ['id' => $id, 'support_ticket_id' => $ticketId, 'admin_id' => $adminId]);
    }
    $di = container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;

    $ticket = new SupportTicket();
    Tests\Helpers\setEntityId($ticket, 7);
    $tickets = Mockery::mock(ClientFence\Mod\Support\Repository\SupportTicketRepository::class);
    $tickets->shouldReceive('findOneByClient')->andReturn($ticket);
    $service = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    // Only the database: setDi() would also want every Support repository.
    (fn () => $this->di = $di)->call($service);
    $service->shouldReceive('getTicketById')->andReturn($ticket);
    $service->shouldReceive('findOneByHash')->andReturn($ticket);
    $service->shouldReceive('getSupportTicketRepository')->andReturn($tickets);
    $service->shouldReceive('canBeReopened')->andReturn(true);
    $service->shouldReceive('ticketReply')->andReturnUsing(function () use (&$replies): int {
        ++$replies;

        return 10;
    });

    return $service;
}

/** The staff, client or guest API on that service. */
function ticketReplyHoldApi(string $role, Mockery\MockInterface $service): ClientFence\Api\AbstractApi
{
    $api = match ($role) {
        'admin' => new ClientFence\Mod\Support\Api\Admin(),
        'client' => new ClientFence\Mod\Support\Api\Client(),
        'guest' => new ClientFence\Mod\Support\Api\Guest(),
    };
    $api->setDi($service->getDi());
    $api->setService($service);
    if ($role === 'admin') {
        $api->setIdentity(new Model_Admin());
    } elseif ($role === 'client') {
        $client = new Model_Client();
        $client->loadBean(new Tests\Helpers\DummyBean());
        $client->id = 5;
        $api->setIdentity($client);
    }

    return $api;
}

/** The message a held reply shows, or 'saved'. */
function ticketReplyHoldTry(ClientFence\Api\AbstractApi $api, array $data): string
{
    try {
        $api->ticket_reply(['id' => 7, 'hash' => 'abc', 'content' => 'Hi'] + $data);

        return 'saved';
    } catch (InformationException $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
}

test('staff: a newer client message holds the reply with code 409; a newer staff message gives the neutral text', function (): void {
    $replies = 0;
    $service = ticketReplyHoldService($replies);
    $api = ticketReplyHoldApi('admin', $service);

    expect(ticketReplyHoldTry($api, ['last_message_id' => 2]))->toBe('409 The client replied while you were writing.');
    $service->getDi()['em']->getConnection()->insert('support_ticket_message', ['id' => 5, 'support_ticket_id' => 7, 'admin_id' => 2]);
    expect(ticketReplyHoldTry($api, ['last_message_id' => 3]))->toBe('409 This ticket got a new reply while you were writing.')
        ->and($replies)->toBe(0);
});

test('client and guest: a newer staff message reads "Our team replied", a newer client message the neutral text', function (string $role): void {
    $replies = 0;
    $service = ticketReplyHoldService($replies);
    $api = ticketReplyHoldApi($role, $service);

    expect(ticketReplyHoldTry($api, ['last_message_id' => 2]))->toBe('409 This ticket got a new reply while you were writing.')
        ->and(ticketReplyHoldTry($api, ['last_message_id' => 1]))->toBe('409 This ticket got a new reply while you were writing.');
    $service->getDi()['em']->getConnection()->insert('support_ticket_message', ['id' => 5, 'support_ticket_id' => 7, 'admin_id' => 2]);
    expect(ticketReplyHoldTry($api, ['last_message_id' => 3]))->toBe('409 Our team replied while you were writing.')
        ->and($replies)->toBe(0);
})->with(['client', 'guest']);

test('the reply is saved when nothing is newer, with post_anyway, or without last_message_id', function (string $role): void {
    $replies = 0;
    $api = ticketReplyHoldApi($role, ticketReplyHoldService($replies));

    // Message 4 is newer but on another ticket.
    expect(ticketReplyHoldTry($api, ['last_message_id' => 3]))->toBe('saved')
        ->and(ticketReplyHoldTry($api, ['last_message_id' => 2, 'post_anyway' => '1']))->toBe('saved')
        ->and(ticketReplyHoldTry($api, []))->toBe('saved')
        ->and($replies)->toBe(3);
})->with(['admin', 'client', 'guest']);
