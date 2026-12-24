<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Client;

use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Client\Entity\ClientBalance;
use ClientFence\Mod\Client\Entity\ClientGroup;
use ClientFence\Mod\Client\Entity\ClientPasswordReset;
use ClientFence\Mod\Client\Repository\ClientBalanceRepository;
use ClientFence\Mod\Client\Repository\ClientGroupRepository;
use ClientFence\Mod\Client\Repository\ClientPasswordResetRepository;
use ClientFence\Mod\Client\Repository\ClientRepository;
use ClientFence\Mod\Staff\Entity\Admin;
use ClientFence\i18n;
use ClientFence\InformationException;
use ClientFence\InjectionAwareInterface;
use ClientFence\Tools;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Locales;

class Service implements InjectionAwareInterface, \ClientFence\Interfaces\WidgetProviderInterface
{
    /**
     * Columns on the `client` table permitted in CSV exports.
     * Sensitive columns (pass, salt, api_token) are excluded by omission;
     * new entity columns must be added here to be exportable.
     */
    private const array EXPORTABLE_COLUMNS = [
        'id', 'aid', 'client_group_id', 'role', 'auth_type', 'email', 'status',
        'email_approved', 'tax_exempt', 'type', 'first_name', 'last_name',
        'gender', 'birthday', 'phone_cc', 'phone', 'company', 'company_vat',
        'company_number', 'address_1', 'address_2', 'city', 'state', 'postcode',
        'country', 'notes', 'currency', 'lang', 'timezone', 'ip', 'referred_by',
        'billing_email', 'po_number',
        'overdue_notices', 'separate_invoices', 'auto_charge', 'allow_sso', 'status_update',
        'custom_1', 'custom_2', 'custom_3', 'custom_4', 'custom_5', 'custom_6',
        'custom_7', 'custom_8', 'custom_9', 'custom_10', 'custom_11', 'custom_12',
        'custom_13', 'custom_14', 'custom_15', 'custom_16', 'custom_17', 'custom_18',
        'custom_19', 'custom_20',
        'created_at', 'updated_at',
    ];

    /** Subset of EXPORTABLE_COLUMNS used when the caller passes no headers. */
    private const array DEFAULT_EXPORT_COLUMNS = [
        'id', 'email', 'status', 'first_name', 'last_name', 'phone_cc', 'phone',
        'company', 'company_vat', 'company_number', 'address_1', 'address_2',
        'city', 'state', 'postcode', 'country', 'currency',
    ];

    protected ?\Pimple\Container $di = null;

