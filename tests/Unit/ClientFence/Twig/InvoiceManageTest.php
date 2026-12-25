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

// CF-713: the API gives every line tax 0; the invoice's tax is shared over its taxed lines.
test('the lines of a sent invoice show their share of its tax', function (float $tax, array $lines, array $shown): void {
    $line = ['id' => 2, 'title' => 'Example', 'type' => 'custom', 'quantity' => 1, 'tax' => 0, 'order_id' => null, 'task' => ''];
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Invoice/templates/admin/mod_invoice_invoice.html.twig', [
        'invoice' => new PermissiveStub([
            'id' => 1, 'nr' => 1, 'status' => 'unpaid', 'approved' => true, 'currency' => 'USD', 'created_at' => '2026-12-01 10:00:00', 'due_at' => '2099-01-01 10:00:00',
            'paid_at' => '', 'reminded_at' => '', 'notes' => '', 'client' => false, 'total' => 5, 'balance_due' => 5, 'tax' => $tax, 'amount_paid' => 0, 'credit_applied' => 0,
            'lines' => array_map(static fn (array $data): array => ['total' => $data[0], 'taxed' => $data[1]] + $line, $lines),
        ]),
        'admin' => new PermissiveStub(['invoice_card_get' => false, 'invoice_refund_gateway' => false]),
    ]);
    preg_match_all('#<td class="text-center">(-?\$[\d.]+)</td>#', $html, $cells);

    expect($cells[1])->toBe($shown);
})->with([
    'a taxed and an untaxed line' => [4.00, [[80, true], [80, false]], ['$4.00', '$0.00']],
    'two taxed lines' => [5.00, [[80, true], [20, true]], ['$4.00', '$1.00']],
    'a price that includes tax, with its rounding cents' => [33.20, [[166.40, true]], ['$33.20']],
    'a discount line' => [3.60, [[80, true], [-8, true]], ['$4.00', '-$0.40']],
    'no tax' => [0.00, [[80, true], [80, false]], ['$0.00', '$0.00']],
    'no tax with a discount line' => [0.00, [[80, true], [-8, true]], ['$0.00', '$0.00']],
]);

test('the staff invoice page shows "-" for no due date', function (): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Invoice/templates/admin/mod_invoice_invoice.html.twig', [
        'invoice' => new PermissiveStub([
            'id' => 1, 'nr' => 1, 'status' => 'unpaid', 'approved' => true, 'currency' => 'USD', 'created_at' => '2026-12-01 10:00:00', 'due_at' => '',
            'paid_at' => '', 'reminded_at' => '', 'notes' => '', 'client' => false, 'total' => 5, 'balance_due' => 5, 'tax' => 0, 'amount_paid' => 0, 'credit_applied' => 0,
            'lines' => [],
        ]),
        'admin' => new PermissiveStub(['invoice_card_get' => false, 'invoice_refund_gateway' => false]),
    ]);

    expect($html)->toContain('<dt>Date Due</dt><dd>-</dd>');
});

// CF-775
test('the staff invoice page says Overdue from the day after the due date', function (string $day, bool $approved, bool $overdue, ?array $pending = null): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Invoice/templates/admin/mod_invoice_invoice.html.twig', [
        'invoice' => new PermissiveStub([
            'id' => 1, 'nr' => 1, 'status' => 'unpaid', 'approved' => $approved, 'currency' => 'USD', 'created_at' => '2026-12-01 10:00:00', 'due_at' => date('Y-m-d 00:00:00', (int) strtotime($day)),
            'paid_at' => '', 'reminded_at' => '', 'notes' => '', 'client' => false, 'total' => 5, 'balance_due' => 5, 'tax' => 0, 'amount_paid' => 0, 'credit_applied' => 0, 'pending_payment' => $pending,
            'lines' => [],
        ]),
        'admin' => new PermissiveStub(['invoice_card_get' => false, 'invoice_refund_gateway' => false]),
    ]);

    expect(str_contains($html, '<span class="badge bg-red-lt">Overdue'))->toBe($overdue);
})->with(['the due day' => ['today', true, false], 'the day after' => ['yesterday', true, true], 'a draft' => ['yesterday', false, false],
    'a payment clearing (CF-810)' => ['yesterday', true, false, ['amount' => '5.00', 'currency' => 'USD', 'created_at' => '2026-12-20 10:00:00']]]);

test('Apply Promotion does not offer a promotion with no uses left', function (): void {
    $promo = static fn (int $id, ?int $max, int $used): array => ['id' => $id, 'code' => 'CODE' . $id, 'description' => '', 'maxuses' => $max, 'used' => $used];
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Invoice/templates/admin/mod_invoice_promo_modal.html.twig', [
        'promo_invoice_id' => 1, 'promo_orders' => [['rel_id' => 9, 'title' => 'Hosting']],
        'admin' => new PermissiveStub(['product_promo_get_list' => ['list' => [$promo(1, null, 7), $promo(2, 0, 7), $promo(3, 2, 1), $promo(4, 2, 2)]]]),
    ], hasPermission: static fn (): bool => true);

    preg_match_all('/<option value="(\d+)">CODE/', $html, $offered);
    expect($offered[1])->toBe(['1', '2', '3']);
});

test('the invoice page gives a module a slot at the end of its actions', function (): void {
    $seen = [];
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Invoice/templates/admin/mod_invoice_invoice.html.twig', [
        'invoice' => new PermissiveStub([
            'id' => 1, 'nr' => 1, 'status' => 'unpaid', 'approved' => true, 'currency' => 'USD', 'created_at' => '2026-12-01 10:00:00', 'due_at' => '2099-01-01 10:00:00',
            'paid_at' => '', 'reminded_at' => '', 'notes' => '', 'client' => false, 'total' => 5, 'balance_due' => 5, 'tax' => 0, 'amount_paid' => 0, 'credit_applied' => 0, 'lines' => [],
        ]),
        'admin' => new PermissiveStub(['invoice_card_get' => false, 'invoice_refund_gateway' => false]),
    ], widgets: static function (string $slot, array $context = []) use (&$seen): string {
        $seen[$slot] = $context['invoice']['id'] ?? null;

        return '<i data-slot="' . $slot . '"></i>';
    });

    expect($seen['admin.invoice.manage.actions'] ?? null)->toBe(1)
        ->and($html)->toMatch('#cf-summary-actions">.*<i data-slot="admin\.invoice\.manage\.actions"></i>\s*</div>#s');
});
