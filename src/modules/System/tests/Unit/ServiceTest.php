<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\System\Service;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

use function Tests\Helpers\container;

test('emails show the email logo, else the raster logo', function (string $logo, string $emailLogo, ?string $expected): void {
    $result = Mockery::mock(Doctrine\DBAL\Result::class);
    $result->shouldReceive('fetchAllAssociative')->andReturn([
        ['param' => 'company_logo', 'value' => $logo],
        ['param' => 'company_logo_email', 'value' => $emailLogo],
    ]);
    $query = Mockery::mock(Doctrine\DBAL\Query\QueryBuilder::class);
    $query->shouldReceive('select', 'from', 'where', 'setParameter')->andReturnSelf();
    $query->shouldReceive('executeQuery')->andReturn($result);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('createQueryBuilder')->andReturn($query);
    $di = container();
    $di['dbal'] = $dbal;
    $service = new Service();
    $service->setDi($di);

    expect($service->getCompany()['logo_url_email'])->toBe($expected);
})->with([
    'not set' => ['public/branding/logo.png', '', SYSTEM_URL . 'public/branding/logo.png'],
    'uploaded' => ['public/branding/logo.png', 'public/uploads/brand/logo-email-0123456789abcdef.png', SYSTEM_URL . 'public/uploads/brand/logo-email-0123456789abcdef.png'],
    'full URL' => ['public/branding/logo.png', 'https://cdn.example.com/mail-logo.png', 'https://cdn.example.com/mail-logo.png'],
    'SVG fallback' => ['public/uploads/brand/logo-0123456789abcdef.svg', '', null],
    'SVG email URL' => ['public/branding/logo.png', 'https://cdn.example.com/mail-logo.SVG?v=2', null],
]);

test('emails put an uploaded dark logo on the dark header', function (string $dark, string $emailLogo, ?string $expected, string $logo = 'public/uploads/brand/logo-0123456789abcdef.png'): void {
    $result = Mockery::mock(Doctrine\DBAL\Result::class);
    $result->shouldReceive('fetchAllAssociative')->andReturn([
        ['param' => 'company_logo', 'value' => $logo],
        ['param' => 'company_logo_dark', 'value' => $dark],
        ['param' => 'company_logo_email', 'value' => $emailLogo],
    ]);
    $query = Mockery::mock(Doctrine\DBAL\Query\QueryBuilder::class);
    $query->shouldReceive('select', 'from', 'where', 'setParameter')->andReturnSelf();
    $query->shouldReceive('executeQuery')->andReturn($result);
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('createQueryBuilder')->andReturn($query);
    $di = container();
    $di['dbal'] = $dbal;
    $service = new Service();
    $service->setDi($di);

    expect($service->getCompany()['logo_url_email_dark'])->toBe($expected);
})->with([
    'uploaded' => ['public/uploads/brand/logo-dark-0123456789abcdef.png', '', SYSTEM_URL . 'public/uploads/brand/logo-dark-0123456789abcdef.png'],
    'built-in dark logo' => ['public/branding/logo-dark.png', '', null],
    'own email logo' => ['public/uploads/brand/logo-dark-0123456789abcdef.png', 'public/uploads/brand/logo-email-0123456789abcdef.png', null],
    'SVG' => ['public/uploads/brand/logo-dark-0123456789abcdef.svg', '', null],
    'SVG logo, PNG dark logo' => ['public/uploads/brand/logo-dark-0123456789abcdef.png', '', SYSTEM_URL . 'public/uploads/brand/logo-dark-0123456789abcdef.png', 'public/uploads/brand/logo-0123456789abcdef.svg'],
    'email logo URL equal to the logo' => ['public/uploads/brand/logo-dark-0123456789abcdef.png', 'https://cdn.example.com/logo.png', null, 'https://cdn.example.com/logo.png'],
]);

test('getParamValue throws exception when key parameter is missing', function (): void {
    $service = new Service();
    $param = '';
    $this->expectException(ClientFence\Exception::class);
    $this->expectExceptionMessage('Parameter key is missing');

    $service->getParamValue($param);
});

