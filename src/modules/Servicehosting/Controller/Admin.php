<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicehosting\Controller;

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
                    'index' => 140,
                    'label' => __trans('Hosting Plans and Servers'),
                    'uri' => $this->di['url']->adminLink('servicehosting'),
                    // ClientFence core patch (CF-860): the entry shows only to staff who may open the page (its lists need it).
                    'permission' => 'view_servers',
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\ClientFence\App &$app): void
    {
        $app->get('/servicehosting', 'get_index', null, static::class);
        $app->get('/servicehosting/plan/:id', 'get_plan', ['id' => '[0-9]+'], static::class);
        $app->get('/servicehosting/server/:id', 'get_server', ['id' => '[0-9]+'], static::class);
    }

    public function get_index(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_servicehosting_index');
    }

    public function get_plan(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $hp = $api->servicehosting_hp_get(['id' => $id]);

        return $app->render('mod_servicehosting_hp', ['hp' => $hp]);
    }

    public function get_server(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $server = $api->servicehosting_server_get(['id' => $id]);

        return $app->render('mod_servicehosting_server', ['server' => $server]);
    }
}
