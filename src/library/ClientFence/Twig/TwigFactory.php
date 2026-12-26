<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling.
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Twig;

use ClientFence\Mod\Currency\Entity\Currency;
use DebugBar\Bridge\Twig\NamespacedTwigProfileCollector;
use DebugBar\StandardDebugBar;
use ClientFence\Config;
use ClientFence\Http\CookieNames;
use ClientFence\Http\RequestFactory;
use ClientFence\i18n;
use ClientFence\Tools;
use ClientFence\Twig\Enum\AppArea;
use ClientFence\Twig\Extension\ApiExtension;
use ClientFence\Twig\Extension\DebugBarExtension;
use ClientFence\Twig\Extension\ClientFenceExtension;
use ClientFence\Twig\Extension\LegacyExtension;
use ClientFence\Twig\Extension\RtlDateExtension;
use ClientFence\Twig\Markdown\ClientFenceMarkdown;
use ClientFence\Version;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Locales;
use Twig\Environment;
use Twig\Extension\AttributeExtension;
use Twig\Extension\CoreExtension;
use Twig\Extension\DebugExtension;
use Twig\Extension\ProfilerExtension;
use Twig\Extension\SandboxExtension;
use Twig\Extension\StringLoaderExtension;
use Twig\Extra\Intl\IntlExtension;
use Twig\Extra\Markdown\MarkdownExtension;
use Twig\Extra\Markdown\MarkdownRuntime;
use Twig\Loader\ArrayLoader;
use Twig\Markup;
use Twig\Profiler\Profile;
use Twig\RuntimeLoader\FactoryRuntimeLoader;
use Twig\RuntimeLoader\RuntimeLoaderInterface;
use Twig\Sandbox\SecurityPolicyInterface;

class TwigFactory
{
    private readonly array $baseConfig;
    private ?Environment $adapterEnvironment = null;
    private ?Environment $themeSettingsEnvironment = null;

    public function __construct(private \Pimple\Container $di)
    {
        $this->baseConfig = Config::getProperty('twig', []);
    }

    /**
     * Timezone the current request should be rendered in. Falls back to the
     * `i18n.timezone` config (and ultimately UTC) when the auth service is
     * unavailable or no user is logged in, so this is safe to call during
     * Twig environment construction.
     */
    private function resolveTimezoneForActiveUser(bool $adminArea = false): string
    {
        $clientTimezone = null;
        $adminTimezone = null;

        $auth = $this->di['auth'] ?? null;
        if ($auth instanceof \ClientFence\Authorization) {
            // ClientFence core patch (CF-854): the admin area keeps the staff member's zone while they are signed in as a client too.
            if (!$adminArea && $auth->isClientLoggedIn()) {
                $client = $this->di['db']->load('Client', $this->di['session']->get('client_id'));
                $clientTimezone = $client->timezone ?? null;
            } elseif ($auth->isAdminLoggedIn()) {
                $admin = $this->di['session']->get('admin');
                if (is_array($admin) && !empty($admin['id'])) {
                    $adminModel = $this->di['db']->load('Admin', $admin['id']);
                    $adminTimezone = $adminModel->timezone ?? null;
                }
            }
        }

        return i18n::getActiveTimezone($this->di['request'], $clientTimezone, $adminTimezone, $this->di['cookie_queue']);
    }

