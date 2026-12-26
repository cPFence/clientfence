<?php

declare(strict_types=1);

use ClientFence\Http\CookieNames;
use ClientFence\Http\CookieQueue;
use ClientFence\Twig\TwigFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

test('configureCsrf expires the legacy cookie with matching attributes', function (): void {
    $di = Tests\Helpers\container();
    $request = Request::create('https://localhost/');
    $request->cookies->set(CookieNames::LEGACY_CSRF, 'legacy-token');
    $di['request'] = $request;
    $di['cookie_queue'] = new CookieQueue();

    $session = Mockery::mock(ClientFence\Session::class);
    $session->shouldReceive('get')->once()->with('csrf_token')->andReturn('current-token');
    $di['session'] = $session;

    (new TwigFactory($di))->configureCsrf();

    $response = new Response();
    $di['cookie_queue']->applyToResponse($response);
    $cookies = [];
    foreach ($response->headers->getCookies() as $cookie) {
        $cookies[$cookie->getName()] = $cookie;
    }

    expect($cookies[CookieNames::CSRF]->getValue())->toBe('current-token')
        ->and($cookies[CookieNames::LEGACY_CSRF]->getExpiresTime())->toBeLessThan(time())
        ->and($cookies[CookieNames::LEGACY_CSRF]->isSecure())->toBeTrue()
        ->and($cookies[CookieNames::LEGACY_CSRF]->isHttpOnly())->toBeFalse()
        ->and($cookies[CookieNames::LEGACY_CSRF]->getSameSite())->toBe($cookies[CookieNames::CSRF]->getSameSite());
});

test('getDefaultCurrencyCode returns null instead of crashing when the currency table is missing patched columns', function (): void {
    $di = Tests\Helpers\container();

    $currencyRepository = Mockery::mock(ClientFence\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('findDefault')
        ->once()
        ->andThrow(new class('Column not found: 1054 Unknown column t0.format_pattern') extends RuntimeException implements Doctrine\DBAL\Exception {});

    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['em']->shouldReceive('getRepository')
        ->with(ClientFence\Mod\Currency\Entity\Currency::class)
        ->andReturn($currencyRepository);

    $factory = new TwigFactory($di);
    $result = (new ReflectionMethod($factory, 'getDefaultCurrencyCode'))->invoke($factory);

    expect($result)->toBeNull();
});

test('with nobody signed in, email shows the localized company address and the guest API hides it (GitHub #51)', function (): void {
    $guest = apiEndpoint(new ClientFence\Mod\System\Api\Guest());
    $di = $guest->getDi();
    unset($di['em']);
    $di['auth'] = Mockery::mock(ClientFence\Authorization::class, ['isClientLoggedIn' => false, 'isAdminLoggedIn' => false]);
    $system = Mockery::mock(ClientFence\Mod\System\Service::class);
    $system->allows('getCompany')->with('sr_Cyrl_RS')->andReturn(['name' => 'Тесла', 'address_1' => 'Главна 1']);
    $system->allows('getParamValue')->with('hide_company_public')->andReturn(1);
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['system' => $system]));
    $guest->setService($system);

    $twig = (new TwigFactory($di))->createEmailEnvironment('UTC', 'sr_Cyrl_RS');

    expect($twig->createTemplate('{{ guest.system_company.name }}, {{ guest.system_company.address_1 }}')->render())->toBe('Тесла, Главна 1')
        ->and($guest->company(['locale' => 'sr_Cyrl_RS']))->not->toHaveKey('address_1');
});

test('the email signature is in the email\'s language, else the default one, else the company signature (forum #181)', function (array $email, string $locale, string $expected): void {
    $di = Tests\Helpers\container();
    unset($di['em']);
    $di['mod_config'] = $di->protect(fn (string $name): array => $email);
    $system = Mockery::mock(['getCompany' => ['name' => 'Acme', 'signature' => 'Acme team']]);
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['system' => $system]));

    expect((string) (new TwigFactory($di))->createEmailEnvironment('UTC', $locale)->createTemplate('{{ guest.system_email.signature }}')->render())->toBe($expected);
})->with([
    'a German version' => [['signature' => 'Thanks', 'signature_de_de' => 'Danke'], 'de_DE', 'Danke'],
    'a blank version' => [['signature' => 'Thanks', 'signature_de_de' => ' '], 'de_DE', 'Thanks'],
    'no email signature' => [['signature' => ''], 'de_DE', 'Acme team'],
]);

test('a signature on several lines keeps its lines in the HTML email; its HTML stays safe (CF-421)', function (string $signature, string $expected): void {
    $di = Tests\Helpers\container();
    unset($di['em']);
    $di['mod_config'] = $di->protect(fn (string $name): array => ['signature' => $signature]);

    // The saved copies of the templates print it inside one paragraph.
    expect((string) (new TwigFactory($di))->createEmailEnvironment('UTC', 'en_US')->createTemplate('<p>{{ guest.system_email.signature }}</p>')->render())->toBe($expected);
})->with([
    'plain lines' => ["Thanks,\nThe Acme team", "<p>Thanks,<br>\nThe Acme team</p>"],
    'lines with bold' => ["Thanks,\n<b>Acme</b>", "<p>Thanks,<br>\n<b>Acme</b></p>"],
    'a script is removed' => ["Thanks<script>alert(1)</script>", '<p>Thanks</p>'],
    'its own line breaks' => ["Thanks,<br>\nAcme", "<p>Thanks,<br />\nAcme</p>"],
]);

