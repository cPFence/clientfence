<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence;

use ClientFence\Http\CookieNames;
use ClientFence\Http\CookieQueue;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Intl\Locales;

class i18n
{
    /** ClientFence: the request attribute with the default language of the request's site (load.php, ClientFence\Site::presentation()). */
    public const SITE_LOCALE = '_clientfence_site_locale';

    private static ?Filesystem $filesystem = null;

    private static function getFilesystem(): Filesystem
    {
        return self::$filesystem ??= new Filesystem();
    }

    /**
     * Attempts to get the correct locale for the current user, or a suitable fallback option if it's unavailable.
     *
     * @param Request          $request    the current HTTP request (for cookie / Accept-Language header reads)
     * @param bool             $autoDetect indicates if the user's Accept-Language header should be used to select the correct locale for them
     * @param CookieQueue|null $cookies    cookie queue for caching the detected locale
     *
     * @return string the locale code to use for the system
     */
    public static function getActiveLocale(Request $request, bool $autoDetect = true, ?CookieQueue $cookies = null): string
    {
        $locale = null;

        $requestedLocale = $request->query->all()['language'] ?? null;
        $cookieLocale = $request->cookies->get(CookieNames::LOCALE);
        $legacyCookieLocale = $request->cookies->get(CookieNames::LEGACY_LOCALE);
        $cookieBBLANG = $request->cookies->get(CookieNames::LEGACY_BOX_LOCALE);

        /*
         * If the locale cookie is set and it's one of the enabled locales, use that.
         * Otherwise, fallback to auto-detection when enable.
         */
        // ClientFence core patch: an enabled language from a link takes precedence over the locale cookie.
        if (is_string($requestedLocale) && in_array($requestedLocale, self::getLocales(), true)) {
            $locale = $requestedLocale;
            $cookies?->queue(CookieNames::LOCALE, $locale, strtotime('+1 month'), '/');
        } elseif (!empty($cookieLocale) && in_array($cookieLocale, self::getLocales())) {
            $locale = $cookieLocale;
        } elseif (!empty($legacyCookieLocale) && in_array($legacyCookieLocale, self::getLocales())) {
            $locale = $legacyCookieLocale;
            $cookies?->queue(CookieNames::LOCALE, (string) $locale, strtotime('+1 month'), '/');
        } elseif (!empty($cookieBBLANG) && in_array($cookieBBLANG, self::getLocales())) {
            $locale = $cookieBBLANG;
            $cookies?->queue(CookieNames::LOCALE, (string) $locale, strtotime('+1 month'), '/');
        } elseif ($autoDetect && self::isBrowserLocaleDetectionEnabled()) {
            $locale = self::getBrowserLocale($request, $cookies);
        }

        self::expireLegacyLocaleCookies($request, $cookies);

        // If we somehow still don't have a locale, use the default / fallback.
        if (!$locale) {
            // ClientFence core patch: the default language of the request's site when it has one that is switched on.
            $siteLocale = $request->attributes->get(self::SITE_LOCALE);

            return is_string($siteLocale) && in_array($siteLocale, self::getLocales(), true) ? $siteLocale : Config::getProperty('i18n.locale', 'en_US');
        }

        return $locale;
    }

    private static function isBrowserLocaleDetectionEnabled(): bool
    {
        return Tools::normalizeBoolean(Config::getProperty('i18n.auto_detect_locale', true), true);
    }

