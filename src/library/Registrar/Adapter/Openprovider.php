<?php

declare(strict_types=1);
/**
 * Openprovider registrar adapter (ClientFence).
 *
 * Based on the OpenProvider adapter for FOSSBilling by Devife (https://github.com/Devife/fossbilling-registrar-openprovider,
 * Apache-2.0), rewritten for ClientFence. Uses the Openprovider REST API (https://docs.openprovider.com):
 * POST /v1/auth/login gives a bearer token for the other calls; the registrar's test mode uses the sandbox
 * (https://api.sandbox.openprovider.nl; the old http port 8480 no longer answers) with a sandbox account. Each registration and transfer
 * creates an Openprovider customer (contact handle) for each role's details; a contact change updates the owner's handle in place and
 * makes a new handle only for a default contact whose details changed. .us, .eu, .it, .es and .ca names ask what their
 * registry needs on the order form (getDomainFields()): .ca answers go with the domain, the others with the owner's handle.
 */
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

class Registrar_Adapter_Openprovider extends Registrar_AdapterAbstract implements Registrar_TldPrices, Registrar_TransferStatus
{
    private const LIVE_URL = 'https://api.openprovider.eu/v1';
    private const SANDBOX_URL = 'https://api.sandbox.openprovider.nl/v1';
    private const PRICE_SLICE = 75;
    private const NO_REPLY = 3002;
    private const DUPLICATE = 346;
    private const NOT_ACTIVE = 327;
    /** "Authorization failed due to incorrect credentials/invalid token" (https://openprovider.help/books/api-integrations/page/api-error-codes). */
    private const NOT_SIGNED_IN = 196;
    /** Seconds a sign-in is shared; Openprovider's token is valid for 2 days (https://openprovider.help/books/api-integrations/page/how-long-api-bearer-auth-token-is-valid-for). */
    private const TOKEN_KEPT = 3600;
    /** The refusal of a renewal earlier than RENEW_DAYS before the expiry (CF-827, https://openprovider.help/books/api-integrations/page/this-domain-can-only-be-renewed-within-28-days-from-its-expiration-error-received-via-api). */
    public const TOO_EARLY = 19307;
    public const RENEW_DAYS = 28;
    private const NUMBER_TLDS = ['.it', '.es', '.com.es', '.nom.es', '.org.es'];
    private const UNASKED = ['.dk', '.se', '.nu', '.pt', '.com.pt'];

    public $config = [
        'username' => null,
        'password' => null,
    ];

    private ?string $token = null;

    public function __construct($options)
    {
        if (empty($options['username']) || empty($options['password'])) {
            throw new Registrar_Exception(':domain_registrar is not fully configured. Please configure the :missing', [':domain_registrar' => 'Openprovider', ':missing' => 'username and password'], 3001);
        }

        $this->config['username'] = trim((string) $options['username']);
        $this->config['password'] = (string) $options['password'];
    }

    public static function getConfig(): array
    {
        return [
            'label' => __trans('Manages domains on Openprovider through its API. Use an Openprovider API user, allow this server\'s IP address for it, and keep enough account funds for registrations and renewals. Openprovider auto-renewal is turned off for every domain: ClientFence renews a domain when its renewal invoice is paid. With test mode on, enter the username and password of your Openprovider sandbox account.'),
            'form' => [
                'username' => ['text', [
                    'label' => __trans('Username'),
                    'description' => __trans('Your Openprovider API username.'),
                    'required' => true,
                ]],
                'password' => ['password', [
                    'label' => __trans('Password'),
                    'required' => true,
                    'secret' => true,
                ]],
            ],
        ];
    }

    public static function getSecretFields(): array
    {
        return ['password'];
    }

    public static function getDomainFields(string $tld, string $action = 'register'): array
    {
        // The same questions as Realtime Register's (CF-828, GitHub #122), for registrations and transfers; whether the .it owner is a company is in the client's details.
        return in_array(strtolower($tld), ['.us', '.eu', '.ca', ...self::NUMBER_TLDS], true)
            ? array_diff_key(Registrar_Adapter_Realtimeregister::getDomainFields($tld, $action), ['it_entity_type' => true]) : [];
    }

