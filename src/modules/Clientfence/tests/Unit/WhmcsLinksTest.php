<?php

declare(strict_types=1);

/**
 * ClientFence (CF-422): old WHMCS client links (Whmcs\Links) lead to the matching page, finding an invoice, service
 * or ticket through the import's id map only for the client who owns it, on an in-memory database.
 */

use ClientFence\Mod\Clientfence\Whmcs\Links;
use ClientFence\Mod\Clientfence\Whmcs\Map;
use ClientFence\Mod\Clientfence\Whmcs\Run;
use ClientFence\Mod\Clientfence\Whmcs\Support;
use ClientFence\Mod\Support\HiddenKbCategories;
use ClientFence\Security\AuthenticationRequiredException;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;

/** @param list<string> $active the switched-on extensions; $redirects: path => enabled */
function whmcsLinks(bool $signedIn = true, array $active = ['news'], array $redirects = [], bool $imported = true): Links
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE ' . Map::TABLE . ' (source TEXT, entity TEXT, source_id TEXT, target_id INTEGER, created_at TEXT)',
        'CREATE TABLE ' . Run::WARNINGS . ' (id INTEGER PRIMARY KEY, source TEXT, step TEXT, message TEXT, created_at TEXT)',
        'CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, hash TEXT)',
        'CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER)',
        'CREATE TABLE support_ticket (id INTEGER PRIMARY KEY, client_id INTEGER)',
        'CREATE TABLE support_kb_article_category (id INTEGER PRIMARY KEY, slug TEXT)',
        'CREATE TABLE support_kb_article (id INTEGER PRIMARY KEY, kb_article_category_id INTEGER, slug TEXT, status TEXT)',
        'CREATE TABLE ' . HiddenKbCategories::TABLE . ' (category_id INTEGER PRIMARY KEY, hidden_at TEXT)',
    ] as $sql) {
        $db->executeStatement($sql);
    }
    $db->insert('invoice', ['id' => 123, 'client_id' => 2, 'hash' => 'abc123']);
    $db->insert('invoice', ['id' => 124, 'client_id' => 3, 'hash' => 'other']);
    $db->insert('client_order', ['id' => 70, 'client_id' => 2]);
    $db->insert('support_ticket', ['id' => 6, 'client_id' => 2]);
    $db->insert('support_ticket', ['id' => 7, 'client_id' => 2]);
    $db->insert('support_kb_article_category', ['id' => 4, 'slug' => 'getting-started']);
    $db->insert('support_kb_article', ['id' => 8, 'kb_article_category_id' => 4, 'slug' => 'first-steps', 'status' => 'active']);
    $db->insert('support_kb_article', ['id' => 9, 'kb_article_category_id' => 4, 'slug' => 'not-ready', 'status' => 'draft']);
    // Category 5 is hidden from clients.
    $db->insert('support_kb_article_category', ['id' => 5, 'slug' => 'staff-notes']);
    $db->insert('support_kb_article', ['id' => 10, 'kb_article_category_id' => 5, 'slug' => 'internal', 'status' => 'active']);
    $db->insert(HiddenKbCategories::TABLE, ['category_id' => 5, 'hidden_at' => '2026-12-01']);
    if ($imported) {
        foreach ([['invoice', '123', 123], ['invoice', '124', 124], ['service', '45', 70], ['ticket', '6', 6], ['ticket', '7', 7], ['kbcategory', '19', 4], ['kbarticle', '12', 8], ['kbarticle', '13', 9], ['kbcategory', '20', 5], ['kbarticle', '14', 10]] as [$entity, $id, $target]) {
            $db->insert(Map::TABLE, ['source' => Map::SOURCE, 'entity' => $entity, 'source_id' => $id, 'target_id' => $target, 'created_at' => '2026-12-01']);
        }
        // Ticket 6 was numbered 482913 in WHMCS; ticket 7 kept its id as its number.
        $db->insert(Run::WARNINGS, ['source' => Map::SOURCE, 'step' => 'tickets', 'message' => sprintf(Support::RENUMBERED, 6, '482913', 6), 'created_at' => '2026-12-01']);
    }

    $di = container();
    $di['dbal'] = $db;
    $di['em'] = Mockery::mock()->allows('getConnection')->andReturn($db)->getMock();
    $di['is_client_logged'] = static fn (): bool => $signedIn ? true : throw new AuthenticationRequiredException('client');
    $di['loggedin_client'] = (object) ['id' => 2];
    $extension = new class($active) {
        public function __construct(private readonly array $active)
        {
        }

        public function isExtensionActive(string $type, string $id): bool
        {
            return in_array($id, $this->active, true);
        }
    };
    $redirect = new class($redirects) {
        public function __construct(private readonly array $redirects)
        {
        }

        public function getRedirectByPath(string $path): ?array
        {
            return isset($this->redirects[$path]) ? ['path' => $path, 'enabled' => $this->redirects[$path]] : null;
        }
    };
    $di['mod_service'] = $di->protect(static fn (string $name): object => $name === 'redirect' ? $redirect : $extension);
    $support = Mockery::mock();
    $support->allows('kbEnabled')->andReturn(true);
    $di['mod'] = $di->protect(static fn (): object => Mockery::mock()->allows('getService')->andReturn($support)->getMock());
    $links = new Links();
    $links->setDi($di);

    return $links;
}

