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

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Coordinates the post-update finalization flow.
 *
 * The state file under PATH_DATA, update-finalization.json, records both
 * pending finalization work and the last version that completed finalization.
 * If the file is missing or contains a completed version that does not match the
 * currently installed files, the current code creates a pending state. This is
 * how updates from old versions and manual file uploads are forced to go through
 * finalization even though they could not create pending state before files changed.
 */
class UpdateFinalization implements InjectionAwareInterface
{
    public const string STATE_FILENAME = 'update-finalization.json';

    private const string STATUS_PENDING = 'pending';
    private const string STATUS_FINALIZED = 'finalized';
    private const string STATUS_COMPLETE = 'complete';

    private const array ALLOWED_ADMIN_PATHS = [
        'staff/login',
        // ClientFence core patch: the staff email PIN page (Clientfence/SignInSecurity.php).
        'staff/login/pin',
        // ClientFence core patch: the staff authenticator code page (Client/TwoFactor.php).
        'staff/login/code',
        'system/update/finalize',
    ];
    private const array ALLOWED_ADMIN_API_CALLS = [
        'system_update_finalization_status',
        'system_finalize_update',
        'system_complete_update_finalization',
        'profile_logout',
    ];

    private ?\Pimple\Container $di = null;
    private Filesystem $filesystem;
    private readonly string $statePath;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
        $this->statePath = Path::join(PATH_DATA, self::STATE_FILENAME);
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        if (isset($di['filesystem'])) {
            $this->filesystem = $di['filesystem'];
        }
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function isRequired(bool $ensure = true): bool
    {
        if ($ensure && !Environment::isTesting()) {
            $this->ensureCurrentVersionFinalization();
        }

        return $this->stateRequiresFinalization($this->readState());
    }

    public function getStatus(bool $ensure = true): array
    {
        if ($ensure && !Environment::isTesting()) {
            $this->ensureCurrentVersionFinalization();
        }

        $state = $this->readState();

        return [
            'required' => $this->stateRequiresFinalization($state),
            'status' => $state['status'] ?? 'not_required',
            'current_version' => Version::VERSION,
            'clientfence_version' => Version::CLIENTFENCE,
            'state' => $state,
            'pending_patches' => $this->getAvailablePatchCount(),
        ];
    }

    public function ensureCurrentVersionFinalization(): ?array
    {
        $state = $this->readState();
        if ($this->isCompleteForCurrentVersion($state)) {
            return null;
        }

        // A previous finalize may have run against stale code and stamped the
        // state finalized without applying anything. Flip it back to pending
        // so the finalize screen offers finalization again instead of leaving
        // the install wedged with patches unapplied.
        $pendingPatches = ($state['status'] ?? null) === self::STATUS_FINALIZED ? $this->getAvailablePatchCount() : null;
        if (($pendingPatches ?? 0) > 0) {
            $state['status'] = self::STATUS_PENDING;
            $state['finalized_at'] = null;
            $this->writeState($state);

            return $state;
        }

        // ClientFence core patch: an update whose patches all applied completes on the next request, which
        // runs the new code (a visitor, staff or the cron), so the site reopens without the Finalize click.
        // A failed or incomplete update, or an unreadable patch level, keeps the Finalize screen.
        if ($pendingPatches === 0) {
            try {
                $state = $this->completeFinalizationOnce() ?? $state;
            } catch (\Throwable $e) {
                error_log('Completing the update finalization failed: ' . $e->getMessage());
            }

            return $this->isCompleteForCurrentVersion($state) ? null : $state;
        }

        // Pending/finalized states contain the original maintenance-mode state,
        // so keep them intact until the admin completes finalization.
        if ($this->stateRequiresFinalization($state)) {
            return $state;
        }

        $fromVersion = is_string($state['version'] ?? null) ? $state['version'] : null;

        return $this->createPendingState(
            $fromVersion,
            Version::VERSION,
            [
                'source' => $fromVersion !== null ? 'version-state-mismatch' : 'missing-finalization-state',
                'branch' => Config::getProperty('update_branch', 'release'),
            ]
        );
    }

    public function createPendingState(?string $fromVersion, string $targetVersion, array $context = []): array
    {
        $existing = $this->readState();
        if ($this->stateRequiresFinalization($existing)) {
            return $existing;
        }

        $state = [
            'status' => self::STATUS_PENDING,
            'from_version' => $fromVersion,
            'target_version' => $targetVersion,
            'branch' => $context['branch'] ?? Config::getProperty('update_branch', 'release'),
            'update_type' => $context['update_type'] ?? $this->detectUpdateType($fromVersion, $targetVersion),
            'source' => $context['source'] ?? 'update',
            'created_at' => date(DATE_ATOM),
            'finalized_at' => null,
            'completed_at' => null,
            'maintenance_mode' => self::normalizeMaintenanceMode(Config::getProperty('maintenance_mode', [])),
        ];

        // Write the pending state before enabling maintenance mode so a failed
        // config write still leaves recoverable evidence that finalization is pending.
        $this->writeState($state);
        $this->enableMaintenanceMode();

        return $state;
    }

