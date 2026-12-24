<?php

declare(strict_types=1);

use ClientFence\Security\RateLimitResult;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

function createRateLimiter(string $requestIp, array $whitelist = [], ?bool $enabled = null): ClientFence\Security\RateLimiter
{
    $di = new Pimple\Container();
    $di['rate_limit_cache'] = new ArrayAdapter();
    $request = Mockery::mock(Request::class);
    $request->shouldReceive('getClientIp')->andReturn($requestIp);
    $di['request'] = $request;

    $limiter = new class($whitelist, $enabled) extends ClientFence\Security\RateLimiter {
        public function __construct(private readonly array $whitelist, private readonly ?bool $enabled)
        {
        }

        protected function getConfig(): array
        {
            $config = self::getDefaultConfig();
            $config['whitelist_ips'] = $this->whitelist;
            if ($this->enabled !== null) {
                $config['enabled'] = $this->enabled;
            }

            return $config;
        }
    };
    $limiter->setDi($di);

    return $limiter;
}

test('consume allows until limit is reached', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');
    $subject = 'subject-' . uniqid('', true);

    $limit = $limiter->getStatus('api_guest', $subject)->getLimit();
    $lastAllowed = null;

    for ($i = 0; $i < $limit; ++$i) {
        $lastAllowed = $limiter->consume('api_guest', $subject);
    }

    $limited = $limiter->consume('api_guest', $subject);

    expect($lastAllowed)->not->toBeNull();
    expect($lastAllowed->isLimited())->toBeFalse();
    expect($lastAllowed->getReason())->toBe(RateLimitResult::REASON_ALLOWED);
    expect($limited->isLimited())->toBeTrue();
    expect($limited->getReason())->toBe(RateLimitResult::REASON_LIMITED);
});

test('password reset policy reports limited result', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');
    $subject = 'subject-' . uniqid('', true);

    $limiter->consume('client_password_reset_email', $subject, 3);
    $second = $limiter->consume('client_password_reset_email', $subject);

    expect($second->isLimited())->toBeTrue();
    expect($second->getReason())->toBe(RateLimitResult::REASON_LIMITED);
});

test('zero-token consumption checks quota without consuming it', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');
    $subject = 'subject-' . uniqid('', true);

    $initial = $limiter->consume('client_signup_email', $subject, 0);
    $limiter->consume('client_signup_email', $subject, 5);
    $exhausted = $limiter->consume('client_signup_email', $subject, 0);

    expect($initial->isLimited())->toBeFalse();
    expect($initial->getRemaining())->toBe(5);
    expect($exhausted->isLimited())->toBeTrue();
    expect($exhausted->getRemaining())->toBe(0);
});

test('consume or throw returns allowed result', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');

    $result = $limiter->consumeOrThrow('api_guest', 'subject-' . uniqid('', true));

    expect($result->isLimited())->toBeFalse();
    expect($result->getReason())->toBe(RateLimitResult::REASON_ALLOWED);
});

test('consume or throw raises rate limit exception', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');
    $subject = 'subject-' . uniqid('', true);
    $limiter->consume('client_password_reset_email', $subject, 3);

    expect(fn (): RateLimitResult => $limiter->consumeOrThrow('client_password_reset_email', $subject))
        ->toThrow(function (ClientFence\Security\RateLimitException $exception): void {
            expect($exception->getCode())->toBe(429);
            expect($exception->getMessage())->toBe('Rate limit exceeded. Please try again later.');
            expect($exception->getRateLimitResult()->getPolicy())->toBe('client_password_reset_email');
            expect($exception->hasRetryAfter())->toBeTrue();
            expect($exception->getRetryAfterSeconds())->toBeGreaterThan(0);
            expect($exception->getRetryAfterSeconds())->toBeLessThanOrEqual(3600);
        });
});

test('unknown policy throws exception', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');

    expect(fn (): RateLimitResult => $limiter->consume('unknown_policy', 'subject'))
        ->toThrow(ClientFence\Exception::class, 'Rate limiter policy unknown_policy is not defined or invalid');
});

