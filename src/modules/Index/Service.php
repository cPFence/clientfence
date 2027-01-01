<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Index;

use ClientFence\InjectionAwareInterface;

class Service implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    /** ClientFence core patch: the dashboard's filter on a site that keeps its records apart, or '' (ClientFence\Site::recordScope()). */
    private string $siteScope = '';

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    /**
     * Get dashboard data for a client.
     *
     * This method aggregates all data needed for the client dashboard into a single
     * response. It fetches profile information, ticket statistics, invoice statistics,
     * order statistics, and recent items.
     *
     * @param \Model_Client $client The client model to get dashboard data for
     *
     * @return array Dashboard data containing profile, tickets, invoices, orders, recent_orders, and recent_tickets
     */
    public function getDashboardData(\Model_Client $client): array
    {
        $data['client_id'] = $client->id;
        $scope = \ClientFence\Site::scopeSql($this->di, 'site', (string) (int) $client->id, 'site_scope');
        $this->siteScope = $scope === null ? '' : ' AND ' . $scope[0];
        $data += $scope[1] ?? [];
        // ClientFence core patch: no ticket box or reply alerts while tickets are off (Support settings).
        $tickets = $this->di['mod_service']('support')->ticketsEnabled();

        return [
            'profile' => $this->getProfile($client),
            'tickets' => $tickets ? $this->getTicketsData($data) : null,
            'invoices' => $this->getInvoicesData($data),
            'orders' => $this->getOrdersData($data),
            // ClientFence core patch: the dashboard and the Domains page use the same expiry window.
            'domains' => array_intersect_key($this->di['mod_service']('servicedomain')->getClientDomainStats((int) $client->id), array_flip(['total', 'active', 'expiring'])),
            'recent_orders' => $this->getRecentOrders($data),
            // ClientFence core patch: the same list without domains, for themes that list domains on their own page.
            'recent_services' => $this->getRecentOrders($data, true),
            'recent_tickets' => $tickets ? $this->getRecentTickets($data) : [],
        ];
    }

    private function getProfile(\Model_Client $client): array
    {
        $clientService = $this->di['mod_service']('client');

        return $clientService->toApiArray($client, true);
    }

    private function getTicketsData(array $data): array
    {
        $sql = 'SELECT status, COUNT(*) as total
                 FROM support_ticket
                 WHERE client_id = :client_id' . $this->siteScope . '
                 GROUP BY status';

        $results = $this->di['db']->getAll($sql, $data);

        $counts = [
            'total' => 0,
            'open' => 0,
            'on_hold' => 0,
            'in_progress' => 0, // ClientFence core patch (CF-948)
            'closed' => 0,
        ];

        foreach ($results as $row) {
            $counts['total'] += (int) $row['total'];

            $status = (string) $row['status'];
            if (array_key_exists($status, $counts) && $status !== 'total') {
                $counts[$status] = (int) $row['total'];
            }
        }

        return $counts;
    }

    private function getRecentTickets(array $data): array
    {
        $sql = 'SELECT st.id
                 FROM support_ticket st
                 WHERE st.client_id = :client_id' . $this->siteScope . '
                 ORDER BY st.updated_at DESC
                 LIMIT 5';

        $rows = $this->di['db']->getAll($sql, $data);

        $ids = array_column($rows, 'id');

        if (empty($ids)) {
            return [];
        }

        $supportService = $this->di['mod_service']('support');

        return $supportService->getBatchForApi($ids, false, $this->di['loggedin_client']);
    }

    private function getInvoicesData(array $data): array
    {
        $sql = 'SELECT status, COUNT(*) as total
                 FROM invoice
                 WHERE client_id = :client_id
                 AND approved = 1' . $this->siteScope . '
                 GROUP BY status';

        $results = $this->di['db']->getAll($sql, $data);

        $counts = [
            'total' => 0,
            'paid' => 0,
            'unpaid' => 0,
        ];

        foreach ($results as $row) {
            $counts['total'] += (int) $row['total'];

            $status = (string) $row['status'];
            if (in_array($status, ['paid', 'unpaid'], true)) {
                $counts[$status] = (int) $row['total'];
            }
        }

        return $counts;
    }

    private function getOrdersData(array $data): array
    {
        $sql = 'SELECT status, COUNT(*) as total
                 FROM client_order
                 WHERE client_id = :client_id
                 AND group_master = 1' . $this->siteScope . '
                 GROUP BY status';

        $results = $this->di['db']->getAll($sql, $data);

        $counts = [
            'total' => 0,
            'active' => 0,
            'expiring' => 0,
        ];

        foreach ($results as $row) {
            // Sum total orders across all statuses
            $counts['total'] += (int) $row['total'];

            // Only track counts for expected statuses to avoid dynamic keys
            if ($row['status'] === 'active') {
                $counts['active'] = (int) $row['total'];
            }
        }

        $systemService = $this->di['mod_service']('system');
        $daysUntilExpiration = $systemService->getParamValue('invoice_issue_days_before_expire', 14);

        // ClientFence core patch (CF-1064): a service set to end at its period end is not one to renew.
        $expiringSql = "SELECT COUNT(*) as total
                        FROM client_order
                        WHERE client_id = :client_id
                        AND group_master = 1
                        AND status = 'active'
                        AND invoice_option = 'issue-invoice'
                        AND period IS NOT NULL
                        AND expires_at IS NOT NULL
                        AND unpaid_invoice_id IS NULL
                        AND NOT EXISTS (SELECT 1 FROM client_order_meta m WHERE m.client_order_id = client_order.id AND m.name = 'cancel_at_period_end' AND m.value = '1')
                        AND DATEDIFF(expires_at, NOW()) <= :days" . $this->siteScope;

        $expiringResult = $this->di['db']->getCell($expiringSql, [
            'client_id' => $data['client_id'],
            'days' => $daysUntilExpiration,
        ] + $data);

        $counts['expiring'] = (int) $expiringResult;

        return $counts;
    }

    private function getRecentOrders(array $data, bool $withoutDomains = false): array
    {
        $sql = 'SELECT co.id
                 FROM client_order co
                 WHERE co.client_id = :client_id
                 AND co.group_master = 1' . ($withoutDomains ? " AND (co.service_type IS NULL OR co.service_type <> 'domain')" : '') . $this->siteScope . '
                 ORDER BY co.updated_at DESC
                 LIMIT 5';

        $rows = $this->di['db']->getAll($sql, $data);

        $ids = array_column($rows, 'id');

        if (empty($ids)) {
            return [];
        }

        $orderService = $this->di['mod_service']('order');

        return $orderService->getBatchForApi($ids, $this->di['loggedin_client']);
    }
}
