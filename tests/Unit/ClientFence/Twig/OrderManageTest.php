<?php

declare(strict_types=1);

use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

/** An API stub: the calls in `$answers` (a closure gets the call's arguments), anything else a permissive stub (null answers stay null). */
function orderManageApi(array $answers): object
{
    return new class($answers) {
        public function __construct(private readonly array $answers)
        {
        }

        public function __call(string $name, array $args): mixed
        {
            if (($this->answers[$name] ?? null) instanceof Closure) {
                return $this->answers[$name](...$args);
            }

            return array_key_exists($name, $this->answers) ? $this->answers[$name] : new PermissiveStub();
        }

        public function __get(string $name): mixed
        {
            return $this->__call($name, []);
        }

        public function __isset(string $name): bool
        {
            return true;
        }
    };
}

// ClientFence: the staff order page's Service Management tab (mod_order_manage.html.twig).
test('the Service Management tab shows the order form answers next to a module\'s admin-only section, not next to a core type\'s', function (bool $clientSection, bool $form, string $status = 'pending_setup', string $text = 'This order does not have a provisioned service yet.', string $type = 'example'): void {
    // The order as order/get gives it: every field the order page and its partials read (unset ones null).
    preg_match_all('/\border\.([a-z_]+)/', implode('', array_map('file_get_contents', glob(PATH_MODS . '/Order/templates/admin/mod_order_*.html.twig'))), $fields);
    $order = ['id' => 1, 'service_type' => $type, 'form_id' => 5, 'status' => $status, 'title' => 'Example', 'created_at' => '2026-11-24 10:00:00',
        'currency' => 'USD', 'price' => 5, 'total' => 5, 'quantity' => 1, 'client' => ['id' => 7, 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.com', 'company' => null], 'meta' => []]
        + array_fill_keys($fields[1], null);
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Order/templates/admin/mod_order_manage.html.twig', [
        'order' => $order,
        // The section exists in the admin templates, the service is not provisioned yet.
        'admin' => orderManageApi(['system_template_exists' => true, 'order_service' => null]),
        'guest' => orderManageApi(['system_template_exists' => $clientSection, 'extension_is_on' => true]),
    ]);
    $pane = substr($html, (int) strpos($html, 'id="tab-service"'), 4000);

    expect($html)->toContain('href="#tab-service"')
        ->and($pane)->toContain($text)
        ->and(str_contains($pane, 'name="config[form_id]"'))->toBe($form);
})->with([
    'a module\'s admin-only section' => [false, true],
    'a core type with a client section too (hosting, domain)' => [true, false],
    'an order set active by hand' => [true, false, 'active', 'This order has no service, usually because its status was changed by hand'],
    'a custom order set active by hand' => [true, false, 'active', 'This order has no service, usually because its status was changed by hand', 'custom'],
]);

test('a custom order with a service has the Service Management tab only for its order form answers', function (?int $formId, bool $tab): void {
    preg_match_all('/\border\.([a-z_]+)/', implode('', array_map('file_get_contents', glob(PATH_MODS . '/Order/templates/admin/mod_order_*.html.twig'))), $fields);
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Order/templates/admin/mod_order_manage.html.twig', [
        'order' => ['id' => 1, 'service_type' => 'custom', 'form_id' => $formId, 'status' => 'active', 'title' => 'Example', 'created_at' => '2026-11-24 10:00:00',
            'currency' => 'USD', 'price' => 5, 'total' => 5, 'quantity' => 1, 'client' => ['id' => 7, 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.com', 'company' => null], 'meta' => []]
            + array_fill_keys($fields[1], null),
        'admin' => orderManageApi(['system_template_exists' => static fn (array $data): bool => $data['file'] === 'mod_servicecustom_manage.html.twig', 'order_service' => ['id' => 3]]),
        'guest' => orderManageApi(['system_template_exists' => false, 'extension_is_on' => true]),
    ]);

    expect(str_contains($html, 'href="#tab-service"'))->toBe($tab)
        ->and(str_contains($html, 'name="config[form_id]"'))->toBe($tab)
        ->and($html)->not->toContain('This order has no service')
        ->and($html)->not->toContain('does not have a provisioned service yet')
        ->and($html)->not->toContain('Update the custom service values');
})->with(['no form' => [null, false], 'with form answers' => [5, true]]);