test('getCompany returns company information', function (): void {
    $service = new Service();
    $expected = [
        'www' => SYSTEM_URL,
        'name' => 'Inc. Test',
        'brand_name' => null,
        'email' => 'work@example.eu',
        'tel' => null,
        'signature' => null,
        'logo_url' => null,
        'logo_url_dark' => null,
        'logo_url_email' => null,
        'logo_url_email_dark' => null,
        'favicon_url' => null,
        'address_1' => null,
        'address_2' => null,
        'address_3' => null,
        'account_number' => null,
        'bank_name' => null,
        'bic' => null,
        'display_bank_info' => null,
        'bank_info_pagebottom' => null,
        'number' => null,
        'note' => null,
        'privacy_policy' => null,
        'tos' => null,
        'vat_number' => null,
        'invoice_title' => '',
        'tax_label' => '',
        'brand_color' => '#0e5a7a',
        'brand_text' => '#ffffff',
        'brand_link' => '#0e5a7a',
    ];

    $multParamsResults = [
        [
            'param' => 'company_name',
            'value' => 'Inc. Test',
        ],
        [
            'param' => 'company_email',
            'value' => 'work@example.eu',
        ],
    ];
    $resultMock = Mockery::mock(Doctrine\DBAL\Result::class);
    $resultMock->shouldReceive('fetchAllAssociative')
        ->once()
        ->andReturn($multParamsResults);

    $queryBuilderMock = Mockery::mock(Doctrine\DBAL\Query\QueryBuilder::class);
    $queryBuilderMock->shouldReceive('select')->once()->with('param', 'value')->andReturnSelf();
    $queryBuilderMock->shouldReceive('from')->once()->with('setting')->andReturnSelf();
    $queryBuilderMock->shouldReceive('where')->once()->with('param IN (:params)')->andReturnSelf();
    $queryBuilderMock->shouldReceive('setParameter')->once()->andReturnSelf();
    $queryBuilderMock->shouldReceive('executeQuery')->once()->andReturn($resultMock);

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('createQueryBuilder')->once()->andReturn($queryBuilderMock);

    $di = container();
    $di['dbal'] = $dbalMock;

    $service->setDi($di);

    $result = $service->getCompany();
    expect($result)->toBeArray();
    expect($result)->toBe($expected);
});

test('getCompany returns raw values without HTML-encoding them', function (): void {
    // Escaping here double-escapes in templates and bakes entities into
    // stored snapshots.
    $service = new Service();

    $multParamsResults = [
        [
            'param' => 'company_name',
            'value' => 'A & B <Ltd>',
        ],
        [
            'param' => 'company_email',
            'value' => 'a&b@example.com',
        ],
        [
            'param' => 'company_address_1',
            'value' => '5 "Main" St',
        ],
        [
            'param' => 'company_vat_number',
            'value' => "O'Brien",
        ],
    ];
    $resultMock = Mockery::mock(Doctrine\DBAL\Result::class);
    $resultMock->shouldReceive('fetchAllAssociative')
        ->once()
        ->andReturn($multParamsResults);

    $queryBuilderMock = Mockery::mock(Doctrine\DBAL\Query\QueryBuilder::class);
    $queryBuilderMock->shouldReceive('select')->once()->with('param', 'value')->andReturnSelf();
    $queryBuilderMock->shouldReceive('from')->once()->with('setting')->andReturnSelf();
    $queryBuilderMock->shouldReceive('where')->once()->with('param IN (:params)')->andReturnSelf();
    $queryBuilderMock->shouldReceive('setParameter')->once()->andReturnSelf();
    $queryBuilderMock->shouldReceive('executeQuery')->once()->andReturn($resultMock);

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('createQueryBuilder')->once()->andReturn($queryBuilderMock);

    $di = container();
    $di['dbal'] = $dbalMock;

    $service->setDi($di);

    $result = $service->getCompany();
    expect($result['name'])->toBe('A & B <Ltd>')
        ->and($result['email'])->toBe('a&b@example.com')
        ->and($result['address_1'])->toBe('5 "Main" St')
        ->and($result['vat_number'])->toBe("O'Brien");
});

test('renderEmailSubjectString decodes the HTML autoescape pass', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('renderEmailTplString')
        ->once()
        ->with('[A & B Ltd] Invoice', [], null, null)
        ->andReturn('[A &amp; B Ltd] Invoice');

    expect($service->renderEmailSubjectString('[A & B Ltd] Invoice', []))->toBe('[A & B Ltd] Invoice');
});

