<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence;

/**
 * ClientFence's own database migrations, numbered as FOSSBilling's core patches are
 * (\ClientFence\UpdatePatcher) but tracked apart in the setting `clientfence_patch`.
 *
 * They run after the core patches wherever those run (UpdatePatcher::applyCorePatches(): the
 * admin's "Finalize update" screen after new files are uploaded, and `console.php
 * system:run-patcher`). A fresh install starts at the latest number (install/sql/content.sql).
 *
 * A schema change to a ClientFence table, or any other one-time data change, goes here as the
 * next number: a migration is never edited or removed once released, and must be safe to run on
 * an install that already has its result (it runs once, but an interrupted run is repeated).
 * New tables also go in schema.json and install/sql/structure.sql; migration 1 creates every
 * missing one.
 */
final class Migrations
{
    public const SETTING = 'clientfence_patch';

    /** Number => method. */
    private const LIST = [
        1 => 'm1Tables',
        2 => 'm2UnverifiedSenders',
        3 => 'm3Privacy',
        4 => 'm4ClientRecords',
        5 => 'm5TicketSecrets',
        6 => 'm6SupportPin',
        7 => 'm7TldSync',
        8 => 'm8AccountingSync',
        9 => 'm9Affiliates',
        10 => 'm10SupportPinUnique',
        11 => 'm11GroupsAutoPromos',
        12 => 'm12SignInHistory',
        13 => 'm13OrderHolds',
        14 => 'm14Passkeys',
        15 => 'm15IdDocuments',
        16 => 'm16ApiLog',
        17 => 'm17BalanceAlert',
        18 => 'm18GatewayOrderPoNumber',
        19 => 'm19ClientProfileOptions',
        20 => 'm20OrderPaymentMethod',
        21 => 'm21InvoiceCustomFields',
        22 => 'm22Unused',
        23 => 'm23DnsSteps',
        24 => 'm24PasskeyRpId',
        // Step 24 again, for a database that ran its first form (it is idempotent).
        25 => 'm24PasskeyRpId',
        26 => 'm26RecordSite',
        27 => 'm27NumberSeries',
        28 => 'm28NoticeSite',
        29 => 'm29ClientEmailScope',
        30 => 'm30NameserverFive',
        31 => 'm31CategoryStore',
        32 => 'm32CategoryGateways',
        33 => 'm33TicketCc',
        34 => 'm34BrandStylesheet',
        35 => 'm35CategoryOrderCycle',
        36 => 'm36CurrencyInStore',
        37 => 'm37PromoNewClients',
        38 => 'm38TransactionClient',
        39 => 'm39ClientUserOwnClient',
        40 => 'm40IncomeWhenReceived',
        41 => 'm41BalanceReferenceLength',
        42 => 'm42RegistrarMinimumTerm',
        43 => 'm43PromoEndOfDay',
        44 => 'm44RegistrarMaximumTerm',
        45 => 'm45PromoAddons',
        46 => 'm46ClientLimit',
        47 => 'm47TicketSecretAuthor',
        48 => 'm48EmailLogSize',
        49 => 'm49HostingServerHold',
    ];

    public static function latest(): int
    {
        return (int) array_key_last(self::LIST);
    }

    /** The database's level (in setting `$param`): 0 when no migration ever ran. */
    public static function current(\PDO $pdo, string $param = self::SETTING): int
    {
        $statement = $pdo->prepare('SELECT value FROM setting WHERE param = :param');
        $statement->execute(['param' => $param]);
        $value = $statement->fetchColumn();

        return $value === false ? 0 : (int) $value;
    }

    public static function pending(\PDO $pdo): int
    {
        $current = self::current($pdo);

        return count(array_filter(array_keys(self::LIST), static fn (int $n): bool => $n > $current));
    }

    /**
     * Runs the pending migrations in order, recording the level after each. Returns the numbers
     * that ran.
     *
     * @return list<int>
     */
    public static function apply(\Pimple\Container $di): array
    {
        $steps = [];
        foreach (self::LIST as $number => $method) {
            $steps[$number] = static fn () => call_user_func([self::class, $method], $di);
        }

        $ran = self::run($di['pdo'], $steps);
        // Then each core module's own steps. During an update run in place the Module class (and so this list) can be
        // the old release's: a module new to the core gets its first steps from a numbered migration here (23).
        foreach (\ClientFence\Module::CORE_MODULES as $module) {
            ModuleMigrations::apply($di, $module);
        }

        return $ran;
    }

    /**
     * The runner behind apply() and ModuleMigrations, with the steps given (tests pass their own) and
     * the setting that keeps their level.
     *
     * @param array<int, callable(): void> $steps
     *
     * @return list<int>
     */
    public static function run(\PDO $pdo, array $steps, string $param = self::SETTING): array
    {
        ksort($steps);
        $current = self::current($pdo, $param);
        $ran = [];
        foreach ($steps as $number => $step) {
            if ($number <= $current) {
                continue;
            }
            $step();
            self::setLevel($pdo, $number, $param);
            $ran[] = $number;
        }

        return $ran;
    }

