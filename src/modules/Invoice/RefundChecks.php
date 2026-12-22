<?php

declare(strict_types=1);

/**
 * ClientFence: a gateway can accept a refund and fail it days later. Once a day the refunds of the last 50 days are read back
 * from the gateways that can tell (refundFailed()); a failed one gets a note on its credit note and staff a bell notice. The
 * credit note and its invoice stay as they are: staff settle it with the provider.
 */

namespace ClientFence\Mod\Invoice;

use ClientFence\Mod\Clientfence\Notifications;

final class RefundChecks
{
    /** The cron, once a day. */
    public static function run(\Pimple\Container $di): void
    {
        $system = $di['mod_service']('system');
        $today = date('Y-m-d');
        if ($system->getParamValue('refunds_checked_on') === $today) {
            return;
        }
        $system->setParamValue('refunds_checked_on', $today);

        $deadline = microtime(true) + 60;
        $rows = $di['dbal']->fetchAllAssociative(
            "SELECT id, notes FROM invoice WHERE status = 'refunded' AND updated_at >= ? AND notes LIKE '%: % refund % of payment %' AND notes NOT LIKE '%: Refund % failed at the payment gateway:%'",
            [date('Y-m-d H:i:s', strtotime('-50 days'))], // Stripe gives up a refund that waits for its balance after 45 days.
        );
        shuffle($rows); // A run that ends at the deadline leaves other refunds out each day.
        foreach ($rows as ['id' => $id, 'notes' => $notes]) {
            if (microtime(true) >= $deadline) {
                break;
            }
            if (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d: .* refund (\S+) of payment (\S+)\.[ \t]*\r?$/m', $notes, $match) !== 1) {
                continue;
            }
            [, $refundId, $transactionId] = $match;
            try {
                $gatewayId = $di['dbal']->fetchOne('SELECT gateway_id FROM `transaction` WHERE txn_id = ? AND status = ? AND ' . Service::COMPLETED_PAYMENT_SQL . ' AND amount > 0 ORDER BY id DESC LIMIT 1', [$transactionId, \Model_Transaction::STATUS_PROCESSED]);
                $gateway = $di['db']->load('PayGateway', (int) $gatewayId);
                if (!$gateway instanceof \Model_PayGateway) {
                    continue;
                }
                $adapter = $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
                if (ServiceSubscription::gatewayCan($adapter, 'refundFailed') && ($reason = $adapter->refundFailed($refundId, $transactionId)) !== null) {
                    self::report($di, (int) $id, $refundId, $reason);
                }
            } catch (\Throwable $e) {
                $di['logger']->error('Invoice: checking refund %s failed: %s', $refundId, $e->getMessage());
            }
        }
    }

    /** Also called by a gateway whose provider reports the failure in a notice (Adyen in ClientFence Pro). */
    public static function failed(\Pimple\Container $di, string $refundId, string $reason): void
    {
        $pattern = '% refund ' . strtr($refundId, ['!' => '!!', '%' => '!%', '_' => '!_']) . ' of payment %';
        $id = $di['dbal']->fetchOne("SELECT id FROM invoice WHERE status = 'refunded' AND notes LIKE ? ESCAPE '!' ORDER BY id DESC LIMIT 1", [$pattern]);
        if ($id !== false) {
            self::report($di, (int) $id, $refundId, $reason);
        }
    }

    private static function report(\Pimple\Container $di, int $id, string $refundId, string $reason): void
    {
        $creditNote = $di['db']->getExistingModelById('Invoice', $id);
        if (str_contains($creditNote->notes, ': Refund ' . $refundId . ' failed at the payment gateway: ')) {
            return;
        }
        $invoices = $di['mod_service']('invoice');
        $number = $invoices->toApiArray($creditNote, true, null, true)['serie_nr'];
        $invoices->addNote($creditNote, "Refund $refundId failed at the payment gateway: $reason. The client may not have the money: check it with the provider.");
        Notifications::staff($di, 'refund_failed', ['number' => $number], 'invoice/manage/' . $id, 'invoice', null, 'refund_failed:' . $id);
    }
}