test('renderEmailTplString translates in the recipient\'s language and restores the page language', function (?string $locale, string $expected): void {
    $previous = Locale::getDefault();
    (new ClientFence\Translate())->setLocale('en_US')->setup();
    try {
        // |trans reads the gettext locale (the tests' own __trans() does not translate).
        $twig = new Twig\Environment(new Twig\Loader\ArrayLoader());
        $twig->addFilter(new Twig\TwigFilter('trans', static fn (string $text): string => _gettext($text)));
        $factory = Mockery::mock(ClientFence\Twig\TwigFactory::class);
        $factory->shouldReceive('createEmailEnvironment')->once()->with('UTC', $locale)->andReturn($twig);
        $di = container();
        $di['twig_factory'] = $factory;
        $service = new Service();
        $service->setDi($di);

        expect($service->renderEmailTplString("{{ 'Invoice Number'|trans }}", [], 'UTC', $locale))->toBe($expected)
            ->and(Locale::getDefault())->toBe('en_US')
            ->and(_gettext('Invoice Number'))->toBe('Invoice Number');
    } finally {
        (new ClientFence\Translate())->setLocale($previous ?: 'en_US')->setup();
    }
})->with([
    'German recipient' => ['de_DE', 'Rechnungsnummer'],
    'no recipient language: the page language' => [null, 'Invoice Number'],
]);

test('the email template check refuses what the email sandbox blocks, without the variables a send gives', function (string $tpl, ?string $error): void {
    $twig = new Twig\Environment(new Twig\Loader\ArrayLoader(), ['strict_variables' => true]);
    $twig->addExtension(new Twig\Extension\SandboxExtension(ClientFence\Twig\EmailPolicy::create(), true));
    $factory = Mockery::mock(ClientFence\Twig\TwigFactory::class);
    $factory->allows('createEmailEnvironment')->andReturn($twig);
    $di = container();
    $di['twig_factory'] = $factory;
    $service = new Service();
    $service->setDi($di);

    $check = fn () => $service->checkEmailTplSyntax($tpl);
    $error === null ? $check() : expect($check)->toThrow(ClientFence\InformationException::class, $error);
    // The layout check leaves the line out (Email\Service::saveLayout()).
    $error === null || expect(fn () => $service->checkEmailTplSyntax($tpl, false))->toThrow(ClientFence\InformationException::class, (string) preg_replace('/ at line \d+( column \d+)?/', '', $error));
    expect(true)->toBeTrue();
})->with([
    'a variable the send fills in' => ['<p>{{ c.first_name }}</p>', null],
    'include' => ["{% include 'x.twig' %}", 'Email template contains disallowed Twig syntax: Tag "include" is not allowed at line 1.'],
    'a blocked function' => ["<p>\n{{ source('x') }}", 'Email template contains disallowed Twig syntax: Function "source" is not allowed at line 2.'],
    'a syntax error' => ['{{ broken', 'Email template syntax error: Unexpected token "end of template" ("end of print statement" expected) at line 1 column 10.'],
    'a template it cannot load' => ["<p>\n{% use 'x.html.twig' %}", 'Email template syntax error: Template "x.html.twig" is not defined at line 2.'],
]);

test('getParams returns system parameters', function (): void {
    $service = new Service();
    $expected = [
        'company_name' => 'Inc. Test',
        'company_email' => 'work@example.eu',
    ];
    $multParamsResults = [
        [
            'param' => 'company_name',
            'value' => 'Inc. Test',
        ],
        [
            'param' => 'company_email',
            'value' => 'work@example.eu',
        ],
    ];
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->atLeast()->once()
        ->andReturn($multParamsResults);

    $di = container();
    $di['db'] = $dbMock;

    $service->setDi($di);

    $result = $service->getParams([]);
    expect($result)->toBeArray();
    expect($result)->toBe($expected);
});

