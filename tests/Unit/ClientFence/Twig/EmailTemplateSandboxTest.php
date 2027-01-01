<?php

declare(strict_types=1);

/**
 * ClientFence: every email template a module ships loads under the email sandbox
 * (ClientFence\Twig\EmailPolicy), which renders them when they are sent. A disallowed tag, filter
 * or function (capitalize, replace, ...) only shows when the email is sent: the send fails and the
 * email is lost.
 */

use ClientFence\Twig\EmailPolicy;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** The email environment's own filters and functions (TwigFactory::createEmailEnvironment()), as stubs. */
function emailSandboxEnvironment(?Closure $trans = null, bool $markdown = false): Environment
{
    $twig = new Environment(new ArrayLoader(), ['autoescape' => 'html']);
    $twig->addExtension(new SandboxExtension(EmailPolicy::create(), true));
    if ($markdown) {
        // The real Markdown converter of the portal (raw HTML escaped).
        $di = Tests\Helpers\container();
        $theme = Mockery::mock(ClientFence\Mod\Theme\Service::class);
        $theme->allows('getDefaultMarkdownAttributes')->andReturn([]);
        $di['mod_service'] = $di->protect(fn (string $module) => $theme);
        $twig->addExtension(new Twig\Extra\Markdown\MarkdownExtension());
        $twig->addRuntimeLoader(new Twig\RuntimeLoader\FactoryRuntimeLoader([Twig\Extra\Markdown\MarkdownRuntime::class => fn () => new Twig\Extra\Markdown\MarkdownRuntime(new ClientFence\Twig\Markdown\ClientFenceMarkdown($di, false))]));
        $twig->addFilter(new TwigFilter('ticket_to_html', [new ClientFence\Twig\Extension\ClientFenceExtension($di), 'ticketToHtml'], ['is_safe' => ['html']]));
    }
    foreach (array_diff([
        'format_currency', 'format_date', 'format_datetime', 'format_number', 'format_time', 'currency_name',
        'currency_symbol', 'country_name', 'url', 'daysleft', 'trans', 'trans_html', 'trans_plural', 'period_title', 'markdown_to_html', 'ticket_to_html',
    ], $markdown ? ['markdown_to_html', 'ticket_to_html'] : []) as $filter) {
        $twig->addFilter(new TwigFilter($filter, $filter === 'trans' && $trans ? $trans : static fn (mixed $value, mixed ...$options): mixed => $value, ['is_variadic' => true]));
    }
    $twig->addFunction(new TwigFunction('country_names', static fn (): array => []));

    return $twig;
}

dataset('shipped email templates', function (): array {
    $files = glob(dirname(__DIR__, 4) . '/src/modules/*/templates/email/*.html.twig') ?: [];
    sort($files);

    return array_combine(array_map(static fn (string $f): string => basename(dirname($f, 3)) . '/' . basename($f), $files), array_map(static fn (string $f): array => [$f], $files));
});

test('shipped email templates use only what the email sandbox allows', function (string $file): void {
    $twig = emailSandboxEnvironment();

    // Rendering runs the sandbox's checks of the template's tags, filters and functions.
    $twig->createTemplate((string) file_get_contents($file), basename($file))->render([]);

    expect(true)->toBeTrue();
})->with('shipped email templates');

test('shipped email templates pass Validate with their preview variables', function (string $file): void {
    // GitHub #91: Email Templates > Validate renders with strict variables and the preview variables
    // (Email\Service::getVars()); a fresh install has only the defaults, so a template must not need more.
    $twig = emailSandboxEnvironment();
    $twig->enableStrictVariables();
    $twig->addGlobal('guest', ['system_company' => ['name' => 'Example', 'brand_color' => '#2563eb', 'brand_text' => '#ffffff', 'brand_link' => '#2563eb'], 'system_email' => ['signature' => '']]);
    foreach (['default_currency' => 'USD', 'ClientFenceVersion' => '1.0.0', 'locale' => 'en-US', 'dir' => 'ltr'] as $name => $value) {
        $twig->addGlobal($name, $value);
    }
    $code = basename($file, '.html.twig');
    $vars = (new ReflectionMethod(ClientFence\Mod\Email\Service::class, 'getTemplateVarDefaults'))->invoke(new ClientFence\Mod\Email\Service(), $code, false);
    if (str_starts_with($code, 'mod_invoice_')) {
        $vars['invoice'] = ['total' => 0, 'currency' => 'USD'];  // as getVars() adds for invoice templates
    }

    expect($twig->createTemplate((string) file_get_contents($file), $code)->render($vars))->not->toBe('');
})->with('shipped email templates');

