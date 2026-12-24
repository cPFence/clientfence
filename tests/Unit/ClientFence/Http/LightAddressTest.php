<?php

declare(strict_types=1);

use ClientFence\Config;
use ClientFence\Http\LightAddress;
use Symfony\Component\HttpFoundation\Request;

/** A module on disk whose light addresses are the get_ methods below, or one without the class. */
function lightModule(string $id, array $manifest = [], bool $class = true): void
{
    $name = ucfirst($id);
    mkdir(PATH_MODS . "/{$name}/Controller", 0o755, true);
    file_put_contents(PATH_MODS . "/{$name}/manifest.json", json_encode(['version' => '1.0.0', ...$manifest]));
    if (!$class) {
        return;
    }
    file_put_contents(PATH_MODS . "/{$name}/Controller/Light.php", <<<PHP
        <?php
        namespace ClientFence\\Mod\\{$name}\\Controller;
        use Symfony\\Component\\HttpFoundation\\{Cookie, JsonResponse, Request, Response};
        class Light
        {
            private \\Pimple\\Container \$di;
            public function setDi(\\Pimple\\Container \$di): void { \$this->di = \$di; }
            public function get_status(Request \$request): Response
            {
                return new JsonResponse(['since' => \$request->query->get('since'), 'staff' => \$this->di['auth']->isAdminLoggedIn()]);
            }
            public function get_cached(Request \$request): Response { return new Response('x', 200, ['Cache-Control' => 'private, max-age=5']); }
            public function get_cookie(Request \$request): Response
            {
                \$response = new Response('x');
                \$response->headers->setCookie(Cookie::create('light', '1'));
                return \$response;
            }
            public function get_fail(Request \$request): Response { throw new \\RuntimeException('a table name'); }
            public function get_session(Request \$request): Response { return new Response((string) \$this->di['session']->get('client_id')); }
            public function status(Request \$request): Response { return new Response('x'); }
            private function get_hidden(Request \$request): Response { return new Response('x'); }
        }
        PHP);
}

/** di.php's own container for `$request`, as load.php makes it, on a database with the test modules' extension rows. */
function lightDi(Request $request): Pimple\Container
{
    $before = $GLOBALS['request'] ?? null;
    $GLOBALS['request'] = $request;
    try {
        $di = require PATH_ROOT . '/di.php';
    } finally {
        $GLOBALS['request'] = $before;
    }
    LightAddress::close($di);
    $GLOBALS['light_queries'] = $queries = new class extends Psr\Log\AbstractLogger {
        /** @var list<string> */
        public array $sql = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            if (isset($context['sql'])) {
                $this->sql[] = $context['sql'];
            }
        }
    };
    $config = (new Doctrine\DBAL\Configuration())->setMiddlewares([new Doctrine\DBAL\Logging\Middleware($queries)]);
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
    $db->executeStatement('CREATE TABLE extension (id INTEGER PRIMARY KEY, type TEXT, name TEXT, status TEXT)');
    foreach (['zzlight' => 'installed', 'zzlightoff' => 'deactivated', 'zzlightnone' => 'installed', 'zzlightapi' => 'installed'] as $name => $status) {
        $db->insert('extension', ['type' => 'mod', 'name' => $name, 'status' => $status]);
    }
    $di['dbal'] = $db;
    $queries->sql = [];

    return $di;
}

function lightAnswer(string $path, string $method = 'GET', array $server = []): Symfony\Component\HttpFoundation\Response
{
    $request = Request::create($path, $method, server: $server);

    return LightAddress::answer(lightDi($request), $request);
}

beforeEach(function (): void {
    lightModule('zzlight');
    lightModule('zzlightoff');
    lightModule('zzlightgone');
    lightModule('zzlightapi', ['module_api' => 99]);
    lightModule('zzlightnone', class: false);
});

afterEach(function (): void {
    (new Symfony\Component\Filesystem\Filesystem())->remove(glob(PATH_MODS . '/Zzlight*') ?: []);
});

test('a switched-on module answers its light address after one query, with nobody signed in, no cookie and no session', function (): void {
    $session = session_id();
    $response = lightAnswer('/light/zzlight/status?since=7');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('{"since":"7","staff":false}')
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($GLOBALS['light_queries']->sql)->toHaveCount(1)
        ->and(lightAnswer('/light/zzlight/cached')->headers->get('Cache-Control'))->toBe('max-age=5, private')
        ->and(lightAnswer('/light/zzlight/cookie')->headers->getCookies())->toBe([])
        ->and(session_id())->toBe($session);
});