test('updateParams updates system parameters', function (): void {
    $service = new Service();
    $data = [
        'company_name' => 'newValue',
    ];

    $eventMock = Mockery::mock('ClientFence\EventManager');
    $eventMock->shouldReceive('fire')->atLeast()->once();

    $logStub = $this->createStub('ClientFence\Log');

    $systemServiceMock = Mockery::mock(Service::class)->makePartial();
    $systemServiceMock->shouldReceive('setParamValue')->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['events_manager'] = $eventMock;
    $di['logger'] = $logStub;

    $systemServiceMock->setDi($di);
    $result = $systemServiceMock->updateParams($data);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('getMessages returns system messages', function (): void {
    $service = new Service();
    $latestVersion = '1.0.0';
    $type = 'info';

    $filesystemMock = Mockery::mock(Filesystem::class);
    $filesystemMock->allows()->exists(Mockery::any())->andReturn(false);
    $systemServiceMock = Mockery::mock(new Service($filesystemMock))->makePartial();
    $systemServiceMock->allows()->getParamValue(Mockery::any())->andReturn(false);

    $updaterMock = Mockery::mock(ClientFence\Update::class);
    $updaterMock->allows()->isUpdateAvailable()->andReturn(true);
    $updaterMock->allows()->getLatestVersion()->andReturn($latestVersion);
    $updaterMock->allows()->isBehindOnDBPatches()->andReturn(false);

    $urlMock = Mockery::mock(ClientFence\Url::class);
    $urlMock->allows()->adminLink(Mockery::any())->andReturn('http://example.com');

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $queryBuilderMock = Mockery::mock(Doctrine\DBAL\Query\QueryBuilder::class);
    $resultMock = Mockery::mock(Doctrine\DBAL\Result::class);
    $dbalMock->allows()->createQueryBuilder()->andReturn($queryBuilderMock);
    $queryBuilderMock->allows()->select(Mockery::any())->andReturnSelf();
    $queryBuilderMock->allows()->from(Mockery::any())->andReturnSelf();
    $queryBuilderMock->allows()->where(Mockery::any())->andReturnSelf();
    $queryBuilderMock->allows()->setParameter(Mockery::any(), Mockery::any())->andReturnSelf();
    $queryBuilderMock->allows()->executeQuery()->andReturn($resultMock);
    $resultMock->allows()->fetchOne()->andReturn(false);

    $di = container();
    $di['updater'] = $updaterMock;
    $di['url'] = $urlMock;
    $di['dbal'] = $dbalMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemServiceMock);

    $systemServiceMock->setDi($di);

    $result = $systemServiceMock->getMessages($type);
    expect($result)->toBeArray();
});

test('templateExists returns false when paths are empty', function (): void {
    $service = new Service();
    $getThemeResults = ['paths' => []];
    $themeServiceMock = Mockery::mock(ClientFence\Mod\Theme\Service::class)->makePartial();
    $themeServiceMock->shouldReceive('getThemeConfig')->atLeast()->once()
        ->andReturn($getThemeResults);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $themeServiceMock);
    $service->setDi($di);

    $result = $service->templateExists('layout.html.twig');
    expect($result)->toBeBool();
    expect($result)->toBeFalse();
});

test('templateExists rejects unsafe file paths', function (): void {
    $service = new Service();
    $filesystem = new Filesystem();

    // Unique fixture root so parallel test runs, and this test's own
    // cleanup, can't collide with anything else in the shared system temp
    // directory. The base and outside directories both live under it.
    $fixtureRoot = sys_get_temp_dir() . '/fb_template_exists_' . uniqid();
    $baseDir = Path::join($fixtureRoot, 'theme');
    $outsideFile = Path::join($fixtureRoot, 'outside.html.twig');

    $filesystem->dumpFile(Path::join($baseDir, 'layout.html.twig'), 'test');
    $filesystem->dumpFile($outsideFile, 'outside');

    $themeServiceMock = Mockery::mock(ClientFence\Mod\Theme\Service::class)->makePartial();
    $themeServiceMock->shouldReceive('getThemeConfig')->andReturn(['paths' => [$baseDir]]);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $themeServiceMock);
    $service->setDi($di);

    try {
        // Sanity check: a legitimate in-base template still resolves, so the
        // assertions below aren't just exercising an always-false code path.
        expect($service->templateExists('layout.html.twig'))->toBeTrue();

        // Inputs that must never resolve, even though the target file genuinely
        // exists just outside the theme's base directory.
        expect($service->templateExists('../outside.html.twig'))->toBeFalse();
        expect($service->templateExists('../../../../../../outside.html.twig'))->toBeFalse();
        expect($service->templateExists('..\\..\\outside.html.twig'))->toBeFalse();
        expect($service->templateExists("layout.html.twig\0.png"))->toBeFalse();
        expect($service->templateExists('/outside.html.twig'))->toBeFalse();
        expect($service->templateExists(''))->toBeFalse();
    } finally {
        $filesystem->remove($fixtureRoot);
    }
});

test('clearCache clears cache directory', function (): void {
    $service = new Service();
    // Use a temporary directory for testing instead of PATH_CACHE
    $cacheDir = sys_get_temp_dir() . '/clientfence_test_cache_' . uniqid();

    // Create cache directory with .gitkeep
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0o755, true);
    }

    $gitkeepFile = $cacheDir . '/.gitkeep';
    file_put_contents($gitkeepFile, '');

    // Call clearCache with the temp directory
    $result = $service->clearCache($cacheDir);

    // Restore .gitkeep file after clearCache removes it
    file_put_contents($gitkeepFile, '');

    expect($result)->toBeBool();
    expect($result)->toBeTrue();

    // Cleanup temp directory
    if (is_dir($cacheDir)) {
        // Remove .gitkeep file first, then the directory
        if (file_exists($gitkeepFile)) {
            unlink($gitkeepFile);
        }
        rmdir($cacheDir);
    }
});

