<?php

declare(strict_types=1);

/**
 * ClientFence: the hosting control panels the Servicehosting module works with.
 * A panel is a FOSSBilling server manager that ClientFence ships (in library/Server/Manager/) and declares here with the features its client pages offer, or that a
 * module brings (all()). The client and admin pages ask this class, never a panel directly: with a
 * panel switched off (or the module off) its features are gone and its server manager refuses to act.
 */

namespace ClientFence\Mod\Servicehosting\Panel;

use ClientFence\InformationException;
use ClientFence\RequestCache;

final class Panels
{
    /**
     * id => label, server manager (file name in library/Server/Manager/), its class, the optional
     * setting that switches it on, the features it offers and its options (module settings, off
     * by default, that only count while the panel is on).
     */
    public const PANELS = [
        'enhance' => [
            'label' => 'Enhance',
            'manager' => 'Enhance',
            'class' => 'Server_Manager_Enhance',
            'setting' => 'panel_enhance',
            'features' => ['usage', 'server', 'email', 'dns', 'backups'],
            'options' => ['enhance_global_webmail'],
        ],
        'openpanel' => [
            'label' => 'OpenPanel',
            'manager' => 'OpenPanel',
            'class' => 'Server_Manager_OpenPanel',
            'features' => ['usage'],
            'options' => [],
        ],
    ];

    public const HOSTING_STATUSES = ['active', 'suspended'];

    /**
     * Every panel: the built-in ones and those of modules. An onServicehostingPanels listener adds its own to the
     * others' ($event->setReturnValue(($event->getReturnValue() ?? []) + ['id' => [...]])); it cannot replace a
     * built-in one. Such a panel has no `setting`: it is on while its module is. Its class implements PanelManager;
     * without the `usage` feature it is a mail server (mailServer()), which says `suspended_mail` false when it may refuse
     * the mail of a suspended account.
     *
     * @return array<string, array{label: string, manager: string, class: string, features: list<string>, setting?: string, options?: list<string>, suspended_mail?: bool}>
     */
    public static function all(\Pimple\Container $di): array
    {
        return self::PANELS + RequestCache::remember($di, 'hosting.panels', static fn (): array => $di['events_manager']->fire(['event' => 'onServicehostingPanels', 'params' => []]) ?? []);
    }

    /** One panel; modules are asked only for one that is not built in. */
    private static function get(\Pimple\Container $di, string $panel): ?array
    {
        return self::PANELS[$panel] ?? self::all($di)[$panel] ?? null;
    }

    /** The first panel $is accepts; modules are asked only when it is not a built-in one. */
    private static function find(\Pimple\Container $di, callable $is): ?string
    {
        return array_key_first(array_filter(self::PANELS, $is) ?: array_filter(self::all($di), $is));
    }

    /**
     * The panels' setting keys (each panel's switch and its options): Extension\Service::setConfig()
     * keeps them when another form saves mod_servicehosting.
     *
     * @return list<string>
     */
    public static function settingKeys(): array
    {
        $keys = [];
        foreach (self::PANELS as $panel) {
            if (isset($panel['setting'])) {
                $keys = [...$keys, $panel['setting'], ...$panel['options']];
            }
        }

        return $keys;
    }

    /**
     * The panels' settings (Hosting Plans and Servers page), kept in mod_servicehosting.
     *
     * @return array<string, mixed>
     */
    private static function settings(\Pimple\Container $di): array
    {
        return $di['mod_config']('servicehosting');
    }

    public static function on(\Pimple\Container $di, string $panel): bool
    {
        $found = self::get($di, $panel);

        return $found !== null && (!isset($found['setting']) || (string) (self::settings($di)[$found['setting']] ?? '0') === '1');
    }

    /**
     * Whether one of a panel's options is on (and the panel with it).
     */
    public static function option(\Pimple\Container $di, string $panel, string $setting): bool
    {
        return in_array($setting, self::PANELS[$panel]['options'] ?? [], true) && self::on($di, $panel) && (string) (self::settings($di)[$setting] ?? '0') === '1';
    }

    /**
     * A panel with its switch on makes Hosting accounts visible to everyone.
     * Otherwise only clients with an account on a panel without a switch see it.
     */
    public static function anyOn(\Pimple\Container $di): bool
    {
        if (self::switchedOn($di)) {
            return true;
        }
        $clientId = (int) $di['session']->get('client_id');

        return $clientId > 0 && RequestCache::remember($di, 'hosting.client.' . $clientId, static fn (): bool => self::orders($di, $clientId, 'o.id', 'LIMIT 1') !== []);
    }

