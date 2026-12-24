<?php

declare(strict_types=1);

// An invoice number such as FOSS00123 stays "#FOSS00123" in a right-to-left (Arabic) email summary.
test('an invoice email shows the invoice number left to right in its summary', function (string $code): void {
    expect(file_get_contents(PATH_MODS . "/Invoice/templates/email/{$code}.html.twig"))
        ->toContain('<span dir="ltr">#{{ invoice.serie_nr|default(\'\') }}</span>');
})->with(['mod_invoice_card_failed', 'mod_invoice_created', 'mod_invoice_due_after', 'mod_invoice_paid', 'mod_invoice_payment_reminder']);

test('an invoice email sentence shows the invoice number left to right', function (string $code): void {
    expect(file_get_contents(PATH_MODS . "/Invoice/templates/email/{$code}.html.twig"))
        ->toContain('<strong dir="ltr">#\' ~ (invoice.serie_nr')
        ->not->toContain('<strong>#\' ~ (invoice.serie_nr');
})->with(['mod_invoice_card_failed', 'mod_invoice_due_after', 'mod_invoice_paid', 'mod_invoice_payment_reminder']);

test('the reminder of an invoice without a due date does not name one (CF-773)', function (): void {
    expect(file_get_contents(PATH_MODS . '/Invoice/templates/email/mod_invoice_payment_reminder.html.twig'))
        ->toContain('{% if invoice.due_at|default(\'\') %}<p style="margin:0 0 16px;">{% set days_left')
        ->toContain('{% set email_preheader %}{% if invoice.due_at|default(\'\') %}');
});
