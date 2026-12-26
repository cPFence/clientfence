<?php

declare(strict_types=1);

/**
 * ClientFence: a ticket message keeps its line breaks (ticket_to_html), as WHMCS shows a reply, while other
 * Markdown (knowledge base, products, news) keeps CommonMark's soft breaks; staff see a client's reply name as a
 * link to the client.
 */

use ClientFence\Twig\Extension\ClientFenceExtension;
use ClientFence\Twig\Markdown\ClientFenceMarkdown;
use Tests\Support\StrictTemplateRenderer;
use Twig\Environment;
use Twig\Extension\AttributeExtension;
use Twig\Extra\Markdown\MarkdownExtension;
use Twig\Extra\Markdown\MarkdownRuntime;
use Twig\Loader\ArrayLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

/** The portal's Twig filters for Markdown, with the real converters. */
function ticketMarkdownTwig(): Environment
{
    $di = Tests\Helpers\container();
    $theme = Mockery::mock(ClientFence\Mod\Theme\Service::class);
    $theme->allows('getDefaultMarkdownAttributes')->andReturn([]);
    $di['mod_service'] = $di->protect(fn (string $module) => $theme);

    $twig = new Environment(new ArrayLoader(), ['autoescape' => 'html']);
    $twig->addExtension(new MarkdownExtension());
    $twig->addExtension(new AttributeExtension(ClientFenceExtension::class));
    $twig->addRuntimeLoader(new FactoryRuntimeLoader([
        MarkdownRuntime::class => fn () => new MarkdownRuntime(new ClientFenceMarkdown($di, false)),
        ClientFenceExtension::class => fn () => new ClientFenceExtension($di),
    ]));

    return $twig;
}

test('a ticket message keeps each line break, other Markdown does not', function (): void {
    $twig = ticketMarkdownTwig();
    $text = "Disk Quota: 20 GB\nBandwidth: Unlimited\nEmail Accounts: 10";

    expect($twig->createTemplate('{{ text|ticket_to_html }}')->render(['text' => $text]))
        ->toBe("<p>Disk Quota: 20 GB<br />\nBandwidth: Unlimited<br />\nEmail Accounts: 10</p>\n")
        ->and($twig->createTemplate('{{ text|markdown_to_html }}')->render(['text' => $text]))
        ->toBe("<p>Disk Quota: 20 GB\nBandwidth: Unlimited\nEmail Accounts: 10</p>\n");
});

test('a ticket message with too many Markdown delimiters renders as escaped plain text', function (): void {
    $template = ticketMarkdownTwig()->createTemplate('{{ text|ticket_to_html }}');
    $brackets = str_repeat('[', 99_000);

    expect($template->render(['text' => $brackets . "\n<&"]))->toBe($brackets . "<br />\n&lt;&amp;")
        ->and($template->render(['text' => str_repeat('~a', 30_001)]))->toBe(str_repeat('~a', 30_001))
        ->and($template->render(['text' => str_repeat("a\n", 30_001)]))->toBe(str_repeat("a<br />\n", 30_001))
        ->and($template->render(['text' => '**bold** [link](https://example.com)']))
        ->toBe("<p><strong>bold</strong> <a href=\"https://example.com\">link</a></p>\n");
});

test('a small message of table bars does not grow into a huge table; a normal uneven table is complete (CF-790)', function (): void {
    $template = ticketMarkdownTwig()->createTemplate('{{ text|ticket_to_html }}');
    // 40 tables of 100 columns with 100 empty rows each, about 20,000 characters.
    $bars = str_repeat(str_repeat('|', 101) . "\n" . str_repeat('|-', 100) . "|\n" . str_repeat("|\n", 100) . "\n", 40);
    $uneven = $template->render(['text' => "| Domain | Plan | Note |\n|---|---|---|\n| one.com | Basic |\n| two.com |\n| three.com | Pro | Paid |"]);

    expect(substr_count($template->render(['text' => $bars]), '<td'))->toBeLessThanOrEqual(20_000)
        ->and(substr_count($uneven, '<td'))->toBe(9)
        ->and($uneven)->toContain('<td>one.com</td>')->toContain('<td>two.com</td>')->toContain('<td>three.com</td>')->toContain('<td>Paid</td>');
});

test('a ticket message with 12,000 fenced asterisks renders as a code block', function (): void {
    $text = "```\n" . str_repeat('*', 12_000) . "\n```";

    expect(ticketMarkdownTwig()->createTemplate('{{ text|ticket_to_html }}')->render(['text' => $text]))
        ->toContain('<pre><code>');
});