test('shipped email templates are the message only and render in the email layout', function (string $file): void {
    // CF-234: the layout (Email\Layout) adds the page; a template that kept its own page would skip the layout.
    preg_match('/{%.?block content.?%}((.*?\n)+){%.?endblock.?%}/m', (string) file_get_contents($file), $mc);
    $html = emailSandboxEnvironment()->createTemplate(ClientFence\Mod\Email\Layout::wrap($mc[1], ClientFence\Mod\Email\Layout::defaults()), basename($file))->render([]);

    expect(ClientFence\Mod\Email\Layout::isPage($mc[1]))->toBeFalse()
        ->and(substr_count($html, '<html'))->toBe(1)
        ->and($html)->toContain('</body>');
})->with('shipped email templates');

test('shipped email subjects fit the email_template.subject column', function (string $file): void {
    // The installer and the template sync store the subject block's source in varchar(255): longer fails the install.
    preg_match('#{%.?block subject.?%}((.*?)+){%.?endblock.?%}#', (string) file_get_contents($file), $ms);

    expect(mb_strlen($ms[1] ?? ''))->toBeLessThanOrEqual(255);
})->with('shipped email templates');

test('shipped emails show no empty box when the optional values are missing', function (string $file): void {
    // A domain without nameservers got a "Nameservers" heading over an empty box: each box shows only with something in it.
    // These list one box per item and are only sent with items (BulkPrices: a client's services; Health::notify(): failing checks).
    $sentWithItems = ['mod_order_price_changed.html.twig', 'mod_clientfence_health_alert.html.twig'];
    $html = emailSandboxEnvironment()->createTemplate((string) file_get_contents($file), basename($file))->render([]);
    expect($html)->not->toBe('');
    if (in_array(basename($file), $sentWithItems, true)) {
        return;
    }
    preg_match_all('#<table[^>]*background-color:\#f8fafc.*?</table>\s*</td></tr>\s*</table>#s', $html, $boxes);

    foreach ($boxes[0] as $box) {
        expect(trim(html_entity_decode(strip_tags($box))))->not->toBe('');
    }
})->with('shipped email templates');

test('an invoice email without a due date has no Due date row and names no date', function (string $code, string $sentence): void {
    $template = emailSandboxEnvironment()->createTemplate((string) file_get_contents(dirname(__DIR__, 4) . "/src/modules/Invoice/templates/email/{$code}.html.twig"), $code);

    expect($template->render(['invoice' => ['due_at' => null]]))->toContain($sentence)->not->toContain('Due date')->not->toContain('%date%')
        ->and($template->render(['invoice' => ['due_at' => '2099-01-05 00:00:00']]))->toContain('Due date');
})->with([
    ['mod_invoice_created', 'A new invoice has been issued'],
    ['mod_invoice_payment_reminder', 'This is a friendly reminder that invoice %number% is unpaid.'],
    ['mod_invoice_card_failed', 'We could not charge your saved payment method'],
]);

test('the preview line of a payment reminder says "is due on" only until the due date has passed', function (string $daysLeft, bool $due): void {
    preg_match('/{%.?block content.?%}((.*?\n)+){%.?endblock.?%}/m', (string) file_get_contents(dirname(__DIR__, 4) . '/src/modules/Invoice/templates/email/mod_invoice_payment_reminder.html.twig'), $mc);
    // The stub of daysleft gives back what it gets, so the due date here is the number of days.
    $html = emailSandboxEnvironment()->createTemplate(ClientFence\Mod\Email\Layout::wrap($mc[1], ClientFence\Mod\Email\Layout::defaults()))->render(['invoice' => ['due_at' => $daysLeft]]);

    expect(str_contains($html, 'Invoice #%number% is due on %due_at%.'))->toBe($due)
        ->and(str_contains($html, 'Payment reminder: invoice #%number%'))->toBe(!$due);
})->with(['in three days' => ['3', true], 'late since yesterday' => ['-1', false]]);

