<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence\Whmcs;

use Symfony\Component\HttpFoundation\Response;

/**
 * ClientFence (CF-422): the old WHMCS client-area links in the emails WHMCS sent (viewinvoice.php?id=,
 * clientarea.php?action=productdetails&id=, index.php?rp=/knowledgebase/...) lead to the matching page.
 * AppClient registers it after every module, extension page and Redirect entry, so one for the same path wins.
 * An invoice, service or ticket is found through the import's id map only for the signed-in client who owns it
 * (the pages that need it ask to sign in first, then come back); anything else opens the list or home page.
 * A knowledge base article or category is found through the id map for anyone (CF-412: knowledgebase.php?action=
 * displayarticle&id=, ?action=displaycat&catid=, /knowledgebase/<id>/<slug>.html, /knowledgebase/<id>/<name> and the
 * same as index.php?rp=): it moved for good, so 301. A Redirect entry for knowledgebase/article/<WHMCS id> or
 * knowledgebase/category/<WHMCS id> wins over the imported copy, whatever form the old link has (CF-446), also with
 * the knowledge base off. Everything else is 302: staff may add a Redirect entry later.
 */
final class Links implements \ClientFence\InjectionAwareInterface
{
    /** WHMCS page => the client path it opens when nothing more specific is found ('' is the home page). */
    public const PAGES = [
        'clientarea.php' => '', 'viewinvoice.php' => 'invoice', 'viewticket.php' => 'support',
        'supporttickets.php' => 'support', 'submitticket.php' => 'support?ticket=1', 'contact.php' => 'support/contact-us',
        'register.php' => 'signup', 'login.php' => 'login', 'pwreset.php' => 'password-reset',
        'affiliates.php' => 'affiliates', 'announcements.php' => 'news', 'knowledgebase.php' => 'support/kb', 'cart.php' => 'order',
    ];

    /** clientarea.php?action= => client path. */
    private const ACTIONS = [
        'services' => 'order/service', 'products' => 'order/service', 'productdetails' => 'order/service',
        'domains' => 'domains', 'domaindetails' => 'domains', 'invoices' => 'invoice', 'quotes' => 'invoice/quotes',
        'details' => 'client/profile', 'contacts' => 'contacts', 'emails' => 'email', 'addfunds' => 'client/balance',
    ];

    /** index.php?rp=/<first part>/... => client path. */
    private const RP = ['announcements' => 'news', 'knowledgebase' => 'support/kb', 'login' => 'login', 'password' => 'password-reset', 'register' => 'signup'];

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    /** AppClient::init(): $page is the request's first path part ('index' for the home page). */
    public static function register(\ClientFence\App $app, \Pimple\Container $di, string $page): void
    {
        $links = new self();
        $links->setDi($di);
        if (isset(self::PAGES[$page])) {
            $app->get('/' . $page, 'answer', [], self::class);
        } elseif ($page === 'knowledgebase') {
            $app->get('/knowledgebase', 'answer', [], self::class);
            $app->get('/knowledgebase/:path', 'answer', ['path' => '.+'], self::class);
        } elseif ($page === 'index' && $links->rp($di['request']->query->all()) !== null) {
            $app->get('/', 'answer', [], self::class);
        }
    }

