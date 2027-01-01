<?php

declare(strict_types=1);

/**
 * ClientFence: quote and statement PDFs from an installed custom-quote.twig or custom-statement.twig
 * (CustomPdf), as invoices from custom-invoice.twig; without one, the built-in layout.
 */

use ClientFence\Mod\Invoice\CustomPdf;
use ClientFence\Mod\Invoice\PdfPresentation;
use ClientFence\Mod\Invoice\QuotePdf;
use ClientFence\Mod\Invoice\StatementPdf;

/** A container for the PDF renderers; the Twig environment records what it renders. */
function customPdfContainer(): Pimple\Container
{
    $di = new Pimple\Container();
    $system = new class {
        public function getCompany(?string $lang = null): array
        {
            return ['name' => 'Northstar Hosting Ltd', 'address_1' => '12 Harbour Road', 'email' => 'billing@northstar.example', 'logo_url' => SYSTEM_URL . 'public/branding/logo.png'];
        }

        public function getParamValue(string $key, mixed $default = null): mixed
        {
            return 'A4';
        }
    };
    $currency = new class {
        public function formatCurrency(mixed $amount, string $code, array $attrs = [], ?string $locale = null): string
        {
            return $code . ' ' . number_format((float) $amount, 2);
        }
    };
    $tax = new class {
        public function ruleName(string $name, float $rate, mixed ...$rest): string
        {
            return $name;
        }
    };
    $extension = new class {
        public function getCoreAndActiveModules(): array
        {
            return [];
        }
    };
    $invoice = new ClientFence\Mod\Invoice\Service();
    $invoice->setDi($di);
    $di['mod_service'] = $di->protect(static fn (string $module, string $sub = ''): object => match (strtolower($module)) {
        'system' => $system, 'currency' => $currency, 'extension' => $extension, 'invoice' => $sub === 'Tax' ? $tax : $invoice,
    });
    $di['twig'] = new class(new Twig\Loader\ArrayLoader(), ['strict_variables' => true]) extends Twig\Environment {
        public array $rendered = [];
        public array $vars = [];

        public function render($name, array $context = []): string
        {
            $this->vars[$name] = $context;

            return $this->rendered[$name] = parent::render($name, $context);
        }
    };
    $di['twig']->addFilter(new Twig\TwigFilter('trans', static fn (?string $text, ?array $values = null): string => __trans((string) $text, $values)));
    $di['twig']->addFilter(new Twig\TwigFilter('format_currency', $currency->formatCurrency(...)));
    // TwigFactory::createBaseEnvironment(): no date format chosen (CF-403), so the starting files print their dates as stored.
    $di['twig']->addFilter(new Twig\TwigFilter('format_date', static fn (mixed $date, mixed $timezone = null, ?string $locale = null): string => 'formatted ' . $date));
    $di['twig']->addGlobal('date_pattern', '');
    $di['twig_factory'] = new class($di) {
        public function __construct(private readonly Pimple\Container $di)
        {
        }

        public function createBaseEnvironment(): Twig\Environment
        {
            return $this->di['twig'];
        }
    };

    return $di;
}

test('quotes and statements use their installed custom layout, else the built-in one', function (string $document, array $data, array $shown): void {
    (new ClientFence\Translate())->setLocale('en_US')->setup();
    $render = static fn (Pimple\Container $di): string => $document === 'quote' ? QuotePdf::render($di, $data, 'en_US') : StatementPdf::render($di, $data, 'en_US');
    $custom = CustomPdf::DIR . "/custom-{$document}.twig";
    expect(is_file($custom))->toBeFalse()
        ->and(PdfPresentation::allowsTemplate($document, 'custom'))->toBeFalse()
        ->and(PdfPresentation::allowsTemplate($document, 'default'))->toBeTrue();

    // Without the file: the built-in TCPDF layout, no template.
    $di = customPdfContainer();
    expect($render($di))->toStartWith('%PDF-')->toContain('TCPDF')->toMatch('#/Subtype\s*/Image\b#')
        ->and($di['twig']->rendered)->toBe([]);

    // The shipped starting file copied as the custom layout.
    copy(CustomPdf::DIR . "/default-{$document}.twig", $custom);
    try {
        $di = customPdfContainer();
        $pdf = $render($di);
        expect($pdf)->toStartWith('%PDF-')->not->toContain('TCPDF')
            ->and(array_keys($di['twig']->rendered))->toBe(["custom-{$document}.twig"])
            ->and($di['twig']->rendered["custom-{$document}.twig"])->toContain(...$shown)
            ->and($di['twig']->vars["custom-{$document}.twig"]['logo_source'])->toBe(PATH_ROOT . '/public/branding/logo.png')
            ->and(PdfPresentation::allowsTemplate($document, 'custom'))->toBeTrue()
            // The other document, and a site that picks the default layout, are unchanged.
            ->and(PdfPresentation::allowsTemplate($document === 'quote' ? 'statement' : 'quote', 'custom'))->toBeFalse()
            ->and(CustomPdf::wanted($document, ['template' => 'default']))->toBeFalse()
            ->and(CustomPdf::wanted($document, []))->toBeTrue()
            ->and(Locale::getDefault())->toBe('en_US')
            // Staff-only quote notes never reach the PDF, which is also emailed.
            ->and($di['twig']->vars["custom-{$document}.twig"][$document])->not->toHaveKey('admin_notes');
    } finally {
        unlink($custom);
    }
})->with([
    'quote' => ['quote', [
        'id' => 4, 'number' => 'Q-4', 'hash' => str_repeat('a', 40), 'client_id' => null,
        'recipient' => ['company' => 'Acme Web', 'name' => 'Sarah Ahmed', 'email' => 'sarah@acme.example', 'country' => 'GB'],
        'currency' => 'USD', 'subject' => 'Website <rebuild>', 'open' => false, 'valid_until' => '2026-12-31',
        'proposal' => "Line one\nLine two", 'customer_notes' => '', 'admin_notes' => 'Staff only', 'taxname' => 'VAT', 'taxrate' => 20.0,
        'items' => [['description' => 'UI design', 'quantity' => 2, 'price' => 600.0, 'discount' => 12.5, 'taxed' => true, 'amount' => 1050.0]],
        'subtotal' => 1050.0, 'tax' => 210.0, 'total' => 1260.0, 'created_at' => '2026-12-01 10:00:00',
    ], [
        'Quote #Q-4', 'Website &lt;rebuild&gt;', 'Line one<br />', 'Valid until: 2026-12-31', 'UI design *', '12.5%',
        'USD 1,050.00', 'VAT (20%)', 'USD 210.00', 'USD 1,260.00', 'Northstar Hosting Ltd', '12 Harbour Road', 'Sarah Ahmed',
    ]],
    'statement' => ['statement', [
        'client' => ['id' => 7, 'name' => 'Sarah Ahmed', 'company' => '', 'email' => 'sarah@acme.example', 'lang' => ''],
        'currency' => 'USD', 'from' => '2026-04-01', 'to' => '', 'opening' => 70.0,
        'lines' => [['date' => '2026-04-15', 'title' => 'Payment', 'detail' => 'Bank transfer', 'debit' => 0.0, 'credit' => 10.0, 'balance' => 80.0]],
        'debit' => 0.0, 'credit' => 10.0, 'closing' => 80.0,
    ], [
        'Account statement', 'Statement period: 2026-04-01 – ' . date('Y-m-d'), 'Client number: 7', 'Opening balance',
        'USD 70.00', 'Bank transfer', 'USD 80.00', 'Northstar Hosting Ltd',
    ]],
]);
