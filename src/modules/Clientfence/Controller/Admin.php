<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence\Controller;

use ClientFence\Mod\Clientfence\Backups;
use ClientFence\Mod\Clientfence\Branding;
use ClientFence\Mod\Clientfence\CloudBackups;
use ClientFence\Mod\Clientfence\Customized;
use ClientFence\Mod\Clientfence\Health;
use ClientFence\Mod\Clientfence\Setup;
use ClientFence\Mod\Clientfence\Whmcs\Csv;
use ClientFence\Mod\Clientfence\Whmcs\Import;
use ClientFence\Mod\Clientfence\Whmcs\Run;

/**
 * Admin area pages of the ClientFence module: System health (Health.php) and Database backups
 * (Backups.php), both tabs of System > Settings > System (core patch in mod_system_settings),
 * not in the menu; their old addresses open the tabs. Payment receipts are
 * Invoice module pages, ticket attachments Support module pages.
 */
class Admin implements \ClientFence\InjectionAwareInterface
{
    /** The Pro Tools a teaser on the Pro page can open (?tool=), by the id of the paid module that brings each one. */
    private const PRO_TOOLS = ['tasks', 'reminders', 'bulkdomains', 'dnsproviders'];

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    /**
     * The Pro Tools menu group, which the paid modules fill (location protools). Super Administrators also see a
     * teaser for each tool whose module is not switched on; with no entries the group is not shown.
     */
    public function fetchNavigation(): array
    {
        $labels = [__trans('To-do tasks'), __trans('Reminders'), __trans('Bulk domain editor'), __trans('Import DNS zones')];
        $extension = $this->di['mod_service']('extension');
        $subpages = [];
        foreach ($this->isSuperAdmin() ? self::PRO_TOOLS : [] as $i => $id) {
            if (!$extension->isExtensionActive('mod', $id)) {
                $subpages[] = [
                    'location' => 'protools',
                    'label' => $labels[$i],
                    'index' => ($i + 1) * 100,
                    'uri' => $this->di['url']->adminLink('clientfence/pro', ['tool' => $id]),
                    'class' => '',
                    'badge' => 'Pro',
                ];
            }
        }

        return [
            'group' => [
                'index' => 590,
                'location' => 'protools',
                'label' => __trans('Pro Tools'),
                'class' => 'tool',
            ],
            'subpages' => $subpages,
        ];
    }

    public function register(\ClientFence\App &$app): void
    {
        $app->get('/clientfence/health', 'get_health', [], static::class);
        $app->get('/clientfence/backups', 'get_backups', [], static::class);
        $app->get('/clientfence/backups/download', 'get_backup_download', [], static::class);
        $app->get('/clientfence/backups/cloud-connect', 'get_cloud_connect', [], static::class);
        $app->get('/' . CloudBackups::CALLBACK, 'get_cloud_callback', [], static::class);
        $app->get('/clientfence/setup', 'get_setup', [], static::class);
        $app->get('/clientfence/pro', 'get_pro', [], static::class);
        $app->get('/clientfence/update/changed-files', 'get_changed_files', [], static::class);
        $app->get('/clientfence/import/plan-csv', 'get_import_plan_csv', [], static::class);
        $app->get('/clientfence/import/audit-csv', 'get_import_audit_csv', [], static::class);
    }