    /**
     * Runs config/database patches with the currently loaded codebase.
     *
     * This is intentionally separate from completeFinalization(): after patches
     * run, the admin still has a review step before maintenance mode is restored.
     */
    public function finalizeUpdate(): array
    {
        $state = $this->ensureCurrentVersionFinalization();

        try {
            $this->clearCache();

            $patcher = $this->createPatcher();
            $patcher->applyConfigPatches(force: true);
            $patcher->applyCorePatches(force: true);

            if ($this->shouldRemoveInstallDirectory()) {
                $this->filesystem->remove(Path::join(PATH_ROOT, 'install'));
            }
            $this->clearCache();
        } catch (IOException $e) {
            error_log($e->getMessage());

            throw new Exception('Unable to clear cache and/or remove install folder while finalizing the update. Further details are available in the error log.');
        }

        if ($state !== null) {
            $state['status'] = self::STATUS_FINALIZED;
            $state['finalized_at'] = date(DATE_ATOM);
            $this->writeState($state);
        }

        return $this->getStatus(false);
    }

    public function completeFinalization(?string $clientfence = null): void
    {
        $state = $this->readState();
        if ($state === null || $this->isCompleteForCurrentVersion($state)) {
            // Nothing is pending, but writing a complete state makes fresh/manual
            // states explicit and prevents the fallback from recreating pending work.
            $this->writeCompleteState(clientfence: $clientfence);

            return;
        }

        if (($state['status'] ?? null) !== self::STATUS_FINALIZED) {
            throw new InformationException('Update finalization must be run before it can be completed.');
        }

        $patchStatus = $this->getPatchStatus();
        $pendingPatches = $patchStatus['pending'] ?? null;
        if ($pendingPatches !== null && $pendingPatches > 0) {
            throw new InformationException('There are still :count: pending update patches (database level :current:, code level :latest:). Re-run finalization before completing the update.', [':count:' => $pendingPatches, ':current:' => $patchStatus['current'] ?? 'unknown', ':latest:' => $patchStatus['latest'] ?? 'unknown']);
        }

        $state['completed_at'] = date(DATE_ATOM);
        // Restore the exact maintenance-mode state captured when the pending
        // state was created. If maintenance was already enabled before the update,
        // it stays enabled.
        $this->restoreMaintenanceMode($state);
        $this->writeCompleteState($state, $clientfence);

        // ClientFence core patch: this request runs the new code, so built-in templates of a module new in this release are listed too.
        try {
            $this->di['mod_service']('email')->templateBatchGenerate();
        } catch (\Throwable $e) {
            $this->di['logger']->setChannel('update')->warning('New built-in email templates were not listed: ' . $e->getMessage());
        }

        $this->clearCache();
    }

    /**
     * ClientFence core patch: an update whose files were put back (Update::performUpdate()) leaves
     * nothing to finalize: the maintenance setting from before the update returns and the state
     * records the running version again.
     */
    public function cancelPendingState(): void
    {
        $state = $this->readState();
        if (($state['status'] ?? null) !== self::STATUS_PENDING) {
            return;
        }
        $this->restoreMaintenanceMode($state);
        $this->writeCompleteState();
        $this->clearCache();
    }