test('a ticket message still reads its Markdown, with raw HTML escaped', function (): void {
    $html = ticketMarkdownTwig()->createTemplate('{{ text|ticket_to_html }}')->render(['text' => "Your plan:\n\n- **Disk** 20 GB\n- [Docs](https://example.com/docs)\n\n```\nline one\nline two\n```\n\n<script>alert(1)</script>"]);

    expect($html)->toContain('<li><strong>Disk</strong> 20 GB</li>')
        ->toContain('<a href="https://example.com/docs">Docs</a>')
        ->toContain("<pre><code>line one\nline two\n</code></pre>")
        ->toContain('&lt;script&gt;')->not->toContain('<script>');
});

/** The admin ticket page of a client's ticket, with $overrides on top, for staff with the rights $can gives; $widgets fills the widget slots. */
function renderAdminTicket(array $overrides = [], ?Closure $can = null, ?Closure $widgets = null): string
{
    return (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Support/templates/admin/mod_support_ticket.html.twig', array_replace_recursive([
        'app_area' => 'admin',
        'request' => ['ajax' => true, 'id' => 1],
        'profile' => ['id' => 1, 'name' => 'Test Admin', 'email' => 'admin@example.com', 'signature' => ''],
        'canned_delay_message' => '',
        'request_message' => null,
        'ticket' => [
            'id' => 1, 'status' => 'open', 'subject' => 'Plan details', 'priority' => 6, 'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00', 'support_helpdesk_id' => 1, 'client_id' => 7, 'rel_type' => null, 'rel_id' => null,
            'rel_task' => null, 'rel_new_value' => null, 'rel_status' => null, 'notes' => [], 'replies' => 2, 'first' => null,
            'rel' => ['id' => null, 'type' => null, 'task' => null, 'new_value' => null, 'status' => null],
            'helpdesk' => ['id' => 1, 'name' => 'Helpdesk', 'can_reopen' => true, 'signature' => ''],
            'client' => ['id' => 7, 'first_name' => 'Test', 'last_name' => 'Client'],
            'author' => ['id' => 7, 'role' => 'client', 'name' => 'Test Client', 'first_name' => 'Test', 'last_name' => 'Client', 'email' => 'client@example.com'],
            'messages' => [],
        ],
    ], $overrides), hasPermission: $can, widgets: $widgets);
}

test('ticket secret displays preserve line breaks and wrap long keys', function (string $file): void {
    expect(file_get_contents($file))->toContain("text.style.whiteSpace = 'pre-wrap'", "text.style.overflowWrap = 'anywhere'")
        ->not->toContain('mb-0 text-wrap user-select-all');
})->with([PATH_MODS . '/Support/templates/admin/mod_support_ticket_secrets.html.twig', PATH_THEMES . '/palisade/html/partials/ticket_secrets.html.twig']);

test('staff see secret warnings only when relevant to the ticket', function (): void {
    $admin = new Tests\Support\PermissiveStub([
        'support_ticket_secret_kinds' => ['server' => false, 'other' => false],
        'support_ticket_secret_list' => ['secrets' => [], 'events' => [], 'can_delete' => true],
    ]);
    $guest = ['client_id' => null, 'author' => ['role' => 'guest']];
    $render = static fn (array $ticket = []): string => renderAdminTicket(['admin' => $admin, 'ticket' => $ticket], static fn (): bool => true);
    expect($render($guest))->not->toContain('Guests cannot sign in')
        ->and($render())->not->toContain('Server access and secrets', 'Secrets and their history are deleted.');

    $admin->support_ticket_secret_list = ['secrets' => [['id' => 1, 'kind' => 'other', 'label' => 'Code', 'created_at' => '2026-01-01', 'from_staff' => true]], 'events' => [], 'can_delete' => true, 'can_open' => true];
    expect($render())->toContain('Server access and secrets', 'Secrets and their history are deleted.')->not->toContain('id="ticket-secret-add"');

    $admin->support_ticket_secret_kinds = ['server' => false, 'other' => true];
    expect($render($guest))->toContain('Guests cannot sign in')
        ->and($render())->toContain('id="ticket-secret-add"', 'The secret was saved, but no email was sent to the client.');
});

