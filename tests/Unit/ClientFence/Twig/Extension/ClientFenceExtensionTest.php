<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Twig\Extension\ClientFenceExtension;
use Pimple\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

function makeClientFenceTwigExtension(?Container $di = null): ClientFenceExtension
{
    $container = $di ?? new Container();
    $container['filesystem'] = new Filesystem();
    // Seed an empty loaded_assets array so internal helpers don't blow up.
    $container['loaded_assets'] = [];

    return new ClientFenceExtension($container);
}

test('svgSprite uses current_theme global for client environments', function (): void {
    $extension = makeClientFenceTwigExtension();
    $filesystem = new Filesystem();
    $themeCode = 'test_current_theme_sprite';
    $spriteDirectory = Path::join(PATH_THEMES, $themeCode, 'assets/build/symbol');
    $spritePath = Path::join($spriteDirectory, 'icons-sprite.svg');
    $sprite = '<svg><symbol id="icon-test"></symbol></svg>';

    $filesystem->mkdir($spriteDirectory);
    $filesystem->dumpFile($spritePath, $sprite);

    try {
        $env = new Environment(new ArrayLoader([]));
        $env->addGlobal('current_theme', $themeCode);

        expect($extension->svgSprite($env))->toBe($sprite);
    } finally {
        $filesystem->remove(Path::join(PATH_THEMES, $themeCode));
    }
});

test('svgSprite still supports theme code global for admin environments', function (): void {
    $extension = makeClientFenceTwigExtension();
    $filesystem = new Filesystem();
    $themeCode = 'test_theme_code_sprite';
    $spriteDirectory = Path::join(PATH_THEMES, $themeCode, 'assets/build/symbol');
    $spritePath = Path::join($spriteDirectory, 'icons-sprite.svg');
    $sprite = '<svg><symbol id="icon-admin-test"></symbol></svg>';

    $filesystem->mkdir($spriteDirectory);
    $filesystem->dumpFile($spritePath, $sprite);

    try {
        $env = new Environment(new ArrayLoader([]));
        $env->addGlobal('theme', ['code' => $themeCode]);

        expect($extension->svgSprite($env))->toBe($sprite);
    } finally {
        $filesystem->remove(Path::join(PATH_THEMES, $themeCode));
    }
});

test('publicAssetUrl returns full URL for an asset', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->publicAssetUrl('css/app.css'))->toBe(SYSTEM_URL . 'public/assets/css/app.css');
});

test('publicAssetUrl strips leading slashes', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->publicAssetUrl('/css/app.css'))->toBe(SYSTEM_URL . 'public/assets/css/app.css');
});

test('publicAssetUrl returns empty string for null', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->publicAssetUrl(null))->toBe('');
});

// CF-775: the store's calendar, also for a reader elsewhere; an invoice is overdue below 0.
test('daysleft counts calendar days in the store\'s time zone', function (string $zone, string $day, string $time, int $expected): void {
    $previous = date_default_timezone_get();
    date_default_timezone_set($zone);
    try {
        expect(makeClientFenceTwigExtension()->daysleft(date('Y-m-d ', (int) strtotime($day)) . $time))->toBe($expected);
    } finally {
        date_default_timezone_set($previous);
    }
})->with(['America/New_York', 'Asia/Dubai'])->with([
    'the start of the fifth day' => ['+5 days', '00:00:00', 5],
    'the end of the due day' => ['today', '23:59:59', 0],
    'the start of the due day' => ['today', '00:00:00', 0],
    'the day after the due day' => ['yesterday', '23:59:59', -1],
]);

test('daysleft returns 0 for no date', function (?string $date): void {
    expect(makeClientFenceTwigExtension()->daysleft($date))->toBe(0);
})->with([null, '']);

test('timeago shows 0 seconds for the current second', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->timeago(date('Y-m-d H:i:s')))->toMatch('/^[01] \\S+$/')
        ->and($extension->timeago(date('Y-m-d H:i:s', time() - 120)))->toStartWith('2 ');
});

test('fileSize returns formatted string for a size', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->fileSize(1024))->toBe(ClientFence\Tools::humanReadableBytes(1024));
});

test('fileSize returns empty string for null', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->fileSize(null))->toBe('');
});

test('truncate returns text unchanged when shorter than length', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->truncate('hello', 10))->toBe('hello');
});

test('truncate shortens text longer than length', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->truncate('hello world', 5))->toBe('hello...');
});