    /**
     * Retrieves the user's preferred language/locale based on the browser's Accept-Language header.
     *
     * @return string|null the user's preferred language/locale or null if not found
     */
    private static function getBrowserLocale(Request $request, ?CookieQueue $cookies = null): ?string
    {
        // ext-intl is optional on some hosts. Without the Locale class these
        // calls error fatally, so bail out and use the default locale.
        if (!class_exists(\Locale::class)) {
            return null;
        }

        $header = trim((string) $request->headers->get('Accept-Language', ''));

        // ClientFence core patch (0.8.9 port): headerless requests must retain the configured locale.
        if ($header === '') {
            return null;
        }

        try {
            $acceptedLocale = @\Locale::acceptFromHttp($header);
            if (empty($acceptedLocale)) {
                return null;
            }
            $detectedLocale = @\Locale::canonicalize($acceptedLocale . '.utf8');
        } catch (\Throwable) {
            return null;
        }

        if (empty($detectedLocale)) {
            return null;
        }

        try {
            $matchingLocale = \Locale::lookup(self::getLocales(), $detectedLocale, false, null);
        } catch (\Throwable) {
            return null;
        }

        /* The system was unable to match the browser locale to one of our local ones.
         * This is most likely because Locale::lookup will not match en with en_US. It will only match en_US with en.
         * As a workaround, let's see if one of the available locales starts with the detected locale.
         * If it does, return that.
         */
        // ClientFence core patch: a browser locale with a script (zh_Hant_HK, sr_Latn_RS) matches its language and region,
        // and a bare language prefers a code without a script (sr: sr_RS, not sr_Cyrl_RS) (CF-184).
        $region = \Locale::getPrimaryLanguage($detectedLocale) . '_' . \Locale::getRegion($detectedLocale);
        if (empty($matchingLocale) && in_array($region, self::getLocales(), true)) {
            $matchingLocale = $region;
        }
        if (empty($matchingLocale)) {
            if (strlen($detectedLocale) < 2) {
                return null;
            }
            $locales = self::getLocales();
            usort($locales, static fn (string $a, string $b): int => substr_count($a, '_') <=> substr_count($b, '_'));
            // ClientFence core patch: the whole language code, so Filipino (fil) is not taken for Finnish (fi).
            $language = \Locale::getPrimaryLanguage($detectedLocale) . '_';
            foreach ($locales as $locale) {
                if (str_starts_with((string) $locale, $language)) {
                    $cookies?->queue(CookieNames::LOCALE, (string) $locale, strtotime('+1 month'), '/');

                    return $locale;
                }
            }

            return null;
        }

        $cookies?->queue(CookieNames::LOCALE, (string) $matchingLocale, strtotime('+1 month'), '/');

        return $matchingLocale;
    }

    /**
     * Returns the timezone the current request should be rendered in.
     *
     * Resolves in order: client -> admin -> `clientfence_timezone` cookie -> `i18n.timezone` config -> `UTC`.
     * Invalid values are silently dropped so a stale cookie or corrupt DB value can't crash the date formatter.
     */
    public static function getActiveTimezone(
        Request $request,
        ?string $clientTimezone = null,
        ?string $adminTimezone = null,
        ?CookieQueue $cookies = null,
    ): string {
        $valid = self::getTimezoneList();
        $cookieTimezone = $request->cookies->get(CookieNames::TIMEZONE);
        $legacyCookieTimezone = $request->cookies->get(CookieNames::LEGACY_TIMEZONE);

        if ($request->cookies->has(CookieNames::LEGACY_TIMEZONE)) {
            if (
                (!is_string($cookieTimezone) || !in_array($cookieTimezone, $valid, true))
                && is_string($legacyCookieTimezone)
                && in_array($legacyCookieTimezone, $valid, true)
            ) {
                $cookies?->queue(CookieNames::TIMEZONE, $legacyCookieTimezone, strtotime('+1 year'), '/');
                $cookieTimezone = $legacyCookieTimezone;
            }

            $cookies?->queue(CookieNames::LEGACY_TIMEZONE, '', time() - 3600, '/');
        }

        foreach ([$clientTimezone, $adminTimezone, $cookieTimezone] as $candidate) {
            if (is_string($candidate) && $candidate !== '' && in_array($candidate, $valid, true)) {
                return $candidate;
            }
        }

        $configured = Config::getProperty('i18n.timezone', 'UTC');
        if (is_string($configured) && in_array($configured, $valid, true)) {
            return $configured;
        }

        return 'UTC';
    }

