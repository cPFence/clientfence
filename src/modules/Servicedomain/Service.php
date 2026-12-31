<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Servicedomain;

use ClientFence\Mod\Product\Entity\Product;
use ClientFence\SecretConfig;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

class Service implements \ClientFence\InjectionAwareInterface
{
    /**
     * Sent by the admin UI in place of a secret registrar config field's value
     * to mean "keep the currently stored value". Blank input means the same
     * thing; this sentinel exists only for clients that can't send an empty string.
     */
    public const string REGISTRAR_CREDENTIAL_KEEP_SENTINEL = '__KEEP__';
    public const string PINNED_TLDS = 'servicedomain_pinned_tlds';
    public const int PINNED_MAX = 8;
    /** ClientFence core patch (CF-855): the domains that still have their order; a row left by a deleted order holds no extension or registrar. */
    public const string HAS_ORDER = "EXISTS (SELECT 1 FROM client_order o WHERE o.service_type = 'domain' AND o.service_id = service_domain.id)";
    // ClientFence core patch: count and filter by the same calendar days shown on each domain row.
    private const EXPIRING = "status = 'active' AND days_left BETWEEN 0 AND 30";
    private const ATTENTION = "(status = 'suspended' OR (status = 'active' AND days_left < 0))";
    /** ClientFence core patch (CF-240): "Use the client's details" for the admin, tech and billing contacts, on by default. */
    public const string USE_CLIENT_DETAILS = 'servicedomain_use_client_details';
    /** The default contact's fields, each saved as servicedomain_contact_<field>. */
    public const array DEFAULT_CONTACT_FIELDS = ['first_name', 'last_name', 'company', 'email', 'address1', 'address2', 'city', 'state', 'postcode', 'country', 'phone_cc', 'phone'];

