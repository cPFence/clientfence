<?php

declare(strict_types=1);

namespace ClientFence\Mod\Client;

use ClientFence\Mod\Support\TicketFiles;
use ClientFence\InformationException;
use ClientFence\Security\AuthenticationRequiredException;

/**
 * Authorized users (like the WHMCS "Users" of a client account).
 *
 * The client account keeps its own login: that is the owner. An authorized user is a separate
 * login (table client_user) linked to one or more client accounts (client_user_account)
 * with a set of permissions, named as in WHMCS so a WHMCS import keeps them. A link marked owner
 * may do everything the owner does.
 *
 * Sign-in: the client login page (core patch "authorized users: sign-in") tries the client
 * login first, then authorize() here. The session then holds FOSSBilling's `client_id` (the
 * account) and SESSION: {user_id, client_id, version}. Everything FOSSBilling does for the
 * account works as before; the gates below narrow it:
 *   - every client API call (core patch on the API dispatcher) passes checkCall(): CALLS (or a
 *     service module's manifest, \ClientFence\ServiceTypes) names the permission each call needs, '*' any signed-in user, and a call that is not listed
 *     is for the owner only (a new FOSSBilling call stays closed until it is listed here), and
 *     no user changes the owner's sign-in (OWNER_LOGIN_CALLS, OWNER_LOGIN_FIELDS);
 *   - every client page (core patch on \ClientFence\AppClient) passes pageDenied() (PAGES);
 *   - filterResult() trims the profile and dashboard to what the permissions show.
 * context() checks the user on every request: a user who was removed, switched off, unlinked
 * or whose password was reset (session_version) ends the
 * session. Staff "Login as client" and a later client login drop the user context.
 *
 * Password reset: the client "Forgot password" page (core patch "authorized users: password
 * reset") sends a user a link to /password-reset/<token> (valid RESET_MINUTES; only
 * the token's sha256 is stored).
 *
 * The owner (and an owner link) manages the account's users on /users: invitations by
 * email (client_user_invite, single use, INVITE_DAYS, sha256 only), permissions, removal.
 * The invitation page /invite/<token> lets a new user choose a name and password, or an
 * existing user accept with the user's password. A user keeps a name and password on
 * /profile. Tickets and replies a user writes record the user
 * (support_ticket_author), so the owner and staff see who wrote them.
 *
 * An account owner's own sign-in can be a user of other accounts too (CF-474, as in WHMCS): the
 * owner accepts the invitation with the account's password, and the account's proxy user
 * (client_user.own_client_id, made once by proxyFor(); its email a placeholder, its password one
 * nobody knows) gets the links. Signed in to their own account, the owner switches to the others
 * (switchTo()) and acts there as the proxy user, with that account's permissions; switching back
 * gives the owner's session again. The sign-in, its two-factor, passkeys and Google link stay the
 * account's own (loginOf()); lists show the account's email and name.
 */
final class Users
{
    public const SESSION = 'clientfence_user';
    /** The stored key of the site the client session is on ('' for the primary site); see checkSite(). */
    public const SITE = 'clientfence_site';
    public const RESET_MINUTES = 60;
    public const STATUSES = ['active', 'disabled'];
    public const INVITE_DAYS = 7;
    public const INVITES_PER_HOUR = 20;

    /** WHMCS permission names, in WHMCS order; `restorebackups` is ClientFence's own. */
    public const PERMISSIONS = [
        'profile', 'contacts', 'products', 'manageproducts', 'productsso', 'restorebackups', 'domains', 'managedomains',
        'invoices', 'quotes', 'tickets', 'affiliates', 'emails', 'orders',
    ];

    /** What each permission lets a user do, as the Users page words it (translated in the theme). */
    public const PERMISSION_LABELS = [
        'profile' => 'Change the account details',
        'contacts' => 'View and manage contacts',
        'products' => 'View services',
        'manageproducts' => 'Manage services (passwords, email accounts)',
        'productsso' => 'Sign in to control panels and webmail',
        'restorebackups' => 'Restore hosting backups',
        'domains' => 'View domains',
        'managedomains' => 'Manage domain settings',
        'invoices' => 'View and pay invoices',
        'quotes' => 'View and accept quotes',
        'tickets' => 'View and open support tickets',
        'affiliates' => 'View the affiliate account',
        'emails' => 'View emails sent to the account',
        'orders' => 'Place new orders',
    ];

    /** The permissions the Users page offers (the others unlock nothing here yet; an import keeps them). */
    public const PERMISSIONS_SHOWN = ['profile', 'contacts', 'products', 'manageproducts', 'productsso', 'restorebackups', 'domains', 'managedomains', 'invoices', 'tickets', 'affiliates', 'emails', 'orders'];

    /**
     * Client API calls an authorized user may make: module => method => permission ('*': any user;
     * a list: any of them). Calls a page makes while it renders need the page's permission or '*',
     * or the page fails (PAGES).
     */
    public const CALLS = [
        // The bell (Clientfence/Notifications.php): every user, each item only if its page is theirs.
        // The tax rate: the order page shows it in the total (mod_order_product).
        'clientfence' => ['notifications_get' => '*', 'notifications_read' => '*', 'notifications_dismiss' => '*', 'tax' => '*'],
        // The registrant details the checkout asks for a domain (Cart\Service::registrantMissing(), CF-239).
        'cart' => ['checkout' => 'orders', 'registrant_missing' => 'orders'],
        'client' => [
            'balance_get_list' => 'invoices', 'balance_get_total' => ['invoices', 'orders'], 'is_taxable' => '*',
            // The low balance alert on the Wallet page (BalanceAlert.php): the Wallet's permission.
            'balance_alert_get' => 'invoices', 'balance_alert_save' => 'invoices',
            'user_session' => '*', 'user_switch' => '*', 'user_profile_update' => '*', 'user_password_change' => '*',
            // A user's own two-factor sign-in (TwoFactor.php), not the account's.
            'twofactor_status' => '*', 'twofactor_setup' => '*', 'twofactor_enable' => '*', 'twofactor_disable' => '*',
            'twofactor_backup' => '*',
            // A user's own passkeys (Passkeys.php).
            'passkey_list' => '*', 'passkey_options' => '*', 'passkey_add' => '*', 'passkey_rename' => '*', 'passkey_remove' => '*', 'passkey_offer' => '*',
            // A user's own Google sign-in link (Google.php).
            'google_status' => '*', 'google_link' => '*', 'google_unlink' => '*',
            // The account's contacts (Contacts.php).
            'contacts_get_list' => 'contacts', 'contacts_save' => 'contacts', 'contacts_delete' => 'contacts',
            // ClientFence core patch: the Support PIN shows on the dashboard; a new one changes the account.
            'support_pin' => '*', 'support_pin_new' => 'profile',
            // The affiliate account (Affiliates/); joining and payout requests are for the owner and owner links only.
            'affiliate_get' => 'affiliates', 'affiliate_referrals' => 'affiliates', 'affiliate_entries' => 'affiliates',
            // The ID document status (IdDocuments.php): the dashboard and order banners; sending it is the owner's.
            'id_document_status' => '*',
            // users_* (the Users page) are not listed: the owner and owner links only.
        ],
        'email' => ['get_list' => 'emails', 'get' => 'emails', 'resend' => 'emails', 'delete' => 'emails'],
        'index' => ['get_dashboard' => '*'],
        'invoice' => [
            'get_list' => 'invoices', 'get' => 'invoices', 'renewal_invoice' => 'invoices', 'funds_invoice' => 'invoices', 'apply_credit' => 'invoices', 'mass_pay' => 'invoices', 'mass_pay_here' => 'invoices',
            'transaction_get_list' => 'invoices', 'get_tax_rate' => '*',
            'payment_details' => 'invoices', 'receipt_send' => 'invoices', 'statement' => 'invoices', 'statement_pdf' => 'invoices',
            'quote_get_list' => 'quotes',
        ],
        'order' => ['get_list' => 'products', 'get' => 'products', 'addons' => 'products', 'service' => 'products', 'upgradables' => 'products', 'upgrade_options' => 'products', 'upgrade_options_quote' => 'products', 'upgrade' => 'orders', 'addon_offers' => 'products', 'addon_order' => 'orders', 'delete' => 'orders',
            // Cancellation requests (Order/CancelRequests.php).
            'cancel_request' => 'orders', 'cancel_request_get' => 'products', 'cancel_request_withdraw' => 'orders'],
        'profile' => ['get' => '*', 'logout' => '*', 'update' => 'profile', 'signins' => '*', 'signin_end' => '*'],
        'serviceapikey' => ['reset' => 'manageproducts', 'update_ips' => 'manageproducts', 'ip_add' => 'manageproducts', 'ip_remove' => 'manageproducts', 'ip_request_withdraw' => 'manageproducts'],
        'servicecustom' => ['call' => 'manageproducts'],
        'servicedomain' => [
            'get_list' => 'domains', 'stats' => 'domains', 'nameservers_get' => 'domains', 'nameservers_set' => 'managedomains',
            'sync' => 'domains', 'update_nameservers' => 'managedomains', 'update_contacts' => 'managedomains',
            'enable_privacy_protection' => 'managedomains', 'disable_privacy_protection' => 'managedomains',
            'get_transfer_code' => 'managedomains', 'lock' => 'managedomains', 'unlock' => 'managedomains',
        ],
        'servicedownloadable' => ['send_file' => 'products'],
        'servicehosting' => [
            'accounts' => 'products', 'usage' => 'products', 'server' => 'products', 'backups' => 'products', 'restore' => 'restorebackups',
            'domains' => 'products', 'emails' => 'products', 'email_get' => 'products', 'email_settings' => 'products',
            'email_create' => 'manageproducts', 'email_update' => 'manageproducts',
            'email_password' => 'manageproducts', 'email_delete' => 'manageproducts',
            'email_autoresponder' => 'manageproducts',
            'email_webmail' => 'productsso',
            'change_password' => 'manageproducts', 'hp_get_pairs' => 'products', 'get_login_url' => 'productsso',
        ],
        'servicelicense' => ['reset' => 'manageproducts', 'ip_add' => 'manageproducts', 'ip_remove' => 'manageproducts', 'ip_request_withdraw' => 'manageproducts'],
        'support' => [
            // Help desk names: the service page's request forms list them while it renders.
            'ticket_get_list' => 'tickets', 'ticket_get' => 'tickets', 'helpdesk_get_pairs' => '*',
            'ticket_create' => 'tickets', 'ticket_reply' => 'tickets', 'ticket_close' => 'tickets', 'ticket_cc_set' => 'tickets',
            // Ticket attachments (Support/TicketFiles.php).
            'ticket_file_upload' => 'tickets', 'ticket_file_discard' => 'tickets',
            // ClientFence core patch: authorized users need tickets permission for ticket secrets.
            'ticket_secret_kinds' => 'tickets',
            'ticket_secret_add' => 'tickets', 'ticket_secret_list' => 'tickets', 'ticket_secret_open' => 'tickets', 'ticket_secret_delete' => 'tickets',
            // Reply stars (Support/TicketFeedback.php).
            'ticket_message_rate' => 'tickets',
            // The network issues banner (Support/NetworkIssues.php): every user of the account.
            'network_issue_alerts' => '*',
            // The ticket limit banners (Support/TicketLimit.php): the service page shows them while it renders.
            'ticket_limit' => '*',
            // The EU withdrawal function (Support settings), as a cancellation request.
            'withdrawal_submit' => 'orders',
        ],
    ];