test('staff see a reply by the client or its user as a link to the client (with client access) and can edit every reply', function (): void {
    $message = static fn (int $id, string $role, string $name, ?int $clientId, array $extra = []): array => [
        'id' => $id, 'content' => 'Message ' . $id, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        'client_id' => $clientId, 'admin_id' => $role === 'admin' ? 1 : null,
        'author' => ['role' => $role, 'name' => $name, 'email' => 'someone@example.com'] + $extra,
    ];
    $messages = ['ticket' => ['messages' => [
        $message(1, 'client', 'Test Client', 7),
        $message(2, 'admin', 'Test Admin', null),
        $message(3, 'client', 'Jane User (authorized user)', 7, ['clientfence_user' => true]),
    ]]];
    $html = renderAdminTicket($messages, static fn (string $module, ?string $permission = null): bool => true);
    $noClientAccess = renderAdminTicket($messages, static fn (string $module, ?string $permission = null): bool => $module !== 'client');

    $document = new DOMDocument();
    @$document->loadHTML($html, LIBXML_NONET);
    $xpath = new DOMXPath($document);
    $nameLink = static fn (int $id): string => $xpath->evaluate('string(//*[@id="message-' . $id . '"]//div[contains(@class, "card-header")]//a[contains(@class, "fw-semibold")]/@href)');

    expect($nameLink(1))->toBe('client/manage/7')
        ->and($nameLink(3))->toBe('client/manage/7')
        ->and($nameLink(2))->toBe('')
        ->and($xpath->evaluate('string(//*[@id="message-2"]//span[contains(@class, "fw-semibold")])'))->toBe('Test Admin')
        ->and(str_contains($noClientAccess, '<a class="fw-semibold"'))->toBeFalse()
        ->and($html)->toContain('data-bs-target="#editMessage1"')->toContain('id="editMessage1"')->toContain('data-bs-target="#editMessage2"');
});

test('staff see the client\'s services on the ticket, each opening in a new tab; a guest ticket has none', function (): void {
    $order = static fn (int $id, string $title, string $status): array => [
        'id' => $id, 'title' => $title, 'status' => $status, 'total' => 10, 'currency' => 'USD', 'period' => null,
        'created_at' => '2026-01-01 00:00:00', 'expires_at' => '2026-02-01 00:00:00',
    ];
    $admin = new Tests\Support\PermissiveStub(['order_get_list' => ['total' => 12, 'list' => [$order(41, 'Web Hosting', 'active'), $order(42, 'example.com', 'canceled')]]]);
    $all = static fn (string $module, ?string $permission = null): bool => true;
    $links = static function (string $html): array {
        $document = new DOMDocument();
        @$document->loadHTML($html, LIBXML_NONET);
        $rows = [];
        foreach ((new DOMXPath($document))->query('//*[@data-ticket-services]//tbody//a') as $a) {
            $rows[] = [trim($a->textContent), $a->getAttribute('href'), $a->getAttribute('target'), $a->getAttribute('rel')];
        }

        return $rows;
    };

    $html = renderAdminTicket(['admin' => $admin], $all);
    $guest = renderAdminTicket(['admin' => $admin, 'ticket' => ['client_id' => null, 'author' => ['id' => null, 'role' => 'guest']]], $all);
    $ordersOnly = renderAdminTicket(['admin' => $admin], static fn (string $module, ?string $permission = null): bool => $module !== 'client');

    expect($links($html))->toBe([
        ['Web Hosting', 'order/manage/41', '_blank', 'noopener'],
        ['example.com', 'order/manage/42', '_blank', 'noopener'],
    ])
        ->and($html)->toContain('client/manage/7#tab-orders')
        ->and($guest)->not->toContain('data-ticket-services')
        ->and($links($ordersOnly))->toHaveCount(2)
        ->and($ordersOnly)->not->toContain('client/manage/7#tab-orders');
});

test('a module\'s reply tools render in the staff reply form with the ticket; staff who only view tickets get none', function (): void {
    $widgets = static fn (string $slot, array $context = []): string => $slot === 'admin.support.ticket.reply' ? '<button type="button" data-reply-tool="' . $context['ticket']['id'] . '">Tool</button>' : '';
    $tool = static function (string $html): ?string {
        $document = new DOMDocument();
        @$document->loadHTML($html, LIBXML_NONET);

        return (new DOMXPath($document))->query('//*[@id="reply-box"]//form//*[@data-reply-tool]')->item(0)?->getAttribute('data-reply-tool');
    };

    expect($tool(renderAdminTicket([], static fn (string $module, ?string $permission = null): bool => true, $widgets)))->toBe('1')
        ->and($tool(renderAdminTicket([], static fn (string $module, ?string $permission = null): bool => $permission !== 'manage_tickets', $widgets)))->toBeNull();
});