    protected ?\Pimple\Container $di = null;
    private Filesystem $filesystem;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        if (isset($di['filesystem'])) {
            $this->filesystem = $di['filesystem'];
        }
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'manage_domains' => [
                'type' => 'bool',
                'display_name' => __trans('Manage domains'),
                'description' => __trans('Allows the staff member to manage domain services (nameservers, contacts, privacy, transfers).'),
            ],
            'manage_tlds' => [
                'type' => 'bool',
                'display_name' => __trans('Manage TLDs'),
                'description' => __trans('Allows the staff member to create, update, and delete TLDs and their pricing.'),
            ],
            'manage_registrars' => [
                'type' => 'bool',
                'display_name' => __trans('Manage registrars'),
                'description' => __trans('Allows the staff member to install, update, and delete domain registrars.'),
            ],
        ];
    }

    public function getCartProductTitle(Product $product, array $data): ?string
    {
        if (
            isset($data['action']) && $data['action'] == 'register'
            && isset($data['register_tld']) && isset($data['register_sld'])
        ) {
            return __trans('Domain :domain registration', [':domain' => $data['register_sld'] . $data['register_tld']]);
        }

        if (
            isset($data['action']) && $data['action'] == 'transfer'
            && isset($data['transfer_tld']) && isset($data['transfer_sld'])
        ) {
            return __trans('Domain :domain transfer', [':domain' => $data['transfer_sld'] . $data['transfer_tld']]);
        }

        // ClientFence core patch: the product's name in the page language (Product/Translations.php).
        return \ClientFence\Mod\Product\Translations::title($this->di, $product);
    }

    /** ClientFence core patch: visibility(tld) limits new registrations and transfers only. */
    public function validateOrderData(&$data, ?Product $product = null, bool $newPurchase = true): void
    {
        $validator = $this->di['validator'];

        $required = [
            'action' => 'Are you registering new domain or transferring existing? Action parameter missing',
        ];
        $validator->checkRequiredParamsForArray($required, $data);

        $action = $data['action'];
        if (!in_array($action, ['register', 'transfer', 'owndomain'])) {
            throw new \ClientFence\Exception('Invalid domain action.');
        }

        if ($action == 'owndomain') {
            // ClientFence core patch: cart domains must register or transfer before receiving registrar control.
            if ($product !== null) {
                throw new \ClientFence\InformationException('Domain products must be registered or transferred.');
            }

            $required = [
                'owndomain_tld' => 'Domain TLD is required.',
                'owndomain_sld' => 'Domain name is required.',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data);

            // ClientFence core patch: a subdomain is an own domain too (shop.example + .com), as in WHMCS; each label is checked.
            // A name that already ends with the extension (example.com + .com) stays refused, as before.
            $sld = strtolower((string) $data['owndomain_sld']);
            if (array_filter(explode('.', $sld), fn (string $label): bool => !$validator->isSldValid($label)) !== []
                || (str_contains($sld, '.') && str_ends_with($sld, '.' . ltrim(strtolower((string) $data['owndomain_tld']), '.')))) {
                throw new \ClientFence\InformationException('Domain name :domain is invalid', [':domain' => $data['owndomain_sld']]);
            }

            if (!$validator->isTldValid($data['owndomain_tld'])) {
                throw new \ClientFence\InformationException('TLD is invalid');
            }

            $data['owndomain_tld'] = $this->normalizeTld($data['owndomain_tld']);
        }

        if ($action == 'transfer') {
            $required = [
                'transfer_tld' => 'Transfer domain type (TLD) is required.',
                'transfer_sld' => 'Transfer domain name (SLD) is required.',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data);

            if (!$validator->isSldValid($data['transfer_sld'])) {
                throw new \ClientFence\InformationException('Domain name :domain is invalid', [':domain' => $data['transfer_sld']]);
            }

            $tld = $this->tldFindOneByTld($data['transfer_tld']);
            if (!$tld instanceof \Model_Tld || ($newPurchase && !\ClientFence\Site::shows($this->di, 'tld', $tld->id))) {
                throw new \ClientFence\InformationException('TLD not found');
            }
            if (!$tld->active) {
                throw new \ClientFence\InformationException('TLD is not active');
            }
            $data['transfer_tld'] = $tld->tld;

            $domain = $data['transfer_sld'] . $tld->tld;
            if (!$this->canBeTransferred($tld, $data['transfer_sld'])) {
                throw new \ClientFence\InformationException(':domain cannot be transferred!', [':domain' => $domain]);
            }

            // ClientFence core patch: .uk transfers need a code after the cutover even for older TLD settings.
            if ($this->transferCodeRequired($tld) && trim((string) ($data['transfer_code'] ?? '')) === '') {
                throw new \ClientFence\InformationException('A transfer code (EPP/auth code) is required to transfer :domain', [':domain' => $domain]);
            }

            // ClientFence core patch: a transfer takes the TLD's shortest term, so a TLD sold only in longer terms (.gr: two years) can renew.
            $data['period'] = max(1, $this->getTldPeriodsArray($tld)[0] ?? (int) ($tld->min_years ?? 1)) . 'Y';
            $data['quantity'] = 1;
            // ClientFence core patch: a transfer's own fields (the form sends transfer_fields; a stored order has domain_fields).
            $data['domain_fields'] = $this->checkDomainFields($tld, $data['transfer_fields'] ?? $data['domain_fields'] ?? [], 'transfer', $newPurchase);
        }

        if ($action == 'register') {
            $required = [
                'register_tld' => 'Domain registration tld parameter missing.',
                'register_sld' => 'Domain registration sld parameter missing.',
                'register_years' => 'Domain registration period is missing. Please check domain availability before proceeding.',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data);

            if (!$validator->isSldValid($data['register_sld'])) {
                throw new \ClientFence\InformationException('Domain name :domain is invalid', [':domain' => $data['register_sld']]);
            }

            $tld = $this->tldFindOneByTld($data['register_tld']);
            if (!$tld instanceof \Model_Tld || ($newPurchase && !\ClientFence\Site::shows($this->di, 'tld', $tld->id))) {
                throw new \ClientFence\InformationException('TLD not found');
            }
            if (!$tld->active) {
                throw new \ClientFence\InformationException('TLD is not active');
            }
            $data['register_tld'] = $tld->tld;

            $years = filter_var($data['register_years'], FILTER_VALIDATE_INT);
            if ($years === false || $years < 1) {
                throw new \ClientFence\InformationException('Domain registration period must be a positive integer');
            }
            // ClientFence core patch: a registration holds at most 10 years (the registries' ceiling, as in WHMCS).
            if ($years > 10) {
                throw new \ClientFence\InformationException(':tld can be registered for at most :years years', [':tld' => $tld->tld, ':years' => 10]);
            }

            $allowedPeriods = $this->getTldPeriodsArray($tld);
            if ($allowedPeriods !== null) {
                if (!in_array($years, $allowedPeriods, true)) {
                    throw new \ClientFence\Exception(':tld can only be registered for :periods years', [':tld' => $tld->tld, ':periods' => implode(', ', $allowedPeriods)]);
                }
            } elseif ($years < ($tld->min_years ?? 1)) {
                throw new \ClientFence\Exception(':tld can be registered for at least :years years', [':tld' => $tld->tld, ':years' => $tld->min_years]);
            } elseif (empty($data['import']) && $years > (int) ($tld->min_years ?? 1) + 4) {
                // ClientFence core patch: without a period list a TLD sells five years from its minimum; longer terms are listed
                // per TLD, as some registries cap them (.co: 5 years). An existing domain (staff import) keeps its term.
                throw new \ClientFence\Exception(':tld can only be registered for :periods years', [':tld' => $tld->tld, ':periods' => implode(', ', range((int) ($tld->min_years ?? 1), (int) ($tld->min_years ?? 1) + 4))]);
            }

            $domain = $data['register_sld'] . $tld->tld;
            // ClientFence core patch: an existing domain (staff Add New Order "Already set up") is registered already.
            if (empty($data['import']) && !$this->isDomainAvailable($tld, $data['register_sld'])) {
                throw new \ClientFence\InformationException(':domain is already registered!', [':domain' => $domain]);
            }

            $data['period'] = $years . 'Y';
            // ClientFence core patch: the details the TLD's registrar asks for (Registrar_AdapterAbstract::getDomainFields()).
            $data['domain_fields'] = $this->checkDomainFields($tld, $data['domain_fields'] ?? [], requireAnswers: $newPurchase && empty($data['import']));
        } elseif ($action !== 'transfer') {
            unset($data['domain_fields']);
        }
        unset($data['transfer_fields']);
    }

    /** ClientFence: the order form fields the registrar of a TLD or domain declares (Registrar_AdapterAbstract::getDomainFields()). */
    public function tldDomainFields(\Model_Tld|\Model_ServiceDomain $model, string $action = 'register'): array
    {
        $registrar = $model->tld_registrar_id ? $this->di['db']->load('TldRegistrar', $model->tld_registrar_id) : null;
        if (!$registrar instanceof \Model_TldRegistrar) {
            return [];
        }
        try {
            $class = $this->registrarGetRegistrarAdapterClassName($registrar);
        } catch (\ClientFence\InformationException) {
            return []; // a removed registrar must not break the TLD lists
        }

        return $class::getDomainFields((string) $model->tld, $action);
    }

    /** ClientFence core patch: older domain orders can lack answers to newly required registrar fields. */
    public function checkDomainFields(\Model_Tld|\Model_ServiceDomain $tld, mixed $values, string $action = 'register', bool $requireAnswers = true): array
    {
        $values = is_array($values) ? $values : [];
        $checked = [];
        foreach ($this->tldDomainFields($tld, $action) as $name => $field) {
            $value = is_scalar($values[$name] ?? null) ? trim((string) $values[$name]) : '';
            if ($value === '') {
                // ClientFence core patch (CF-777): an answer can make a later field required, such as a company type its number.
                $required = $field['required'] ?? false;
                foreach ($field['required_for'] ?? [] as $other => $answers) {
                    $required = $required || in_array($checked[$other] ?? null, $answers, true);
                }
                if ($requireAnswers && $required) {
                    if ($action === 'transfer') {
                        throw new \ClientFence\InformationException(':field is required to transfer a :tld domain.', [':field' => $field['label'], ':tld' => $tld->tld]);
                    }
                    throw new \ClientFence\InformationException(':field is required to register a :tld domain.', [':field' => $field['label'], ':tld' => $tld->tld]);
                }

                continue;
            }
            if ((isset($field['options']) && !array_key_exists($value, $field['options'])) || mb_strlen($value) > 255) {
                throw new \ClientFence\InformationException('Check the value of :field.', [':field' => $field['label']]);
            }
            $checked[$name] = $value;
        }

        return $checked;
    }

    public function generateOrderTitle(array $config): ?string
    {
        return match ($config['action']) {
            'transfer' => $config['transfer_sld'] . $config['transfer_tld'],
            'register' => $config['register_sld'] . $config['register_tld'],
            default => null,
        };
    }

    // ClientFence core patch: pending domain orders have their name in the order config until provisioning;
    // the expiry is the registrar's (as the domain's page shows it), empty until it is known, never the order's due date;
    // the price sorts use the annual renewal rate in the client's currency.
    private function clientDomainQuery(int $clientId): array
    {
        [$orders, $params] = $this->di['mod_service']('order')->getSearchQuery(['client_id' => $clientId, 'type' => 'domain', 'hide_addons' => true], true);
        $config = 'CASE WHEN JSON_VALID(co.config) THEN co.config END';
        $prefix = "CASE o.action WHEN 'register' THEN '$.register' WHEN 'transfer' THEN '$.transfer' END";
        $sld = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(o.domain_config, CONCAT($prefix, '_sld'))), '')";
        $tld = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(o.domain_config, CONCAT($prefix, '_tld'))), '')";
        // ClientFence core patch: use each domain's negotiated price when sorting before pagination.
        $sql = "SELECT o.id AS order_id, LOWER(COALESCE(CONCAT(d.sld, d.tld), CONCAT($sld, $tld), o.title)) AS domain,
                       LOWER(COALESCE(d.tld, $tld)) AS tld, o.status, d.registered_at, d.expires_at,
                       DATEDIFF(d.expires_at, NOW()) AS days_left, o.period, COALESCE(o.price, 0) * COALESCE(o.quantity, 1) - COALESCE(o.discount, 0) AS price, o.currency, o.action,
                       COALESCE((SELECT CAST(NULLIF(m.value, '') AS DECIMAL(18,2)) FROM client_order_meta m
                                 WHERE m.client_order_id = o.id AND m.name = 'domain_renewal_price' LIMIT 1),
                                t.price_renew * COALESCE(c.conversion_rate, 1), o.price) AS renew_price
                FROM (SELECT co.*, $config AS domain_config, JSON_UNQUOTE(JSON_EXTRACT($config, '$.action')) AS action
                      FROM ($orders) co) o
                LEFT JOIN service_domain d ON d.id = o.service_id
                LEFT JOIN currency c ON c.code = o.currency
                LEFT JOIN tld t ON t.tld = LOWER(COALESCE(d.tld, $tld))";

        return [$sql, $params];
    }

    public function getClientDomainListQuery(int $clientId, array $data): array
    {
        [$domains, $params] = $this->clientDomainQuery($clientId);
        $where = [];
        if (($data['search'] ?? '') !== '') {
            $where[] = 'INSTR(domain, LOWER(:search)) > 0';
            $params['search'] = $data['search'];
        }
        // ClientFence core patch: the hosting tab needs the exact domain, not a partial name match.
        if (($data['domain'] ?? '') !== '') {
            $where[] = 'domain = LOWER(:domain)';
            $params['domain'] = $data['domain'];
        }
        if (($data['tld'] ?? '') !== '') {
            $where[] = 'tld = LOWER(:tld)';
            $params['tld'] = $data['tld'];
        }
        $status = $data['status'] ?? '';
        if ($status === 'expiring' || $status === 'attention') {
            $where[] = $status === 'expiring' ? self::EXPIRING : self::ATTENTION;
        } elseif (in_array($status, \ClientFence\Mod\Order\Entity\Order::getValidStatuses(), true)) {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        $sort = match ($data['sort'] ?? '') {
            'due' => 'expires_at IS NULL, expires_at',
            'name' => 'domain',
            'price_desc' => 'renew_price DESC',
            'price_asc' => 'renew_price',
            'recent' => 'registered_at DESC',
            default => "status = 'active' DESC",
        };
        $query = "SELECT * FROM ($domains) domains" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

        return [$query . " ORDER BY $sort, order_id DESC", $params];
    }

    public function getClientDomainStats(int $clientId): array
    {
        [$domains, $params] = $this->clientDomainQuery($clientId);
        $counts = ['total' => 0, 'active' => 0, 'expiring' => 0, 'attention' => 0];
        $tlds = [];
        $sql = "SELECT tld, COUNT(*) AS total, SUM(status = 'active') AS active, SUM(" . self::EXPIRING . ') AS expiring,
                       SUM(' . self::ATTENTION . ") AS attention FROM ($domains) domains GROUP BY tld ORDER BY tld";
        foreach ($this->di['dbal']->fetchAllAssociative($sql, $params) as $row) {
            foreach (array_keys($counts) as $key) {
                $counts[$key] += (int) $row[$key];
            }
            if ($row['tld'] !== null && $row['tld'] !== '') {
                $tlds[] = $row['tld'];
            }
        }

        return $counts + ['tlds' => $tlds];
    }

    public function getClientNameservers(int $clientId): array
    {
        $value = $this->di['dbal']->fetchOne("SELECT meta_value FROM extension_meta WHERE extension = 'mod_servicedomain' AND client_id = ? AND meta_key = 'nameservers'", [$clientId]);

        return json_decode((string) $value, true) ?? ['ns1' => '', 'ns2' => '', 'ns3' => '', 'ns4' => '', 'ns5' => ''];
    }

    public function setClientNameservers(int $clientId, array $data): void
    {
        $nameservers = [];
        foreach (['ns1', 'ns2', 'ns3', 'ns4', 'ns5'] as $key) {
            $input = $data[$key] ?? '';
            // A trailing dot names the same host, so ns1.example.com. must not pass as a second one.
            $value = is_string($input) ? rtrim(mb_strtolower(trim($input)), '.') : null;
            if ($value === null || ($value !== '' && filter_var(self::nameserverHost($value), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false)) {
                throw new \ClientFence\InformationException('Invalid nameserver hostname');
            }
            $nameservers[$key] = $value;
        }
        $clear = implode('', $nameservers) === '';
        // Registrars drop repeated hosts, so the two required ones must differ.
        if (!$clear && ($nameservers['ns1'] === '' || $nameservers['ns2'] === '' || $nameservers['ns1'] === $nameservers['ns2'])) {
            throw new \ClientFence\InformationException('Nameserver 1 and nameserver 2 are required');
        }
        $this->saveClientDefault($clientId, 'nameservers', $clear ? null : json_encode($nameservers, JSON_THROW_ON_ERROR));
    }

    private function saveClientDefault(int $clientId, string $key, ?string $value): void
    {
        $db = $this->di['dbal'];
        $db->transactional(function () use ($db, $clientId, $key, $value): void {
            // The client row serializes competing saves because extension_meta has no unique key for a default.
            $db->fetchOne('SELECT id FROM client WHERE id = ?' . \ClientFence\Doctrine\RowLock::suffix($db), [$clientId]);
            $scope = ['extension' => 'mod_servicedomain', 'client_id' => $clientId, 'meta_key' => $key];
            $db->delete('extension_meta', $scope);
            if ($value !== null) {
                $now = date('Y-m-d H:i:s');
                $db->insert('extension_meta', $scope + ['meta_value' => $value, 'created_at' => $now, 'updated_at' => $now]);
            }
        });
    }

    /**
     * The nameservers of the server that hosts the hosting order this domain was ordered with (the same cart family,
     * Cart\Service::resolveFamilyGroupId()), or null; also null for a mail server, which answers for no website.
     *
     * @return array<string, string>|null
     */
    private function hostingNameservers(\Model_ClientOrder $order): ?array
    {
        if ((string) $order->group_id === '') {
            return null;
        }
        $hosting = $this->di['dbal']->fetchAssociative(
            'SELECT o.config, h.service_hosting_server_id FROM client_order o LEFT JOIN service_hosting h ON h.id = o.service_id'
            . " WHERE o.group_id = ? AND o.client_id = ? AND o.service_type = 'hosting' AND o.id <> ? ORDER BY o.id LIMIT 1",
            [(string) $order->group_id, (int) $order->client_id, (int) $order->id],
        );
        if ($hosting === false) {
            return null;
        }
        $serverId = $hosting['service_hosting_server_id'];
        $config = $serverId === null ? json_decode((string) $hosting['config'], true) : [];
        if (empty($config['server_group_id'])) {
            $serverId = (int) ($serverId ?? $config['server_id'] ?? 0);
            $row = $serverId > 0 ? $this->di['dbal']->fetchAssociative('SELECT ns1, ns2, ns3, ns4, ns5 FROM service_hosting_server WHERE id = ?', [$serverId]) : false;
        } else {
            $ids = json_decode((string) $this->di['dbal']->fetchOne('SELECT servers FROM service_hosting_server_group WHERE id = ?', [(int) $config['server_group_id']]), true) ?? [];
            $rows = $this->di['dbal']->fetchAllAssociative('SELECT ns1, ns2, ns3, ns4, ns5 FROM service_hosting_server WHERE id IN (?) ORDER BY id', [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
            if ($rows === [] || count($rows) !== count($ids)) {
                return null;
            }
            $serverId = (int) $ids[0];
            $row = array_shift($rows);
            foreach ($rows as $member) {
                foreach ($member as $key => $value) {
                    if (strcasecmp(trim((string) $value), trim((string) $row[$key])) !== 0) {
                        return null;
                    }
                }
            }
        }
        if ($row === false || trim((string) $row['ns1']) === '' || \ClientFence\Mod\Servicehosting\Panel\Panels::onMailServer($this->di, $serverId)) {
            return null;
        }

        return ['nameserver_1' => (string) $row['ns1'], 'nameserver_2' => (string) $row['ns2'], 'nameserver_3' => (string) $row['ns3'], 'nameserver_4' => (string) $row['ns4'], 'nameserver_5' => (string) $row['ns5']];
    }

    /**
     * Creates domain service object from order.
     *
     * @return \Model_ServiceDomain
     */
    public function action_create(\Model_ClientOrder $order)
    {
        $orderService = $this->di['mod_service']('order');
        $c = $orderService->getConfig($order);

        $this->validateOrderData($c, newPurchase: false);

        [$sld, $tld] = $this->_getTuple($c);
        // ClientFence core patch: the validated period keeps registrar duration aligned with renewal billing.
        $years = (int) ($c['period'] ?? '1Y');

        // @todo ?
        $systemService = $this->di['mod_service']('system');
        // ClientFence core patch: a domain ordered with hosting gets the hosting server's nameservers (as WHMCS), else the defaults.
        $ns = $this->hostingNameservers($order);
        // ClientFence core patch: client defaults apply only to orders without their own or a hosting server's nameservers.
        if ($ns === null && empty($c['ns1'])) {
            $defaults = $this->getClientNameservers((int) $order->client_id);
            if ($defaults['ns1'] !== '') {
                $ns = ['nameserver_1' => $defaults['ns1'], 'nameserver_2' => $defaults['ns2'], 'nameserver_3' => $defaults['ns3'], 'nameserver_4' => $defaults['ns4'], 'nameserver_5' => $defaults['ns5']];
            }
        }
        $ns ??= $systemService->getNameservers();
        if (empty($ns)) {
            throw new \ClientFence\InformationException('Default domain nameservers are not configured');
        }

        $tldModel = $this->tldFindOneByTld($tld);

        $model = $this->di['db']->dispense('ServiceDomain');
        $model->client_id = $order->client_id;
        $model->tld_registrar_id = $tldModel->tld_registrar_id;
        $model->sld = $sld;
        $model->tld = $tld;
        $model->period = $years;
        $model->transfer_code = $c['transfer_code'] ?? null;
        $model->privacy = false;
        $model->action = $c['action'];
        $model->ns1 = (isset($c['ns1']) && !empty($c['ns1'])) ? $c['ns1'] : $ns['nameserver_1'];
        $model->ns2 = (isset($c['ns2']) && !empty($c['ns1'])) ? $c['ns2'] : $ns['nameserver_2'];
        $model->ns3 = (isset($c['ns3']) && !empty($c['ns1'])) ? $c['ns3'] : $ns['nameserver_3'];
        $model->ns4 = (isset($c['ns4']) && !empty($c['ns1'])) ? $c['ns4'] : $ns['nameserver_4'];
        // An order with its own nameservers keeps them: one placed before ns5 existed must not get the default fifth.
        $model->ns5 = !empty($c['ns1']) ? ($c['ns5'] ?? null) : $ns['nameserver_5'];

        $this->copyClientContact($model);

        $model->created_at = date('Y-m-d H:i:s');
        $model->updated_at = date('Y-m-d H:i:s');

        $this->di['db']->store($model);

        return $model;
    }

    private function copyClientContact(\Model_ServiceDomain $model): void
    {
        $client = $this->di['db']->getExistingModelById('Client', $model->client_id, 'Client not found');

        $model->contact_first_name = $client->first_name;
        $model->contact_last_name = $client->last_name;
        $model->contact_email = $client->email;
        $model->contact_company = $client->company;
        $model->contact_address1 = $client->address_1;
        $model->contact_address2 = $client->address_2;
        $model->contact_country = $client->country;
        $model->contact_city = $client->city;
        $model->contact_state = $client->state;
        $model->contact_postcode = $client->postcode;
        $model->contact_phone_cc = $client->phone_cc;
        $model->contact_phone = $client->phone;
    }

    /**
     * Register or transfer domain on activation.
     *
     * @return \Model_ServiceDomain
     */
    public function action_activate(\Model_ClientOrder $order)
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \Model_ServiceDomain) {
            throw new \ClientFence\Exception('Could not activate order. Service was not created');
        }

        // ClientFence core patch: a tracked transfer is not sent again by a second activation (DomainSync.php).
        if (in_array($model->action, [DomainSync::PENDING, DomainSync::FAILED], true)) {
            return $model;
        }

        $config = $orderService->getConfig($order);
        // ClientFence core patch: an existing domain (staff Add New Order "Already set up") gets no registrar action. Its expiry
        // is read from the registrar as the daily sync does (DomainSync.php); a registrar that cannot tell leaves start + period.
        if (!empty($config['import'])) {
            $model->action = null;
            $model->expires_at = date('Y-m-d H:i:s', $orderService->periodEnd($model->period . 'Y', $orderService->startTime($order)));
            $this->di['db']->store($model);
            try {
                $this->syncExpirationDate($model);
            } catch (\Throwable $e) {
                $orderService->saveStatusChange($order, 'The registrar did not return the domain expiry date: ' . $e->getMessage());
            }

            return $model;
        }

        // ClientFence core patch: a retry uses the current profile while registration or transfer is still unaccepted.
        if (in_array($model->action, ['register', 'transfer'], true) && $order->status !== \Model_ClientOrder::STATUS_ACTIVE && !isset($config['whmcs_domain_id'])) {
            $this->copyClientContact($model);
        }

        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        // ClientFence core patch: the Email registrar asks staff in the domain's ticket (DomainTickets.php).
        if (in_array($model->action, ['register', 'transfer'], true) && $this->requested($model, $adapter, $model->action, ['period' => $model->period, 'ns1' => $model->ns1, 'ns2' => $model->ns2, 'ns3' => $model->ns3, 'ns4' => $model->ns4, 'ns5' => $model->ns5])) {
            $model->action = null;
            $this->di['db']->store($model);

            return $model;
        }
        // ClientFence core patch: rejected registrar requests must remain retryable.
        $registered = $model->action === 'register' ? $adapter->registerDomain($domain) : true;
        if ($registered === false) {
            throw new \Registrar_Exception('The registrar did not accept the domain request.');
        }

        if ($model->action == 'transfer' && $adapter->transferDomain($domain) === false) {
            throw new \Registrar_Exception('The registrar did not accept the domain request.');
        }

        // ClientFence core patch: with tracking on, an accepted transfer waits for the registrar's result (DomainSync.php).
        // A registration that the registrar still has to confirm always waits (CF-903).
        if ($registered === null || ($model->action == 'transfer' && $adapter instanceof \Registrar_TransferStatus && DomainSync::on($this->di, DomainSync::TRACK))) {
            $model->action = DomainSync::PENDING;
            $model->transfer_since = date('Y-m-d H:i:s');
            $model->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($model);

            return $model;
        }

        // reset action
        $model->action = null;
        $this->di['db']->store($model);

        try {
            $this->syncWhois($model, $order);
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return $model;
    }

    /**
     * ClientFence core patch: a registry holds a domain at most 10 years ahead, so a term over 9 years renews as 9 years:
     * the order, its billing settings and the registrar term (WHMCS imports bring 10-year terms too). True when changed.
     */
    public function capRenewalTerm(\Model_ClientOrder $order): bool
    {
        if (preg_match('/^(\d+)Y$/', (string) $order->period, $term) !== 1 || (int) $term[1] <= 9) {
            return false;
        }
        $config = json_decode($order->config ?? '', true) ?? [];
        $order->period = $config['period'] = '9Y';
        $order->config = json_encode($config);
        $this->di['db']->store($order);
        $domain = $this->di['mod_service']('Order')->getOrderService($order);
        if ($domain instanceof \Model_ServiceDomain) {
            $domain->period = 9;
            $this->di['db']->store($domain);
        }

        return true;
    }

    public function action_renew(\Model_ClientOrder $order): bool
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \Model_ServiceDomain) {
            throw new \ClientFence\Exception('Order :id has no active service', [':id' => $order->id]);
        }
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        if ($this->requested($model, $adapter, 'renew', ['period' => $model->period])) {
            return true;
        }
        // ClientFence core patch: a lost renewal reply must not renew a domain twice on retry.
        $expiry = null;
        try {
            $expiry = $this->formatRegistrarTimestamp($adapter->getDomainDetails($domain)->getExpirationTime());
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }
        $metaOrder = $this->di['em']->getReference(\ClientFence\Mod\Order\Entity\Order::class, (int) $order->id);
        $saved = $orderService->getOrderMetaRepository()
            ->findOneByOrderIdAndName((int) $order->id, 'domain_renewal_expiry')?->getValue();
        // The mark holds the order expiry of its renewal: a mark left by an earlier renewal is ignored.
        [$previousExpiry, $forRenewal] = array_pad(explode('|', (string) $saved, 2), 2, null);
        if ($forRenewal !== (string) $order->expires_at) {
            $previousExpiry = null;
        }
        if ($previousExpiry && !$expiry) {
            throw new \Registrar_Exception('Could not verify the previous domain renewal. Please try again later.');
        }
        if (!$previousExpiry && $expiry) {
            $orderService->updateOrderMeta($metaOrder, ['domain_renewal_expiry' => $expiry . '|' . $order->expires_at]);
        }
        // A renewal adds at least a year: a mark kept while a paid renewal waits (below) must not take a moved date for one.
        if (!$previousExpiry || strtotime((string) $expiry) < strtotime($previousExpiry . ' +28 days')) {
            try {
                $accepted = $adapter->renewDomain($domain);
            } catch (\Registrar_Exception $e) {
                // ClientFence core patch (CF-827): Openprovider takes the renewal of some extensions only in the last 28 days.
                $from = $adapter instanceof \Registrar_Adapter_Openprovider && $e->getCode() === \Registrar_Adapter_Openprovider::TOO_EARLY ? self::renewalFrom($expiry, time()) : null;
                if ($from === null) {
                    throw $e;
                }
                $orderService->updateOrderMeta($metaOrder, [\ClientFence\Mod\Order\Service::META_RENEWAL_FROM => $from]);

                throw new \ClientFence\InformationException('The registrar accepts this renewal only from :date.', [':date' => substr($from, 0, 10)], \Registrar_Adapter_Openprovider::TOO_EARLY);
            }
            if ($accepted === false) {
                throw new \Registrar_Exception('The registrar did not accept the domain request.');
            }
        }
        $orderService->updateOrderMeta($metaOrder, ['domain_renewal_expiry' => null, \ClientFence\Mod\Order\Service::META_RENEWAL_FROM => null]);

        // ClientFence core patch: a failed WHOIS refresh must not retry a successful registrar renewal.
        try {
            $this->syncWhois($model, $order);
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return true;
    }

    /**
     * ClientFence core patch (CF-827): when a renewal refused as too early is sent again: 28 days before the registrar's
     * expiry, or the next day while it still says so. Null from 7 days before the expiry: staff must act then.
     */
    public static function renewalFrom(?string $expiry, int $now): ?string
    {
        $expires = strtotime((string) $expiry);
        if ($expires === false || $now >= strtotime('-7 days', $expires)) {
            return null;
        }

        return date('Y-m-d H:i:s', max(strtotime('-' . \Registrar_Adapter_Openprovider::RENEW_DAYS . ' days', $expires), strtotime('+1 day', $now)));
    }

    /**
     * @todo
     */
    public function action_suspend(\Model_ClientOrder $order): bool
    {
        return true;
    }

    /**
     * @todo
     */
    public function action_unsuspend(\Model_ClientOrder $order): bool
    {
        return true;
    }

    public function action_cancel(\Model_ClientOrder $order): bool
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \Model_ServiceDomain) {
            throw new \ClientFence\Exception('Order :id has no active service', [':id' => $order->id]);
        }
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        if ($this->requested($model, $adapter, 'delete')) {
            return true;
        }
        $adapter->deleteDomain($domain);

        return true;
    }

    public function action_uncancel(\Model_ClientOrder $order): bool
    {
        // ClientFence core patch: activating again sends nothing (the register or transfer action is spent), so an
        // uncancel would show a domain as active that may have expired or gone.
        throw new \ClientFence\InformationException('A cancelled domain cannot be brought back here. Check it at the registrar, or order it again (register or transfer).');
    }

    public function action_delete(\Model_ClientOrder $order): void
    {
        $orderService = $this->di['mod_service']('order');
        $service = $orderService->getOrderService($order);

        if ($service instanceof \Model_ServiceDomain) {
            // cancel if not canceled; ClientFence core patch: a domain without a registrar record has nothing to cancel at a registrar
            if ($order->status != \Model_ClientOrder::STATUS_CANCELED && $this->di['db']->load('TldRegistrar', $service->tld_registrar_id) instanceof \Model_TldRegistrar) {
                $this->action_cancel($order);
            }
            $this->di['db']->trash($service);
        }
    }

    protected function syncWhois(\Model_ServiceDomain $model, \Model_ClientOrder $order, bool $syncDueDate = false)
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);

        // ClientFence core patch: registration and renewal also refresh WHOIS, but handle billing themselves.
        $days = $syncDueDate ? DomainSync::prepareDueSync($this->di, $model, $domain, $adapter) : null;

        // update whois
        $domain->setNs1(null)->setNs2(null)->setNs3(null)->setNs4(null)->setNs5(null);
        $requestContact = $domain->getContactRegistrar();
        $originalContact = $requestContact === null ? null : clone $requestContact;
        $whois = $adapter->getDomainDetails($domain);

        $locked = $whois->getLocked();
        if ($locked !== null) {
            $model->locked = $locked;
        }

        $privacy = $whois->getPrivacyEnabled();
        if ($privacy !== null) {
            $model->privacy = $privacy;
        }

        // ClientFence core patch: registrar nameservers can differ after registration setup fails.
        $nameservers = [$whois->getNs1(), $whois->getNs2(), $whois->getNs3(), $whois->getNs4(), $whois->getNs5()];
        if (array_filter($nameservers)) {
            foreach ($nameservers as $index => $nameserver) {
                $model->{'ns' . ($index + 1)} = $nameserver ?? '';
            }
        }

        $model->details = serialize($whois);
        $expiresAt = $this->formatRegistrarTimestamp($whois->getExpirationTime());
        if ($expiresAt !== null || $days === null) {
            $model->expires_at = $expiresAt;
        }
        // ClientFence core patch: keep the stored registration date when the registrar returns none (Enom).
        if ($whois->getRegistrationTime()) {
            $model->registered_at = $this->formatRegistrarTimestamp($whois->getRegistrationTime());
        }
        $model->synced_at = date('Y-m-d H:i:s');
        $model->updated_at = date('Y-m-d H:i:s');

        // ClientFence core patch (CF-571): staff and scheduled syncs share the registrar contact save.
        $this->saveRegistrarContact($model, $order, $whois, $requestContact, $originalContact);

        $this->di['db']->store($model);
        if ($days !== null && $expiresAt !== null) {
            DomainSync::syncDueDate($this->di, $model, $days);
        }
    }

    // ClientFence core patch (CF-571): an empty registrar contact must not erase the stored contact.
    private function saveRegistrarContact(\Model_ServiceDomain $model, \Model_ClientOrder $order, \Registrar_Domain $whois, ?\Registrar_Domain_Contact $requestContact, ?\Registrar_Domain_Contact $originalContact): void
    {
        $contact = $whois->getContactRegistrar();
        // ClientFence core patch (CF-571): a registrar may return the same request contact, which includes profile defaults.
        if ($contact !== null && ($contact->getEmail() ?? '') !== '' && !$whois->getContactRefreshFailed()
            && ($contact !== $requestContact || $contact != $originalContact)) {
            $model->contact_first_name = $contact->getFirstName();
            $model->contact_last_name = $contact->getLastName();
            $model->contact_email = $contact->getEmail();
            $model->contact_company = $contact->getCompany();
            $model->contact_address1 = $contact->getAddress1();
            $model->contact_address2 = $contact->getAddress2();
            $model->contact_country = $contact->getCountry();
            $model->contact_city = $contact->getCity();
            $model->contact_state = $contact->getState();
            $model->contact_postcode = $contact->getZip();
            $model->contact_phone_cc = $contact->getTelCc();
            $model->contact_phone = $contact->getTel();
        }

        // ClientFence core patch (CF-565): the sync notice explains why the stored contact remains after a lookup failure.
        $model->sync_error = $whois->getContactRefreshFailed()
            ? __trans('Contacts could not be refreshed from the registrar; the last known contact was kept.')
            : null;

        if ($whois->getFields() !== []) {
            $config = $this->di['mod_service']('order')->getConfig($order);
            $fields = $config['domain_fields'] ?? [];
            $config['domain_fields'] = array_replace($fields, $whois->getFields());
            if ($config['domain_fields'] !== $fields) {
                // Keep synced registrant details out of the staff config audit log.
                $order->config = json_encode($config, JSON_THROW_ON_ERROR);
                $order->updated_at = $model->updated_at;
                $this->di['db']->store($order);
            }
        }
    }

    /**
     * ClientFence core patch: where a tracked transfer stands (DomainSync.php); null when the registrar cannot tell.
     *
     * @return array{status: string, message: string}|null
     */
    public function transferStatus(\Model_ServiceDomain $model): ?array
    {
        [$domain, $adapter] = $this->_getD($model);

        return $adapter instanceof \Registrar_TransferStatus ? $adapter->getTransferStatus($domain) : null;
    }

    /** ClientFence core patch: sends a failed or stuck transfer again (DomainSync::retryTransfer()). A registration too (CF-903). */
    public function transferAgain(\Model_ServiceDomain $model): void
    {
        [$domain, $adapter, $order] = $this->_getD($model);
        $registration = ($this->di['mod_service']('order')->getConfig($order)['action'] ?? '') === 'register';
        if (($registration ? $adapter->registerDomain($domain) : $adapter->transferDomain($domain)) === false) {
            throw new \Registrar_Exception('The registrar did not accept the domain request.');
        }
    }

    public function synchronizeDomain(\Model_ServiceDomain $model, bool $syncDueDate = true): void
    {
        $order = $this->di['mod_service']('order')->getServiceOrder($model);
        if (!$order instanceof \Model_ClientOrder) {
            throw new \ClientFence\Exception('Domain order not found');
        }

        $this->syncWhois($model, $order, $syncDueDate);
    }

    // ClientFence core patch: saved defaults and registrar updates recognize the same internationalized nameservers.
    private static function nameserverHost($value): string
    {
        $host = trim((string) $value);
        $ascii = $host === '' ? '' : (string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return preg_match('/[a-z0-9]/i', $ascii) === 1 ? $ascii : '';
    }

    private static function requireNameservers(array $nameservers): void
    {
        if (count(array_filter($nameservers, fn ($ns): bool => self::nameserverHost($ns) !== '')) < 2) {
            throw new \ClientFence\InformationException('At least two name servers are required.');
        }
    }

    /** ClientFence core patch (CF-871): the filled nameserver fields moved up over emptied ones: a registrar module may send none without an ns1. */
    private static function filledNameservers(array $nameservers): array
    {
        return array_values(array_filter(array_map(static fn ($ns): string => trim((string) $ns), $nameservers), static fn (string $ns): bool => $ns !== ''));
    }

    public function updateNameservers(\Model_ServiceDomain $model, $data): bool
    {
        if (!isset($data['ns1'])) {
            throw new \ClientFence\InformationException('Nameserver 1 is required');
        }
        if (!isset($data['ns2'])) {
            throw new \ClientFence\InformationException('Nameserver 2 is required');
        }
        // ClientFence core patch: blank fields do not count (registrars drop them): at least two nameservers, in any of the five fields;
        // a host's ASCII form (an IDN one converted) has a letter or digit, so blank-looking characters do not count either.
        $given = [$data['ns1'], $data['ns2'], $data['ns3'] ?? null, $data['ns4'] ?? null, $data['ns5'] ?? null];
        self::requireNameservers($given);
        [$ns1, $ns2, $ns3, $ns4, $ns5] = array_pad(self::filledNameservers($given), 5, null);

        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $domain->setNs1($ns1);
        $domain->setNs2($ns2);
        $domain->setNs3($ns3);
        $domain->setNs4($ns4);
        $domain->setNs5($ns5);
        if ($this->requested($model, $adapter, 'nameservers', ['ns1' => $ns1, 'ns2' => $ns2, 'ns3' => $ns3, 'ns4' => $ns4, 'ns5' => $ns5])) {
            return true;
        }
        $adapter->modifyNs($domain);

        $model->ns1 = $ns1;
        $model->ns2 = $ns2;
        $model->ns3 = $ns3;
        $model->ns4 = $ns4;
        $model->ns5 = $ns5;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Updated domain #%s nameservers', $id);

        return true;
    }

    public function updateContacts(\Model_ServiceDomain $model, $data): bool
    {
        $required = [
            'contact' => 'Required field contact is missing',
        ];
        $this->di['validator']->checkRequiredParamsForArray($required, $data);

        $contact = $data['contact'];

        $required = [
            'first_name' => 'Required field first_name is missing',
            'last_name' => 'Required field last_name is missing',
            'email' => 'Required field email is missing',
            'address1' => 'Required field address1 is missing',
            'country' => 'Required field country is missing',
            'city' => 'Required field city is missing',
            'state' => 'Required field state is missing',
            'postcode' => 'Required field postcode is missing',
            'phone_cc' => 'Required field phone_cc is missing',
            'phone' => 'Required field phone is missing',
        ];
        $this->di['validator']->checkRequiredParamsForArray($required, $contact);

        $model->contact_first_name = $contact['first_name'];
        $model->contact_last_name = $contact['last_name'];
        $model->contact_email = $contact['email'];
        // ClientFence core patch: company and address2 are optional, so leaving them out no longer logs a PHP warning.
        $model->contact_company = $contact['company'] ?? null;
        $model->contact_address1 = $contact['address1'];
        $model->contact_address2 = $contact['address2'] ?? null;
        $model->contact_country = $contact['country'];
        $model->contact_city = $contact['city'];
        $model->contact_state = $contact['state'];
        $model->contact_postcode = $contact['postcode'];
        $model->contact_phone_cc = $contact['phone_cc'];
        $model->contact_phone = $contact['phone'];

        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $values = [];
        foreach (['first_name', 'last_name', 'email', 'company', 'address1', 'address2', 'country', 'city', 'state', 'postcode', 'phone_cc', 'phone'] as $field) {
            $values['contact_' . $field] = $model->{'contact_' . $field};
        }
        if ($this->requested($model, $adapter, 'contacts', $values)) {
            return true;
        }
        $adapter->modifyContact($domain);

        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Updated domain #%s WHOIS details', $id);

        return true;
    }

    /** @return string|array{code: string, emailed: bool} */
    public function getTransferCode(\Model_ServiceDomain $model, bool $details = false)
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        if ($this->requested($model, $adapter, 'transfer_code')) {
            return $details ? ['code' => '', 'emailed' => false] : '';
        }

        $code = $adapter->getEpp($domain);
        // ClientFence core patch: show the same support message when a registrar returns no transfer code.
        if ($code === '') {
            throw new \Registrar_Exception('The transfer code could not be retrieved automatically. Please contact support to receive it.');
        }

        $emailed = $code === \Registrar_AdapterAbstract::EPP_EMAILED;
        if ($details) {
            return ['code' => $emailed ? '' : $code, 'emailed' => $emailed];
        }

        return $emailed ? __trans('The registrar has emailed the transfer code to the domain contact.') : $code;
    }

    public function lock(\Model_ServiceDomain $model): bool
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        if ($this->requested($model, $adapter, 'lock', ['locked' => true])) {
            return true;
        }
        $epp = $adapter->lock($domain);

        $model->locked = true;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Locking domain #%s', $id);

        return true;
    }

    public function unlock(\Model_ServiceDomain $model): bool
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        if ($this->requested($model, $adapter, 'lock', ['locked' => false])) {
            return true;
        }
        $epp = $adapter->unlock($domain);

        $model->locked = false;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Unlocking domain #%s', $id);

        return true;
    }

    public function enablePrivacyProtection(\Model_ServiceDomain $model): bool
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        if ($this->requested($model, $adapter, 'privacy', ['privacy' => true])) {
            return true;
        }
        $adapter->enablePrivacyProtection($domain);

        $model->privacy = true;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Enabled privacy protection of #%s domain', $id);

        return true;
    }

    public function disablePrivacyProtection(\Model_ServiceDomain $model): bool
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        if ($this->requested($model, $adapter, 'privacy', ['privacy' => false])) {
            return true;
        }
        $adapter->disablePrivacyProtection($domain);

        $model->privacy = false;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Disabled privacy protection of #%s domain', $id);

        return true;
    }

    /**
     * ClientFence core patch: the Email registrar asks staff in the domain's one support ticket instead of
     * sending mail (DomainTickets.php); true when it did, and the stored values wait until staff mark it done.
     */
    private function requested(\Model_ServiceDomain $model, object $adapter, string $action, array $values = []): bool
    {
        if (!$adapter instanceof \Registrar_Adapter_Email) {
            return false;
        }
        DomainTickets::request($this->di, $model, $action, $values);

        return true;
    }

    /** ClientFence core patch: staff mark the Email registrar's requests done from the admin domain page (DomainTickets.php). */
    public function requestsDone(\Model_ServiceDomain $model, \Model_Admin $admin, array $data): bool
    {
        $text = static fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;
        DomainTickets::done($this->di, $model, $admin, $text('transfer_code'), $text('expires_at'));

        return true;
    }

    public function canBeTransferred(\Model_Tld $model, $sld)
    {
        if (empty($sld)) {
            throw new \ClientFence\InformationException('Domain name is invalid');
        }

        if (!$model->allow_transfer) {
            throw new \ClientFence\InformationException('Domain cannot be transferred', null, 403);
        }

        if ($this->waitsAtRegistrar($model, (string) $sld)) {
            return false;
        }

        // @adapterAction
        $domain = new \Registrar_Domain();
        $domain->setTld($model->tld);
        $domain->setSld($sld);

        $tldRegistrar = $this->di['db']->getExistingModelById('TldRegistrar', $model->tld_registrar_id, 'Registrar not found');
        $this->registrarValidateConfiguration($tldRegistrar);
        $adapter = $this->registrarGetRegistrarAdapter($tldRegistrar);

        return $adapter->isDomaincanBeTransferred($domain);
    }

    /** ClientFence: a registration or transfer of the name waits here; registrars still list the name as free (.it at Openprovider). */
    private function waitsAtRegistrar(\Model_Tld $tld, string $sld): bool
    {
        $waiting = $this->di['dbal']->fetchFirstColumn("SELECT d.sld FROM service_domain d JOIN client_order o ON o.service_id = d.id AND o.service_type = 'domain'
            WHERE d.sld = ? AND d.tld = ? AND d.action = ? AND o.status IN ('active', 'suspended')", [$sld, $tld->tld, DomainSync::PENDING]);

        // The database reads "cafe" and "café" as one name.
        return in_array(mb_strtolower($sld), array_map(mb_strtolower(...), $waiting), true);
    }

    public function isDomainAvailable(\Model_Tld $model, $sld)
    {
        if (empty($sld)) {
            throw new \ClientFence\InformationException('Domain name is invalid');
        }

        $validator = $this->di['validator'];
        if (!$validator->isSldValid($sld)) {
            throw new \ClientFence\InformationException('Domain name :domain is invalid', [':domain' => $sld]);
        }

        if (!$model->allow_register) {
            throw new \ClientFence\InformationException('Domain cannot be registered', null, 403);
        }

        if ($this->waitsAtRegistrar($model, (string) $sld)) {
            return false;
        }

        // @adapterAction
        $domain = new \Registrar_Domain();
        $domain->setTld($model->tld);
        $domain->setSld($sld);

        $tldRegistrar = $this->di['db']->getExistingModelById('TldRegistrar', $model->tld_registrar_id, 'Registrar not found');
        $this->registrarValidateConfiguration($tldRegistrar);
        $adapter = $this->registrarGetRegistrarAdapter($tldRegistrar);

        return $adapter->isDomainAvailable($domain);
    }

    public function syncExpirationDate(\Model_ServiceDomain $model, bool $saveContact = false): void
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);

        // ClientFence core patch: daily and monthly checks use the same due date rule as a staff sync.
        $days = DomainSync::prepareDueSync($this->di, $model, $domain, $adapter);
        $requestContact = $domain->getContactRegistrar();
        $originalContact = $requestContact === null ? null : clone $requestContact;
        $whois = $adapter->getDomainDetails($domain);

        $expiresAt = $this->formatRegistrarTimestamp($whois->getExpirationTime());
        if ($expiresAt !== null) {
            $model->expires_at = $expiresAt;
        }
        // ClientFence core patch: an expiry sync that works clears the daily sync's last error (DomainSync.php).
        $model->sync_error = null;
        if ($saveContact) {
            $order = $this->di['mod_service']('order')->getServiceOrder($model);
            if ($order instanceof \Model_ClientOrder) {
                $model->updated_at = date('Y-m-d H:i:s');
                $this->saveRegistrarContact($model, $order, $whois, $requestContact, $originalContact);
            }
        }

        $this->di['db']->store($model);
        if ($days !== null && $expiresAt !== null) {
            DomainSync::syncDueDate($this->di, $model, $days);
        }
    }

    public function toApiArray(\Model_ServiceDomain $model, $deep = false, $identity = null): array
    {
        $orderService = $this->di['mod_service']('order');
        $order = $orderService->getServiceOrder($model);
        $data = [
            'domain' => $model->sld . $model->tld,
            'sld' => $model->sld,
            'tld' => $model->tld,
            'ns1' => $model->ns1,
            'ns2' => $model->ns2,
            'ns3' => $model->ns3,
            'ns4' => $model->ns4,
            'ns5' => $model->ns5,
            'period' => $model->period,
            'privacy' => $model->privacy,
            // ClientFence core patch (CF-240): with the company contact on, the client's Contact tab says the form is the owner (registrant) contact.
            'company_contact' => (string) $this->di['mod_service']('system')->getParamValue(self::USE_CLIENT_DETAILS, '1') === '0',
            'locked' => $model->locked,
            'registered_at' => $model->registered_at,
            'expires_at' => $model->expires_at,
            'synced_at' => $model->synced_at,
            // ClientFence core patch: a tracked transfer (DomainSync.php): null, pending or failed.
            'transfer_status' => match ($model->action) {
                DomainSync::PENDING => 'pending',
                DomainSync::FAILED => 'failed',
                default => null,
            },
            'registration' => $order instanceof \Model_ClientOrder && ($orderService->getConfig($order)['action'] ?? '') === 'register',
            'contact' => [
                'first_name' => $model->contact_first_name,
                'last_name' => $model->contact_last_name,
                'email' => $model->contact_email,
                'company' => $model->contact_company,
                'address1' => $model->contact_address1,
                'address2' => $model->contact_address2,
                'country' => $model->contact_country,
                'city' => $model->contact_city,
                'state' => $model->contact_state,
                'postcode' => $model->contact_postcode,
                'phone_cc' => $model->contact_phone_cc,
                'phone' => $model->contact_phone,
            ],
        ];

        // ClientFence core patch: the Email registrar's requests waiting for staff, and the transfer code staff gave (DomainTickets.php).
        $tldRegistrar = $this->di['db']->load('TldRegistrar', $model->tld_registrar_id);
        $data['ticket_mode'] = $tldRegistrar instanceof \Model_TldRegistrar && $tldRegistrar->registrar === 'Email';
        if ($data['ticket_mode']) {
            $data['requests'] = DomainTickets::pending($this->di, $model);
            $data['transfer_code'] = $model->transfer_code;
        }
        // ClientFence core patch: the actions the registrar cannot do, shown as disabled buttons (getUnsupportedActions).
        $data['unsupported_actions'] = [];
        if ($tldRegistrar instanceof \Model_TldRegistrar) {
            try {
                $data['unsupported_actions'] = $this->registrarGetRegistrarAdapterClassName($tldRegistrar)::getUnsupportedActions();
            } catch (\ClientFence\InformationException) {
                // The registrar's module is off: its actions fail on their own, the page must still open.
            }
        }

        if ($identity instanceof \Model_Admin) {
            $data['transfer_code'] = $model->transfer_code;
            // ClientFence core patch: the daily sync's last error for this domain (DomainSync.php).
            $data['sync_error'] = $model->sync_error;

            $data['registrar'] = $tldRegistrar instanceof \Model_TldRegistrar ? $tldRegistrar->name : null;
            // ClientFence core patch (CF-241): the Registrar select of the admin domain page (staff with manage_domains, not only manage_registrars).
            $data['registrar_id'] = $tldRegistrar instanceof \Model_TldRegistrar ? (int) $tldRegistrar->id : null;
            $data['registrars'] = $this->registrarGetPairs();
            $data['domain_fields'] = $this->tldDomainFields($model);
            $data['transfer_fields'] = $this->tldDomainFields($model, 'transfer');
        }

        return $data;
    }

    private function _getTuple($data): array
    {
        $action = $data['action'];
        [$sld, $tld] = [null, null];

        if ($action == 'owndomain') {
            $sld = $data['owndomain_sld'];
            $tld = str_contains((string) $data['domain']['owndomain_tld'], '.') ? $data['domain']['owndomain_tld'] : '.' . $data['domain']['owndomain_tld'];
        }

        if ($action == 'transfer') {
            $sld = $data['transfer_sld'];
            $tld = $data['transfer_tld'];
        }

        if ($action == 'register') {
            $sld = $data['register_sld'];
            $tld = $data['register_tld'];
        }

        return [$sld, $tld];
    }

    protected function _getD(\Model_ServiceDomain $model): array
    {
        $orderService = $this->di['mod_service']('order');
        $order = $orderService->getServiceOrder($model);

        $tldRegistrar = $this->di['db']->load('TldRegistrar', $model->tld_registrar_id);
        // ClientFence core patch: a domain without a registrar record stopped every domain action with a type error.
        if (!$tldRegistrar instanceof \Model_TldRegistrar) {
            throw new \ClientFence\InformationException('This domain has no registrar. Choose one in the Registrar field of the domain first.');
        }

        if ($order instanceof \Model_ClientOrder) {
            $adapter = $this->registrarGetRegistrarAdapter($tldRegistrar, $order);
        } else {
            $adapter = $this->registrarGetRegistrarAdapter($tldRegistrar);
        }

        $d = new \Registrar_Domain();
        if ($order instanceof \Model_ClientOrder) {
            $d->setFields($orderService->getConfig($order)['domain_fields'] ?? []);
        }

        $d->setLocked($model->locked);
        $d->setNs1($model->ns1);
        $d->setNs2($model->ns2);
        $d->setNs3($model->ns3);
        $d->setNs4($model->ns4);
        $d->setNs5($model->ns5);

        // merge info with current profile
        $client = $this->di['db']->load('Client', $model->client_id)
            ?? throw new \ClientFence\Exception('Client not found');

        // Either side can be null, so coalesce to '' for the registrar adapters.
        $email = (string) (empty($model->contact_email) ? $client->email : $model->contact_email);
        $first_name = (string) (empty($model->contact_first_name) ? $client->first_name : $model->contact_first_name);
        $last_name = (string) (empty($model->contact_last_name) ? $client->last_name : $model->contact_last_name);
        $city = (string) (empty($model->contact_city) ? $client->city : $model->contact_city);
        $zip = (string) (empty($model->contact_postcode) ? $client->postcode : $model->contact_postcode);
        $country = (string) (empty($model->contact_country) ? $client->country : $model->contact_country);
        $state = (string) (empty($model->contact_state) ? $client->state : $model->contact_state);
        $phone = (string) (empty($model->contact_phone) ? $client->phone : $model->contact_phone);
        $phone_cc = (string) (empty($model->contact_phone_cc) ? $client->phone_cc : $model->contact_phone_cc);
        // ClientFence core patch (CF-1046): a saved contact can have a blank company even when the profile has one.
        $company = (string) (empty($model->contact_address1) ? $client->company : $model->contact_company);
        $address1 = (string) (empty($model->contact_address1) ? $client->address_1 : $model->contact_address1);
        // ClientFence core patch (CF-918): line 2 goes with line 1, so a line 2 the client cleared stays empty.
        $address2 = (string) (empty($model->contact_address1) ? $client->address_2 : $model->contact_address2);
        $birthday = !empty($client->birthday) ? $client->birthday : '';
        $company_number = !empty($client->company_number) ? $client->company_number : '';
        // ClientFence core patch (CF-383): the client's VAT number goes with the company (Openprovider sends it for a company owner).
        $vat_number = (string) ($client->company_vat ?? '');
        $document_nr = (string) ($this->di['mod_service']('client')->resolveDocumentNumber($client) ?? '');

        $contact = new \Registrar_Domain_Contact();
        $contact
            ->setEmail($email)
            ->setUsername($email)
            ->setPassword($this->di['tools']->generatePassword(10))
            ->setFirstname($first_name)
            ->setLastname($last_name)
            ->setCity($city)
            ->setZip($zip)
            ->setCountry($country)
            ->setState($state)
            ->setTel($phone)
            ->setTelCC($phone_cc)
            ->setCompany($company)
            ->setCompanyNumber($company_number)
            ->setVatNumber($vat_number)
            ->setAddress1($address1)
            ->setAddress2($address2)
            ->setFax($phone)
            ->setFaxCC($phone_cc)
            ->setBirthday($birthday)
            ->setDocumentNr($document_nr);

        // ClientFence core patch (CF-240): with "Use the client's details" off, admin, tech and billing are the default contact (as WHMCS).
        $roles = $this->defaultContact() ?? $contact;
        $d->setContactRegistrar($contact);
        $d->setContactAdmin($roles);
        $d->setContactTech($roles);
        $d->setContactBilling($roles);

        $d->setTld($model->tld);
        $d->setSld($model->sld);
        $d->setRegistrationPeriod($model->period);
        $d->setEpp($model->transfer_code);

        // ClientFence core patch (CF-1051): Custom uses today when the domain has no registration date.
        if ($model->registered_at) {
            $d->setRegistrationTime(strtotime($model->registered_at));
        }
        if ($model->expires_at) {
            $d->setExpirationTime(strtotime($model->expires_at));
        }

        return [$d, $adapter, $order];
    }

    /**
     * ClientFence core patch: the scheduled TLD price sync runs after the billing tasks (PriceSync::runIfDue()).
     */
    public static function onAfterAdminCronRun(\ClientFence\Event $event): void
    {
        $di = $event->getDi();
        try {
            PriceSync::runIfDue($di);
        } catch (\Throwable $e) {
            $di['logger']->error('The TLD price sync failed: %s', $e->getMessage());
        }
        // ClientFence core patch: the daily domain sync and the transfer check (DomainSync.php).
        try {
            DomainSync::runIfDue($di);
        } catch (\Throwable $e) {
            $di['logger']->error('The domain sync failed: %s', $e->getMessage());
        }
    }

    public static function onBeforeAdminCronRun(\ClientFence\Event $event): bool
    {
        try {
            $di = $event->getDi();
            // ClientFence core patch: the daily sync runs after the billing tasks instead (onAfterAdminCronRun()).
            if (!DomainSync::on($di, DomainSync::DAILY)) {
                $di['mod_service']('servicedomain')->batchSyncExpirationDates();
            }
        } catch (\Throwable $e) {
            error_log($e->getMessage());
        }

        return true;
    }

    public function batchSyncExpirationDates(): bool
    {
        // ClientFence core patch: with the daily sync on, one batch of it runs instead (DomainSync.php).
        if (DomainSync::on($this->di, DomainSync::DAILY)) {
            DomainSync::batch($this->di, 45);

            return true;
        }

        $key = 'servicedomain_last_sync';

        $ss = $this->di['mod_service']('system');
        $last_time = $ss->getParamValue($key);
        if ($last_time && (time() - strtotime((string) $last_time)) < 86400 * 30) {
            return false;
        }

        $list = $this->di['db']->find('ServiceDomain');

        $hadProgrammingError = false;
        foreach ($list as $domain) {
            try {
                $this->syncExpirationDate($domain);
            } catch (\Throwable $e) {
                $this->di['logger']->error(sprintf('Domain #%s synchronization failed: %s', $domain->id, $e->getMessage()));
                // ClientFence core patch (0.8.9 port): programming failures keep the batch eligible for retry.
                if ($e instanceof \Error) {
                    $hadProgrammingError = true;
                }
            }
        }

        if (!$hadProgrammingError) {
            $ss->setParamValue($key, date('Y-m-d H:i:s'));
        }

        $this->di['logger']->info('Executed action to synchronize domain expiration dates with registrar');

        return true;
    }

    public function tldCreate($data)
    {
        $data = $this->validateTldConfiguration($data);
        $normalizedTld = $this->normalizeTld($data['tld']);
        $registrar = $this->di['db']->getExistingModelById('TldRegistrar', $data['tld_registrar_id'], 'Registrar not found');
        $this->registrarValidateConfiguration($registrar);

        $model = $this->di['db']->dispense('Tld');
        $model->tld = $normalizedTld;
        $model->tld_registrar_id = $data['tld_registrar_id'];
        $model->price_registration = $data['price_registration'];
        $model->price_renew = $data['price_renew'];
        $model->price_transfer = $data['price_transfer'];
        $model->min_years = isset($data['min_years']) ? (int) $data['min_years'] : 1;
        $model->periods = array_key_exists('periods', $data) ? $data['periods'] : null;
        $model->allow_register = isset($data['allow_register']) ? (bool) $data['allow_register'] : true;
        $model->allow_transfer = isset($data['allow_transfer']) ? (bool) $data['allow_transfer'] : true;
        $model->require_transfer_code = isset($data['require_transfer_code']) && (bool) $data['require_transfer_code'];
        $model->active = isset($data['active']) ? (bool) $data['active'] : true;
        // ClientFence core patch: "Keep my price" (the TLD price import and sync leave it alone: PriceSync.php).
        $model->price_locked = !empty($data['price_locked']);
        $model->updated_at = date('Y-m-d H:i:s');
        $model->created_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Created new top level domain %s', $model->tld);

        return $id;
    }

    public function tldUpdate(\Model_Tld $model, $data): bool
    {
        $data = $this->validateTldConfiguration($data);
        $model->tld = $this->normalizeTld($model->tld);

        if (array_key_exists('tld_registrar_id', $data)) {
            $registrar = $this->di['db']->getExistingModelById('TldRegistrar', $data['tld_registrar_id'], 'Registrar not found');
            $this->registrarValidateConfiguration($registrar);
        }

        $model->tld_registrar_id = $data['tld_registrar_id'] ?? $model->tld_registrar_id;
        $model->price_registration = $data['price_registration'] ?? $model->price_registration;
        $model->price_renew = $data['price_renew'] ?? $model->price_renew;
        $model->price_transfer = $data['price_transfer'] ?? $model->price_transfer;
        $model->min_years = $data['min_years'] ?? $model->min_years;
        $model->periods = array_key_exists('periods', $data) ? $data['periods'] : $model->periods;
        $model->allow_register = $data['allow_register'] ?? $model->allow_register;
        $model->allow_transfer = $data['allow_transfer'] ?? $model->allow_transfer;
        $model->require_transfer_code = array_key_exists('require_transfer_code', $data) ? (bool) $data['require_transfer_code'] : $model->require_transfer_code;
        $model->active = $data['active'] ?? $model->active;
        // ClientFence core patch: "Keep my price" (PriceSync.php).
        if (array_key_exists('price_locked', $data)) {
            $model->price_locked = (bool) $data['price_locked'];
        }
        $model->updated_at = date('Y-m-d H:i:s');

        $this->di['db']->store($model);

        $this->di['logger']->info('Updated top level domain %s', $model->tld);

        return true;
    }

    private function validateTldConfiguration(array $data): array
    {
        foreach (['price_registration', 'price_renew', 'price_transfer'] as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            if (!is_numeric($data[$field])) {
                throw new \ClientFence\InformationException('Domain price must be a non-negative number');
            }

            $price = (float) $data[$field];
            if (!is_finite($price) || $price < 0) {
                throw new \ClientFence\InformationException('Domain price must be a non-negative number');
            }
            $data[$field] = $price;
        }

        if (array_key_exists('min_years', $data)) {
            $minimumYears = filter_var($data['min_years'], FILTER_VALIDATE_INT);
            if ($minimumYears === false || $minimumYears < 1) {
                throw new \ClientFence\InformationException('Minimum registration period must be a positive integer');
            }
            $data['min_years'] = $minimumYears;
        }

        if (array_key_exists('periods', $data)) {
            $data['periods'] = $this->normalizePeriods($data['periods']);
        }

        return $data;
    }

    /**
     * Normalize a raw comma-separated "periods" string into a sorted, deduplicated
     * comma-separated string of positive integers, or null when empty.
     */
    private function normalizePeriods(?string $periods): ?string
    {
        if ($periods === null || trim($periods) === '') {
            return null;
        }

        $years = array_filter(array_map(trim(...), explode(',', $periods)), fn ($year): bool => $year !== '');

        $normalized = [];
        foreach ($years as $year) {
            $value = filter_var($year, FILTER_VALIDATE_INT);
            if ($value === false || $value < 1) {
                throw new \ClientFence\InformationException('Registration periods must be a comma-separated list of positive integers');
            }
            $normalized[] = $value;
        }

        if ($normalized === []) {
            return null;
        }

        $normalized = array_unique($normalized);
        sort($normalized);

        return implode(',', $normalized);
    }

    /**
     * The allowed registration periods (in years), sorted ascending, or null when
     * this TLD has no explicit period list and any period from min_years upwards
     * is allowed.
     *
     * @return int[]|null
     */
    private function getTldPeriodsArray(\Model_Tld $tld): ?array
    {
        if (empty($tld->periods) || trim((string) $tld->periods) === '') {
            return null;
        }

        $years = array_unique(array_map(intval(...), explode(',', (string) $tld->periods)));
        sort($years);

        return $years;
    }

    public function tldGetSearchQuery($data): array
    {
        $query = 'SELECT * FROM tld';

        $hide_inactive = (bool) ($data['hide_inactive'] ?? false);
        $allow_register = $data['allow_register'] ?? null;
        $allow_transfer = $data['allow_transfer'] ?? null;

        $where = [];
        $bindings = [];

        if ($hide_inactive) {
            $where[] = 'active = 1';
        }

        if ($allow_register !== null) {
            $where[] = 'allow_register = 1';
        }

        if ($allow_transfer !== null) {
            $where[] = 'allow_transfer = 1';
        }

        // ClientFence core patch: the TLD list's search box.
        $search = trim((string) ($data['search'] ?? ''));
        if ($search !== '') {
            $where[] = 'tld LIKE :search';
            $bindings[':search'] = '%' . addcslashes(ltrim($search, '.'), '%_\\') . '%';
        }

        if (!empty($where)) {
            $query = $query . ' WHERE ' . implode(' AND ', $where);
        }

        $query .= ' ORDER BY id ASC';

        return [$query, $bindings];
    }

    public function tldFindAllActive()
    {
        return $this->di['db']->find('Tld', 'active = 1 ORDER by id ASC');
    }

    /**
     * ClientFence core patch (CF-139): the TLDs staff pin for the domain search (WHMCS Spotlight TLDs), in
     * their order; one taken off sale since drops out.
     *
     * @return list<string>
     */
    public function pinnedTlds(): array
    {
        $saved = json_decode((string) $this->di['mod_service']('system')->getParamValue(self::PINNED_TLDS, '[]'), true);
        $onSale = $this->di['db']->getAssoc('SELECT id, tld FROM tld WHERE active = 1 AND allow_register = 1');

        $visible = \ClientFence\Site::visible($this->di, 'tld');
        if ($visible !== null) {
            $onSale = array_intersect_key($onSale, array_flip($visible));
        }

        return array_slice(array_values(array_intersect(is_array($saved) ? $saved : [], $onSale)), 0, self::PINNED_MAX);
    }

    /** ClientFence core patch (CF-139): saves the pinned TLDs, up to 8 TLDs on sale (a list, or names separated by spaces or commas). */
    public function pinnedTldsUpdate(mixed $tlds): bool
    {
        $tlds = is_array($tlds) ? $tlds : preg_split('/[\s,]+/', (string) $tlds, -1, PREG_SPLIT_NO_EMPTY);
        $names = [];
        foreach ($tlds as $name) {
            $tld = is_string($name) ? $this->tldFindOneByTld($name) : null;
            if (!$tld instanceof \Model_Tld) {
                throw new \ClientFence\InformationException('TLD not found');
            }
            if (!$tld->active || !$tld->allow_register) {
                throw new \ClientFence\InformationException('Domain cannot be registered');
            }
            $names[$tld->tld] = $tld->tld;
        }
        if (count($names) > self::PINNED_MAX) {
            throw new \ClientFence\InformationException('Pin up to :count TLDs.', [':count' => self::PINNED_MAX]);
        }
        $this->di['mod_service']('system')->setParamValue(self::PINNED_TLDS, json_encode(array_values($names)));
        $this->di['logger']->info('Updated the pinned TLDs');

        return true;
    }

    /**
     * ClientFence core patch (CF-240): saves "Use the client's details" and the default contact for the admin, tech and billing
     * contacts (WHMCS Default Contact Details). Off needs the details registrars require.
     */
    public function defaultContactUpdate(array $data): bool
    {
        $useClient = \ClientFence\Tools::normalizeBoolean($data['use_client_details'] ?? true, true);
        $contact = [];
        foreach (self::DEFAULT_CONTACT_FIELDS as $field) {
            $contact[$field] = is_scalar($data[$field] ?? null) ? trim((string) $data[$field]) : '';
        }
        if (!$useClient) {
            $required = ['first_name' => __trans('First Name'), 'last_name' => __trans('Last Name'), 'email' => __trans('Email'), 'address1' => __trans('Address Line 1'),
                'city' => __trans('City'), 'postcode' => __trans('Zip'), 'country' => __trans('Country'), 'phone_cc' => __trans('Phone Country Code'), 'phone' => __trans('Phone Number')];
            foreach ($required as $field => $label) {
                if ($contact[$field] === '') {
                    throw new \ClientFence\InformationException("Enter :field for the default contact, or turn on Use the client's details.", [':field' => $label]);
                }
            }
            $this->di['tools']->validateAndSanitizeEmail($contact['email']);
            $contact['country'] = strtoupper($contact['country']);
            if (!\Symfony\Component\Intl\Countries::exists($contact['country'])) {
                throw new \ClientFence\InformationException('Invalid country code: :code', [':code' => $contact['country']]);
            }
            $contact['phone_cc'] = ltrim(\ClientFence\Tools::latinDigits($contact['phone_cc']), '+');
            if (preg_match('/^[0-9]{1,4}$/', $contact['phone_cc']) !== 1) {
                throw new \ClientFence\InformationException('The phone country code is not valid.');
            }
            $contact['phone'] = \ClientFence\Tools::validatePhoneNumber($contact['phone']);
        }
        $system = $this->di['mod_service']('system');
        foreach ($contact as $field => $value) {
            $system->setParamValue('servicedomain_contact_' . $field, $value);
        }
        // Last, so an order placed while this saves never reads the switch off with the contact half saved.
        $system->setParamValue(self::USE_CLIENT_DETAILS, $useClient ? '1' : '0');
        $this->di['logger']->info('Updated the default domain contact');

        return true;
    }

    /** ClientFence core patch (CF-240): the default contact for admin, tech and billing; null while "Use the client's details" is on. */
    private function defaultContact(): ?\Registrar_Domain_Contact
    {
        $system = $this->di['mod_service']('system');
        if ((string) $system->getParamValue(self::USE_CLIENT_DETAILS, '1') !== '0') {
            return null;
        }
        $v = [];
        foreach (self::DEFAULT_CONTACT_FIELDS as $field) {
            $v[$field] = (string) $system->getParamValue('servicedomain_contact_' . $field, '');
        }

        return (new \Registrar_Domain_Contact())
            ->setEmail($v['email'])->setUsername($v['email'])->setFirstName($v['first_name'])->setLastName($v['last_name'])
            ->setCompany($v['company'])->setAddress1($v['address1'])->setAddress2($v['address2'])->setCity($v['city'])->setState($v['state'])
            ->setZip($v['postcode'])->setCountry($v['country'])->setTelCc($v['phone_cc'])->setTel($v['phone'])->setFaxCc($v['phone_cc'])->setFax($v['phone']);
    }

    public function tldFindOneActiveById($id)
    {
        return $this->di['db']->findOne('Tld', 'id = :id AND active = 1 ORDER by id ASC', [':id' => $id]);
    }

    public function tldGetPairs()
    {
        return $this->di['db']->getAssoc('SELECT id, tld from tld WHERE active = 1 ORDER by id ASC');
    }

    public function tldAlreadyRegistered($tld): bool
    {
        return $this->tldFindOneByTld($tld) instanceof \Model_Tld;
    }

    public function tldRm(\Model_Tld $model): bool
    {
        $id = $model->id;
        $this->di['db']->trash($model);
        // ClientFence core patch: its fixed currency prices (Product/CurrencyPrices.php) go with it.
        \ClientFence\Mod\Product\CurrencyPrices::forgetIn($this->di, 'tld', (int) $id);
        $this->di['logger']->info('Deleted top level domain %s', $id);

        return true;
    }

    private function transferCodeRequired(\Model_Tld $tld): bool
    {
        return (bool) $tld->require_transfer_code || (\Registrar_Adapter_Nominet::ukStandardised() && str_ends_with(strtolower((string) $tld->tld), '.uk'));
    }

    public function tldToApiArray(\Model_Tld $model, $identity = null): array
    {
        $isAdmin = $identity instanceof \Model_Admin;
        $result = [
            'id' => $model->id,
            'tld' => $model->tld,
            'price_registration' => $model->price_registration,
            'price_renew' => $model->price_renew,
            'price_transfer' => $model->price_transfer,
            'active' => $model->active,
            'allow_register' => $model->allow_register,
            'allow_transfer' => $model->allow_transfer,
            // ClientFence core patch: order forms need the current transfer rule and staff edit the saved setting.
            'require_transfer_code' => $isAdmin ? (bool) $model->require_transfer_code : $this->transferCodeRequired($model),
            'min_years' => $model->min_years,
            'periods' => $this->getTldPeriodsArray($model),
            'domain_fields' => $this->tldDomainFields($model),
            'transfer_fields' => $this->tldDomainFields($model, 'transfer'),
        ];

        if ($isAdmin) {
            $tldRegistrar = $this->di['db']->load('TldRegistrar', $model->tld_registrar_id);

            $result['registrar'] = [
                'id' => $model->tld_registrar_id,
                'title' => $tldRegistrar instanceof \Model_TldRegistrar ? $tldRegistrar->name : null,
            ];
            // ClientFence core patch: "Keep my price" (PriceSync.php).
            $result['price_locked'] = (bool) $model->price_locked;
        }

        return $result;
    }

    /**
     * @return \Model_Tld|null
     */
    public function tldFindOneByTld($tld)
    {
        $normalizedTld = $this->normalizeTld($tld);
        $model = $this->di['db']->findOne('Tld', 'tld = ? ORDER by id ASC', [$normalizedTld]);
        if (!$model instanceof \Model_Tld) {
            $model = $this->di['db']->findOne('Tld', 'tld = ? ORDER by id ASC', [ltrim($normalizedTld, '.')]);
        }

        if (!$model instanceof \Model_Tld) {
            // Compatibility fallback for older rows containing whitespace,
            // mixed case, or a trailing dot.
            $model = $this->di['db']->findOne(
                'Tld',
                "LOWER(TRIM(TRAILING '.' FROM TRIM(tld))) IN (?, ?) ORDER by id ASC",
                [$normalizedTld, ltrim($normalizedTld, '.')],
            );
        }

        if ($model instanceof \Model_Tld) {
            // Keep legacy rows usable without performing an unexpected
            // database write during a read.
            $model->tld = $normalizedTld;
        }

        return $model;
    }

    /**
     * Convert a TLD or public suffix to the representation used throughout
     * FOSSBilling and registrar adapters.
     */
    public function normalizeTld(string $tld): string
    {
        $tld = trim($tld);
        $tld = trim($tld, '.');
        if ($tld === '') {
            throw new \ClientFence\InformationException('TLD is invalid.');
        }

        $asciiTld = idn_to_ascii($tld, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($asciiTld === false || strlen($asciiTld) > 253) {
            throw new \ClientFence\InformationException('TLD is invalid.');
        }

        foreach (explode('.', strtolower($asciiTld)) as $label) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
                throw new \ClientFence\InformationException('TLD is invalid.');
            }
        }

        return '.' . strtolower($asciiTld);
    }

    public function tldFindOneById($id)
    {
        $model = $this->di['db']->findOne('Tld', 'id = :id ORDER by id ASC', [':id' => $id]);
        if ($model instanceof \Model_Tld) {
            try {
                $model->tld = $this->normalizeTld($model->tld);
            } catch (\ClientFence\InformationException) {
                // Keep malformed legacy rows accessible to administrators.
            }
        }

        return $model;
    }

    public function registrarGetSearchQuery($data): array
    {
        $query = 'SELECT * FROM tld_registrar ORDER BY name ASC';
        $bindings = [];

        return [$query, $bindings];
    }

    /**
     * @return mixed[][]|string[]
     */
    public function registrarGetAvailable(): array
    {
        // ClientFence core patch: the columns, not two string literals, so installed registrars are left out.
        $query = 'SELECT registrar, MIN(name) FROM tld_registrar GROUP BY registrar';

        $exists = $this->di['db']->getAssoc($query);

        $adapters = [];

        $finder = new Finder();
        $finder->files()->in(Path::join(PATH_LIBRARY, 'Registrar', 'Adapter'))->name('*.php')->depth('== 0');
        foreach ($finder as $file) {
            $adapter = $file->getFilenameWithoutExtension();
            if (!array_key_exists($adapter, $exists)) {
                $adapters[] = $adapter;
            }
        }
        // ClientFence core patch: registrars shipped by active modules (Extension\Service::getModuleAdapterFiles()).
        foreach (array_keys($this->di['mod_service']('extension')->getModuleAdapterFiles('Registrar/Adapter')) as $adapter) {
            if (!array_key_exists($adapter, $exists) && !in_array($adapter, $adapters, true)) {
                $adapters[] = $adapter;
            }
        }

        return $adapters;
    }

    public function registrarGetPairs()
    {
        $query = 'SELECT tr.id, tr.name FROM tld_registrar tr ORDER BY tr.id DESC';

        return $this->di['db']->getAssoc($query);
    }

    public function registrarGetActiveRegistrar()
    {
        return $this->di['db']->findOne('TldRegistrar', 'config IS NOT NULL LIMIT 1');
    }

    public function registrarGetConfiguration(\Model_TldRegistrar $model): array
    {
        $config = json_decode($model->config ?? '', true) ?? [];
        // ClientFence core patch: secret fields are stored encrypted (SecretConfig); every reader gets them decrypted here.
        $config = is_array($config) ? SecretConfig::decryptMarkedValues($config, $this->di['crypt']) : $config;
        // ClientFence core patch: an older config's use_whois is the RDAP switch, so its form and a save keep it.
        if (is_array($config) && !array_key_exists('use_rdap', $config) && array_key_exists('use_whois', $config)) {
            $config['use_rdap'] = $config['use_whois'];
        }

        return $config;
    }

    public function registrarGetRegistrarAdapterConfig(\Model_TldRegistrar $model)
    {
        $class = $this->registrarGetRegistrarAdapterClassName($model);

        return call_user_func([$class, 'getConfig']);
    }

    private function registrarGetRegistrarAdapterClassName(\Model_TldRegistrar $model): string
    {
        $file = Path::join(PATH_LIBRARY, 'Registrar', 'Adapter', "{$model->registrar}.php");
        // ClientFence core patch: else a registrar shipped by an active module.
        if (!$this->filesystem->exists($file)) {
            $file = $this->di['mod_service']('extension')->getModuleAdapterFiles('Registrar/Adapter')[$model->registrar] ?? $file;
        }
        if (!$this->filesystem->exists($file)) {
            throw new \ClientFence\InformationException('Domain registrar :adapter was not found', [':adapter' => $model->registrar]);
        }

        $class = sprintf('Registrar_Adapter_%s', $model->registrar);
        if (!class_exists($class)) {
            require_once $file;
        }

        if (!class_exists($class)) {
            throw new \ClientFence\InformationException('Registrar :adapter was not found', [':adapter' => $class]);
        }

        return $class;
    }

    public function registrarGetRegistrarAdapter(\Model_TldRegistrar $r, ?\Model_ClientOrder $order = null)
    {
        $config = $this->registrarGetConfiguration($r);
        $class = $this->registrarGetRegistrarAdapterClassName($r);
        $registrar = new $class($config);
        if (!$registrar instanceof \Registrar_AdapterAbstract) {
            throw new \ClientFence\Exception('Registrar adapter :adapter should extend Registrar_AdapterAbstract', [':adapter' => $class]);
        }

        $registrar->setLog($this->di['logger']);

        if ($order) {
            $registrar->setOrder($order);
        }

        if (isset($r->test_mode) && $r->test_mode) {
            $registrar->enableTestMode();
        }

        return $registrar;
    }

    public function registrarValidateConfiguration(\Model_TldRegistrar $model): void
    {
        $configuration = $this->registrarGetConfiguration($model);
        $adapterConfiguration = $this->registrarGetRegistrarAdapterConfig($model);

        foreach ($adapterConfiguration['form'] ?? [] as $field => $element) {
            $options = $element[1] ?? [];
            $required = isset($options['required']) && $options['required'] !== false && $options['required'] !== 'false';

            if (isset($options['required_when']) && is_array($options['required_when'])) {
                $required = true;
                foreach ($options['required_when'] as $modelField => $expectedValue) {
                    if ($model->{$modelField} != $expectedValue) {
                        $required = false;

                        break;
                    }
                }
            }

            $value = $configuration[$field] ?? null;
            if ($required && ($value === null || $value === '' || $value === [])) {
                // ClientFence core patch: a registrar error, so clients and guests are not told which registrar this is.
                throw new \Registrar_Exception(':registrar is missing required configuration: :field', [':registrar' => $model->name ?: $model->registrar, ':field' => $options['label'] ?? $field]);
            }
        }
    }

    public function registrarCreate($code): bool
    {
        $model = $this->di['db']->dispense('TldRegistrar');
        $model->name = $code;
        $model->registrar = $code;
        $model->test_mode = 0;

        $this->di['db']->store($model);

        $this->di['logger']->info('Installed new domain registrar %s', $code);

        return true;
    }

    public function registrarCopy(\Model_TldRegistrar $model)
    {
        $new = $this->di['db']->dispense('TldRegistrar');
        $new->name = $model->name . ' (Copy)';
        $new->registrar = $model->registrar;
        $new->test_mode = $model->test_mode;

        $id = $this->di['db']->store($new);

        $this->di['logger']->info('Copied domain registrar %s', $model->registrar);

        return $id;
    }

    public function registrarUpdate(\Model_TldRegistrar $model, $data): bool
    {
        $model->name = $data['title'] ?? $model->name;
        $model->test_mode = $data['test_mode'] ?? $model->test_mode;
        if (isset($data['config']) && is_array($data['config'])) {
            $existingConfiguration = $this->registrarGetConfiguration($model);
            $configuration = $existingConfiguration;
            $adapterConfiguration = $this->registrarGetRegistrarAdapterConfig($model);
            $secretFields = $this->resolveRegistrarSecretFields($model, $adapterConfiguration);
            foreach ($data['config'] as $key => $value) {
                $configuration[$key] = in_array($key, $secretFields, true)
                    ? $this->normalizeRegistrarSecretValue($key, $value, $existingConfiguration[$key] ?? null, $model)
                    : $value;
            }

            foreach ($adapterConfiguration['form'] ?? [] as $field => $element) {
                $options = $element[1] ?? [];
                if (!array_key_exists($field, $configuration) && array_key_exists('default', $options)) {
                    $configuration[$field] = $options['default'];
                }
            }

            // ClientFence core patch: the registrar's secret fields are encrypted at rest.
            $model->config = json_encode(SecretConfig::encryptSecretFields($configuration, $secretFields, $this->di['crypt']), JSON_THROW_ON_ERROR);
            $this->registrarValidateConfiguration($model);
        }

        $this->di['db']->store($model);

        $this->di['logger']->info('Updated domain registrar %s configuration', $model->registrar);

        return true;
    }

    /**
     * Returns the value to store for a secret registrar config field. Blank,
     * whitespace-only or {@see REGISTRAR_CREDENTIAL_KEEP_SENTINEL} inputs preserve
     * the existing value; everything else replaces it. A successful rotation is
     * logged (the value itself is never logged).
     */
    private function normalizeRegistrarSecretValue(string $field, mixed $incoming, mixed $existing, \Model_TldRegistrar $model): mixed
    {
        if ($incoming === null || !is_scalar($incoming)) {
            return $existing;
        }

        $incoming = (string) $incoming;

        if (trim($incoming) === '' || $incoming === self::REGISTRAR_CREDENTIAL_KEEP_SENTINEL) {
            return $existing;
        }

        if ($incoming !== $existing) {
            $adminId = $this->di['loggedin_admin']->id ?? 'unknown';
            $this->di['logger']->info('Rotated {field} for domain registrar {registrar_id} by admin {admin_id}', ['field' => $field, 'registrar_id' => (string) $model->id, 'admin_id' => (string) $adminId]);
        }

        return $incoming;
    }

    public function registrarRm(\Model_TldRegistrar $model): bool
    {
        $domains = $this->di['db']->find('ServiceDomain', 'tld_registrar_id = :registrar_id AND ' . self::HAS_ORDER, [':registrar_id' => $model->id]);
        $count = \ClientFence\Tools::safeCount($domains);

        if ($count > 0) {
            throw new \ClientFence\InformationException('Registrar is used by :count: domains', [':count:' => $count], 707);
        }

        $tlds = $this->di['db']->find('Tld', 'tld_registrar_id = :registrar_id', [':registrar_id' => $model->id]);
        $count = \ClientFence\Tools::safeCount($tlds);

        if ($count > 0) {
            throw new \ClientFence\InformationException('Registrar is used by :count: TLDs', [':count:' => $count], 707);
        }

        $name = $model->name;
        // ClientFence core patch: its price list costs and fetch state go with it.
        PriceSync::forget($this->di, (int) $model->id);

        $this->di['db']->trash($model);

        $this->di['logger']->info('Removed domain registrar %s', $name);

        return true;
    }

    public function registrarToApiArray(\Model_TldRegistrar $model): array
    {
        $c = $this->registrarGetRegistrarAdapterConfig($model);

        $config = $this->registrarGetConfiguration($model);
        $secretFields = $this->resolveRegistrarSecretFields($model, $c);
        foreach ($secretFields as $field) {
            $value = $config[$field] ?? null;
            $config[$field] = null;
            $config[$field . '_set'] = $value !== null && $value !== '';
        }

        return [
            'id' => $model->id,
            'title' => $model->name,
            // ClientFence core patch: the adapter name, so the page can hide the connection test for Custom and Email.
            'registrar' => $model->registrar,
            'label' => $c['label'],
            'config' => $config,
            'secret_fields' => $secretFields,
            'form' => $c['form'],
            'test_mode' => $model->test_mode,
        ];
    }

    /**
     * ClientFence core patch: the secret fields of a registrar, for the migration that encrypts stored ones (UpdatePatcher patch132).
     *
     * @return string[]
     */
    public function registrarGetSecretFields(\Model_TldRegistrar $model): array
    {
        return $this->resolveRegistrarSecretFields($model, $this->registrarGetRegistrarAdapterConfig($model));
    }

    /**
     * Config field names for this registrar's adapter whose stored values must
     * be hidden in the API and admin UI: the adapter's own declared secrets
     * plus any form field marked `'secret' => true`. Takes the already-resolved
     * {@see registrarGetRegistrarAdapterConfig()} output so callers that need
     * it anyway don't fetch it twice.
     *
     * @return string[]
     */
    private function resolveRegistrarSecretFields(\Model_TldRegistrar $model, array $adapterConfiguration): array
    {
        $secrets = [];

        try {
            $class = $this->registrarGetRegistrarAdapterClassName($model);
            if (is_callable($class . '::getSecretFields')) {
                $declared = $class::getSecretFields();
                $secrets = array_merge($secrets, $declared);
            }
        } catch (\Throwable) {
            // Registrar adapter could not be resolved; fall back to the form's own 'secret' flags below.
        }

        $form = $adapterConfiguration['form'] ?? [];
        if (is_array($form)) {
            foreach ($form as $name => $element) {
                $options = $element[1] ?? [];
                // ClientFence core patch: a password field is a secret even when the adapter does not list it.
                if (!empty($options['secret']) || ($element[0] ?? null) === 'password') {
                    $secrets[] = (string) $name;
                }
            }
        }

        return array_values(array_unique($secrets));
    }

    public function updateDomain(\Model_ServiceDomain $s, $data): bool
    {
        // ClientFence core patch (CF-855): nameservers corrected before a retry are checked before anything is saved. Only changed ones: a transfer may have none.
        $posted = array_filter(
            array_intersect_key($data, array_flip(['ns1', 'ns2', 'ns3', 'ns4', 'ns5'])),
            static fn ($ns, string $key): bool => (string) $ns !== (string) $s->{$key},
            ARRAY_FILTER_USE_BOTH
        );
        if ($posted !== []) {
            self::requireNameservers($posted + ['ns1' => $s->ns1, 'ns2' => $s->ns2, 'ns3' => $s->ns3, 'ns4' => $s->ns4, 'ns5' => $s->ns5]);
            foreach ($posted as $ns) {
                if (trim((string) $ns) !== '' && filter_var(self::nameserverHost($ns), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                    throw new \ClientFence\InformationException('Invalid nameserver hostname');
                }
            }
            $keys = ['ns1', 'ns2', 'ns3', 'ns4', 'ns5'];
            $data = array_combine($keys, array_pad(self::filledNameservers(array_map(static fn (string $key) => $posted[$key] ?? $s->{$key}, $keys)), 5, '')) + $data;
        }

        // ClientFence core patch (CF-241): staff change the domain's registrar (as WHMCS): the record only, no registrar call.
        // Checked before anything is saved; the old registrar's state (sync error, tracked transfer) goes with it.
        $note = null;
        if (!empty($data['tld_registrar_id']) && (int) $data['tld_registrar_id'] !== (int) $s->tld_registrar_id) {
            $new = $this->di['db']->getExistingModelById('TldRegistrar', $data['tld_registrar_id'], 'Registrar not found');
            $this->registrarValidateConfiguration($new);
            $old = $s->tld_registrar_id ? $this->di['db']->load('TldRegistrar', $s->tld_registrar_id) : null;
            $s->tld_registrar_id = $new->id;
            $s->sync_error = null;
            if (in_array($s->action, [DomainSync::PENDING, DomainSync::FAILED], true)) {
                $s->action = null;
                $s->transfer_since = null;
            }
            $note = sprintf('Registrar changed from %s to %s.', $old instanceof \Model_TldRegistrar ? $old->name : '-', $new->name);
            // The form sent the old registrar's domain fields; the page reloads with the new one's.
            unset($data['domain_fields']);
        }

        $s->ns1 = $data['ns1'] ?? $s->ns1;
        $s->ns2 = $data['ns2'] ?? $s->ns2;
        $s->ns3 = $data['ns3'] ?? $s->ns3;
        $s->ns4 = $data['ns4'] ?? $s->ns4;
        $s->ns5 = $data['ns5'] ?? $s->ns5;

        $s->period = (int) ($data['period'] ?? $s->period);
        $s->privacy = (bool) ($data['privacy'] ?? $s->privacy);
        $s->locked = (bool) ($data['locked'] ?? $s->locked);
        $s->transfer_code = $data['transfer_code'] ?? $s->transfer_code;
        $s->updated_at = date('Y-m-d H:i:s');

        // ClientFence core patch: staff correct the registrar's domain fields, kept in the order config, before a retry.
        if (isset($data['domain_fields'])) {
            $orderService = $this->di['mod_service']('order');
            $order = $orderService->getServiceOrder($s);
            $config = $order instanceof \Model_ClientOrder ? $orderService->getConfig($order) : [];
            $action = $config['action'] ?? null;
            if (in_array($action, ['register', 'transfer'], true)) {
                $config['domain_fields'] = $this->checkDomainFields($s, $data['domain_fields'], $action, requireAnswers: !empty($config['domain_fields']));
                $orderService->updateOrderConfig($order, $config);
            }
        }

        $this->di['db']->store($s);

        $order = $note !== null ? $this->di['mod_service']('order')->getServiceOrder($s) : null;
        if ($order instanceof \Model_ClientOrder) {
            $orderService = $this->di['mod_service']('order');
            $orderService->saveStatusChange($order, $note);
            // A renewal mark holds the old registrar's expiry: at the new one it would pass a failed renewal as done.
            $orderService->updateOrderMeta($this->di['em']->getReference(\ClientFence\Mod\Order\Entity\Order::class, (int) $order->id), ['domain_renewal_expiry' => null, \ClientFence\Mod\Order\Service::META_RENEWAL_FROM => null]);
        }

        $this->di['logger']->info('Updated domain #%s without sending actions to server', $s->id);

        return true;
    }

    private function formatRegistrarTimestamp(mixed $timestamp): ?string
    {
        if (!is_numeric($timestamp) || (int) $timestamp <= 0) {
            return null;
        }

        return date('Y-m-d H:i:s', (int) $timestamp);
    }
}
