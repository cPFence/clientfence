<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicedomain\Api;

use ClientFence\PaginationOptions;

/**
 * Domain service management.
 */
class Client extends \ClientFence\Api\AbstractApi
{
    // ClientFence core patch: the Domains page lists each domain with its order's billing details.
    public function get_list(array $data = []): array
    {
        [$sql, $params] = $this->getService()->getClientDomainListQuery((int) $this->getIdentity()->id, $data);
        $data['per_page'] = min(100, filter_var($data['per_page'] ?? 10, FILTER_VALIDATE_INT, ['options' => ['default' => 10]]));
        $page = $this->getDi()['pager']->getPaginatedResultSet($sql, $params, PaginationOptions::fromArray($data));
        $invoices = $this->getDi()['mod_service']('Invoice');
        foreach ($page['list'] as &$row) {
            $row['order_id'] = (int) $row['order_id'];
            $row['days_left'] = $row['days_left'] === null ? null : (int) $row['days_left'];
            // What the domain renews at, as its own page shows it; null for an order that does not renew.
            $order = $this->getDi()['db']->load('ClientOrder', $row['order_id']);
            $row['renewal'] = $order instanceof \Model_ClientOrder ? $invoices->domainRenewal($order) : null;
            unset($row['renew_price']);
        }

        return $page;
    }

    public function stats(): array
    {
        return $this->getService()->getClientDomainStats((int) $this->getIdentity()->id);
    }

    public function nameservers_get(): array
    {
        return $this->getService()->getClientNameservers((int) $this->getIdentity()->id);
    }

    public function nameservers_set(array $data): bool
    {
        $this->getService()->setClientNameservers((int) $this->getIdentity()->id, $data);

        return true;
    }

    /**
     * Change domain nameservers. Method sends action to registrar.
     *
     * @optional string $ns3 - 3 Nameserver hostname, ie: ns3.mydomain.com
     * @optional string $ns4 - 4 Nameserver hostname, ie: ns4.mydomain.com
     * @optional string $ns5 - 5 Nameserver hostname, ie: ns5.mydomain.com
     *
     * @return true
     */
    public function update_nameservers($data): bool
    {
        $s = $this->_getService($data);

        $this->getDi()['events_manager']->fire(['event' => 'onBeforeClientChangeNameservers', 'params' => $data]);

        $this->getService()->updateNameservers($s, $data);

        $this->getDi()['events_manager']->fire(['event' => 'onAfterClientChangeNameservers', 'params' => $data]);

        return true;
    }

    /**
     * Change domain WHOIS contact details. Method sends action to registrar.
     *
     * @return true
     */
    public function update_contacts($data)
    {
        $s = $this->_getService($data);

        return $this->getService()->updateContacts($s, $data);
    }

    /**
     * Enable domain privacy protection.
     *
     * @return true
     */
    public function enable_privacy_protection($data)
    {
        $s = $this->_getService($data);

        return $this->getService()->enablePrivacyProtection($s);
    }

    /**
     * Disable domain privacy protection.
     *
     * @return true
     */
    public function disable_privacy_protection($data)
    {
        $s = $this->_getService($data);

        return $this->getService()->disablePrivacyProtection($s);
    }

    /**
     * Synchronize domain registration details with the registrar.
     *
     * @return true
     */
    public function sync($data): bool
    {
        $s = $this->_getService($data);
        // ClientFence core patch: client refreshes cannot change the billing schedule.
        $this->getService()->synchronizeDomain($s, false);

        return true;
    }

    /**
     * Retrieve domain transfer code.
     *
     * @optional bool $details - return ['code', 'emailed'] instead of the code
     *
     * @return string|array{code: string, emailed: bool}
     */
    public function get_transfer_code($data)
    {
        $s = $this->_getService($data);

        return $this->getService()->getTransferCode($s, filter_var($data['details'] ?? false, FILTER_VALIDATE_BOOLEAN));
    }

    /**
     * Lock domain.
     *
     * @return bool
     */
    public function lock($data)
    {
        $s = $this->_getService($data);

        return $this->getService()->lock($s);
    }

    /**
     * Unlock domain.
     *
     * @return bool
     */
    public function unlock($data)
    {
        $s = $this->_getService($data);

        return $this->getService()->unlock($s);
    }

    protected function _getService($data)
    {
        if (!isset($data['order_id'])) {
            throw new \ClientFence\Exception('Order ID is required');
        }
        $orderService = $this->getDi()['mod_service']('order');

        $order = $orderService->findForClientById($this->getIdentity(), $data['order_id']);
        if (!$order instanceof \Model_ClientOrder) {
            throw new \ClientFence\InformationException('Order not found');
        }

        $orderService->assertOrderUsable($order);

        $s = $orderService->getOrderService($order);
        if (!$s instanceof \Model_ServiceDomain || $order->status !== \Model_ClientOrder::STATUS_ACTIVE) {
            throw new \ClientFence\Exception('Order is not activated');
        }

        return $s;
    }
}
