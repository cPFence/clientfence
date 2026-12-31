<?php

declare(strict_types=1);

/**
 * ClientFence: ticket email import (Support\MailImport) and the email reader (Support\Mail\MimeMessage):
 * parsing, quote cutting, ticket numbers, auto-replies, spam lists and the WHMCS-style rules of
 * decide() on an in-memory SQLite copy of the tables they read.
 */

use ClientFence\Mod\Support\MailImport;
use ClientFence\Mod\Support\Mail\ImapClient;
use ClientFence\Mod\Support\Mail\MailException;
use ClientFence\Mod\Support\Mail\MimeMessage;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

function mailImportEmail(string $from, string $subject, string $body, array $headers = []): string
{
    $lines = ['From: ' . $from, 'To: tickets@clientfence.test', 'Subject: ' . $subject, 'Message-ID: <' . md5($from . $subject . $body) . '@test>'];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }

    return implode("\r\n", $lines) . "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . $body;
}

function mailImportDb(): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, first_name TEXT, last_name TEXT, email_scope TEXT NOT NULL DEFAULT \'\', status TEXT)',
        'CREATE TABLE client_user (id INTEGER PRIMARY KEY, email TEXT, first_name TEXT, last_name TEXT, status TEXT, own_client_id INTEGER)',
        'CREATE TABLE client_user_account (id INTEGER PRIMARY KEY, user_id INTEGER, client_id INTEGER, owner INTEGER, permissions TEXT)',
        'CREATE TABLE support_helpdesk (id INTEGER PRIMARY KEY, name TEXT, email TEXT, can_reopen INTEGER)',
        'CREATE TABLE support_ticket (id INTEGER PRIMARY KEY, support_helpdesk_id INTEGER, client_id INTEGER, author_email TEXT, status TEXT)',
        'CREATE TABLE admin (id INTEGER PRIMARY KEY, email TEXT)',
        'CREATE TABLE ' . MailImport::MAILBOX_TABLE . " (helpdesk_id INTEGER PRIMARY KEY, enabled INTEGER, host TEXT, port INTEGER, encryption TEXT, verify_tls INTEGER, username TEXT, password TEXT, folder TEXT, clients_only INTEGER DEFAULT 0, replies_only INTEGER DEFAULT 0, max_per_run INTEGER, last_run_at TEXT, last_ok INTEGER, last_result TEXT, processing_uid INTEGER, processing_tries INTEGER DEFAULT 0, updated_at TEXT)",
        'CREATE TABLE ' . MailImport::LOG_TABLE . " (id INTEGER PRIMARY KEY AUTOINCREMENT, helpdesk_id INTEGER, created_at TEXT, from_email TEXT, from_name TEXT, to_email TEXT, subject TEXT, message_id TEXT, status TEXT, note TEXT, ticket_id INTEGER, raw BLOB, imported_by INTEGER, imported_at TEXT)",
    ] as $sql) {
        $db->executeStatement($sql);
    }
    $db->insert('client', ['id' => 5, 'email' => 'alice@client.test', 'status' => 'active']);
    $db->insert('client', ['id' => 6, 'email' => 'bob@client.test', 'status' => 'active']);
    $db->insert('client_user', ['id' => 1, 'email' => 'dev@agency.test', 'first_name' => 'Dana', 'last_name' => 'Dev', 'status' => 'active']);
    $db->insert('client_user_account', ['user_id' => 1, 'client_id' => 5, 'owner' => 0, 'permissions' => 'invoices,tickets']);
    $db->insert('client_user', ['id' => 2, 'email' => 'billing@agency.test', 'first_name' => 'Bill', 'last_name' => 'Ing', 'status' => 'active']);
    $db->insert('client_user_account', ['user_id' => 2, 'client_id' => 5, 'owner' => 0, 'permissions' => 'invoices']);
    $db->insert('support_helpdesk', ['id' => 1, 'name' => 'Support', 'email' => 'support@clientfence.test', 'can_reopen' => 1]);
    $db->insert('support_helpdesk', ['id' => 2, 'name' => 'Sales', 'email' => 'sales@clientfence.test', 'can_reopen' => 0]);
    $db->insert('support_ticket', ['id' => 12, 'support_helpdesk_id' => 1, 'client_id' => 5, 'author_email' => null, 'status' => 'open']);
    $db->insert('support_ticket', ['id' => 13, 'support_helpdesk_id' => 1, 'client_id' => null, 'author_email' => 'guest@else.test', 'status' => 'closed']);
    $db->insert('support_ticket', ['id' => 14, 'support_helpdesk_id' => 2, 'client_id' => 5, 'author_email' => null, 'status' => 'closed']);
    $db->insert('admin', ['id' => 1, 'email' => 'staff@clientfence.test']);
    $db->insert(MailImport::MAILBOX_TABLE, ['helpdesk_id' => 1, 'enabled' => 1, 'username' => 'tickets@clientfence.test', 'folder' => 'INBOX']);

    return $db;
}

function mailImportContainer(Connection $db, array $config = [], bool $guestTickets = true): Pimple\Container
{
    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di['em'] = $em;
    $di['mod_config'] = $di->protect(fn (string $mod): array => $mod === 'support' ? $config : []);
    $support = Mockery::mock();
    $support->shouldReceive('guestTicketsEnabled')->andReturn($guestTickets);
    $system = Mockery::mock();
    $system->shouldReceive('getParamValue')->with('company_email')->andReturn('hello@clientfence.test');
    $di['mod_service'] = $di->protect(fn (string $mod): ?object => match ($mod) {
        'support' => $support,
        'system' => $system,
        default => null,
    });

    return $di;
}

function mailImportDecide(Connection $db, string $raw, int $helpdeskId = 1, array $config = [], bool $guestTickets = true, bool $anyway = false): array
{
    return MailImport::decide(mailImportContainer($db, $config, $guestTickets), MimeMessage::parse($raw), $helpdeskId, $anyway);
}