// ClientFence: the order page widget slots, as the client page has (admin.client.manage.tabs/panes).
test('the order page shows a module\'s tab and its content in its widget slots with the order and its service, and adds nothing without one', function (): void {
    preg_match_all('/\border\.([a-z_]+)/', implode('', array_map('file_get_contents', glob(PATH_MODS . '/Order/templates/admin/mod_order_*.html.twig'))), $fields);
    $order = ['id' => 1, 'service_type' => 'example', 'status' => 'pending_setup', 'title' => 'Example', 'created_at' => '2026-11-24 10:00:00',
        'currency' => 'USD', 'price' => 5, 'total' => 5, 'quantity' => 1, 'client' => ['id' => 7, 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.com', 'company' => null], 'meta' => [], 'config' => []]
        + array_fill_keys($fields[1], null);
    $render = static fn (Closure $widgets): string => (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Order/templates/admin/mod_order_manage.html.twig', [
        'order' => $order,
        'admin' => orderManageApi(['system_template_exists' => false]),
        'guest' => orderManageApi(['system_template_exists' => false, 'extension_is_on' => true]),
    ], hasPermission: static fn (string $module, ?string $permission): bool => [$module, $permission] === ['order', 'manage'] || [$module, $permission] === ['client', 'view'] || [$module, $permission] === ['support', 'view'], widgets: $widgets);
    $slots = ['admin.order.manage.tabs' => '<li id="module-tab"></li>', 'admin.order.manage.panes' => '<div id="module-pane"></div>', 'admin.order.manage.move_client' => '<p id="module-note"></p>'];
    $seen = $orders = [];
    $html = $render(static function (string $slot, array $context = []) use ($slots, &$seen, &$orders): string {
        $orders[$slot] = $context['order']['id'] ?? null;
        // No type section here, so no service: the key is there, null.
        $seen[$slot] = ($context['order']['id'] ?? null) === 1 && array_key_exists('service', $context) && $context['service'] === null;

        return $slots[$slot] ?? '';
    });

    expect($seen)->toMatchArray(['admin.order.manage.tabs' => true, 'admin.order.manage.panes' => true])
        ->and(strpos($html, 'id="module-tab"'))->toBeLessThan(strpos($html, 'class="tab-content'))
        ->and(strpos($html, 'id="tab-support"'))->toBeLessThan(strpos($html, 'id="module-pane"'))
        // CF-1067: the Support tab with the right to view tickets, no Invoices tab without the right to view invoices.
        ->and($html)->toContain('href="#tab-support"', 'id="tab-support"')->not->toContain('tab-invoices')
        ->and($orders['admin.order.manage.move_client'] ?? null)->toBe(1)
        ->and(preg_match('#id="moveClientId".*</p><p id="module-note"></p>\s*</div>\s*<div class="modal-footer">#s', $html))->toBe(1)
        // The module's note replaces the general text about servers; everything else stays the same.
        ->and($html)->not->toContain('Nothing changes on servers')
        ->and($plain = $render(static fn (): string => ''))->toContain('Nothing changes on servers')
        ->and($render(static fn (): string => "\n"))->toContain('Nothing changes on servers')
        ->and(str_replace($slots, '', $html))->toBe(preg_replace('#\s*<p class="text-muted mb-0">Nothing changes on servers[^<]*</p>#', '', $plain));
});

test('the move window of a hosting or domain order shows the general text about servers and the module\'s note', function (string $type): void {
    preg_match_all('/\border\.([a-z_]+)/', implode('', array_map('file_get_contents', glob(PATH_MODS . '/Order/templates/admin/mod_order_*.html.twig'))), $fields);
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Order/templates/admin/mod_order_manage.html.twig', [
        'order' => ['id' => 1, 'service_type' => $type, 'status' => 'pending_setup', 'title' => 'Example', 'created_at' => '2026-11-24 10:00:00',
            'currency' => 'USD', 'price' => 5, 'total' => 5, 'quantity' => 1, 'client' => ['id' => 7, 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.com', 'company' => null], 'meta' => [], 'config' => []]
            + array_fill_keys($fields[1], null),
        'admin' => orderManageApi(['system_template_exists' => false, 'order_service' => null]),
        'guest' => orderManageApi(['system_template_exists' => false, 'extension_is_on' => true]),
    ], hasPermission: static fn (string $module, ?string $permission): bool => [$module, $permission] === ['order', 'manage'] || [$module, $permission] === ['client', 'view'], widgets: static fn (string $slot): string => $slot === 'admin.order.manage.move_client' ? '<p id="module-note"></p>' : '');

    expect(preg_match('#Nothing changes on servers[^<]*</p>\s*<p id="module-note"></p>#', $html))->toBe(1);
})->with(['hosting', 'domain']);

// ClientFence: a past billing date does not mean that the domain expired.
test('the domain summary separates registrar expiry from the next payment', function (string $expiry, string $expected): void {
    preg_match_all('/\border\.([a-z_]+)/', implode('', array_map('file_get_contents', glob(PATH_MODS . '/Order/templates/admin/mod_order_*.html.twig'))), $fields);
    $order = ['id' => 1, 'service_type' => 'domain', 'status' => 'active', 'title' => 'example.test', 'invoice_option' => 'issue-invoice', 'product_id' => 1, 'created_at' => '2020-01-01', 'expires_at' => '2021-06-10',
        'currency' => 'USD', 'price' => 5, 'total' => 5, 'quantity' => 1, 'client' => new PermissiveStub(), 'meta' => []]
        + array_fill_keys($fields[1], null);
    $domain = new PermissiveStub(['expires_at' => $expiry, 'registered_at' => '2020-01-01', 'synced_at' => '', 'requests' => [], 'unsupported_actions' => []]);
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Order/templates/admin/mod_order_manage.html.twig', [
        'order' => $order,
        'admin' => orderManageApi(['system_template_exists' => true, 'order_service' => $domain]),
        'guest' => orderManageApi(['extension_is_on' => true]),
    ]);
    $summary = explode('id="tab-service"', $html)[0];

    expect($summary)->toContain('<dt>Domain Expiry</dt><dd>' . $expected . '</dd>', '<dt>Next Due Date</dt><dd>Jun 10, 2021</dd>')
        ->not->toContain('Expired ·');
})->with([
    'future expiry' => ['2099-06-10', 'Jun 10, 2099'],
    'unknown expiry' => ['', '-'],
]);