test('ticket emails translate the ticket status', function (string $file): void {
    $twig = emailSandboxEnvironment(static fn (mixed $value, mixed ...$options): string => '[' . $value . ']');
    $template = $twig->createTemplate((string) file_get_contents(dirname(__DIR__, 4) . '/src/modules/' . $file), basename($file));

    expect($template->render(['ticket' => ['status' => 'closed']]))->toContain('[Closed]')
        ->and($template->render(['ticket' => ['status' => 'on_hold']]))->toContain('[Answered]');
})->with([
    'Support/templates/email/mod_support_ticket_open.html.twig', 'Support/templates/email/mod_support_ticket_staff_open.html.twig',
    'Support/templates/email/mod_support_ticket_staff_reply.html.twig', 'Support/templates/email/mod_support_ticket_staff_close.html.twig',
    'Support/templates/email/mod_support_helpdesk_ticket_open.html.twig', 'Staff/templates/email/mod_staff_ticket_open.html.twig',
    'Staff/templates/email/mod_staff_ticket_reply.html.twig',
]);

test('emails of a staff ticket and a staff reply name In Progress', function (string $code): void {
    $twig = emailSandboxEnvironment(static fn (mixed $value, mixed ...$options): string => '[' . $value . ']');
    $template = $twig->createTemplate((string) file_get_contents(dirname(__DIR__, 4) . '/src/modules/Support/templates/email/' . $code . '.html.twig'), $code);

    expect($template->render(['ticket' => ['status' => 'in_progress']]))->toContain('[In Progress]');
})->with(['mod_support_ticket_staff_open', 'mod_support_ticket_staff_reply']);

test('ticket emails carry no link to a ticket page that is closed to the guest', function (string $code): void {
    $template = emailSandboxEnvironment()->createTemplate((string) file_get_contents(dirname(__DIR__, 4) . '/src/modules/Support/templates/email/' . $code . '.html.twig'), $code);
    $ticket = ['id' => 7, 'hash' => 'a1b2c3', 'author' => ['name' => 'Guest', 'role' => 'guest']];

    // An email sent before `viewable` existed (the preview's stored example) keeps its link.
    expect($template->render(['ticket' => $ticket]))->toContain('support/ticket/a1b2c3')
        ->and($template->render(['ticket' => $ticket + ['viewable' => true]]))->toContain('support/ticket/a1b2c3')
        ->and($template->render(['ticket' => $ticket + ['viewable' => false]]))->not->toContain('a1b2c3')->not->toContain('href')->not->toContain('link below')->not->toContain('view the ticket');
})->with(['mod_support_ticket_open', 'mod_support_ticket_staff_open', 'mod_support_ticket_staff_reply', 'mod_support_ticket_staff_close']);

test('the staff reply email shows the reply just posted', function (): void {
    $file = dirname(__DIR__, 4) . '/src/modules/Support/templates/email/mod_support_ticket_staff_reply.html.twig';
    $html = emailSandboxEnvironment()->createTemplate((string) file_get_contents($file), 'reply')
        ->render(['ticket' => ['messages' => [['content' => 'The question'], ['content' => 'The <b>answer</b>']]]]);

    expect($html)->toContain('The &lt;b&gt;answer&lt;/b&gt;')->not->toContain('The question');
});

test('the staff reply template translates the secret notice and links to the ticket without quoting a reply', function (): void {
    $file = PATH_MODS . '/Support/templates/email/mod_support_ticket_staff_reply.html.twig';
    $twig = emailSandboxEnvironment(static fn (mixed $value, mixed ...$options): string => '[' . $value . ']');
    $html = $twig->createTemplate((string) file_get_contents($file), 'secret')
        ->render(['secret_waiting' => true, 'ticket' => ['id' => 10, 'messages' => [['content' => 'Previous message']]]]);

    expect($html)->toContain('[A secret is waiting for you on your ticket]', '[Sign in, open your ticket and select Show to view the secret.]', 'href="support/ticket/10"')
        ->not->toContain('Previous message', 'new reply', 'We have replied');
});