test('the staff reply box starts with room to write, then a line above the signatures; without signatures it has no line (CF-437)', function (): void {
    $replyBox = static function (array $overrides): string {
        $document = new DOMDocument();
        @$document->loadHTML(renderAdminTicket($overrides, static fn (string $module, ?string $permission = null): bool => true), LIBXML_NONET);

        return $document->getElementById('rt')->textContent;
    };
    $signed = ['profile' => ['signature' => "Kind regards,\nJane"], 'ticket' => ['helpdesk' => ['signature' => 'Support Team']]];

    expect($replyBox([]))->toBe("Hello Test,\n\n\n")
        ->and($replyBox($signed))->toBe("Hello Test,\n\n\n\u{a0}\n\n---\n\nKind regards,\nJane\nSupport Team")
        // No greeting (help desks imported from WHMCS): the editor drops the leading blank lines.
        ->and(ltrim($replyBox(['ticket' => ['helpdesk' => ['greeting' => '', 'signature' => 'Support Team']]]), "\n"))->toBe("\u{a0}\n\n---\n\nSupport Team")
        // A signature that starts with its own line (from WHMCS) gets no second one (CF-463).
        ->and($replyBox(['profile' => ['signature' => "\n\n______________\nKind regards,\nJane"]]))->toBe("Hello Test,\n\n\n\u{a0}\n\n______________\nKind regards,\nJane")
        ->and($replyBox(['profile' => ['signature' => "---------------------\nBest regards,\nJane"]]))->toBe("Hello Test,\n\n\n\u{a0}\n\n---------------------\nBest regards,\nJane");
});

test('the staff reply box gives the canned responses the line and the signatures it ends with (CF-553)', function (): void {
    $replyBox = static function (array $overrides): DOMElement {
        $document = new DOMDocument();
        @$document->loadHTML(renderAdminTicket($overrides, static fn (string $module, ?string $permission = null): bool => true), LIBXML_NONET);

        return $document->getElementById('rt');
    };
    // A help desk signature with its own line below the staff one: both lines are in the block.
    $both = $replyBox(['profile' => ['signature' => "Thanks,\nJane"], 'ticket' => ['helpdesk' => ['signature' => "---\n\nSupport Team"]]]);
    $own = $replyBox(['profile' => ['signature' => "______________\nKind regards,\nJane"]]);

    expect($replyBox([])->hasAttribute('data-signature'))->toBeFalse()
        ->and($replyBox(['ticket' => ['helpdesk' => ['signature' => 'Support Team']]])->getAttribute('data-signature'))->toBe("---\n\nSupport Team")
        ->and($both->getAttribute('data-signature'))->toBe("---\n\nThanks,\nJane\n---\n\nSupport Team")
        ->and($both->textContent)->toEndWith("\u{a0}\n\n---\n\nThanks,\nJane\n---\n\nSupport Team")
        ->and($own->getAttribute('data-signature'))->toBe("______________\nKind regards,\nJane")
        ->and($own->textContent)->toEndWith("\u{a0}\n\n______________\nKind regards,\nJane");
});

test('no canned response is chosen at first, so picking the first one inserts it too', function (): void {
    $document = new DOMDocument();
    @$document->loadHTML(renderAdminTicket(['admin' => new Tests\Support\PermissiveStub(['support_canned_pairs' => ['General' => [1 => 'Greeting']]])], static fn (string $module, ?string $permission = null): bool => true), LIBXML_NONET);
    $options = [...(new DOMXPath($document))->query('//select[@name="canned_response"]//option')];

    expect(array_map(static fn (DOMElement $option): string => $option->getAttribute('value'), $options))->toBe(['', '1']);
});

test('a reply\'s line above the signature shows as a line to the client and in the email (CF-437)', function (): void {
    $html = ticketMarkdownTwig()->createTemplate('{{ text|ticket_to_html }}')->render(['text' => "Thanks, fixed.\n\n\u{a0}\n\n---\n\nKind regards,\nJane"]);

    expect($html)->toContain("<p>Thanks, fixed.</p>\n")->toContain("<hr />\n<p>Kind regards,<br />\nJane</p>");
});
