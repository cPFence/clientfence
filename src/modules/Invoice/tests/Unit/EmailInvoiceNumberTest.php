<?php

declare(strict_types=1);

use ClientFence\Twig\Extension\ClientFenceExtension;
use Twig\Environment;
use Twig\Extension\AttributeExtension;
use Twig\Loader\ArrayLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

// An invoice number such as FOSS00123 stays "#FOSS00123" in a right-to-left (Arabic) email summary.
test('an invoice email shows the invoice number left to right in its summary', function (string $code): void {
    expect(file_get_contents(PATH_MODS . "/Invoice/templates/email/{$code}.html.twig"))
        ->toContain('<span dir="ltr">#{{ invoice.serie_nr|default(\'\') }}</span>');
})->with(['mod_invoice_card_failed', 'mod_invoice_created', 'mod_invoice_due_after', 'mod_invoice_paid', 'mod_invoice_payment_reminder']);

test('an invoice email sentence shows the invoice number left to right', function (string $code): void {
    expect(file_get_contents(PATH_MODS . "/Invoice/templates/email/{$code}.html.twig"))
        ->toContain('<strong dir="ltr">#\' ~ (invoice.serie_nr')
        ->not->toContain('<strong>#\' ~ (invoice.serie_nr');
})->with(['mod_invoice_card_failed', 'mod_invoice_created', 'mod_invoice_due_after', 'mod_invoice_paid', 'mod_invoice_payment_reminder']);

// GitHub #98: |trans would HTML-escape <strong> around the invoice number; |trans_html keeps the markup.
test('the new-invoice email keeps <strong> around the invoice number as HTML', function (): void {
    $source = (string) file_get_contents(PATH_MODS . '/Invoice/templates/email/mod_invoice_created.html.twig');
    expect($source)
        ->toContain("|trans_html({'%created_at%': invoice.created_at|default('')|format_date}, {'%number%': '<strong dir=\"ltr\">#' ~ (invoice.serie_nr|default(''))|e ~ '</strong>'})")
        ->not->toContain("|trans({'%created_at%': invoice.created_at|default('')|format_date})");

    $line = "{{ 'A new invoice (%number%) has been generated for your account. Please find the summary below.'|trans_html({}, {'%number%': '<strong dir=\"ltr\">#' ~ (invoice.serie_nr|default(''))|e ~ '</strong>'}) }}";
    $twig = new Environment(new ArrayLoader(['t' => $line]), ['autoescape' => 'html']);
    $extension = new ClientFenceExtension(Tests\Helpers\container());
    $twig->addExtension(new AttributeExtension(ClientFenceExtension::class));
    $twig->addRuntimeLoader(new FactoryRuntimeLoader([ClientFenceExtension::class => static fn (): ClientFenceExtension => $extension]));

    expect($twig->render('t', ['invoice' => ['serie_nr' => 'RG-1022']]))
        ->toBe('A new invoice (<strong dir="ltr">#RG-1022</strong>) has been generated for your account. Please find the summary below.')
        ->not->toContain('&lt;strong');
});
