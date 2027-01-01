<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Extension;

use ClientFence\Mod\Extension\Entity\Extension;
use ClientFence\Mod\Extension\Entity\ExtensionMeta;
use ClientFence\Mod\Extension\Repository\ExtensionMetaRepository;
use ClientFence\Mod\Extension\Repository\ExtensionRepository;
use ClientFence\Config;
use ClientFence\InjectionAwareInterface;
use ClientFence\RequestCache;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Intl\Countries;
use Symfony\Contracts\Cache\ItemInterface;

class Service implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;
    protected ExtensionRepository $extensionRepository;
    protected ExtensionMetaRepository $extensionMetaRepository;

    public function __construct(private ?Filesystem $filesystem = null)
    {
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        if (isset($di['filesystem'])) {
            $this->filesystem ??= $di['filesystem'];
        }
        $this->extensionRepository = $di['em']->getRepository(Extension::class);
        $this->extensionMetaRepository = $di['em']->getRepository(ExtensionMeta::class);
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getExtensionRepository(): ExtensionRepository
    {
        return $this->extensionRepository;
    }

    public function getExtensionMetaRepository(): ExtensionMetaRepository
    {
        return $this->extensionMetaRepository;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View extensions'),
                'description' => __trans('Allows the staff member to view installed and available extensions, languages, and extension details.'),
            ],
            'manage_extensions' => [
                'type' => 'bool',
                'display_name' => __trans('Manage extensions'),
                'description' => __trans('Allows the staff member to install, update, or deactivate extensions.'),
            ],
            'uninstall_extensions' => [
                'type' => 'bool',
                'display_name' => __trans('Uninstall extensions'),
                'description' => __trans('Allow the staff member to uninstall extensions, including their associated database records and files.'),
            ],
        ];
    }

    public function isCoreModule(string $mod): bool
    {
        $core = array_map(strtolower(...), $this->di['mod']('extension')->getCoreModules());

        return in_array(strtolower($mod), $core, true);
    }

    public function isExtensionActive(string $type, string $id): bool
    {
        if ($type == 'mod' && $this->isCoreModule($id)) {
            return true;
        }
        // ClientFence core patch: the switched-on modules are read once per request, not one query for each module asked (Doctrine\SiteStamp forgets them).
        if ($type === Extension::TYPE_MOD && isset($this->di['request_cache'])) {
            return in_array(strtolower($id), RequestCache::remember($this->di, 'extension.modules', fn (): array => array_map(strtolower(...), $this->getInstalledMods())), true);
        }

        return $this->getExtensionRepository()->existsActiveByTypeAndName($type, $id);
    }

    /**
     * ClientFence core patch: whether module `$name`'s code may run on this PHP (Module::cannotRun()). A switched-on module
     * that cannot stays active (what needs it fails with the reason); only code that includes its files without
     * Module::getService() skips it.
     */
    private function runs(string $name): bool
    {
        return $this->di['mod']($name)->cannotRun() === null;
    }

    public static function onBeforeAdminCronRun(\ClientFence\Event $event): bool
    {
        $di = $event->getDi();
        $extensionService = $di['mod_service']('extension');

        try {
            $extensionService->getExtensionsList([]);
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        // ClientFence core patch: modules with newer files are upgraded (upgradeModule()); a failed one keeps its version and is tried again next run.
        foreach ($extensionService->getExtensionRepository()->findInstalledByType(Extension::TYPE_MOD) as $model) {
            try {
                $extensionService->upgradeModule($model);
            } catch (\Throwable $e) {
                $di['logger']->error('Upgrading extension "%s" failed: %s', $model->getName(), $e->getMessage());
            }
        }

        return true;
    }

    public function removeNotExistingModules(): int
    {
        $list = $this->getExtensionRepository()->findByType(Extension::TYPE_MOD);
        $removedItems = 0;
        foreach ($list as $ext) {
            try {
                $mod = $this->di['mod']($ext->getName());
                $mod->getManifest();
            } catch (\Exception) {
                $this->di['em']->remove($ext);
                ++$removedItems;
            }
        }

        if ($removedItems > 0) {
            $this->di['em']->flush();
        }

        return $removedItems;
    }

    /**
     * @return mixed[]
     */
    public function getExtensionsList($filter): array
    {
        $this->removeNotExistingModules();

        $installedEntities = $this->getExtensionRepository()
            ->getSearchQueryBuilder([...$filter, 'status' => Extension::STATUS_INSTALLED])
            ->getQuery()
            ->getResult();

        $has_settings = $filter['has_settings'] ?? null;
        $only_installed = $filter['installed'] ?? null;
        $installed_and_core = $filter['active'] ?? null;
        $search = isset($filter['search']) ? strtolower($filter['search']) : null;
        $result = [];

        if ($installed_and_core) {
            $core = $this->di['mod']('extension')->getCoreModules();
            foreach ($core as $core_mod) {
                $m = $this->di['mod']($core_mod);
                $manifest = $m->getManifest();
                $manifest['status'] = 'core';
                $manifest['has_settings'] = $m->hasSettingsPage();
                $result[] = $manifest;
            }
        }

        foreach ($installedEntities as $ext) {
            $m = $this->di['mod']($ext->getName());

            try {
                $manifest = $m->getManifest();
            } catch (\Exception $e) {
                error_log("Error while decoding the manifest file for {$ext->getName()} : {$e->getMessage()}.");

                continue;
            }

            $manifest['version'] = $ext->getVersion();
            $manifest['status'] = $ext->getStatus();
            if ($ext->getType() === Extension::TYPE_MOD && $ext->getStatus() === Extension::STATUS_INSTALLED) {
                $manifest['has_settings'] = $m->hasSettingsPage();
            }

            $result[] = $manifest;
        }

        if (!$only_installed && !$installed_and_core) {
            // add inactive modules
            $a = $this->_getAvailable();

            // unset installed modules
            foreach ($installedEntities as $ins) {
                if (in_array($ins->getName(), $a, true)) {
                    $key = array_search($ins->getName(), $a, true);
                    unset($a[$key]);
                }
            }

            foreach ($a as $mod) {
                $m = $this->di['mod']($mod);
                $manifest = $m->getManifest();
                $manifest['status'] = null;
                $manifest['has_settings'] = false;
                $manifest['has_settings_routes'] = false;
                $manifest['settings_routes'] = [];

                $result[] = $manifest;
            }
        }

        if ($has_settings) {
            foreach ($result as $idx => $mod) {
                if (!$mod['has_settings']) {
                    unset($result[$idx]);
                }
            }
            $result = array_values($result);
        }

        if (!empty($search)) {
            foreach ($result as $idx => $mod) {
                if (!str_contains(strtolower((string) $mod['name']), $search)) {
                    unset($result[$idx]);
                }
            }
            $result = array_values($result);
        }

        foreach ($result as $key => $value) {
            $iconPath = 'assets/icons/cog.svg';
            $icon_url = $value['icon_url'] ?? null;
            if ($icon_url) {
                // ClientFence core patch: one slash between the site URL and /modules/... (it was //modules/...).
                // ClientFence core patch: on the request's site (ClientFence\Site).
                $iconPath = rtrim(\ClientFence\Site::current($this->di)->url, '/') . '/' . ltrim((string) $icon_url, '/');
            }
            $result[$key]['icon_url'] = $iconPath;
        }

        foreach ($result as $key => $value) {
            $icon_url = $value['icon_url'] ?? null;
            if ($icon_url && isset($value['id'])) {
                $iconFilename = pathinfo((string) $icon_url, PATHINFO_BASENAME);
                $iconPath = Path::join(PATH_MODS, ucfirst((string) $value['id']), $iconFilename);
                if ($this->filesystem->exists($iconPath)) {
                    $result[$key]['icon_path'] = 'mod_' . ucfirst((string) $value['id']) . '_' . $iconFilename;
                }
            }
        }

        return $result;
    }

    /**
     * @return string[]
     */
    private function _getAvailable(): array
    {
        $mods = [];
        $finder = new Finder();
        $finder->directories()->in(PATH_MODS)->depth('== 0')->name('/\A[a-zA-Z0-9]+\z/');

        foreach ($finder as $dir) {
            $m = $dir->getBasename();
            $mod = $this->di['mod']($m);
            if ($mod->isCore()) {
                continue;
            }

            if (!$mod->hasManifest()) {
                error_log("Module {$m} manifest file is missing or is not readable.");

                continue;
            }

            $mods[] = strtolower($m);
        }

        return $mods;
    }

    public function getAdminNavigation($admin, $url = null)
    {
        $staff_service = $this->di['mod_service']('staff');
        $nav = [];
        $subpages = [];

        $modules = $this->di['mod']('extension')->getCoreModules();
        $installed = $this->getInstalledMods();
        $list = array_unique(array_merge($modules, $installed));
        foreach ($list as $mod) {
            // ClientFence core patch (CF-860): a core module the staff member may not use gives only its group, for the entries other modules
            // put in it (VPS Servers under System); without one the group is dropped below. Activity stays hidden for limited roles. An
            // added module is not asked at all: its fetchNavigation() may need the right it was refused.
            $allowed = $staff_service->hasPermission($admin, $mod);
            if (!$allowed && ($mod === 'activity' || !in_array($mod, $modules, true))) {
                continue;
            }
            $m = $this->di['mod']($mod);
            // ClientFence core patch: the menu of a module that cannot run here is left out (its pages show the reason).
            $obj = $m->cannotRun() === null ? $m->getAdminController() : null;

            if (!is_null($obj) && method_exists($obj, 'fetchNavigation')) {
                $n = $obj->fetchNavigation();
                if (!$allowed) {
                    unset($n['subpages'], $n['group']['uri']);
                }
                // ClientFence core patch: an added module's manifest "badge" (a short tag) goes on its menu entries.
                $badge = '';
                if (!in_array($mod, $modules, true)) {
                    try {
                        $badge = $m->getManifest()['badge'] ?? '';
                    } catch (\Throwable) {
                        // A broken manifest only loses the badge (getExtensionsList() logs it).
                    }
                }
                $badge = is_string($badge) ? $badge : '';

                if (isset($n['group'])) {
                    $l = $n['group']['location'];
                    unset($n['group']['location']);
                    $n['group']['active'] = false;
                    if ($badge !== '') {
                        $n['group']['badge'] = $badge;
                    }
                    $n['group']['uri'] = $this->normalizeNavigationUri($n['group']['uri'] ?? null);
                    $nav[$l] = $n['group'];
                }

                if (isset($n['subpages'])) {
                    foreach ($n['subpages'] as $nn) {
                        // ClientFence core patch: an entry with a `permission` key shows only to staff who have it
                        // (Subscriptions, Transactions or Staff Login History led limited roles to a refused page).
                        // A list of keys: the page needs them all.
                        foreach (is_array($nn) ? (array) ($nn['permission'] ?? []) : [] as $permission) {
                            if (!$staff_service->hasPermission($admin, $mod, $permission)) {
                                continue 2;
                            }
                        }
                        if (is_array($nn)) {
                            $nn['active'] = false;
                            if ($badge !== '') {
                                $nn['badge'] = $badge;
                            }
                            $subpages[] = $nn;
                        }
                    }
                }
            }
        }
        // groups sorting
        $nav = $this->di['tools']->sortByOneKey($nav, 'index');
        foreach ($subpages as $page) {
            if (!isset($page['location'])) {
                error_log('Invalid module menu item: ' . print_r($page, true));

                continue;
            }

            // ClientFence core patch: a group hidden from this staff member (Activity for limited roles) is
            // skipped silently; it wrote a log line on every page view.
            if (!isset($nav[$page['location']])) {
                continue;
            }

            $l = $page['location'];
            unset($page['location']);
            $page['uri'] = $this->normalizeNavigationUri($page['uri'] ?? null);
            $nav[$l]['subpages'][] = $page;
        }

        // submenu sorting
        foreach ($nav as $location => &$group) {
            // ClientFence core patch: a group left without entries (Support with tickets, knowledge base and network status off) is not shown.
            if (empty($group['subpages'])) {
                unset($nav[$location]);

                continue;
            }
            $group['subpages'] = $this->di['tools']->sortByOneKey($group['subpages'], 'index');
            $group['uri'] = $this->resolveNavigationGroupUri($group);
        }

        return $nav;
    }

    private function resolveNavigationGroupUri(array $group): ?string
    {
        $groupUri = $this->normalizeNavigationUri($group['uri'] ?? null);
        if (!empty($groupUri)) {
            return $groupUri;
        }

        foreach ($group['subpages'] ?? [] as $subpage) {
            $subpageUri = $this->normalizeNavigationUri($subpage['uri'] ?? null);
            if (!empty($subpageUri)) {
                return $subpageUri;
            }
        }

        return null;
    }

    private function normalizeNavigationUri(?string $uri): ?string
    {
        if (is_null($uri)) {
            return null;
        }

        $uri = trim($uri);
        if ($uri === '') {
            return null;
        }

        if (preg_match('/^(?:[a-z][a-z0-9+.-]*:|\/|#|\?)/i', $uri) === 1) {
            return $uri;
        }

        return $this->di['url']->adminLink(ltrim($uri, '/'));
    }

    public function update(Extension $model): array
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        if (!$this->upgradeModule($model)) {
            throw new \ClientFence\InformationException('Visit the extension directory for more information on updating this extension.', null, 252);
        }

        return ['id' => $model->getName(), 'type' => $model->getType(), 'version' => $model->getVersion()];
    }

    /**
     * ClientFence core patch: a module whose manifest version is newer than the installed one runs its
     * service's upgrade($fromVersion) and is then recorded at the new version, as WHMCS runs an addon's
     * upgrade function. Cron does this for every active module (onBeforeAdminCronRun()); false when there is nothing to do.
     */
    public function upgradeModule(Extension $model): bool
    {
        if ($model->getType() !== Extension::TYPE_MOD) {
            return false;
        }

        $mod = $this->di['mod']($model->getName());
        if ($mod->isCore()) {
            return false;
        }
        $manifest = $mod->getManifest();
        $to = (string) ($manifest['version'] ?? '');
        $from = (string) $model->getVersion();
        if ($to === '' || version_compare($to, $from, '<=')) {
            return false;
        }
        // ClientFence core patch: the new files are checked as at activation; a refused upgrade keeps the old version.
        $this->checkModule($mod, (string) $model->getName(), $manifest);

        if ($mod->hasService() && method_exists($service = $mod->getService(), 'upgrade')) {
            $service->upgrade($from);
        }
        // ClientFence core patch: then the module's new database steps (ModuleMigrations); a failed one leaves the old version, so it is tried again.
        \ClientFence\Mod\Clientfence\ModuleMigrations::apply($this->di, $model->getName());
        // ClientFence core patch: and its new listeners, as activation connects them (Hook\Service::onAfterAdminActivateExtension()),
        // on this PHP that just passed checkModule(): a cron PHP that cannot run the module skips it in batchConnect().
        $this->di['mod_service']('hook')->batchConnect($model->getName());
        $model->setVersion($to);
        $this->di['em']->flush();
        // ClientFence core patch: an upgrade can change the module's widget declarations.
        $this->di['mod_service']('Widgets')->invalidateCache();
        $this->di['logger']->info('Upgraded extension "%s" from %s to %s', $model->getName(), $from, $to);

        return true;
    }

    /**
     * ClientFence core patch: active modules can ship their own payment gateways, registrars and server
     * managers in modules/<Name>/<dir> (Payment/Adapter, Registrar/Adapter, Server/Manager); callers look in
     * library/<dir> first, so a built-in adapter wins a name clash.
     *
     * @return array<string, string> adapter name => file
     */
    public function getModuleAdapterFiles(string $dir): array
    {
        $files = [];
        // ClientFence core patch: not from a module that cannot run here (runs()): its gateway then reports itself unavailable.
        foreach (array_filter($this->getExtensionRepository()->findInstalledNamesByType(Extension::TYPE_MOD), $this->runs(...)) as $mod) {
            foreach (glob(Path::join(PATH_MODS, ucfirst($mod), $dir, '*.php')) ?: [] as $file) {
                $files[Path::getFilenameWithoutExtension($file)] ??= $file;
            }
        }

        return $files;
    }

    /**
     * Activate an extension.
     *
     * @return array|array{has_settings: bool, id: string, redirect: bool, type: string}
     */
    public function activate(Extension $ext): array
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        $result = [
            'id' => $ext->getName(),
            'type' => $ext->getType(),
            'redirect' => false,
            'has_settings' => false,
        ];

        switch ($ext->getType()) {
            case \ClientFence\ExtensionManager::TYPE_MOD:
                $mod = $this->di['mod']($ext->getName());
                $manifest = $mod->getManifest();
                $this->installModule($ext);
                $ext->setVersion($manifest['version'] !== null ? (string) $manifest['version'] : null);
                $result['redirect'] = $mod->hasAdminController();
                $result['has_settings'] = $mod->hasSettingsPage();

                break;

            default:
                break;
        }

        $ext->setStatus(Extension::STATUS_INSTALLED);
        $this->di['em']->flush();
        // ClientFence core patch: modules can be switched on or off before cron connects event listeners.
        if ($ext->getType() === Extension::TYPE_MOD) {
            $this->di['mod_service']('Widgets')->invalidateCache();
            // ClientFence core patch (CF-1073): and its email templates are in the list before the first email is sent.
            try {
                $this->di['mod_service']('email')->templateBatchGenerate();
            } catch (\Throwable $e) {
                $this->di['logger']->warning('New built-in email templates were not listed: ' . $e->getMessage());
            }
        }

        return $result;
    }

    // ClientFence core patch (CF-1049): Pro must check every module for installed adapters before removing any.
    public function assertModuleAdaptersUnused(string $mod): void
    {
        $inUse = [];
        foreach (['Payment/Adapter' => 'SELECT gateway AS name FROM pay_gateway', 'Registrar/Adapter' => 'SELECT registrar AS name FROM tld_registrar', 'Server/Manager' => 'SELECT manager AS name FROM service_hosting_server'] as $dir => $sql) {
            $names = array_filter(
                array_map(Path::getFilenameWithoutExtension(...), glob(Path::join(PATH_MODS, ucfirst($mod), $dir, '*.php')) ?: []),
                fn (string $name): bool => !is_file(Path::join(PATH_LIBRARY, $dir, $name . '.php')),
            );
            if ($names !== []) {
                $inUse = [...$inUse, ...array_intersect($names, array_column($this->di['db']->getAll($sql), 'name'))];
            }
        }
        if ($inUse !== []) {
            throw new \ClientFence\InformationException('This module provides :list, which is still installed. Remove it first, then deactivate the module.', [':list' => implode(', ', array_unique($inUse))]);
        }
    }

    /**
     * Deactivate an extension.
     *
     * @throws \ClientFence\InformationException
     */
    public function deactivate(Extension $ext): bool
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        switch ($ext->getType()) {
            case \ClientFence\ExtensionManager::TYPE_HOOK:
                $file = Path::changeExtension(ucfirst((string) $ext->getName()), '.php');
                $destination = Path::join(PATH_LIBRARY, 'Hook', $file);
                if ($this->filesystem->exists($destination)) {
                    $this->filesystem->remove($destination);
                }

                break;

            case \ClientFence\ExtensionManager::TYPE_MOD:
                $mod = $ext->getName();
                if ($this->isCoreModule($mod)) {
                    throw new \ClientFence\InformationException('Core modules are an integral part of the ClientFence system and cannot be deactivated.');
                }
                $this->assertModuleAdaptersUnused($mod);

                break;

            default:
                break;
        }

        $this->di['em']->remove($ext);
        $this->di['em']->flush();
        // ClientFence core patch: drop the disabled module's widgets even when hooks are unavailable.
        if ($ext->getType() === Extension::TYPE_MOD) {
            $this->di['mod_service']('Widgets')->invalidateCache();
        }

        return true;
    }

    /**
     * Uninstall a deactivated extension, remove its files from the disk and call $extension->uninstall() to trigger database cleanup.
     *
     * @param string $type Type of the extension (mod, theme, ...)
     * @param string $id   ID of the extension
     *
     * @throws \ClientFence\Exception
     */
    public function uninstall(string $type, string $id): bool
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'uninstall_extensions');

        if ($this->isCoreModule($id)) {
            throw new \ClientFence\InformationException('Core modules are an integral part of the ClientFence system and cannot be uninstalled.');
        }

        if ($this->isExtensionActive($type, $id)) {
            throw new \ClientFence\InformationException('Cannot uninstall an active module. Please deactivate it first.');
        }

        // ClientFence core patch: reinstalling a service module can reuse IDs that existing orders still reference.
        $module = strtolower($id);
        if ($type === \ClientFence\ExtensionManager::TYPE_MOD
            && str_starts_with($module, 'service')
            && $this->di['dbal']->fetchOne('SELECT 1 FROM client_order WHERE service_type = ? LIMIT 1', [substr($module, 7)]) !== false) {
            throw new \ClientFence\InformationException('Orders of this product type still exist. Delete them before uninstalling the module.');
        }

        // Determine the path based on extension type
        $path = $this->getExtensionPath($type, $id);

        // Try calling $module->uninstall() for modules to trigger database cleanup
        if ($type === \ClientFence\ExtensionManager::TYPE_MOD) {
            $mod = $this->di['mod']($id);

            // ClientFence core patch: a module that cannot run here cannot run its own cleanup either: its files still go,
            // its tables (and their recorded database steps) stay.
            if ($mod->cannotRun() === null) {
                try {
                    $mod->uninstall();
                } catch (\Exception $e) {
                    throw new \ClientFence\Exception('An exception was thrown by the :name module: :err', [':name' => $id, ':err' => $e->getMessage()]);
                }
                // ClientFence core patch: its tables are gone, so a new install runs its database steps again (ModuleMigrations).
                \ClientFence\Mod\Clientfence\ModuleMigrations::forget($this->di, $id);
            } else {
                $this->di['logger']->warning('Uninstalled the %s module without its own cleanup: it cannot run on this PHP.', $id);
            }
        }

        // Finally remove the extension files from disk if they exist
        if ($this->filesystem->exists($path)) {
            try {
                $this->filesystem->remove($path);
                $this->di['logger']->info('Removed extension files for "%s" from %s', $id, $path);
            } catch (IOException $e) {
                $this->di['logger']->warning('Failed to remove extension files for "%s": %s', $id, $e->getMessage());

                throw new \ClientFence\Exception('Failed to remove extension files. Please check file permissions and try again or manually remove the files from :path', [':path' => $path]);
            }
        } else {
            throw new \ClientFence\Exception('Could not find the extension files in the supposed path. Please remove them from the disk manually.');
        }

        return true;
    }

    public function downloadAndExtract(string $type, string $id): bool
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        $latest = $this->di['extension_manager']->getLatestExtensionRelease($id);

        if (!isset($latest['download_url'])) {
            throw new \ClientFence\Exception('Couldn\'t find a valid download URL for the extension.');
        }

        if (!$this->di['extension_manager']->isExtensionCompatible($id)) {
            throw new \ClientFence\InformationException('This extension is not compatible with your version of FOSSBilling. Please update FOSSBilling to the latest version and try again.');
        }

        $extractedPath = Path::join(PATH_CACHE, md5(uniqid()));
        $zipPath = Path::join(PATH_CACHE, md5(uniqid()) . '.zip');

        // Create a temporary directory to extract the extension
        $this->filesystem->mkdir($extractedPath, 0o755);

        // Download the extension archive and save it to the cache folder
        $httpClient = $this->di['http_client'];
        $response = $httpClient->request('GET', $latest['download_url']);

        $code = $response->getStatusCode();
        if ($code !== 200) {
            throw new \ClientFence\Exception('Failed to download the extension with error :code', [':code' => $code]);
        }

        $fileHandler = fopen($zipPath, 'w');
        foreach ($httpClient->stream($response) as $chunk) {
            fwrite($fileHandler, (string) $chunk->getContent());
        }
        fclose($fileHandler);

        // Extract the archive
        $zip = new \PhpZip\ZipFile();

        try {
            $zip->openFile($zipPath);
            $zip->extractTo($extractedPath);
            $zip->close();
        } catch (\PhpZip\Exception\ZipException $e) {
            error_log($e->getMessage());

            throw new \ClientFence\Exception('Failed to extract file, please check file and folder permissions. Further details are available in the error log.');
        }

        // Get the destination path for the extension (includes LC_MESSAGES for translations)
        $destination = $this->getExtensionPath($type, $id, true);

        if ($this->filesystem->exists($destination)) {
            throw new \ClientFence\InformationException('Extension :id seems to be already installed.', [':id' => $id], 436);
        }

        try {
            $this->filesystem->rename($extractedPath, $destination);
        } catch (IOException) {
            throw new \ClientFence\Exception("Failed to move extension to it's final destination. Please check permissions for the destination folder. (:destination)", [':destination' => $destination], 437);
        }

        if ($this->filesystem->exists($zipPath)) {
            $this->filesystem->remove($zipPath);
        }

        $this->filesystem->remove($extractedPath);

        return true;
    }

    public function getInstalledMods()
    {
        return $this->getExtensionRepository()->findInstalledNamesByType(Extension::TYPE_MOD);
    }

    private function installModule(Extension $ext): bool
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        $mod = $this->di['mod']($ext->getName());

        if ($mod->isCore()) {
            throw new \ClientFence\InformationException('ClientFence core modules cannot be installed or removed');
        }

        $info = $mod->getManifest();
        $this->checkModule($mod, (string) $ext->getName(), $info);

        // Allow install module even if no installer exists
        // as it can be simple module
        // perform install script if available
        try {
            $mod->install();
        } catch (\ClientFence\Exception $e) {
            if ($e->getCode() != 408) {
                throw $e;
            }
        }
        // ClientFence core patch: then the module's database steps (ModuleMigrations).
        \ClientFence\Mod\Clientfence\ModuleMigrations::apply($this->di, $ext->getName());

        $ext->setVersion($info['version'] !== null ? (string) $info['version'] : null);
        $this->di['em']->flush();

        return true;
    }

    /**
     * ClientFence core patch: refuses a module at activation and upgrade (upgradeModule()) when its manifest's minimum
     * versions are not met, its known keys have the wrong type (ServiceTypes::invalid()), or its module API level or
     * requirements are not met on this PHP (Module::cannotRun()).
     *
     * @throws \ClientFence\InformationException
     */
    private function checkModule(\ClientFence\Module $mod, string $name, array $info): void
    {
        // ClientFence core patch: a manifest's minimum versions are checked against the FOSSBilling base and the ClientFence release (VERSION is a placeholder that refused every module with a minimum).
        if (($unmet = \ClientFence\Module::unmetMinimum($info)) !== null) {
            throw new \ClientFence\InformationException('Module cannot be installed. It requires :product :min or later; this site has :v.', array_combine([':product', ':min', ':v'], $unmet));
        }
        if (($problem = \ClientFence\ServiceTypes::invalid($name, $info) ?? $mod->cannotRun()) !== null) {
            throw new \ClientFence\InformationException(...$problem);
        }
    }

    public function activateExistingExtension(array $data): array
    {
        if (!isset($data['type'], $data['id']) || $data['type'] === '' || $data['id'] === '') {
            throw new \ClientFence\InformationException('Extension type and ID are required');
        }

        // ClientFence core patch (0.8.9 port): validate local module files before persisting activation state.
        if ($data['type'] === \ClientFence\ExtensionManager::TYPE_MOD) {
            $this->di['mod']($data['id'])->getManifest();
        }

        $ext = $this->getExtensionRepository()->findOneByTypeAndName($data['type'], $data['id']);
        $persistedNewly = false;
        if (!$ext instanceof Extension) {
            $ext = new Extension();
            $ext->setName($data['id']);
            $ext->setType($data['type']);
            $ext->setVersion(null);
            $ext->setStatus(Extension::STATUS_DEACTIVATED);
            $this->di['em']->persist($ext);
            $this->di['em']->flush();
            $persistedNewly = true;
        }
        $ext_id = $ext->getId();
        $this->di['events_manager']->fire(['event' => 'onBeforeAdminActivateExtension', 'params' => ['id' => $ext_id]]);

        try {
            $result = $this->activate($ext);
        } catch (\Exception $e) {
            if ($persistedNewly) {
                $this->di['em']->remove($ext);
                $this->di['em']->flush();
            }

            throw $e;
        }
        $this->di['events_manager']->fire(['event' => 'onAfterAdminActivateExtension', 'params' => ['id' => $ext_id]]);
        $this->di['logger']->info('Activated extension "%s"', $data['id']);

        return $result;
    }

    public function getConfig(string $ext): array
    {
        return $this->di['cache']->get("config_{$ext}", function (ItemInterface $item) use ($ext) {
            $item->expiresAfter(60 * 60);

            $meta = $this->getExtensionMetaRepository()->findOneByExtensionAndScope($ext, 'config');
            // ClientFence core patch (0.8.9 port): reading absent settings must not create metadata.
            if ($meta === null) {
                $config = [];
            } else {
                $decrypted = $this->di['crypt']->decrypt($meta->getMetaValue(), $this->_getSalt());
                $config = is_string($decrypted) ? json_decode($decrypted, true) : [];
            }

            $config['ext'] = $ext;

            return $config;
        });
    }

    public function setConfig($data): bool
    {
        // Intentional defense-in-depth: this method stores sensitive configuration,
        // so authorization is enforced here independently of any caller-side checks.
        $this->hasManagePermission($data['ext']);
        $ext = $data['ext'];
        $stored = $this->getConfig($ext);
        // ClientFence core patch: email settings permission must not grant server command execution through custom DSNs.
        if ($ext === 'mod_email' && !$this->di['mod_service']('Staff')->isSuperAdministrator()) {
            $transportKeys = array_flip(['mailer', 'custom_dsn', 'smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'sendgrid_key']);
            $data = array_diff_key($data, $transportKeys) + array_intersect_key($stored, $transportKeys);
            // ClientFence core patch: nor the email layout, which wraps the sign-in link emails (Email/Layout.php, layout_save).
            $layoutKeys = array_flip(\ClientFence\Mod\Email\Layout::KEYS);
            $data = array_diff_key($data, $layoutKeys) + array_intersect_key($stored, $layoutKeys);
        }
        // ClientFence: settings a module's settings page saves with their own forms
        // (Clientfence\Service::SETTINGS, the hosting panels' switches, Google sign-in, ticket files,
        // email import and network status) are kept
        // when the page's main form saves the rest.
        // ClientFence core patch (forum #181): with the language versions of the store title and subtitle (Service::homes()).
        $kept = array_keys(array_filter(\ClientFence\Mod\Clientfence\Service::homes(), static fn (string $owner): bool => 'mod_' . $owner === $ext));
        if ($ext === 'mod_servicehosting') {
            $kept = [...$kept, ...\ClientFence\Mod\Servicehosting\Panel\Panels::settingKeys()];
        }
        if ($ext === 'mod_client') {
            $kept = [...$kept, ...array_keys(\ClientFence\Mod\Client\Google::DEFAULTS)];
            // ClientFence core patch: the ID documents tab saves its own form (Client/IdDocuments.php).
            $kept = [...$kept, ...array_keys(\ClientFence\Mod\Client\IdDocuments::DEFAULTS)];
        }
        if ($ext === 'mod_email') {
            // ClientFence core patch: the email layout is saved by its own tab (Email/Layout.php).
            $kept = [...$kept, ...\ClientFence\Mod\Email\Layout::KEYS];
        }
        if ($ext === 'mod_staff') {
            // The staff IP address rule is saved by Sign-in security (Clientfence/SignInSecurity.php).
            $kept = [...$kept, 'check_ip', 'allowed_ips'];
        }
        if ($ext === 'mod_support') {
            // ClientFence core patch: the ticket attachment and mail import settings are saved by their own forms.
            $kept = [...$kept, 'ticket_files_days', 'ticket_file_types', ...array_keys(\ClientFence\Mod\Support\MailImport::DEFAULTS)];
            // The network status switches (Support settings > Network Status, NetworkIssues).
            $kept = [...$kept, ...\ClientFence\Mod\Support\NetworkIssues::SETTINGS];
        }
        $data += array_intersect_key($stored, array_flip($kept));
        // ClientFence core patch: WHMCS custom client fields, their types and Validation checked before they are saved (Client/CustomFields.php).
        if ($ext === 'mod_client' && array_key_exists('custom_fields', $data)) {
            $data['custom_fields'] = \ClientFence\Mod\Client\CustomFields::clean($data['custom_fields']);
        }
        // ClientFence core patch (#222): a country's usual name in the staff member's language is kept in English, which System's guest countries() shows in each visitor's language.
        if ($ext === 'mod_system' && is_string($data['countries'] ?? null)) {
            $shown = Countries::getNames();
            $english = Countries::getNames('en');
            $data['countries'] = preg_replace_callback(
                '/^([A-Z]{2})=(.*\S)/mu',
                static fn (array $line): string => ($shown[$line[1]] ?? null) === $line[2] ? $line[1] . '=' . $english[$line[1]] : $line[0],
                $data['countries'],
            ) ?? $data['countries'];
            // The whole list, unchanged, is no choice: each visitor gets it in their own order too.
            if (preg_split('/\R/u', trim($data['countries'])) === array_map(static fn (string $code): string => $code . '=' . $english[$code], array_keys($shown))) {
                $data['countries'] = '';
            }
        }

        $this->di['events_manager']->fire(['event' => 'onBeforeAdminExtensionConfigSave', 'params' => $data]);

        $meta = $this->getExtensionMetaRepository()->findOneByExtensionAndScope($ext, 'config');
        $config = json_encode($data);
        $encrypted = $this->di['crypt']->encrypt($config, $this->_getSalt());

        if ($meta === null) {
            $meta = new ExtensionMeta();
            $meta->setExtension($ext);
            $meta->setMetaKey('config');
            $meta->setMetaValue($encrypted);
            $this->di['em']->persist($meta);
        } else {
            $meta->setMetaValue($encrypted);
        }
        $this->di['em']->flush();

        $this->di['events_manager']->fire(['event' => 'onAfterAdminExtensionConfigSave', 'params' => $data]);
        $this->di['logger']->info("Updated extension {$ext} configuration.");
        $this->di['cache']->delete("config_{$ext}");
        // ClientFence core patch: Module::getConfig() reads it again.
        \ClientFence\RequestCache::forget($this->di, 'mod.config.' . substr((string) $ext, 4));

        return true;
    }

    /**
     * Get the filesystem path for an extension based on its type and ID.
     *
     * @param string $type                  Extension type
     * @param string $id                    Extension ID
     * @param bool   $includeMessagesSubdir Whether to include LC_MESSAGES subdirectory for translations (used during installation)
     *
     * @return string The filesystem path for the extension
     *
     * @throws \ClientFence\InformationException If the extension type is not supported
     */
    public function getExtensionPath(string $type, string $id, bool $includeMessagesSubdir = false): string
    {
        $this->assertValidExtensionIdentifier($id);

        $basePath = $this->getExtensionBasePath($type);
        $path = match ($type) {
            \ClientFence\ExtensionManager::TYPE_MOD,
            \ClientFence\ExtensionManager::TYPE_PG => Path::join($basePath, ucfirst($id)),
            \ClientFence\ExtensionManager::TYPE_THEME => Path::join($basePath, $id),
            \ClientFence\ExtensionManager::TYPE_TRANSLATION => $includeMessagesSubdir
                ? Path::join($basePath, $id, 'LC_MESSAGES')
                : Path::join($basePath, $id),
            default => throw new \ClientFence\InformationException('Extension type (:type) is not supported for automatic path determination.', [':type' => $type]),
        };

        $this->assertPathWithinBasePath($path, $basePath);

        return $path;
    }

    private function getExtensionBasePath(string $type): string
    {
        return match ($type) {
            \ClientFence\ExtensionManager::TYPE_MOD => PATH_MODS,
            \ClientFence\ExtensionManager::TYPE_THEME => PATH_THEMES,
            \ClientFence\ExtensionManager::TYPE_TRANSLATION => PATH_LANGS,
            \ClientFence\ExtensionManager::TYPE_PG => Path::join(PATH_LIBRARY, 'Payment', 'Adapter'),
            default => throw new \ClientFence\InformationException('Extension type (:type) is not supported for automatic path determination.', [':type' => $type]),
        };
    }

    private function assertValidExtensionIdentifier(string $id): void
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $id) !== 1) {
            throw new \ClientFence\InformationException('Extension ID contains invalid characters.');
        }
    }

    private function assertPathWithinBasePath(string $path, string $basePath): void
    {
        $canonicalBasePath = Path::canonicalize($basePath);
        $canonicalPath = Path::canonicalize($path);

        if (!Path::isBasePath($canonicalBasePath, $canonicalPath)) {
            throw new \ClientFence\InformationException('Extension path resolved outside the expected extension directory.');
        }
    }

    private function _getSalt(): ?string
    {
        return Config::getProperty('info.salt');
    }

    /**
     * @return mixed[]
     */
    public function getCoreAndActiveModules(): array
    {
        $list = $this->getExtensionRepository()->findInstalledNamesByType(Extension::TYPE_MOD);

        $extensionMod = $this->di['mod']('extension');
        $mods = $extensionMod->getCoreModules();

        $modules = array_merge($mods, $list);
        sort($modules);

        return $modules;
    }

    public function getCoreAndActiveModulesAndPermissions(): array
    {
        $enabledModules = $this->getCoreAndActiveModules();
        $modules = [];

        foreach ($enabledModules as $module) {
            if ($module == 'index') {
                continue;
            }

            $permissions = $this->getSpecificModulePermissions($module);
            $modules[$module]['permissions'] = $permissions;
        }

        return $modules;
    }

    public function getSpecificModulePermissions(string $module): array
    {
        $class = 'ClientFence\Mod\\' . ucfirst($module) . '\Service';
        // ClientFence core patch: class_exists() would load the code of a module that cannot run here (runs()); it then
        // declares no permission, so its settings stay refused (hasManagePermission()).
        if ($this->runs($module) && class_exists($class) && method_exists($class, 'getModulePermissions')) {
            $moduleService = new $class();
            if (method_exists($moduleService, 'setDi')) {
                $moduleService->setDi($this->di);
            }
            $permissions = $moduleService->getModulePermissions();

            if (isset($permissions['hide_permissions']) && !$permissions['hide_permissions']) {
                unset($permissions['hide_permissions']);
            }

            // Fill in the manage_settings permission as it will always be the same
            if (isset($permissions['manage_settings'])) {
                $permissions['manage_settings'] = [
                    'type' => 'bool',
                    'display_name' => __trans('Manage settings'),
                    'description' => __trans('Allows the staff member to edit settings for this module.'),
                ];
            }

            return $permissions;
        }

        return [];
    }

    // Checks if the current user has permission to edit a module's settings
    public function hasManagePermission(string $module): void
    {
        // ClientFence core patch: an exact extension name only. The settings table compares names
        // ignoring trailing spaces, so "mod_email " would reach mod_email's settings as an inactive
        // module (manage_extensions) instead of the email module's own manage_settings permission.
        if (preg_match('/\A(mod_)?[a-z0-9_]+\z/', $module) !== 1) {
            throw new \ClientFence\InformationException('Unknown extension.', [], 404);
        }
        $staff_service = $this->di['mod_service']('Staff');
        $permission_module = str_starts_with($module, 'mod_') ? substr($module, 4) : $module;

        // Inactive modules can only be managed by staff allowed to manage extensions,
        // for example to write default configuration during module installation
        if (!$this->isExtensionActive('mod', $permission_module)) {
            $staff_service->checkPermissionsAndThrowException('extension', 'manage_extensions');

            return;
        }

        // First check if any access is allowed to the module for this person
        if (!$staff_service->hasPermission(null, $permission_module)) {
            throw new \ClientFence\InformationException('You do not have permission to access the :mod: module', [':mod:' => $permission_module], 403);
        }

        $module_permissions = $this->getSpecificModulePermissions($permission_module);

        // If they have access, let's see if that module has a permission specifically for managing settings and check if they have that permission.
        if (!array_key_exists('manage_settings', $module_permissions) || !$staff_service->hasPermission(null, $permission_module, 'manage_settings')) {
            throw new \ClientFence\InformationException('You do not have permission to perform this action', [], 403);
        }
    }
}
