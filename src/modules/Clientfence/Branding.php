<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence;

use ClientFence\InformationException;
use enshrined\svgSanitize\Sanitizer;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * ClientFence branding: uploaded logos and icon, a brand color and the sign-in page style (the
 * setup wizard's branding step, Setup.php).
 *
 * - Uploads are saved under public/uploads/brand with random names. Raster images are re-encoded
 *   as PNG, and SVG logos are sanitised.
 * - A brand color other than the default writes a small stylesheet (public/uploads/brand/brand-*.css)
 *   that both themes load: it sets the client theme's --pal-* variables, Bootstrap's primary
 *   colors and the admin's accent. The default color writes nothing, so the themes stay as built.
 * - The sign-in page style (dark, brand or light) is a class on the client theme's sign-in panel.
 */
final class Branding
{
    public const string COLOR = 'clientfence_brand_color';
    public const string LOGIN_STYLE = 'clientfence_login_style';
    public const string CSS = 'clientfence_brand_css';
    /** The client theme's own brand color (palisade.scss $brand): no stylesheet is written for it. */
    public const string DEFAULT_COLOR = '#0e5a7a';
    public const array LOGIN_STYLES = ['dark', 'brand', 'light'];
    public const string DIR = 'public/uploads/brand';

    /** Upload kinds and their defaults from install/sql/content.sql. */
    public const array ASSETS = [
        'logo' => ['param' => 'company_logo', 'default' => 'public/branding/logo.png', 'width' => 1200, 'height' => 400, 'svg' => true],
        'logo_dark' => ['param' => 'company_logo_dark', 'default' => 'public/branding/logo-dark.png', 'width' => 1200, 'height' => 400, 'svg' => true],
        'logo_email' => ['param' => 'company_logo_email', 'default' => '', 'width' => 1200, 'height' => 400, 'svg' => false],
        'icon' => ['param' => 'company_favicon', 'default' => 'public/branding/favicon.ico', 'width' => 512, 'height' => 512, 'svg' => false],
    ];
    public const int MAX_BYTES = 2 * 1024 * 1024;

    /** @var array<string, array{color: string, custom: bool, login_style: string, css_url: ?string}> */
    private static array $cache = [];

    /**
     * The brand for the templates: the color, whether it is a custom one, the sign-in style and the
     * stylesheet to load (null with the default color).
     *
     * @return array{color: string, custom: bool, login_style: string, css_url: ?string}
     */
    public static function get(\Pimple\Container $di): array
    {
        // Per site too: the stylesheet's address is on the site of the page or email (ClientFence\Site::within()).
        $key = spl_object_id($di) . \ClientFence\Site::current($di)->url;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        try {
            // ClientFence core patch: company details already load these settings into the request cache.
            $system = $di['mod_service']('system');
            $rows = [
                self::COLOR => $system->getParamValue(self::COLOR),
                self::LOGIN_STYLE => $system->getParamValue(self::LOGIN_STYLE),
                self::CSS => $system->getParamValue(self::CSS),
            ];
        } catch (\Throwable) {
            $rows = [];
        }
        $color = self::validColor((string) ($rows[self::COLOR] ?? '')) ?? self::DEFAULT_COLOR;
        $style = (string) ($rows[self::LOGIN_STYLE] ?? '');
        $css = (string) ($rows[self::CSS] ?? '');
        $cssOk = $css !== '' && preg_match('#\A' . preg_quote(self::DIR, '#') . '/brand-[a-f0-9]{12}\.css\z#', $css) === 1;
        // The default before 1.0.56, saved without a stylesheet: those sites show the theme's own color.
        if ($color === '#2672e3' && !$cssOk) {
            $color = self::DEFAULT_COLOR;
        }
        if ($cssOk && $color !== self::DEFAULT_COLOR) {
            $css = self::current($di, $color, $css);
        }

        return self::$cache[$key] = [
            'color' => $color,
            'custom' => $color !== self::DEFAULT_COLOR,
            'login_style' => in_array($style, self::LOGIN_STYLES, true) ? $style : 'dark',
            'css_url' => $cssOk ? \ClientFence\Site::current($di)->url . $css : null,
        ];
    }

    /**
     * The stylesheet for the color as this version writes it: one saved by an earlier version is
     * written again, so an update reaches custom colors without saving them again. The saved one
     * stays when the folder cannot be written.
     */
    private static function current(\Pimple\Container $di, string $color, string $saved): string
    {
        $css = self::css($color);
        $name = self::DIR . '/brand-' . substr(hash('sha256', $css), 0, 12) . '.css';
        if ($name === $saved) {
            return $saved;
        }
        try {
            self::ensureDir();
            if (file_put_contents(PATH_ROOT . '/' . $name, $css) === false) {
                return $saved;
            }
            $di['mod_service']('system')->setParamValue(self::CSS, $name);
        } catch (\Throwable) {
            return $saved;
        }
        @unlink(PATH_ROOT . '/' . $saved);

        return $name;
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    /** A #rrggbb color (lowercase), or null. Accepts #rgb, and the hex digits without "#". */
    public static function validColor(string $color): ?string
    {
        $color = '#' . ltrim(strtolower(trim($color)), '#');
        if (preg_match('/\A#([0-9a-f])([0-9a-f])([0-9a-f])\z/', $color, $m) === 1) {
            $color = '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }

        return preg_match('/\A#[0-9a-f]{6}\z/', $color) === 1 ? $color : null;
    }

    /**
     * Saves the brand color and the sign-in style, and writes (or removes) the stylesheet.
     */
    public static function save(\Pimple\Container $di, string $color, string $loginStyle): array
    {
        $valid = self::validColor($color);
        if ($valid === null) {
            throw new InformationException('Choose a color such as #2672e3.');
        }
        if (!in_array($loginStyle, self::LOGIN_STYLES, true)) {
            throw new InformationException('Choose a sign-in page style.');
        }
        $system = $di['mod_service']('system');
        $system->setParamValue(self::COLOR, $valid);
        $system->setParamValue(self::LOGIN_STYLE, $loginStyle);

        $dir = self::dir();
        foreach (glob($dir . '/brand-*.css') ?: [] as $old) {
            @unlink($old);
        }
        if ($valid === self::DEFAULT_COLOR) {
            $system->setParamValue(self::CSS, '');
        } else {
            $css = self::css($valid);
            $name = 'brand-' . substr(hash('sha256', $css), 0, 12) . '.css';
            self::ensureDir();
            if (file_put_contents($dir . '/' . $name, $css) === false) {
                throw new InformationException('The brand stylesheet could not be written: check that :dir is writable.', [':dir' => self::DIR]);
            }
            $system->setParamValue(self::CSS, self::DIR . '/' . $name);
        }
        self::forget();
        $di['cache']->clear();

        return self::get($di);
    }

    // ----- colors ---------------------------------------------------------------------------

    /** @return array{int, int, int} */
    public static function rgb(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }

    /** Mixes $hex with $with (share 0..1 of $with). */
    public static function mix(string $hex, string $with, float $share): string
    {
        $a = self::rgb($hex);
        $b = self::rgb($with);
        $out = '#';
        for ($i = 0; $i < 3; ++$i) {
            $out .= sprintf('%02x', (int) round($a[$i] + ($b[$i] - $a[$i]) * $share));
        }

        return $out;
    }

    /** Text color that reads on the brand color: white, or near black on light colors. */
    public static function textOn(string $hex): string
    {
        // White text needs a contrast of at least 4.5:1, i.e. luminance up to about 0.18.
        return self::luminance($hex) > 0.18 ? '#111827' : '#ffffff';
    }

    /** The WCAG contrast ratio of two colors (1 to 21). */
    public static function contrast(string $a, string $b): float
    {
        $l = [self::luminance($a), self::luminance($b)];

        return (max($l) + 0.05) / (min($l) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $lin = array_map(static function (int $c): float {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
    }

    /**
     * Hue (0..360), saturation and lightness (0..1) of a color.
     *
     * @return array{float, float, float}
     */
    public static function hsl(string $hex): array
    {
        [$r, $g, $b] = array_map(static fn (int $c): float => $c / 255, self::rgb($hex));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $d = $max - $min;
        if ($d <= 0.0) {
            return [0.0, 0.0, $max];
        }
        $hue = match ($max) {
            $r => fmod(($g - $b) / $d + 6, 6),
            $g => ($b - $r) / $d + 2,
            default => ($r - $g) / $d + 4,
        } * 60;

        return [$hue, $d / (1 - abs($max + $min - 1)), ($max + $min) / 2];
    }

    /** The brand's hue at a given saturation (at most the brand's own) and lightness, both 0..1, as the themes' tint() makes it. */
    public static function shade(string $hex, float $saturation, float $lightness): string
    {
        [$hue, $sat] = self::hsl($hex);
        $s = min($sat, $saturation);
        $c = (1 - abs(2 * $lightness - 1)) * $s;
        $x = $c * (1 - abs(fmod($hue / 60, 2) - 1));
        $m = $lightness - $c / 2;
        [$r, $g, $b] = match (intdiv((int) $hue, 60) % 6) {
            0 => [$c, $x, 0],
            1 => [$x, $c, 0],
            2 => [0, $c, $x],
            3 => [0, $x, $c],
            4 => [$x, 0, $c],
            default => [$c, 0, $x],
        };

        return sprintf('#%02x%02x%02x', (int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255));
    }

    /**
     * The colors of the email templates: the brand color with its text and link colors (GitHub #10).
     *
     * @return array{color: string, text: string, link: string}
     */
    public static function email(\Pimple\Container $di): array
    {
        $brand = self::get($di);
        if (!$brand['custom']) {
            return ['color' => self::DEFAULT_COLOR, 'text' => '#ffffff', 'link' => self::DEFAULT_COLOR];
        }
        $text = self::textOn($brand['color']);

        // A light brand color cannot be read as link text on white: its deep shade is used instead.
        return ['color' => $brand['color'], 'text' => $text, 'link' => $text === '#ffffff' ? $brand['color'] : self::palette($brand['color'])['deep']];
    }

    /**
     * The shades made from one brand color.
     *
     * @return array<string, string>
     */
    public static function palette(string $hex): array
    {
        $p = [
            'brand' => $hex,
            'deep' => self::mix($hex, '#000000', 0.45),
            'accent' => self::mix($hex, '#ffffff', 0.3),
            'hover' => self::mix($hex, '#000000', 0.15),
            'active' => self::mix($hex, '#000000', 0.22),
            'text' => self::textOn($hex),
            'subtle' => self::mix($hex, '#ffffff', 0.85),
            'border_subtle' => self::mix($hex, '#ffffff', 0.6),
            'dark_subtle' => self::mix($hex, '#000000', 0.8),
            'dark_border' => self::mix($hex, '#000000', 0.6),
        ];
        // The themes' dark cards (#0c2738, tinted with the brand's hue) and the accent as text on them: lightened
        // until it reads (4.5:1), as a dark brand's accent does not.
        $p['dark_surface'] = self::shade($hex, 0.647, 0.1333);
        $dark = $p['accent'];
        for ($share = 0.05; self::contrast($dark, $p['dark_surface']) < 4.5 && $share <= 1.0; $share += 0.05) {
            $dark = self::mix($p['accent'], '#ffffff', $share);
        }
        $p['dark_accent'] = $dark;
        $p['dark_link_hover'] = self::mix($dark, '#ffffff', 0.2);

        return $p;
    }

    /** The stylesheet for a brand color (both themes). */
    public static function css(string $hex): string
    {
        $p = self::palette($hex);
        $rgb = static fn (string $c): string => implode(', ', self::rgb($c));
        $r = $rgb($p['brand']);
        $deepRgb = $rgb($p['deep']);
        $accentRgb = $rgb($p['accent']);
        $hoverRgb = $rgb($p['hover']);
        $darkHoverRgb = $rgb($p['dark_link_hover']);
        $darkAccentRgb = $rgb($p['dark_accent']);
        [$hue, $sat] = self::hsl($hex);
        $hue = round($hue, 1);
        $sat = round($sat * 100, 1);

        return <<<CSS
            /* ClientFence brand color (Clientfence/Branding.php): written when the color is saved. */
            :root, [data-bs-theme="light"] {
              --pal-brand: {$p['brand']};
              --pal-brand-rgb: {$r};
              --pal-brand-deep: {$p['deep']};
              --pal-brand-deep-rgb: {$deepRgb};
              --pal-accent: {$p['accent']};
              --pal-accent-rgb: {$accentRgb};
              /* Text on the brand color, and its hover shade, in both modes (the staff sign-in button and panel). */
              --pal-brand-fg: {$p['text']};
              --pal-brand-hover: {$p['hover']};
              --bs-primary: {$p['brand']};
              --bs-primary-rgb: {$r};
              --bs-primary-text-emphasis: {$p['deep']};
              --bs-primary-bg-subtle: {$p['subtle']};
              --bs-primary-border-subtle: {$p['border_subtle']};
              --bs-link-color: {$p['brand']};
              --bs-link-color-rgb: {$r};
              --bs-link-hover-color: {$p['hover']};
              --bs-link-hover-color-rgb: {$hoverRgb};
              --bs-focus-ring-color: rgba({$r}, .25);
              --bf-brand: {$p['brand']};
              --bf-brand-hover: {$p['hover']};
              --tblr-primary: {$p['brand']};
              --tblr-primary-rgb: {$r};
              --tblr-primary-fg: {$p['text']};
              /* The themes' navy, slate and teal shades take the brand's hue, at most its saturation (tint() in palisade.scss). */
              --pal-hue: {$hue};
              --pal-sat: {$sat}%;
              /* The accent as text on dark panels and in dark mode. */
              --pal-accent-light: {$p['dark_accent']};
            }
            [data-bs-theme="dark"] {
              --bs-primary-text-emphasis: {$p['dark_accent']};
              --bs-primary-bg-subtle: {$p['dark_subtle']};
              --bs-primary-border-subtle: {$p['dark_border']};
              --bs-link-color: {$p['dark_accent']};
              --bs-link-color-rgb: {$darkAccentRgb};
              --bs-link-hover-color: {$p['dark_link_hover']};
              --bs-link-hover-color-rgb: {$darkHoverRgb};
              --bf-brand: {$p['dark_accent']};
              --bf-brand-hover: {$p['dark_link_hover']};
            }
            .btn-primary {
              --bs-btn-color: {$p['text']};
              --bs-btn-bg: {$p['brand']};
              --bs-btn-border-color: {$p['brand']};
              --bs-btn-hover-color: {$p['text']};
              --bs-btn-hover-bg: {$p['hover']};
              --bs-btn-hover-border-color: {$p['hover']};
              --bs-btn-focus-shadow-rgb: {$r};
              --bs-btn-active-color: {$p['text']};
              --bs-btn-active-bg: {$p['active']};
              --bs-btn-active-border-color: {$p['active']};
              --bs-btn-disabled-color: {$p['text']};
              --bs-btn-disabled-bg: {$p['brand']};
              --bs-btn-disabled-border-color: {$p['brand']};
            }
            .btn-outline-primary {
              --bs-btn-color: {$p['brand']};
              --bs-btn-border-color: {$p['brand']};
              --bs-btn-hover-color: {$p['text']};
              --bs-btn-hover-bg: {$p['brand']};
              --bs-btn-hover-border-color: {$p['brand']};
              --bs-btn-focus-shadow-rgb: {$r};
              --bs-btn-active-color: {$p['text']};
              --bs-btn-active-bg: {$p['brand']};
              --bs-btn-active-border-color: {$p['brand']};
              --bs-btn-disabled-color: {$p['brand']};
              --bs-btn-disabled-border-color: {$p['brand']};
            }
            [data-bs-theme="dark"] .btn-outline-primary {
              --bs-btn-color: {$p['dark_accent']};
              --bs-btn-border-color: {$p['dark_accent']};
              --bs-btn-disabled-color: {$p['dark_accent']};
              --bs-btn-disabled-border-color: {$p['dark_accent']};
            }
            .form-check-input:checked { background-color: {$p['brand']}; border-color: {$p['brand']}; }
            .form-check-input:focus, .form-control:focus, .form-select:focus { border-color: {$p['accent']}; box-shadow: 0 0 0 .25rem rgba({$r}, .25); }
            .nav-pills { --bs-nav-pills-link-active-bg: {$p['brand']}; --bs-nav-pills-link-active-color: {$p['text']}; }
            .pagination { --bs-pagination-active-bg: {$p['brand']}; --bs-pagination-active-border-color: {$p['brand']}; --bs-pagination-active-color: {$p['text']}; }
            .dropdown-menu { --bs-dropdown-link-active-bg: {$p['brand']}; --bs-dropdown-link-active-color: {$p['text']}; }
            .progress, .progress-stacked { --bs-progress-bar-bg: {$p['brand']}; }
            .list-group { --bs-list-group-active-bg: {$p['brand']}; --bs-list-group-active-border-color: {$p['brand']}; --bs-list-group-active-color: {$p['text']}; }

            CSS;
    }

    // ----- uploads --------------------------------------------------------------------------

    /** Saves a sanitised SVG or re-encoded PNG and returns its URL. */
    public static function saveAsset(\Pimple\Container $di, string $kind, ?UploadedFile $file): string
    {
        if (!isset(self::ASSETS[$kind])) {
            throw new InformationException('Unknown image.');
        }
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new InformationException('Choose an image to upload.');
        }
        if ($file->getSize() > self::MAX_BYTES) {
            throw new InformationException('The image is larger than 2 MB.');
        }
        $data = (string) file_get_contents($file->getPathname());
        $asset = self::ASSETS[$kind];
        // An SVG is known by its content (markup), never by the file name or type the browser sends.
        if ($asset['svg'] && str_starts_with(ltrim($data, "\xEF\xBB\xBF \t\r\n"), '<')) {
            $data = self::sanitizeSvg($data);
            $extension = 'svg';
        } else {
            $data = self::toPng($data, $asset['width'], $asset['height'], $kind === 'icon');
            $extension = 'png';
        }

        self::ensureDir();
        $path = self::DIR . '/' . str_replace('_', '-', $kind) . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
        if (file_put_contents(PATH_ROOT . '/' . $path, $data) === false) {
            throw new InformationException('The image could not be saved: check that :dir is writable.', [':dir' => self::DIR]);
        }
        self::setAsset($di, $kind, $path);

        return \ClientFence\Site::current($di)->url . $path;
    }

    public static function restoreAsset(\Pimple\Container $di, string $kind): ?string
    {
        if (!isset(self::ASSETS[$kind])) {
            throw new InformationException('Unknown image.');
        }
        $path = self::ASSETS[$kind]['default'];
        self::setAsset($di, $kind, $path);

        return $path === '' ? null : \ClientFence\Site::current($di)->url . $path;
    }

    private static function setAsset(\Pimple\Container $di, string $kind, string $path): void
    {
        $param = self::ASSETS[$kind]['param'];
        $system = $di['mod_service']('system');
        $previous = (string) $system->getParamValue($param, '');
        $system->setParamValue($param, $path);
        // Only an earlier upload of this kind is removed, never the shipped default logo.
        $prefix = self::DIR . '/' . str_replace('_', '-', $kind) . '-';
        if (preg_match('#\A' . preg_quote($prefix, '#') . '[a-f0-9]{16}\.(?:png|svg)\z#', $previous) === 1) {
            @unlink(PATH_ROOT . '/' . $previous);
        }
        $di['cache']->clear();
    }

    private static function sanitizeSvg(string $data): string
    {
        $sanitizer = new Sanitizer();
        $sanitizer->removeRemoteReferences(true);
        try {
            $clean = $sanitizer->sanitize($data);
        } catch (\LogicException) {
            // The sanitiser refuses a document without exactly one svg element.
            $clean = false;
        }
        $document = new \DOMDocument();
        if (!$clean || !$document->loadXML($clean, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new InformationException('Upload a valid SVG with artwork.');
        }
        $root = $document->documentElement;
        if ($root->tagName !== 'svg' || $root->namespaceURI !== 'http://www.w3.org/2000/svg') {
            throw new InformationException('Upload a valid SVG with artwork.');
        }

        // The invoice PDF sizes an SVG by its width and height only, so a viewBox-only logo gets them from its viewBox.
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
        if (count($box) === 4 && is_numeric($box[2]) && is_numeric($box[3]) && !$root->hasAttribute('width') && !$root->hasAttribute('height')) {
            $root->setAttribute('width', $box[2]);
            $root->setAttribute('height', $box[3]);
        }

        $xpath = new \DOMXPath($document);
        // Only references inside the file stay: invoice rendering and a browser opening the file follow the others.
        /** @var \DOMAttr $href */
        foreach ($xpath->query('//@*[local-name() = "href"]') as $href) {
            if (str_starts_with($href->value, '#')) {
                continue;
            }
            // An embedded image stays only as re-encoded pixels: the PDF renderer would follow an SVG hidden in it.
            if (preg_match('#\Adata:image/(?:png|jpe?g|gif|webp);base64,#i', $href->value, $prefix) === 1) {
                try {
                    $png = self::toPng((string) base64_decode(substr($href->value, strlen($prefix[0])), true), 4000, 4000, false);
                    $href->value = 'data:image/png;base64,' . base64_encode($png);

                    continue;
                } catch (InformationException) {
                }
            }
            $href->ownerElement->removeAttributeNode($href);
        }
        foreach ($xpath->query('//*[local-name() = "style"]') as $style) {
            // A CSS escape can spell @import or url( in other characters, so such a sheet is dropped whole.
            if (str_contains($style->textContent, '\\')) {
                $style->parentNode->removeChild($style);
            } else {
                $style->textContent = (string) preg_replace(['/@import\b[^;]*;?/i', '/url\(\s*(?![\'"]?\s*#)[^)]*\)/i'], ['', 'none'], $style->textContent);
            }
        }
        $xpath->registerNamespace('svg', 'http://www.w3.org/2000/svg');
        if (!$xpath->evaluate(<<<'XPATH'
            boolean(//svg:path | //svg:rect | //svg:circle | //svg:ellipse | //svg:line | //svg:polyline |
                    //svg:polygon | //svg:text | //svg:image[@*[local-name() = "href"]] | //svg:use[@*[local-name() = "href"]])
            XPATH)) {
            throw new InformationException('Upload a valid SVG with artwork.');
        }
        $clean = $document->saveXML($root);
        // Re-encoded embedded images can make the file larger than the upload.
        if (strlen($clean) > self::MAX_BYTES) {
            throw new InformationException('The image is larger than 2 MB.');
        }

        return $clean;
    }

    /**
     * Decodes an image and re-encodes it as PNG, scaled to fit width × height (never enlarged);
     * a square icon is centered on a transparent square canvas.
     */
    public static function toPng(string $data, int $maxWidth, int $maxHeight, bool $square): string
    {
        $info = @getimagesizefromstring($data);
        $types = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP];
        if ($info === false || !in_array($info[2], $types, true)) {
            throw new InformationException('Upload a PNG, JPEG, GIF or WebP image.');
        }
        [$width, $height] = $info;
        if ($width < 16 || $height < 16 || $width > 4000 || $height > 4000) {
            throw new InformationException('The image must be between 16 and 4000 pixels wide and high.');
        }
        $source = @imagecreatefromstring($data);
        if ($source === false) {
            throw new InformationException('This server cannot read that image type: upload a PNG or JPEG.');
        }
        $scale = min(1, $maxWidth / $width, $maxHeight / $height);
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $canvasW = $square ? max($w, $h) : $w;
        $canvasH = $square ? max($w, $h) : $h;
        $out = imagecreatetruecolor($canvasW, $canvasH);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagealphablending($out, true);
        imagecopyresampled($out, $source, intdiv($canvasW - $w, 2), intdiv($canvasH - $h, 2), 0, 0, $w, $h, $width, $height);
        imagealphablending($out, false);
        ob_start();
        imagepng($out, null, 9);

        return (string) ob_get_clean();
    }

    private static function dir(): string
    {
        return PATH_ROOT . '/' . self::DIR;
    }

    /** The upload folder, with a guard that serves its files as plain files only. */
    private static function ensureDir(): void
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0o755, true) && !is_dir($dir)) {
            throw new InformationException('The folder :dir could not be created: check that the site can write to public/.', [':dir' => self::DIR]);
        }
        $guard = $dir . '/.htaccess';
        if (!is_file($guard)) {
            @file_put_contents($guard, "# ClientFence: brand images and the brand stylesheet only (Clientfence/Branding.php).\n"
                . "Options -ExecCGI -Indexes\n"
                . "RemoveHandler .php .phtml .phar\n"
                . "<FilesMatch \"\\.(?i:php\\d*|phtml|phar|shtml|cgi|pl|py)$\">\n"
                . "    Require all denied\n"
                . "</FilesMatch>\n");
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
    }
}