    public function isDomainAvailable(Registrar_Domain $domain): bool
    {
        if (in_array(strtolower((string) $domain->getTld()), self::UNASKED, true)) {
            throw new Registrar_Exception(':tld domains need registry details ClientFence does not ask for: register them at :registrar directly.', [':tld' => $domain->getTld(), ':registrar' => 'Openprovider']);
        }

        $result = $this->check($domain);
        if ($result['status'] === 'free' && !empty($result['is_premium'])) {
            throw new Registrar_Exception('Premium domains cannot be registered.');
        }
        // An accented name of an extension with a list of languages needs one; where we cannot tell it, refused before the client pays (CF-833).
        if ($result['status'] === 'free' && str_starts_with($this->name($domain)['name'], 'xn--') && $this->idnScript($domain) === null
            && !empty($this->request('GET', '/tlds/' . ltrim((string) $domain->getTld(), '.'))['supported_idn_scripts'])) {
            throw new Registrar_Exception('Internationalized domain names cannot be registered through :registrar.', [':registrar' => 'Openprovider']);
        }

        return $result['status'] === 'free';
    }

    public function isDomaincanBeTransferred(Registrar_Domain $domain): bool
    {
        $result = $this->check($domain);
        // A premium name costs more than the TLD's transfer price.
        if ($result['status'] === 'active' && !empty($result['is_premium'])) {
            throw new Registrar_Exception('Premium domains cannot be transferred.');
        }

        return $result['status'] === 'active';
    }

    public function modifyNs(Registrar_Domain $domain): bool
    {
        $path = '/domains/' . $this->domainId($domain);
        $info = $this->request('GET', $path);
        $body = ['name_servers' => $this->nameservers($domain)];
        $names = static fn (array $servers): array => array_map(static fn (string $name): string => strtolower(rtrim($name, '.')), array_column($servers, 'name'));
        $old = $names($info['name_servers'] ?? []);
        $new = $names($body['name_servers']);
        if (!empty($info['is_dnssec_enabled']) && (array_diff($old, $new) || array_diff($new, $old))) {
            $body['is_dnssec_enabled'] = false;
            $this->getLog()->info(sprintf('Turning off DNSSEC at Openprovider for the nameserver change on %s.', $domain->getName()));
        }
        $this->request('PUT', $path, $body);

        return true;
    }

    public function modifyContact(Registrar_Domain $domain): bool
    {
        $id = $this->domainId($domain);
        // A new owner handle is an owner change (a trade, possibly with a fee) for many extensions: the owner is edited in place (GitHub #121).
        $info = $this->request('GET', '/domains/' . $id);
        $owner = (string) ($info['owner_handle'] ?? '');
        if ($owner === '') {
            throw new Registrar_Exception(':registrar returned an unreadable response for :command', [':registrar' => 'Openprovider', ':command' => 'domains/' . $id]);
        }
        $current = $this->request('GET', '/customers/' . rawurlencode($owner), ['with_additional_data' => 'true']);
        $c = $this->roleContact($domain, 'registrant');
        $same = static fn (mixed $a, mixed $b): bool => mb_strtolower(trim((string) $a)) === mb_strtolower(trim((string) $b));
        if (!$same($current['name']['first_name'] ?? '', $c->getFirstName()) || !$same($current['name']['last_name'] ?? '', $c->getLastName())
            || !$same($current['company_name'] ?? '', $c->getCompany())) {
            throw new Registrar_Exception('The domain owner\'s name or company cannot be changed here: at :registrar that can be an owner change with a fee.', [':registrar' => 'Openprovider']);
        }
        $this->customer($domain, $c, $owner, kept: $current['extension_additional_data'] ?? []);

        // A role that is the registrant has the owner's handle; a default contact keeps its handle while its details stay the same.
        $h = $this->roleHandles($domain, fn (Registrar_Domain_Contact $c): string => $this->customer($domain, $c, '', (string) ($info['admin_handle'] ?? '')), [spl_object_id($c) => $owner]);
        $this->request('PUT', '/domains/' . $id, ['admin_handle' => $h['admin'], 'tech_handle' => $h['tech'], 'billing_handle' => $h['billing']]);

        return true;
    }

    public function transferDomain(Registrar_Domain $domain): bool
    {
        // The code is optional: .uk transfers before 11 May 2027 have none (the owner changes the IPS tag instead).
        $this->request('POST', '/domains/transfer', ['domain' => $this->name($domain)] + array_filter(['auth_code' => trim((string) $domain->getEpp())]) + [
            'autorenew' => 'off',
            'is_dnssec_enabled' => false,
            'is_private_whois_enabled' => (bool) $domain->getPrivacyEnabled(),
            'name_servers' => $this->nameservers($domain),
        ] + $this->caData($domain) + $this->handles($domain));

        return true;
    }

