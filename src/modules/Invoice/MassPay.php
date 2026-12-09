<?php

declare(strict_types=1);

/**
 * ClientFence (CF-182): Mass Pay, as WHMCS. On the invoice list the client ticks unpaid invoices (or Pay all) and pays one
 * grouped invoice, with any payment method, that lists each as a line "Invoice #N" for what it owes at that moment.
 *
 * The grouped invoice is an Add funds invoice whose deposit lines carry task "mass_pay:<invoice id>" (no rel_id: order code
 * matches invoice lines to orders by it), so every gateway, bank transfer receipt and Mark as paid takes it as one: its
 * payment goes to the client's balance. settle() then applies each line to its invoice and pays the invoice from that
 * credit, once (a flag written under the client's credit lock). Money:
 * - the lines carry no tax (the invoices carry theirs) and are not income (Service::countIncome() counts only the grouped
 *   invoice's fee, on it and its credit note): each invoice counts its own when paid, and the accounting sync books the
 *   lines to account credit, as any Add funds line;
 * - one payment, one gateway fee: the grouped invoice carries the fee of the method that pays it (GatewayFees::apply()),
 *   and each invoice is paid from credit without its own fee line, as credit always pays (Service::applyCredit());
 * - an invoice paid, cancelled or changed after grouping gets at most what it still owes, and the rest stays account
 *   credit (settle()); starting to pay a grouped invoice whose invoices changed is refused (check()).
 * One payment is for one site: the invoices grouped are all on one site (Pay all: the site the client is on), and the
 * grouped invoice is on it too (ClientFence\Site).
 * An unpaid grouped invoice sets aside what it has received (CF-357: a part payment is not free credit another invoice could
 * take before the rest comes in), gets no reminders or saved-card charge and is not on the statement; the invoices keep
 * their own. One that received a payment and can no longer be paid is cancelled, so that payment is free credit again
 * (CF-365, release()). Refund and Reverse payment treat it as Add funds: refused once its credit has paid the invoices.
 */

namespace ClientFence\Mod\Invoice;

use ClientFence\InformationException;
use ClientFence\Tools;

final class MassPay
{
    public const TASK = 'mass_pay:';
    public const SETTLED = 'mass_pay_settled';
    private const LINE = "type = 'deposit' AND task LIKE 'mass_pay:%'";

    /** SQL condition: the invoice in $column is a grouped invoice. */
    public static function sql(string $column): string
    {
        return "EXISTS (SELECT 1 FROM invoice_item mp WHERE mp.invoice_id = {$column} AND mp.type = 'deposit' AND mp.task LIKE 'mass_pay:%')";
    }

    /** Whether these invoice lines (models) are a grouped invoice's: callers that hold them need no query. */
    public static function inItems(iterable $items): bool
    {
        foreach ($items as $item) {
            if ($item->type === \Model_InvoiceItem::TYPE_DEPOSIT && str_starts_with((string) $item->task, self::TASK)) {
                return true;
            }
        }

        return false;
    }

    public static function is(\Pimple\Container $di, int $invoiceId): bool
    {
        return (bool) $di['dbal']->fetchOne('SELECT 1 FROM invoice_item WHERE invoice_id = ? AND ' . self::LINE, [$invoiceId]);
    }

    /** The grouped invoice's lines: [invoice id => amount]. */
    public static function lines(\Pimple\Container $di, int $invoiceId): array
    {
        $lines = [];
        foreach ($di['dbal']->fetchAllAssociative('SELECT task, price, quantity FROM invoice_item WHERE invoice_id = ? AND ' . self::LINE . ' ORDER BY id', [$invoiceId]) ?: [] as $line) {
            $id = (int) substr((string) $line['task'], strlen(self::TASK));
            $lines[$id] = round(($lines[$id] ?? 0.0) + (float) $line['price'] * (float) $line['quantity'], 2);
        }

        return $lines;
    }

