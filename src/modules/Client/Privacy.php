<?php

declare(strict_types=1);

namespace ClientFence\Mod\Client;

use ClientFence\InformationException;
use Doctrine\DBAL\Connection;

/**
 * ClientFence: privacy tools (release plan R10). Both switches are off by default and live on the
 * Privacy tab of System → Settings → Clients (mod_client settings):
 *
 * - privacy_tools: staff export a client's data as a JSON file (permission "export") and
 *   anonymize a client (permission "delete"); the client downloads the same file on the profile
 *   page (/my-data, the account owner only) and asks for the account to be deleted, which opens
 *   a ticket for staff.
 * - marketing_optout: a client turns marketing email (Mass Mailer) off on the profile page, or
 *   with the one-click link every marketing mass email then carries (/unsubscribe/<id>/<token>, also as
 *   List-Unsubscribe headers, RFC 8058). Staff set it on the client's profile (Marketing Emails Opt-in) in any case,
 *   and Mass Mailer always skips opted-out clients for a marketing message. Service email
 *   (invoices, tickets, sign-in) is not marketing and always goes.
 * - marketing_optout_signup: while the opt-out is on, a new client can refuse marketing email when the account is
 *   made: a box, never ticked, in the sign-up forms (mod_client_signup_marketing). "Continue with Google" takes the
 *   answer along; an account it makes from the sign-in page is asked right after (Google::missingFields()).
 *
 * Anonymizing keeps the money records (orders, invoices, payments, balance, quotes, affiliate ledger) and erases
 * the person: names, email, address, phone, IP addresses and notes become placeholders or empty,
 * ticket messages, sent emails and sign-in history are removed, sign-in stops. The business
 * identifiers on invoices (company, VAT and company number, country) stay for tax records. It is
 * refused while the client has a live service, an unpaid invoice or an affiliate payout request waiting.
 */
final class Privacy
{
    public const OPTOUT_TABLE = 'client_marketing_optout';
    public const UNSUBSCRIBE_TABLE = 'email_queue_unsubscribe';
    public const ANONYMIZED_DOMAIN = 'anonymized.invalid';
    public const DELETION_SUBJECT = 'Account deletion request';

    /** Orders in these states are live services: anonymizing waits until they are canceled. */
    private const LIVE_ORDERS = ['active', 'pending_setup', 'failed_setup', 'failed_renew', 'suspended'];

    private const REMOVED = '[Removed: the client was anonymized.]';

    public static function toolsOn(\Pimple\Container $di): bool
    {
        return self::setting($di, 'privacy_tools');
    }

    public static function optOutOn(\Pimple\Container $di): bool
    {
        return self::setting($di, 'marketing_optout');
    }

    /** Whether a new client is asked at sign-up. */
    public static function asksAtSignup(\Pimple\Container $di): bool
    {
        return self::optOutOn($di) && self::setting($di, 'marketing_optout_signup');
    }