    public function getTransferStatus(Registrar_Domain $domain): array
    {
        $status = (string) ($this->request('GET', '/domains/' . $this->domainId($domain))['status'] ?? '');

        // ACT active, FAI failed; REQ (requested), SCH (scheduled) and PEN (awaiting approval) are still under way.
        return ['status' => match ($status) {
            'ACT' => Registrar_TransferStatus::COMPLETED,
            'FAI' => Registrar_TransferStatus::FAILED,
            default => Registrar_TransferStatus::PENDING,
        }, 'message' => $status];
    }

    public function getDomainDetails(Registrar_Domain $domain): Registrar_Domain
    {
        $path = '/domains/' . $this->domainId($domain);
        $info = $this->request('GET', $path);
        $renewal = strtotime((string) ($info['renewal_date'] ?? ''));
        if (isset($info['autorenew']) && $info['autorenew'] !== 'off' && $renewal && !empty($this->_order->expires_at)
            && substr((string) $this->_order->expires_at, 0, 10) <= date('Y-m-d', $renewal)) {
            try {
                $this->request('PUT', $path, ['autorenew' => 'off']);
            } catch (Registrar_Exception $e) {
                $this->getLog()->warn(sprintf('Openprovider auto-renewal of %s is still on: %s', $domain->getName(), $e->getMessage()));
            }
        }

        $details = new Registrar_Domain();
        $details->setSld($domain->getSld());
        $details->setTld($domain->getTld());
        $details->setRegistrationTime(strtotime((string) ($info['creation_date'] ?? '')) ?: null);
        $details->setExpirationTime($renewal ?: strtotime((string) ($info['expiration_date'] ?? '')) ?: $domain->getExpirationTime());
        $details->setLocked(!empty($info['is_locked']));
        $details->setPrivacyEnabled(!empty($info['is_private_whois_enabled']));
        $details->setEpp($domain->getEpp());
        $i = 1;
        foreach ($info['name_servers'] ?? [] as $host) {
            if ($i <= 5 && trim((string) ($host['name'] ?? '')) !== '') {
                $details->{'setNs' . $i++}(strtolower(trim((string) $host['name'])));
            }
        }
        // Openprovider returns contact handles, not contacts: keep ClientFence's copy.
        if ($domain->getContactRegistrar() instanceof Registrar_Domain_Contact) {
            foreach (['Registrar', 'Admin', 'Tech', 'Billing'] as $role) {
                $details->{'setContact' . $role}($domain->getContactRegistrar());
            }
        }

        return $details;
    }

    public function getEpp(Registrar_Domain $domain): string
    {
        $id = $this->domainId($domain);
        $read = function () use ($id): string {
            try {
                return (string) ($this->request('GET', '/domains/' . $id . '/authcode', ['auth_code_type' => 'external'])['auth_code'] ?? '');
            } catch (Registrar_Exception $e) {
                return match ($e->getCode()) {
                    319 => '',
                    393 => self::EPP_EMAILED,
                    default => throw $e,
                };
            }
        };
        $code = $read();
        if ($code !== '') {
            return $code;
        }
        // An empty code means none is set yet: a reset makes one (GitHub #124). Extensions without codes (.uk) refuse
        // the reset: the empty code then stands.
        try {
            $reset = $this->request('POST', '/domains/' . $id . '/authcode/reset', ['id' => $id, 'auth_code_type' => 'external']);
        } catch (Registrar_Exception $e) {
            return $e->getCode() === 393 ? self::EPP_EMAILED : '';
        }
        $code = (string) ($reset['auth_code'] ?? '') ?: $read();

        return $code === '' && !empty($reset['success']) ? self::EPP_EMAILED : $code;
    }

