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

namespace ClientFence\Mod\Servicednshosting;

use ClientFence\InformationException;
use ClientFence\InjectionAwareInterface;
use ClientFence\Mod\Order\Entity\Order;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Servicednshosting\Entity\ServiceDns;
use ClientFence\Mod\Servicednshosting\Provider\ClouDNS;
use ClientFence\Mod\Servicednshosting\Provider\Cloudflare;
use ClientFence\Mod\Servicednshosting\Provider\Desec;
use ClientFence\Mod\Servicednshosting\Provider\DigitalOcean;
use ClientFence\Mod\Servicednshosting\Provider\DnsHostingProviderInterface;
use ClientFence\Mod\Servicednshosting\Provider\Hetzner;
use ClientFence\Mod\Servicednshosting\Provider\PowerDNS;
use ClientFence\Mod\Servicednshosting\Provider\Provider;
use ClientFence\Mod\Servicednshosting\Provider\ProxyProviderInterface;
use ClientFence\Mod\Servicednshosting\Provider\ZoneSourceInterface;
use ClientFence\RequestCache;
use ClientFence\SecretConfig;
use ClientFence\Site;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Pimple\Container;

class Service implements InjectionAwareInterface
{
    private const SECRET_FIELDS = ['token', 'auth_id', 'password'];