    private static function expireLegacyLocaleCookies(Request $request, ?CookieQueue $cookies): void
    {
        foreach ([CookieNames::LEGACY_LOCALE, CookieNames::LEGACY_BOX_LOCALE] as $name) {
            if ($request->cookies->has($name)) {
                $cookies?->queue($name, '', time() - 3600, '/');
            }
        }
    }

    /**
     * IANA timezone identifiers grouped by region, suitable for rendering a `<select>` with `<optgroup>`.
     * UTC is always present in its own bucket.
     *
     * @return array<string, list<string>>
     */
    public static function getTimezones(): array
    {
        $identifiers = \DateTimeZone::listIdentifiers();
        sort($identifiers);

        $grouped = ['UTC' => ['UTC']];
        foreach ($identifiers as $identifier) {
            if ($identifier === 'UTC') {
                continue;
            }

            $region = strstr($identifier, '/', true) ?: 'Other';
            $grouped[$region] ??= [];
            $grouped[$region][] = $identifier;
        }

        return $grouped;
    }

    /**
     * Flat list of supported timezone identifiers, sorted alphabetically.
     *
     * @return list<string>
     */
    public static function getTimezoneList(): array
    {
        $list = \DateTimeZone::listIdentifiers();
        sort($list);

        return $list;
    }

    /**
     * Returns `$timezone` if it is a valid IANA identifier, `null` for empty input.
     *
     * @throws InformationException when the value is non-empty and not a known timezone
     */
    public static function validateTimezone(?string $timezone): ?string
    {
        if ($timezone === null || $timezone === '') {
            return null;
        }

        if (!in_array($timezone, self::getTimezoneList(), true)) {
            throw new InformationException('Invalid timezone: :tz', [':tz' => $timezone]);
        }

        return $timezone;
    }

    /**
     * ClientFence core patch (forum #181): language versions of staff-entered texts that clients see. A version is kept
     * next to its default text under the same key with the language added (company_tos_de_de), as GitHub #51 began for
     * the company name. Returns $values[$key] in $locale (the page language when null): its version when that language
     * is turned on and is not the default one and the version is not blank, else the default text.
     */
    public static function text(array $values, string $key, ?string $locale = null): mixed
    {
        $locale ??= \Locale::getDefault();
        if ($locale !== Config::getProperty('i18n.locale', 'en_US') && in_array($locale, self::getLocales(), true)) {
            $version = $values[self::textKey($key, $locale)] ?? null;
            if (is_string($version) && trim($version) !== '') {
                return $version;
            }
        }

        return $values[$key] ?? null;
    }

    /** The key of $key's version in $locale: company_tos_de_de. */
    public static function textKey(string $key, string $locale): string
    {
        return $key . '_' . strtolower($locale);
    }

    /**
     * $keys' texts and their versions in the languages turned on, as a form sent them (trimmed, \n line ends); a version
     * the form did not send is left out, so a saved one stays.
     *
     * @return array<string, string>
     */
    public static function postedTexts(array $data, string ...$keys): array
    {
        $texts = [];
        foreach ($keys as $key) {
            $versions = [$key];
            foreach (self::getLocales() as $locale) {
                $versions[] = self::textKey($key, $locale);
            }
            foreach ($versions as $version) {
                if ($version === $key || array_key_exists($version, $data)) {
                    $texts[$version] = trim(str_replace(["\r\n", "\r"], "\n", (string) ($data[$version] ?? '')));
                }
            }
        }

        return $texts;
    }

    /**
     * The keys of $key's versions in every installed language, turned on or off.
     *
     * @return list<string>
     */
    public static function textKeys(string $key): array
    {
        return array_map(static fn (string $locale): string => self::textKey($key, $locale), array_merge(self::getLocales(), self::getLocales(false, true)));
    }

