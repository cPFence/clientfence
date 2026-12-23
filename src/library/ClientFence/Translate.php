<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

// The translation helpers are global functions; the class is ClientFence\Translate.
namespace {
if (!function_exists('__trans')) {
    /**
     * Translate a message with optional value substitution.
     *
     * @param string     $msgid  The message to translate
     * @param array|null $values Optional values to substitute in the translated message
     *
     * @return string The translated message
     */
    function __trans(string $msgid, ?array $values = null): string
    {
        $translated = _gettext($msgid);

        if (is_array($values)) {
            $translated = strtr($translated, $values);
        }

        return $translated;
    }
}

if (!function_exists('__pluralTrans')) {
    /**
     * Translate a plural message with optional value substitution.
     *
     * @param string     $msgid       The singular message to translate
     * @param string     $msgidPlural The plural message to translate
     * @param int        $number      The number to determine which form to use
     * @param array|null $values      Optional values to substitute in the translated message
     *
     * @return string The translated message
     */
    function __pluralTrans(string $msgid, string $msgidPlural, int $number, ?array $values = null): string
    {
        $translated = _ngettext($msgid, $msgidPlural, $number);

        if (is_array($values)) {
            $translated = strtr($translated, $values);
        }

        return $translated;
    }
}

}

namespace ClientFence {
class Translate
{
    protected $domain = 'messages';

    protected $locale = 'en_US';

    /**
     * @return string
     */
    public function getLocale()
    {
        return $this->locale;
    }

    /**
     * @param string $locale
     *
     * @return \ClientFence\Translate
     */
    public function setLocale($locale)
    {
        $this->locale = $locale;

        return $this;
    }

    public function setup(): void
    {
        \PhpMyAdmin\MoTranslator\Loader::loadFunctions();

        $locale = $this->getLocale();
        if (empty($locale)) {
            // We are using the standard PHP Exception here rather than our custom one as ours requires translations to be setup, which we cannot do without the locale being defined.
            throw new \Exception('Unable to set up ClientFence translation functionality, locale was undefined.');
        }

        \Locale::setDefault($locale);

        $codeset = 'UTF-8';
        // set locale
        if (!defined('LC_MESSAGES')) {
            define('LC_MESSAGES', 5);
        }
        if (!defined('LC_TIME')) {
            define('LC_TIME', 2);
        }
        // ClientFence core patch: the catalogue loader does not parse a code with a script (sr_Cyrl_RS.UTF-8), so it gets the bare code
        // (CF-184); it keeps one locale for every category, so LC_TIME gets the same name.
        $name = substr_count($locale, '_') > 1 ? $locale : $locale . '.' . $codeset;
        _setlocale(LC_MESSAGES, $name);
        _setlocale(LC_TIME, $name);
        _bindtextdomain($this->domain, PATH_LANGS);
        _bind_textdomain_codeset($this->domain, $codeset);
        _textdomain($this->domain);

        // ClientFence core patch: a module ships its own texts in modules/<Name>/locale/<locale>/LC_MESSAGES/messages.mo;
        // they are added to the main catalogue, which keeps its own translation of a text both have.
        $main = \PhpMyAdmin\MoTranslator\Loader::getInstance()->getTranslator($this->domain);
        foreach (\PhpMyAdmin\MoTranslator\Loader::listLocales($locale) as $name) {
            foreach (glob(PATH_MODS . '/*/locale/' . $name . '/LC_MESSAGES/messages.mo') ?: [] as $file) {
                foreach ((new \PhpMyAdmin\MoTranslator\Translator($file))->getTranslations() as $msgid => $msgstr) {
                    if (!$main->exists((string) $msgid)) {
                        $main->setTranslation((string) $msgid, $msgstr);
                    }
                }
            }
        }
        // ClientFence core patch: the catalogue library takes only a number from a language's plural rule, so with a yes/no rule
        // (n != 1, n > 1) every count got the singular form; such a rule says 1 or 0 here.
        $main->setTranslation('', preg_replace('/plural=(\(?n *(?:!=|>) *\d+\)?);/', 'plural=$1 ? 1 : 0;', $main->gettext('')));
    }

    /**
     * ClientFence core patch: runs $fn with the texts of $locale (an email in its recipient's language)
     * and always restores the previous locale; no switch when the locale is already active (cron batches).
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public static function with(string $locale, callable $fn): mixed
    {
        $previous = \Locale::getDefault();
        if ($locale === $previous) {
            return $fn();
        }
        $loaded = self::catalogues();
        (new self())->setLocale($locale)->setup();
        try {
            return $fn();
        } finally {
            (new self())->setLocale($previous ?: 'en_US')->setup();
            // ClientFence core patch: the loader keeps every catalogue it loaded, each with every module's texts, so a loop
            // over the languages (Cookie Consent's built-in texts) ran out of memory; drop the ones loaded for $fn.
            self::catalogues($loaded);
        }
    }

    /** The loader's catalogues by locale; with $keep, drops every other one except the active locale's. */
    private static function catalogues(?array $keep = null): array
    {
        return \Closure::bind(function () use ($keep): array {
            return $keep === null ? $this->domains : $this->domains = array_intersect_key($this->domains, $keep + [$this->locale => true]);
        }, \PhpMyAdmin\MoTranslator\Loader::getInstance(), \PhpMyAdmin\MoTranslator\Loader::class)();
    }

    /**
     * @return string
     */
    public function getDomain()
    {
        return $this->domain;
    }

    /**
     * @return \ClientFence\Translate
     */
    public function setDomain($domain)
    {
        $this->domain = $domain;

        return $this;
    }
}
}
