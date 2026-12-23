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