test('getPeriod returns period description', function (): void {
    $service = new Service();
    $code = '1W';
    $expected = 'Every Week';
    $result = $service->getPeriod($code);

    expect($result)->toBeString();
    expect($result)->toBe($expected);
});

test('getPendingMessages returns pending messages from session', function (): void {
    $service = new Service();
    $di = container();

    $sessionMock = Mockery::mock(ClientFence\Session::class);
    $sessionMock->shouldReceive('get')->atLeast()->once()
        ->with('pending_messages')
        ->andReturn([]);

    $di['session'] = $sessionMock;

    $service->setDi($di);
    $result = $service->getPendingMessages();
    expect($result)->toBeArray();
});

test('getPendingMessages returns empty array when session returns non-array', function (): void {
    $service = new Service();
    $di = container();

    $sessionMock = Mockery::mock(ClientFence\Session::class);
    $sessionMock->shouldReceive('get')->atLeast()->once()
        ->with('pending_messages')
        ->andReturn(null);

    $di['session'] = $sessionMock;

    $service->setDi($di);
    $result = $service->getPendingMessages();
    expect($result)->toBeArray();
});

test('setPendingMessage adds message to pending messages', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPendingMessages')->atLeast()->once()
        ->andReturn([]);

    $di = container();

    $sessionMock = Mockery::mock(ClientFence\Session::class);
    $sessionMock->shouldReceive('set')->atLeast()->once()
        ->with('pending_messages', Mockery::any());

    $di['session'] = $sessionMock;

    $serviceMock->setDi($di);

    $message = 'Important Message';
    $result = $serviceMock->setPendingMessage($message);
    expect($result)->toBeTrue();
});

test('clearPendingMessages clears pending messages', function (): void {
    $service = new Service();
    $di = container();

    $sessionMock = Mockery::mock(ClientFence\Session::class);
    $sessionMock->shouldReceive('delete')->atLeast()->once()
        ->with('pending_messages');
    $di['session'] = $sessionMock;
    $service->setDi($di);
    $result = $service->clearPendingMessages();
    expect($result)->toBeTrue();
});

test('reserveNextNumericParamValue claims the current value and advances the counter under lock', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(fn (callable $callback): mixed => $callback($dbalMock));
    // The read must take the row lock, otherwise two callers can be handed the same number.
    $dbalMock->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT value FROM setting WHERE param = :param FOR UPDATE', ['param' => 'invoice_starting_number'])
        ->andReturn('7');
    $dbalMock->shouldReceive('executeStatement')
        ->once()
        ->with(
            'UPDATE setting SET value = :value, updated_at = :updated_at WHERE param = :param',
            Mockery::on(fn (array $params): bool => $params['value'] === '8' && $params['param'] === 'invoice_starting_number')
        )
        ->andReturn(1);

    $di = container();
    $di['dbal'] = $dbalMock;
    $service->setDi($di);

    expect($service->reserveNextNumericParamValue('invoice_starting_number'))->toBe(7);
});

test('reserveNextNumericParamValue returns null when the counter is missing or not numeric', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(fn (callable $callback): mixed => $callback($dbalMock));
    $dbalMock->shouldReceive('fetchOne')->once()->andReturn(false);
    $dbalMock->shouldNotReceive('executeStatement');

    $di = container();
    $di['dbal'] = $dbalMock;
    $service->setDi($di);

    expect($service->reserveNextNumericParamValue('invoice_starting_number'))->toBeNull();
});

test('reserveNextNumericParamValue rejects non-integer counter values', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(fn (callable $callback): mixed => $callback($dbalMock));
    // Truncating this to 5 and writing 6 would silently skip a number.
    $dbalMock->shouldReceive('fetchOne')->once()->andReturn('5.5');
    $dbalMock->shouldNotReceive('executeStatement');

    $di = container();
    $di['dbal'] = $dbalMock;
    $service->setDi($di);

    expect($service->reserveNextNumericParamValue('invoice_starting_number'))->toBeNull();
});

test('reserveNextNumericParamValue seeds a missing counter and reserves from it', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(fn (callable $callback): mixed => $callback($dbalMock));
    $dbalMock->shouldReceive('fetchOne')->once()->andReturn(false);
    $dbalMock->shouldReceive('executeStatement')
        ->once()
        ->with(
            Mockery::pattern('/^INSERT INTO setting/'),
            Mockery::on(fn (array $params): bool => $params['value'] === '102' && $params['param'] === 'invoice_starting_number')
        )
        ->andReturn(1);

    $di = container();
    $di['dbal'] = $dbalMock;
    $service->setDi($di);

    expect($service->reserveNextNumericParamValue('invoice_starting_number', 101))->toBe(101);
});