    private static function setLevel(\PDO $pdo, int $level, string $param): void
    {
        $now = date('Y-m-d H:i:s');
        $update = $pdo->prepare('UPDATE setting SET value = :value, updated_at = :now WHERE param = :param');
        $update->execute(['value' => (string) $level, 'now' => $now, 'param' => $param]);
        if ($update->rowCount() === 0 && self::current($pdo, $param) !== $level) {
            $pdo->prepare('INSERT INTO setting (param, value, public, created_at, updated_at) VALUES (:param, :value, 0, :now, :now)')
                ->execute(['param' => $param, 'value' => (string) $level, 'now' => $now]);
        }
    }

    /** 1: every ClientFence table that is missing (installs made before migrations existed). */
    private static function m1Tables(\Pimple\Container $di): void
    {
        Service::ensureTables($di, true);
    }

    /** 2: support_ticket_message_unverified (emails whose sender DKIM could not verify). */
    private static function m2UnverifiedSenders(\Pimple\Container $di): void
    {
        Service::ensureTables($di, true);
    }

    /** 3: client_marketing_optout and email_queue_unsubscribe (Client/Privacy.php). */
    private static function m3Privacy(\Pimple\Container $di): void
    {
        Service::ensureTables($di, true);
    }

    private static function m4ClientRecords(\Pimple\Container $di): void
    {
        Service::ensureTables($di, true);
    }

    // ClientFence core patch: existing installs create the ticket secret tables before use.
    private static function m5TicketSecrets(\Pimple\Container $di): void
    {
        Service::ensureTables($di, true);
    }

    // ClientFence core patch: existing installs create the Support PIN table before use.
    private static function m6SupportPin(\Pimple\Container $di): void
    {
        Service::ensureTables($di, true);
    }

    /**
     * 7: tld_registrar_cost, tld.price_locked ("Keep my price") and tld_registrar.price_sync (Servicedomain/PriceSync.php);
     * service_domain.sync_error and transfer_since (Servicedomain/DomainSync.php).
     */
    private static function m7TldSync(\Pimple\Container $di): void
    {
        Service::ensureTables($di, true);
        $db = $di['em']->getConnection();
        $columns = static fn (string $table): array => array_map(static fn ($c): string => strtolower($c->getName()), $db->createSchemaManager()->listTableColumns($table));
        if (!in_array('price_locked', $columns('tld'), true)) {
            $db->executeStatement("ALTER TABLE `tld` ADD COLUMN `price_locked` tinyint(1) NOT NULL DEFAULT '0'");
        }
        if (!in_array('price_sync', $columns('tld_registrar'), true)) {
            $db->executeStatement('ALTER TABLE `tld_registrar` ADD COLUMN `price_sync` text');
        }
        if (!in_array('sync_error', $columns('service_domain'), true)) {
            $db->executeStatement('ALTER TABLE `service_domain` ADD COLUMN `sync_error` text, ADD COLUMN `transfer_since` datetime DEFAULT NULL');
        }
    }

    /** 8: invoice_accounting_sync (Invoice/Accounting/Sync.php). */
    private static function m8AccountingSync(\Pimple\Container $di): void
    {
        Service::ensureTables($di, true);
    }

    /** 9: the client_affiliate* tables (Client/Affiliates). */
    private static function m9Affiliates(\Pimple\Container $di): void
    {
        Service::ensureTables($di, true);
    }

    /**
     * 10: ClientFence core patch: one client per Support PIN, so staff can find a client by it. Every client
     * but the first that shares a PIN gets a new unused one, then `pin` gets its unique key.
     */
    private static function m10SupportPinUnique(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        if (array_key_exists('pin', $db->createSchemaManager()->listTableIndexes('client_support_pin'))) {
            return;
        }
        $shared = $db->fetchFirstColumn('SELECT pin FROM client_support_pin GROUP BY pin HAVING COUNT(*) > 1');
        foreach ($shared as $pin) {
            $clients = $db->fetchFirstColumn('SELECT client_id FROM client_support_pin WHERE pin = ? ORDER BY client_id', [$pin]);
            foreach (array_slice($clients, 1) as $clientId) {
                \ClientFence\Mod\Client\SupportPin::renew($di, (int) $clientId);
            }
        }
        $db->executeStatement('CREATE UNIQUE INDEX `pin` ON `client_support_pin` (`pin`)');
    }