test('an old WHMCS link opens the matching page', function (string $page, array $query, string $expected): void {
    expect(whmcsLinks()->target($page, $query))->toBe($expected);
})->with([
    'an imported invoice of the client' => ['viewinvoice.php', ['id' => '123'], 'invoice/abc123'],
    'another client\'s invoice' => ['viewinvoice.php', ['id' => '124'], 'invoice'],
    'an invoice not in the map' => ['viewinvoice.php', ['id' => '999'], 'invoice'],
    'an invoice id that is not a number' => ['viewinvoice.php', ['id' => '1 OR 1=1'], 'invoice'],
    'an imported service' => ['clientarea.php', ['action' => 'productdetails', 'id' => '45'], 'order/service/manage/70'],
    'a service not in the map' => ['clientarea.php', ['action' => 'productdetails', 'id' => '46'], 'order/service'],
    'the invoice list' => ['clientarea.php', ['action' => 'invoices'], 'invoice'],
    'the client area home' => ['clientarea.php', [], ''],
    'a renumbered ticket by its WHMCS number' => ['viewticket.php', ['tid' => '482913', 'c' => 'x'], 'support/ticket/6'],
    'a ticket that kept its id as its number' => ['viewticket.php', ['tid' => '7', 'c' => 'x'], 'support/ticket/7'],
    'the id of a renumbered ticket is not its number' => ['viewticket.php', ['tid' => '6', 'c' => 'x'], 'support'],
    'a new ticket' => ['submitticket.php', [], 'support?ticket=1'],
    'the sign-up' => ['register.php', [], 'signup'],
    'the cart' => ['cart.php', ['a' => 'view'], 'cart'],
    'announcements' => ['announcements.php', [], 'news'],
    'a knowledge base article' => ['index', ['rp' => '/knowledgebase/12/setup.html'], 'support/kb/getting-started/first-steps'],
]);

// CF-412: the WHMCS knowledge base addresses, for anyone (no sign-in), with a 301 for an article or category found.
test('an old WHMCS knowledge base address opens the imported article or category, else the knowledge base', function (string $page, array $query, string $expected): void {
    expect(whmcsLinks(signedIn: false)->target($page, $query))->toBe($expected);
})->with([
    'an article (knowledgebase.php)' => ['knowledgebase.php', ['action' => 'displayarticle', 'id' => '12'], 'support/kb/getting-started/first-steps'],
    'a category (knowledgebase.php)' => ['knowledgebase.php', ['action' => 'displaycat', 'catid' => '19'], 'support/kb/getting-started'],
    'an article (friendly address)' => ['knowledgebase/12/Setting-Up-Your-Account.html', [], 'support/kb/getting-started/first-steps'],
    'a category (friendly address)' => ['knowledgebase/19/Getting-Started', [], 'support/kb/getting-started'],
    'a category (index.php?rp=)' => ['index', ['rp' => '/knowledgebase/19/Getting-Started'], 'support/kb/getting-started'],
    'a draft article' => ['knowledgebase.php', ['action' => 'displayarticle', 'id' => '13'], 'support/kb'],
    'an article in a hidden category' => ['knowledgebase/14/Internal.html', [], 'support/kb'],
    'a hidden category' => ['knowledgebase.php', ['action' => 'displaycat', 'catid' => '20'], 'support/kb'],
    'an article not imported' => ['knowledgebase/99/Gone.html', [], 'support/kb'],
    'a tag' => ['knowledgebase/tag/dns', [], 'support/kb'],
    'the index' => ['knowledgebase', [], 'support/kb'],
]);