    private ?Container $di = null;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return ['view' => [
            'type' => 'bool',
            'display_name' => __trans('View DNS records'),
            'description' => __trans('Allows staff to view DNS zones and records.'),
        ]];
    }

    private function providers(): array
    {
        return RequestCache::remember($this->di, 'servicednshosting.providers', function (): array {
            $providers = [
                'cloudflare' => ['name' => __trans('Cloudflare'), 'class' => Cloudflare::class],
                'powerdns' => ['name' => __trans('PowerDNS'), 'class' => PowerDNS::class],
                'hetzner' => ['name' => __trans('Hetzner DNS'), 'class' => Hetzner::class],
                'cloudns' => ['name' => __trans('ClouDNS'), 'class' => ClouDNS::class],
                'digitalocean' => ['name' => __trans('DigitalOcean'), 'class' => DigitalOcean::class],
                'desec' => ['name' => __trans('deSEC'), 'class' => Desec::class],
            ];
            foreach ($this->moduleServices('dnsHostingProviders') as $service) {
                foreach ($service->dnsHostingProviders() as $key => $entry) {
                    if (isset($providers[$key]) || !preg_match('/^[a-z0-9_]{1,32}$/D', (string) $key)
                        || !is_string($entry['name'] ?? null) || !is_string($entry['class'] ?? null)
                        || !is_subclass_of($entry['class'], DnsHostingProviderInterface::class)) {
                        continue;
                    }
                    $providers[$key] = $entry;
                }
            }

            return $providers;
        });
    }

    private function moduleServices(string $method): \Generator
    {
        foreach ($this->di['mod_service']('extension')->getCoreAndActiveModules() as $name) {
            $module = $this->di['mod']($name);
            if (!$module->hasService() || $module->cannotRun() !== null) {
                continue;
            }
            $service = $module->getService();
            if (method_exists($service, $method) && (new \ReflectionMethod($service, $method))->isPublic()) {
                yield $service;
            }
        }
    }

    public function zoneSource(): ?ZoneSourceInterface
    {
        foreach ($this->moduleServices('dnsZoneSource') as $service) {
            if (($source = $service->dnsZoneSource()) !== null) {
                return $source;
            }
        }

        return null;
    }

    private function requireZoneSource(): ZoneSourceInterface
    {
        return $this->zoneSource() ?? throw new InformationException('Existing DNS zones and other accounts cannot be used here.');
    }

    public function getProviderNames(): array
    {
        return array_map(static fn (array $provider): string => $provider['name'], $this->providers());
    }

    public function proxyProviders(): array
    {
        $classes = [];
        foreach ($this->moduleServices('dnsProxyProvider') as $service) {
            foreach (array_keys($this->providers()) as $key) {
                $class = $service->dnsProxyProvider((string) $key);
                if (is_subclass_of($class, ProxyProviderInterface::class)) {
                    $classes[$key] ??= $class;
                }
            }
        }

        return $classes;
    }

    public function prepareProductConfig(mixed $data, array $saved): array
    {
        $data = is_array($data) ? $data : [];
        $field = static fn (string $key): string => is_string($data[$key] ?? null) ? trim($data[$key]) : '';
        $provider = $field('provider');
        if (!isset($this->providers()[$provider])) {
            throw new InformationException('Choose a DNS provider.');
        }
        $previous = ($saved['provider'] ?? null) === $provider ? $saved : [];
        $config = ['provider' => $provider];
        foreach ($provider === 'cloudns' ? ['auth_id', 'password'] : ['token'] as $key) {
            $config[$key] = $field($key) !== '' ? $field($key) : ($previous[$key] ?? '');
            if ($config[$key] === '') {
                throw new InformationException('Enter the DNS provider credentials.', null, 0, true);
            }
        }

        if ($provider === 'cloudflare') {
            $config['account_id'] = $field('account_id');
            if (!preg_match('/^[a-f0-9]{32}$/iD', $config['account_id'])) {
                throw new InformationException('Enter a valid Cloudflare account ID.', null, 0, true);
            }
            if ($field('token') !== '' && str_contains($field('token'), ':')) {
                [$email, $key] = explode(':', $field('token'), 2);
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $key === '') {
                    throw new InformationException('Enter a Cloudflare API token or an email address and global API key separated by a colon.', null, 0, true);
                }
            }
        }

        $nameservers = preg_split('/\s+/', strtolower($field('nameservers')), -1, PREG_SPLIT_NO_EMPTY);
        $config['nameservers'] = array_values(array_unique(array_map($this->normalizeDomain(...), $nameservers)));
        if ($provider === 'powerdns') {
            $url = rtrim($field('api_url'), '/');
            $parts = parse_url($url);
            if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
                throw new InformationException('Enter a full HTTP or HTTPS address for the PowerDNS API.', null, 0, true);
            }
            if ($config['nameservers'] === []) {
                throw new InformationException('Enter the authoritative nameservers for PowerDNS.');
            }
            $config['api_url'] = $url;
            $config['soa_email'] = $field('soa_email');
            if ($config['soa_email'] !== '' && !filter_var($config['soa_email'], FILTER_VALIDATE_EMAIL)) {
                throw new InformationException('Enter a valid SOA email address.', null, 0, true);
            }
        }
        if ($provider === 'cloudns' && $field('auth_id') !== '' && !ctype_digit($field('auth_id'))) {
            throw new InformationException('Enter a numeric ClouDNS authentication ID.', null, 0, true);
        }

        $onCancel = $field('on_cancel');
        if (in_array($onCancel, ['created', 'keep', 'all'], true) && $this->zoneSource() !== null) {
            $config['on_cancel'] = $onCancel;
        } elseif (isset($saved['on_cancel'])) {
            $config['on_cancel'] = $saved['on_cancel'];
        }
        if (in_array($data['proxy'] ?? null, ['0', '1', 0, 1, false, true], true) && isset($this->proxyProviders()[$provider])) {
            $config['proxy'] = (bool) $data['proxy'];
        } elseif (isset($previous['proxy'])) {
            $config['proxy'] = $previous['proxy'];
        }

        return SecretConfig::encryptSecretFields($config, self::SECRET_FIELDS, $this->di['crypt']);
    }

    public function clientSettableConfigKeys(): array
    {
        return ['domain_name', 'period', 'quantity'];
    }

    public function attachOrderConfig(Product $product, array $data): array
    {
        $this->productConfig($product);

        return ['domain_name' => $this->normalizeDomain($data['domain_name'] ?? null)]
            + array_intersect_key($data, array_flip(['period', 'quantity', 'options', '_start_date', 'import', '_import_fields', 'account_id']));
    }

    private function productConfig(Product $product): array
    {
        $config = json_decode($product->getConfig() ?? '', true)['dns'] ?? [];
        if (!isset($this->providers()[$config['provider'] ?? ''])) {
            throw new InformationException('This DNS hosting product is not configured.');
        }

        return $config;
    }

    public function validateOrderData(array &$data, Product $product): void
    {
        $account = $data['account_id'] ?? '';
        if ($account !== '') {
            $accounts = $this->getAccounts($product);
            if ((!is_string($account) && !is_int($account)) || !array_key_exists($account, $accounts)) {
                throw new InformationException('Choose an account from the list.');
            }
        } elseif (!empty($data['import'])) {
            $this->requireZoneSource();
        }

        // One order is one zone (the cart, staff Add New Order and checkout read the quantity from here).
        $data['quantity'] = 1;
        $this->assertDomainFree($data['domain_name']);
    }

    public function getCartProductTitle(Product $product, array $data): string
    {
        return isset($data['domain_name']) ? $this->generateOrderTitle($data) : $product->getTitle();
    }

    public function generateOrderTitle(array $data): string
    {
        return __trans('DNS hosting for :domain', [':domain' => $data['domain_name']]);
    }

    public function getNameservers(Product $product): array
    {
        return json_decode($product->getConfig() ?? '', true)['dns']['nameservers'] ?? [];
    }

    public function testConnection(Product $product): void
    {
        $provider = $this->makeProvider($this->productConfig($product));
        if (!is_callable([$provider, 'testConnection'])) {
            throw new InformationException('This DNS provider has no connection test.');
        }
        $provider->testConnection();
    }

    public function getZones(Product $product): array
    {
        $source = $this->requireZoneSource();
        $config = SecretConfig::decryptMarkedValues($this->productConfig($product), $this->di['crypt']);
        $zones = $source->zones($config['provider'], $config);
        $scope = Site::staffSql($this->di, 'order', 'o');
        $orders = $this->di['dbal']->fetchAllKeyValue(
            'SELECT z.domain_name, o.id FROM service_dnshosting z JOIN client_order o ON o.id = z.order_id WHERE (o.status <> ? OR z.zone_id IS NOT NULL) AND z.domain_name IN (?)'
            . ($scope === null ? '' : ' AND ' . $scope) . ' ORDER BY z.zone_id IS NOT NULL, o.id',
            [Order::STATUS_CANCELED, array_column($zones, 'name')],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
        usort($zones, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return array_map(static fn (array $zone): array => [
            'id' => $zone['id'],
            'name' => $zone['name'],
            'nameservers' => $zone['nameservers'],
            'account' => $zone['account'],
            'order_id' => isset($orders[$zone['name']]) ? (int) $orders[$zone['name']] : null,
        ], $zones);
    }

    public function getAccounts(Product $product): array
    {
        $source = $this->requireZoneSource();
        $config = SecretConfig::decryptMarkedValues($this->productConfig($product), $this->di['crypt']);

        return $source->accounts($config['provider'], $config);
    }

    public function action_create(\Model_ClientOrder $order): ServiceDns
    {
        $id = (int) $order->id;
        $repository = $this->di['em']->getRepository(ServiceDns::class);
        $existing = $repository->findOneBy(['orderId' => $id]);
        if ($existing !== null) {
            return $existing;
        }
        $product = $this->di['mod_service']('product')->findProductById((int) $order->product_id);
        $data = $this->attachOrderConfig($product, json_decode($order->config ?? '', true) ?? []);
        $config = json_decode($product->getConfig(), true, flags: JSON_THROW_ON_ERROR)['dns'];
        if (!empty($data['import'])) {
            $config['linked'] = $data['_import_fields']['zone'] ?? '';
        }
        if (($data['account_id'] ?? '') !== '') {
            $config['order_account_id'] = (string) $data['account_id'];
        }

        $this->di['dbal']->insert('service_dnshosting', [
            'order_id' => $id,
            'domain_name' => $data['domain_name'],
            'config' => json_encode($config, JSON_THROW_ON_ERROR),
            'nameservers' => '[]',
        ]);

        return $repository->findOneBy(['orderId' => $id]);
    }

    public function action_activate(\Model_ClientOrder $order): bool
    {
        $this->withZone((int) $order->id, function (?ServiceDns $zone) use ($order): void {
            if ($zone === null) {
                throw new InformationException('DNS zone not found.');
            }
            if ($zone->zoneId === null) {
                // Checked again here: another order may have taken the zone since this one was placed or cancelled.
                $this->assertDomainFree($zone->domain, (int) $order->id);
                $config = $zone->getConfig();
                if (isset($config['linked'])) {
                    $source = $this->requireZoneSource();
                    $settings = SecretConfig::decryptMarkedValues($this->zoneProviderConfig($zone), $this->di['crypt']);
                    $matches = $source->zones($settings['provider'], $settings, $zone->domain);
                    if ($config['linked'] !== '') {
                        $matches = array_values(array_filter($matches, static fn (array $match): bool => $match['id'] === $config['linked']));
                    }
                    if ($matches === []) {
                        throw new InformationException('The zone :domain was not found at the DNS provider.', [':domain' => $zone->domain]);
                    }
                    if (count($matches) > 1) {
                        throw new InformationException('Several zones named :domain were found. Choose one from the list.', [':domain' => $zone->domain]);
                    }
                    $zone->zoneId = $matches[0]['id'];
                    $zone->nameservers = $matches[0]['nameservers'];
                } else {
                    $created = $this->provider($zone)->createZone($zone->domain);
                    $zone->zoneId = $created['id'];
                    $zone->nameservers = $created['nameservers'] ?: $config['nameservers'];
                }
            }
        });

        return true;
    }

    public function action_suspend(\Model_ClientOrder $order): bool
    {
        // Leave the zone resolving while the order status blocks access to its records.
        return true;
    }

    public function action_unsuspend(\Model_ClientOrder $order): bool
    {
        return true;
    }

    public function action_renew(\Model_ClientOrder $order): bool
    {
        return true;
    }

    public function action_cancel(\Model_ClientOrder $order): bool
    {
        $this->removeZone((int) $order->id, false);

        return true;
    }

    public function action_uncancel(\Model_ClientOrder $order): bool
    {
        return $this->action_activate($order);
    }

    public function action_delete(\Model_ClientOrder $order): void
    {
        $this->removeZone((int) $order->id, true);
    }

    public function toApiArray(ServiceDns $zone, $deep = true, $identity = null): array
    {
        $data = ['id' => $zone->getId(), 'domain_name' => $zone->domain, 'nameservers' => $zone->nameservers];
        if ($identity instanceof \Model_Admin) {
            $data['linked'] = isset($zone->getConfig()['linked']);
        }

        return $data;
    }

    public function getZone(array $data, ?int $clientId): array
    {
        return $this->manageZone((int) $data['order_id'], $clientId, function (ServiceDns $zone, DnsHostingProviderInterface $provider): array {
            $types = $this->recordTypes($zone->getConfig()['provider']);
            try {
                $records = $provider->records($zone->zoneId, $zone->domain);
            } catch (InformationException $e) {
                if ($e->getCode() !== 502) {
                    throw $e;
                }

                return ['error' => $e->getMessage()];
            }
            $nameservers = $zone->nameservers;
            if ($nameservers === []) {
                $nameservers = array_column(array_filter($records, static fn (array $r): bool => $r['name'] === '' && $r['type'] === 'NS'), 'value');
            }

            $publicFields = array_flip(['id', 'name', 'type', 'value', 'ttl', 'priority', 'proxied']);

            return [
                'nameservers' => array_values($nameservers),
                'types' => $types,
                'proxy_types' => $provider instanceof ProxyProviderInterface ? $provider->proxyTypes() : [],
                'records' => array_map(static fn (array $record): array => array_intersect_key($record, $publicFields), $records),
            ] + $this->toApiArray($zone);
        });
    }

    public function changeRecord(string $action, array $data, ?int $clientId): bool
    {
        return $this->manageZone((int) $data['order_id'], $clientId, function (ServiceDns $zone, DnsHostingProviderInterface $provider) use ($action, $data): bool {
            $providerName = $zone->getConfig()['provider'];
            $proxyTypes = $provider instanceof ProxyProviderInterface ? $provider->proxyTypes() : [];
            if ($action === 'add') {
                $record = $this->recordData($data, $zone->domain, $providerName, $proxyTypes);
                $provider->addRecord($zone->zoneId, $zone->domain, $record);

                return true;
            }

            foreach ($provider->records($zone->zoneId, $zone->domain) as $old) {
                if ($old['id'] !== (string) ($data['record_id'] ?? '') || !in_array($old['type'], $this->recordTypes($providerName), true)
                    || ($old['type'] === 'DS' && $old['name'] === '')) {
                    continue;
                }
                if ($action === 'del') {
                    $provider->deleteRecord($zone->zoneId, $zone->domain, $old);
                } else {
                    $record = $this->recordData(['record_name' => $old['name'], 'record_type' => $old['type']] + $data + ['record_priority' => $old['priority']], $zone->domain, $providerName, $proxyTypes);
                    $provider->updateRecord($zone->zoneId, $zone->domain, $old, $record);
                }

                return true;
            }

            throw new InformationException('DNS record not found. Refresh the page and try again.');
        });
    }

    public function getDnssec(array $data, int $clientId): array
    {
        return $this->manageZone((int) $data['order_id'], $clientId, static function (ServiceDns $zone, DnsHostingProviderInterface $provider): array {
            try {
                return $provider->dnssec($zone->zoneId);
            } catch (InformationException $e) {
                if ($e->getCode() !== 502) {
                    throw $e;
                }

                return ['error' => $e->getMessage()];
            }
        });
    }

    public function setDnssec(array $data, int $clientId, bool $enabled): bool
    {
        return $this->manageZone((int) $data['order_id'], $clientId, static function (ServiceDns $zone, DnsHostingProviderInterface $provider) use ($enabled): bool {
            $provider->setDnssec($zone->zoneId, $enabled);

            return true;
        });
    }

    protected function provider(ServiceDns $zone): DnsHostingProviderInterface
    {
        return $this->makeProvider($this->zoneProviderConfig($zone));
    }

    private function currentProductConfig(ServiceDns $zone): array
    {
        return json_decode((string) $this->di['dbal']->fetchOne('SELECT p.config FROM client_order o JOIN product p ON p.id = o.product_id WHERE o.id = ?', [$zone->orderId]), true)['dns'] ?? [];
    }

    private function zoneProviderConfig(ServiceDns $zone): array
    {
        // The product's current settings, so fixed or rotated credentials reach every zone; a zone stays with its provider if the product moved.
        $config = $zone->getConfig();
        $product = $this->currentProductConfig($zone);
        $account = $config['order_account_id'] ?? null;
        if (($product['provider'] ?? null) === $config['provider']) {
            $config = $product;
        }
        if ($account !== null) {
            $config['account_id'] = $account;
        }

        return $config;
    }

    private function makeProvider(array $config): DnsHostingProviderInterface
    {
        $config = SecretConfig::decryptMarkedValues($config, $this->di['crypt']);
        $class = $this->providers()[$config['provider']]['class'] ?? throw new InformationException('This DNS hosting product is not configured.');
        if (!empty($config['proxy'])) {
            $class = $this->proxyProviders()[$config['provider']] ?? $class;
        }

        return new $class($this->di['http_client'], $config);
    }

    private function removeZone(int $orderId, bool $delete): void
    {
        $this->withZone($orderId, function (?ServiceDns $zone) use ($delete): void {
            if ($zone === null) {
                return;
            }
            if ($zone->zoneId !== null) {
                $config = $zone->getConfig();
                $onCancel = $this->currentProductConfig($zone)['on_cancel'] ?? 'created';
                if ($onCancel === 'all' || ($onCancel === 'created' && !isset($config['linked']))) {
                    $this->provider($zone)->deleteZone($zone->zoneId);
                    unset($config['linked']);
                } else {
                    $config['linked'] = $zone->zoneId;
                }
                $zone->setConfig($config);
                $zone->zoneId = null;
                $zone->nameservers = [];
            }
            if ($delete) {
                $this->di['em']->remove($zone);
            }
        });
    }

    private function withZone(int $orderId, callable $operation): mixed
    {
        $em = $this->di['em'];
        $result = $operation($em->getRepository(ServiceDns::class)->findOneBy(['orderId' => $orderId]));
        $em->flush();

        return $result;
    }

    private function manageZone(int $orderId, ?int $clientId, callable $operation): mixed
    {
        return $this->withZone($orderId, function (?ServiceDns $zone) use ($orderId, $clientId, $operation): mixed {
            $order = $this->di['dbal']->fetchAssociative('SELECT client_id, service_id, service_type, status FROM client_order WHERE id = ?', [$orderId]);
            if ($zone === null || !$order || (int) $order['service_id'] !== $zone->getId() || $order['service_type'] !== \ClientFence\Mod\Product\Service::DNS
                || ($clientId !== null && (int) $order['client_id'] !== $clientId)) {
                throw new InformationException('DNS order not found.', null, 404);
            }
            if ($zone->zoneId === null || ($clientId !== null && $order['status'] !== Order::STATUS_ACTIVE)) {
                throw new InformationException('DNS order is not active.');
            }

            return $operation($zone, $this->provider($zone));
        });
    }

    /** A zone, or its parent or child, held by another order that is not cancelled (a shared name server answers from the most specific zone). */
    private function assertDomainFree(string $domain, int $orderId = 0): void
    {
        // A domain ending the store sells (.co.uk) is no zone of one client.
        if ($this->di['dbal']->fetchOne('SELECT 1 FROM tld WHERE tld IN (?, ?)', ['.' . $domain, $domain]) !== false) {
            throw new InformationException('Enter your full domain name, such as example.com, not only its ending.');
        }
        $labels = explode('.', $domain);
        $parents = array_map(static fn (int $i): string => implode('.', array_slice($labels, $i)), range(0, count($labels) - 2));
        $setupStatuses = [Order::STATUS_PENDING_SETUP, Order::STATUS_FAILED_SETUP];
        $taken = $this->di['dbal']->fetchOne(
            'SELECT z.id FROM service_dnshosting z JOIN client_order o ON o.id = z.order_id WHERE (o.status <> ? OR z.zone_id IS NOT NULL) AND z.order_id <> ? AND (o.status NOT IN (?) OR o.unpaid_invoice_id IS NULL OR z.zone_id IS NOT NULL) AND (z.domain_name IN (?) OR z.domain_name LIKE ?)',
            [Order::STATUS_CANCELED, $orderId, $setupStatuses, $parents, '%.' . $domain],
            [ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING],
        );
        // Orders not set up yet have no zone row: their domain is in the order config.
        $pending = $this->di['dbal']->fetchFirstColumn(
            'SELECT config FROM client_order WHERE service_type = ? AND status IN (?) AND unpaid_invoice_id IS NULL AND id <> ?',
            [\ClientFence\Mod\Product\Service::DNS, $setupStatuses, $orderId],
            [ParameterType::STRING, ArrayParameterType::STRING, ParameterType::INTEGER],
        );
        foreach ($pending as $config) {
            $other = (string) (json_decode((string) $config, true)['domain_name'] ?? '');
            $taken = $taken ?: ($other !== '' && ($other === $domain || str_ends_with($other, '.' . $domain) || str_ends_with($domain, '.' . $other)));
        }
        if ($taken) {
            throw new InformationException('This DNS zone, or a zone above or below it, already has an order.');
        }
    }

    private function normalizeDomain(mixed $input, bool $target = false): string
    {
        $name = is_string($input) ? rtrim(trim($input), '.') : '';
        // IDNA turns a trailing ideographic full stop into a dot, after the trim above.
        $domain = $name === '' ? false : rtrim((string) idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46), '.');
        // A record target may hold underscores (selector1._domainkey...), which a host name may not.
        if (!is_string($domain) || !str_contains($domain, '.') || !filter_var($target ? str_replace('_', 'x', $domain) : $domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || filter_var($domain, FILTER_VALIDATE_IP)) {
            throw new InformationException('Enter a valid domain name.');
        }

        return strtolower($domain);
    }

    private function recordTypes(string $provider): array
    {
        $types = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

        return match ($provider) {
            'cloudflare', 'hetzner' => [...$types, 'SRV', 'CAA', 'DS'],
            'powerdns', 'cloudns', 'desec' => [...$types, 'SRV', 'CAA', 'SPF', 'DS'],
            'digitalocean' => [...$types, 'SRV', 'CAA'],
            // An extension's provider may add the extra types this editor validates (CF-563).
            default => [...$types, ...array_values(array_intersect(['SRV', 'CAA', 'SPF', 'DS'], (array) ($this->providers()[$provider]['types'] ?? [])))],
        };
    }

    private function recordData(array $data, string $domain, string $provider, array $proxyTypes): array
    {
        $type = strtoupper(is_string($data['record_type'] ?? null) ? $data['record_type'] : '');
        if (!in_array($type, $this->recordTypes($provider), true)) {
            throw new InformationException('Unsupported DNS record type.');
        }

        $name = is_string($data['record_name'] ?? '') ? strtolower(trim($data['record_name'] ?? '')) : '!';
        if ($name === '@' || rtrim($name, '.') === $domain) {
            $name = '';
        } elseif (str_ends_with(rtrim($name, '.'), '.' . $domain)) {
            $name = substr(rtrim($name, '.'), 0, -strlen($domain) - 1);
        }
        if ($name !== '' && (!preg_match('/^(?:\*|[a-z0-9_-]{1,63})(?:\.[a-z0-9_-]{1,63})*$/D', $name) || strlen($name . '.' . $domain) > 253)) {
            throw new InformationException('Enter a relative record name such as www, or @ for the zone apex.');
        }

        $ttl = filter_var($data['record_ttl'] ?? 3600, FILTER_VALIDATE_INT);
        $min = match ($provider) { 'hetzner' => 60, 'digitalocean' => 30, default => 1 };
        if ($ttl === false || $ttl < $min || $ttl > 2147483647) {
            throw new InformationException('Enter a TTL between :min and :max seconds.', [':min' => $min, ':max' => 2147483647]);
        }
        if ($provider === 'cloudns' && !in_array($ttl, [60, 300, 900, 1800, 3600, 21600, 43200, 86400, 172800, 259200, 604800, 1209600, 2592000], true)) {
            throw new InformationException('ClouDNS does not support this TTL.');
        }

        $value = $data['record_value'] ?? null;
        if (!is_string($value) || !preg_match('/^[^\x00-\x1f\x7f]*$/uD', $value)) {
            $value = match ($type) {
                'SRV', 'CAA' => '',
                default => throw new InformationException('Enter a single-line DNS record value.'),
            };
        }
        $priority = null;
        if (in_array($type, ['MX', 'SRV'], true)) {
            $priority = $data['record_priority'] ?? '';
            $priority = filter_var($priority === '' ? 0 : $priority, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65535]]);
            if ($priority === false) {
                throw $type === 'MX'
                    ? new InformationException('Enter an MX priority between 0 and 65535.')
                    : new InformationException('Enter an SRV priority between 0 and 65535.');
            }
        }

        if ($type === 'MX' && $priority === 0 && trim($value) === '.') {
            $value = '.';
        } elseif (in_array($type, ['CNAME', 'MX'], true)) {
            $value = $this->normalizeDomain($value, true) . (str_ends_with(trim($value), '.') ? '.' : '');
        } elseif (in_array($type, ['A', 'AAAA'], true)) {
            $value = trim($value);
            if (!filter_var($value, FILTER_VALIDATE_IP, $type === 'A' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6)) {
                throw new InformationException('Enter a valid IP address for the :type record.', [':type' => $type]);
            }
            $value = inet_ntop(inet_pton($value));
        } elseif (in_array($type, ['TXT', 'SPF'], true)) {
            $value = Provider::txtValue($value);
            if (strlen($value) > 2048 || ($type === 'SPF' && !preg_match('/^v=spf1(?: |$)/i', $value))) {
                throw new InformationException('Enter a valid :type value of up to :max bytes.', [':type' => $type, ':max' => 2048]);
            }
        } elseif ($type === 'SRV') {
            $parts = preg_split('/\s+/', trim($value));
            $target = null;
            if ($name !== '' && count($parts) === 3 && ctype_digit($parts[0]) && (int) $parts[0] <= 65535
                && ctype_digit($parts[1]) && (int) $parts[1] <= 65535) {
                $target = $parts[2];
                if ($target !== '.') {
                    try {
                        $target = $this->normalizeDomain($target, true) . (str_ends_with($target, '.') ? '.' : '');
                    } catch (InformationException) {
                        $target = null;
                    }
                }
            }
            if ($target === null) {
                throw new InformationException('Enter an SRV value as weight, port and target, such as 5 5060 sip.example.com.');
            }
            $value = implode(' ', [(int) $parts[0], (int) $parts[1], $target]);
        } elseif ($type === 'CAA') {
            if (preg_match('/\R/u', $value)
                || !preg_match('/^([0-9]+) +(issue|issuewild|issuemail|issuevmc|iodef) +(?:"([^"]*)"|([^"]+))$/iD', trim($value), $parts, PREG_UNMATCHED_AS_NULL)
                || (int) $parts[1] > 255 || strlen($parts[3] ?? $parts[4]) > 255) {
                throw new InformationException('Enter a CAA value as flags, tag and value, such as 0 issue "letsencrypt.org".');
            }
            $value = sprintf('%d %s "%s"', (int) $parts[1], strtolower($parts[2]), $parts[3] ?? $parts[4]);
        } elseif ($type === 'DS') {
            $parts = preg_split('/\s+/', trim($value));
            if ($name === '' || count($parts) !== 4 || !ctype_digit($parts[0]) || (int) $parts[0] > 65535
                || !ctype_digit($parts[1]) || (int) $parts[1] < 1 || (int) $parts[1] > 255
                || !ctype_xdigit($parts[3]) || strlen($parts[3]) !== ([1 => 40, 2 => 64, 3 => 64, 4 => 96][$parts[2]] ?? 0)) {
                throw new InformationException('Enter a DS record for a subdomain with key tag, algorithm, digest type, and hexadecimal digest.');
            }
            $value = implode(' ', [(int) $parts[0], (int) $parts[1], (int) $parts[2], strtolower($parts[3])]);
        }

        return compact('name', 'type', 'value', 'ttl', 'priority')
            + (in_array($type, $proxyTypes, true) && in_array($data['record_proxied'] ?? null, ['0', '1', 0, 1, false, true], true)
                ? ['proxied' => (bool) $data['record_proxied']] : []);
    }
}