    public function registerDomain(Registrar_Domain $domain): ?bool
    {
        // Openprovider keeps the comment with the domain: it tells this order's registration from any other domain in the account.
        $comment = 'ClientFence order ' . ($this->_order->id ?? '');
        $script = $this->idnScript($domain);
        $body = [
            'domain' => $this->name($domain),
            'period' => min(10, max(1, (int) $domain->getRegistrationPeriod())),
            'unit' => 'y',
            'autorenew' => 'off',
            'is_dnssec_enabled' => false,
            'is_private_whois_enabled' => (bool) $domain->getPrivacyEnabled(),
            'name_servers' => $this->nameservers($domain),
            'comments' => $comment,
        ] + ($script === null ? $this->caData($domain) : ['additional_data' => ['idn_script' => $script]]) + $this->handles($domain);

        try {
            $result = $this->request('POST', '/domains', $body);
        } catch (Registrar_Exception $e) {
            // A lost reply can hide a registration that went through, now or on an earlier try (then "duplicate"): the account says (GitHub #119).
            if (!in_array($e->getCode(), [self::NO_REPLY, self::DUPLICATE], true)) {
                throw $e;
            }

            try {
                $result = $this->domainRow($domain, $comment);
            } catch (Registrar_Exception) {
                throw $e;
            }
            $this->getLog()->warn(sprintf('Openprovider has a registration request for %s matching this order.', $domain->getName()));
        }

        return match ($result['status'] ?? '') {
            'REQ', 'SCH', 'PEN' => null,
            // Openprovider takes no second request while the failed one is there.
            'FAI' => throw new Registrar_Exception('The registration failed. Delete the failed request at :registrar, then click Retry.', [':registrar' => 'Openprovider']),
            default => true,
        };
    }

    public function renewDomain(Registrar_Domain $domain): bool
    {
        $id = $this->domainId($domain);

        try {
            $this->request('POST', '/domains/' . $id . '/renew', ['period' => max(1, (int) $domain->getRegistrationPeriod())]);
        } catch (Registrar_Exception $e) {
            $info = $e->getCode() === self::NOT_ACTIVE ? $this->request('GET', '/domains/' . $id) : [];
            if (($info['status'] ?? '') === 'RRQ') {
                throw new Registrar_Exception('The restore of :domain is being processed at :registrar. Try again later.', [':domain' => $domain->getName(), ':registrar' => 'Openprovider']);
            }
            // In the soft quarantine a restore costs one renewal and adds that year; after it, staff decide on the extra fee (CF-829, CF-901).
            if (($info['status'] ?? '') === 'DEL' && strtotime((string) ($info['soft_quarantine_expiry_date'] ?? '')) > time()) {
                if ((int) $domain->getRegistrationPeriod() > 1) {
                    throw new Registrar_Exception('Restore :domain and add the remaining years at :registrar, then click Retry.', [':domain' => $domain->getName(), ':registrar' => 'Openprovider']);
                }
                $this->request('POST', '/domains/' . $id . '/restore', ['id' => $id]);

                return true;
            }
            if (($info['status'] ?? '') !== 'DEL' || !($until = strtotime((string) ($info['restorable_until'] ?? '')))) {
                throw $e;
            }

            throw new Registrar_Exception(':domain has expired and must be restored at :registrar, for an extra fee, before it can be renewed. This is possible until :date.', [':domain' => $domain->getName(), ':registrar' => 'Openprovider', ':date' => date('Y-m-d', $until)]);
        }

        return true;
    }

    public function deleteDomain(Registrar_Domain $domain): bool
    {
        try {
            $this->request('PUT', '/domains/' . $this->domainId($domain), ['autorenew' => 'off']);
        } catch (Registrar_Exception $e) {
            $this->getLog()->warn(sprintf('Openprovider did not turn off the auto-renewal of %s: %s', $domain->getName(), $e->getMessage()));
        }

        return true;
    }

    public function enablePrivacyProtection(Registrar_Domain $domain): bool
    {
        $this->request('PUT', '/domains/' . $this->domainId($domain), ['is_private_whois_enabled' => true]);

        return true;
    }

    public function disablePrivacyProtection(Registrar_Domain $domain): bool
    {
        $this->request('PUT', '/domains/' . $this->domainId($domain), ['is_private_whois_enabled' => false]);

        return true;
    }

    public function lock(Registrar_Domain $domain): bool
    {
        $this->request('PUT', '/domains/' . $this->domainId($domain), ['is_locked' => true]);

        return true;
    }

    public function unlock(Registrar_Domain $domain): bool
    {
        $this->request('PUT', '/domains/' . $this->domainId($domain), ['is_locked' => false]);

        return true;
    }

