<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicehosting;

use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Exception;
use ClientFence\InformationException;
use ClientFence\InjectionAwareInterface;
use ClientFence\Tools;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

class Service implements InjectionAwareInterface
{
    private const string PASSWORD_PLACEHOLDER = '********';

    public const string CREDENTIAL_KEEP_SENTINEL = '__KEEP__';
    // Order meta: the panel login (email) a failed create of this service made.
    public const string META_PANEL_LOGIN = 'panel_login_created';

    protected ?\Pimple\Container $di = null;
    private Filesystem $filesystem;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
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

    public function getModulePermissions(): array
    {
        return [
            // ClientFence: the hosting panel settings (Clientfence\Service::SETTINGS).
            'manage_settings' => [],
            'manage_accounts' => [
                'type' => 'bool',
                'display_name' => __trans('Manage hosting accounts'),
                'description' => __trans('Allows the staff member to manage hosting accounts (change plan, password, domain, etc.).'),
            ],
            'view_servers' => [
                'type' => 'bool',
                'display_name' => __trans('View hosting servers'),
                'description' => __trans('Allows the staff member to view hosting server details.'),
            ],
            'manage_servers' => [
                'type' => 'bool',
                'display_name' => __trans('Manage hosting servers'),
                'description' => __trans('Allows the staff member to create, update, and delete hosting servers.'),
            ],
            'manage_plans' => [
                'type' => 'bool',
                'display_name' => __trans('Manage hosting plans'),
                'description' => __trans('Allows the staff member to create, update, and delete hosting plans.'),
            ],
        ];
    }

    private function logInfo(string $message): void
    {
        if ($this->di !== null && isset($this->di['logger'])) {
            $this->di['logger']->info($message);
        }
    }

    public function getCartProductTitle(Product $product, array $data): ?string
    {
        // ClientFence core patch (CF-440): a quote before its domain is chosen has none to name (and no failure to log).
        if (!empty($data[\ClientFence\Mod\Cart\Service::CART_QUOTE_KEY]) && !isset($data['domain'])) {
            return \ClientFence\Mod\Product\Translations::title($this->di, $product);
        }
        try {
            $data = array_merge(json_decode($product->getConfig() ?? '', true) ?? [], $data);
            [$sld, $tld] = $this->_getDomainTuple($data);

            // ClientFence core patch: the plan's name in the page language (Product/Translations.php).
            return __trans(':hosting for :domain', [':hosting' => \ClientFence\Mod\Product\Translations::title($this->di, $product), ':domain' => $sld . $tld]);
        } catch (\Exception $e) {
            // should never occur, but in case
            $this->logInfo($e->getMessage());
        }

        return \ClientFence\Mod\Product\Translations::title($this->di, $product);
    }

    /**
     * Validates order data for hosting products. When the product context is
     * provided (client-facing ordering paths), admin-controlled values are
     * additionally cross-checked against the product configuration.
     * Admin-created orders omit the context so staff can override them.
     *
     * @param int|null $clientId ClientFence core patch: the client the order is for, else the signed-in one (Panels::sameKindSql())
     */
    public function validateOrderData(array &$data, ?Product $product = null, ?int $clientId = null): void
    {
        if (!isset($data['server_id'])) {
            throw new InformationException('Hosting product is not configured completely. Configure server for hosting product.', null, 701);
        }
        if (!isset($data['hosting_plan_id'])) {
            throw new InformationException('Hosting product is not configured completely. Configure hosting plan for hosting product.', null, 702);
        }
        // ClientFence core patch (CF-440): a plan only priced before its domain is chosen (Cart\Service::addItem() `_quote`,
        // never checked out) has no domain to check yet.
        if (empty($data[\ClientFence\Mod\Cart\Service::CART_QUOTE_KEY]) || isset($data['domain'])) {
            if (!isset($data['sld']) || empty($data['sld'])) {
                throw new InformationException('Domain name is invalid.', null, 703);
            }
            if (!isset($data['tld']) || empty($data['tld'])) {
                throw new InformationException('Domain extension is invalid.', null, 704);
            }

            // ClientFence core patch: every domain, not only free subdomains. A second order for a hosted domain was
            // activated on the same website, and cancelling either order deleted the website of the other.
            $this->assertSubdomainAvailable($data['sld'], $data['tld'], (int) $data['server_id'], ($data['domain']['action'] ?? null) === 'subdomain', $clientId ?? (int) $this->di['session']->get('client_id'));
        }

        if ($product instanceof Product) {
            $this->assertAdminControlledValuesMatch($data, $product);
        }
    }

    // ClientFence core patch: a disabled server takes no new accounts. The maximum applies only to server groups (ServerGroups::pick()).
    private function assertServerTakesAccounts(\Model_ServiceHostingServer $server): void
    {
        if ((string) $server->active === '0') {
            throw new InformationException('This hosting plan cannot be ordered right now. Please contact us.');
        }
    }

    public static function countServerAccounts(\Pimple\Container $di, int $serverId): int
    {
        return (int) $di['dbal']->fetchOne("SELECT COUNT(*) FROM service_hosting sh JOIN client_order co ON co.service_type = 'hosting' AND co.service_id = sh.id WHERE sh.service_hosting_server_id = ? AND co.status <> 'canceled'", [$serverId]);
    }

    /**
     * Defense-in-depth check for client-facing ordering paths: the merged
     * order config must not carry admin-controlled values (server_id, server_group_id,
     * hosting_plan_id, reseller) that differ from the product configuration.
     * This catches regressions in the client-settable-keys filter or future
     * code paths that merge untrusted input into order config.
     */
    private function assertAdminControlledValuesMatch(array $data, Product $product): void
    {
        $productConfig = json_decode((string) $product->getConfig(), true) ?? [];

        foreach (['server_id', 'server_group_id', 'hosting_plan_id'] as $key) {
            if ((int) ($data[$key] ?? 0) !== (int) ($productConfig[$key] ?? 0)) {
                throw new InformationException('The requested configuration does not match the selected product.', null, 705);
            }
        }

        if (Tools::normalizeBoolean($data['reseller'] ?? false) !== Tools::normalizeBoolean($productConfig['reseller'] ?? false)) {
            throw new InformationException('The requested configuration does not match the selected product.', null, 705);
        }
    }

    private function assertSubdomainAvailable(string $sld, string $tld, int $serverId, bool $subdomain, int $clientId): void
    {
        [$sld, $tld] = [self::asciiDomain($sld), '.' . self::asciiDomain($tld)];
        $sameKind = Panel\Panels::sameKindSql($this->di, $serverId, $clientId);
        $query = 'SELECT COUNT(*)
            FROM service_hosting sh
            INNER JOIN client_order co ON co.service_id = sh.id AND co.service_type = :service_type
            WHERE LOWER(CONCAT(sh.sld, sh.tld)) = LOWER(:domain)
                AND co.status != :canceled_status'
            // ClientFence core patch: a client may have one website order and one on a mail server for a domain (Panels::sameKindSql()).
            . $sameKind;

        // ClientFence core patch: the whole name, as one domain can be split two ways (shop.example + .com, shop + .example.com).
        $count = (int) $this->di['db']->getCell($query, [
            ':service_type' => \ClientFence\Mod\Product\Service::HOSTING,
            ':domain' => $sld . $tld,
            ':canceled_status' => \Model_ClientOrder::STATUS_CANCELED,
        ]);

        if ($count > 0 && $subdomain) {
            throw new InformationException('This free subdomain is already in use.');
        }
        // ClientFence core patch: the client of the other order may add this one. Said whatever that order is, so a visitor learns no more.
        if ($count > 0 && $clientId === 0 && $sameKind !== '') {
            throw new InformationException('This domain is already hosted with us. If it is yours, sign in first, then order.');
        }
        if ($count > 0) {
            throw new InformationException('This domain is already hosted with us. Manage it from its service, or contact us.');
        }
    }

    /**
     * @throws InformationException
     *
     * @todo
     */
    public function action_create(\Model_ClientOrder $order, bool $newAccount = false): \Model_ServiceHosting
    {
        $orderService = $this->di['mod_service']('order');
        $c = $orderService->getConfig($order);
        $this->validateOrderData($c, clientId: (int) $order->client_id);

        // ClientFence core patch: an account that is already set up (import) is not a new account on the server; an
        // explicit request to create one still needs an available slot.
        $createsAccount = $newAccount || empty($c['import']);
        // An order can outlive its server group.
        $group = $createsAccount && !empty($c['server_group_id'])
            ? $this->di['dbal']->fetchAssociative('SELECT fill_type, servers FROM service_hosting_server_group WHERE id = ?', [(int) $c['server_group_id']])
            : false;
        if ($group !== false) {
            $group['servers'] = json_decode($group['servers'], true);
            $planId = (int) $c['hosting_plan_id'];
            $server = ServerGroups::pick($this->di, $group, $planId);
        } else {
            $server = $this->di['db']->getExistingModelById('ServiceHostingServer', $c['server_id'], 'Server from order configuration was not found');
            if ($createsAccount) {
                $this->assertServerTakesAccounts($server);
            }
            $plan = $this->di['db']->getExistingModelById('ServiceHostingHp', $c['hosting_plan_id'], 'Hosting plan from order configuration was not found');
            if (!self::planFitsServer($plan->config, (int) $server->id)) {
                throw new InformationException('This hosting plan belongs to another server.');
            }
            $planId = $plan->id;
        }

        $model = $this->di['db']->dispense('ServiceHosting');
        $model->client_id = $order->client_id;
        $model->service_hosting_server_id = $server->id;
        $model->service_hosting_hp_id = $planId;
        $model->sld = $c['sld'];
        $model->tld = $c['tld'];
        $model->ip = $server->ip;
        $model->reseller = Tools::normalizeBoolean($c['reseller'] ?? false);
        $model->created_at = date('Y-m-d H:i:s');
        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);