test('the reader decodes headers, parameters, parts and HTML', function (): void {
    $raw = "From: =?UTF-8?B?w4VsaWNl?= <Alice@Client.TEST>\r\nTo: \"Support, Team\" <support@clientfence.test>, other@x.test\r\n"
        . "Subject: =?ISO-8859-1?Q?Gr=F6=DFe?= [Ticket #12]\r\nContent-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n"
        . "--b1\r\nContent-Type: multipart/alternative; boundary=b2\r\n\r\n"
        . "--b2\r\nContent-Type: text/plain; charset=iso-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nH=E9llo\r\n"
        . "--b2\r\nContent-Type: text/html\r\n\r\n<p>ignored</p>\r\n--b2--\r\n"
        . "--b1\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename*=UTF-8''r%C3%A9sum%C3%A9.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . base64_encode('%PDF-1.4') . "\r\n--b1--\r\n";
    $message = MimeMessage::parse($raw);

    expect($message->from)->toBe(['email' => 'alice@client.test', 'name' => 'Ålice'])
        ->and($message->to)->toBe([['email' => 'support@clientfence.test', 'name' => 'Support, Team'], ['email' => 'other@x.test', 'name' => '']])
        ->and($message->subject)->toBe('Größe [Ticket #12]')
        ->and($message->text)->toBe('Héllo')
        ->and($message->attachments)->toBe([['name' => 'résumé.pdf', 'mime' => 'application/pdf', 'content' => '%PDF-1.4', 'inline' => false]])
        ->and(MimeMessage::htmlToText('<style>p{}</style><div>One<br>Two</div><p>A &amp; B</p><script>x()</script>'))->toBe("One\nTwo\nA & B");

    // An HTML-only email gives its text; nesting is limited.
    $html = MimeMessage::parse("From: a@b.test\r\nContent-Type: text/html\r\n\r\n<p>Hi <b>there</b></p>");
    expect($html->text)->toBe('Hi there');
    $deep = "From: a@b.test\r\n";
    for ($i = 0; $i < 30; ++$i) {
        $deep .= "Content-Type: multipart/mixed; boundary=x{$i}\r\n\r\n--x{$i}\r\n";
    }
    expect(MimeMessage::parse($deep . "Content-Type: text/plain\r\n\r\ndeep")->text)->toBe('');
});

test('the body continues after an inline picture without including text attachments', function (): void {
    $raw = "Content-Type: multipart/mixed; boundary=b\r\n\r\n"
        . "--b\r\nContent-Type: multipart/alternative; boundary=a\r\n\r\n"
        . "--a\r\nContent-Type: text/plain\r\n\r\nBefore\r\n"
        . "--a\r\nContent-Type: text/plain; format=flowed\r\n\r\nOther version\r\n"
        . "--a\r\nContent-Type: text/html\r\n\r\n<b>Before</b><img src=\"cid:picture\">\r\n--a--\r\n"
        . "--b\r\nContent-Type: image/png\r\nContent-ID: <picture>\r\n\r\nimage\r\n"
        . "--b\r\nContent-Type: text/plain\r\n\r\nAfter\r\n"
        . "--b\r\nContent-Type: text/html\r\n\r\n<b>After</b>\r\n"
        . "--b\r\nContent-Type: text/plain; name=notes.txt\r\n\r\nNotes\r\n"
        . "--b\r\nContent-Type: text/html\r\nContent-Disposition: attachment\r\n\r\nFile\r\n--b--\r\n";
    $message = MimeMessage::parse($raw);

    expect($message->text)->toBe("Before\n\nAfter")
        ->and(MimeMessage::htmlToText($message->html))->toBe("Before\n\nAfter")
        ->and(array_column($message->attachments, 'content'))->toBe(['image', 'Notes', 'File']);
});

test('only images referenced by Content-ID in the body are inline', function (): void {
    ob_start();
    imagepng(imagecreatetruecolor(16, 16));
    $png = (string) ob_get_clean();
    $encoded = base64_encode($png);
    $raw = "Content-Type: multipart/related; boundary=related\r\n\r\n"
        . "--related\r\nContent-Type: text/html\r\n\r\n<img src=\"cid:logo@example.test.preview\"><img src=\"cid:icon%40example.test\">\r\n"
        . "--related\r\nContent-Type: image/png; name=logo.png\r\nContent-ID: <logo@example.test.preview>\r\nContent-Transfer-Encoding: base64\r\n\r\n$encoded\r\n"
        . "--related\r\nContent-Type: image/png; name=icon.png\r\nContent-ID: <icon@example.test>\r\nContent-Transfer-Encoding: base64\r\n\r\n$encoded\r\n"
        . "--related\r\nContent-Type: image/png\r\nContent-Disposition: inline; filename=photo.png\r\nContent-ID: <logo@example.test>\r\nContent-Transfer-Encoding: base64\r\n\r\n$encoded\r\n"
        . "--related--\r\n";

    expect(MimeMessage::parse($raw)->attachments)->toBe([
        ['name' => 'logo.png', 'mime' => 'image/png', 'content' => $png, 'inline' => true],
        ['name' => 'icon.png', 'mime' => 'image/png', 'content' => $png, 'inline' => true],
        ['name' => 'photo.png', 'mime' => 'image/png', 'content' => $png, 'inline' => false],
    ]);
});

test('the reader preserves text after unclosed HTML tags and removes closed blocks', function (): void {
    $header = "Content-Type: text/html\r\n\r\n";
    $raw = $header . str_repeat('<script>', 51_200) . '<style>hidden';
    $start = hrtime(true);
    $message = MimeMessage::parse($raw);
    expect(hrtime(true) - $start)->toBeLessThan(1_000_000_000)
        ->and($message->text)->toBe('hidden');

    $normal = MimeMessage::parse($header . '<p>Hi</p><script>x()</script><style>p{}</style><p>there</p>');
    $invoice = MimeMessage::parse($header . '<head><meta charset=utf-8><body><p>My invoice is missing.</p>');
    expect($normal->text)->toBe("Hi\nthere")
        ->and($invoice->text)->toBe('My invoice is missing.');
});

test('HTML-only replies keep web addresses once and still cut the quoted email', function (): void {
    $message = MimeMessage::parse("Content-Type: text/html\r\n\r\n"
        . '<a href="https://files.test/log?a=1&amp;b=2"><b>Download</b></a><br>'
        . "<a href='http://files.test/image'><img src='cid:photo'></a><br>"
        . '<a href="https://files.test/">files.test</a> <a href="mailto:me@example.test">Email</a><br>'
        . 'On Tuesday, <a href="mailto:help@example.test">Support</a> wrote:<br>'
        . '<a href="https://example.test/old">Old message</a>');

    expect(MailImport::stripQuoted($message->text, MailImport::BREAK_LINES))
        ->toBe("Download (https://files.test/log?a=1&b=2)\nhttp://files.test/image\nfiles.test Email");
});

test('quoted earlier messages are cut', function (): void {
    $lines = MailImport::BREAK_LINES;

    expect(MailImport::stripQuoted("Thanks, fixed now.\n\n====== Please reply above this line ======\nTicket Replied", $lines))->toBe('Thanks, fixed now.')
        ->and(MailImport::stripQuoted("Yes please.\n\nOn Tue, 14 Oct 2026 at 10:00, Example Support <support@x.test>\nwrote:\n> old text", $lines))->toBe('Yes please.')
        ->and(MailImport::stripQuoted("Done\r\n\nFrom: Support <s@x.test>\nSent: Tuesday\nold", $lines))->toBe('Done')
        ->and(MailImport::stripQuoted("Answer\n> quoted\n>more\n", $lines))->toBe('Answer')
        ->and(MailImport::stripQuoted("Line one\n> not trailing\nLine three", $lines))->toBe("Line one\n> not trailing\nLine three")
        ->and(MailImport::breakLines(['mail_break_lines' => "\n  *****  \n"]))->toBe(['*****'])
        ->and(MailImport::breakLines(['mail_break_lines' => '']))->toBe(MailImport::BREAK_LINES);
});