test('ticket emails with a staff message show it as formatted text, with its HTML escaped', function (string $file, array $messages): void {
    $html = emailSandboxEnvironment(null, true)->createTemplate((string) file_get_contents(dirname(__DIR__, 4) . '/src/modules/Support/templates/email/' . $file), $file)
        ->render(['ticket' => ['messages' => $messages]]);

    expect($html)->toContain('<strong>bold part</strong>')->not->toContain('**bold part**')
        ->toContain('&lt;script&gt;')->not->toContain('<script>alert');
})->with([
    'staff reply' => ['mod_support_ticket_staff_reply.html.twig', [['content' => 'The question'], ['content' => "A **bold part**\n\n<script>alert(1)</script>"]]],
    'staff opened' => ['mod_support_ticket_staff_open.html.twig', [['content' => "A **bold part**\n\n<script>alert(1)</script>"]]],
]);

test('ticket emails with a staff message keep its line breaks', function (string $file, array $messages): void {
    $html = emailSandboxEnvironment(null, true)->createTemplate((string) file_get_contents(dirname(__DIR__, 4) . '/src/modules/Support/templates/email/' . $file), $file)
        ->render(['ticket' => ['messages' => $messages]]);

    expect($html)->toContain("Disk Quota: 20 GB<br />\nBandwidth: Unlimited");
})->with([
    'staff reply' => ['mod_support_ticket_staff_reply.html.twig', [['content' => 'The question'], ['content' => "Disk Quota: 20 GB\nBandwidth: Unlimited"]]],
    'staff opened' => ['mod_support_ticket_staff_open.html.twig', [['content' => "Disk Quota: 20 GB\nBandwidth: Unlimited"]]],
]);

test('the staff email about a client\'s reply shows that reply, with its line breaks and its HTML escaped', function (): void {
    $file = dirname(__DIR__, 4) . '/src/modules/Staff/templates/email/mod_staff_ticket_reply.html.twig';
    $html = emailSandboxEnvironment(null, true)->createTemplate((string) file_get_contents($file), 'staff_reply')
        ->render(['ticket' => ['messages' => [['content' => 'Earlier answer'], ['content' => "Line one\nLine two <script>alert(1)</script>"]]]]);

    expect($html)->toContain("Line one<br />\nLine two &lt;script&gt;")->not->toContain('Earlier answer')->not->toContain('<script>alert');
});

test('the staff email about a client\'s reply quotes the client\'s newest message even when staff answered since', function (): void {
    $file = dirname(__DIR__, 4) . '/src/modules/Staff/templates/email/mod_staff_ticket_reply.html.twig';
    $html = emailSandboxEnvironment(null, true)->createTemplate((string) file_get_contents($file), 'staff_reply_race')
        ->render(['ticket' => ['messages' => [
            ['content' => 'First question', 'author' => ['role' => 'client']],
            ['content' => 'The client reply', 'author' => ['role' => 'client']],
            ['content' => 'A staff answer', 'author' => ['role' => 'admin']],
        ]]]);

    expect($html)->toContain('The client reply')->not->toContain('A staff answer')->not->toContain('First question');
});

test('the staff email about a guest\'s reply quotes the guest\'s newest message even when staff answered since', function (): void {
    $file = dirname(__DIR__, 4) . '/src/modules/Staff/templates/email/mod_staff_ticket_reply.html.twig';
    $html = emailSandboxEnvironment(null, true)->createTemplate((string) file_get_contents($file), 'staff_reply_guest')
        ->render(['ticket' => ['messages' => [
            ['content' => 'The guest reply', 'author' => ['role' => 'guest']],
            ['content' => 'A staff answer', 'author' => ['role' => 'admin']],
        ]]]);

    expect($html)->toContain('The guest reply')->not->toContain('A staff answer');
});

