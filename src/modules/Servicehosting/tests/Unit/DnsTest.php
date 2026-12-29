<?php

declare(strict_types=1);

use ClientFence\Mod\Servicehosting\Panel\Dns;

afterEach(function (): void {
    Dns::$resolver = null;
});

// ClientFence: the records a mail server's domain needs, compared with public DNS (Dns::records()).
test('a record is right, missing or different, and shows what to publish', function (array $record, array $found, string $status, string $value, array $shown): void {
    Dns::$resolver = static fn (): array => $found;

    expect(Dns::records([$record + ['name' => 'example.com', 'priority' => null, 'required' => true]]))
        ->toBe([['type' => $record['type'], 'value' => $value, 'purpose' => $record['purpose'], 'name' => 'example.com', 'priority' => null, 'required' => true, 'status' => $status, 'found' => $shown]]);
})->with(function (): Generator {
    $mx = ['type' => 'MX', 'value' => 'mail.example.net', 'purpose' => 'mx', 'match' => '/^mail\.example\.net$/'];
    yield 'only our MX, in any case' => [$mx, [['target' => 'Mail.Example.net.', 'pri' => 10]], 'ok', 'mail.example.net', ['mail.example.net']];
    foreach (['worse' => [20, 'ok'], 'equal' => [10, 'different'], 'better' => [5, 'different']] as $case => [$priority, $status]) {
        yield "our MX and another with a {$case} priority" => [$mx, [['target' => 'old.example.org', 'pri' => $priority], ['target' => 'mail.example.net', 'pri' => 10]], $status, 'mail.example.net', ['old.example.org', 'mail.example.net']];
    }
    yield 'MX elsewhere' => [$mx, [['target' => 'old.example.org', 'pri' => 10]], 'different', 'mail.example.net', ['old.example.org']];

    $dkim = ['type' => 'TXT', 'value' => 'v=DKIM1;k=rsa;p=KEY', 'purpose' => 'dkim', 'match' => '/^v=DKIM1.*p=KEY$/'];
    yield 'DKIM with spaces' => [$dkim, [['txt' => 'v=DKIM1; k=rsa; p=KEY']], 'ok', 'v=DKIM1; k=rsa; p=KEY', ['v=DKIM1; k=rsa; p=KEY']];
    yield 'DKIM missing' => [$dkim, [], 'missing', 'v=DKIM1;k=rsa;p=KEY', []];

    $spf = ['type' => 'TXT', 'value' => 'v=spf1 mx a -all', 'purpose' => 'spf', 'match' => '/^v=spf1mxa-all$/'];
    foreach ([
        'SPF right' => [['v=spf1 mx a -all'], 'ok', 'v=spf1 mx a -all'],
        'no SPF among the other texts' => [['site-verification=1'], 'missing', 'v=spf1 mx a -all'],
        'another SPF keeps its own terms and end' => [['v=spf1 include:_spf.example.org ~all'], 'different', 'v=spf1 mx a include:_spf.example.org ~all'],
        'another SPF that has a part of ours' => [['v=spf1 mx redirect=_spf.example.org'], 'different', 'v=spf1 a mx redirect=_spf.example.org'],
        'another SPF that has all of ours' => [['v=spf1 a ip4:192.0.2.1 mx ~all'], 'ok', 'v=spf1 a ip4:192.0.2.1 mx ~all'],
        'two SPF records become one' => [['v=spf1 mx a -all', 'v=spf1 include:_spf.example.org ~all'], 'different', 'v=spf1 mx a include:_spf.example.org -all'],
    ] as $case => [$texts, $status, $value]) {
        yield $case => [$spf, array_map(static fn (string $text): array => ['txt' => $text], $texts), $status, $value, $status === 'missing' ? [] : $texts];
    }
});

