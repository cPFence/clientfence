<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Config;
use ClientFence\Http\CookieNames;
use ClientFence\Http\CookieQueue;
use ClientFence\i18n;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    Config::setProperty('i18n.timezone', 'UTC');
    Config::setProperty('i18n.locale', 'en_US');
});

afterEach(function (): void {
    Config::setProperty('i18n.timezone', 'UTC');
    Config::setProperty('i18n.locale', 'en_US');
});

function requestWithTimezoneCookie(?string $timezone = null, string $cookieName = CookieNames::TIMEZONE): Request
{
    $request = Request::create('/');
    if ($timezone !== null) {
        $request->cookies->set($cookieName, $timezone);
    }

    return $request;
}

test('a language without an upstream catalogue is installed and selected for its browser', function (string $locale, string $header): void {
    $request = Request::create('/');
    $request->headers->set('Accept-Language', $header);

    expect(i18n::getLocales())->toContain($locale)
        ->and(i18n::getActiveLocale($request))->toBe($locale);
})->with([
    'Hebrew' => ['he_IL', 'he-IL,he;q=0.9'],
    'Hindi' => ['hi_IN', 'hi-IN,hi;q=0.9'],
    'Swedish' => ['sv_SE', 'sv-SE,sv;q=0.9'],
    'Korean' => ['ko_KR', 'ko-KR,ko;q=0.9'],
    'Georgian' => ['ka_GE', 'ka-GE,ka;q=0.9'],
    'Urdu' => ['ur_PK', 'ur-PK,ur;q=0.9'],
    'Japanese' => ['ja_JP', 'ja,en;q=0.5'],
    'Malay' => ['ms_MY', 'ms-MY,ms;q=0.9'],
    'Filipino' => ['fil_PH', 'fil-PH,fil;q=0.9'],
    'Filipino, no region (not Finnish)' => ['fil_PH', 'fil'],
    'Finnish, no region' => ['fi_FI', 'fi'],
    'Albanian' => ['sq_AL', 'sq-AL,sq;q=0.9'],
    'Chinese (Hong Kong)' => ['zh_HK', 'zh-HK,zh;q=0.9'],
    'Serbian, Cyrillic' => ['sr_Cyrl_RS', 'sr-Cyrl-RS,sr;q=0.9'],
    'Serbian, Latin script asked' => ['sr_RS', 'sr-Latn-RS,sr;q=0.9'],
    'Serbian, no script' => ['sr_RS', 'sr-RS,sr;q=0.9'],
]);

test('getTimezoneList returns every PHP timezone identifier sorted', function (): void {
    $list = i18n::getTimezoneList();

    expect($list)->toBeArray();

    // Contains exactly all PHP timezone identifiers (order-independent).
    $expected = DateTimeZone::listIdentifiers();
    $sortedList = $list;
    $sortedExpected = $expected;
    sort($sortedList);
    sort($sortedExpected);
    expect($sortedList)->toEqual($sortedExpected);

    // Sorted ascending.
    $sorted = $list;
    sort($sorted);
    expect($list)->toEqual($sorted);
});

test('getTimezones groups identifiers by region with UTC separate', function (): void {
    $grouped = i18n::getTimezones();

    expect($grouped)->toBeArray();
    expect($grouped)->toHaveKey('UTC');
    expect($grouped['UTC'])->toContain('UTC');

    // The "UTC" group contains UTC, every other identifier lives under its region.
    expect($grouped)->toHaveKey('America');
    expect($grouped['America'])->toContain('America/New_York');

    expect($grouped)->toHaveKey('Europe');
    expect($grouped['Europe'])->toContain('Europe/Berlin');

    // Every value should be a sorted, non-empty list of strings.
    foreach ($grouped as $identifiers) {
        expect($identifiers)->toBeArray()->not->toBeEmpty();
        $sorted = $identifiers;
        sort($sorted);
        expect($identifiers)->toEqual($sorted);
    }
});

test('getActiveTimezone returns the system config default when no user is set', function (): void {
    Config::setProperty('i18n.timezone', 'Europe/Paris');

    expect(i18n::getActiveTimezone(Request::create('/')))->toBe('Europe/Paris');
});

