<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Support\Entity\Helpdesk;
use ClientFence\Mod\Support\Repository\HelpdeskRepository;

use function Tests\Helpers\container;

test('ticket get list', function (): void {
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $simpleResultArr = [
        'list' => [
            ['id' => 1],
        ],
    ];
    $paginatorMock = Mockery::mock(ClientFence\Pagination::class)->makePartial();
    $paginatorMock
    ->shouldReceive('paginateMappedQuery')
    ->atLeast()->once()
    ->andReturn($simpleResultArr);

    $serviceMock = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();

    $repo = Mockery::mock(ClientFence\Mod\Support\Repository\SupportTicketRepository::class);
    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $repo->shouldReceive('getSearchQueryBuilder')->andReturn($qb);

    $serviceMock->shouldReceive('getSupportTicketRepository')->andReturn($repo);

    $di = container();
    $di['pager'] = $paginatorMock;
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();

    $clientApi->setDi($di);

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;

    $clientApi->setService($serviceMock);
    $clientApi->setIdentity($client);

    $data = [];
    $result = $clientApi->ticket_get_list($data);

    expect($result)->toBeArray();
});

test('ticket get', function (): void {
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $ticket = new ClientFence\Mod\Support\Entity\SupportTicket();
    \Tests\Helpers\setEntityId($ticket, 1);

    $serviceMock = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $serviceMock->shouldReceive('findOneByClient')->atLeast()->once()
        ->andReturn($ticket);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $clientApi->setDi($di);

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;

    $clientApi->setService($serviceMock);
    $clientApi->setIdentity($client);

    $data = [
        'id' => 1,
    ];
    $result = $clientApi->ticket_get($data);

    expect($result)->toBeArray();
});

test('helpdesk get pairs', function (): void {
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $repoMock = Mockery::mock(HelpdeskRepository::class);
    $repoMock->shouldReceive('getPairs')->atLeast()->once()
        ->andReturn([0 => 'General']);

    $serviceMock = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $serviceMock->shouldReceive('getHelpdeskRepository')->atLeast()->once()
        ->andReturn($repoMock);

    $clientApi->setService($serviceMock);

    $result = $clientApi->helpdesk_get_pairs();

    expect($result)->toBeArray();
});

test('ticket create', function (): void {
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $serviceMock = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $repoMock = Mockery::mock(HelpdeskRepository::class);
    $repoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(new Helpdesk());
    $serviceMock->shouldReceive('getHelpdeskRepository')->atLeast()->once()
        ->andReturn($repoMock);
    $serviceMock->shouldReceive('ticketCreateForClient')->atLeast()->once()
        ->andReturn(1);
    $limiter = Mockery::mock(ClientFence\Security\RateLimiter::class);
    $limiter->shouldReceive('consumeOrThrow')->once()->with('client_ticket_create', 'client:1');

    $di = container();
    $di['rate_limiter'] = $limiter;
    $clientApi->setDi($di);

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;

    $clientApi->setService($serviceMock);
    $clientApi->setIdentity($client);

    $data = [
        'content' => 'Content',
        'subject' => 'Subject',
        'support_helpdesk_id' => 1,
    ];
    $result = $clientApi->ticket_create($data);

    expect($result)->toBeInt();
});

