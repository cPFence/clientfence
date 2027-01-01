<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence;

use ClientFence\InformationException;
use ClientFence\Version;
use PhpZip\ZipFile;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The paid plans (System → Settings → Pro card, /clientfence/pro, Super Administrators only): the licence key, the
 * daily licence check and the install of the paid modules, both through the licensing server's endpoint. The
 * licence answer is a signed blob ({"p": base64 JSON payload, "s": its signature}); the core keeps it as it came
 * and only reads its payload to show it. Whether a paid feature runs is decided by the paid modules alone (they
 * check the signature), never here.
 *
 * Files in PATH_DATA/pro (folder 0700, files 0600): key (encrypted with $di['crypt']), answer (the latest blob, any
 * status), good (the latest blob whose status is Active, kept when a later check fails), state.json (display and
 * alerts only: checked_at, status, reachable, bad_since, alerted_at, plus the newest release on offer, the
 * installed one and update_notified, the release staff were last told about) and progress.json (the install's steps,
 * for the page).
 *
 * The install: the licence check, then the release info, the core version and ionCube Loader checks, the download, its
 * SHA-256 and Ed25519 signature, then under the core update lock (Update::performUpdate()) a backup of the
 * database and of the module folders, the module files named in pro.json, then through the extension manager the
 * modules to switch on or upgrade (installLocked()): a first install switches on only those pro.json lists in
 * default_on, an update upgrades only those that are on; the others get their files and stay off until staff switch
 * them on (the Pro page's Modules list). Any error puts the backup back.
 *
 * CLIENTFENCE_PRO_SERVER overrides the licensing server's address (the dev site's stand-in).
 */
class Pro
{
    /** The licence purchase page of each plan (the cf_freetrial promo gives the first month free). */
    public const BUY_URLS = [
        'pro' => 'https://my.cpfence.app/cart.php?a=add&pid=99&billingcycle=monthly&promocode=cf_freetrial',
        'business' => 'https://my.cpfence.app/cart.php?a=add&pid=100&billingcycle=monthly&promocode=cf_freetrial',
    ];
    /** The sales page; each feature has its own section (#cloud-vps, #multi-brand, ...). */
    public const SALES_URL = 'https://clientfence.com/pro/';
    public const SERVER = 'https://my.cpfence.app';
    /** The base64 Ed25519 public key of the archive signing key pair; empty refuses every install. */
    public const PUBLIC_KEY = 'BQj1SrrvzrCoCfqidSmsL4v4vufX3SnHKjuDFaTG0os=';
    public const CHECK_EVERY = 86400;
    public const ALERT_EVERY = 86400;
    /** Display only (the paid modules decide): a bad answer stops paid features this long after it... */
    public const GRACE = 172800;
    /** ...and the last Active answer holds this long while the server cannot be reached. */
    public const HOLD = 604800;
    public const STATUSES = ['Active', 'Invalid', 'Expired', 'Suspended'];
    /** The install steps the page lists, 1 to 5; 6 is done. */
    public const STEPS = 5;
    /** The paid modules are encoded with ionCube Encoder 15, which needs Loader 15 or newer. */
    public const LOADER_MIN = '15.0';
    private const MAX_ANSWER = 65536;
    private const MAX_ARCHIVE = 104857600;
    private const MAX_NOTES = 20000;
    private const MODULE_NAME = '/\A[A-Z][a-z0-9]{1,63}\z/';

    protected string $dir;
    protected string $root;
    protected Filesystem $fs;

    public function __construct(protected \Pimple\Container $di, ?string $dir = null, ?string $root = null)
    {
        $this->dir = $dir ?? PATH_DATA . '/pro';
        $this->root = $root ?? PATH_ROOT;
        $this->fs = new Filesystem();
    }

    public static function server(): string
    {
        return rtrim((string) (getenv('CLIENTFENCE_PRO_SERVER') ?: self::SERVER), '/');
    }

    /**
     * The payload of a licence blob, for display only: its signature is not checked here.
     *
     * @return array<string, mixed>
     */
    public static function payload(?string $blob): array
    {
        $outer = json_decode((string) base64_decode((string) $blob, true), true);
        $payload = is_array($outer) && is_string($outer['p'] ?? null) ? json_decode((string) base64_decode($outer['p'], true), true) : null;

        return is_array($payload) ? $payload : [];
    }

    /** When a blob's answer was made (`issued`, the server's time), or null. */
    public static function issued(?string $blob): ?int
    {
        $issued = self::payload($blob)['issued'] ?? null;

        return is_int($issued) ? $issued : null;
    }