    /**
     * Create base Twig environment with extensions and configuration.
     */
    public function createBaseEnvironment(bool $rtlIsolates = false, bool $adminArea = false): Environment
    {
        // Get internationalisation settings from config, or use sensible defaults.
        $locale = i18n::getActiveLocale($this->di['request'], true, $this->di['cookie_queue']);
        $timezone = $this->resolveTimezoneForActiveUser($adminArea);
        $dateFormat = strtoupper((string) Config::getProperty('i18n.date_format', 'MEDIUM'));
        $timeFormat = strtoupper((string) Config::getProperty('i18n.time_format', 'SHORT'));
        $dateTimePattern = Config::getProperty('i18n.datetime_pattern');

        // Create Twig environment with ArrayLoader (will be replaced in specific contexts).
        $loader = new ArrayLoader();
        $twig = new Environment($loader, $this->baseConfig);

        $decimalDigits = $this->getDefaultCurrencyFractionDigits();

        $twig->getExtension(CoreExtension::class)->setNumberFormat($decimalDigits, '.', '');
        $twig->getExtension(CoreExtension::class)->setTimezone($timezone);
        $twig->addExtension(new DebugExtension());
        $twig->addExtension(new MarkdownExtension());
        $twig->addExtension(new StringLoaderExtension());

        // Configure internationalization and register IntlExtension.
        $dateFormatter = new \IntlDateFormatter(
            $locale,
            constant("\IntlDateFormatter::$dateFormat"),
            constant("\IntlDateFormatter::$timeFormat"),
            $timezone,
            null,
            $dateTimePattern
        );
        $twig->addExtension(new IntlExtension($dateFormatter));
        // ClientFence core patch (CF-403): the site's date format; dates stay whole in right-to-left languages in the admin and client areas (RtlDateExtension).
        $twig->addExtension(new RtlDateExtension($locale, $rtlIsolates, (string) RtlDateExtension::datePattern()));
        // Templates that printed a fixed format keep it while no date format is chosen.
        $twig->addGlobal('date_pattern', (string) RtlDateExtension::datePattern());

        // Register custom extensions.
        $twig->addExtension(new AttributeExtension(ApiExtension::class));
        $twig->addExtension(new AttributeExtension(ClientFenceExtension::class));
        $twig->addExtension(new AttributeExtension(LegacyExtension::class));

        // Configure and register runtime loaders.
        $this->configureRuntimeLoaders($twig);

        // Configure global Twig variables.
        $this->configureGlobals($twig);

        return $twig;
    }

    /**
     * Create admin-specific Twig environment.
     *
     * @param StandardDebugBar $debugBar debugbar instance
     */
    public function createAdminEnvironment(StandardDebugBar $debugBar): Environment
    {
        // ClientFence core patch: dates stay whole in right-to-left languages (RtlDateExtension).
        $twig = $this->createBaseEnvironment(true, true);

        $service = $this->di['mod_service']('theme');
        $theme = $service->getCurrentAdminAreaTheme();

        $loader = new TwigLoader(AppArea::ADMIN, Path::join(PATH_THEMES, $theme['code']));
        $twig->setLoader($loader);

        $twig->addGlobal('theme', $theme);
        $twig->addGlobal('current_theme', $theme['code']);
        $twig->addGlobal('app_area', AppArea::ADMIN->value);
        $twig->addGlobal('redirect_uri', self::redirectUri($this->di, AppArea::ADMIN));
        $twig->addGlobal('admin', $this->di['auth']->isAdminLoggedIn() ? $this->di['api_admin'] : null);
        $twig->addGlobal('client', $this->di['auth']->isClientLoggedIn() ? $this->di['api_client'] : null);
        // ClientFence core patch: maintenance mode as WHMCS: every admin page shows a banner while it is on.
        $twig->addGlobal('maintenance_mode_on', Tools::normalizeBoolean(Config::getProperty('maintenance_mode.enabled', false), false));
        // ClientFence core patch (forum #181): the default language, which has no text versions (mod_system_text_versions.html.twig).
        $twig->addGlobal('default_locale', (string) Config::getProperty('i18n.locale', 'en_US'));

        $this->configureDebugging($twig, $debugBar);

        // Set CSRF cookie for browser-facing double-submit pattern.
        $this->configureCsrf();

        return $twig;
    }

    /**
     * ClientFence core patch (#155): theme settings are shared by every site, so on a site with its own email
     * (Site::presentation()) that email replaces a set Help Email Address of the sign-in pages. Where the visitor may not
     * see the company email (Hide Some Company Information in the Guest API), the address is cleared instead, so the
     * line shows what the guest API gives: neither another site's inbox nor the site's hidden email.
     */
    private static function siteHelpEmail(array $settings, array $presentation, bool $emailPublic): array
    {
        $email = $presentation['company']['email'] ?? null;
        if (is_string($email) && $email !== '' && trim((string) ($settings['help_email_address'] ?? '')) !== '') {
            $settings['help_email_address'] = $emailPublic ? $email : '';
        }

        return $settings;
    }

