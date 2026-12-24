<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Support\Entity\KbArticle;
use ClientFence\Mod\Support\Entity\KbArticleCategory;
use ClientFence\Mod\Support\Repository\KbArticleCategoryRepository;
use ClientFence\Mod\Support\Repository\KbArticleRepository;
use Doctrine\ORM\QueryBuilder;

use function Tests\Helpers\container;

function guestSupportKbCategoryFixture(): KbArticleCategory
{
    return (new KbArticleCategory())
        ->setTitle('category-title')
        ->setSlug('category-slug');
}

function guestSupportKbArticleFixture(): KbArticle
{
    return (new KbArticle())
        ->setCategory(guestSupportKbCategoryFixture())
        ->setTitle('Title')
        ->setSlug('article-slug');
}

function guestSupportServiceMock(): Mockery\MockInterface
{
    $service = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $service->shouldReceive('kbEnabled')->byDefault()->andReturn(true);
    $service->shouldReceive('kbSuggestionsEnabled')->byDefault()->andReturn(true);
    $service->shouldReceive('kbArticleViewsEnabled')->byDefault()->andReturn(true);
    $service->shouldReceive('kbClientsOnly')->byDefault()->andReturn(false);

    return $service;
}

test('ticket create', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $serviceMock = guestSupportServiceMock();
    $serviceMock->shouldReceive('ticketCreateForGuest')->atLeast()->once()
        ->andReturn(bin2hex(random_bytes(random_int(100, 127))));

    $di = container();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'name' => 'Name',
        'email' => 'email@example.com',
        'subject' => 'Subject',
        'content' => 'Message',
    ];
    $result = $guestApi->ticket_create($data);

    expect($result)->toBeString();
    expect(strlen($result))->toBeGreaterThan(0);
});

test('ticket create message too short exception', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $serviceMock = guestSupportServiceMock();
    $serviceMock->shouldReceive('ticketCreateForGuest')
        ->andReturn(sha1(uniqid()));

    $di = container();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'name' => 'Name',
        'email' => 'email@example.com',
        'subject' => 'Subject',
        'content' => '',
    ];

    expect(fn (): string => $guestApi->ticket_create($data))->toThrow(ClientFence\Exception::class);
});

test('ticket create consumes the rate limit before validating the email', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $di = container();

    $rateLimiterMock = Mockery::mock(ClientFence\Security\RateLimiter::class);
    $rateLimiterMock->shouldReceive('consumeOrThrow')
        ->once()
        ->with('guest_ticket_create', '');

    $toolsMock = Mockery::mock(ClientFence\Tools::class);
    $toolsMock->shouldReceive('validateAndSanitizeEmail')
        ->once()
        ->andThrow(new ClientFence\InformationException('Email address is invalid'));

    $di['rate_limiter'] = $rateLimiterMock;
    $di['tools'] = $toolsMock;
    $guestApi->setDi($di);

    $data = [
        'name' => 'Name',
        'email' => 'email@invalid.example',
        'subject' => 'Subject',
        'content' => 'Message',
    ];

    expect(fn (): string => $guestApi->ticket_create($data))
        ->toThrow(ClientFence\InformationException::class, 'Email address is invalid');
});

test('ticket get', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $serviceMock = guestSupportServiceMock();
    $serviceMock->shouldReceive('findOneByHash')->atLeast()->once()
        ->andReturn(new ClientFence\Mod\Support\Entity\SupportTicket());
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'hash' => sha1(uniqid()),
    ];
    $result = $guestApi->ticket_get($data);

    expect($result)->toBeArray();
});

test('ticket close', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $serviceMock = guestSupportServiceMock();
    $serviceMock->shouldReceive('findOneByHash')->atLeast()->once()
        ->andReturn(new ClientFence\Mod\Support\Entity\SupportTicket());
    $serviceMock->shouldReceive('closeTicket')->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);
    $guestApi->setIdentity(new ClientFence\Identity\Guest());

    $data = [
        'hash' => sha1(uniqid()),
    ];
    $result = $guestApi->ticket_close($data);

    expect($result)->toBeTrue();
});

test('ticket reply', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $serviceMock = guestSupportServiceMock();
    $serviceMock->shouldReceive('findOneByHash')->atLeast()->once()
        ->andReturn(new ClientFence\Mod\Support\Entity\SupportTicket());
    $serviceMock->shouldReceive('ticketReply')->atLeast()->once()
        ->andReturn(1);

    $di = container();
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'hash' => sha1(uniqid()),
        'content' => 'Message',
    ];
    $result = $guestApi->ticket_reply($data);

    expect($result)->toBeInt();
});