    /** Cron: the licence check once a day, only with a key saved. */
    public static function runIfDue(\Pimple\Container $di): void
    {
        $pro = new self($di);
        $checked = $pro->state()['checked_at'];
        if (($checked !== null && time() - $checked < self::CHECK_EVERY) || $pro->key() === null) {
            return;
        }
        $pro->check();
    }

    public function read(string $name): ?string
    {
        $value = @file_get_contents($this->dir . '/' . $name);

        return $value === false ? null : $value;
    }

    public function key(): ?string
    {
        $stored = $this->read('key');
        $key = $stored === null ? false : $this->di['crypt']->decrypt($stored);

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * checked_at, status, reachable, bad_since, alerted_at, available and installed.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $saved = json_decode($this->read('state.json') ?? '', true);

        return (is_array($saved) ? $saved : []) + ['checked_at' => null, 'status' => null, 'reachable' => true, 'bad_since' => null, 'alerted_at' => null, 'available' => null, 'installed' => null];
    }

    /** Checks a new key and saves it only when the licensing server answers Active. */
    public function saveKey(string $key): array
    {
        $key = trim($key);
        if ($key === '' || strlen($key) > 255 || preg_match('/\A[\x21-\x7e]+\z/', $key) !== 1) {
            throw new InformationException('Enter the licence key as you received it.');
        }
        $result = $this->verify($key) ?? throw new InformationException('The licence server could not be reached. Try again in a few minutes.');
        if ($result[1]['status'] !== 'Active') {
            throw new InformationException('The licence server answered that this key is :status.', [':status' => $result[1]['status']]);
        }
        $this->write('key', $this->di['crypt']->encrypt($key));

        return $this->record($key, $result);
    }

    /** Check now and the daily check; staff who may update are told once about a newer release of the installed modules. */
    public function check(): array
    {
        $key = $this->key() ?? throw new InformationException('Enter a licence key first.');

        // Under the install's lock: a check finishing after an install must not save its older state over it.
        return $this->locked(fn (): array => $this->notifyUpdate($this->record($key, $this->verify($key))));
    }

    /**
     * The release on offer when it is newer than the installed modules (the update chips of the Pro page), while the
     * licence runs, or null: local files only (the dashboard banner).
     */
    public function pendingVersion(): ?string
    {
        if ($this->activeVersion() === null) {
            return null;
        }
        $state = $this->state();
        // A release this core cannot install is announced once the core is updated (install() refuses it until then).
        if (version_compare(Version::CLIENTFENCE, (string) ($state['available']['min_core'] ?? '0'), '<')) {
            return null;
        }
        foreach ((array) ($state['available']['modules'] ?? []) as $name => $offered) {
            if ($this->isModuleName($name) && $this->isNewer($offered, $this->moduleVersion($name))) {
                return is_string($state['available']['version'] ?? null) ? $state['available']['version'] : null;
            }
        }

        return null;
    }

    /**
     * Installs or updates the paid modules from the newest release. One at a time, and never beside a core update.
     *
     * @return array{version: string, modules: list<string>}
     */
    public function install(): array
    {
        try {
            return $this->locked($this->installLocked(...));
        } catch (\Throwable $e) {
            $this->progress(null, $e->getMessage());

            throw $e;
        }
    }

    /** @return array{step: int, error: ?string} */
    public function progress(?int $step = null, ?string $error = null): array
    {
        $saved = json_decode($this->read('progress.json') ?? '', true);
        $progress = ['step' => (int) ($saved['step'] ?? 0), 'error' => is_string($saved['error'] ?? null) ? $saved['error'] : null];
        if ($step !== null || $error !== null) {
            $progress = ['step' => $step ?? $progress['step'], 'error' => $error];
            $this->write('progress.json', (string) json_encode($progress));
        }

        return $progress;
    }

    /**
     * Runs $fn under the core update's lock (Update::performUpdate()): one install or removal at a time, never beside
     * a core update.
     */
    private function locked(callable $fn): mixed
    {
        $lockFile = $this->root . '/data/update.flock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            throw new InformationException('The web server cannot write :file. Fix the owner or permissions of that file or its folder, then try again.', [':file' => $lockFile]);
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new InformationException('Another update appears to already be in progress. Please wait for it to finish before trying again.');
        }