test('a too long email is shortened to fit a ticket message', function (): void {
    $short = MailImport::shorten(str_repeat('ب', 1000));
    $long = MailImport::shorten(str_repeat('ب', 300000));

    expect($short)->toBe(str_repeat('ب', 1000))
        ->and(mb_strlen($long))->toBeLessThan(ClientFence\Mod\Support\SupportTicketValidator::MAX_CONTENT - 1900)
        ->and($long)->toEndWith('[The email was longer and has been shortened.]');
    expect(fn () => ClientFence\Mod\Support\SupportTicketValidator::validateContent(str_repeat('x', 100001)))
        ->toThrow(ClientFence\InformationException::class);
});

test('ticket numbers, auto-replies and spam lists are recognised', function (): void {
    expect(MailImport::ticketIdFromSubject('Re: [Company] [Ticket #12] Hosting down'))->toBe(12)
        ->and(MailImport::ticketIdFromSubject('RE: [Ticket ID: 345] old WHMCS'))->toBe(345)
        ->and(MailImport::ticketIdFromSubject('Ticket 12 please'))->toBeNull();

    $auto = static fn (array $headers): bool => MailImport::isAutoReply(MimeMessage::parse(mailImportEmail('a@b.test', 's', 'x', $headers)));
    expect($auto(['Auto-Submitted' => 'auto-replied']))->toBeTrue()
        ->and($auto(['Auto-Submitted' => 'no']))->toBeFalse()
        ->and($auto(['Precedence' => 'bulk']))->toBeTrue()
        ->and($auto(['X-Autoreply' => 'yes']))->toBeTrue()
        ->and($auto([]))->toBeFalse();

    $settings = MailImport::DEFAULTS + [];
    $settings['mail_block_senders'] = "spam@bad.test\n@junk.test\nevil.test";
    $settings['mail_block_subjects'] = 'Cheap pills';
    $settings['mail_block_phrases'] = 'crypto offer';
    $spam = static fn (string $from, string $subject = 'Hello', string $body = 'Hi') => MailImport::spamMatch($settings, MimeMessage::parse(mailImportEmail($from, $subject, $body)));
    expect($spam('spam@bad.test'))->not->toBeNull()
        ->and($spam('x@junk.test'))->not->toBeNull()
        ->and($spam('x@evil.test'))->not->toBeNull()
        ->and($spam('x@notevil.test'))->toBeNull()
        ->and($spam('ok@fine.test', 'CHEAP PILLS here'))->not->toBeNull()
        ->and($spam('ok@fine.test', 'Hello', 'A Crypto Offer for you'))->not->toBeNull()
        ->and($spam('ok@fine.test'))->toBeNull();
});

test('replies reach their ticket only from the people on it', function (): void {
    $db = mailImportDb();

    expect(mailImportDecide($db, mailImportEmail('Alice@client.test', 'Re: [Ticket #12] Down', 'ok')))
        ->toMatchArray(['status' => MailImport::REPLIED, 'ticket_id' => 12, 'client_id' => 5])
        ->not->toHaveKey('user');
    // An authorized user with ticket access replies as themself; one without it is blocked.
    expect(mailImportDecide($db, mailImportEmail('dev@agency.test', 'Re: [Ticket #12] Down', 'ok')))
        ->toMatchArray(['status' => MailImport::REPLIED, 'client_id' => 5, 'user' => ['user_id' => 1, 'email' => 'dev@agency.test', 'first_name' => 'Dana', 'last_name' => 'Dev', 'client_id' => 5, 'owner' => 0, 'permissions' => 'invoices,tickets']]);
    expect(mailImportDecide($db, mailImportEmail('billing@agency.test', 'Re: [Ticket #12] Down', 'ok'))['status'])->toBe(MailImport::BLOCKED_SENDER)
        ->and(mailImportDecide($db, mailImportEmail('bob@client.test', 'Re: [Ticket #12] Down', 'ok'))['status'])->toBe(MailImport::BLOCKED_SENDER);
    // Allow insecure imports: anyone, marked as not on the ticket.
    expect(mailImportDecide($db, mailImportEmail('bob@client.test', 'Re: [Ticket #12] Down', 'ok'), 1, ['mail_insecure_imports' => '1']))
        ->toMatchArray(['status' => MailImport::REPLIED, 'stranger' => true]);
    // A closed guest ticket reopens for its guest unless email reopening is prevented.
    expect(mailImportDecide($db, mailImportEmail('guest@else.test', 'Re: [Ticket #13] Q', 'more'))['status'])->toBe(MailImport::REPLIED)
        ->and(mailImportDecide($db, mailImportEmail('guest@else.test', 'Re: [Ticket #13] Q', 'more'), 1, ['mail_prevent_reopen' => '1'])['status'])->toBe(MailImport::REJECTED_CLOSED)
        // ... and always in a help desk where clients cannot reopen tickets.
        ->and(mailImportDecide($db, mailImportEmail('alice@client.test', 'Re: [Ticket #14] Q', 'more'))['status'])->toBe(MailImport::REJECTED_CLOSED);
    // An unknown ticket number is a new ticket.
    expect(mailImportDecide($db, mailImportEmail('alice@client.test', 'Re: [Ticket #999] Q', 'x')))->toMatchArray(['status' => MailImport::IMPORTED, 'ticket_id' => null, 'client_id' => 5]);
});

test('an account owner can reply by email as an authorized user of the account a ticket moved to', function (): void {
    $db = mailImportDb();
    $db->update('client', ['first_name' => 'Alice', 'last_name' => 'Owner'], ['id' => 5]);
    $db->insert('client_user', ['id' => 3, 'email' => 'owner-5@clientfence.invalid', 'first_name' => '', 'last_name' => '', 'status' => 'active', 'own_client_id' => 5]);
    $db->insert('client_user_account', ['user_id' => 3, 'client_id' => 6, 'owner' => 0, 'permissions' => 'tickets']);
    $db->update('support_ticket', ['client_id' => 6], ['id' => 12]);
    $db->insert('support_ticket', ['id' => 15, 'support_helpdesk_id' => 1, 'client_id' => 5, 'status' => 'open']);
    $decide = static fn (string $subject): array => mailImportDecide($db, mailImportEmail('Alice@client.test', $subject, 'More details'));

    expect($decide('Re: [Ticket #12] Help'))->toMatchArray([
        'status' => MailImport::REPLIED,
        'ticket_id' => 12,
        'client_id' => 6,
        'user' => ['user_id' => 3, 'email' => 'alice@client.test', 'first_name' => 'Alice', 'last_name' => 'Owner', 'client_id' => 6, 'owner' => 0, 'permissions' => 'tickets'],
    ]);
    expect($decide('Help'))->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 5])->not->toHaveKey('user');
    expect($decide('Re: [Ticket #15] Help'))->toMatchArray(['status' => MailImport::REPLIED, 'ticket_id' => 15, 'client_id' => 5])->not->toHaveKey('user');

    $db->update('client_user_account', ['permissions' => 'invoices'], ['user_id' => 3]);
    expect($decide('Re: [Ticket #12] Help')['status'])->toBe(MailImport::BLOCKED_SENDER);
});

