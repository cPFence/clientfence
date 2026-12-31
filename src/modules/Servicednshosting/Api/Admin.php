<?php

declare(strict_types=1);

/*
 * Copyright (c) 2023-2026 Taras Kondratyuk
 * Copyright (c) 2025-2026 Namingo contributors
 * Copyright (c) 2026 Terbora Ltd.
 *
 * Licensed under the Apache License, Version 2.0.
 * See the LICENSE file for the full license text.
 *
 * SPDX-License-Identifier: Apache-2.0
 */

namespace ClientFence\Mod\Servicednshosting\Api;

use ClientFence\Api\AbstractApi;
use ClientFence\InformationException;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Service as ProductService;
use ClientFence\Validation\Api\RequiredParams;

final class Admin extends AbstractApi
{
    public function providers(): array
    {
        return $this->getService()->getProviderNames();
    }

    #[RequiredParams(['id' => 'Product ID is required.'])]
    public function test_connection(array $data): array
    {
        $this->checkPermissions('product', 'manage_products');
        $product = $this->dnsProduct((int) $data['id']);
        $start = hrtime(true);
        $this->getService()->testConnection($product);

        return ['ok' => true, 'seconds' => round((hrtime(true) - $start) / 1e9, 1)];
    }

    /** Whether a module lists existing zones; it shows no data, so every staff member may ask. */
    public function can_link(): bool
    {
        return $this->getService()->zoneSource() !== null;
    }

    public function proxy_providers(): array
    {
        return array_keys($this->getService()->proxyProviders());
    }

    #[RequiredParams(['product_id' => 'Product ID is required.'])]
    public function zones(array $data): array
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->getZones($this->dnsProduct((int) $data['product_id']));
    }

    #[RequiredParams(['product_id' => 'Product ID is required.'])]
    public function accounts(array $data): array
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->getAccounts($this->dnsProduct((int) $data['product_id']));
    }

    #[RequiredParams(['order_id' => 'Order ID is required.'])]
    public function zone(array $data): array
    {
        $this->checkPermissions('order', 'view');
        $this->checkPermissions('servicednshosting', 'view');

        return $this->getService()->getZone($data, null);
    }

    private function dnsProduct(int $id): Product
    {
        $product = $this->getDi()['mod_service']('product')->findProductById($id);
        if ($product->getType() !== ProductService::DNS) {
            throw new InformationException('Choose a DNS hosting product.');
        }

        return $product;
    }
}