        try {
            return $fn();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Remove key and Pro: the paid modules are switched off and their files removed; their tables and data stay. */
    public function remove(): void
    {
        $this->locked($this->removeLocked(...));
    }

    private function removeLocked(): void
    {
        $extension = $this->di['mod_service']('extension');
        $modules = [];
        foreach ($this->state()['installed']['modules'] ?? [] as $name) {
            if (!$this->isModuleName($name)) {
                continue;
            }
            $modules[$name] = $extension->isExtensionActive('mod', strtolower($name));
            if ($modules[$name]) {
                $extension->assertModuleAdaptersUnused(strtolower($name));
            }
        }
        foreach ($modules as $name => $active) {
            if ($active) {
                $this->di['api_admin']->extension_deactivate(['type' => 'mod', 'id' => strtolower($name)]);
            }
            $this->fs->remove($this->root . '/modules/' . $name);
        }
        $this->resetOpcache();
        $this->fs->remove($this->dir);
    }

    /** What the Pro page shows. */
    public function view(): array
    {
        $state = $this->state();
        $hasKey = $this->read('key') !== null;
        // The last Active answer names the plan; the latest one when there was none.
        $plan = array_map('strval', array_filter(self::payload($this->read('good')) + self::payload($this->read('answer')), 'is_scalar'));
        $due = (string) ($plan['nextduedate'] ?? '');
        $cycle = (string) ($plan['billingcycle'] ?? '');
        $owned = in_array(strtolower($cycle), ['one time', 'onetime', 'free account'], true) || $due === '' || str_starts_with($due, '0000');
        $installed = array_values(array_filter((array) ($state['installed']['modules'] ?? []), $this->isModuleName(...)));
        $available = array_filter((array) ($state['available']['modules'] ?? []), fn ($v, $name): bool => $this->isModuleName($name), ARRAY_FILTER_USE_BOTH);
        $modules = [];
        $usage = [];
        $extension = $this->di['mod_service']('extension');
        foreach (array_unique([...$installed, ...array_keys($available)]) as $name) {
            $manifest = in_array($name, $installed, true) ? json_decode((string) @file_get_contents($this->root . '/modules/' . $name . '/manifest.json'), true) : null;
            $version = is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : null;
            $newer = isset($available[$name]) && $this->isNewer($available[$name], $version);
            // The module names its own staff page (admin_page, an admin path; routed only while the module is on); else its standard settings page (Module::hasSettingsPage()).
            $page = is_string($manifest['admin_page'] ?? null) && preg_match('#\A[a-z0-9_-]+(/[a-z0-9_-]+)*\z#', $manifest['admin_page']) === 1
                && $extension->isExtensionActive('mod', strtolower($name)) ? $manifest['admin_page']
                : (is_file($this->root . '/modules/' . $name . '/templates/admin/mod_' . strtolower($name) . '_settings.html.twig') ? 'extension/settings/' . strtolower($name) : null);
            $on = $version !== null && $extension->isExtensionActive('mod', strtolower($name));
            // A module switched off has no working staff page (its API answers "not activated"): its guide instead.
            $page = $on ? $page : null;
            $modules[] = [
                'id' => strtolower($name),
                'name' => is_array($manifest) && is_string($manifest['name'] ?? null) ? $manifest['name'] : $name,
                // Switched on (the Modules list's state and its Switch on / Switch off, through the extension API).
                'on' => $on,
                'version' => $version,
                'available' => $newer ? (string) $available[$name] : null,
                'page' => $page,
                'open' => ($manifest['admin_page_label'] ?? null) === 'open',
                // A module set up per product has no page of its own: its guide (project_url) instead.
                'guide' => $version !== null && $page === null && is_string($manifest['project_url'] ?? null) && str_starts_with($manifest['project_url'], 'https://') ? $manifest['project_url'] : null,
            ];
            $usage += $version !== null ? $this->usage($name) : [];
        }
        $at = static fn (?int $time): ?string => $time !== null ? date('Y-m-d H:i:s', $time) : null;
        $stops = $this->stopsAt();
        $stopped = $stops === null || $stops <= time();
        $loader = $this->loaderVersion();
        $php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

        return [
            'has_key' => $hasKey,
            // A stopped licence is a problem even when its last answer was Active (no check for more than 7 days).
            'problem' => $hasKey && ($stopped || ($state['checked_at'] !== null && (!$state['reachable'] || $state['status'] !== 'Active'))),
            'stopped' => $stopped,
            'status' => $state['status'],
            'reachable' => $state['reachable'],
            'checked_at' => $at($state['checked_at']),
            'good_at' => $at(self::issued($this->read('good'))),
            'stops_at' => $at($stops),
            'days_left' => $stops !== null ? max(0, (int) ceil(($stops - time()) / 86400)) : 0,
            'plan' => $plan['productname'] ?? null,
            'cycle' => $cycle,
            'owned' => $owned,
            'due' => $owned ? null : $due,
            'modules' => $modules,
            'usage' => $usage,
            'installed' => $installed !== [],
            'update' => array_filter($modules, static fn (array $m): bool => $m['available'] !== null) !== [],
            'buy_urls' => self::BUY_URLS,
            'sales_url' => self::SALES_URL,
            // The checks install() makes at step 2.
            'requirements' => [
                ['name' => __trans('PHP sodium extension'), 'ok' => extension_loaded('sodium'), 'detail' => __trans('Checks the signature of the downloaded modules.')],
                ['name' => __trans('ionCube Loader'), 'ok' => version_compare($loader ?? '0', self::LOADER_MIN, '>='), 'detail' => $loader !== null
                    ? __trans('Version :version loaded; :min or newer is needed for PHP :php.', [':version' => $loader, ':min' => self::LOADER_MIN, ':php' => $php])
                    : __trans('Not loaded; :min or newer is needed for PHP :php.', [':min' => self::LOADER_MIN, ':php' => $php])],
                ['name' => __trans('PHP bcmath extension'), 'ok' => extension_loaded('bcmath'), 'detail' => __trans('Needed by Usage billing.')],
            ],
        ];
    }

    /** The installed modules' release while the licence runs (grace included), or null: local files only (the staff footer). */
    public function activeVersion(): ?string
    {
        if ($this->read('key') === null || ($this->stopsAt() ?? 0) <= time()) {
            return null;
        }
        $version = $this->state()['installed']['version'] ?? null;

        return is_string($version) ? $version : null;
    }

    /**
     * Display and emails only: when paid features stop if nothing changes (as the paid modules count it), or null
     * without an Active answer.
     */
    public function stopsAt(): ?int
    {
        $good = self::issued($this->read('good'));
        if ($good === null) {
            return null;
        }
        $stops = $good + self::HOLD;
        if ((self::payload($this->read('answer'))['status'] ?? 'Active') !== 'Active') {
            $stops = min($stops, (self::issued($this->read('answer')) ?? $good) + self::GRACE);
        }

        return $stops;
    }

    /**
     * The newest release the download endpoint offers this key.
     *
     * @return array{version: string, min_core: string, size: int, sha256: string, signature: string, modules: array<string, string>, notes: string}
     */
    public function info(string $key): array
    {
        $data = json_decode($this->call(['action' => 'info', 'licensekey' => $key, 'core_version' => Version::CLIENTFENCE]), true);
        $data = is_array($data) ? $data : [];
        $version = '/\A[0-9A-Za-z.+-]{1,64}\z/';
        $modules = is_array($data['modules'] ?? null) ? $data['modules'] : [];
        if (!is_string($data['version'] ?? null) || preg_match($version, $data['version']) !== 1
            || !is_string($data['min_core'] ?? null) || preg_match($version, $data['min_core']) !== 1
            || !is_int($data['size'] ?? null) || $data['size'] < 1 || $data['size'] > self::MAX_ARCHIVE
            || !is_string($data['sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $data['sha256']) !== 1
            || !is_string($data['signature'] ?? null) || strlen((string) base64_decode($data['signature'], true)) !== SODIUM_CRYPTO_SIGN_BYTES
            || $modules === [] || array_filter($modules, fn ($v, $name): bool => !$this->isModuleName($name) || !is_string($v), ARRAY_FILTER_USE_BOTH) !== []) {
            throw new InformationException('The download server gave no valid release information.');
        }

        $notes = $data['notes'] ?? '';

        return [
            'version' => $data['version'],
            'min_core' => $data['min_core'],
            'size' => $data['size'],
            'sha256' => $data['sha256'],
            'signature' => $data['signature'],
            'modules' => $modules,
            'notes' => is_string($notes) ? mb_substr($notes, 0, self::MAX_NOTES) : '',
        ];
    }

    /**
     * Asks the licensing server about $key: [the signed blob, its payload], or null when the server could not be
     * reached or gave no answer to this check.
     *
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    protected function verify(string $key): ?array
    {
        $token = time() . md5(random_bytes(16));
        try {
            $response = $this->post('/clientfencepro/download.php', [
                'action' => 'check',
                'licensekey' => $key,
                'domain' => (string) parse_url(SYSTEM_URL, PHP_URL_HOST),
                // Empty from the web and from cron alike: the CLI has no SERVER_ADDR, and a changed IP must not unbind the key.
                'ip' => '',
                'dir' => $this->root,
                'check_token' => $token,
            ]);
            $raw = $response->getStatusCode() === 200 ? $response->getContent() : '';
        } catch (\Throwable) {
            return null;
        }
        $data = strlen($raw) <= self::MAX_ANSWER ? json_decode($raw, true) : null;
        $blob = is_array($data) && is_string($data['blob'] ?? null) ? $data['blob'] : '';
        $payload = self::payload($blob);

        // Only an answer to this check counts (not one a cache kept).
        return in_array($payload['status'] ?? null, self::STATUSES, true) && ($payload['token'] ?? null) === $token ? [$blob, $payload] : null;
    }

    /** The ionCube Loader's version, or null without one. */
    protected function loaderVersion(): ?string
    {
        return function_exists('ioncube_loader_version') ? ioncube_loader_version() : null;
    }

    protected function publicKey(): string
    {
        return self::PUBLIC_KEY;
    }

    protected function dumpDatabase(string $file): void
    {
        Backups::raiseMemoryLimit();
        [$tmp] = Backups::make($this->di);
        $copied = @copy($tmp, $file);
        @unlink($tmp);
        if (!$copied) {
            throw new \RuntimeException('The database backup could not be saved in ' . $file);
        }
        @chmod($file, 0o600);
    }

    protected function restoreDatabase(string $file): void
    {
        DatabaseDump::restore($this->di['em']->getConnection(), $file);
    }

    /** Switches a module on (its install and database steps), or runs its upgrade when it already is. */
    protected function activate(string $name): void
    {
        $extension = $this->di['mod_service']('extension');
        $model = $extension->getExtensionRepository()->findOneByTypeAndName('mod', strtolower($name));
        if ($model !== null && $model->getStatus() === \ClientFence\Mod\Extension\Entity\Extension::STATUS_INSTALLED) {
            $extension->upgradeModule($model);

            return;
        }
        $extension->activateExistingExtension(['type' => 'mod', 'id' => strtolower($name)]);
    }

    /** @return array{version: string, modules: list<string>} */
    private function installLocked(): array
    {
        $this->progress(1);
        $key = $this->key() ?? throw new InformationException('Enter a licence key first.');
        $state = $this->record($key, $this->verify($key));
        if (!$state['reachable']) {
            throw new InformationException('The licence server could not be reached. Try again in a few minutes.');
        }
        if ($state['status'] !== 'Active') {
            throw new InformationException('The licence server answered that this key is :status.', [':status' => (string) $state['status']]);
        }

        $this->progress(2);
        if (!extension_loaded('sodium')) {
            throw new InformationException('Install the PHP sodium extension, then try again.');
        }
        // Usage billing refuses to switch on or upgrade without bcmath, which rolled the whole install back at step 5.
        if (!extension_loaded('bcmath')) {
            throw new InformationException('Install the PHP bcmath extension, then try again.');
        }
        $info = $this->info($key);
        if (version_compare(Version::CLIENTFENCE, $info['min_core'], '<')) {
            throw new InformationException('This release of the paid modules needs ClientFence :min or later; this site runs :version. Update ClientFence first.', [':min' => $info['min_core'], ':version' => Version::CLIENTFENCE]);
        }
        // An older Loader passes here but cannot run the encoded files, so the install failed at step 5.
        if (version_compare($this->loaderVersion() ?? '0', self::LOADER_MIN, '<')) {
            throw new InformationException('Install the ionCube Loader :min or newer for PHP :php, then try again.', [':min' => self::LOADER_MIN, ':php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION]);
        }
        $this->write('download.zip', $this->call(['action' => 'download', 'licensekey' => $key, 'version' => $info['version']], 120));
        $file = $this->dir . '/download.zip';

        try {
            $this->progress(3);
            if (!hash_equals($info['sha256'], (string) hash_file('sha256', $file))) {
                throw new InformationException('The downloaded archive does not match its checksum, so nothing was changed. Try again.');
            }
            $public = base64_decode($this->publicKey(), true);
            if (!is_string($public) || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new InformationException('This ClientFence has no key to check the archive with, so nothing was changed.');
            }
            if (!sodium_crypto_sign_verify_detached((string) base64_decode($info['signature'], true), $info['sha256'], $public)) {
                throw new InformationException('The signature of the downloaded archive is not valid, so nothing was changed.');
            }
            [$modules, $defaultOn] = $this->modulesOf($file);
            // A first install switches on only the pack's default_on modules; an update upgrades the modules that are on,
            // and one staff switched off, or new in this pack, gets its files only and stays off.
            $extension = $this->di['mod_service']('extension');
            $fresh = (array) ($this->state()['installed']['modules'] ?? []) === [];
            $on = array_values(array_filter(array_keys($modules), fn (string $name): bool => $extension->isExtensionActive('mod', strtolower($name))
                || ($fresh && in_array($name, $defaultOn, true))));

            $this->progress(4);
            $this->apply($file, $modules, $info['version'], $on);
        } finally {
            @unlink($file);
        }

        $state = $this->state();
        // Modules an older release installed stay listed, so Remove still finds them.
        $state['installed'] = ['version' => $info['version'], 'modules' => array_values(array_unique([...(array) ($state['installed']['modules'] ?? []), ...array_keys($modules)]))];
        $this->write('state.json', (string) json_encode($state));
        // ClientFence core patch (CF-1073): the new modules' email templates are listed right away, as after a core update (UpdateFinalization).
        try {
            $this->di['mod_service']('email')->templateBatchGenerate();
        } catch (\Throwable $e) {
            $this->di['logger']->warning('New built-in email templates were not listed: ' . $e->getMessage());
        }
        $this->progress(self::STEPS + 1);

        return $state['installed'];
    }

    /**
     * The modules pro.json names, each with its files in the archive, and those of them its default_on lists (none
     * when it has no default_on: a first install then switches on nothing, staff choose on the Pro page).
     *
     * @return array{0: array<string, list<string>>, 1: list<string>}
     */
    private function modulesOf(string $file): array
    {
        $zip = new ZipFile();
        $zip->openFile($file);

        try {
            $meta = json_decode($zip->hasEntry('pro.json') ? $zip->getEntryContents('pro.json') : '', true);
            $names = is_array($meta) && is_array($meta['modules'] ?? null) ? $meta['modules'] : [];
            $modules = [];
            foreach (array_is_list($names) ? $names : array_keys($names) as $name) {
                if (!$this->isModuleName($name)) {
                    throw new InformationException('The archive names a module that cannot be installed this way: :name', [':name' => (string) $name]);
                }
                $modules[$name] = [];
            }
            if ($modules === []) {
                throw new InformationException('The archive names no modules.');
            }
            foreach ($zip->getListFiles() as $entry) {
                if (!\ClientFence\Update::isSafeArchiveEntry($entry)) {
                    throw new InformationException('The archive contains an unsafe file path: :entry', [':entry' => $entry]);
                }
                // Only the named modules' own folders; anything else in the archive is left out.
                if (preg_match('#\Amodules/([^/]+)/.#', $entry, $m) === 1 && isset($modules[$m[1]]) && !str_ends_with($entry, '/')) {
                    $modules[$m[1]][] = $entry;
                }
            }
            foreach ($modules as $name => $entries) {
                if ($entries === []) {
                    throw new InformationException('The archive has no files for the :name module.', [':name' => $name]);
                }
            }

            $defaultOn = is_array($meta) && is_array($meta['default_on'] ?? null) ? $meta['default_on'] : [];

            return [$modules, array_values(array_filter(array_keys($modules), fn (string $name): bool => in_array($name, $defaultOn, true)))];
        } finally {
            $zip->close();
        }
    }

    /**
     * Backup, files, switch on or upgrade the modules in $on; every error puts the backup back. Under the core update's
     * lock file, so the site answers "updating" meanwhile and no request saves anything the rollback would erase.
     *
     * @param array<string, list<string>> $modules
     * @param list<string>                $on
     */
    private function apply(string $file, array $modules, string $version, array $on): void
    {
        $lockFile = $this->root . '/' . \ClientFence\Update::LOCK_FILENAME;
        // Update::LOCK_STALE_SECONDS: a lock left by a killed run.
        if (is_file($lockFile) && time() - (int) @filemtime($lockFile) > 600) {
            @unlink($lockFile);
        }
        $handle = @fopen($lockFile, 'x');
        if ($handle === false) {
            if (!is_file($lockFile)) {
                throw new InformationException('The web server cannot write :file. Fix the owner or permissions of that file or its folder, then try again.', [':file' => $lockFile]);
            }
            throw new InformationException('Another update appears to already be in progress. Please wait for it to finish before trying again.');
        }
        fclose($handle);
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $disarmRollback = null;
        try {
            $backup = $this->backup(array_keys($modules), $version);
            $database = false;
            $disarmRollback = UpdateBackup::rollbackOnFatal(function () use ($backup, &$database, $lockFile, $file): void {
                $error = trim(error_get_last()['message'] ?? '');
                $this->di['logger']->error('ClientFence: the paid modules could not be installed: %s', $error);
                try {
                    $this->restore($backup, $database);
                    $this->progress(null, __trans('The modules could not be installed: :error The previous modules and database were put back.', [':error' => $error]));
                } catch (\Throwable $restoreError) {
                    $this->di['logger']->error('ClientFence: putting the modules back failed: %s', $restoreError->getMessage());
                    $this->progress(null, __trans('The modules could not be installed (:error), and putting the previous state back failed too: restore the database and the modules from :dir.', [':error' => $error, ':dir' => $backup['dir']]));
                } finally {
                    @unlink($file);
                    @unlink($lockFile);
                }
            });
            @touch($lockFile);

            try {
                $this->unpack($file, $modules);
                $this->progress(5);
                $this->resetOpcache();
                $database = true;
                foreach ($on as $name) {
                    $this->activate($name);
                }
            } catch (\Throwable $e) {
                $this->di['logger']->error('ClientFence: the paid modules could not be installed: %s', $e->getMessage());

                try {
                    $this->restore($backup, $database);
                } catch (\Throwable $restoreError) {
                    $this->di['logger']->error('ClientFence: putting the modules back failed: %s', $restoreError->getMessage());

                    throw new InformationException('The modules could not be installed (:error), and putting the previous state back failed too: restore the database and the modules from :dir.', [':error' => $e->getMessage(), ':dir' => $backup['dir']]);
                }

                throw new InformationException('The modules could not be installed: :error The previous modules and database were put back.', [':error' => $e->getMessage()]);
            }
        } finally {
            $disarmRollback?->__invoke();
            @unlink($lockFile);
        }
    }

    /**
     * The database and the module folders the install replaces, in a folder named as UpdateBackup names its own,
     * so each update (core or paid modules) keeps only the newest backup.
     *
     * @param list<string> $names
     *
     * @return array{dir: string, modules: list<string>}
     */
    private function backup(array $names, string $version): array
    {
        $safe = static fn (string $v): string => (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $v);
        $dir = Backups::localFolder() . '/update-' . $safe(Version::CLIENTFENCE) . '-to-pro-' . $safe($version) . '-' . date('Ymd-His');
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true)) {
            throw new \RuntimeException('The backup folder could not be made: ' . $dir);
        }
        $this->dumpDatabase($dir . '/database.sql.gz');
        foreach ($names as $name) {
            if (is_dir($this->root . '/modules/' . $name)) {
                $this->fs->mirror($this->root . '/modules/' . $name, $dir . '/modules/' . $name);
            }
        }

        try {
            UpdateBackup::prune($dir);
        } catch (\Throwable $e) {
            $this->di['logger']->error('ClientFence: older update backups could not be removed: %s', $e->getMessage());
        }

        return ['dir' => $dir, 'modules' => $names];
    }

    /** @param array<string, list<string>> $modules */
    private function unpack(string $file, array $modules): void
    {
        $zip = new ZipFile();
        $zip->openFile($file);

        try {
            foreach ($modules as $name => $entries) {
                // A clean folder: files an older release had and this one dropped must not stay.
                $this->fs->remove($this->root . '/modules/' . $name);
                foreach ($entries as $entry) {
                    $this->fs->dumpFile($this->root . '/' . $entry, $zip->getEntryContents($entry));
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** @param array{dir: string, modules: list<string>} $backup */
    private function restore(array $backup, bool $database): void
    {
        foreach ($backup['modules'] as $name) {
            $this->fs->remove($this->root . '/modules/' . $name);
            if (is_dir($backup['dir'] . '/modules/' . $name)) {
                $this->fs->mirror($backup['dir'] . '/modules/' . $name, $this->root . '/modules/' . $name);
            }
        }
        $this->resetOpcache();
        if ($database) {
            $this->restoreDatabase($backup['dir'] . '/database.sql.gz');
        }
    }

    /**
     * Saves a check's answer (answer, and good when Active), the state, the newest release on offer, and emails the Super
     * Administrators: once when it turns bad, every day while it stays bad, once when it is Active again.
     *
     * @param array{0: string, 1: array<string, mixed>}|null $result
     */
    private function record(string $key, ?array $result): array
    {
        $state = $this->state();
        $now = time();
        $state['checked_at'] = $now;
        $state['reachable'] = $result !== null;
        if ($result !== null) {
            [$blob, $payload] = $result;
            $this->write('answer', $blob);
            if ($payload['status'] === 'Active') {
                $this->write('good', $blob);
            }
            $state['status'] = $payload['status'];
        }

        if ($state['reachable'] && $state['status'] === 'Active') {
            try {
                $info = $this->info($key);
                $state['available'] = ['version' => $info['version'], 'modules' => $info['modules'], 'min_core' => $info['min_core'], 'notes' => $info['notes']];
            } catch (\Throwable) {
                // The page keeps the release it knew.
            }
            $alerted = $state['alerted_at'] !== null;
            $state['bad_since'] = $state['alerted_at'] = null;
            $this->write('state.json', (string) json_encode($state));
            if ($alerted) {
                $this->alert(true, $state);
            }

            return $state;
        }
        $state['bad_since'] ??= $now;
        $due = $state['alerted_at'] === null || $now - (int) $state['alerted_at'] >= self::ALERT_EVERY;
        if ($due) {
            $state['alerted_at'] = $now;
        }
        // Saved first: a failing mail server must not send the alert on every check.
        $this->write('state.json', (string) json_encode($state));
        if ($due) {
            $this->alert(false, $state);
        }

        return $state;
    }

    /** Tells staff once about pendingVersion(); recorded first, as Updates::runIfDue(), so a failing mail server does not repeat it. */
    private function notifyUpdate(array $state): array
    {
        $version = $this->pendingVersion();
        if ($version === null || ($state['update_notified'] ?? null) === $version) {
            return $state;
        }
        $state['update_notified'] = $version;
        $this->write('state.json', (string) json_encode($state));
        // Super Administrators only: no one else may open the Pro page.
        Updates::tellStaff($this->di, 'mod_staff_clientfence_pro_update', 'pro_update_ready', $version, 'clientfence/pro', [
            'version' => $version,
            'notes' => $state['available']['notes'] ?? '',
        ], true);

        return $state;
    }

    /** The licence email to every active Super Administrator. */
    private function alert(bool $ok, array $state): void
    {
        $staff = $this->di['mod_service']('staff');
        $ids = $this->di['em']->getConnection()->fetchFirstColumn("SELECT id FROM admin WHERE status = 'active' AND (system_name IS NULL OR system_name <> 'cron')");
        $stops = $this->stopsAt();
        foreach ($ids as $id) {
            if (!$staff->isSuperAdministrator((int) $id)) {
                continue;
            }

            try {
                $this->di['mod_service']('email')->sendTemplate([
                    'code' => 'mod_clientfence_pro_licence',
                    'to_admin' => (int) $id,
                    'ok' => $ok,
                    'status' => $state['reachable'] ? (string) $state['status'] : '',
                    'stops_at' => $stops !== null ? date('Y-m-d H:i:s', $stops) : '',
                ]);
            } catch (\Throwable $e) {
                $this->di['logger']->error('ClientFence: the licence email to staff #%s failed: %s', $id, $e->getMessage());
            }
        }
    }

    /** @return array<string, array{0: int, 1: ?int}> what a module counts against its plan's allowance */
    private function usage(string $name): array
    {
        try {
            $service = $this->di['mod_service'](strtolower($name));
            $usage = method_exists($service, 'licenceUsage') ? $service->licenceUsage() : [];
        } catch (\Throwable) {
            return [];
        }

        return is_array($usage) ? array_filter($usage, static fn ($v): bool => is_array($v) && count($v) === 2) : [];
    }

    /** A request to the download endpoint; its body, or its refusal as the error. */
    private function call(array $form, int $timeout = 30): string
    {
        try {
            $response = $this->post('/clientfencepro/download.php', $form, $timeout);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (\Throwable $e) {
            throw new InformationException('The download server could not be reached: :error', [':error' => $e->getMessage()]);
        }
        if ($status !== 200) {
            $data = json_decode($body, true);

            throw new InformationException('The download server refused the request: :error', [':error' => is_array($data) && is_string($data['error'] ?? null) ? mb_substr($data['error'], 0, 200) : 'HTTP ' . $status]);
        }

        return $body;
    }

    /** @param array<string, string> $form */
    private function post(string $path, array $form, int $timeout = 20): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        return $this->di['http_client']->request('POST', self::server() . $path, ['body' => $form, 'timeout' => $timeout, 'max_duration' => $timeout * 2, 'max_redirects' => 0]);
    }

    private function write(string $name, string $value): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0o700, true) && !is_dir($this->dir)) {
            throw new InformationException('The folder :dir could not be made.', [':dir' => $this->dir]);
        }
        $this->fs->dumpFile($this->dir . '/' . $name, $value);
        @chmod($this->dir . '/' . $name, 0o600);
    }

    /** A module folder name the install may write: a module's name, never a core module. */
    private function isModuleName(mixed $name): bool
    {
        return is_string($name) && preg_match(self::MODULE_NAME, $name) === 1 && !$this->di['mod_service']('extension')->isCoreModule($name);
    }

    /** A module's installed version (its manifest), or null. */
    private function moduleVersion(string $name): ?string
    {
        $manifest = json_decode((string) @file_get_contents($this->root . '/modules/' . $name . '/manifest.json'), true);

        return is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : null;
    }

    /** A release's module is new or newer than the installed one. */
    private function isNewer(mixed $offered, ?string $installed): bool
    {
        return $installed === null || version_compare((string) $offered, $installed, '>');
    }

    private function resetOpcache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }
}
