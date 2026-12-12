<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Path;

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
