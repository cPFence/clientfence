<?php

declare(strict_types=1);

use Tests\Support\StrictTemplateRenderer;

// ClientFence: the client's profile page gives a module a slot for its tab button and one for its tab pane.
test('the profile page gives a module its tab and pane slots with the profile', function (): void {
    $seen = [];
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_THEMES . '/palisade/html/mod_client_profile.html.twig', [
        'profile' => ['id' => 7, 'email' => 'jo@example.com', 'first_name' => 'Jo', 'last_name' => 'Client', 'country' => 'US'] + array_fill_keys([
            'email_approved', 'currency', 'billing_email', 'gender', 'birthday', 'company', 'company_vat', 'company_number', 'po_number', 'phone_cc', 'phone', 'address_1', 'address_2', 'city', 'state', 'postcode', 'timezone',
        ], ''),
    ], widgets: static function (string $slot, array $context = []) use (&$seen): string {
        $seen[$slot] = $context['profile']['id'] ?? null;

        return '<i data-slot="' . $slot . '"></i>';
    });

    expect(array_intersect_key($seen, ['client.client.profile.tabs' => 0, 'client.client.profile.panes' => 0]))
        ->toBe(['client.client.profile.tabs' => 7, 'client.client.profile.panes' => 7])
        ->and($html)->toMatch('#<nav class="nav nav-tabs card-header-tabs">.*<i data-slot="client\.client\.profile\.tabs"></i>\s*</nav>#s')
        ->and($html)->toMatch('#<div class="tab-content">.*<i data-slot="client\.client\.profile\.panes"></i>\s*</div>#s');
});

// A theme without its own profile page shows the module's. The renderer finds Palisade's page under that name, so this reads the file.
test("the module's own profile page has the same slots", function (): void {
    expect((string) file_get_contents(PATH_MODS . '/Client/templates/client/mod_client_profile.html.twig'))
        ->toMatch("#\{\{ render_widgets\('client\.client\.profile\.tabs', \{ profile: profile \}\) \}\}\s*</nav>#")
        ->toMatch("#\{\{ render_widgets\('client\.client\.profile\.panes', \{ profile: profile \}\) \}\}\s*</div>#");
});
