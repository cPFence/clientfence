<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling.
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Twig\Extension;

use Composer\InstalledVersions;
use DiceBear\Avatar;
use DiceBear\Style;
use ClientFence\Environment as AppEnvironment;
use ClientFence\Twig\Enum\AppArea;
use ClientFence\Twig\Markdown\ClientFenceMarkdown;
use Symfony\Component\Filesystem\Path;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Attribute\AsTwigTest;
use Twig\Environment;

class ClientFenceExtension
{
    private array $cacheBusters = [];
    private ?Style $avatarStyle = null;
    private array $avatarDataUris = [];
    private ?ClientFenceMarkdown $ticketMarkdown = null;

    public function __construct(private ?\Pimple\Container $di)
    {
    }

    private function getLoadedAssets(): array
    {
        if (!$this->di->offsetExists('loaded_assets')) {
            $this->di['loaded_assets'] = [];
        }

        return $this->di['loaded_assets'];
    }

    private function markAssetAsLoaded(string $path): void
    {
        $assets = $this->getLoadedAssets();
        $assets[] = $this->normalizeAssetPath($path);
        $this->di['loaded_assets'] = $assets;
    }

    private function isAssetLoaded(string $path): bool
    {
        $normalizedPath = $this->normalizeAssetPath($path);
        $loadedAssets = $this->getLoadedAssets();

        return in_array($normalizedPath, $loadedAssets, true);
    }

    private function normalizeAssetPath(string $path): string
    {
        $path = trim($path);

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            $parsed = parse_url($path);
            $path = $parsed['path'] ?? $path;
        }

        $qPos = strpos($path, '?');
        if ($qPos !== false) {
            $path = substr($path, 0, $qPos);
        }

