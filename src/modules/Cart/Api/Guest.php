<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Cart\Api;

use ClientFence\Mod\Cart\Entity\Cart;
use ClientFence\Mod\Currency\Entity\Currency;
use ClientFence\Mod\Product\Entity\Promo;
use ClientFence\Validation\Api\RequiredParams;

/**
 * Shopping cart management.
 */
class Guest extends \ClientFence\Api\AbstractApi
{
    /**
     * Get the contents of the current shopping cart.
     *
     * @return array Contents of the shopping cart
     */
    public function get()
    {
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->toApiArray($cart);
    }

    /**
     * Number of products in the current shopping cart, without creating a cart.
     */
    public function count(): int
    {
        // ClientFence core patch: the header shows the cart count on every page.
        return $this->getService()->countSessionCartItems();
    }

    /**
     * Completely remove shopping cart contents.
     *
     * @return bool
     */
    public function reset()
    {
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->resetCart($cart);
    }

    /**
     * Set shopping cart currency.
     *
     * @return bool
     */
    #[RequiredParams(['currency' => 'Currency code was not passed'])]
    public function set_currency($data)
    {
        $currencyService = $this->getDi()['mod_service']('currency');
        /** @var \ClientFence\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
        $currencyRepository = $currencyService->getCurrencyRepository();
        $currency = $currencyRepository->findOneByCode($data['currency']);
        // ClientFence core patch: nor one the site does not offer (ClientFence\Site::visible()).
        if (!$currency instanceof Currency || !\ClientFence\Site::shows($this->getDi(), 'currency', $currency->getCode())) {
            throw new \ClientFence\InformationException('Currency not found');
        }
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->changeCartCurrency($cart, $currency);
    }

    /**
     * Retrieve information about currently selected shopping cart currency.
     *
     * @return array Currency details
     */
    public function get_currency()
    {
        $cart = $this->getService()->getSessionCart();

        $currencyService = $this->getDi()['mod_service']('currency');
        /** @var \ClientFence\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
        $currencyRepository = $currencyService->getCurrencyRepository();
        $currency = $currencyRepository->find($cart instanceof Cart ? $cart->getCurrencyId() : $cart->currency_id);
        if (!$currency instanceof Currency) {
            $currency = $currencyRepository->findDefault();
            if (!$currency instanceof Currency) {
                throw new \ClientFence\Exception('No currency available');
            }
        }

        return $currency->toApiArray();
    }

    /**
     * Apply Promo code to shopping cart.
     *
     * @return bool
     */
    #[RequiredParams(['promocode' => 'Promo code was not passed'])]
    public function apply_promo($data)
    {
        $this->getDi()['rate_limiter']->consumeOrThrow('cart_promo_apply_ip', (string) $this->getIp());

        $promo = $this->getService()->findActivePromoByCode($data['promocode']);
        if (!$promo instanceof Promo) {
            throw new \ClientFence\InformationException('The promo code has expired or does not exist');
        }

        if (!$this->getService()->isPromoAvailableForClientGroup($promo)) {
            throw new \ClientFence\InformationException('Promo code cannot be applied to your account');
        }

        if (!$this->getService()->promoCanBeApplied($promo)) {
            throw new \ClientFence\InformationException('The promo code has expired or does not exist');
        }

        // ClientFence core patch: a signed-in client who is not new is told now, not first at checkout (Cart\Service::checkoutCart()); a guest at checkout.
        $di = $this->getDi();
        if ($promo->isNewClientsOnly() && $di['auth']->isClientLoggedIn() && !$di['mod_service']('product')->isNewClient($di['loggedin_client'])) {
            throw new \ClientFence\InformationException('This promo code is for new clients only. Please remove the promo code and checkout again.');
        }

        $cart = $this->getService()->getSessionCart();

        return $this->getService()->applyPromo($cart, $promo);
    }

    /**
     * Removes promo from shopping cart and resets discounted prices if any.
     *
     * @return bool
     */
    public function remove_promo()
    {
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->removePromo($cart);
    }

    /**
     * Removes product from shopping cart.
     *
     * @return bool
     */
    #[RequiredParams(['id' => 'Cart item ID was not passed'])]
    public function remove_item($data)
    {
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->removeProduct($cart, $data['id'], true);
    }

    /**
     * Add a product to the shopping cart.
     *
     * @param array $data Product data
     *
     * @optional array $addons - selected addons, keyed by addon ID. Each entry accepts `selected` (bool),
     *                           `period` (string, for recurrent addons) and `quantity` (int, only honored
     *                           when the addon allows quantity selection - otherwise it resolves to 1).
     *
     * @return bool
     */
    #[RequiredParams(['id' => 'Product ID was not passed'])]
    public function add_item($data)
    {
        $cart = $this->getService()->getSessionCart();
        $productService = $this->di['mod_service']('product');

        $product = $productService->findOneActiveById((int) $data['id']);
        if (!$product instanceof \ClientFence\Mod\Product\Entity\Product) {
            throw new \ClientFence\InformationException('Product not found');
        }

        if ($product->isAddon()) {
            throw new \ClientFence\InformationException('Addon products cannot be added separately.');
        }

        if (is_array($data['addons'] ?? '')) {
            $productService->validateSelectedAddonsForProduct($product, $data['addons']);
        }

        // reset cart by default
        if (!isset($data['multiple']) || !$data['multiple']) {
            $this->reset();
        }

        return $this->getService()->addItem($cart, $product, $data);
    }
}
