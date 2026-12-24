<?php

declare(strict_types=1);

/**
 * ClientFence (CF-759, GitHub #175): how an invoice was paid, as its page, print, PDF and "Payment received" email list it:
 * the payments it received, in time order. Only what is recorded, never the method once picked (invoice.gateway_id):
 * - its processed transactions (a gateway payment, a part payment, staff's Mark as Paid, an imported payment). A duplicate
 *   notice is recorded without an amount and left out, as in the amount paid (Service::PAID_SQL);
 * - the account credit applied to it (invoice_credit). Credit a Mass Pay payment left there names that payment;
 * - other account credit that paid it (Service::CREDIT_SQL leaves out its own payments, which pass through the balance).
 * The rows add up to at most the invoice's total: more than that went to the account credit.
 * For whoever may open the invoice: the caller checks that. A row has nothing but these four values.
 */

namespace ClientFence\Mod\Invoice;

final class InvoicePayments
{
    public const CREDIT = 'Account credit';

    /** @return list<array{date: string, method: ?string, transaction: ?string, amount: float}> the method's name is translated where it is shown, as on the checkout */
    public static function rows(\Pimple\Container $di, \Model_Invoice $invoice): array
    {
        if (!in_array($invoice->status, [\Model_Invoice::STATUS_UNPAID, \Model_Invoice::STATUS_PAID, \Model_Invoice::STATUS_REFUNDED], true)) {
            return [];
        }
        $db = $di['dbal'];
        $id = (int) $invoice->id;
        // Money received before an import lowers the total as a line of its own (Clientfence/Whmcs/Money.php).
        $sums = $db->fetchAssociative(
            'SELECT (SELECT COALESCE(-SUM(ii.price * ii.quantity), 0) FROM invoice_item ii WHERE ii.invoice_id = m.id AND ii.unit = ?) AS received,
                CASE WHEN EXISTS (SELECT 1 FROM invoice_item d WHERE d.invoice_id = m.id AND d.type = ?) THEN 0 ELSE ' . Service::CREDIT_SQL . ' END AS credit
             FROM invoice m WHERE m.id = ?',
            [\ClientFence\Mod\Clientfence\Whmcs\Money::RECEIVED_UNIT, \Model_InvoiceItem::TYPE_DEPOSIT, $id],
        );
        $left = round($di['mod_service']('Invoice')->getTotalWithTax($invoice) + (float) ($sums['received'] ?? 0), 2);
        if ($left <= 0) {
            return [];
        }

        $payments = $unfinished = [];
        $credit = (float) $sums['credit'];
        $applied = $db->fetchAllAssociative(
            'SELECT c.amount, c.created_at, (SELECT MIN(g.id) FROM invoice g JOIN invoice_item l ON l.invoice_id = g.id AND l.type = ? AND l.task = ?
                JOIN extension_meta s ON s.client_id = g.client_id AND s.extension = ? AND s.rel_type = ? AND s.rel_id = g.id AND s.meta_key = ? AND s.created_at = c.created_at
                WHERE g.client_id = ?) AS mass_pay
             FROM invoice_credit c WHERE c.invoice_id = ? ORDER BY c.id',
            [\Model_InvoiceItem::TYPE_DEPOSIT, MassPay::TASK . $id, 'mod_invoice', 'invoice', MassPay::SETTLED, (int) $invoice->client_id, $id],
        );
        foreach ($applied as $row) {
            $group = $row['mass_pay'] === null ? [] : self::rows($di, $di['db']->getExistingModelById('Invoice', (int) $row['mass_pay'], 'Invoice not found'));
            $payments[] = [
                'date' => (string) $row['created_at'],
                'method' => $group === [] ? self::CREDIT : self::join($group, 'method'),
                'transaction' => self::join($group, 'transaction'),
                'amount' => (float) $row['amount'],
            ];
            $credit -= (float) $row['amount'];
        }

        // A gateway credits its payment to the balance, pays the invoice from it (the paid email goes out then) and marks the
        // transaction processed last: on a paid invoice an unfinished one counts with what it credited. A processed one without
        // an amount counts with its credit only when that credit is its own row (a duplicate shares its payment's ID).
        $transactions = $db->fetchAllAssociative(
            "SELECT t.created_at, t.txn_id, t.gateway_id, t.status, g.name,
                COALESCE(CASE WHEN t.status = ? THEN t.amount END, (SELECT SUM(b.amount) FROM client_balance b WHERE b.client_id = ? AND b.type NOT IN ('invoice', 'credit', 'affiliate', 'default')
                    AND (t.status <> ? OR b.type IN ('transaction', 'gift')) AND " . Service::PAYMENT_CREDIT_SQL . ')) AS amount
             FROM `transaction` t LEFT JOIN pay_gateway g ON g.id = t.gateway_id
             WHERE t.invoice_id = ? AND t.status <> ? AND COALESCE(t.type, \'\') <> ? ORDER BY t.id',
            [\Model_Transaction::STATUS_PROCESSED, (int) $invoice->client_id, \Model_Transaction::STATUS_PROCESSED, $id, \Model_Transaction::STATUS_REVERSED, \Payment_Transaction::TXTYPE_REFUND],
        );
        $recorded = [];
        foreach ($transactions as $row) {
            if ((float) $row['amount'] <= 0) {
                continue;
            }
            $number = trim((string) $row['txn_id']);
            $payment = ['date' => (string) $row['created_at'], 'method' => (string) $row['name'] === '' ? null : (string) $row['name'], 'transaction' => $number === '' ? null : $number, 'amount' => (float) $row['amount']];
            $key = $row['gateway_id'] . '|' . $number;
            if ($row['status'] === \Model_Transaction::STATUS_PROCESSED) {
                $payments[] = $payment;
                $recorded[$key] = true;
            } elseif ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
                $unfinished[$key] ??= $payment;
            }
        }

        $byDate = static fn (array $a, array $b): int => $a['date'] <=> $b['date'];
        usort($payments, $byDate);
        array_push($payments, ...array_values(array_diff_key($unfinished, $recorded)));
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            $payments[] = ['date' => (string) $invoice->paid_at, 'method' => self::CREDIT, 'transaction' => null, 'amount' => $credit];
        }
        $rows = [];
        foreach ($payments as $payment) {
            $payment['amount'] = round(min($payment['amount'], $left), 2);
            if ($payment['amount'] > 0) {
                $left = round($left - $payment['amount'], 2);
                $rows[] = $payment;
            }
        }
        usort($rows, $byDate);

        return $rows;
    }

    /** The payments of a Mass Pay invoice in one row: its method, or all of them when it was paid in parts. */
    private static function join(array $rows, string $key): ?string
    {
        return implode(', ', array_unique(array_filter(array_column($rows, $key), static fn (?string $value): bool => $value !== null))) ?: null;
    }
}
