<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Security;

use ClientFence\Config;
use ClientFence\InjectionAwareInterface;
use Pimple\Container;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

class RateLimiter implements InjectionAwareInterface
{
    private const string IP_INDEX_CACHE_KEY = 'rate_limiter_ip_index';
    private const string IP_INDEX_LOCK_FILE = 'rate_limiter_ip_index.lock';

    protected ?Container $di = null;

    /** @var array<string, RateLimiterFactory> */
    private array $factories = [];

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Container
    {
        return $this->di;
    }

    public static function getDefaultConfig(): array
    {
        return [
            'enabled' => true,
            'whitelist_ips' => [],
            'policies' => [
                'api_guest' => ['policy' => 'token_bucket', 'limit' => 100, 'interval' => '60 seconds'],
                'api_authenticated_ip' => ['policy' => 'token_bucket', 'limit' => 1000, 'interval' => '1 hour'],
                'api_authenticated_account' => ['policy' => 'token_bucket', 'limit' => 1000, 'interval' => '1 hour'],
                'api_login' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 hour'],
                'client_password_reset_ip' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 hour'],
                'client_password_reset_email' => ['policy' => 'fixed_window', 'limit' => 3, 'interval' => '1 hour'],
                'client_password_reset_confirm_ip' => ['policy' => 'fixed_window', 'limit' => 20, 'interval' => '60 seconds'],
                'client_password_reset_confirm_post_ip' => ['policy' => 'fixed_window', 'limit' => 20, 'interval' => '60 seconds'],
                'client_email_confirm_ip' => ['policy' => 'fixed_window', 'limit' => 20, 'interval' => '60 seconds'],
                // ClientFence core patch: failed staff sign-in emails, at most 20 an hour from all addresses together (Clientfence/SignInSecurity.php).
                'staff_signin_alert' => ['policy' => 'fixed_window', 'limit' => 20, 'interval' => '1 hour'],
                'staff_password_reset_ip' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 hour'],
                'staff_password_reset_email' => ['policy' => 'fixed_window', 'limit' => 3, 'interval' => '1 hour'],
                'staff_password_reset_confirm_ip' => ['policy' => 'fixed_window', 'limit' => 20, 'interval' => '60 seconds'],
                'staff_password_reset_confirm_post_ip' => ['policy' => 'fixed_window', 'limit' => 20, 'interval' => '60 seconds'],
                'client_signup' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 hour'],
                'client_signup_email' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 hour'],
                'guest_ticket_create' => ['policy' => 'fixed_window', 'limit' => 3, 'interval' => '1 hour'],
                // ClientFence core patch: guest ticket replies, counted for the address and for the ticket.
                'guest_ticket_reply' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '10 minutes'],
                // ClientFence core patch: a client's ticket replies, counted for the account (its authorized users count with it).
                'client_ticket_reply' => ['policy' => 'fixed_window', 'limit' => 30, 'interval' => '10 minutes'],
                'client_ticket_create' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 hour'],
                'order_generation_ip' => ['policy' => 'fixed_window', 'limit' => 15, 'interval' => '1 hour'],
                'invoice_payment_ip' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 hour'],
                'invoice_payment_hash' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 hour'],
                // ClientFence core patch (GitHub #41): the transfer details on an invoice link, one call per manual method on each view.
                'invoice_details_ip' => ['policy' => 'fixed_window', 'limit' => 60, 'interval' => '1 hour'],
                'invoice_details_hash' => ['policy' => 'fixed_window', 'limit' => 60, 'interval' => '1 hour'],
                'invoice_pdf_ip' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 hour'],
                'invoice_pdf_hash' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 hour'],
                'invoice_get_ip' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 hour'],
                'invoice_get_hash' => ['policy' => 'fixed_window', 'limit' => 30, 'interval' => '1 hour'],
                // ClientFence: answers and PDFs of quotes by their links (Invoice/Quotes.php).
                'quote_ip' => ['policy' => 'fixed_window', 'limit' => 30, 'interval' => '1 hour'],
                'cart_promo_apply_ip' => ['policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 hour'],
                'client_email_verification_resend_ip' => ['policy' => 'fixed_window', 'limit' => 30, 'interval' => '1 hour'],
                'client_email_verification_resend_account' => ['policy' => 'fixed_window', 'limit' => 3, 'interval' => '1 hour'],
                'client_email_resend_ip' => ['policy' => 'fixed_window', 'limit' => 30, 'interval' => '1 hour'],
                'client_email_resend_account' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 hour'],
                'profile_password_change_ip' => ['policy' => 'fixed_window', 'limit' => 30, 'interval' => '1 hour'],
                'profile_password_change_account' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 hour'],
            ],
        ];
    }

    public function consume(string $policyName, string $subject, int $tokens = 1): RateLimitResult
    {
        $config = $this->getConfig();
        $policy = $config['policies'][$policyName] ?? null;

        if (($config['enabled'] ?? true) === false) {
            return new RateLimitResult($policyName, false, null, null, null, RateLimitResult::REASON_DISABLED);
        }

        if (!is_array($policy)) {
            throw new \ClientFence\Exception('Rate limiter policy :policy is not defined or invalid', [':policy' => $policyName]);
        }

        $clientIp = (string) $this->di['request']->getClientIp();
        if ($clientIp !== '' && $this->isWhitelisted($clientIp)) {
            return new RateLimitResult($policyName, false, null, null, null, RateLimitResult::REASON_WHITELISTED);
        }

        $factory = $this->getFactory($policyName, $policy);
        $limit = $factory->create($this->hashSubject($subject))->consume($tokens);
        $limited = $tokens === 0 ? $limit->getRemainingTokens() < 1 : !$limit->isAccepted();
        $result = new RateLimitResult(
            $policyName,
            $limited,
            $limit->getLimit(),
            $limit->getRemainingTokens(),
            $limit->getRetryAfter(),
            $limited ? RateLimitResult::REASON_LIMITED : RateLimitResult::REASON_ALLOWED,
        );

        // ClientFence core patch: a refused peek is tracked too, so a sign-in lockout (checked with 0 tokens) shows on Rate limits.
        if ($result->isLimited() && self::isIpAddress($subject)) {
            $this->trackIpSubject($policyName, $subject);
        }

        return $result;
    }

    public function consumeOrThrow(string $policyName, string $subject, int $tokens = 1): RateLimitResult
    {
        $result = $this->consume($policyName, $subject, $tokens);
        if ($result->isLimited()) {
            throw new RateLimitException($result);
        }

        return $result;
    }

    protected function getConfig(): array
    {
        $defaults = self::getDefaultConfig();
        // ClientFence core patch: modules add their own policies (ServiceTypes::rateLimits()); the core's win.
        if ($this->di !== null) {
            $defaults['policies'] += \ClientFence\ServiceTypes::rateLimits($this->di);
        }
        $config = Config::getProperty('rate_limiter', []);

        if (!is_array($config)) {
            return $defaults;
        }

        return array_replace_recursive($defaults, $config);
    }

    public function isEnabled(): bool
    {
        return ($this->getConfig()['enabled'] ?? true) !== false;
    }

    public function listIpCounters(?string $ip = null): array
    {
        if ($ip !== null && !self::isIpAddress($ip)) {
            throw new \InvalidArgumentException('The provided input was not a valid IP address.');
        }

        $ip = $ip === null ? null : self::ipGroup($ip);

        return $this->withIpIndexLock(function () use ($ip): array {
            $index = $this->getIpIndex();
            $result = [];
            $changed = false;

            foreach ($index as $key => $entry) {
                if (!is_array($entry) || !isset($entry['policy'], $entry['ip'])) {
                    unset($index[$key]);
                    $changed = true;

                    continue;
                }

                if ($ip !== null && $entry['ip'] !== $ip) {
                    continue;
                }

                try {
                    $state = $this->getRateLimitState((string) $entry['policy'], (string) $entry['ip']);
                } catch (\Throwable) {
                    unset($index[$key]);
                    $changed = true;

                    continue;
                }

                if (!$state['limited']) {
                    unset($index[$key]);
                    $changed = true;

                    continue;
                }

                $result[] = array_merge($entry, [
                    'limit' => $state['limit'],
                    'remaining' => $state['remaining'],
                    'limited' => $state['limited'],
                    'retry_after' => $state['retry_after'],
                    'retry_after_seconds' => $state['retry_after_seconds'],
                ]);
            }

            if ($changed) {
                $this->saveIpIndex($index);
            }

            usort($result, static fn (array $a, array $b): int => [$a['ip'], $a['policy']] <=> [$b['ip'], $b['policy']]);

            return $result;
        });
    }

    public function resetIp(string $ip, ?string $policyName = null): int
    {
        if (!self::isIpAddress($ip)) {
            throw new \InvalidArgumentException('The provided input was not a valid IP address.');
        }

        $ip = self::ipGroup($ip);
        $policies = $policyName === null ? array_keys($this->getConfig()['policies'] ?? []) : [$policyName];
        foreach ($policies as $policy) {
            $this->resetPolicySubject((string) $policy, $ip);
        }

        return $this->withIpIndexLock(function () use ($ip, $policyName): int {
            $index = $this->getIpIndex();
            $removed = 0;
            foreach ($index as $key => $entry) {
                if (!is_array($entry) || ($entry['ip'] ?? null) !== $ip) {
                    continue;
                }

                if ($policyName !== null && ($entry['policy'] ?? null) !== $policyName) {
                    continue;
                }

                unset($index[$key]);
                ++$removed;
            }

            $this->saveIpIndex($index);

            return $removed;
        });
    }

    public function resetAll(): bool
    {
        return $this->getRateLimitCache()->clear();
    }

    private function getFactory(string $policyName, array $policy): RateLimiterFactory
    {
        if (isset($this->factories[$policyName])) {
            return $this->factories[$policyName];
        }

        $factoryConfig = [
            'id' => 'clientfence_' . $policyName,
            'policy' => $policy['policy'] ?? 'token_bucket',
            'limit' => (int) ($policy['limit'] ?? 60),
        ];

        if ($factoryConfig['policy'] === 'token_bucket') {
            $factoryConfig['rate'] = [
                'amount' => (int) ($policy['limit'] ?? 60),
                'interval' => (string) ($policy['interval'] ?? '1 minute'),
            ];
        } elseif ($factoryConfig['policy'] !== 'no_limit') {
            $factoryConfig['interval'] = (string) ($policy['interval'] ?? '1 minute');
        }

        $this->factories[$policyName] = new RateLimiterFactory($factoryConfig, new CacheStorage($this->di['rate_limit_cache']));

        return $this->factories[$policyName];
    }

    private function resetPolicySubject(string $policyName, string $subject): void
    {
        $policy = $this->getConfig()['policies'][$policyName] ?? null;
        if (!is_array($policy)) {
            return;
        }

        $this->getFactory($policyName, $policy)->create($this->hashSubject($subject))->reset();
    }

    public function getStatus(string $policyName, string $subject): RateLimitResult
    {
        $policy = $this->getConfig()['policies'][$policyName] ?? null;
        if (!is_array($policy)) {
            throw new \ClientFence\Exception('Rate limiter policy :policy is not defined or invalid', [':policy' => $policyName]);
        }

        $limit = $this->getFactory($policyName, $policy)->create($this->hashSubject($subject))->consume(0);
        $limited = $limit->getRemainingTokens() < 1;

        return new RateLimitResult(
            $policyName,
            $limited,
            $limit->getLimit(),
            $limit->getRemainingTokens(),
            $limit->getRetryAfter(),
            $limited ? RateLimitResult::REASON_LIMITED : RateLimitResult::REASON_ALLOWED,
        );
    }

    private function getRateLimitState(string $policyName, string $subject): array
    {
        $result = $this->getStatus($policyName, $subject);

        return [
            'limit' => $result->getLimit(),
            'remaining' => $result->getRemaining(),
            'limited' => $result->isLimited(),
            'retry_after' => $result->getRetryAfter()?->format(\DateTimeInterface::ATOM),
            'retry_after_seconds' => $result->getRetryAfterSeconds(),
        ];
    }

    private function trackIpSubject(string $policyName, string $ip): void
    {
        $ip = self::ipGroup($ip);
        $this->withIpIndexLock(function () use ($policyName, $ip): void {
            $index = $this->getIpIndex();
            $key = $this->getIpIndexKey($policyName, $ip);
            $index[$key] = [
                'policy' => $policyName,
                'ip' => $ip,
                'last_seen' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            ];

            $this->saveIpIndex($index);
        });
    }

    /**
     * Runs the given callback while holding an exclusive lock on the IP index,
     * so concurrent requests cannot clobber each other's read-modify-write of the shared index.
     */
    private function withIpIndexLock(\Closure $callback): mixed
    {
        $lockPath = $this->getIpIndexLockPath();
        if (!is_dir(\dirname($lockPath))) {
            return $callback();
        }

        $handle = fopen($lockPath, 'c');
        if ($handle === false) {
            return $callback();
        }

        try {
            flock($handle, LOCK_EX);

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function getIpIndexLockPath(): string
    {
        $baseDir = \defined('PATH_CACHE') ? \PATH_CACHE : sys_get_temp_dir();

        return Path::join($baseDir, self::IP_INDEX_LOCK_FILE);
    }

    private function getIpIndexKey(string $policyName, string $ip): string
    {
        return hash('sha256', $policyName . "\0" . $ip);
    }

    private function getIpIndex(): array
    {
        $item = $this->getRateLimitCache()->getItem(self::IP_INDEX_CACHE_KEY);
        $index = $item->get();

        return is_array($index) ? $index : [];
    }

    private function saveIpIndex(array $index): void
    {
        $item = $this->getRateLimitCache()->getItem(self::IP_INDEX_CACHE_KEY);
        $item->set($index);
        $this->getRateLimitCache()->save($item);
    }

    private function getRateLimitCache(): CacheItemPoolInterface
    {
        return $this->di['rate_limit_cache'];
    }

    private function hashSubject(string $subject): string
    {
        return hash_hmac('sha256', self::ipGroup(strtolower(trim($subject))), $this->getHashKey());
    }

    private function getHashKey(): string
    {
        return (string) (Config::getProperty('info.salt') ?? Config::getProperty('info.instance_id') ?? 'clientfence-rate-limiter');
    }

    private function isWhitelisted(string $subject): bool
    {
        $whitelist = $this->getConfig()['whitelist_ips'] ?? [];

        return \Symfony\Component\HttpFoundation\IpUtils::checkIp($subject, $whitelist);
    }

    /** An IP address, or an IPv6 /64 as ipGroup() writes it. */
    public static function isIpAddress(string $subject): bool
    {
        return filter_var($subject, FILTER_VALIDATE_IP) !== false
            || (str_ends_with($subject, '/64') && filter_var(substr($subject, 0, -3), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false);
    }

    /**
     * ClientFence core patch: an IPv6 address counts as its /64, which one home line or server has whole ("2001:db8:1:2::/64").
     * IPv4 stays, IPv4 written as IPv6 becomes IPv4, and any other text is returned as it is.
     */
    public static function ipGroup(string $subject): string
    {
        if (!self::isIpAddress($subject) || !str_contains($subject, ':')) {
            return $subject;
        }
        $packed = (string) inet_pton(explode('/', $subject)[0]);
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