test('a sign-in (password, passkey or Google) returns only to an address of its own area', function (?string $from, ClientFence\Twig\Enum\AppArea $area, ?string $expected): void {
    $di = Tests\Helpers\container();
    $session = Mockery::mock(ClientFence\Session::class);
    $session->allows('get')->with('redirect_uri')->andReturn('client/balance');
    $session->allows('get')->with('redirect_area')->andReturn($from);
    $di['session'] = $session;

    expect(TwigFactory::redirectUri($di, $area))->toBe($expected);
})->with([
    'a client page, then the staff sign-in' => ['client', ClientFence\Twig\Enum\AppArea::ADMIN, null],
    'a client page, then the client sign-in' => ['client', ClientFence\Twig\Enum\AppArea::CLIENT, 'client/balance'],
    'an admin page, then the client sign-in' => ['admin', ClientFence\Twig\Enum\AppArea::CLIENT, null],
    'saved before this change' => [null, ClientFence\Twig\Enum\AppArea::ADMIN, 'client/balance'],
]);

test('a site with its own email replaces a set Help Email Address (GitHub #155)', function (array $settings, array $presentation, bool $public, ?string $expected): void {
    $method = new ReflectionMethod(ClientFence\Twig\TwigFactory::class, 'siteHelpEmail');

    expect($method->invoke(null, $settings, $presentation, $public)['help_email_address'] ?? null)->toBe($expected);
})->with([
    'brand email replaces the address' => [['help_email_address' => 'help@main.test'], ['company' => ['email' => 'support@brand.test']], true, 'support@brand.test'],
    'a hidden brand email clears it instead' => [['help_email_address' => 'help@main.test'], ['company' => ['email' => 'support@brand.test']], false, ''],
    'main site keeps the address' => [['help_email_address' => 'help@main.test'], [], false, 'help@main.test'],
    'brand without an email keeps it' => [['help_email_address' => 'help@main.test'], ['company' => ['name' => 'Brand']], true, 'help@main.test'],
    'an empty address stays empty' => [['help_email_address' => ''], ['company' => ['email' => 'support@brand.test']], true, ''],
]);


test('markdown_to_html keeps a single line break from the editor in emails and pages (CF-575)', function (): void {
    $di = Tests\Helpers\container();
    unset($di['em']);
    $di['mod_config'] = $di->protect(fn (string $name): array => []);
    $text = "{% apply markdown_to_html %}Also new:\n\\- **Card auto-pay**\n\\- Bulk IPs\n\nThe team{% endapply %}";
    $factory = new TwigFactory($di);
    $page = new Twig\Environment(new Twig\Loader\ArrayLoader());
    $page->addExtension(new Twig\Extra\Markdown\MarkdownExtension());
    (new ReflectionMethod($factory, 'configureRuntimeLoaders'))->invoke($factory, $page);

    foreach ([$factory->createEmailEnvironment('UTC', 'en_US'), $page] as $twig) {
        expect($twig->createTemplate($text)->render())
            ->toContain("<p>Also new:<br />\n- <strong>Card auto-pay</strong><br />\n- Bulk IPs</p>")
            ->toContain('<p>The team</p>');
    }
});

test('the admin area keeps the staff member\'s time zone while a client is signed in too (CF-854)', function (bool $adminArea, ?string $staffZone, string $expected): void {
    $di = Tests\Helpers\container();
    $di['request'] = Request::create('/', cookies: [CookieNames::TIMEZONE => 'Europe/Berlin']);
    $di['cookie_queue'] = new CookieQueue();
    $di['auth'] = Mockery::mock(ClientFence\Authorization::class, ['isClientLoggedIn' => true, 'isAdminLoggedIn' => true]);
    $session = Mockery::mock(ClientFence\Session::class);
    $session->allows('get')->with('client_id')->andReturn(5);
    $session->allows('get')->with('admin')->andReturn(['id' => 1]);
    $di['session'] = $session;
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->allows('load')->with('Client', 5)->andReturn((object) ['timezone' => 'America/New_York']);
    $di['db']->allows('load')->with('Admin', 1)->andReturn((object) ['timezone' => $staffZone]);

    expect((new ReflectionMethod(TwigFactory::class, 'resolveTimezoneForActiveUser'))->invoke(new TwigFactory($di), $adminArea))->toBe($expected);
})->with([
    'admin area: the staff member\'s' => [true, 'Asia/Tokyo', 'Asia/Tokyo'],
    'admin area, none set: the browser\'s' => [true, null, 'Europe/Berlin'],
    'client area: the client\'s' => [false, 'Asia/Tokyo', 'America/New_York'],
]);