    /** Calls even an owner link never makes: they act on the owner's own login. */
    public const OWNER_LOGIN_CALLS = [
        'profile' => ['change_password', 'destroy_sessions', 'api_key_get', 'api_key_reset'],
        // The owner's first password and profile after a Google sign-up (Google.php).
        'client' => ['google_password', 'google_profile_update'],
    ];

    /**
     * Fields of a call no user may change, owner links included: the account email is the
     * owner's sign-in name (a new one plus "Forgot password" would hand over the owner login).
     */
    public const OWNER_LOGIN_FIELDS = ['profile' => ['update' => ['email']]];

    /**
     * Client pages by path (the longest matching prefix wins) => permission; null: any user;
     * 'owner': owner links only. A page not listed is open to any signed-in user (its API calls
     * are still checked). Modules add their own top-level pages (ServiceTypes::pages()).
     */
    public const PAGES = [
        'support/kb' => null,
        'network-status' => null,
        'support/contact-us' => null,
        // The EU withdrawal function: it lists the account's services.
        'support/withdrawal' => 'products',
        'support' => 'tickets',
        'order/service' => 'products',
        // The services and email history list pages (their detail pages are order/service and email).
        'service' => 'products',
        'order' => 'orders',
        'cart' => 'orders',
        'invoice' => 'invoices',
        'invoice/quotes' => 'quotes',
        'quote' => 'quotes',
        'client/balance' => 'invoices',
        'receipt' => 'invoices',
        'ticket-file' => 'tickets',
        'client/profile' => 'profile',
        'email' => 'emails',
        'emails' => 'emails',
        'servicedownloadable' => 'products',
        'users' => 'owner',
        // Saved cards and bank debits (Invoice/SavedCards.php): their calls are the owner's.
        'payment-methods' => 'owner',
        'contacts' => 'contacts',
        'affiliates' => 'affiliates',
        // The ID document page (IdDocuments.php).
        'identity' => 'owner',
    ];

    /** Profile fields every user sees (the account's name); the rest needs `profile`, the balance `invoices`. */
    private const PROFILE_SHARED = ['id', 'first_name', 'last_name', 'company', 'currency', 'lang', 'timezone', 'status', 'created_at'];

    /** @var array<string, ?array> context() result per session state, for the length of a request */
    private static array $cache = [];

    /**
     * The signed-in authorized user, or null for an owner session (or nobody signed in):
     * {user_id, client_id, owner, permissions, email, first_name, last_name}. A user who may
     * no longer use the account ends the session (AuthenticationRequiredException).
     */
    public static function context(\Pimple\Container $di): ?array
    {
        $session = $di['session'];
        $state = $session->get(self::SESSION);
        if (!is_array($state)) {
            return null;
        }
        $clientId = (int) $session->get('client_id');
        if ($clientId <= 0 || (int) ($state['client_id'] ?? 0) !== $clientId) {
            // The account changed without us (a sign-up, staff "Login as client"): not this user's.
            $session->delete(self::SESSION);

            return null;
        }
        $key = sprintf('%d:%d:%d', (int) ($state['user_id'] ?? 0), $clientId, (int) ($state['version'] ?? 0));
        if (!array_key_exists($key, self::$cache)) {
            self::$cache[$key] = self::load($di, (int) ($state['user_id'] ?? 0), $clientId, (int) ($state['version'] ?? 0));
        }
        if (self::$cache[$key] === null) {
            unset(self::$cache[$key]);
            $session->delete(self::SESSION);
            $session->destroy('client');

            throw new AuthenticationRequiredException('client');
        }

        return self::$cache[$key];
    }

    /**
     * Forgets the per-request cache (after a change to users or links).
     */
    public static function forget(): void
    {
        self::$cache = [];
    }

    private static function load(\Pimple\Container $di, int $userId, int $clientId, int $version): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        try {
            $row = $di['em']->getConnection()->fetchAssociative(
                'SELECT COALESCE(o.email, u.email) AS email, COALESCE(o.first_name, u.first_name) AS first_name, COALESCE(o.last_name, u.last_name) AS last_name,
                    u.status, u.session_version, u.own_client_id, l.owner, l.permissions
                 FROM client_user u
                 JOIN client_user_account l ON l.user_id = u.id AND l.client_id = ?
                 JOIN client c ON c.id = l.client_id AND c.status IN (?, ?)
                 LEFT JOIN client o ON o.id = u.own_client_id
                 WHERE u.id = ?',
                [$clientId, ...\Model_Client::OPEN, $userId]
            );
        } catch (\Throwable) {
            return null;
        }
        if ($row === false || $row['status'] !== 'active' || (int) $row['session_version'] !== $version) {
            return null;
        }