test('a guest reply counts for the address and for the ticket', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $ticket = new ClientFence\Mod\Support\Entity\SupportTicket();
    Tests\Helpers\setEntityId($ticket, 7);
    $service = guestSupportServiceMock();
    $service->shouldReceive('findOneByHash')->andReturn($ticket);
    $service->shouldReceive('ticketReply')->once()->andReturn(1);
    $limiter = Mockery::mock(ClientFence\Security\RateLimiter::class);
    $limiter->shouldReceive('consumeOrThrow')->once()->with('guest_ticket_reply', '192.0.2.7');
    $limiter->shouldReceive('consumeOrThrow')->once()->with('guest_ticket_reply', 'ticket:7');
    $di = container();
    $di['rate_limiter'] = $limiter;
    $guestApi->setDi($di);
    $guestApi->setIp('192.0.2.7');
    $guestApi->setService($service);

    expect($guestApi->ticket_reply(['hash' => 'abc', 'content' => str_repeat('é', 20000)]))->toBe(1);
});

test('a guest message is at most 20,000 characters', function (string $call): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $service = guestSupportServiceMock();
    $service->shouldReceive('findOneByHash')->andReturn(new ClientFence\Mod\Support\Entity\SupportTicket());
    $service->shouldNotReceive('ticketReply');
    $service->shouldNotReceive('ticketCreateForGuest');
    $guestApi->setDi(container());
    $guestApi->setService($service);

    expect(fn () => $guestApi->{$call}(['hash' => 'abc', 'name' => 'Name', 'email' => 'email@example.com', 'subject' => 'Subject', 'content' => str_repeat('x', 20001)]))
        ->toThrow(ClientFence\InformationException::class, 'The message is too long: it can have at most 20,000 characters.');
})->with(['ticket_create', 'ticket_reply']);

test('ticket reply refuses a closed ticket whose help desk forbids reopening', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $ticket = (new ClientFence\Mod\Support\Entity\SupportTicket())
        ->setStatus(ClientFence\Mod\Support\Entity\SupportTicket::STATUS_CLOSED)
        ->setSupportHelpdesk((new ClientFence\Mod\Support\Entity\Helpdesk())->setCanReopen(false));

    $serviceMock = guestSupportServiceMock();
    $serviceMock->shouldReceive('findOneByHash')->once()
        ->with('ticket-hash')
        ->andReturn($ticket);
    $serviceMock->shouldReceive('ticketReply')->never();
    $guestApi->setService($serviceMock);

    expect(fn (): int => $guestApi->ticket_reply([
        'hash' => 'ticket-hash',
        'content' => 'Message',
    ]))->toThrow(ClientFence\InformationException::class, 'Ticket cannot be reopened.');
});

/*
* Knowledge Base Tests.
*/

test('kb article get list', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $willReturn = [
        'pages' => 5,
        'page' => 2,
        'per_page' => 2,
        'total' => 10,
        'list' => [],
    ];

    $qb = Mockery::mock(QueryBuilder::class);
    $repo = Mockery::mock(KbArticleRepository::class);
    $repo->shouldReceive('getSearchQueryBuilder')
        ->once()
        ->with(KbArticle::ACTIVE, null, null, [])
        ->andReturn($qb);

    $supportService = guestSupportServiceMock();
    $supportService->shouldReceive('getKbArticleRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($supportService);

    $pager = Mockery::mock(ClientFence\Pagination::class);
    $pager->shouldReceive('paginateDoctrineQuery')
        ->once()
        ->with($qb, Mockery::type(ClientFence\PaginationOptions::class), null, false, true)
        ->andReturn($willReturn);

    $di = container();
    $di['pager'] = $pager;

    $guestApi->setDi($di);
    $result = $guestApi->kb_article_get_list([]);
    expect($result)->toBeArray();
    expect($result)->toEqual($willReturn);
});

test('kb article views enabled', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $service = guestSupportServiceMock();
    $service->shouldReceive('kbArticleViewsEnabled')->once()->andReturn(false);
    $guestApi->setService($service);

    expect($guestApi->kb_article_views_enabled())->toBeFalse();
});

