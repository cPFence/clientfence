<?php

declare(strict_types=1);

use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

test('bulk actions supply the translated labels for their results', function (string $template, array $labels): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/' . $template . '.html.twig', [
        'request' => new PermissiveStub(['ajax' => true]),
    ], hasPermission: static fn (string $module, ?string $permission): bool => ($module === 'order' && $permission === 'view') || $permission === 'manage_invoices');

    foreach ($labels as $key => $label) {
        expect($html)->toContain('data-bf-' . $key . '="' . $label . '"');
    }
})->with([
    'invoice counts' => ['Invoice/templates/admin/mod_invoice_index', ['processed' => 'Processed']],
    'tickets and senders' => ['Support/templates/admin/mod_support_tickets_bulk', ['tickets' => 'Tickets', 'blocked' => 'Blocked senders']],
    'renewals' => ['Client/templates/admin/mod_client_manage', ['invoices' => 'Invoices', 'services' => 'Services', 'skipped' => 'Skipped']],
]);

test('admin actions keep the confirmation for the reloaded page', function (string $template, string $message): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_ROOT . '/' . $template . '.html.twig', [
        'order' => ['id' => 17, 'status' => 'active'],
        'part' => 'script',
        'action' => 'order/batch_delete',
    ]);

    expect($html)->toContain('window.clientfenceReloadWith("' . $message . '")');
})->with([
    'domain sync' => ['modules/Servicedomain/templates/admin/mod_servicedomain_commands', 'Domain synchronized with registrar'],
    'delete selected' => ['themes/admin_default/html/partial_batch_delete', 'Deleted.'],
]);