    public function answer(\ClientFence\App $app): Response
    {
        $page = trim((string) $app->uri, '/');
        $target = $this->target($page === '' ? 'index' : $page, $this->di['request']->query->all());
        // An imported knowledge base article or category (CF-412).
        $response = str_starts_with($target, 'support/kb/') || str_starts_with($target, 'knowledgebase/') ? $app->permanentRedirect($target) : $app->redirect($target);
        // It can depend on who is signed in.
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** The client path a WHMCS page and its query open. */
    public function target(string $page, array $query): string
    {
        $q = static fn (string $key): string => is_string($query[$key] ?? null) ? $query[$key] : '';
        if ($page === 'knowledgebase' || str_starts_with($page, 'knowledgebase/')) {
            return $this->kbPath($page);
        }
        if (in_array($page, ['clientarea.php', 'viewinvoice.php', 'viewticket.php'], true)) {
            $this->di['is_client_logged'];
        }

        return match ($page) {
            'index' => $this->rp($query) ?? '',
            'viewinvoice.php' => ($hash = $this->owned('invoice', 'hash', 'invoice', $q('id'))) !== null ? 'invoice/' . $hash : 'invoice',
            'viewticket.php' => ($id = $this->owned('support_ticket', 'id', 'ticket', $this->ticket($q('tid')))) !== null ? 'support/ticket/' . $id : 'support',
            'clientarea.php' => $this->clientArea(strtolower($q('action')), $q('id')),
            'cart.php' => in_array($q('a'), ['view', 'checkout'], true) ? 'cart' : 'order',
            'announcements.php' => $this->news(),
            'knowledgebase.php' => $q('catid') !== '' ? $this->kb('kbcategory', $q('catid')) : $this->kb('kbarticle', $q('id')),
            default => self::PAGES[$page] ?? '',
        };
    }

    /** index.php?rp=...: a Redirect entry for its path, else the matching page; null for any other rp. */
    private function rp(array $query): ?string
    {
        $rp = is_string($query['rp'] ?? null) ? trim($query['rp'], '/') : '';
        if ($rp === '') {
            return null;
        }
        if ($this->redirected($rp)) {
            return $rp;
        }

        $path = self::RP[explode('/', $rp)[0]] ?? null;

        return match ($path) {
            'news' => $this->news(),
            'support/kb' => $this->kbPath($rp),
            default => $path,
        };
    }

    /** clientarea.php: a service or domain by its WHMCS id (productdetails, domaindetails), else the action's page. */
    private function clientArea(string $action, string $id): string
    {
        $entity = ['productdetails' => 'service', 'domaindetails' => 'domain'][$action] ?? null;
        $orderId = $entity === null ? null : $this->owned('client_order', 'id', $entity, $id);

        return $orderId !== null ? 'order/service/manage/' . $orderId : self::ACTIONS[$action] ?? '';
    }

    /** The column of the row a WHMCS id became, when it belongs to the signed-in client; null otherwise. */
    private function owned(string $table, string $column, string $entity, string $whmcsId): ?string
    {
        if (preg_match('/^[1-9]\d{0,17}$/D', $whmcsId) !== 1) {
            return null;
        }
        $value = $this->di['dbal']->fetchOne(
            "SELECT r.{$column} FROM " . Map::TABLE . " m JOIN {$table} r ON r.id = m.target_id WHERE m.source = ? AND m.entity = ? AND m.source_id = ? AND r.client_id = ?",
            [Map::SOURCE, $entity, $whmcsId, (int) $this->di['loggedin_client']->id],
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * The WHMCS id of a ticket by its WHMCS number (tid): the import warned about each ticket whose number was not its
     * id (Support::RENUMBERED); without such a warning the number is the id, unless that id was renumbered itself.
     */
    private function ticket(string $tid): string
    {
        if (preg_match('/^[A-Za-z0-9-]{1,32}$/D', $tid) !== 1) {
            return '';
        }
        $db = $this->di['dbal'];
        $sql = 'SELECT message FROM ' . Run::WARNINGS . ' WHERE source = ? AND message LIKE ?';
        $renumbered = $db->fetchOne($sql, [Map::SOURCE, str_replace(['%d', '%s'], ['%', $tid], Support::RENUMBERED)]);
        if (is_string($renumbered) && preg_match('/#(\d+)/', $renumbered, $m) === 1) {
            return $m[1];
        }

        return $db->fetchOne($sql, [Map::SOURCE, str_replace(['%d', '%s'], [$tid, '%'], Support::RENUMBERED)]) === false ? $tid : '';
    }

    private function news(): string
    {
        return $this->di['mod_service']('extension')->isExtensionActive('mod', 'news') ? 'news' : '';
    }

    /** A WHMCS knowledge base path: knowledgebase/<id>/<slug>.html is an article; knowledgebase/<id>[/<name>] a category. */
    private function kbPath(string $path): string
    {
        if (preg_match('#^knowledgebase/(\d+)(?:/([^/]*))?/?$#D', $path, $m) !== 1) {
            return $this->kb();
        }

        return $this->kb(str_ends_with($m[2] ?? '', '.html') ? 'kbarticle' : 'kbcategory', $m[1]);
    }

    /** The knowledge base page of an imported article or category ($entity, by its WHMCS id), else its index ('' when off). */
    private function kb(string $entity = '', string $whmcsId = ''): string
    {
        $found = $entity !== '' && preg_match('/^[1-9]\d{0,17}$/D', $whmcsId) === 1;
        // The article or category moved elsewhere: its Redirect entry answers it (CF-446).
        $moved = 'knowledgebase/' . ($entity === 'kbarticle' ? 'article' : 'category') . '/' . $whmcsId;
        if ($found && $this->redirected($moved)) {
            return $moved;
        }
        if (!$this->di['mod']('support')->getService()->kbEnabled()) {
            return '';
        }
        if (!$found) {
            return 'support/kb';
        }
        // A draft article, or a category clients do not see (and its articles), is not shown to clients.
        $row = $this->di['dbal']->fetchNumeric($entity === 'kbarticle'
            ? "SELECT c.id, c.slug, a.slug FROM " . Map::TABLE . " m JOIN support_kb_article a ON a.id = m.target_id JOIN support_kb_article_category c ON c.id = a.kb_article_category_id WHERE m.source = ? AND m.entity = ? AND m.source_id = ? AND a.status = 'active'"
            : 'SELECT c.id, c.slug FROM ' . Map::TABLE . ' m JOIN support_kb_article_category c ON c.id = m.target_id WHERE m.source = ? AND m.entity = ? AND m.source_id = ?', [Map::SOURCE, $entity, $whmcsId]);
        if ($row === false || in_array((int) array_shift($row), \ClientFence\Mod\Support\HiddenKbCategories::notShown($this->di), true)) {
            return 'support/kb';
        }

        return in_array('', array_map('strval', $row), true) ? 'support/kb' : 'support/kb/' . implode('/', $row);
    }

    /** A switched-on Redirect entry answers this path. */
    private function redirected(string $path): bool
    {
        return $this->di['mod_service']('extension')->isExtensionActive('mod', 'redirect') && ($this->di['mod_service']('redirect')->getRedirectByPath($path)['enabled'] ?? false);
    }
}
