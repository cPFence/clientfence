<?php

declare(strict_types=1);

/**
 * ClientFence: a knowledge base for signed-in clients only (CF-433) sends a visitor on any of its
 * pages to sign in (then back to the page); with the option off, or for a signed-in client, the
 * pages open as before.
 */

use ClientFence\Security\AuthenticationRequiredException;

function openKbPage(string $page, bool $clientsOnly, bool $signedIn): string
{
    $service = Mockery::mock(ClientFence\Mod\Support\Service::class);
    $service->allows('kbClientsOnly')->andReturn($clientsOnly);
    $module = Mockery::mock(ClientFence\Module::class);
    $module->allows('getService')->andReturn($service);

    $di = new Pimple\Container();
    $di['mod'] = $di->protect(static fn (): object => $module);
    $di['is_client_logged'] = static fn (): bool => $signedIn ?: throw new AuthenticationRequiredException('client');
    $di['api_guest'] = new class {
        public function support_kb_category_get(array $data): array
        {
            return ['slug' => $data['slug']];
        }

        public function support_kb_article_get(array $data): array
        {
            return ['slug' => $data['slug']];
        }
    };

    $app = Mockery::mock(ClientFence\App::class);
    $app->allows('render')->andReturnUsing(static fn (string $template): string => $template);

    $controller = new ClientFence\Mod\Support\Controller\Client();
    $controller->setDi($di);

    return match ($page) {
        'index' => $controller->get_kb_index($app),
        'category' => $controller->get_kb_category($app, 'general'),
        'article' => $controller->get_kb_article($app, 'general', 'first-steps'),
    };
}

test('a visitor is sent to sign in on every knowledge base page while it is for clients only', function (string $page): void {
    expect(fn (): string => openKbPage($page, true, false))->toThrow(AuthenticationRequiredException::class)
        ->and(openKbPage($page, true, true))->toBe('mod_support_kb_' . $page)
        ->and(openKbPage($page, false, false))->toBe('mod_support_kb_' . $page);
})->with(['index', 'category', 'article']);