test('reserveNextNumericParamValue ignores the seed when the counter became valid under the lock', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(fn (callable $callback): mixed => $callback($dbalMock));
    // A concurrent caller seeded the counter while we waited for the lock.
    $dbalMock->shouldReceive('fetchOne')->once()->andReturn('102');
    $dbalMock->shouldReceive('executeStatement')
        ->once()
        ->with(
            Mockery::pattern('/^UPDATE setting/'),
            Mockery::on(fn (array $params): bool => $params['value'] === '103')
        )
        ->andReturn(1);

    $di = container();
    $di['dbal'] = $dbalMock;
    $service->setDi($di);

    expect($service->reserveNextNumericParamValue('invoice_starting_number', 101))->toBe(102);
});

test('reserveNextNumericParamValue reserves from the winning row when seeding collides', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('transactional')
        ->twice()
        ->andReturnUsing(fn (callable $callback): mixed => $callback($dbalMock));

    // First attempt: the row is missing, so we seed it, but another caller inserts it first.
    // Second attempt: that caller's row is now visible, so reserve from it rather than failing.
    $dbalMock->shouldReceive('fetchOne')->once()->ordered()->andReturn(false);
    $dbalMock->shouldReceive('executeStatement')
        ->once()
        ->ordered()
        ->with(Mockery::pattern('/^INSERT INTO setting/'), Mockery::any())
        ->andThrow(Mockery::mock(Doctrine\DBAL\Exception\UniqueConstraintViolationException::class));
    // The winner seeded the row with 102, having itself reserved 101.
    $dbalMock->shouldReceive('fetchOne')->once()->ordered()->andReturn('102');
    $dbalMock->shouldReceive('executeStatement')
        ->once()
        ->ordered()
        ->with(
            Mockery::pattern('/^UPDATE setting/'),
            Mockery::on(fn (array $params): bool => $params['value'] === '103')
        )
        ->andReturn(1);

    $di = container();
    $di['dbal'] = $dbalMock;
    $service->setDi($di);

    // Must not be 101: that is the number the winner reserved.
    expect($service->reserveNextNumericParamValue('invoice_starting_number', 101))->toBe(102);
});

test('invalid domain due date settings cannot partially enable billing sync', function (mixed $switch, mixed $days): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('setParamValue');
    $service->setDi(container());

    expect(fn () => $service->updateParams(['servicedomain_sync_due_date' => $switch, 'servicedomain_due_days' => $days]))
        ->toThrow(ClientFence\InformationException::class);
})->with([['1', -1], [1, '366'], ['1', '1.5'], [1, ''], [1, true], ['yes', 0]]);

test('updateParams rejects invalid invoice counters before writing any settings', function (mixed $value): void {
    $di = container();
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('setParamValue');
    $service->setDi($di);

    expect(fn () => $service->updateParams(['invoice_series' => 'NEW-', 'INVOICE_STARTING_NUMBER' => $value]))
        ->toThrow(ClientFence\InformationException::class, 'Next invoice number must be a positive whole number');
})->with([
    'null' => [null],
    'empty' => [''],
    'blank' => ['   '],
    'fraction' => ['5.5'],
    'exponent' => ['1e3'],
    'text' => ['INV-1'],
    'zero' => [0],
    'negative' => [-1],
    'boolean' => [true],
    'array' => [[]],
    'float' => [1.0],
    'maximum' => [(string) PHP_INT_MAX],
    'overflow' => [PHP_INT_MAX . '0'],
]);

test('updateParams saves the next invoice number only when it was changed on the page (CF-1072)', function (string $number, array $saved): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $di = container();
    $di['events_manager'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $service->setDi($di);
    $written = [];
    $service->allows('setParamValue')->andReturnUsing(function ($param, $value) use (&$written): bool {
        $written[$param] = $value;

        return true;
    });

    $service->updateParams(['invoice_series' => 'BN-', 'invoice_starting_number' => $number, 'invoice_starting_number_shown' => '2562']);
    expect($written)->toBe($saved);
})->with([
    'unchanged' => ['2562', ['invoice_series' => 'BN-']],
    'changed' => ['5000', ['invoice_series' => 'BN-', 'invoice_starting_number' => '5000']],
]);

