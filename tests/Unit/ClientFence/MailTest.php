<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mail;

function mailGetUnderlyingEmail(Mail $mail): Symfony\Component\Mime\Email
{
    $ref = new ReflectionProperty($mail, 'email');

    return $ref->getValue($mail);
}

test('attach adds a file attachment to the underlying email message', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com', 'name' => 'Sender'],
        ['email' => 'receiver@example.com', 'name' => 'Receiver'],
        'Invoice created',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->attach('%PDF-1.4 fake invoice contents', 'Invoice-BB0001.pdf', 'application/pdf');

    $attachments = mailGetUnderlyingEmail($mail)->getAttachments();
    expect($attachments)->toHaveCount(1);

    $attachment = $attachments[0];
    expect($attachment->getFilename())->toBe('Invoice-BB0001.pdf');
    expect($attachment->getMediaType() . '/' . $attachment->getMediaSubtype())->toBe('application/pdf');
    expect($attachment->getBody())->toBe('%PDF-1.4 fake invoice contents');
});

test('attach can be called multiple times to add several attachments', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->attach('content-a', 'a.txt', 'text/plain');
    $mail->attach('content-b', 'b.txt', 'text/plain');

    expect(mailGetUnderlyingEmail($mail)->getAttachments())->toHaveCount(2);
});

test('addBcc accepts a single address string', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addBcc('billing@example.com');

    $bcc = mailGetUnderlyingEmail($mail)->getBcc();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $bcc))
        ->toBe(['billing@example.com']);
});

test('addBcc accepts an array of address strings', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addBcc(['billing@example.com', 'accounts@example.com']);

    $bcc = mailGetUnderlyingEmail($mail)->getBcc();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $bcc))
        ->toBe(['billing@example.com', 'accounts@example.com']);
});

test('addTo accepts a single address string', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addTo('second@example.com');

    $to = mailGetUnderlyingEmail($mail)->getTo();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $to))
        ->toBe(['receiver@example.com', 'second@example.com']);
});

test('addTo accepts an array of address strings', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addTo(['second@example.com', 'third@example.com']);

    $to = mailGetUnderlyingEmail($mail)->getTo();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $to))
        ->toBe(['receiver@example.com', 'second@example.com', 'third@example.com']);
});

test('addCc accepts a single address string', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addCc('manager@example.com');

    $cc = mailGetUnderlyingEmail($mail)->getCc();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $cc))
        ->toBe(['manager@example.com']);
});

test('addCc accepts an array of address strings', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addCc(['manager@example.com', 'accounts@example.com']);

    $cc = mailGetUnderlyingEmail($mail)->getCc();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $cc))
        ->toBe(['manager@example.com', 'accounts@example.com']);
});

test('addReplyTo accepts a single address string', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addReplyTo('support@example.com');

    $replyTo = mailGetUnderlyingEmail($mail)->getReplyTo();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $replyTo))
        ->toBe(['support@example.com']);
});

test('addReplyTo accepts an array of address strings', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addReplyTo(['support@example.com', 'billing@example.com']);

    $replyTo = mailGetUnderlyingEmail($mail)->getReplyTo();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $replyTo))
        ->toBe(['support@example.com', 'billing@example.com']);
});

test('send with an unknown transport throws InformationException', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'bogus-transport'
    );

    expect(fn () => $mail->send())->toThrow(ClientFence\InformationException::class);
});

test('send with a custom transport and no DSN throws InformationException', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'custom'
    );

    expect(fn () => $mail->send())->toThrow(ClientFence\InformationException::class);
});

test('custom mail DSNs reject command options before creating a transport', function (string $dsn, bool $hasCommand): void {
    $mail = new Mail(['email' => 'sender@example.com'], ['email' => 'receiver@example.com'], 'Subject', '<p>Body</p>', 'custom', $dsn);

    if ($hasCommand) {
        expect(fn () => $mail->send())->toThrow(ClientFence\InformationException::class, 'Custom mail DSNs cannot set a command option');
    } else {
        expect(fn () => $mail->send())->not->toThrow(Throwable::class);
    }
})->with([
    'sendmail command' => ['sendmail://default?command=touch%20/tmp/mail-command-test%20%23%20-t', true],
    'encoded option name' => ['sendmail://default?%63ommand=custom', true],
    'empty command' => ['sendmail://default?command=', true],
    'command inside failover' => ['failover(smtp://mail.example.com:587 sendmail://default?command=custom)', true],
    'null transport without command' => ['null://null', false],
]);

test('send failures surface as ClientFence Exception, not raw Error', function (): void {
    // Unsupported scheme fails inside Transport::fromDsn() with no DNS or
    // socket access, and throws outside TransportExceptionInterface so it
    // specifically exercises the Throwable boundary.
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'custom',
        'unsupported://default'
    );

    expect(fn () => $mail->send())->toThrow(ClientFence\Exception::class);
});

test('SMTP transports greet the server with the site host name', function (array $options): void {
    $mail = new Mail(['email' => 'sender@example.com'], ['email' => 'receiver@example.com'], 'Subject', '<p>Body</p>', 'smtp');
    $dsn = (new ReflectionMethod($mail, '__smtpDsn'))->invoke($mail, $options);
    $transport = Symfony\Component\Mailer\Transport::fromDsn($dsn);

    expect($transport->getLocalDomain())->toBe(parse_url(SYSTEM_URL, PHP_URL_HOST));
})->with([
    'without a username' => [['smtp_host' => 'smtp-relay.example.com', 'smtp_port' => 587]],
    'with a username' => [['smtp_host' => 'smtp-relay.example.com', 'smtp_port' => 587, 'smtp_username' => 'user@example.com', 'smtp_password' => 'p@ss:word']],
]);

test('a custom smtp:// DSN greets the server with the site host name unless it sets one', function (string $dsn, ?string $expected): void {
    $mail = new Mail(['email' => 'sender@example.com'], ['email' => 'receiver@example.com'], 'Subject', '<p>Body</p>', 'custom');
    $transport = Symfony\Component\Mailer\Transport::fromDsn((new ReflectionMethod($mail, 'customLocalDomain'))->invoke(null, $dsn));

    expect($transport->getLocalDomain())->toBe($expected ?? parse_url(SYSTEM_URL, PHP_URL_HOST));
})->with([
    'plain' => ['smtp://smtp-relay.example.com:587', null],
    'with options' => ['smtp://user:pass@smtp-relay.example.com:587?verify_peer=0', null],
    'smtps' => ['smtps://smtp-relay.example.com:465', null],
    'its own local_domain' => ['smtp://smtp-relay.example.com:587?local_domain=mail.example.org', 'mail.example.org'],
]);
