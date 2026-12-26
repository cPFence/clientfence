<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicedomain\Controller;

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
            'subpages' => [
                [
                    'location' => 'system',
                    'index' => 150,
                    'label' => __trans('Domain Registration'),
                    'uri' => $this->di['url']->adminLink('servicedomain'),
                    // ClientFence core patch (CF-860): the entry shows only to staff who may open the page (its lists need both).
                    'permission' => ['manage_tlds', 'manage_registrars'],
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\ClientFence\App &$app): void
    {
        $app->get('/servicedomain', 'get_index', null, static::class);
        $app->get('/servicedomain/id/:id', 'get_tld_id', ['id' => '[0-9]+'], static::class);
        $app->get('/servicedomain/registrar/:id', 'get_registrar', ['id' => '[0-9]+'], static::class);
        // ClientFence core patch: a registrar's TLDs and prices page (PriceSync.php).
        $app->get('/servicedomain/registrar/:id/prices', 'get_registrar_prices', ['id' => '[0-9]+'], static::class);
    }

    public function get_index(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_servicedomain_index');
    }

    public function get_tld_id(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $m = $api->servicedomain_tld_get_id(['id' => $id]);

        return $app->render('mod_servicedomain_tld', ['tld' => $m]);
    }

    public function get_registrar(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $registrar = $api->servicedomain_registrar_get(['id' => $id]);

        return $app->render('mod_servicedomain_registrar', ['registrar' => $registrar]);
    }

    public function get_registrar_prices(\ClientFence\App $app, $id): string
    {
        $prices = $this->di['api_admin']->servicedomain_price_sync_get(['id' => $id]);

        return $app->render('mod_servicedomain_prices', ['prices' => $prices]);
    }
}