    /**
     * The grouped invoice of the client's invoices $ids, or of every one that can be grouped on the site the client is on
     * ($all): the client's own unpaid issued invoices in their account currency, not Add funds, without a payment clearing,
     * at least two. A second click gets the unpaid grouped invoice already made for the same invoices and amounts.
     */
    public static function create(\Pimple\Container $di, \Model_Client $client, array $ids, bool $all = false): \Model_Invoice
    {
        $db = $di['dbal'];
        $scope = \ClientFence\Site::scopeSql($di, 'm.site', 'm.client_id');
        if ($all) {
            $ids = $db->fetchFirstColumn("SELECT id FROM invoice WHERE client_id = ? AND status = 'unpaid' AND approved = 1 ORDER BY id", [(int) $client->id]);
        }
        $lines = [];
        $allowed = null;
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $row = $db->fetchAssociative('SELECT id, serie, nr, status, approved, currency, ' . \ClientFence\Site::keySql($di, 'site', '(SELECT c.site FROM client c WHERE c.id = invoice.client_id)') . ' AS site FROM invoice WHERE id = ? AND client_id = ?', [$id, (int) $client->id]);
            // On a site that keeps its records apart, that site's invoices only (ClientFence\Site::recordScope()).
            if ($row !== false && !\ClientFence\Site::inScope($di, $row['site'])) {
                if ($all) {
                    continue;
                }
                $row = false;
            }
            if ($row === false) {
                throw new InformationException('Invoice was not found');
            }
            // Pay all pays the invoices of the site the client is on; the others stay for their own site. Compared as
            // resolved sites: a stored key whose module is off resolves to the primary site, where its client now is.
            $site = self::siteOf($di, $row['site']);
            if ($all && $site !== \ClientFence\Site::current($di)->key) {
                continue;
            }
            $groupable = $site !== false && $row['status'] === \Model_Invoice::STATUS_UNPAID && (int) $row['approved'] === 1
                && (string) $client->currency !== '' && strtoupper((string) $row['currency']) === strtoupper((string) $client->currency)
                && $db->fetchOne("SELECT 1 FROM invoice_item WHERE invoice_id = ? AND type = 'deposit'", [$id]) === false
                && PendingPayments::forInvoice($di, $id) === null;
            // What it owes now: part payments and applied credit taken off, without its own gateway fee.
            if ($groupable) {
                $invoice = $di['db']->getExistingModelById('Invoice', $id, 'Invoice not found');
                $due = GatewayFees::base($di, $invoice);
                if ($due > 0) {
                    $lines[$id] = ['amount' => $due, 'number' => Statement::number($db, $row), 'site' => $site];
                    $gateways = ServicePayGateway::invoiceCategoryGateways($di, $invoice);
                    if ($gateways !== null) {
                        $allowed = $allowed === null ? $gateways : array_intersect($allowed, $gateways);
                    }

                    continue;
                }
            }
            if (!$all) {
                throw new InformationException('Invoice :number cannot be paid together with other invoices.', [':number' => Statement::number($db, $row)]);
            }
        }
        if (count($lines) < 2) {
            throw new InformationException('Choose at least two unpaid invoices to pay together.');
        }
        // One payment is for one site: its invoice is on the site of the invoices it pays (ClientFence\Site::on()).
        if (count(array_unique(array_map(static fn (array $line): string => (string) $line['site'], $lines))) > 1) {
            throw new InformationException('These invoices are from different sites: pay the invoices of one site together.');
        }
        if ($allowed === []) {
            throw new InformationException(__trans('These invoices have no payment method in common. Please pay them separately.'));
        }
        ksort($lines);
        $amounts = array_map(static fn (array $line): float => $line['amount'], $lines);

