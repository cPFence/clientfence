<?php

declare(strict_types=1);

namespace ClientFence\Mod\Client;

use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Site;
use ClientFence\Tools;

/**
 * ClientFence: staff "Log in as client" for a client whose site (ClientFence\Site) is on another host. No session
 * is carried to that host: link() keeps a random one-time code for that client and site (hashed, in the cache, for
 * SECONDS), the browser opens /staff-sign-in/<code> on the client's site, and redeem() uses it up there and starts
 * a new client session on that host. The staff session stays on the staff host only. Without a site module, for a
 * client of the staff's own host, or when the client's site is not served now (staff are told), staff sign in on
 * this host as before.
 */
final class StaffSignIn
{
    public const int SECONDS = 60;

    /**
     * The address on client `$clientId`'s site that signs in as the client and opens client path `$path`, or null to
     * sign in on this host (Client\Api\Admin::login()). The caller has checked the staff permission.
     */
    public static function link(\Pimple\Container $di, int $clientId, int $adminId, string $path): ?string
    {
        if (!Site::active($di)) {
            return null;
        }
        $key = Site::storedKey($di, 'client', $clientId);
        $site = Site::byKey($di, $key);
        if ($site->key !== $key) {
            $di['mod_service']('system')->setPendingMessage(__trans('The client\'s site is not available now, so you are signed in as the client on this site.'));

            return null;
        }
        if ($site->host === Site::ofRequest($di)->host) {
            return null;
        }
        $code = bin2hex(random_bytes(32));
        $item = $di['cache']->getItem(self::cacheKey($code));
        $item->set(['client_id' => $clientId, 'site' => $key, 'admin_id' => $adminId, 'path' => $path, 'expires' => time() + self::SECONDS]);
        $item->expiresAfter(self::SECONDS);
        $di['cache']->save($item);

        return Site::within($di, $site, static fn (): string => $di['url']->link('staff-sign-in/' . $code));
    }

    /**
     * /staff-sign-in/<code> on the request's site: uses the code up (once, also when it is refused) and signs in as its
     * client in a new session. Returns the client path to open, or null (unknown, used, expired, for another site, or
     * the client is gone) with nothing signed in.
     */
    public static function redeem(\Pimple\Container $di, string $code): ?string
    {
        if (preg_match('/^[a-f0-9]{64}\z/', $code) !== 1 || !Site::active($di)) {
            return null;
        }
        $kept = Tools::withLock($di, 'staff-sign-in:' . substr(hash('sha256', $code), 0, 40), static function () use ($di, $code): mixed {
            $item = $di['cache']->getItem(self::cacheKey($code));
            $di['cache']->deleteItem(self::cacheKey($code));

            return $item->isHit() ? $item->get() : null;
        });
        $here = Site::ofRequest($di);
        if (!is_array($kept) || (int) ($kept['expires'] ?? 0) < time() || !array_key_exists('site', $kept)
            || $kept['site'] !== $here->key || Site::byKey($di, $kept['site'])->host !== $here->host) {
            return null;
        }
        $client = $di['em']->getRepository(Client::class)->find((int) $kept['client_id']);
        if (!$client instanceof Client) {
            return null;
        }
        $session = $di['session'];
        $session->regenerateId();
        $session->set('client_id', $client->getId());
        Users::startSession($di, null, byStaff: true);
        $di['logger']->info('Staff #%s logged in as client #%s on %s', (int) $kept['admin_id'], $client->getId(), $here->host);

        return (string) $kept['path'];
    }

    private static function cacheKey(string $code): string
    {
        return 'staff_sign_in.' . hash('sha256', $code);
    }
}
