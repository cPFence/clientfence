<?php

declare(strict_types=1);

/**
 * ClientFence: dates stay whole in right-to-left languages (RtlDateExtension) in the admin and
 * client areas.
 */

use ClientFence\Twig\Extension\RtlDateExtension;
use Twig\Environment;
use Twig\Extra\Intl\IntlExtension;
use Twig\Loader\ArrayLoader;

function rtlDateRender(string $locale, string $template, string $datePattern = '', bool $rtlIsolates = true): string
{
    $twig = new Environment(new ArrayLoader(['t' => $template]));
    $twig->addExtension(new IntlExtension(new IntlDateFormatter($locale, IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, 'UTC')));
    $twig->addExtension(new RtlDateExtension($locale, $rtlIsolates, $datePattern));

    return $twig->render('t', ['d' => '2026-10-15 09:30:00']);
}

test('dates in right-to-left languages are put in a right-to-left isolate', function (string $locale): void {
    foreach (['format_date', 'format_datetime', 'format_time'] as $filter) {
        $html = rtlDateRender($locale, '{{ d|' . $filter . ' }}');
        $plain = rtlDateRender($locale, '{{ d|' . $filter . '(locale="en_US") }}');

        expect($html)->toStartWith("\u{2067}")->toEndWith("\u{2069}")
            ->and(mb_strlen($html))->toBeGreaterThan(4)
            ->and($plain)->not->toContain("\u{2067}");
    }
})->with(['ar_SA', 'he_IL']);

test('dates in other languages are as IntlExtension writes them', function (): void {
    expect(rtlDateRender('en_US', '{{ d|format_date }}'))->toBe('Oct 15, 2026')
        ->and(rtlDateRender('en_US', '{{ d|format_datetime("short", "none") }}'))->toBe('10/15/26')
        ->and(rtlDateRender('en_US', '{{ d|format_date(locale="ar_SA") }}'))->toStartWith("\u{2067}");
});

test('an empty date prints nothing, not today (CF-773)', function (string $template): void {
    expect(rtlDateRender('en_US', $template))->toBe('')
        ->and(rtlDateRender('ar_SA', $template, 'dd-MM-yyyy'))->toBe('');
})->with(['{{ null|format_date }}', '{{ ""|format_date }}', '{{ null|format_datetime }}', '{{ ""|format_date(locale="de_DE") }}']);

// CF-403: the site's date format (Localization tab).
test('the site date format writes the date part of format_date and format_datetime', function (): void {
    $time = rtlDateRender('en_US', '{{ d|format_time }}');

    expect(rtlDateRender('en_US', '{{ d|format_date }}', 'dd-MM-yyyy'))->toBe('15-10-2026')
        ->and(rtlDateRender('en_US', '{{ d|format_date("short") }}~{{ d|format_date("medium") }}', 'dd/MM/yyyy'))->toBe('15/10/2026~15/10/2026')
        ->and(rtlDateRender('en_US', '{{ d|format_datetime }}', 'dd.MM.yyyy'))->toBe('15.10.2026 ' . $time)
        ->and(rtlDateRender('en_US', '{{ d|format_datetime("short", "none") }}', 'dd.MM.yyyy'))->toBe('15.10.2026')
        ->and(rtlDateRender('en_US', '{{ d|format_datetime("none", "short") }}', 'dd.MM.yyyy'))->toBe($time)
        ->and(rtlDateRender('de_DE', '{{ d|format_date }}', 'd MMM yyyy'))->toContain('Okt');
});

test('a time style of none in the config prints no time with a date format', function (): void {
    $original = ClientFence\Config::getConfig();
    try {
        ClientFence\Config::setProperty('i18n.time_format', 'none', false);
        $text = rtlDateRender('en_US', '{{ d|format_datetime }}', 'dd/MM/yyyy');
    } finally {
        ClientFence\Config::setConfig($original, false);
    }

    expect($text)->toBe('15/10/2026');
});

test('a template pattern and the long date styles keep their own format', function (): void {
    expect(rtlDateRender('en_US', '{{ d|format_date(pattern="MMMM y") }}', 'dd-MM-yyyy'))->toBe('October 2026')
        ->and(rtlDateRender('en_US', '{{ d|format_datetime(pattern="yyyy HH:mm") }}', 'dd-MM-yyyy'))->toBe('2026 09:30')
        ->and(rtlDateRender('en_US', '{{ d|format_date("long") }}', 'dd-MM-yyyy'))->toBe('October 15, 2026');
});

