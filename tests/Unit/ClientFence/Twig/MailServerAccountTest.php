<?php

declare(strict_types=1);

/**
 * ClientFence: an account on a mail server (a module's panel without websites, Panels::mailServer()): its DNS records,
 * its suspended note, and the staff commands it does not have. Any other account looks as before.
 */

use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

test('the Mail DNS tab lists the records of a mail server with their status', function (array $records, array $shown, array $hidden, array $mail = ['status' => 'none', 'hosts' => []]): void {
    $client = new class($records, $mail) {
        public function __construct(private readonly array $records, private readonly array $mail)
        {
        }

        public function servicehosting_domains(array $data): array
        {
            return ['checked_at' => 0, 'websites' => ['example.com'], 'refresh_refused' => false, 'records' => $this->records, 'expected' => ['web_ips' => [], 'mail_ips' => [], 'mail_host' => 'mail.example.net'],
                'domains' => [['domain' => 'example.com', 'kind' => 'primary'] + ($this->records === [] ? ['web' => ['status' => 'none', 'addresses' => []], 'mail' => $this->mail] : [])]];
        }
    };
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Servicehosting/templates/client/mod_servicehosting_account_domains.html.twig', [
        'order_id' => 7, 'refresh' => false, 'website' => '', 'mail_only' => true, 'client' => $client,
    ]);

    expect($html)->toContain(...$shown)
        ->and(array_filter($hidden, static fn (string $text): bool => str_contains($html, $text)))->toBe([]);
})->with(function (): Generator {
    $record = static fn (string $status, bool $required, string $purpose = 'spf', array $found = []): array => ['type' => 'TXT', 'name' => 'example.com', 'value' => 'v=spf1 mx -all', 'priority' => null, 'purpose' => $purpose, 'required' => $required, 'status' => $status, 'found' => $found];
    yield 'none (as Enhance)' => [[], ['No MX record', 'To receive mail here'], ['cf-mail-dns']];
    yield 'none, and another provider still wins (as Enhance)' => [[], ['Mail goes elsewhere', 'Another mail service still receives mail', 'old.example.org, mail.example.net'], ['Mail comes here', 'do not receive its mail'], ['status' => 'both', 'hosts' => ['old.example.org', 'mail.example.net']]];
    yield 'all right' => [[$record('ok', true)], ['All records are correct.', '>Correct<', 'data-bf-copy="v=spf1 mx -all"'], ['No MX record', 'To receive mail here']];
    yield 'to do' => [[$record('different', true, found: ['v=spf1 -all']), $record('missing', true, 'dkim'), $record('missing', false, 'dmarc')],
        ['Add these records', '>Different value<', 'Keep one SPF record', 'v=spf1 -all', '>Missing<', '>Recommended<'], ['>Correct<']];
});

test('the Email tab of a suspended account shows the list where the mail server still answers, else only the notice', function (bool $mailServer, bool $suspendedMail, bool $list): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Servicehosting/templates/client/mod_servicehosting_account_email.html.twig', [
        'account' => ['order_id' => 7, 'status' => 'suspended', 'mail_server' => $mailServer, 'suspended_mail' => $suspendedMail],
    ]);

    expect($html)->toContain('so its email accounts cannot be changed.')
        ->and(str_contains($html, 'New mail still arrives.'))->toBe($suspendedMail)
        ->and(str_contains($html, 'data-email-list'))->toBe($list)
        ->and(str_contains($html, '<script'))->toBe($list);
})->with([
    'hosting' => [false, false, true],
    'a mail server that still takes mail' => [true, true, true],
    'a mail server that may refuse it' => [true, false, false],
]);

test('staff are offered only the changes a mail server can make', function (bool $mailServer, bool $hasPassword): void {
    $context = ['order' => new PermissiveStub(['id' => 7]), 'service' => new PermissiveStub(['reseller' => false, 'mail_server' => $mailServer, 'has_password' => $hasPassword, 'server' => ['manager' => 'Post'] + array_fill_keys(['id', 'name', 'ip', 'ns1', 'ns2', 'ns3', 'ns4', 'ns5'], '')])];
    $render = static fn (string $template, array $more = []): string => (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . "/Servicehosting/templates/admin/{$template}.html.twig", $context + $more);
    $manage = $render('mod_servicehosting_manage');

    expect(str_contains($render('mod_servicehosting_commands', ['part' => 'more']), 'Change Password'))->toBe($hasPassword)
        ->and(str_contains($manage, 'Change IP'))->toBe(!$mailServer)
        ->and(str_contains($manage, 'Change Username'))->toBe(!$mailServer)
        ->and(str_contains($manage, 'Change Domain'))->toBe(!$mailServer);
})->with([
    'hosting' => [false, true],
    'mail server without the sign-in' => [true, false],
    'mail server with the sign-in' => [true, true],
]);

test('the client\'s service page shows the username, but not of an account on a mail server', function (string $template, bool $mailServer): void {
    $html = (new StrictTemplateRenderer())->renderTemplate($template, [
        'order' => ['id' => 7, 'status' => 'active'],
        'service' => new PermissiveStub(['domain' => 'example.com', 'username' => 'exampleuser', 'hosting_plan' => new PermissiveStub(['bandwidth' => ''])]),
        'client' => new PermissiveStub(['servicehosting_accounts' => [['order_id' => 7, 'features' => ['login'], 'mail_server' => $mailServer]]]),
    ]);

    expect($html)->toContain('Server Hostname')->not->toContain('Bandwidth')
        ->and(str_contains($html, 'exampleuser'))->toBe(!$mailServer);
})->with([
    'Palisade' => PATH_THEMES . '/palisade/html/mod_servicehosting_manage.html.twig',
    'a theme without its own page' => PATH_MODS . '/Servicehosting/templates/client/mod_servicehosting_manage.html.twig',
])->with([true, false]);

test('sync requires permission to manage hosting accounts', function (array $server, bool $allowed, bool $shown): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Servicehosting/templates/admin/mod_servicehosting_commands.html.twig', [
        'service' => ['server' => $server, 'has_password' => false], 'order' => ['id' => 7], 'part' => 'more',
    ], hasPermission: static fn (string $module, ?string $permission): bool => $allowed && $module === 'servicehosting' && $permission === 'manage_accounts');

    expect(str_contains($html, '>Sync</a>'))->toBe($shown);
})->with([
    'allowed' => [['manager' => 'OpenPanel'], true, true],
    'not allowed' => [['manager' => 'OpenPanel'], false, false],
    'the panel of a module' => [['manager' => 'ZzPanel', 'can_sync' => true], true, true],
    'one that reads nothing back' => [['manager' => 'ZzPanel', 'can_sync' => false], true, false],
]);
