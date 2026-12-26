<?php

declare(strict_types=1);

/**
 * ClientFence: the settings the admin Ctrl+K search finds (clientfence/settings_index). Every
 * extension settings page and the standalone settings in PAGES, with their tabs, section titles
 * and field labels, so an option is found by its own name and the search opens its page and tab.
 *
 * settings-index.json is built from the templates by tools/build-settings-index.php; a unit test
 * fails when it is out of date. A module added after the release is read from its own templates
 * when switched on (added()). WORDS adds the short words people search for (2FA, SMTP…).
 */

namespace ClientFence\Mod\Clientfence;

final class SettingsIndex
{
    public const FILE = __DIR__ . '/settings-index.json';

    /** Standalone pages: template => [module, address, the permissions ("module.key") the page needs to render, its menu name]. */
    private const PAGES = [
        'mod_servicedomain_index.html.twig' => ['servicedomain', 'servicedomain', ['servicedomain.manage_tlds', 'servicedomain.manage_registrars'], 'Domain Registration'],
        'mod_servicehosting_index.html.twig' => ['servicehosting', 'servicehosting', ['servicehosting.view_servers'], 'Hosting Plans and Servers'],
        'mod_invoice_tax.html.twig' => ['invoice', 'invoice/tax', ['invoice.manage_tax'], 'Tax Rules'],
        'mod_invoice_gateways.html.twig' => ['invoice', 'invoice/gateways', ['invoice.manage_gateways'], 'Payment Gateways'],
        'mod_system_update.html.twig' => ['system', 'system/update', ['system.view'], 'Update ClientFence'],
    ];

    /** The permission a page or tab needs besides those of its module: the system settings it shows. */
    private const ALSO_NEEDS = [
        'invoice' => 'system.manage_settings',
        'servicedomain#tab-nameservers' => 'system.manage_settings',
        'servicedomain#tab-contacts' => 'system.manage_settings',
        'servicedomain#tab-sync' => 'system.manage_settings',
    ];

