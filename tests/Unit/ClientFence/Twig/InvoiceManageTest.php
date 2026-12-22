<?php

declare(strict_types=1);

use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

// ClientFence (CF-706): the staff invoice page's line editor (mod_invoice_invoice.html.twig).
test('staff edit the lines of a draft directly and of an issued unpaid invoice with Edit, no others', function (string $status, bool $approved, string $type, bool $form, bool $edit): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Invoice/templates/admin/mod_invoice_invoice.html.twig', [
        'invoice' => new PermissiveStub([
            'id' => 1, 'nr' => 1, 'status' => $status, 'approved' => $approved, 'currency' => 'USD', 'created_at' => '2026-12-01 10:00:00', 'due_at' => '2099-01-01 10:00:00',
            'paid_at' => '', 'reminded_at' => '', 'notes' => '', 'client' => false, 'total' => 5, 'balance_due' => 5, 'tax' => 0, 'amount_paid' => 0, 'credit_applied' => 0,
            'lines' => [['id' => 2, 'type' => $type, 'title' => 'Example', 'quantity' => 1, 'price' => 5, 'taxed' => false, 'tax' => 0, 'total' => 5, 'order_id' => null, 'task' => '']],
        ]),
        'admin' => new PermissiveStub(['invoice_card_get' => false, 'invoice_refund_gateway' => false]),
    ], hasPermission: static fn (string $module, ?string $permission): bool => $permission === 'manage_invoices');

    expect(str_contains($html, 'name="new_item[title]"'))->toBe($form)
        ->and(str_contains($html, 'name="items[2][quantity]" value="1" min="1" required>'))->toBe($form)
        // CF-709: the trash icon marks the line for the save.
        ->and(str_contains($html, '<button type="button" class="btn btn-icon" name="items[2][remove]"'))->toBe($form)
        ->and(str_contains($html, 'id="invoice-lines-edit"'))->toBe($edit)
        ->and(str_contains($html, 'id="invoice-lines"'))->toBe($approved)
        ->and(str_contains($html, 'name="approve"'))->toBe(!$approved);
})->with([
    'draft' => ['unpaid', false, 'custom', true, false],
    'issued unpaid' => ['unpaid', true, 'custom', true, true],
    'paid' => ['paid', true, 'custom', false, false],
    'issued Add Funds' => ['unpaid', true, 'deposit', false, false],
]);