    /** The account's one-year price per action of the active TLDs (GET /tlds), in the reseller's currency ("reseller", not the TLD's "product" currency). */
    public function getTldPrices(array $tlds = []): array
    {
        if ($tlds === []) {
            $offset = 0;
            do {
                // Not only_names: Openprovider refuses it with code 299 (GitHub #96); the plain list is the 1.0.63 request without prices.
                $page = $this->request('GET', '/tlds', ['status' => 'ACT', 'limit' => 1000, 'offset' => $offset]);
                $rows = (array) ($page['results'] ?? []);
                foreach ($rows as $row) {
                    $tlds[] = '.' . strtolower(ltrim($row['name'], '.'));
                }
                $offset += count($rows);
            } while ($rows !== [] && $offset < (int) ($page['total'] ?? 0));
            // Not offered for sale; a shop that has them on sale asks for them by name and keeps their prices.
            $tlds = array_diff($tlds, self::UNASKED);
        }

        $now = array_slice($tlds, 0, self::PRICE_SLICE);
        // ListTlds requires unindexed query keys for a batch.
        $extensions = array_map(static fn (string $tld): string => 'extensions=' . rawurlencode(ltrim($tld, '.')), $now);
        $reply = $now === [] ? [] : $this->request('GET', '/tlds?' . implode('&', $extensions), ['status' => 'ACT', 'with_price' => 'true', 'limit' => self::PRICE_SLICE]);
        $price = static fn (mixed $p, int $years = 1): ?float => is_numeric($p['reseller']['price'] ?? null) ? (float) $p['reseller']['price'] / $years : null;
        $currency = '';
        $prices = [];
        foreach ((array) ($reply['results'] ?? []) as $row) {
            $p = is_array($row['prices'] ?? null) ? $row['prices'] : [];
            $minYears = max(1, (int) ($row['min_period'] ?? 1));
            // reseller_price is the account's own price (membership, discounts), create_price the list price (CF-822). A promotion ends, so it does not count.
            $own = $p['reseller_price'] ?? null;
            $register = $price($own['promotion_details']['non_promo_price'] ?? $own) ?? $price($p['create_price'] ?? null);
            $renew = $price($p['renew_price'] ?? null, $minYears);
            $costs = [
                'register' => $register === null ? null : $register - ($minYears - 1) * ($renew ?? $register / $minYears),
                'renew' => $renew,
                // Openprovider lists a transfer price also for a TLD it does not transfer.
                'transfer' => ($row['transfer_available'] ?? true) ? $price($p['transfer_price'] ?? null) : null,
            ];
            // A TLD without a price is not priced, and says nothing about the currency.
            if (array_filter($costs, 'is_float') === []) {
                continue;
            }
            $maxYears = $row['max_period'] ?? null;
            $prices['.' . strtolower(ltrim($row['name'], '.'))] = $costs + ['min_years' => $minYears] + (is_numeric($maxYears) && (int) $maxYears >= $minYears ? ['max_years' => (int) $maxYears] : []);
            // A slice may have only renewal or transfer prices: any of them names the currency.
            $currency = $currency !== '' ? $currency : strtoupper((string) ($p['create_price']['reseller']['currency'] ?? $own['reseller']['currency'] ?? $p['renew_price']['reseller']['currency'] ?? $p['transfer_price']['reseller']['currency'] ?? ''));
        }

        return ['currency' => $currency !== '' ? $currency : 'EUR', 'prices' => $prices, 'remaining' => array_slice($tlds, self::PRICE_SLICE)];
    }

