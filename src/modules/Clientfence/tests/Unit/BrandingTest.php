<?php

declare(strict_types=1);

/**
 * ClientFence branding (Branding.php): brand colors, the generated stylesheet and uploaded images.
 */

use ClientFence\InformationException;
use ClientFence\Mod\Clientfence\Api\Admin;
use ClientFence\Mod\Clientfence\Branding;
use Symfony\Component\HttpFoundation\File\UploadedFile;

function brandingTestImage(int $width, int $height, string $type = 'png'): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 232, 93, 4));
    ob_start();
    $type === 'jpeg' ? imagejpeg($image) : imagepng($image);

    return (string) ob_get_clean();
}

test('brand colors are #rrggbb in lowercase', function (): void {
    expect(Branding::validColor('#2672E3'))->toBe('#2672e3')
        ->and(Branding::validColor(' #abc '))->toBe('#aabbcc')
        ->and(Branding::validColor('2672e3'))->toBe('#2672e3')
        ->and(Branding::validColor('##2672e3'))->toBe('#2672e3')
        ->and(Branding::validColor('#2672e'))->toBeNull()
        ->and(Branding::validColor('#12345g'))->toBeNull()
        ->and(Branding::validColor('red'))->toBeNull()
        ->and(Branding::validColor('#fff;}body{'))->toBeNull();
});

test('button text is white on dark colors and near black on light ones', function (): void {
    expect(Branding::textOn('#2672e3'))->toBe('#ffffff')
        ->and(Branding::textOn('#000000'))->toBe('#ffffff')
        ->and(Branding::textOn('#ffff00'))->toBe('#111827')
        ->and(Branding::textOn('#e85d04'))->toBe('#111827');
});

test('shades are mixed with black or white', function (): void {
    expect(Branding::mix('#000000', '#ffffff', 0.5))->toBe('#808080')
        ->and(Branding::mix('#2672e3', '#000000', 0.0))->toBe('#2672e3')
        ->and(Branding::mix('#2672e3', '#ffffff', 1.0))->toBe('#ffffff')
        ->and(Branding::palette('#2672e3'))->toHaveKeys(['brand', 'deep', 'accent', 'hover', 'active', 'text', 'subtle']);
});

test('the stylesheet sets the client and admin color variables for both color modes', function (): void {
    $css = Branding::css('#e85d04');

    expect($css)->toContain('--pal-brand: #e85d04')
        ->toContain('--pal-brand-rgb: 232, 93, 4')
        ->toContain('--bs-primary: #e85d04')
        ->toContain('--tblr-primary: #e85d04')
        ->toContain('--bf-brand: #e85d04')
        ->toContain('[data-bs-theme="dark"]')
        ->toContain('.btn-primary')
        // Outline buttons in dark mode use the accent that reads on the dark page (the brand color is too dark there).
        ->toContain("[data-bs-theme=\"dark\"] .btn-outline-primary {\n  --bs-btn-color: " . Branding::palette('#e85d04')['dark_accent'])
        ->not->toContain('url(')
        ->not->toContain('@import');
});

test('the stylesheet gives the themes the brand hue and saturation for their shades', function (): void {
    [$hue, $sat, $light] = Branding::hsl('#0e5a7a');
    expect(round($hue, 1))->toBe(197.8)
        ->and(round($sat, 3))->toBe(0.794)
        ->and(round($light, 3))->toBe(0.267)
        ->and(Branding::hsl('#808080'))->toBe([0.0, 0.0, 128 / 255])
        ->and(Branding::css('#e85d04'))->toContain('--pal-hue: 23.4;')->toContain('--pal-sat: 96.6%;')
        // A near black brand makes the shades grey.
        ->and(Branding::css('#0c0b0b'))->toContain('--pal-hue: 0;')->toContain('--pal-sat: 4.3%;');

    // The shades are made the way the themes' tint() makes them: the default color keeps the theme navy.
    foreach (array_map(null, Branding::rgb(Branding::shade(Branding::DEFAULT_COLOR, 0.647, 0.1333)), Branding::rgb('#0c2738')) as [$got, $want]) {
        expect(abs($got - $want))->toBeLessThanOrEqual(6);
    }
    [$r, $g, $b] = Branding::rgb(Branding::shade('#0c0b0b', 0.647, 0.1333));
    expect(max($r, $g, $b) - min($r, $g, $b))->toBeLessThanOrEqual(3);
});