test('getActiveTimezone returns the client timezone when provided and valid', function (): void {
    expect(i18n::getActiveTimezone(Request::create('/'), 'America/New_York'))->toBe('America/New_York');
});

test('getActiveTimezone returns the admin timezone when no client timezone is set', function (): void {
    expect(i18n::getActiveTimezone(Request::create('/'), null, 'Asia/Tokyo'))->toBe('Asia/Tokyo');
});

test('getActiveTimezone prefers the client timezone over the admin timezone', function (): void {
    expect(i18n::getActiveTimezone(Request::create('/'), 'America/New_York', 'Asia/Tokyo'))->toBe('America/New_York');
});

test('getActiveTimezone reads the namespaced timezone cookie when set and valid', function (): void {
    $request = requestWithTimezoneCookie('Europe/Berlin');

    expect(i18n::getActiveTimezone($request))->toBe('Europe/Berlin');
});

test('getActiveTimezone prefers explicit client/admin arguments over a valid timezone cookie', function (): void {
    $request = requestWithTimezoneCookie('Europe/Berlin');

    expect(i18n::getActiveTimezone($request, 'America/New_York', 'Asia/Tokyo'))->toBe('America/New_York');
    expect(i18n::getActiveTimezone($request, 'America/New_York', null))->toBe('America/New_York');
    expect(i18n::getActiveTimezone($request, null, 'Asia/Tokyo'))->toBe('Asia/Tokyo');
    expect(i18n::getActiveTimezone($request, null, null))->toBe('Europe/Berlin');
});

test('getActiveTimezone ignores an invalid timezone cookie', function (): void {
    $request = requestWithTimezoneCookie('Definitely/Not_Real');

    expect(i18n::getActiveTimezone($request))->toBe('UTC');
});

test('getActiveTimezone ignores an invalid timezone cookie when explicit arguments are valid', function (): void {
    $request = requestWithTimezoneCookie('Definitely/Not_Real');

    expect(i18n::getActiveTimezone($request, 'America/New_York', 'Asia/Tokyo'))->toBe('America/New_York');
    expect(i18n::getActiveTimezone($request, 'America/New_York', null))->toBe('America/New_York');
    expect(i18n::getActiveTimezone($request, null, 'Asia/Tokyo'))->toBe('Asia/Tokyo');
});

test('getActiveTimezone falls back to a valid timezone cookie when client timezone is invalid', function (): void {
    $request = requestWithTimezoneCookie('Europe/Berlin');

    expect(i18n::getActiveTimezone($request, 'Mars/Olympus_Mons', null))->toBe('Europe/Berlin');
    expect(i18n::getActiveTimezone($request, 'Mars/Olympus_Mons', 'Mars/Olympus_Mons'))->toBe('Europe/Berlin');
    expect(i18n::getActiveTimezone($request, null, 'Mars/Olympus_Mons'))->toBe('Europe/Berlin');
});

test('getActiveTimezone ignores invalid client / admin values and falls back', function (): void {
    $request = Request::create('/');

    expect(i18n::getActiveTimezone($request, 'Mars/Olympus_Mons', null))->toBe('UTC');
    expect(i18n::getActiveTimezone($request, null, 'Mars/Olympus_Mons'))->toBe('UTC');
    expect(i18n::getActiveTimezone($request, 'Mars/Olympus_Mons', 'Mars/Olympus_Mons'))->toBe('UTC');
    expect(i18n::getActiveTimezone($request, 'Mars/Olympus_Mons', 'Asia/Tokyo'))->toBe('Asia/Tokyo');
});

test('getActiveTimezone treats empty string as not set', function (): void {
    $request = Request::create('/');

    expect(i18n::getActiveTimezone($request, '', null))->toBe('UTC');
    expect(i18n::getActiveTimezone($request, null, ''))->toBe('UTC');
});

