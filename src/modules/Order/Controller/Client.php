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

class Client implements \ClientFence\InjectionAwareInterface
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

    public function register(\ClientFence\App &$app): void
    {
        $app->get('/order', 'get_products', [], static::class);
        $app->get('/order/service', 'get_orders', [], static::class);
        $app->get('/order/:id', 'get_configure_product', ['id' => '[0-9]+'], static::class);
        // ClientFence core patch: direct store links for product categories.
        $app->get('/order/category/:slug', 'get_category', ['slug' => '[a-z0-9-]+'], static::class);
        $app->get('/order/:slug', 'get_configure_product_by_slug', ['slug' => '[a-z0-9-]+'], static::class);
        $app->get('/order/service/manage/:id', 'get_order', ['id' => '[0-9]+'], static::class);
    }

    public function get_products(\ClientFence\App $app): string
    {
        $this->applyLinkCurrency();

        return $app->render('mod_order_index');
    }

    public function get_category(\ClientFence\App $app, string $slug): string
    {
        $this->di['api_guest']->product_category_get(['slug' => $slug]);
        $this->applyLinkCurrency();

        return $app->render('mod_order_index', ['category_slug' => $slug]);
    }

    public function get_configure_product_by_slug(\ClientFence\App $app, $slug): string
    {
        return $this->configureProduct($app, ['slug' => $slug]);
    }

    public function get_configure_product(\ClientFence\App $app, $id): string
    {
        return $this->configureProduct($app, ['id' => $id]);
    }

    // ClientFence core patch: a product at the client's limit opens the store with the reason.
    private function configureProduct(\ClientFence\App $app, array $lookup): string
    {
        $api = $this->di['api_guest'];
        try {
            $product = $api->product_get($lookup);
            if ($this->applyLinkCurrency()) {
                $product = $api->product_get($lookup);
            }
        } catch (\ClientFence\InformationException $e) {
            if ($e->getCode() !== 409) {
                throw $e;
            }

            return $app->render('mod_order_index', ['limit_message' => $e->getMessage()]);
        }

        $tpl = 'mod_service' . $product['type'] . '_order';
        if ($api->system_template_exists(['file' => $tpl . '.html.twig'])) {
            return $app->render($tpl, ['product' => $product]);
        }

        return $app->render('mod_order_product', ['product' => $product]);
    }

    // ClientFence core patch: avoid redundant cart writes from order links and give account currency precedence.
    private function applyLinkCurrency(): bool
    {
        $currency = $this->di['request']->query->all()['currency'] ?? null;
        if (!is_string($currency)) {
            return false;
        }

        $session = $this->di['session'];
        $clientId = (int) $session->get('client_id');
        $currencies = $this->di['mod_service']('currency')->getCurrencyRepository();
        if ($clientId > 0 && $currencies->getClientCurrencyCode($clientId) !== null) {
            return false;
        }
        $cart = $this->di['mod_service']('cart')->getCartRepository()->findBySessionId($session->getId());
        $currencyId = $currencies->findOneByCode($currency)?->getId();
        if ($currencyId !== null && $cart?->getCurrencyId() === $currencyId) {
            return false;
        }

        try {
            return $this->di['api_guest']->cart_set_currency(['currency' => $currency]);
        } catch (\ClientFence\InformationException) {
            return false;
        }
    }

    public function get_orders(\ClientFence\App $app): string
    {
        $this->di['is_client_logged'];

        return $app->render('mod_order_list');
    }

    public function get_order(\ClientFence\App $app, $id): string
    {
        $api = $this->di['api_client'];
        $data = [
            'id' => $id,
        ];
        $order = $api->order_get($data);

        return $app->render('mod_order_manage', ['order' => $order]);
    }
}