test('truncate supports custom suffix', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->truncate('hello world', 5, '~~'))->toBe('hello~~');
});

test('truncate returns empty string for null', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->truncate(null))->toBe('');
});

test('wysiwyg returns rendered HTML for a selector', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->wysiwyg('.editor');

    expect($output)->toBeString();
    expect($output)->toContain('ClientFence.editor.init');
    expect($output)->toContain('.editor');
});

test('wysiwyg returns empty string for null', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->wysiwyg(null))->toBe('');
});

test('scriptTag returns script tag for a path', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->scriptTag('js/app.js');

    expect($output)->toBeString();
    expect($output)->toContain('<script');
    expect($output)->toContain('js/app.js');
});

test('scriptTag returns empty string for null', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->scriptTag(null))->toBe('');
});

test('scriptTag returns empty string when asset already loaded', function (): void {
    $extension = makeClientFenceTwigExtension();
    $extension->scriptTag('js/once.js');
    expect($extension->scriptTag('js/once.js'))->toBe('');
});

test('stylesheetTag returns link tag for a path', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->stylesheetTag('css/app.css');

    expect($output)->toBeString();
    expect($output)->toContain('<link');
    expect($output)->toContain('css/app.css');
});

test('stylesheetTag returns empty string for null path', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->stylesheetTag(null))->toBe('');
});

test('stylesheetTag returns empty string when asset already loaded', function (): void {
    $extension = makeClientFenceTwigExtension();
    $extension->stylesheetTag('css/once.css');
    expect($extension->stylesheetTag('css/once.css'))->toBe('');
});

test('stylesheetTag uses custom media type when provided', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->stylesheetTag('css/print.css', 'print');

    expect($output)->toContain('media="print"');
});

test('hash returns hex digest of value', function (): void {
    $extension = makeClientFenceTwigExtension();
    $hash = $extension->hash('test@example.com');
    expect($hash)->toBe(hash('xxh128', 'test@example.com'));
});

test('hash casts non-string values to string', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->hash(42))->toBe(hash('xxh128', '42'));
});

test('hash throws on unsupported algorithm', function (): void {
    $extension = makeClientFenceTwigExtension();
    $extension->hash('foo', 'not-a-real-algorithm');
})->throws(InvalidArgumentException::class);

test('avatar returns empty string for null email', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->avatar(null))->toBe('');
});

test('avatar returns empty string for empty email', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->avatar(''))->toBe('');
    expect($extension->avatar('   '))->toBe('');
});

test('avatar returns escaped fallback for null email', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->avatar(null, fallback: '<script>'))->toBe('&lt;script&gt;');
});

test('avatar ignores fallback for valid email', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->avatar('user@example.com', fallback: '<script>alert(1)</script>');

    expect($output)->toBeString();
    expect($output)->toStartWith('<span class="db-avatar avatar"');
    expect($output)->toEndWith('</span>');
    expect($output)->not->toContain('<script>alert(1)</script>');
    expect($output)->not->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
});

test('avatar returns span element with quoted data URI for valid email', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->avatar('user@example.com');

    expect($output)->toBeString();
    expect($output)->toStartWith('<span class="db-avatar avatar"');
    expect($output)->toEndWith('</span>');
    expect($output)->toContain('width: 40px; height: 40px;');
    expect($output)->toContain('background-image: url(&quot;data:image/svg+xml;charset=utf-8,');
    expect($output)->toContain('background-size: 100% 100%;');
    expect($output)->toContain('background-position: center;');
    expect($output)->toContain('background-repeat: no-repeat;');
});

test('avatar quotes the data URI so the unencoded semicolon does not break CSS', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->avatar('user@example.com');

    expect($output)->toContain('url(&quot;data:image/svg+xml;charset=utf-8,');
    expect($output)->not->toContain('url(data:image/svg+xml;charset=utf-8,');
});

test('avatar honors custom size and additional classes', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->avatar('user@example.com', 24, 'avatar avatar-xs rounded');

    expect($output)->toContain('class="db-avatar avatar avatar-xs rounded"');
    expect($output)->toContain('width: 24px; height: 24px;');
});

test('avatar supports a div tag when requested', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->avatar('user@example.com', 60, 'img-thumbnail', null, 'div');

    expect($output)->toStartWith('<div class="db-avatar img-thumbnail"');
    expect($output)->toEndWith('</div>');
});

test('avatar falls back to span for unsupported tag values', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->avatar('user@example.com', 40, 'avatar', null, 'section');

    expect($output)->toStartWith('<span class="db-avatar avatar"');
});