    /**
     * Everything kept about the client, without secrets (password hash, API token, invoice and
     * ticket links). Private notes and documents are included only in staff exports.
     *
     * @return array<string, mixed>
     */
    public static function export(\Pimple\Container $di, int $clientId, bool $includeStaffData = false): array
    {
        $db = self::db($di);
        $client = $db->fetchAssociative('SELECT * FROM client WHERE id = ?', [$clientId]);
        if ($client === false) {
            throw new InformationException('Client not found', [], 404);
        }
        // Secrets, and the staff's own fields about the client (notes, group, import and referral marks).
        foreach (['pass', 'salt', 'api_token', 'notes', 'aid', 'referred_by', 'client_group_id', 'tax_exempt', 'role', 'auth_type', 'overdue_notices', 'separate_invoices', 'auto_charge', 'allow_sso', 'status_update'] as $column) {
            unset($client[$column]);
        }
        // Custom client fields only staff see (Client/CustomFields.php) stay out of the client's own export, and a
        // Password answer shows as ******** there; staff get it in clear.
        $customConfig = $di['mod_config']('client');
        foreach ($includeStaffData ? [] : CustomFields::all($customConfig) as $name => $field) {
            if ($field['admin_only']) {
                unset($client[$name]);
            }
        }
        $client = $includeStaffData ? CustomFields::staffValues($di, $customConfig, $client) : CustomFields::maskPasswords($customConfig, $client);
        $invoiceIds = array_map(intval(...), $db->fetchFirstColumn('SELECT id FROM invoice WHERE client_id = ?', [$clientId]));
        $ticketIds = array_map(intval(...), $db->fetchFirstColumn('SELECT id FROM support_ticket WHERE client_id = ?', [$clientId]));
        $in = static fn (array $ids): string => $ids === [] ? '0' : implode(',', $ids);

        $tickets = self::rows($db, 'SELECT id, subject, status, priority, created_at, updated_at FROM support_ticket WHERE client_id = ? ORDER BY id', [$clientId]);
        $messages = self::rows($db, 'SELECT id, support_ticket_id, CASE WHEN admin_id IS NULL THEN \'you\' ELSE \'staff\' END AS author, content, created_at FROM support_ticket_message WHERE support_ticket_id IN (' . $in($ticketIds) . ') ORDER BY id');
        foreach ($tickets as $i => $ticket) {
            $tickets[$i]['messages'] = array_values(array_filter($messages, static fn (array $m): bool => (int) $m['support_ticket_id'] === (int) $ticket['id']));
        }

        $data = [
            'exported_at' => date('c'),
            'client' => $client,
            'marketing_email' => self::optedOut($db, $clientId) ? 'off' : 'on',
            'authorized_users' => self::rows($db, 'SELECT COALESCE(o.email, u.email) AS email, COALESCE(o.first_name, u.first_name) AS first_name, COALESCE(o.last_name, u.last_name) AS last_name, a.permissions, a.owner, a.created_at, a.last_login_at FROM client_user_account a JOIN client_user u ON u.id = a.user_id LEFT JOIN client o ON o.id = u.own_client_id WHERE a.client_id = ?', [$clientId]),
            'contacts' => self::rows($db, 'SELECT first_name, last_name, company, email, phone_cc, phone, address_1, address_2, city, state, postcode, country, tax_id, emails, created_at FROM ' . Contacts::TABLE . ' WHERE client_id = ? ORDER BY id', [$clientId]),
            'orders' => self::rows($db, 'SELECT id, title, status, period, quantity, price, discount, currency, form_id, config, created_at, activated_at, expires_at, suspended_at, canceled_at FROM client_order WHERE client_id = ? ORDER BY id', [$clientId]),
            'domains' => self::rows($db, 'SELECT sld, tld, ns1, ns2, ns3, ns4, ns5, period, privacy, contact_email, contact_company, contact_first_name, contact_last_name, contact_address1, contact_address2, contact_city, contact_state, contact_postcode, contact_country, contact_phone_cc, contact_phone, registered_at, expires_at FROM service_domain WHERE client_id = ?', [$clientId]),
            'invoices' => self::rows($db, 'SELECT id, serie, nr, currency, status, buyer_first_name, buyer_last_name, buyer_company, buyer_company_vat, buyer_company_number, buyer_address, buyer_city, buyer_state, buyer_country, buyer_zip, buyer_phone, buyer_phone_cc, buyer_email, buyer_custom, taxname, taxrate, due_at, paid_at, created_at FROM invoice WHERE client_id = ? ORDER BY id', [$clientId]),
            'invoice_items' => self::rows($db, 'SELECT invoice_id, title, period, quantity, unit, price, taxed, created_at FROM invoice_item WHERE invoice_id IN (' . $in($invoiceIds) . ') ORDER BY id'),
            'payments' => self::rows($db, 'SELECT invoice_id, txn_id, amount, currency, type, status, created_at FROM `transaction` WHERE invoice_id IN (' . $in($invoiceIds) . ') ORDER BY id'),
            'balance' => self::rows($db, 'SELECT type, amount, description, created_at FROM client_balance WHERE client_id = ? ORDER BY id', [$clientId]),
            'quotes' => self::rows($db, 'SELECT id, first_name, last_name, company, email, country, currency, subject, stage, valid_until, customer_notes, sent_at, accepted_at, declined_at, created_at FROM invoice_quote WHERE client_id = ? ORDER BY id', [$clientId]),
            'tickets' => $tickets,
            'emails_sent' => self::rows($db, 'SELECT sender, recipients, subject, content_text, created_at FROM activity_client_email WHERE client_id = ? ORDER BY id', [$clientId]),
            // The sign-in details too (Clientfence/SignInHistory.php), not the session id: it would sign in as that session.
            'sign_ins' => self::rows($db, 'SELECT h.ip, h.created_at, COALESCE(o.email, u.email) AS authorized_user, h.country, h.asn, h.network, h.browser FROM activity_client_history h LEFT JOIN client_user u ON u.id = h.user_id LEFT JOIN client o ON o.id = u.own_client_id WHERE h.client_id = ? ORDER BY h.id', [$clientId]),
            // The client's own affiliate account (Affiliates/); referred clients are other people.
            'affiliate' => self::rows($db, 'SELECT code, status, commission_type, commission_amount, onetime, created_at FROM client_affiliate WHERE client_id = ?', [$clientId]),
            'affiliate_entries' => self::rows($db, 'SELECT e.type, e.status, e.amount, e.currency, e.note, e.clears_at, e.created_at FROM client_affiliate_entry e JOIN client_affiliate a ON a.id = e.affiliate_id WHERE a.client_id = ? ORDER BY e.id', [$clientId]),
            'affiliate_payouts' => self::rows($db, 'SELECT p.amount, p.currency, p.status, p.method, p.details, p.created_at, p.processed_at FROM client_affiliate_payout p JOIN client_affiliate a ON a.id = p.affiliate_id WHERE a.client_id = ? ORDER BY p.id', [$clientId]),
            // The security records of the person: passkey names (not the keys), ID document records, the alert, API requests.
            'passkeys' => self::rows($db, 'SELECT name, created_at, last_used_at FROM client_passkey WHERE kind = ? AND subject_id = ? ORDER BY id', ['client', $clientId]),
            'id_documents' => self::rows($db, 'SELECT name, status, reason, created_at, decided_at FROM client_id_document WHERE client_id = ? ORDER BY id', [$clientId]),
            'low_balance_alert' => self::rows($db, 'SELECT threshold, currency, alerted_at, updated_at FROM client_balance_alert WHERE client_id = ?', [$clientId]),
            'api_requests' => self::rows($db, 'SELECT method, api_call, ip, status, result, params, created_at FROM activity_api WHERE client_id = ? ORDER BY id', [$clientId]),
        ];
        if ($includeStaffData) {
            $data['notes'] = Notes::getList($di, $clientId);
            $data['files'] = Files::getList($di, $clientId);
        } else {
            // Provisioning passwords, staff-entered import values and staff-only order form answers (CF-439) are private.
            foreach ($data['orders'] as $i => $order) {
                $config = json_decode($order['config'] ?? '');
                if ($config instanceof \stdClass) {
                    unset($config->password, $config->_import_fields);
                    foreach (\ClientFence\Mod\Clientfence\Service::staffFormKeys($di, (int) $order['form_id']) as $key) {
                        unset($config->{$key});
                    }
                    $data['orders'][$i]['config'] = json_encode($config);
                }
            }
        }
        // ClientFence core patch: a module adds what it keeps about the client: a listener returns ['its key' => rows] with
        // what an earlier listener returned.
        $added = $di['events_manager']->fire(['event' => 'onClientDataExport', 'params' => ['id' => $clientId, 'staff' => $includeStaffData], 'isolated' => true]);

        return is_array($added) ? $data + $added : $data;
    }