    /** @return array<string, string> code => "Name (CODE)" of the currencies in use today, by name */
    private static function currencyNames(): array
    {
        $names = [];
        foreach (\Symfony\Component\Intl\Currencies::getNames() as $code => $name) {
            // Old and fund codes (with a year or "fund" in the name) are left out.
            if (preg_match('/\(\d{4}|fund|\bunit\b/i', $name) !== 1) {
                $names[$code] = $name . ' (' . $code . ')';
            }
        }
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * The setup wizard (Setup.php): opens by itself on a new install's dashboard, and from
     * System → Settings on any site. Super Administrators only. Secrets are never sent back: the
     * page only says whether one is saved.
     */
    public function get_setup(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];
        if (!Setup::allowed($this->di)) {
            throw new \ClientFence\InformationException('Only Super Administrators can run the setup wizard.', null, 403);
        }
        $di = $this->di;
        $db = $di['em']->getConnection();
        $system = $di['mod_service']('system');
        $extension = $di['mod_service']('extension');
        $params = $system->getParams([]);
        $email = $extension->getConfig('mod_email');
        $antispam = $extension->getConfig('mod_antispam');
        $gateways = [];
        foreach ($db->fetchAllAssociative('SELECT id, gateway, enabled, config FROM pay_gateway ORDER BY id') as $row) {
            if (!isset($gateways[$row['gateway']])) {
                $config = json_decode((string) ($row['config'] ?? ''), true) ?: [];
                $gateways[$row['gateway']] = [
                    'enabled' => (bool) $row['enabled'],
                    'text' => (string) ($config['single'] ?? ''),
                    'email' => (string) ($config['email'] ?? ''),
                    'pub_key' => (string) ($config['pub_key'] ?? ''),
                    'secret_saved' => (string) ($config['api_key'] ?? '') !== '',
                    'webhook_saved' => (string) ($config['webhook_secret'] ?? '') !== '',
                    'webhook_url' => SYSTEM_URL . 'ipn.php?' . http_build_query(['gateway_id' => (int) $row['id']]),
                ];
            }
        }
        $provider = (string) ($antispam['captcha_provider'] ?? 'recaptcha_v2');
        $siteKeys = ['recaptcha_v2' => 'captcha_recaptcha_publickey', 'recaptcha_v3' => 'captcha_recaptcha_publickey', 'hcaptcha' => 'hcaptcha_site_key', 'turnstile' => 'turnstile_site_key'];
        $store = \ClientFence\Mod\Clientfence\Service::config($di);
        $company = $system->getCompany();
        $currency = (string) ($db->fetchOne('SELECT code FROM currency WHERE is_default = 1') ?: '');
        // The current currency is always offered, so the list never picks another one by itself.
        $currencies = self::currencyNames();
        if ($currency !== '' && !isset($currencies[$currency])) {
            $currencies = [$currency => $currency] + $currencies;
        }

        return $app->render('mod_clientfence_setup', [
            'setup' => [
                'pending' => Setup::pending($di),
                'speed' => Health::speed($di),
                'company' => $params,
                'timezone' => (string) \ClientFence\Config::getProperty('i18n.timezone', 'UTC'),
                'logo_url' => $company['logo_url'] ?? null,
                'logo_dark_url' => (string) ($params['company_logo_dark'] ?? '') !== '' ? $company['logo_url_dark'] : null,
                'logo_email_url' => (string) ($params['company_logo_email'] ?? '') !== '' ? $company['logo_url_email'] : null,
                'icon_url' => $company['favicon_url'] ?? null,
                'brand' => Branding::get($di),
                'brand_default' => Branding::DEFAULT_COLOR,
                'email' => [
                    'mailer' => (string) ($email['mailer'] ?? 'sendmail'),
                    'from_email' => (string) ($email['from_email'] ?? ''),
                    'from_name' => (string) ($email['from_name'] ?? ''),
                    'smtp_host' => (string) ($email['smtp_host'] ?? ''),
                    'smtp_port' => (string) ($email['smtp_port'] ?? ''),
                    'smtp_username' => (string) ($email['smtp_username'] ?? ''),
                    'password_saved' => (string) ($email['smtp_password'] ?? '') !== '',
                ],
                'gateways' => $gateways,
                'currency' => $currency,
                'currency_changeable' => Setup::currencyChangeable($di),
                'currencies' => $currencies,
                'captcha' => [
                    'enabled' => (string) ($antispam['captcha_enabled'] ?? '') === '1',
                    'provider' => $provider,
                    'site_key' => (string) ($antispam[$siteKeys[$provider] ?? 'captcha_recaptcha_publickey'] ?? ''),
                ],
                'store_mode' => (string) $store['store_mode'],
                'store_testers_group' => (string) $store['store_testers_group'],
                'groups' => $db->fetchAllKeyValue('SELECT id, title FROM client_group ORDER BY title'),
                'site_url' => rtrim(\ClientFence\Site::current($di)->url, '/'),
                'admin_path' => (string) \ClientFence\Config::getProperty('admin_area_prefix', '/admin'),
                'admin_path_default' => Health::isDefaultAdminPath((string) \ClientFence\Config::getProperty('admin_area_prefix', '/admin')),
                'products' => (int) $db->fetchOne('SELECT COUNT(*) FROM product WHERE is_addon = 0'),
            ],
        ]);
    }

