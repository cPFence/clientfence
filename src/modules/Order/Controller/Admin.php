<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Order\Controller;

class Admin implements \ClientFence\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function fetchNavigation(): array
    {
        return [
            'group' => [
                'index' => 300,
                'location' => 'order',
                'label' => __trans('Orders'),
                'uri' => $this->di['url']->adminLink('order'),
                'class' => 'package',
            ],
            // ClientFence core patch (CF-885): every page reads its list with the right named here, so the menu leaves it out without it.
            'subpages' => [
                [
                    'location' => 'order',
                    'index' => 100,
                    'label' => __trans('Overview'),
                    'uri' => $this->di['url']->adminLink('order'),
                    'permission' => 'view',
                    'class' => '',
                ],
                // ClientFence core patch: failed order actions (ActionFailures).
                [
                    'location' => 'order',
                    'index' => 200,
                    'label' => __trans('Failed actions'),
                    'uri' => $this->di['url']->adminLink('order/failed-actions'),
                    'permission' => 'view',
                    'class' => '',
                ],
                // ClientFence core patch: bulk price update, as WHMCS (BulkPrices).
                [
                    'location' => 'order',
                    'index' => 300,
                    'label' => __trans('Bulk price update'),
                    'uri' => $this->di['url']->adminLink('order/bulk-prices'),
                    'permission' => 'view',
                    'class' => '',
                ],
                // ClientFence core patch: move services to another product, linking existing hosting accounts (ProductMove).
                [
                    'location' => 'order',
                    'index' => 400,
                    'label' => __trans('Move services'),
                    'uri' => $this->di['url']->adminLink('order/move-services'),
                    'permission' => 'view',
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\ClientFence\App &$app): void
    {
        $app->get('/order', 'get_index', [], static::class);
        $app->get('/order/', 'get_index', [], static::class);
        $app->get('/order/index', 'get_index', [], static::class);
        $app->get('/order/manage/:id', 'get_order', ['id' => '[0-9]+'], static::class);
        $app->get('/order/failed-actions', 'get_failed_actions', [], static::class);
        // ClientFence: bulk price update, with its preview (BulkPrices.php).
        $app->get('/order/bulk-prices', 'get_bulk_prices', [], static::class);
        $app->get('/order/move-services', 'get_move_services', [], static::class);
        // ClientFence: a server's account list is too long for a URL, so the preview form posts (it changes nothing).
        $app->post('/order/move-services', 'get_move_services', [], static::class);
        // ClientFence core patch: Add New Order is one page for a client's products and domains (WHMCS).
        $app->get('/order/new', 'get_new', [], static::class);
    }

    /**
     * The bulk price update form; with `preview` in the query, also the orders it matches (or
     * why the filters are refused).
     */
    public function get_bulk_prices(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];
        $query = $this->di['request']->query->all();
        $set = ['filters' => $query, 'preview' => null, 'error' => null];
        if (!empty($query['preview'])) {
            try {
                $set['preview'] = $this->di['api_admin']->order_bulk_price_preview($query);
            } catch (\ClientFence\InformationException $e) {
                $set['error'] = $e->getMessage();
            }
        }

        return $app->render('mod_order_bulk_prices', $set);
    }

    /**
     * ClientFence: Orders > Move services; with `preview` in the query, also a page of the services the move takes (or
     * why the choice is refused).
     */
    public function get_move_services(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];
        $request = $this->di['request'];
        $query = $request->isMethod('POST') ? $request->request->all() : $request->query->all();
        $set = ['filters' => $query, 'preview' => null, 'error' => null];
        if (!empty($query['preview'])) {
            try {
                $set['preview'] = $this->di['api_admin']->order_move_services_preview($query);
            } catch (\ClientFence\InformationException $e) {
                $set['error'] = $e->getMessage();
            }
        }

        return $app->render('mod_order_move_services', $set);
    }

    public function get_index(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_order_index');
    }

    public function get_failed_actions(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_order_failed_actions');
    }

    public function get_new(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];
        // ClientFence core patch: Add New Order refuses staff who may not create orders or read the products (403, not a page error).
        $staff = $this->di['mod_service']('staff');
        $staff->checkPermissionsAndThrowException('order', 'manage');
        $staff->checkPermissionsAndThrowException('product', 'view');
        $clientId = (int) $app->getRequest()->query->get('client_id');

        // ClientFence core patch: the start date defaults to the server's today, the day the order check uses (not the staff browser's).
        return $app->render('mod_order_new', ['client' => $clientId > 0 ? $this->di['api_admin']->client_get(['id' => $clientId]) : null, 'today' => date('Y-m-d')]);
    }

    public function get_order(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $data = [
            'id' => $id,
        ];
        $order = $api->order_get($data);
        $set = ['order' => $order];

        if (isset($order['plugin']) && !empty($order['plugin'])) {
            $set['plugin'] = 'plugin_' . $order['plugin'] . '_manage.html.twig';
        }

        return $app->render('mod_order_manage', $set);
    }
}
