<?php

declare(strict_types=1);

namespace ClientFence\Mod\Order;

use ClientFence\InformationException;
use ClientFence\Mod\Product\Entity\Product;

/**
 * ClientFence: an add-on ordered for a service the client already has. A recurring add-on follows the service's cycle
 * and due date when it has a cycle. Otherwise the add-on starts a full period in its own cycle on activation.
 */
final class AddonOrders
{
    /**
     * The add-ons on sale for an active service, by product id. A service with a cycle needs a future due date and
     * takes recurring add-ons enabled for its cycle. Without a cycle, any enabled add-on cycle qualifies.
     *
     * @return array<int, Product>
     */
    public static function products(\Pimple\Container $di, \Model_ClientOrder $order): array
    {
        $products = $di['mod_service']('product');
        $period = (string) $order->period;
        if ($order->status !== Entity\Order::STATUS_ACTIVE || ($period !== '' && ((string) $order->expires_at === ''
            || Proration::daysLeft((string) $order->expires_at, date('Y-m-d H:i:s')) < 1))) {
            return [];
        }
        try {
            $parent = $products->findProductById((int) $order->product_id);
        } catch (\ClientFence\Exception) {
            return [];
        }
        if ($parent->isAddon()) {
            return [];
        }
        $offered = [];
        foreach ($products->getProductAddons($parent) as $addon) {
            // ClientFence core patch (CF-1040): an add-on without a category has only its own site restriction.
            if (\ClientFence\ServiceTypes::isSwitchedOff($di, $addon->getType()) || !\ClientFence\Site::shows($di, 'product', $addon->getId())
                || ($addon->getProductCategoryId() !== null && !\ClientFence\Site::shows($di, 'product_category', $addon->getProductCategoryId()))) {
                continue;
            }
            if (!$products->isRecurrentProductPricing($addon) || ($period !== '' ? $products->isProductPeriodEnabled($addon, $period)
                : in_array(true, array_column($products->getProductPricingArray($addon)['recurrent'], 'enabled'), true))) {
                $offered[(int) $addon->getId()] = $addon;
            }
        }

        return $offered;
    }

    /**
     * Prices in the service's currency. With a service cycle, a recurring add-on is priced to the service's due date.
     * A service without a cycle gets the full price for each enabled add-on cycle.
     *
     * @return list<array{id: int, title: string, description: string, period: ?string, price: float, setup: float, now: float, due: ?string, servers: int}>
     */
    public static function offers(\Pimple\Container $di, \Model_ClientOrder $order): array
    {
        $products = $di['mod_service']('product');
        $priced = $products instanceof \ClientFence\Mod\Product\Service ? $products->inCurrency((string) $order->currency) : $products;
        $period = (string) $order->period;
        $factor = null;
        // Prices come in default-currency terms (fixed prices too): the service's currency is shown.
        $rate = $di['mod_service']('Currency')->getCurrencyRepository()->getRateByCode((string) $order->currency) ?? 1.0;
        $list = [];
        foreach (self::products($di, $order) as $id => $addon) {
            $view = $priced->toAddonArray($addon, false);
            $pricing = $view['pricing'] ?? [];
            $recurring = ($pricing['type'] ?? '') === 'recurrent';
            $aligned = $recurring && $period !== '';
            $rows = match (true) {
                $aligned => [$period => $pricing['recurrent'][$period] ?? []],
                $recurring => array_filter($pricing['recurrent'], static fn (array $row): bool => (bool) $row['enabled']),
                default => [$pricing['once'] ?? []],
            };
            foreach ($rows as $cycle => $row) {
                $price = ($pricing['type'] ?? '') === 'free' ? 0.0 : (float) ($row['price'] ?? 0) * $rate;
                $list[] = [
                    'id' => $id,
                    'title' => (string) ($view['title'] ?? ''),
                    'description' => (string) ($view['description'] ?? ''),
                    'period' => $recurring ? (string) $cycle : null,
                    'price' => round($price, 2),
                    'setup' => ($pricing['type'] ?? '') === 'free' ? 0.0 : round((float) ($row['setup'] ?? 0) * $rate, 2),
                    'now' => round($aligned ? $price * ($factor ??= self::factor($di, $order)) : $price, 2),
                    'due' => $aligned ? substr((string) $order->expires_at, 0, 10) : null,
                    // CF-567: the IP addresses it adds to this licence or API key, which the order asks for (none for any other service).
                    'servers' => in_array((string) $order->service_type, [\ClientFence\Mod\Product\Service::LICENSE, \ClientFence\Mod\Product\Service::APIKEY], true) ? max(0, (int) ($view['config'][\ClientFence\IpSeats::ADDON_SEATS] ?? 0)) : 0,
                ];
            }
        }

        return $list;
    }

    public static function offered(\Pimple\Container $di, \Model_ClientOrder $order, int $productId): Product
    {
        return self::products($di, $order)[$productId] ?? throw new InformationException('This add-on cannot be ordered for this service.');
    }

    public static function cycle(\Pimple\Container $di, \Model_ClientOrder $order, Product $addon, ?string $period): ?string
    {
        $products = $di['mod_service']('product');
        if (!$products->isRecurrentProductPricing($addon)) {
            return null;
        }
        $serviceCycle = (string) $order->period;
        if ($serviceCycle !== '') {
            return $serviceCycle;
        }
        if ($period === null || !$products->isProductPeriodEnabled($addon, $period)) {
            throw new InformationException('This add-on cannot be ordered for this service.');
        }

        return $period;
    }

    /** The part of a period the first invoice charges: the days left to the service's due date over its period's days (more than one when the service was renewed ahead). */
    public static function factor(\Pimple\Container $di, \Model_ClientOrder $order): float
    {
        $expires = (string) $order->expires_at;
        $total = Proration::daysTotal((string) $order->period, $expires, Upgrades::anchorFor($di, $order), Service::keepsRenewalDay($di));

        return Proration::daysLeft($expires, date('Y-m-d H:i:s')) / $total;
    }
}
