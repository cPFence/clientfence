<?php

declare(strict_types=1);

/**
 * ClientFence: the bell in the admin header and in the client area. A notification is one row per
 * recipient (a staff member, or a client account) in mod_clientfence_notification: its kind, the
 * values its text needs and the page it links to. The text is made when it is shown (text()), in
 * the reader's language. Unread ones are counted on the bell; read or not, they are kept
 * KEEP_DAYS days (prune(), daily from the cron), or until the order or invoice they link to is deleted. A dismissed one stays until then too, hidden (kind
 * DISMISSED), so its dedupe key keeps the same notice from coming back.
 *
 * Staff get the kinds of their work (orders, payments, tickets, failures…), each only when their
 * permissions let them open the page it names; clients get their invoices, tickets and services.
 * Emails stay as they are: the bell adds to them. A failure to notify never stops the action that
 * caused it (it is logged).
 *
 * The table is made on the first notification on an install that predates it.
 */

namespace ClientFence\Mod\Clientfence;

use Doctrine\DBAL\Connection;

final class Notifications
{
    public const TABLE = 'mod_clientfence_notification';
    public const KEEP_DAYS = 90;
    public const LIST_SIZE = 20;
    public const STAFF = 'staff';
    public const CLIENT = 'client';
    public const DISMISSED = 'dismissed';
    // Days ahead that a renewal or a domain's expiry is announced.
    public const RENEW_DAYS = 7;
    public const DOMAIN_DAYS = 30;

    /**
     * Sends a notification to the active staff members who may open `$module` (and, when given,
     * only to `$only`: staff ids). `$url` is relative to the admin area. `$dedupe`: a key that
     * makes a second notification of the same thing to the same person a no-op.
     */
    public static function staff(\Pimple\Container $di, string $kind, array $params, string $url, string $module, ?array $only = null, ?string $dedupe = null): void
    {
        try {
            $saved = $repeat = false;
            foreach (self::staffWith($di, $module, $only) as $id) {
                if (self::add($di, self::STAFF, $id, $kind, $params, $url, $dedupe)) {
                    $saved = true;
                } else {
                    $repeat = true;
                }
            }
            // Chat gets new alerts only: a repeat that any staff member already had (a new one did not) is not sent again.
            if ($saved && !$repeat) {
                ChatAlerts::queue($di, $kind, $params, $url);
            }
        } catch (\Throwable $e) {
            $di['logger']->warning('Staff notification %s not saved: %s', $kind, $e->getMessage());
        }
    }

    /**
     * Sends a notification to a client account. `$url` is relative to the client area. `$record` ([type, id], a
     * ClientFence\Site::RECORDS type) is what it is about: a site that keeps its records apart shows it only there.
     */
    public static function client(\Pimple\Container $di, int $clientId, string $kind, array $params, string $url, ?string $dedupe = null, ?array $record = null): void
    {
        if ($clientId <= 0) {
            return;
        }
        try {
            self::add($di, self::CLIENT, $clientId, $kind, $params, $url, $dedupe, $record === null ? null : \ClientFence\Site::ownKey($di, $record[0], (int) $record[1]));
        } catch (\Throwable $e) {
            $di['logger']->warning('Client notification %s not saved: %s', $kind, $e->getMessage());
        }
    }