    /**
     * Retrieve a list of available locales, optionally including their details.
     *
     * @param bool $includeLocaleDetails (optional) Whether to include locale details or not. Defaults to false.
     * @param bool $disabled             set to true if you want it to return a list of the disabled locales, defaults to false which will return the enabled locales
     *
     * @return array An array of locales, sorted alphabetically. If `$includeLocaleDetails` is true, the array will contain
     *               subarrays with the following keys: `locale` (string), `title` (string), `name` (string).
     *               If `$includeLocaleDetails` is false, the array will only contain the locale codes (strings).
     */
    public static function getLocales(bool $includeLocaleDetails = false, bool $disabled = false): array
    {
        $filesystem = self::getFilesystem();
        $locales = self::getLocaleList($disabled);
        if (!$includeLocaleDetails) {
            return $locales;
        }
        $details = [];

        // Handle when FOSSBilling is running with a dummy locale folder.
        $localePhpPath = Path::join(PATH_LANGS, 'locales.php');
        $array = ($filesystem->exists($localePhpPath)) ? include $localePhpPath : Locales::getNames(Config::getProperty('i18n.locale', 'en_US'));

        foreach ($locales as $locale) {
            $title = $array[$locale] ?? $locale;
            $details[] = [
                'locale' => $locale,
                'title' => $title,
                'name' => $array[$locale] ?? $locale,
            ];
        }

        return $details;
    }

    /**
     * Enables / disables a locale depending on it's current status.
     *
     * @param string $locale The locale code to toggle. (Example: `en_US`)
     *
     * @return bool To indicate if it was successful,
     *
     * @throws InformationException
     */
    public static function toggleLocale(string $locale): bool
    {
        $filesystem = self::getFilesystem();
        $availableLocales = array_merge(self::getLocaleList(), self::getLocaleList(true));
        if (!in_array($locale, $availableLocales, true)) {
            throw new InformationException('Unable to enable / disable the locale as it is not present in the locale folder.');
        }

        $basePath = Path::join(PATH_LANGS, $locale);
        $disablePath = Path::join($basePath, '.disabled');
        self::$localeLists = [];

        // Reverse the status of the locale
        if ($filesystem->exists($disablePath)) {
            $filesystem->remove($disablePath);

            return true;
        }
        $filesystem->dumpFile($disablePath, '');

        return $filesystem->exists($disablePath);
    }

    /**
     * Returns how complete a locale is.
     * Will return 0 if the `completion.php` doesn't exist or if it doesn't include the specified locale.
     *
     * @param string $locale The locale ID (Example: `en_US`)
     *
     * @return int the percentage complete for the specified locale
     */
    public static function getLocaleCompletionPercent(string $locale): int
    {
        $filesystem = self::getFilesystem();
        if ($locale === 'en_US') {
            return 100;
        }

        $completionFile = Path::join(PATH_LANGS, 'completion.php');
        if (!$filesystem->exists($completionFile)) {
            return 0;
        }

        $completion = include $completionFile;

        return intval($completion[$locale] ?? 0);
    }

    /**
     * Internal helper function that gets the list of locales off of the disk.
     *
     * @param bool $disabled Set to true to get the list of disabled locales. True returns the list of enabled locales.
     *
     * @return array the list of locale codes, sorted alphabetically
     */
    private static function getLocaleList(bool $disabled = false): array
    {
        // ClientFence core patch: the locale folder is read once per request (toggleLocale() forgets it).
        return self::$localeLists[(int) $disabled] ??= self::readLocaleList($disabled);
    }

    /** @var array<int, list<string>> ClientFence: getLocaleList() results, enabled (0) and disabled (1) */
    private static array $localeLists = [];

    private static function readLocaleList(bool $disabled): array
    {
        $filesystem = self::getFilesystem();

        $finder = new Finder();
        $finder->directories()->in(PATH_LANGS)->depth('== 0');

        $locales = iterator_to_array($finder);
        $locales = ($disabled) ? array_filter($locales, fn ($locale): bool => $filesystem->exists(Path::join($locale->getPathname(), '.disabled')))
                               : array_filter($locales, fn ($locale): bool => !$filesystem->exists(Path::join($locale->getPathname(), '.disabled')));
        $locales = array_map(fn ($locale) => $locale->getBasename(), $locales);
        sort($locales);

        return $locales;
    }
}