    /** One API call; returns its data. A refusal (code other than 0) is a registrar error with Openprovider's reason. */
    private function request(string $method, string $path, array $body = [], bool $login = false, bool $again = false): array
    {
        $options = ['timeout' => 60];
        if (!$login) {
            $options['auth_bearer'] = $this->token ??= $this->signIn();
        }
        $options[$method === 'GET' ? 'query' : 'json'] = $body;

        try {
            $response = $this->getHttpClient()->request($method, ($this->_testMode ? self::SANDBOX_URL : self::LIVE_URL) . $path, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            $this->getLog()->err('Openprovider ' . $method . ' ' . $path . ' HTTP error: ' . $e->getMessage());

            throw new Registrar_Exception('Could not reach :registrar: :error', [':registrar' => 'Openprovider', ':error' => $path], self::NO_REPLY);
        }

        $reply = json_decode($content, true);
        // A refused token stops the call before anything is done, so the call is repeated, once, with a new sign-in.
        if (!$login && !$again && ($status === 401 || (int) ($reply['code'] ?? 0) === self::NOT_SIGNED_IN)) {
            $this->token = $this->signIn($this->token);

            return $this->request($method, $path, $body, again: true);
        }
        if (!is_array($reply) || !isset($reply['code'])) {
            throw new Registrar_Exception(':registrar returned an unreadable response for :command', [':registrar' => 'Openprovider', ':command' => $method . ' ' . $path]);
        }
        if ((int) $reply['code'] !== 0) {
            $this->getLog()->err(sprintf('Openprovider %s %s refused: %s %s', $method, $path, $reply['code'], $reply['desc'] ?? ''));

            // 399 is a registry's refusal: its reason is in data, desc only points to a help page.
            $reason = (int) $reply['code'] === 399 && is_string($reply['data'] ?? null) && trim($reply['data']) !== '' ? $reply['data'] : ($reply['desc'] ?? $reply['code']);

            throw new Registrar_Exception(':registrar refused the request: :error', [':registrar' => 'Openprovider', ':error' => (string) $reason], in_array((int) $reply['code'], [319, 393, self::DUPLICATE, self::NOT_ACTIVE, self::TOO_EARLY], true) ? (int) $reply['code'] : 0);
        }
        if ($login && empty($reply['data']['token'])) {
            throw new Registrar_Exception(':registrar returned an unreadable response for :command', [':registrar' => 'Openprovider', ':command' => 'auth/login']);
        }

        return is_array($reply['data'] ?? null) ? $reply['data'] : [];
    }

    /**
     * The token of one sign-in, shared by all requests and stored encrypted: a search makes an adapter for each name, and Openprovider
     * takes 30 sign-ins a minute (CF-838, https://openprovider.help/books/api-integrations/page/what-are-openprovider-api-calls-limits).
     */
    private function signIn(#[SensitiveParameter] ?string $refused = null): string
    {
        $login = fn (): string => (string) $this->request('POST', '/auth/login', ['username' => $this->config['username'], 'password' => $this->config['password'], 'ip' => '0.0.0.0'], true)['token'];
        $di = $this->getLog()->getDi();
        if ($di === null) {
            return $login();
        }
        $key = $this->tokenKey();
        $read = fn (): string => (string) $di['crypt']->decrypt($di['cache']->get($key, function (ItemInterface $item) use ($di, $login): string {
            $item->expiresAfter(self::TOKEN_KEPT);

            return $di['crypt']->encrypt($login());
        }));
        $token = $read();
        if ($token === '' || $token === $refused) {
            $di['cache']->deleteItem($key);
            $token = $read();
        }

        return $token;
    }

    private function tokenKey(): string
    {
        return 'openprovider_token_' . hash('sha256', serialize([$this->_testMode, $this->config['username'], $this->config['password']]));
    }

    /** The next call signs in again: the connection test proves the saved password, not a kept token. */
    public function forgetSignIn(): void
    {
        $this->token = null;
        ($this->getLog()->getDi()['cache'] ?? null)?->deleteItem($this->tokenKey());
    }

    /** An accented name in its A-label form, the only one the account lists; Openprovider itself turns ß into ss, another domain. */
    private function name(Registrar_Domain $domain): array
    {
        return ['name' => idn_to_ascii((string) $domain->getSld(), IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) ?: $domain->getSld(), 'extension' => ltrim((string) $domain->getTld(), '.')];
    }

    private function check(Registrar_Domain $domain): array
    {
        $result = $this->request('POST', '/domains/check', ['domains' => [$this->name($domain)]])['results'][0] ?? null;
        if (!is_array($result) || !isset($result['status'])) {
            throw new Registrar_Exception(':registrar returned an unreadable response for :command', [':registrar' => 'Openprovider', ':command' => 'domains/check']);
        }
        // "Registry is busy" comes with the status "active", as if the name were taken.
        if (stripos((string) ($result['reason'] ?? ''), 'busy') !== false) {
            throw new Registrar_Exception('The registry is busy, so :domain could not be checked. Please try again shortly.', [':domain' => $domain->getName()]);
        }
        // is_premium comes only with with_price; without it a premium name has its price in "premium".
        $result['is_premium'] = !empty($result['is_premium']) || !empty($result['premium']);

        return $result;
    }

    private function domainId(Registrar_Domain $domain): int
    {
        return (int) $this->domainRow($domain)['id'];
    }

    private function domainRow(Registrar_Domain $domain, ?string $comment = null): array
    {
        $name = implode('.', $this->name($domain));
        foreach ($this->request('GET', '/domains', ['full_name' => $name, 'limit' => 10])['results'] ?? [] as $found) {
            if (strcasecmp(($found['domain']['name'] ?? '') . '.' . ($found['domain']['extension'] ?? ''), $name) === 0
                && ($comment === null || (($found['comments'] ?? '') === $comment && ($found['status'] ?? '') !== 'DEL'))) {
                return $found;
            }
        }

        throw new Registrar_Exception(':domain was not found in the account at :registrar.', [':registrar' => 'Openprovider', ':domain' => $domain->getName()]);
    }

    private function nameservers(Registrar_Domain $domain): array
    {
        $hosts = array_values(array_filter(array_map(fn ($ns) => rtrim(trim((string) $ns), '.'), [$domain->getNs1(), $domain->getNs2(), $domain->getNs3(), $domain->getNs4(), $domain->getNs5()])));
        if (count($hosts) < 2) {
            throw new Registrar_Exception('At least two name servers are required.');
        }

        return array_map(fn (string $host, int $i) => ['name' => $host, 'seq_nr' => $i + 1], $hosts, array_keys($hosts));
    }

    /** An ID, tax or VAT number is needed for every .it and .es contact, and only the registrant gives one: the registrant has every role (CF-828). */
    protected function roleContact(Registrar_Domain $domain, string $role): Registrar_Domain_Contact
    {
        return parent::roleContact($domain, in_array($domain->getTld(), self::NUMBER_TLDS, true) ? 'registrant' : $role);
    }

    /**
     * The language an accented .com or .net name needs (CF-833), null for other names and for letters no language takes together.
     * By the registry's rules (verisign.com, "Internationalized Domain Name Registration Rules") a language without a list of
     * letters, such as French, takes every name in one script; Japanese, Korean and Chinese have a list that adds a-z.
     */
    private function idnScript(Registrar_Domain $domain): ?string
    {
        ['name' => $ascii, 'extension' => $extension] = $this->name($domain);
        if (!in_array($extension, ['com', 'net'], true) || !str_starts_with($ascii, 'xn--')) {
            return null;
        }
        $name = (string) idn_to_utf8($ascii, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return match (1) {
            preg_match('/^[a-z0-9\p{Hangul}-]+$/u', $name) => 'KOR',
            preg_match('/^(?=.*[\p{Hiragana}\p{Katakana}])[a-z0-9ー\p{Han}\p{Hiragana}\p{Katakana}-]+$/u', $name) => 'JPN',
            preg_match('/^(?!.*\p{Hangul})(*script_run:.+)$/u', $name) => 'FRE',
            // Kanji with a-z: Shift_JIS has the very characters of the registry's Japanese list, some of which its Chinese one lacks.
            (int) (preg_match('/^[a-z0-9\p{Han}-]+$/u', $name) && @iconv('UTF-8', 'SHIFT_JIS', $name) !== false) => 'JPN',
            preg_match('/^[a-z0-9\p{Han}-]+$/u', $name) => 'CHI',
            default => null,
        };
    }

    /** The .ca legal type goes with the domain. */
    private function caData(Registrar_Domain $domain): array
    {
        $type = (string) ($domain->getFields()['ca_presence'] ?? '');

        return $domain->getTld() === '.ca' && $type !== '' ? ['additional_data' => ['legal_type' => $type]] : [];
    }

    /** A new customer handle for each role (owner, admin, tech, billing), one per distinct contact. */
    private function handles(Registrar_Domain $domain): array
    {
        $h = $this->roleHandles($domain, fn (Registrar_Domain_Contact $c): string => $this->customer($domain, $c));

        return ['owner_handle' => $h['registrant'], 'admin_handle' => $h['admin'], 'tech_handle' => $h['tech'], 'billing_handle' => $h['billing']];
    }

    /** A new customer handle for the contact, or with $update the details of that existing handle ($kept: its registry answers); $reuse is kept when it already has these details. */
    private function customer(Registrar_Domain $domain, Registrar_Domain_Contact $c, string $update = '', string $reuse = '', array $kept = []): string
    {
        $cc = (string) preg_replace('/\D+/', '', (string) $c->getTelCc());
        $tel = (string) preg_replace('/\D+/', '', (string) $c->getTel());
        // The international form drops the national trunk 0 (Italian numbers keep it).
        if ($cc !== '39') {
            $tel = ltrim($tel, '0');
        }
        // Openprovider requires the house number apart: the last one in line 1 ("12 Main St", "Hauptstr. 12", "Via Roma 29/C", "12-14 Main St"), else in line 2.
        $pattern = '/^(.*)(?<!\S)(\d+[[:alpha:]]?(?:[\/-](?:\d+[[:alpha:]]?|[[:alpha:]]))?)(?!\S)(.*)$/su';
        // Nothing stands alone: the first number next to a comma, dot or # ("324, Main St", "House No.324", "#324");
        // on line 1 only at its start, as "Flat #2" there leaves the house number to line 2.
        $loose = '/^(.*?)(?<![^\s.,#])(\d+[[:alpha:]]?(?:[\/-](?:\d+[[:alpha:]]?|[[:alpha:]]))?)(?![^\s,])(.*)$/su';
        [$line1, $line2] = [trim((string) $c->getAddress1()), trim((string) $c->getAddress2())];
        $lines = implode(', ', array_filter([$line1, $line2]));
        if (preg_match($pattern, $line1, $m) || (preg_match($loose, $line1, $m) && $m[1] === '')) {
            $m[3] .= $line2 === '' ? '' : ', ' . $line2;
        } elseif (!preg_match($pattern, $lines, $m) && !preg_match($loose, $lines, $m)) {
            throw new Registrar_Exception(':registrar needs a house number in the client\'s address.', [':registrar' => 'Openprovider']);
        }
        [$street, $number] = [trim((string) preg_replace(['/\s+/u', '/ ,/'], [' ', ','], $m[1] . $m[3]), ' ,'), $m[2]];

        $customer = [
            'name' => ['first_name' => (string) $c->getFirstName(), 'last_name' => (string) $c->getLastName()],
            'company_name' => (string) $c->getCompany(),
            'email' => (string) $c->getEmail(),
            'phone' => ['country_code' => '+' . $cc, 'area_code' => substr($tel, 0, 3), 'subscriber_number' => substr($tel, 3)],
            'address' => ['street' => $street, 'number' => $number, 'zipcode' => (string) $c->getZip(), 'city' => (string) $c->getCity(),
                'state' => (string) $c->getState(), 'country' => strtoupper((string) $c->getCountry())],
        ];
        $f = $domain->getFields();
        $tld = $domain->getTld();
        $company = trim((string) $c->getCompany()) !== '';
        // The answers are the registrant's: never on another role's contact (CF-240).
        $registrant = $c === $domain->getContactRegistrar();
        $number = $registrant ? trim((string) ($f[$tld === '.it' ? 'it_reg_code' : 'es_id_number'] ?? '')) : '';
        // A .it company contact without its VAT number is refused (GitHub #120); other extensions do not get it, so a
        // badly typed VAT number never blocks them.
        if ($tld === '.it' && $company && ($vat = trim($c->getVatNumber()) ?: $number) !== '') {
            $customer['vat'] = $vat;
        } elseif ($number !== '') {
            $customer['additional_data'] = [$company ? 'company_registration_number' : 'social_security_number' => $number];
        }
        // For a person living outside the EU.
        if ($tld === '.eu' && $registrant && !$company && !empty($f['eu_citizenship'])) {
            $customer['extension_additional_data'] = [['name' => 'eu', 'data' => ['country_of_citizenship' => (string) $f['eu_citizenship']]]];
        }
        if ($tld === '.us' && $registrant && (!empty($f['nexus_category']) || !empty($f['app_purpose']))) {
            // C31 and C32 go without the organisation's country: Openprovider refuses C31/DE.
            $customer['extension_additional_data'] = [['name' => 'us', 'data' => ['nexus_category' => (string) ($f['nexus_category'] ?? ''), 'applicant_purpose' => (string) ($f['app_purpose'] ?? '')]]];
        }

        if ($update !== '') {
            // An update without the registry's answers erases them: those the order does not have are sent back as they are.
            $answers = array_column([...$kept, ...$customer['extension_additional_data'] ?? []], null, 'name');
            if ($answers !== []) {
                $customer['extension_additional_data'] = array_values($answers);
            }
            // A customer update takes no name or company.
            unset($customer['name'], $customer['company_name']);
            $this->request('PUT', '/customers/' . rawurlencode($update), $customer);

            return $update;
        }
        if ($reuse !== '') {
            // Openprovider leaves an empty state out.
            $has = array_replace_recursive(['company_name' => '', 'address' => ['state' => '']], $this->request('GET', '/customers/' . rawurlencode($reuse)));
            if (array_replace_recursive($has, $customer) === $has) {
                return $reuse;
            }
        }

        $handle = (string) ($this->request('POST', '/customers', $customer)['handle'] ?? '');
        if ($handle === '') {
            throw new Registrar_Exception(':registrar did not return a contact handle.', [':registrar' => 'Openprovider']);
        }

        return $handle;
    }
}
