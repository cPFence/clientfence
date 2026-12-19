<?php

declare(strict_types=1);

namespace ClientFence;

use ClientFence\Http\ApiResponseFactory;
use ClientFence\Http\RequestFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ClientFence: the site the portal works for. The primary site is the portal URL in config.php (SYSTEM_URL). A
 * switched-on module can serve the portal on more hostnames: its manifest.json declares "sites": true and its Service
 * has site(string $host): ?\ClientFence\Site, which for the request's host (host[:port], lower case) answers:
 * - null: not its host (the next module by name is asked; a host no module serves gets the primary site);
 * - a Site on exactly that host: an http(s) base URL with a trailing slash and no query, `host` as asked, and its own
 *   identifier of the site as `key` (at most 50 characters); the core keeps it as "<module>/<identifier>", so two
 *   modules' sites never share a key (the 50 characters keep it short enough to store with a record);
 * - throws SiteUnavailableException: its host, but it cannot serve it now; that request gets a 503 page
 *   (unavailable()), never the primary site, so a visitor never sees another site in its place.
 * Any other exception or answer is logged and the next module is asked. While a switched-on site module cannot run on
 * this PHP (Module::cannotRun()), every host but the primary one gets the 503. The primary host and the console (cron, the
 * command line) never ask a module. site() runs while $di['site'] is being worked out, so it must not read it, nor
 * what is built on it ($di['url'], System\Service::getCompany()).
 *
 * $di['site'] is the request's site, worked out once at the start of each web request (load.php). Read it with:
 * - ofRequest(): the site the browser is on; what must match the browser (origin and Referer checks, passkeys,
 *   routing paths) uses it, and within() never changes it;
 * - current(): the site the portal is working for (links, addresses, assets, gateway return and notice URLs): the
 *   request's site, or inside within() the site of the record the work is for.
 *
 * The site of a record. The client, client_order, invoice (credit notes too), invoice_quote, support_ticket and
 * email_queue tables have a `site` column: the stored key of the site the row was made on, NULL for the primary site
 * (and every row of an install without a site module, which writes none). An empty key pins a record to the primary
 * site even where a null would follow its client. It is written once, when the row is made
 * (stamp()): inside on() the stored key of the record it is made for, else the current site's key, else (on the primary
 * site: cron, the console, staff on the primary site, the API) the key of the row's client, so a ticket from email
 * piping or a staff order is on its client's site; a client has no parent, and the email queue keeps the site its email
 * was built on. An invoice made for a record is on that record's site (on()): an order's invoice (each renewal, from
 * cron, staff Renew, the client's Renew Now or a gateway subscription payment; staff issuing a new order's invoice; an
 * upgrade or option change) on the order's, and renewals put together on one invoice only with orders of the same site;
 * a refund invoice or credit note (a part refund, a downgrade's credit) on the invoice it is for; an accepted quote's
 * invoice on the quote's; a Mass Pay invoice on the site of the invoices it pays, which must all be on one site. Other
 * invoices (checkout, Add funds, staff's free-form invoice) are on the current site, else the client's; what a client
 * (not staff signed in as one, nor a cron run) makes on a primary site that keeps its records apart (recordScope()) is
 * the primary site's, so the client can open and pay it there. Staff may choose a new client's site (onKey(), the
 * `site` of Client\Api\Admin::create()). Staff can also choose the site of a new invoice or quote.
 * The import
 * (Clientfence\Whmcs) writes none. The core changes a stored site in two places only: staff moving a service to another
 * client (Order\ClientMove) give the service and its add-ons the new client's site; its invoices, tickets and quotes
 * stay the old client's, with their sites. And staff may move one invoice or queued email whose site cannot serve now
 * to the primary site (moveToPrimary()).
 * - forRecord($di, $type, $id): the site of a record ('client', 'order', 'invoice', 'quote', 'ticket'): its own key,
 *   else its client's, through byKey(). A row without a key of its own (made before sites, or for a client on the
 *   primary site) follows its client's site as it is when asked: a module that moves a client to another site moves
 *   those rows too, and keeps one where it is only by writing its key first. While the primary site keeps its records
 *   apart (recordScope()), such a row is the primary site's, as its client area counts it, for cron, emails and staff too;
 * - byKey($di, $key): a stored key back to its Site: the module the key names (switched on, "sites": true, able to run)
 *   answers siteByKey(string $key): ?\ClientFence\Site for its own identifier (the key without "<module>/"), with the
 *   site of that identifier under the same rules as site() (an http(s) base URL, `host` as in that URL, the same `key`).
 *   NULL, an unknown or switched-off module, one that cannot run, and any other answer give the primary site (logged
 *   once per request);
 * - byKeyStrict() and forRecordStrict() resolve stored sites for isolation. A null or empty key uses primary, and
 *   so does the key of a switched-off site module (no sites then). A failed read, invalid answer or a site its active
 *   module cannot serve now (a lapsed or retired site) reaches the caller as an error.
 * - within($di, $site, $fn): runs $fn with current() as $site (restored after it, also when it throws; nests);
 * - on($di, $type, $id, $fn): within() the site of a record, and what is made inside it takes that record's stored key,
 *   read in SQL, not through byKey(): a switched-off module's key is kept, never replaced by the primary site.
 * The core builds on a record's site: a client's email (the invoice, order, ticket or quote it is about, else its
 * client: Email\Service::sendTemplate(); the staff's Send Email to a client; mass mail) with the links made for it
 * before (confirmation, feedback, network status, affiliate and quote links), the queued row keeping that site, and
 * the invoice, credit note, quote and statement PDFs. A payment is made where the payer is: one a client or guest
 * starts in a web request (the payment form, Invoice\Service::processInvoice(), with the return, cancel and thank-you
 * addresses Invoice\ServicePayGateway::getPaymentAdapter() builds for it; the pay pages of Invoice\Controller\Client;
 * the client's own Pay now with a saved method; the way back through ipn.php, only to the invoice the address names
 * with its hash) stays on the request's site, so every gateway finishes on the host the payer is signed in on; a
 * saved method charged by cron or staff (Invoice\SavedCards::charge()) is on the invoice's site. Staff emails and the
 * admin links made for them are on the primary site, where staff sign in, as is a cron run, also one started through
 * another site's host. Left on the primary site on purpose: every payment notice address (ipn.php: it keeps working
 * while a site module is switched off; ServicePayGateway::getCallbackUrl() and the adapters' own), the gateway
 * addresses shown to staff, the sitemap and the health and web server checks; on the request's site: OAuth callbacks
 * and the staff bell entries. A queued email is sent as it was built, through its site's mailer; a site module gives a
 * client's email its site's sender, template versions and mailer (Mod\Email\SiteMail) and its company values
 * (presentation()).
 *
 * Events on a new record (params): onAfterNewInvoice (id) for every invoice, credit note and refund invoice made,
 * once its lines are added (a combined renewal invoice may get more lines after it; onAfterInvoiceCreate is the
 * Invoice module's own "invoice created" email listener); onAfterQuoteCreate (id); onAfterOrderCreate (id, client_id)
 * for each order of a checkout, of a staff order and of the API; onAfterImport (system, client, order, invoice,
 * ticket: lists of the imported ids) when an import finishes. They fire isolated: a listener that throws is logged and
 * the record is still made (its own nested transaction rolls back to its savepoint). They fire inside the transaction
 * that makes the record when there is one (a staff order's total preview makes and rolls back its records): keep a
 * listener's own rows in the same database, and do no outside work there. Write them with $di['dbal'], never through the
 * shared entity manager: a failed flush closes it, and the caller's own save (checkout's) then fails.
 *
 * Which modules serve sites is kept between requests in $di['cache'] (stamp() and forRecord() run for every new record
 * and client email); it is read again after an extension is activated, deactivated, removed or upgraded (all saved
 * through Doctrine: Doctrine\SiteStamp), after a core update (it clears the caches), or when the cache expires.
 *
 * Optional capabilities. A site module may offer more than addresses: one public method on its Service per decision,
 * with a typed answer where null means "no change: the core's own behaviour". The core asks through capability($di,
 * $key, $method) with the stored key of the record or site the decision is for: the module the key names answers for
 * its own sites (none while it is switched off: the key itself is kept); a primary or old record (null key) is
 * answered by the one site module that has the method, by none when two have it. Nothing is asked without a site
 * module. A module that answers null declines; a module that throws, or that cannot run here for its own key, is an
 * error the caller must not turn into the core's behaviour where that would apply another site's setting.
 *
 * Records kept apart (recordScope()). A site module may keep each site's client area to that site's own records: it
 * answers strictRecords(Site $site): bool for the request's site (ofRequest(); on the primary site the one site module
 * that has it), once a request. True: a client (or staff signed in as one) on that site lists, opens, pays and acts on
 * only records whose key matches the site by keySql(): their own site, else the client's, except that a row without a
 * site belongs to the primary site while it keeps records apart. A module that fails keeps the client area to the site's records.
 * The core applies it where the client area reads them: the lists, counts and totals (orders, invoices, transactions,
 * Mass Pay, the statement, quotes, tickets, the dashboard, hosting accounts, the bell: the notices about the site's
 * records and about none; the Emails page: the emails built on the site), every record a client or guest call names
 * (an `order_id`, a support `ticket_id`, an order or ticket id, an invoice, quote, ticket or ticket feedback link, a
 * payment receipt, a service's add-ons), the invoice checks of
 * the guest pages (Invoice\Service::checkInvoiceAuth()) and the pages that start a payment. Staff, cron and the
 * payment notices and returns are never limited. The account's credit stays the client's, on every site; the statement
 * of such a site shows only the balance movements of its own invoices.
 *
 * Accounts with the same email (emailScope()). A site module may give a site a pool of client accounts of its own:
 * clientEmailScope(Site $site): ?string answers its identifier of the site's pool, null the shared pool every client is
 * in without a site module. The core keeps each client's pool (client.email_scope) and an email once per pool, picks an
 * account by email only in the pool of the site the work is on (on the primary site also in the pools of sites that are
 * down, while the email is in only one of them: emailAccounts()), and uses client ids after that.
 *
 * The site's identity (presentation()): sitePresentation(Site $site): ?array, asked once per site and request, only for a
 * site that is not the primary one, with these optional keys (anything else is left for other uses):
 * - `company`: values of System\Service::getCompany() (guest.system_company) to replace on the site's pages, documents
 *   and emails (name, brand_name, email, tel, signature, logo_url, logo_url_dark, logo_url_email, favicon_url, address_1...,
 *   vat_number, number, privacy_policy, tos, bank details...), text or null (none shown); `www` is the site's own URL;
 *   `company_locales`: per language (de_DE...), values that replace those of `company` in that language;
 * - `language`: the language of a visitor of the site who has chosen none (no language cookie, and none from the
 *   browser where the portal detects it), one that is switched on; the texts' default language stays the portal's;
 * - `theme`: the client theme of the site's pages (a client theme folder; a missing one gives the core's fallback);
 * - `from_email`, `from_name`: the sender of the site's client emails (Mod\Email\SiteMail);
 * - `terms_url`, `privacy_url`: http(s) addresses (at most 300 characters) of the site's Terms and Privacy Policy, which
 *   the core links in place of its /tos and /privacy-policy pages (sign-up, checkout, quote, Google sign-up, where a
 *   Google sign-up records them as accepted) and gives as guest.system_company.terms_url and privacy_url.
 * The site's own versions of email templates and its mailer are two more methods (Mod\Email\SiteMail).
 *
 * What a site offers (visible()). A site module may limit what clients and guests are offered on a site:
 * visibility(string $resource, Site $site): ?array answers, for one of VISIBILITY, null (everything, as without a site
 * module) or the list of what the site offers: ids, or currency codes for 'currency'; an empty list offers none. The
 * core applies it in its own queries and checks again where a choice is used: products and add-ons (store lists, a
 * product by id or slug, add-ons, upgrades, the cart and its checkout, also of a cart filled before), currencies (the
 * switcher, a new cart, the checkout; a client's own currency stays theirs, and amounts already billed are shown as
 * before), payment gateways for a new payment (the lists, the invoice's choice and pay pages, a saved method's Pay now,
 * on the invoice's site; recorded payments, notices, refunds and cron charges keep their gateway), help desks (the
 * ticket forms and the guest's default one; tickets already open stay as they are), knowledge base categories (with
 * their articles), announcements, product groups (including their products), option choices, TLDs for new purchases,
 * and promotions for new applications. Staff pages and the admin API are never limited by it. A module that throws or
 * answers with anything else offers nothing on that site (logged).
 *
 * Tax (Invoice\ServiceTax::siteSettings()): taxSettings(Site $site): ?array gives a site its own "Enable tax", "Prices
 * include tax" and tax rules in place of the Tax settings, for tax worked out for that site: the checkout and its
 * invoice, an order's invoices and previews (on the order's site), an invoice staff edit or discount (on the invoice's),
 * and quotes, a prospect's too. Null keeps the Tax settings; a failed or invalid answer stops the calculation.
 *
 * A site's prices (Mod\Product\CurrencyPrices::site()). catalogPrice(string $resource, int $id, string $period, string
 * $field, string $currency, Site $site, ?int $productId = null): ?float answers a unit price in `$currency`, before
 * quantity, discount and tax, for a product or add-on (`product`: period `once` or a billing period code such as 1M,
 * field `price` or `setup_price`), a configurable option value (`option_value`, with the product it is priced for) or a
 * TLD (`tld`: period `register`, `transfer` or `renew`, field `price`). Null: none in that currency; the core asks again
 * in the default currency (converted at the rate), then uses its own price (fixed currency prices included). The store,
 * the cart and checkout and staff orders price on the site the order is made on; upgrades, option changes, Recalculate
 * on Save, bulk price updates and domain renewals (the invoice, the domain page, subscriptions, reports) on the order's
 * site (forRecordStrict()). Other services renew at their saved price: a later site price applies to new orders and
 * changes only. A module that throws or answers with anything but an amount from 0 to 999999999.99 makes the item
 * unavailable there (SiteUnavailableException, logged): it is never sold or billed at another site's price.
 *
 * For staff. A site module names its sites with siteNames(): array (its own identifier => the name staff see), read
 * once per request (names()). Staff lists show each row's site (named()) and can be narrowed to one site, or to the
 * primary site with PRIMARY (staffFilter(), then where() in SQL or filtered() for a Doctrine query); new clients, orders
 * and tickets can be made on a chosen site (onKey(), onClientSite()). Without a site module nothing is shown or asked.
 *
 * Staff per site (staffSites()). A site module may keep a staff member to some sites: staffSiteAccess(int $staffId,
 * Site $site, string $operation): ?bool, asked for the primary site and each site of names(), once per request, with
 * 'view' (reads) or 'act' (writes, creates, "Log in as client"); null keeps the staff permissions as they are, false
 * (or an error or another answer, logged) closes the site to the staff member. Never asked for cron, the console or a
 * Super Administrator. A site that cannot be served now (a retired one) is asked too, with its key and the primary
 * site's address: the module decides from the key. The core applies it in the SQL of the staff lists before
 * pagination (staffFilter(), staffSql()): orders, invoices, clients and the client picker, tickets, quotes, payments,
 * subscriptions and sent emails (by the site each was built on), their status counts, a client's summary, the Stats
 * figures and the dashboard (a client counted on its own site); to each record an admin API call names
 * (Api\StaffSiteCheck: the record's stored key, a client's own site, a row of another table as its record), the site
 * a new record is made on and the invoice PDF page. A client's profile is shared: staff may view it where they may
 * view the client's site or one of its orders, invoices, quotes or tickets. Calls that work on every site at once
 * (exports, reports, API logs, carts, mass mail, the accounting sync, batch jobs) and over a client's whole account (the
 * statement, the privacy export) are refused to staff with a site closed to them. The staff permissions apply as well.
 * A staff email about one record goes only to the staff who may view it (`to_staff_record` of
 * Email\Service::sendTemplate()), as it carries the record out of the portal.
 */