    /**
     * 11: ClientFence core patch: clients in several groups (Client/Groups.php): client_group_members, where each client's
     * group (client.client_group_id, kept as the first one) becomes their group list; promo.auto_apply (promotions
     * applied without a code).
     */
    private static function m11GroupsAutoPromos(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $schema = $db->createSchemaManager();
        if (!$schema->tablesExist(['client_group_members'])) {
            $db->executeStatement(Service::tables()['client_group_members']);
        }
        // A group that was deleted is left out.
        $db->executeStatement('INSERT INTO client_group_members (client_id, client_group_id) SELECT c.id, c.client_group_id FROM client c JOIN client_group g ON g.id = c.client_group_id
            WHERE NOT EXISTS (SELECT 1 FROM client_group_members m WHERE m.client_id = c.id AND m.client_group_id = c.client_group_id)');
        if (!in_array('auto_apply', array_map(static fn ($c): string => strtolower($c->getName()), $schema->listTableColumns('promo')), true)) {
            $db->executeStatement("ALTER TABLE `promo` ADD COLUMN `auto_apply` tinyint(1) NOT NULL DEFAULT '0'");
        }
    }

    /**
     * 12: ClientFence core patch: sign-in details on FOSSBilling's login history (Clientfence/SignInHistory.php): country,
     * asn, network, browser and session_id on both tables, and the authorized user (user_id, with its index) on the
     * client one. One column at a time, so an interrupted run adds only what is missing.
     */
    private static function m12SignInHistory(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $schema = $db->createSchemaManager();
        $details = ['country' => 'varchar(2)', 'asn' => 'bigint(20)', 'network' => 'varchar(128)', 'browser' => 'varchar(64)', 'session_id' => 'varchar(32)'];
        foreach (['activity_client_history' => ['user_id' => 'bigint(20)'] + $details, 'activity_admin_history' => $details] as $table => $columns) {
            $have = array_map(static fn ($c): string => strtolower($c->getName()), $schema->listTableColumns($table));
            foreach (array_diff_key($columns, array_flip($have)) as $name => $type) {
                $db->executeStatement("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$type} DEFAULT NULL");
            }
        }
        foreach (['activity_client_history' => ['user_id_idx' => 'user_id', 'client_signin_session_idx' => 'session_id'], 'activity_admin_history' => ['admin_signin_session_idx' => 'session_id']] as $table => $indexes) {
            $have = $schema->listTableIndexes($table);
            foreach (array_diff_key($indexes, $have) as $index => $column) {
                $db->executeStatement("CREATE INDEX `{$index}` ON `{$table}` (`{$column}`)");
            }
        }
    }

    /** 13: ClientFence core patch: client_order_hold, orders held for review (Order/Holds.php). */
    private static function m13OrderHolds(\Pimple\Container $di): void
    {
        if (!$di['dbal']->createSchemaManager()->tablesExist(['client_order_hold'])) {
            $di['dbal']->executeStatement(Service::tables()['client_order_hold']);
        }
    }

    /** 14: client_passkey, the passkeys of client, user and staff logins (Client/Passkeys.php). */
    private static function m14Passkeys(\Pimple\Container $di): void
    {
        if (!$di['dbal']->createSchemaManager()->tablesExist(['client_passkey'])) {
            $di['dbal']->executeStatement(Service::tables()['client_passkey']);
        }
    }

    /** 15: ClientFence core patch: client_id_document, the ID documents of clients (Client/IdDocuments.php). */
    private static function m15IdDocuments(\Pimple\Container $di): void
    {
        if (!$di['dbal']->createSchemaManager()->tablesExist(['client_id_document'])) {
            $di['dbal']->executeStatement(Service::tables()['client_id_document']);
        }
    }

    /** 16: ClientFence core patch: activity_api, the API request log (Activity/ApiLog.php). */
    private static function m16ApiLog(\Pimple\Container $di): void
    {
        if (!$di['dbal']->createSchemaManager()->tablesExist(['activity_api'])) {
            $di['dbal']->executeStatement(Service::tables()['activity_api']);
        }
    }

    /** 17: ClientFence core patch: client_balance_alert, the clients' low balance alerts (Client/BalanceAlert.php). */
    private static function m17BalanceAlert(\Pimple\Container $di): void
    {
        if (!$di['dbal']->createSchemaManager()->tablesExist(['client_balance_alert'])) {
            $di['dbal']->executeStatement(Service::tables()['client_balance_alert']);
        }
    }

    /**
     * 18: ClientFence core patch: pay_gateway.position, the order of the payment methods (GitHub #43); client.po_number and
     * invoice.po_number, the purchase order number (GitHub #31). Safe to run again: each column is added only once.
     */
    private static function m18GatewayOrderPoNumber(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $columns = static fn (string $table): array => array_map(static fn ($c): string => strtolower($c->getName()), $db->createSchemaManager()->listTableColumns($table));
        if (!in_array('position', $columns('pay_gateway'), true)) {
            $db->executeStatement("ALTER TABLE `pay_gateway` ADD COLUMN `position` int(11) NOT NULL DEFAULT '0'");
            // Existing gateways keep the order clients saw before: online methods first, then manual ones, each by id.
            $gateways = $di['mod_service']('Invoice', 'PayGateway');
            $order = [];
            foreach ($db->fetchAllKeyValue('SELECT id, gateway FROM pay_gateway ORDER BY id') as $id => $code) {
                $model = $di['db']->dispense('PayGateway');
                $model->gateway = (string) $code;
                $order[] = [is_a($gateways->getAdapterClassName($model), \Payment_Adapter_Custom::class, true), (int) $id];
            }
            sort($order);
            foreach ($order as $i => [, $id]) {
                $db->update('pay_gateway', ['position' => $i + 1], ['id' => $id]);
            }
        }
        foreach (['client', 'invoice'] as $table) {
            if (!in_array('po_number', $columns($table), true)) {
                $db->executeStatement("ALTER TABLE `{$table}` ADD COLUMN `po_number` varchar(64) DEFAULT NULL");
            }
        }
    }

    /**
     * 19: ClientFence core patch: the WHMCS client profile options (overdue notices, separate invoices, automatic charges
     * as WHMCS "Disable CC Processing" reversed, single sign-on, automatic status update) and the Mass Mailer's
     * "Marketing email" box. Also removes the marketing opt-outs a Blesta, ClientExec, Upmind, FOSSBilling or Paymenter
     * import wrote for every client by mistake (its snapshot said "not opted in"). Safe to run again.
     */
    private static function m19ClientProfileOptions(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $columns = static fn (string $table): array => array_map(static fn ($c): string => strtolower($c->getName()), $db->createSchemaManager()->listTableColumns($table));
        $client = $columns('client');
        foreach (['overdue_notices' => 1, 'separate_invoices' => 0, 'auto_charge' => 1, 'allow_sso' => 1, 'status_update' => 1] as $column => $default) {
            if (!in_array($column, $client, true)) {
                $db->executeStatement("ALTER TABLE `client` ADD COLUMN `{$column}` tinyint(1) NOT NULL DEFAULT '{$default}'");
            }
        }
        if ($db->createSchemaManager()->tablesExist(['mod_massmailer']) && !in_array('marketing', $columns('mod_massmailer'), true)) {
            $db->executeStatement("ALTER TABLE `mod_massmailer` ADD COLUMN `marketing` tinyint(1) NOT NULL DEFAULT '1'");
        }
        // An import needs a fresh install, so every "whmcs" opt-out of such an install came from that import.
        if ($db->fetchOne('SELECT 1 FROM mod_clientfence_state WHERE name = ?', [Whmcs\Run::STATE]) !== false
            && Whmcs\Import::system(Whmcs\Import::settings($di)) !== 'WHMCS') {
            $removed = $db->executeStatement("DELETE FROM client_marketing_optout WHERE source = 'whmcs'");
            if ($removed > 0) {
                $di['logger']->info('Removed %s marketing email opt-outs written by mistake by the %s import', $removed, Whmcs\Import::system(Whmcs\Import::settings($di)));
            }
        }
    }

    /** 20: client_order.gateway_id, the service's payment method (WHMCS): its renewal invoices preselect it. */
    private static function m20OrderPaymentMethod(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $columns = array_map(static fn ($c): string => strtolower($c->getName()), $db->createSchemaManager()->listTableColumns('client_order'));
        if (!in_array('gateway_id', $columns, true)) {
            $db->executeStatement('ALTER TABLE `client_order` ADD COLUMN `gateway_id` bigint(20) DEFAULT NULL');
        }
    }

    /**
     * 21: invoice.buyer_custom, the custom client fields with Show on Invoice that an invoice copies when it is made
     * (Client/CustomFields.php), so a later profile change leaves old invoices as they were. Safe to run again.
     */
    private static function m21InvoiceCustomFields(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $columns = array_map(static fn ($c): string => strtolower($c->getName()), $db->createSchemaManager()->listTableColumns('invoice'));
        if (!in_array('buyer_custom', $columns, true)) {
            $db->executeStatement('ALTER TABLE `invoice` ADD COLUMN `buyer_custom` mediumtext DEFAULT NULL');
        }
    }

    // 22: no longer used.
    private static function m22Unused(\Pimple\Container $di): void
    {
    }

    // 23: DNS hosting's own steps (its table), for an update from a release whose core module list lacks it.
    private static function m23DnsSteps(\Pimple\Container $di): void
    {
        ModuleMigrations::apply($di, 'servicednshosting');
    }

    /** 24: client_passkey.rp_id, the WebAuthn RP ID (host name) a passkey was made for; NULL: the primary site's. */
    private static function m24PasskeyRpId(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $columns = array_map(static fn ($c): string => strtolower($c->getName()), $db->createSchemaManager()->listTableColumns('client_passkey'));
        if (!in_array('rp_id', $columns, true)) {
            $db->executeStatement('ALTER TABLE `client_passkey` ADD COLUMN `rp_id` varchar(253) DEFAULT NULL');
        }
        // A database that ran this step's first form has `site` (a site key, no host name). A passkey made on another
        // host gets an RP ID no host has (''): never offered again, but it still counts for the two-factor rule until
        // staff remove it, so the password alone cannot replace it.
        if (in_array('site', $columns, true)) {
            $db->executeStatement("UPDATE `client_passkey` SET `rp_id` = '' WHERE `site` IS NOT NULL");
            $db->executeStatement('ALTER TABLE `client_passkey` DROP COLUMN `site`');
        }
    }

    /**
     * 26: the site each client, order, invoice, quote, ticket and queued email was made on (ClientFence\Site::stamp()):
     * a `site` column, NULL (the primary site) on every row there. Safe to run again.
     */
    private static function m26RecordSite(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $schema = $db->createSchemaManager();
        foreach (['client', 'client_order', 'invoice', 'invoice_quote', 'support_ticket', 'email_queue'] as $table) {
            if ($schema->tablesExist([$table]) && !in_array('site', array_map(static fn ($c): string => strtolower($c->getName()), $schema->listTableColumns($table)), true)) {
                $db->executeStatement("ALTER TABLE `{$table}` ADD COLUMN `site` varchar(255) DEFAULT NULL");
            }
        }
    }

    /**
     * 27: the sites' own number series (ClientFence\NumberSeries): the counter of each prefix, and a quote's own number
     * (invoice_quote.serie and nr; NULL on every quote there, which shows its id). Safe to run again.
     */
    private static function m27NumberSeries(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $schema = $db->createSchemaManager();
        if (!$schema->tablesExist(['invoice_number_counter'])) {
            $db->executeStatement(Service::tables()['invoice_number_counter']);
        }
        $columns = $schema->tablesExist(['invoice_quote']) ? array_map(static fn ($c): string => strtolower($c->getName()), $schema->listTableColumns('invoice_quote')) : null;
        if ($columns !== null && !in_array('serie', $columns, true)) {
            $db->executeStatement('ALTER TABLE `invoice_quote` ADD COLUMN `serie` varchar(50) DEFAULT NULL');
        }
        if ($columns !== null && !in_array('nr', $columns, true)) {
            $db->executeStatement('ALTER TABLE `invoice_quote` ADD COLUMN `nr` bigint(20) DEFAULT NULL');
        }
    }

    /**
     * 28: the site of each client notification (the record it is about; NULL: about no record) and of each logged
     * email (the site it was built on, NULL: the primary site), so a site that keeps its records apart shows only its
     * own (ClientFence\Site::recordScope()). NULL on every row there. Safe to run again.
     */
    private static function m28NoticeSite(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $schema = $db->createSchemaManager();
        foreach (['mod_clientfence_notification', 'activity_client_email'] as $table) {
            if ($schema->tablesExist([$table]) && !in_array('site', array_map(static fn ($c): string => strtolower($c->getName()), $schema->listTableColumns($table)), true)) {
                $db->executeStatement("ALTER TABLE `{$table}` ADD COLUMN `site` varchar(255) DEFAULT NULL");
            }
        }
    }

    /**
     * 29: ClientFence core patch: separate accounts with the same email (ClientFence\Site::emailScope()). Each client gets
     * the pool of accounts it is in (client.email_scope, '' for the shared pool on every row there) and its email is
     * unique once per pool: the new key is made before the old one goes, so the email stays unique all along. A Google
     * account may be linked once in each pool (Client\Google), so its id is no longer unique. Safe to run again.
     */
    private static function m29ClientEmailScope(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $schema = $db->createSchemaManager();
        $has = static fn (string $table, string $column): bool => $schema->tablesExist([$table])
            && in_array($column, array_map(static fn ($c): string => strtolower($c->getName()), $schema->listTableColumns($table)), true);
        if ($has('client', 'email') && !$has('client', 'email_scope')) {
            $db->executeStatement("ALTER TABLE `client` ADD COLUMN `email_scope` varchar(255) NOT NULL DEFAULT ''");
        }
        foreach (['client' => ['email', 'email_scope', 'UNIQUE INDEX `email_scope` ON `client` (`email`, `email_scope`)', 'email_scope'], 'client_google' => ['google', 'google_sub', 'INDEX `google_sub` ON `client_google` (`google_sub`)', 'google_sub']] as $table => [$old, $new, $index, $column]) {
            if (!$has($table, $column)) {
                continue;
            }
            $indexes = $schema->listTableIndexes($table);
            if (!array_key_exists($new, $indexes)) {
                $db->executeStatement('CREATE ' . $index);
            }
            if (array_key_exists($old, $indexes)) {
                $schema->dropIndex($old, $table);
            }
        }
    }

    private static function m30NameserverFive(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $schema = $db->createSchemaManager();
        foreach (['service_domain' => 255, 'service_hosting_server' => 100] as $table => $length) {
            if (!in_array('ns5', array_map(static fn ($c): string => strtolower($c->getName()), $schema->listTableColumns($table)), true)) {
                $db->executeStatement("ALTER TABLE `{$table}` ADD COLUMN `ns5` varchar({$length}) DEFAULT NULL AFTER `ns4`");
            }
        }
        if ($db->fetchOne('SELECT 1 FROM setting WHERE param = ?', ['nameserver_5']) === false) {
            $now = date('Y-m-d H:i:s');
            $db->insert('setting', ['param' => 'nameserver_5', 'value' => null, 'public' => 0, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private static function m31CategoryStore(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $schema = $db->createSchemaManager();
        $fields = ['headline' => 'varchar(255) DEFAULT NULL', 'tagline' => 'varchar(255) DEFAULT NULL', 'features' => 'mediumtext DEFAULT NULL'];
        foreach (['product_category' => ['slug' => 'varchar(255) DEFAULT NULL', 'hidden' => 'tinyint(1) NOT NULL DEFAULT 0'] + $fields, 'product_translation' => $fields] as $table => $definitions) {
            $columns = $schema->listTableColumns($table);
            foreach ($definitions as $name => $definition) {
                if (!isset($columns[$name])) {
                    $db->executeStatement("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$definition}");
                }
            }
        }
        if (!isset($schema->listTableIndexes('product_category')['slug'])) {
            $db->executeStatement('CREATE UNIQUE INDEX `slug` ON `product_category` (`slug`)');
        }
        foreach ($db->fetchAllAssociative('SELECT id, title FROM product_category WHERE slug IS NULL ORDER BY id') as $row) {
            $base = $di['tools']->slug($row['title']);
            $slug = \ClientFence\Mod\Product\Service::availableCategorySlug($db, $base === '' ? 'category-' . $row['id'] : $base);
            $db->update('product_category', ['slug' => $slug], ['id' => $row['id']]);
        }
    }

    private static function m32CategoryGateways(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $columns = $db->createSchemaManager()->listTableColumns('product_category');
        if (!isset($columns['gateways'])) {
            $db->executeStatement('ALTER TABLE product_category ADD COLUMN gateways mediumtext DEFAULT NULL');
        }
    }

    /** 33: support_ticket_cc (Support/TicketCc.php), before a ticket is opened with CC recipients. */
    private static function m33TicketCc(\Pimple\Container $di): void
    {
        if (!$di['dbal']->createSchemaManager()->tablesExist(['support_ticket_cc'])) {
            $di['dbal']->executeStatement(Service::tables()['support_ticket_cc']);
        }
    }

    /**
     * 34: the brand stylesheet written again where a custom brand color is saved, so dark-mode links take the readable
     * link color (Branding::palette() 'dark_link', GitHub #109). The saved color and sign-in style stay. Safe to run again.
     */
    private static function m34BrandStylesheet(\Pimple\Container $di): void
    {
        Branding::forget();
        $brand = Branding::get($di);
        if (!$brand['custom']) {
            return;
        }
        try {
            Branding::save($di, $brand['color'], $brand['login_style']);
        } catch (\ClientFence\InformationException $e) {
            // The old stylesheet stays in use; saving the branding again writes the new one.
            $di['logger']->warning('ClientFence: the brand stylesheet was not written again: %s', $e->getMessage());
        }
    }

    /** 35 (CF-419): a product category's store order (0 keeps today's order) and the billing cycle it opens on. */
    private static function m35CategoryOrderCycle(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $columns = $db->createSchemaManager()->listTableColumns('product_category');
        foreach (['sort_order' => 'int(11) NOT NULL DEFAULT 0', 'store_cycle' => 'varchar(10) DEFAULT NULL'] as $name => $definition) {
            if (!isset($columns[$name])) {
                $db->executeStatement("ALTER TABLE `product_category` ADD COLUMN `{$name}` {$definition}");
            }
        }
    }

    /** 36 (CF-420): whether a currency is offered in the store and client area; every existing one stays on. */
    private static function m36CurrencyInStore(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        if (!isset($db->createSchemaManager()->listTableColumns('currency')['in_store'])) {
            $db->executeStatement('ALTER TABLE `currency` ADD COLUMN `in_store` tinyint(1) NOT NULL DEFAULT 1');
        }
    }

    /** 37: promo.new_clients_only, the promotion's "New clients only" switch (Product\Service::isNewClient()), off for every promotion. */
    private static function m37PromoNewClients(\Pimple\Container $di): void
    {
        if (!isset($di['dbal']->createSchemaManager()->listTableColumns('promo')['new_clients_only'])) {
            $di['dbal']->executeStatement("ALTER TABLE `promo` ADD COLUMN `new_clients_only` tinyint(1) NOT NULL DEFAULT '0'");
        }
    }

    /**
     * 38 (CF-414): ClientFence core patch: transaction.client_id, the client of a payment without an invoice (an imported
     * WHMCS payment whose invoice is gone); NULL: the payment's client is its invoice's.
     */
    private static function m38TransactionClient(\Pimple\Container $di): void
    {
        $schema = $di['dbal']->createSchemaManager();
        if ($schema->tablesExist(['transaction']) && !isset($schema->listTableColumns('transaction')['client_id'])) {
            $di['dbal']->executeStatement('ALTER TABLE `transaction` ADD COLUMN `client_id` bigint(20) DEFAULT NULL, ADD KEY `transaction_client_id_idx` (`client_id`)');
        }
    }

    /** CF-474: an account owner's own sign-in as a user of other accounts (Client\Users, the proxy user). */
    private static function m39ClientUserOwnClient(\Pimple\Container $di): void
    {
        $schema = $di['dbal']->createSchemaManager();
        if ($schema->tablesExist(['client_user']) && !isset($schema->listTableColumns('client_user')['own_client_id'])) {
            $di['dbal']->executeStatement('ALTER TABLE `client_user` ADD COLUMN `own_client_id` bigint(20) DEFAULT NULL, ADD UNIQUE KEY `own_client_id` (`own_client_id`)');
        }
    }

    /**
     * 40 (CF-476): income is counted when the money comes in and taken off when it goes out (Invoice\Service::countIncome()).
     * Counted again: paid Add funds invoices and their credit notes (patch 130 and the earlier rule took them out), invoices
     * paid with account credit (now only what else paid them; a refund paid out still takes off its whole amount), and
     * invoices refunded to account credit (that money stays income). Left as they are: imported invoices (the import counted
     * them its way) and Mass Pay invoices (unchanged).
     */
    private static function m40IncomeWhenReceived(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $meta = \ClientFence\Mod\Invoice\Service::REFUND_TO_CREDIT;
        $toCredit = "b.type = 'invoice' AND b.amount > 0 AND b.description LIKE 'Refund of invoice % to account credit'";
        // A full refund to account credit kept the money: its credit note takes nothing off (Service::refundToCredit() now).
        // Read first, then written by id: rel_id is text, and strict mode refuses an UPDATE that converts it to a number.
        $notes = $db->fetchFirstColumn("SELECT i.id FROM invoice i WHERE i.base_income < 0 AND EXISTS (SELECT 1 FROM client_balance b WHERE b.client_id = i.client_id AND b.rel_id = i.id AND {$toCredit})");
        if ($notes !== []) {
            $db->executeStatement('UPDATE invoice SET base_income = 0 WHERE id IN (' . implode(',', array_map('intval', $notes)) . ')');
        }
        // A part refund to credit made before: noted on its invoice as refundToCredit() notes one now, unless that invoice has a
        // note already (a run repeated). Its credit note has no income; the invoice notes "... to account credit, credit note #N."
        $noted = [];
        foreach ($db->fetchAllAssociative("SELECT b.client_id, b.rel_id, b.amount FROM client_balance b JOIN invoice cn ON cn.id = b.rel_id AND cn.base_income IS NULL WHERE {$toCredit} ORDER BY b.id") as $row) {
            $source = (int) $db->fetchOne("SELECT i.id FROM invoice i WHERE i.client_id = ? AND i.notes LIKE ? AND NOT EXISTS (SELECT 1 FROM mod_clientfence_import_map im WHERE im.entity IN ('invoice', 'note') AND im.target_id = i.id)", [(int) $row['client_id'], '%to account credit, credit note #' . $row['rel_id'] . '.%']);
            if ($source === 0 || (!isset($noted[$source]) && $db->fetchOne("SELECT 1 FROM extension_meta WHERE extension = 'mod_invoice' AND rel_type = 'invoice' AND rel_id = ? AND meta_key = ?", [(string) $source, $meta]) !== false)) {
                continue;
            }
            $noted[$source] = true;
            $now = date('Y-m-d H:i:s');
            $db->insert('extension_meta', ['client_id' => (int) $row['client_id'], 'extension' => 'mod_invoice', 'rel_type' => 'invoice', 'rel_id' => (string) $source, 'meta_key' => $meta, 'meta_value' => (string) round((float) $row['amount'], 2), 'created_at' => $now, 'updated_at' => $now]);
        }
        $deposit = "EXISTS (SELECT 1 FROM invoice_item d WHERE d.invoice_id = m.id AND d.type = 'deposit')";
        $ids = array_map('intval', $db->fetchFirstColumn(
            "SELECT m.id FROM invoice m WHERE NOT EXISTS (SELECT 1 FROM mod_clientfence_import_map im WHERE im.entity IN ('invoice', 'note') AND im.target_id = m.id)
               AND NOT " . \ClientFence\Mod\Invoice\MassPay::sql('m.id') . "
               AND ((m.status IN ('paid', 'refunded') AND {$deposit})
                 OR (m.status IN ('paid', 'refunded') AND NOT {$deposit} AND (SELECT SUM(l.price * l.quantity) FROM invoice_item l WHERE l.invoice_id = m.id) > 0
                   AND " . \ClientFence\Mod\Invoice\Service::CREDIT_SQL . ' > 0.005))'
        ));
        $ids = array_unique([...$ids, ...array_keys($noted)]);
        sort($ids);
        foreach ($ids as $id) {
            $invoice = $di['db']->getExistingModelById('Invoice', $id, 'Invoice not found');
            // At the rate stored when it was paid (amount / rate, as the import counts); one without (a credit note): today's,
            // so one whose currency was deleted since is left as it is.
            $rate = (float) $invoice->currency_rate ?: null;
            if ($rate === null && $db->fetchOne('SELECT 1 FROM currency WHERE code = ?', [(string) $invoice->currency]) === false) {
                continue;
            }
            $di['mod_service']('Invoice')->countIncome($invoice, $rate);
        }
    }

    private static function m41BalanceReferenceLength(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        // SQLite does not enforce VARCHAR lengths.
        if (!$db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
            return;
        }

        $length = $db->createSchemaManager()->listTableColumns('client_balance')['rel_id']->getLength();
        if ($length !== null && $length < 255) {
            $db->executeStatement('ALTER TABLE `client_balance` MODIFY COLUMN `rel_id` varchar(255) DEFAULT NULL');
        }
    }

    private static function m42RegistrarMinimumTerm(\Pimple\Container $di): void
    {
        $schema = $di['dbal']->createSchemaManager();
        if ($schema->tablesExist(['tld_registrar_cost']) && !isset($schema->listTableColumns('tld_registrar_cost')['min_years'])) {
            $di['dbal']->executeStatement('ALTER TABLE `tld_registrar_cost` ADD COLUMN `min_years` int DEFAULT NULL');
        }
        if ($schema->tablesExist(['mod_clientfence_state'])) {
            $di['dbal']->executeStatement("DELETE FROM mod_clientfence_state WHERE name LIKE 'tld!_prices!_%' ESCAPE '!' OR (name LIKE 'tld!_sync!_%' ESCAPE '!' AND name NOT LIKE 'tld!_sync!_mail!_%' ESCAPE '!')");
        }
    }

    /** 43 (CF-761): a promotion's end date saved as the start of its day now lasts through that day. Safe to run again. */
    private static function m43PromoEndOfDay(\Pimple\Container $di): void
    {
        $di['dbal']->executeStatement("UPDATE `promo` SET `end_at` = REPLACE(`end_at`, ' 00:00:00', ' 23:59:59') WHERE `end_at` LIKE '% 00:00:00'");
    }

    /** 44 (CF-826): the registrar's longest term of a TLD. */
    private static function m44RegistrarMaximumTerm(\Pimple\Container $di): void
    {
        $schema = $di['dbal']->createSchemaManager();
        if ($schema->tablesExist(['tld_registrar_cost']) && !isset($schema->listTableColumns('tld_registrar_cost')['max_years'])) {
            $di['dbal']->executeStatement('ALTER TABLE `tld_registrar_cost` ADD COLUMN `max_years` int DEFAULT NULL');
        }
        // As for the minimum term: the price lists are fetched again, now with the new column.
        self::m42RegistrarMinimumTerm($di);
    }

    /** 45 (CF-845): promo_option.include_addons, the promotion's "Also discount add-ons" switch (Product\Options), off for every promotion. */
    private static function m45PromoAddons(\Pimple\Container $di): void
    {
        $schema = $di['dbal']->createSchemaManager();
        if ($schema->tablesExist(['promo_option']) && !isset($schema->listTableColumns('promo_option')['include_addons'])) {
            $di['dbal']->executeStatement('ALTER TABLE `promo_option` ADD COLUMN `include_addons` tinyint(1) NOT NULL DEFAULT 0');
        }
    }

    private static function m46ClientLimit(\Pimple\Container $di): void
    {
        if (!isset($di['dbal']->createSchemaManager()->listTableColumns('product')['client_limit'])) {
            $di['dbal']->executeStatement('ALTER TABLE product ADD COLUMN client_limit int DEFAULT NULL');
        }
    }

    private static function m47TicketSecretAuthor(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        if (!isset($db->createSchemaManager()->listTableColumns('support_ticket_secret')['added_by_admin_id'])) {
            $db->executeStatement('ALTER TABLE support_ticket_secret ADD COLUMN added_by_admin_id bigint(20) DEFAULT NULL');
        }
    }

    /** 48 (CF-914): the email log takes an email as large as the queue does (email_queue.content). */
    private static function m48EmailLogSize(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        // SQLite does not limit TEXT.
        if (!$db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
            return;
        }

        $length = $db->createSchemaManager()->listTableColumns('activity_client_email')['content_html']->getLength();
        if ($length !== null && $length < 16777215) {
            $db->executeStatement('ALTER TABLE `activity_client_email` MODIFY COLUMN `content_html` mediumtext DEFAULT NULL');
        }
    }

    private static function m49HostingServerHold(\Pimple\Container $di): void
    {
        $db = $di['dbal'];
        $schema = $db->createSchemaManager();
        if (!isset($schema->listTableColumns('service_hosting_server')['held'])) {
            $column = $db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
                ? 'tinyint(1) NOT NULL DEFAULT 0 AFTER active'
                : 'integer NOT NULL DEFAULT 0';
            $db->executeStatement('ALTER TABLE service_hosting_server ADD COLUMN held ' . $column);
        }
        if ($schema->tablesExist(['mod_clientfence_import_map'])) {
            // An account of an order made here shows that the server was already in use; any other imported one waits.
            // Compared in PHP: one query over both lists takes minutes on a large shop (client_order.service_id has no index).
            $imported = $db->fetchFirstColumn("SELECT o.service_id FROM client_order o JOIN mod_clientfence_import_map m ON m.target_id = o.id
                WHERE o.service_type = 'hosting' AND o.service_id IS NOT NULL AND m.source = 'whmcs' AND m.entity = 'service'");
            $servers = $db->fetchFirstColumn("SELECT s.id FROM service_hosting_server s JOIN mod_clientfence_import_map m ON m.target_id = s.id
                WHERE s.active = 0 AND s.held = 0 AND m.source = 'whmcs' AND m.entity = 'server'");
            foreach ($servers as $id) {
                if (array_diff($db->fetchFirstColumn('SELECT id FROM service_hosting WHERE service_hosting_server_id = ?', [$id]), $imported) === []) {
                    $db->executeStatement('UPDATE service_hosting_server SET held = 1 WHERE id = ?', [$id]);
                }
            }
        }
    }
}