test('getActiveTimezone falls back to UTC when no config exists', function (): void {
    // Simulate a missing config by pointing at a known-empty key.
    Config::setProperty('i18n.timezone', '');

    expect(i18n::getActiveTimezone(Request::create('/')))->toBe('UTC');
});

test('validateTimezone returns null for null and empty input', function (): void {
    expect(i18n::validateTimezone(null))->toBeNull();
    expect(i18n::validateTimezone(''))->toBeNull();
});

test('validateTimezone returns the value when it is a known IANA identifier', function (): void {
    expect(i18n::validateTimezone('America/New_York'))->toBe('America/New_York');
    expect(i18n::validateTimezone('Europe/Berlin'))->toBe('Europe/Berlin');
    expect(i18n::validateTimezone('UTC'))->toBe('UTC');
});

test('validateTimezone throws InformationException for invalid timezone identifiers', function (): void {
    foreach (['Mars/Olympus_Mons', 'Europe/'] as $timezone) {
        expect(fn (): ?string => i18n::validateTimezone($timezone))->toThrow(ClientFence\InformationException::class);
    }
});

test('getActiveLocale returns the namespaced locale cookie when it matches an enabled locale', function (): void {
    // Only en_US is guaranteed to be installed (translations are not fetched in CI),
    // so use a different config default to prove the cookie takes precedence.
    Config::setProperty('i18n.locale', 'de_DE');

    $request = Request::create('/');
    $request->cookies->set(CookieNames::LOCALE, 'en_US');

    expect(i18n::getActiveLocale($request, false))->toBe('en_US');
});

test('getActiveLocale gives an enabled link language precedence over the locale cookie', function (string $language, string $expected): void {
    $request = Request::create('/?language=' . $language, cookies: [CookieNames::LOCALE => 'en_US']);
    $cookies = new CookieQueue();

    expect(i18n::getActiveLocale($request, false, $cookies))->toBe($expected);

    $response = new Response();
    $cookies->applyToResponse($response);
    $queued = array_map(fn (Cookie $cookie): array => [$cookie->getName(), $cookie->getValue(), $cookie->getPath()], $response->headers->getCookies());
    expect($queued)->toBe($expected === 'en_US' ? [] : [[CookieNames::LOCALE, $expected, '/']]);
})->with([
    'enabled language' => ['de_DE', 'de_DE'],
    'unknown language' => ['xx_XX', 'en_US'],
]);

test('getActiveLocale ignores an invalid locale cookie and falls back to config default', function (): void {
    $request = Request::create('/');
    $request->cookies->set(CookieNames::LOCALE, 'xx_XX');

    expect(i18n::getActiveLocale($request, false))->toBe('en_US');
});

test('getActiveLocale falls back to config default when no cookie is set and autoDetect is false', function (): void {
    Config::setProperty('i18n.locale', 'de_DE');

    expect(i18n::getActiveLocale(Request::create('/'), false))->toBe('de_DE');
});

test('getActiveLocale auto-detects locale from Accept-Language header when enabled', function (): void {
    Config::setProperty('i18n.locale', 'de_DE');

    $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9']);

    expect(i18n::getActiveLocale($request, true))->toBe('en_US');
});

test('getActiveLocale returns the configured default when no cookie and no Accept-Language header', function (): void {
    expect(i18n::getActiveLocale(Request::create('/'), false))->toBe('en_US');
});

test('getActiveTimezone migrates and expires the legacy timezone cookie', function (): void {
    $request = requestWithTimezoneCookie('Europe/Berlin', CookieNames::LEGACY_TIMEZONE);
    $cookies = new CookieQueue();

    expect(i18n::getActiveTimezone($request, cookies: $cookies))->toBe('Europe/Berlin');

    $response = new Response();
    $cookies->applyToResponse($response);
    $queued = [];
    foreach ($response->headers->getCookies() as $cookie) {
        $queued[$cookie->getName()] = $cookie;
    }

    expect($queued[CookieNames::TIMEZONE]->getValue())->toBe('Europe/Berlin')
        ->and($queued[CookieNames::LEGACY_TIMEZONE]->getExpiresTime())->toBeLessThan(time());
});