    /**
     * Erases the person and keeps the money records (see the class comment). $adminId: who did it,
     * for the log.
     */
    public static function anonymize(\Pimple\Container $di, int $clientId, ?int $adminId): void
    {
        $db = self::db($di);
        $client = $db->fetchAssociative('SELECT id, email FROM client WHERE id = ?', [$clientId]);
        if ($client === false) {
            throw new InformationException('Client not found', [], 404);
        }
        if (str_ends_with((string) $client['email'], '@' . self::ANONYMIZED_DOMAIN)) {
            throw new InformationException('This client is anonymized already.');
        }
        $live = (int) $db->fetchOne('SELECT COUNT(*) FROM client_order WHERE client_id = ? AND status IN (?, ?, ?, ?, ?)', [$clientId, ...self::LIVE_ORDERS]);
        if ($live > 0) {
            throw new InformationException('This client has :count live services (active, pending or suspended). Cancel them first.', [':count' => $live]);
        }
        $unpaid = (int) $db->fetchOne('SELECT COUNT(*) FROM invoice WHERE client_id = ? AND status = ?', [$clientId, 'unpaid']);
        if ($unpaid > 0) {
            throw new InformationException('This client has :count unpaid invoices. Settle or cancel them first.', [':count' => $unpaid]);
        }
        if (self::rows($db, "SELECT 1 FROM client_affiliate_payout p JOIN client_affiliate a ON a.id = p.affiliate_id WHERE a.client_id = ? AND p.status = 'requested'", [$clientId]) !== []) {
            throw new InformationException('This client has an affiliate payout request waiting. Pay or decline it first.');
        }

        $oldEmail = strtolower((string) $client['email']);
        $email = 'anonymized-' . $clientId . '@' . self::ANONYMIZED_DOMAIN;
        $now = date('Y-m-d H:i:s');
        $ticketIds = array_map(intval(...), $db->fetchFirstColumn('SELECT id FROM support_ticket WHERE client_id = ?', [$clientId]));
        $tickets = $ticketIds === [] ? '0' : implode(',', $ticketIds);

        $db->transactional(static function (Connection $db) use ($di, $clientId, $email, $oldEmail, $now, $tickets): void {
            $db->delete('client_note', ['client_id' => $clientId]);
            Files::forgetClient($db, $clientId, $di['filesystem']);
            IdDocuments::forgetClient($db, $clientId, $di['filesystem']);
            $erase = ['billing_email', 'salt', 'gender', 'birthday', 'phone_cc', 'phone', 'company', 'company_vat', 'company_number', 'address_1', 'address_2', 'city', 'state', 'postcode', 'notes', 'ip', 'api_token', 'referred_by', 'aid', 'auth_type'];
            for ($i = 1; $i <= 20; ++$i) {
                $erase[] = 'custom_' . $i;
            }
            $db->update('client', array_fill_keys($erase, null) + [
                'email' => $email,
                'first_name' => 'Anonymized',
                'last_name' => 'Client #' . $clientId,
                'status' => 'canceled',
                'email_approved' => 0,
                // Nobody can sign in: a hash of a password nobody knows.
                'pass' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                'updated_at' => $now,
            ], ['id' => $clientId]);
            $db->executeStatement(
                'UPDATE invoice SET buyer_first_name = ?, buyer_last_name = ?, buyer_address = NULL, buyer_city = NULL, buyer_state = NULL, buyer_zip = NULL, buyer_phone = NULL, buyer_phone_cc = NULL, buyer_email = ?, buyer_custom = NULL, notes = NULL WHERE client_id = ?',
                ['Anonymized', 'Client #' . $clientId, $email, $clientId]
            );
            $db->executeStatement('UPDATE `transaction` SET ip = NULL, ipn = NULL, output = NULL WHERE invoice_id IN (SELECT id FROM invoice WHERE client_id = ?)', [$clientId]);
            $db->executeStatement('UPDATE invoice_quote SET first_name = ?, last_name = ?, email = ?, customer_notes = NULL WHERE client_id = ?', ['Anonymized', 'Client #' . $clientId, $email, $clientId]);
            $db->executeStatement('UPDATE client_order SET notes = NULL WHERE client_id = ?', [$clientId]);
            // CF-831: what the registry asked about the registrant (ID and tax numbers), in the domain's order and in the hosting order it came with.
            foreach ($db->fetchAllKeyValue("SELECT id, config FROM client_order WHERE client_id = ? AND (config LIKE '%domain_fields%' OR config LIKE '%transfer_fields%')", [$clientId]) as $orderId => $json) {
                $config = json_decode((string) $json);
                if (!$config instanceof \stdClass) {
                    continue;
                }
                unset($config->domain_fields, $config->transfer_fields);
                if (($config->domain ?? null) instanceof \stdClass) {
                    unset($config->domain->domain_fields, $config->domain->transfer_fields);
                }
                $db->update('client_order', ['config' => json_encode($config)], ['id' => $orderId]);
            }
            $db->executeStatement('UPDATE service_domain SET contact_email = NULL, contact_company = NULL, contact_first_name = NULL, contact_last_name = NULL, contact_address1 = NULL, contact_address2 = NULL, contact_city = NULL, contact_state = NULL, contact_postcode = NULL, contact_phone_cc = NULL, contact_phone = NULL, transfer_code = NULL WHERE client_id = ?', [$clientId]);
            $db->executeStatement('UPDATE support_ticket SET subject = ?, author_name = NULL, author_email = NULL WHERE id IN (' . $tickets . ')', ['Ticket (removed)']);
            $db->executeStatement('UPDATE support_ticket_message SET content = ?, ip = NULL WHERE support_ticket_id IN (' . $tickets . ')', [self::REMOVED]);
            $db->executeStatement('UPDATE support_ticket_note SET note = ? WHERE support_ticket_id IN (' . $tickets . ')', [self::REMOVED]);
            $db->executeStatement('DELETE FROM support_ticket_secret WHERE ticket_id IN (' . $tickets . ')');
            $db->executeStatement('DELETE FROM support_ticket_secret_event WHERE ticket_id IN (' . $tickets . ')');
            $db->executeStatement('UPDATE activity_system SET ip = NULL WHERE client_id = ?', [$clientId]);
            foreach (['activity_client_history', 'activity_client_email', 'client_password_reset', 'email_queue', 'extension_meta'] as $table) {
                $db->delete($table, ['client_id' => $clientId]);
            }
            // ClientFence's own records of the person (tables a fresh install has; see the schema).
            self::quietly($db, 'UPDATE support_ticket_feedback SET comments = \'\', ip = \'\' WHERE ticket_id IN (' . $tickets . ')');
            self::quietly($db, 'UPDATE support_ticket_message_rating SET ip = \'\' WHERE ticket_id IN (' . $tickets . ')');
            self::quietly($db, 'UPDATE support_ticket_message_unverified SET sender = \'\' WHERE ticket_id IN (' . $tickets . ')');
            self::quietly($db, 'DELETE FROM support_mail_import WHERE ticket_id IN (' . $tickets . ') OR LOWER(from_email) = ?', [$oldEmail]);
            self::quietly($db, 'DELETE FROM client_google_signup WHERE client_id = ?', [$clientId]);
            self::quietly($db, 'DELETE FROM client_google_password WHERE client_id = ?', [$clientId]);
            self::quietly($db, 'DELETE FROM activity_api WHERE client_id = ?', [$clientId]);
            // Order holds stay with the kept orders (a held order must not go through); their check notes go.
            self::quietly($db, 'UPDATE client_order_hold SET note = \'\' WHERE client_id = ?', [$clientId]);
            self::quietly($db, 'REPLACE INTO ' . self::OPTOUT_TABLE . ' (client_id, source, opted_out_at) VALUES (?, ?, ?)', [$clientId, 'anonymized', $now]);
            // The affiliate ledger and payouts stay as money records; their visits and payout details go.
            self::quietly($db, 'DELETE FROM client_affiliate_visit WHERE affiliate_id IN (SELECT id FROM client_affiliate WHERE client_id = ?)', [$clientId]);
            self::quietly($db, 'UPDATE client_affiliate_payout SET details = NULL WHERE affiliate_id IN (SELECT id FROM client_affiliate WHERE client_id = ?)', [$clientId]);
        });
        // Authorized-user links, two-factor and Google sign-in, ticket files (as a deleted client).
        Users::clientDeleted($di, $clientId);
        // ClientFence core patch: modules erase what they keep about the person.
        $di['events_manager']->fire(['event' => 'onAfterClientAnonymize', 'params' => ['id' => $clientId], 'isolated' => true]);
        $di['logger']->setChannel('privacy')->info(sprintf('Client #%d anonymized by staff #%d', $clientId, (int) $adminId));
        Users::activity($di, [$clientId], 'The client was anonymized (privacy)', $adminId);
    }