    /**
     * Create client-specific Twig environment.
     *
     * @param StandardDebugBar $debugBar debugbar instance
     */
    public function createClientEnvironment(StandardDebugBar $debugBar): Environment
    {
        // ClientFence core patch: dates stay whole in right-to-left languages (RtlDateExtension).
        $twig = $this->createBaseEnvironment(true);

        $service = $this->di['mod_service']('theme');
        $code = $service->getCurrentClientAreaThemeCode();
        $theme = $service->getTheme($code);
        $settings = $service->getThemeSettings($theme);
        $auth = $this->di['auth'];
        $emailPublic = $auth->isAdminLoggedIn() || $auth->isClientLoggedIn() || !$this->di['mod_service']('system')->getParamValue('hide_company_public');
        $settings = self::siteHelpEmail($settings, \ClientFence\Site::presentation($this->di), $emailPublic);

        $loader = new TwigLoader(AppArea::CLIENT, Path::join(PATH_THEMES, $code));
        $twig->setLoader($loader);

        $twig->addGlobal('current_theme', $code);
        $twig->addGlobal('settings', $settings);
        $twig->addGlobal('app_area', AppArea::CLIENT->value);
        $twig->addGlobal('redirect_uri', self::redirectUri($this->di, AppArea::CLIENT));
        $twig->addGlobal('client', $this->di['auth']->isClientLoggedIn() ? $this->di['api_client'] : null);
        $twig->addGlobal('admin', $this->di['auth']->isAdminLoggedIn() ? $this->di['api_admin'] : null);

        $this->configureDebugging($twig, $debugBar);

        // Set CSRF cookie for browser-facing double-submit pattern.
        $this->configureCsrf();

        return $twig;
    }

