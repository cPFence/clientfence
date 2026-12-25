<?php

declare(strict_types=1);

use ClientFence\Mod\Clientfence\Branding;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Request;

test('theme configuration directories are protected at any nesting depth', function (): void {
    // Only the shipped Apache configuration is asserted here.
    $configuration = file_get_contents(Path::join(__DIR__, '..', '..', 'src/.htaccess'));

    expect($configuration)->not->toBeFalse()
        ->and($configuration)->toContain('RewriteCond %{REQUEST_URI} ^/themes/(?:[^/]+/)+config/ [NC]');
});

test('files that PHP handlers may run are refused like .php', function (): void {
    $configuration = (string) file_get_contents(Path::join(__DIR__, '..', '..', 'src/.htaccess'));

    // The sensitive file types rule, matched as Apache does with [NC] (case-insensitive).
    expect(preg_match('/^\s*RewriteCond %\{REQUEST_URI\} (\S*\|php\S*) \[NC,OR\]$/m', $configuration, $rule))->toBe(1);
    $pattern = '#' . $rule[1] . '#i';

    foreach (['/public/uploads/a.php', '/public/uploads/a.phar', '/public/uploads/a.PHTML', '/public/uploads/a.pht', '/public/uploads/a.phps'] as $uri) {
        expect(preg_match($pattern, $uri))->toBe(1, $uri);
    }
    expect(preg_match($pattern, '/public/uploads/a.png'))->toBe(0);
    // Copies that editors and backups leave behind; refused by the web server itself, without a page from PHP.
    foreach (['/config.php', '/config.php.save', '/dump.sql.gz', '/app.js.orig', '/app.js.swp', '/dump.save'] as $uri) {
        expect(preg_match($pattern, $uri))->toBe(1, $uri);
    }
    foreach (['/public/photo.original.jpg', '/public/a.saved.png'] as $uri) {
        expect(preg_match($pattern, $uri))->toBe(0, $uri);
    }
    expect($configuration)->not->toContain('_errcode=404');
});

test('hidden files are refused, but not the folder certificates need', function (): void {
    $configuration = (string) file_get_contents(Path::join(__DIR__, '..', '..', 'src/.htaccess'));
    expect(preg_match('~RewriteCond %\{REQUEST_URI\} !(\S+)\s+RewriteRule (\S+) - \[F,L\]~', $configuration, $rule))->toBe(1);
    foreach (['.env' => true, '.git/HEAD' => true, 'public/.hidden' => true, 'a/.git/config' => true, '.well-known/acme-challenge/x' => false, 'login' => false, 'public/a.b.png' => false, 'custom/v1.2/page' => false] as $path => $refused) {
        expect(preg_match('#' . $rule[1] . '#', '/' . $path) === 0 && preg_match('#' . $rule[2] . '#', $path) === 1)->toBe($refused, $path);
    }
});

test('an uploaded SVG is answered by PHP with its headers, whatever the web server does with Header lines', function (): void {
    $configuration = (string) file_get_contents(Path::join(__DIR__, '..', '..', 'src/.htaccess'));
    expect(preg_match('~^\s*RewriteRule (\^public/uploads/brand/\S+) index\.php\?_url=/brand-svg/\$1 \[NC,L\]$~m', $configuration, $rule))->toBe(1);
    foreach (['logo-0123456789abcdef.svg' => 1, 'gateway-3.SVG' => 1, 'logo-0123456789abcdef.png' => 0, 'x/a.svg' => 0] as $name => $matches) {
        expect(preg_match('#' . $rule[1] . '#i', 'public/uploads/brand/' . $name))->toBe($matches, $name);
    }

    $name = 'test-' . bin2hex(random_bytes(8)) . '.svg';
    $file = Path::join(PATH_ROOT, Branding::DIR, $name);
    is_dir(dirname($file)) || mkdir(dirname($file), 0o755, true);
    file_put_contents($file, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    try {
        $request = Request::create('/index.php?_url=/brand-svg/' . $name);
        $response = Branding::svgResponse($request);
        expect($response?->getStatusCode())->toBe(200)
            ->and($response->headers->get('Content-Type'))->toBe('image/svg+xml')
            ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; img-src data:; style-src 'unsafe-inline'")
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');

        $request->headers->set('If-Modified-Since', (string) $response->headers->get('Last-Modified'));
        $again = Branding::svgResponse($request);
        expect($again?->getStatusCode())->toBe(304)
            ->and($again->headers->has('Content-Security-Policy'))->toBeTrue();
    } finally {
        unlink($file);
    }
    foreach (['/brand-svg/' . $name, '/brand-svg/../../../config.php', '/brand-svg/../../branding/logo.svg', '/brand-svg/a.svg/b', '/login'] as $path) {
        expect(Branding::svgResponse(Request::create('/index.php?_url=' . rawurlencode($path))))->toBeNull($path);
    }
});

test('cron entry point refuses non-CLI execution before bootstrapping', function (): void {
    $cron = file_get_contents(Path::join(__DIR__, '..', '..', 'src/cron.php'));

    expect($cron)->not->toBeFalse()
        ->and($cron)->toMatch(
            "/if\s*\(\s*php_sapi_name\(\)\s*!==\s*'cli'\s*\)\s*\{\s*exit\s*\(/s"
        );

    $guardPosition = strpos((string) $cron, 'php_sapi_name()');
    $bootstrapPosition = strpos((string) $cron, 'require_once __DIR__');

    expect($guardPosition)->not->toBeFalse()
        ->and($bootstrapPosition)->not->toBeFalse()
        ->and($guardPosition)->toBeLessThan($bootstrapPosition);
});