test('CIDR whitelist bypasses limiter', function (): void {
    $limiter = createRateLimiter(requestIp: '10.0.0.5', whitelist: ['10.0.0.0/8']);

    $result = $limiter->consume('api_guest', '10.0.0.5');

    expect($result->isLimited())->toBeFalse();
    expect($result->isBypassed())->toBeTrue();
    expect($result->getReason())->toBe(RateLimitResult::REASON_WHITELISTED);
});

test('whitelist uses request IP for authenticated subjects', function (): void {
    $limiter = createRateLimiter(requestIp: '10.0.0.5', whitelist: ['10.0.0.0/8']);

    $result = $limiter->consume('api_authenticated_account', 'client:123');

    expect($result->isLimited())->toBeFalse();
    expect($result->isBypassed())->toBeTrue();
    expect($result->getReason())->toBe(RateLimitResult::REASON_WHITELISTED);
});

test('non-whitelisted request IP limits authenticated subject', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1', whitelist: ['10.0.0.0/8']);

    $limiter->consume('client_email_verification_resend_account', 'client:123', 3);
    $second = $limiter->consume('client_email_verification_resend_account', 'client:123');

    expect($second->isLimited())->toBeTrue();
    expect($second->isBypassed())->toBeFalse();
    expect($second->getReason())->toBe(RateLimitResult::REASON_LIMITED);
});

test('does not track IP counters before they are limited', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');

    $limiter->consume('api_guest', '1.1.1.1');

    expect($limiter->listIpCounters())->toBe([]);
});

test('lists limited IP counters with retry information', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');

    $limiter->consume('client_password_reset_ip', '1.1.1.1', 10);
    $limiter->consume('client_password_reset_ip', '1.1.1.1');

    $counters = $limiter->listIpCounters('1.1.1.1');
    expect($counters)->toHaveCount(1);
    expect($counters[0]['limited'])->toBeTrue();
    expect($counters[0]['remaining'])->toBe(0);
    expect($counters[0]['retry_after'])->toBeString();
    expect($counters[0]['retry_after_seconds'])->toBeGreaterThan(0);
});

test('a refused zero-token check tracks the IP counter, as a sign-in lockout is checked', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');

    $limiter->consume('api_login', '1.1.1.1', 10);
    expect($limiter->listIpCounters())->toBe([]);

    expect($limiter->consume('api_login', '1.1.1.1', 0)->isLimited())->toBeTrue()
        ->and($limiter->listIpCounters('1.1.1.1'))->toHaveCount(1);
});

test('reset IP clears tracked counters and limiter state', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');

    $limiter->consume('client_password_reset_ip', '1.1.1.1', 10);
    expect($limiter->consume('client_password_reset_ip', '1.1.1.1')->isLimited())->toBeTrue();

    $removed = $limiter->resetIp('1.1.1.1');

    expect($removed)->toBe(1);
    expect($limiter->listIpCounters())->toBe([]);
    expect($limiter->consume('client_password_reset_ip', '1.1.1.1')->isLimited())->toBeFalse();
});

test('reset all clears tracked counters and limiter state', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1');

    $limiter->consume('client_password_reset_ip', '1.1.1.1', 10);
    $limiter->consume('client_password_reset_ip', '1.1.1.1');
    expect($limiter->listIpCounters())->toHaveCount(1);

    expect($limiter->resetAll())->toBeTrue();

    expect($limiter->listIpCounters())->toBe([]);
    expect($limiter->consume('client_password_reset_ip', '1.1.1.1')->isLimited())->toBeFalse();
});

test('an IPv6 address counts as its /64, IPv4 as itself', function (string $subject, string $group): void {
    expect(ClientFence\Security\RateLimiter::ipGroup($subject))->toBe($group)
        ->and(ClientFence\Security\RateLimiter::ipGroup($group))->toBe($group);
})->with([
    ['2001:DB8:1:2:aaaa:bbbb:cccc:dddd', '2001:db8:1:2::/64'],
    ['2001:db8:1:2::1/64', '2001:db8:1:2::/64'],
    ['::ffff:192.0.2.7', '192.0.2.7'],
    ['192.0.2.7', '192.0.2.7'],
    ['client:123', 'client:123'],
    ['192.0.2.7/64', '192.0.2.7/64'],
    ['', ''],
]);

