<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

/**
 * Orders management.
 */

namespace ClientFence\Mod\Order\Api;

use ClientFence\Mod\Client\Entity\Client as ClientEntity;
use ClientFence\Mod\Order\Entity\Order;
use ClientFence\Mod\Order\Repository\OrderRepository;
use ClientFence\InformationException;
use ClientFence\PaginationOptions;
use ClientFence\Tools;
use ClientFence\Validation\Api\RequiredParams;
use Symfony\Component\HttpFoundation\Response;

class Admin extends \ClientFence\Api\AbstractApi
{
    private ?OrderRepository $orderRepository = null;

    protected function getOrderRepository(): OrderRepository
    {
        $this->orderRepository ??= $this->getDi()['em']->getRepository(Order::class);

        return $this->orderRepository;
    }

    /**
     * Get order details.
     *
     * @return array
     */
    public function get($data)
    {
        $this->checkPermissions('order', 'view');

        $deep = isset($data['deep']) ? (bool) $data['deep'] : true;
        $model = $this->_getOrder($data);
        $order = $this->getService()->toApiArray($model, $deep, $this->getIdentity());
        // ClientFence core patch (CF-895): an invoice cancelled on its own page stays linked, but is not an unpaid one: staff can issue another.
        if (!empty($order['unpaid_invoice_id']) && $this->getDi()['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [(int) $order['unpaid_invoice_id']]) !== \Model_Invoice::STATUS_UNPAID) {
            $order['unpaid_invoice_id'] = null;
        }
        // ClientFence core patch (CF-477): a domain's next renewal, as the client's page shows it (Invoice\Service::domainRenewal()).
        if (($order['service_type'] ?? null) === 'domain' && ($legacy = $this->getDi()['db']->load('ClientOrder', (int) $model->getId())) instanceof \Model_ClientOrder) {
            $order['domain_renewal'] = $this->getDi()['mod_service']('Invoice')->domainRenewal($legacy);
            // ClientFence core patch (CF-827): when a paid renewal goes to the registrar, which takes it only from then.
            $order['renewal_waits_until'] = $this->getService()->renewalWaitsUntil((int) $model->getId());
        }

        return $order;
    }

    /**
     * Return paginated list of orders.
     *
     * @optional string $date_from - show only order places after this date
     * @optional string $date_to - show only order places till this date
     * @optional bool $expiring - show only domains that expire within 30 days
     * @optional bool $paid - show only paid (or free) orders with no unpaid invoice that are not waiting for review
     *
     * @return array
     */
    public function get_list($data)
    {
        $this->checkPermissions('order', 'view');

        $orderConfig = $this->getDi()['mod']('order')->getConfig();
        $data['hide_addons'] = (isset($orderConfig['show_addons']) && $orderConfig['show_addons']) ? 0 : 1;

        // ClientFence core patch: the site filter (ClientFence\Site, only with a site module; never the caller's own value).
        $data[\ClientFence\Site::FILTER] = \ClientFence\Site::staffFilter($this->getDi(), $data['site'] ?? null);
        [$sql, $params] = $this->getService()->getSearchQuery($data);
        $resultSet = $this->getDi()['pager']->getPaginatedResultSet($sql, $params, PaginationOptions::fromArray($data));

        $resultSet['list'] = $this->getService()->getBatchForApi(
            array_column($resultSet['list'], 'id'),
            $this->getIdentity()
        );
        // ClientFence core patch: each order's site name (ClientFence\Site::named(), only with a site module).
        $resultSet['list'] = \ClientFence\Site::named($this->getDi(), 'order', $resultSet['list']);

        return $resultSet;
    }

    /**
     * Place new order for client. Admin is able to order disabled products.
     *
     * @optional array $config - Depending on product type, you may need to pass product configuration options
     * @optional int $quantity - Quantity of products to order. Default 1
     * @optional float $price - Overridden unit price in default currency. Default is product price for selected period.
     * @optional string $group_id - Order group id. Assign order to be as an addon for other order
     * @optional string $currency - Order currency. If not passed, default is used
     * @optional string $title - Order title. If not passed, product title is used
     * @optional bool $activate - activate immediately
     * @optional string $invoice_option - Options: "no-invoice", "issue-invoice"; Default: no-invoice
     * @optional bool $mark_invoice_paid - Mark the generated invoice as paid after the order is created
     * @optional int $gateway_id - Payment gateway to associate with the invoice when mark_invoice_paid is used
     * @optional bool $use_credit - Pay the new invoice from the client's credit, up to its total; Default: true
     * @optional bool $draft - Leave the new invoice a draft (not approved, no email); Default: false
     * @optional string $transactionId - Custom transaction ID to use when the selected gateway is Custom
     * @optional string $created_at - date when order was created. Default: now
     * @optional string $updated_at - date when order was updated. Default: now
     *
     * @return int
     */
    #[RequiredParams([
        'client_id' => 'Choose a client.',
        'product_id' => 'Product ID was not passed',
    ])]
    public function create($data)
    {
        $this->checkPermissions('order', 'manage');

        $markInvoicePaid = Tools::normalizeBoolean($data['mark_invoice_paid'] ?? false);
        $data['mark_invoice_paid'] = $markInvoicePaid;

        if ($markInvoicePaid) {
            // ClientFence core patch: paying an invoice during order creation requires invoice management permission.
            $this->checkPermissions('invoice', 'manage_invoices');

            if (($data['invoice_option'] ?? 'no-invoice') !== 'issue-invoice') {
                throw new InformationException('Marking an invoice as paid requires the order to issue an invoice.');
            }
            if (Tools::normalizeBoolean($data['draft'] ?? false)) {
                throw new InformationException('A draft invoice cannot be marked as paid.');
            }

            $this->getDi()['mod_service']('Invoice')->validateAdminMarkAsPaidRequest($data);
        }

        $client = $this->di['em']->getRepository(ClientEntity::class)->find($data['client_id'])
            ?? throw new InformationException('Client not found');
        $product = $this->di['mod_service']('product')->findProductById((int) $data['product_id']);

        // ClientFence core patch: the order (and its invoice) on the site staff chose, one the client may use (ClientFence\Site).
        return \ClientFence\Site::onClientSite($this->di, (int) $client->getId(), $data['site'] ?? null, fn () => $this->getService()->createOrder($client, $product, $data));
    }

    /**
     * ClientFence: the Order Summary of a staff order (Add New Order): its lines, discount, tax and total, made as
     * create_many would and rolled back.
     *
     * @param array $data client_id, items (see create_many), promocode
     */
    #[RequiredParams(['client_id' => 'Choose a client.'])]
    public function quote($data): array
    {
        $this->checkPermissions('order', 'manage');

        return $this->staffOrder($data, null);
    }

    /**
     * ClientFence: Add New Order as WHMCS: several products and domains in one order with one invoice.
     *
     * @param array $data client_id; items: [{product_id (none: a domain), period, quantity, config, price, domain_price}];
     *                    promocode, gateway_id, invoice (issue one), draft (leave it unapproved), send_email, use_credit,
     *                    mark_invoice_paid and its payment fields, activate. An item's config (and its `domain`) may hold `_start_date`
     *                    (Y-m-d, today or a past day: the service starts then; the invoice is dated today) and `import`
     *                    (already set up: no module or registrar action; a registered domain is an existing one)
     *
     * @return array{order_ids: int[], invoice_id: int|null}
     */
    #[RequiredParams(['client_id' => 'Choose a client.'])]
    public function create_many($data): array
    {
        $this->checkPermissions('order', 'manage');
        $data['mark_invoice_paid'] = Tools::normalizeBoolean($data['mark_invoice_paid'] ?? false);
        $data['invoice'] = Tools::normalizeBoolean($data['invoice'] ?? true);
        if ($data['mark_invoice_paid']) {
            // As create: paying the invoice needs invoice management permission and an invoice.
            $this->checkPermissions('invoice', 'manage_invoices');
            if (!$data['invoice']) {
                throw new InformationException('Marking an invoice as paid requires the order to issue an invoice.');
            }
            if (Tools::normalizeBoolean($data['draft'] ?? false)) {
                throw new InformationException('A draft invoice cannot be marked as paid.');
            }
            $this->getDi()['mod_service']('Invoice')->validateAdminMarkAsPaidRequest($data);
        }

        unset($data['quote']);

        return $this->staffOrder($data, [
            'invoice' => $data['invoice'],
            'activate' => Tools::normalizeBoolean($data['activate'] ?? false),
            'send_email' => Tools::normalizeBoolean($data['send_email'] ?? true),
            'use_credit' => Tools::normalizeBoolean($data['use_credit'] ?? true),
        ] + $data);
    }

    /**
     * ClientFence: the add-ons this service can take now (Order/AddonOrders.php), for Add Add-on on the order page; staff
     * order one with create_many (an item with `addon_for`: this order's id).
     *
     * @return list<array<string, mixed>>
     */
    #[RequiredParams(['id' => 'Order ID was not passed'])]
    public function addon_offers($data): array
    {
        $this->checkPermissions('order', 'view');

        $order = $this->getDi()['db']->getExistingModelById('ClientOrder', (int) $data['id'], 'Order Not Found');
        // ClientFence core patch: priced on the client's site, where create_many orders the add-on; none while it cannot price them.
        try {
            return \ClientFence\Site::onClientSite($this->getDi(), (int) $order->client_id, null, fn (): array => \ClientFence\Mod\Order\AddonOrders::offers($this->getDi(), $order));
        } catch (\ClientFence\SiteUnavailableException) {
            return [];
        }
    }

    private function staffOrder(array $data, ?array $staff): array
    {
        $client = $this->getDi()['db']->getExistingModelById('Client', (int) $data['client_id'], 'Client not found');
        $items = is_array($data['items'] ?? null) ? array_values($data['items']) : [];
        $gatewayId = empty($data['gateway_id']) ? null : (int) $data['gateway_id'];

        // ClientFence core patch: the order (and its invoice) on the site staff chose, one the client may use (ClientFence\Site).
        return \ClientFence\Site::onClientSite($this->getDi(), (int) $client->id, $data['site'] ?? null, fn (): array => $this->getDi()['mod_service']('cart')->staffOrder($client, $items, trim((string) ($data['promocode'] ?? '')), $gatewayId, $staff));
    }

    /**
     * Update order settings.
     *
     * @optional string $period - Order billing period, ie: 1Y
     * @optional string $expires_at - Order expiration date, ie: 2022-12-29
     * @optional string $activated_at - Order activation date, ie: 2022-12-29
     * @optional string $title - new order title
     * @optional string $price - new order price, new invoice will be issued with this amount
     * @optional string $status - manual orders status change. Does not perform action on service
     * @optional string $reason - order status change reason
     * @optional string $notes - staff notes (clients do not see them)
     * @optional array  $meta - list of meta properties
     * @optional bool   $auto_suspend_override - Override Auto-Suspend: the cron neither suspends nor cancels the order (ClientFence)
     * @optional string $auto_suspend_until - with the override: do not suspend until this date (YYYY-MM-DD), blank for no end
     * @optional string $domain_renewal_price - ClientFence core patch: annual domain renewal override in the order currency, blank to clear
     * @optional bool   $recalculate - ClientFence core patch: Recalculate on Save (WHMCS): the price comes from the product, its cycle and options; $price is ignored
     * @optional int    $gateway_id - ClientFence core patch: the service's payment method, preselected on its renewal invoices; empty for the client's choice
     *
     * @return bool
     */
    public function update($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);

        return $this->getService()->updateOrder($order, $data);
    }

    /**
     * ClientFence core patch: set or remove the order's promotion for its next renewals (Invoice/Promotions.php).
     * Invoices already issued do not change: invoice/promo_apply discounts an unpaid one.
     *
     * @optional int $promo_id - a recurring promotion; empty removes it
     *
     * @return bool
     */
    #[RequiredParams(['id' => 'Order ID was not passed'])]
    public function promo_set($data): bool
    {
        $this->checkPermissions('order', 'manage');
        $this->checkPermissions('product', 'manage_promos');
        $promo = empty($data['promo_id']) ? null : $this->getDi()['mod_service']('Product')->findPromoById((int) $data['promo_id']);

        return \ClientFence\Mod\Invoice\Promotions::setOnOrder($this->getDi(), $this->getDi()['db']->getExistingModelById('ClientOrder', (int) $data['id'], 'Order not found'), $promo);
    }

    /**
     * Activate order depending on current status.
     *
     * @optional bool $force - Skip order status checking. Force activate even active order
     *
     * @return bool
     */
    public function activate($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        // ClientFence core patch: staff activate the order themselves; a payment or a retry that activates it does not say so.
        return $this->getService()->activateOrder($order, ['by_staff' => true] + $data);
    }

    /**
     * Activate order depending on current status.
     *
     * @return bool
     */
    public function renew($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);

        if ($order->getStatus() == Order::STATUS_PENDING_SETUP || $order->getStatus() == Order::STATUS_FAILED_SETUP) {
            return $this->activate($data);
        }

        // ClientFence core patch (CF-1063): extensions can refuse a staff renewal before either renewal path runs.
        $this->getDi()['events_manager']->fire(['event' => 'onBeforeStaffOrderRenew', 'params' => ['id' => (int) $order->getId()]]);

        // ClientFence core patch: a waiting paid renewal line is applied instead (Service::applyPaidRenewal).
        if ($this->getService()->applyPaidRenewal((int) $order->getId())) {
            return true;
        }
        return $this->getService()->renewOrder($order, $data);
    }

    /**
     * Suspend order.
     *
     * @optional string $reason - Suspension reason message
     * @optional bool $skip_event - Skip calling event hooks
     *
     * @return bool
     */
    public function suspend($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        $skip_event = Tools::normalizeBoolean($data['skip_event'] ?? false);

        $reason = $data['reason'] ?? null;

        return $this->getService()->suspendFromOrder($order, $reason, $skip_event);
    }

    /**
     * Unsuspend suspended order.
     *
     * @return bool
     */
    public function unsuspend($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        if ($order->getStatus() != Order::STATUS_SUSPENDED) {
            throw new InformationException('Only suspended orders can be unsuspended');
        }

        // ClientFence core patch: a waiting paid renewal line is applied instead (Service::applyPaidRenewal).
        return $this->getService()->applyPaidRenewal((int) $order->getId()) || $this->getService()->unsuspendFromOrder($order);
    }

    /**
     * Cancel order.
     *
     * @optional bool $skip_event - Skip calling event hooks
     * @optional bool $cancel_at_period_end - Keep the order active until the end of its paid period
     *
     * @return bool
     */
    public function cancel($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        $skip_event = Tools::normalizeBoolean($data['skip_event'] ?? false);
        $cancelAtPeriodEnd = Tools::normalizeBoolean($data['cancel_at_period_end'] ?? false);

        $reason = $data['reason'] ?? null;

        if ($cancelAtPeriodEnd) {
            return $this->getService()->scheduleCancellationFromOrder($order, $reason);
        }

        // Staff cancelling the order also cancel its unpaid first invoice, as WHMCS.
        return $this->getService()->cancelFromOrder($order, $reason, $skip_event, true);
    }

    /**
     * ClientFence core patch: Suspend all, Unsuspend all and Cancel all on the client page. `action` (suspend, unsuspend,
     * cancel) runs on each order of `client_id` it applies to (active; suspended; active or suspended) through the
     * single-order call (suspend() with `reason`, unsuspend(), cancel()), services before add-ons. A failed order is
     * reported and the others go on: {done, failed: [{id, title, error}]}.
     */
    #[RequiredParams(['client_id' => 'Client ID was not passed', 'action' => 'Action was not passed'])]
    public function client_services_action($data): array
    {
        $this->checkPermissions('order', 'manage');
        $states = ['suspend' => ['active'], 'unsuspend' => ['suspended'], 'cancel' => ['active', 'suspended']][$data['action']] ?? throw new InformationException('Unknown action');
        $db = $this->getDi()['dbal'];
        $orders = $db->fetchAllAssociative(
            'SELECT id, title FROM client_order WHERE client_id = ? AND status IN (?) ORDER BY group_master DESC, id',
            [(int) $data['client_id'], $states],
            [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::STRING]
        );
        $result = ['done' => 0, 'failed' => []];
        foreach ($orders as $order) {
            // An add-on its service took along is already done.
            if (!in_array($db->fetchOne('SELECT status FROM client_order WHERE id = ?', [$order['id']]), $states, true)) {
                continue;
            }

            // ClientFence core patch: only the orders the staff member may act on, the others left out unnamed (ClientFence\Site::staffMayOpen()).
            if (!\ClientFence\Site::staffMayOpen($this->getDi(), 'order', (int) $order['id'], 'act')) {
                continue;
            }

            try {
                match ($data['action']) {
                    'suspend' => $this->suspend(['id' => $order['id'], 'reason' => $data['reason'] ?? null]),
                    'unsuspend' => $this->unsuspend(['id' => $order['id']]),
                    'cancel' => $this->cancel(['id' => $order['id']]),
                };
                ++$result['done'];
            } catch (\Throwable $e) {
                $result['failed'][] = ['id' => (int) $order['id'], 'title' => $order['title'], 'error' => $e->getMessage()];
            }
        }

        return $result;
    }

    /**
     * Check whether an order can be cancelled at the end of its period: it has an expiry.
     */
    public function can_cancel_at_period_end($data): bool
    {
        $this->checkPermissions('order', 'view');

        return $this->getService()->canCancelAtPeriodEnd($this->getService()->getLegacyOrder($this->_getOrder($data)));
    }

    /**
     * Uncancel canceled order.
     *
     * @return bool
     */
    public function uncancel($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        if ($order->getStatus() != Order::STATUS_CANCELED) {
            throw new InformationException('Only canceled orders can be uncanceled');
        }
        return $this->getService()->uncancelFromOrder($order);
    }

    /**
     * Delete order.
     *
     * @optional bool $delete_addons - Remove addons also. Default false.
     *
     * @return bool
     */
    public function delete($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        $delete_addons = Tools::normalizeBoolean($data['delete_addons'] ?? false);
        $forceDelete = Tools::normalizeBoolean($data['force_delete'] ?? false);

        if ($delete_addons) {
            $list = $this->getService()->getOrderAddonsList($order);
            foreach ($list as $addon) {
                $this->getService()->deleteFromOrder($addon, $forceDelete);
            }
        }

        return $this->getService()->deleteFromOrder($order, $forceDelete);
    }

    /**
     * Suspend all expired orders.
     *
     * @return bool
     */
    public function batch_suspend_expired($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->batchSuspendExpired();
    }

    /**
     * Cancel all suspended orders.
     * Configure how many days suspended order should be kept before canceling.
     *
     * @return bool
     */
    public function batch_cancel_suspended($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->batchCancelSuspended();
    }

    /**
     * Remove pending-setup orders whose linked invoice has been unpaid past its due date for too long.
     * Configure how many days an unpaid order should be kept before it is removed.
     *
     * @return bool
     */
    public function batch_cancel_unpaid($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->batchCancelUnpaid();
    }

    /**
     * Update order config.
     *
     * @return bool
     */
    #[RequiredParams(['config' => 'Order config not passed'])]
    public function update_config($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);

        $config = $data['config'] ?? null;
        if (!is_array($config)) {
            throw new \ClientFence\Exception('Order config not passed');
        }

        return $this->getService()->updateOrderConfig($order, $config);
    }

    /**
     * Get order service data.
     *
     * @return array
     */
    public function service($data)
    {
        $this->checkPermissions('order', 'view');

        $order = $this->_getOrder($data);

        return $this->getService()->getOrderServiceData($order, $this->getIdentity());
    }

    /**
     * Get paginated order statuses history list.
     *
     * @return array
     */
    public function status_history_get_list($data)
    {
        $this->checkPermissions('order', 'view');

        $order = $this->_getOrder($data);

        $data['client_order_id'] = $order->getId();

        [$sql, $bindings] = $this->getService()->getOrderStatusSearchQuery($data);

        return $this->getDi()['pager']->getPaginatedResultSet($sql, $bindings, PaginationOptions::fromArray($data));
    }

    /**
     * Add order status history change.
     *
     * @return array
     */
    #[RequiredParams(['status' => 'Order status was not passed'])]
    public function status_history_add($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);

        $notes = $data['notes'] ?? null;

        return $this->getService()->orderStatusAdd($order, $data['status'], $notes);
    }

    /**
     * Remove order status history item.
     *
     * @return bool
     */
    #[RequiredParams(['id' => 'Order history line ID was not passed'])]
    public function status_history_delete($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->orderStatusRm($data['id']);
    }

    /**
     * Return order statuses codes with counter.
     *
     * @return array
     */
    public function get_statuses()
    {
        $this->checkPermissions('order', 'view');

        return $this->getService()->counter();
    }

    /**
     * Return available invoice options.
     */
    public function get_invoice_options($data): array
    {
        $this->checkPermissions('order', 'view');

        return [
            'issue-invoice' => __trans('Automatically Issue Renewal Invoices'),
            'no-invoice' => __trans('Issue Invoices Manually'),
        ];
    }

    /**
     * Return order statuses codes with titles.
     */
    public function get_status_pairs($data): array
    {
        $this->checkPermissions('order', 'view');

        // ClientFence core patch: translated labels (the status lists showed them in English in every language).
        return [
            Order::STATUS_PENDING_SETUP => __trans('Pending Setup'),
            Order::STATUS_FAILED_SETUP => __trans('Setup Failed'),
            // ClientFence core patch (CF-566): failed renewals can be filtered and kept on the order page.
            Order::STATUS_FAILED_RENEW => __trans('Renewal Failed'),
            Order::STATUS_ACTIVE => __trans('Active'),
            Order::STATUS_SUSPENDED => __trans('Suspended'),
            Order::STATUS_CANCELED => __trans('Canceled'),
        ];
    }

    /**
     * Return order addons list.
     */
    public function addons($data): array
    {
        $this->checkPermissions('order', 'view');

        $model = $this->_getOrder($data);
        $list = $this->getService()->getOrderAddonsList($model);
        $result = [];
        foreach ($list as $order) {
            $result[] = $this->getService()->toApiArray($order);
        }

        return $result;
    }

    protected function _getOrder($data)
    {
        $required = [
            'id' => 'Order ID was not passed',
        ];
        $this->getDi()['validator']->checkRequiredParamsForArray($required, $data);

        $order = $this->getOrderRepository()->find((int) $data['id']);
        if (!$order instanceof Order) {
            throw new InformationException('Order Not Found');
        }

        return $order;
    }

    /**
     * Deletes orders with given IDs.
     *
     * @optional bool $delete_addons - Remove addons also. Default false.
     */
    #[RequiredParams(['ids' => 'Order IDs were not passed'])]
    public function batch_delete($data): bool
    {
        $this->checkPermissions('order', 'manage');

        $delete_addons = Tools::normalizeBoolean($data['delete_addons'] ?? false);

        foreach ($data['ids'] as $id) {
            $this->delete(['id' => $id, 'delete_addons' => $delete_addons]);
        }

        return true;
    }

    public function export_csv($data): Response
    {
        $this->checkPermissions('order', 'view');
        $this->checkPermissions('order', 'export');

        $data['headers'] ??= [];

        return $this->getService()->exportCSV($data['headers']);
    }

    /**
     * ClientFence: failed order actions (Orders > Failed actions; ActionFailures).
     *
     * @optional string $status - open (default), resolved, dismissed or all
     * @optional int $order_id - only this order's entries
     */
    public function failed_action_get_list($data): array
    {
        $this->checkPermissions('order', 'view');

        $status = (string) ($data['status'] ?? \ClientFence\Mod\Order\ActionFailures::STATUS_OPEN);
        if ($status === 'all') {
            $status = '';
        } elseif (!in_array($status, [\ClientFence\Mod\Order\ActionFailures::STATUS_OPEN, \ClientFence\Mod\Order\ActionFailures::STATUS_RESOLVED, \ClientFence\Mod\Order\ActionFailures::STATUS_DISMISSED], true)) {
            throw new InformationException('Unknown status.');
        }
        $orderId = isset($data['order_id']) && $data['order_id'] !== '' ? (int) $data['order_id'] : null;

        return \ClientFence\Mod\Order\ActionFailures::getList(
            $this->getDi()['em']->getConnection(),
            $status,
            (int) ($data['page'] ?? 1),
            (int) ($data['per_page'] ?? 25),
            $orderId,
        );
    }

    /**
     * ClientFence: runs a failed order action again.
     */
    #[RequiredParams(['id' => 'Failed action ID was not passed'])]
    public function failed_action_retry($data): bool
    {
        $this->checkPermissions('order', 'manage');

        return \ClientFence\Mod\Order\ActionFailures::retry($this->getDi(), (int) $data['id'], $this->adminId());
    }

    /**
     * ClientFence: closes a failed order action without running it again.
     */
    #[RequiredParams(['id' => 'Failed action ID was not passed'])]
    public function failed_action_dismiss($data): bool
    {
        $this->checkPermissions('order', 'manage');

        return \ClientFence\Mod\Order\ActionFailures::dismiss($this->getDi(), (int) $data['id'], $this->adminId());
    }

    /**
     * ClientFence: a product's or a service's upgrade rule (Order\Upgrades): upgrade and downgrade
     * each 'allow', 'block' or 'default'.
     *
     * @return array{upgrade: string, downgrade: string}
     */
    #[RequiredParams(['scope' => 'Scope was not passed', 'id' => 'ID was not passed'])]
    public function upgrade_rule_get($data): array
    {
        $scope = $this->upgradeScope($data, false);
        $rule = \ClientFence\Mod\Order\Upgrades::rule($this->getDi(), $scope, (int) $data['id']);
        $word = static fn (?bool $v): string => $v === null ? 'default' : ($v ? 'allow' : 'block');

        return ['upgrade' => $word($rule['upgrade']), 'downgrade' => $word($rule['downgrade'])];
    }

    /**
     * ClientFence: saves a product's (scope product) or a service's (scope order) upgrade rule.
     */
    #[RequiredParams(['scope' => 'Scope was not passed', 'id' => 'ID was not passed', 'upgrade' => 'Upgrade rule was not passed', 'downgrade' => 'Downgrade rule was not passed'])]
    public function upgrade_rule_save($data): bool
    {
        $scope = $this->upgradeScope($data, true);
        $id = (int) $data['id'];
        $exists = $scope === \ClientFence\Mod\Order\Upgrades::SCOPE_ORDER
            ? $this->getDi()['db']->load('ClientOrder', $id) instanceof \Model_ClientOrder
            : $this->getDi()['em']->getConnection()->fetchOne('SELECT 1 FROM product WHERE id = ?', [$id]) !== false;
        if (!$exists) {
            throw new InformationException('Unknown product or service.');
        }
        \ClientFence\Mod\Clientfence\Service::ensureTables($this->getDi(), true);
        \ClientFence\Mod\Order\Upgrades::saveRule($this->getDi(), $scope, $id, (string) $data['upgrade'], (string) $data['downgrade']);
        $this->getDi()['logger']->info('Saved the upgrade rule of %s #%d', $scope, $id);

        return true;
    }

    /**
     * ClientFence: a service's upgrades and downgrades, newest first.
     */
    #[RequiredParams(['id' => 'Order ID was not passed'])]
    public function upgrade_history($data): array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\Upgrades::history($this->getDi(), (int) $data['id']);
    }

    /**
     * ClientFence: a service's configurable options (Product/Options.php) for staff: the
     * product's options, hidden ones too, and the service's choice and lines.
     */
    #[RequiredParams(['id' => 'Order ID was not passed'])]
    public function options_get($data): array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\Upgrades::staffView($this->getDi(), (int) $data['id']);
    }

    /**
     * ClientFence: staff set a service's configurable options (`options`: option id => value id,
     * 0/1 or a quantity); with `reprice`, the recurring price moves by the difference. No invoice.
     * ClientFence core patch: with `change_package`, a service module's own type applies them (its action_change_package()).
     */
    #[RequiredParams(['id' => 'Order ID was not passed'])]
    public function options_update($data): bool
    {
        $this->checkPermissions('order', 'manage');
        $choice = isset($data['options']) && is_array($data['options']) ? $data['options'] : [];
        \ClientFence\Mod\Order\Upgrades::staffSetOptions($this->getDi(), (int) $data['id'], $choice, !empty($data['reprice']), !empty($data['change_package']));

        return true;
    }

    /**
     * ClientFence core patch: Edit Order "First Payment Amount", as WHMCS: the service's lines (with its setup fee and
     * discount) on the first invoice that billed it, before tax, or with it when prices include tax (the lines hold the
     * net price then: Invoice\Service::applyInclusiveTax()); null without one (an imported service).
     *
     * @return array{amount: float, currency: string, invoice_id: int}|null
     */
    #[RequiredParams(['id' => 'Order ID was not passed'])]
    public function first_payment($data): ?array
    {
        $this->checkPermissions('order', 'view');
        $db = $this->getDi()['dbal'];
        $invoiceId = $db->fetchOne('SELECT MIN(invoice_id) FROM invoice_item WHERE type = ? AND rel_id = ?', [\Model_InvoiceItem::TYPE_ORDER, (string) (int) $data['id']]);
        if (!$invoiceId) {
            return null;
        }
        $invoice = $db->fetchAssociative('SELECT currency, taxrate, tax_adjust FROM invoice WHERE id = ?', [(int) $invoiceId]);
        $lines = $db->fetchAllAssociative('SELECT type, rel_id, price, quantity, taxed FROM invoice_item WHERE invoice_id = ? AND type <> ?', [(int) $invoiceId, \Model_InvoiceItem::TYPE_DEPOSIT]);
        $own = array_filter($lines, static fn (array $l): bool => (string) $l['rel_id'] === (string) (int) $data['id'] && in_array($l['type'], [\Model_InvoiceItem::TYPE_ORDER, \Model_InvoiceItem::TYPE_CUSTOM], true));
        if ($invoice === false || $own === []) {
            return null;
        }
        // With prices that include tax a taxed line holds the net unit price (Invoice\Service::applyInclusiveTax()): each
        // unit's price with tax, plus this service's share of what that leaves of the invoice's real taxed total
        // (its tax and tax_adjust), is what the client paid. Otherwise the amount is before tax.
        // shortcut: the gross line price is not stored, so on a shared tax-inclusive invoice with large quantities a
        // service's share can be off (display only); store the gross in applyInclusiveTax() if that ever matters.
        // ClientFence core patch: the invoice's own site's tax policy (Invoice\ServiceTax::siteSettings()).
        // A read for the staff order page: it opens also for a lapsed or retired brand.
        $rate = \ClientFence\Site::on($this->getDi(), 'invoice', (int) $invoiceId, fn (): bool => $this->getDi()['mod_service']('Invoice')->pricesIncludeTax(), false) ? (float) $invoice['taxrate'] : 0.0;
        $gross = static fn (array $l): float => ($rate > 0 && $l['taxed'] ? round((float) $l['price'] * (100 + $rate) / 100, 2) : (float) $l['price']) * (float) $l['quantity'];
        $sum = static fn (array $ls, callable $f): float => array_sum(array_map($f, $ls));
        $amount = $sum($own, $gross);
        if ($rate > 0) {
            $taxed = static fn (array $ls): array => array_filter($ls, static fn (array $l): bool => (bool) $l['taxed']);
            $net = $sum($taxed($lines), static fn (array $l): float => (float) $l['price'] * (float) $l['quantity']);
            $rebuilt = $sum($taxed($lines), $gross);
            $residual = $net + \ClientFence\Mod\Invoice\Service::taxOf($net, $rate, (float) $invoice['tax_adjust']) - $rebuilt;
            $amount += $rebuilt != 0 ? $residual * $sum($taxed($own), $gross) / $rebuilt : 0.0;
        }

        return ['amount' => round($amount, 2), 'currency' => (string) $invoice['currency'], 'invoice_id' => (int) $invoiceId];
    }

    /**
     * ClientFence: the products staff can move a service to (Order\Upgrades::moveTargets()), id => title.
     */
    #[RequiredParams(['id' => 'Order ID was not passed'])]
    public function move_targets($data): array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\Upgrades::moveTargets($this->getDi(), $this->getDi()['db']->getExistingModelById('ClientOrder', (int) $data['id'], 'Order not found'));
    }

    /**
     * ClientFence: staff move a service to another product, as WHMCS (Order\Upgrades::staffMove()); with
     * `recalculate`, the price is the new product's; with `change_package`, a hosting account moves to its plan (a service module's own type: its action_change_package()).
     */
    #[RequiredParams(['id' => 'Order ID was not passed', 'product_id' => 'Product ID was not passed'])]
    public function move_product($data): bool
    {
        $this->checkPermissions('order', 'manage');
        \ClientFence\Mod\Order\Upgrades::staffMove($this->getDi(), (int) $data['id'], (int) $data['product_id'], !empty($data['recalculate']), !empty($data['change_package']));

        return true;
    }

    /**
     * ClientFence core patch: staff move a service and its add-ons to another client, as Blesta (Order\ClientMove).
     */
    #[RequiredParams(['id' => 'Order ID was not passed', 'client_id' => 'Client ID was not passed'])]
    public function move_client($data): bool
    {
        $this->checkPermissions('order', 'manage');
        \ClientFence\Mod\Order\ClientMove::move($this->getDi(), (int) $data['id'], (int) $data['client_id'], (int) $this->adminId());

        return true;
    }

    /** ClientFence: the waiting cancellation requests (Orders > Cancellation Requests, Order\CancelRequests). */
    public function cancel_request_list($data): array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\CancelRequests::pendingList($this->getDi());
    }

    /** ClientFence core patch (CF-1063): scheduled cancellations include those staff scheduled without a request. */
    public function scheduled_cancellation_list($data): array
    {
        $this->checkPermissions('order', 'view');
        $orderId = isset($data['order_id']) && $data['order_id'] !== '' ? (int) $data['order_id'] : null;

        return \ClientFence\Mod\Order\CancelRequests::scheduledList($this->getDi(), $orderId);
    }

    /** ClientFence: the waiting cancellation request of an order, or null. */
    public function cancel_request_get($data): ?array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\CancelRequests::pending($this->getDi(), (int) $this->_getOrder($data)->getId());
    }

    /** ClientFence: accepts a cancellation request: the service is cancelled now or at the end of its period. */
    #[RequiredParams(['id' => 'Request ID was not passed'])]
    public function cancel_request_accept($data): bool
    {
        $this->checkPermissions('order', 'manage');
        \ClientFence\Mod\Order\CancelRequests::accept($this->getDi(), (int) $data['id']);

        return true;
    }

    /** ClientFence: stops a cancellation request; the service is not cancelled. */
    #[RequiredParams(['id' => 'Request ID was not passed'])]
    public function cancel_request_stop($data): bool
    {
        $this->checkPermissions('order', 'manage');
        \ClientFence\Mod\Order\CancelRequests::stop($this->getDi(), (int) $data['id']);

        return true;
    }

    /** ClientFence: the orders waiting for review (Order\Holds; Orders > Waiting for review). */
    public function hold_list($data): array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\Holds::heldList($this->getDi());
    }

    /** ClientFence: the order's hold while it waits for review (`id`: the order), for the order page; null when none. */
    #[RequiredParams(['id' => 'Order ID was not passed'])]
    public function hold_get($data): ?array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\Holds::forOrder($this->getDi(), (int) $data['id']);
    }

    /** ClientFence: approves a held order and the others of its checkout: the invoice is issued and setup carries on. */
    #[RequiredParams(['id' => 'Hold ID was not passed'])]
    public function hold_approve($data): bool
    {
        $this->checkPermissions('order', 'manage');
        \ClientFence\Mod\Order\Holds::approve($this->getDi(), (int) $data['id'], $this->adminId());

        return true;
    }

    /** ClientFence: refuses a held order and the others of its checkout (cancelled with their invoice); `ban` 1 bans the client's email. */
    #[RequiredParams(['id' => 'Hold ID was not passed'])]
    public function hold_refuse($data): bool
    {
        $this->checkPermissions('order', 'manage');
        $ban = !empty($data['ban']);
        if ($ban) {
            // The banned list is an Antispam setting: checked here, before the orders are refused.
            $this->checkPermissions('antispam', 'manage_settings');
        }
        \ClientFence\Mod\Order\Holds::refuse($this->getDi(), (int) $data['id'], $this->adminId(), $ban);

        return true;
    }

    /**
     * ClientFence: what Orders > Bulk price update offers (Order\BulkPrices): products, billing
     * periods in use, statuses and currencies.
     */
    public function bulk_price_options($data): array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\BulkPrices::options($this->getDi());
    }

    /**
     * ClientFence: the orders a bulk price update matches, with their old and new prices.
     *
     * @optional array $product_ids - products (required)
     * @optional array $periods - billing periods (none: all)
     * @optional array $statuses - order statuses (required)
     * @optional string $currency - order currency (required)
     * @optional string $current_price - only orders at this price
     * @optional string $mode - price, increase or product
     * @optional string $amount - the new price (price) or the amount to add (increase)
     */
    public function bulk_price_preview($data): array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\BulkPrices::preview($this->getDi(), \ClientFence\Mod\Order\BulkPrices::filters($this->getDi(), $data));
    }

    /**
     * ClientFence: applies a previewed bulk price update; `fingerprint` is the preview's, and
     * nothing changes when the matches differ from it. `email` emails the clients.
     */
    #[RequiredParams(['fingerprint' => 'Preview the update first'])]
    public function bulk_price_apply($data): array
    {
        $this->checkPermissions('order', 'manage');

        return \ClientFence\Mod\Order\BulkPrices::apply(
            $this->getDi(),
            \ClientFence\Mod\Order\BulkPrices::filters($this->getDi(), $data),
            (string) $data['fingerprint'],
            !empty($data['email']),
            $this->adminId(),
        );
    }

    /**
     * ClientFence core patch: what Orders > Move services offers (Order\ProductMove): the custom products with services,
     * the products they can move to and the statuses.
     */
    public function move_services_options($data): array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\ProductMove::options($this->getDi());
    }

    /**
     * ClientFence: a page of the services a move would take, each with the account it links to or why it cannot move.
     * Nothing is changed.
     *
     * @optional int $from_product_id - the custom product (required)
     * @optional int $to_product_id - a hosting or custom product (required)
     * @optional array $statuses - order statuses (required)
     * @optional int $after - list the orders after this order ID
     */
    public function move_services_preview($data): array
    {
        $this->checkPermissions('order', 'view');

        return \ClientFence\Mod\Order\ProductMove::preview($this->getDi(), $data);
    }

    /**
     * ClientFence: moves the previewed services (`order_ids`), each checked again; one result per service.
     */
    #[RequiredParams(['order_ids' => 'Preview the services first'])]
    public function move_services($data): array
    {
        $this->checkPermissions('order', 'manage');

        return \ClientFence\Mod\Order\ProductMove::move($this->getDi(), $data);
    }

    /** The rule's scope, with the permission it needs. */
    private function upgradeScope(array $data, bool $write): string
    {
        $scope = (string) $data['scope'];
        if ($scope === \ClientFence\Mod\Order\Upgrades::SCOPE_ORDER) {
            $this->checkPermissions('order', $write ? 'manage' : 'view');
        } elseif ($scope === \ClientFence\Mod\Order\Upgrades::SCOPE_PRODUCT) {
            $this->checkPermissions('product', $write ? 'manage_products' : 'view');
        } else {
            throw new InformationException('Unknown scope.');
        }

        return $scope;
    }

    private function adminId(): ?int
    {
        $identity = $this->getIdentity();

        return $identity instanceof \Model_Admin ? (int) $identity->id : null;
    }
}
