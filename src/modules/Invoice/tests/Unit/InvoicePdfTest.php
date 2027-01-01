<?php

declare(strict_types=1);

use ClientFence\Mod\Invoice\Controller\Admin;
use ClientFence\Mod\Invoice\InvoicePdf;
use Symfony\Component\HttpFoundation\Request;

function invoicePdfFixture(string $locale = 'ar_SA'): array
{
    $di = new Pimple\Container();
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $system->shouldReceive('getCompany')->andReturn(['name' => 'Example Hosting']);
    $system->shouldReceive('getParamValue')->with('invoice_document_format', 'A4')->andReturn('A4');
    $currency = Mockery::mock(ClientFence\Mod\Currency\Service::class);
    $currency->shouldReceive('formatCurrency')->andReturnUsing(static fn (mixed $amount, string $code): string => number_format((float) $amount, 2) . ' ' . $code);
    $theme = Mockery::mock(ClientFence\Mod\Theme\Service::class);
    $theme->shouldReceive('getDefaultMarkdownAttributes')->andReturn([]);
    $di['mod_service'] = $di->protect(static fn (string $module): object => match ($module) {
        'system' => $system,
        'currency' => $currency,
        'theme' => $theme,
    });

    $buyer = match ($locale) {
        'he_IL' => ['Company' => 'אחסון לדוגמה', 'Name' => 'לקוח לדוגמה', 'Address' => '7440 – רחוב הרצל – תל אביב'],
        'fa_IR' => ['Company' => 'میزبانی نمونه', 'Name' => 'مشتری نمونه', 'Address' => '7440 – خیابان آزادی – تهران'],
        'hi_IN' => ['Company' => 'उदाहरण होस्टिंग', 'Name' => 'उदाहरण क्लाइंट', 'Address' => '7440 – महात्मा गांधी मार्ग – नई दिल्ली'],
        default => ['Company' => 'شركة قمة للمقاولات', 'Name' => 'عميل לקוח', 'Address' => 'الرياض'],
    };

    return [$di, [
        'currency_code' => 'USD',
        'logo_source' => '',
        'seller' => ['Name' => 'Example Hosting', 'Address 1' => '1 Example Street'],
        'buyer' => $buyer,
        'invoice' => [
            'serie_nr' => 'CF-00001',
            'created_at' => '2026-10-01 12:00:00',
            'due_at' => '2026-10-15 12:00:00',
            'status' => 'unpaid',
            'text_1' => '**خدمات الاستضافة**',
            'text_2' => 'شكراً لكم',
            'lines' => [['title' => 'استضافة אתר CF-12', 'quantity' => 2, 'price' => 10.0, 'total' => 20.0]],
            'taxname' => 'VAT',
            'taxrate' => 15,
            'tax' => 3.0,
            'total' => 23.0,
        ],
        'footer' => [
            'company_name' => 'Example Hosting',
            'display_bank_info' => 1,
            'bank_name' => 'Example Bank',
            'account_number' => '12345678',
            'bic' => 'EXAMPLE',
            'address_1' => '1 Example Street',
            'address_2' => null,
            'address_3' => null,
            'email' => 'billing@example.com',
            'phone' => '+20 100 000 0000',
            'company_vat' => 'VAT-123',
            'company_number' => 'REG-123',
            'www' => 'https://example.com',
            'signature' => 'شكراً لكم',
        ],
    ]];
}

test('invoice PDFs render buyers in the chosen language and restore the request locale', function (string $locale, bool $rtl): void {
    $previous = Locale::getDefault();
    (new ClientFence\Translate())->setLocale('de_DE')->setup();
    try {
        [$di, $data] = invoicePdfFixture($locale);
        $pdf = InvoicePdf::render($di, $data, $locale);

        expect($pdf)->toStartWith('%PDF-')
            ->toContain($rtl ? '/Direction /R2L' : '/Direction /L2R')
            ->and(Locale::getDefault())->toBe('de_DE');
    } finally {
        (new ClientFence\Translate())->setLocale($previous)->setup();
    }
})->with([
    'Arabic' => ['ar_SA', true],
    'Hebrew' => ['he_IL', true],
    'Persian' => ['fa_IR', true],
    'Hindi' => ['hi_IN', false],
    'English' => ['en_US', false],
]);