        return Tools::withLock($di, 'cf:mass-pay:client:' . (int) $client->id, static fn (): \Model_Invoice => \ClientFence\Site::on($di, 'invoice', (int) array_key_first($lines), static fn (): \Model_Invoice => $db->transactional(static function () use ($di, $db, $client, $lines, $amounts, $scope): \Model_Invoice {
            foreach ($db->fetchFirstColumn("SELECT m.id FROM invoice m WHERE m.client_id = ? AND m.status = 'unpaid' AND " . self::sql('m.id')
                . ($scope === null ? '' : ' AND ' . $scope[0]) . ' ORDER BY m.id DESC', [(int) $client->id, ...($scope[1] ?? [])]) as $groupId) {
                $existing = self::lines($di, (int) $groupId);
                ksort($existing);
                if ($existing === $amounts) {
                    return $di['db']->getExistingModelById('Invoice', (int) $groupId, 'Invoice not found');
                }
            }
            $now = date('Y-m-d H:i:s');
            $db->insert('invoice', ['client_id' => (int) $client->id, 'status' => \Model_Invoice::STATUS_UNPAID, 'currency' => $client->currency, 'approved' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $newId = (int) $db->lastInsertId();
            // Before the bean is loaded: saving it again (setInvoiceDefaults()) writes back every column it was loaded with.
            \ClientFence\Site::stamp($di, 'invoice', $newId);
            $invoice = $di['db']->getExistingModelById('Invoice', $newId, 'Invoice not found');
            // Number, buyer, due date and tax rate as any invoice; the lines are untaxed, so only a taxed fee adds tax.
            $di['mod_service']('Invoice')->setInvoiceDefaults($invoice);
            foreach ($lines as $id => $line) {
                $db->insert('invoice_item', [
                    'invoice_id' => (int) $invoice->id, 'type' => \Model_InvoiceItem::TYPE_DEPOSIT, 'task' => self::TASK . $id,
                    'status' => \Model_InvoiceItem::STATUS_PENDING_PAYMENT, 'title' => __trans('Invoice :number', [':number' => $line['number']]),
                    'quantity' => 1, 'price' => $line['amount'], 'charged' => 1, 'taxed' => 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $di['events_manager']->fire(['event' => 'onAfterNewInvoice', 'params' => ['id' => (int) $invoice->id], 'isolated' => true]);

            return $invoice;
        })));
    }

    /**
     * Whether Pay all has at least two unpaid invoices on the site the client is on (create()'s site rule), so the invoice
     * list offers it. Without a site module it is not asked: the list offers it from two unpaid invoices, as before.
     */
    public static function payAllHere(\Pimple\Container $di, int $clientId): bool
    {
        if (!\ClientFence\Site::active($di)) {
            return true;
        }
        $here = \ClientFence\Site::current($di)->key;
        // On a site that keeps its records apart, that site's invoices only (ClientFence\Site::recordScope()).
        $scope = \ClientFence\Site::scopeSql($di, 'i.site', 'i.client_id');
        $keys = $di['dbal']->fetchFirstColumn('SELECT ' . \ClientFence\Site::keySql($di, 'i.site', 'c.site') . " FROM invoice i LEFT JOIN client c ON c.id = i.client_id WHERE i.client_id = ? AND i.status = 'unpaid' AND i.approved = 1
             AND NOT EXISTS (SELECT 1 FROM invoice_item d WHERE d.invoice_id = i.id AND d.type = 'deposit')" . ($scope === null ? '' : ' AND ' . $scope[0]), [$clientId, ...($scope[1] ?? [])]);

        return count(array_filter($keys, static fn (?string $key): bool => self::siteOf($di, $key) === $here)) > 1;
    }

    /**
     * Refuses to start paying a grouped invoice whose invoices were paid or changed since: the client chooses them again. Also
     * one release() cancelled (a page left open or reloaded): its payment is free credit now.
     */
    public static function check(\Pimple\Container $di, \Model_Invoice $invoice): void
    {
        if (self::release($di, $invoice) || ($invoice->status === \Model_Invoice::STATUS_CANCELED && self::is($di, (int) $invoice->id))) {
            throw new InformationException('An invoice in this payment was paid or changed since. Choose the invoices to pay again on your invoice list.');
        }
    }

    /**
     * Whether the unpaid grouped invoice can no longer be paid: an invoice it lists was paid, cancelled or changed since, or
     * has a payment clearing. CF-365: one that received a payment is then cancelled as staff cancel it, so that payment is
     * free credit again (Service::getReservedCredit() sets aside an unpaid one's only); not while a payment of its own clears.
     */
    public static function release(\Pimple\Container $di, \Model_Invoice $invoice): bool
    {
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            return false;
        }
        foreach (self::lines($di, (int) $invoice->id) as $id => $amount) {
            $original = $di['db']->load('Invoice', $id);
            if (!$original instanceof \Model_Invoice || !$original->id || $original->status !== \Model_Invoice::STATUS_UNPAID
                || PendingPayments::forInvoice($di, $id) !== null || abs(GatewayFees::base($di, $original) - $amount) >= 0.005) {
                if (PendingPayments::forInvoice($di, (int) $invoice->id) === null
                    && $di['dbal']->fetchOne("SELECT 1 FROM `transaction` WHERE invoice_id = ? AND status = 'processed'", [(int) $invoice->id]) !== false) {
                    $di['mod_service']('Invoice')->updateInvoice($invoice, ['id' => (int) $invoice->id, 'status' => \Model_Invoice::STATUS_CANCELED]);
                }

                return true;
            }
        }

        return false;
    }

    /** Cron: release() for every unpaid grouped invoice that received a payment (the client may never open it again). */
    public static function releaseAll(\Pimple\Container $di): void
    {
        foreach ($di['dbal']->fetchFirstColumn("SELECT m.id FROM invoice m WHERE m.status = 'unpaid' AND " . self::sql('m.id')
            . " AND EXISTS (SELECT 1 FROM `transaction` tx WHERE tx.invoice_id = m.id AND tx.status = 'processed') ORDER BY m.id") as $id) {
            try {
                self::release($di, $di['db']->getExistingModelById('Invoice', (int) $id, 'Invoice not found'));
            } catch (\Throwable $e) {
                $di['logger']->error('Invoice: releasing the payment of Mass Pay invoice #%s failed: %s', $id, $e->getMessage());
            }
        }
    }

    /**
     * Once the grouped invoice is paid and its payment is on the client's balance (Service::markAsPaid() for gateways and
     * markAsPaidByAdminLocked() for Mark as paid call this): applies each line to its invoice while that one is still unpaid,
     * at most what it owes without its fee, and pays it from the credit. What is left stays account credit. Runs once.
     */
    public static function settle(\Pimple\Container $di, \Model_Invoice $invoice): void
    {
        $id = (int) $invoice->id;
        if (!self::is($di, $id)) {
            return;
        }
        $db = $di['dbal'];
        $applied = Tools::withLock($di, 'fb:credit_payment:client:' . (int) $invoice->client_id, static fn (): array => $db->transactional(static function () use ($di, $db, $id): array {
            $group = $db->fetchAssociative('SELECT client_id, currency, status FROM invoice WHERE id = ?', [$id]);
            if (($group['status'] ?? null) !== \Model_Invoice::STATUS_PAID) {
                return [];
            }
            if ($db->fetchOne("SELECT 1 FROM extension_meta WHERE extension = 'mod_invoice' AND rel_type = 'invoice' AND rel_id = ? AND meta_key = ?", [(string) $id, self::SETTLED]) !== false) {
                return [];
            }
            $now = date('Y-m-d H:i:s');
            $db->insert('extension_meta', ['client_id' => (int) $group['client_id'], 'extension' => 'mod_invoice', 'rel_type' => 'invoice', 'rel_id' => (string) $id, 'meta_key' => self::SETTLED, 'meta_value' => '1', 'created_at' => $now, 'updated_at' => $now]);
            $applied = [];
            foreach (self::lines($di, $id) as $originalId => $amount) {
                $row = $db->fetchAssociative('SELECT status, currency FROM invoice WHERE id = ? AND client_id = ?', [$originalId, (int) $group['client_id']]);
                // Paid, cancelled, refunded or with a payment clearing since: its amount stays account credit.
                if (($row['status'] ?? null) !== \Model_Invoice::STATUS_UNPAID || $row['currency'] !== $group['currency'] || PendingPayments::forInvoice($di, $originalId) !== null) {
                    continue;
                }
                $original = $di['db']->getExistingModelById('Invoice', $originalId, 'Invoice not found');
                $due = GatewayFees::base($di, $original);
                $credit = round(min($amount, $due), 2);
                if ($credit > 0) {
                    // Set aside for the invoice as applied credit is (Service::getReservedCredit()), so nothing else spends it.
                    $db->insert('invoice_credit', ['invoice_id' => $originalId, 'client_id' => (int) $group['client_id'], 'amount' => $credit, 'created_at' => $now]);
                    $applied[] = ['invoice' => $original, 'credit' => $credit, 'covered' => $credit >= $due];
                }
            }

            return $applied;
        }));

        $service = $di['mod_service']('Invoice');
        $notes = [];
        foreach ($applied as $line) {
            if ($line['covered']) {
                // Without its own fee: the grouped invoice carried the one fee of this payment.
                GatewayFees::remove($di, $line['invoice']);
                $service->tryPayWithCredits($line['invoice']);
            } elseif ($line['invoice']->gateway_id) {
                GatewayFees::apply($di, $line['invoice'], (int) $line['invoice']->gateway_id);
            }
            $notes[] = '#' . $line['invoice']->id . ' (' . number_format($line['credit'], 2, '.', '') . ')';
        }
        if ($notes !== []) {
            $service->addNote($invoice, 'Mass payment applied to invoices ' . implode(', ', $notes) . '.');
        }
    }

    /** The site key an invoice is paid on; false while its site is lapsed or retired: its invoices wait (owner 2026-11-29). */
    private static function siteOf(\Pimple\Container $di, ?string $key): string|false|null
    {
        try {
            return \ClientFence\Site::byKeyStrict($di, $key)->key;
        } catch (\ClientFence\SiteUnavailableException) {
            return false;
        }
    }
}