        return ltrim($path, '/\\');
    }

    private function getCacheBuster(string $path): string
    {
        $normalizedPath = $this->normalizeAssetPath($path);

        if (isset($this->cacheBusters[$normalizedPath])) {
            return $this->cacheBusters[$normalizedPath];
        }

        $filePath = Path::join(PATH_ROOT, $normalizedPath);

        if (is_file($filePath)) {
            $buster = hash_file('xxh32', $filePath);
        } else {
            $buster = hash('xxh32', $normalizedPath);
        }

        $this->cacheBusters[$normalizedPath] = $buster;

        return $buster;
    }

    #[AsTwigFunction('render_widgets', isSafe: ['html'], needsEnvironment: true)]
    public function renderWidgets(Environment $env, string $slot, array $context = []): string
    {
        $widgets = $this->di['mod_service']('Widgets')->getSlotWidgets($slot);

        if (empty($widgets)) {
            return '';
        }

        $output = '';

        foreach ($widgets as $widget) {
            try {
                $templateName = 'widgets/' . $widget['template'] . '.html.twig';
                $output .= $env->render($templateName, $context);
            } catch (\Throwable $e) {
                $output .= $env->render('widgets/mod_widgets_error.html.twig', array_merge($context, [
                    'widget' => [
                        'slot' => $slot,
                        'mod_name' => $widget['module'],
                        'template' => $widget['template'],
                    ],
                    'error' => AppEnvironment::isDevelopment() ? $e->getMessage() : null,
                ]));
            }
        }

        return $output;
    }

    #[AsTwigFunction('svg_sprite', isSafe: ['html'], needsEnvironment: true)]
    public function svgSprite(Environment $env): string
    {
        $globals = $env->getGlobals();
        $themeCode = $globals['current_theme'] ?? ($globals['theme']['code'] ?? null);

        if ($themeCode === null) {
            return '';
        }

        $spritePath = Path::join(PATH_THEMES, $themeCode, 'assets/build/symbol/icons-sprite.svg');

        if (!$this->di['filesystem']->exists($spritePath)) {
            return '';
        }

        return $this->di['filesystem']->readFile($spritePath);
    }

    #[AsTwigFunction('staff_site_limited')]
    public function staffSiteLimited(): bool
    {
        return \ClientFence\Site::staffSites($this->di, 'view') !== null;
    }

    #[AsTwigFunction('has_permission')]
    public function hasPermission(string $module, ?string $permission = null): bool
    {
        if (!$this->di['auth']->isAdminLoggedIn()) {
            return false;
        }

        try {
            return $this->di['mod_service']('Staff')->hasPermission($this->di['loggedin_admin'], $module, $permission);
        } catch (\Throwable) {
            return false;
        }
    }

    /** ClientFence core patch: what a service module declares about its product type (ServiceTypes), or an empty array. */
    #[AsTwigFunction('service_type')]
    public function serviceType(?string $type): array
    {
        return \ClientFence\ServiceTypes::declared($this->di, $type);
    }

    /**
     * ClientFence core patch: whether the client area shows its "Powered by ClientFence" line (partials/powered_by.html.twig).
     * Fires onBeforeClientPoweredBy (no parameters) once per request; a listener hides the line with
     * $event->setReturnValue(false). A failing listener is logged and leaves the line shown.
     */
    #[AsTwigFunction('powered_by_shown')]
    public function poweredByShown(): bool
    {
        return \ClientFence\RequestCache::remember($this->di, 'powered_by_shown', fn (): bool => $this->di['events_manager']->fire(['event' => 'onBeforeClientPoweredBy', 'isolated' => true]) !== false);
    }

    #[AsTwigFunction('antispam_honeypot')]
    public function antispamHoneypot(): array
    {
        if ($this->di['mod_service']('extension')->isExtensionActive('mod', 'antispam')) {
            $config = $this->di['mod_config']('Antispam');

            return [
                'enabled' => $config['honeypot_enabled'] ?? true,
                'field' => $config['honeypot_field'] ?? 'bio',
            ];
        }

        return [
            'enabled' => false,
            'field' => 'bio',
        ];
    }

    /** ClientFence core patch: `locale is rtl`, the one list of right-to-left languages (RtlDateExtension) for every template. */
    #[AsTwigTest('rtl')]
    public function isRtl(?string $locale): bool
    {
        return RtlDateExtension::isRtl((string) $locale);
    }

    /**
     * ClientFence core patch: replaces Twig's json_encode. `< > & ' "` are always written as \u escapes, so a
     * value printed with |raw can never close a script block or an HTML attribute; the JSON stays the same.
     */
    #[AsTwigFilter('json_encode')]
    public function jsonEncode(mixed $value, int $options = 0): string|false
    {
        return json_encode($value, $options | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    #[AsTwigFilter('asset_url', isSafe: ['html'], needsEnvironment: true)]
    public function assetUrl(Environment $env, string $asset): string
    {
        $globals = $env->getGlobals();
        $themeCode = $globals['current_theme'] ?? ($globals['theme']['code'] ?? null);

        // ClientFence core patch: theme assets load from the request's site (ClientFence\Site).
        return \ClientFence\Site::current($this->di)->url . 'themes/' . $themeCode . '/assets/' . $asset;
    }

    #[AsTwigFilter('public_asset_url', isSafe: ['html'])]
    public function publicAssetUrl(?string $asset): string
    {
        if ($asset === null) {
            return '';
        }

        // ClientFence core patch: core assets load from the request's site (ClientFence\Site).
        return \ClientFence\Site::current($this->di)->url . 'public/assets/' . ltrim($asset, '/');
    }

    /**
     * ClientFence core patch (CF-775): days by the calendar, in the store's time zone; full 24 hours counted one day short.
     * Below 0 from the day after: the templates' rule for an overdue invoice, as Invoice\Service::overdueSql().
     */
    #[AsTwigFilter('daysleft')]
    public function daysleft(?string $dateTime): int
    {
        if ($dateTime === null || $dateTime === '') {
            return 0;
        }

        $day = static fn (string $date): int => (int) strtotime(date('Y-m-d', (int) strtotime($date)) . ' UTC');

        return intdiv($day($dateTime) - $day('now'), 86400);
    }

    #[AsTwigFilter('file_size')]
    public function fileSize(?int $size): string
    {
        if ($size === null) {
            return '';
        }

        return \ClientFence\Tools::humanReadableBytes($size);
    }

    /**
     * Preserve Twig IntlExtra's format_currency signature while applying the
     * optional FOSSBilling per-currency display override.
     */
    #[AsTwigFilter('format_currency')]
    public function formatCurrency(mixed $amount, string $currency, array $attrs = [], ?string $locale = null): string
    {
        return $this->di['mod_service']('currency')->formatCurrency($amount, $currency, $attrs, $locale);
    }

    #[AsTwigFilter('hash')]
    public function hash(mixed $value, string $algo = 'xxh128'): string
    {
        if (!in_array($algo, hash_algos(), true)) {
            throw new \InvalidArgumentException(sprintf('Hash algorithm "%s" is not supported.', $algo));
        }

        return hash($algo, (string) $value);
    }

    #[AsTwigFunction('avatar', isSafe: ['html'])]
    public function avatar(?string $email, int $size = 40, string $classes = 'avatar', ?string $fallback = null, string $tag = 'span'): string
    {
        if ($email === null || trim($email) === '') {
            return htmlspecialchars($fallback ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $tag = in_array($tag, ['span', 'div'], true) ? $tag : 'span';
        $size = max(1, $size);
        $dataUri = $this->getAvatarDataUri($this->hash($email), $size);
        $styles = sprintf(
            'width: %1$dpx; height: %1$dpx; background-image: url("%2$s"); background-size: 100%% 100%%; background-position: center; background-repeat: no-repeat;',
            $size,
            $dataUri,
        );

        return sprintf(
            '<%1$s class="%2$s" style="%3$s"></%1$s>',
            $tag,
            htmlspecialchars(trim('db-avatar ' . $classes), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars($styles, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        );
    }

    private function getAvatarDataUri(string $seed, int $size): string
    {
        $size = max(1, $size);
        $cacheKey = $seed . ':' . $size;

        if (isset($this->avatarDataUris[$cacheKey])) {
            return $this->avatarDataUris[$cacheKey];
        }

        // ClientFence core patch: the same seed always draws the same avatar, so it is kept in the
        // app cache: loading the style validates a JSON schema, 10-15 ms on every staff page.
        $dataUri = isset($this->di['cache']) ? $this->di['cache']->get('avatar_' . hash('sha256', $cacheKey), fn (): string => $this->drawAvatar($seed, $size)) : null;

        return $this->avatarDataUris[$cacheKey] = is_string($dataUri) ? $dataUri : $this->drawAvatar($seed, $size);
    }

    private function drawAvatar(string $seed, int $size): string
    {
        if (!$this->avatarStyle instanceof Style) {
            $basePath = InstalledVersions::getInstallPath('dicebear/styles');

            if ($basePath === null) {
                throw new \RuntimeException('The dicebear/styles package is not installed.');
            }

            $definitionPath = Path::join($basePath, 'src/identicon.json');

            if (!$this->di['filesystem']->exists($definitionPath)) {
                throw new \RuntimeException(sprintf('DiceBear style definition "%s" was not found.', $definitionPath));
            }

            $this->avatarStyle = Style::fromJson($this->di['filesystem']->readFile($definitionPath));
        }

        $avatar = new Avatar($this->avatarStyle, [
            'seed' => $seed,
            'size' => $size,
        ]);

        return $avatar->toDataUri();
    }

    #[AsTwigFunction('wysiwyg', isSafe: ['html'])]
    public function wysiwyg(?string $selector, array $options = []): string
    {
        if ($selector === null) {
            return '';
        }

        $options['adapter'] ??= 'ckeditor';

        $selectorJson = json_encode($selector, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $optionsJson = json_encode($options, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return implode("\n", [
            $this->stylesheetTag($this->publicAssetUrl('editor/ckeditor.css')),
            $this->scriptTag($this->publicAssetUrl('editor/ckeditor.js')),
            '<script nonce="' . \ClientFence\Csp::nonce() . '">' . <<<HTML
                    ClientFence.ready(function () {
                        ClientFence.editor.init({$selectorJson}, {$optionsJson});

                        if (document.documentElement.getAttribute('data-bs-theme') === 'dark' || localStorage.getItem('theme') === 'dark') {
                            setTimeout(function () {
                                document.querySelectorAll('.ck-editor__main').forEach(function (element) {
                                    element.style.color = '#1d273b';
                                });
                            }, 1000);
                        }
                    });
                </script>
                HTML,
        ]);
    }

    /** ClientFence: the staff footer script (theme setting) runs under the script policy; staff HTML only. */
    #[AsTwigFilter('with_csp_nonce', isSafe: ['html'])]
    public function withCspNonce(?string $html): string
    {
        return \ClientFence\Csp::withNonce((string) $html);
    }

    #[AsTwigFilter('script_tag', isSafe: ['html'])]
    public function scriptTag(?string $path): string
    {
        if ($path === null) {
            return '';
        }

        if ($this->isAssetLoaded($path)) {
            return '';
        }

        $this->markAssetAsLoaded($path);

        $escapedPath = htmlspecialchars($path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedCacheBuster = htmlspecialchars($this->getCacheBuster($path), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return sprintf('<script nonce="%s" src="%s?%s"></script>', \ClientFence\Csp::nonce(), $escapedPath, $escapedCacheBuster);
    }

    #[AsTwigFilter('stylesheet_tag', isSafe: ['html'])]
    public function stylesheetTag(?string $path, ?string $media = null): string
    {
        if ($path === null) {
            return '';
        }

        if ($this->isAssetLoaded($path)) {
            return '';
        }

        $this->markAssetAsLoaded($path);

        $escapedPath = htmlspecialchars($path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedCacheBuster = htmlspecialchars($this->getCacheBuster($path), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedMedia = htmlspecialchars($media ?? 'screen', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return sprintf('<link rel="stylesheet" type="text/css" href="%s?v=%s" media="%s" />', $escapedPath, $escapedCacheBuster, $escapedMedia);
    }

    #[AsTwigFilter('timeago')]
    public function timeago(?string $dateTime): string
    {
        if ($dateTime === null) {
            return '';
        }

        $timestamp = strtotime($dateTime);
        if ($timestamp === false) {
            return '';
        }

        $timeAgo = time() - $timestamp;
        if ($timeAgo < 0) {
            return '-';
        }
        $tokens = [
            315_705_600 => ['one' => __trans('decade'), 'other' => __trans('decades')],
            31_570_560 => ['one' => __trans('year'), 'other' => __trans('years')],
            2_630_880 => ['one' => __trans('month'), 'other' => __trans('months')],
            604_800 => ['one' => __trans('week'), 'other' => __trans('weeks')],
            86400 => ['one' => __trans('day'), 'other' => __trans('days')],
            3600 => ['one' => __trans('hour'), 'other' => __trans('hours')],
            60 => ['one' => __trans('minute'), 'other' => __trans('minutes')],
            1 => ['one' => __trans('second'), 'other' => __trans('seconds')],
        ];
        foreach ($tokens as $unit => $forms) {
            if ($timeAgo < $unit) {
                continue;
            }
            $numberOfUnits = (int) floor($timeAgo / $unit);
            $text = ($numberOfUnits === 1) ? $forms['one'] : $forms['other'];

            return sprintf('%d %s', $numberOfUnits, $text);
        }

        // ClientFence core patch: a time of this very second reads "0 seconds", so "Last run :time ago" never shows an empty time.
        return sprintf('%d %s', 0, __trans('seconds'));
    }

    #[AsTwigFilter('trans')]
    public function trans(?string $text, ?array $values = null): string
    {
        return __trans($text, $values);
    }

    /** ClientFence: the text in the page language's plural form for $number, which fills :count. */
    #[AsTwigFilter('trans_plural')]
    public function transPlural(string $text, string $plural, mixed $number, array $values = []): string
    {
        return __pluralTrans($text, $plural, (int) $number, [':count' => (int) $number] + $values);
    }

    /**
     * ClientFence: a sentence with a link or bold part stays one text to translate. The translation
     * and the $values are escaped; $html holds the template's own markup (it escapes what it inserts).
     */
    #[AsTwigFilter('trans_html', isSafe: ['html'])]
    public function transHtml(string $text, array $values = [], array $html = []): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return strtr($escape(_gettext($text)), array_map($escape, $values) + $html);
    }

    /**
     * ClientFence core patch: a ticket message as Markdown where every single line break shows, as WHMCS
     * keeps the lines of a reply (markdown_to_html does the same since CF-575).
     */
    #[AsTwigFilter('ticket_to_html', isSafe: ['html'])]
    public function ticketToHtml(?string $text): string
    {
        return ($this->ticketMarkdown ??= new ClientFenceMarkdown($this->di, hardBreaks: true))->convert((string) $text);
    }

    #[AsTwigFilter('truncate')]
    public function truncate(?string $text, int $length = 30, string $suffix = '...'): string
    {
        if ($text === null) {
            return '';
        }

        if (mb_strlen($text) > $length) {
            return mb_substr($text, 0, $length) . $suffix;
        }

        return $text;
    }

    #[AsTwigFilter('url', isSafe: ['html'], needsEnvironment: true)]
    public function url(Environment $env, string $path, ?array $query = null, ?string $area = null): string
    {
        $globals = $env->getGlobals();

        if ($area === null && isset($globals['app_area'])) {
            $area = $globals['app_area'];
        }

        if ($area !== null && AppArea::tryFrom($area) === null) {
            throw new \InvalidArgumentException(sprintf('Invalid app area "%s". Expected one of: %s.', $area, implode(', ', array_column(AppArea::cases(), 'value'))));
        }

        if ($area === AppArea::ADMIN->value) {
            return $this->di['url']->adminLink($path, $query);
        }

        return $this->di['url']->link($path, $query);
    }
}