test('links and accents in dark mode stay readable on the dark surfaces, even for a near black brand', function (string $color): void {
    $p = Branding::palette($color);
    expect(Branding::contrast($p['dark_accent'], $p['dark_surface']))->toBeGreaterThanOrEqual(4.5)
        ->and(Branding::css($color))->toContain("--bs-link-color: {$p['dark_accent']}")
        ->toContain("--pal-accent-light: {$p['dark_accent']}");
})->with(['#0c0b0b', '#e85d04', '#2672e3', '#0e5a7a', '#ffff00']);

test('the staff sign-in button and brand panel take the brand color with readable text, and dark admin accents the checked accent', function (string $color): void {
    $p = Branding::palette($color);
    $admin = (string) file_get_contents(PATH_ROOT . '/themes/admin_default/assets/clientfence/clientfence-admin.css');

    expect(Branding::contrast($p['text'], $p['brand']))->toBeGreaterThanOrEqual(4.5)
        ->and(Branding::css($color))->toContain("--pal-brand-fg: {$p['text']}")->toContain("--pal-brand-hover: {$p['hover']}")
        ->and($admin)->toContain('.bf-auth-card .form-footer .btn { width: 100%; min-height: 46px; border-radius: 10px; background: var(--pal-brand, var(--bf-brand)); border-color: var(--pal-brand, var(--bf-brand)); color: var(--pal-brand-fg, #fff);')
        ->toContain('.bf-auth-brand.is-brand .bf-auth-list .icon { color: var(--pal-brand-fg, #fff); }')
        ->toContain('--bf-teal: var(--pal-accent-light, hsl(172.5 66% 50.4%));');
})->with(['#0c0b0b', '#4f46e5', '#ffff00']);

test('a stylesheet an earlier version wrote for a custom color is written again for this version', function (): void {
    $old = Branding::DIR . '/brand-000000000000.css';
    @mkdir(PATH_ROOT . '/' . Branding::DIR, 0o755, true);
    file_put_contents(PATH_ROOT . '/' . $old, ':root { --pal-brand: #7c2d12; }');
    $params = [Branding::COLOR => '#7c2d12', Branding::LOGIN_STYLE => 'dark', Branding::CSS => $old];
    $di = new Pimple\Container();
    $system = Mockery::mock();
    $system->shouldReceive('getParamValue')->andReturnUsing(fn (string $param): string => $params[$param]);
    $system->shouldReceive('setParamValue')->once()->with(Branding::CSS, Mockery::capture($saved));
    $di['mod_service'] = $di->protect(fn () => $system);
    Branding::forget();

    try {
        $url = Branding::get($di)['css_url'];
        expect($saved)->not->toBe($old)
            ->and($url)->toEndWith($saved)
            ->and(file_get_contents(PATH_ROOT . '/' . $saved))->toBe(Branding::css('#7c2d12'))
            ->and(is_file(PATH_ROOT . '/' . $old))->toBeFalse();
    } finally {
        Branding::forget();
        @unlink(PATH_ROOT . '/' . $old);
        if (isset($saved)) {
            @unlink(PATH_ROOT . '/' . $saved);
        }
    }
});

test('uploaded images are scaled down and saved as PNG', function (): void {
    $png = Branding::toPng(brandingTestImage(2400, 400), 1200, 400, false);
    $info = getimagesizefromstring($png);
    expect($info[2])->toBe(IMAGETYPE_PNG)
        ->and([$info[0], $info[1]])->toBe([1200, 200]);

    // Small images are never enlarged; a JPEG becomes a PNG too.
    $info = getimagesizefromstring(Branding::toPng(brandingTestImage(300, 100, 'jpeg'), 1200, 400, false));
    expect([$info[0], $info[1], $info[2]])->toBe([300, 100, IMAGETYPE_PNG]);

    // The icon is centered on a square canvas.
    $info = getimagesizefromstring(Branding::toPng(brandingTestImage(300, 100), 512, 512, true));
    expect([$info[0], $info[1]])->toBe([300, 300]);
});

test('files that are not images, or too small or too large, are refused', function (): void {
    expect(fn () => Branding::toPng('<?php echo 1;', 1200, 400, false))->toThrow(InformationException::class)
        ->and(fn () => Branding::toPng('<svg xmlns="http://www.w3.org/2000/svg"/>', 1200, 400, false))->toThrow(InformationException::class)
        ->and(fn () => Branding::toPng(brandingTestImage(10, 10), 1200, 400, false))->toThrow(InformationException::class)
        ->and(fn () => Branding::toPng(brandingTestImage(4100, 20), 1200, 400, false))->toThrow(InformationException::class);
});