test('an address no switched-on module answers is a 404', function (string $path, int $queries): void {
    $response = lightAnswer($path);

    expect([$response->getStatusCode(), $response->getContent(), count($GLOBALS['light_queries']->sql)])->toBe([404, '', $queries]);
})->with([
    'an unknown name' => ['/light/zzlight/other', 1],
    'a public method that is no address' => ['/light/zzlight/di', 1],
    'a private method' => ['/light/zzlight/hidden', 1],
    'a switched-off module' => ['/light/zzlightoff/status', 1],
    'a module that was never switched on' => ['/light/zzlightgone/status', 1],
    'a module without the class' => ['/light/zzlightnone/status', 0],
    'a core module without the class' => ['/light/system/status', 0],
    'no such module' => ['/light/zzlightnosuch/status', 0],
    'no name' => ['/light/zzlight', 0],
    'a deeper path' => ['/light/zzlight/status/7', 0],
    'a path out of the modules' => ['/light/../zzlight/status', 0],
]);

test('another method than GET is a 405', function (string $method): void {
    $response = lightAnswer('/light/zzlight/status', $method);

    expect([$response->getStatusCode(), $response->headers->get('Allow'), $GLOBALS['light_queries']->sql])->toBe([405, 'GET', []]);
})->with(['POST', 'PUT', 'DELETE', 'HEAD']);

test('the code of a module that cannot run on this PHP is never loaded', function (): void {
    expect(lightAnswer('/light/zzlightapi/status')->getStatusCode())->toBe(503)
        ->and(class_exists('ClientFence\Mod\Zzlightapi\Controller\Light', false))->toBeFalse();
});

test('what a module throws is logged and never shown, and asking for the session throws', function (string $name, string $logged): void {
    $log = tempnam(sys_get_temp_dir(), 'light');
    $before = ini_set('error_log', $log);
    try {
        $response = lightAnswer('/light/zzlight/' . $name);
        $written = (string) file_get_contents($log);
    } finally {
        ini_set('error_log', (string) $before);
        unlink($log);
    }

    expect([$response->getStatusCode(), $response->getContent()])->toBe([500, ''])
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($written)->toContain($logged);
})->with([
    'an exception' => ['fail', 'a table name'],
    'the session' => ['session', 'A light address has no session'],
]);

test('maintenance mode closes light addresses, except for its allowed IPs', function (): void {
    $original = Config::getConfig();
    try {
        Config::setConfig(['maintenance_mode' => ['enabled' => true, 'allowed_urls' => [], 'allowed_ips' => ['203.0.113.7']]] + $original, false);

        expect(lightAnswer('/light/zzlight/status', server: ['REMOTE_ADDR' => '198.51.100.9'])->getStatusCode())->toBe(503)
            ->and($GLOBALS['light_queries']->sql)->toBe([])
            ->and(lightAnswer('/light/zzlight/status', server: ['REMOTE_ADDR' => '203.0.113.7'])->getStatusCode())->toBe(200);
    } finally {
        Config::setConfig($original, false);
    }
});

test('the signed-in client, the staff member and the API cannot be used there', function (string $service): void {
    $di = lightDi(Request::create('/light/zzlight/status'));

    expect(fn (): mixed => $di[$service])->toThrow(LogicException::class)
        ->and($di['auth']->isClientLoggedIn())->toBeFalse()
        ->and($di['auth']->isAdminLoggedIn())->toBeFalse();
})->with(['session', 'loggedin_client', 'loggedin_admin', 'api_identity', 'api_proxy', 'api_dispatcher', 'api_guest', 'api_client', 'api_admin', 'api_system']);

test('only paths under /light/ are light addresses, also in an install in a folder', function (): void {
    $folder = ['SCRIPT_NAME' => '/shop/index.php', 'SCRIPT_FILENAME' => '/srv/shop/index.php'];

    expect(LightAddress::matches(Request::create('/light/zzlight/status')))->toBeTrue()
        ->and(LightAddress::matches(Request::create('/shop/light/zzlight/status', server: $folder)))->toBeTrue()
        ->and(lightAnswer('/shop/light/zzlight/status', server: $folder)->getStatusCode())->toBe(200)
        ->and(LightAddress::matches(Request::create('/lighting/status')))->toBeFalse()
        ->and(LightAddress::matches(Request::create('/light')))->toBeFalse()
        ->and(LightAddress::matches(Request::create('/')))->toBeFalse()
        ->and(LightAddress::matches(Request::create(ADMIN_PREFIX . '/light/zzlight/status')))->toBeFalse();
});