    private ClientRepository $clientRepository;
    private ClientGroupRepository $clientGroupRepository;
    private ClientBalanceRepository $clientBalanceRepository;
    private ClientPasswordResetRepository $clientPasswordResetRepository;

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View Client Details'),
                'description' => __trans('Allows the staff member to view client account details and listings.'),
            ],
            'create' => [
                'type' => 'bool',
                'display_name' => __trans('Create Clients'),
                'description' => __trans('Allows the staff member to create new client accounts.'),
            ],
            'edit_profile' => [
                'type' => 'bool',
                'display_name' => __trans('Edit Client Profiles'),
                'description' => __trans('Allows the staff member to update client profile details and account settings.'),
            ],
            'impersonate_login' => [
                'type' => 'bool',
                'display_name' => __trans('Login as Client'),
                'description' => __trans('Allows the staff member to authenticate as any client account.'),
            ],
            'manage_api_keys' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Client API Keys'),
                'description' => __trans('Allows the staff member to view and generate API keys for client accounts.'),
            ],
            // ClientFence core patch: account access changes share the password permission.
            'change_password' => [
                'type' => 'bool',
                'display_name' => __trans('Change Client Passwords'),
                'description' => __trans('Allows the staff member to change client passwords, sign-in emails, account users and two-factor settings.'),
            ],
            'manage_balance' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Client Balance'),
                'description' => __trans('Allows the staff member to add or remove balance entries for client accounts.'),
            ],
            'view_login_history' => [
                'type' => 'bool',
                'display_name' => __trans('View Client Login History'),
                'description' => __trans('Allows the staff member to view client login history and IP addresses.'),
            ],
            'manage_groups' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Client Groups'),
                'description' => __trans('Allows the staff member to create, update, and delete client groups.'),
            ],
            'delete' => [
                'type' => 'bool',
                'display_name' => __trans('Delete Clients'),
                'description' => __trans('Allows the staff member to permanently remove client accounts.'),
            ],
            'bulk_delete' => [
                'type' => 'bool',
                'display_name' => __trans('Bulk Delete Clients'),
                'description' => __trans('Allows the staff member to permanently remove multiple client accounts in a single action.'),
            ],
            'export' => [
                'type' => 'bool',
                'display_name' => __trans('Export Clients'),
                'description' => __trans('Allows the staff member to export client account data.'),
            ],
            // ClientFence core patch: affiliate accounts and their money (Client/Affiliates).
            'manage_affiliates' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Affiliates'),
                'description' => __trans('Allows the staff member to activate affiliates, change their commissions, add ledger entries, assign orders and pay or decline payout requests.'),
            ],
            'manage_settings' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Client Settings'),
                'description' => __trans('Allows the staff member to manage client module settings and configuration.'),
            ],
        ];
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        $this->clientRepository = $di['em']->getRepository(Client::class);
        $this->clientGroupRepository = $di['em']->getRepository(ClientGroup::class);
        $this->clientBalanceRepository = $di['em']->getRepository(ClientBalance::class);
        $this->clientPasswordResetRepository = $di['em']->getRepository(ClientPasswordReset::class);
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getClientRepository(): ClientRepository
    {
        return $this->clientRepository;
    }

    /** ClientFence: how long an email confirmation link works. */
    public const EMAIL_CONFIRMATION_DAYS = 7;

    /**
     * ClientFence core patch: an email confirmation link confirms the address it was sent to (kept
     * in rel_type as a hash), within EMAIL_CONFIRMATION_DAYS. A link sent before the client changed
     * the email confirms nothing, so a client cannot confirm an address it does not receive mail at.
     */
    public static function emailConfirmationTag(string $email): string
    {
        return 'email:' . hash('sha256', strtolower(trim($email)));
    }

    public function approveClientEmailByHash($hash): bool
    {
        $dbal = $this->di['dbal'];
        // ClientFence core patch (0.8.9 port): address changes and one-use confirmations serialize on the client row.
        return $dbal->transactional(function () use ($dbal, $hash): bool {
            $result = $dbal->fetchAssociative('SELECT id, client_id, rel_type, created_at FROM extension_meta WHERE extension = "mod_client" AND meta_key = "confirm_email" AND meta_value = :hash', ['hash' => (string) $hash]);
            if (!$result) {
                throw new InformationException('Invalid email confirmation link');
            }
            $dbal->executeStatement('UPDATE client SET email_approved = email_approved WHERE id = :id', ['id' => $result['client_id']]);
            $email = $dbal->fetchOne('SELECT email FROM client WHERE id = :id' . \ClientFence\Doctrine\RowLock::suffix($dbal), ['id' => $result['client_id']]);
            $fresh = strtotime((string) $result['created_at']) >= time() - self::EMAIL_CONFIRMATION_DAYS * 86400;
            if (!$fresh || !is_string($email) || !hash_equals(self::emailConfirmationTag($email), (string) $result['rel_type'])) {
                throw new InformationException('This email confirmation link has expired or was sent to another email address. Ask for a new one from your profile.');
            }
            if ($dbal->executeStatement('DELETE FROM extension_meta WHERE id = :id', ['id' => $result['id']]) !== 1) {
                throw new InformationException('Invalid email confirmation link');
            }
            $dbal->executeStatement('UPDATE client SET email_approved = 1 WHERE id = :id', ['id' => $result['client_id']]);
            $this->revokeEmailConfirmations((int) $result['client_id']);

            return true;
        });
    }

    public function revokeEmailConfirmations(int $clientId): void
    {
        $this->di['dbal']->delete('extension_meta', ['extension' => 'mod_client', 'client_id' => $clientId, 'meta_key' => 'confirm_email']);
    }

    /**
     * @param string|null $email the address the link is sent to; the saved email when null. An email
     *                           change sends the link before the new address is saved, so it passes it.
     */
    public function generateEmailConfirmationLink($client_id, ?string $email = null)
    {
        $hash = strtolower((string) $this->di['tools']->generatePassword(50));
        $dbal = $this->di['dbal'];
        $dbal->transactional(function () use ($dbal, $client_id, $hash, $email): void {
            $dbal->executeStatement('UPDATE client SET email_approved = email_approved WHERE id = :id', ['id' => $client_id]);
            $email ??= (string) $dbal->fetchOne('SELECT email FROM client WHERE id = :id' . \ClientFence\Doctrine\RowLock::suffix($dbal), ['id' => $client_id]);
            $this->revokeEmailConfirmations((int) $client_id);

            $dbal->insert('extension_meta', [
                'extension' => 'mod_client',
                'client_id' => $client_id,
                'rel_type' => self::emailConfirmationTag($email),
                'meta_key' => 'confirm_email',
                'meta_value' => $hash,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        });

        // ClientFence core patch: on the client's site, as the email it goes in (ClientFence\Site::forRecord()).
        return \ClientFence\Site::within($this->di, \ClientFence\Site::forRecord($this->di, 'client', (int) $client_id), fn (): string => $this->di['tools']->url('/client/confirm-email/' . $hash));
    }

    public static function onAfterClientSignUp(\ClientFence\Event $event): bool
    {
        $di = $event->getDi();
        $params = $event->getParameters();
        $config = $di['mod_config']('client');
        $emailService = $di['mod_service']('email');

        try {
            $email = [];
            $email['to_client'] = $params['id'];
            $email['code'] = 'mod_client_signup';
            // ClientFence core patch: Google sign-up, the welcome email knows an account made with Google (ClientFence).
            $email['clientfence_google'] = \ClientFence\Mod\Client\Google::welcome($di);
            // ClientFence core patch: no confirmation link here; the sign-up sends its own, and a second link revokes this one.
            $email['require_email_confirmation'] = false;

            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $di['logger']->setChannel('email')->error('Failed to send client signup email', ['exception' => $exc->getMessage()]);
        }

        return true;
    }

    public function getSearchQuery($data, $selectStmt = null): array
    {
        // `client` also holds `pass`, `salt`, and `api_token` - reuse EXPORTABLE_COLUMNS
        // instead of `c.*` so listing never exposes them.
        $sql = $selectStmt ?? 'SELECT c.' . implode(', c.', self::EXPORTABLE_COLUMNS);
        $sql .= ' FROM client as c left join client_group as cg on c.client_group_id = cg.id';

        $search = (isset($data['search']) && !empty($data['search'])) ? $data['search'] : null;
        $client_id = (isset($data['client_id']) && !empty($data['client_id'])) ? $data['client_id'] : null;
        $group_id = (isset($data['group_id']) && !empty($data['group_id'])) ? $data['group_id'] : null;
        $id = (isset($data['id']) && !empty($data['id'])) ? $data['id'] : null;
        $status = (isset($data['status']) && !empty($data['status'])) ? $data['status'] : null;
        $name = (isset($data['name']) && !empty($data['name'])) ? $data['name'] : null;
        $company = (isset($data['company']) && !empty($data['company'])) ? $data['company'] : null;
        $email = (isset($data['email']) && !empty($data['email'])) ? $data['email'] : null;
        $created_at = (isset($data['created_at']) && !empty($data['created_at'])) ? $data['created_at'] : null;
        $date_from = (isset($data['date_from']) && !empty($data['date_from'])) ? $data['date_from'] : null;
        $date_to = (isset($data['date_to']) && !empty($data['date_to'])) ? $data['date_to'] : null;

        $where = [];
        $params = [];
        if ($id) {
            $where[] = '(c.id = :client_id OR c.aid = :alt_client_id)';
            $params[':client_id'] = $id;
            $params[':alt_client_id'] = $id;
        }

        if ($name) {
            $where[] = '(c.first_name LIKE :first_name or c.last_name LIKE :last_name )';
            $name = '%' . $name . '%';
            $params[':first_name'] = $name;
            $params[':last_name'] = $name;
        }

        if ($email) {
            $where[] = 'c.email LIKE :email';
            $params[':email'] = '%' . $email . '%';
        }

        if ($company) {
            $where[] = 'c.company LIKE :company';
            $params[':company'] = '%' . $company . '%';
        }

        if ($status) {
            $where[] = 'c.status = :status';
            $params[':status'] = $status;
        }

        if ($group_id) {
            // ClientFence core patch: every client in the group (Client/Groups.php).
            $where[] = 'EXISTS (SELECT 1 FROM client_group_members cgm WHERE cgm.client_id = c.id AND cgm.client_group_id = :group_id)';
            $params[':group_id'] = $group_id;
        }

        if ($created_at) {
            $where[] = "DATE_FORMAT(c.created_at, '%Y-%m-%d') = :created_at";
            // ClientFence core patch: an unreadable date is refused with a message (with strict types date() got false and threw a TypeError).
            $params[':created_at'] = date('Y-m-d', (strtotime((string) $created_at) ?: throw new \ClientFence\InformationException('Enter a valid date.')));
        }

        if ($date_from) {
            $where[] = 'UNIX_TIMESTAMP(c.created_at) >= :date_from';
            $params[':date_from'] = (strtotime((string) $date_from) ?: throw new \ClientFence\InformationException('Enter a valid date.'));
        }

        if ($date_to) {
            $where[] = 'UNIX_TIMESTAMP(c.created_at) <= :date_to';
            // ClientFence core patch: the to date includes that whole day (it was compared with midnight at its start).
            $params[':date_to'] = strtotime('tomorrow', (strtotime((string) $date_to) ?: throw new \ClientFence\InformationException('Enter a valid date.'))) - 1;
        }

        // smartSearch
        if ($search) {
            if (is_numeric($search)) {
                $where[] = '(c.id = :cid OR c.aid = :caid)';
                $params[':cid'] = $search;
                $params[':caid'] = $search;
            } else {
                $where[] = "(c.company LIKE :s_company OR c.first_name LIKE :s_first_name OR c.last_name LIKE :s_last_name OR c.email LIKE :s_email OR CONCAT(c.first_name,  ' ', c.last_name ) LIKE  :full_name)";
                $search = '%' . $search . '%';
                $params[':s_company'] = $search;
                $params[':s_first_name'] = $search;
                $params[':s_last_name'] = $search;
                $params[':s_email'] = $search;
                $params[':full_name'] = $search;
            }
        }

        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY c.created_at desc';

        return [$sql, $params];
    }

    public function getPairs($data)
    {
        $limit = $data['per_page'] ?? 30;
        if (!is_numeric($limit) || $limit < 1) {
            throw new InformationException('Invalid per page number');
        }

        // ClientFence core patch: the client picker keeps to the sites the staff member may view (ClientFence\Site::staffFilter()).
        return \ClientFence\Site::filtered($this->di, \ClientFence\Site::staffFilter($this->di, null), 'client', fn (): array => $this->clientRepository->getIdNamePairs($data, (int) $limit));
    }

    public function toSessionArray(Client|\Model_Client $model): array
    {
        $id = $this->getClientId($model);

        return [
            'id' => $id,
            'email' => $model instanceof Client ? $model->getEmail() : $model->email,
            'name' => $model->getFullName(),
            'role' => $model instanceof Client ? $model->getRole() : $model->role,
        ];
    }

    public function emailAlreadyRegistered($new_email, Client|\Model_Client|null $model = null): bool
    {
        // ClientFence core patch: the client's own address in other capitals is still theirs (the lookup ignores case).
        if ($model instanceof Client && strcasecmp((string) $model->getEmail(), (string) $new_email) === 0) {
            return false;
        }

        if ($model instanceof \Model_Client && strcasecmp((string) $model->email, (string) $new_email) === 0) {
            return false;
        }

        // ClientFence core patch: a client's new email is checked in their own pool of accounts, a new client's in the site's.
        if ($model === null) {
            return $this->clientAlreadyExists($new_email);
        }
        $id = $this->getClientId($model);
        $siteKey = $model instanceof \Model_Client ? $model->site : $this->di['dbal']->fetchOne('SELECT site FROM client WHERE id = ?', [$id]);

        return \ClientFence\Site::emailTakenBy($this->di, $this->di['dbal'], (string) $new_email, $model instanceof Client ? $model->getEmailScope() : (string) $model->email_scope, is_string($siteKey) ? $siteKey : null, $id) !== null;
    }

    public function canChangeCurrency(Client|\Model_Client $model, $currency = null): bool
    {
        $modelCurrency = $model instanceof Client ? $model->getCurrency() : $model->currency;
        if (!$modelCurrency) {
            return true;
        }

        if ($modelCurrency == $currency) {
            return false;
        }

        $clientId = $this->getClientId($model);
        if ($this->di['dbal']->fetchOne('SELECT 1 FROM invoice WHERE client_id = :client_id LIMIT 1', ['client_id' => $clientId])) {
            throw new InformationException('Currency cannot be changed. Client already has invoices issued.');
        }

        if ($this->di['dbal']->fetchOne('SELECT 1 FROM client_order WHERE client_id = :client_id LIMIT 1', ['client_id' => $clientId])) {
            throw new InformationException('Currency cannot be changed. Client already has orders.');
        }

        // ClientFence core patch: account credit has no currency of its own, so a change would turn EGP 500 into USD 500.
        if ($this->di['dbal']->fetchOne('SELECT 1 FROM client_balance WHERE client_id = :client_id LIMIT 1', ['client_id' => $clientId])) {
            throw new InformationException('Currency cannot be changed. Client already has account credit.');
        }

        // ClientFence core patch: affiliate amounts are in the client's currency (Client/Affiliates/Affiliates.php).
        if ($this->di['dbal']->fetchOne('SELECT 1 FROM client_affiliate_entry e JOIN client_affiliate a ON a.id = e.affiliate_id WHERE a.client_id = :client_id LIMIT 1', ['client_id' => $clientId])) {
            throw new InformationException('Currency cannot be changed. Client already has affiliate earnings.');
        }

        return true;
    }

    public function addFunds(Client|\Model_Client $client, $amount, $description, array $data = []): bool
    {
        $currency = $client instanceof Client ? $client->getCurrency() : $client->currency;
        if (!$currency) {
            throw new InformationException('You must define the client\'s currency before adding funds.');
        }

        if (!is_numeric($amount)) {
            throw new InformationException('Funds amount is invalid');
        }

        if (empty($description)) {
            throw new InformationException('Funds description is invalid');
        }

        $credit = new ClientBalance();
        $credit->setClientId($this->getClientId($client));
        $credit->setType($data['type'] ?? 'gift');
        $credit->setRelId(isset($data['rel_id']) ? (string) $data['rel_id'] : null);
        $credit->setDescription($description);
        $credit->setAmount((string) $amount);

        $this->di['em']->persist($credit);
        $this->di['em']->flush();
        // ClientFence core patch: the client's bell says credit was added (staff, a deposit, an upgrade refund).
        if ((float) $amount > 0) {
            \ClientFence\Mod\Clientfence\Notifications::client($this->di, $this->getClientId($client), 'credit_added', ['amount' => number_format((float) $amount, 2) . ' ' . $currency], 'client/balance');
        }

        return true;
    }

    // ClientFence core patch: a gateway payment is credited once, also when a retry of its notice follows a first try that failed after crediting it.
    public static function hasGatewayCredit(\Doctrine\DBAL\Connection $dbal, string $type, string $paymentId): bool
    {
        return (bool) $dbal->fetchOne('SELECT id FROM client_balance WHERE type = ? AND rel_id = ? LIMIT 1', [$type, $paymentId]);
    }

    public function getExpiredPasswordReminders()
    {
        $expireAfterHours = 2;
        $cutoff = new \DateTime("-{$expireAfterHours} hours");

        return $this->clientPasswordResetRepository->findExpiredBefore($cutoff);
    }

    public function getHistorySearchQuery($data): array
    {
        // ClientFence core patch: the authorized user of a sign-in (Clientfence/SignInHistory.php).
        // An account owner's sign-in acting in another account (CF-474) shows that owner's email.
        $q = 'SELECT ach.*, c.first_name, c.last_name, c.email, COALESCE(cuo.email, cu.email) AS user_email
              FROM activity_client_history as ach
                LEFT JOIN client as c on ach.client_id = c.id
                LEFT JOIN client_user as cu on cu.id = ach.user_id
                LEFT JOIN client as cuo on cuo.id = cu.own_client_id ';

        $id = $data['id'] ?? null;
        $search = $data['search'] ?? null;
        $client_id = $data['client_id'] ?? null;
        $ip = $data['ip'] ?? null;
        $date_from = $data['date_from'] ?? null;
        $date_to = $data['date_to'] ?? null;

        // ClientFence core patch: limit this list to clients on the staff member's sites.
        $site = \ClientFence\Site::staffSql($this->getDi(), 'client', 'c');
        $where = $site === null ? [] : ['c.id IS NOT NULL AND ' . $site];
        $params = [];

        if ($id !== null && $id !== '') {
            $where[] = 'ach.id = :event_id';
            $params[':event_id'] = (int) $id;
        }

        if ($search) {
            $where[] = '(c.first_name LIKE :first_name OR c.last_name LIKE :last_name OR c.email LIKE :email OR c.id LIKE :id)';
            $params[':first_name'] = '%' . $search . '%';
            $params[':last_name'] = '%' . $search . '%';
            $params[':email'] = '%' . $search . '%';
            $params[':id'] = $search;
        }

        if ($client_id) {
            $where[] = 'ach.client_id = :client_id';
            $params[':client_id'] = $client_id;
        }

        if ($ip !== null && $ip !== '') {
            $where[] = 'ach.ip LIKE :ip';
            $params[':ip'] = '%' . $ip . '%';
        }

        if ($date_from !== null && $date_from !== '') {
            $where[] = 'ach.created_at >= :date_from';
            $params[':date_from'] = date('Y-m-d 00:00:00', (strtotime((string) $date_from) ?: throw new \ClientFence\InformationException('Enter a valid date.')));
        }

        if ($date_to !== null && $date_to !== '') {
            $where[] = 'ach.created_at <= :date_to';
            $params[':date_to'] = date('Y-m-d 23:59:59', (strtotime((string) $date_to) ?: throw new \ClientFence\InformationException('Enter a valid date.')));
        }

        if (!empty($where)) {
            $q .= ' WHERE ' . implode(' AND ', $where);
        }

        $q .= ' ORDER BY ach.id desc';

        return [$q, $params];
    }

    public function counter(): array
    {
        // ClientFence core patch: the counts keep to the sites the staff member may view (ClientFence\Site::staffSql()).
        $counts = $this->clientRepository->getStatusCounts(\ClientFence\Site::staffSql($this->di, 'client', 'client'));

        return [
            'total' => array_sum($counts),
            Client::ACTIVE => $counts['active'],
            Client::SUSPENDED => $counts['suspended'],
            Client::CANCELED => $counts['canceled'],
            Client::INACTIVE => $counts['inactive'],
        ];
    }

    public function getGroupPairs()
    {
        return $this->clientGroupRepository->getIdTitlePairs();
    }

    public function clientAlreadyExists($email): bool
    {
        // ClientFence core patch: a sign-up looks in the pool of accounts of the site it is made on.
        $site = \ClientFence\Site::current($this->di);

        return \ClientFence\Site::emailTakenBy($this->di, $this->di['dbal'], (string) $email, \ClientFence\Site::emailScope($this->di, $site), $site->key) !== null;
    }

    public function getByLoginDetails($email, $password): ?object
    {
        // ClientFence core patch: Inactive clients sign in as Active ones.
        return $this->clientRepository->findOneBy(['email' => $email, 'pass' => $password, 'status' => Client::OPEN]);
    }

    public function toApiArray(Client|\Model_Client $model, $deep = false, $identity = null, bool $includeSensitive = false): array
    {
        if ($model instanceof Client) {
            return $this->toClientApiArray($model, null, $deep, $identity, $includeSensitive);
        }

        $client = $this->clientRepository->find((int) $model->id);
        if ($client instanceof Client) {
            return $this->toClientApiArray($client, $model, $deep, $identity, $includeSensitive);
        }

        return $this->toLegacyClientApiArray($model, $deep, $identity, $includeSensitive);
    }

    public function toClientApiArray(Client $client, Client|\Model_Client|null $model = null, bool $deep = false, $identity = null, bool $includeSensitive = false): array
    {
        $isAdmin = $this->isAdminIdentity($identity);
        $isSelf = $this->isClientIdentity($identity) && $this->getIdentityId($identity) === $client->getId();
        $details = $client->toApiArray($isAdmin ? $identity : null);

        if ($isAdmin || $isSelf) {
            $details['billing_email'] = $model instanceof Client ? $model->getBillingEmail() : $client->getBillingEmail();
            // ClientFence (GitHub #31): the client's purchase order number, for staff and the client.
            $details['po_number'] = $model instanceof Client ? $model->getPoNumber() : $client->getPoNumber();
        }

        if ($deep) {
            // ClientFence core patch: the credit the client can spend (WHMCS); part payments wait on their invoices.
            $details['balance'] = round($this->getClientBalanceFromEntity($client) - $this->di['mod_service']('Invoice')->getReservedCredit((int) $client->getId()), 2);
        }

        if ($isAdmin) {
            $details['group'] = null;

            if ($client->getClientGroupId()) {
                $group = $this->clientGroupRepository->find($client->getClientGroupId());
                if ($group instanceof ClientGroup) {
                    $details['group'] = $group->getTitle();
                    $details['client_group'] = [
                        'id' => $group->getId(),
                        'title' => $group->getTitle(),
                    ];
                }
            }
            // ClientFence core patch: all the client's groups (Client/Groups.php); group_id and client_group stay the first one.
            $details['group_ids'] = Groups::ids($this->di, (int) $client->getId());
            // ClientFence core patch: staff see Password custom fields in clear; they are stored encrypted (Client/CustomFields.php).
            $details = $this->staffCustomValues($details, $identity);

            if ($includeSensitive) {
                $details['api_token'] = $client->getApiToken();
            }
        } else {
            // ClientFence core patch: WHMCS custom client fields: admin only ones stay with staff, a saved password is masked (Client/CustomFields.php).
            $details += CustomFields::clientValues($this->di['mod_config']('client'), CustomFields::values($client));
        }

        return $details;
    }

    /**
     * ClientFence core patch: Password custom fields in clear only for staff who may view clients; others (a
     * support-only member reading a ticket) get them masked. The identity the array is made for is checked, not
     * the session: a payment webhook serializes as the system admin with nobody signed in.
     *
     * @param array<string, mixed> $details
     *
     * @return array<string, mixed>
     */
    private function staffCustomValues(array $details, mixed $identity): array
    {
        $config = $this->di['mod_config']('client');
        $admin = $identity instanceof \Model_Admin ? $identity : $this->di['db']->load('Admin', (int) $this->getIdentityId($identity));

        return $admin instanceof \Model_Admin && $this->di['mod_service']('Staff')->hasPermission($admin, 'client', 'view')
            ? CustomFields::staffValues($this->di, $config, $details)
            : CustomFields::maskPasswords($config, $details);
    }

    public function getClientBalance(Client|\Model_Client $c): float
    {
        return $this->clientBalanceRepository->getClientBalanceSum($this->getClientId($c));
    }

    private function getClientBalanceFromEntity(Client $client): float
    {
        return $this->clientBalanceRepository->getClientBalanceSum((int) $client->getId());
    }

    private function getClientId(Client|\Model_Client $client): int
    {
        return (int) ($client instanceof Client ? $client->getId() : $client->id);
    }

    private function getIdentityId(mixed $identity): ?int
    {
        if ($identity instanceof Client || $identity instanceof Admin) {
            return $identity->getId();
        }

        if ($identity instanceof \Model_Client || $identity instanceof \Model_Admin) {
            return (int) $identity->id;
        }

        return null;
    }

    private function isAdminIdentity(mixed $identity): bool
    {
        return $identity instanceof Admin || $identity instanceof \Model_Admin;
    }

    private function isClientIdentity(mixed $identity): bool
    {
        return $identity instanceof Client || $identity instanceof \Model_Client;
    }

    private function toLegacyClientApiArray(\Model_Client $client, bool $deep, mixed $identity, bool $includeSensitive): array
    {
        $details = [
            'id' => $client->id,
            'email' => $client->email,
            'email_approved' => $client->email_approved,
            'type' => $client->type,
            'company' => $client->company,
            'company_vat' => $client->company_vat,
            'company_number' => $client->company_number,
            'first_name' => $client->first_name,
            'last_name' => $client->last_name,
            'gender' => $client->gender,
            'birthday' => $client->birthday,
            'phone_cc' => $client->phone_cc,
            'phone' => $client->phone,
            'address_1' => $client->address_1,
            'address_2' => $client->address_2,
            'city' => $client->city,
            'state' => $client->state,
            'postcode' => $client->postcode,
            'country' => $client->country,
            'currency' => $client->currency,
            'lang' => $client->lang,
            'timezone' => $client->timezone,
        ];

        $isAdmin = $this->isAdminIdentity($identity);
        $isSelf = $this->isClientIdentity($identity) && $this->getIdentityId($identity) === (int) $client->id;
        if ($isAdmin || $isSelf) {
            $details['billing_email'] = $client->billing_email;
            $details['po_number'] = $client->po_number;
        }

        if ($deep) {
            $details['balance'] = round($this->getClientBalance($client) - $this->di['mod_service']('Invoice')->getReservedCredit((int) $client->id), 2);
        }

        if ($isAdmin) {
            for ($i = 1; $i <= 20; ++$i) {
                $field = 'custom_' . $i;
                $details[$field] = $client->{$field};
            }
            $details = $this->staffCustomValues($details, $identity);

            $group = $this->di['db']->load('ClientGroup', $client->client_group_id);
            $details += [
                'aid' => $client->aid,
                'group_id' => $client->client_group_id,
                'auth_type' => $client->auth_type,
                'notes' => $client->notes,
                'status' => $client->status,
                'tax_exempt' => $client->tax_exempt,
                // ClientFence core patch: the WHMCS client profile options (Entity\Client::PROFILE_OPTIONS).
                'overdue_notices' => (bool) $client->overdue_notices,
                'separate_invoices' => (bool) $client->separate_invoices,
                'auto_charge' => (bool) $client->auto_charge,
                'allow_sso' => (bool) $client->allow_sso,
                'status_update' => (bool) $client->status_update,
                'ip' => $client->ip,
                'group' => $group ? $group->title : null,
                'created_at' => $client->created_at,
                'updated_at' => $client->updated_at,
            ];

            if ($includeSensitive) {
                $details['api_token'] = $client->api_token;
            }
        } else {
            $details += CustomFields::clientValues($this->di['mod_config']('client'), CustomFields::values($client));
        }

        return $details;
    }

    private function getLegacyClient(int $clientId): \Model_Client
    {
        $client = $this->di['db']->getExistingModelById('Client', $clientId);
        if (!$client instanceof \Model_Client) {
            throw new \ClientFence\Exception('Client compatibility model not found');
        }

        return $client;
    }

    public function get($data)
    {
        if (!isset($data['id']) && !isset($data['email'])) {
            throw new InformationException('Client ID or email is required');
        }

        $client = null;
        if (isset($data['id'])) {
            $client = $this->clientRepository->find((int) $data['id']);
        }

        if (!$client instanceof Client && isset($data['email'])) {
            $client = $this->clientRepository->findOneByEmail($data['email']);
        }

        if (!$client instanceof Client) {
            throw new InformationException('Client not found');
        }

        return $client;
    }

    public function isClientTaxable(Client|\Model_Client $model): bool
    {
        $systemService = $this->di['mod_service']('system');
        // ClientFence core patch: a site's own tax policy replaces "Enable tax" (Invoice\ServiceTax::siteSettings()).
        $site = \ClientFence\Mod\Invoice\ServiceTax::siteSettings($this->di, (int) ($model instanceof Client ? $model->getId() : $model->id));

        if (!($site['enabled'] ?? $systemService->getParamValue('tax_enabled', false))) {
            return false;
        }

        $taxExempt = $model instanceof Client ? $model->isTaxExempt() : (bool) $model->tax_exempt;
        if ($taxExempt) {
            return false;
        }

        return true;
    }

    public function createGroup(array $data): int
    {
        $group = new ClientGroup();
        $group->setTitle($data['title']);

        $this->di['em']->persist($group);
        $this->di['em']->flush();

        $this->di['logger']->info('Created new client group #%s', $group->getId());

        return (int) $group->getId();
    }

    public function deleteGroup(ClientGroup $model): bool
    {
        // ClientFence core patch: any client in the group (Client/Groups.php).
        if ($this->di['dbal']->fetchOne('SELECT 1 FROM client_group_members WHERE client_group_id = ?', [$model->getId()])) {
            throw new \ClientFence\Exception('Cannot remove groups with clients');
        }

        $group = $this->clientGroupRepository->find((int) $model->getId());
        if ($group instanceof ClientGroup) {
            $this->di['em']->remove($group);
            $this->di['em']->flush();
        }
        $this->di['logger']->info('Removed client group #%s', $model->getId());

        return true;
    }

    private function createClient(array $data): Client
    {
        $password = $data['password'] ?? $this->di['tools']->generatePassword(32, true);

        $client = new Client();
        $client->setAuthType($data['auth_type'] ?? null);
        $client->setEmail(strtolower(trim((string) ($data['email'] ?? null))));
        // ClientFence core patch: a new client is in the pool of accounts of the site it is made on.
        $client->setEmailScope(\ClientFence\Site::emailScope($this->di));
        $billingEmail = trim((string) ($data['billing_email'] ?? ''));
        $client->setBillingEmail($billingEmail !== '' ? strtolower($billingEmail) : null);
        $client->setFirstName(ucwords((string) ($data['first_name'] ?? null)));
        $client->setPass($this->di['password']->hashIt($password));

        $system = $this->di['mod']('system');
        $systemCfg = $system->getConfig();

        $phoneCC = $data['phone_cc'] ?? null;
        if (!empty($phoneCC)) {
            $client->setPhoneCc((string) Tools::validatePhoneCC($phoneCC));
        }

        $phone = $data['phone'] ?? null;
        if (!empty($phone) && is_string($phone)) {
            $client->setPhone(Tools::validatePhoneNumber($phone));
        }

        $client->setAid($data['aid'] ?? null);
        $client->setLastName($data['last_name'] ?? null);
        $client->setStatus($data['status'] ?? Client::ACTIVE);
        $client->setGender($data['gender'] ?? null);
        $birthday = $data['birthday'] ?? null;
        if ($birthday) {
            $client->setBirthday(new \DateTime($birthday));
        }
        $client->setCompany($data['company'] ?? null);
        $client->setCompanyVat($data['company_vat'] ?? null);
        $client->setCompanyNumber($data['company_number'] ?? null);
        $client->setType($data['type'] ?? null);
        $client->setAddress1($data['address_1'] ?? null);
        $client->setAddress2($data['address_2'] ?? null);
        $client->setCity($data['city'] ?? null);
        $client->setState($data['state'] ?? null);
        $client->setPostcode($data['postcode'] ?? null);
        $country = !empty($data['country']) ? $data['country'] : (!empty($systemCfg['default_country']) ? $systemCfg['default_country'] : null);
        if ($country !== null && !Countries::exists($country)) {
            throw new InformationException('Invalid country code: :code', [':code' => $country]);
        }
        $client->setCountry($country);
        $client->setNotes($data['notes'] ?? null);
        $client->setLang($data['lang'] ?? null);
        if ($client->getLang() !== null && $client->getLang() !== '' && !Locales::exists($client->getLang())) {
            throw new InformationException('Invalid locale code: :code', [':code' => $client->getLang()]);
        }
        $client->setTimezone(i18n::validateTimezone($data['timezone'] ?? null));
        // ClientFence core patch: the New client form's empty choice is no currency, not '' (forum #201: the balance showed "¤0.00").
        $client->setCurrency(($data['currency'] ?? null) ?: null);

        $client->setCustom1($data['custom_1'] ?? null);
        $client->setCustom2($data['custom_2'] ?? null);
        $client->setCustom3($data['custom_3'] ?? null);
        $client->setCustom4($data['custom_4'] ?? null);
        $client->setCustom5($data['custom_5'] ?? null);
        $client->setCustom6($data['custom_6'] ?? null);
        $client->setCustom7($data['custom_7'] ?? null);
        $client->setCustom8($data['custom_8'] ?? null);
        $client->setCustom9($data['custom_9'] ?? null);
        $client->setCustom10($data['custom_10'] ?? null);
        $client->setCustom11($data['custom_11'] ?? null);
        $client->setCustom12($data['custom_12'] ?? null);
        $client->setCustom13($data['custom_13'] ?? null);
        $client->setCustom14($data['custom_14'] ?? null);
        $client->setCustom15($data['custom_15'] ?? null);
        $client->setCustom16($data['custom_16'] ?? null);
        $client->setCustom17($data['custom_17'] ?? null);
        $client->setCustom18($data['custom_18'] ?? null);
        $client->setCustom19($data['custom_19'] ?? null);
        $client->setCustom20($data['custom_20'] ?? null);

        $client->setIp($data['ip'] ?? null);

        $createdAt = $data['created_at'] ?? null;
        if (!empty($createdAt)) {
            $client->setCreatedAt(new \DateTime((string) $createdAt));
        }
        // ClientFence core patch: EU VAT numbers are checked with VIES and set the tax exemption (Invoice/EuVat.php).
        \ClientFence\Mod\Invoice\EuVat::apply($this->di, $client, null, null, false);

        return $client;
    }

    public function adminCreateClient(array $data): int
    {
        $eventParams = $data;
        unset($eventParams['password'], $eventParams['password_confirm']);
        $this->di['events_manager']->fire(['event' => 'onBeforeAdminCreateClient', 'params' => $eventParams]);
        // ClientFence core patch: a client can be in several groups (group_ids, Client/Groups.php); group_id alone is one.
        $groupIds = Groups::valid($this->di, (array) ($data['group_ids'] ?? [$data['group_id'] ?? null]));
        // ClientFence core patch: a client made by staff on the primary site gets the default currency (forum #201); one
        // made on another site (onKey()) gets none, so its first order or invoice picks it on that site.
        if (empty($data['currency']) && \ClientFence\Site::current($this->di)->key === null) {
            $data['currency'] = $this->di['mod_service']('currency')->getCurrencyRepository()->findDefault()?->getCode();
        }
        $client = $this->createClient($data);
        $client->setClientGroupId($groupIds[0] ?? null);
        $this->di['em']->persist($client);
        $this->di['em']->flush();
        Groups::set($this->di, (int) $client->getId(), $groupIds);
        if (Tools::normalizeBoolean($data['send_welcome_email'] ?? true, true)) {
            $this->sendAdminCreatedWelcomeEmailForClient($client);
        }
        $this->di['events_manager']->fire(['event' => 'onAfterAdminCreateClient', 'params' => ['id' => $client->getId()]]);
        $this->di['logger']->info('Created new client #%s', $client->getId());

        return (int) $client->getId();
    }

    // ClientFence core patch: prepare every sign-up before the email existence branch can disclose validation differences.
    public function prepareGuestClient(array $data): Client
    {
        $event_params = $data;
        $event_params['ip'] = $this->di['request']->getClientIp();
        unset($event_params['password'], $event_params['password_confirm']);
        $this->di['events_manager']->fire(['event' => 'onBeforeClientSignUp', 'params' => $event_params]);

        $allowedFields = [
            'email', 'first_name', 'last_name', 'password',
            'phone', 'phone_cc', 'gender', 'birthday',
            'company', 'company_vat', 'company_number', 'type',
            'address_1', 'address_2', 'city', 'state', 'postcode', 'country',
            'lang', 'timezone',
            'custom_1', 'custom_2', 'custom_3', 'custom_4', 'custom_5',
            'custom_6', 'custom_7', 'custom_8', 'custom_9', 'custom_10',
            'custom_11', 'custom_12', 'custom_13', 'custom_14', 'custom_15',
            'custom_16', 'custom_17', 'custom_18', 'custom_19', 'custom_20',
        ];

        $safeData = [
            'ip' => $this->di['request']->getClientIp(),
            'status' => Client::ACTIVE,
        ];
        // ClientFence core patch: a sign-up sets only the custom fields on the order form, checked (Client/CustomFields.php).
        $data = CustomFields::input($this->di['mod_config']('client'), $data, CustomFields::SIGNUP, [], false, $this->di);
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $data)) {
                $safeData[$field] = $data[$field];
            }
        }
        // ClientFence core patch: a new client keeps the language of the page they signed up on, for their emails (WHMCS).
        if (empty($safeData['lang'])) {
            $safeData['lang'] = i18n::getActiveLocale($this->di['request']);
        }

        return $this->createClient($safeData);
    }

    /** ClientFence core patch: `$extra` are the answers to a module's own sign-up fields (slot client.page.signup.form.fields), for its onAfterClientSignUp. */
    public function guestCreateClient(array|Client $data, array $extra = [])
    {
        $client = $data instanceof Client ? $data : $this->prepareGuestClient($data);
        $this->di['em']->persist($client);
        $this->di['em']->flush();

        $event_params = [
            'id' => $client->getId(),
            'email' => $client->getEmail(),
            'first_name' => $client->getFirstName(),
            'last_name' => $client->getLastName(),
            'ip' => $client->getIp(),
            'extra' => $extra,
        ];
        $this->di['events_manager']->fire(['event' => 'onAfterClientSignUp', 'params' => $event_params]);
        $this->di['logger']->info('Client #%s signed up', $client->getId());
        // ClientFence core patch: a new client refused marketing email (Privacy.php). After the event, so that modules know the client by then.
        if (Privacy::asksAtSignup($this->di) && Tools::normalizeBoolean($extra['marketing_optout'] ?? false)) {
            Privacy::setOptOut($this->di, (int) $client->getId(), true, 'signup');
        }

        return $client;
    }

    public function createPasswordResetRequestForClient(Client|\Model_Client $client): string
    {
        $clientId = $this->getClientId($client);
        $clientIp = $client instanceof Client ? $client->getIp() : $client->ip;

        $requestIp = null;
        if (isset($this->di['request']) && is_object($this->di['request']) && method_exists($this->di['request'], 'getClientIp')) {
            $requestIp = $this->di['request']->getClientIp();
        }

        $hash = hash('sha256', random_bytes(32));
        // ClientFence core patch (0.8.9 port): legacy callers use the same transactional reset issuance.
        $entity = $client instanceof Client ? $client : $this->clientRepository->find($clientId);
        $this->clientPasswordResetRepository->createRequest($entity, $hash, $requestIp ?? $clientIp);

        return $hash;
    }

    public function sendPasswordResetRequestEmailForClient(Client|\Model_Client $client, string $hash, bool $sendNow = true): void
    {
        $clientId = $this->getClientId($client);

        $email = [
            'to_client' => $clientId,
            'code' => 'mod_client_password_reset_request',
            'hash' => $hash,
            'send_now' => $sendNow,
        ];

        $emailService = $this->di['mod_service']('email');
        $emailService->sendTemplate($email);
    }

    public function sendAdminCreatedWelcomeEmailForClient(Client|\Model_Client $client): void
    {
        try {
            $clientId = $this->getClientId($client);

            $email = [];
            $email['to_client'] = $clientId;
            $email['code'] = 'mod_client_signup_admin';
            $email['hash'] = $this->createPasswordResetRequestForClient($client);
            $email['send_now'] = true;
            // Customized copies may still test it; false hides their old link (the confirmation is its own email).
            $email['require_email_confirmation'] = false;

            $emailService = $this->di['mod_service']('email');
            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $this->di['logger']->setChannel('email')->error('Failed to send client welcome email', ['exception' => $exc->getMessage()]);
        }
        $this->sendRequiredEmailConfirmation($client);
    }

    /**
     * ClientFence core patch: a client made by staff gets the separate confirmation email, as in WHMCS (forum #199),
     * when the setting asks for one and the address is not confirmed yet.
     */
    public function sendRequiredEmailConfirmation(Client|\Model_Client $client): void
    {
        $approved = $client instanceof Client ? $client->getEmailApproved() : $client->email_approved;
        if (!$approved && ($this->di['mod_config']('client')['require_email_confirmation'] ?? false)) {
            $this->sendEmailConfirmationForClient($client);
        }
    }

    // ClientFence core patch: aggregate invoice lines before statuses so a multi-line invoice is counted once.
    public function summary(int $clientId): array
    {
        $db = $this->di['dbal'];
        $client = $db->fetchAssociative('SELECT currency FROM client WHERE id = ?', [$clientId]);
        if ($client === false) {
            throw new InformationException('Client not found');
        }
        // ClientFence core patch: a shared client's figures count the records of the staff member's sites only (ClientFence\Site::staffSql()).
        $site = fn (string $type, string $alias): string => ($sql = \ClientFence\Site::staffSql($this->di, $type, $alias)) === null ? '' : ' AND ' . $sql;
        $invoices = $db->fetchAllAssociative(
            "SELECT CASE WHEN i.status = 'canceled' THEN 'cancelled'
                         WHEN i.status = 'unpaid' AND i.approved = 0 THEN 'draft' ELSE i.status END AS status,
                    COUNT(*) AS count,
                    COALESCE(SUM(COALESCE(li.subtotal, 0) + CASE WHEN CAST(i.taxrate AS DECIMAL(20,10)) > 0
                        THEN ROUND(CAST(COALESCE(li.taxable, 0) AS DECIMAL(20,2)) * CAST(i.taxrate AS DECIMAL(20,10)) / 100, 2) + CAST(i.tax_adjust AS DECIMAL(20,2)) ELSE 0 END), 0) AS total
               FROM invoice i
               LEFT JOIN (SELECT ii.invoice_id, SUM(ii.price * ii.quantity) AS subtotal,
                                 SUM(CASE WHEN ii.taxed <> 0 THEN ii.price * ii.quantity ELSE 0 END) AS taxable
                            FROM invoice_item ii JOIN invoice ci ON ci.id = ii.invoice_id
                           WHERE ci.client_id = ? GROUP BY ii.invoice_id) li ON li.invoice_id = i.id
              WHERE i.client_id = ? AND i.currency = ?" . $site('invoice', 'i') . "
                AND NOT (i.status = 'refunded' AND COALESCE(li.subtotal, 0) < 0)"
            // ClientFence core patch (CF-182): nor an unpaid Mass Pay invoice: the invoices it lists are counted (Invoice/MassPay.php).
            . " AND NOT (i.status = 'unpaid' AND " . \ClientFence\Mod\Invoice\MassPay::sql('i.id') . ') GROUP BY 1',
            [$clientId, $clientId, $client['currency']]
        );
        $invoices = array_replace(array_fill_keys(['paid', 'unpaid', 'draft', 'cancelled', 'refunded'], ['count' => 0, 'total' => 0.0]), array_column(array_map(
            static fn (array $row): array => ['status' => $row['status'], 'figures' => ['count' => (int) $row['count'], 'total' => round((float) $row['total'], 2)]],
            $invoices
        ), 'figures', 'status'));
        $services = $db->fetchAllAssociative(
            "SELECT service_type AS type,
                    SUM(CASE WHEN status = 'active' AND (group_master = 1 OR group_id IS NULL) THEN 1 ELSE 0 END) AS active,
                    SUM(CASE WHEN group_master = 1 OR group_id IS NULL THEN 1 ELSE 0 END) AS total,
                    SUM(CASE WHEN (group_master = 0 OR group_master IS NULL) AND group_id IS NOT NULL THEN 1 ELSE 0 END) AS addons
               FROM client_order WHERE client_id = ?" . $site('order', 'client_order') . ' GROUP BY service_type',
            [$clientId]
        );
        // ClientFence core patch: the active services' amount a year by type, and what renews within 30 days (client page).
        $recurring = [];
        $renewing = ['count' => 0, 'total' => 0.0];
        $soon = date('Y-m-d H:i:s', strtotime('+30 days'));
        foreach ($db->fetchAllAssociative(
            "SELECT id, service_type, price, quantity, period, expires_at FROM client_order
              WHERE client_id = ? AND status = 'active' AND currency = ? AND period IS NOT NULL AND period <> ''" . $site('order', 'client_order'),
            [$clientId, $client['currency']]
        ) as $row) {
            $amount = (float) $row['price'] * (int) $row['quantity'];
            $yearly = $amount * 12 / (new \ClientFence\Period($row['period']))->getMonths();
            $renews = true;
            // ClientFence core patch (CF-477): a domain renews at what its next renewal invoice bills (Invoice\Service::domainRenewal()), not its order price; one that does not renew adds nothing.
            if ($row['service_type'] === 'domain') {
                $order = $this->di['db']->load('ClientOrder', (int) $row['id']);
                $renewal = $order instanceof \Model_ClientOrder ? $this->di['mod_service']('Invoice')->domainRenewal($order) : null;
                $amount = (float) ($renewal['amount'] ?? 0);
                $renews = $renewal !== null;
                $yearly = $renews ? $amount / max(1, $renewal['years']) : 0.0;
            }
            $recurring[$row['service_type']] = ($recurring[$row['service_type']] ?? 0.0) + $yearly;
            if ($row['expires_at'] !== null && $row['expires_at'] <= $soon && $renews) {
                ++$renewing['count'];
                $renewing['total'] += $amount;
            }
        }

        // ClientFence core patch: each service type with its translated name, as on the product pages (client page).
        $types = $this->di['mod_service']('product')->getTypes();

        return [
            'currency' => $client['currency'],
            'recurring' => array_map(static fn (float $amount): float => round($amount, 2), $recurring),
            'renewing' => ['count' => $renewing['count'], 'total' => round($renewing['total'], 2)],
            'invoices' => $invoices,
            'gross_revenue' => $invoices['paid']['total'],
            'credit_balance' => $this->di['mod_service']('Invoice')->getFreeCredit($clientId),
            'services' => array_column(array_map(static fn (array $row): array => ['type' => $row['type'], 'title' => $types[$row['type']] ?? ucfirst((string) $row['type']), 'active' => (int) $row['active'], 'total' => (int) $row['total']], $services), null, 'type'),
            'addon_count' => (int) array_sum(array_column($services, 'addons')),
            'open_quotes' => (int) $db->fetchOne('SELECT COUNT(*) FROM invoice_quote WHERE client_id = ? AND stage IN (?, ?, ?)' . $site('quote', 'invoice_quote'), [$clientId, ...\ClientFence\Mod\Invoice\Quotes::OPEN_STAGES]),
            'open_tickets' => (int) $db->fetchOne("SELECT COUNT(*) FROM support_ticket WHERE client_id = ? AND status <> 'closed'" . $site('ticket', 'support_ticket'), [$clientId]),
        ];
    }

    public function close(Client $client): int
    {
        $orders = $this->di['em']->getRepository(\ClientFence\Mod\Order\Entity\Order::class)->findBy(
            ['clientId' => $client->getId(), 'status' => ['active', 'suspended']],
            ['groupMaster' => 'DESC']
        );
        $orderService = $this->di['mod_service']('Order');
        foreach ($orders as $order) {
            if (in_array($order->getStatus(), ['active', 'suspended'], true)) {
                $orderService->cancelFromOrder($order);
            }
        }
        $wasActive = in_array($client->getStatus(), Client::OPEN, true);
        $client->setStatus(Client::CANCELED);
        $client->setApiToken(null);
        $client->setUpdatedAt(new \DateTime());
        $this->di['em']->flush();
        if ($wasActive) {
            $this->di['mod_service']('Profile')->invalidateSessions('client', (int) $client->getId());
        }

        return count($orders);
    }

    public function remove(Client|\Model_Client $model): void
    {
        $clientId = $this->getClientId($model);
        $legacyClient = $model instanceof \Model_Client ? $model : $this->getLegacyClient($clientId);
        $entityManager = $this->di['em'];
        $connection = $entityManager->getConnection();

        $entityManager->beginTransaction();

        try {
            $service = $this->di['mod_service']('Order');
            $service->rmByClient($legacyClient);
            $service = $this->di['mod_service']('Invoice');
            $service->rmByClient($legacyClient);
            $service = $this->di['mod_service']('Support');
            $service->rmByClient($legacyClient);
            $service = $this->di['mod_service']('Client', 'Balance');
            $service->rmByClient($model);

            $connection->executeStatement('DELETE FROM activity_client_history WHERE client_id = :id', ['id' => $clientId]);

            $service = $this->di['mod_service']('Email');
            $service->rmByClient($legacyClient);
            $service = $this->di['mod_service']('Activity');
            $service->rmByClient($legacyClient);

            $resetRecords = $this->clientPasswordResetRepository->findBy(['clientId' => $clientId]);
            foreach ($resetRecords as $resetRecord) {
                $entityManager->remove($resetRecord);
            }

            $query = $connection->createQueryBuilder();
            $query
                ->delete('extension_meta')
                ->where('client_id = :id')
                ->setParameter('id', $clientId);
            $query->executeStatement();

            $connection->delete('client_note', ['client_id' => $clientId]);
            // ClientFence core patch: the client's group list (Client/Groups.php).
            $connection->delete('client_group_members', ['client_id' => $clientId]);
            Files::forgetClient($connection, $clientId, $this->di['filesystem']);
            // ClientFence core patch: the client's ID documents go with it (IdDocuments.php).
            IdDocuments::forgetClient($connection, $clientId, $this->di['filesystem']);
            // ClientFence core patch: the client's order holds go with its orders (Order/Holds.php).
            $connection->delete('client_order_hold', ['client_id' => $clientId]);
            // ClientFence core patch: affiliate records of the client (Client/Affiliates/Affiliates.php).
            Affiliates\Affiliates::clientRemoved($connection, $clientId);
            // ClientFence core patch: and its quotes, support PIN, marketing opt-out and saved gateway customers (they were left behind).
            \ClientFence\Mod\Invoice\Quotes::forgetClient($connection, $clientId);
            foreach (['client_support_pin', 'client_marketing_optout', 'pay_gateway_customer'] as $table) {
                $connection->delete($table, ['client_id' => $clientId]);
            }

            $client = $model instanceof Client ? $model : $this->clientRepository->find($clientId);
            if ($client instanceof Client) {
                $entityManager->remove($client);
            }

            $entityManager->flush();
            $entityManager->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $entityManager->rollback();
            }

            throw $exception;
        }
    }

    /**
     * ClientFence core patch: the one Active or Inactive client a sign-in or password reset on the site the browser is on
     * may pick by this email (ClientFence\Site::emailAccounts()); null for none, and for more than one (no guess).
     */
    public function accountForSignIn(string $email): ?int
    {
        $rows = \ClientFence\Site::emailAccounts($this->di, $this->di['dbal']->fetchAllAssociative('SELECT id, email_scope, site FROM client WHERE email = ? AND status IN (?, ?)', [$email, ...Client::OPEN]));

        return count($rows) === 1 ? (int) $rows[0]['id'] : null;
    }

    public function authorizeClient($email, $plainTextPassword): ?Client
    {
        // The shared authorization service still reads the legacy bean fields directly.
        // Keep that boundary until the identity/authentication slice migrates as well.
        // ClientFence core patch: Inactive clients sign in as Active ones.
        // ClientFence core patch: the account is picked in the pool of accounts of the site the browser is on.
        $id = $this->accountForSignIn((string) $email);
        $legacyClient = $id === null ? null : $this->di['db']->findOne('Client', 'id = ?', [$id]);
        $authUser = $legacyClient;
        if (!$authUser) {
            $candidate = $id === null ? null : $this->clientRepository->find($id);
            $authUser = $candidate instanceof Client ? $candidate : null;
        }

        $authorized = $this->di['auth']->authorizeUser($authUser, $plainTextPassword);
        // ClientFence core patch: a password kept from the Blesta import is checked with Blesta's key once, then rehashed.
        if (!$authorized && $legacyClient && \ClientFence\Mod\Clientfence\Whmcs\Import::blestaPassword($this->di, $legacyClient, $plainTextPassword)) {
            $authorized = $legacyClient;
        }
        if (!$authorized) {
            return null;
        }

        if ($authorized instanceof Client) {
            return $authorized;
        }

        $authorizedId = $authorized->id;
        $client = $this->clientRepository->find((int) $authorizedId);

        return $client instanceof Client ? $client : null;
    }

    public function sendEmailConfirmationForClient(Client|\Model_Client $client): void
    {
        $clientId = $this->getClientId($client);

        try {
            $email = [];
            $email['to_client'] = $clientId;
            $email['code'] = 'mod_client_confirm';
            $email['require_email_confirmation'] = true;
            $email['email_confirmation_link'] = $this->generateEmailConfirmationLink($clientId, (string) ($client instanceof Client ? $client->getEmail() : $client->email));
            $email['send_now'] = true;

            $emailService = $this->di['mod_service']('email');
            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $this->di['logger']->setChannel('email')->error('Failed to send email confirmation email', ['exception' => $exc->getMessage()]);
        }
    }

    public function canChangeEmail(Client|\Model_Client $client, $email): bool
    {
        $config = $this->di['mod_config']('client');

        if (
            ($client instanceof Client ? $client->getEmail() : $client->email) != $email
            && isset($config['disable_change_email'])
            && $config['disable_change_email']
        ) {
            throw new InformationException('Email address cannot be changed');
        }

        return true;
    }

    /** ClientFence core patch (CF-254): Clients > Settings "Hide Birthday and Gender" keeps both off every client page and form. */
    public static function hidesBirthdayGender(\Pimple\Container $di): bool
    {
        return !empty($di['mod_config']('client')['hide_birthday_gender']);
    }

    /** The Required Profile Fields of Clients > Settings, less Birthday and Gender while they are hidden (CF-254). */
    public static function requiredFields(\Pimple\Container $di): array
    {
        $required = $di['mod_config']('client')['required'] ?? [];
        $required = is_array($required) ? $required : [];

        return self::hidesBirthdayGender($di) ? array_values(array_diff($required, ['birthday', 'gender'])) : $required;
    }

    public function checkExtraRequiredFields(array $checkArr): void
    {
        $required = self::requiredFields($this->di);
        foreach ($required as $field) {
            if (!isset($checkArr[$field]) || empty($checkArr[$field])) {
                $name = ucwords(str_replace('_', ' ', $field));

                throw new InformationException('Field :field cannot be empty', [':field' => $name]);
            }
        }
    }

    /**
     * ClientFence core patch: the sign-up's custom field answers (WHMCS custom client fields): every required field
     * on the order form answered, each answer of its type and Validation (Client/CustomFields.php).
     */
    public function checkCustomFields(array $checkArr): void
    {
        CustomFields::input($this->di['mod_config']('client'), $checkArr, CustomFields::SIGNUP, [], true);
    }

    public function resolveDocumentNumber(Client|\Model_Client|null $client): ?string
    {
        if (!$client instanceof Client && !$client instanceof \Model_Client) {
            return null;
        }

        $config = $this->di['mod_config']('client');
        $customFields = $config['custom_fields'] ?? [];

        $keywords = ['passport', 'document', 'identity', 'id number'];

        foreach (range(1, 20) as $i) {
            $fieldName = 'custom_' . $i;
            $fieldConfig = $customFields[$fieldName] ?? null;
            // ClientFence core patch: a Password custom field is never a document number (it is stored encrypted).
            if (!is_array($fieldConfig) || !($fieldConfig['active'] ?? false) || ($fieldConfig['type'] ?? '') === 'password') {
                continue;
            }
            $title = strtolower((string) ($fieldConfig['title'] ?? ''));
            if ($title === '' || !array_filter($keywords, fn ($k): bool => str_contains($title, (string) $k))) {
                continue;
            }
            $value = $client instanceof Client
                ? $client->{'getCustom' . $i}()
                : ($client->{$fieldName} ?? null);
            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    public function exportCSV(array $headers): Response
    {
        if ($headers) {
            $headers = array_values(array_intersect(self::EXPORTABLE_COLUMNS, $headers));
        }

        if (!$headers) {
            $headers = self::DEFAULT_EXPORT_COLUMNS;
        }

        return $this->di['csv_response_factory']->create('client', 'clients.csv', $headers);
    }

    /**
     * Confirm password reset action.
     *
     * @return bool|int
     *
     * @throws InformationException
     */
    public function password_reset_valid($data)
    {
        $required = [
            'hash' => 'Hash required',
        ];
        $this->di['events_manager']->fire(['event' => 'onBeforePasswordResetClient']);
        $this->di['validator']->checkRequiredParamsForArray($required, $data);

        $reset = $this->clientPasswordResetRepository->findOneByHash($data['hash']);
        if (!$reset instanceof ClientPasswordReset) {
            throw new InformationException('The link has expired or you have already reset your password.');
        }

        $client = $reset->getClientId() !== null ? $this->clientRepository->find($reset->getClientId()) : null;
        if (!$client instanceof Client) {
            throw new InformationException('The link has expired or you have already reset your password.');
        }

        if (strtotime((string) $reset->getCreatedAt()?->format('Y-m-d H:i:s')) - time() + 900 < 0) {
            return false;
        }

        return $client->getId();
    }

    /**
     * ClientFence: the client page's Users and Contacts tabs for staff (Users.php, Contacts.php), and the Google buttons of the
     * sign-in page and the checkout's sign-up (Google.php; the theme has no separate sign-up page).
     */
    public function getWidgets(): array
    {
        return [
            ['slot' => 'admin.client.manage.tabs', 'template' => 'mod_client_users_tab'],
            ['slot' => 'admin.client.manage.panes', 'template' => 'mod_client_users_pane'],
            ['slot' => 'admin.client.manage.tabs', 'template' => 'mod_client_contacts_tab'],
            ['slot' => 'admin.client.manage.panes', 'template' => 'mod_client_contacts_pane'],
            // ClientFence core patch: the client page's Affiliate tab (Affiliates/).
            ['slot' => 'admin.client.manage.tabs', 'template' => 'mod_client_affiliate_tab'],
            ['slot' => 'admin.client.manage.panes', 'template' => 'mod_client_affiliate_pane'],
            // ClientFence core patch: the client page's ID documents tab and the client's banners (IdDocuments.php).
            ['slot' => 'admin.client.manage.tabs', 'template' => 'mod_client_id_documents_tab'],
            ['slot' => 'admin.client.manage.panes', 'template' => 'mod_client_id_documents_pane'],
            ['slot' => 'client.index.dashboard.content.before', 'template' => 'mod_client_id_document_banner'],
            ['slot' => 'client.order.manage.content.start', 'template' => 'mod_client_id_document_banner'],
            // ClientFence core patch: the box that refuses marketing email at sign-up (Privacy.php).
            ['slot' => 'client.page.signup.form.fields', 'template' => 'mod_client_signup_marketing'],
            ['slot' => 'client.page.login.form.after', 'template' => 'mod_client_google_button'],
            ['slot' => 'client.page.signup.form.after', 'template' => 'mod_client_google_signup_button'],
        ];
    }

    /**
     * ClientFence: a deleted client takes its authorized users' access with it (Users.php).
     */
    public static function onAfterAdminClientDelete(\ClientFence\Event $event): void
    {
        $clientId = (int) ($event->getParameters()['id'] ?? 0);
        if ($clientId > 0) {
            Users::clientDeleted($event->getDi(), $clientId);
        }
    }

    /*
     * Prunes the `client_password_reset` table of reset requests older than 15 minutes
     *
     * @return void
     */
    public static function onBeforeAdminCronRun(\ClientFence\Event $event): void
    {
        $di = $event->getDi();

        // ClientFence core patch: WHMCS's automatic client status update, once a day (StatusUpdate.php).
        try {
            StatusUpdate::run($di);
        } catch (\Throwable $e) {
            $di['logger']->error('Client: the automatic status update failed: %s', $e->getMessage());
        }

        // ClientFence core patch: ID document files go the set number of days after the decision (IdDocuments.php).
        try {
            IdDocuments::prune($di);
        } catch (\Throwable $e) {
            $di['logger']->error('Client: removing old ID document files failed: %s', $e->getMessage());
        }

        try {
            $cutoff = new \DateTime('-900 seconds');
            $di['em']->getRepository(ClientPasswordReset::class)
                ->createQueryBuilder('r')
                ->delete()
                ->where('r.createdAt < :cutoff')
                ->setParameter('cutoff', $cutoff)
                ->getQuery()
                ->execute();
        } catch (\Exception $e) {
            if (!\ClientFence\Environment::isTesting()) {
                error_log($e->getMessage());
            }
        }
    }
}
