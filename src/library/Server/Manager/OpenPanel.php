<?php

declare(strict_types=1);

use ClientFence\Mod\Servicehosting\Panel\PanelManager;
use ClientFence\Mod\Servicehosting\ServerSecrets;
use ClientFence\Mod\Servicehosting\Service;
use ClientFence\Tools;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class Server_Manager_OpenPanel extends Server_Manager implements PanelManager
{
    private ?string $createdLogin = null;

    public static function getForm(): array
    {
        return [
            'label' => __trans('OpenPanel'),
            'form' => [
                'credentials' => [
                    'fields' => [
                        [
                            'name' => 'username',
                            'type' => 'text',
                            'label' => __trans('OpenAdmin Username'),
                            'placeholder' => __trans('The API requires OpenPanel Enterprise.'),
                            'required' => true,
                        ],
                        [
                            'name' => 'password',
                            'type' => 'password',
                            'label' => __trans('Password'),
                            'required' => true,
                            'secret' => true,
                        ],
                    ],
                ],
            ],
        ];
    }

    public function init(): void
    {
        if (empty($this->_config['host']) || empty($this->_config['username']) || empty($this->_config['password'])) {
            throw new Server_Exception(__trans('OpenPanel requires a hostname and OpenAdmin credentials.'));
        }
    }

    public function getLoginUrl(?Server_Account $account = null): string
    {
        return $this->panelUrl(2083);
    }

    public function getResellerLoginUrl(?Server_Account $account = null): string
    {
        return $this->panelUrl(Tools::normalizePort($this->_config['port'], 2087));
    }

    public function testConnection(): bool
    {
        $this->listPackages();

        return true;
    }

    public function listPackages(): array
    {
        $plans = $this->get('plans')['plans'] ?? null;
        if (!is_array($plans) || !array_is_list($plans)) {
            throw new Server_Exception(__trans('OpenPanel did not return a plan list.'));
        }
        $packages = [];
        foreach ($plans as $plan) {
            if (!isset($plan['id'], $plan['name']) || $plan['name'] === '') {
                throw new Server_Exception(__trans('OpenPanel returned an incomplete plan.'));
            }
            $id = (string) $plan['id'];
            $row = ['id' => $id, 'name' => $plan['name'], 'bandwidth' => '', 'config' => ['plan_id' => $id]];
            if (isset($plan['disk_limit'])) {
                $row['quota'] = (int) $plan['disk_limit'] * 1000 ?: null;
            }
            foreach (['domains_limit' => 'max_addon', 'ftp_limit' => 'max_ftp', 'db_limit' => 'max_sql', 'email_limit' => 'max_pop'] as $limit => $field) {
                if (isset($plan[$limit])) {
                    $row[$field] = (int) $plan[$limit] ?: null;
                }
            }
            $packages[] = $row;
        }

        return $packages;
    }

    private function planName(Server_Package $package): string
    {
        $id = $package->getCustomValue('plan_id');
        foreach ($this->listPackages() as $plan) {
            if ($id !== null ? $plan['id'] === $id : strcasecmp($plan['name'], $package->getName()) === 0) {
                return $plan['name'];
            }
        }

        throw new Server_Exception(__trans('No OpenPanel plan matches :plan.', [':plan' => $id ?? $package->getName()]));
    }

    public function generateUsername(string $domain): string
    {
        $name = strtolower(substr(preg_replace('/[^a-z0-9]/i', '', $domain), 0, 7)) . random_int(0, 9);

        // OpenPanel reserves usernames that begin with test.
        return ctype_digit($name[0]) || str_starts_with($name, 'test') ? 'a' . bin2hex(random_bytes(2)) . substr($name, 5) : $name;
    }

    public function createAccount(Server_Account $account): bool
    {
        $this->createdLogin = null;
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9]{2,19}$/D', (string) $account->getUsername())) {
            throw new Server_Exception(__trans('OpenPanel usernames must start with a letter and contain 3 to 20 letters or digits.'));
        }
        $account->setUsername(strtolower($account->getUsername()));
        $this->userCommand('POST', 'users', [
            'username' => $account->getUsername(),
            'password' => $account->getPassword(),
            'plan_name' => $this->planName($account->getPackage()),
            'email' => $account->getClient()->getEmail(),
        ]);
        $this->createdLogin = $account->getUsername();

        return $this->addDomain($account);
    }

    public function createdLogin(): ?string
    {
        return $this->createdLogin;
    }

    public function resumeDomain(Server_Account $account): bool
    {
        $user = $this->user($account);

        return $this->hasDomain($user, $account) || $this->addDomain($account);
    }

    private function hasDomain(array $user, Server_Account $account): bool
    {
        if (!is_array($user['domains'] ?? null)) {
            throw new Server_Exception(__trans('OpenPanel did not return the account domains.'));
        }

        return in_array(Service::asciiDomain($account->getDomain()), array_map(Service::asciiDomain(...), array_column($user['domains'], 'domain_url')), true);
    }

    private function addDomain(Server_Account $account): bool
    {
        $domain = Service::asciiDomain($account->getDomain());
        [$status, $body] = $this->send('POST', 'domains/new', ['timeout' => 300, 'json' => [
            'username' => $account->getUsername(),
            'domain' => $domain,
        ]]);
        $result = json_decode($body, true);
        if ($status >= 400 || isset($result['error']) || !in_array($result['returncode'] ?? null, [0, '0'], true)) {
            throw new Server_Exception(__trans('OpenPanel could not add :domain for :username. :reason', [
                ':domain' => $domain,
                ':username' => $account->getUsername(),
                ':reason' => trim($result['stderr'] ?? '') ?: trim($result['stdout'] ?? '') ?: ($result['error'] ?? __trans('The panel did not confirm the operation.')),
            ]));
        }

        return true;
    }

    public function suspendAccount(Server_Account $account): bool
    {
        return $this->user($account)['suspended'] || $this->userCommand('PATCH', $this->userPath($account), ['action' => 'suspend']);
    }

    public function unsuspendAccount(Server_Account $account): bool
    {
        $user = $this->user($account);
        if (!$user['suspended']) {
            return true;
        }
        $this->checkSuspendedMatches($account, $user);

        return $this->userCommand('PATCH', $this->userPath($account), ['action' => 'unsuspend']);
    }

    public function cancelAccount(Server_Account $account): bool
    {
        $user = $this->user($account, true);
        if ($user === null) {
            return true;
        }
        if (($user['domains'] ?? null) !== [] && !$this->hasDomain($user, $account)) {
            throw new Server_Exception(__trans('Cannot delete OpenPanel account :username because it does not contain :domain.', [':username' => $account->getUsername(), ':domain' => $account->getDomain()]));
        }
        $this->checkSuspendedMatches($account, $user);

        return $this->userCommand('DELETE', $this->userPath($account));
    }

    private function checkSuspendedMatches(Server_Account $account, array $user): void
    {
        // Both provider commands match suspended names by suffix.
        $username = $account->getUsername();
        foreach ($this->users() as $candidate) {
            $stored = $candidate['username'];
            if (strcasecmp($stored, $user['user']['username']) !== 0 && str_starts_with(strtoupper($stored), 'SUSPENDED_') && str_ends_with(strtolower($stored), $username)) {
                throw new Server_Exception(__trans('OpenPanel would also match suspended account :other. Resolve the name conflict before deleting or resuming :username.', [':other' => $stored, ':username' => $username]));
            }
        }
    }

    private function activeUser(Server_Account $account): array
    {
        $user = $this->user($account);
        if ($user['suspended']) {
            throw new Server_Exception(__trans('Resume OpenPanel account :username before changing its password or plan.', [':username' => $account->getUsername()]));
        }

        return $user;
    }

    public function changeAccountPackage(Server_Account $account, Server_Package $package): bool
    {
        $user = $this->activeUser($account);
        $name = $this->planName($package);

        return ($user['plan']['name'] ?? null) === $name || $this->userCommand('PUT', $this->userPath($account), ['plan_name' => $name]);
    }

    public function changeAccountPassword(Server_Account $account, string $newPassword): bool
    {
        $this->activeUser($account);

        return $this->userCommand('PATCH', $this->userPath($account), ['password' => $newPassword]);
    }

    private function users(): array
    {
        $result = $this->get('users');
        $users = $result['users'] ?? $result;
        if (!is_array($users) || !array_is_list($users)) {
            throw new Server_Exception(__trans('OpenPanel did not return an account list.'));
        }
        foreach ($users as $user) {
            if (empty($user['username'])) {
                throw new Server_Exception(__trans('OpenPanel returned an incomplete account.'));
            }
        }

        return $users;
    }

    public function listAccounts(): array
    {
        $accounts = [];
        foreach ($this->users() as $user) {
            $username = preg_replace('/^SUSPENDED_[0-9]+_/i', '', $user['username'], 1, $suspended);
            $accounts[] = [
                'username' => strtolower($username),
                'email' => $user['email'] ?? '',
                'plan' => $user['plan'] ?? $user['plan_name'] ?? null,
                'suspended' => (bool) ($user['suspended'] ?? $suspended),
            ];
        }

        return $accounts;
    }

    /** @return array{username: string, domains: list<string>} */
    public function linkAccount(Server_Account $account): array
    {
        if ((string) $account->getUsername() !== '') {
            $user = $this->linkedUser($account);

            return ['username' => $account->getUsername(), 'domains' => array_column($user['domains'], 'domain_url')];
        }

        $matches = [];
        foreach ($this->listAccounts() as $candidate) {
            if (strcasecmp($candidate['email'], $account->getClient()->getEmail()) !== 0) {
                continue;
            }
            $user = $this->user((clone $account)->setUsername($candidate['username']));
            if ($this->hasDomain($user, $account)) {
                $matches[] = ['username' => $candidate['username'], 'domains' => array_column($user['domains'], 'domain_url')];
            }
        }
        if (count($matches) !== 1) {
            throw new Server_Exception(__trans('Could not identify a single OpenPanel account for :domain. Enter its username.', [':domain' => $account->getDomain()]));
        }

        return $matches[0];
    }

    private function linkedUser(Server_Account $account): array
    {
        $user = $this->user($account);
        if (!$this->hasDomain($user, $account)) {
            throw new Server_Exception(__trans('The OpenPanel account :username does not contain :domain.', [':username' => $account->getUsername(), ':domain' => $account->getDomain()]));
        }

        return $user;
    }

    public function synchronizeAccount(Server_Account $account): Server_Account
    {
        $synced = clone $account;
        $synced->setUsername($this->linkAccount($synced)['username']);
        $ips = $this->get('ips');
        if (isset($ips[$synced->getUsername()])) {
            $synced->setIp($ips[$synced->getUsername()]);
        }

        return $synced;
    }

    public function clientfenceUsage(Server_Account $account): array
    {
        $user = $this->linkedUser($account);
        $usage = $this->get('usage/disk');
        $quota = $usage[$user['user']['username']] ?? $usage[$account->getUsername()] ?? null;
        if (!isset($quota['diskusage'], $quota['disklimit'], $quota['inodesusage'], $quota['inodeslimit'])) {
            throw new Server_Exception(__trans('OpenPanel did not report disk and inode usage for this account.'));
        }

        return [
            'suspended' => $user['suspended'],
            'disk_used_mb' => $quota['diskusage'] / 1024,
            'disk_quota_mb' => $quota['disklimit'] / 1024 ?: null,
            'counts' => ['inodes' => ['used' => (int) $quota['inodesusage'], 'limit' => (int) $quota['inodeslimit'] ?: null]],
        ];
    }

    public function clientfenceServer(Server_Account $account): never
    {
        throw new Server_Exception(__trans('This hosting account does not offer this feature.'));
    }

    public function clientfenceWebsites(Server_Account $account): never
    {
        throw new Server_Exception(__trans('This hosting account does not offer this feature.'));
    }

    public function clientfenceMailboxes(Server_Account $account, string $website = ''): never
    {
        throw new Server_Exception(__trans('This hosting account does not offer this feature.'));
    }

    public function clientfenceDomains(Server_Account $account, string $website = ''): never
    {
        throw new Server_Exception(__trans('This hosting account does not offer this feature.'));
    }

    public function clientfenceBackups(Server_Account $account): never
    {
        throw new Server_Exception(__trans('This hosting account does not offer this feature.'));
    }

    public function clientfenceRestore(Server_Account $account, string $websiteId, int $backupId, bool $includeEmails): never
    {
        throw new Server_Exception(__trans('This hosting account does not offer this feature.'));
    }

    public function changeAccountUsername(Server_Account $account, string $newUsername): never
    {
        throw new Server_Exception(__trans(':type: does not support :action:', [':type:' => 'OpenPanel', ':action:' => __trans('username changes')]));
    }

    public function changeAccountDomain(Server_Account $account, string $newDomain): never
    {
        throw new Server_Exception(__trans(':type: does not support :action:', [':type:' => 'OpenPanel', ':action:' => __trans('changing the account domain')]));
    }

    public function changeAccountIp(Server_Account $account, string $newIp): never
    {
        throw new Server_Exception(__trans(':type: does not support :action:', [':type:' => 'OpenPanel', ':action:' => __trans('changing the account IP')]));
    }

    private function panelUrl(int $port): string
    {
        $scheme = $this->_config['secure'] ? 'https' : 'http';

        return $scheme . '://' . $this->_config['host'] . ':' . $port . '/';
    }

    private function userPath(Server_Account $account): string
    {
        return 'users/' . rawurlencode($account->getUsername());
    }

    private function user(Server_Account $account, bool $deleting = false): ?array
    {
        $username = strtolower((string) $account->getUsername());
        if (!preg_match('/^[a-z][a-z0-9]*$/D', $username)) {
            throw new Server_Exception(__trans('Enter a valid OpenPanel username.'));
        }
        $account->setUsername($username);
        [$status, $body] = $this->send('GET', $this->userPath($account));
        if ($deleting && $status === 404) {
            return null;
        }
        $result = json_decode($body, true);
        $user = $result['user'] ?? null;
        $found = strtolower($user['user']['username'] ?? '');
        $suspended = preg_match('/^suspended_[0-9]+_' . $username . '$/D', $found) === 1;
        if ($status >= 400 || isset($result['error']) || ($found !== $username && !$suspended)) {
            throw new Server_Exception(__trans('OpenPanel could not verify the account :username.', [':username' => $username]));
        }
        $user['suspended'] = $suspended;

        return $user;
    }

    private function get(string $path): array
    {
        [$status, $body] = $this->send('GET', $path);
        $result = json_decode($body, true);
        if ($status >= 400 || !is_array($result) || isset($result['error'])) {
            throw new Server_Exception(__trans('OpenPanel refused the request: :message', [
                ':message' => $result['error'] ?? __trans('Invalid response from OpenPanel.'),
            ]));
        }

        return $result;
    }

    private function authenticate(): string
    {
        [$status, $body] = $this->request('POST', '', ['json' => [
            'username' => $this->_config['username'],
            'password' => $this->_config['password'],
        ]]);
        $token = json_decode($body, true)['access_token'] ?? null;
        if ($status >= 400 || !is_string($token) || $token === '') {
            throw new Server_Exception(__trans('Could not connect to the OpenAdmin API. Enable API access on OpenPanel Enterprise and check the server credentials.'));
        }

        return $token;
    }

    private function userCommand(string $method, string $path, array $payload = []): bool
    {
        [$status, $body] = $this->send($method, $path, $payload === [] ? [] : ['json' => $payload]);
        $result = json_decode($body, true);

        // Older OpenAdmin releases report successful account creation as text.
        $created = $method === 'POST' && $result === null && str_contains($body, 'Successfully added user');
        if ($status < 400 && ($created || in_array($result['success'] ?? null, [true, 1], true))) {
            return true;
        }

        throw new Server_Exception(__trans('OpenPanel refused the request: :message', [
            ':message' => $result['error'] ?? __trans('The panel did not confirm the operation.'),
        ]));
    }

    private function send(string $method, string $path, array $options = []): array
    {
        $di = $GLOBALS['di'];
        $key = 'openpanel.' . hash('sha256', serialize([$this->getResellerLoginUrl(), $this->_config['username'], $this->_config['password']]));
        $login = function (ItemInterface $item) use ($di): string {
            $item->expiresAfter(600);

            return ServerSecrets::seal($di, $this->authenticate());
        };
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $options['auth_bearer'] = ServerSecrets::open($di, $di['cache']->get($key, $login));
            [$status, $body] = $this->request($method, $path, $options);
            if ($status !== 401) {
                break;
            }
            $di['cache']->delete($key);
        }

        return [$status, $body];
    }

    private function request(string $method, string $path, array $options): array
    {
        $verifyTls = Tools::normalizeBoolean($this->_config['config']['tls_verify'] ?? true, true);

        try {
            $response = $this->getHttpClient()->request($method, $this->getResellerLoginUrl() . 'api/' . $path, $options + [
                'headers' => ['Accept' => 'application/json'],
                'verify_peer' => $verifyTls,
                'verify_host' => $verifyTls,
                'timeout' => $method === 'DELETE' || ($method === 'POST' && $path === 'users') ? 600 : 60,
            ]);

            return [$response->getStatusCode(), $response->getContent(false)];
        } catch (TransportExceptionInterface) {
            throw new Server_Exception(__trans('Could not reach the OpenAdmin API. Check the server address and enable API access on OpenPanel Enterprise.'));
        }
    }
}