    /** Extra search words, by module or standalone address, optionally followed by "#tab". */
    public const WORDS = [
        'security#tab-signin' => '2FA two-factor MFA OTP PIN login lockout country countries GeoIP IP allowed IPs whitelist forgot password reset passkey WebAuthn FIDO FIDO2 biometric fingerprint Face ID Touch ID Windows Hello passwordless TOTP authenticator YubiKey',
        'security#tab-proxies' => 'Cloudflare proxy reverse proxy load balancer X-Forwarded-For CF-Connecting-IP real IP visitor IP VPN hosting data centre datacenter ASN fraud CDN',
        'security#tab-access' => 'whitelist allow list rate limit API IP restriction allowlist CIDR',
        'security#tab-sessions' => 'session fingerprint hijacking cookie IP check',
        'security#tab-apilog' => 'API log request log audit trail webhook IPN callback gateway notice',
        'system#tab-index' => 'IBAN',
        'system#company-legal' => 'TOS',
        'system#tab-cache' => 'Redis Memcached flush clear',
        'system#tab-backups' => 'backup dump SFTP FTP S3 cloud R2 B2 Wasabi Bunny Google Drive OneDrive Backblaze AWS Amazon',
        'system#tab-database' => 'database tables size optimize clean-up cleanup prune logs',
        'system#tab-health' => 'health status check problems',
        'system#tab-licences' => 'license licence ban',
        'system#tab-maintenance' => '503',
        'system#tab-whmcs' => 'import migrate migration Upmind Blesta ClientExec FOSSBilling Paymenter HostFact',
        'system#tab-localization' => 'language locale translation',
        'system/update' => 'release channel stable automatic update checks',
        'activity' => 'audit logs',
        'antispam' => 'captcha reCAPTCHA hCaptcha Turnstile spam bots honeypot block IP ban banned email domain phone blacklist CIDR blocklist denylist tempmail',
        'email' => 'SMTP mail sendmail mailer sender DKIM',
        'email#tab-chat' => 'Slack Discord Google Chat Telegram webhook bot chat notifications',
        'email#tab-email' => 'Gmail Outlook Microsoft Office 365',
        'email#tab-queue' => 'outbox',
        'invoice' => 'tax VAT invoice number prefix due Xero FreeAgent QuickBooks QBO wallet autopay',
        'invoice/tax' => 'VAT GST sales tax VIES',
        'invoice/gateways' => 'Stripe PayPal Mollie GoCardless CCAvenue eWAY PayTabs PayU bank transfer',
        'staff' => 'admin team',
        'staff#tab-groups' => 'roles permissions RBAC',
        'cron' => 'scheduled tasks cron job',
        'currency' => 'exchange rate money',
        'currency#tab-api-settings' => 'ExchangeRate-API Currency Data API currencylayer APILayer FX forex',
        'client' => 'sign-up signup registration register OAuth OIDC SSO',
        'client#tab-privacy' => 'export anonymize erasure unsubscribe',
        'client#tab-affiliates' => 'affiliate affiliates referral referrals commission payout partner',
        'client#tab-id-documents' => 'ID identity verification verify passport KYC document',
        'formbuilder' => 'formbuilder checkout',
        'order#tab-index' => 'renewals cancellations suspensions',
        'order#tab-fraud-check' => 'fraud MaxMind minFraud FraudLabs risk score',
        'redirect' => '301 302 forwarding',
        'seo' => 'GSC sitemap IndexNow Yandex',
        'servicedomain' => 'domain registration',
        'servicedomain#tab-tlds' => 'TLD EPP auth code transfer renewal',
        'servicedomain#tab-registrars' => 'WHOIS RDAP privacy CentralNic Reseller RRPproxy HEXONET ConnectReseller Dynadot Enom InternetBS INWX Namecheap NameSilo NetEarthOne Nominet Openprovider OpenSRS Tucows OVHcloud Porkbun Realtime Register Resell.biz ResellerClub ResellerID Spaceship Subreg.CZ Synergy Wholesale WebHosting|4U Webhosting4u',
        'servicedomain#tab-nameservers' => 'nameserver nameservers NS DNS',
        'servicedomain#tab-contacts' => 'registrant WHOIS',
        'servicedomain#tab-sync' => 'expiration transfer tracking',
        'servicehosting#tab-servers' => 'control panel CWP CyberPanel Dashmox DirectAdmin Enhance Hestia HestiaCP NovaPanel OpenPanel Plesk WHM cPanel',
        'servicehosting#tab-plans' => 'package quota bandwidth',
        'support#tab-index' => 'FAQ autoresponder',
        'support#tab-escalation' => 'SLA',
        'support#tab-network' => 'outage',
        'theme' => 'skin appearance',
    ];

    /**
     * Reads every module's settings templates under $modules (src/modules), or only those of the modules in $only.
     *
     * @param list<string>|null $only
     *
     * @return list<array{mod: string, tab: string, kind: string, label: string, address?: string}>
     */
    public static function build(string $modules, ?array $only = null): array
    {
        $templates = [];
        foreach (glob($modules . '/*/templates/admin/*.html.twig') ?: [] as $file) {
            $templates[basename($file)] = $file;
        }
        ksort($templates);
        $entries = [];
        foreach ($templates as $name => $file) {
            if (preg_match('/\Amod_([a-z0-9]+)_settings\.html\.twig\z/', $name, $m) === 1 && ($only === null || in_array($m[1], $only, true))) {
                self::read($file, $m[1], '', $templates, $entries, []);
            }
        }
        foreach (self::PAGES as $name => [$mod, $address]) {
            if (!isset($templates[$name]) || ($only !== null && !in_array($mod, $only, true))) {
                continue;
            }
            $page = [];
            self::read($templates[$name], $mod, '', $templates, $page, []);
            foreach ($page as $entry) {
                $entries[] = $entry + ['address' => $address];
            }
        }
        $unique = [];
        foreach ($entries as $entry) {
            $unique[implode("\0", $entry)] = $entry;
        }

        return array_values($unique);
    }

