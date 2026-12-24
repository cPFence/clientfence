<?php

declare(strict_types=1);

/**
 * ClientFence: the Palisade sign-up page (/signup) goes on to ?back= (the checkout's "Create an account")
 * under the sign-in page's rule, and keeps it on its "Sign in" links.
 */

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class PalisadeSignupGuestStub
{
    public function __call(string $name, array $args): mixed
    {
        return match ($name) {
            'clientfence_signup_info' => ['open' => true, 'terms_url' => '', 'privacy_url' => ''],
            'system_company' => ['email' => ''],
            'client_required', 'system_countries', 'client_custom_fields' => [],
            default => false,
        };
    }
}

function renderPalisadeSignup(string $back, ?object $guest = null): string
{
    $loader = new ChainLoader([
        new ArrayLoader([
            'layout_public.html.twig' => '{% block body %}{% endblock %}',
            'partials/auth_shell.html.twig' => '{% block auth_content %}{% endblock %}',
            'macro_functions.html.twig' => '{% macro recaptcha() %}{% endmacro %}',
        ]),
        new FilesystemLoader([PATH_THEMES . '/palisade/html', PATH_MODS . '/Client/templates/client']),
    ]);
    $twig = new Environment($loader, ['strict_variables' => true, 'autoescape' => 'html']);
    $twig->addFilter(new TwigFilter('trans', static fn (string $text): string => $text));
    $twig->addFilter(new TwigFilter('url', static fn (string $path, array $query = []): string => '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : '')));
    $twig->addFilter(new TwigFilter('api_url', static fn (string $path, array $query = [], string $role = 'client'): string => "/api/{$role}/{$path}"));
    $twig->addFunction(new TwigFunction('fb_api_form', static fn (): string => ''));
    $twig->addFunction(new TwigFunction('antispam_honeypot', static fn (): array => ['enabled' => false]));
    $twig->addFunction(new TwigFunction('render_widgets', static fn (string $slot, array $context = []): string => '[' . $slot . ' ' . ($context['form'] ?? '') . ']'));

    return $twig->render('mod_page_signup.html.twig', [
        'client' => null,
        'settings' => [],
        'CSRFToken' => 'token',
        'request' => ['back' => $back],
        'guest' => $guest ?? new PalisadeSignupGuestStub(),
    ]);
}

test('the sign-up goes on to a safe back path and keeps it on its sign-in links, else to the client area', function (): void {
    expect(renderPalisadeSignup('/cart'))->toContain('data-redirect="/cart"')
        ->toContain('href="/login?back=%2Fcart"')
        ->and(renderPalisadeSignup('//evil.example'))->toContain('data-redirect="/"')->not->toContain('evil.example')
        ->and(renderPalisadeSignup('https://x'))->toContain('data-redirect="/"')->not->toContain('https://x');
});

test('the sign-up shows the custom fields on the order form as their type, and not the others', function (): void {
    $guest = new class {
        public function __call(string $name, array $args): mixed
        {
            return match ($name) {
                'clientfence_signup_info' => ['open' => true, 'terms_url' => '', 'privacy_url' => ''],
                'system_company' => ['email' => ''],
                'client_required', 'system_countries' => [],
                'client_custom_fields' => [
                    'custom_1' => ['title' => 'IVA status', 'active' => true, 'required' => true, 'type' => 'dropdown', 'description' => 'As on your tax record',
                        'options' => [['value' => 'Exento', 'label' => 'Exempt']], 'show_order' => true],
                    'custom_2' => ['title' => 'Website', 'active' => true, 'required' => false, 'type' => 'link', 'description' => '', 'options' => [], 'show_order' => false],
                ],
                default => false,
            };
        }
    };
    $html = renderPalisadeSignup('/', $guest);

    expect($html)->toContain('<select class="form-select" id="su-custom_1" name="custom_1" required aria-describedby="su-custom_1-hint">')
        ->toContain('<option value="Exento">Exempt</option>')
        ->toContain('As on your tax record')
        ->not->toContain('name="custom_2"');
});

test('the box that refuses marketing email is there while the settings ask, and is never ticked', function (bool $asks): void {
    $twig = new Environment(new FilesystemLoader(PATH_MODS . '/Client/templates/client/widgets'), ['strict_variables' => true, 'autoescape' => 'html']);
    $twig->addFilter(new TwigFilter('trans', static fn (string $text): string => $text));
    $html = $twig->render('mod_client_signup_marketing.html.twig', ['csp_nonce' => 'n', 'guest' => new class($asks) {
        public function __construct(public readonly bool $client_asks_marketing)
        {
        }
    }]);

    if ($asks) {
        expect($html)->toContain('<input type="hidden" name="extra[marketing_optout]" value="0">', 'name="extra[marketing_optout]" value="1">', 'Do not email me news and offers')
            ->not->toContain(' checked>')->not->toContain(' required');
    } else {
        expect(trim($html))->toBe('');
    }
})->with([true, false]);

test('each sign-up form gives a module a slot for its own fields', function (): void {
    expect(renderPalisadeSignup('/'))->toMatch('#<form.*\[client\.page\.signup\.form\.fields signup\].*<button type="submit".*</form>#s');

    // The order page hides it with the rest of the sign-up; without a module there is no box around it.
    expect((string) file_get_contents(PATH_THEMES . '/palisade/html/mod_order_product.html.twig'))
        ->toContain("render_widgets('client.page.signup.form.fields', { form: 'order' })", '{% if module_fields|trim %}<div data-bf-signup-part>{{ module_fields }}</div>{% endif %}')
        ->and((string) file_get_contents(PATH_MODS . '/Page/templates/client/mod_page_signup.html.twig'))
        ->toMatch("#<form.*render_widgets\('client\.page\.signup\.form\.fields', \{ form: 'signup' \}\).*</form>#s");
});