test('PDF documents use a font that has the letters of their language', function (string $locale, string $font): void {
    [$di] = invoicePdfFixture($locale);

    expect(ClientFence\Mod\Invoice\RtlPdf::document($di, $locale, 'Test')->getFontFamily())->toBe($font);
})->with([
    'Hindi (Devanagari, not in DejaVu Sans)' => ['hi_IN', 'freesans'],
    'Bengali (not in DejaVu Sans)' => ['bn_BD', 'freesans'],
    'Thai' => ['th_TH', 'freeserif'],
    'Korean' => ['ko_KR', 'cid0kr'],
    'Japanese' => ['ja_JP', 'cid0jp'],
    'Urdu (its heh and yeh are not in DejaVu Sans)' => ['ur_PK', 'freeserif'],
    'Chinese (Simplified)' => ['zh_CN', 'cid0cs'],
    'Chinese (Hong Kong)' => ['zh_HK', 'cid0ct'],
    'Arabic' => ['ar_SA', 'dejavusans'],
    'English' => ['en_US', 'dejavusans'],
]);

test('invoice PDF failures restore the request locale', function (): void {
    $previous = Locale::getDefault();
    (new ClientFence\Translate())->setLocale('de_DE')->setup();
    try {
        [$di, $data] = invoicePdfFixture();
        $di['mod_service'] = $di->protect(static function (): never {
            throw new RuntimeException('PDF rendering failed');
        });

        expect(fn () => InvoicePdf::render($di, $data, 'ar_SA'))->toThrow(RuntimeException::class, 'PDF rendering failed');
        expect(Locale::getDefault())->toBe('de_DE');
    } finally {
        (new ClientFence\Translate())->setLocale($previous)->setup();
    }
});

test('admin invoice PDFs reject a language that is not installed', function (): void {
    $app = Mockery::mock(ClientFence\App::class);
    $app->shouldReceive('getRequest')->once()->andReturn(Request::create('/invoice/pdf/' . str_repeat('a', 32), 'GET', ['lang' => 'zz_ZZ']));
    $controller = new Admin();
    $di = new Pimple\Container(['is_admin_logged' => true]);
    $di['mod_service'] = $di->protect(fn () => new class {
        public function checkPermissionsAndThrowException(string ...$args): void
        {
        }
    });
    $controller->setDi($di);

    expect(fn () => $controller->get_pdf($app, str_repeat('a', 32)))
        ->toThrow(ClientFence\InformationException::class, 'Language not found');
});

test('invoice PDFs use the Document Title and Tax Number Label settings when set (GitHub #9)', function (string $title, string $label, array $expected): void {
    [$di, $data] = invoicePdfFixture('en_US');
    $data['footer'] += ['invoice_title' => $title, 'tax_label' => $label];
    $data['seller']['VAT Number'] = '12 345 678 901';
    $data['buyer'] = ['Name' => 'Example Client', 'VAT Number' => '98 765 432 109'];
    $html = (new ReflectionMethod(InvoicePdf::class, 'html'))->invoke(null, $di, $data, static fn (mixed $amount): string => (string) $amount, 'en_US');

    expect($html)->toContain(...$expected);
})->with([
    'set' => ['Tax Invoice', 'ABN', ['>Tax Invoice CF-00001</h1>', 'ABN: 12 345 678 901', 'ABN: 98 765 432 109', '<b>ABN</b> VAT-123']],
    'empty' => ['', '', ['>Invoice Number: CF-00001</h1>', 'VAT Number: 12 345 678 901', '<b>VAT ID</b> VAT-123']],
]);

test('Hindi, Bengali and Kannada PDFs are labelled in English, other languages in their own', function (string $locale, string $labels): void {
    expect(ClientFence\Mod\Invoice\RtlPdf::labels($locale))->toBe($labels);
})->with([
    'Hindi' => ['hi_IN', 'en_US'],
    'Bengali' => ['bn_BD', 'en_US'],
    'Kannada' => ['kn_IN', 'en_US'],
    'Arabic' => ['ar_SA', 'ar_SA'],
    'Korean' => ['ko_KR', 'ko_KR'],
]);

test('a PDF labelled in English writes its dates in English too', function (string $locale): void {
    [$di, $data] = invoicePdfFixture($locale);
    $html = (new ReflectionMethod(InvoicePdf::class, 'html'))->invoke(null, $di, $data, fn (mixed $amount): string => (string) $amount, $locale);

    expect($html)->toContain('Oct 1, 2026')->toContain('Oct 15, 2026');
})->with(['Bengali' => ['bn_BD'], 'Kannada' => ['kn_IN'], 'Hindi' => ['hi_IN']]);