    /**
     * The paid plans page (Pro.php): the licence key, its check and the paid modules. Super Administrators only.
     * A Pro Tools teaser (?tool=) puts that tool on top.
     */
    public function get_pro(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];
        if (!$this->isSuperAdmin()) {
            throw new \ClientFence\InformationException('Only Super Administrators can manage ClientFence Pro.', null, 403);
        }
        $tool = $this->di['request']->query->all()['tool'] ?? null; // all(): an array value is ignored, not an error page

        return $app->render('mod_clientfence_pro', [
            'pro' => (new \ClientFence\Mod\Clientfence\Pro($this->di))->view(),
            'pro_tool' => in_array($tool, self::PRO_TOOLS, true) ? $tool : null,
        ]);
    }

    /**
     * System health lives in the "System Health" tab of System > Settings > System; this address
     * (dashboard card, alert email) opens it. `show` (bad, warn, ok) jumps to that list.
     */
    public function get_health(\ClientFence\App $app): \Symfony\Component\HttpFoundation\Response
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('staff')->checkPermissionsAndThrowException('system', 'manage_settings');
        $show = $this->di['request']->query->get('show');
        $query = in_array($show, ['bad', 'warn', 'ok'], true) ? ['health' => $show] : [];

        return $app->redirectUrl($this->di['url']->adminLink('extension/settings/system', $query) . '#tab-health');
    }

    /**
     * Database backups live in the "Backups" tab of System > Settings > System; this
     * address (health check, emails) opens it. Super Administrators only.
     */
    public function get_backups(\ClientFence\App $app): \Symfony\Component\HttpFoundation\Response
    {
        $this->requireSuperAdmin();

        return $app->redirectUrl($this->di['url']->adminLink('extension/settings/system') . '#tab-backups');
    }

    /** The cloud storage card's Connect link: on to Google's or Microsoft's sign-in (CloudBackups::connectUrl()). */
    public function get_cloud_connect(\ClientFence\App $app): \Symfony\Component\HttpFoundation\Response
    {
        $this->requireSuperAdmin();
        $token = $this->di['request']->query->get('CSRFToken');
        $session = $this->di['session']->get('csrf_token');
        if (!is_string($token) || !is_string($session) || $session === '' || !hash_equals($session, $token)) {
            throw new \ClientFence\InformationException('CSRF token invalid', null, 403);
        }

        return $app->redirectUrl(CloudBackups::connectUrl($this->di));
    }

    /** Google or Microsoft sent staff back here (after the index.php hop that carries the session): tokens saved. */
    public function get_cloud_callback(\ClientFence\App $app): \Symfony\Component\HttpFoundation\Response
    {
        $this->requireSuperAdmin();
        CloudBackups::finishConnect($this->di, $this->di['request']->query->all());

        return $this->get_backups($app);
    }

    /**
     * Sends a backup kept on this server (?file=), or makes one and sends it (WHMCS: download from
     * Database Status), removing that file at once.
     */
    public function get_backup_download(\ClientFence\App $app): never
    {
        $this->requireSuperAdmin();
        // A link from another site must not make dumps: the page's link carries the CSRF token.
        $token = $this->di['request']->query->get('CSRFToken');
        $session = $this->di['session']->get('csrf_token');
        if (!is_string($token) || !is_string($session) || $session === '' || !hash_equals($session, $token)) {
            throw new \ClientFence\InformationException('CSRF token invalid', null, 403);
        }
        @set_time_limit(0);
        // A backup kept on this server (?file=), or a new one made for this download.
        $kept = $this->di['request']->query->get('file');
        if (is_string($kept) && $kept !== '') {
            $file = Backups::localPath($kept) ?? throw new \ClientFence\InformationException('Backup not found.', null, 404);
            $name = $kept;
            $temporary = false;
        } else {
            // The file is removed even when the browser goes away mid-download.
            ignore_user_abort(true);
            [$file, $name] = Backups::make($this->di);
            $temporary = true;
            register_shutdown_function(static function () use ($file): void {
                if (is_file($file)) {
                    @unlink($file);
                }
            });
        }
        $this->di['logger']->info('ClientFence: database backup %s downloaded by staff', $name);
        try {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Content-Length: ' . (string) filesize($file));
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            readfile($file);
        } finally {
            if ($temporary) {
                @unlink($file);
            }
        }
        exit;
    }

    /** System → Update: a zip of the release files changed on this site (Customized.php). */
    public function get_changed_files(\ClientFence\App $app): never
    {
        $this->di['is_admin_logged'];
        if (!$this->di['mod_service']('staff')->hasPermission($this->di['loggedin_admin'], 'system', 'system_update')) {
            throw new \ClientFence\InformationException('You do not have permission to perform this action', null, 403);
        }
        $token = $this->di['request']->query->get('CSRFToken');
        $session = $this->di['session']->get('csrf_token');
        if (!is_string($token) || !is_string($session) || $session === '' || !hash_equals($session, $token)) {
            throw new \ClientFence\InformationException('CSRF token invalid', null, 403);
        }
        @set_time_limit(0);
        ignore_user_abort(true);
        $file = Customized::zip();
        register_shutdown_function(static function () use ($file): void {
            if (is_file($file)) {
                @unlink($file);
            }
        });
        try {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="clientfence-' . preg_replace('/[^A-Za-z0-9._-]/', '_', \ClientFence\Version::CLIENTFENCE) . '-changed-files.zip"');
            header('Content-Length: ' . (string) filesize($file));
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            readfile($file);
        } finally {
            @unlink($file);
        }
        exit;
    }

    /** The Migration tab's "Download CSV": the saved import plan and the server checks (Whmcs/Csv.php). */
    public function get_import_plan_csv(\ClientFence\App $app): never
    {
        $this->requireImporter();
        $plan = Import::state($this->di, Import::PLAN) ?? throw new \ClientFence\InformationException('Make the plan first.', null, 404);
        $system = Import::system(Import::settings($this->di));

        $this->sendCsv(Csv::name('plan', $system), static function ($out) use ($plan, $system): void {
            Csv::plan(Import::shown($plan), $system, $out);
        });
    }

    /** The Migration tab's "Download audit CSV": the check against the source, every warning and the id map (Whmcs/Csv.php). */
    public function get_import_audit_csv(\ClientFence\App $app): never
    {
        $this->requireImporter();
        // As on the page: a run still going would give a map that is missing rows.
        if (!isset(Run::state($this->di)['finished_at'])) {
            throw new \ClientFence\InformationException('The import has not finished yet.', null, 404);
        }
        @set_time_limit(0);
        try {
            $verify = Run::verify($this->di);
        } catch (\Throwable) {
            // The source may be gone after the move; its error can name the database user and host, so it is not written.
            $verify = null;
        }
        $system = Import::system(Import::settings($this->di));
        $db = $this->di['em']->getConnection();

        $this->sendCsv(Csv::name('audit', $system), static function ($out) use ($db, $system, $verify): void {
            Csv::audit($db, $system, $verify, $out);
        });
    }

    /** The import's own check (Api\Admin whmcs_import_*: Super Administrators only), and the page's CSRF token. */
    private function requireImporter(): void
    {
        $this->di['is_admin_logged'];
        if (!$this->isSuperAdmin()) {
            throw new \ClientFence\InformationException('Only Super Administrators can import from WHMCS.', null, 403);
        }
        $token = $this->di['request']->query->get('CSRFToken');
        $session = $this->di['session']->get('csrf_token');
        if (!is_string($token) || !is_string($session) || $session === '' || !hash_equals($session, $token)) {
            throw new \ClientFence\InformationException('CSRF token invalid', null, 403);
        }
    }

    /** Streams a CSV straight to the browser (UTF-8 with a BOM, so Excel reads accents), then ends the request. */
    private function sendCsv(string $name, \Closure $write): never
    {
        @set_time_limit(0);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'w') ?: throw new \RuntimeException('The download could not be started.');
        fwrite($out, "\xEF\xBB\xBF");
        $write($out);
        fclose($out);
        exit;
    }

    private function requireSuperAdmin(): void
    {
        $this->di['is_admin_logged'];
        if (!$this->isSuperAdmin()) {
            throw new \ClientFence\InformationException('Only Super Administrators can manage database backups.', null, 403);
        }
    }

    private function isSuperAdmin(): bool
    {
        try {
            $admin = $this->di['loggedin_admin'];
            $id = is_object($admin) ? (int) ($admin->id ?? 0) : 0;

            return $id > 0 && $this->di['mod_service']('staff')->isSuperAdministrator($id);
        } catch (\Throwable) {
            return false;
        }
    }
}
