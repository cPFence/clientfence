<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

declare(strict_types=1);

use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

// ClientFence: the staff product page's Configuration tab (mod_product_manage.html.twig).
test('the Configuration tab includes the product type\'s config section only while its module is on', function (bool $on): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Product/templates/admin/mod_product_manage.html.twig', [
        'product' => new PermissiveStub(['id' => 4, 'type' => 'custom']),
        'guest' => new PermissiveStub(['extension_is_on' => $on]),
    ]);
    $pane = substr($html, (int) strpos($html, 'id="tab-config"'), 3000);

    // The custom type's config section (mod_servicecustom_config.html.twig) has the plugin field.
    expect($pane)->toContain('id="tab-config"')
        ->and(str_contains($pane, 'name="plugin"'))->toBe($on);
})->with([
    'module on' => [true],
    'module off' => [false],
]);

// ClientFence: the product page widget slots, as the client page has (admin.client.manage.tabs/panes).
test('the product page shows a module\'s tab and its content in its widget slots, and adds nothing without one', function (): void {
    $product = new PermissiveStub(['id' => 4, 'type' => 'custom']);
    $render = static fn (Closure $widgets): string => (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Product/templates/admin/mod_product_manage.html.twig', [
        'product' => $product,
        'guest' => new PermissiveStub(['extension_is_on' => true]),
    ], widgets: $widgets);
    $slots = ['admin.product.manage.tabs' => '<li id="module-tab"></li>', 'admin.product.manage.panes' => '<div id="module-pane"></div>'];
    $seen = [];
    $html = $render(static function (string $slot, array $context = []) use ($slots, $product, &$seen): string {
        $seen[$slot] = ($context['product'] ?? null) === $product;

        return $slots[$slot] ?? '';
    });

    expect($seen)->toMatchArray(['admin.product.manage.tabs' => true, 'admin.product.manage.panes' => true])
        // The tab in the tab list, its content after the last core tab's content.
        ->and(strpos($html, 'id="module-tab"'))->toBeLessThan(strpos($html, 'class="tab-content'))
        ->and(strpos($html, 'id="tab-links"'))->toBeLessThan(strpos($html, 'id="module-pane"'))
        ->and(str_replace($slots, '', $html))->toBe($render(static fn (): string => ''));
});

// ClientFence (CF-705): the Links tab's Build a link offers the quantity, options and add-ons that the order page reads.
test('Build a link offers what the product has on sale, and nothing for a product without it', function (): void {
    $builder = static function (array $product, array $groups): string {
        $value = static fn (int $id, string $title, bool $hidden = false): array => ['id' => $id, 'title' => $title, 'hidden' => $hidden];
        $option = static fn (int $id, string $type, array $values, bool $hidden = false): array => ['id' => $id, 'title' => "Option <{$id}>", 'type' => $type, 'qty_min' => 2, 'qty_max' => 0, 'unit' => 'GB', 'hidden' => $hidden, 'values' => $values];
        $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Product/templates/admin/mod_product_manage.html.twig', [
            'product' => new PermissiveStub(['id' => 4, 'type' => 'custom'] + $product),
            'guest' => new PermissiveStub(['extension_is_on' => true]),
            'admin' => new PermissiveStub([
                'product_product_options_get' => ['groups' => $groups, 'all_groups' => []],
                'product_option_group_get' => ['options' => [
                    $option(11, 'select', [$value(21, 'Small'), $value(22, 'Old', true)]),
                    $option(12, 'yesno', [$value(23, '')]),
                    $option(13, 'quantity', [$value(24, '')]),
                    $option(14, 'radio', [$value(25, 'Gone')], true),
                    $option(15, 'radio', [$value(26, 'Gone', true)]),
                ]],
                'product_get_pairs' => [4 => 'Plan', 7 => 'Backups', 8 => 'Support'],
            ]),
        ]);

        return substr($html, (int) strpos($html, 'id="cf-link-builder"'), (int) strpos($html, 'id="cf-link-url"') - (int) strpos($html, 'id="cf-link-builder"'));
    };
    $addon = static fn (int $id, string $title, bool $quantity): array => ['id' => $id, 'title' => $title, 'allow_quantity_select' => $quantity];
    $names = static function (string $html): array {
        preg_match_all('/ name="([^"]+)"/', $html, $found);

        return $found[1];
    };

    $html = $builder(['allow_quantity_select' => true, 'addons' => [$addon(7, 'Backups', true), $addon(8, 'Support', false), $addon(9, 'Off sale', true)]], [3]);
    expect($names($html))->toBe(['quantity', 'promo', 'options[11]', 'options[12]', 'options[13]', 'addons[7][selected]', 'addons[7][quantity]', 'addons[8][selected]'])
        ->and($html)->toContain('Option &lt;11&gt;</label>')->toContain('<option value="21">Small</option>')->not->toContain('value="22"')
        ->toContain('min="2" max="100000"');

    $html = $builder(['allow_quantity_select' => false, 'addons' => []], []);
    expect($names($html))->toBe(['promo'])->and($html)->not->toContain('<fieldset');
});
