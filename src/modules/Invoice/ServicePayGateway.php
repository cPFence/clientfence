<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Invoice;

use ClientFence\InformationException;
use ClientFence\InjectionAwareInterface;
use ClientFence\Mod\Clientfence\Branding;
use ClientFence\SecretConfig;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Exception\DirectoryNotFoundException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ServicePayGateway implements InjectionAwareInterface
{
    /**
     * Sent by the admin UI in place of a secret config field's value to mean
     * "keep the currently stored value". Blank input means the same thing;
     * this sentinel exists only for clients that can't send an empty string.
     */
    public const string CREDENTIAL_KEEP_SENTINEL = '__KEEP__';

    /** ClientFence core patch (CF-464): the built-in icon of each shipped gateway, a file in public/gateways (used only when it is there). */
    public const array DEFAULT_ICONS = [
        'PayPalEmail' => 'paypal.svg', 'PayPalAutoPay' => 'paypal.svg', 'Stripe' => 'stripe.svg', 'Custom' => 'bank.svg',
        'CustomConvert' => 'bank.svg', 'Mollie' => 'card.svg', 'GoCardless' => 'card.svg', 'PayU' => 'card.svg',
        'PayTabs' => 'card.svg', 'CCAvenue' => 'card.svg', 'Eway' => 'card.svg',
    ];

    protected ?\Pimple\Container $di = null;

    public function __construct(private ?Filesystem $filesystem = null)
    {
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

    public function getSearchQuery(array $data): array
    {
        $sql = 'SELECT *
            FROM pay_gateway
            WHERE 1 ';

        $search = $data['search'] ?? null;
        $enabled = $data['enabled'] ?? null;
        $allowSingle = $data['allow_single'] ?? null;
        $allowRecurrent = $data['allow_recurrent'] ?? null;
        $testMode = $data['test_mode'] ?? null;
        $params = [];
        if ($search) {
            $sql .= 'AND (name LIKE :search OR gateway LIKE :search) ';
            $params[':search'] = "%$search%";
        }

        if ($enabled !== null && $enabled !== '') {
            $sql .= 'AND enabled = :enabled ';
            $params[':enabled'] = (int) $enabled;
        }

        if ($allowSingle !== null && $allowSingle !== '') {
            $sql .= 'AND allow_single = :allow_single ';
            $params[':allow_single'] = (int) $allowSingle;
        }

        if ($allowRecurrent !== null && $allowRecurrent !== '') {
            $sql .= 'AND allow_recurrent = :allow_recurrent ';
            $params[':allow_recurrent'] = (int) $allowRecurrent;
        }

        if ($testMode !== null && $testMode !== '') {
            $sql .= 'AND test_mode = :test_mode ';
            $params[':test_mode'] = (int) $testMode;
        }

        // ClientFence core patch (GitHub #43): the order clients see the payment methods in.
        $sql .= ' ORDER BY position, id';

        return [$sql, $params];
    }

    /**
     * @return mixed[]
     */
    public function getPairs(): array
    {
        $sql = 'SELECT id, gateway, name
            FROM pay_gateway';

        $rows = $this->di['db']->getAll($sql);
        $result = [];
        foreach ($rows as $row) {
            $result[$row['id']] = $row['name'];
        }

        return $result;
    }

    /**
     * @return mixed[]
     */
    public function getAvailable(): array
    {
        $sql = 'SELECT id, gateway, name
            FROM pay_gateway';

        $rows = $this->di['db']->getAll($sql);
        $exists = [];
        foreach ($rows as $row) {
            $exists[$row['gateway']] = $row['name'];
        }

        $finder = new Finder();
        $finder->files()
            ->in(Path::join(PATH_LIBRARY, 'Payment', 'Adapter'))
            ->name('*.php')
            ->depth('== 0');

        $adapters = [];
        foreach ($finder as $file) {
            $adapter = $file->getFilenameWithoutExtension();
            if (!array_key_exists($adapter, $exists)) {
                $adapters[] = $adapter;
            }
        }

        try {
            $subFinder = new Finder();
            $subFinder->files()
                ->in(Path::join(PATH_LIBRARY, 'Payment', 'Adapter', '*'))
                ->name('*.php')
                ->depth('== 0');
            foreach ($subFinder as $file) {
                $adapter = $file->getFilenameWithoutExtension();
                if (!array_key_exists($adapter, $exists)) {
                    $adapters[] = $adapter;
                }
            }
        } catch (DirectoryNotFoundException) {
            // If the subdirectory does not exist, ignore the exception.
        }

        // ClientFence core patch: gateways shipped by active modules (Extension\Service::getModuleAdapterFiles()).
        foreach (array_keys($this->di['mod_service']('extension')->getModuleAdapterFiles('Payment/Adapter')) as $adapter) {
            if (!array_key_exists($adapter, $exists) && !in_array($adapter, $adapters, true)) {
                $adapters[] = $adapter;
            }
        }

        return $adapters;
    }

    public function install($code): bool
    {
        $available = $this->getAvailable();
        if (!in_array($code, $available)) {
            throw new \ClientFence\Exception('Payment gateway is not available for installation.');
        }

        $new = $this->di['db']->dispense('PayGateway');
        $new->gateway = $code;
        // ClientFence core patch: the adapter's display name and payment kinds, not the code and "allow both".
        $config = $this->getAdapterConfig($new);
        $new->name = $config['title'] ?? $code;
        $new->allow_single = empty($config['supports_one_time_payments']) ? 0 : 1;
        // ClientFence core patch: Stripe renews with the saved card, as WHMCS does, not with Stripe subscriptions (GitHub #7).
        $new->allow_recurrent = empty($config['supports_subscriptions']) || $code === 'Stripe' ? 0 : 1;
        $new->enabled = 0;
        $new->accepted_currencies = null;
        $new->test_mode = 0;
        $new->config = null;
        $new->position = $this->lastPosition();
        $this->di['db']->store($new);

        $this->di['logger']->info('Installed new payment gateway %s', $code);

        return true;
    }

    public function toApiArray(\Model_PayGateway $model, $deep = false, $identity = null): array
    {
        [$single, $recurrent] = $this->_getAllowTuple($model);

        $result = [
            'id' => $model->id,
            'code' => $model->gateway,
            'title' => $model->name,
            'allow_single' => $model->allow_single,
            'allow_recurrent' => $model->allow_recurrent,
            'accepted_currencies' => $this->getAcceptedCurrencies($model),
            // ClientFence core patch (CF-464): the gateway's icon for the payment method lists (icon()).
            'icon' => self::icon($this->di, $model),
        ];

        if ($identity instanceof \Model_Admin) {
            // ClientFence core patch: secrets are stored encrypted (SecretConfig); staff still see only whether one is set.
            $config = SecretConfig::decryptMarkedValues(json_decode($model->config ?? '', true) ?? [], $this->di['crypt']);
            $secretFields = $this->getSecretFields($model);
            foreach ($secretFields as $field) {
                $value = $config[$field] ?? null;
                $config[$field] = null;
                $config[$field . '_set'] = $value !== null && $value !== '';
            }

            $result['supports_one_time_payments'] = $single;
            $result['supports_subscriptions'] = $recurrent;
            $result['config'] = $config;
            $result['secret_fields'] = $secretFields;
            $result['form'] = $this->getFormElements($model);
            $result['description'] = $this->getDescription($model);
            $result['enabled'] = $model->enabled;
            $result['test_mode'] = $model->test_mode;
            $result['callback'] = $this->getCallbackUrl($model);
            // ClientFence: the edit form asks for a replacement when an enabled gateway with unpaid invoices is turned off.
            $result['unpaid_invoices'] = (int) $this->di['em']->getConnection()->fetchOne('SELECT COUNT(*) FROM invoice WHERE gateway_id = ? AND status = ?', [$model->id, \Model_Invoice::STATUS_UNPAID]);
            // ClientFence core patch (CF-467): the card marks the gateway page offers; null for a gateway without the card box (CardTrust.php).
            $result['card_marks'] = isset(\ClientFence\Mod\Invoice\CardTrust::PROVIDERS[(string) $model->gateway]) ? \ClientFence\Mod\Invoice\CardTrust::MARKS : null;
        }

        return $result;
    }

    /**
     * ClientFence core patch: a gateway whose adapter cannot load (its module cannot run here) for staff, with nothing the
     * adapter tells (no settings, secrets or description) and `unavailable` with why, so they can still turn it off
     * (gateway_update() without config loads no adapter) or delete it.
     */
    public function toUnavailableApiArray(\Model_PayGateway $model, string $reason): array
    {
        return [
            'id' => $model->id, 'code' => $model->gateway, 'title' => $model->name, 'enabled' => $model->enabled, 'test_mode' => $model->test_mode,
            // Shown as they are, so saving the form keeps them.
            'allow_single' => $model->allow_single, 'allow_recurrent' => $model->allow_recurrent, 'supports_one_time_payments' => true, 'supports_subscriptions' => true,
            'accepted_currencies' => $this->getAcceptedCurrencies($model), 'icon' => self::icon($this->di, $model), 'config' => [], 'secret_fields' => [], 'form' => [], 'description' => '',
            'callback' => $this->getCallbackUrl($model), 'unavailable' => $reason,
            'unpaid_invoices' => (int) $this->di['em']->getConnection()->fetchOne('SELECT COUNT(*) FROM invoice WHERE gateway_id = ? AND status = ?', [$model->id, \Model_Invoice::STATUS_UNPAID]),
        ];
    }

    /**
     * Config field names for this gateway's adapter whose stored values must
     * be hidden in the API and admin UI: the adapter's own declared secrets
     * plus any form field marked `'secret' => true`.
     *
     * @return string[]
     */
    public function getSecretFields(\Model_PayGateway $model): array
    {
        $secrets = [];

        try {
            $class = $this->getAdapterClassName($model);
            if (is_callable($class . '::getSecretFields')) {
                $declared = $class::getSecretFields();
                $secrets = array_merge($secrets, $declared);
            }
        } catch (\Throwable) {
            // Gateway adapter could not be resolved; fall back to the form's own 'secret' flags below.
        }

        $form = $this->getAdapterConfig($model)['form'] ?? [];
        if (is_array($form)) {
            foreach ($form as $name => $element) {
                $options = $element[1] ?? [];
                // ClientFence core patch: a password field is a secret even when the adapter does not list it.
                if (!empty($options['secret']) || ($element[0] ?? null) === 'password') {
                    $secrets[] = (string) $name;
                }
            }
        }

        return array_values(array_unique($secrets));
    }

    public function copy(\Model_PayGateway $model): int
    {
        $new = $this->di['db']->dispense('PayGateway');
        $new->name = $model->name . ' (Copy)';
        $new->gateway = $model->gateway;
        $new->enabled = 0;
        $new->accepted_currencies = $model->accepted_currencies;
        $new->test_mode = $model->test_mode;
        $new->config = $model->config;
        $new->position = $this->lastPosition();
        $newId = $this->di['db']->store($new);
        // ClientFence core patch (CF-464): the copy keeps the uploaded icon.
        if ($icon = self::iconFile((int) $model->id)) {
            (new Filesystem())->copy(Path::join(PATH_ROOT, $icon), Path::join(PATH_ROOT, preg_replace('/gateway-\d+\./', 'gateway-' . $newId . '.', $icon)));
        }
        $this->di['logger']->info('Copied payment gateway #%s - %s', $newId, $model->gateway);

        return $newId;
    }

    /**
     * ClientFence core patch (GitHub #43): moves a gateway one place up or down in the order clients see the payment methods
     * (the first one offered is picked by default); the order is renumbered 1..n. False at either end.
     */
    public function move(\Model_PayGateway $model, bool $up): bool
    {
        $db = $this->di['dbal'];
        $ids = array_map('intval', $db->fetchFirstColumn('SELECT id FROM pay_gateway ORDER BY position, id'));
        $at = array_search((int) $model->id, $ids, true);
        $to = $at === false ? null : $at + ($up ? -1 : 1);
        if ($to === null || !isset($ids[$to])) {
            return false;
        }
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
        foreach ($ids as $i => $id) {
            $db->update('pay_gateway', ['position' => $i + 1], ['id' => $id]);
        }
        $this->di['logger']->info('Moved payment gateway #%s %s', $model->id, $up ? 'up' : 'down');

        return true;
    }

    /** A new gateway goes last in the order (GitHub #43). */
    private function lastPosition(): int
    {
        return (int) $this->di['dbal']->fetchOne('SELECT COALESCE(MAX(position), 0) + 1 FROM pay_gateway');
    }

    public function update(\Model_PayGateway $model, array $data): bool
    {
        $model->name = $data['title'] ?? $model->name;

        $newEnabled = isset($data['enabled']) ? (bool) $data['enabled'] : (bool) $model->enabled;
        $newTestMode = isset($data['test_mode']) ? (bool) $data['test_mode'] : (bool) $model->test_mode;
        $existingConfig = SecretConfig::decryptMarkedValues(json_decode($model->config ?? '', true) ?? [], $this->di['crypt']);
        $mergedConfig = $existingConfig;
        $secretFields = [];
        if (isset($data['config']) && is_array($data['config'])) {
            $secretFields = $this->getSecretFields($model);
            foreach ($data['config'] as $key => $value) {
                $mergedConfig[$key] = in_array($key, $secretFields, true)
                    ? $this->normalizeSecretValue($key, $value, $existingConfig[$key] ?? null, $model)
                    : $value;
            }
            // ClientFence core patch: the gateway fee (GatewayFees.php) is saved in its bounds.
            if (isset($data['config']['fee'])) {
                // ClientFence core patch (CF-852): "2,5" is refused, not saved as no fee.
                // ClientFence core patch (CF-862): so are an amount below 0 and a percentage above 100, which were saved as 0 and 100.
                if (\ClientFence\Validation\PriceValidator::validateAmount(($data['config']['fee']['percent'] ?? 0) ?: 0, __trans('Percentage')) > 100) {
                    throw new \ClientFence\InformationException(':option must be between :min and :max.', [':option' => __trans('Percentage'), ':min' => 0, ':max' => 100]);
                }
                \ClientFence\Validation\PriceValidator::validateAmount(($data['config']['fee']['fixed'] ?? 0) ?: 0, __trans('Fixed amount'));
                $mergedConfig['fee'] = \ClientFence\Mod\Invoice\GatewayFees::clean((array) $data['config']['fee']);
            }
            // ClientFence core patch (CF-467): the card box's security page link (http or https only) and card marks (CardTrust.php).
            if (isset($data['config']['trust'])) {
                $mergedConfig['trust'] = \ClientFence\Mod\Invoice\CardTrust::clean((array) $data['config']['trust']);
            }
        }

        if ($newEnabled) {
            $this->validateGatewayConfig($model, $mergedConfig, $newTestMode);
        }

        if (isset($data['config']) && is_array($data['config'])) {
            // ClientFence core patch: the gateway's secret fields are encrypted at rest.
            $model->config = json_encode(SecretConfig::encryptSecretFields($mergedConfig, $secretFields, $this->di['crypt']));
        }

        if (isset($data['accepted_currencies']) && is_array($data['accepted_currencies'])) {
            // ClientFence core patch (CF-1062): none selected allows all currencies, as the page says.
            $currencies = array_values(array_filter($data['accepted_currencies']));
            $model->accepted_currencies = $currencies === [] ? null : json_encode($currencies);
        }

        // ClientFence core patch: turning a gateway off moves its unpaid invoices to a replacement, as deleting does.
        if ($model->enabled && !$newEnabled) {
            $this->moveUnpaidInvoices((int) $model->id, isset($data['replacement_id']) && $data['replacement_id'] !== '' ? (int) $data['replacement_id'] : null);
        }
        $model->enabled = $newEnabled;
        $model->allow_single = (bool) ($data['allow_single'] ?? $model->allow_single);
        $model->allow_recurrent = (bool) ($data['allow_recurrent'] ?? $model->allow_recurrent);
        $model->test_mode = $newTestMode;
        $this->di['db']->store($model);
        $this->di['logger']->info('Updated payment gateway %s', $model->gateway);

        return true;
    }

    /**
     * Verify that the gateway configuration would be accepted by the adapter
     * by attempting to instantiate it. This is used to enforce that the
     * required keys for the currently selected test mode are present before
     * persisting an "enabled" gateway update.
     */
    private function validateGatewayConfig(\Model_PayGateway $model, array $config, bool $testMode): void
    {
        $adapterConfig = $config;
        $adapterConfig['test_mode'] = $testMode;

        try {
            $class = $this->getAdapterClassName($model);
            if (!class_exists($class)) {
                return;
            }
            $adapter = new $class($adapterConfig);
            // ClientFence core patch: a gateway with API keys (PayPal Email's REST keys) checks them on saving.
            if (method_exists($adapter, 'testConnection')) {
                $adapter->setDi($this->di);
                $adapter->testConnection();
            }
        } catch (\ClientFence\InformationException $e) {
            throw $e;
        } catch (\Payment_Exception $e) {
            throw new \ClientFence\Exception($e->getMessage(), null, 819);
        } catch (\Throwable $e) {
            throw new \ClientFence\Exception('Payment gateway configuration error: :error', [':error' => $e->getMessage()], 819);
        }
    }

    /**
     * Returns the value to store for a secret config field. Blank, whitespace-only
     * or {@see CREDENTIAL_KEEP_SENTINEL} inputs preserve the existing value;
     * everything else replaces it. A successful rotation is logged (the value
     * itself is never logged).
     */
    private function normalizeSecretValue(string $field, mixed $incoming, mixed $existing, \Model_PayGateway $model): mixed
    {
        if ($incoming === null || !is_scalar($incoming)) {
            return $existing;
        }

        $incoming = (string) $incoming;

        if (trim($incoming) === '' || $incoming === self::CREDENTIAL_KEEP_SENTINEL) {
            return $existing;
        }

        if ($incoming !== $existing) {
            $adminId = $this->di['loggedin_admin']->id ?? 'unknown';
            $this->di['logger']->info('Rotated {field} for payment gateway {gateway_id} by admin {admin_id}', ['field' => $field, 'gateway_id' => (string) $model->id, 'admin_id' => (string) $adminId]);
        }

        return $incoming;
    }

    public function delete(\Model_PayGateway $model, ?int $replacementId = null): bool
    {
        $id = (int) $model->id;
        $db = $this->di['em']->getConnection();

        // ClientFence core patch: as WHMCS, the unpaid invoices move to a replacement gateway; refused while active
        // subscriptions or saved payment methods would stop paying (disabling keeps them). Paid invoices and
        // transactions keep their history.
        if ((int) $db->fetchOne("SELECT COUNT(*) FROM subscription WHERE pay_gateway_id = ? AND status = 'active'", [$id]) > 0) {
            throw new InformationException('This gateway has active subscriptions. Disable it instead of deleting it.');
        }
        if ((int) $db->fetchOne('SELECT COUNT(*) FROM pay_gateway_customer WHERE pay_gateway_id = ? AND saved_cards = 1 AND default_payment_method IS NOT NULL', [$id]) > 0) {
            throw new InformationException('Clients have saved payment methods on this gateway. Disable it instead of deleting it.');
        }
        $this->moveUnpaidInvoices($id, $replacementId);

        // Customer IDs and product caches mean nothing once the gateway is gone (no foreign keys cascade them).
        $db->executeStatement('DELETE FROM pay_gateway_customer WHERE pay_gateway_id = :id', ['id' => $id]);
        $db->executeStatement('DELETE FROM pay_gateway_product WHERE pay_gateway_id = :id', ['id' => $id]);

        $this->di['db']->trash($model);
        // ClientFence core patch (CF-464): the gateway's uploaded icon goes with it.
        self::removeIcon($id);
        $this->di['logger']->info('Removed payment gateway %s', $id);

        return true;
    }

    /** ClientFence: the unpaid invoices of a gateway being deleted or turned off move to an enabled replacement, as WHMCS. */
    private function moveUnpaidInvoices(int $id, ?int $replacementId): void
    {
        $db = $this->di['em']->getConnection();
        if ((int) $db->fetchOne('SELECT COUNT(*) FROM invoice WHERE gateway_id = ? AND status = ?', [$id, \Model_Invoice::STATUS_UNPAID]) === 0) {
            return;
        }
        $replacement = $replacementId !== null && $replacementId !== $id ? $this->di['db']->load('PayGateway', $replacementId) : null;
        if (!$replacement instanceof \Model_PayGateway || !$replacement->enabled) {
            throw new InformationException('Choose an enabled gateway for the unpaid invoices of this gateway.');
        }
        $ids = $db->fetchFirstColumn('SELECT id FROM invoice WHERE gateway_id = ? AND status = ?', [$id, \Model_Invoice::STATUS_UNPAID]);
        $db->executeStatement('UPDATE invoice SET gateway_id = ? WHERE gateway_id = ? AND status = ?', [$replacementId, $id, \Model_Invoice::STATUS_UNPAID]);
        // ClientFence core patch: the moved invoices take the replacement's fee instead of this gateway's (GatewayFees.php).
        foreach ($ids as $invoiceId) {
            $invoice = $this->di['db']->load('Invoice', (int) $invoiceId);
            if ($invoice instanceof \Model_Invoice && $invoice->id) {
                \ClientFence\Mod\Invoice\GatewayFees::apply($this->di, $invoice, (int) $replacementId);
            }
        }
    }

    /**
     * @return mixed[]
     */
    public function getActive(array $data, ?array $categoryGateways = null, ?\ClientFence\Site $site = null): array
    {
        $format = $data['format'] ?? null;

        $gateways = $this->di['db']->find('PayGateway', 'enabled = 1 ORDER BY position, id');
        $result = [];
        foreach ($gateways as $gtw) {
            if ($categoryGateways !== null && !in_array((int) $gtw->id, $categoryGateways, true)) {
                continue;
            }
            // ClientFence core patch: a gateway whose adapter is missing (its module cannot run here) is not offered, so the
            // others still are.
            try {
                // ClientFence core patch: with a currency, only the gateways that take it; with single, only those that take one-time
                // payments (a service's Payment Method on Edit Order).
                if ((!empty($data['currency']) && !$this->acceptsCurrency($gtw, (string) $data['currency'])) || (!empty($data['single']) && !$this->canPerformSinglePayment($gtw))) {
                    continue;
                }
                // ClientFence core patch: only the gateways the site offers for a new payment (ClientFence\Site::visible()).
                // Clients get only those they can pay with; staff see them all.
                if (!\ClientFence\Site::shows($this->di, 'gateway', (int) $gtw->id, $site)
                    || (!\ClientFence\Site::staffArea($this->di) && !SavedCards::payable($this->di, $gtw, $site))) {
                    continue;
                }
                if ($format == 'pairs') {
                    $result[$gtw->id] = $gtw->name;
                } else {
                    $gateway = $this->toApiArray($gtw);
                    $adapter = $this->getPaymentAdapter($gtw);
                    $config = $adapter->getConfig();

                    if (!empty($config['logo'])) {
                        $gateway['logo'] = $config['logo'];
                        $gateway['logo']['logo'] = $this->resolveGatewayLogo($config['logo']);
                    } else {
                        // Templates read gtw.logo.logo/height/width unconditionally,
                        // so always provide the key even when the adapter ships no logo.
                        $gateway['logo'] = [
                            'logo' => $this->resolveGatewayLogo([]),
                            'height' => '50px',
                            'width' => '50px',
                        ];
                    }

                    $result[] = $gateway;
                }
            } catch (\ClientFence\Exception $e) {
                $this->di['logger']->warning(sprintf('Payment gateway %s is unavailable: %s', $gtw->name, $e->getMessage()));
            }
        }

        return $result;
    }

    public static function categoryGateways(\Pimple\Container $di, array $productIds): ?array
    {
        if ($productIds === []) {
            return null;
        }
        $lists = $di['dbal']->fetchFirstColumn(
            'SELECT DISTINCT c.gateways FROM product p JOIN product_category c ON c.id = p.product_category_id WHERE p.id IN (?) AND c.gateways IS NOT NULL',
            [array_values(array_unique($productIds))], [\Doctrine\DBAL\ArrayParameterType::INTEGER],
        );
        $allowed = null;
        foreach ($lists as $list) {
            $ids = array_map(intval(...), json_decode($list, true, flags: JSON_THROW_ON_ERROR));
            if ($ids !== []) {
                $allowed = $allowed === null ? $ids : array_values(array_intersect($allowed, $ids));
            }
        }

        return $allowed;
    }

    public static function invoiceCategoryGateways(\Pimple\Container $di, \Model_Invoice $invoice): ?array
    {
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            return null;
        }
        $invoiceIds = [(int) $invoice->id, ...array_keys(MassPay::lines($di, (int) $invoice->id))];
        $db = $di['dbal'];
        $items = $db->fetchAllAssociative(
            "SELECT DISTINCT rel_id, type, task FROM invoice_item WHERE invoice_id IN (?) AND (type = ? OR unit = 'usage' OR (type = ? AND task = ?)) AND rel_id IS NOT NULL",
            [$invoiceIds, \Model_InvoiceItem::TYPE_ORDER, \Model_InvoiceItem::TYPE_HOOK_CALL, \ClientFence\Mod\Order\Upgrades::EVENT],
            [\Doctrine\DBAL\ArrayParameterType::INTEGER],
        );
        $orderIds = $upgradeIds = [];
        foreach ($items as $item) {
            if ($item['type'] === \Model_InvoiceItem::TYPE_HOOK_CALL && $item['task'] === \ClientFence\Mod\Order\Upgrades::EVENT) {
                // ClientFence core patch: the upgrade's hook line links it before the upgrade record receives its invoice ID.
                $upgradeIds[] = (int) json_decode($item['rel_id'], true)['upgrade_id'];
            } else {
                $orderIds[] = (int) $item['rel_id'];
            }
        }
        if ($upgradeIds !== []) {
            $orderIds = array_merge($orderIds, $db->fetchFirstColumn(
                'SELECT order_id FROM ' . \ClientFence\Mod\Order\Upgrades::TABLE . ' WHERE id IN (?)',
                [$upgradeIds], [\Doctrine\DBAL\ArrayParameterType::INTEGER],
            ));
        }

        return self::orderCategoryGateways($di, $orderIds);
    }

    public static function orderCategoryGateways(\Pimple\Container $di, array $orderIds): ?array
    {
        if ($orderIds === []) {
            return null;
        }
        $db = $di['dbal'];
        $orders = $db->fetchAllAssociative(
            'SELECT o.product_id, o.config, o.group_id, o.client_id, p.is_addon FROM client_order o JOIN product p ON p.id = o.product_id WHERE o.id IN (?)',
            [$orderIds], [\Doctrine\DBAL\ArrayParameterType::INTEGER],
        );
        $products = [];
        foreach ($orders as $order) {
            $productId = $order['product_id'];
            if ($order['is_addon']) {
                $parent = (int) (json_decode((string) $order['config'], true)['addon_for'] ?? 0);
                if ($parent > 0) {
                    $productId = $db->fetchOne('SELECT product_id FROM client_order WHERE id = ?', [$parent]) ?: $productId;
                } elseif ($order['group_id']) {
                    $productId = $db->fetchOne('SELECT product_id FROM client_order WHERE group_id = ? AND client_id = ? AND group_master = 1 ORDER BY id LIMIT 1', [$order['group_id'], $order['client_id']]) ?: $productId;
                }
            }
            $products[] = (int) $productId;
        }

        return self::categoryGateways($di, $products);
    }

    public static function assertInvoiceGateway(\Pimple\Container $di, \Model_Invoice $invoice, int $gatewayId): void
    {
        $allowed = self::invoiceCategoryGateways($di, $invoice);
        if ($allowed !== null && !in_array($gatewayId, $allowed, true)) {
            throw new InformationException(__trans('Payment method not found'), null, 813);
        }
    }

    /**
     * ClientFence core patch (CF-464): the URL of a gateway's icon: the one staff uploaded (iconFile()), else its built-in one
     * (DEFAULT_ICONS, by adapter code), else the module's own icon, else null (the themes show its letter mark).
     */
    public static function icon(\Pimple\Container $di, \Model_PayGateway $gateway): ?string
    {
        $base = \ClientFence\Site::current($di)->url;
        $custom = self::iconFile((int) $gateway->id);
        if ($custom !== null) {
            // A new upload keeps the same name: its time makes browsers and proxies fetch it again.
            return $base . $custom . '?v=' . (int) filemtime(Path::join(PATH_ROOT, $custom));
        }
        $code = (string) $gateway->gateway;
        $default = self::DEFAULT_ICONS[$code] ?? null;
        // ClientFence core patch: the icon shipped by the gateway module.
        if ($default === null && ($file = $di['mod_service']('extension')->getModuleAdapterFiles('Payment/Adapter')[$code] ?? null)) {
            $module = basename(dirname($file, 3));
            foreach (['svg', 'png'] as $extension) {
                $asset = $code . '.' . $extension;
                if ((new Filesystem())->exists(Path::join(PATH_MODS, $module, 'assets', $asset))) {
                    return $base . 'modules/' . $module . '/assets/' . $asset;
                }
            }
        }

        return $default !== null && (new Filesystem())->exists(Path::join(PATH_ROOT, 'public', 'gateways', $default)) ? $base . 'public/gateways/' . $default : null;
    }

    /** ClientFence core patch (CF-464): the icon staff uploaded for gateway $id (Branding::DIR/gateway-<id>.svg or .png), or null. */
    public static function iconFile(int $id): ?string
    {
        foreach (['svg', 'png'] as $extension) {
            $path = Branding::DIR . '/gateway-' . $id . '.' . $extension;
            if ($id > 0 && (new Filesystem())->exists(Path::join(PATH_ROOT, $path))) {
                return $path;
            }
        }

        return null;
    }

    /**
     * ClientFence core patch (CF-464): saves an uploaded icon for the gateway (PNG, JPEG, GIF or WebP up to 512 × 512, or SVG
     * cleaned as the company logo is: Branding::store()) and returns its URL. A refused file keeps the icon there was.
     */
    public function saveIcon(\Model_PayGateway $gateway, ?UploadedFile $file): ?string
    {
        $id = (int) $gateway->id;
        $path = Branding::store($file, 'gateway-' . $id, true, 512, 512);
        // An SVG replaces a PNG and the other way round.
        (new Filesystem())->remove(Path::join(PATH_ROOT, Branding::DIR, 'gateway-' . $id . (str_ends_with($path, '.svg') ? '.png' : '.svg')));
        $this->di['logger']->info('Updated the icon of payment gateway %s', $id);
        clearstatcache();

        return self::icon($this->di, $gateway);
    }

    /** ClientFence core patch (CF-464): removes the uploaded icon of gateway $id, so its built-in one (or letter mark) shows. */
    public static function removeIcon(int $id): void
    {
        if ($id > 0) {
            (new Filesystem())->remove([Path::join(PATH_ROOT, Branding::DIR, 'gateway-' . $id . '.svg'), Path::join(PATH_ROOT, Branding::DIR, 'gateway-' . $id . '.png')]);
        }
    }

    public function resolveGatewayLogo(array $logoConfig): string
    {
        $filename = $logoConfig['logo'] ?? 'default.png';

        $libraryPath = Path::join(PATH_LIBRARY, 'Payment', 'Adapter', $filename);
        $publicPath = Path::join(PATH_ROOT, 'public', 'gateways', $filename);

        if ($this->filesystem->exists($libraryPath)) {
            return $this->di['tools']->url("/library/Payment/Adapter/{$filename}");
        }

        if ($this->filesystem->exists($publicPath)) {
            return $this->di['tools']->url("/public/gateways/{$filename}");
        }

        return $this->di['tools']->url('/public/gateways/default.png');
    }

    public function canPerformRecurrentPayment(\Model_PayGateway $model): bool
    {
        return (bool) $model->allow_recurrent;
    }

    public function canPerformSinglePayment(\Model_PayGateway $model): bool
    {
        return (bool) $model->allow_single;
    }

    public function getPaymentAdapter(\Model_PayGateway $pg, ?\Model_Invoice $model = null, $optional = []): object
    {
        // ClientFence core patch: the adapter gets its secrets decrypted.
        $config = SecretConfig::decryptMarkedValues(json_decode($pg->config ?? '', true) ?? [], $this->di['crypt']);
        $defaults = [];
        $defaults['auto_redirect'] = false;
        $defaults['gateway_id'] = (int) $pg->id;
        $defaults['test_mode'] = $pg->test_mode;
        $defaults['return_url'] = $this->getReturnUrl($pg, $model);
        $defaults['cancel_url'] = $this->getCancelUrl($pg, $model);
        $defaults['notify_url'] = $this->getCallbackUrl($pg, $model);
        $defaults['redirect_url'] = $this->getCallbackRedirect($pg, $model);
        $defaults['continue_shopping_url'] = $this->di['tools']->url('/order');
        $defaults['single_page'] = true;
        if ($model instanceof \Model_Invoice) {
            $defaults['thankyou_url'] = $this->getPaymentReturnUrl($model, 'thankyou');
            $defaults['invoice_url'] = $this->di['tools']->url("/invoice/{$model->hash}");
        }

        if (isset($optional['auto_redirect'])) {
            $defaults['auto_redirect'] = $optional['auto_redirect'];
        }
        $defaults['logo'] = null;

        $config = array_merge($config, $defaults);

        $class = $this->getAdapterClassName($pg);

        if (!class_exists($class)) {
            throw new \ClientFence\Exception('Payment gateway :adapter was not found.', [':adapter' => $class]);
        }

        $adapter = new $class($config);

        if (method_exists($adapter, 'setDi')) {
            $adapter->setDi($this->di);
        }

        return $adapter;
    }

    private function _getAllowTuple(\Model_PayGateway $model): array
    {
        $adapter_config = $this->getAdapterConfig($model);
        $single = $adapter_config['supports_one_time_payments'] ?? false;
        $recurrent = $adapter_config['supports_subscriptions'] ?? false;

        return [
            $single,
            $recurrent,
        ];
    }

    public function getAdapterConfig(\Model_PayGateway $pg): array
    {
        $class = $this->getAdapterClassName($pg);

        if (!class_exists($class)) {
            throw new \ClientFence\Exception('Payment gateway :adapter was not found', [':adapter' => $pg->gateway]);
        }

        if (!method_exists($class, 'getConfig')) {
            error_log("Payment $class gateway does not have getConfig method");

            return [];
        }

        // @phpstan-ignore argument.type
        return call_user_func([$class, 'getConfig']);
    }

    public function getAdapterClassName(\Model_PayGateway $pg): string
    {
        $class = "Payment_Adapter_{$pg->gateway}";

        if (!class_exists($class)) {
            $nestedFile = Path::join(PATH_LIBRARY, 'Payment', 'Adapter', $pg->gateway, "{$pg->gateway}.php");
            $flatFile = Path::join(PATH_LIBRARY, 'Payment', 'Adapter', "{$pg->gateway}.php");

            if ($this->filesystem->exists($nestedFile)) {
                require_once $nestedFile;
            } elseif ($this->filesystem->exists($flatFile)) {
                require_once $flatFile;
            } elseif ($moduleFile = $this->di['mod_service']('extension')->getModuleAdapterFiles('Payment/Adapter')[$pg->gateway] ?? null) {
                // ClientFence core patch: a gateway shipped by an active module.
                require_once $moduleFile;
            }
        }

        return $class;
    }

    /** ClientFence core patch: whether a gateway takes payments in $currency, as the client's payment methods list it (Receipts::paymentMethods()). */
    public function acceptsCurrency(\Model_PayGateway $model, string $currency): bool
    {
        return in_array($currency, $this->getAcceptedCurrencies($model), true);
    }

    /**
     * ClientFence core patch: gateway $id when it is enabled and takes $currency (not checked when empty) and one-time payments,
     * else null: a service's payment method (Order\Service::updateOrder(), Invoice\Service::renewalGatewayId()).
     */
    public function enabledFor(int $id, string $currency): ?int
    {
        $gateway = $this->di['db']->load('PayGateway', $id);

        return $gateway instanceof \Model_PayGateway && $gateway->id && $gateway->enabled && ($currency === '' || $this->acceptsCurrency($gateway, $currency))
            && $this->canPerformSinglePayment($gateway) ? (int) $gateway->id : null;
    }

    public function getAcceptedCurrencies(\Model_PayGateway $model): array
    {
        if ($model->accepted_currencies === null || empty($model->accepted_currencies)) {
            $currencyService = $this->di['mod_service']('currency');
            /** @var \ClientFence\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
            $currencyRepository = $currencyService->getCurrencyRepository();

            return array_keys($currencyRepository->getPairs());
        }

        return json_decode($model->accepted_currencies ?? '', true);
    }

    public function getFormElements(\Model_PayGateway $model): array
    {
        $config = $this->getAdapterConfig($model);
        if (isset($config['form']) && is_array($config['form'])) {
            return $config['form'];
        }

        return [];
    }

    public function getDescription(\Model_PayGateway $model): ?string
    {
        $config = $this->getAdapterConfig($model);

        return $config['description'] ?? null;
    }

    /**
     * @param \Model_Invoice $model
     */
    public function getCallbackUrl(\Model_PayGateway $pg, $model = null): string
    {
        $p = [
            'gateway_id' => $pg->id,
        ];
        if ($model instanceof \Model_Invoice) {
            $p['invoice_id'] = $model->id;
        }

        // ClientFence core patch: adapters can opt in to a path-based notice URL.
        $noticePath = $pg->gateway ? $this->getAdapterClassName($pg) . '::NOTICE_PATH' : '';
        if ($noticePath !== '' && defined($noticePath) && constant($noticePath) === true) {
            unset($p['gateway_id']);
            $query = http_build_query($p);

            return SYSTEM_URL . 'ipn/' . $pg->id . ($query === '' ? '' : '?' . $query);
        }

        // ClientFence core patch: payment notices go to the portal URL, which keeps working while a site module is switched off; the payer's way back stays on the payer's site.
        return SYSTEM_URL . 'ipn.php?' . http_build_query($p);
    }

    /**
     * ClientFence core patch: where ipn.php sends the payer back: through a same-site hop to invoice `$invoiceId` on the
     * payer's site when `$hash` matches, else null (the notice's own answer is shown).
     */
    public function invoiceReturnUrl(?int $invoiceId, string $hash): ?string
    {
        $stored = $invoiceId === null ? false : $this->di['dbal']->fetchOne('SELECT hash FROM invoice WHERE id = ?', [$invoiceId]);
        if (!is_string($stored) || $stored === '' || !hash_equals($stored, $hash)) {
            return null;
        }

        return $this->di['url']->link('invoice/payment-return', ['status' => 'ok', 'hash' => $stored]);
    }

    /**
     * @param \Model_Invoice $model
     */
    private function getReturnUrl(\Model_PayGateway $pg, $model = null): string
    {
        return $this->getPaymentReturnUrl($model, 'ok');
    }

    /**
     * @param \Model_Invoice $model
     */
    private function getCancelUrl(\Model_PayGateway $pg, $model = null): string
    {
        return $this->getPaymentReturnUrl($model, 'cancel');
    }

    // ClientFence core patch (0.8.9 port): gateway URLs carry invoice destinations without session credentials.
    private function getPaymentReturnUrl($model, string $status): string
    {
        $params = ['status' => $status];
        if ($model instanceof \Model_Invoice) {
            $params['hash'] = $model->hash;
        }

        return $this->di['url']->link('/invoice/payment-return', $params);
    }

    /**
     * @param \Model_Invoice $model
     */
    private function getCallbackRedirect(\Model_PayGateway $pg, $model = null): string
    {
        $p = [
            'gateway_id' => $pg->id,
        ];

        if ($model instanceof \Model_Invoice) {
            $p['invoice_id'] = $model->id;
            $p['invoice_hash'] = $model->hash;
            $p['redirect'] = 1;
        }

        // ClientFence core patch: the payer comes back to the request's site (ClientFence\Site).
        return \ClientFence\Site::current($this->di)->url . 'ipn.php?' . http_build_query($p);
    }
}