test('CC senders can reply only to the ticket that includes them', function (): void {
    $db = mailImportDb();
    $db->executeStatement('CREATE TABLE support_ticket_cc (ticket_id INTEGER, email TEXT, PRIMARY KEY (ticket_id, email))');
    $db->executeStatement('CREATE TABLE support_ticket_author (message_id INTEGER PRIMARY KEY, ticket_id INTEGER, client_id INTEGER, user_id INTEGER, name TEXT, created_at TEXT)');
    $di = mailImportContainer($db, ['mail_insecure_imports' => '0']);
    $sender = 'team@agency.test';
    $db->insert('support_ticket_cc', ['ticket_id' => 12, 'email' => $sender]);
    $message = MimeMessage::parse(mailImportEmail($sender, 'Re: [Ticket #12] Down', 'Reply'));
    $decision = MailImport::decide($di, $message, 1);
    expect($decision)->toMatchArray(['status' => MailImport::REPLIED, 'ticket_id' => 12, 'client_id' => 5]);
    (new ReflectionMethod(MailImport::class, 'finish'))->invoke(null, $di, $message, $decision, 5, 12, 40);
    expect($db->fetchAssociative('SELECT user_id, name FROM support_ticket_author WHERE message_id = 40'))->toBe(['user_id' => 0, 'name' => $sender]);

    $guestReply = MimeMessage::parse(mailImportEmail($sender, 'Re: [Ticket #13] Question', 'Reply'));
    $db->insert('support_ticket_cc', ['ticket_id' => 13, 'email' => $sender]);
    expect(MailImport::decide($di, $guestReply, 1)['status'])->toBe(MailImport::BLOCKED_SENDER);
});

test('a CC sender is available to staff notifications only during the imported reply', function (): void {
    $di = Tests\Helpers\container();
    $di['db']->allows('getExistingModelById')->andReturn(new Model_Client());
    $support = Mockery::mock(ClientFence\Mod\Support\Service::class);
    $ticket = new ClientFence\Mod\Support\Entity\SupportTicket();
    Tests\Helpers\setEntityId($ticket, 12);
    $support->allows('getTicketById')->with(12)->andReturn($ticket);
    $support->expects('ticketReply')->andReturnUsing(function (): int {
        expect(MailImport::replyAuthor())->toBe('team@agency.test (' . __trans('CC') . ')');

        return 40;
    });

    $message = MimeMessage::parse(mailImportEmail('team@agency.test', 'Re: [Ticket #12] Down', 'Reply'));
    $decision = ['status' => MailImport::REPLIED, 'ticket_id' => 12, 'cc_sender' => $message->from['email']];
    (new ReflectionMethod(MailImport::class, 'create'))->invoke(null, $di, $support, $message, $decision, 'Reply', 5);
    expect(MailImport::replyAuthor())->toBeNull();
});

test('a reply to a merged ticket goes to the ticket it was merged into', function (): void {
    $db = mailImportDb();
    $db->executeStatement('CREATE TABLE ' . ClientFence\Mod\Support\TicketMerge::TABLE . ' (ticket_id INTEGER PRIMARY KEY, merged_into INTEGER, access_hash TEXT, subject TEXT, merged_by INTEGER, merged_at TEXT)');
    $db->insert(ClientFence\Mod\Support\TicketMerge::TABLE, ['ticket_id' => 11, 'merged_into' => 12, 'subject' => 'Old', 'merged_at' => '2026-10-16 10:00:00']);

    expect(mailImportDecide($db, mailImportEmail('alice@client.test', 'Re: [Ticket #11] Old', 'ok')))
        ->toMatchArray(['status' => MailImport::REPLIED, 'ticket_id' => 12, 'client_id' => 5]);
});

test('new tickets follow the help desk rules', function (): void {
    $db = mailImportDb();

    expect(mailImportDecide($db, mailImportEmail('alice@client.test', 'Help', 'x')))->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 5, 'helpdesk_id' => 1])
        ->and(mailImportDecide($db, mailImportEmail('dev@agency.test', 'Help', 'x')))->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 5])
        ->and(mailImportDecide($db, mailImportEmail('Stranger <new@else.test>', 'Help', 'x')))->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 0])
        // Guest tickets off (Support settings) or a clients-only help desk: refused.
        ->and(mailImportDecide($db, mailImportEmail('new@else.test', 'Help', 'x'), 1, [], false)['status'])->toBe(MailImport::REJECTED_CLIENTS_ONLY);

    $db->update(MailImport::MAILBOX_TABLE, ['clients_only' => 1], ['helpdesk_id' => 1]);
    expect(mailImportDecide($db, mailImportEmail('new@else.test', 'Help', 'x'))['status'])->toBe(MailImport::REJECTED_CLIENTS_ONLY)
        ->and(mailImportDecide($db, mailImportEmail('alice@client.test', 'Help', 'x'))['status'])->toBe(MailImport::IMPORTED)
        // Staff import it anyway.
        ->and(mailImportDecide($db, mailImportEmail('new@else.test', 'Help', 'x'), 1, [], true, true))->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 0]);

    $db->update(MailImport::MAILBOX_TABLE, ['replies_only' => 1], ['helpdesk_id' => 1]);
    expect(mailImportDecide($db, mailImportEmail('alice@client.test', 'Help', 'x'))['status'])->toBe(MailImport::REJECTED_REPLIES_ONLY)
        ->and(mailImportDecide($db, mailImportEmail('alice@client.test', 'Re: [Ticket #12] Help', 'x'))['status'])->toBe(MailImport::REPLIED);
});