    private static function switchedOn(\Pimple\Container $di): bool
    {
        foreach (self::PANELS as $id => $panel) {
            if (isset($panel['setting']) && self::on($di, $id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The panel a server manager belongs to, or null when it is not one of ours.
     */
    public static function panelOf(\Pimple\Container $di, object $manager): ?string
    {
        return self::find($di, static fn (array $panel): bool => $manager instanceof PanelManager && $manager instanceof $panel['class']);
    }

    /** Whether a panel (null: none) is a mail server: it runs a domain's mailboxes and no website. */
    public static function mailServer(\Pimple\Container $di, ?string $panel): bool
    {
        return $panel !== null && !in_array('usage', self::get($di, $panel)['features'], true);
    }

    /** Whether a hosting server is a mail server: its nameservers are not for the clients' domains. */
    public static function onMailServer(\Pimple\Container $di, int $serverId): bool
    {
        return self::mailServer($di, self::panelNamed($di, (string) $di['dbal']->fetchOne('SELECT manager FROM service_hosting_server WHERE id = ?', [$serverId])));
    }

    /**
     * What a query of the hosting orders of a domain (service_hosting as `sh`, client_order as `co`) adds to leave out
     * those a new order of this client (0: not known yet) on this server may stand next to: a client may have one
     * website order and one on a mail server for a domain. Another client's order always counts.
     */
    public static function sameKindSql(\Pimple\Container $di, int $serverId, int $clientId): string
    {
        $managers = array_column(array_filter(self::all($di), static fn (string $id): bool => self::mailServer($di, $id), ARRAY_FILTER_USE_KEY), 'manager');
        if ($managers === []) {
            return '';
        }
        $list = implode(',', array_map($di['em']->getConnection()->quote(...), $managers));
        $mail = static fn (string $id): string => "(COALESCE((SELECT cf_s.manager FROM service_hosting_server cf_s WHERE cf_s.id = {$id}), '') IN ({$list}))";

        return " AND (co.client_id <> {$clientId} OR " . $mail('sh.service_hosting_server_id') . ' = ' . $mail((string) $serverId) . ')';
    }

    /** Whether a built-in panel offers a feature. */
    public static function supports(string $panel, string $feature): bool
    {
        return in_array($feature, self::PANELS[$panel]['features'] ?? [], true);
    }

    /**
     * One of the client's hosting orders with its server manager and account, for a panel feature.
     * The order ID comes from the browser, so it is looked up for that client only; the panel must
     * be on and offer the feature.
     *
     * @return array{order: array, panel: string, manager: PanelManager, account: \Server_Account}
     */
    public static function forClientOrder(\Pimple\Container $di, int $orderId, int $clientId, string $feature): array
    {
        $order = $di['em']->getConnection()->fetchAssociative(
            'SELECT id, client_id, product_id, status, service_id, service_type, title FROM client_order WHERE id = ? AND client_id = ? AND service_type = ?',
            [$orderId, $clientId, 'hosting']
        );
        if ($order === false || !in_array($order['status'], self::HOSTING_STATUSES, true) || empty($order['service_id'])) {
            throw new InformationException('Hosting account not found');
        }

        $found = self::forService($di, (int) $order['service_id'], $feature);
        if (!in_array($feature, self::orderFeatures($di, (int) $order['id'], $found['panel']), true)) {
            throw new InformationException('This hosting account does not offer this feature.');
        }

        return ['order' => $order] + $found;
    }

    /**
     * The client features one hosting order offers: its panel's (none when its server is not on one) and `login`
     * (the control panel sign-in). An extension's onServicehostingOrderFeatures listener (params `order_id`, `panel`,
     * `features`) may narrow it with $event->setReturnValue(list); it cannot add one. Staff pages do not ask.
     *
     * @return list<string>
     */
    public static function orderFeatures(\Pimple\Container $di, int $orderId, ?string $panel): array
    {
        // An order off any panel keeps every tab (each says it is unavailable), as before; forService() still refuses.
        $features = [...($panel === null ? array_values(array_unique(array_merge(...array_column(self::PANELS, 'features')))) : self::get($di, $panel)['features']), 'login'];
        $narrowed = $di['events_manager']->fire(['event' => 'onServicehostingOrderFeatures', 'params' => ['order_id' => $orderId, 'panel' => $panel, 'features' => $features]]);

        return is_array($narrowed) ? array_values(array_intersect($features, $narrowed)) : $features;
    }

    /**
     * The panel whose server manager is $manager (a service_hosting_server.manager), or null.
     */
    public static function panelNamed(\Pimple\Container $di, string $manager): ?string
    {
        return self::find($di, static fn (array $panel): bool => $panel['manager'] === $manager);
    }

    /**
     * The server manager and account of a hosting service, for a panel feature.
     *
     * @return array{panel: string, manager: PanelManager, account: \Server_Account}
     */
    public static function forService(\Pimple\Container $di, int $serviceId, string $feature): array
    {
        $model = $di['db']->load('ServiceHosting', $serviceId);
        if (!$model instanceof \Model_ServiceHosting || empty($model->id)) {
            throw new InformationException('Hosting account not found');
        }
        [$manager, $account] = $di['mod_service']('servicehosting')->_getAM($model);
        $panel = self::panelOf($di, $manager);
        if ($panel === null || !$manager instanceof PanelManager || !self::on($di, $panel) || !in_array($feature, self::get($di, $panel)['features'], true)) {
            throw new InformationException('This hosting account does not offer this feature.');
        }

        return ['panel' => $panel, 'manager' => $manager, 'account' => $account];
    }

    /**
     * The client's active and suspended hosting orders (no panel calls): the order title, the
     * domain, the hosting plan's name, when the order renews (null: never), whether the plan allows
     * email accounts (its email accounts limit is not 0), the order's features (orderFeatures()) and whether it is on a
     * mail server, and on one that takes new mail while the account is suspended (`suspended_mail`), and whether the
     * service is set to end on that date (`ending`). Which orders: orders().
     *
     * @return list<array{order_id: int, title: string, domain: string, plan: string, status: string, expires_at: ?string, ending: bool, email: bool, mail_server: bool, suspended_mail: bool, features: list<string>}>
     */
    public static function clientAccounts(\Pimple\Container $di, int $clientId): array
    {
        // ClientFence core patch (CF-1064): a service set to end at its period end does not renew on that date.
        $rows = self::orders($di, $clientId, "o.id, o.title, o.status, o.expires_at, EXISTS (SELECT 1 FROM client_order_meta m WHERE m.client_order_id = o.id AND m.name = 'cancel_at_period_end' AND m.value = '1') AS ending, CONCAT(COALESCE(h.sld, ''), COALESCE(h.tld, '')) AS domain, COALESCE(hp.name, '') AS plan, hp.max_pop, COALESCE(s.manager, '') AS manager", 'ORDER BY o.id');

        return array_map(static function (array $r) use ($di): array {
            $panel = self::panelNamed($di, (string) $r['manager']);
            $mailServer = self::mailServer($di, $panel);

            return ['order_id' => (int) $r['id'], 'title' => (string) $r['title'], 'domain' => (string) $r['domain'],
                'plan' => (string) $r['plan'], 'status' => (string) $r['status'], 'expires_at' => $r['expires_at'] !== null ? (string) $r['expires_at'] : null, 'ending' => (bool) $r['ending'],
                'email' => (string) $r['max_pop'] !== '0', 'mail_server' => $mailServer, 'suspended_mail' => $mailServer && (self::get($di, (string) $panel)['suspended_mail'] ?? true), 'features' => self::orderFeatures($di, (int) $r['id'], $panel)];
        }, $rows);
    }

    /**
     * The client's active and suspended hosting orders that the Hosting accounts page lists (its menu entry asks for
     * one): all of them while a panel with a switch is on, else those on a panel without a switch. On a site that keeps its
     * records apart, that site's orders only (ClientFence\Site::recordScope()).
     *
     * @return list<array<string, mixed>>
     */
    private static function orders(\Pimple\Container $di, int $clientId, string $columns, string $end): array
    {
        $db = $di['em']->getConnection();
        $on = '';
        if (!self::switchedOn($di)) {
            $managers = array_column(array_filter(self::all($di), static fn (array $panel): bool => !isset($panel['setting'])), 'manager');
            $on = ' AND s.manager IN (' . implode(',', array_map($db->quote(...), $managers)) . ')';
        }
        $scope = \ClientFence\Site::scopeSql($di, 'o.site', 'o.client_id');

        return $db->fetchAllAssociative(
            "SELECT {$columns}
             FROM client_order o LEFT JOIN service_hosting h ON h.id = o.service_id
             LEFT JOIN service_hosting_hp hp ON hp.id = h.service_hosting_hp_id
             LEFT JOIN service_hosting_server s ON s.id = h.service_hosting_server_id
             WHERE o.client_id = ? AND o.service_type = 'hosting' AND o.status IN ('active', 'suspended')" . $on . ($scope === null ? '' : ' AND ' . $scope[0]) . '
             ' . $end,
            [$clientId, ...($scope[1] ?? [])]
        );
    }

    /**
     * The servers of a panel (id, name, hostname), for the admin pages.
     *
     * @return list<array{id: int, name: string, hostname: string}>
     */
    public static function servers(\Pimple\Container $di, string $panel): array
    {
        $manager = self::get($di, $panel)['manager'] ?? null;
        if ($manager === null) {
            return [];
        }
        $rows = $di['em']->getConnection()->fetchAllAssociative('SELECT id, name, hostname FROM service_hosting_server WHERE manager = ? ORDER BY name', [$manager]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'hostname' => (string) $r['hostname']], $rows);
    }

    /**
     * The server manager of one of a panel's servers.
     */
    public static function serverManager(\Pimple\Container $di, string $panel, int $serverId): PanelManager
    {
        $server = $di['db']->load('ServiceHostingServer', $serverId);
        if (!$server instanceof \Model_ServiceHostingServer || empty($server->id) || $server->manager !== (self::get($di, $panel)['manager'] ?? '')) {
            throw new InformationException('Server not found');
        }
        $manager = $di['mod_service']('servicehosting')->getServerManager($server);
        if (!$manager instanceof PanelManager) {
            throw new InformationException('Server not found');
        }

        return $manager;
    }
}
