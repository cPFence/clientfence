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
 * Products management api.
 */

namespace ClientFence\Mod\Product\Api;

use ClientFence\Mod\Product\Entity\Product;

class Guest extends \ClientFence\Api\AbstractApi
{
    /**
     * Get paginated list of products.
     *
     * @return array
     * ClientFence core patch: visibility(product_category) limits store products and groups.
     */
    public function get_list($data)
    {
        $data['status'] = 'enabled';
        // ClientFence core patch: switching off a module leaves its products' status as saved.
        $data['exclude_types'] = \ClientFence\ServiceTypes::switchedOff($this->getDi());
        $data['show_hidden'] = false;
        // ClientFence core patch: only the products this site offers (ClientFence\Site::visible()).
        $data['visible_ids'] = \ClientFence\Site::visible($this->getDi(), 'product');
        $data['visible_category_ids'] = \ClientFence\Site::visible($this->getDi(), 'product_category');

        return $this->pricedService()->getPaginatedProducts($data);
    }

    /**
     * Get products pairs. Product id -> title values.
     *
     * @return array
     */
    public function get_pairs($data)
    {
        $data['products_only'] = true;
        $data['active_only'] = true;
        // ClientFence core patch: only what the store shows, as get_list (enabled, not hidden).
        $data['status'] = 'enabled';
        // ClientFence core patch: the store pairs follow the store list's service module availability.
        $data['exclude_types'] = \ClientFence\ServiceTypes::switchedOff($this->getDi());
        $data['show_hidden'] = false;
        // ClientFence core patch: the store pairs follow the site's products as the store list does.
        $data['visible_ids'] = \ClientFence\Site::visible($this->getDi(), 'product');
        $data['visible_category_ids'] = \ClientFence\Site::visible($this->getDi(), 'product_category');
        $service = $this->getService();

        // ClientFence core patch: store pairs follow the same client limits as the order form.
        return array_diff_key($service->getPairs($data), array_flip($service->productsAtLimit()));
    }

    /**
     * Get product by ID.
     *
     * @return array
     *
     * @throws \ClientFence\Exception
     */
    public function get($data)
    {
        if (!isset($data['id']) && !isset($data['slug'])) {
            throw new \ClientFence\Exception('Product ID or slug is missing');
        }

        $id = $data['id'] ?? null;
        $slug = $data['slug'] ?? null;

        $service = $this->pricedService();
        if ($id) {
            $model = $service->findOneActiveById((int) $id);
        } else {
            $model = $service->findOneActiveBySlug($slug);
        }

        if (!$model instanceof Product) {
            // ClientFence core patch: 404, so a missing product page is "not found" rather than a server error.
            throw new \ClientFence\InformationException('Product not found', null, 404);
        }

        if ($model->getClientLimit() && in_array($model->getId(), $service->productsAtLimit(includeCart: false), true)) {
            throw new \ClientFence\InformationException(__trans('You have reached the limit for this product.'), null, 409);
        }

        return $service->toApiArray($model);
    }

    /**
     * Get paginated list of product categories.
     *
     * @return array
     */
    public function category_get_list($data)
    {
        $data['status'] = 'enabled';
        // ClientFence core patch: only the categories with a product this site offers (ClientFence\Site::visible()).
        $data['visible_ids'] = \ClientFence\Site::visible($this->getDi(), 'product');
        $data['visible_category_ids'] = \ClientFence\Site::visible($this->getDi(), 'product_category');

        return $this->pricedService()->getPaginatedProductCategories($data, excludeHidden: true);
    }

    /**
     * ClientFence core patch: a category's direct link remains available when hidden.
     *
     * @required string $slug - category link name
     */
    public function category_get($data): array
    {
        $service = $this->pricedService();
        $slug = $data['slug'] ?? null;
        $category = is_string($slug) ? $service->findProductCategoryBySlug($slug) : null;
        if ($category === null || !\ClientFence\Site::shows($this->getDi(), 'product_category', $category->getId())) {
            throw new \ClientFence\InformationException(__trans('Category not found'), null, 404);
        }

        return $service->toProductCategoryApiArray($category);
    }

    /**
     * Get pairs of product categories.
     *
     * @return array
     */
    public function category_get_pairs($data)
    {
        $pairs = $this->getService()->getProductCategoryPairs($data, excludeHidden: true);
        $visible = \ClientFence\Site::visible($this->getDi(), 'product_category');

        return $visible === null ? $pairs : array_intersect_key($pairs, array_flip($visible));
    }

    /**
     * ClientFence core patch: fixed currency prices (Product/CurrencyPrices.php). The product service
     * with prices in the visitor's currency (the cart's): the store multiplies them by its rate.
     */
    private function pricedService(): \ClientFence\Mod\Product\Service
    {
        return $this->getService()->inCurrency($this->visitorCurrency());
    }

    /** ClientFence: the visitor's currency (the cart's), null for the default one. */
    private function visitorCurrency(): ?string
    {
        try {
            $cart = $this->getDi()['mod_service']('cart');
        } catch (\Throwable) {
            $cart = null;
        }

        // ClientFence core patch: a failed site currency choice must reach the catalogue caller.
        return $cart instanceof \ClientFence\Mod\Cart\Service ? $cart->sessionCurrencyCode() : null;
    }

    /**
     * ClientFence core patch: configurable options (Product/Options.php). The options an active product
     * offers on the order form, with their values and prices in the default currency (keys per
     * Options::PRICE_KEYS; a site's own prices as their equivalents). `product_id`.
     */
    public function options($data): array
    {
        $model = $this->getService()->findOneActiveById((int) ($data['product_id'] ?? 0));
        if (!$model instanceof Product) {
            throw new \ClientFence\InformationException('Product not found');
        }

        // ClientFence core patch: the site's own option prices, in the visitor's currency as the cart bills them.
        return \ClientFence\Mod\Product\Options::forProduct($this->getDi(), (int) $model->getId(), currency: $this->visitorCurrency());
    }
}
