<?php

declare(strict_types=1);

use ClientFence\Http\RequestFactory;
use Symfony\Component\HttpFoundation\Request;

uses()->afterEach(function (): void {
    Request::setTrustedProxies([], 0);
});

test('configure does not trust forwarded proto without trusted proxy configuration', function (): void {
    $request = Request::create('http://billing.example.com/admin', 'GET', [], [], [], [
        'REMOTE_ADDR' => '198.51.100.10',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ]);

    RequestFactory::configure($request);

    expect($request->isSecure())->toBeFalse();
});

test('pre-config proxy config does not infer trust from local network forwarded headers', function (): void {
    $proxyConfig = RequestFactory::getPreConfigProxyConfig([
        'REMOTE_ADDR' => '172.18.0.5',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'billing.example.com',
    ]);
    $request = Request::create('http://internal.example/install/install.php', 'GET', [], [], [], [
        'REMOTE_ADDR' => '172.18.0.5',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'billing.example.com',
    ]);

    RequestFactory::configure($request, $proxyConfig);

    expect($proxyConfig)->toBe([]);
    expect($request->isSecure())->toBeFalse();
    expect($request->getHost())->toBe('internal.example');
});

test('pre-config proxy candidate reports forwarded header details without trusting them', function (): void {
    $proxyCandidate = RequestFactory::getPreConfigProxyCandidate([
        'REMOTE_ADDR' => '172.18.0.5',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'billing.example.com',
    ]);

    expect($proxyCandidate)->toBe([
        'detected' => true,
        'remote_addr' => '172.18.0.5',
        'remote_addr_is_private' => true,
        'proxies' => ['172.18.0.5'],
        'headers' => 'x_forwarded',
        'header_values' => [
            'X-Forwarded-For' => '203.0.113.10',
            'X-Forwarded-Host' => 'billing.example.com',
            'X-Forwarded-Proto' => 'https',
        ],
        'suggested_url' => 'https://billing.example.com/',
    ]);
});

test('pre-config proxy candidate ignores empty forwarded headers', function (): void {
    $proxyCandidate = RequestFactory::getPreConfigProxyCandidate([
        'REMOTE_ADDR' => '172.18.0.5',
        'HTTP_FORWARDED' => '',
    ]);

    expect($proxyCandidate)->toBe([]);
});

test('pre-config proxy config does not trust forwarded headers from public address', function (): void {
    $proxyConfig = RequestFactory::getPreConfigProxyConfig([
        'REMOTE_ADDR' => '198.51.100.10',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'billing.example.com',
    ]);
    $request = Request::create('http://internal.example/install/install.php', 'GET', [], [], [], [
        'REMOTE_ADDR' => '198.51.100.10',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'billing.example.com',
    ]);

    RequestFactory::configure($request, $proxyConfig);

    expect($proxyConfig)->toBe([]);
    expect($request->isSecure())->toBeFalse();
    expect($request->getHost())->toBe('internal.example');
});

test('configure trusts forwarded proto from configured trusted proxy', function (): void {
    $request = Request::create('http://billing.example.com/admin', 'GET', [], [], [], [
        'REMOTE_ADDR' => '198.51.100.10',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'billing.example.com',
    ]);

    RequestFactory::configure($request, [
        'enabled' => true,
        'proxies' => ['198.51.100.10'],
        'headers' => 'x_forwarded',
    ]);

    expect($request->isSecure())->toBeTrue();
    expect($request->getHost())->toBe('billing.example.com');
});

test('configure ignores forwarded proto from untrusted proxy', function (): void {
    $request = Request::create('http://billing.example.com/admin', 'GET', [], [], [], [
        'REMOTE_ADDR' => '198.51.100.99',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ]);

    RequestFactory::configure($request, [
        'enabled' => true,
        'proxies' => ['198.51.100.10'],
        'headers' => 'x_forwarded',
    ]);

    expect($request->isSecure())->toBeFalse();
});