    /**
     * Create sandboxed Twig environment for email template rendering.
     * Used for database-stored templates (email templates, mass mailer).
     *
     * The env is built per-call (not memoized) so each email can be rendered
     * with the recipient's timezone and locale.
     *
     * @param string|null $timezone IANA timezone to use for date formatting;
     *                              pass the recipient's timezone so emails
     *                              render in their local time. Defaults to
     *                              the active user's timezone / config.
     * @param string|null $locale   ICU locale to use for date formatting;
     *                              pass the recipient's language so emails
     *                              render in their language. An explicit
     *                              recipient language outranks browser
     *                              auto-detection. Defaults to the active
     *                              locale / config.
     */
    public function createEmailEnvironment(?string $timezone = null, ?string $locale = null): Environment
    {
        // Get internationalisation settings from config
        // ClientFence core patch (0.8.9 port): a valid recipient locale takes precedence over browser detection.
        if (empty($locale) || !Locales::exists($locale)) {
            $locale = i18n::getActiveLocale($this->di['request'], true, $this->di['cookie_queue']);
        }
        $timezone ??= $this->resolveTimezoneForActiveUser();
        $dateFormat = strtoupper((string) Config::getProperty('i18n.date_format', 'MEDIUM'));
        $timeFormat = strtoupper((string) Config::getProperty('i18n.time_format', 'SHORT'));
        $dateTimePattern = Config::getProperty('i18n.datetime_pattern');

        // Create Twig environment with ArrayLoader
        $loader = new ArrayLoader();
        $twig = new Environment($loader, $this->baseConfig);

        $decimalDigits = $this->getDefaultCurrencyFractionDigits();

        $twig->getExtension(CoreExtension::class)->setNumberFormat($decimalDigits, '.', '');
        $twig->getExtension(CoreExtension::class)->setTimezone($timezone);

        // Add only essential extensions for email templates
        $twig->addExtension(new StringLoaderExtension());
        $twig->addExtension(new MarkdownExtension());

        // Intl extension for date/currency formatting
        $dateFormatter = new \IntlDateFormatter(
            $locale,
            constant("\IntlDateFormatter::$dateFormat"),
            constant("\IntlDateFormatter::$timeFormat"),
            $timezone,
            null,
            $dateTimePattern
        );
        $twig->addExtension(new IntlExtension($dateFormatter));
        // ClientFence core patch (CF-403): the site's date format (RtlDateExtension, without isolates).
        $twig->addExtension(new RtlDateExtension($locale, false, (string) RtlDateExtension::datePattern()));

        // FOSSBilling extensions for email-specific filters
        $twig->addExtension(new AttributeExtension(ClientFenceExtension::class));
        $twig->addExtension(new AttributeExtension(LegacyExtension::class));

        // Minimal runtime loader for email environment only
        $runtimeLoader = new readonly class($this->di) implements RuntimeLoaderInterface {
            public function __construct(private \Pimple\Container $di)
            {
            }

            public function load($class)
            {
                return match ($class) {
                    // ClientFence core patch (CF-575): a single line break shows as in the editor (markdown_to_html).
                    MarkdownRuntime::class => new MarkdownRuntime(new ClientFenceMarkdown($this->di, hardBreaks: true)),
                    ClientFenceExtension::class => new ClientFenceExtension($this->di),
                    LegacyExtension::class => new LegacyExtension($this->di),
                    default => null,
                };
            }
        };
        $twig->addRuntimeLoader($runtimeLoader);

        // Add sandbox extension with policy, enabled globally
        $policy = EmailPolicy::create();
        $sandbox = new SandboxExtension($policy, true);
        $twig->addExtension($sandbox);

        // Add minimal globals needed for email templates
        // Convert guest to array to prevent object method access in sandbox
        $apiGuest = $this->di['api_guest'];
        // ClientFence core patch (GitHub #51): the company name and address in the email's language.
        $company = $apiGuest->system_company(['locale' => $locale]);
        // ClientFence core patch: a signature of the email's site (already in $company: System\Service::getCompany()) comes before the Email settings' one.
        $identity = \ClientFence\Site::presentation($this->di);
        $siteSignature = array_key_exists('signature', ($identity['company_locales'][$locale] ?? []) + ($identity['company'] ?? []));
        $twig->addGlobal('guest', [
            'system_company' => $company,
            // ClientFence core patch (forum #181): the email signature, or the company one it falls back to, in the email's language.
            'system_email' => $siteSignature
                ? ['signature' => self::signature((string) ($company['signature'] ?? ''))]
                : $this->getEmailSettingsForTemplates((string) ($company['signature'] ?? ''), $locale),
        ]);
        $twig->addGlobal('default_currency', $this->getDefaultCurrencyCode());
        $twig->addGlobal('ClientFenceVersion', Version::CLIENTFENCE);
        // ClientFence core patch: the email's language and direction for <html lang dir> (de_DE -> de-DE).
        $twig->addGlobal('locale', str_replace('_', '-', $locale));
        $twig->addGlobal('dir', RtlDateExtension::isRtl($locale) ? 'rtl' : 'ltr');

        return $twig;
    }

    /**
     * @return array{signature: Markup}
     */
    private function getEmailSettingsForTemplates(string $companySignature, ?string $locale): array
    {
        $emailConfig = $this->di['mod']('email')->getConfig();
        $signature = trim((string) \ClientFence\i18n::text($emailConfig, 'signature', $locale));

        if ($signature === '') {
            $signature = $companySignature;
        }

        return [
            'signature' => self::signature($signature),
        ];
    }

    /**
     * ClientFence core patch (CF-421): the signature's safe HTML, its typed line breaks shown as line breaks (the
     * templates print it in one paragraph, saved copies included); one with its own line or block tags stays as written.
     */
    private static function signature(string $signature): Markup
    {
        $html = Tools::sanitizeContent($signature);

        return new Markup(preg_match('/<(br|p|div|ul|ol|table|h[1-6])\b/i', $html) === 1 ? $html : nl2br($html, false), 'UTF-8');
    }

    public function createAdapterEnvironment(): Environment
    {
        if ($this->adapterEnvironment !== null) {
            return $this->adapterEnvironment;
        }

        $twig = $this->createSandboxedFragmentEnvironment(AdapterPolicy::create());

        $apiGuest = $this->di['api_guest'];
        $twig->addGlobal('guest', [
            'system_company' => $apiGuest->system_company(),
        ]);

        $this->adapterEnvironment = $twig;

        return $twig;
    }

