<?php

declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;

/**
 * ClientFence: a switched-off extension has no admin pages, so they cannot fail on its disabled API.
 */
function appAdminInit(bool $active): int
{
    $controller = new class {
        public int $registered = 0;

        public function register(\ClientFence\App &$app): void
        {
            ++$this->registered;
        }
    };
    $module = Mockery::mock(ClientFence\Module::class);
    $module->shouldReceive('getAdminController')->andReturn($controller);
    $extensionService = Mockery::mock();
    $extensionService->shouldReceive('isExtensionActive')->with('mod', 'news')->andReturn($active);

    $di = new Pimple\Container();
    $di['request'] = Request::create('http://localhost/admin/news');
    $di['mod'] = $di->protect(static fn (): object => $module);
    $di['mod_service'] = $di->protect(static fn (): object => $extensionService);

    $app = new \ClientFence\AppAdmin();
    $app->setDi($di);
    (new ReflectionProperty(\ClientFence\App::class, 'mod'))->setValue($app, 'news');
    $app->init();

    return $controller->registered;
}

test('admin pages of a switched-off extension are not registered', function (): void {
    expect(appAdminInit(active: false))->toBe(0);
});

test('admin pages of an active extension are registered', function (): void {
    expect(appAdminInit(active: true))->toBe(1);
});

test('an admin page without a template is a 404 that names no server paths', function (): void {
    $app = new class extends \ClientFence\AppAdmin {
        protected function getTwig(): Twig\Environment
        {
            return new Twig\Environment(new Twig\Loader\FilesystemLoader([sys_get_temp_dir()]));
        }
    };
    $logged = [];
    $logger = Mockery::mock();
    $logger->shouldReceive('setChannel')->with('routing')->andReturnSelf();
    $logger->shouldReceive('info')->andReturnUsing(function (string $message) use (&$logged): void {
        $logged[] = $message;
    });
    $di = new Pimple\Container();
    $di['request'] = Request::create('http://localhost/admin/extension/settings/news');
    $di['logger'] = $logger;
    $app->setDi($di);

    try {
        $app->render('mod_news_settings');
        expect(false)->toBeTrue('Expected a 404.');
    } catch (ClientFence\InformationException $e) {
        expect($e->getCode())->toBe(404)
            ->and($e->getMessage())->not->toContain(sys_get_temp_dir())
            ->and($logged)->toHaveCount(1);
    }
});

/** The staff page /reports, whose controller throws $error, for a signed-in staff member or a guest. */
function appAdminRefusal(Throwable $error, bool $signedIn = true): Symfony\Component\HttpFoundation\Response
{
    $app = new class extends \ClientFence\AppAdmin {
        public Throwable $error;

        public function init(): void
        {
            $this->get('/reports', 'reports');
        }

        protected function checkPermission(): ?Symfony\Component\HttpFoundation\Response
        {
            return null;
        }

        public function reports(): string
        {
            throw $this->error;
        }

        protected function getTwig(): Twig\Environment
        {
            $twig = new Twig\Environment(new Twig\Loader\ArrayLoader([
                'mod_clientfence_refusal.html.twig' => (string) file_get_contents(PATH_MODS . '/Clientfence/templates/admin/mod_clientfence_refusal.html.twig'),
                'layout_default.html.twig' => '<nav>menu</nav>{% block content %}{% endblock %}',
                'error.html.twig' => '{{ exception.getCode }}: {{ exception.getMessage|raw }}',
            ]));
            $twig->addFilter(new Twig\TwigFilter('trans', static fn (string $text): string => $text));

            return $twig;
        }
    };
    $app->error = $error;
    $auth = Mockery::mock();
    $auth->shouldReceive('isAdminLoggedIn')->andReturn($signedIn);
    $di = new Pimple\Container();
    $di['request'] = Request::create('http://localhost/admin/reports');
    $di['auth'] = $auth;
    $app->setDi($di);
    $app->setUrl('/reports');

    $log = ini_set('error_log', '/dev/null');
    try {
        return $app->run();
    } finally {
        ini_set('error_log', (string) $log);
    }
}

test('a staff page that refuses says why on an admin page with the menu, with the status it had', function (Throwable $error, int $status): void {
    $response = appAdminRefusal($error);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent())->toContain('<nav>menu</nav>', 'This feature is &lt;off&gt;.');
})->with([
    'a module that may not run' => [fn () => new RuntimeException('This feature is <off>.'), 500],
    'an information message' => [fn () => new ClientFence\InformationException('This feature is <off>.', null, 879), 500],
    'with a status of its own' => [fn () => new ClientFence\InformationException('This feature is <off>.', null, 503), 503],
    'from an API call of the template' => [fn () => new Twig\Error\RuntimeError('An exception has been thrown', previous: new RuntimeException('This feature is <off>.')), 500],
]);

// CF-858: the module refusal of Api\Dispatcher (725) was a raw template error; the permission refusal (403) had the page already.
test('a staff page whose template asks for something the staff member may not read is the 403 page', function (Throwable $refusal): void {
    $response = appAdminRefusal(new Twig\Error\RuntimeError('An exception has been thrown', previous: $refusal));

    expect($response->getStatusCode())->toBe(403)
        ->and($response->getContent())->toBe('403: ' . $refusal->getMessage());
})->with([
    'no access to the module' => [fn () => new ClientFence\Exception('You do not have access to the :mod module', [':mod' => 'system'], 725)],
    'a missing permission' => [fn () => new ClientFence\InformationException('You need the "system.manage_settings" permission to perform this action', [], 403)],
]);

test('a real error of a staff page, and a refusal without a sign-in, stay with the error handler', function (Throwable $error, bool $signedIn): void {
    expect(fn () => appAdminRefusal($error, $signedIn))->toThrow($error);
})->with([
    'a broken page' => [fn () => new LogicException('Broken'), true],
    'a subclass such as a database or file error' => [fn () => new UnexpectedValueException('Broken'), true],
    'a broken template' => [fn () => new Twig\Error\RuntimeError('Variable "x" does not exist.'), true],
    'nobody signed in' => [fn () => new RuntimeException('This feature is off.'), false],
]);
