<?php

declare(strict_types=1);

use Tests\Support\StrictTemplateRenderer;

// ClientFence: the hosting account page gives a module a slot for its tab button and one for its tab pane.
test('the hosting account page gives a module its tab and pane slots with the account', function (): void {
    $account = ['order_id' => 7, 'title' => 'Business', 'domain' => 'example.net', 'plan' => 'Business', 'status' => 'active',
        'expires_at' => null, 'email' => true, 'mail_server' => false, 'features' => ['usage', 'server', 'email', 'dns', 'backups', 'login']];
    $seen = [];
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Servicehosting/templates/client/mod_servicehosting_account.html.twig', [
        'account' => $account,
    ], widgets: static function (string $slot, array $context = []) use (&$seen): string {
        $seen[$slot] = $context['account']['order_id'] ?? null;

        return '<i data-slot="' . $slot . '"></i>';
    });

    expect(array_intersect_key($seen, ['client.servicehosting.account.tabs' => 0, 'client.servicehosting.account.panes' => 0]))
        ->toBe(['client.servicehosting.account.tabs' => 7, 'client.servicehosting.account.panes' => 7])
        ->and($html)->toMatch('#<ul class="nav nav-pills clientfence-hosting-tabs[^"]*"[^>]*>.*<i data-slot="client\.servicehosting\.account\.tabs"></i>\s*</ul>#s')
        ->and($html)->toMatch('#<div class="tab-content">.*<i data-slot="client\.servicehosting\.account\.panes"></i>\s*</div>#s');
});