test('ticket reply', function (): void {
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $serviceMock = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $serviceMock->shouldReceive('canBeReopened')->atLeast()->once()
        ->andReturn(true);
    $serviceMock->shouldReceive('ticketReply')->atLeast()->once()
        ->andReturn(1);

    $ticket = new ClientFence\Mod\Support\Entity\SupportTicket();
    Tests\Helpers\setEntityId($ticket, 1);
    $ticketRepoMock = Mockery::mock(ClientFence\Mod\Support\Repository\SupportTicketRepository::class);
    $ticketRepoMock->shouldReceive('findOneByClient')->atLeast()->once()
        ->andReturn($ticket);
    $serviceMock->shouldReceive('getSupportTicketRepository')->atLeast()->once()
        ->andReturn($ticketRepoMock);

    $di = container();
    $clientApi->setDi($di);

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;

    $clientApi->setService($serviceMock);
    $clientApi->setIdentity($client);

    $data = [
        'content' => 'Content',
        'id' => 1,
    ];
    $result = $clientApi->ticket_reply($data);

    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('a client reply counts for the account; one refused for its length costs nothing', function (): void {
    $ticket = new ClientFence\Mod\Support\Entity\SupportTicket();
    Tests\Helpers\setEntityId($ticket, 1);
    $tickets = Mockery::mock(ClientFence\Mod\Support\Repository\SupportTicketRepository::class);
    $tickets->shouldReceive('findOneByClient')->andReturn($ticket);
    $service = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $service->shouldReceive('getSupportTicketRepository')->andReturn($tickets);
    $service->shouldReceive('canBeReopened')->andReturn(true);
    $service->shouldReceive('ticketReply')->once()->andReturn(1);
    $limiter = Mockery::mock(ClientFence\Security\RateLimiter::class);
    $limiter->shouldReceive('consumeOrThrow')->once()->with('client_ticket_reply', 'client:5');
    $di = container();
    $di['rate_limiter'] = $limiter;
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 5;
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $clientApi->setDi($di);
    $clientApi->setService($service);
    $clientApi->setIdentity($client);

    expect(fn (): bool => $clientApi->ticket_reply(['id' => 1, 'content' => str_repeat('x', 100001)]))
        ->toThrow(ClientFence\InformationException::class, 'The message is too long')
        ->and($clientApi->ticket_reply(['id' => 1, 'content' => str_repeat('x', 100000)]))->toBeTrue();
});

test('ticket reply can not be reopened exception', function (): void {
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $serviceMock = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $serviceMock->shouldReceive('canBeReopened')->atLeast()->once()
        ->andReturn(false);
    $serviceMock->shouldReceive('ticketReply')
        ->andReturn(1);

    $ticket = new ClientFence\Mod\Support\Entity\SupportTicket();
    Tests\Helpers\setEntityId($ticket, 1);
    $ticketRepoMock = Mockery::mock(ClientFence\Mod\Support\Repository\SupportTicketRepository::class);
    $ticketRepoMock->shouldReceive('findOneByClient')->atLeast()->once()
        ->andReturn($ticket);
    $serviceMock->shouldReceive('getSupportTicketRepository')->atLeast()->once()
        ->andReturn($ticketRepoMock);

    $di = container();
    $clientApi->setDi($di);

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;

    $clientApi->setService($serviceMock);
    $clientApi->setIdentity($client);

    $data = [
        'content' => 'Content',
        'id' => 1,
    ];
    expect(fn (): bool => $clientApi->ticket_reply($data))->toThrow(ClientFence\Exception::class);
});

test('ticket close', function (): void {
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $serviceMock = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $serviceMock->shouldReceive('findOneByClient')->atLeast()->once()
        ->andReturn(new ClientFence\Mod\Support\Entity\SupportTicket());
    $serviceMock->shouldReceive('closeTicket')->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $clientApi->setDi($di);

    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;

    $clientApi->setService($serviceMock);
    $clientApi->setIdentity($client);

    $data = [
        'content' => 'Content',
        'id' => 1,
    ];
    $result = $clientApi->ticket_close($data);

    expect($result)->toBeTrue();
});

// ClientFence: the EU withdrawal function (Support settings), the client call.
function supportWithdrawalClient(): Model_Client
{
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 1;
    $client->first_name = 'Jane';
    $client->last_name = 'Doe';
    $client->email = 'jane@example.com';

    return $client;
}

test('withdrawal submit is refused while the withdrawal function is off', function (): void {
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $service = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $service->shouldReceive('withdrawalEnabled')->andReturn(false);
    $service->shouldNotReceive('ticketCreateForClient');
    $clientApi->setService($service);
    $clientApi->setIdentity(supportWithdrawalClient());

    expect(fn (): int => $clientApi->withdrawal_submit(['order_id' => 7]))
        ->toThrow(ClientFence\InformationException::class, 'Page not found');
});

test('withdrawal submit needs the service', function (): void {
    expect(fn () => (new ClientFence\Api\Dispatcher())->validateRequiredParams(new ClientFence\Mod\Support\Api\Client(), 'withdrawal_submit', ['message' => 'Hi']))
        ->toThrow(ClientFence\InformationException::class, 'Please choose the service');
});

test('withdrawal submit refuses an order of another client', function (): void {
    $client = supportWithdrawalClient();
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('findForClientById')->once()->with($client, 7)->andReturn(null);
    $di = container();
    $di['mod_service'] = $di->protect(fn (): ClientFence\Mod\Order\Service => $orderService);
    $service = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $service->shouldReceive('withdrawalEnabled')->andReturn(true);
    $service->shouldNotReceive('ticketCreateForClient');
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $clientApi->setDi($di);
    $clientApi->setService($service);
    $clientApi->setIdentity($client);

    expect(fn (): int => $clientApi->withdrawal_submit(['order_id' => 7]))
        ->toThrow(ClientFence\InformationException::class, 'Order not found');
});

test('withdrawal submit opens a client ticket about the order, also while tickets are off', function (): void {
    $client = supportWithdrawalClient();
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 7;
    $order->title = 'Web Hosting';
    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('findForClientById')->once()->with($client, 7)->andReturn($order);
    $di = container();
    $limiter = Mockery::mock(ClientFence\Security\RateLimiter::class);
    $limiter->shouldReceive('consumeOrThrow')->once()->with('client_ticket_create', Mockery::any());
    $di['rate_limiter'] = $limiter;
    $di['mod_service'] = $di->protect(fn (): ClientFence\Mod\Order\Service => $orderService);
    $helpdesk = new Helpdesk();
    $repo = Mockery::mock(HelpdeskRepository::class);
    $repo->shouldReceive('getDefault')->once()->andReturn($helpdesk);
    $service = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $service->shouldReceive('withdrawalEnabled')->andReturn(true);
    $service->shouldReceive('getHelpdeskRepository')->andReturn($repo);
    $service->shouldReceive('ticketCreateForClient')->once()->with($client, $helpdesk, Mockery::on(fn (array $data): bool => $data['subject'] === 'Withdrawal from contract: Web Hosting #7'
        && $data['rel_type'] === 'order' && $data['rel_id'] === 7
        && str_contains($data['content'], 'I hereby withdraw from my contract for the following service.')
        && str_contains($data['content'], 'Name: Jane Doe') && str_contains($data['content'], 'Email: jane@example.com')
        && str_contains($data['content'], 'Service: Web Hosting #7') && str_contains($data['content'], 'Submitted on ')
        && !str_contains($data['content'], 'Message:')), true)->andReturn(5);
    $clientApi = apiEndpoint(new ClientFence\Mod\Support\Api\Client());
    $clientApi->setDi($di);
    $clientApi->setService($service);
    $clientApi->setIdentity($client);

    expect($clientApi->withdrawal_submit(['order_id' => 7]))->toBe(5);
});

test('a client withdrawal emails the acknowledgement to the client, whatever the help desk sends', function (): void {
    $client = supportWithdrawalClient();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->andReturnUsing(fn (string $class): object => Mockery::mock(str_replace('\\Entity\\', '\\Repository\\', $class) . 'Repository'));
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $work) => $work());
    $em->shouldReceive('persist')->once()->andReturnUsing(fn (object $ticket) => Tests\Helpers\setEntityId($ticket, 9));
    $em->shouldReceive('flush')->once();
    $sent = [];
    $email = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->once()->andReturnUsing(function (array $data) use (&$sent): bool {
        $sent = $data;

        return true;
    });
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): ClientFence\Mod\Email\Service => $email);
    // The service logs printf-style, as ClientFence\Monolog takes it.
    $di['logger'] = new class {
        public function __call(string $name, array $args): void
        {
        }
    };
    $di['mod'] = $di->protect(fn (): object => new class {
        public function getConfig(): array
        {
            return ['wait_hours' => 24];
        }
    });
    $service = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $service->shouldReceive('ticketsEnabled')->andReturn(true);
    $service->shouldReceive('messageCreateForTicket')->once()->andReturn(1);
    $service->shouldNotReceive('canClientSubmitNewTicket');
    $service->setDi($di);
    $content = "I hereby withdraw from my contract for the following service.\n\nSubmitted on 2026-12-11 10:00:00 UTC";

    expect($service->ticketCreateForClient($client, new Helpdesk(), ['subject' => 'Withdrawal from contract: Web Hosting #7', 'content' => $content], true))->toBe(9)
        ->and($sent['code'])->toBe('mod_support_withdrawal')
        ->and($sent['to_client'])->toBe(1)
        ->and($sent)->not->toHaveKey('to')
        ->and($sent['ticket']['id'])->toBe(9)
        ->and($sent['ticket']['content'])->toBe($content)
        ->and($sent['ticket']['viewable'])->toBeTrue();
});