    /**
     * The client asks for the account to be deleted: a ticket for staff, who anonymize the client
     * (or explain what must happen first). One open request at a time. Returns the ticket id.
     */
    public static function requestDeletion(\Pimple\Container $di, int $clientId): int
    {
        $db = self::db($di);
        $open = $db->fetchOne('SELECT id FROM support_ticket WHERE client_id = ? AND subject = ? AND status <> ? ORDER BY id DESC LIMIT 1', [$clientId, self::DELETION_SUBJECT, 'closed']);
        if ($open !== false) {
            return (int) $open;
        }
        $support = $di['mod_service']('support');
        $helpdesk = $support->getHelpdeskRepository()->findOneBy([], ['id' => 'ASC']);
        if ($helpdesk === null) {
            throw new InformationException('Your request could not be sent: there is no support desk. Please contact us.');
        }
        $client = $di['db']->load('Client', $clientId);

        return $support->ticketCreateForClient($client, $helpdesk, [
            'support_helpdesk_id' => $helpdesk->getId(),
            'subject' => self::DELETION_SUBJECT,
            'content' => \ClientFence\Tools::sanitizeMarkdownContent(__trans('Please delete my account and the personal data you keep about me. (Sent from the Privacy tab of my profile.)')),
        ]);
    }

    public static function optedOut(Connection $db, int $clientId): bool
    {
        try {
            return $db->fetchOne('SELECT 1 FROM ' . self::OPTOUT_TABLE . ' WHERE client_id = ?', [$clientId]) !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** $source: profile, link (the unsubscribe link), staff or signup. A changed choice fires onAfterClientMarketingChange. */
    public static function setOptOut(\Pimple\Container $di, int $clientId, bool $optOut, string $source): void
    {
        $db = self::db($di);
        $changed = self::optedOut($db, $clientId) !== $optOut;
        if ($optOut) {
            $db->executeStatement('REPLACE INTO ' . self::OPTOUT_TABLE . ' (client_id, source, opted_out_at) VALUES (?, ?, ?)', [$clientId, mb_substr($source, 0, 20), date('Y-m-d H:i:s')]);
        } else {
            $db->delete(self::OPTOUT_TABLE, ['client_id' => $clientId]);
        }
        if ($changed) {
            // Isolated: the choice is saved, so a failing extension must not show the client an error.
            $di['events_manager']->fire(['event' => 'onAfterClientMarketingChange', 'params' => ['id' => $clientId, 'marketing' => !$optOut, 'source' => $source], 'isolated' => true]);
        }
    }

    /** The unsubscribe link's token: an HMAC of the client id with this install's secret salt (config.php info.salt). */
    public static function token(\Pimple\Container $di, int $clientId): string
    {
        $salt = (string) \ClientFence\Config::getProperty('info.salt', '');
        if ($salt === '') {
            throw new \RuntimeException('The install has no salt in config.php.');
        }

        return substr(hash_hmac('sha256', 'unsubscribe|' . $clientId, $salt), 0, 32);
    }

    public static function tokenValid(\Pimple\Container $di, int $clientId, string $token): bool
    {
        return $clientId > 0 && hash_equals(self::token($di, $clientId), $token);
    }

    public static function unsubscribeUrl(\Pimple\Container $di, int $clientId): string
    {
        return $di['tools']->url('/unsubscribe/' . $clientId . '/' . self::token($di, $clientId));
    }

    /** The footer every mass email gets while the opt-out is on (HTML, the link escaped), in the client's language. */
    public static function footer(string $url, ?string $locale = null): string
    {
        $footer = static fn (): string => '<p style="margin-top:24px;font-size:12px;color:#6c7a89">'
            . htmlspecialchars(__trans('You get this email because you are our client. Do not want these emails?'), ENT_QUOTES)
            . ' <a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . htmlspecialchars(__trans('Unsubscribe'), ENT_QUOTES) . '</a></p>';

        return empty($locale) ? $footer() : \ClientFence\Translate::with($locale, $footer);
    }

    /** Keeps the unsubscribe link of a queued email (its List-Unsubscribe headers). */
    public static function rememberUnsubscribe(\Pimple\Container $di, int $queueId, string $url): void
    {
        try {
            self::db($di)->executeStatement('REPLACE INTO ' . self::UNSUBSCRIBE_TABLE . ' (queue_id, url, created_at) VALUES (?, ?, ?)', [$queueId, mb_substr($url, 0, 500), date('Y-m-d H:i:s')]);
        } catch (\Throwable) {
            // The email still goes, with the link in its footer.
        }
    }

    public static function queuedUnsubscribe(\Pimple\Container $di, int $queueId): ?string
    {
        try {
            $url = self::db($di)->fetchOne('SELECT url FROM ' . self::UNSUBSCRIBE_TABLE . ' WHERE queue_id = ?', [$queueId]);
        } catch (\Throwable) {
            return null;
        }

        return is_string($url) && str_starts_with($url, 'http') ? $url : null;
    }

    /** Drops the row of a sent email, and rows of emails gone from the queue a day ago or more. */
    public static function forgetUnsubscribe(\Pimple\Container $di, int $queueId): void
    {
        try {
            self::db($di)->executeStatement(
                'DELETE FROM ' . self::UNSUBSCRIBE_TABLE . ' WHERE queue_id = ? OR (created_at < ? AND queue_id NOT IN (SELECT id FROM email_queue))',
                [$queueId, date('Y-m-d H:i:s', time() - 86400)]
            );
        } catch (\Throwable) {
            // Left for the next sent email.
        }
    }

    private static function setting(\Pimple\Container $di, string $key): bool
    {
        try {
            return (string) (($di['mod_config']('client'))[$key] ?? '0') === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    private static function db(\Pimple\Container $di): Connection
    {
        return $di['em']->getConnection();
    }

    /**
     * @param list<mixed> $params
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(Connection $db, string $sql, array $params = []): array
    {
        try {
            return $db->fetchAllAssociative($sql, $params);
        } catch (\Doctrine\DBAL\Exception\TableNotFoundException) {
            return [];
        }
    }

    /** @param list<mixed> $params */
    private static function quietly(Connection $db, string $sql, array $params = []): void
    {
        try {
            $db->executeStatement($sql, $params);
        } catch (\Doctrine\DBAL\Exception\TableNotFoundException) {
            // A table this install does not have yet.
        }
    }
}