test('emails and PDFs get the site date format without right-to-left isolates', function (): void {
    expect(rtlDateRender('ar_SA', '{{ d|format_date }}', 'dd/MM/yyyy', false))->not->toContain("\u{2067}")
        ->and(rtlDateRender('ar_SA', '{{ d|format_date }}', 'dd/MM/yyyy'))->toStartWith("\u{2067}");
});

test('with no date format chosen, pages and PDFs that printed a fixed date print it as before', function (): void {
    $quote = new Tests\Support\PermissiveStub(['id' => 4, 'number' => 'Q-4', 'stage' => 'draft', 'open' => true, 'expired' => false, 'created_at' => '2026-12-01 10:00:00', 'valid_until' => '2026-12-31']);
    $render = static fn (string $pattern): string => (new Tests\Support\StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Invoice/templates/admin/mod_invoice_quotes.html.twig', [
        'request' => new Tests\Support\PermissiveStub(['ajax' => true]),
        'admin' => new Tests\Support\PermissiveStub(['invoice_quote_get_list' => ['total' => 1, 'pages' => 1, 'page' => 1, 'per_page' => 25, 'list' => [$quote]]]),
        'date_pattern' => $pattern,
    ]);
    $original = ClientFence\Config::getConfig();
    try {
        ClientFence\Config::setProperty('i18n.date_pattern', '', false);
        $day = ClientFence\Mod\Invoice\RtlPdf::day('en_US');
        ClientFence\Config::setProperty('i18n.date_pattern', 'dd-MM-yyyy', false);
        $patterned = ClientFence\Mod\Invoice\RtlPdf::day('en_US');
    } finally {
        ClientFence\Config::setConfig($original, false);
    }

    expect($render(''))->toContain('>2026-12-01</td>')->toContain('>2026-12-31</td>')
        ->and($render('dd-MM-yyyy'))->not->toContain('>2026-12-01</td>')
        ->and($day('2026-12-31'))->toBe('2026-12-31')
        ->and($patterned('2026-12-31'))->toBe('31-12-2026');
});

// CF-775: a store and its reader on other sides of the world, on pages and in the email sandbox.
test('a date without an hour is the store\'s day for every reader, a time is the reader\'s own', function (string $store, string $reader, string $saved, string $readerTime, string $pattern, bool $email): void {
    $previous = date_default_timezone_get();
    date_default_timezone_set($store);
    try {
        $render = static function (string $template) use ($reader, $saved, $pattern, $email): string {
            $twig = new Environment(new ArrayLoader(['t' => $template]));
            $twig->getExtension(Twig\Extension\CoreExtension::class)->setTimezone($reader);
            $twig->addExtension(new IntlExtension(new IntlDateFormatter('en_US', IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, $reader)));
            $twig->addExtension(new RtlDateExtension('en_US', !$email, $pattern));
            if ($email) {
                $twig->addExtension(new Twig\Extension\SandboxExtension(ClientFence\Twig\EmailPolicy::create(), true));
            }

            return $twig->render('t', ['d' => $saved]);
        };

        expect($render('{{ d|format_date }}'))->toBe($pattern === '' ? 'Jan 10, 2027' : '10/01/2027')
            ->and($render("{{ d|format_datetime('short', 'none') }}"))->toBe($pattern === '' ? '1/10/27' : '10/01/2027')
            ->and($render("{{ d|format_date(pattern: \"d MMMM y 'at home'\") }}"))->toBe('10 January 2027 at home')
            ->and($render("{{ d|date('Y-m-d') }}"))->toBe('2027-01-10')
            // With an hour, the same moment in the reader's time.
            ->and($render("{{ d|date('Y-m-d H:i') }}"))->toBe($readerTime)
            ->and($render("{{ d|format_datetime(pattern: 'yyyy-MM-dd HH:mm') }}"))->toBe($readerTime)
            ->and($render("{{ d|format_date(pattern: 'yyyy-MM-dd HH:mm') }}"))->toBe($readerTime);
    } finally {
        date_default_timezone_set($previous);
    }
})->with([
    'New York, read in Dubai' => ['America/New_York', 'Asia/Dubai', '2027-01-10 23:30:00', '2027-01-11 08:30'],
    'Dubai, read in New York' => ['Asia/Dubai', 'America/New_York', '2027-01-10 00:00:00', '2027-01-09 15:00'],
])->with(['the language\'s format' => [''], 'the site\'s format' => ['dd/MM/yyyy']])->with(['page' => [false], 'email' => [true]]);