test('the PDF of an invoice without a due date has no Due Date row (CF-773)', function (): void {
    [$di, $data] = invoicePdfFixture('en_US');
    $html = static fn (?string $due): string => (new ReflectionMethod(InvoicePdf::class, 'html'))->invoke(null, $di, ['invoice' => ['due_at' => $due] + $data['invoice']] + $data, static fn (mixed $amount): string => (string) $amount, 'en_US');

    expect($html(null))->not->toContain('Due Date')->toContain('Invoice Date')
        ->and($html('2026-10-15 12:00:00'))->toContain('Due Date');
});

test('the template PDF of an invoice without a due date has no Due Date line (CF-775)', function (): void {
    preg_match("#<div class='InvoiceInfo'>.*?</div>#s", (string) file_get_contents(PATH_MODS . '/Invoice/templates/pdf/default-invoice.twig'), $facts);
    $twig = new Twig\Environment(new Twig\Loader\ArrayLoader(['facts' => $facts[0]]));
    $twig->addExtension(new Twig\Extra\Intl\IntlExtension());
    $twig->addExtension(new ClientFence\Twig\Extension\RtlDateExtension('en_US', false));
    $twig->addFilter(new Twig\TwigFilter('trans', static fn (string $text): string => $text));
    $html = static fn (?string $due): string => $twig->render('facts', ['invoice' => ['serie_nr' => 'CF-1', 'created_at' => '2026-10-01 12:00:00', 'due_at' => $due, 'status' => 'unpaid'], 'locale' => 'en_US']);

    expect($html(null))->not->toContain('Due Date')->toContain('Invoice Date')
        ->and($html('2026-10-15 12:00:00'))->toContain('Due Date: Oct 15, 2026');
});

test('the invoice PDF labels the company number and escapes the custom client fields copied onto the invoice', function (): void {
    [$di, $data] = invoicePdfFixture('en_US');
    $data['buyer'] = ['Name' => 'Example Client', 'Company Number' => '12345', 'custom:0' => 'Ref <b>x</b>: <script>alert(1)</script>'];
    $html = (new ReflectionMethod(InvoicePdf::class, 'html'))->invoke(null, $di, $data, static fn (mixed $amount): string => (string) $amount, 'en_US');

    expect($html)->toContain('Company Number: 12345')
        ->toContain('Ref &lt;b&gt;x&lt;/b&gt;: &lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>');
});

test('in a right-to-left PDF a line title keeps its right-to-left dates on a line of their own', function (string $title, string $dates): void {
    [$di, $data] = invoicePdfFixture('ar_SA');
    $data['invoice']['lines'] = [['title' => $title . ' (' . $dates . ')', 'quantity' => 1, 'price' => 10, 'total' => 10]];
    $text = ClientFence\Mod\Invoice\RtlPdf::text(true);
    $html = (new ReflectionMethod(InvoicePdf::class, 'html'))->invoke(null, $di, $data, static fn (mixed $amount): string => (string) $amount, 'ar_SA');

    expect($html)->toContain($text($title) . '<br>' . $text($dates));
})->with(['Latin name' => ['QA BB Premium Managed Mail Service for Teams'], 'mixed name with an option' => ['QA BB Managed بريد إلكتروني Mail Plus (Priority Mail Archive)'], 'two-line name' => ["example.com\nPremium Hosting"], 'number name' => ['24-7'], 'symbol name' => ['+∞']])->with(['ICU 74 dates' => ['٢٨ ديسمبر ٢٠٢٦ م - ٢٧ يناير ٢٠٢٧ م'], 'ICU 76 dates' => ["٢٨\u{200F}/١٢\u{200F}/٢٠٢٦ - ٢٧\u{200F}/٠١\u{200F}/٢٠٢٧"]]);

test('in a right-to-left PDF a title with an option in brackets stays whole', function (string $locale, string $title): void {
    [$di, $data] = invoicePdfFixture($locale);
    $data['invoice']['lines'] = [['title' => $title, 'quantity' => 1, 'price' => 10, 'total' => 10]];
    $html = (new ReflectionMethod(InvoicePdf::class, 'html'))->invoke(null, $di, $data, static fn (mixed $amount): string => (string) $amount, $locale);

    expect($html)->toContain(ClientFence\Mod\Invoice\RtlPdf::text(true)($title));
})->with(['Arabic' => ['ar_SA', 'بريد - أعمال (أرشيف ٢٤ ساعة)'], 'Persian' => ['fa_IR', "میزبانی وب نیمه\u{200C}اختصاصی (بایگانی ۲۴ ساعته)"], 'Arabic number range' => ['ar_SA', 'رصيد الرسائل (١٠ - ٢٠)'], 'Persian number range' => ['fa_IR', 'بسته پیامک (۱۰۰ - ۲۰۰)']]);