test('the friendly knowledge base addresses are answered, an article found with a 301', function (): void {
    $links = whmcsLinks(signedIn: false);
    $di = $links->getDi();
    $url = new ClientFence\Url();
    $url->setBaseUri('https://portal.example/');
    $di['url'] = $url;
    $di['request'] = Symfony\Component\HttpFoundation\Request::create('/knowledgebase/12/Setting-Up-Your-Account.html');
    $app = new ClientFence\App();
    $app->setDi($di);
    $answer = function (string $uri) use ($app, $links): array {
        $app->uri = $uri;
        $response = $links->answer($app);

        return [$response->getStatusCode(), $response->headers->get('Location')];
    };

    expect($answer('/knowledgebase/12/Setting-Up-Your-Account.html'))->toBe([301, 'https://portal.example/support/kb/getting-started/first-steps'])
        ->and($answer('/knowledgebase/99/Gone.html'))->toBe([302, 'https://portal.example/support/kb']);
});

test('without a WHMCS import every link opens its list or home page', function (string $page, array $query, string $expected): void {
    expect(whmcsLinks(imported: false)->target($page, $query))->toBe($expected);
})->with([
    'an invoice' => ['viewinvoice.php', ['id' => '123'], 'invoice'],
    'a service' => ['clientarea.php', ['action' => 'productdetails', 'id' => '45'], 'order/service'],
    'a ticket' => ['viewticket.php', ['tid' => '7'], 'support'],
]);

test('a link to an invoice, service or ticket asks to sign in first', function (): void {
    expect(fn () => whmcsLinks(signedIn: false)->target('viewinvoice.php', ['id' => '123']))->toThrow(AuthenticationRequiredException::class);
});

test('a Redirect entry for an index.php?rp= path wins; a switched-off one or extension does not', function (array $active, bool $enabled, string $expected): void {
    $links = whmcsLinks(active: $active, redirects: ['knowledgebase/12/setup.html' => $enabled]);

    expect($links->target('index', ['rp' => '/knowledgebase/12/setup.html']))->toBe($expected);
})->with([
    'an entry' => [['redirect'], true, 'knowledgebase/12/setup.html'],
    'a switched-off entry' => [['redirect'], false, 'support/kb/getting-started/first-steps'],
    'the extension off' => [[], true, 'support/kb/getting-started/first-steps'],
]);

// CF-446: an article or category that moved elsewhere follows its Redirect entry, from every old link form.
test('a Redirect entry for an old knowledge base id wins over the imported copy', function (string $page, array $query, string $expected): void {
    $links = whmcsLinks(signedIn: false, active: ['redirect'], redirects: ['knowledgebase/article/12' => true, 'knowledgebase/category/19' => true, 'knowledgebase/article/13' => false]);

    expect($links->target($page, $query))->toBe($expected);
})->with([
    'an article (knowledgebase.php)' => ['knowledgebase.php', ['action' => 'displayarticle', 'id' => '12'], 'knowledgebase/article/12'],
    'an article (friendly address)' => ['knowledgebase/12/Setting-Up-Your-Account.html', [], 'knowledgebase/article/12'],
    'an article (index.php?rp=)' => ['index', ['rp' => '/knowledgebase/12/Setting-Up-Your-Account.html'], 'knowledgebase/article/12'],
    'a category (knowledgebase.php)' => ['knowledgebase.php', ['action' => 'displaycat', 'catid' => '19'], 'knowledgebase/category/19'],
    'a category (friendly address)' => ['knowledgebase/19/Getting-Started', [], 'knowledgebase/category/19'],
    'a switched-off entry' => ['knowledgebase.php', ['action' => 'displayarticle', 'id' => '13'], 'support/kb'],
    'an id without an entry' => ['knowledgebase/14/Internal.html', [], 'support/kb'],
]);