    /**
     * ClientFence core patch: completes a finalized update in one request only; a request that
     * arrives meanwhile gets null and keeps the state it read. Returns the state afterwards.
     */
    private function completeFinalizationOnce(): ?array
    {
        $lock = @fopen($this->statePath . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }

        try {
            if (($this->readState()['status'] ?? null) === self::STATUS_FINALIZED) {
                $this->completeFinalization();
            }

            return $this->readState();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function finalizeAndComplete(): void
    {
        // CLI patching has no review screen, so it performs both web steps.
        $this->finalizeUpdate();
        $this->completeFinalization();
    }

    public function writeCompleteState(?array $state = null, ?string $clientfence = null): void
    {
        $timestamp = date(DATE_ATOM);

        $this->writeState([
            'status' => self::STATUS_COMPLETE,
            'version' => Version::VERSION,
            'clientfence' => $clientfence ?? Version::CLIENTFENCE,
            'from_version' => $state['from_version'] ?? null,
            'target_version' => $state['target_version'] ?? Version::VERSION,
            'finalized_at' => $state['finalized_at'] ?? $timestamp,
            'completed_at' => $state['completed_at'] ?? $timestamp,
        ]);
    }

    public function isAdminPathAllowed(string $path): bool
    {
        $path = trim($path, '/');

        return in_array($path, self::ALLOWED_ADMIN_PATHS, true);
    }

    public function isAdminApiCallAllowed(string $class, string $method): bool
    {
        $call = str_starts_with($method, $class . '_') ? $method : "{$class}_{$method}";

        return in_array($call, self::ALLOWED_ADMIN_API_CALLS, true);
    }

    private function readState(): ?array
    {
        if (!$this->filesystem->exists($this->statePath)) {
            return null;
        }

        try {
            $decoded = json_decode($this->filesystem->readFile($this->statePath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException|IOException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function writeState(array $state): void
    {
        $this->filesystem->mkdir(PATH_DATA, 0o755);
        $this->filesystem->dumpFile($this->statePath, self::encodeJson($state));
    }

    private function enableMaintenanceMode(): void
    {
        $config = Config::getConfig();
        $maintenanceMode = self::normalizeMaintenanceMode($config['maintenance_mode'] ?? []);

        $maintenanceMode['enabled'] = true;
        // Keep login and finalization reachable while every other public/client
        // route remains protected by maintenance mode.
        $maintenanceMode['allowed_urls'] = array_values(array_unique(array_merge(
            (array) ($maintenanceMode['allowed_urls'] ?? []),
            $this->getFinalizationAllowedUrls()
        )));

        $config['maintenance_mode'] = $maintenanceMode;
        Config::setConfig($config, false);
    }

    private function restoreMaintenanceMode(array $state): void
    {
        $config = Config::getConfig();

        $config['maintenance_mode'] = self::normalizeMaintenanceMode($state['maintenance_mode'] ?? []);
        Config::setConfig($config, false);
    }

    private function getFinalizationAllowedUrls(): array
    {
        $adminPrefix = defined('ADMIN_PREFIX') ? rtrim((string) ADMIN_PREFIX, '/') : '/admin';

        return array_map(
            static fn (string $path): string => $adminPrefix . '/' . $path,
            self::ALLOWED_ADMIN_PATHS
        );
    }

    /**
     * Mirrors checkInstaller()'s guard in load.php: skipped for explicit dev/test
     * environments, so those instances keep the installer.
     */
    private function shouldRemoveInstallDirectory(): bool
    {
        return Environment::isProduction();
    }

    private function getAvailablePatchCount(): ?int
    {
        try {
            // Patch counting depends on the database being reachable. During early
            // recovery paths it is better to show an unknown count than to block the page.
            return $this->createPatcher()->availablePatches();
        } catch (\Throwable) {
            return null;
        }
    }

    private function getPatchStatus(): ?array
    {
        try {
            // Same recoverability contract as getAvailablePatchCount(): an
            // unreadable database reports unknown levels rather than blocking.
            return $this->createPatcher()->patchStatus();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function createPatcher(): UpdatePatcher
    {
        $patcher = new UpdatePatcher();
        if ($this->di instanceof \Pimple\Container) {
            $patcher->setDi($this->di);
        }

        return $patcher;
    }

    private function clearCache(): void
    {
        $this->filesystem->remove(PATH_CACHE);
        $this->filesystem->mkdir(PATH_CACHE, 0o755);
        // ClientFence core patch: also the cache pools, as the admin's Clear cache does: with Redis or
        // Memcached an update otherwise keeps the old widget registry (a new tab never shows).
        Cache\CacheFactory::clearAll();
    }

    private function stateRequiresFinalization(?array $state): bool
    {
        return in_array($state['status'] ?? null, [self::STATUS_PENDING, self::STATUS_FINALIZED], true);
    }

    private function isCompleteForCurrentVersion(?array $state): bool
    {
        // ClientFence core patch: the ClientFence version too, so uploading a new ClientFence release
        // (same FOSSBilling base) asks for finalization. A state written before ClientFence recorded
        // its version has no `clientfence` key and counts as current.
        return ($state['status'] ?? null) === self::STATUS_COMPLETE
            && ($state['version'] ?? null) === Version::VERSION
            && (!array_key_exists('clientfence', $state) || $state['clientfence'] === Version::CLIENTFENCE);
    }

    private function detectUpdateType(?string $fromVersion, string $targetVersion): ?int
    {
        if ($fromVersion === null || $fromVersion === '' || Version::isPreviewVersion($fromVersion) || Version::isPreviewVersion($targetVersion)) {
            return null;
        }

        return Version::getUpdateType($targetVersion, $fromVersion);
    }

    private static function encodeJson(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }

    private static function normalizeMaintenanceMode(mixed $maintenanceMode): array
    {
        return is_array($maintenanceMode) ? $maintenanceMode : [];
    }
}