test('the staff order page counts the days to the renewal only until its date', function (string $date, int $counted): void {
    preg_match_all('/\border\.([a-z_]+)/', implode('', array_map('file_get_contents', glob(PATH_MODS . '/Order/templates/admin/mod_order_*.html.twig'))), $fields);
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Order/templates/admin/mod_order_manage.html.twig', [
        'order' => ['id' => 1, 'service_type' => 'example', 'status' => 'active', 'title' => 'Example', 'created_at' => '2026-11-24 10:00:00', 'expires_at' => date('Y-m-d H:i:s', strtotime($date)),
            'currency' => 'USD', 'price' => 5, 'total' => 5, 'quantity' => 1, 'client' => ['id' => 7, 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.com', 'company' => null], 'meta' => []]
            + array_fill_keys($fields[1], null),
        'admin' => orderManageApi(['system_template_exists' => false]),
        'guest' => orderManageApi(['system_template_exists' => false, 'extension_is_on' => true]),
    ]);

    expect(preg_match('#<dt>Renewal Date</dt><dd>[^<]+ <span class="text-secondary">\(\d+ days?\)</span></dd>#', $html))->toBe($counted)
        ->and(preg_match('#-\d+ days?\b#', $html))->toBe(0);
})->with(['before it' => ['+9 days', 1], 'later that day' => ['+2 hours', 1], 'just after it' => ['-2 hours', 0], 'after it' => ['-9 days', 0]]);

test('the staff order page says when a paid renewal that waits goes through (CF-827)', function (?string $until, bool $shown): void {
    preg_match_all('/\border\.([a-z_]+)/', implode('', array_map('file_get_contents', glob(PATH_MODS . '/Order/templates/admin/mod_order_*.html.twig'))), $fields);
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Order/templates/admin/mod_order_manage.html.twig', [
        'order' => ['id' => 1, 'service_type' => 'domain', 'status' => 'active', 'title' => 'example.be', 'created_at' => '2026-11-24 10:00:00', 'renewal_waits_until' => $until,
            'currency' => 'USD', 'price' => 5, 'total' => 5, 'quantity' => 1, 'client' => new PermissiveStub(), 'meta' => []]
            + array_fill_keys($fields[1], null),
        'admin' => orderManageApi(['system_template_exists' => false]),
        'guest' => orderManageApi(['system_template_exists' => false, 'extension_is_on' => true]),
    ]);

    expect(str_contains($html, 'The renewal is paid. The registrar accepts it only from Nov 26, 2027, and it goes through by itself then.'))->toBe($shown);
})->with([['2027-11-26 14:14:36', true], [null, false]]);