test('updateParams refuses the accounting sync settings to staff without the invoice settings permission', function (bool $allowed): void {
    $di = container();
    $staff = Mockery::mock();
    $staff->allows('hasPermission')->with(null, 'invoice', 'manage_settings')->andReturn($allowed);
    $di['mod_service'] = $di->protect(fn (): object => $staff);
    $di['events_manager'] = Mockery::mock();
    $di['events_manager']->allows('fire');
    $service = Mockery::mock(Service::class)->makePartial();
    $allowed ? $service->expects('setParamValue')->with('accounting_program', '', true) : $service->shouldNotReceive('setParamValue');
    $service->setDi($di);

    $allowed ? expect($service->updateParams(['accounting_program' => '']))->toBeTrue()
        : expect(fn () => $service->updateParams(['accounting_program' => '']))->toThrow(ClientFence\InformationException::class, 'You do not have permission');
})->with(['allowed' => [true], 'refused' => [false]]);

test('setParamValue moves updated_at only when the value changes', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $db->insert('setting', ['param' => 'affiliate_enabled', 'value' => '1', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    $staff = Mockery::mock();
    $staff->allows('hasPermission')->andReturn(true);
    $di = container();
    $di['dbal'] = $db;
    $di['mod_service'] = $di->protect(fn (): object => $staff);
    $service = new Service();
    $service->setDi($di);

    $service->setParamValue('affiliate_enabled', '1');
    expect($db->fetchOne("SELECT updated_at FROM setting WHERE param = 'affiliate_enabled'"))->toBe('2026-01-01 00:00:00');

    $service->setParamValue('affiliate_enabled', '0');
    expect($db->fetchAssociative("SELECT value, updated_at FROM setting WHERE param = 'affiliate_enabled'"))
        ->toMatchArray(['value' => '0'])->updated_at->not->toBe('2026-01-01 00:00:00');
});

test('getCompany gives the name and address lines of a language, each empty one from the default (GitHub #51)', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    $default = strtolower((string) ClientFence\Config::getProperty('i18n.locale', 'en_US'));
    foreach ([
        'company_name' => 'Tesla', 'company_address_1' => '1 Main Street', 'company_address_2' => 'Belgrade', 'company_email' => 'info@example.com',
        'company_name_sr_cyrl_rs' => 'Тесла', 'company_address_1_sr_cyrl_rs' => 'Главна 1', 'company_address_2_sr_cyrl_rs' => ' ',
        'company_name_' . $default => 'Not shown',
    ] as $param => $value) {
        $db->insert('setting', ['param' => $param, 'value' => $value]);
    }
    $di = container();
    $di['dbal'] = $db;
    $service = new Service();
    $service->setDi($di);

    $pick = fn (?string $locale): array => array_intersect_key($service->getCompany($locale), array_flip(['name', 'address_1', 'address_2', 'address_3', 'email']));
    $plain = ['name' => 'Tesla', 'email' => 'info@example.com', 'address_1' => '1 Main Street', 'address_2' => 'Belgrade', 'address_3' => null];

    expect($pick('sr_Cyrl_RS'))->toBe(['name' => 'Тесла', 'email' => 'info@example.com', 'address_1' => 'Главна 1', 'address_2' => 'Belgrade', 'address_3' => null])
        ->and($pick(null))->toBe($plain)
        // The default language, a language without versions and an unknown code get the default.
        ->and($pick((string) ClientFence\Config::getProperty('i18n.locale', 'en_US')))->toBe($plain)
        ->and($pick('de_DE'))->toBe($plain)
        ->and($pick('xx-bad/locale'))->toBe($plain);
});

test('getCompany gives the signature, legal texts, invoice title and tax number label of a language too (forum #181)', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY, param TEXT, value TEXT, created_at TEXT, updated_at TEXT)');
    foreach ([
        'company_signature' => 'The team', 'company_tos' => 'Terms', 'company_privacy_policy' => 'Privacy', 'company_note' => 'About', 'invoice_title' => 'Tax Invoice', 'invoice_tax_label' => 'ABN',
        'company_signature_de_de' => 'Das Team', 'company_tos_de_de' => 'AGB', 'company_privacy_policy_de_de' => '', 'invoice_title_de_de' => 'Steuerrechnung', 'invoice_tax_label_de_de' => 'USt-IdNr.',
    ] as $param => $value) {
        $db->insert('setting', ['param' => $param, 'value' => $value]);
    }
    $di = container();
    $di['dbal'] = $db;
    $service = new Service();
    $service->setDi($di);

    $pick = fn (?string $locale): array => array_intersect_key($service->getCompany($locale), array_flip(['signature', 'tos', 'privacy_policy', 'note', 'invoice_title', 'tax_label']));

    expect($pick('de_DE'))->toBe(['signature' => 'Das Team', 'note' => 'About', 'privacy_policy' => 'Privacy', 'tos' => 'AGB', 'invoice_title' => 'Steuerrechnung', 'tax_label' => 'USt-IdNr.'])
        // Staff pages (no language) and a language without versions get the default texts.
        ->and($pick(null))->toBe(['signature' => 'The team', 'note' => 'About', 'privacy_policy' => 'Privacy', 'tos' => 'Terms', 'invoice_title' => 'Tax Invoice', 'tax_label' => 'ABN'])
        ->and($pick('fr_FR'))->toBe($pick(null));
});