    public function createThemeSettingsEnvironment(): Environment
    {
        if ($this->themeSettingsEnvironment !== null) {
            return $this->themeSettingsEnvironment;
        }

        $twig = $this->createSandboxedFragmentEnvironment(AdapterPolicy::create());

        $this->themeSettingsEnvironment = $twig;

        return $twig;
    }

    private function createSandboxedFragmentEnvironment(SecurityPolicyInterface $policy): Environment
    {
        $locale = i18n::getActiveLocale($this->di['request'], true, $this->di['cookie_queue']);
        $timezone = Config::getProperty('i18n.timezone', 'UTC');
        $dateFormat = strtoupper((string) Config::getProperty('i18n.date_format', 'MEDIUM'));
        $timeFormat = strtoupper((string) Config::getProperty('i18n.time_format', 'SHORT'));
        $dateTimePattern = Config::getProperty('i18n.datetime_pattern');

        $twig = new Environment(new ArrayLoader(), $this->baseConfig);

        $decimalDigits = $this->getDefaultCurrencyFractionDigits();

        $twig->getExtension(CoreExtension::class)->setNumberFormat($decimalDigits, '.', '');
        $twig->getExtension(CoreExtension::class)->setTimezone($timezone);
        $twig->addExtension(new StringLoaderExtension());

        $dateFormatter = new \IntlDateFormatter(
            $locale,
            constant("\IntlDateFormatter::$dateFormat"),
            constant("\IntlDateFormatter::$timeFormat"),
            $timezone,
            null,
            $dateTimePattern
        );
        $twig->addExtension(new IntlExtension($dateFormatter));
        // ClientFence core patch (CF-403): the site's date format (RtlDateExtension, without isolates).
        $twig->addExtension(new RtlDateExtension($locale, false, (string) RtlDateExtension::datePattern()));
        $twig->addExtension(new AttributeExtension(ClientFenceExtension::class));
        $twig->addExtension(new AttributeExtension(LegacyExtension::class));
        $twig->addRuntimeLoader($this->createSandboxedFragmentRuntimeLoader());
        $twig->addExtension(new SandboxExtension($policy, true));
        $twig->addGlobal('ClientFenceVersion', Version::CLIENTFENCE);

        return $twig;
    }

    private function createSandboxedFragmentRuntimeLoader(): RuntimeLoaderInterface
    {
        return new readonly class($this->di) implements RuntimeLoaderInterface {
            public function __construct(private \Pimple\Container $di)
            {
            }

            public function load($class)
            {
                return match ($class) {
                    ClientFenceExtension::class => new ClientFenceExtension($this->di),
                    LegacyExtension::class => new LegacyExtension($this->di),
                    default => null,
                };
            }
        };
    }

    private function configureRuntimeLoaders(Environment $twig): void
    {
        $runtimeLoader = new readonly class($this->di) implements RuntimeLoaderInterface {
            public function __construct(private \Pimple\Container $di)
            {
            }

            public function load($class)
            {
                return match ($class) {
                    // ClientFence core patch (CF-575): a single line break shows as in the editor (markdown_to_html).
                    MarkdownRuntime::class => new MarkdownRuntime(new ClientFenceMarkdown($this->di, hardBreaks: true)),
                    ApiExtension::class => new ApiExtension($this->di),
                    ClientFenceExtension::class => new ClientFenceExtension($this->di),
                    LegacyExtension::class => new LegacyExtension($this->di),
                    default => null,
                };
            }
        };

        $twig->addRuntimeLoader($runtimeLoader);
    }

