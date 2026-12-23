<?php

declare(strict_types=1);

namespace ClientFence\Mod\Servicehosting\Panel;

use ClientFence\InformationException;
use ClientFence\Mod\Order\ActionFailures;

final class StatusCheck
{
    public const ACTION = 'status_check';
    private const STATE = 'hosting_status_check';
    private const EVERY = 86400;

    public static function runIfDue(\Pimple\Container $di): void
    {
        if (!Panels::on($di, 'enhance')) {
            return;
        }
        $db = $di['em']->getConnection();
        $last = json_decode((string) $db->fetchOne('SELECT value FROM mod_clientfence_state WHERE name = ?', [self::STATE]), true);
        if (time() - (int) ($last['ran_at'] ?? 0) < self::EVERY) {
            return;
        }
        $db->executeStatement(
            'INSERT INTO mod_clientfence_state (name, value, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)',
            [self::STATE, json_encode(['ran_at' => time()]), date('Y-m-d H:i:s')],
        );
        $services = "SELECT o.id FROM client_order o JOIN service_hosting h ON h.id = o.service_id
                     JOIN service_hosting_server s ON s.id = h.service_hosting_server_id
                     WHERE o.service_type = 'hosting' AND o.status IN ('active', 'suspended') AND s.manager = 'Enhance'";
        // Retire only the old automatic linking failures for services still awaiting a link.
        $db->executeStatement(
            'UPDATE ' . ActionFailures::TABLE . " SET status = ?, resolved_at = ?, resolved_by = NULL
             WHERE action = ? AND status = ? AND message = ?
               AND client_order_id IN ($services AND (h.panel_org_id IS NULL OR h.panel_subscription_id IS NULL))",
            [ActionFailures::STATUS_DISMISSED, date('Y-m-d H:i:s'), self::ACTION, ActionFailures::STATUS_OPEN, 'This hosting service could not be linked to a panel subscription'],
        );
        $orders = $db->fetchFirstColumn($services . ' AND h.panel_org_id IS NOT NULL AND h.panel_subscription_id IS NOT NULL');
        foreach ($orders as $orderId) {
            try {
                self::check($di, (int) $orderId);
            } catch (\Throwable $e) {
                $di['logger']->warning('Hosting status check for order #%s failed: %s', $orderId, $e->getMessage());
            }
        }
    }

    public static function check(\Pimple\Container $di, int $orderId): bool
    {
        $order = $di['em']->getConnection()->fetchAssociative(
            "SELECT o.status, o.service_id FROM client_order o JOIN service_hosting h ON h.id = o.service_id
             JOIN service_hosting_server s ON s.id = h.service_hosting_server_id
             WHERE o.id = ? AND o.service_type = 'hosting' AND o.status IN ('active', 'suspended') AND s.manager = 'Enhance'",
            [$orderId],
        );
        if ($order === false || !Panels::on($di, 'enhance')) {
            throw new InformationException('This hosting order cannot be checked.');
        }
        $model = $di['db']->load('ServiceHosting', (int) $order['service_id']);
        // A status check must never create a link, even if staff removed it since the daily query.
        [$manager, $account] = $di['mod_service']('servicehosting')->_getAM($model, null, false);
        if ($account->getPanelSubscriptionId() === null || $account->getPanelOrgId() === null) {
            throw new InformationException('This hosting order cannot be checked.');
        }
        $state = $manager->clientfenceSubscriptionState($account);
        $message = match (true) {
            $state === 'gone' => __trans('The panel subscription no longer exists'),
            $state === 'suspended' && $order['status'] === 'active' => __trans('Suspended on the panel but active in billing'),
            $state === 'active' && $order['status'] === 'suspended' => __trans('Active on the panel but suspended in billing'),
            default => null,
        };
        if ($message !== null) {
            ActionFailures::failed($di, $orderId, self::ACTION, new InformationException($message));

            return false;
        }
        ActionFailures::succeeded($di, $orderId, self::ACTION);

        return true;
    }
}