    /**
     * The entries a staff member may open, in their language: label, kind (tab, section, field),
     * page and tab names, extra words and the address (relative to the admin area).
     *
     * @return list<array{label: string, kind: string, page: string, tab: string, words: string, url: string, badge?: string}>
     */
    public static function forAdmin(\Pimple\Container $di, string $modules = PATH_MODS): array
    {
        $entries = json_decode((string) @file_get_contents(self::FILE), true);
        if (!is_array($entries)) {
            return [];
        }
        $entries = [...$entries, ...self::added($di, $modules, array_column($entries, 'mod'))];
        $extension = $di['mod_service']('extension');
        $pages = [];
        // A module's manifest "badge" (a short tag), shown next to its results.
        $badges = [];
        $tabs = [];
        foreach ($entries as $entry) {
            if ($entry['kind'] === 'tab') {
                $tabs[($entry['address'] ?? $entry['mod']) . '#' . $entry['tab']] ??= $entry['label'];
            }
        }
        $out = [];
        foreach ($entries as $entry) {
            $mod = $entry['mod'];
            $key = $entry['address'] ?? $mod;
            if (!array_key_exists($key, $pages)) {
                try {
                    $pages[$key] = null;
                    if ($extension->isExtensionActive('mod', $mod)) {
                        if (isset($entry['address'])) {
                            // A standalone page asks what its own lists need, not the module's manage_settings.
                            foreach (array_column(self::PAGES, 2, 1)[$key] as $permission) {
                                $di['mod_service']('staff')->checkPermissionsAndThrowException(...explode('.', $permission, 2));
                            }
                        } else {
                            $extension->hasManagePermission($mod);
                        }
                        $manifest = $di['mod']($mod)->getManifest();
                        $pages[$key] = __trans((string) ($manifest['name'] ?? ucfirst($mod)));
                        $badges[$mod] = is_string($manifest['badge'] ?? null) ? $manifest['badge'] : '';
                    }
                } catch (\Throwable) {
                    $pages[$key] = null;
                }
            }
            if ($pages[$key] === null) {
                continue;
            }
            $tab = $entry['tab'];
            $tabKey = $key . '#' . $tab;
            $needs = self::ALSO_NEEDS[$key] ?? self::ALSO_NEEDS[$tabKey] ?? null;
            if ($needs !== null && !$di['mod_service']('staff')->hasPermission(null, ...explode('.', $needs, 2))) {
                continue;
            }
            // A standalone page is named as in the menu; its module's name stays findable as a word ("system update").
            $menu = isset($entry['address']) ? __trans(array_column(self::PAGES, 3, 1)[$key]) : null;
            $out[] = [
                'label' => __trans($entry['label']),
                'kind' => $entry['kind'],
                'page' => $menu ?? $pages[$key],
                'tab' => $entry['kind'] !== 'tab' && isset($tabs[$tabKey]) ? __trans($tabs[$tabKey]) : '',
                'words' => trim((self::WORDS[$key] ?? '') . ' ' . (self::WORDS[$tabKey] ?? '') . ($menu !== null ? ' ' . $pages[$key] : '')),
                'url' => ($entry['address'] ?? 'extension/settings/' . $mod) . ($tab !== '' ? '#' . $tab : ''),
            ] + ($badges[$mod] !== '' ? ['badge' => $badges[$mod]] : []);
        }

        return $out;
    }

    /**
     * The settings of switched-on modules that settings-index.json does not know (added after the release), read from
     * their templates and kept in the cache until one of them or ClientFence changes version.
     *
     * @param list<string> $known
     *
     * @return list<array{mod: string, tab: string, kind: string, label: string}>
     */
    private static function added(\Pimple\Container $di, string $modules, array $known): array
    {
        $extension = $di['mod_service']('extension');
        $versions = [];
        foreach (glob($modules . '/*/templates/admin/mod_*_settings.html.twig') ?: [] as $file) {
            if (preg_match('/\Amod_([a-z0-9]+)_settings\.html\.twig\z/', basename($file), $m) === 1 && !in_array($m[1], $known, true)
                && $extension->isExtensionActive('mod', $m[1])) {
                try {
                    $versions[$m[1]] = (string) ($di['mod']($m[1])->getManifest()['version'] ?? '');
                } catch (\Throwable) {
                    // A broken manifest leaves out only that module, as in forAdmin().
                }
            }
        }
        if ($versions === []) {
            return [];
        }
        ksort($versions);

        return $di['cache']->get('settings_index.' . md5(\ClientFence\Version::CLIENTFENCE . json_encode($versions)), fn (): array => self::build($modules, array_keys($versions)));
    }