test('loops, own addresses, auto-replies, spam and duplicates are blocked first', function (): void {
    $db = mailImportDb();

    expect(mailImportDecide($db, mailImportEmail('support@clientfence.test', 'New ticket', 'x'))['status'])->toBe(MailImport::BLOCKED_OWN)
        ->and(mailImportDecide($db, mailImportEmail('staff@clientfence.test', 'Re: [Ticket #12]', 'x'))['status'])->toBe(MailImport::BLOCKED_OWN)
        ->and(mailImportDecide($db, mailImportEmail('hello@clientfence.test', 'x', 'x'))['status'])->toBe(MailImport::BLOCKED_OWN)
        ->and(mailImportDecide($db, mailImportEmail('alice@client.test', 'Out of office', 'x', ['Auto-Submitted' => 'auto-replied']))['status'])->toBe(MailImport::BLOCKED_AUTO)
        ->and(mailImportDecide($db, mailImportEmail('alice@client.test', 'Win', 'x'), 1, ['mail_block_subjects' => 'win'])['status'])->toBe(MailImport::BLOCKED_SPAM)
        ->and(mailImportDecide($db, "Subject: none\r\n\r\nno sender")['status'])->toBe(MailImport::FAILED);

    // The 3rd email in 15 minutes with a limit of 2 is blocked; older ones do not count.
    $db->insert(MailImport::LOG_TABLE, ['from_email' => 'alice@client.test', 'created_at' => date('Y-m-d H:i:s', time() - 60), 'status' => 'imported', 'message_id' => 'a']);
    $db->insert(MailImport::LOG_TABLE, ['from_email' => 'alice@client.test', 'created_at' => date('Y-m-d H:i:s', time() - 3600), 'status' => 'imported', 'message_id' => 'b']);
    expect(mailImportDecide($db, mailImportEmail('alice@client.test', 'Help', 'x'), 1, ['mail_reply_limit' => '2'])['status'])->toBe(MailImport::IMPORTED);
    $db->insert(MailImport::LOG_TABLE, ['from_email' => 'alice@client.test', 'created_at' => date('Y-m-d H:i:s', time() - 30), 'status' => 'imported', 'message_id' => 'c']);
    expect(mailImportDecide($db, mailImportEmail('alice@client.test', 'Help', 'x'), 1, ['mail_reply_limit' => '2'])['status'])->toBe(MailImport::BLOCKED_LOOP);

    // The same Message-ID imported before.
    $raw = mailImportEmail('bob@client.test', 'Once', 'x');
    $db->insert(MailImport::LOG_TABLE, ['from_email' => 'other@x.test', 'created_at' => date('Y-m-d H:i:s'), 'status' => 'replied', 'message_id' => trim(MimeMessage::parse($raw)->header('message-id'), '<>')]);
    expect(mailImportDecide($db, $raw)['status'])->toBe(MailImport::DUPLICATE);
});

test('the log lists entries without their copies and survives a missing table', function (): void {
    $db = mailImportDb();
    $db->insert(MailImport::LOG_TABLE, ['helpdesk_id' => 1, 'from_email' => 'a@x.test', 'created_at' => '2026-10-15 10:00:00', 'status' => 'replied', 'ticket_id' => 12, 'message_id' => '1']);
    $db->insert(MailImport::LOG_TABLE, ['helpdesk_id' => 1, 'from_email' => 'b@x.test', 'created_at' => '2026-10-15 11:00:00', 'status' => 'blocked_sender', 'raw' => gzcompress('raw'), 'message_id' => '2']);
    $di = mailImportContainer($db);

    $all = MailImport::getLog($di, 'all', 1, 25);
    expect($all['total'])->toBe(2)
        ->and($all['list'][0])->toMatchArray(['from_email' => 'b@x.test', 'helpdesk_name' => 'Support', 'has_copy' => true, 'imported' => false])
        ->and($all['list'][0])->not->toHaveKey('raw')
        ->and(MailImport::getLog($di, 'imported', 1, 25)['list'][0]['from_email'])->toBe('a@x.test')
        ->and(MailImport::getLog($di, 'not_imported', 1, 25)['total'])->toBe(1)
        ->and(MailImport::getLog(mailImportContainer(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])), 'all', 1, 25)['total'])->toBe(0);
});

test('mailbox settings are checked and the password never comes back', function (): void {
    $db = mailImportDb();
    $di = mailImportContainer($db);
    $crypt = Mockery::mock();
    $crypt->shouldReceive('encrypt')->andReturnUsing(fn (string $p): string => 'enc:' . strrev($p));
    $di['crypt'] = $crypt;

    MailImport::saveMailbox($di, 2, ['enabled' => '1', 'host' => 'mail.example.com', 'port' => '993', 'encryption' => 'ssl', 'verify_tls' => '1', 'username' => 'sales@x.test', 'password' => 's3cret', 'folder' => '', 'max_per_run' => '10']);
    $view = MailImport::mailboxForStaff($di, 2);
    expect($view)->toMatchArray(['enabled' => true, 'host' => 'mail.example.com', 'folder' => 'INBOX', 'has_password' => true, 'max_per_run' => 10])
        ->and($view)->not->toHaveKey('password')
        ->and($db->fetchOne('SELECT password FROM ' . MailImport::MAILBOX_TABLE . ' WHERE helpdesk_id = 2'))->toBe('enc:terc3s');

    // An empty password keeps the saved one for the same server and user.
    MailImport::saveMailbox($di, 2, ['enabled' => '1', 'host' => 'mail.example.com', 'port' => '993', 'encryption' => 'ssl', 'username' => 'sales@x.test', 'password' => '']);
    expect($db->fetchOne('SELECT password FROM ' . MailImport::MAILBOX_TABLE . ' WHERE helpdesk_id = 2'))->toBe('enc:terc3s')
        ->and(MailImport::mailboxForStaff($di, 2)['verify_tls'])->toBeFalse();

    // Another server or user needs the password again: the saved one is never sent elsewhere.
    $mailbox = ['enabled' => '1', 'host' => 'mail.example.com', 'port' => '993', 'encryption' => 'ssl', 'username' => 'sales@x.test', 'password' => ''];
    foreach ([['host' => 'evil.example.net'], ['port' => '143'], ['encryption' => 'none'], ['username' => 'other@x.test']] as $change) {
        expect(fn () => MailImport::saveMailbox($di, 2, array_merge($mailbox, $change)))->toThrow(ClientFence\InformationException::class, 'Enter the password again');
    }
    MailImport::saveMailbox($di, 2, array_merge($mailbox, ['host' => 'imap.example.net', 'password' => 'n3w']));
    expect($db->fetchOne('SELECT password FROM ' . MailImport::MAILBOX_TABLE . ' WHERE helpdesk_id = 2'))->toBe('enc:w3n');

    expect(fn () => MailImport::saveMailbox($di, 3, ['port' => '993']))->toThrow(ClientFence\InformationException::class, 'Help desk not found')
        ->and(fn () => MailImport::saveMailbox($di, 2, ['host' => 'bad host/x', 'port' => '993']))->toThrow(ClientFence\InformationException::class, 'host')
        ->and(fn () => MailImport::saveMailbox($di, 2, ['host' => 'x', 'port' => '993', 'encryption' => 'rot13']))->toThrow(ClientFence\InformationException::class, 'encryption')
        ->and(fn () => MailImport::saveMailbox($di, 2, ['host' => 'x', 'port' => '993', 'username' => "a\r\nLOGOUT"]))->toThrow(ClientFence\InformationException::class, 'line breaks')
        ->and(fn () => MailImport::saveMailbox($di, 1, ['enabled' => '1', 'host' => '', 'port' => '993']))->toThrow(ClientFence\InformationException::class, 'before turning');
});