test('configure supports forwarded header mode', function (): void {
    $request = Request::create('http://internal.example/admin', 'GET', [], [], [], [
        'REMOTE_ADDR' => '198.51.100.10',
        'HTTP_FORWARDED' => 'for=203.0.113.9;host=billing.example.com;proto=https',
    ]);

    RequestFactory::configure($request, [
        'enabled' => true,
        'proxies' => ['198.51.100.10'],
        'headers' => 'forwarded',
    ]);

    expect($request->isSecure())->toBeTrue();
    expect($request->getHost())->toBe('billing.example.com');
});

test('configure supports AWS ELB header mode', function (): void {
    $request = Request::create('http://internal.example/admin', 'GET', [], [], [], [
        'REMOTE_ADDR' => '198.51.100.10',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        'HTTP_X_FORWARDED_HOST' => 'billing.example.com',
        'HTTP_X_FORWARDED_PORT' => '443',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ]);

    RequestFactory::configure($request, [
        'enabled' => true,
        'proxies' => ['198.51.100.10'],
        'headers' => 'aws_elb',
    ]);

    expect($request->getClientIp())->toBe('203.0.113.9');
    expect($request->isSecure())->toBeTrue();
    expect($request->getHost())->toBe('internal.example');
});

test('configure supports Traefik header mode', function (): void {
    $request = Request::create('http://internal.example/admin', 'GET', [], [], [], [
        'REMOTE_ADDR' => '198.51.100.10',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        'HTTP_X_FORWARDED_HOST' => 'billing.example.com',
        'HTTP_X_FORWARDED_PORT' => '443',
        'HTTP_X_FORWARDED_PREFIX' => '/billing',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ]);

    RequestFactory::configure($request, [
        'enabled' => true,
        'proxies' => ['198.51.100.10'],
        'headers' => 'traefik',
    ]);

    expect($request->getClientIp())->toBe('203.0.113.9');
    expect($request->isSecure())->toBeTrue();
    expect($request->getHost())->toBe('billing.example.com');
    expect($request->getBaseUrl())->toBe('/billing');
});

test('configure rejects unknown trusted proxy header mode', function (): void {
    $request = Request::create('http://billing.example.com/admin');

    expect(fn (): Request => RequestFactory::configure($request, [
        'enabled' => true,
        'proxies' => ['198.51.100.10'],
        'headers' => 'custom',
    ]))->toThrow(InvalidArgumentException::class, 'Invalid trusted proxy header configuration.');
});

test('normalize route path rewrites legacy custom page route', function (): void {
    $request = Request::create('http://billing.example.com/page/about-us');

    $path = RequestFactory::normalizeRoutePath($request);

    expect($path)->toBe('/custompages/about-us');
    expect(RequestFactory::getRoutePath($request))->toBe('/custompages/about-us');
});

test('normalize route path rejects invalid path and falls back to root', function (): void {
    $request = Request::create('http://billing.example.com/admin', 'GET', [
        '_url' => "invalid\x00path",
    ]);

    $path = RequestFactory::normalizeRoutePath($request);

    expect($path)->toBe('/');
    expect(RequestFactory::getRoutePath($request))->toBe('/');
});

test('HTTP error overrides accept only valid error status codes', function (mixed $value, ?int $expected): void {
    $request = Request::create('http://billing.example.com/', 'GET', ['_errcode' => $value]);

    expect(RequestFactory::getHttpErrorCode($request))->toBe($expected);
})->with([
    [null, null],
    ['', null],
    [[], null],
    [['404'], null],
    [['nested' => ['404']], null],
    [true, null],
    [404.5, null],
    ['404extra', null],
    ['404.0', null],
    ['99999999999999999999999', null],
    [200, null],
    [399, null],
    [600, null],
    [400, 400],
    ['404', 404],
    ['500', 500],
    [599, 599],
]);

test('array route overrides fall back to the actual request path', function (): void {
    $request = Request::create('/invoice', 'GET', ['_url' => ['x']]);
    expect(RequestFactory::normalizeRoutePath($request))->toBe('/invoice');
});