test('kb article get hides views when disabled', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $di = container();
    $guestApi->setDi($di);

    $article = guestSupportKbArticleFixture()->setViews(12);
    $repo = Mockery::mock(KbArticleRepository::class);
    $repo->shouldReceive('findOneActiveById')
        ->once()
        ->with(1)
        ->andReturn($article);
    $repo->shouldReceive('incrementViews')
        ->once()
        ->with($article);

    $supportService = guestSupportServiceMock();
    $supportService->shouldReceive('kbArticleViewsEnabled')->once()->andReturn(false);
    $supportService->shouldReceive('getKbArticleRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($supportService);

    $result = $guestApi->kb_article_get(['id' => 1]);
    expect($result)->not->toHaveKey('views');
});

test('kb article get with id', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $di = container();

    $guestApi->setDi($di);

    $article = guestSupportKbArticleFixture();
    $repo = Mockery::mock(KbArticleRepository::class);
    $repo->shouldReceive('findOneActiveById')
        ->once()
        ->with(1)
        ->andReturn($article);
    $repo->shouldReceive('incrementViews')
        ->once()
        ->with($article);

    $supportService = guestSupportServiceMock();
    $supportService->shouldReceive('getKbArticleRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($supportService);

    $data = [
        'id' => 1,
    ];
    $result = $guestApi->kb_article_get($data);
    expect($result)->toBeArray();
});

test('kb article get with slug', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $di = container();

    $guestApi->setDi($di);

    $article = guestSupportKbArticleFixture();
    $repo = Mockery::mock(KbArticleRepository::class);
    $repo->shouldReceive('findOneActiveBySlug')
        ->once()
        ->with('article-slug')
        ->andReturn($article);
    $repo->shouldReceive('incrementViews')
        ->once()
        ->with($article);

    $supportService = guestSupportServiceMock();
    $supportService->shouldReceive('getKbArticleRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($supportService);

    $data = [
        'slug' => 'article-slug',
    ];
    $result = $guestApi->kb_article_get($data);
    expect($result)->toBeArray();
});

test('kb article get id and slug not set exception', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $guestApi->setService(guestSupportServiceMock());

    expect(fn (): array => $guestApi->kb_article_get([]))->toThrow(ClientFence\Exception::class);
});

test('kb article get list disabled exception', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $service = guestSupportServiceMock();
    $service->shouldReceive('kbEnabled')->andReturn(false);
    $guestApi->setService($service);

    expect(fn (): array => $guestApi->kb_article_get_list([]))->toThrow(ClientFence\Exception::class);
});

test('a knowledge base for signed-in clients only is closed to visitors and open to clients (CF-433)', function (bool $clientsOnly, bool $signedIn, bool $open): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $auth = Mockery::mock(ClientFence\Authorization::class);
    $auth->allows('isClientLoggedIn')->andReturn($signedIn);
    $guestApi->getDi()['auth'] = $auth;
    $service = guestSupportServiceMock();
    $service->shouldReceive('kbClientsOnly')->andReturn($clientsOnly);
    $guestApi->setService($service);

    expect($guestApi->kb_enabled())->toBe($open)
        ->and($guestApi->kb_suggestions_enabled(['area' => 'contact']))->toBe($open);
    if (!$open) {
        expect(fn (): array => $guestApi->kb_article_get(['slug' => 'article-slug']))->toThrow(fn (ClientFence\InformationException $e): bool => $e->getCode() === 403)
            ->and(fn (): array => $guestApi->kb_category_get_list([]))->toThrow(fn (ClientFence\InformationException $e): bool => $e->getCode() === 403);
    }
})->with([
    'option off, visitor' => [false, false, true],
    'option on, visitor' => [true, false, false],
    'option on, signed-in client' => [true, true, true],
]);

test('kb article get not found by id', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $repo = Mockery::mock(KbArticleRepository::class);
    $repo->shouldReceive('findOneActiveById')
        ->once()
        ->with(1)
        ->andReturn(null);

    $kbService = guestSupportServiceMock();
    $kbService->shouldReceive('getKbArticleRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($kbService);

    $data = [
        'id' => 1,
    ];

    $di = container();

    $guestApi->setDi($di);
    expect(fn (): array => $guestApi->kb_article_get($data))->toThrow(ClientFence\Exception::class);
});