test('IMAP strings are quoted and cannot carry a second command', function (): void {
    expect(ImapClient::quote('pa"ss\\word'))->toBe('"pa\\"ss\\\\word"')
        ->and(fn () => ImapClient::quote("x\r\nB1 DELETE INBOX"))->toThrow(MailException::class)
        ->and(fn () => (new ImapClient(2))->connect('127.0.0.1', 1, 'none'))->toThrow(MailException::class, 'Could not connect');
});

test('ticket emails use the public address and name of the help desk importing the mailbox', function (): void {
    $db = mailImportDb();
    $di = mailImportContainer($db);

    expect(MailImport::sender($di, 12))->toBeNull()
        ->and(MailImport::sender($di, 14))->toBeNull()
        ->and(MailImport::isImportedAddress($di, 'tickets@clientfence.test'))->toBeFalse();

    $db->update(MailImport::MAILBOX_TABLE, ['host' => 'mail.clientfence.test'], ['helpdesk_id' => 1]);
    expect(MailImport::sender($di, 12))->toBe(['email' => 'support@clientfence.test', 'name' => 'Support'])
        ->and(MailImport::sender($di, 999))->toBeNull()
        ->and(MailImport::mailboxForStaff($di, 1)['reply_to'])->toBe('support@clientfence.test')
        ->and(MailImport::isImportedAddress($di, ' Tickets@ClientFence.test '))->toBeTrue()
        ->and(MailImport::isImportedAddress($di, 'support@clientfence.test'))->toBeFalse();

    $db->update('support_helpdesk', ['email' => 'invalid'], ['id' => 1]);
    expect(MailImport::sender($di, 12))->toBeNull()
        ->and(MailImport::mailboxForStaff($di, 1)['reply_to'])->toBeNull();

    $db->update('support_helpdesk', ['email' => 'support@clientfence.test'], ['id' => 1]);
    $db->update(MailImport::MAILBOX_TABLE, ['username' => 'tickets'], ['helpdesk_id' => 1]);
    expect(MailImport::isImportedAddress($di, 'support@clientfence.test'))->toBeTrue();

    $db->update(MailImport::MAILBOX_TABLE, ['enabled' => 0], ['helpdesk_id' => 1]);
    expect(MailImport::sender($di, 12))->toBeNull()
        ->and(MailImport::isImportedAddress($di, 'support@clientfence.test'))->toBeFalse();

    $broken = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andThrow(new RuntimeException('down'));
    $broken['em'] = $em;
    expect(MailImport::sender($broken, 12))->toBeNull()
        ->and(MailImport::isImportedAddress($broken, 'support@clientfence.test'))->toBeFalse();
});

test('a help desk without a mailbox sends from the same address that another one imports, and the reply finds its ticket', function (): void {
    $db = mailImportDb();
    $di = mailImportContainer($db);
    $db->insert('support_helpdesk', ['id' => 3, 'name' => 'Presales', 'email' => 'support@clientfence.test', 'can_reopen' => 1]);
    $db->insert('support_ticket', ['id' => 15, 'support_helpdesk_id' => 3, 'client_id' => null, 'author_email' => 'guest@else.test', 'status' => 'open']);

    // Nothing is imported: no host.
    expect(MailImport::sender($di, 15))->toBeNull();

    $db->update(MailImport::MAILBOX_TABLE, ['host' => 'mail.clientfence.test'], ['helpdesk_id' => 1]);
    expect(MailImport::sender($di, 15))->toBe(['email' => 'support@clientfence.test', 'name' => 'Presales'])
        ->and(MailImport::sender($di, 12))->toBe(['email' => 'support@clientfence.test', 'name' => 'Support'])
        // Another address: as before.
        ->and(MailImport::sender($di, 14))->toBeNull()
        ->and(mailImportDecide($db, mailImportEmail('guest@else.test', 'Re: [Ticket #15] Hi', 'Yes')))->toMatchArray(['status' => MailImport::REPLIED, 'ticket_id' => 15, 'helpdesk_id' => 3])
        ->and(mailImportDecide($db, mailImportEmail('other@else.test', 'Re: [Ticket #15] Hi', 'Yes'))['status'])->toBe(MailImport::BLOCKED_SENDER);

    // The address the mailbox signs in with is no help desk's email: as before.
    $db->update('support_helpdesk', ['email' => 'tickets@clientfence.test'], ['id' => 3]);
    expect(MailImport::sender($di, 15))->toBeNull();

    // A mailbox of its own decides, also one that is off.
    $db->insert(MailImport::MAILBOX_TABLE, ['helpdesk_id' => 3, 'enabled' => 0, 'host' => 'mail.clientfence.test', 'username' => 'own@clientfence.test', 'folder' => 'INBOX']);
    expect(MailImport::sender($di, 15))->toBeNull();

    // A saved form without a server is no mailbox.
    $db->update('support_helpdesk', ['email' => 'support@clientfence.test'], ['id' => 3]);
    $db->update(MailImport::MAILBOX_TABLE, ['host' => ''], ['helpdesk_id' => 3]);
    expect(MailImport::sender($di, 15))->toBe(['email' => 'support@clientfence.test', 'name' => 'Presales']);
});

test('a sender without a valid DKIM signature is still matched, with the reason for staff', function (): void {
    $db = mailImportDb();
    // A forged Authentication-Results header counts for nothing.
    $forged = ['Authentication-Results' => 'mx.host.test; dkim=pass header.d=client.test; dmarc=pass header.from=client.test'];

    expect(mailImportDecide($db, mailImportEmail('alice@client.test', 'Re: [Ticket #12] Down', 'ok', $forged)))
        ->toMatchArray(['status' => MailImport::REPLIED, 'ticket_id' => 12, 'client_id' => 5, 'unverified' => 'the email has no DKIM signature'])
        ->and(mailImportDecide($db, mailImportEmail('alice@client.test', 'Help', 'x', $forged)))
        ->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 5, 'unverified' => 'the email has no DKIM signature'])
        ->and(mailImportDecide($db, mailImportEmail('guest@else.test', 'Re: [Ticket #13] Q', 'more'))['unverified'])->toBe('the email has no DKIM signature');

    // A signed email: no flag.
    $di = mailImportContainer($db);
    $di['dkim'] = new class {
        public function verify(string $raw, string $from): array
        {
            return [true, ''];
        }
    };
    expect(MailImport::decide($di, MimeMessage::parse(mailImportEmail('alice@client.test', 'Help', 'x')), 1))
        ->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 5, 'unverified' => null]);

    // A verifier that breaks never lets the email through as verified.
    $di['dkim'] = new class {
        public function verify(string $raw, string $from): array
        {
            throw new RuntimeException('DNS down');
        }
    };
    expect(MailImport::verifySender($di, MimeMessage::parse(mailImportEmail('alice@client.test', 'Help', 'x'))))
        ->toBe([false, 'its DKIM signature could not be checked (DNS down)']);
});

