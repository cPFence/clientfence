<?php

declare(strict_types=1);

use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

// ClientFence (CF-845): the promotion pages offer add-ons next to products, marked, and the list links to the add-on's page.
test('the promotion pages list add-ons apart from products', function (): void {
    $admin = ['product_get_pairs' => [4 => 'Plan'], 'product_addon_get_pairs' => [7 => 'Backups', 8 => 'Support']];
    $render = static fn (string $page, array $context): string => (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . "/Product/templates/admin/{$page}.html.twig", $context, hasPermission: static fn (): bool => true);

    $edit = $render('mod_product_promo', ['admin' => new PermissiveStub($admin), 'promo' => new PermissiveStub(['id' => 1, 'products' => ['4', '7'], 'include_addons' => true])]);
    $list = $render('mod_product_promos', ['admin' => new PermissiveStub($admin + ['product_promo_get_list' => ['list' => [
        new PermissiveStub(['id' => 1, 'applies_to' => [4 => 'Plan', 7 => 'Backups']]),
    ]]])]);
    $box = static fn (string $html, int $id): string => preg_match('~<input type="checkbox" name="products\[\]" value="' . $id . '".*?</tr>~s', $html, $m) === 1 ? $m[0] : '';

    expect($box($edit, 4))->toContain(' checked')->not->toContain('Add-on')
        ->and($box($edit, 7))->toContain(' checked')->toContain('Add-on')
        ->and($box($edit, 8))->toContain('Support')->not->toContain(' checked')
        ->and($edit)->toContain('name="include_addons" value="1" checked')
        ->and($box($list, 4))->not->toContain('Add-on')
        ->and($box($list, 7))->toContain('Add-on')
        ->and($list)->toContain('name="include_addons" value="0" checked')
        ->toMatch('~product/manage/4[^>]*>Plan</a><br~')
        ->toMatch('~product/addon/7[^>]*>Backups</a> <span class="badge~');
});