test('staff assigned and escalated emails translate the status and priority', function (string $file): void {
    $twig = emailSandboxEnvironment(static fn (mixed $value, mixed ...$options): string => '[' . $value . ']');
    $html = $twig->createTemplate((string) file_get_contents(dirname(__DIR__, 4) . '/src/modules/Staff/templates/email/' . $file), $file)
        ->render(['ticket' => ['status_title' => 'Answered', 'priority_title' => 'High']]);

    expect($html)->toContain('[Answered]')->toContain('[High]');
})->with(['mod_staff_ticket_assigned.html.twig', 'mod_staff_ticket_escalated.html.twig']);

test('the check catches a disallowed filter', function (): void {
    expect(fn () => emailSandboxEnvironment()->createTemplate("{{ 'on_hold'|replace({'_': ' '})|capitalize }}", 'bad')->render([]))
        ->toThrow(Twig\Sandbox\SecurityError::class);
});

test('the failed staff sign-in email shows what failed, the address typed, the IP address and the hostname', function (array $vars, array $shown): void {
    $twig = emailSandboxEnvironment(static fn (mixed $value, array $options = []): string => strtr((string) $value, $options[0] ?? []));
    $html = $twig->createTemplate((string) file_get_contents(dirname(__DIR__, 4) . '/src/modules/Staff/templates/email/mod_staff_clientfence_signin_failed.html.twig'), 'failed')
        ->render($vars + ['attempted_at' => '2026-11-25 08:00:00', 'username' => '<b>x</b>@example.test', 'ip' => '203.0.113.9', 'admin_url' => 'https://billing.example.test/admin/']);

    expect($html)->toContain('2026-11-25 08:00:00')->toContain('&lt;b&gt;x&lt;/b&gt;@example.test')->not->toContain('<b>x</b>')
        ->toContain('href="https://billing.example.test/admin/"');
    foreach ($shown as $text) {
        expect($html)->toContain($text);
    }
})->with([
    'a wrong password, with a reverse name' => [['failed' => 'password', 'hostname' => 'host.example.net'], ['a wrong password or an unknown email address', 'Hostname</td><td style="padding:0 8px 4px;">host.example.net<']],
    'a wrong password, no reverse name' => [['failed' => 'password', 'hostname' => '203.0.113.9'], ['Hostname</td><td style="padding:0 8px 4px;">203.0.113.9<']],
    'a wrong code' => [['failed' => 'code', 'hostname' => 'h', 'login' => ['name' => 'Second Admin', 'email' => 'second@example.test']], ['The password of Second Admin (second@example.test) was right, but the authenticator code was wrong.']],
    'a wrong PIN' => [['failed' => 'pin', 'hostname' => 'h', 'login' => ['name' => 'Second Admin', 'email' => 'second@example.test']], ['The password of Second Admin (second@example.test) was right, but the email PIN was wrong.']],
]);

test('the hosting activation email has the control panel section and hosting wording only when the account offers the sign-in', function (?bool $login, bool $shown): void {
    $file = dirname(__DIR__, 4) . '/src/modules/Servicehosting/templates/email/mod_servicehosting_activated.html.twig';
    $service = ['username' => 'mailuser', 'server' => ['cpanel_url' => 'https://panel.example.test']] + ($login === null ? [] : ['panel_login' => $login]);
    $html = emailSandboxEnvironment()->createTemplate((string) file_get_contents($file), basename($file))->render(['service' => $service]);

    expect(str_contains($html, 'https://panel.example.test'))->toBe($shown)
        ->and(str_contains($html, 'set a new hosting password'))->toBe($shown)
        ->and(str_contains($html, 'Your hosting account is ready'))->toBe($shown)
        ->and(str_contains($html, 'Manage hosting'))->toBe($shown);
})->with([
    'offers the sign-in' => [true, true],
    'no sign-in (a mailbox-only account)' => [false, false],
    'not said (an older caller)' => [null, true],
]);