    /** How many unread notifications a recipient has (0 before the table exists). */
    public static function unread(\Pimple\Container $di, string $audience, int $recipientId): int
    {
        try {
            [$site, $siteArgs] = self::siteFilter($di, $audience);

            return (int) self::db($di)->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE audience = ? AND recipient_id = ? AND read_at IS NULL' . $site, [$audience, $recipientId, ...$siteArgs]);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * The recipient's unread notifications in the bell (with `$read`, the read ones too).
     *
     * @return list<array{id: int, url: string}>
     */
    public static function unreadRows(\Pimple\Container $di, string $audience, int $recipientId, bool $read = false): array
    {
        try {
            [$site, $siteArgs] = self::siteFilter($di, $audience);
            $rows = self::db($di)->fetchAllAssociative('SELECT id, url FROM ' . self::TABLE . ' WHERE audience = ? AND recipient_id = ?' . ($read ? '' : ' AND read_at IS NULL') . ' AND kind <> ?' . $site, [$audience, $recipientId, self::DISMISSED, ...$siteArgs]);
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'url' => (string) $row['url']], $rows);
    }

    /**
     * The newest notifications of a recipient, with their text: {id, kind, text, url, created_at,
     * age (seconds, so the browser needs no time zone), read}. `$base` turns the stored relative
     * address into a link.
     *
     * @return list<array{id: int, kind: string, text: string, url: string, created_at: string, age: int, read: bool}>
     */
    public static function latest(\Pimple\Container $di, string $audience, int $recipientId, callable $base, int $limit = self::LIST_SIZE): array
    {
        try {
            [$site, $siteArgs] = self::siteFilter($di, $audience);
            $rows = self::db($di)->fetchAllAssociative('SELECT id, kind, params, url, created_at, read_at FROM ' . self::TABLE . ' WHERE audience = ? AND recipient_id = ? AND kind <> ?' . $site . ' ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)), [$audience, $recipientId, self::DISMISSED, ...$siteArgs]);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $params = json_decode((string) $row['params'], true);
            $out[] = [
                'id' => (int) $row['id'],
                'kind' => (string) $row['kind'],
                'text' => self::text((string) $row['kind'], is_array($params) ? $params : []),
                'url' => $base((string) $row['url']),
                'created_at' => (string) $row['created_at'],
                'age' => max(0, time() - (int) strtotime((string) $row['created_at'])),
                'read' => $row['read_at'] !== null,
            ];
        }

        return $out;
    }

    /** Marks one notification of the recipient (`$id`) or all of them (null) as read. */
    public static function markRead(\Pimple\Container $di, string $audience, int $recipientId, ?int $id = null): int
    {
        [$site, $siteArgs] = self::siteFilter($di, $audience);
        $sql = 'UPDATE ' . self::TABLE . ' SET read_at = ? WHERE audience = ? AND recipient_id = ? AND read_at IS NULL' . $site;
        $args = [date('Y-m-d H:i:s'), $audience, $recipientId, ...$siteArgs];
        if ($id !== null) {
            $sql .= ' AND id = ?';
            $args[] = $id;
        }
        try {
            return (int) self::db($di)->executeStatement($sql, $args);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** The stored (relative) address of one notification of the recipient, or null when it is not theirs. */
    public static function url(\Pimple\Container $di, string $audience, int $recipientId, int $id): ?string
    {
        try {
            [$site, $siteArgs] = self::siteFilter($di, $audience);
            $url = self::db($di)->fetchOne('SELECT url FROM ' . self::TABLE . ' WHERE audience = ? AND recipient_id = ? AND id = ?' . $site, [$audience, $recipientId, $id, ...$siteArgs]);
        } catch (\Throwable) {
            return null;
        }

        return $url === false ? null : (string) $url;
    }

    /** Hides one notification of the recipient (`$id`) or all of them on this site (null) from the bell for good (they count as read). */
    public static function dismiss(\Pimple\Container $di, string $audience, int $recipientId, ?int $id = null): int
    {
        [$where, $args] = [' AND id = ?', [$id]];
        if ($id === null) {
            [$site, $siteArgs] = self::siteFilter($di, $audience);
            [$where, $args] = [' AND kind <> ?' . $site, [self::DISMISSED, ...$siteArgs]];
        }
        try {
            return (int) self::db($di)->executeStatement('UPDATE ' . self::TABLE . ' SET kind = ?, read_at = COALESCE(read_at, ?) WHERE audience = ? AND recipient_id = ?' . $where, [self::DISMISSED, date('Y-m-d H:i:s'), $audience, $recipientId, ...$args]);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Deletes notifications older than KEEP_DAYS days. */
    public static function prune(\Pimple\Container $di): int
    {
        try {
            return (int) self::db($di)->executeStatement('DELETE FROM ' . self::TABLE . ' WHERE created_at < ?', [date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)]);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** A deleted order's notifications go: their links would only open a "not found" page. */
    public static function orderDeleted(\Pimple\Container $di, int $orderId): void
    {
        self::forget($di, ['order/service/manage/' . $orderId, 'order/manage/' . $orderId]);
    }

    /** Called before the delete: the client's link names the invoice's hash. */
    public static function invoiceDeleted(\Pimple\Container $di, int $invoiceId): void
    {
        $hash = (string) self::db($di)->fetchOne('SELECT hash FROM invoice WHERE id = ?', [$invoiceId]);
        self::forget($di, array_filter(['invoice/manage/' . $invoiceId, $hash === '' ? null : 'invoice/' . $hash]));
    }

    /** The text of a notification in the current language; a kind no longer known reads generic. */
    public static function text(string $kind, array $p): string
    {
        $v = [];
        foreach ($p as $key => $value) {
            $v[':' . $key] = is_scalar($value) ? (string) $value : '';
        }

        return match ($kind) {
            // Staff: daily work.
            'order_new' => __trans('New order #:id: :title', $v),
            'payment_received' => __trans('Invoice :number paid: :amount', $v),
            'ticket_new' => __trans('New ticket #:id: :subject', $v),
            'ticket_reply' => __trans('Client replied to ticket #:id: :subject', $v),
            'ticket_assigned' => __trans('Ticket #:id was assigned to you: :subject', $v),
            'idea_new' => __trans('New idea: :title', $v),
            'idea_comment' => __trans('New comment on the idea: :title', $v),
            'task_assigned' => __trans('A to-do task was assigned to you: :title', $v),
            'reminder_due' => __trans('Reminder: :title', $v),
            // Website and server checks (an extension sends them).
            'service_down' => __trans(':name stopped working', $v),
            'services_down' => __trans(':count websites on :server stopped working', $v),
            'service_up' => __trans(':name works again', $v),
            'certificate_expiring' => __trans('The SSL certificate of :name expires on :date', $v),
            'network_down' => __trans('This server cannot reach the network, so websites and servers cannot be checked', $v),
            'ticket_escalated' => __trans('Ticket #:id needs attention: :rule', $v),
            'client_signup' => __trans('New client: :name', $v),
            'quote_accepted' => __trans('Quote :number was accepted', $v),
            'rating_low' => __trans(':stars-star rating of your reply on ticket #:id', $v),
            'feedback_low' => __trans('Low feedback score on ticket #:id', $v),
            'announcement' => __trans('Announcement: :title', $v),
            // Staff: problems.
            'action_failed' => __trans('An action failed on order #:id: :title', $v),
            'cancel_request' => __trans('Cancellation requested for order #:id: :title', $v),
            // ClientFence: orders held for review (Order/Holds.php).
            'order_held' => __trans('Order #:id waits for review: :title', $v),
            // ClientFence: the fraud check could not run (Order/FraudCheck.php) and ID documents (Client/IdDocuments.php).
            'fraud_check_failed' => __trans('The fraud check (:provider) could not run, so orders go through unchecked: :error', $v),
            'id_document_sent' => __trans(':name sent an ID document for review', $v),
            'ip_request' => __trans('IP address change requested for order #:id: :title', $v),
            // ClientFence: per-unit licences (Servicelicense/Units.php).
            'usage_held' => __trans('A big drop in the reported units of order #:id waits for approval: :title', $v),
            'usage_missing' => __trans('No usage report for order #:id: :title', $v),
            'payment_failed' => __trans('A payment could not be processed (transaction #:id)', $v),
            'notice_refused' => __trans(':gateway refuses payment notices as not genuine: check its settings', $v),
            'refund_failed' => __trans('Refund :number failed at the payment gateway: check it with the provider', $v),
            'email_failed' => __trans('Emails could not be sent: check the email settings', $v),
            'mail_import_failed' => __trans('Email import cannot read the mailbox of :helpdesk', $v),
            'backup_failed' => __trans('The database backup failed', $v),
            'health_bad' => __trans('System health: a check needs attention', $v),
            // ClientFence: updates ready to install (Updates.php, Pro.php).
            'update_ready' => __trans('ClientFence :version is ready to install', $v),
            'pro_update_ready' => __trans('ClientFence Pro :version is ready to install', $v),
            'domain_expiring' => __trans('Domain :domain expires on :date', $v),
            // ClientFence: the daily domain sync and tracked transfers (Servicedomain/DomainSync.php).
            'domain_expires_early' => __trans('Domain :domain expires at the registrar on :date, before its next due date :due', $v),
            'transfer_completed' => __trans('Domain registration or transfer completed: :domain', $v),
            // ClientFence: the accounting sync (Invoice/Accounting/Sync.php).
            'accounting_stopped' => __trans(':program: :number could not be sent after 10 tries; see the accounting log', $v),
            'accounting_paused' => __trans(':program cannot be reached or refused the connection; the accounting sync waits and tries again', $v),
            // Clients.
            'invoice_new' => __trans('New invoice :number: :amount', $v),
            'invoice_due' => __trans('Invoice :number is due on :date', $v),
            'invoice_overdue' => __trans('Invoice :number is overdue', $v),
            'invoice_paid' => __trans('Payment received for invoice :number', $v),
            'ticket_answered' => __trans('New reply on ticket #:id: :subject', $v),
            'order_active' => __trans(':title is active', $v),
            'order_suspended' => __trans(':title is suspended', $v),
            'order_unsuspended' => __trans(':title is active again', $v),
            'order_canceled' => __trans(':title is canceled', $v),
            'order_renews' => __trans(':title renews on :date', $v),
            'domain_expires' => __trans('Domain :domain expires on :date', $v),
            'quote_sent' => __trans('New quote :number', $v),
            'network_issue' => __trans('Network issue: :title', $v),
            'upgrade_done' => __trans(':title was changed', $v),
            'credit_added' => __trans(':amount was added to your account credit', $v),
            // ClientFence: the low balance alert (Client/BalanceAlert.php).
            'balance_low' => __trans('Your balance of :balance is below your alert amount of :threshold', $v),
            'ip_request_approved' => __trans('Your IP address change for :title was approved', $v),
            'ip_request_refused' => __trans('Your IP address change for :title was refused', $v),
            default => __trans('Notification'),
        };
    }

    /**
     * The kinds staff get (every kind passed to staff() but ticket_assigned, whose text says "to you"), by
     * group, with their names: what a chat destination can forward (ChatAlerts). Add a new staff kind here and in text().
     * The website and server checks are listed only while the extension that sends them is on; services_down goes with service_down, notice_refused with payment_failed.
     *
     * @return array<string, array<string, string>>
     */
    public static function staffKinds(\Pimple\Container $di): array
    {
        return [
            __trans('Orders') => [
                'order_new' => __trans('New order'),
                'client_signup' => __trans('New client'),
                'cancel_request' => __trans('Cancellation request'),
                'order_held' => __trans('Order waits for review'),
                'fraud_check_failed' => __trans('Fraud check could not run'),
                'id_document_sent' => __trans('ID document sent'),
                'ip_request' => __trans('IP address change request'),
                'action_failed' => __trans('Failed action'),
                'usage_held' => __trans('Drop in reported units waits for approval'),
                'usage_missing' => __trans('Missing usage report'),
                'domain_expiring' => __trans('Domain expiring'),
                'domain_expires_early' => __trans('Domain expires at the registrar before its due date'),
                'transfer_completed' => __trans('Domain registration or transfer completed'),
            ],
            __trans('Billing') => [
                'payment_received' => __trans('Invoice paid'),
                'payment_failed' => __trans('Payment failed'),
                'refund_failed' => __trans('Refund failed at the gateway'),
                'quote_accepted' => __trans('Quote accepted'),
                'accounting_stopped' => __trans('Accounting sync gave up on a record'),
                'accounting_paused' => __trans('Accounting sync paused'),
            ],
            __trans('Support') => [
                'ticket_new' => __trans('New ticket'),
                'ticket_reply' => __trans('Client reply on a ticket'),
                'ticket_escalated' => __trans('Ticket escalated'),
                'idea_new' => __trans('New idea'),
                'idea_comment' => __trans('New comment on an idea'),
                'rating_low' => __trans('Low reply rating'),
                'feedback_low' => __trans('Low feedback score'),
                'mail_import_failed' => __trans('Email import failed'),
            ],
            __trans('System') => [
                'announcement' => __trans('Announcement'),
                'email_failed' => __trans('Emails could not be sent'),
                'backup_failed' => __trans('Database backup failed'),
                'health_bad' => __trans('System health needs attention'),
                'update_ready' => __trans('ClientFence update ready to install'),
                'pro_update_ready' => __trans('ClientFence Pro update ready to install'),
                ...($di['mod_service']('extension')->isExtensionActive('mod', 'monitoring') ? [
                    'service_down' => __trans('Website or server stopped working'),
                    'service_up' => __trans('Website or server works again'),
                    'certificate_expiring' => __trans('SSL certificate expires soon'),
                    'network_down' => __trans('Checks cannot reach the network'),
                ] : []),
            ],
        ];
    }

    // ----- events (Service::on*() hand them over) ----------------------------------------------

    /** A client placed an order. */
    public static function orderCreated(\Pimple\Container $di, int $orderId): void
    {
        $order = self::order($di, $orderId);
        if ($order !== null) {
            self::staff($di, 'order_new', ['id' => $orderId, 'title' => $order['title']], 'order/manage/' . $orderId, 'order');
        }
    }

    /** An order changed for its client: activated, suspended, unsuspended or canceled. */
    public static function orderChanged(\Pimple\Container $di, int $orderId, string $kind): void
    {
        $order = self::order($di, $orderId);
        if ($order !== null) {
            self::client($di, (int) $order['client_id'], $kind, ['title' => $order['title']], 'order/service/manage/' . $orderId, record: ['order', $orderId]);
        }
    }

    /** An order was upgraded or downgraded (product, period or options). */
    public static function orderUpgraded(\Pimple\Container $di, int $orderId): void
    {
        self::orderChanged($di, $orderId, 'upgrade_done');
    }

    /** An invoice became payable (approved): its client is told. */
    public static function invoiceIssued(\Pimple\Container $di, int $invoiceId): void
    {
        $invoice = self::invoice($di, $invoiceId);
        if ($invoice !== null && $invoice['total'] > 0) {
            self::client($di, $invoice['client_id'], 'invoice_new', ['number' => $invoice['number'], 'amount' => $invoice['amount']], 'invoice/' . $invoice['hash'], 'invoice_new:' . $invoiceId, ['invoice', $invoiceId]);
        }
    }

    /** A payment reminder went out: due soon, or overdue once the due date passed. */
    public static function invoiceReminded(\Pimple\Container $di, int $invoiceId): void
    {
        $invoice = self::invoice($di, $invoiceId);
        if ($invoice === null || $invoice['status'] !== 'unpaid' || $invoice['due_at'] === '') {
            return;
        }
        $overdue = substr($invoice['due_at'], 0, 10) < date('Y-m-d') && !$invoice['pending']; // from the day after, not while a payment clears, as Invoice\Service::overdueSql()
        $kind = $overdue ? 'invoice_overdue' : 'invoice_due';
        self::client($di, $invoice['client_id'], $kind, ['number' => $invoice['number'], 'date' => self::date($invoice['due_at'])], 'invoice/' . $invoice['hash'], $kind . ':' . $invoiceId, ['invoice', $invoiceId]);
    }

    /** An invoice was paid: its client and the staff who see invoices are told. */
    public static function invoicePaid(\Pimple\Container $di, int $invoiceId): void
    {
        $invoice = self::invoice($di, $invoiceId);
        if ($invoice === null || $invoice['total'] <= 0) {
            return;
        }
        self::client($di, $invoice['client_id'], 'invoice_paid', ['number' => $invoice['number']], 'invoice/' . $invoice['hash'], 'invoice_paid:' . $invoiceId, ['invoice', $invoiceId]);
        self::staff($di, 'payment_received', ['number' => $invoice['number'], 'amount' => $invoice['amount']], 'invoice/manage/' . $invoiceId, 'invoice', null, 'invoice_paid:' . $invoiceId);
    }

    /**
     * A client opened or answered a ticket: its assignee is told, or every staff member who sees
     * tickets when nobody has it.
     */
    public static function ticketFromClient(\Pimple\Container $di, int $ticketId, bool $new): void
    {
        $ticket = self::db($di)->fetchAssociative('SELECT id, subject FROM support_ticket WHERE id = ?', [$ticketId]);
        if ($ticket === false) {
            return;
        }
        $assignee = \ClientFence\Mod\Support\TicketAssign::assignee($di, $ticketId);
        self::staff($di, $new ? 'ticket_new' : 'ticket_reply', ['id' => $ticketId, 'subject' => (string) $ticket['subject']], 'support/ticket/' . $ticketId, 'support', $assignee === null ? null : [$assignee]);
    }

    /** Staff answered a ticket: its client is told. */
    public static function ticketFromStaff(\Pimple\Container $di, int $ticketId): void
    {
        $ticket = self::db($di)->fetchAssociative('SELECT id, subject, client_id FROM support_ticket WHERE id = ?', [$ticketId]);
        if ($ticket !== false && $ticket['client_id'] !== null) {
            self::client($di, (int) $ticket['client_id'], 'ticket_answered', ['id' => $ticketId, 'subject' => (string) $ticket['subject']], 'support/ticket/' . $ticketId, record: ['ticket', $ticketId]);
        }
    }

    /** A ticket was given to a staff member (by someone else, or by an escalation rule). */
    public static function ticketAssigned(\Pimple\Container $di, int $ticketId, int $adminId): void
    {
        $subject = (string) self::db($di)->fetchOne('SELECT subject FROM support_ticket WHERE id = ?', [$ticketId]);
        self::staff($di, 'ticket_assigned', ['id' => $ticketId, 'subject' => $subject], 'support/ticket/' . $ticketId, 'support', [$adminId]);
    }

    /** A client signed up. */
    public static function clientSignedUp(\Pimple\Container $di, int $clientId): void
    {
        $row = self::db($di)->fetchAssociative('SELECT first_name, last_name, company FROM client WHERE id = ?', [$clientId]);
        if ($row !== false) {
            $name = trim($row['first_name'] . ' ' . $row['last_name']) ?: (string) $row['company'];
            self::staff($di, 'client_signup', ['name' => $name], 'client/manage/' . $clientId, 'client');
        }
    }

    // ----- daily (from the cron) ------------------------------------------------------------

    /**
     * Once a day: renewals and domain expiry coming up (services within RENEW_DAYS days, domains
     * within DOMAIN_DAYS), each once per expiry date; old notifications are deleted.
     */
    public static function daily(\Pimple\Container $di): void
    {
        $db = self::db($di);
        $today = date('Y-m-d');
        if ($db->fetchOne('SELECT value FROM mod_clientfence_state WHERE name = ?', ['notifications_daily']) === $today) {
            return;
        }
        $db->executeStatement('INSERT INTO mod_clientfence_state (name, value, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)', ['notifications_daily', $today, date('Y-m-d H:i:s')]);
        self::prune($di);

        $rows = $db->fetchAllAssociative(
            "SELECT id, client_id, title, expires_at FROM client_order
              WHERE status = 'active' AND service_type <> 'domain' AND expires_at IS NOT NULL AND expires_at BETWEEN ? AND ?",
            [date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() + self::RENEW_DAYS * 86400)]
        );
        foreach ($rows as $row) {
            self::client($di, (int) $row['client_id'], 'order_renews', ['title' => (string) $row['title'], 'date' => self::date((string) $row['expires_at'])], 'order/service/manage/' . $row['id'], 'renews:' . $row['id'] . ':' . substr((string) $row['expires_at'], 0, 10), ['order', (int) $row['id']]);
        }

        $domains = $db->fetchAllAssociative(
            "SELECT o.id, o.client_id, d.sld, d.tld, d.expires_at FROM client_order o JOIN service_domain d ON d.id = o.service_id
              WHERE o.service_type = 'domain' AND o.status = 'active' AND d.expires_at IS NOT NULL AND d.expires_at BETWEEN ? AND ?
                /* A paid renewal waits for the day the registrar takes it (Order\Service::renewalWaitsUntil()). */
                AND NOT EXISTS (SELECT 1 FROM client_order_meta w WHERE w.client_order_id = o.id AND w.name = ? AND w.value > ?)",
            [date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() + self::DOMAIN_DAYS * 86400), \ClientFence\Mod\Order\Service::META_RENEWAL_FROM, date('Y-m-d H:i:s')]
        );
        foreach ($domains as $row) {
            $params = ['domain' => $row['sld'] . $row['tld'], 'date' => self::date((string) $row['expires_at'])];
            $key = 'domain:' . $row['id'] . ':' . substr((string) $row['expires_at'], 0, 10);
            self::client($di, (int) $row['client_id'], 'domain_expires', $params, 'order/service/manage/' . $row['id'], $key, ['order', (int) $row['id']]);
            self::staff($di, 'domain_expiring', $params, 'order/manage/' . $row['id'], 'order', null, $key);
        }
    }

    /** @return array{client_id: int, title: string}|null */
    private static function order(\Pimple\Container $di, int $orderId): ?array
    {
        $row = self::db($di)->fetchAssociative('SELECT client_id, title FROM client_order WHERE id = ?', [$orderId]);

        return $row === false ? null : ['client_id' => (int) $row['client_id'], 'title' => (string) $row['title']];
    }

    /** @return array{client_id: int, number: string, hash: string, status: string, due_at: string, pending: bool, total: float, amount: string}|null */
    private static function invoice(\Pimple\Container $di, int $invoiceId): ?array
    {
        try {
            $model = $di['db']->getExistingModelById('Invoice', $invoiceId);
            $api = $di['mod_service']('invoice')->toApiArray($model, true, null, true);
        } catch (\Throwable) {
            return null;
        }
        $total = (float) ($api['total'] ?? 0);

        return [
            'client_id' => (int) ($api['client']['id'] ?? $model->client_id ?? 0),
            'number' => (string) ($api['serie_nr'] ?? ('#' . $invoiceId)),
            'hash' => (string) ($api['hash'] ?? ''),
            'status' => (string) ($api['status'] ?? ''),
            'due_at' => (string) ($api['due_at'] ?? ''),
            'pending' => ($api['pending_payment'] ?? null) !== null,
            'total' => $total,
            'amount' => number_format($total, 2) . ' ' . ($api['currency'] ?? ''),
        ];
    }

    private static function date(string $value): string
    {
        $time = strtotime($value);

        return $time === false ? $value : date('Y-m-d', $time);
    }

    /**
     * Active staff (not the cron account) who may open the module: a Super Administrator always,
     * anyone else when the module is theirs to see.
     *
     * @return list<int>
     */
    public static function staffWith(\Pimple\Container $di, string $module, ?array $only = null): array
    {
        $ids = array_map('intval', self::db($di)->fetchFirstColumn("SELECT id FROM admin WHERE status = 'active' AND system_name IS NULL ORDER BY id"));
        if ($only !== null) {
            $ids = array_values(array_intersect($ids, array_map('intval', $only)));
        }
        $staff = $di['mod_service']('staff');
        $out = [];
        foreach ($ids as $id) {
            $admin = $di['db']->load('Admin', $id);
            if ($admin instanceof \Model_Admin && $staff->hasPermission($admin, $module)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * The client bell's condition on a site that keeps its records apart (ClientFence\Site::recordScope()): the notices
     * about that site's records, and those about no record. Staff see all of theirs.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function siteFilter(\Pimple\Container $di, string $audience): array
    {
        $scope = $audience === self::CLIENT ? \ClientFence\Site::recordScope($di) : null;

        return $scope === null ? ['', []] : [' AND (site IS NULL OR site = ?)', [$scope]];
    }

    /** Whether the row was saved (false: the recipient already had its dedupe key). */
    private static function add(\Pimple\Container $di, string $audience, int $recipientId, string $kind, array $params, string $url, ?string $dedupe, ?string $site = null): bool
    {
        $row = [
            'audience' => $audience,
            'recipient_id' => $recipientId,
            'kind' => $kind,
            'params' => (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'url' => mb_substr(ltrim($url, '/'), 0, 255),
            'dedupe' => $dedupe === null ? null : mb_substr($dedupe, 0, 120),
            'created_at' => date('Y-m-d H:i:s'),
            'read_at' => null,
        ];
        // The site of the record it is about: '' the primary site's; without a site module or a record, none (shown on every site).
        if ($site !== null) {
            $row['site'] = $site;
        }
        $db = self::db($di);
        try {
            $db->insert(self::TABLE, $row);
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            // Already told about this.
            return false;
        } catch (\Doctrine\DBAL\Exception\TableNotFoundException $e) {
            // Creating a table inside a transaction would commit it (MySQL): the next one makes it.
            if ($db->isTransactionActive()) {
                throw $e;
            }
            Service::ensureTables($di, true);
            $db->insert(self::TABLE, $row);
        }

        return true;
    }

    /** A deleted ticket's notifications go (staff and client links are both support/ticket/N). */
    public static function ticketDeleted(\Pimple\Container $di, int $ticketId): void
    {
        self::forget($di, ['support/ticket/' . $ticketId]);
    }

    private static function forget(\Pimple\Container $di, array $urls): void
    {
        self::db($di)->executeStatement('DELETE FROM ' . self::TABLE . ' WHERE url IN (?)', [array_values($urls)], [\Doctrine\DBAL\ArrayParameterType::STRING]);
    }

    private static function db(\Pimple\Container $di): Connection
    {
        return $di['em']->getConnection();
    }
}
