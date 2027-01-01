<?php

declare(strict_types=1);

use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

/**
 * A staff page as a member with every right of $module and none elsewhere: any other module's API refuses, as Api\Dispatcher does.
 *
 * @param array<string, mixed> $answers what an admin API call gives, by name
 * @param array<string, mixed> $context
 */
function renderWithRightsOf(string $module, string $template, array $answers = [], array $context = []): string
{
    $admin = new class($module, $answers) {
        // The calls and modules open to every staff member (Api\Dispatcher, `can_always_access`).
        private const OPEN = ['extension_config_get', 'extension_get_navigation', 'system_is_allowed'];

        public function __construct(private readonly string $module, private readonly array $answers)
        {
        }

        public function __call(string $name, array $arguments): mixed
        {
            $called = strtok($name, '_');
            if (!in_array($called, [$this->module, 'profile', 'clientfence'], true) && !in_array($name, self::OPEN, true)) {
                throw new ClientFence\Exception('You do not have access to the :mod module', [':mod' => $called], 725);
            }

            return $this->answers[$name] ?? (in_array($name, ['system_is_allowed', 'clientfence_backup_access', 'clientfence_setup_allowed'], true) ? false : new PermissiveStub());
        }
    };

    return (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . "/{$template}.html.twig", ['admin' => $admin] + $context, hasPermission: static fn (string $asked): bool => $asked === $module);
}

// CF-858: a page of a module the staff member has every right to opened as a raw error when one part of it read another module.
test('a staff page leaves out the part that needs a right of another module', function (string $module, string $template, string $shown, string $leftOut): void {
    $guest = new PermissiveStub(['extension_is_on' => false]);

    expect(renderWithRightsOf($module, $template, context: ['guest' => $guest]))->toContain($shown)->not->toContain($leftOut);
})->with([
    'domains: the system settings tabs' => ['servicedomain', 'Servicedomain/templates/admin/mod_servicedomain_index', 'href="#tab-registrars"', 'system/update_params'],
    'promotions: the client groups' => ['product', 'Product/templates/admin/mod_product_promos', 'name="products[]"', 'name="client_groups[]"'],
    // Without the field the save keeps the promotion's groups.
    'a promotion: the client groups' => ['product', 'Product/templates/admin/mod_product_promo', 'name="products[]"', 'name="client_groups[]"'],
    'a promotion: its redemptions' => ['product', 'Product/templates/admin/mod_product_promo', 'name="products[]"', 'id="promo-redemptions"'],
    'system settings: the module list' => ['system', 'System/templates/admin/mod_system_settings', 'cf-sys-facts', 'cf-sys-modules'],
    'security: the system settings nobody used' => ['security', 'Security/templates/admin/mod_security_index', 'security/run_checks', 'system/update_params'],
]);

test('a choice from a list the staff member may not see keeps its saved value', function (string $module, string $template, array $answers, array $context, array $kept): void {
    expect(renderWithRightsOf($module, $template, $answers, $context))->toContain(...$kept);
})->with([
    'the client group that may order' => ['order', 'Clientfence/templates/admin/mod_clientfence_settings_store',
        ['extension_config_get' => ['store_mode' => 'testers', 'store_testers_group' => '3']], [], ['<option value="3" selected>#3</option>']],
    'the help desk of payment receipts' => ['invoice', 'Invoice/templates/admin/mod_invoice_settings_receipts',
        ['extension_config_get' => ['receipt_helpdesk' => '2']], [], ['<option value="2" selected>#2</option>']],
    // A lost filter would send the message to more clients.
    'who gets a mass message' => ['massmailer', 'Massmailer/templates/admin/mod_massmailer_message',
        [], ['msg' => new PermissiveStub(['id' => 1, 'filter' => ['client_groups' => ['3'], 'has_order' => ['7']]])],
        ['name="filter[client_groups]" value="3" checked', 'name="filter[has_order]" value="7" checked']],
]);

// CF-885: a button the API refuses for want of a right is not offered.
test('staff who may only view see no button to change', function (string $template, string $module, string $right, string $button): void {
    $page = static fn (array $rights): string => (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . "/{$template}.html.twig", ['admin' => new PermissiveStub(), 'guest' => new PermissiveStub(['extension_is_on' => false])],
        hasPermission: static fn (string $asked, ?string $key = null): bool => $asked === $module && ($key === null || in_array($key, $rights, true)));

    expect($page(['view']))->not->toContain($button)
        ->and($page(['view', $right]))->toContain($button);
})->with([
    'quotes: New Quote' => ['Invoice/templates/admin/mod_invoice_quotes', 'invoice', 'manage_invoices', 'New Quote'],
    'products: New Product' => ['Product/templates/admin/mod_product_index', 'product', 'manage_products', 'New Product'],
]);