test('a date without a time keeps its day with a date format and a viewer west of UTC', function (): void {
    $previous = date_default_timezone_get();
    $original = ClientFence\Config::getConfig();
    date_default_timezone_set('UTC');
    try {
        $twig = new Environment(new ArrayLoader(['t' => "{{ '2026-12-31'|format_date(timezone=false) }} {{ '2026-12-31 02:00:00'|format_date }}"]));
        $twig->getExtension(Twig\Extension\CoreExtension::class)->setTimezone('America/New_York');
        $twig->addExtension(new IntlExtension(new IntlDateFormatter('en_US', IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, 'America/New_York')));
        $twig->addExtension(new RtlDateExtension('en_US', true, 'dd/MM/yyyy'));
        expect($twig->render('t'))->toBe('31/12/2026 31/12/2026');

        // The quote email's valid-until date, in the email sandbox, with and without a date format.
        $email = "{{ quote.valid_until|default('')|format_date(timezone=false) }}";
        expect(file_get_contents(PATH_MODS . '/Invoice/templates/email/mod_invoice_quote.html.twig'))->toContain(trim($email, '{} '));
        foreach (['dd/MM/yyyy' => '31/12/2026', '' => 'Dec 31, 2026'] as $pattern => $shown) {
            $mail = new Environment(new ArrayLoader(['t' => $email]));
            $mail->getExtension(Twig\Extension\CoreExtension::class)->setTimezone('America/New_York');
            $mail->addExtension(new IntlExtension(new IntlDateFormatter('en_US', IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, 'America/New_York')));
            $mail->addExtension(new RtlDateExtension('en_US', false, (string) $pattern));
            $mail->addExtension(new Twig\Extension\SandboxExtension(ClientFence\Twig\EmailPolicy::create(), true));
            expect($mail->render('t', ['quote' => ['valid_until' => '2026-12-31']]))->toBe($shown);
        }

        date_default_timezone_set('America/Los_Angeles');
        ClientFence\Config::setProperty('i18n.date_pattern', 'dd/MM/yyyy', false);
        expect(ClientFence\Mod\Invoice\RtlPdf::day('en_US')('2026-12-31'))->toBe('31/12/2026');
    } finally {
        ClientFence\Config::setConfig($original, false);
        date_default_timezone_set($previous);
    }
});

test('right-to-left languages are told by their language code', function (): void {
    expect(RtlDateExtension::isRtl('ar_SA'))->toBeTrue()
        ->and(RtlDateExtension::isRtl('he'))->toBeTrue()
        ->and(RtlDateExtension::isRtl('fa_IR'))->toBeTrue()
        ->and(RtlDateExtension::isRtl('en_US'))->toBeFalse()
        ->and(RtlDateExtension::isRtl('de_DE'))->toBeFalse();
});

// CF-194: every page tells right-to-left languages from the one list, so Urdu and Yiddish pages read right to left too.
test('templates tell right-to-left languages with the rtl test', function (): void {
    $twig = new Environment(new ArrayLoader(['t' => '{{ ["ar_SA", "ur_PK", "yi", "fa", "en_US", "de", null]|map(l => l is rtl ? 1 : 0)|join }}']));
    $twig->addExtension(new Twig\Extension\AttributeExtension(ClientFence\Twig\Extension\ClientFenceExtension::class));
    $twig->addRuntimeLoader(new Twig\RuntimeLoader\FactoryRuntimeLoader([ClientFence\Twig\Extension\ClientFenceExtension::class => fn () => new ClientFence\Twig\Extension\ClientFenceExtension(null)]));
    expect($twig->render('t'))->toBe('1111000');

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PATH_MODS, FilesystemIterator::SKIP_DOTS));
    $themes = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PATH_THEMES, FilesystemIterator::SKIP_DOTS));
    $lists = [];
    foreach ([$files, $themes] as $tree) {
        foreach ($tree as $file) {
            if (str_ends_with($file->getFilename(), '.twig') && preg_match("/\\['ar', '(fa|he)'/", file_get_contents($file->getPathname()))) {
                $lists[] = $file->getPathname();
            }
        }
    }
    expect($lists)->toBe([]);
});