    /**
     * Walks one template in document order: tab links, tab panes (the tab of what is inside),
     * section titles, field labels and included templates (read inside the tab they are in).
     * Labels in a pop-up (modal: new records) or a search form (method get: list filters) are
     * not settings and are left out.
     */
    private static function read(string $file, string $mod, string $tab, array $templates, array &$entries, array $seen, bool $skip = false): void
    {
        if (in_array($file, $seen, true)) {
            return;
        }
        $seen[] = $file;
        $source = (string) file_get_contents($file);
        $label = '\{\{\s*\'(?<%s>(?:[^\'\\\\]|\\\\.)*)\'\s*\|\s*trans\s*\}\}';
        $pattern = '/(?<tablink><(?:a|button)\b[^>]*data-bs-toggle="tab"[^>]*>\s*(?:<[^>{]+>\s*)*' . sprintf($label, 'tabtext') . ')'
            . '|(?<include>(?:\{%-?\s*include\s+|\{\{-?\s*include\(\s*)[\'"](?<file>[a-z0-9_]+\.html\.twig)[\'"])'
            . '|(?<label><(?<tag>label|span|div|h[1-6])\b[^>]*class="[^"]*\b(?<class>form-label|form-check-label|col-form-label|card-title|bf-h)\b[^"]*"[^>]*>\s*' . sprintf($label, 'text') . ')'
            . '|(?<open><(?<opentag>div|form)\b[^>]*>)|(?<close><\/(?:div|form)\s*>)/s';
        preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        // Open <div> and <form> elements: [tab or null, whether labels inside are left out].
        $stack = [];
        foreach ($matches as $m) {
            [$here, $hidden] = $stack === [] ? [$tab, $skip] : end($stack);
            if ($m['tablink'] !== null) {
                $id = self::targetId($m['tablink']);
                if ($id !== null && !$hidden) {
                    self::add($entries, $mod, $id, 'tab', $m['tabtext']);
                }
            } elseif ($m['include'] !== null) {
                if (isset($templates[$m['file']])) {
                    self::read($templates[$m['file']], $mod, $here, $templates, $entries, $seen, $hidden);
                }
            } elseif ($m['label'] !== null) {
                if (!$hidden) {
                    // A page title (bf-h, the redesign's heading) is a section too.
                    self::add($entries, $mod, $here, in_array($m['class'], ['card-title', 'bf-h'], true) ? 'section' : 'field', $m['text']);
                }
                if ($m['tag'] === 'div') {
                    $stack[] = [$here, $hidden];
                }
            } elseif ($m['open'] !== null) {
                $tag = $m['open'];
                if (preg_match('/\bclass="[^"]*\btab-pane\b/', $tag) === 1 && preg_match('/\bid="([A-Za-z][\w-]*)"/', $tag, $id) === 1) {
                    $here = $id[1];
                }
                $hidden = $hidden || preg_match('/\bclass="[^"]*\bmodal\b/', $tag) === 1
                    || ($m['opentag'] === 'form' && preg_match('/\bmethod="get"/i', $tag) === 1);
                $stack[] = [$here, $hidden];
            } elseif ($m['close'] !== null) {
                array_pop($stack);
            }
        }
    }

    private static function targetId(string $tag): ?string
    {
        return preg_match('/\b(?:href|data-bs-target)="#([A-Za-z][\w-]*)"/', $tag, $m) === 1 ? $m[1] : null;
    }

    /** A label with a placeholder (%name% or :name) reads wrong on its own and is left out. */
    private static function add(array &$entries, string $mod, string $tab, string $kind, string $label): void
    {
        $label = stripcslashes($label);
        if ($label === '' || preg_match('/%\w+%|:[a-z_]+/', $label) === 1) {
            return;
        }
        $entries[] = ['mod' => $mod, 'tab' => $tab, 'kind' => $kind, 'label' => $label];
    }
}