test('kb article get not found by slug', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $repo = Mockery::mock(KbArticleRepository::class);
    $repo->shouldReceive('findOneActiveBySlug')
        ->once()
        ->with('article-slug')
        ->andReturn(null);

    $kbService = guestSupportServiceMock();
    $kbService->shouldReceive('getKbArticleRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($kbService);

    $data = [
        'slug' => 'article-slug',
    ];

    $di = container();

    $guestApi->setDi($di);

    expect(fn (): array => $guestApi->kb_article_get($data))->toThrow(ClientFence\Exception::class);
});

test('kb category get list', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $willReturn = [
        'pages' => 5,
        'page' => 2,
        'per_page' => 2,
        'total' => 10,
        'list' => [],
    ];

    $repo = Mockery::mock(KbArticleCategoryRepository::class);
    $repo->shouldReceive('getSearchQueryBuilder')
        ->once()
        ->andReturn(Mockery::mock(QueryBuilder::class));

    $kbService = guestSupportServiceMock();
    $kbService->shouldReceive('getKbArticleCategoryRepository')
        ->once()
        ->andReturn($repo);

    $pager = Mockery::mock(ClientFence\Pagination::class)->makePartial();

    $pager
    ->shouldReceive('paginateDoctrineQuery')
    ->atLeast()->once()
    ->andReturn($willReturn);

    $di = container();
    $di['pager'] = $pager;

    $guestApi->setDi($di);
    $guestApi->setService($kbService);

    $result = $guestApi->kb_category_get_list([]);
    expect($result)->toBeArray();
    expect($result)->toEqual($willReturn);
});

test('kb category get with id', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $repo = Mockery::mock(KbArticleCategoryRepository::class);
    $repo->shouldReceive('find')
        ->once()
        ->with(1)
        ->andReturn(guestSupportKbCategoryFixture());

    $kbService = guestSupportServiceMock();
    $kbService->shouldReceive('getKbArticleCategoryRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($kbService);

    $data = [
        'id' => 1,
    ];

    $di = container();

    $guestApi->setDi($di);
    $result = $guestApi->kb_category_get($data);
    expect($result)->toBeArray();
});

test('kb category get with slug', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $repo = Mockery::mock(KbArticleCategoryRepository::class);
    $repo->shouldReceive('findOneBySlug')
        ->once()
        ->with('category-slug')
        ->andReturn(guestSupportKbCategoryFixture());

    $kbService = guestSupportServiceMock();
    $kbService->shouldReceive('getKbArticleCategoryRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($kbService);

    $di = container();

    $guestApi->setDi($di);

    $data = [
        'slug' => 'category-slug',
    ];
    $result = $guestApi->kb_category_get($data);
    expect($result)->toBeArray();
});

test('kb category get id and slug not set exception', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $guestApi->setService(guestSupportServiceMock());

    expect(fn (): array => $guestApi->kb_category_get([]))->toThrow(ClientFence\Exception::class);
});

test('kb category get not found by id', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $repo = Mockery::mock(KbArticleCategoryRepository::class);
    $repo->shouldReceive('find')
        ->once()
        ->with(1)
        ->andReturn(null);

    $kbService = guestSupportServiceMock();
    $kbService->shouldReceive('getKbArticleCategoryRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($kbService);

    $data = [
        'id' => 1,
    ];

    $di = container();

    $guestApi->setDi($di);

    expect(fn (): array => $guestApi->kb_category_get($data))->toThrow(ClientFence\Exception::class);
});

test('kb category get not found by slug', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());

    $repo = Mockery::mock(KbArticleCategoryRepository::class);
    $repo->shouldReceive('findOneBySlug')
        ->once()
        ->with('category-slug-not-found')
        ->andReturn(null);

    $kbService = guestSupportServiceMock();
    $kbService->shouldReceive('getKbArticleCategoryRepository')
        ->once()
        ->andReturn($repo);
    $guestApi->setService($kbService);

    $data = [
        'slug' => 'category-slug-not-found',
    ];

    $di = container();

    $guestApi->setDi($di);

    expect(fn (): array => $guestApi->kb_category_get($data))->toThrow(ClientFence\Exception::class);
});