final readonly class Site
{
    /** The record types whose table keeps the site a row was made on (column `site`). */
    public const array RECORDS = ['client' => 'client', 'order' => 'client_order', 'invoice' => 'invoice', 'quote' => 'invoice_quote', 'ticket' => 'support_ticket'];

    /** What visible() limits: the ids of products (add-ons too), payment gateways, help desks, knowledge base categories and announcements, currency codes, and the ids of product categories, options, option values, TLDs and promotions. */
    public const array VISIBILITY = ['product', 'gateway', 'helpdesk', 'kb_category', 'post', 'currency', 'product_category', 'option', 'option_value', 'tld', 'promo'];

    /** The $di['cache'] key of the site modules' list (providers()). */
    private const string PROVIDERS = 'clientfence_site_providers';

    private const string KEY = '/^[a-z0-9_-]{1,50}\z/';

    /** The staff filter value for the primary site (a stored key always has a "/"). */
    public const string PRIMARY = 'primary';

    /** The key under which a staff API hands a staffFilter() to a core list query that builds its own SQL. */
    public const string FILTER = 'cf_site_filter';

    /**
     * @param string      $url  the base URL with a trailing slash: scheme, host[:port] and path, as SYSTEM_URL
     * @param string      $host host[:port] as the request shows it
     * @param string|null $key  null for the primary site, else "<module>/<the module's own identifier of the site>"
     */
    public function __construct(public string $url, public string $host, public ?string $key = null)
    {
    }

    public static function primary(): self
    {
        return new self(SYSTEM_URL, self::hostOf(SYSTEM_URL));
    }

    /** The request's site (the browser is on it), or the primary one in a container without it. */
    public static function ofRequest(?\Pimple\Container $di): self
    {
        $site = isset($di['site']) ? $di['site'] : null;

        return $site instanceof self ? $site : self::primary();
    }

    /** The site the portal is working for: the record's inside within(), else the request's (ofRequest()). */
    public static function current(?\Pimple\Container $di): self
    {
        $within = isset($di['site_within']) ? $di['site_within'] : null;

        return $within instanceof self ? $within : self::ofRequest($di);
    }

    /** Runs `$fn` with `$site` as current(), then restores the one before (nested calls each restore their own). */
    public static function within(\Pimple\Container $di, self $site, callable $fn): mixed
    {
        $before = isset($di['site_within']) ? $di['site_within'] : null;
        $di['site_within'] = $site;
        try {
            return $fn();
        } finally {
            if ($before === null) {
                unset($di['site_within']);
            } else {
                $di['site_within'] = $before;
            }
        }
    }

    /**
     * The site a record made now for client `$clientId` goes on, as stamp() saves it: current(), on the primary site the
     * client's own, unless a client makes it on a primary site that keeps its records apart (so a checkout or Add Funds
     * offers what the new invoice's site offers). $strict resolves the key stamp() writes as byKeyStrict() does: a site
     * its module cannot serve now (a lapsed or retired one) is an error, never the primary site.
     */
    public static function forNew(\Pimple\Container $di, int $clientId, bool $strict = false): self
    {
        $current = self::current($di);
        $on = $di['site_on'] ?? null;
        // ClientFence core patch: new-record defaults honor the primary site when stamp() does.
        $stampsPrimary = $current->key === null && $on !== null && $on[0] === $current && ($on[1] !== null || self::keepsApart($di, $current));
        if ($strict && $stampsPrimary) {
            // The record's key, as strictly as its on() resolved it: a lenient on() (money already moved) keeps its site.
            return ($on[2] ?? true) ? self::byKeyStrict($di, $on[1]) : $current;
        }
        if ($current->key !== null || $stampsPrimary || self::clientOnApartPrimary($di)) {
            return $current;
        }

        return $strict && $clientId > 0 && self::active($di) ? self::forRecordStrict($di, 'client', $clientId) : self::forRecord($di, 'client', $clientId);
    }

    /**
     * Whether a client (not staff signed in as one, nor a cron run) works on a primary site that keeps its records apart
     * (recordScope()): what it makes there is the primary site's, where the client opens and pays it.
     */
    private static function clientOnApartPrimary(\Pimple\Container $di): bool
    {
        return self::current($di)->key === null && self::recordScope($di) === '' && empty($di['is_cron']) && isset($di['auth']) && $di['auth']->isClientLoggedIn() && !$di['auth']->isAdminLoggedIn();
    }

    /** The site of a record (a RECORDS type): its own stored key, else its client's; the primary site without one. */
    public static function forRecord(\Pimple\Container $di, string $type, int $id): self
    {
        return self::byKey($di, self::storedKey($di, $type, $id));
    }

    /**
     * The site a record's document (an invoice, quote or statement PDF) is made on: a lapsed or switched-off brand's
     * documents wait (owner 2026-11-30), never with another site's branding.
     *
     * @throws InformationException (503) while the record's site cannot serve
     */
    public static function forDocument(\Pimple\Container $di, string $type, int $id): self
    {
        try {
            // Without a site module nothing is read, as forRecord().
            return self::active($di) ? self::forRecordStrict($di, $type, $id) : self::primary();
        } catch (SiteUnavailableException) {
            throw new InformationException('This site is not available.', [], 503);
        }
    }

    /** Resolves a record's site for an isolation decision, including queued mail; $storedSite receives the key before resolution. */
    public static function forRecordStrict(\Pimple\Container $di, string $type, int $id, ?string &$storedSite = null): self
    {
        try {
            $key = self::readStoredKey($di, $type === 'email_queue' ? $type : self::RECORDS[$type], $id);
        } catch (\Throwable $e) {
            throw new SiteUnavailableException(__trans('The stored site could not be read.'), 0, $e);
        }

        $storedSite = $key === false ? null : $key;

        return self::byKeyStrict($di, $storedSite);
    }

    /**
     * Runs `$fn` for a record (a RECORDS type): inside it current() is the record's site (forRecord()), and a record made
     * there takes this record's stored key (stamp()), also while that key's module is switched off. Restored after it,
     * also when it throws; nests. Without a site module it only runs `$fn`.
     *
     * @throws SiteUnavailableException when the record's site is lapsed or retired: its work waits (owner 2026-11-29);
     *         `$strict` false runs it on the primary site instead (money already moved, read-only views)
     */
    public static function on(\Pimple\Container $di, string $type, int $id, callable $fn, bool $strict = true): mixed
    {
        if (self::providers($di) === []) {
            return $fn();
        }
        $key = self::storedKey($di, $type, $id, preservePrimary: true);
        $site = self::resolveStoredKey($di, $key === '' ? null : $key, $strict);
        $before = isset($di['site_on']) ? $di['site_on'] : null;
        // Its strictness too, for what resolves the record's key again (forNew()).
        $di['site_on'] = [$site, $key, $strict];
        try {
            return self::within($di, $site, $fn);
        } finally {
            if ($before === null) {
                unset($di['site_on']);
            } else {
                $di['site_on'] = $before;
            }
        }
    }

    /**
     * Runs `$fn` on the site of stored key `$key` that staff chose (the `site` of Client\Api\Admin::create()), so what is
     * made there takes that key; PRIMARY runs it on the primary site (no key, whatever host staff are on); null or '' runs
     * it as it is. Only for a key from a staff request: a client or a guest is on the site of the host they use.
     *
     * @throws InformationException when no switched-on site module serves `$key` now (also without a site module)
     */
    public static function onKey(\Pimple\Container $di, ?string $key, callable $fn): mixed
    {
        if ($key === null || $key === '') {
            return $fn();
        }
        if ($key === self::PRIMARY) {
            $site = self::primary();
            $before = $di['site_on'] ?? null;
            // ClientFence core patch: explicit primary records keep their site even for a client on a brand.
            $di['site_on'] = [$site, self::keepsApart($di, $site) ? null : ''];
            try {
                return self::within($di, $site, $fn);
            } finally {
                if ($before === null) {
                    unset($di['site_on']);
                } else {
                    $di['site_on'] = $before;
                }
            }
        }
        $site = self::byKey($di, $key);
        if ($site->key !== $key) {
            throw new InformationException('This site is not available.');
        }

        return self::within($di, $site, $fn);
    }

    /**
     * Whether client `$clientId` may start a session on the request's site: asked once the sign-in details are checked,
     * before the session starts, at every sign-in ('sign-in': password, two-factor code, email PIN, passkey, Google, an
     * accepted invitation) and an authorized user's account switch ('switch'). 'choose' only asks, before the sign-in
     * is complete: which of a user's accounts to sign in to and list (Client\Users::loginFor(), sessionView()), and
     * before a two-factor code or an invitation is used up; and when a client session that is on another site is used
     * on this one (Client\Users::checkSite(): false signs the client out); a module records nothing for it. The module
     * of the request's site (on the primary site, the one site module that has it; capability()) answers
     * clientSiteAccess(int $clientId, Site $site, string $operation): ?bool, false refuses. It is asked every time,
     * never kept: a module may record on 'sign-in' or 'switch' that the client uses the site (allowing the same record
     * twice, as two sign-ins can run at once), and a change it makes counts from the next sign-in. It answers 'sign-in'
     * as it answered 'choose' in the same request, and the same way when asked twice: a code or an invitation may
     * already be used up by then. A module that fails refuses (logged). Without a site module nothing is asked. Staff
     * signing in as a client are not asked; staff making an order or a ticket for the client on a chosen site ask
     * 'staff' for that site (clientMayUse()), which a module records nothing for.
     */
    public static function admitsClient(\Pimple\Container $di, int $clientId, string $operation): bool
    {
        $site = self::ofRequest($di);
        try {
            // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
            return self::capability($di, $site->key, 'clientSiteAccess')?->clientSiteAccess($clientId, $site, $operation) !== false;
        } catch (\Throwable $e) {
            $di['logger']->warning(sprintf('Client #%d was refused on %s: %s', $clientId, $site->host, $e->getMessage()));

            return false;
        }
    }

    /**
     * The pool of client accounts that `$site` (default: current()) picks and makes accounts in by email
     * (client.email_scope; an email is unique once per pool): '' for the shared pool, which every client is in without a
     * site module, else "<module>/<identifier>". The module of the site (on the primary site, the one site module that
     * has it; capability()) answers clientEmailScope(Site $site): ?string with its own identifier of the site's pool (the
     * characters of a site key), null for the shared pool. The core asks before it picks an account by email (password
     * sign-in and reset, sign-up, staff and API create, Google sign-in, a new ticket from email, a quote's prospect) and
     * stores the answer with each new client; after that it works with client ids, and an email change is checked in the
     * client's own stored pool. A module that fails or answers anything else blocks the operation (logged), never the
     * shared pool in its place.
     *
     * @throws InformationException when the site's pool cannot be worked out
     */
    public static function emailScope(\Pimple\Container $di, ?self $site = null): string
    {
        $site ??= self::current($di);
        $module = '';
        try {
            [$module, $service] = self::offer($di, $site->key, 'clientEmailScope') ?? ['', null];
            // @phpstan-ignore method.notFound (offer() returns only a service that has the method)
            $scope = $service?->clientEmailScope($site);
        } catch (\Throwable $e) {
            $scope = $e;
        }
        if ($scope === null) {
            return '';
        }
        if (is_string($scope) && preg_match(self::KEY, $scope) === 1) {
            return $module . '/' . $scope;
        }
        $di['logger']->warning(sprintf('The accounts of %s could not be worked out: %s', $site->host, $scope instanceof \Throwable ? $scope->getMessage() : 'the site module answered clientEmailScope with a value that is not valid'));

        throw new InformationException('Accounts on this site are not available right now. Please try again later.');
    }

    /**
     * Of `$rows` (clients with one email, each with its `email_scope` and `site`), those a sign-in, password reset or
     * Google sign-in on `$site` (default: the request's) may pick: the ones in the site's pool (emailScope()), and on the
     * primary site also the ones whose own site is down (byKey() gives the primary site: its module switched off or
     * unable to run, the site retired or not served now), so they can still sign in, pay and get support. More than one
     * is ambiguous: the caller then picks none. A new client on the primary site cannot take such an email either.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    public static function emailAccounts(\Pimple\Container $di, array $rows, ?self $site = null): array
    {
        $site ??= self::ofRequest($di);
        $scope = self::emailScope($di, $site);

        return array_values(array_filter($rows, static fn (array $row): bool => (string) $row['email_scope'] === $scope
            || ($site->key === null && self::byKey($di, is_string($row['site']) ? $row['site'] : null)->key === null)));
    }

    /**
     * The client (id) whose email keeps a client of pool `$scope` (with stored site `$siteKey`; a new one: the site it is
     * made on) other than client `$except` from having `$email`, or null when it is free: one of that pool, or, when the
     * primary site may pick that client by email (emailAccounts()), another one it may pick there, as two would lock
     * both out of the primary site. Every new client and email change checks it.
     */
    public static function emailTakenBy(\Pimple\Container $di, \Doctrine\DBAL\Connection $db, string $email, string $scope, ?string $siteKey, int $except = 0): ?int
    {
        $rows = array_values(array_filter($db->fetchAllAssociative('SELECT id, email_scope, site FROM client WHERE email = ? ORDER BY id', [$email]), static fn (array $row): bool => (int) $row['id'] !== $except));
        if ($rows === []) {
            return null;
        }
        $taken = array_values(array_filter($rows, static fn (array $row): bool => (string) $row['email_scope'] === $scope));
        if ($taken === [] && self::emailAccounts($di, [['email_scope' => $scope, 'site' => $siteKey]], self::primary()) !== []) {
            $taken = self::emailAccounts($di, $rows, self::primary());
        }

        return isset($taken[0]) ? (int) $taken[0]['id'] : null;
    }

    /**
     * The sites staff can choose: stored key => name, from each switched-on site module's siteNames() (its own
     * identifier => name; a module that cannot run or fails is left out, logged). Empty without a site module.
     *
     * @return array<string, string>
     */
    public static function names(\Pimple\Container $di): array
    {
        if (self::providers($di) === []) {
            return [];
        }

        return RequestCache::remember($di, 'site.names', static function () use ($di): array {
            $names = [];
            foreach (self::providers($di) as $module) {
                try {
                    $service = $di['mod']($module)->cannotRun() === null ? $di['mod_service']($module) : null;
                    if ($service === null || !method_exists($service, 'siteNames') || !(new \ReflectionMethod($service, 'siteNames'))->isPublic()) {
                        continue;
                    }
                    foreach ((array) $service->siteNames() as $own => $name) {
                        if (preg_match(self::KEY, (string) $own) === 1 && is_string($name) && trim($name) !== '') {
                            $names[$module . '/' . $own] = trim($name);
                        }
                    }
                } catch (\Throwable $e) {
                    $di['logger']->warning(sprintf('The %s module could not name its sites: %s', $module, $e->getMessage()));
                }
            }

            return $names;
        });
    }

    /**
     * Staff list rows (each with `id`) of a RECORDS type with `site` (the stored key, as storedKey(); null for the
     * primary site) and `site_name` added, in one query. Rows stay as they are without a site module.
     *
     * @param array<int|string, mixed> $rows
     *
     * @return array<int|string, mixed>
     */
    public static function named(\Pimple\Container $di, string $type, array $rows): array
    {
        $table = self::RECORDS[$type] ?? null;
        $ids = array_values(array_filter(array_map(static fn (mixed $row): int => is_array($row) ? (int) ($row['id'] ?? 0) : 0, $rows)));
        if ($table === null || $ids === [] || self::providers($di) === []) {
            return $rows;
        }
        try {
            $keys = $di['dbal']->fetchAllKeyValue($table === 'client'
                ? 'SELECT id, site FROM client WHERE id IN (?)'
                : 'SELECT r.id, ' . self::keySql($di, 'r.site', 'c.site') . " FROM `{$table}` r LEFT JOIN client c ON c.id = r.client_id WHERE r.id IN (?)", [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
        } catch (\Throwable $e) {
            $di['logger']->warning(sprintf('The sites of the %s list could not be read: %s', $type, $e->getMessage()));

            return $rows;
        }
        $names = self::names($di);
        foreach ($rows as $i => $row) {
            if (is_array($row) && isset($row['id'])) {
                $key = $keys[(int) $row['id']] ?? null;
                $rows[$i]['site'] = is_string($key) ? $key : null;
                // A key no module names now (switched off) is shown as it is stored.
                $rows[$i]['site_name'] = is_string($key) ? ($names[$key] ?? $key) : __trans('Main site');
            }
        }

        return $rows;
    }

    /**
     * The site a staff list is narrowed to, from its `site` value: null for every site (no value, or no site module),
     * ['key' => null] for PRIMARY, ['key' => a stored key] for a site names() has.
     *
     * With `staff`, the list also keeps to the sites the signed-in staff member may view (staffSites()).
     *
     * @return array{key?: ?string, staff?: list<?string>}|null
     *
     * @throws InformationException for any other value
     */
    public static function staffFilter(\Pimple\Container $di, mixed $value): ?array
    {
        if (self::providers($di) === []) {
            return null;
        }
        $staff = self::staffSites($di, 'view');
        $filter = $staff === null ? [] : ['staff' => $staff];
        if ($value === null || $value === '') {
            return $filter === [] ? null : $filter;
        }
        if ($value === self::PRIMARY) {
            return ['key' => null] + $filter;
        }
        if (!is_string($value) || !isset(self::names($di)[$value])) {
            throw new InformationException('This site is not available.');
        }

        return ['key' => $value] + $filter;
    }

    /**
     * The sites the signed-in staff member may `$operation` ('view' or 'act'): null for every site (also without a site
     * module, for cron, the console and a Super Administrator), else the stored keys, null for the primary site. See
     * "Staff per site" in the class comment. `$staffId` asks for that staff member instead (a staff email's recipient),
     * also from cron or the console.
     *
     * @return list<?string>|null
     */
    public static function staffSites(\Pimple\Container $di, string $operation, ?int $staffId = null): ?array
    {
        $cacheKey = 'site.staff.' . $operation . ($staffId === null ? '' : '.' . $staffId);
        $staffId = $staffId === null ? self::staffMember($di) : (self::providers($di) === [] || $di['mod_service']('Staff')->isSuperAdministrator($staffId) ? null : $staffId);
        if ($staffId === null) {
            return null;
        }

        return RequestCache::remember($di, $cacheKey, static function () use ($di, $staffId, $operation): ?array {
            $sites = [];
            $closed = false;
            foreach ([null, ...array_keys(self::names($di))] as $key) {
                try {
                    $service = self::capability($di, $key, 'staffSiteAccess');
                    try {
                        $site = $service === null ? null : self::byKeyStrict($di, $key);
                    } catch (SiteUnavailableException) {
                        // Not served now (a retired site): the staff member's rights still decide, so it carries only its key.
                        $site = new self(SYSTEM_URL, self::hostOf(SYSTEM_URL), $key);
                    }
                    // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
                    $answer = $site === null ? null : $service->staffSiteAccess($staffId, $site, $operation);
                    if ($answer !== null && !is_bool($answer)) {
                        throw new \UnexpectedValueException('it answered with no true, false or null');
                    }
                } catch (\Throwable $e) {
                    $di['logger']->warning(sprintf('Staff member #%d is kept off the site %s: %s', $staffId, $key ?? 'primary', $e->getMessage()));
                    $answer = false;
                }
                if ($answer === false) {
                    $closed = true;
                } else {
                    $sites[] = $key;
                }
            }

            return $closed ? $sites : null;
        });
    }

    /**
     * Whether the signed-in staff member (or staff member `$staffId`, staffSites()) may `$operation` record `$id` of
     * `$type` (a RECORDS type): its stored key (a client's own site) is one of staffSites(). A client's profile may also
     * be viewed where one of its records may. A record that does not exist may (its own lookup says so); a key that
     * cannot be read may not.
     */
    public static function staffMayOpen(\Pimple\Container $di, string $type, int $id, string $operation, ?int $staffId = null): bool
    {
        $sites = self::staffSites($di, $operation, $staffId);
        if ($sites === null) {
            return true;
        }
        try {
            $key = self::readStoredKey($di, self::RECORDS[$type], $id);
            if ($key === false || in_array(is_string($key) && $key !== '' ? $key : null, $sites, true)) {
                return true;
            }
            if ($type !== 'client' || $operation !== 'view') {
                return false;
            }
            foreach (self::RECORDS as $table) {
                if ($table !== 'client' && $di['dbal']->fetchOne("SELECT 1 FROM `{$table}` r LEFT JOIN client c ON c.id = r.client_id WHERE r.client_id = ? AND "
                    . self::amongSql(self::keySql($di, 'r.site', 'c.site'), $sites), [$id]) !== false) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            $di['logger']->warning(sprintf('The site of %s #%d could not be read for staff: %s', $type, $id, $e->getMessage()));
        }

        return false;
    }

    /**
     * The SQL condition that keeps rows of `$type` (a RECORDS type; table or alias `$alias`) on the sites the signed-in
     * staff member may `$operation` (staffSites()), a client by its own site; null for every site.
     */
    public static function staffSql(\Pimple\Container $di, string $type, string $alias, string $operation = 'view'): ?string
    {
        $sites = self::staffSites($di, $operation);

        return $sites === null ? null : self::amongSql($type === 'client' ? "{$alias}.site"
            : self::keySql($di, "{$alias}.site", "(SELECT cf_sc.site FROM client cf_sc WHERE cf_sc.id = {$alias}.client_id)"), $sites);
    }

    /**
     * The condition "stored key `$expr` is one of `$sites`" (null: the primary site, also an empty key). The keys are
     * written into the SQL, so only keys of the shape a stored key has are; any other is left out.
     *
     * @param list<?string> $sites
     */
    private static function amongSql(string $expr, array $sites): string
    {
        $keys = array_filter($sites, static fn (?string $key): bool => $key !== null && preg_match('#^[a-z0-9_]+/[a-z0-9_-]{1,50}\z#', $key) === 1);

        return '(' . (in_array(null, $sites, true) ? "NULLIF({$expr}, '') IS NULL OR " : '')
            . ($keys === [] ? '1 = 0' : "{$expr} IN ('" . implode("', '", $keys) . "')") . ')';
    }

    /** The id of the signed-in staff member a site module may limit: null without a site module, for cron, the console or a Super Administrator. */
    private static function staffMember(\Pimple\Container $di): ?int
    {
        if (self::providers($di) === [] || !empty($di['is_cron']) || !isset($di['auth']) || !$di['auth']->isAdminLoggedIn()) {
            return null;
        }
        $admin = $di['loggedin_admin'];

        return $admin->isCron() || $di['mod_service']('Staff')->isSuperAdministrator($admin->id) ? null : (int) $admin->id;
    }

    /**
     * The SQL condition of a staffFilter() for a row's own site column `$own` (the core's, e.g. "co.site") and its
     * client's `$client` (null for the client table), on the row's stored key (keySql()): [condition, named
     * parameters], or null for no filter (also for any value that is not a staffFilter(); the key is only ever a bound
     * parameter, the staff member's sites are checked keys, amongSql()).
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public static function where(\Pimple\Container $di, mixed $filter, string $own, ?string $client): ?array
    {
        $key = is_array($filter) && array_key_exists('key', $filter) && ($filter['key'] === null || is_string($filter['key']));
        $staff = is_array($filter) && isset($filter['staff']) && is_array($filter['staff']);
        if (!$key && !$staff) {
            return null;
        }
        $site = $client === null ? $own : self::keySql($di, $own, $client);
        $where = $key ? ($filter['key'] === null ? [$site . ' IS NULL', []] : [$site . ' = :cf_site', ['cf_site' => $filter['key']]]) : ['1 = 1', []];

        return $staff ? [$where[0] . ' AND ' . self::amongSql($site, $filter['staff']), $where[1]] : $where;
    }

    /**
     * Runs `$fn` (a Doctrine list query of `$type` 'client', 'ticket' or the email history 'activity_client_email', by
     * the email's own site) narrowed to a staffFilter() (Doctrine\SiteFilter),
     * then lifts the filter again, also when it throws. Without a filter it only runs `$fn`.
     *
     * @param array{key?: ?string, staff?: list<?string>}|null $filter
     */
    public static function filtered(\Pimple\Container $di, ?array $filter, string $type, callable $fn): mixed
    {
        if ($filter === null) {
            return $fn();
        }
        // Asked before the filter is on: the site module's own lookups must not run narrowed to the filter's site.
        $apart = self::keepsApart($di, self::primary());
        $em = $di['em'];
        if ($em->getConfiguration()->getFilterClassName(Doctrine\SiteFilter::NAME) === null) {
            $em->getConfiguration()->addFilter(Doctrine\SiteFilter::NAME, Doctrine\SiteFilter::class);
        }
        $sql = $em->getFilters()->enable(Doctrine\SiteFilter::NAME)->setParameter('table', self::RECORDS[$type] ?? $type);
        if (($filter['key'] ?? null) !== null) {
            $sql->setParameter('site', $filter['key']);
        } elseif (array_key_exists('key', $filter)) {
            $sql->setParameter('primary', '1');
        }
        if (isset($filter['staff'])) {
            $sql->setParameterList('staff', array_values(array_filter($filter['staff'], is_string(...))));
            if (in_array(null, $filter['staff'], true)) {
                $sql->setParameter('staff_primary', '1');
            }
        }
        // While the primary site keeps its records apart, a ticket without its own site is the primary site's (keySql()).
        if ($apart) {
            $sql->setParameter('apart', '1');
        }
        try {
            return $fn();
        } finally {
            $em->getFilters()->disable(Doctrine\SiteFilter::NAME);
        }
    }

    /**
     * Whether staff may make a record for client `$clientId` on the site of stored key `$key`: a site served now, whose
     * module does not refuse the client there (clientSiteAccess(..., 'staff'); a failure refuses, logged).
     */
    public static function clientMayUse(\Pimple\Container $di, int $clientId, string $key): bool
    {
        $siteKey = $key === self::PRIMARY ? null : $key;
        $site = self::byKey($di, $siteKey);
        if ($site->key !== $siteKey) {
            return false;
        }
        try {
            // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
            return self::capability($di, $siteKey, 'clientSiteAccess')?->clientSiteAccess($clientId, $site, 'staff') !== false;
        } catch (\Throwable $e) {
            $di['logger']->warning(sprintf('Client #%d was refused on %s for staff: %s', $clientId, $site->host, $e->getMessage()));

            return false;
        }
    }

    /**
     * The sites staff can make a record for client `$clientId` on: names() that clientMayUse().
     *
     * @return array<string, string>
     */
    public static function namesFor(\Pimple\Container $di, int $clientId): array
    {
        return array_filter(self::names($di), static fn (string $key): bool => self::clientMayUse($di, $clientId, $key), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Runs `$fn` on the site of stored key `$key` that staff chose for a new record of client `$clientId` (an order and
     * its invoice, a ticket, an invoice or a quote), so it takes that key; null or '' runs it on the client's own site (on()), whatever host
     * staff are on.
     *
     * @throws InformationException when the client may not use that site now (clientMayUse())
     */
    public static function onClientSite(\Pimple\Container $di, int $clientId, mixed $key, callable $fn): mixed
    {
        if ($key === null || $key === '') {
            return self::on($di, 'client', $clientId, $fn);
        }
        if (!is_string($key) || !self::clientMayUse($di, $clientId, $key)) {
            throw new InformationException('The client cannot use this site.');
        }

        return self::onKey($di, $key, $fn);
    }

    /**
     * What `$site` (default current()) offers clients and guests of `$resource` (one of VISIBILITY): null for everything,
     * else the ids (codes for 'currency') it offers; see "What a site offers" in the class comment. Asked once per
     * request for each site and resource. Staff bypass it unless the caller is selecting an automatic renewal promotion.
     * Currencies kept for payments only ("Offer in the store and client area" off) are left out, with or without a site module.
     *
     * @return list<int>|list<string>|null
     */
    public static function visible(\Pimple\Container $di, string $resource, ?self $site = null, bool $forRenewal = false): ?array
    {
        if (!in_array($resource, self::VISIBILITY, true)) {
            throw new \InvalidArgumentException('Unknown resource ' . $resource);
        }
        if (!$forRenewal && self::staffArea($di)) {
            return null;
        }
        // ClientFence core patch (CF-420): a currency staff keep for payments only is offered on no site, with or
        // without a site module (Currency\Service::inStore()).
        if (self::providers($di) === []) {
            return $resource === 'currency' ? \ClientFence\Mod\Currency\Service::inStore($di, null) : null;
        }
        $site ??= self::current($di);

        $visible = RequestCache::remember($di, 'site.visible.' . $site->key . '.' . $resource, static function () use ($di, $resource, $site): ?array {
            try {
                // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
                $answer = self::capability($di, $site->key, 'visibility')?->visibility($resource, $site);
                if ($answer === null) {
                    return null;
                }
                $valid = is_array($answer) && array_is_list($answer) && array_filter($answer, $resource === 'currency'
                    ? static fn (mixed $code): bool => !is_string($code) || preg_match('/^[A-Z]{3}\z/', $code) !== 1
                    : static fn (mixed $id): bool => !(is_int($id) || (is_string($id) && ctype_digit($id))) || (int) $id < 1) === [];
                if ($valid) {
                    return array_values(array_unique($resource === 'currency' ? $answer : array_map(intval(...), $answer)));
                }
                $problem = 'it answered with no valid list';
            } catch (\Throwable $e) {
                $problem = $e->getMessage();
            }
            // A site whose module cannot say what it offers offers nothing, never another site's catalogue.
            $di['logger']->warning(sprintf('The site %s offers no %s now: %s', $site->host, $resource, $problem));

            return [];
        });

        return $resource === 'currency' ? \ClientFence\Mod\Currency\Service::inStore($di, $visible) : $visible;
    }

    /** Whether `$site` (default current()) offers `$id` of `$resource` (a currency code for 'currency'); see visible(). */
    public static function shows(\Pimple\Container $di, string $resource, int|string|null $id, ?self $site = null): bool
    {
        $visible = self::visible($di, $resource, $site);

        return $visible === null || in_array($resource === 'currency' ? (string) $id : (int) $id, $visible, true);
    }

    /**
     * Runs `$fn` on the site that help desk `$helpdeskId`'s mailbox takes mail for (Support\MailImport): the tickets it
     * opens are on that site (stamp()) and the emails to their senders are built there. The one site module that has
     * helpdeskSite(int $helpdeskId): ?\ClientFence\Site answers with one of its sites as siteByKey() does, or null (none
     * of its sites: `$fn` runs as it is). Without a site module it only runs `$fn`.
     *
     * @throws InformationException when the module fails or answers with no site it serves now: the mail waits in its
     *                              mailbox rather than become another site's ticket
     */
    public static function onHelpdesk(\Pimple\Container $di, int $helpdeskId, callable $fn): mixed
    {
        if (self::providers($di) === []) {
            return $fn();
        }
        $module = '';
        try {
            // A site module that cannot run cannot say which help desks are its own (as resolve()).
            foreach (self::providers($di) as $name) {
                if (($reason = $di['mod']($name)->cannotRun()) !== null) {
                    throw new SiteUnavailableException(strtr(...$reason));
                }
            }
            [$module, $service] = self::offer($di, null, 'helpdeskSite') ?? ['', null];
            // @phpstan-ignore method.notFound (offer() returns only a service that has the method)
            $site = $service?->helpdeskSite($helpdeskId);
        } catch (\Throwable $e) {
            $di['logger']->warning(sprintf('The site of help desk #%d could not be read: %s', $helpdeskId, $e->getMessage()));
            $site = false;
        }
        if ($site === null) {
            return $fn();
        }
        $key = $site instanceof self && $site->key !== null ? $module . '/' . $site->key : '';
        if ($key === '' || self::byKey($di, $key)->key !== $key) {
            throw new InformationException('This site is not available.');
        }

        return self::within($di, self::byKey($di, $key), $fn);
    }

    /** Whether this is a staff request (the admin area or the admin API): what a site offers clients never limits staff. */
    private static function staffArea(\Pimple\Container $di): bool
    {
        $request = isset($di['request']) ? $di['request'] : null;
        if (!$request instanceof Request) {
            return false;
        }
        $path = RequestFactory::getRoutePath($request);
        $admin = rtrim(defined('ADMIN_PREFIX') ? (string) ADMIN_PREFIX : '/admin', '/');

        // @phpstan-ignore notIdentical.alwaysTrue (ADMIN_PREFIX is a config value: a prefix of "/" leaves it empty)
        return ($admin !== '' && ($path === $admin || str_starts_with($path, $admin . '/'))) || str_starts_with($path, '/api/admin/');
    }

    /**
     * The key the client area's records must have on the request's site ('' for the primary site) when its site module
     * keeps the sites' records apart (strictRecords(), see the class comment), else null. Nothing is asked without a site
     * module.
     */
    public static function recordScope(\Pimple\Container $di): ?string
    {
        if (self::providers($di) === []) {
            return null;
        }

        $site = self::ofRequest($di);

        return self::keepsApart($di, $site) ? ($site->key ?? '') : null;
    }

    /** Whether `$site`'s module keeps its records apart (strictRecords()); asked once a request per site. */
    private static function keepsApart(\Pimple\Container $di, self $site): bool
    {
        return RequestCache::remember($di, 'site.apart.' . ($site->key ?? ''), static function () use ($di, $site): bool {
            try {
                // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
                $answer = self::capability($di, $site->key, 'strictRecords')?->strictRecords($site);
                if ($answer !== null && !is_bool($answer)) {
                    throw new \UnexpectedValueException(__trans('The site returned an invalid record isolation policy.'));
                }

                return $answer === true;
            } catch (\Throwable $e) {
                // A policy that cannot be read keeps the client area to the site's records.
                $di['logger']->warning(sprintf('The records of %s are kept to that site: %s', $site->host, $e->getMessage()));

                return true;
            }
        });
    }

    /**
     * The SQL of a record's stored key (storedKey()) from its own `site` column `$own` and its client's `$client`: the
     * client's for a row without one, except while the primary site keeps its records apart, where that row is the
     * primary site's (NULL).
     */
    public static function keySql(\Pimple\Container $di, string $own, string $client, bool $preservePrimary = false): string
    {
        $key = self::active($di) && self::keepsApart($di, self::primary()) ? $own : "COALESCE({$own}, {$client})";

        return $preservePrimary ? $key : "NULLIF({$key}, '')";
    }

    /** Whether a client-area record with effective key `$site` (null or empty for primary) is in recordScope(). */
    public static function inScope(\Pimple\Container $di, ?string $site): bool
    {
        $scope = self::recordScope($di);

        return $scope === null || ($site ?? '') === $scope;
    }

    /**
     * Whether record `$id` of `$type` (a RECORDS type) is in recordScope(); one that does not exist is (its own lookup
     * says so), unless `$exists` (a file kept after its record was deleted). Read only while the records are kept apart.
     */
    public static function recordInScope(\Pimple\Container $di, string $type, int $id, bool $exists = false): bool
    {
        $scope = self::recordScope($di);
        if ($scope === null) {
            return true;
        }
        $own = self::ownKey($di, $type, $id);

        return $own === null ? !$exists : $own === $scope;
    }

    /**
     * The record's effective key as in keySql() ('' for the primary site), or null without a
     * site module (nothing is read) or for a record that does not exist.
     */
    public static function ownKey(\Pimple\Container $di, string $type, int $id): ?string
    {
        if (!self::active($di)) {
            return null;
        }
        $key = self::readStoredKey($di, self::RECORDS[$type], $id);

        return $key === false ? null : ($key ?? '');
    }

    /**
     * The condition a client-area list adds for recordScope() on the effective key (keySql() of `$column` and the
     * client of `$clientId`; null: the row's own `$column` only), with its parameter: named `:$name` when given, else
     * positional; null while the records are not kept apart.
     *
     * @return array{0: string, 1: array<int|string, string>}|null
     */
    public static function scopeSql(\Pimple\Container $di, string $column, ?string $clientId, ?string $name = null): ?array
    {
        $scope = self::recordScope($di);

        if ($scope === null) {
            return null;
        }
        // ClientFence core patch: lists use the same effective record site as direct access; a null $clientId (emails, stamped where they were built) compares the row's own site.
        $key = $clientId === null ? $column : self::keySql($di, $column, "(SELECT cf_scope.site FROM client cf_scope WHERE cf_scope.id = {$clientId})", preservePrimary: true);

        return ["COALESCE({$key}, '') = " . ($name === null ? '?' : ':' . $name), $name === null ? [$scope] : [$name => $scope]];
    }

    /**
     * The stored key of a record (a RECORDS type): its own, else its client's (keySql()); null for the primary site.
     * Nothing is read without a site module.
     */
    public static function storedKey(\Pimple\Container $di, string $type, int $id, bool $preservePrimary = false): ?string
    {
        $table = self::RECORDS[$type] ?? null;
        // Without a site module no row has a key: nothing is read.
        if ($table === null || $id < 1 || self::providers($di) === []) {
            return null;
        }
        try {
            $key = self::readStoredKey($di, $table, $id, $preservePrimary);
        } catch (\Throwable $e) {
            $di['logger']->warning(sprintf('The site of %s #%d could not be read: %s', $type, $id, $e->getMessage()));

            return null;
        }

        return is_string($key) ? $key : null;
    }

    private static function readStoredKey(\Pimple\Container $di, string $table, int $id, bool $preservePrimary = false): mixed
    {
        return $table === 'client' || $table === 'email_queue'
            ? $di['dbal']->fetchOne("SELECT site FROM {$table} WHERE id = ?", [$id])
            : $di['dbal']->fetchOne('SELECT ' . self::keySql($di, 'r.site', 'c.site', $preservePrimary) . " FROM `{$table}` r LEFT JOIN client c ON c.id = r.client_id WHERE r.id = ?", [$id]);
    }

    /** Whether a site module is switched on: without one every record is on the primary site. */
    public static function active(\Pimple\Container $di): bool
    {
        return self::providers($di) !== [];
    }

    /** The site of a stored key (null: the primary site); see the class comment. Worked out once per request. */
    public static function byKey(\Pimple\Container $di, ?string $key): self
    {
        return self::resolveStoredKey($di, $key, false);
    }

    /** Resolves a stored key without substituting the primary site for an unavailable one. */
    public static function byKeyStrict(\Pimple\Container $di, ?string $key): self
    {
        return self::resolveStoredKey($di, $key, true);
    }

    private static function resolveStoredKey(\Pimple\Container $di, ?string $key, bool $strict): self
    {
        // '' is a record stamped on the primary site (onKey(PRIMARY)), as null is.
        if ($key === null || $key === '') {
            return self::primary();
        }

        return RequestCache::remember($di, ($strict ? 'site.strict.key.' : 'site.key.') . $key, static function () use ($di, $key, $strict): self {
            [$module, $own] = explode('/', $key, 2) + [1 => ''];
            $problem = in_array($module, self::providers($di), true) ? null : 'its module is not switched on or serves no sites';
            try {
                if ($problem === null && ($reason = $di['mod']($module)->cannotRun()) !== null) {
                    $problem = strtr(...$reason);
                }
                if ($problem === null) {
                    $site = $di['mod_service']($module)->siteByKey($own);
                    if ($site instanceof self && $site->key === $own && self::serves($site, self::hostOf($site->url))) {
                        return new self($site->url, $site->host, $key);
                    }
                    $problem = 'its module answered with no valid site';
                }
            } catch (\Throwable $e) {
                if ($strict) {
                    throw new SiteUnavailableException(__trans('This site is not available.'), 0, $e);
                }
                $problem = $e->getMessage();
            }
            // A switched-off site module means no sites (owner 2026-11-29): only a lapsed or unknown site waits.
            if ($strict && in_array($module, self::providers($di), true)) {
                throw new SiteUnavailableException(__trans('This site is not available.'));
            }
            $di['logger']->warning(sprintf('The site %s is not available, the primary site is used: %s', $key, $problem));

            return self::primary();
        });
    }

    /**
     * Writes the site of a row just made in `$table` (a RECORDS table or email_queue), as the class comment says.
     * Nothing is written without a site module. A failure is logged: the row stays on the primary site.
     */
    public static function stamp(\Pimple\Container $di, string $table, int $id): void
    {
        if ($id < 1 || (!in_array($table, self::RECORDS, true) && $table !== 'email_queue') || self::providers($di) === []) {
            return;
        }
        $key = self::current($di)->key;
        try {
            if ($table === 'client' || $table === 'email_queue') {
                if ($key !== null) {
                    $di['dbal']->update($table, ['site' => $key], ['id' => $id]);
                }

                return;
            }
            // Inside on() (and not a within() nested in it): the stored key of the record this row is made for.
            $on = isset($di['site_on']) ? $di['site_on'] : null;
            if (is_array($on) && $on[0] === self::current($di)) {
                $key = $on[1];
                if ($key === null && self::keepsApart($di, self::primary())) {
                    // That record is the primary site's (keySql()), and so is this row: not its client's site.
                    return;
                }
            } elseif (self::clientOnApartPrimary($di)) {
                // Not on the client's own site.
                return;
            }
            $di['dbal']->executeStatement("UPDATE `{$table}` SET site = COALESCE(?, (SELECT c.site FROM client c WHERE c.id = `{$table}`.client_id)) WHERE id = ?", [$key, $id]);
        } catch (\Throwable $e) {
            $di['logger']->warning(sprintf('The site of %s #%d was not saved: %s', $table, $id, $e->getMessage()));
        }
    }

    /**
     * Whether the work of record `$id` of `$type` (a RECORDS type, or 'email_queue') waits: its site is a site module's
     * that cannot serve it now (forRecordStrict(), as the waiting code checks it), with that stored key in `$key`.
     */
    public static function waits(\Pimple\Container $di, string $type, int $id, ?string &$key = null): bool
    {
        $key = null;
        if (!self::active($di)) {
            return false;
        }
        try {
            self::forRecordStrict($di, $type, $id, $key);

            return false;
        } catch (SiteUnavailableException) {
            // A key that could not be read is no waiting site.
            return $key !== null && $key !== '';
        }
    }

    /**
     * Staff move one waiting record (waits()) to the primary site on purpose (owner 2026-12-01): its work then runs there
     * on its next normal run, with the primary site's settings. Only that row changes: its client and other records
     * keep their sites. A record of a RECORDS type takes the empty key (the primary site even while its client is on
     * another), a queued email no key. Logged with the site it left and the staff member.
     *
     * @return string the stored key of the site it left
     *
     * @throws InformationException when the record's work does not wait (its site can serve, or no site module)
     */
    public static function moveToPrimary(\Pimple\Container $di, string $type, int $id, \Model_Admin $staff): string
    {
        if ($type === 'client' || !self::waits($di, $type, $id, $key)) {
            throw new InformationException('Only a record whose site is not available now can be moved to the main site.');
        }
        $key = (string) $key;
        $di['dbal']->update($type === 'email_queue' ? $type : self::RECORDS[$type], ['site' => $type === 'email_queue' ? null : ''], ['id' => $id]);
        $di['logger']->info('%s #%d moved from site %s to the main site by staff member %s (#%d)', $type === 'email_queue' ? 'Queued email' : ucfirst($type), $id, self::names($di)[$key] ?? $key, $staff->name, $staff->id);

        return $key;
    }

    /**
     * The 503 answer for a web request whose host a module cannot serve now (SiteUnavailableException), or null. Run
     * first thing on every web request (load.php), so nothing is worked out on such a host before the answer.
     */
    public static function unavailable(\Pimple\Container $di, Request $request): ?Response
    {
        try {
            $site = self::ofRequest($di);
        } catch (SiteUnavailableException) {
            // The host is a module's, but it cannot serve it now.
            $site = null;
        }
        if ($site !== null) {
            return null;
        }
        $message = 'This site is not available right now. Please try again later.';
        // API calls get the API's own error format, as during maintenance.
        if (preg_match('#^/api(/|$)#', RequestFactory::getRoutePath($request)) === 1) {
            return (new ApiResponseFactory())->error(new SiteUnavailableException($message, 503));
        }

        // The update page's style (load.php): no link, name or asset of another site.
        return new Response('<!doctype html><html><head><meta charset="utf-8"><title>Not available</title></head>'
            . '<body style="font-family:sans-serif;text-align:center;padding:4rem 1rem;"><h1>Not available</h1><p>' . $message . '</p></body></html>', 503, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** scheme://host[:port], as the browser's Origin header names the site. */
    public function origin(): string
    {
        return strtolower((string) parse_url($this->url, PHP_URL_SCHEME)) . '://' . $this->host;
    }

    /**
     * The site of `$request` (null: no request, as in the console): the primary one unless a module serves its host.
     *
     * @throws SiteUnavailableException when the module that serves the host cannot serve it now
     */
    public static function resolve(\Pimple\Container $di, ?Request $request): self
    {
        $primary = self::primary();
        try {
            $host = $request === null ? '' : strtolower($request->getHttpHost());
        } catch (\UnexpectedValueException) {
            // A malformed Host header gets the primary site, as before.
            return $primary;
        }
        if ($host === '' || $host === $primary->host) {
            return $primary;
        }

        // A site module that cannot run here cannot say which hosts are its own: no host but the primary one gets a site
        // that may be another's.
        $providers = self::providers($di);
        foreach ($providers as $module) {
            if (($reason = $di['mod']($module)->cannotRun()) !== null) {
                $di['logger']->warning(sprintf('The %s module cannot answer for the host %s: %s', $module, $host, strtr(...$reason)));

                throw new SiteUnavailableException(strtr(...$reason));
            }
        }
        foreach ($providers as $module) {
            try {
                $service = $di['mod_service']($module);
            } catch (\Throwable $e) {
                // Only site() may say a host is unavailable: a module that cannot load is skipped, as before.
                $di['logger']->warning(sprintf('The %s module could not answer for the host %s: %s', $module, $host, $e->getMessage()));

                continue;
            }
            try {
                $site = $service->site($host);
                if ($site === null) {
                    continue;
                }
                if ($site instanceof self && self::serves($site, $host)) {
                    // The stored key names the module too, so two modules' sites never share one.
                    return new self($site->url, $site->host, $module . '/' . $site->key);
                }
                $problem = 'it answered with a site that is not on that host';
            } catch (SiteUnavailableException $e) {
                $di['logger']->warning(sprintf('The %s module cannot serve the host %s now: %s', $module, $host, $e->getMessage()));

                throw $e;
            } catch (\Throwable $e) {
                $problem = $e->getMessage();
            }
            $di['logger']->warning(sprintf('The %s module could not answer for the host %s: %s', $module, $host, $problem));
        }

        return $primary;
    }

    /** @return list<string> the switched-on modules (sorted by name) whose manifest declares "sites": true */
    private static function providers(\Pimple\Container $di): array
    {
        // Every new record and client email asks (stamp(), forRecord()), so the list is kept between requests in
        // $di['cache'] (one read per request) until an extension changes (forgetProviders()) or a core update clears it.
        return RequestCache::remember($di, 'site.providers', static fn (): array => isset($di['cache'])
            ? $di['cache']->get(self::PROVIDERS, static function (\Symfony\Contracts\Cache\ItemInterface $item, bool &$save) use ($di): array {
                $providers = self::findProviders($di);
                // A list that could not be read is not kept: the next request reads it again.
                $save = $providers !== null;

                return $providers ?? [];
            })
            : self::findProviders($di) ?? []);
    }

    /**
     * The Service of the site module that offers `$method` for stored key `$key` (null: the primary site or an old
     * record), or null when none does; see "Optional capabilities" in the class comment.
     *
     * @throws SiteUnavailableException when the module `$key` names is switched on but cannot run here
     */
    public static function capability(\Pimple\Container $di, ?string $key, string $method): ?object
    {
        return self::offer($di, $key, $method)[1] ?? null;
    }

    /**
     * capability() with the name of the module that answers.
     *
     * @return array{0: string, 1: object}|null
     */
    private static function offer(\Pimple\Container $di, ?string $key, string $method): ?array
    {
        $modules = self::providers($di);
        if ($key !== null) {
            $modules = array_intersect($modules, [explode('/', $key, 2)[0]]);
        }
        $offers = [];
        foreach ($modules as $module) {
            if (($reason = $di['mod']($module)->cannotRun()) !== null) {
                if ($key !== null) {
                    throw new SiteUnavailableException(strtr(...$reason));
                }
                // A module that cannot run offers nothing for the primary site; its own hosts get the 503 (resolve()).
                $di['logger']->warning(sprintf('The %s module cannot answer %s: %s', $module, $method, strtr(...$reason)));

                continue;
            }
            $service = $di['mod_service']($module);
            // Only a public method offers: a private helper of the same name is not the module's answer.
            if (method_exists($service, $method) && (new \ReflectionMethod($service, $method))->isPublic()) {
                $offers[] = [$module, $service];
            }
        }
        if (count($offers) > 1) {
            // Two modules deciding the primary site would each apply their own policy: neither does.
            $di['logger']->warning(sprintf('More than one site module answers %s for the primary site: none is asked', $method));

            return null;
        }

        return $offers[0] ?? null;
    }

    /**
     * The identity values of `$site` (default: current()) from its module (see "The site's identity" in the class
     * comment); [] for the primary site and without an answer.
     *
     * @return array{company?: array<string, string|null>, company_locales?: array<string, array<string, string|null>>, language?: string, theme?: string, from_email?: string, from_name?: string, terms_url?: string, privacy_url?: string}
     *
     * @throws \UnexpectedValueException when the module answers with values of the wrong shape
     */
    public static function presentation(\Pimple\Container $di, ?self $site = null): array
    {
        $site ??= self::current($di);
        if ($site->key === null) {
            return [];
        }

        // Asked for every company value a page or document shows: once per site and request.
        return RequestCache::remember($di, 'site.presentation.' . $site->key, static function () use ($di, $site): array {
            // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
            $answer = self::capability($di, $site->key, 'sitePresentation')?->sitePresentation($site);
            if ($answer === null) {
                return [];
            }
            $values = static fn (mixed $list): bool => is_array($list)
                && array_filter($list, static fn (mixed $value, mixed $key): bool => !is_string($key) || ($value !== null && !is_string($value)), ARRAY_FILTER_USE_BOTH) === [];
            $text = static fn (mixed $value): bool => $value === null || is_string($value);
            $address = static fn (mixed $value): bool => $value === null || $value === '' || (is_string($value) && strlen($value) <= 300
                && filter_var($value, FILTER_VALIDATE_URL) !== false && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true));
            $locales = is_array($answer) ? ($answer['company_locales'] ?? []) : null;
            $valid = is_array($locales) && $values($answer['company'] ?? [])
                && array_filter($locales, static fn (mixed $list, mixed $locale): bool => !is_string($locale) || !$values($list), ARRAY_FILTER_USE_BOTH) === []
                && $text($answer['language'] ?? null) && $text($answer['theme'] ?? null)
                && $text($answer['from_email'] ?? null) && $text($answer['from_name'] ?? null)
                && $address($answer['terms_url'] ?? null) && $address($answer['privacy_url'] ?? null);
            if (!$valid) {
                throw new \UnexpectedValueException(sprintf('The site %s answered sitePresentation with values that are not valid', $site->key));
            }

            return array_filter([
                'company' => $answer['company'] ?? [],
                'company_locales' => $locales,
                'language' => $answer['language'] ?? null,
                'theme' => $answer['theme'] ?? null,
                'from_email' => $answer['from_email'] ?? null,
                'from_name' => $answer['from_name'] ?? null,
                'terms_url' => $answer['terms_url'] ?? null,
                'privacy_url' => $answer['privacy_url'] ?? null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
        });
    }

    /** Called when an extension is activated, deactivated, removed or upgraded (Doctrine\SiteStamp): the list is read again. */
    public static function forgetProviders(\Pimple\Container $di): void
    {
        RequestCache::forget($di, 'site.');
        if (isset($di['cache'])) {
            $di['cache']->delete(self::PROVIDERS);
        }
    }

    /** @return list<string>|null null when the module list cannot be read */
    private static function findProviders(\Pimple\Container $di): ?array
    {
        try {
            $modules = $di['mod_service']('extension')->getCoreAndActiveModules();
            if (!is_array($modules)) {
                return null;
            }
        } catch (\Throwable) {
            // Without the module list the request keeps the primary site, as before.
            return null;
        }

        return array_values(array_filter(
            $modules,
            static function (string $name) use ($di): bool {
                // A broken manifest leaves out only that module, as in the settings search (SettingsIndex).
                try {
                    $mod = $di['mod']($name);

                    return $mod->hasManifest() && ($mod->getManifest()['sites'] ?? null) === true;
                } catch (\Throwable) {
                    return false;
                }
            },
        ));
    }

    /** Whether `$site` is an http(s) site on `$host`, with a base URL and its own identifier. */
    private static function serves(self $site, string $host): bool
    {
        $parts = parse_url($site->url);

        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !isset($parts['query']) && !isset($parts['fragment'])
            && str_ends_with($site->url, '/') && $site->host === $host && $site->key !== null && preg_match(self::KEY, $site->key) === 1
            // The exact authority, as a browser reads it: no user info, backslash or default port in front of the host.
            && str_starts_with(strtolower($site->url), strtolower($parts['scheme']) . '://' . $host . '/');
    }

    /** host[:port] of `$url` in lower case, without the scheme's default port (as Request::getHttpHost() shows it). */
    private static function hostOf(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower(is_array($parts) ? ($parts['scheme'] ?? '') : '');
        $port = is_array($parts) ? ($parts['port'] ?? null) : null;
        $default = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);

        return strtolower((is_array($parts) ? ($parts['host'] ?? '') : '') . ($port === null || $default ? '' : ':' . $port));
    }
}