test('staff see the unverified flags of the messages now on a ticket', function (): void {
    $db = mailImportDb();
    $db->executeStatement('CREATE TABLE support_ticket_message (id INTEGER PRIMARY KEY, support_ticket_id INTEGER, content TEXT)');
    $db->executeStatement('CREATE TABLE ' . MailImport::UNVERIFIED_TABLE . ' (message_id INTEGER PRIMARY KEY, ticket_id INTEGER, sender TEXT, reason TEXT, created_at TEXT)');
    $db->insert('support_ticket_message', ['id' => 40, 'support_ticket_id' => 12, 'content' => 'Change my nameservers']);
    $db->insert('support_ticket_message', ['id' => 41, 'support_ticket_id' => 12, 'content' => 'Thanks']);
    $di = mailImportContainer($db);
    $flag = new ReflectionMethod(MailImport::class, 'flagUnverified');

    $flag->invoke(null, $di, 12, 40, 'alice@client.test', 'the email has no DKIM signature');
    expect(MailImport::unverifiedMessages($di, 12))->toBe([40 => ['sender' => 'alice@client.test', 'reason' => 'the email has no DKIM signature']]);

    // Merged into ticket 14: the flag follows the message.
    $db->update('support_ticket_message', ['support_ticket_id' => 14], ['id' => 40]);
    expect(MailImport::unverifiedMessages($di, 12))->toBe([])
        ->and(array_keys(MailImport::unverifiedMessages($di, 14)))->toBe([40]);

    // Without the table the warning goes into the message itself.
    $db->executeStatement('DROP TABLE ' . MailImport::UNVERIFIED_TABLE);
    $flag->invoke(null, $di, 12, 41, 'alice@client.test', 'the email has no DKIM signature');
    expect((string) $db->fetchOne('SELECT content FROM support_ticket_message WHERE id = 41'))
        ->toStartWith('[Unverified sender: this email may not come from alice@client.test (the email has no DKIM signature).]')
        ->and(MailImport::unverifiedMessages($di, 12))->toBe([]);
});

test('the "not imported" notice goes out in a known client\'s language', function (?string $lang, string $from): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, lang TEXT)');
    $db->executeStatement('CREATE TABLE support_helpdesk (id INTEGER PRIMARY KEY, name TEXT, email TEXT)');
    $db->executeStatement('CREATE TABLE ' . MailImport::LOG_TABLE . ' (id INTEGER PRIMARY KEY, from_email TEXT, status TEXT, created_at TEXT)');
    $db->insert('client', ['id' => 5, 'email' => 'alice@client.test', 'lang' => $lang]);
    $db->insert('support_helpdesk', ['id' => 1, 'name' => 'Support', 'email' => 'support@clientfence.test']);
    $sent = [];
    $email = Mockery::mock();
    $email->shouldReceive('sendTemplate')->once()->andReturnUsing(function (array $params) use (&$sent): bool {
        $sent = $params;

        return true;
    });
    $di = mailImportContainer($db);
    $di['mod_service'] = $di->protect(fn (string $mod): ?object => $mod === 'email' ? $email : null);
    $tell = new ReflectionMethod(MailImport::class, 'tellSender');

    $tell->invoke(null, $di, MimeMessage::parse(mailImportEmail($from, 'Re: [#14] Hi', 'Hello')), 1, ['status' => 'closed', 'note' => '', 'ticket_id' => 14]);

    expect($sent['to_lang'])->toBe($lang);
})->with([
    'Arabic client, any letter case' => ['ar_SA', 'Alice@Client.test'],
    'client without a language' => [null, 'alice@client.test'],
    'unknown sender' => [null, 'someone@else.test'],
]);


test('mail taken in by a help desk of site B becomes a ticket on site B; while that site cannot be served the mail waits', function (): void {
    $db = mailImportDb();
    $db->executeStatement('ALTER TABLE support_ticket ADD COLUMN access_hash TEXT');
    $db->executeStatement('CREATE TABLE support_ticket_message (id INTEGER PRIMARY KEY, support_ticket_id INTEGER, content TEXT)');
    $raw = mailImportEmail('Guest <guest@else.test>', 'Hello', 'Hello there');
    $db->insert(MailImport::LOG_TABLE, ['helpdesk_id' => 2, 'status' => MailImport::REJECTED_CLIENTS_ONLY, 'note' => '', 'message_id' => '', 'raw' => gzcompress($raw)]);
    $di = mailImportContainer($db);
    $di['logger'] = new class {
        public function __call(string $name, array $arguments): void
        {
        }
    };
    $di['dkim'] = new class {
        public function verify(): array
        {
            return [true, null];
        }
    };
    $sites = [];
    $helpdesk = new ClientFence\Mod\Support\Entity\Helpdesk();
    (new ReflectionProperty($helpdesk, 'id'))->setValue($helpdesk, 2);
    $repo = Mockery::mock(ClientFence\Mod\Support\Repository\HelpdeskRepository::class);
    $repo->allows('find')->with(2)->andReturn($helpdesk);
    // MailImport::create() takes the support Service itself.
    $support = Mockery::mock(ClientFence\Mod\Support\Service::class);
    $support->allows('guestTicketsEnabled')->andReturn(true);
    $system = $di['mod_service']('system');
    $di['mod_service'] = $di->protect(fn (string $mod): ?object => ['support' => $support, 'system' => $system][$mod] ?? null);
    $support->allows('getHelpdeskRepository')->andReturn($repo);
    $support->allows('ticketCreateForGuest')->andReturnUsing(function () use ($di, $db, &$sites): string {
        $sites[] = ClientFence\Site::current($di)->key;
        $db->insert('support_ticket', ['id' => 20, 'support_helpdesk_id' => 2, 'access_hash' => 'h20', 'status' => 'open']);
        $db->insert('support_ticket_message', ['id' => 40, 'support_ticket_id' => 20, 'content' => 'Hello there']);

        return 'h20';
    });
    // ClientFence\Site: the help desk's mail is for site B; the request is on the primary site.
    Tests\Helpers\offeringSite($di, [], new ClientFence\Site('https://b.example.test/', 'b.example.test', 'b'));
    $di['site'] = ClientFence\Site::primary();

    expect(MailImport::importAnyway($di, 1, 1)['ticket_id'])->toBe(20)
        ->and($sites)->toBe(['shop/b']);

    // A site no module serves now: nothing is imported and the copy stays.
    $db->insert(MailImport::LOG_TABLE, ['helpdesk_id' => 2, 'status' => MailImport::REJECTED_CLIENTS_ONLY, 'note' => '', 'message_id' => '', 'raw' => gzcompress(mailImportEmail('Guest <guest@else.test>', 'Again', 'Hello again'))]);
    Tests\Helpers\offeringSite($di, [], new ClientFence\Site('https://c.example.test/', 'c.example.test', 'c'));
    expect(fn () => MailImport::importAnyway($di, 2, 1))->toThrow(ClientFence\InformationException::class, 'This site is not available.')
        ->and($db->fetchOne('SELECT status FROM ' . MailImport::LOG_TABLE . ' WHERE id = 2'))->toBe(MailImport::REJECTED_CLIENTS_ONLY)
        ->and($sites)->toBe(['shop/b']);
});