test('domain emails name the renewal price of the domain page and the domain, not its order (CF-895)', function (string $name): void {
    $file = dirname(__DIR__, 4) . "/src/modules/Servicedomain/templates/email/mod_servicedomain_{$name}.html.twig";
    $replace = static fn (string $text, array $options = []): string => strtr($text, ...($options ?: [[]]));
    $html = emailSandboxEnvironment($replace)->createTemplate((string) file_get_contents($file))->render([
        'service' => ['domain' => 'shop.example'],
        'order' => ['title' => 'Domain shop.example registration', 'period' => '1Y', 'total' => 15.0, 'currency' => 'USD', 'domain_renewal' => ['amount' => 19.38, 'years' => 1, 'free' => false]],
    ]);

    expect($html)->toContain('The domain renews at 19.38 a year.', 'shop.example')->not->toContain('Domain shop.example registration', '15');
})->with(['activated', 'transfer_completed']);

test('invoice emails identify each hosting and domain order without changing other products', function (string $name): void {
    $file = dirname(__DIR__, 4) . "/src/modules/Invoice/templates/email/mod_invoice_{$name}.html.twig";
    $template = emailSandboxEnvironment()->createTemplate((string) file_get_contents($file));
    $orders = [
        ['id' => 11, 'product_type' => 'hosting', 'product_name' => 'Starter', 'title' => 'Starter for first.example'],
        ['id' => 12, 'product_type' => 'hosting', 'product_name' => 'Starter', 'title' => 'Starter'],
        ['id' => 13, 'product_type' => 'domain', 'product_name' => 'Domain', 'title' => 'Domain shop.example registration'],
        ['id' => 14, 'product_type' => 'hosting', 'product_name' => 'No matching line'],
        ['id' => 15, 'product_name' => 'Unknown type'],
    ];
    $lines = [
        ['type' => 'order', 'order_id' => 13, 'title' => 'Domain shop.example renewal'],
        ['type' => 'order', 'order_id' => 12, 'title' => 'Starter (second.example)'],
        ['type' => 'order', 'order_id' => 15, 'title' => 'Other line description'],
        ['type' => 'custom', 'order_id' => null, 'title' => 'Manual charge'],
        ['type' => 'order', 'order_id' => 11, 'title' => 'Starter for first.example'],
    ];
    foreach (['custom', 'license', 'vps', 'dnshosting', 'downloadable', 'addon', 'apikey'] as $i => $type) {
        $orders[] = ['id' => 20 + $i, 'product_type' => $type, 'product_name' => "Product $i", 'title' => 'Private order title'];
        $lines[] = ['type' => 'order', 'order_id' => 20 + $i, 'title' => 'Other line description'];
    }
    $html = $template->render(['invoice' => ['orders' => $orders, 'lines' => $lines]]);
    expect($html)->toMatch('/#11[^<]*first\.example/')->toContain('#12 &middot; Starter (second.example)')
        ->toMatch('/#13[^<]*shop\.example renewal/')
        ->toContain('#14 &middot; No matching line', '#15 &middot; Unknown type')
        ->not->toContain('Private order title', 'Other line description', 'Manual charge');
    foreach (range(0, 6) as $i) {
        expect($html)->toContain('#' . (20 + $i) . ' &middot; Product ' . $i);
    }
})->with(['created', 'paid', 'payment_reminder', 'due_after', 'card_failed']);

test('the failed card email quotes the provider reply on its own escaped line, on the reading side, only when there is one', function (): void {
    $file = dirname(__DIR__, 4) . '/src/modules/Invoice/templates/email/mod_invoice_card_failed.html.twig';
    $template = emailSandboxEnvironment()->createTemplate((string) file_get_contents($file));
    $reason = 'PayPal refused the payment. PayPal’s reply: “<b>Declined</b> (10417)”';

    $ltr = $template->render(['reason' => $reason]);
    expect($ltr)->toContain('for invoice %number%.</p>')
        ->toContain('border-left:3px solid #d1d5db; color:#6b7280; font-size:14px; font-style:italic; line-height:1.55;">PayPal refused the payment. PayPal’s reply: “&lt;b&gt;Declined&lt;/b&gt; (10417)”</p>')
        ->not->toContain('<b>Declined</b>');
    expect($template->render(['reason' => $reason, 'dir' => 'rtl']))->toContain('padding:2px 12px 2px 0; border-right:3px solid #d1d5db;');
    expect($template->render(['reason' => '']))->not->toContain('#d1d5db');
});