        return [
            'user_id' => $userId,
            'client_id' => $clientId,
            'owner' => (bool) $row['owner'],
            'permissions' => self::parsePermissions((string) $row['permissions']),
            'email' => (string) $row['email'],
            'first_name' => (string) $row['first_name'],
            'last_name' => (string) $row['last_name'],
            // A proxy user's own client account (CF-474), else null.
            'own' => isset($row['own_client_id']) ? (int) $row['own_client_id'] : null,
        ];
    }

    /**
     * The login that signs in for a session (['client', id] or ['user', id]): $user is null for the owner; a proxy
     * user's ('own') is its own client account's sign-in.
     */
    public static function loginOf(?array $user, int $clientId): array
    {
        if ($user === null) {
            return ['client', $clientId];
        }

        return isset($user['own']) ? ['client', (int) $user['own']] : ['user', (int) $user['user_id']];
    }

    /**
     * Client $clientId's proxy user (CF-474), made once: the owner's own sign-in where it is a user of other accounts.
     */
    public static function proxyFor(\Doctrine\DBAL\Connection $db, int $clientId): int
    {
        $id = $db->fetchOne('SELECT id FROM client_user WHERE own_client_id = ?', [$clientId]);
        if ($id !== false) {
            return (int) $id;
        }
        $now = date('Y-m-d H:i:s');
        $db->insert('client_user', [
            // .invalid never receives mail; the password is one nobody knows: the proxy never signs in itself.
            'email' => 'owner-' . $clientId . '@clientfence.invalid',
            'first_name' => '',
            'last_name' => '',
            'pass' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'status' => 'active',
            'session_version' => 1,
            'own_client_id' => $clientId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $db->lastInsertId();
    }

    /**
     * Checks an authorized user's email and password (the client login page, after the client
     * login failed). Returns {user_id, client_id, version} for the account the user used last,
     * or null. Takes the same time whether or not the user exists.
     */
    public static function authorize(\Pimple\Container $di, string $email, string $password): ?array
    {
        try {
            $user = $di['em']->getConnection()->fetchAssociative(
                'SELECT id, pass, status, session_version FROM client_user WHERE email = ? AND own_client_id IS NULL',
                [$email]
            );
        } catch (\Throwable) {
            $user = false;
        }
        if ($user === false || $user['status'] !== 'active') {
            $di['password']->dummyVerify($password);

            return null;
        }
        if (!$di['password']->verify($password, (string) $user['pass'])) {
            return null;
        }
        $db = $di['em']->getConnection();
        if ($di['password']->needsRehash((string) $user['pass'])) {
            $db->update('client_user', ['pass' => $di['password']->hashIt($password), 'updated_at' => date('Y-m-d H:i:s')], ['id' => (int) $user['id']]);
        }

        return self::loginFor($di, (int) $user['id']);
    }

    /**
     * An active user's sign-in (after the password, or Google sign-in): {user_id, client_id,
     * version} for the active account the user used last that this site lets in
     * (ClientFence\Site::admitsClient()), or null.
     */
    public static function loginFor(\Pimple\Container $di, int $userId): ?array
    {
        $db = $di['em']->getConnection();
        $version = $db->fetchOne('SELECT session_version FROM client_user WHERE id = ? AND status = ?', [$userId, 'active']);
        $accounts = $version === false ? [] : $db->fetchFirstColumn(
            'SELECT l.client_id FROM client_user_account l JOIN client c ON c.id = l.client_id
             WHERE l.user_id = ? AND c.status IN (?, ?)
             ORDER BY l.last_login_at IS NULL, l.last_login_at DESC, l.id',
            [$userId, ...\Model_Client::OPEN]
        );
        // The last used account may be another site's: the newest one this site lets in.
        $clientId = false;
        foreach ($accounts as $account) {
            if (\ClientFence\Site::admitsClient($di, (int) $account, 'choose')) {
                $clientId = $account;

                break;
            }
        }
        if ($clientId === false) {
            return null;
        }

        return ['user_id' => $userId, 'client_id' => (int) $clientId, 'version' => (int) $version];
    }

    /**
     * Marks the session as the authorized user's (after FOSSBilling set `client_id`), or as the
     * owner's when $user is null.
     */
    public static function startSession(\Pimple\Container $di, ?array $user, string $event = 'signed in', bool $byStaff = false): void
    {
        $session = $di['session'];
        // A new sign-in (or staff "Login as client") starts without an earlier sign-in's two-factor requirement.
        $session->delete(TwoFactor::REQUIRED);
        if ($byStaff) {
            $session->set('client_by_staff', true);
        } else {
            $session->delete('client_by_staff');
        }
        // Every client session starts here, on the request's site (checkSite()).
        $session->set(self::SITE, (string) \ClientFence\Site::ofRequest($di)->key);
        if ($user === null) {
            $session->delete(self::SESSION);

            return;
        }
        $session->set(self::SESSION, ['user_id' => $user['user_id'], 'client_id' => $user['client_id'], 'version' => $user['version']]);
        $now = date('Y-m-d H:i:s');
        $db = $di['em']->getConnection();
        $db->update('client_user', ['last_login_at' => $now, 'last_ip' => substr((string) $di['request']->getClientIp(), 0, 45)], ['id' => $user['user_id']]);
        $db->update('client_user_account', ['last_login_at' => $now], ['user_id' => $user['user_id'], 'client_id' => $user['client_id']]);
        $di['logger']->setChannel('security')->info('Authorized user #%s signed in to client #%s', $user['user_id'], $user['client_id']);
        self::activity($di, [$user['client_id']], sprintf('Authorized user %s %s', self::userEmail($db, $user['user_id']), $event));
    }

    // ClientFence core patch: whether staff opened this client session, also after it switched accounts.
    public static function byStaff(\Pimple\Container $di): bool
    {
        return (bool) $di['session']->get('client_by_staff');
    }

    /**
     * Runs once per web request, right after the session starts: a client session (an owner's, a user's for the account
     * it acts for, or staff signed in as the client) used on a site other than the one it is on is kept only when that
     * site lets the account in (\ClientFence\Site::admitsClient() 'choose'), and is then on this site; else the client
     * is signed out, as by Sign out. A session from before the site was kept is asked once.
     */
    public static function checkSite(\Pimple\Container $di): void
    {
        $session = $di['session'];
        $clientId = (int) $session->get('client_id');
        $site = (string) \ClientFence\Site::ofRequest($di)->key;
        if ($clientId <= 0 || $session->get(self::SITE) === $site) {
            return;
        }
        if (\ClientFence\Site::admitsClient($di, $clientId, 'choose')) {
            $session->set(self::SITE, $site);

            return;
        }
        $session->destroy('client');
        // Nothing later in this request may see the client: what was already made with it (the logger makes these) is made again.
        foreach (['is_client_logged', 'loggedin_client', 'api_client'] as $id) {
            if (isset($di[$id])) {
                $raw = $di->raw($id);
                unset($di[$id]);
                $di[$id] = $raw;
            }
        }
        $di['logger']->info(sprintf('Client #%d was signed out: this site does not let the account in', $clientId));
    }

    /**
     * Moves the signed-in user to another account the user is linked to. An account owner whose sign-in was
     * added to other accounts moves there as the account's proxy user, and back to the own account as the owner.
     */
    public static function switchTo(\Pimple\Container $di, int $clientId): void
    {
        $context = self::context($di);
        $session = $di['session'];
        if ($context === null) {
            $own = (int) $session->get('client_id');
            $proxy = $di['em']->getConnection()->fetchOne('SELECT id FROM client_user WHERE own_client_id = ?', [$own]);
            if ($proxy === false) {
                throw new InformationException('Only authorized users can switch accounts.', null, 403);
            }
            $context = ['user_id' => (int) $proxy, 'own' => $own];
        } elseif ($clientId === $context['own']) {
            // As at sign-in: a passkey-only owner of an account that requires two-factor needs the passkey sign-in.
            TwoFactor::refusePasswordOnly($di, $clientId, 'client', $clientId);
            if (!\ClientFence\Site::admitsClient($di, $clientId, 'switch')) {
                throw new InformationException('Account not found.', null, 404);
            }
            // The owner's session again; the new session id follows the owner's sign-in (SignInHistory::moved()).
            $session->set('client_id', $clientId);
            $session->delete(self::SESSION);
            $session->regenerateId();
            self::startSession($di, null, byStaff: self::byStaff($di));
            TwoFactor::checkRequired($di, $clientId, null);

            return;
        }
        $version = $di['em']->getConnection()->fetchOne(
            'SELECT u.session_version FROM client_user u
             JOIN client_user_account l ON l.user_id = u.id AND l.client_id = ?
             JOIN client c ON c.id = l.client_id AND c.status IN (?, ?)
             WHERE u.id = ? AND u.status = ?',
            [$clientId, ...\Model_Client::OPEN, $context['user_id'], 'active']
        );
        if ($version === false) {
            throw new InformationException('Account not found.', null, 404);
        }
        TwoFactor::refusePasswordOnly($di, $clientId, ...self::loginOf($context, $clientId));
        // A site module may refuse that account on this site (ClientFence\Site::admitsClient()).
        if (!\ClientFence\Site::admitsClient($di, $clientId, 'switch')) {
            throw new InformationException('Account not found.', null, 404);
        }
        $session->regenerateId();
        $session->set('client_id', $clientId);
        $user = ['user_id' => $context['user_id'], 'client_id' => $clientId, 'version' => (int) $version, 'own' => $context['own']];
        self::startSession($di, $user, 'switched to this account', self::byStaff($di));
        // The other account may require two-factor sign-in (Client settings, Sign-in tab).
        TwoFactor::checkRequired($di, $clientId, $user);
    }

    /**
     * What the client area shows about the signed-in user: null for the owner, else the user,
     * the account, the permissions and every account the user can switch to.
     */
    public static function sessionView(\Pimple\Container $di): ?array
    {
        $context = self::context($di);
        if ($context === null) {
            return null;
        }
        $list = self::switchList($di, $context['user_id'], $context['own'] ?? 0, $context['client_id']);
        $current = array_values(array_filter($list, static fn (array $a): bool => $a['current']))[0] ?? ['id' => $context['client_id'], 'name' => ''];

        return [
            'user' => ['id' => $context['user_id'], 'email' => $context['email'], 'first_name' => $context['first_name'], 'last_name' => $context['last_name']],
            'account' => ['id' => $current['id'], 'name' => $current['name']],
            'owner' => $context['owner'],
            'permissions' => $context['owner'] ? self::PERMISSIONS : $context['permissions'],
            'accounts' => $list,
            // A proxy user (CF-474): the sign-in and its profile are the own account's.
            'own' => $context['own'],
        ];
    }

    /**
     * An owner session's Switch account list (CF-474): the own account and the accounts its sign-in was added to,
     * or [] when there are none.
     */
    public static function ownAccounts(\Pimple\Container $di): array
    {
        // The owner's own list: a user of the account (an owner link too) never sees the owner's other accounts.
        if (self::context($di) !== null) {
            return [];
        }
        $own = (int) $di['session']->get('client_id');
        $proxy = $di['em']->getConnection()->fetchOne('SELECT id FROM client_user WHERE own_client_id = ? AND status = ?', [$own, 'active']);

        return $proxy === false ? [] : self::switchList($di, (int) $proxy, $own, $own);
    }

    /** The accounts user $userId can switch to on this site (and its own account $own, 0 for none); $current is marked. */
    private static function switchList(\Pimple\Container $di, int $userId, int $own, int $current): array
    {
        $accounts = $di['em']->getConnection()->fetchAllAssociative(
            'SELECT c.id, c.first_name, c.last_name, c.company FROM client c
             WHERE c.status IN (?, ?) AND (c.id = ? OR c.id IN (SELECT l.client_id FROM client_user_account l WHERE l.user_id = ?))
             ORDER BY c.company, c.first_name, c.last_name, c.id',
            [...\Model_Client::OPEN, $own, $userId]
        );
        // Only the accounts this site lets in can be switched to here (switchTo()); the others are used on their own site.
        $accounts = array_filter($accounts, static fn (array $c): bool => (int) $c['id'] === $current || \ClientFence\Site::admitsClient($di, (int) $c['id'], 'choose'));
        $name = static fn (array $c): string => trim((string) $c['company']) !== '' ? trim((string) $c['company']) : trim($c['first_name'] . ' ' . $c['last_name']);

        return array_values(array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'name' => $name($c), 'current' => (int) $c['id'] === $current], $accounts));
    }

    /**
     * Whether the user may use a permission (an owner link may use them all; 'owner' is only
     * theirs).
     */
    public static function allows(array $context, string $permission): bool
    {
        return $context['owner'] || in_array($permission, $context['permissions'], true);
    }

    /**
     * API dispatcher gate (core patch): refuses a client API call the signed-in authorized user
     * may not make. Owner sessions and calls for another identity pass unchanged.
     */
    public static function checkCall(\Pimple\Container $di, object $identity, string $mod, string $method, array $data = []): void
    {
        // Two-factor sign-in required and not set up yet: only what its page needs (TwoFactor::REQUIRED).
        if ($di['session']->get(TwoFactor::REQUIRED) !== null && !in_array(strtolower($mod . '/' . $method), TwoFactor::REQUIRED_CALLS, true)) {
            throw new InformationException('Your provider requires two-factor sign-in. Set it up to go on.', null, 403);
        }
        $context = self::context($di);
        if ($context === null || (int) ($identity->id ?? 0) !== $context['client_id']) {
            return;
        }
        $mod = strtolower($mod);
        $method = strtolower($method);
        if (in_array($method, self::OWNER_LOGIN_CALLS[$mod] ?? [], true)) {
            $allowed = false;
        } elseif ($context['owner']) {
            $allowed = true;
        } else {
            // A module declares its own calls in its manifest (ServiceTypes); the list here wins.
            $permission = self::CALLS[$mod][$method] ?? \ClientFence\ServiceTypes::clientPermission($di, $mod, $method);
            $allowed = $permission === '*' || array_filter((array) $permission, static fn (string $p): bool => self::allows($context, $p)) !== [];
        }
        if (!$allowed) {
            throw new InformationException('You do not have permission to do this. Ask the account owner for access.', null, 403);
        }
        foreach (self::OWNER_LOGIN_FIELDS[$mod][$method] ?? [] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== (string) ($identity->{$field} ?? '')) {
                throw new InformationException('Only the account owner can change the account email.', null, 403);
            }
        }
    }

    /**
     * API dispatcher (core patch): trims what a client call returns to the signed-in user's
     * permissions (profile, orders and dashboard), and names the users who wrote ticket messages (for
     * the owner too). Anything else is returned unchanged.
     */
    public static function filterResult(\Pimple\Container $di, object $identity, string $mod, string $method, mixed $result): mixed
    {
        $mod = strtolower($mod);
        $method = strtolower($method);
        if ($mod === 'support' && $method === 'ticket_get' && is_array($result)) {
            return TicketFiles::withFiles($di, self::withTicketAuthors($di, $result, false));
        }
        if (!is_array($result) || !(($mod === 'profile' && $method === 'get') || ($mod === 'index' && $method === 'get_dashboard') || ($mod === 'order' && in_array($method, ['get', 'get_list', 'addons'], true)))) {
            return $result;
        }
        $context = self::context($di);
        if ($context === null || (int) ($identity->id ?? 0) !== $context['client_id']) {
            return $result;
        }
        if ($mod === 'profile') {
            return self::trimProfile($context, $result);
        }
        if ($mod === 'order') {
            if ($method === 'get') {
                $result['client'] = self::trimProfile($context, $result['client']);
            } elseif ($method === 'addons') {
                foreach ($result as $key => $order) {
                    $result[$key]['client'] = self::trimProfile($context, $order['client']);
                }
            } else {
                foreach ($result['list'] as $key => $order) {
                    $result['list'][$key]['client'] = self::trimProfile($context, $order['client']);
                }
            }

            return $result;
        }
        if (is_array($result['profile'] ?? null)) {
            $result['profile'] = self::trimProfile($context, $result['profile']);
        }
        if (!self::allows($context, 'tickets')) {
            $result['tickets'] = null;
            $result['recent_tickets'] = [];
        }
        if (!self::allows($context, 'invoices')) {
            $result['invoices'] = null;
        }
        if (!self::allows($context, 'products')) {
            $result['orders'] = null;
            $result['recent_orders'] = [];
            $result['recent_services'] = [];
        }
        if (!self::allows($context, 'domains')) {
            $result['domains'] = null;
        }
        foreach (['recent_orders', 'recent_services'] as $list) {
            foreach ($result[$list] ?? [] as $key => $order) {
                $result[$list][$key]['client'] = self::trimProfile($context, $order['client']);
            }
        }

        return $result;
    }

    private static function trimProfile(array $context, array $profile): array
    {
        if (self::allows($context, 'profile')) {
            return $profile;
        }
        $keep = self::PROFILE_SHARED;
        if (self::allows($context, 'invoices')) {
            $keep[] = 'balance';
        }

        return array_intersect_key($profile, array_flip($keep));
    }

    /**
     * Client page gate (core patch on \ClientFence\AppClient): the permission the signed-in user lacks
     * for the page at $url, or null when the page opens.
     */
    public static function pageDenied(\Pimple\Container $di, string $url): ?string
    {
        $context = self::context($di);
        if ($context === null) {
            return null;
        }
        $path = strtolower(trim($url, '/'));
        // Modules declare their own top-level pages (ServiceTypes); the list here wins.
        $pages = self::PAGES + array_map(static fn (array $page): ?string => $page['permission'], \ClientFence\ServiceTypes::pages($di));
        $best = null;
        foreach ($pages as $prefix => $permission) {
            if (($path === $prefix || str_starts_with($path, $prefix . '/')) && ($best === null || strlen($prefix) > strlen($best))) {
                $best = $prefix;
            }
        }
        $permission = $best === null ? null : $pages[$best];

        return $permission === null || self::allows($context, $permission) ? null : $permission;
    }

    /**
     * "Forgot password" for an authorized user (core patch: the client reset page, when no
     * client has the email; rate limits and CAPTCHA already passed). Sends the reset link;
     * false when there is no active user with that email.
     */
    public static function requestReset(\Pimple\Container $di, string $email): bool
    {
        try {
            $db = $di['em']->getConnection();
            // The user's language, else that of the first account they were added to (their emails go out in it).
            $user = $db->fetchAssociative(
                'SELECT u.id, u.email, u.first_name, u.last_name, COALESCE(u.lang, (SELECT c.lang FROM client_user_account l JOIN client c ON c.id = l.client_id WHERE l.user_id = u.id ORDER BY l.id LIMIT 1)) AS lang
                 FROM client_user u WHERE u.email = ? AND u.status = ? AND u.own_client_id IS NULL',
                [$email, 'active']
            );
        } catch (\Throwable) {
            return false;
        }
        if ($user === false) {
            return false;
        }
        self::sendReset($di, $user);
        self::activity($di, self::linkedClients($db, (int) $user['id']), sprintf('Authorized user %s asked for a password reset link', $user['email']));

        return true;
    }

    /**
     * Staff send a user of the account a password reset link (Users tab of the client page).
     */
    public static function staffSendReset(\Pimple\Container $di, int $userId, int $clientId, int $adminId): void
    {
        $db = $di['em']->getConnection();
        $user = $db->fetchAssociative(
            'SELECT u.id, u.email, u.first_name, u.last_name, u.status, COALESCE(u.lang, c.lang) AS lang FROM client_user u
             JOIN client_user_account l ON l.user_id = u.id AND l.client_id = ? JOIN client c ON c.id = l.client_id WHERE u.id = ? AND u.own_client_id IS NULL',
            [$clientId, $userId]
        );
        if ($user === false) {
            throw new InformationException('User not found.', null, 404);
        }
        if ($user['status'] !== 'active') {
            throw new InformationException('This user is switched off: switch the user on first.');
        }
        self::sendReset($di, $user);
        self::activity($di, [$clientId], sprintf('Password reset link sent to authorized user %s by staff', $user['email']), $adminId);
    }

    /**
     * A new reset link for the user (older ones stop working), sent by email.
     */
    private static function sendReset(\Pimple\Container $di, array $user): void
    {
        $db = $di['em']->getConnection();
        $token = bin2hex(random_bytes(32));
        $now = time();
        $db->transactional(function () use ($db, $user, $token, $now): void {
            $db->executeStatement('UPDATE client_user SET id = id WHERE id = ?', [(int) $user['id']]);
            $db->executeStatement('DELETE FROM client_user_password_reset WHERE user_id = ? OR expires_at < ?', [(int) $user['id'], date('Y-m-d H:i:s', $now)]);
            $db->insert('client_user_password_reset', [
                'token_hash' => hash('sha256', $token),
                'user_id' => (int) $user['id'],
                'created_at' => date('Y-m-d H:i:s', $now),
                'expires_at' => date('Y-m-d H:i:s', $now + self::RESET_MINUTES * 60),
            ]);
        });
        $di['mod_service']('email')->sendTemplate([
            'code' => 'mod_client_user_password_reset',
            'to' => (string) $user['email'],
            'to_name' => trim($user['first_name'] . ' ' . $user['last_name']),
            'to_lang' => $user['lang'],
            'first_name' => (string) $user['first_name'],
            'token' => $token,
            'minutes' => self::RESET_MINUTES,
            // Sent at once, like FOSSBilling's client reset email (the queue retries a failure).
            'send_now' => true,
        ]);
        $di['logger']->setChannel('security')->info('Authorized user #%s password reset email sent', $user['id']);
    }

    /**
     * Whether a reset link is still valid (the reset page asks before showing its form).
     */
    public static function resetValid(\Pimple\Container $di, string $token): bool
    {
        return self::resetUser($di, $token) !== null;
    }

    /**
     * Sets a new password from a reset link. Signs the user out everywhere.
     */
    public static function resetPassword(\Pimple\Container $di, string $token, mixed $password, mixed $confirm, string $ip): void
    {
        $di['rate_limiter']->consumeOrThrow('client_password_reset_confirm_post_ip', $ip);
        $di['validator']->passwordsMatch(['password' => $password, 'password_confirm' => $confirm]);
        $di['validator']->isPasswordStrong($password);
        // ClientFence core patch (0.8.9 port): a reset cannot race another reset or password change.
        $db = $di['em']->getConnection();
        $userId = self::resetUser($di, $token);
        if ($userId === null) {
            throw new InformationException('The link has expired or you have already reset your password.');
        }
        $db->transactional(function () use ($di, $db, $token, $password, $userId): void {
            $db->executeStatement('UPDATE client_user SET id = id WHERE id = ?', [$userId]);
            $current = $db->fetchOne(
                'SELECT r.user_id FROM client_user_password_reset r JOIN client_user u ON u.id = r.user_id AND u.status = ? WHERE r.token_hash = ? AND r.expires_at >= ?' . \ClientFence\Doctrine\RowLock::suffix($db),
                ['active', hash('sha256', $token), date('Y-m-d H:i:s')]
            );
            if ($current === false) {
                throw new InformationException('The link has expired or you have already reset your password.');
            }
            $db->executeStatement(
                'UPDATE client_user SET pass = ?, session_version = session_version + 1, updated_at = ? WHERE id = ?',
                [$di['password']->hashIt((string) $password), date('Y-m-d H:i:s'), $userId]
            );
            $db->delete('client_user_password_reset', ['user_id' => $userId]);
        });
        self::forget();
        $di['logger']->setChannel('security')->info('Authorized user #%s password reset completed from IP %s', $userId, $ip);
        self::activity($di, self::linkedClients($db, $userId), sprintf('Authorized user %s set a new password from a reset link', self::userEmail($db, $userId)));
    }

    private static function resetUser(\Pimple\Container $di, string $token): ?int
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $userId = $di['em']->getConnection()->fetchOne(
            'SELECT r.user_id FROM client_user_password_reset r JOIN client_user u ON u.id = r.user_id AND u.status = ?
             WHERE r.token_hash = ? AND r.expires_at >= ?',
            ['active', hash('sha256', $token), date('Y-m-d H:i:s')]
        );

        return $userId === false ? null : (int) $userId;
    }

    /**
     * API dispatcher (core patch, staff calls): names the users who wrote ticket messages.
     */
    public static function filterAdminResult(\Pimple\Container $di, string $mod, string $method, mixed $result): mixed
    {
        if (strtolower($mod) === 'support' && strtolower($method) === 'ticket_get' && is_array($result)) {
            return TicketFiles::withFiles($di, self::withTicketAuthors($di, $result, true));
        }

        return $result;
    }

    public static function replyAuthor(\Pimple\Container $di): ?string
    {
        $context = self::context($di);
        if ($context === null) {
            return null;
        }
        $name = trim($context['first_name'] . ' ' . $context['last_name']) ?: $context['email'];

        return $name . ' (' . __trans('authorized user') . ')';
    }

    /**
     * Records the signed-in user as the author of the newest client message of a ticket
     * (Service::onAfterClientOpenTicket and onAfterClientReplyTicket). Owner sessions record
     * nothing.
     */
    public static function recordTicketAuthor(\Pimple\Container $di, int $ticketId): void
    {
        try {
            $context = self::context($di);
        } catch (\Throwable) {
            return;
        }
        if ($context === null) {
            return;
        }
        $db = $di['em']->getConnection();
        $messageId = $db->fetchOne(
            'SELECT id FROM support_ticket_message WHERE support_ticket_id = ? AND client_id = ? ORDER BY id DESC LIMIT 1',
            [$ticketId, $context['client_id']]
        );
        if ($messageId === false) {
            return;
        }
        $db->executeStatement(
            'INSERT IGNORE INTO support_ticket_author (message_id, ticket_id, client_id, user_id, name, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [(int) $messageId, $ticketId, $context['client_id'], $context['user_id'], mb_substr(trim($context['first_name'] . ' ' . $context['last_name']) ?: $context['email'], 0, 201), date('Y-m-d H:i:s')]
        );
    }

    /**
     * Adds the names of authorized users, CC senders and guests whose tickets were moved.
     */
    private static function withTicketAuthors(\Pimple\Container $di, array $ticket, bool $staff): array
    {
        $ids = array_values(array_filter(array_map(static fn ($m): int => is_array($m) ? (int) ($m['id'] ?? 0) : 0, $ticket['messages'] ?? [])));
        if ($ids === []) {
            return $ticket;
        }
        try {
            $names = $di['em']->getConnection()->fetchAllAssociativeIndexed(
                'SELECT m.id, m.client_id, a.name, a.user_id FROM support_ticket_message m
                 LEFT JOIN support_ticket_author a ON a.message_id = m.id AND a.ticket_id = m.support_ticket_id
                 WHERE m.support_ticket_id = ? AND m.id IN (' . implode(',', $ids) . ')',
                [(int) ($ticket['id'] ?? 0)]
            );
        } catch (\Throwable) {
            return $ticket;
        }
        foreach ($ticket['messages'] as $i => $message) {
            $row = $names[(int) ($message['id'] ?? 0)] ?? null;
            if ($row === null) {
                continue;
            }
            if ($row['user_id'] !== null && !$row['client_id']) {
                $ticket['messages'][$i]['author'] = ['name' => $row['name'], 'role' => $staff ? 'guest' : ''];
                continue;
            }
            if (($message['author']['role'] ?? '') !== 'client') {
                continue;
            }
            if ($row['user_id'] === null) {
                if (!$staff && (int) $row['client_id'] !== (int) ($ticket['client']['id'] ?? 0)) {
                    // A previous account holder's message should not get the "You" badge.
                    $ticket['messages'][$i]['author']['role'] = '';
                }
                continue;
            }
            // User 0: a ticket CC recipient's email reply (TicketCc), not an authorized user.
            $cc = (int) $row['user_id'] === 0;
            $ticket['messages'][$i]['author']['name'] = $staff ? $row['name'] . ' (' . ($cc ? __trans('CC') : __trans('authorized user')) . ')' : $row['name'];
            $ticket['messages'][$i]['author'][$cc ? 'cc' : 'clientfence_user'] = true;
        }

        return $ticket;
    }

    /**
     * Invites an email to the account with permissions (the Users page). A pending invitation
     * to the same email is replaced. Sends the invitation email.
     */
    public static function invite(\Pimple\Container $di, int $clientId, mixed $email, mixed $permissions, ?int $adminId = null): void
    {
        $email = $di['tools']->validateAndSanitizeEmail(is_string($email) ? trim($email) : '', true, false);
        $permissions = self::validPermissions($permissions);
        $db = $di['em']->getConnection();
        $client = $db->fetchAssociative('SELECT id, email, first_name, last_name, company, lang FROM client WHERE id = ?', [$clientId]);
        if ($client === false) {
            throw new InformationException('Client not found.', null, 404);
        }
        if (strcasecmp($email, (string) $client['email']) === 0) {
            throw new InformationException('This is the account\'s own email.');
        }
        if ($db->fetchOne('SELECT l.id FROM client_user_account l JOIN client_user u ON u.id = l.user_id LEFT JOIN client o ON o.id = u.own_client_id WHERE l.client_id = ? AND COALESCE(o.email, u.email) = ?', [$clientId, $email]) !== false) {
            throw new InformationException('This user already has access to the account.');
        }
        self::checkInviteRate($db, $clientId);
        $db->delete('client_user_invite', ['client_id' => $clientId, 'email' => $email]);
        $token = bin2hex(random_bytes(32));
        $now = time();
        $db->insert('client_user_invite', [
            'client_id' => $clientId,
            'email' => $email,
            'permissions' => implode(',', $permissions),
            'token_hash' => hash('sha256', $token),
            'created_at' => date('Y-m-d H:i:s', $now),
            'expires_at' => date('Y-m-d H:i:s', $now + self::INVITE_DAYS * 86400),
        ]);
        self::sendInvite($di, $client, $email, $token);
        $di['logger']->info('Authorized user invitation sent for client #%s', $clientId);
        self::activity($di, [$clientId], sprintf('Authorized user invitation sent to %s by %s (%s)', $email, self::by($di, $adminId), self::describe(false, $permissions)), $adminId);
    }

    /**
     * Sends a pending invitation again, with a new link (the old one stops working).
     */
    public static function resendInvite(\Pimple\Container $di, int $clientId, int $inviteId, ?int $adminId = null): void
    {
        $db = $di['em']->getConnection();
        $invite = $db->fetchAssociative('SELECT id, email FROM client_user_invite WHERE id = ? AND client_id = ?', [$inviteId, $clientId]);
        $client = $db->fetchAssociative('SELECT id, email, first_name, last_name, company, lang FROM client WHERE id = ?', [$clientId]);
        if ($invite === false || $client === false) {
            throw new InformationException('Invitation not found.', null, 404);
        }
        self::checkInviteRate($db, $clientId);
        $token = bin2hex(random_bytes(32));
        $now = time();
        $db->update('client_user_invite', [
            'token_hash' => hash('sha256', $token),
            'created_at' => date('Y-m-d H:i:s', $now),
            'expires_at' => date('Y-m-d H:i:s', $now + self::INVITE_DAYS * 86400),
        ], ['id' => $inviteId]);
        self::sendInvite($di, $client, (string) $invite['email'], $token);
        self::activity($di, [$clientId], sprintf('Authorized user invitation to %s sent again by %s', $invite['email'], self::by($di, $adminId)), $adminId);
    }

    public static function cancelInvite(\Pimple\Container $di, int $clientId, int $inviteId, ?int $adminId = null): void
    {
        $db = $di['em']->getConnection();
        $email = $db->fetchOne('SELECT email FROM client_user_invite WHERE id = ? AND client_id = ?', [$inviteId, $clientId]);
        if ($email === false || $db->delete('client_user_invite', ['id' => $inviteId, 'client_id' => $clientId]) === 0) {
            throw new InformationException('Invitation not found.', null, 404);
        }
        self::activity($di, [$clientId], sprintf('Authorized user invitation to %s cancelled by %s', $email, self::by($di, $adminId)), $adminId);
    }

    /**
     * The account's pending invitations (expired ones are removed).
     */
    public static function invitesFor(\Pimple\Container $di, int $clientId): array
    {
        $db = $di['em']->getConnection();
        $db->executeStatement('DELETE FROM client_user_invite WHERE expires_at < ?', [date('Y-m-d H:i:s')]);
        $rows = $db->fetchAllAssociative('SELECT id, email, permissions, created_at, expires_at FROM client_user_invite WHERE client_id = ? ORDER BY created_at DESC', [$clientId]);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'email' => (string) $r['email'],
            'permissions' => self::parsePermissions((string) $r['permissions']),
            'created_at' => $r['created_at'],
            'expires_at' => $r['expires_at'],
        ], $rows);
    }

    /**
     * What the Users page shows: the users, the pending invitations and the permissions offered.
     * `self` is the signed-in user (an owner link), who cannot change or remove itself.
     */
    public static function usersPage(\Pimple\Container $di, int $clientId): array
    {
        $context = self::context($di);

        return [
            'users' => self::listFor($di, $clientId),
            'invites' => self::invitesFor($di, $clientId),
            'permissions' => array_map(static fn (string $p): array => ['name' => $p, 'label' => self::permissionLabels()[$p]], self::PERMISSIONS_SHOWN),
            'self' => $context['user_id'] ?? null,
        ];
    }

    /**
     * What the Users tab of the admin client page shows: the account's users (with the user's
     * sign-in status, which holds for every account), the pending invitations, the permissions
     * offered and the labels of all of them.
     * It also shows the client's access and pending invitations to other accounts.
     */
    public static function staffPage(\Pimple\Container $di, int $clientId): array
    {
        if ($di['em']->getConnection()->fetchOne('SELECT id FROM client WHERE id = ?', [$clientId]) === false) {
            throw new InformationException('Client not found.', null, 404);
        }

        return [
            'owner_twofactor' => TwoFactor::isOn($di, 'client', $clientId),
            'owner_passkeys' => Passkeys::count($di, 'client', $clientId, allSites: true),
            'owner_google' => Google::linkOf($di, 'client', $clientId),
            'owner_own_password' => Google::ownPassword($di, $clientId),
            'users' => self::listFor($di, $clientId),
            'invites' => self::invitesFor($di, $clientId),
            'other_accounts' => self::accessOf($di, $clientId),
            'permissions' => array_map(static fn (string $p): array => ['name' => $p, 'label' => self::permissionLabels()[$p]], self::PERMISSIONS_SHOWN),
            'labels' => self::permissionLabels(),
        ];
    }

    /**
     * The owner changes a user's permissions on the account (never the owner flag or status).
     */
    public static function ownerUpdate(\Pimple\Container $di, int $clientId, int $userId, mixed $permissions): void
    {
        self::refuseSelf($di, $userId);
        self::update($di, $userId, $clientId, ['permissions' => $permissions ?? []]);
    }

    public static function ownerRemove(\Pimple\Container $di, int $clientId, int $userId): void
    {
        self::refuseSelf($di, $userId);
        self::remove($di, $userId, $clientId);
    }

    private static function refuseSelf(\Pimple\Container $di, int $userId): void
    {
        if ((self::context($di)['user_id'] ?? null) === $userId) {
            throw new InformationException('You cannot change your own access.');
        }
    }

    /**
     * At most INVITES_PER_HOUR invitation emails per account and hour (sends and resends, logged in
     * client_user_invite_log whatever became of the invitation). Counts this one.
     */
    private static function checkInviteRate(\Doctrine\DBAL\Connection $db, int $clientId): void
    {
        $now = time();
        $db->executeStatement('DELETE FROM client_user_invite_log WHERE sent_at < ?', [date('Y-m-d H:i:s', $now - 86400)]);
        $recent = (int) $db->fetchOne('SELECT COUNT(*) FROM client_user_invite_log WHERE client_id = ? AND sent_at > ?', [$clientId, date('Y-m-d H:i:s', $now - 3600)]);
        if ($recent >= self::INVITES_PER_HOUR) {
            throw new InformationException('Too many invitations. Please try again later.', null, 429);
        }
        $db->insert('client_user_invite_log', ['client_id' => $clientId, 'sent_at' => date('Y-m-d H:i:s', $now)]);
    }

    private static function sendInvite(\Pimple\Container $di, array $client, string $email, string $token): void
    {
        // To a plain address: built on the account's site, so its link opens there (ClientFence\Site::forRecord()).
        \ClientFence\Site::within($di, \ClientFence\Site::forRecord($di, 'client', (int) $client['id']), static fn () => $di['mod_service']('email')->sendTemplate([
            'code' => 'mod_client_user_invite',
            'to' => $email,
            // An existing user's language, else the account's.
            'to_lang' => $di['em']->getConnection()->fetchOne('SELECT lang FROM client_user WHERE email = ?', [$email]) ?: $client['lang'],
            'account' => self::accountName($client),
            'token' => $token,
            'days' => self::INVITE_DAYS,
            // Sent at once, as WHMCS does (the queue retries a failure).
            'send_now' => true,
        ]));
    }

    private static function accountName(array $client): string
    {
        $company = trim((string) ($client['company'] ?? ''));

        return $company !== '' ? $company : trim(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? ''));
    }

    private static function inviteRow(\Pimple\Container $di, string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $row = $di['em']->getConnection()->fetchAssociative(
            'SELECT i.id, i.client_id, i.email, i.permissions, c.email AS client_email, c.first_name, c.last_name, c.company
             FROM client_user_invite i JOIN client c ON c.id = i.client_id AND c.status IN (?, ?)
             WHERE i.token_hash = ? AND i.expires_at >= ?',
            [...\Model_Client::OPEN, hash('sha256', $token), date('Y-m-d H:i:s')]
        );

        return $row === false ? null : $row;
    }

    /**
     * What the invitation page shows, or null for a link that is not valid (any more):
     * {email, account, existing: the email already has a user or signs in to a client account here (CF-474),
     * own_login: it is that client account's sign-in, taken: a client account elsewhere signs in with it}.
     */
    public static function inviteView(\Pimple\Container $di, string $token): ?array
    {
        $invite = self::inviteRow($di, $token);
        if ($invite === null) {
            return null;
        }
        $db = $di['em']->getConnection();

        $user = $db->fetchOne('SELECT id FROM client_user WHERE email = ?', [$invite['email']]) !== false;
        $own = !$user && $di['mod_service']('client')->accountForSignIn((string) $invite['email']) !== null;

        return [
            'email' => (string) $invite['email'],
            'account' => self::accountName($invite),
            'existing' => $user || $own,
            'own_login' => $own,
            'taken' => $db->fetchOne('SELECT id FROM client WHERE email = ?', [$invite['email']]) !== false,
        ];
    }

    /**
     * Accepts an invitation: an existing user confirms with the user's password; an account owner
     * with the account's password (its proxy user gets the access, CF-474; no session: `own` is set
     * and the owner then signs in as the account, with all its checks); a new email gets a user
     * with `first_name`, `last_name` and `password` (`password_confirm`). Returns the session to
     * start ({user_id, client_id, version, own}).
     */
    public static function acceptInvite(\Pimple\Container $di, string $token, array $data, string $ip): array
    {
        $di['rate_limiter']->consumeOrThrow('client_password_reset_confirm_post_ip', $ip);
        $invite = self::inviteRow($di, $token);
        if ($invite === null) {
            throw new InformationException('This invitation has expired or was already used.');
        }
        // Before anything is made or the invitation used: a site that does not let the account in keeps it for its own site.
        if (!\ClientFence\Site::admitsClient($di, (int) $invite['client_id'], 'choose')) {
            throw new InformationException('Open this invitation from the link in its email.');
        }
        $db = $di['em']->getConnection();
        $user = $db->fetchAssociative('SELECT id, pass, status FROM client_user WHERE email = ?', [$invite['email']]);
        // The client account this site signs in with this email (the pool of the site, as the client login).
        $own = $user === false ? $di['mod_service']('client')->accountForSignIn((string) $invite['email']) : null;
        $now = date('Y-m-d H:i:s');
        [$userId, $first] = [0, ''];
        if ($user !== false) {
            $di['rate_limiter']->consumeOrThrow('api_login', $ip);
            if ($user['status'] !== 'active' || !is_string($data['password'] ?? null) || !$di['password']->verify($data['password'], (string) $user['pass'])) {
                throw new InformationException('Please check your login details.', [], 401);
            }
            $userId = (int) $user['id'];
        } elseif ($own !== null) {
            $di['rate_limiter']->consumeOrThrow('api_login', $ip);
            $client = is_string($data['password'] ?? null) ? $di['mod_service']('client')->authorizeClient((string) $invite['email'], $data['password']) : null;
            if ($client === null || (int) $client->getId() === (int) $invite['client_id']) {
                throw new InformationException('Please check your login details.', [], 401);
            }
            $own = (int) $client->getId();
        } else {
            if ($db->fetchOne('SELECT id FROM client WHERE email = ?', [$invite['email']]) !== false) {
                throw new InformationException('This email already signs in to a client account. Ask the account owner to invite another address.');
            }
            $first = self::name($data['first_name'] ?? '');
            if ($first === '') {
                throw new InformationException('Enter your first name.');
            }
            $di['validator']->passwordsMatch(['password' => $data['password'] ?? null, 'password_confirm' => $data['password_confirm'] ?? null]);
            $di['validator']->isPasswordStrong($data['password'] ?? null);
        }
        // The site's final word before anything is made or the invitation used, so a refusal leaves it usable; with
        // two-factor sign-in it comes after the code (TwoFactor::verify()).
        if (($user === false || !TwoFactor::isOn($di, 'user', (int) $user['id'])) && !\ClientFence\Site::admitsClient($di, (int) $invite['client_id'], 'sign-in')) {
            throw new InformationException('Please check your login details.', [], 401);
        }
        if ($own !== null) {
            $userId = self::proxyFor($db, $own);
        } elseif ($user === false) {
            $db->insert('client_user', [
                'email' => (string) $invite['email'],
                'first_name' => $first,
                'last_name' => self::name($data['last_name'] ?? ''),
                'pass' => $di['password']->hashIt((string) $data['password']),
                'status' => 'active',
                'session_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $userId = (int) $db->lastInsertId();
        }
        if ($db->fetchOne('SELECT id FROM client_user_account WHERE user_id = ? AND client_id = ?', [$userId, (int) $invite['client_id']]) === false) {
            $db->insert('client_user_account', [
                'user_id' => $userId,
                'client_id' => (int) $invite['client_id'],
                'owner' => 0,
                'permissions' => implode(',', self::parsePermissions((string) $invite['permissions'])),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $db->delete('client_user_invite', ['id' => (int) $invite['id']]);
        self::forget();
        $di['logger']->info('Authorized user #%s accepted an invitation to client #%s', $userId, $invite['client_id']);
        self::activity($di, [(int) $invite['client_id']], sprintf('%s accepted the invitation and is now an authorized user (%s)', $invite['email'], $own !== null ? 'with the sign-in of client #' . $own : ($user !== false ? 'existing user' : 'new user')));

        return ['user_id' => $userId, 'client_id' => (int) $invite['client_id'], 'version' => (int) $db->fetchOne('SELECT session_version FROM client_user WHERE id = ?', [$userId]), 'own' => $own];
    }

    /**
     * The signed-in user's own name (/profile).
     */
    public static function updateOwnProfile(\Pimple\Container $di, array $data): void
    {
        $context = self::requireUser($di);
        $first = self::name($data['first_name'] ?? '');
        if ($first === '') {
            throw new InformationException('Enter your first name.');
        }
        $di['em']->getConnection()->update('client_user', ['first_name' => $first, 'last_name' => self::name($data['last_name'] ?? ''), 'updated_at' => date('Y-m-d H:i:s')], ['id' => $context['user_id']]);
        self::forget();
    }

    /**
     * The signed-in user's own password: the current one, then the new one twice. Other
     * sessions of the user end; this one stays.
     */
    public static function changeOwnPassword(\Pimple\Container $di, array $data, string $ip): void
    {
        $context = self::requireUser($di);
        $di['rate_limiter']->consumeOrThrow('profile_password_change_ip', $ip);
        $di['rate_limiter']->consumeOrThrow('profile_password_change_account', 'clientfence-user-' . $context['user_id']);
        $db = $di['em']->getConnection();
        $db->transactional(function () use ($di, $db, $context, $data): void {
            $db->executeStatement('UPDATE client_user SET id = id WHERE id = ?', [$context['user_id']]);
            $pass = (string) $db->fetchOne('SELECT pass FROM client_user WHERE id = ?', [$context['user_id']]);
            if (!is_string($data['current_password'] ?? null) || !$di['password']->verify($data['current_password'], $pass)) {
                throw new InformationException('The current password is not correct.');
            }
            $di['validator']->passwordsMatch(['password' => $data['new_password'] ?? null, 'password_confirm' => $data['confirm_password'] ?? null]);
            $di['validator']->isPasswordStrong($data['new_password'] ?? null);
            $db->executeStatement(
                'UPDATE client_user SET pass = ?, session_version = session_version + 1, updated_at = ? WHERE id = ?',
                [$di['password']->hashIt((string) $data['new_password']), date('Y-m-d H:i:s'), $context['user_id']]
            );
            $db->delete('client_user_password_reset', ['user_id' => $context['user_id']]);
        });
        $state = $di['session']->get(self::SESSION);
        $state['version'] = (int) $db->fetchOne('SELECT session_version FROM client_user WHERE id = ?', [$context['user_id']]);
        $di['session']->set(self::SESSION, $state);
        self::forget();
        $di['logger']->setChannel('security')->info('Authorized user #%s changed the password from IP %s', $context['user_id'], $ip);
        self::activity($di, self::linkedClients($db, $context['user_id']), sprintf('Authorized user %s changed the password', $context['email']));
    }

    private static function requireUser(\Pimple\Container $di): array
    {
        $context = self::context($di);
        if ($context === null) {
            throw new InformationException('Only authorized users have this profile.', null, 403);
        }

        return $context;
    }

    /**
     * The users of a client account, for staff and the owner's Users page.
     */
    public static function listFor(\Pimple\Container $di, int $clientId): array
    {
        $rows = $di['em']->getConnection()->fetchAllAssociative(
            'SELECT u.id, COALESCE(o.email, u.email) AS email, COALESCE(o.first_name, u.first_name) AS first_name, COALESCE(o.last_name, u.last_name) AS last_name,
                u.status, u.last_login_at, u.own_client_id, l.owner, l.permissions, l.last_login_at AS account_login_at, l.created_at
             FROM client_user_account l JOIN client_user u ON u.id = l.user_id LEFT JOIN client o ON o.id = u.own_client_id
             WHERE l.client_id = ? ORDER BY email',
            [$clientId]
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'email' => (string) $r['email'],
            'first_name' => (string) $r['first_name'],
            'last_name' => (string) $r['last_name'],
            'status' => (string) $r['status'],
            'owner' => (bool) $r['owner'],
            'permissions' => self::parsePermissions((string) $r['permissions']),
            'last_login_at' => $r['account_login_at'],
            'created_at' => $r['created_at'],
            'twofactor' => TwoFactor::isOn($di, 'user', (int) $r['id']),
            'passkeys' => Passkeys::count($di, 'user', (int) $r['id'], allSites: true),
            'google' => Google::linkOf($di, 'user', (int) $r['id']) !== null,
            // Another client account's own sign-in (CF-474): its password and sign-in are managed on that client.
            'own_client_id' => isset($r['own_client_id']) ? (int) $r['own_client_id'] : null,
        ], $rows);
    }

    /** The other open client accounts this client can sign in to, then its waiting invitations, for the Users tab of the admin client page (CF-699). */
    public static function accessOf(\Pimple\Container $di, int $clientId): array
    {
        $db = $di['em']->getConnection();
        $accounts = $db->fetchAllAssociativeIndexed(
            "SELECT l.client_id, c.company, c.first_name, c.last_name, l.owner, l.permissions,
                CASE WHEN u.status = 'active' THEN 'active' ELSE 'disabled' END AS status
             FROM client_user_account l JOIN client_user u ON u.id = l.user_id JOIN client c ON c.id = l.client_id
             WHERE u.own_client_id = ? AND l.client_id <> ? AND c.status IN (?, ?)",
            [$clientId, $clientId, ...\Model_Client::OPEN]
        );
        $invites = $db->fetchAllAssociativeIndexed(
            "SELECT i.client_id, c.company, c.first_name, c.last_name, 0 AS owner, i.permissions, 'invited' AS status
             FROM client_user_invite i JOIN client c ON c.id = i.client_id
             WHERE i.email = (SELECT email FROM client WHERE id = ?) AND i.client_id <> ? AND i.expires_at >= ? AND c.status IN (?, ?)",
            [$clientId, $clientId, date('Y-m-d H:i:s'), ...\Model_Client::OPEN]
        );

        $access = [];
        foreach ($accounts + $invites as $id => $row) {
            if (\ClientFence\Site::staffMayOpen($di, 'client', (int) $id, 'view')) {
                $access[] = [
                    'client_id' => (int) $id,
                    'name' => self::accountName($row),
                    'owner' => (bool) $row['owner'],
                    'permissions' => self::parsePermissions((string) $row['permissions']),
                    'status' => $row['status'],
                ];
            }
        }
        usort($access, static fn (array $a, array $b): int => ($a['status'] === 'invited') <=> ($b['status'] === 'invited')
            ?: strcasecmp($a['name'], $b['name']));

        return $access;
    }

    /**
     * Gives a user access to a client account. A new email makes a new user (password required);
     * an existing user's own details and password stay as they are. A client account's own email is
     * refused: its owner gets access by accepting an invitation (CF-474). Returns the user id.
     */
    public static function add(\Pimple\Container $di, int $clientId, array $data): int
    {
        $email = $di['tools']->validateAndSanitizeEmail((string) ($data['email'] ?? ''), true, false);
        $db = $di['em']->getConnection();
        if ($db->fetchOne('SELECT id FROM client WHERE id = ?', [$clientId]) === false) {
            throw new InformationException('Client not found.', null, 404);
        }
        $permissions = self::validPermissions($data['permissions'] ?? []);
        $owner = !empty($data['owner']) ? 1 : 0;
        $now = date('Y-m-d H:i:s');
        $userId = $db->fetchOne('SELECT id FROM client_user WHERE email = ?', [$email]);
        if ($userId === false) {
            $account = $db->fetchOne('SELECT id FROM client WHERE email = ?', [$email]);
            if ((int) $account === $clientId) {
                throw new InformationException('This is the account\'s own email.');
            }
            if ($account !== false) {
                throw new InformationException('A client account already signs in with this email.');
            }
            $di['validator']->isPasswordStrong($data['password'] ?? '');
            $db->insert('client_user', [
                'email' => $email,
                'first_name' => self::name($data['first_name'] ?? ''),
                'last_name' => self::name($data['last_name'] ?? ''),
                'pass' => $di['password']->hashIt((string) $data['password']),
                'status' => 'active',
                'session_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $userId = (int) $db->lastInsertId();
        } elseif ($db->fetchOne('SELECT id FROM client_user_account WHERE user_id = ? AND client_id = ?', [(int) $userId, $clientId]) !== false) {
            throw new InformationException('This user already has access to the account.');
        }
        $db->insert('client_user_account', [
            'user_id' => (int) $userId,
            'client_id' => $clientId,
            'owner' => $owner,
            'permissions' => implode(',', $permissions),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::forget();
        $di['logger']->info('Authorized user #%s added to client #%s', $userId, $clientId);

        return (int) $userId;
    }

    /**
     * Changes a user's access to one account (`permissions`, `owner`) and the user's `status`.
     */
    public static function update(\Pimple\Container $di, int $userId, int $clientId, array $data, ?int $adminId = null): void
    {
        $db = $di['em']->getConnection();
        $before = $db->fetchAssociative(
            'SELECT COALESCE(o.email, u.email) AS email, u.status, l.owner, l.permissions FROM client_user_account l JOIN client_user u ON u.id = l.user_id
             LEFT JOIN client o ON o.id = u.own_client_id WHERE l.user_id = ? AND l.client_id = ?',
            [$userId, $clientId]
        );
        if ($before === false) {
            throw new InformationException('User not found.', null, 404);
        }
        if (array_key_exists('status', $data) && !in_array($data['status'], self::STATUSES, true)) {
            throw new InformationException('Unknown status.');
        }
        $now = date('Y-m-d H:i:s');
        $link = ['updated_at' => $now];
        if (array_key_exists('permissions', $data)) {
            $link['permissions'] = implode(',', self::validPermissions($data['permissions']));
        }
        if (array_key_exists('owner', $data)) {
            $link['owner'] = !empty($data['owner']) ? 1 : 0;
        }
        $db->update('client_user_account', $link, ['user_id' => $userId, 'client_id' => $clientId]);
        if (array_key_exists('status', $data)) {
            $db->update('client_user', ['status' => $data['status'], 'updated_at' => $now], ['id' => $userId]);
        }
        self::forget();
        $di['logger']->info('Authorized user #%s access to client #%s changed', $userId, $clientId);

        $owner = (bool) ($link['owner'] ?? $before['owner']);
        $permissions = self::parsePermissions((string) ($link['permissions'] ?? $before['permissions']));
        if ($owner !== (bool) $before['owner'] || $permissions !== self::parsePermissions((string) $before['permissions'])) {
            self::activity($di, [$clientId], sprintf('Authorized user %s: access changed by %s to %s', $before['email'], self::by($di, $adminId), self::describe($owner, $permissions)), $adminId);
        }
        if (array_key_exists('status', $data) && $data['status'] !== $before['status']) {
            $what = $data['status'] === 'active' ? 'switched on' : 'switched off';
            self::activity($di, self::linkedClients($db, $userId), sprintf('Authorized user %s %s by %s (sign-in on every account)', $before['email'], $what, self::by($di, $adminId)), $adminId);
        }
    }

    /**
     * Removes a user's access to an account; a user left without accounts is deleted. The
     * user's sessions end.
     */
    public static function remove(\Pimple\Container $di, int $userId, int $clientId, ?int $adminId = null): void
    {
        $db = $di['em']->getConnection();
        $email = self::userEmail($db, $userId);
        if ($db->delete('client_user_account', ['user_id' => $userId, 'client_id' => $clientId]) === 0) {
            throw new InformationException('User not found.', null, 404);
        }
        self::activity($di, [$clientId], sprintf('Authorized user %s removed from the account by %s', $email, self::by($di, $adminId)), $adminId);
        self::dropOrphan($db, $userId);
        self::forget();
        $di['logger']->info('Authorized user #%s removed from client #%s', $userId, $clientId);
    }

    /**
     * A deleted client takes its links with it (Service::onAfterAdminClientDelete).
     */
    public static function clientDeleted(\Pimple\Container $di, int $clientId): void
    {
        \ClientFence\Mod\Invoice\Receipts::forgetClient($clientId);
        try {
            $db = $di['em']->getConnection();
            try {
                $db->executeStatement('DELETE FROM support_ticket_cc WHERE ticket_id IN (SELECT id FROM support_ticket WHERE client_id = ?)', [$clientId]);
            } catch (\Doctrine\DBAL\Exception\TableNotFoundException) {
                // An install awaiting its update has no ticket CCs yet.
            }
            $users = $db->fetchFirstColumn('SELECT user_id FROM client_user_account WHERE client_id = ?', [$clientId]);
            $db->delete('client_user_account', ['client_id' => $clientId]);
            $db->delete('client_user_invite', ['client_id' => $clientId]);
            $db->delete('client_user_invite_log', ['client_id' => $clientId]);
            $db->delete('support_ticket_author', ['client_id' => $clientId]);
            TwoFactor::forgetLogin($db, 'client', $clientId);
            Google::forgetLogin($db, 'client', $clientId);
            TicketFiles::forgetClient($db, $clientId);
            Contacts::forgetClient($db, $clientId);
            BalanceAlert::forgetClient($db, $clientId);
            // The client's own sign-in leaves the other accounts it was added to (CF-474).
            $proxy = $db->fetchOne('SELECT id FROM client_user WHERE own_client_id = ?', [$clientId]);
            if ($proxy !== false) {
                $db->delete('client_user_account', ['user_id' => (int) $proxy]);
                $users[] = $proxy;
            }
        } catch (\Throwable) {
            // No tables yet: nothing to remove.
            return;
        }
        foreach ($users as $userId) {
            self::dropOrphan($db, (int) $userId);
        }
        self::forget();
    }

    private static function dropOrphan(\Doctrine\DBAL\Connection $db, int $userId): void
    {
        if ($db->fetchOne('SELECT COUNT(*) FROM client_user_account WHERE user_id = ?', [$userId]) == 0) {
            $db->delete('client_user_password_reset', ['user_id' => $userId]);
            $db->delete('client_user', ['id' => $userId]);
            TwoFactor::forgetLogin($db, 'user', $userId);
            Google::forgetLogin($db, 'user', $userId);
        } else {
            $db->executeStatement('UPDATE client_user SET session_version = session_version + 1 WHERE id = ?', [$userId]);
        }
    }

    /**
     * An entry in FOSSBilling's activity log (Activity → Event log; filter by client) for each
     * account, with the staff member when staff did it. A failed entry never stops the action.
     *
     * @param list<int> $clientIds
     */
    public static function activity(\Pimple\Container $di, array $clientIds, string $message, ?int $adminId = null): void
    {
        try {
            $activity = $di['mod_service']('activity');
            foreach (array_unique($clientIds) as $clientId) {
                $activity->logEvent(['client_id' => (int) $clientId, 'admin_id' => $adminId, 'priority' => 6, 'message' => $message]);
            }
        } catch (\Throwable) {
            // The log is a record, not part of the action.
        }
    }

    /**
     * Who made a change, for the activity log: staff (the entry names the staff member), the
     * signed-in authorized user (an owner link) or the account owner.
     */
    private static function by(\Pimple\Container $di, ?int $adminId): string
    {
        if ($adminId !== null) {
            return 'staff';
        }
        try {
            $context = self::context($di);
        } catch (\Throwable) {
            $context = null;
        }

        return $context === null ? 'the account owner' : 'authorized user ' . $context['email'];
    }

    /**
     * Access in words for the activity log: "full access" or the permissions' labels.
     */
    private static function describe(bool $owner, mixed $permissions): string
    {
        if ($owner) {
            return 'full access';
        }
        $labels = array_map(static fn (string $p): string => self::PERMISSION_LABELS[$p], self::validPermissions($permissions));

        return $labels === [] ? 'no permissions' : implode(', ', $labels);
    }

    /** @return list<int> the accounts a user is linked to */
    public static function linkedClients(\Doctrine\DBAL\Connection $db, int $userId): array
    {
        return array_map('intval', $db->fetchFirstColumn('SELECT client_id FROM client_user_account WHERE user_id = ?', [$userId]));
    }

    public static function userEmail(\Doctrine\DBAL\Connection $db, int $userId): string
    {
        return (string) $db->fetchOne('SELECT COALESCE(o.email, u.email) FROM client_user u LEFT JOIN client o ON o.id = u.own_client_id WHERE u.id = ?', [$userId]);
    }

    /** PERMISSION_LABELS in the reader's language (literal here so tools/locales.py finds them). */
    private static function permissionLabels(): array
    {
        return [
            'profile' => __trans('Change the account details'),
            'contacts' => __trans('View and manage contacts'),
            'products' => __trans('View services'),
            'manageproducts' => __trans('Manage services (passwords, email accounts)'),
            'productsso' => __trans('Sign in to control panels and webmail'),
            'restorebackups' => __trans('Restore hosting backups'),
            'domains' => __trans('View domains'),
            'managedomains' => __trans('Manage domain settings'),
            'invoices' => __trans('View and pay invoices'),
            'quotes' => __trans('View and accept quotes'),
            'tickets' => __trans('View and open support tickets'),
            'affiliates' => __trans('View the affiliate account'),
            'emails' => __trans('View emails sent to the account'),
            'orders' => __trans('Place new orders'),
        ];
    }

    /**
     * @return list<string> known permissions, in PERMISSIONS order
     */
    public static function validPermissions(mixed $permissions): array
    {
        if (is_string($permissions)) {
            $permissions = $permissions === '' ? [] : explode(',', $permissions);
        }
        if (!is_array($permissions)) {
            throw new InformationException('Permissions must be a list.');
        }
        // An empty value is "none" (a form sends permissions[] = '' so that no box ticked still counts).
        $permissions = array_values(array_filter(array_map(static fn ($p): ?string => is_string($p) ? strtolower(trim($p)) : null, $permissions), static fn (?string $p): bool => $p !== ''));
        $unknown = array_diff($permissions, self::PERMISSIONS);
        if ($unknown !== []) {
            throw new InformationException('Unknown permission: :name', [':name' => implode(', ', $unknown)]);
        }

        return array_values(array_intersect(self::PERMISSIONS, $permissions));
    }

    private static function parsePermissions(string $list): array
    {
        return array_values(array_intersect(self::PERMISSIONS, explode(',', $list)));
    }

    private static function name(mixed $value): string
    {
        return mb_substr(trim(is_string($value) ? $value : ''), 0, 100);
    }
}
