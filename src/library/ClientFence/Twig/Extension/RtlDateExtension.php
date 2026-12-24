<?php

declare(strict_types=1);

namespace ClientFence\Twig\Extension;

use ClientFence\Config;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extra\Intl\IntlExtension;
use Twig\TwigFilter;

/**
 * ClientFence: format_date, format_datetime and format_time for the admin and client areas, as
 * Twig's IntlExtension formats them, kept whole in right-to-left languages.
 *
 * ICU writes Arabic dates with right-to-left marks between the parts ("15‏/10‏/2026") and Hebrew
 * dates with a Hebrew month name; inside left-to-right content (the admin page body, a
 * left-to-right table cell) the browser reorders the parts ("152026/10/"). In those languages
 * the date is put in a right-to-left isolate (U+2067 … U+2069), which lays it out as one
 * right-to-left unit wherever it stands. Other languages are unchanged.
 *
 * CF-403: the site's date format (System > Settings > Localization, config.php i18n.date_pattern)
 * writes the date part of format_date and format_datetime for the default, short and medium date
 * styles. A template's own pattern, a long or full style (written-out headline dates) or 'none'
 * keep theirs. Empty: the language's own.
 *
 * Registered after IntlExtension, so these filters replace its three (Twig keeps the last one).
 * Emails and PDFs use it without isolates, whose readers may not support them.
 */
final class RtlDateExtension extends AbstractExtension
{
    /** Languages written right to left. */
    public const RTL_LANGUAGES = ['ar', 'he', 'fa', 'ur', 'yi'];

    /** The date formats the Localization tab offers (ICU patterns; month names follow the language). */
    public const DATE_PATTERNS = ['dd/MM/yyyy', 'dd-MM-yyyy', 'dd.MM.yyyy', 'MM/dd/yyyy', 'yyyy-MM-dd', 'd MMM yyyy', 'MMM d, yyyy'];

    public function __construct(private readonly string $locale, private readonly bool $rtlIsolates = true, private readonly string $datePattern = '')
    {
    }

    /** The site's date format, or null for the language's own (for IntlDateFormatter's pattern). */
    public static function datePattern(): ?string
    {
        return ((string) Config::getProperty('i18n.date_pattern', '')) ?: null;
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('format_datetime', $this->formatDateTime(...), ['needs_environment' => true]),
            new TwigFilter('format_date', $this->formatDate(...), ['needs_environment' => true]),
            new TwigFilter('format_time', $this->formatTime(...), ['needs_environment' => true]),
        ];
    }

    public function formatDateTime(Environment $env, mixed $date, ?string $dateFormat = null, ?string $timeFormat = null, string $pattern = '', mixed $timezone = null, ?string $calendar = null, ?string $locale = null): string
    {
        // No date prints nothing: Twig's own filters print today's date (an invoice without a due date).
        if ($date === null || $date === '') {
            return '';
        }
        if ($pattern === '' && $this->datePattern !== '' && in_array($dateFormat, [null, 'short', 'medium'], true)) {
            $intl = $env->getExtension(IntlExtension::class);
            $text = $intl->formatDate($env, $date, null, $this->datePattern, $timezone, $calendar, $locale);
            // The configured time style when the template names none, so a hand-set 'none' prints no time.
            $timeFormat ??= strtolower((string) Config::getProperty('i18n.time_format', 'short'));
            if ($timeFormat !== 'none') {
                $text .= ' ' . $intl->formatTime($env, $date, $timeFormat, '', $timezone, $calendar, $locale);
            }

            return $this->isolate($text, $locale);
        }

        return $this->isolate($env->getExtension(IntlExtension::class)->formatDateTime($env, $date, $dateFormat, $timeFormat, $pattern, $timezone, $calendar, $locale), $locale);
    }

    public function formatDate(Environment $env, mixed $date, ?string $dateFormat = null, string $pattern = '', mixed $timezone = null, ?string $calendar = null, ?string $locale = null): string
    {
        return $this->formatDateTime($env, $date, $dateFormat, 'none', $pattern, $timezone, $calendar, $locale);
    }

    public function formatTime(Environment $env, mixed $date, ?string $timeFormat = null, string $pattern = '', mixed $timezone = null, ?string $calendar = null, ?string $locale = null): string
    {
        return $this->isolate($env->getExtension(IntlExtension::class)->formatTime($env, $date, $timeFormat, $pattern, $timezone, $calendar, $locale), $locale);
    }

    public static function isRtl(string $locale): bool
    {
        return in_array(strtolower(substr($locale, 0, 2)), self::RTL_LANGUAGES, true);
    }

    private function isolate(string $text, ?string $locale): string
    {
        return $this->rtlIsolates && $text !== '' && self::isRtl($locale ?? $this->locale) ? "\u{2067}" . $text . "\u{2069}" : $text;
    }
}