        return $model;
    }

    /**
     * @throws Exception
     */
    public function action_activate(\Model_ClientOrder $order): array
    {
        // Retrieve the service associated with the order
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);

        // If the service is not found, throw an exception
        if (!$model instanceof \RedBeanPHP\SimpleModel) {
            throw new Exception('Order :id has no active service', [':id' => $order->id]);
        }

        // Retrieve the order's configuration
        $config = $orderService->getConfig($order);

        // Retrieve the server manager for the order
        $serverManager = $this->_getServerManagerForOrder($model);

        // A username is only ever persisted below once the account has
        // actually been created on the server. If one is already present,
        // a previous activation attempt already provisioned this account -
        // most likely the order's status update afterwards failed to save,
        // and this call is a retry. Re-running createAccount() in that case
        // would only fail with a "domain/account already exists" server
        // error, so treat the account as already provisioned instead.
        $alreadyProvisioned = !empty($model->username);

        // Generate a password for the service
        $pass = $this->di['tools']->generatePassword($serverManager->getPasswordLength(), true);

        // If a password is already specified in the order's configuration, use that instead
        if (isset($config['password']) && !empty($config['password'])) {
            $pass = $config['password'];
        }

        // Generate a username for the service
        if (!empty($config['import']) && $serverManager instanceof \Server_Manager_OpenPanel) {
            [, $account] = $this->_getAM($model, null, false);
            $account->setUsername($model->username ?: ($config['username'] ?? null));
            $username = $serverManager->linkAccount($account)['username'];
            self::assertUsernameAvailable($this->di['dbal'], (int) $model->service_hosting_server_id, $username, (int) $model->id);
        } elseif ($alreadyProvisioned) {
            $username = $model->username;
        } elseif (isset($config['username']) && (string) $config['username'] !== '') {
            $username = $config['username'];
        } else {
            if (!empty($config['import']) && !method_exists($serverManager, 'linkAccount')) {
                throw new InformationException('Enter the username of this hosting account first (Server and Username on its hosting tab).');
            }
            $username = $serverManager->generateUsername($model->sld . $model->tld);
        }

        // Update the service's username and password
        $model->username = $username;
        $model->pass = $pass;

        // If the order's configuration does not specify that the service should be imported, create an account for the service on the server
        if (!$alreadyProvisioned && (!isset($config['import']) || !$config['import'])) {
            // ClientFence core patch: a listener may refuse (throw) a new account before the server is asked; the set-up then fails with its reason.
            $this->di['events_manager']->fire(['event' => 'onBeforeServicehostingAccountCreate', 'params' => ['order_id' => (int) $order->id, 'service_id' => (int) $model->id]]);
            [$adapter, $account] = $this->_getAM($model, null, false);
            // ClientFence core patch: a panel that keeps a client's services under one customer (ONE_CUSTOMER_PER_CLIENT) gets the customer of the client's earlier account on this server.
            if ($account->getPanelOrgId() === null && defined($adapter::class . '::ONE_CUSTOMER_PER_CLIENT')) {
                $customer = $this->di['dbal']->fetchOne('SELECT panel_org_id FROM service_hosting WHERE client_id = ? AND service_hosting_server_id = ? AND panel_org_id IS NOT NULL ORDER BY id DESC LIMIT 1', [$model->client_id, $model->service_hosting_server_id]);
                $account->setPanelOrgId($customer ?: null);
            }

            try {
                $this->provisionAccount($order, $model, $adapter, $account);
            } catch (\Throwable $e) {
                // ClientFence core patch: a failed create cannot remove the panel login it made. Record it on the
                // order, so a retry trusts that login (see _getAM()) instead of asking for a confirmed email.
                if ($adapter instanceof \Server_Manager_Enhance && ($login = $adapter->createdLogin()) !== null) {
                    $this->di['dbal']->insert('client_order_meta', ['client_order_id' => $order->id, 'name' => self::META_PANEL_LOGIN, 'value' => mb_strtolower($login), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
                }

                throw $e;
            }
            // ClientFence core patch: persist the created subscription so domain changes cannot redirect account actions.
            $model->panel_org_id = $account->getPanelOrgId();
            $model->panel_subscription_id = $account->getPanelSubscriptionId();

            // ClientFence core patch: Enhance logins are email addresses, so the generated username
            // (e.g. "clientfence1") was shown to the client but signs in nowhere. Store the login the
            // account was created with, as a sync would.
            // ClientFence core patch: the Enhance server manager is ClientFence's (Server_Manager_Enhance).
            if ($adapter instanceof \Server_Manager_Enhance) {
                try {
                    $username = (string) $adapter->synchronizeAccount($account)->getUsername() ?: $username;
                    $model->username = $username;
                } catch (\Throwable $e) {
                    $this->di['logger']->warning('Hosting account #%s was created, but its login could not be read: %s', $model->id, $e->getMessage());
                }
            }
        }

        // Update the service's password to a placeholder value for security reasons
        $model->pass = self::PASSWORD_PLACEHOLDER;

        // Save the service
        $this->di['db']->store($model);

        // Return the username for post-activation flows without exposing the password.
        return [
            'username' => $model->username,
        ];
    }

    private function provisionAccount(\Model_ClientOrder $order, \RedBeanPHP\SimpleModel $model, \Server_Manager $adapter, \Server_Account $account): void
    {
        if (!$adapter instanceof \Server_Manager_OpenPanel) {
            $adapter->createAccount($account);
            // The login the panel gave, when it is not the username asked for (an email address).
            $model->username = $account->getUsername() ?: $model->username;

            return;
        }

        // A saved service username means activation finished. Keep the unfinished login on the order instead.
        $db = $this->di['dbal'];
        $key = ['client_order_id' => $order->id, 'name' => 'openpanel_domain_' . $model->service_hosting_server_id];
        $login = $db->fetchOne('SELECT value FROM client_order_meta WHERE client_order_id = ? AND name = ?', array_values($key));
        if ($login !== false) {
            $adapter->resumeDomain($account->setUsername($login));
            $model->username = $account->getUsername();
            $db->delete('client_order_meta', $key);

            return;
        }

        try {
            $adapter->createAccount($account);
            $model->username = $account->getUsername();
        } catch (\Server_Exception $e) {
            if (($login = $adapter->createdLogin()) !== null) {
                $db->insert('client_order_meta', $key + ['value' => $login, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
            }

            throw $e;
        }
    }

    /**
     * @throws Exception
     *
     * @todo
     */
    public function action_renew(\Model_ClientOrder $order): bool
    {
        // move expiration period to future
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \RedBeanPHP\SimpleModel) {
            throw new Exception('Order :id has no active service', [':id' => $order->id]);
        }
        // ClientFence core patch: no username means the account was never created on the server (see
        // action_activate). Renewing it marked the order active with nothing provisioned: the cron
        // retried the paid renewal line of a new order whose activation had failed.
        if (empty($model->username)) {
            throw new Exception('Order :id has no hosting account on the server yet. Activate the order first.', [':id' => $order->id]);
        }
        // ClientFence core patch: termination removed the account from the server, but the renewal
        // invoice stays payable; paying it (or the cron paying it from credit) marked the canceled
        // order active with nothing on the server. The paid line fails instead, for staff to handle.
        // canceled_at, not only the status: the failure sets the status to failed_renew, and the
        // retry would pass. Uncancel (which recreates the account) clears canceled_at.
        if ($order->status === \Model_ClientOrder::STATUS_CANCELED || !empty($order->canceled_at)) {
            throw new Exception('Order :id was canceled and its hosting account removed from the server. Restore the account, or refund the payment.', [':id' => $order->id]);
        }

        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);

        return true;
    }

    /**
     * @throws Exception
     */
    public function action_suspend(\Model_ClientOrder $order): bool
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \RedBeanPHP\SimpleModel) {
            throw new Exception('Order :id has no active service', [':id' => $order->id]);
        }
        [$adapter, $account] = $this->_getAM($model);
        $adapter->suspendAccount($account);

        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);

        return true;
    }

    /**
     * @throws Exception
     */
    public function action_unsuspend(\Model_ClientOrder $order): bool
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \RedBeanPHP\SimpleModel) {
            throw new Exception('Order :id has no active service', [':id' => $order->id]);
        }
        [$adapter, $account] = $this->_getAM($model);
        $adapter->unsuspendAccount($account);

        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);

        return true;
    }

    /**
     * @throws Exception
     */
    public function action_cancel(\Model_ClientOrder $order): bool
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \RedBeanPHP\SimpleModel) {
            throw new Exception('Order :id has no active service', [':id' => $order->id]);
        }
        // ClientFence core patch: an order whose activation never created the account (still pending or
        // failed setup, no username: see action_activate) has nothing on the server to cancel. Asking
        // the server failed ("No website ... was found"), so such an order could not be deleted.
        $neverCreated = empty($model->username)
            && in_array($order->status, [\Model_ClientOrder::STATUS_PENDING_SETUP, \Model_ClientOrder::STATUS_FAILED_SETUP], true);
        if (!$neverCreated) {
            [$adapter, $account] = $this->_getAM($model, null, false);
            $adapter->cancelAccount($account);
            // ClientFence core patch: keep a panel account id the cancel looked up, so Uncancel restores that account.
            if (empty($model->panel_org_id) && $account->getPanelOrgId() !== null) {
                $model->panel_org_id = $account->getPanelOrgId();
            }
        }

        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);

        return true;
    }

    /**
     * @throws Exception
     */
    public function action_uncancel(\Model_ClientOrder $order): bool
    {
        $orderService = $this->di['mod_service']('order');
        $c = $orderService->getConfig($order);
        $this->validateOrderData($c, clientId: (int) $order->client_id);
        $model = $orderService->getOrderService($order);
        $server = $this->di['db']->getExistingModelById('ServiceHostingServer', $model->service_hosting_server_id, 'Server not found');
        $this->assertServerTakesAccounts($server);

        // Retrieve the server manager for the order
        $serverManager = $this->_getServerManagerForOrder($model);

        // As we replace the password internally with asterisks, generate a new password
        $pass = $this->di['tools']->generatePassword($serverManager->getPasswordLength(), true);
        $model->pass = $pass;

        // Retrieve the adapter and account, then create the account on the server
        [$adapter, $account] = $this->_getAM($model, null, false);
        $this->provisionAccount($order, $model, $adapter, $account);
        $model->panel_org_id = $account->getPanelOrgId();
        $model->panel_subscription_id = $account->getPanelSubscriptionId();

        // Update the service's password to a placeholder value for security reasons
        $model->pass = self::PASSWORD_PLACEHOLDER;

        // Save the service
        $this->di['db']->store($model);

        return true;
    }

    public function action_delete(\Model_ClientOrder $order): void
    {
        $orderService = $this->di['mod_service']('order');
        $service = $orderService->getOrderService($order);
        if ($service instanceof \Model_ServiceHosting) {
            $login = $this->di['dbal']->fetchOne("SELECT value FROM client_order_meta WHERE client_order_id = ? AND name LIKE 'openpanel_domain_%'", [$order->id]);
            if ($login) {
                throw new InformationException('OpenPanel account :username was created without its domain. Retry activation before deleting this order.', [':username' => $login]);
            }

            if ($order->status != \Model_ClientOrder::STATUS_CANCELED) {
                $this->action_cancel($order);
            }
            $this->di['db']->trash($service);
        }
    }

    public function changeAccountPlan(\Model_ClientOrder $order, \Model_ServiceHosting $model, \Model_ServiceHostingHp $hp): bool
    {
        // ClientFence core patch: a suspended or expired account takes the new plan on the panel too (as WHMCS Change Package).
        $performOnService = !in_array($order->status, [\Model_ClientOrder::STATUS_PENDING_SETUP, \Model_ClientOrder::STATUS_FAILED_SETUP, \Model_ClientOrder::STATUS_CANCELED], true);

        $model->service_hosting_hp_id = $hp->id;
        if ($performOnService) {
            $package = $this->getServerPackage($hp);
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountPackage($account, $package);
        }

        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);
        $this->di['logger']->info('Changed hosting plan of account #%s', $model->id);

        return true;
    }

    public function changeAccountUsername(\Model_ClientOrder $order, \Model_ServiceHosting $model, $data): bool
    {
        if (!isset($data['username']) || empty($data['username'])) {
            throw new InformationException('Account username is missing or is invalid');
        }

        $u = strtolower((string) $data['username']);

        if ($this->_performOnService($order)) {
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountUsername($account, $u);
        }

        $model->username = $u;
        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);

        $this->di['logger']->info('Changed hosting account %s username', $model->id);

        return true;
    }

    public function changeAccountIp(\Model_ClientOrder $order, \Model_ServiceHosting $model, $data): bool
    {
        if (!isset($data['ip']) || empty($data['ip'])) {
            throw new InformationException('Account IP address is missing or is invalid');
        }

        $ip = $data['ip'];

        if ($this->_performOnService($order)) {
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountIp($account, $ip);
        }

        $model->ip = $ip;
        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);
        $this->di['logger']->info('Changed hosting account %s ip', $model->id);

        return true;
    }

    public function changeAccountDomain(\Model_ClientOrder $order, \Model_ServiceHosting $model, $data): bool
    {
        if (
            !isset($data['tld']) || empty($data['tld'])
            || !isset($data['sld']) || empty($data['sld'])
        ) {
            throw new InformationException('Domain SLD or TLD is missing');
        }

        $sld = $data['sld'];
        $tld = $data['tld'];

        if ($this->_performOnService($order)) {
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountDomain($account, $sld . $tld);
        }

        $model->sld = $sld;
        $model->tld = $tld;
        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);
        $this->di['logger']->info('Changed hosting account %s domain', $model->id);

        return true;
    }

    public function changeAccountPassword(\Model_ClientOrder $order, \Model_ServiceHosting $model, $data): bool
    {
        if (
            !isset($data['password']) || !isset($data['password_confirm'])
            || $data['password'] != $data['password_confirm']
        ) {
            throw new InformationException('Account password is missing or is invalid');
        }

        $newPassword = $data['password'];

        if ($this->_performOnService($order)) {
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountPassword($account, $newPassword);
        }

        $model->pass = self::PASSWORD_PLACEHOLDER;
        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);
        $this->di['logger']->info('Changed hosting account %s password', $model->id);

        return true;
    }

    /**
     * ClientFence core patch: staff link an account to its Enhance organization, subscription and panel login by
     * hand (GitHub #47), checked on the server first; every action then uses them instead of matching by email.
     */
    public function linkPanelAccount(\Model_ServiceHosting $model, array $data): bool
    {
        $orgId = trim((string) ($data['panel_org_id'] ?? ''));
        $subscription = trim((string) ($data['panel_subscription_id'] ?? ''));
        $login = strtolower(trim((string) ($data['username'] ?? '')));
        if ($login !== '' && filter_var($login, FILTER_VALIDATE_EMAIL) === false) {
            throw new InformationException('The control panel login must be an email address.');
        }
        // Both empty removes the link: actions find the account by email again.
        if ($orgId === '' && $subscription === '') {
            $this->di['logger']->info('Removed the panel link of hosting account #%s, login %s (was %s, %s, %s)', $model->id, $login ?: $model->username, $model->panel_org_id ?? '-', $model->panel_subscription_id ?? '-', $model->username ?? '-');
            $model->panel_org_id = null;
            $model->panel_subscription_id = null;
            if ($login !== '') {
                $model->username = $login;
            }
            $model->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($model);

            return true;
        }
        $subscriptionId = filter_var($subscription, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        // The organization ID goes into panel API paths.
        if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $orgId) !== 1 || $subscriptionId === false) {
            throw new InformationException('Enter both the organization ID and the subscription ID from the Enhance panel, or leave both empty to remove the link.');
        }
        // Cancelling one order removes its subscription: never two orders on the same one.
        if ((int) $this->di['db']->getCell(
            'SELECT COUNT(*) FROM service_hosting WHERE panel_org_id = :org AND panel_subscription_id = :subscription AND id != :id',
            [':org' => $orgId, ':subscription' => $subscriptionId, ':id' => $model->id],
        ) > 0) {
            throw new InformationException('Another hosting order is already linked to this subscription.');
        }

        [$adapter, $account] = $this->_getAM($model, null, false);
        if (!$adapter instanceof \Server_Manager_Enhance) {
            throw new InformationException('Only hosting accounts on an Enhance server can be linked by hand.');
        }
        $account->setPanelOrgId($orgId)->setPanelSubscriptionId($subscriptionId);
        $adapter->checkLink($account, $login);

        $this->di['logger']->info('Linked hosting account #%s to panel organization %s, subscription %s, login %s (was %s, %s, %s)', $model->id, $orgId, $subscriptionId, $login ?: $model->username, $model->panel_org_id ?? '-', $model->panel_subscription_id ?? '-', $model->username ?? '-');
        $model->panel_org_id = $orgId;
        $model->panel_subscription_id = $subscriptionId;
        if ($login !== '') {
            $model->username = $login;
        }
        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);

        return true;
    }

    public function sync(\Model_ClientOrder $order, \Model_ServiceHosting $model): bool
    {
        [$adapter, $account] = $this->_getAM($model);
        $updated = $adapter->synchronizeAccount($account);

        if ($account->getUsername() != $updated->getUsername()) {
            if ($adapter instanceof \Server_Manager_OpenPanel) {
                self::assertUsernameAvailable($this->di['dbal'], (int) $model->service_hosting_server_id, $updated->getUsername(), (int) $model->id);
            }
            $model->username = $updated->getUsername();
        }

        if ($account->getIp() != $updated->getIp()) {
            $model->ip = $updated->getIp();
        }

        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);
        $this->di['logger']->info('Synchronizing hosting account %s with server', $model->id);

        return true;
    }

    private function _getDomainOrderId(\Model_ServiceHosting $model)
    {
        $orderService = $this->di['mod_service']('order');
        $o = $orderService->getServiceOrder($model);
        if ($o instanceof \Model_ClientOrder) {
            $c = $orderService->getConfig($o);
            if (isset($c['domain']) && isset($c['domain']['action'])) {
                $action = $c['domain']['action'];
                if ($action == 'register' || $action == 'transfer') {
                    return $orderService->getRelatedOrderIdByType($o, 'domain');
                }
            }
        }

        return null;
    }

    private function _performOnService(\Model_ClientOrder $order): bool
    {
        // ClientFence core patch: suspended and expired accounts still exist on the panel, so changes go there too (as in WHMCS).
        $badStatus = [
            \Model_ClientOrder::STATUS_FAILED_SETUP,
            \Model_ClientOrder::STATUS_PENDING_SETUP,
            \Model_ClientOrder::STATUS_CANCELED,
        ];

        return !in_array($order->status, $badStatus, true);
    }

    /**
     * @throws Exception
     */
    private function _getServerManagerForOrder($model)
    {
        $server = $this->di['db']->getExistingModelById('ServiceHostingServer', $model->service_hosting_server_id, 'Server not found');

        return $this->getServerManager($server);
    }

    /**
     * ClientFence core patch: the configurable options an order chose (its `option_lines`), as option code => value code,
     * else the value's title. Options without a code are left out: a server manager reads only the codes it knows.
     *
     * @return array<string, string>
     */
    public static function chosenOptions(array $orderConfig): array
    {
        $options = [];
        foreach (is_array($orderConfig['option_lines'] ?? null) ? $orderConfig['option_lines'] : [] as $line) {
            $code = is_array($line) ? trim((string) ($line['code'] ?? '')) : '';
            if ($code !== '') {
                $options[$code] = trim((string) ($line['value_code'] ?? '')) ?: trim((string) ($line['value'] ?? ''));
            }
        }

        return $options;
    }

    public function _getAM(\RedBeanPHP\SimpleModel $model, ?\Model_ServiceHostingHp $hp = null, bool $link = true): array
    {
        if (!$hp instanceof \Model_ServiceHostingHp) {
            $hp = $this->di['db']->getExistingModelById('ServiceHostingHp', $model->service_hosting_hp_id, 'Hosting plan not found');
        }

        $server = $this->di['db']->getExistingModelById('ServiceHostingServer', $model->service_hosting_server_id, 'Server not found');
        // ClientFence core patch (CF-1006): an import holds account actions until the server is first enabled.
        if ((int) $server->held === 1) {
            throw new \Server_Exception('This hosting server was imported and has not been switched on yet, so nothing was sent to it.');
        }
        $client = $this->di['db']->getExistingModelById('Client', $model->client_id, 'Client not found');

        $hp_config = $hp->config;

        $server_client = new \Server_Client();
        $server_client
            ->setEmail($client->email)
            ->setFirstName($client->first_name)
            ->setLastName($client->last_name)
            ->setFullName($client->getFullName())
            ->setCompany($client->company)
            ->setStreet($client->address_1)
            ->setZip($client->postcode)
            ->setCity($client->city)
            ->setState($client->state)
            ->setCountry($client->country)
            ->setTelephone($client->phone)
            // ClientFence core patch: an unconfirmed email changed to another customer's old address took over
            // that customer's panel login. A username is stored only after a create succeeded (this service's own
            // counts: an uncancel creates it again), or a login this service's failed create made (META_PANEL_LOGIN).
            // Only Enhance logins count: other panels keep an email as the login without a check.
            ->setEmailTrusted((int) $client->email_approved === 1 || (int) $this->di['db']->getCell(
                'SELECT (SELECT COUNT(*) FROM service_hosting h JOIN service_hosting_server s ON s.id = h.service_hosting_server_id AND s.manager = \'Enhance\'
                        WHERE h.client_id = :client AND LOWER(h.username) = LOWER(:email))
                    + (SELECT COUNT(*) FROM client_order o JOIN client_order_meta m ON m.client_order_id = o.id
                        WHERE o.service_type = \'hosting\' AND o.service_id = :service AND m.name = :meta AND m.value = LOWER(:email))',
                [':client' => $model->client_id, ':email' => (string) $client->email, ':service' => $model->id, ':meta' => self::META_PANEL_LOGIN],
            ) > 0);

        $package = $this->getServerPackage($hp);
        $server_account = new \Server_Account();
        $server_account
            ->setClient($server_client)
            ->setPackage($package)
            ->setPanelOrgId($model->panel_org_id)
            ->setPanelSubscriptionId($model->panel_subscription_id === null ? null : (int) $model->panel_subscription_id)
            ->setUsername($model->username)
            ->setReseller(Tools::normalizeBoolean($model->reseller))
            ->setDomain($model->sld . $model->tld)
            ->setPassword($model->pass)
            ->setNs1($server->ns1)
            ->setNs2($server->ns2)
            ->setNs3($server->ns3)
            ->setNs4($server->ns4)
            ->setNs5($server->ns5)
            ->setIp($model->ip);

        $orderService = $this->di['mod_service']('order');
        $order = $orderService->getServiceOrder($model);
        if ($order instanceof \Model_ClientOrder) {
            $adapter = $this->getServerManagerWithLog($server, $order);
            // ClientFence core patch: the server manager reads the options chosen on the order (Enhance: the server group).
            $server_account->setOptions(self::chosenOptions($orderService->getConfig($order)));
        } else {
            $adapter = $this->getServerManager($server);
        }

        // ClientFence core patch: retain auto-link errors so status checks distinguish missing accounts from panel outages.
        $linkError = null;
        // ClientFence core patch: link older hosting services once so later actions keep their panel subscription.
        // Only an account that was created, and never while creating (a domain match may be another service's) or cancelling.
        if ($link && !empty($model->username) && $adapter instanceof \Server_Manager_Enhance && $model->panel_subscription_id === null) {
            try {
                $link = $adapter->linkAccount($server_account);
            } catch (\Server_Exception $e) {
                $this->di['logger']->warning('Hosting account #%s could not be linked to its panel subscription: %s', $model->id, $e->getMessage());
                $linkError = $e;
                $link = null;
            }
            if ($link !== null) {
                $model->panel_org_id = $link['org'];
                $model->panel_subscription_id = $link['subscription'];
                $server_account->setPanelOrgId($link['org'])->setPanelSubscriptionId($link['subscription']);
                $this->di['db']->store($model);
            }
        }

        return [$adapter, $server_account, $linkError];
    }

    /**
     * ClientFence core patch: the address a hosting account's website is served from: the panel's first IPv4 for it, as
     * the client Domains tab shows. Null when the account is on no panel that is on, or the panel cannot answer (logged).
     */
    public function websiteIp(int $serviceId): ?string
    {
        try {
            ['manager' => $manager, 'account' => $account] = Panel\Panels::forService($this->di, $serviceId, 'dns');
            foreach ($manager->clientfenceDomains($account)['web_ips'] as $ip) {
                if (!str_contains($ip, ':')) {
                    return $ip;
                }
            }
        } catch (InformationException) {
            // Not on a panel that is on: the server's own address is the right one.
        } catch (\Throwable $e) {
            $this->di['logger']->warning('ClientFence: the website address of hosting service #%s is unavailable: %s', $serviceId, $e->getMessage());
        }

        return null;
    }

    /**
     * ClientFence core patch: whether a hosting order offers the control panel sign-in (Panels::orderFeatures() `login`,
     * which an extension may take off), as the client area's Control panel button asks.
     */
    public function offersPanelLogin(int $orderId, int $serviceId): bool
    {
        return in_array('login', Panel\Panels::orderFeatures($this->di, $orderId, $this->panelOfService($serviceId)), true);
    }

    /**
     * ClientFence core patch: a hosting service's data (toApiArray()) for an email. A mail server's address is its
     * administrator's page, and the account may have no username there yet: the client signs in from the client area.
     */
    public function emailData(array $data, int $serviceId): array
    {
        if (Panel\Panels::mailServer($this->di, $this->panelOfService($serviceId))) {
            $data['username'] = $data['server']['cpanel_url'] = $data['server']['reseller_cpanel_url'] = null;
            $data['panel_login'] = false;
            // ClientFence core patch: nor its nameservers: a domain pointed at them would take its website to a mail server.
            $data['server']['ns1'] = $data['server']['ns2'] = $data['server']['ns3'] = $data['server']['ns4'] = $data['server']['ns5'] = null;
        }

        return $data;
    }

    private function panelOfService(int $serviceId): ?string
    {
        return Panel\Panels::panelNamed($this->di, (string) $this->di['em']->getConnection()->fetchOne('SELECT s.manager FROM service_hosting h JOIN service_hosting_server s ON s.id = h.service_hosting_server_id WHERE h.id = ?', [$serviceId]));
    }

    public function toApiArray(\Model_ServiceHosting $model, $deep = false, $identity = null): array
    {
        $serviceHostingServerModel = $this->di['db']->load('ServiceHostingServer', $model->service_hosting_server_id);
        $serviceHostingHpModel = $this->di['db']->load('ServiceHostingHp', $model->service_hosting_hp_id);
        $server = $this->toHostingServerApiArray($serviceHostingServerModel, $deep, $identity);
        $hp = $this->toHostingHpApiArray($serviceHostingHpModel, $deep, $identity);
        if ($serviceHostingServerModel->manager === 'OpenPanel') {
            $hp['bandwidth'] = '';
        }

        $result = [
            'ip' => $model->ip,
            'sld' => $model->sld,
            'tld' => $model->tld,
            'domain' => $model->sld . $model->tld,
            'username' => $model->username,
            'reseller' => $model->reseller,
            'server' => $server,
            'hosting_plan' => $hp,
            'domain_order_id' => $this->_getDomainOrderId($model),
        ];
        // ClientFence core patch: staff see the panel link of the account (GitHub #47).
        if ($identity instanceof \Model_Admin) {
            $result['panel_org_id'] = $model->panel_org_id;
            $result['panel_subscription_id'] = $model->panel_subscription_id;
            // ClientFence core patch: a mail server cannot change an account's domain, username or IP address, and only an
            // order with the control panel sign-in has a password there.
            $result['mail_server'] = Panel\Panels::mailServer($this->di, Panel\Panels::panelNamed($this->di, (string) $serviceHostingServerModel->manager));
            $result['has_password'] = !$result['mail_server'] || $this->offersPanelLogin((int) $this->di['mod_service']('order')->getServiceOrder($model)->id, (int) $model->id);
        }

        return $result;
    }

    public function toHostingServerApiArray(\Model_ServiceHostingServer $model, $deep = false, $identity = null): array
    {
        [$cpanel_url, $whm_url] = $this->getManagerUrls($model);
        $result = [
            'name' => $model->name,
            'hostname' => $model->hostname,
            'ip' => $model->ip,
            'ns1' => $model->ns1,
            'ns2' => $model->ns2,
            'ns3' => $model->ns3,
            'ns4' => $model->ns4,
            'ns5' => $model->ns5,
            'cpanel_url' => $cpanel_url,
            'reseller_cpanel_url' => $whm_url,
        ];

        if ($identity instanceof \Model_Admin) {
            $result['id'] = $model->id;
            $result['active'] = $model->active;
            $result['held'] = (bool) $model->held;
            $result['secure'] = $model->secure;
            $result['assigned_ips'] = json_decode($model->assigned_ips ?? '[]', true) ?? [];
            $result['status_url'] = $model->status_url;
            $result['max_accounts'] = $model->max_accounts;
            $result['manager'] = $model->manager;
            $result['config'] = json_decode($model->config ?? '', true) ?? [];
            $result['port'] = Tools::normalizePort($model->port);
            $result['passwordLength'] = $model->passwordLength;
            $result['created_at'] = $model->created_at;
            $result['updated_at'] = $model->updated_at;

            $secretFields = $this->getServerManagerSecretFields((string) $model->manager);
            foreach ($secretFields as $field) {
                $raw = $model->{$field} ?? null;
                $result[$field] = null;
                $result[$field . '_set'] = $raw !== null && $raw !== '';
            }
            $result['secret_fields'] = $secretFields;
            // ClientFence core patch (CF-970): a module's panel says in its form that Sync reads the account back.
            $result['can_sync'] = !empty($this->getServerManagerConfig((string) $model->manager)['sync']);
        }

        return $result;
    }

    public function toHostingAccountApiArray(\Model_ServiceHosting $model, $deep = false, $identity = null): array
    {
        $result = [
            'id' => $model->id,
            'sld' => $model->sld,
            'tld' => $model->tld,
            'client_id' => $model->client_id,
            'server_id' => $model->service_hosting_server_id,
            'plan_id' => $model->service_hosting_hp_id,
            'reseller' => $model->reseller,
        ];

        if ($identity instanceof \Model_Admin) {
            $result['ip'] = $model->ip;
            $result['username'] = $model->username;
            $result['created_at'] = $model->created_at;
            $result['updated_at'] = $model->updated_at;
        }

        return $result;
    }

    /**
     * Enrich a page of hosting-account search results with orders and clients in batches.
     */
    public function getAccountsBatchForApi(array $accounts, $identity = null): array
    {
        if (empty($accounts)) {
            return [];
        }

        $serviceIds = array_values(array_unique(array_map(
            intval(...),
            array_filter(array_column($accounts, 'id'), is_numeric(...)),
        )));

        $orderIdsByServiceId = [];
        if (!empty($serviceIds)) {
            $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
            $orderRows = $this->di['db']->getAll(
                "SELECT id, service_id FROM client_order WHERE service_type = ? AND service_id IN ($placeholders) ORDER BY id ASC",
                array_merge(['hosting'], $serviceIds),
            );
            foreach ($orderRows as $orderRow) {
                $serviceId = (int) $orderRow['service_id'];
                $orderIdsByServiceId[$serviceId] ??= (int) $orderRow['id'];
            }
        }

        $ordersById = [];
        if (!empty($orderIdsByServiceId)) {
            $orderService = $this->di['mod_service']('order');
            $orders = $orderService->getBatchForApi(array_values($orderIdsByServiceId), $identity);
            foreach ($orders as $order) {
                $ordersById[(int) $order['id']] = $order;
            }
        }

        $result = [];
        foreach ($accounts as $account) {
            $accountData = $this->hostingAccountSearchResultToApiArray($account, $identity);
            $orderId = $orderIdsByServiceId[(int) $account['id']] ?? null;
            if ($orderId === null || !isset($ordersById[$orderId])) {
                $accountData['order'] = null;
                $result[] = $accountData;

                continue;
            }

            $order = $ordersById[$orderId];
            $accountData['client'] = $order['client'];
            unset($order['client']);
            $accountData['order'] = $order;
            $result[] = $accountData;
        }

        return $result;
    }

    private function hostingAccountSearchResultToApiArray(array $account, $identity = null): array
    {
        $result = [
            'id' => $account['id'],
            'sld' => $account['sld'],
            'tld' => $account['tld'],
            'client_id' => $account['client_id'],
            'server_id' => $account['service_hosting_server_id'],
            'plan_id' => $account['service_hosting_hp_id'],
            'reseller' => $account['reseller'],
        ];

        if ($identity instanceof \Model_Admin) {
            $result['ip'] = $account['ip'];
            $result['username'] = $account['username'];
            $result['created_at'] = $account['created_at'];
            $result['updated_at'] = $account['updated_at'];
        }

        return $result;
    }

    private function _getDomainTuple($data): array
    {
        $required = [
            'domain' => 'Hosting product must have domain configuration',
        ];
        $this->di['validator']->checkRequiredParamsForArray($required, $data);

        $required = [
            'action' => 'Domain action is missing',
        ];
        $this->di['validator']->checkRequiredParamsForArray($required, $data['domain']);

        [$sld, $tld] = [null, null];

        if ($data['domain']['action'] == 'owndomain') {
            // ClientFence core patch: an empty own-domain field shows a client-readable message.
            $required = [
                'owndomain_sld' => 'Domain name is required.',
                'owndomain_tld' => 'Domain extension is required.',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data['domain']);

            $sld = $data['domain']['owndomain_sld'];
            $tld = str_contains((string) $data['domain']['owndomain_tld'], '.') ? $data['domain']['owndomain_tld'] : '.' . $data['domain']['owndomain_tld'];
        }

        if ($data['domain']['action'] == 'subdomain') {
            $required = [
                'subdomain_sld' => 'Subdomain name is required.',
                'subdomain_base_domain' => 'Hosting product must have a subdomain base domain configured',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data['domain'] + $data);

            $subdomain = strtolower(trim((string) $data['domain']['subdomain_sld']));
            $baseDomain = strtolower(trim(trim((string) $data['subdomain_base_domain']), '.'));

            if (!$this->di['validator']->isSldValid($subdomain)) {
                throw new InformationException('Subdomain name is invalid.');
            }

            if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/i', $baseDomain)) {
                throw new InformationException('Subdomain base domain is invalid.');
            }

            $sld = $subdomain;
            $tld = '.' . $baseDomain;
        }

        if ($data['domain']['action'] == 'register') {
            $required = [
                'register_sld' => 'Hosting product must have defined register_sld parameter',
                'register_tld' => 'Hosting product must have defined register_tld parameter',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data['domain']);

            $sld = $data['domain']['register_sld'];
            $tld = $data['domain']['register_tld'];
        }

        if ($data['domain']['action'] == 'transfer') {
            $required = [
                'transfer_sld' => 'Hosting product must have defined transfer_sld parameter',
                'transfer_tld' => 'Hosting product must have defined transfer_tld parameter',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data['domain']);

            $sld = $data['domain']['transfer_sld'];
            $tld = $data['domain']['transfer_tld'];
        }

        // ClientFence core patch: one spelling per domain (lower-case ASCII, no outer dots), so "bücher.com",
        // "xn--bcher-kva.com" and ".bücher.com" are the same domain for the one-hosting-order-per-domain check.
        return $sld === null ? [$sld, $tld] : [self::asciiDomain((string) $sld), '.' . self::asciiDomain((string) $tld)];
    }

    /** ClientFence: lower-case ASCII (punycode) form of a domain or label, without outer dots or spaces. */
    public static function asciiDomain(string $name): string
    {
        $name = mb_strtolower(trim(trim($name), '.'));
        $ascii = $name === '' ? false : idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII); // straße stays straße, not strasse

        return $ascii === false ? $name : strtolower($ascii);
    }

    /** One login, one order; only a client's services under one panel customer (ONE_CUSTOMER_PER_CLIENT) share theirs. */
    public static function assertUsernameAvailable(\Doctrine\DBAL\Connection $db, int $serverId, string $username, int $serviceId): void
    {
        $used = $db->fetchOne(
            "SELECT co.id FROM service_hosting sh JOIN client_order co ON co.service_type = 'hosting' AND co.service_id = sh.id
             WHERE sh.service_hosting_server_id = ? AND sh.username = ? AND co.status <> 'canceled' AND sh.id <> ?
               AND NOT EXISTS (SELECT 1 FROM service_hosting me WHERE me.id = ? AND me.client_id = sh.client_id
                   AND me.service_hosting_server_id = sh.service_hosting_server_id AND me.panel_org_id = sh.panel_org_id)",
            [$serverId, $username, $serviceId, $serviceId],
        );
        if ($used !== false) {
            throw new InformationException('Username :username is already used by order #:id.', [':username' => $username, ':id' => $used]);
        }
    }

    public function update(\Model_ServiceHosting $model, array $data): bool
    {
        $db = $this->di['db'];
        $username = (string) ($data['username'] ?? '');
        $serverId = (int) ($data['server_id'] ?? $model->service_hosting_server_id);
        $server = null;
        if ($serverId !== (int) $model->service_hosting_server_id) {
            $server = $db->getExistingModelById('ServiceHostingServer', $serverId, 'Server not found');
            $plan = $db->load('ServiceHostingHp', (int) $model->service_hosting_hp_id);
            if (!self::planFitsServer($plan?->config, $serverId)) {
                throw new InformationException('This hosting plan belongs to another server.');
            }
            if ($server->manager !== 'Enhance' && trim($username) === '') {
                throw new InformationException('Enter the username of the account on the new server.');
            }
            if ($username === '') {
                $username = (string) $model->username;
            }
        }
        if ($username !== '') {
            // Enhance subscriptions can share the customer's login.
            $target = $server ?? $db->load('ServiceHostingServer', $serverId);
            if ($target?->manager === 'OpenPanel') {
                $adapter = (int) $target->held === 1 ? throw new \Server_Exception('This hosting server was imported and has not been switched on yet, so nothing was sent to it.') : $this->getServerManager($target);
                $username = $adapter->linkAccount((new \Server_Account())->setUsername($username)->setDomain($model->sld . $model->tld))['username'];
            }
            if ($target?->manager !== 'Enhance') {
                self::assertUsernameAvailable($this->di['dbal'], $serverId, $username, (int) $model->id);
            }
            $model->username = $username;
        }

        if ($server !== null) {
            $previous = $db->load('ServiceHostingServer', (int) $model->service_hosting_server_id);
            if ($previous !== null && $model->ip === $previous->ip) {
                $model->ip = $server->ip;
            }
            $model->service_hosting_server_id = $serverId;
            $model->panel_org_id = null;
            $model->panel_subscription_id = null;
        }

        if (isset($data['ip']) && !empty($data['ip'])) {
            $model->ip = $data['ip'];
        }

        $model->updated_at = date('Y-m-d H:i:s');

        $db->store($model);

        $this->di['logger']->info('Updated hosting account %s without sending actions to server', $model->id);

        return true;
    }

    public function getServerManagers(): array
    {
        $serverManagers = [];

        foreach ($this->_getServerManagers() as $serverManager) {
            $config = $this->getServerManagerConfig($serverManager);

            // Skip managers whose config cannot be loaded (missing class,
            // broken file, no form definition): the admin templates read
            // `manager.label`, so an empty config would crash the page.
            if ($config !== []) {
                $serverManagers[$serverManager] = $config;
            }
        }

        return $serverManagers;
    }

    private function _getServerManagers(): array
    {
        $files = [];

        $finder = new Finder();
        $finder->files()->in(Path::join(PATH_LIBRARY, 'Server', 'Manager'))->name('*.php');
        $finder->sortByName();

        foreach ($finder as $file) {
            $files[] = $file->getFilenameWithoutExtension();
        }
        // ClientFence core patch: server managers shipped by active modules (Extension\Service::getModuleAdapterFiles()).
        $files = array_values(array_unique([...$files, ...array_keys($this->di['mod_service']('extension')->getModuleAdapterFiles('Server/Manager'))]));

        return $files;
    }

    // ClientFence core patch: the built-in server manager's file, else the one an active module ships.
    public function getServerManagerFile(string $manager): string
    {
        $file = Path::join(PATH_LIBRARY, 'Server', 'Manager', "{$manager}.php");

        return $this->filesystem->exists($file) ? $file : ($this->di['mod_service']('extension')->getModuleAdapterFiles('Server/Manager')[$manager] ?? $file);
    }

    public function getServerManagerConfig($manager)
    {
        // Only ever load files belonging to a known server manager. $manager
        // ultimately comes from admin-supplied input (server_create/server_update),
        // so without this whitelist check a path-traversal value could reach
        // require_once below.
        if (!in_array($manager, $this->_getServerManagers(), true)) {
            return [];
        }

        $filename = $this->getServerManagerFile($manager);
        if (!$this->filesystem->exists($filename)) {
            return [];
        }

        $classname = 'Server_Manager_' . $manager;
        if (!class_exists($classname)) {
            try {
                require_once $filename;
            } catch (\Throwable) {
                return [];
            }
        }

        $method = 'getForm';
        if (!is_callable($classname . '::' . $method)) {
            return [];
        }

        return call_user_func([$classname, $method]);
    }

    /**
     * Returns the credential field names for a given server manager.
     * Combines the manager's own declarations with a defensive name-based
     * fallback so a future manager that forgets to mark a field is still
     * masked correctly.
     *
     * @return string[]
     */
    public function getServerManagerSecretFields(string $manager): array
    {
        $secrets = ['password', 'accesshash'];

        // Same whitelist requirement as getServerManagerConfig() — $manager is
        // admin-supplied and must not be usable to require_once an arbitrary file.
        if (!in_array($manager, $this->_getServerManagers(), true)) {
            return array_values(array_unique($secrets));
        }

        $filename = $this->getServerManagerFile($manager);
        if (!$this->filesystem->exists($filename)) {
            return array_values(array_unique($secrets));
        }

        $classname = 'Server_Manager_' . $manager;
        if (!class_exists($classname)) {
            try {
                require_once $filename;
            } catch (\Throwable) {
                return array_values(array_unique($secrets));
            }
        }

        if (is_callable($classname . '::getSecretFields')) {
            $declared = call_user_func([$classname, 'getSecretFields']);
            if (is_array($declared)) {
                $secrets = array_merge($secrets, $declared);
            }
        }

        $form = $this->getServerManagerConfig($manager);
        $formFields = $form['form']['credentials']['fields'] ?? [];
        foreach ($formFields as $field) {
            if (!is_array($field)) {
                continue;
            }
            if (!empty($field['secret']) && !empty($field['name'])) {
                $secrets[] = (string) $field['name'];
            }
        }

        return array_values(array_unique($secrets));
    }

    public function getServerPairs(): array
    {
        $sql = 'SELECT id, name
                FROM service_hosting_server
                ORDER BY id ASC';
        $rows = $this->di['db']->getAll($sql);

        $result = [];
        foreach ($rows as $record) {
            $result[$record['id']] = $record['name'];
        }

        return $result;
    }

    public function getServersSearchQuery($data): array
    {
        $sql = 'SELECT *
                FROM service_hosting_server
                ORDER BY id ASC';

        return [$sql, []];
    }

    public function getAccountsSearchQuery($data): array
    {
        $sql = 'SELECT * FROM service_hosting';
        $params = [];

        $serverID = $data['server_id'] ?? null;

        if (!empty($serverID)) {
            $sql = $sql . ' WHERE service_hosting_server_id = :server_id';
            $params['server_id'] = $serverID;
        }

        $sql = $sql . ' ORDER BY id ASC';

        return [$sql, $params];
    }

    private static function normalizeMaxAccounts(mixed $value): ?int
    {
        $value = is_string($value) ? trim($value) : $value;
        if ($value === '') {
            return null;
        }

        $limit = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($limit === false) {
            throw new InformationException('Maximum number of accounts must be a whole number of 1 or more, or empty for no limit.');
        }

        return $limit;
    }

    public function createServer($name, $ip, $manager, $data)
    {
        if (!in_array($manager, $this->_getServerManagers(), true)) {
            throw new Exception('Server manager :manager is not a valid server manager', [':manager' => $manager]);
        }

        $model = $this->di['db']->dispense('ServiceHostingServer');
        $model->name = $name;
        $model->ip = $ip;

        $model->hostname = $data['hostname'] ?? null;
        $assigned_ips = $data['assigned_ips'] ?? '';
        if (!empty($assigned_ips)) {
            $model->assigned_ips = self::processAssignedIPs($assigned_ips);
        }

        $model->active = $data['active'] ?? 1;
        $model->status_url = $data['status_url'] ?? null;
        $model->max_accounts = array_key_exists('max_accounts', $data) ? self::normalizeMaxAccounts($data['max_accounts']) : null;

        $model->ns1 = $data['ns1'] ?? null;
        $model->ns2 = $data['ns2'] ?? null;
        $model->ns3 = $data['ns3'] ?? null;
        $model->ns4 = $data['ns4'] ?? null;
        $model->ns5 = $data['ns5'] ?? null;

        $model->manager = $manager;
        // ClientFence core patch: credentials encrypted at rest (ServerSecrets.php).
        $secret = $this->getServerManagerSecretFields($manager);
        $model->username = in_array('username', $secret, true) ? ServerSecrets::seal($this->di, $data['username'] ?? null) : ($data['username'] ?? null);
        $model->password = ServerSecrets::seal($this->di, $data['password'] ?? null);
        $model->accesshash = ServerSecrets::seal($this->di, $data['accesshash'] ?? null);
        $model->port = Tools::normalizePort($data['port'] ?? null);
        $model->config = isset($data['config']) ? json_encode($data['config']) : null;
        $model->passwordLength = is_numeric($data['passwordLength'] ?? '') ? intval($data['passwordLength']) : null;
        $model->secure = $data['secure'] ?? 1;

        $model->created_at = date('Y-m-d H:i:s');
        $model->updated_at = date('Y-m-d H:i:s');
        $newId = $this->di['db']->store($model);

        $this->di['logger']->info('Added new hosting server %s', $newId);

        return $newId;
    }

    public function deleteServer(\Model_ServiceHostingServer $model): bool
    {
        $id = $model->id;
        $this->di['db']->trash($model);
        $this->di['logger']->info('Deleted hosting server %s', $id);

        return true;
    }

    /**
     * Counts how many service hostings use a server, split into ones linked
     * to an order (active) and ones with no linked order (orphaned).
     *
     * @return array{total: int, active: int, orphaned: int, orphanedIds: int[]}
     */
    public function getServerUsageStats(\Model_ServiceHostingServer $server): array
    {
        $rows = $this->di['db']->getAll('SELECT id FROM service_hosting WHERE service_hosting_server_id = ?', [(int) $server->id]);

        return $this->splitActiveOrphanedIds(array_map(intval(...), array_column($rows, 'id')));
    }

    /**
     * Counts how many service hostings use a hosting plan, split into ones
     * linked to an order (active) and ones with no linked order (orphaned).
     *
     * @return array{total: int, active: int, orphaned: int, orphanedIds: int[]}
     */
    public function getHpUsageStats(\Model_ServiceHostingHp $plan): array
    {
        $rows = $this->di['db']->getAll('SELECT id FROM service_hosting WHERE service_hosting_hp_id = ?', [(int) $plan->id]);

        return $this->splitActiveOrphanedIds(array_map(intval(...), array_column($rows, 'id')));
    }

    /**
     * @param int[] $serviceIds
     *
     * @return array{total: int, active: int, orphaned: int, orphanedIds: int[]}
     */
    private function splitActiveOrphanedIds(array $serviceIds): array
    {
        if ($serviceIds === []) {
            return ['total' => 0, 'active' => 0, 'orphaned' => 0, 'orphanedIds' => []];
        }

        $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
        $rows = $this->di['db']->getAll(
            "SELECT DISTINCT service_id FROM client_order WHERE service_type = ? AND service_id IN ($placeholders)",
            [\ClientFence\Mod\Product\Service::HOSTING, ...$serviceIds]
        );
        $activeIds = array_map(intval(...), array_column($rows, 'service_id'));
        $orphanedIds = array_values(array_diff($serviceIds, $activeIds));

        return [
            'total' => count($serviceIds),
            'active' => count($activeIds),
            'orphaned' => count($orphanedIds),
            'orphanedIds' => $orphanedIds,
        ];
    }

    public function detachOrphanedServerUsages(\Model_ServiceHostingServer $server): int
    {
        $stats = $this->getServerUsageStats($server);
        if ($stats['orphanedIds'] === []) {
            return 0;
        }

        $count = 0;
        foreach ($stats['orphanedIds'] as $id) {
            $orphan = $this->di['db']->load('ServiceHosting', $id);
            if ($orphan instanceof \Model_ServiceHosting) {
                $orphan->service_hosting_server_id = null;
                $this->di['db']->store($orphan);
                ++$count;
            }
        }
        $this->di['logger']->info('Detached %s orphaned service hostings from hosting server %s', $count, $server->id);

        return $count;
    }

    public function detachOrphanedHpUsages(\Model_ServiceHostingHp $plan): int
    {
        $stats = $this->getHpUsageStats($plan);
        if ($stats['orphanedIds'] === []) {
            return 0;
        }

        $count = 0;
        foreach ($stats['orphanedIds'] as $id) {
            $orphan = $this->di['db']->load('ServiceHosting', $id);
            if ($orphan instanceof \Model_ServiceHosting) {
                $orphan->service_hosting_hp_id = null;
                $this->di['db']->store($orphan);
                ++$count;
            }
        }
        $this->di['logger']->info('Detached %s orphaned service hostings from hosting plan %s', $count, $plan->id);

        return $count;
    }

    public function updateServer(\Model_ServiceHostingServer $model, array $data): bool
    {
        if (array_key_exists('max_accounts', $data)) {
            $maxAccounts = self::normalizeMaxAccounts($data['max_accounts']);
            if ($maxAccounts === null) {
                // Group selection skips servers without a limit.
                foreach (ServerGroups::list($this->di) as $group) {
                    if (in_array((int) $model->id, $group['servers'], true)) {
                        throw new InformationException('Server :name is in server group :group. Keep a maximum number of accounts, or take it out of the group first.', [':name' => $model->name, ':group' => $group['name']]);
                    }
                }
            }
            $model->max_accounts = $maxAccounts;
        }

        $model->name = $data['name'] ?? $model->name;
        $model->ip = $data['ip'] ?? $model->ip;
        $model->hostname = $data['hostname'] ?? $model->hostname;

        $assigned_ips = $data['assigned_ips'] ?? '';
        if (!empty($assigned_ips)) {
            $model->assigned_ips = self::processAssignedIPs($assigned_ips);
        }

        $model->active = $data['active'] ?? $model->active;
        if ((int) $model->active === 1) {
            $model->held = 0;
        }
        $model->status_url = $data['status_url'] ?? $model->status_url;
        $model->ns1 = $data['ns1'] ?? $model->ns1;
        $model->ns2 = $data['ns2'] ?? $model->ns2;
        $model->ns3 = $data['ns3'] ?? $model->ns3;
        $model->ns4 = $data['ns4'] ?? $model->ns4;
        $model->ns5 = $data['ns5'] ?? $model->ns5;
        if (isset($data['manager'])) {
            if (!in_array($data['manager'], $this->_getServerManagers(), true)) {
                throw new Exception('Server manager :manager is not a valid server manager', [':manager' => $data['manager']]);
            }
            $model->manager = $data['manager'];
        }
        $port = Tools::normalizePort($data['port'] ?? null);
        $model->port = $port ?? $model->port;
        $model->config = isset($data['config']) ? json_encode($data['config']) : $model->config;
        $model->secure = $data['secure'] ?? $model->secure;
        // ClientFence core patch: credentials encrypted at rest (ServerSecrets.php); a change is
        // compared with the plain value, and an older plain value is encrypted on this save. A
        // value being replaced need not be readable.
        $secret = $this->getServerManagerSecretFields((string) $model->manager);
        foreach (['username' => false, 'password' => true, 'accesshash' => true] as $field => $audit) {
            $incoming = $data[$field] ?? null;
            $replaced = is_scalar($incoming) && trim((string) $incoming) !== '' && (string) $incoming !== self::CREDENTIAL_KEEP_SENTINEL;
            $current = $replaced ? ServerSecrets::tryOpen($this->di, $model->{$field}) : ServerSecrets::open($this->di, $model->{$field});
            $value = $this->normalizeCredential($field, $incoming, $current, $model->id, $audit);
            $model->{$field} = in_array($field, $secret, true) ? ServerSecrets::seal($this->di, $value) : $value;
        }
        $model->passwordLength = is_numeric($data['passwordLength'] ?? '') ? intval($data['passwordLength']) : $model->passwordLength;
        $model->updated_at = date('Y-m-d H:i:s');

        $this->di['db']->store($model);

        $this->di['logger']->info('Update hosting server %s', $model->id);

        return true;
    }

    /**
     * Returns the value to store for a credential field. Blank, whitespace-only
     * or {@see CREDENTIAL_KEEP_SENTINEL} inputs preserve the existing value;
     * everything else replaces it. When `$audit` is true a successful rotation
     * of `password` or `accesshash` is logged (the value itself is never logged).
     */
    private function normalizeCredential(string $field, mixed $incoming, mixed $existing, mixed $serverId, bool $audit): mixed
    {
        if ($incoming === null || !is_scalar($incoming)) {
            return $existing;
        }

        $incoming = (string) $incoming;

        if (trim($incoming) === '' || $incoming === self::CREDENTIAL_KEEP_SENTINEL) {
            return $existing;
        }

        if ($audit && $incoming !== $existing) {
            $adminId = $this->di['loggedin_admin']->id ?? 'unknown';
            $this->di['logger']->info('Rotated %s for hosting server %s by admin %s', $field, (string) $serverId, (string) $adminId);
        }

        return $incoming;
    }

    /**
     * @throws Exception
     */
    public function getServerManager(\Model_ServiceHostingServer $model)
    {
        if (empty($model->manager)) {
            throw new Exception('Invalid server manager. Server was not configured properly.', null, 654);
        }

        $config = [];
        $config['ip'] = $model->ip;
        $config['host'] = $model->hostname;
        $config['port'] = Tools::normalizePort($model->port);
        $config['config'] = [];
        $config['config'] = json_decode($model->config ?? '', true) ?? [];
        $config['secure'] = $model->secure;
        // ClientFence core patch: credentials encrypted at rest (ServerSecrets.php).
        $config['username'] = ServerSecrets::open($this->di, $model->username);
        $config['password'] = ServerSecrets::open($this->di, $model->password);
        $config['accesshash'] = ServerSecrets::open($this->di, $model->accesshash);
        $config['passwordLength'] = $model->passwordLength;

        $manager = $this->di['server_manager']($model->manager, $config);

        if (!$manager instanceof \Server_Manager) {
            throw new Exception('Server manager :adapter is invalid.', [':adapter' => $model->manager]);
        }

        return $manager;
    }

    /**
     * @throws \Server_Exception
     * @throws Exception
     */
    public function testConnection(\Model_ServiceHostingServer $model)
    {
        $manager = $this->getServerManager($model);

        return $manager->testConnection();
    }

    public function getHpPairs(?int $serverId = null): array
    {
        $sql = 'SELECT id, name, config
                FROM service_hosting_hp';
        $rows = $this->di['db']->getAll($sql);
        $result = [];
        foreach ($rows as $record) {
            // ClientFence core patch: with a server, plans made from another server are left out (Panel/Plans.php keeps it).
            if ($serverId !== null && !self::planFitsServer($record['config'] ?? null, $serverId)) {
                continue;
            }
            $result[$record['id']] = $record['name'];
        }

        return $result;
    }

    // ClientFence core patch: a plan made from a panel server (Panel/Plans.php keeps its id) fits only that server.
    public static function planFitsServer(?string $config, int $serverId): bool
    {
        $madeOn = json_decode((string) $config, true)['server_id'] ?? null;

        return $madeOn === null || (string) $madeOn === (string) $serverId;
    }

    /**
     * Hosting plan id => name pairs scoped to plans referenced by the
     * configuration of at least one enabled hosting product, for exposure
     * through client-facing APIs. Use getHpPairs() for the full list.
     *
     * @return array<int, string>
     */
    public function getOrderableHpPairs(): array
    {
        $products = $this->di['em']->getRepository(Product::class)->findBy([
            'type' => \ClientFence\Mod\Product\Service::HOSTING,
            'active' => true,
            'status' => 'enabled',
            'isAddon' => false,
        ]);

        $planIds = [];
        foreach ($products as $product) {
            $config = json_decode((string) $product->getConfig(), true);
            if (is_array($config) && isset($config['hosting_plan_id'])) {
                $planIds[(int) $config['hosting_plan_id']] = true;
            }
        }

        if ($planIds === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach (array_keys($planIds) as $idx => $id) {
            $placeholder = ':hp_id_' . $idx;
            $placeholders[] = $placeholder;
            $params['hp_id_' . $idx] = $id;
        }
        $plans = $this->di['db']->find('ServiceHostingHp', 'id IN (' . implode(',', $placeholders) . ')', $params);

        $pairs = [];
        foreach ($plans as $plan) {
            $pairs[(int) $plan->id] = (string) $plan->name;
        }

        return $pairs;
    }

    public function getHpSearchQuery($data): array
    {
        $sql = 'SELECT *
                FROM service_hosting_hp
                ORDER BY id asc';

        return [$sql, []];
    }

    /**
     * @throws InformationException
     */
    public function deleteHp(\Model_ServiceHostingHp $model): bool
    {
        $id = $model->id;
        $stats = $this->getHpUsageStats($model);
        if ($stats['active'] > 0) {
            throw new InformationException('Cannot remove hosting plan which has active accounts');
        }
        if ($stats['orphaned'] > 0) {
            throw new InformationException('Cannot remove hosting plan which has orphaned accounts; detach them first');
        }
        $this->di['db']->trash($model);
        $this->di['logger']->info('Deleted hosting plan %s', $id);

        return true;
    }

    public function toHostingHpApiArray(\Model_ServiceHostingHp $model, $deep = false, $identity = null): array
    {
        $model->config ??= '';

        return [
            'id' => $model->id,

            'name' => $model->name,
            'bandwidth' => $model->bandwidth,
            'quota' => $model->quota,

            'max_ftp' => $model->max_ftp,
            'max_sql' => $model->max_sql,
            'max_pop' => $model->max_pop,
            'max_sub' => $model->max_sub,
            'max_park' => $model->max_park,
            'max_addon' => $model->max_addon,
            'config' => json_decode($model->config ?? '', true),

            'created_at' => $model->created_at,
            'updated_at' => $model->updated_at,
        ];
    }

    public function updateHp(\Model_ServiceHostingHp $model, array $data): bool
    {
        $model->name = $data['name'] ?? $model->name;
        $model->bandwidth = $data['bandwidth'] ?? $model->bandwidth;
        $model->quota = $data['quota'] ?? $model->quota;
        $model->max_addon = $data['max_addon'] ?? $model->max_addon;
        $model->max_ftp = $data['max_ftp'] ?? $model->max_ftp;
        $model->max_sql = $data['max_sql'] ?? $model->max_sql;
        $model->max_pop = $data['max_pop'] ?? $model->max_pop;
        $model->max_sub = $data['max_sub'] ?? $model->max_sub;
        $model->max_park = $data['max_park'] ?? $model->max_park;

        /* add new config value to hosting plan */
        $config = json_decode($model->config ?? '', true) ?? [];

        $inConfig = $data['config'] ?? null;

        if (is_array($inConfig)) {
            foreach ($inConfig as $key => $val) {
                if (empty($val)) {
                    unset($config[$key]);
                } else {
                    $config[$key] = $val;
                }
            }
        }

        $newConfigName = $data['new_config_name'] ?? null;
        $newConfigValue = $data['new_config_value'] ?? null;
        if (!empty($newConfigName) && !empty($newConfigValue)) {
            $config[$newConfigName] = $newConfigValue;
        }

        $model->config = json_encode($config);
        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);

        $this->di['logger']->info('Updated hosting plan %s', $model->id);

        return true;
    }

    public function createHp($name, $data)
    {
        $model = $this->di['db']->dispense('ServiceHostingHp');
        $model->name = $name;

        $model->bandwidth = $data['bandwidth'] ?? 1024 * 1024;
        $model->quota = $data['quota'] ?? 1024 * 1024;

        $model->max_addon = $data['max_addon'] ?? 1;
        $model->max_park = $data['max_park'] ?? 1;
        $model->max_sub = $data['max_sub'] ?? 1;
        $model->max_pop = $data['max_pop'] ?? 1;
        $model->max_sql = $data['max_sql'] ?? 1;
        $model->max_ftp = $data['max_ftp'] ?? 1;
        // ClientFence core patch: the plan's config is saved when given (it was ignored); empty values left out, as updateHp does.
        $model->config = json_encode(array_filter(is_array($data['config'] ?? null) ? $data['config'] : []));

        $model->created_at = date('Y-m-d H:i:s');
        $model->updated_at = date('Y-m-d H:i:s');
        $newId = $this->di['db']->store($model);

        $this->di['logger']->info('Added new hosting plan %s', $newId);

        return $newId;
    }

    public function getServerPackage(\Model_ServiceHostingHp $model): \Server_Package
    {
        $config = json_decode($model->config ?? '', true);
        if (!is_array($config)) {
            $config = [];
        }

        $p = new \Server_Package();
        $p->setCustomValues($config)
            ->setMaxFtp($model->max_ftp)
            ->setMaxSql($model->max_sql)
            ->setMaxPop($model->max_pop)
            ->setMaxSubdomains($model->max_sub)
            ->setMaxParkedDomains($model->max_park)
            ->setMaxDomains($model->max_addon)
            ->setBandwidth($model->bandwidth)
            ->setQuota($model->quota)
            ->setName($model->name);

        return $p;
    }

    /**
     * @throws Exception
     */
    public function getServerManagerWithLog(\Model_ServiceHostingServer $model, \Model_ClientOrder $order)
    {
        $manager = $this->getServerManager($model);

        $order_service = $this->di['mod_service']('order');
        $log = $order_service->getLogger($order);
        $manager->setLog($log);

        return $manager;
    }

    /**
     * Returns both the standard and reseller login URLs.
     * Will not generate SSO links.
     *
     * @return string[]|false[]
     */
    public function getManagerUrls(\Model_ServiceHostingServer $model): array
    {
        try {
            $m = $this->getServerManager($model);

            return [$m->getLoginUrl(null), $m->getResellerLoginUrl(null)];
        } catch (\Throwable $e) {
            // ClientFence core patch (0.8.9 port): Adapter messages and stack arguments may contain credentials.
            $this->di['logger']->error(sprintf('Control panel URL lookup failed for server #%s (%s): %s in %s:%s', $model->id, $model->manager, $e::class, $e->getFile(), $e->getLine()));
        }

        return [false, false];
    }

    /**
     * Generates either a reseller or standard login link for a given order.
     * If the server manager supports SSO, an SSO link will be returned.
     */
    public function generateLoginUrl(\Model_ServiceHosting $model): string
    {
        [$adapter, $account] = $this->_getAM($model);
        if ($model->reseller) {
            return $adapter->getResellerLoginUrl($account);
        }

        return $adapter->getLoginUrl($account);
    }

    /**
     * Top-level cart-config keys a client is authorized to set when ordering
     * a hosting product. Admin-controlled fields (hosting_plan_id, server_id,
     * reseller, subdomain_base_domain, etc.) are stripped from client input
     * before the merge.
     *
     * @return list<string>
     */
    public function clientSettableConfigKeys(): array
    {
        return ['period', 'domain', 'quantity', 'multiple'];
    }

    public function attachOrderConfig(Product $product, array $data): array
    {
        $c = json_decode($product->getConfig() ?? '', true) ?? [];

        $data = array_merge($c, $data);
        if (($data['domain']['action'] ?? null) === 'subdomain' && array_key_exists('subdomain_base_domain', $c)) {
            $data['subdomain_base_domain'] = $c['subdomain_base_domain'];
        }

        if (isset($data['domain']['action'])) {
            $this->validateDomainAction($data, $c);

            [$sld, $tld] = $this->_getDomainTuple($data);
            $data['sld'] = $sld;
            $data['tld'] = $tld;
        }

        return $data;
    }

    /**
     * Validates that the requested domain action is allowed for this product.
     *
     * @param array $data          The order data containing domain configuration
     * @param array $productConfig The product configuration
     *
     * @throws InformationException if the domain action is not allowed
     */
    private function validateDomainAction(array $data, array $productConfig): void
    {
        $action = $data['domain']['action'];

        // When unset, hosting products allow all domain actions.
        $allowRegister = $productConfig['allow_domain_register'] ?? true;
        $allowTransfer = $productConfig['allow_domain_transfer'] ?? true;
        $allowOwn = $productConfig['allow_domain_own'] ?? true;
        $allowSubdomain = $productConfig['allow_subdomain'] ?? false;

        match ($action) {
            'register' => $allowRegister || throw new InformationException('Domain registration is not available for this product.'),
            'transfer' => $allowTransfer || throw new InformationException('Domain transfer is not available for this product.'),
            'owndomain' => $allowOwn || throw new InformationException('Using your own domain is not allowed for this product.'),
            'subdomain' => ($allowSubdomain && !empty($productConfig['subdomain_base_domain']))
                || throw new InformationException('Subdomain ordering is not available for this product.'),
            default => throw new InformationException('Invalid domain action specified.'),
        };
    }

    public function getDomainProductFromConfig(Product $product, array &$data, ?int $clientId = null): bool|array
    {
        $data = $this->attachOrderConfig($product, $data);
        $this->validateOrderData($data, $product, $clientId);

        $c = json_decode($product->getConfig() ?? '', true) ?? [];

        $dc = $data['domain'] ?? null;

        // Hosting can be ordered without domain fields (e.g. API orders
        // carrying only sld/tld): there is no domain action to attach
        // a product for.
        if (!is_array($dc) || ($dc['action'] ?? null) === null) {
            return false;
        }

        $action = $dc['action'];

        if ($action == 'subdomain') {
            return false;
        }

        $drepo = $this->di['mod_service']('servicedomain');
        $drepo->validateOrderData($dc);
        if ($action == 'owndomain') {
            return false;
        }

        // ClientFence core patch: the free domain settings come from the product, never from the client.
        unset($dc['free_domain'], $dc['free_transfer'], $dc['free_tlds'], $dc['free_domain_periods']);
        if (isset($c['free_domain']) && $c['free_domain']) {
            $dc['free_domain'] = true;
        }

        if ($action === 'transfer') {
            // ClientFence core patch (CF-760): the order keeps whether the plan gave this transfer free, for its renewals (Product\Service::hasFreeDomainRenewal()).
            $dc['free_transfer'] = \ClientFence\Mod\Product\Service::isTransferFree($c, $dc['transfer_tld'], $data['period'] ?? null);
        } elseif (isset($c['free_transfer']) && $c['free_transfer']) {
            $dc['free_transfer'] = true;
        }

        if (isset($c['free_tlds'])) {
            $dc['free_tlds'] = $c['free_tlds'];
        }

        if (isset($c['free_domain_periods'])) {
            $dc['free_domain_periods'] = $c['free_domain_periods'];
        }

        $table = $this->di['mod_service']('product');
        $d = $table->getMainDomainProduct();
        if (!$d instanceof Product) {
            throw new Exception('Could not find main domain product');
        }

        return ['product' => $d, 'config' => $dc];
    }

    public function getFreeTlds(Product $product, $identity = null): array
    {
        $config = json_decode($product->getConfig() ?? '', true) ?? [];
        $freeTlds = $config['free_tlds'] ?? [];
        $result = [];
        foreach ($freeTlds as $tld) {
            $result[] = ['tld' => $tld];
        }

        if (empty($result)) {
            $query = 'active = 1 and allow_register = 1';
            $tlds = $this->di['db']->find('Tld', $query, []);
            $serviceDomainService = $this->di['mod_service']('Servicedomain');
            foreach ($tlds as $model) {
                $result[] = $serviceDomainService->tldToApiArray($model, $identity);
            }
        }

        return $result;
    }

    /**
     * Post-processing for the assigned IPs.
     * The data from the server management form (/admin/servicehosting/server/{id}) sends the data like this:
     * assigned_ips: "10.0.0.1\n10.0.0.2\n"
     * As you see, it isn't really an array, it also doesn't filter out empty lines and whitespaces at all.
     *
     * We can't rely on it as-is. So we need to make sure only the valid IP addresses are going inside the array.
     * We'll split on any type of line break (\n, \r\n, or \r) and make sure each IP address is valid.
     *
     * @param string $assigned_ips Raw string from the form data (example form: /admin/servicehosting/server/{ip})
     *
     * @return string JSON encoded array of filtered valid IPs
     */
    public static function processAssignedIPs(string $assigned_ips): string
    {
        // Split the input by any type of line break (\n, \r\n, or \r)
        $array = preg_split('/\r\n|\r|\n/', $assigned_ips);

        // Trim each entry and remove any empty strings
        $array = array_map(trim(...), $array);
        $array = array_filter($array, fn ($ip): bool => $ip !== '');

        // Validate that each entry is a valid IP address (works both with IPv4 and IPv6)
        $array = array_filter($array, fn ($ip): bool => (bool) filter_var($ip, FILTER_VALIDATE_IP));

        return json_encode(array_values($array));
    }
}