test('addresses of one IPv6 /64 share a limit, listed and reset by any of them or by the /64', function (string $given): void {
    $limiter = createRateLimiter(requestIp: '2001:db8:1:2::1');

    $limiter->consume('client_password_reset_ip', '2001:db8:1:2::1', 10);

    expect($limiter->consume('client_password_reset_ip', '2001:db8:1:2:ffff::9')->isLimited())->toBeTrue()
        ->and($limiter->consume('client_password_reset_ip', '2001:db8:1:3::1')->isLimited())->toBeFalse()
        ->and($limiter->getStatus('client_password_reset_ip', $given)->isLimited())->toBeTrue()
        ->and(array_column($limiter->listIpCounters($given), 'ip'))->toBe(['2001:db8:1:2::/64']);

    $di = new Pimple\Container();
    $di['rate_limiter'] = $limiter;
    $security = new ClientFence\Mod\Security\Service();
    $security->setDi($di);
    expect($security->getRateLimitList(null, $given))->toHaveCount(1);

    expect($limiter->resetIp($given))->toBe(1)
        ->and($limiter->listIpCounters())->toBe([])
        ->and($limiter->consume('client_password_reset_ip', '2001:db8:1:2::1')->isLimited())->toBeFalse();
})->with(['2001:db8:1:2::1', '2001:DB8:1:2:0:0:0:5', '2001:db8:1:2::/64']);

test('disabled limiter does not track IP counters', function (): void {
    $limiter = createRateLimiter(requestIp: '1.1.1.1', enabled: false);

    $result = $limiter->consume('api_guest', '1.1.1.1');

    expect($result->getReason())->toBe(RateLimitResult::REASON_DISABLED);
    expect($limiter->listIpCounters())->toBe([]);
});

test('whitelisted IP does not track counters', function (): void {
    $limiter = createRateLimiter(requestIp: '10.0.0.5', whitelist: ['10.0.0.0/8']);

    $result = $limiter->consume('api_guest', '10.0.0.5');

    expect($result->getReason())->toBe(RateLimitResult::REASON_WHITELISTED);
    expect($limiter->listIpCounters())->toBe([]);
});

test('a service module adds its own policies from its manifest; the core policies stay', function (): void {
    $di = Tests\Helpers\container();
    $di['rate_limit_cache'] = new ArrayAdapter();
    $request = Mockery::mock(Request::class);
    $request->shouldReceive('getClientIp')->andReturn('192.0.2.7');
    $di['request'] = $request;
    $limiter = new ClientFence\Security\RateLimiter();
    $limiter->setDi($di);

    // Domain lookup declares domain_lookup_ip (60 an hour) in Servicedomain/manifest.json.
    expect($limiter->consume('domain_lookup_ip', '192.0.2.7')->getLimit())->toBe(60)
        ->and($limiter->consume('domain_lookup_batch_ip', '192.0.2.7')->getLimit())->toBe(180)
        ->and($limiter->consume('api_login', '192.0.2.7')->getLimit())->toBe(10)
        ->and(ClientFence\ServiceTypes::rateLimits($di))->toHaveKeys(['domain_lookup_ip', 'domain_lookup_batch_ip'])
        ->and(array_filter(array_keys(ClientFence\ServiceTypes::rateLimits($di)), fn (string $n): bool => !preg_match('/^[a-z0-9]+_/', $n)))->toBe([]);
});

test('a malformed module policy is left out, so it cannot break the reset of every policy', function (array $policy, bool $valid): void {
    expect((new ReflectionMethod(ClientFence\ServiceTypes::class, 'validPolicy'))->invoke(null, $policy))->toBe($valid);
})->with([
    'domain lookup' => [['policy' => 'fixed_window', 'limit' => 60, 'interval' => '1 hour'], true],
    'unknown policy' => [['policy' => 'fixed-window', 'limit' => 60, 'interval' => '1 hour'], false],
    'limit as text' => [['policy' => 'fixed_window', 'limit' => '60', 'interval' => '1 hour'], false],
    'zero limit' => [['policy' => 'fixed_window', 'limit' => 0, 'interval' => '1 hour'], false],
    'bad interval' => [['policy' => 'fixed_window', 'limit' => 60, 'interval' => 'one hour please'], false],
    'no time at all' => [['policy' => 'fixed_window', 'limit' => 60, 'interval' => '0 seconds'], false],
    'no interval' => [['policy' => 'token_bucket', 'limit' => 60], false],
]);