test('an SVG logo coloured by a style sheet is drawn in its colours', function (): void {
    [$di, $data] = invoicePdfFixture();
    $data['logo_source'] = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="40" height="10" viewBox="0 0 40 10"><style>.a{fill:#336699}</style><rect class="a" width="40" height="10"/></svg>');
    preg_match_all('/stream\r?\n(.*?)\r?\n?endstream/s', InvoicePdf::render($di, $data, 'ar_SA'), $streams);

    expect(implode("\n", array_map(static fn (string $stream): string => (string) @gzuncompress($stream), $streams[1])))->toContain('0.200000 0.400000 0.600000 rg');
});

test('an SVG logo passes only its outer presentation attributes to a group around the drawing', function (): void {
    $draw = static function (string $svg): string {
        $pdf = Mockery::mock(TCPDF::class)->shouldIgnoreMissing();
        $pdf->shouldReceive('getFontFamily')->andReturn('dejavusans');
        $pdf->shouldReceive('ImageSVG')->once()->with(Mockery::capture($image), Mockery::andAnyOtherArgs());
        ClientFence\Mod\Invoice\RtlPdf::logo($pdf, 'data:image/svg+xml;base64,' . base64_encode($svg));

        return $image;
    };
    $start = '<?xml version="1.0"?><!-- logo --><!DOCTYPE svg><svg viewBox="0 0 24 24"';
    $attributes = ' fill="none" fill-rule="evenodd" stroke="#0f766e" stroke-width="1.8" stroke-linecap="round" style=\'opacity:0.8\'';
    $drawing = '<path d="M3 21l18 0"/><circle cx="12" cy="12" r="3" fill="red"/>';
    $plain = $start . '>' . $drawing . '</svg>';

    expect($draw($start . $attributes . '>' . $drawing . '</svg>'))
        ->toBe('@' . $start . $attributes . '><g' . $attributes . '>' . $drawing . '</g></svg>')
        ->and($draw($plain))->toBe('@' . $plain)
        ->and($draw('<svg fill="none" stroke="currentColor">' . $drawing . '</svg>'))
        ->toBe('@<svg fill="none" stroke="currentColor"><g fill="none" stroke="#000000">' . $drawing . '</g></svg>')
        ->and($draw('<svg fill="none"/>'))->toBe('@<svg fill="none"/>');
});

test('an ordinary paid invoice with notes and bank details stays on one page', function (): void {
    [$di, $data] = invoicePdfFixture();
    $data['seller'] = ['Name' => 'Example Hosting', 'Address 1' => '1 Example Street', 'Address 2' => 'Example City', 'Address 3' => 'Example Country', 'Phone' => '1 5550100', 'Email' => 'billing@example.com', 'VAT Number' => 'VAT-1', 'Company Number' => 'REG-1'];
    $data['invoice'] = array_replace($data['invoice'], [
        'status' => 'paid',
        'text_1' => 'Thank you, **Alice**.',
        'text_2' => 'Please quote the invoice number.',
        'lines' => array_fill(0, 6, ['title' => 'Web hosting', 'quantity' => 1, 'price' => 10.0, 'total' => 10.0]),
        'payments' => array_fill(0, 2, ['date' => '2026-10-02 10:00:00', 'method' => 'Stripe', 'transaction' => 'pi_1', 'amount' => 30.0]),
    ]);

    expect(preg_match_all('#/Type\s*/Page\b#', InvoicePdf::render($di, $data, 'en_US')))->toBe(1);
});

test('the PDF names the tax once: the rule name and its rate, or Tax when the invoice has no tax name (CF-1057)', function (): void {
    [$di, $data] = invoicePdfFixture('en_US');
    $html = static fn (?string $name): string => (new ReflectionMethod(InvoicePdf::class, 'html'))->invoke(null, $di, ['invoice' => ['taxname' => $name, 'taxrate' => 21, 'tax' => 21] + $data['invoice']] + $data, static fn (mixed $amount): string => (string) $amount, 'en_US');

    expect($html('VAT'))->toContain('VAT 21%')->not->toContain('21% Tax')
        ->and($html(null))->toContain('Tax 21%');
});
