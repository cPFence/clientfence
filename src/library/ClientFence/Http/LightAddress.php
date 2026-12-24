<?php

declare(strict_types=1);

namespace ClientFence\Http;

use ClientFence\App;
use ClientFence\Authorization;
use ClientFence\Config;
use ClientFence\Mod\Extension\Entity\Extension;
use ClientFence\Url;
use Pimple\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ClientFence: light addresses, for a page that asks the server again every few seconds. GET /light/<module>/<name> is
 * answered by a switched-on module before the session, the languages, the routes, the theme and the widgets start, so
 * an answer costs the module's own queries and one more (whether an extension module is switched on), and on another
 * site's host, what its site module asks.
 *
 * The module has the class ClientFence\Mod\<Module>\Controller\Light (modules/<Module>/Controller/Light.php) with one
 * public method per address: get_<name>(Request $request): Response. <module> is the module id; it and <name> are
 * lower-case letters, digits and "_", a letter first. The container comes through setDi(), as in every controller. Build
 * the address with $di['url']->link('light/<module>/<name>'), in Twig {{ 'light/<module>/<name>'|url(null, 'client') }}:
 * it is on the page's site, in the install's folder.
 *
 * What holds as on every page (load.php): the config, a running or unfinished update, HTTPS, trusted proxies
 * ($request->getClientIp()), the site of the host name (Site::ofRequest()), the security headers, and maintenance mode with
 * its allowed addresses and IPs (503; staff are not known here, so they get it too).
 *
 * What a light method may do: read the request, and read or write its own tables with $di['dbal'].
 * What it may not do:
 * - know who is signed in. No session is read, started or written; $di['session'], the signed-in client and staff member and
 *   the API objects throw, and $di['auth'] says nobody. Whoever may see an answer proves it with a secret of the module's own
 *   in the request, checked here on every call: the address is public;
 * - set a cookie (removed from the answer);
 * - show translated text: __trans() may not exist. Answer data, and keep the texts in the page that asks;
 * - start what it does not need: $di['em'], $di['db'], $di['mod_config'], $di['rate_limiter'] and most services read
 *   many files or make more queries;
 * - wait for an outside service.
 *
 * The answer gets Cache-Control: no-store unless the method set another. Whatever it throws is logged and answers an empty 500, so
 * a refusal (403, 429) is an answer it returns. An unknown address is 404, another method than GET 405, a module that
 * cannot run on this PHP 503, all without a body.
 */
final class LightAddress
{
    private const string PREFIX = '/light/';

    public static function matches(Request $request): bool
    {
        $path = RequestFactory::getRoutePath($request);

        // The staff area's own prefix may be /light.
        return str_starts_with($path, self::PREFIX) && !Url::inAdminArea($path);
    }

    /** load.php, on a new container: nothing may start the session here, not even the logger, which asks who is signed in. */
    public static function close(Container $di): void
    {
        $closed = static fn (): never => throw new \LogicException('A light address has no session, no signed-in client or staff member and no API (ClientFence\Http\LightAddress).');
        // api_guest, api_client and api_admin are built with api_proxy.
        foreach (['session', 'loggedin_client', 'loggedin_admin', 'api_identity', 'api_proxy', 'api_dispatcher', 'api_system'] as $service) {
            $di[$service] = $closed;
        }
        $di['auth'] = static fn (): Authorization => new class extends Authorization {
            public function __construct()
            {
            }

            #[\Override]
            public function isClientLoggedIn(): bool
            {
                return false;
            }

            #[\Override]
            public function isAdminLoggedIn(): bool
            {
                return false;
            }
        };
    }

    /** index.php, for a request that matches(). */
    public static function answer(Container $di, Request $request): Response
    {
        try {
            $response = self::dispatch($di, $request);
        } catch (\Throwable $e) {
            error_log("{$e->getMessage()} at {$e->getFile()} : {$e->getLine()}");
            $response = new Response('', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        $response->headers->remove('Set-Cookie');
        // And one the module set with setcookie().
        header_remove('Set-Cookie');
        // What Symfony answers when nothing set the header.
        if ($response->headers->get('Cache-Control') === 'no-cache, private') {
            $response->headers->set('Cache-Control', 'no-store');
        }

        return $response;
    }

    private static function dispatch(Container $di, Request $request): Response
    {
        if (!$request->isMethod('GET')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'GET']);
        }
        if (Config::getProperty('maintenance_mode.enabled', false)) {
            $app = new App();
            $app->setDi($di);
            if ($app->maintenanceApplies()) {
                return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
            }
        }
        $notFound = new Response('', Response::HTTP_NOT_FOUND);
        if (preg_match('~^/light/([a-z][a-z0-9_]*)/([a-z][a-z0-9_]*)$~D', RequestFactory::getRoutePath($request), $address) !== 1) {
            return $notFound;
        }
        $module = $di['mod']($address[1]);
        // One query, not Extension\Service: that starts the entity manager.
        if (!$module->hasLightController() || (!$module->isCore() && $di['dbal']->fetchOne(
            'SELECT 1 FROM extension WHERE type = ? AND name = ? AND status = ?',
            [Extension::TYPE_MOD, $address[1], Extension::STATUS_INSTALLED],
        ) === false)) {
            return $notFound;
        }
        // System Health tells staff why; a log line for every call would only fill the log.
        if ($module->cannotRun() !== null) {
            return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $controller = $module->getLightController();
        $method = 'get_' . $address[2];

        return method_exists($controller, $method) && is_callable([$controller, $method]) ? $controller->$method($request) : $notFound;
    }
}