// ClientFence: a mail server with two MX hosts is not "another mail service" to itself.
test('two MX records of one mail server are both right, and each is missed by itself', function (array $found, array $statuses): void {
    Dns::$resolver = static fn (): array => array_map(static fn (string $host, int $priority): array => ['target' => $host, 'pri' => $priority], array_keys($found), $found);
    $record = static fn (string $host, int $priority): array => ['type' => 'MX', 'name' => 'shop.example', 'value' => $host, 'priority' => $priority, 'purpose' => 'mx', 'required' => true, 'match' => '/^' . preg_quote($host, '/') . '$/'];

    expect(array_column(Dns::records([$record('mail.example.net', 10), $record('relay.example.net', 20)]), 'status', 'value'))->toBe($statuses);
})->with([
    'both' => [['relay.example.net' => 20, 'mail.example.net' => 10], ['mail.example.net' => 'ok', 'relay.example.net' => 'ok']],
    'the first only' => [['mail.example.net' => 10], ['mail.example.net' => 'ok', 'relay.example.net' => 'missing']],
    'the first, and another that does not win' => [['mail.example.net' => 10, 'old.example.org' => 20], ['mail.example.net' => 'ok', 'relay.example.net' => 'missing']],
    'the first, and another that wins' => [['old.example.org' => 5, 'mail.example.net' => 10], ['mail.example.net' => 'different', 'relay.example.net' => 'different']],
    'another only' => [['old.example.org' => 10], ['mail.example.net' => 'different', 'relay.example.net' => 'different']],
    'both, and another that wins' => [['old.example.org' => 5, 'mail.example.net' => 10, 'relay.example.net' => 20], ['mail.example.net' => 'different', 'relay.example.net' => 'different']],
]);

// ClientFence: whether a hosting account's mail comes to its server (Dns::check()): not while another provider's MX wins.
test('the mail comes here only while no other host has the same or a lower MX priority number', function (array $mx, string $status, array $hosts): void {
    Dns::$resolver = static fn (string $name, int $type): array => match (true) {
        $type === DNS_MX => array_map(static fn (string $host, int $priority): array => ['target' => $host, 'pri' => $priority], array_keys($mx), $mx),
        $type === DNS_A && $name === 'mail.example.net' => [['ip' => '192.0.2.10']],
        default => [],
    };

    $site = ['domains' => [['domain' => 'example.com', 'kind' => 'primary']], 'web_ips' => [], 'mail_ips' => ['192.0.2.10'], 'mail_host' => 'mail.example.net'];

    expect(Dns::check($site)[0]['mail'])->toBe(['status' => $status, 'hosts' => $hosts]);
})->with([
    'only ours' => [['Mail.Example.net.' => 10], 'ok', ['mail.example.net']],
    'ours and a worse one' => [['old.example.org' => 20, 'mail.example.net' => 10], 'ok', ['mail.example.net', 'old.example.org']],
    'ours and an equal one' => [['old.example.org' => 10, 'mail.example.net' => 10], 'both', ['old.example.org', 'mail.example.net']],
    'ours and a better one' => [['old.example.org' => 5, 'mail.example.net' => 10], 'both', ['old.example.org', 'mail.example.net']],
    'only another' => [['old.example.org' => 10], 'elsewhere', ['old.example.org']],
    'none' => [['.' => 0], 'none', []],
]);

// ClientFence (CF-940): name servers that answer slowly cannot hold up the portal.
test('lookups stop when a call has taken too long, and the next call starts anew', function (): void {
    $asked = 0;
    Dns::$resolver = static function () use (&$asked): array {
        ++$asked;
        (new ReflectionProperty(Dns::class, 'until'))->setValue(null, 0.0);

        return [];
    };
    $site = ['domains' => [['domain' => 'a.example', 'kind' => 'main'], ['domain' => 'b.example', 'kind' => 'alias']], 'web_ips' => [], 'mail_ips' => [], 'mail_host' => ''];
    foreach ([1, 2] as $calls) {
        expect(fn () => Dns::check($site))->toThrow(RuntimeException::class, 'DNS did not answer')
            ->and($asked)->toBe($calls);
    }
    // Also when the only lookup is the slow one.
    expect(fn () => Dns::records([['type' => 'TXT', 'name' => 'a.example', 'value' => 'x', 'priority' => null, 'purpose' => 'dkim', 'required' => true, 'match' => '/^x$/']]))->toThrow(RuntimeException::class, 'DNS did not answer');
});