// ClientFence: the EU withdrawal function (Support settings), the guest call.
test('withdrawal submit is refused while the withdrawal function is off', function (): void {
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $service = guestSupportServiceMock();
    $service->shouldReceive('withdrawalEnabled')->andReturn(false);
    $service->shouldNotReceive('ticketCreateForGuest');
    $guestApi->setService($service);

    expect(fn (): string => $guestApi->withdrawal_submit(['name' => 'Jane Doe', 'email' => 'jane@example.com', 'service' => 'Order 12']))
        ->toThrow(ClientFence\InformationException::class, 'Page not found');
});

test('withdrawal submit needs the name, email and service', function (string $missing): void {
    $data = array_diff_key(['name' => 'Jane Doe', 'email' => 'jane@example.com', 'service' => 'Order 12'], [$missing => true]);

    expect(fn () => (new ClientFence\Api\Dispatcher())->validateRequiredParams(new ClientFence\Mod\Support\Api\Guest(), 'withdrawal_submit', $data))
        ->toThrow(ClientFence\InformationException::class);
})->with(['name', 'email', 'service']);

test('withdrawal submit opens a guest ticket with the statement while guest tickets are off', function (): void {
    $helpdeskRepo = Mockery::mock(ClientFence\Mod\Support\Repository\HelpdeskRepository::class);
    $helpdeskRepo->shouldReceive('getDefault')->once()->andReturn((new ClientFence\Mod\Support\Entity\Helpdesk())->setName('General'));
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->andReturnUsing(fn (string $class): object => $class === ClientFence\Mod\Support\Entity\Helpdesk::class
        ? $helpdeskRepo
        : Mockery::mock(str_replace('\\Entity\\', '\\Repository\\', $class) . 'Repository'));
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $work) => $work());
    $persisted = [];
    $em->shouldReceive('persist')->twice()->andReturnUsing(function (object $entity) use (&$persisted): void {
        $persisted[] = $entity;
        Tests\Helpers\setEntityId($entity, count($persisted));
    });
    $em->shouldReceive('flush')->twice();
    $di = container();
    $di['em'] = $em;
    // The service logs printf-style, as ClientFence\Monolog takes it.
    $di['logger'] = new class {
        public function __call(string $name, array $args): void
        {
        }
    };
    // The acknowledgement (mod_support_withdrawal) goes to the address given, even with the ticket pages off.
    $sent = [];
    $email = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->once()->andReturnUsing(function (array $data) use (&$sent): bool {
        $sent = $data;

        return true;
    });
    $extension = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $extension->shouldReceive('getConfig')->with('mod_support')->andReturn(['tickets_enable' => 'false']);
    $di['mod_service'] = $di->protect(fn (string $name): object => strtolower($name) === 'email' ? $email : $extension);
    $service = Mockery::mock(ClientFence\Mod\Support\Service::class)->makePartial();
    $service->shouldReceive('withdrawalEnabled')->andReturn(true);
    $service->shouldReceive('guestTicketsEnabled')->andReturn(false);
    $service->setDi($di);
    $guestApi = apiEndpoint(new ClientFence\Mod\Support\Api\Guest());
    $guestApi->setDi($di);
    $guestApi->setService($service);

    $hash = $guestApi->withdrawal_submit(['name' => 'Jane Doe', 'email' => 'jane@example.com', 'service' => 'Web Hosting #12', 'message' => 'Please refund me.', 'support_helpdesk_id' => 99]);

    $ticket = $persisted[0];
    $content = (string) $persisted[1]->getContent();
    expect($hash)->toBe($ticket->getAccessHash())
        ->and($ticket->getSubject())->toBe('Withdrawal from contract: Web Hosting #12')
        ->and($ticket->getAuthorEmail())->toBe('jane@example.com')
        ->and($content)->toStartWith('I hereby withdraw from my contract for the following service.')
        ->and($content)->toContain('Name: Jane Doe')
        ->and($content)->toContain('Email: jane@example.com')
        ->and($content)->toContain('Service: Web Hosting #12')
        ->and($content)->toContain('Message: Please refund me.')
        ->and($content)->toMatch('/Submitted on \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \S+$/')
        ->and($sent['code'])->toBe('mod_support_withdrawal')
        ->and($sent['to'])->toBe('jane@example.com')
        ->and($sent['to_name'])->toBe('Jane Doe')
        ->and($sent)->not->toHaveKey('to_client')
        ->and($sent['ticket']['hash'])->toBe($hash)
        ->and($sent['ticket']['content'])->toBe($content)
        ->and($sent['ticket']['viewable'])->toBeFalse();
});