/** mailImportContainer() with a switched-on site module "shop" whose site B ("shop/b") has a pool of accounts of its own. */
function mailImportPools(Connection $db): Pimple\Container
{
    $di = mailImportContainer($db);
    $pools = new class {
        public function clientEmailScope(ClientFence\Site $site): ?string
        {
            return $site->key === 'shop/b' ? 'b' : null;
        }
    };
    $extension = Mockery::mock();
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $mod): ?object => ['extension' => $extension, 'shop' => $pools][$mod] ?? $services($mod));
    $module = Mockery::mock(ClientFence\Module::class);
    $module->allows('hasManifest')->andReturn(true);
    $module->allows('getManifest')->andReturn(['id' => 'shop', 'sites' => true]);
    $module->allows('cannotRun')->andReturn(null);
    $di['mod'] = $di->protect(fn (): object => $module);

    return $di;
}

test('an email is matched with an account of its pool: a reply with the ticket\'s own client, a new ticket with the pool of the help desk\'s site', function (): void {
    $db = mailImportDb();
    // The same address has an account of its own in the pool of site B, with ticket #15.
    $db->insert('client', ['id' => 7, 'email' => 'alice@client.test', 'email_scope' => 'shop/b', 'status' => 'active']);
    $db->insert('support_ticket', ['id' => 15, 'support_helpdesk_id' => 1, 'client_id' => 7, 'author_email' => null, 'status' => 'open']);
    $di = mailImportPools($db);
    $decide = static fn (string $subject): array => MailImport::decide($di, MimeMessage::parse(mailImportEmail('alice@client.test', $subject, 'x')), 1);

    expect($decide('Re: [Ticket #15] Down'))->toMatchArray(['status' => MailImport::REPLIED, 'ticket_id' => 15, 'client_id' => 7])
        ->and($decide('Re: [Ticket #12] Down'))->toMatchArray(['status' => MailImport::REPLIED, 'ticket_id' => 12, 'client_id' => 5])
        ->and($decide('Help'))->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 5])
        // The help desk of site B: B's own account.
        ->and(ClientFence\Site::within($di, new ClientFence\Site('https://b.example.test/', 'b.example.test', 'shop/b'), static fn (): array => $decide('Help')))
        ->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 7]);
});

test('a new ticket from an authorized user goes to one of their accounts in the pool of the help desk\'s site only', function (): void {
    $db = mailImportDb();
    $di = mailImportPools($db);
    $message = MimeMessage::parse(mailImportEmail('dev@agency.test', 'Help', 'x'));
    $decide = static fn (): array => MailImport::decide($di, $message, 1);

    // Dana is a user of client #5, in the shared pool: on the primary site the ticket is #5's; on site B a guest's.
    expect($decide())->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 5])
        ->and(ClientFence\Site::within($di, new ClientFence\Site('https://b.example.test/', 'b.example.test', 'shop/b'), $decide))
        ->toMatchArray(['status' => MailImport::IMPORTED, 'client_id' => 0])->not->toHaveKey('user');

    $db->executeStatement('CREATE TABLE support_ticket_message (id INTEGER PRIMARY KEY, support_ticket_id INTEGER)');
    $db->executeStatement('CREATE TABLE support_ticket_author (message_id INTEGER PRIMARY KEY, ticket_id INTEGER, client_id INTEGER, user_id INTEGER, name TEXT, created_at TEXT)');
    $di['dkim'] = Mockery::mock();
    $di['dkim']->allows('verify')->andReturn([true, null]);
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->allows('getExistingModelById')->with('Client', 5, 'Client not found')->andReturn(new Model_Client());
    $helpdesk = Tests\Helpers\createEntity(ClientFence\Mod\Support\Entity\Helpdesk::class, ['id' => 1]);
    $ticket = Tests\Helpers\createEntity(ClientFence\Mod\Support\Entity\SupportTicket::class, ['id' => 15, 'client_id' => 5]);
    $helpdesks = Mockery::mock(ClientFence\Mod\Support\Repository\HelpdeskRepository::class);
    $helpdesks->allows('find')->with(1)->andReturn($helpdesk);
    $support = Mockery::mock(ClientFence\Mod\Support\Service::class);
    $support->allows('getHelpdeskRepository')->andReturn($helpdesks);
    $support->allows('getTicketById')->with(15)->andReturn($ticket);
    $support->allows('toApiArray')->andReturn(['id' => 15]);
    $support->expects('ticketCreateForClient')->andReturnUsing(function () use ($di, $db): int {
        $db->insert('support_ticket_message', ['id' => 40, 'support_ticket_id' => 15]);
        $event = new ClientFence\Event(null, 'onAfterClientOpenTicket', ['id' => 15]);
        $event->setDi($di);
        ClientFence\Mod\Support\Service::onAfterClientOpenTicket($event);

        return 15;
    });
    $email = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $email->expects('sendTemplate')->andReturnUsing(function (array $mail) use ($db): bool {
        expect($mail['code'])->toBe('mod_support_ticket_open')
            ->and($db->fetchAllAssociative('SELECT message_id, ticket_id, client_id, user_id, name FROM support_ticket_author'))
            ->toBe([['message_id' => 40, 'ticket_id' => 15, 'client_id' => 5, 'user_id' => 1, 'name' => 'Dana Dev']]);

        return true;
    });
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $mod): ?object => ['support' => $support, 'email' => $email][$mod] ?? $services($mod));

    expect(MailImport::processMessage($di, $message, 1))->toBe(['status' => MailImport::IMPORTED, 'ticket_id' => 15, 'note' => '']);
});