    private function configureGlobals(Environment $twig): void
    {
        if (!$this->di->offsetExists('request') || !$this->di['request'] instanceof \Symfony\Component\HttpFoundation\Request) {
            throw new \LogicException('TwigFactory requires a Symfony request in the container.');
        }

        $csrfToken = $this->getCsrfToken();
        $request = $this->di['request'];
        $requestData = $request->query->all();
        unset($requestData['_url']);

        $requestQuery = $requestData;
        $requestPath = \ClientFence\Url::normalizeLinkPath(RequestFactory::getRoutePath($request));
        $requestHasFilters = count(array_diff_key($requestData, [
            'page' => true,
            'search' => true,
        ])) > 0;

        if ($request->isXmlHttpRequest()) {
            $requestData['ajax'] = true;
        }

        $twig->addGlobal('default_currency', $this->getDefaultCurrencyCode());

        $twig->addGlobal('CSRFToken', $csrfToken);
        $twig->addGlobal('flashes', $this->di['session']->get('flashes') ?? []);
        $twig->addGlobal('request', new RequestDataView($requestData));
        $twig->addGlobal('request_query', $requestQuery);
        $twig->addGlobal('request_path', $requestPath);
        $twig->addGlobal('request_has_filters', $requestHasFilters);
        $twig->addGlobal('guest', $this->di['api_guest']);
        $twig->addGlobal('ClientFenceVersion', Version::CLIENTFENCE);
        // ClientFence core patch: the script policy nonce, on every script tag of the themes.
        $twig->addGlobal('csp_nonce', \ClientFence\Csp::nonce());
    }

    /**
     * ClientFence core patch: a sign-in returns only to an address of its own area: a client page that asked for a
     * sign-in must not send the next staff sign-in to that path under the admin prefix (a 404), nor the reverse.
     */
    public static function redirectUri(\Pimple\Container $di, AppArea $area): ?string
    {
        $session = $di['session'];
        $uri = $session->get('redirect_uri');
        $from = $session->get('redirect_area');

        return empty($uri) || ($from !== null && $from !== $area->value) ? null : $uri;
    }

    private function getDefaultCurrencyCode(): ?string
    {
        if (!$this->di->offsetExists('em')) {
            return null;
        }

        try {
            $repository = $this->di['em']->getRepository(Currency::class);
            $currency = $repository->findDefault();
        } catch (\Doctrine\DBAL\Exception) {
            // The currency table may not have the latest columns yet if pending
            // database patches have not been applied. Number formatting falls
            // back to its default rather than breaking every page render.
            return null;
        }

        return $currency instanceof Currency ? $currency->getCode() : null;
    }

    private function getDefaultCurrencyFractionDigits(): int
    {
        // Symfony's intl component reads gzipped data maps and throws without zlib.
        if (!extension_loaded('zlib')) {
            return 2;
        }

        $code = $this->getDefaultCurrencyCode();

        if ($code !== null && Currencies::exists($code)) {
            return Currencies::getFractionDigits($code);
        }

        return 2;
    }

    /**
     * Set the CSRF cookie for the double-submit pattern.
     * Should only be called in browser-facing contexts (admin/client page loads).
     */
    public function configureCsrf(): void
    {
        $csrfToken = $this->getCsrfToken();
        $request = $this->di['request'];
        $secure = $request->isSecure();
        $this->di['cookie_queue']->queue(
            CookieNames::CSRF,
            $csrfToken,
            0,
            '/',
            null,
            $secure,
            false,
            'Strict',
        );

        if ($request->cookies->has(CookieNames::LEGACY_CSRF)) {
            $this->di['cookie_queue']->queue(
                CookieNames::LEGACY_CSRF,
                '',
                time() - 3600,
                '/',
                null,
                $secure,
                false,
                'Strict',
            );
        }
    }

    private function getCsrfToken(): string
    {
        $session = $this->di['session'];
        $csrfToken = $session->get('csrf_token');
        if (empty($csrfToken)) {
            $csrfToken = bin2hex(random_bytes(32));
            $session->set('csrf_token', $csrfToken);
        }

        return $csrfToken;
    }

    private function configureDebugging(Environment $twig, StandardDebugBar $debugBar): void
    {
        if (\ClientFence\Environment::isDevelopment()) {
            $profile = new Profile();
            $twig->addExtension(new ProfilerExtension($profile));
            $collector = new NamespacedTwigProfileCollector($profile);
            if (!$debugBar->hasCollector($collector->getName())) {
                $debugBar->addCollector($collector);
            }
        }

        $twig->addExtension(new AttributeExtension(DebugBarExtension::class));
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([
            DebugBarExtension::class => fn (): DebugBarExtension => new DebugBarExtension($debugBar),
        ]));
    }
}