test('an unknown image kind or a missing file is refused before anything is written', function (): void {
    $di = new Pimple\Container();

    expect(fn () => Branding::saveAsset($di, 'background', null))->toThrow(InformationException::class)
        ->and(fn () => Branding::saveAsset($di, 'logo', null))->toThrow(InformationException::class);
});

function brandingTestUpload(string $content): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'brand-');
    file_put_contents($path, $content);

    return new UploadedFile($path, 'image.png', 'image/png', null, true);
}

test('Branding saves SVG by content, strips unsafe elements, attributes and references, and sizes a viewBox-only logo', function (string $kind, string $param): void {
    ob_start();
    imagepng(imagecreatetruecolor(16, 16));
    $png = base64_encode((string) ob_get_clean());
    // An SVG hidden in a "PNG": the PDF renderer would draw it and follow its local file reference.
    $hidden = base64_encode('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><image xlink:href="public/branding/logo.png"/></svg><!--/a.svg');
    $file = brandingTestUpload(<<<SVG
        <?xml version="1.0"?>
        <!-- Exported logo -->
        <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 100 40">
            <script>alert(1)</script>
            <rect width="100" height="40" onload="alert(1)"/>
            <a href="javascript:alert(1)"><circle cx="20" cy="20" r="10"/></a>
            <use href="https://example.com/logo.svg#shape"/>
            <image xlink:href="https://example.com/image.png" width="20" height="20"/>
            <style>@import url(https://example.com/x.css); .a { fill: url(https://example.com/f.svg#g) }</style>
            <image href="data:image/png;base64,{$png}" width="20" height="20"/>
            <image href="data:image/png;base64,{$hidden}" width="20" height="20"/>
        </svg>
        SVG);
    $di = new Pimple\Container();
    $system = Mockery::mock();
    $system->shouldReceive('getParamValue')->once()->with($param, '')->andReturn('');
    $system->shouldReceive('setParamValue')->once()->with($param, Mockery::capture($saved));
    $di['mod_service'] = $di->protect(fn () => $system);
    $di['cache'] = Mockery::mock()->expects('clear')->getMock();

    try {
        $url = Branding::saveAsset($di, $kind, $file);
        expect($saved)->toMatch('/\Apublic\/uploads\/brand\/' . str_replace('_', '-', $kind) . '-[a-f0-9]{16}\.svg\z/')
            ->and($url)->toBe(SYSTEM_URL . $saved);
        expect(file_get_contents(PATH_ROOT . '/' . $saved))
            ->toContain('<rect')
            ->toContain('width="100" height="40"')
            ->toContain('href="data:image/png;base64,iVBOR')
            ->not->toContain($hidden)
            // svg-sanitize 1.1 removes a remote url() in a sheet itself; the rule stays, with no remote reference.
            ->toMatch('/\.a \{ fill:\s*(none)?\s*\}/')
            ->not->toMatch('~<script|onload=|javascript:|https://example\.com/~');
    } finally {
        unlink($file->getPathname());
        if (isset($saved)) {
            unlink(PATH_ROOT . '/' . $saved);
        }
    }
})->with([
    'light logo' => ['logo', 'company_logo'],
    'dark logo' => ['logo_dark', 'company_logo_dark'],
]);

test('Branding refuses files without usable SVG artwork', function (string $content): void {
    $file = brandingTestUpload($content);
    try {
        expect(fn () => Branding::saveAsset(new Pimple\Container(), 'logo', $file))->toThrow(InformationException::class);
    } finally {
        unlink($file->getPathname());
    }
})->with([
    'plain text' => ['this is not an image'],
    'other XML root' => ['<g xmlns="http://www.w3.org/2000/svg"><rect width="20" height="20"/></g>'],
    'malformed SVG' => ['<svg xmlns="http://www.w3.org/2000/svg">'],
    'empty after sanitising' => ['<svg xmlns="http://www.w3.org/2000/svg"><g><script>alert(1)</script></g></svg>'],
]);

test('Branding refuses SVG for the email logo and square icon', function (string $kind): void {
    $file = brandingTestUpload('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><rect width="20" height="20"/></svg>');
    try {
        expect(fn () => Branding::saveAsset(new Pimple\Container(), $kind, $file))->toThrow(InformationException::class);
    } finally {
        unlink($file->getPathname());
    }
})->with(['logo_email', 'icon']);

test('Branding restore saves the shipped default and deletes only an earlier upload of that kind', function (string $kind, string $param, string $default, string $extension, bool $managed): void {
    $directory = PATH_ROOT . '/' . Branding::DIR;
    if (!is_dir($directory)) {
        mkdir($directory, 0o755, true);
    }
    $prefix = str_replace('_', '-', $kind) . ($managed ? '' : '-other');
    $previous = Branding::DIR . '/' . $prefix . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
    file_put_contents(PATH_ROOT . '/' . $previous, 'previous image');
    $di = new Pimple\Container();
    $system = Mockery::mock();
    $system->shouldReceive('getParamValue')->once()->with($param, '')->andReturn($previous);
    $system->shouldReceive('setParamValue')->once()->with($param, $default);
    $di['mod_service'] = $di->protect(fn () => $system);
    $di['cache'] = Mockery::mock()->expects('clear')->getMock();

    try {
        $url = Branding::restoreAsset($di, $kind);
        expect($url)->toBe($default === '' ? null : SYSTEM_URL . $default)
            ->and(is_file(PATH_ROOT . '/' . $previous))->toBe(!$managed);
    } finally {
        if (is_file(PATH_ROOT . '/' . $previous)) {
            unlink(PATH_ROOT . '/' . $previous);
        }
    }
})->with([
    'light logo SVG' => ['logo', 'company_logo', 'public/branding/logo.png', 'svg', true],
    'dark logo PNG' => ['logo_dark', 'company_logo_dark', 'public/branding/logo-dark.png', 'png', true],
    'email logo' => ['logo_email', 'company_logo_email', '', 'png', true],
    'square icon' => ['icon', 'company_favicon', 'public/branding/favicon.ico', 'png', true],
    'similar filename' => ['logo', 'company_logo', 'public/branding/logo.png', 'png', false],
]);

test('Branding restore refuses an unknown image kind', function (): void {
    expect(fn () => Branding::restoreAsset(new Pimple\Container(), 'background'))->toThrow(InformationException::class, 'Unknown image.');
});

test('Branding restore API requires a Super Administrator', function (): void {
    $di = new Pimple\Container(['loggedin_admin' => (object) ['id' => 2]]);
    $staff = Mockery::mock();
    $staff->shouldReceive('isSuperAdministrator')->once()->with(2)->andReturnFalse();
    $di['mod_service'] = $di->protect(fn (string $name) => ['staff' => $staff][$name]);
    $api = new Admin();
    $api->setDi($di);

    expect(fn () => $api->setup_brand_asset_restore(['kind' => 'logo']))->toThrow(function (InformationException $exception): void {
        expect($exception->getCode())->toBe(403);
    });
});

test('a color or sign-in style that is not offered is refused', function (): void {
    $di = new Pimple\Container();

    expect(fn () => Branding::save($di, 'blue', 'dark'))->toThrow(InformationException::class)
        ->and(fn () => Branding::save($di, '#2672e3', 'neon'))->toThrow(InformationException::class);
});

test('emails take the theme color by default and a custom one, with readable text and links (GitHub #10)', function (?string $color, array $expected): void {
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllKeyValue')->once()->with('SELECT param, value FROM setting')->andReturn($color === null ? [] : [Branding::COLOR => $color]);
    $di = new Pimple\Container(['dbal' => $connection, 'request_cache' => new ArrayObject()]);
    $system = new ClientFence\Mod\System\Service();
    $system->setDi($di);
    $di['mod_service'] = $di->protect(fn (): object => $system);
    Branding::forget();

    expect(Branding::email($di))->toBe($expected);
})->with([
    'no color set' => [null, ['color' => '#0e5a7a', 'text' => '#ffffff', 'link' => '#0e5a7a']],
    'the default color' => ['#0e5a7a', ['color' => '#0e5a7a', 'text' => '#ffffff', 'link' => '#0e5a7a']],
    'the default before 1.0.56, saved without a stylesheet' => ['#2672e3', ['color' => '#0e5a7a', 'text' => '#ffffff', 'link' => '#0e5a7a']],
    'a dark color' => ['#7c2d12', ['color' => '#7c2d12', 'text' => '#ffffff', 'link' => '#7c2d12']],
    'a light color' => ['#facc15', ['color' => '#facc15', 'text' => '#111827', 'link' => Branding::mix('#facc15', '#000000', 0.45)]],
]);
