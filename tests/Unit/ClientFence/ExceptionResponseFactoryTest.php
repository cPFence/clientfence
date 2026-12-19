<?php

declare(strict_types=1);

use ClientFence\ErrorPage;
use ClientFence\Http\ExceptionResponseFactory;
use Symfony\Component\HttpFoundation\Response;

test('exception response factory creates plain text responses while testing', function (): void {
    putenv('APP_ENV=test');
    $exception = new RuntimeException('Broken loader state', 500);

    $response = (new ExceptionResponseFactory())->create($exception);

    expect($response->getStatusCode())->toBe(Response::HTTP_INTERNAL_SERVER_ERROR)
        ->and($response->headers->get('Content-Type'))->toContain('text/plain')
        ->and($response->getContent())->toContain('RuntimeException: Broken loader state');
});

test('exception response factory creates ClientFence error pages outside testing', function (): void {
    $previousEnv = getenv('APP_ENV');
    putenv('APP_ENV=prod');

    try {
        $response = (new ExceptionResponseFactory())->create(new RuntimeException('Config missing', 3));
    } finally {
        putenv($previousEnv === false ? 'APP_ENV' : 'APP_ENV=' . $previousEnv);
    }

    expect($response->getStatusCode())->toBe(Response::HTTP_INTERNAL_SERVER_ERROR)
        ->and($response->getContent())->toContain('Powered by ClientFence')
        ->and($response->getContent())->toContain('Your Configuration is Empty');
});

test('exception response factory falls back to 500 for non-integer exception codes', function (): void {
    // PDOException's $code property is untyped, so PDO can set it to a string SQLSTATE.
    $exception = new PDOException('Unknown column');
    $codeProperty = new ReflectionProperty($exception, 'code');
    $codeProperty->setValue($exception, '42S22');

    $response = (new ExceptionResponseFactory())->create($exception);

    expect($response->getStatusCode())->toBe(Response::HTTP_INTERNAL_SERVER_ERROR);
});

test('error page can render without sending output', function (): void {
    $page = (new ErrorPage())->renderPage(404, 'Missing route');

    expect($page)->toContain('<title>An error has occurred. · ClientFence</title>')
        ->and($page)->toContain('Error code #404')
        ->and($page)->toContain('Missing route')
        ->and($page)->not->toContain('<li>Instance');
});

test('visitor error pages respect the Powered by choice', function (bool $showDetails, bool|Throwable|null $answer, bool $shown, ?bool $cached = null): void {
    $previousSession = $_SESSION ?? [];
    $previousDi = $GLOBALS['di'] ?? null;
    $_SESSION = $showDetails ? ['admin' => ['id' => 3]] : [];
    $events = Mockery::mock(ClientFence\EventManager::class);
    $events->shouldReceive('fire')->with(['event' => 'onBeforeClientPoweredBy', 'isolated' => true])
        ->times($showDetails || $cached !== null ? 0 : 1)->andReturnUsing(fn () => $answer instanceof Throwable ? throw $answer : $answer);
    $GLOBALS['di'] = new Pimple\Container([
        'events_manager' => $events,
        'request_cache' => new ArrayObject($cached === null ? [] : ['powered_by_shown' => $cached]),
    ]);

    try {
        $response = withAppEnv('prod', fn (): Response => (new ExceptionResponseFactory())->create(new RuntimeException('Private exception details', 404)));
    } finally {
        $_SESSION = $previousSession;
        $GLOBALS['di'] = $previousDi;
    }

    $page = $response->getContent();
    if ($shown) {
        expect($page)->toContain('<title>An error has occurred. · ClientFence</title>', 'View the ClientFence documentation', 'Powered by ClientFence')
            ->toContain('href="https://github.com/cPFence/clientfence#readme"', 'href="https://github.com/cPFence/clientfence"', 'href="https://github.com/cPFence/clientfence/issues"');
    } else {
        expect($page)->toContain('<title>An error has occurred.</title>')
            ->not->toContain('github.com', 'clientfence.com', 'View the ClientFence documentation', 'Powered by ClientFence');
    }

    if (!$showDetails) {
        expect($page)->toContain('An unexpected error occurred. Please contact support.')->not->toContain('Private exception details');
    }
})->with([
    'visitor with branding hidden' => [false, false, false],
    'visitor with branding shown' => [false, null, true],
    'visitor with cached branding hidden' => [false, true, false, false],
    'staff' => [true, false, true],
    'event failure' => [false, new RuntimeException('Events unavailable'), true],
]);

test('exception error pages disclose database details and the installation ID only to signed-in staff', function (array $session, bool $showDetails): void {
    $previousSession = $_SESSION ?? [];
    $_SESSION = $session;
    $message = "SQLSTATE[42S22]: SELECT denied to user 'billing'@'localhost' for table `private_db`.`invoice` <query>";
    $exception = new PDOException($message);
    (new ReflectionProperty($exception, 'code'))->setValue($exception, '42S22');

    try {
        $response = withAppEnv('prod', fn (): Response => (new ExceptionResponseFactory())->create($exception));
    } finally {
        $_SESSION = $previousSession;
    }

    $instanceId = htmlspecialchars((string) INSTANCE_ID);
    expect($response->getStatusCode())->toBe(Response::HTTP_INTERNAL_SERVER_ERROR)
        ->and($response->getContent())->toContain('Error code #0')
        ->and($response->getContent())->not->toContain($message);

    if ($showDetails) {
        expect($response->getContent())->toContain(htmlspecialchars($message), '<li>Instance ' . $instanceId . '</li>');
    } else {
        expect($response->getContent())->toContain('An unexpected error occurred. Please contact support.')
            ->and($response->getContent())->not->toContain('SQLSTATE', 'billing', 'localhost', 'private_db', '&lt;query&gt;', '<li>Instance');
    }
})->with([
    'guest' => [[], false],
    'client' => [['client_id' => 12], false],
    'staff' => [['admin' => ['id' => 3]], true],
]);

test('application error messages stay visible to guests', function (): void {
    $previousSession = $_SESSION ?? [];
    $_SESSION = [];

    try {
        $response = withAppEnv('prod', fn (): Response => (new ExceptionResponseFactory())->create(new ClientFence\Exception('Invoice not found & <gone>')));
    } finally {
        $_SESSION = $previousSession;
    }

    expect($response->getContent())->toContain('Invoice not found &amp; &lt;gone&gt;');
});

test('application messages wrapped by template rendering stay visible to guests', function (): void {
    $previousSession = $_SESSION ?? [];
    $_SESSION = [];
    $wrapped = new Twig\Error\RuntimeError('An exception has been thrown during the rendering of a template ("Product not found").', -1, null, new ClientFence\InformationException('Product not found'));

    try {
        $response = withAppEnv('prod', fn (): Response => (new ExceptionResponseFactory())->create($wrapped));
    } finally {
        $_SESSION = $previousSession;
    }

    expect($response->getContent())->toContain('Product not found')
        ->and($response->getContent())->not->toContain('rendering of a template');
});