test('getActiveLocale migrates and expires the legacy locale cookie', function (): void {
    $request = Request::create('/');
    $request->cookies->set(CookieNames::LEGACY_LOCALE, 'en_US');
    $cookies = new CookieQueue();

    expect(i18n::getActiveLocale($request, false, $cookies))->toBe('en_US');

    $response = new Response();
    $cookies->applyToResponse($response);
    $queued = [];
    foreach ($response->headers->getCookies() as $cookie) {
        $queued[$cookie->getName()] = $cookie;
    }

    expect($queued[CookieNames::LOCALE]->getValue())->toBe('en_US')
        ->and($queued[CookieNames::LEGACY_LOCALE]->getExpiresTime())->toBeLessThan(time());
});

test('headerless email requests use the configured locale', function (): void {
    Config::setProperty('i18n.locale', 'de_DE');
    Config::setProperty('i18n.auto_detect_locale', true);
    $request = Request::create('/');
    $request->headers->remove('Accept-Language');
    expect(i18n::getActiveLocale($request, true, new CookieQueue()))->toBe('de_DE');
});

// ClientFence (forum #181): language versions of staff-entered texts that clients see, kept next to the default text.
test('a text is its version in the reader\'s language when that language is on and the version is filled, else the default', function (?string $locale, ?string $expected): void {
    $values = ['tos' => 'Terms', 'tos_de_de' => 'AGB', 'tos_fr_fr' => ' ', 'tos_en_us' => 'Not shown', 'tos_is_is' => 'Not shown'];

    expect(i18n::text($values, 'tos', $locale))->toBe($expected)
        ->and(i18n::text([], 'tos', 'de_DE'))->toBeNull();
})->with([
    'a German version' => ['de_DE', 'AGB'],
    'a blank French version' => ['fr_FR', 'Terms'],
    'the default language has no versions' => ['en_US', 'Terms'],
    'a language that is not turned on' => ['is_IS', 'Terms'],
    'no language: the client has none' => ['', 'Terms'],
]);

test('without a language a text is in the page language', function (): void {
    $values = ['store_title' => 'Store', 'store_title_de_de' => 'Shop'];

    expect(ClientFence\Translate::with('de_DE', fn (): mixed => i18n::text($values, 'store_title')))->toBe('Shop')
        ->and(ClientFence\Translate::with('fr_FR', fn (): mixed => i18n::text($values, 'store_title')))->toBe('Store');
});

test('a form\'s texts are the default one and the versions it sent for languages that are on, trimmed', function (): void {
    $data = ['reply' => " Hello\r\nthere ", 'reply_de_de' => ' Hallo ', 'reply_fr_fr' => '', 'reply_is_is' => 'Off', 'other' => 'x'];

    expect(i18n::postedTexts($data, 'reply'))->toBe(['reply' => "Hello\nthere", 'reply_de_de' => 'Hallo', 'reply_fr_fr' => ''])
        ->and(i18n::postedTexts([], 'message'))->toBe(['message' => '']);
});

test('a visitor who has chosen no language gets the default language of the request\'s site when it is switched on; a chosen one wins', function (): void {
    $other = array_values(array_diff(i18n::getLocales(), ['en_US']))[0] ?? null;
    if ($other === null) {
        $this->markTestSkipped('Only en_US is installed.');
    }
    $request = function (?string $siteLocale, ?string $cookie = null): Request {
        $request = Request::create('/');
        $request->attributes->set(i18n::SITE_LOCALE, $siteLocale);
        if ($cookie !== null) {
            $request->cookies->set(CookieNames::LOCALE, $cookie);
        }

        return $request;
    };

    // Without browser detection (Request::create() sends an Accept-Language header, which comes before the default).
    expect(i18n::getActiveLocale($request($other), false))->toBe($other)
        ->and(i18n::getActiveLocale($request(null), false))->toBe('en_US')
        ->and(i18n::getActiveLocale($request('xx_XX'), false))->toBe('en_US')
        ->and(i18n::getActiveLocale($request($other, 'en_US'), false))->toBe('en_US');
});