test('updateParams refuses the language versions of the legal texts to staff without the legal texts permission (forum #181)', function (bool $allowed): void {
    $di = container();
    $staff = Mockery::mock();
    $staff->allows('hasPermission')->with(null, 'system', 'manage_company_legal')->andReturn($allowed);
    $di['mod_service'] = $di->protect(fn (): object => $staff);
    $di['events_manager'] = Mockery::mock();
    $di['events_manager']->allows('fire');
    $service = Mockery::mock(Service::class)->makePartial();
    $allowed ? $service->expects('setParamValue')->with('company_tos_de_de', 'AGB', true) : $service->shouldNotReceive('setParamValue');
    $service->setDi($di);

    $allowed ? expect($service->updateParams(['company_tos_de_de' => 'AGB']))->toBeTrue()
        : expect(fn () => $service->updateParams(['company_tos_de_de' => 'AGB']))->toThrow(ClientFence\InformationException::class, 'You do not have permission');
})->with(['allowed' => [true], 'refused' => [false]]);

test('updateParams refuses the language versions of the company details to staff without the company permission (GitHub #51)', function (bool $allowed): void {
    $di = container();
    $staff = Mockery::mock();
    $staff->allows('hasPermission')->with(null, 'system', 'manage_company_details')->andReturn($allowed);
    $di['mod_service'] = $di->protect(fn (): object => $staff);
    $di['events_manager'] = Mockery::mock();
    $di['events_manager']->allows('fire');
    $service = Mockery::mock(Service::class)->makePartial();
    $allowed ? $service->expects('setParamValue')->with('company_address_3_sr_cyrl_rs', 'Београд', true) : $service->shouldNotReceive('setParamValue');
    $service->setDi($di);

    $allowed ? expect($service->updateParams(['company_address_3_sr_cyrl_rs' => 'Београд']))->toBeTrue()
        : expect(fn () => $service->updateParams(['company_address_3_sr_cyrl_rs' => 'Београд']))->toThrow(ClientFence\InformationException::class, 'You do not have permission');
})->with(['allowed' => [true], 'refused' => [false]]);

test('the cron removes the files of ended entries from the cache and from the rate limits, and keeps the others', function (): void {
    $dir = Path::join(sys_get_temp_dir(), 'clientfence-prune-' . uniqid());
    $di = container();
    foreach (['cache', 'rate_limit_cache'] as $pool) {
        $di[$pool] = $cache = new Symfony\Component\Cache\Adapter\FilesystemAdapter($pool, 0, $dir);
        $cache->save($cache->getItem('ended')->set('x')->expiresAfter(1));
        $cache->save($cache->getItem('running')->set('x')->expiresAfter(3600));
    }
    $files = static fn (string $pool): int => iterator_count((new Symfony\Component\Finder\Finder())->files()->in(Path::join($dir, $pool)));
    try {
        $before = [$files('cache'), $files('rate_limit_cache')];
        sleep(2);
        Service::pruneCaches($di);

        expect([$before, $files('cache'), $files('rate_limit_cache')])->toBe([[2, 2], 1, 1])
            // One log line for both.
            ->and(array_count_values(array_column($di['logger']->calls, 'method'))['info'])->toBe(1);
    } finally {
        (new Filesystem())->remove($dir);
    }
});

test('updateParams refuses an affiliate amount below zero (CF-862)', function (string $param): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('setParamValue');
    $service->setDi(container());

    expect(fn () => $service->updateParams([$param => '-1']))->toThrow(ClientFence\InformationException::class, 'Amount cannot be negative.');
})->with(['affiliate_amount', 'affiliate_bonus', 'affiliate_min_payout']);

test('updateParams refuses a money setting that is no number before it writes any (CF-852)', function (string $param): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('setParamValue');
    $service->setDi(container());

    expect(fn () => $service->updateParams(['invoice_series' => 'NEW-', $param => '1,000']))
        ->toThrow(ClientFence\InformationException::class, 'Amount must be a valid number.');
})->with(['funds_min_amount', 'funds_max_amount', 'affiliate_amount', 'affiliate_bonus', 'affiliate_min_payout']);
