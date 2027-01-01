<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Product\Controller;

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
                'index' => 401,
                'location' => 'products',
                'label' => __trans('Products'),
                'uri' => $this->di['url']->adminLink('products'),
                'class' => 'photo',
            ],
            // ClientFence core patch (CF-885): every page reads its list with the right named here, so the menu leaves it out without it.
            'subpages' => [
                [
                    'location' => 'products',
                    'index' => 110,
                    'label' => __trans('Products & Services'),
                    'uri' => $this->di['url']->adminLink('product'),
                    'permission' => 'view',
                    'class' => '',
                ],
                [
                    'location' => 'products',
                    'index' => 120,
                    'label' => __trans('Product Addons'),
                    'uri' => $this->di['url']->adminLink('product/addons'),
                    'permission' => 'view',
                    'class' => '',
                ],
                [
                    'location' => 'products',
                    'index' => 130,
                    'label' => __trans('Product Promotions'),
                    'uri' => $this->di['url']->adminLink('product/promos'),
                    'permission' => 'view',
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\ClientFence\App &$app): void
    {
        $app->get('/product', 'get_index', [], static::class);
        $app->get('/product/promos', 'get_promos', [], static::class);
        $app->get('/product/promo/:id', 'get_promo', ['id' => '[0-9]+'], static::class);
        $app->get('/product/manage/:id', 'get_manage', ['id' => '[0-9]+'], static::class);
        $app->get('/product/addons', 'get_addons', [], static::class);
        $app->get('/product/addon/:id', 'get_addon_manage', ['id' => '[0-9]+'], static::class);
        $app->get('/product/category/:id', 'get_cat_manage', ['id' => '[0-9]+'], static::class);
        // ClientFence core patch: configurable options (Product/Options.php): an option group and an
        // option (0: a new one; a new option takes ?group_id=).
        $app->get('/product/option-group/:id', 'get_option_group', ['id' => '[0-9]+'], static::class);
        $app->get('/product/option/:id', 'get_option', ['id' => '[0-9]+'], static::class);
    }

    public function get_index(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_product_index');
    }

    public function get_addons(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_product_addons');
    }

    public function get_addon_manage(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $addon = $api->product_addon_get(['id' => $id]);

        return $app->render('mod_product_addon_manage', ['addon' => $addon, 'product' => $addon]);
    }

    public function get_cat_manage(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $cat = $api->product_category_get(['id' => $id]);

        return $app->render('mod_product_category', ['category' => $cat]);
    }

    public function get_manage(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $product = $api->product_get(['id' => $id]);

        $addons = [];
        foreach ($product['addons'] as $addon) {
            $addons[] = $addon['id'];
        }

        return $app->render('mod_product_manage', ['product' => $product, 'assigned_addons' => $addons]);
    }

    public function get_promo(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $promo = $api->product_promo_get(['id' => $id]);

        return $app->render('mod_product_promo', ['promo' => $promo]);
    }

    /**
     * ClientFence: an option group with its options (Product/Options.php); 0 for a new one.
     */
    public function get_option_group(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $group = (int) $id > 0 ? $api->product_option_group_get(['id' => $id]) : null;
        if ($group === null) {
            $api->product_option_group_list([]);
        }

        return $app->render('mod_product_option_group', ['group' => $group, 'products' => $api->product_get_pairs([])]);
    }

    /**
     * ClientFence: a configurable option with its values and prices; 0 with ?group_id= for a new one.
     */
    public function get_option(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $option = null;
        $groupId = (int) $this->di['request']->query->get('group_id', 0);
        if ((int) $id > 0) {
            $groupId = (int) $this->di['em']->getConnection()->fetchOne('SELECT group_id FROM product_option WHERE id = ?', [(int) $id]);
        }
        $group = $api->product_option_group_get(['id' => $groupId]);
        if ((int) $id > 0) {
            foreach ($group['options'] as $candidate) {
                if ($candidate['id'] === (int) $id) {
                    $option = $candidate;
                }
            }
            if ($option === null) {
                throw new \ClientFence\InformationException('Option not found', [], 404);
            }
        }

        return $app->render('mod_product_option', ['group' => $group, 'option' => $option]);
    }

    public function get_promos(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_product_promos');
    }
}