/** The route of a request as the web server hands it over: the visitor's address, and the query index.php gets. */
function routeOf(string $address, string $query, string $script = '/index.php'): array
{
    [$get, $server] = [$_GET, $_SERVER];
    try {
        parse_str($query, $_GET);
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'billing.example.com', 'REQUEST_URI' => $address, 'QUERY_STRING' => $query,
            'SCRIPT_NAME' => $script, 'SCRIPT_FILENAME' => '/var/www' . $script, 'PHP_SELF' => $script];
        $request = RequestFactory::createFromGlobals();

        return [RequestFactory::normalizeRoutePath($request), RequestFactory::getHttpErrorCode($request)];
    } finally {
        [$_GET, $_SERVER] = [$get, $server];
    }
}

test('a route named in the visitor\'s own address is ignored', function (string $sent): void {
    expect(routeOf('/login?' . $sent, $sent))->toBe(['/login', null])
        // The rewrite of an old WHMCS address puts its own before the visitor's.
        ->and(routeOf('/cart.php?' . $sent, '_url=/cart.php&' . $sent))->toBe(['/cart.php', null])
        ->and(routeOf('/index.php?' . $sent, $sent))->toBe(['/', null]);
})->with(['_url=/admin/staff/login', '.url=/admin', '%5Furl=/admin', '+url=/admin', '_url[]=/admin', 'a=1&_url=/api/admin/x&_errcode=404', '_url=/admin&_url=', 'x?_url=1&_url=/admin']);

test('a route or error set by the web server\'s rewrite counts', function (): void {
    expect(routeOf('/modules/servers/licensing/verify.php', '_url=/licence/verify'))->toBe(['/licence/verify', null])
        ->and(routeOf('/viewinvoice.php?id=5', '_url=/viewinvoice.php&id=5'))->toBe(['/viewinvoice.php', null])
        ->and(routeOf('/x.log', '_errcode=404'))->toBe(['/x.log', 404])
        ->and(routeOf('/public/uploads/brand/logo.svg', '_url=/brand-svg/logo.svg'))->toBe(['/brand-svg/logo.svg', null]);
});

test('under an Nginx rule like FOSSBilling\'s the address itself is the route', function (string $address, string $query, string $path): void {
    expect(routeOf($address, $query)[0])->toBe($path);
})->with([
    ['/order?a=1', '_url=/order&a=1', '/order'],
    ['/x&_url=/admin/staff/login', '_url=/x&_url=/admin/staff/login', '/x&_url=/admin/staff/login'],
    ['/x&_url=/admin/staff/login&.php', '_url=/x&_url=/admin/staff/login&.php', '/x&_url=/admin/staff/login&.php'],
    ['//admin/staff/login&.svg', '_url=/admin/staff/login&.svg', '//admin/staff/login&.svg'],
    ['/%61dmin/staff/login%3F.svg', '_url=/admin/staff/login%3F.svg', '/%61dmin/staff/login%3F.svg'],
    ['/%61dmin/staff/login', '_url=/admin/staff/login', '/%61dmin/staff/login'],
    ['/x/../admin/staff/login', '_url=/admin/staff/login', '/x/../admin/staff/login'],
]);

test('an address behind /index.php is not the page\'s own address', function (string $address, string $path): void {
    expect(routeOf($address, '')[0])->toBe($path);
})->with([
    ['/index.php', '/'],
    ['/index.php/', '/'],
    ['/index.php/admin/staff/login', '/index.php/admin/staff/login'],
    ['/%69ndex.php/admin', '/index.php/admin'],
    ['/a/index.php/admin', '/a/index.php/admin'],
    ['//admin', '//admin'],
    ['/%61dmin', '/%61dmin'],
]);

test('an install in a folder keeps its routes', function (): void {
    expect(routeOf('/billing/order?a=1', 'a=1', '/billing/index.php')[0])->toBe('/order')
        ->and(routeOf('/billing/index.php/admin', '', '/billing/index.php')[0])->toBe('/index.php/admin')
        ->and(routeOf('/a/billing/index.php/admin', '', '/billing/index.php')[0])->toBe('/index.php/admin');
});