test('avatar html-escapes the class attribute', function (): void {
    $extension = makeClientFenceTwigExtension();
    $output = $extension->avatar('user@example.com', 40, 'a"b');

    expect($output)->toContain('class="db-avatar a&quot;b"');
});

test('avatar clamps non-positive sizes to 1', function (): void {
    $extension = makeClientFenceTwigExtension();
    expect($extension->avatar('user@example.com', 0))->toContain('width: 1px; height: 1px;');
    expect($extension->avatar('user@example.com', -5))->toContain('width: 1px; height: 1px;');
});

test('json_encode cannot close a script block or an attribute, and replaces the core filter', function (): void {
    $extension = makeClientFenceTwigExtension();
    $value = ['note' => '</script><img src=x onerror=alert(1)> & \' "'];

    $json = (string) $extension->jsonEncode($value);
    expect($json)->not->toContain('<')
        ->and($json)->not->toContain('>')
        ->and($json)->not->toContain('&')
        ->and($json)->not->toContain("'")
        ->and(substr_count($json, '"'))->toBe(4)
        ->and(json_decode($json, true))->toBe($value);

    $twig = new Environment(new ArrayLoader(['t' => '<script>const v = {{ value|json_encode|raw }};</script>']));
    $twig->addExtension(new Twig\Extension\AttributeExtension(ClientFenceExtension::class));
    $twig->addRuntimeLoader(new Twig\RuntimeLoader\FactoryRuntimeLoader([ClientFenceExtension::class => fn () => $extension]));
    expect($twig->render('t', ['value' => $value]))->toBe('<script>const v = ' . $json . ';</script>');
});

test('trans_html escapes the text and the values but keeps the template\'s own markup', function (): void {
    $template = "{{ 'Hi & welcome %name%: %link%open%link_end% %order%'|trans_html({'%name%': name}, {'%link%': '<a href=\"' ~ url|e ~ '\">', '%link_end%': '</a>', '%order%': '<strong>' ~ title|e ~ '</strong>'}) }}";
    $twig = new Environment(new ArrayLoader(['t' => $template]));
    $twig->addExtension(new Twig\Extension\AttributeExtension(ClientFenceExtension::class));
    $twig->addRuntimeLoader(new Twig\RuntimeLoader\FactoryRuntimeLoader([ClientFenceExtension::class => fn () => makeClientFenceTwigExtension()]));

    expect($twig->render('t', ['name' => '<b>Eve</b>', 'url' => 'https://x.test/?a=1&b=2', 'title' => 'A<B']))
        ->toBe('Hi &amp; welcome &lt;b&gt;Eve&lt;/b&gt;: <a href="https://x.test/?a=1&amp;b=2">open</a> <strong>A&lt;B</strong>');
});

test('trans_plural takes the form the count needs and fills the count and the other values', function (int|string $count, string $text): void {
    $twig = new Environment(new ArrayLoader(['t' => "{{ ':count item for :name'|trans_plural(':count items for :name', count, {':name': name}) }}"]));
    $twig->addExtension(new Twig\Extension\AttributeExtension(ClientFenceExtension::class));
    $twig->addRuntimeLoader(new Twig\RuntimeLoader\FactoryRuntimeLoader([ClientFenceExtension::class => fn () => makeClientFenceTwigExtension()]));

    expect($twig->render('t', ['count' => $count, 'name' => 'Ann']))->toBe($text);
})->with([[1, '1 item for Ann'], [2, '2 items for Ann'], ['1', '1 item for Ann']]);

test('poweredByShown shows the line unless a listener returns false, asking once per request', function (?bool $answer, bool $shown): void {
    $di = new Container();
    $di['request_cache'] = new ArrayObject();
    $events = new class($answer) {
        public array $fired = [];

        public function __construct(private readonly ?bool $answer)
        {
        }

        public function fire(array $data): ?bool
        {
            $this->fired[] = $data;

            return $this->answer;
        }
    };
    $di['events_manager'] = $events;
    $extension = makeClientFenceTwigExtension($di);

    expect($extension->poweredByShown())->toBe($shown)
        ->and($extension->poweredByShown())->toBe($shown)
        ->and($events->fired)->toBe([['event' => 'onBeforeClientPoweredBy', 'isolated' => true]]);
})->with([
    'no listener' => [null, true],
    'a listener that hides it' => [false, false],
    'a listener that keeps it' => [true, true],
]);
