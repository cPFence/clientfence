<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

require __DIR__ . DIRECTORY_SEPARATOR . 'load.php';
global $di;

use DebugBar\DataCollector\TimeDataCollector;
use ClientFence\Http\LightAddress;
use ClientFence\Http\RequestFactory;
use ClientFence\Http\PaymentReturn;
use Symfony\Component\HttpFoundation\RedirectResponse;

$config = ClientFence\Config::getConfig();
$debugBar = null;
$timeCollector = null;
/* @var Symfony\Component\HttpFoundation\Request $request */
global $request;

// ClientFence core patch: a page asked for at another address (/index.php/invoice, /ADMIN) is sent on to its own (Url::ownPath()).
$ownPath = ClientFence\Url::ownPath(RequestFactory::getRoutePath($request));
if ($ownPath !== null) {
    emitResponse(new RedirectResponse($di['url']->link($ownPath, array_diff_key($request->query->all(), ['_url' => true])), 307, ['Cache-Control' => 'no-store']));
}

// ClientFence core patch: a light address is answered by its module before the session, languages, routes and theme (ClientFence\Http\LightAddress).
if (LightAddress::matches($request)) {
    emitResponse(LightAddress::answer($di, $request));
}

// ClientFence core patch: an uploaded SVG logo or icon, sent here by .htaccess (Clientfence/Branding.php).
$brandSvg = \ClientFence\Mod\Clientfence\Branding::svgResponse($request);
if ($brandSvg !== null) {
    emitResponse($brandSvg);
}

// ClientFence core patch: hand path-based payment notices to ipn.php before starting a session.
if (preg_match('~^/ipn/([1-9][0-9]*)$~D', RequestFactory::getRoutePath($request), $matches) === 1) {
    $request->query->set('gateway_id', $matches[1]);
    $request->query->remove('_url');

    require __DIR__ . DIRECTORY_SEPARATOR . 'ipn.php';
    exit;
}

// ClientFence core patch (0.8.9 port): return to the invoice before any session is started.
$paymentReturn = PaymentReturn::createResponse($request, $di['url']);
if ($paymentReturn !== null) {
    emitResponse($paymentReturn);
}
// ClientFence core patch: the accounting program's return reaches the Strict staff session the same way.
$accountingReturn = \ClientFence\Mod\Invoice\Accounting\Sync::returnHop($request, $di['url'])
    // ClientFence core patch: and the Google Drive or OneDrive sign-in of the cloud backups (Clientfence/CloudBackups.php).
    ?? \ClientFence\Mod\Invoice\Accounting\Sync::returnHop($request, $di['url'], \ClientFence\Mod\Clientfence\CloudBackups::CALLBACK);
if ($accountingReturn !== null) {
    emitResponse($accountingReturn);
}
// ClientFence core patch: an affiliate link sets its cookie and returns to the page without the code (Client/Affiliates/Link.php).
$affiliateHop = \ClientFence\Mod\Client\Affiliates\Link::hop($request, $di);
if ($affiliateHop !== null) {
    emitResponse($affiliateHop);
}

if ((bool) ($config['debug_and_monitoring']['debug'] ?? false)) {
    // Setting up the debug bar
    $debugBar = new DebugBar\StandardDebugBar();
    $timeCollector = $debugBar->getCollector('time');

    if (!$timeCollector instanceof TimeDataCollector) {
        throw new RuntimeException('Time collector not found in debug bar.');
    }

    // PDO collector
    $pdoCollector = new DebugBar\DataCollector\PDO\PDOCollector();

    // RedBean
    $pdoCollector->addConnection($di['pdo'], 'RedBeanPHP');

    // Doctrine
    $connection = $di['em']->getConnection();
    $native = $connection->getNativeConnection();

    if ($native instanceof PDO) {
        $pdoCollector->addConnection(new DebugBar\DataCollector\PDO\TraceablePDO($native), 'Doctrine');
    }

    $debugBar->addCollector($pdoCollector);

    $config['info']['salt'] = '********';
    $config['db'] = array_fill_keys(array_keys($config['db']), '********');

    $configCollector = new DebugBar\DataCollector\ConfigCollector($config);

    $debugBar->addCollector($configCollector);
}

$url = RequestFactory::normalizeRoutePath($request);
$http_err_code = RequestFactory::getHttpErrorCode($request);

$timeCollector?->startMeasure('session_start', 'Starting / restoring the session');

// ClientFence core patch (0.8.9 port): session recovery is restricted to the bound Google callback.
if ($url === '/google-sign-in/callback') {
    $restoredSessionId = \ClientFence\Mod\Client\Google::consumeRestoreToken($di, $request->query->all(), (string) $request->cookies->get(\ClientFence\Mod\Client\Google::COOKIE, ''));
    if ($restoredSessionId !== null) {
        session_id($restoredSessionId);
    }
}

$di['session']->getId();
// ClientFence core patch (CF-360): a client session is kept only on a site that lets its account in (Client\Users::checkSite()).
\ClientFence\Mod\Client\Users::checkSite($di);
$timeCollector?->stopMeasure('session_start');

// ClientFence core patch: the admin prefix as whole path segments (Url::inAdminArea()).
if (\ClientFence\Url::inAdminArea($url)) {
    define('ADMIN_AREA', true);
    $urlWithoutQueryString = parse_url($url, PHP_URL_PATH) ?? $url;
    // ClientFence core patch: only the leading prefix goes (a prefix of /staff kept /staff/staff/login from its route).
    $adminRelativeUrl = substr((string) $urlWithoutQueryString, strlen(ADMIN_PREFIX));
    $appUrl = $adminRelativeUrl;
    $app = new \ClientFence\AppAdmin([], $debugBar);
} else {
    define('ADMIN_AREA', false);
    $appUrl = $url;
    $app = new \ClientFence\AppClient([], $debugBar);
}

$app->setUrl($appUrl);
$app->setDi($di);

$timeCollector?->startMeasure('translate', 'Setting up translations');
$di['translate']();
$timeCollector?->stopMeasure('translate');

// If HTTP error code has been passed, handle it.
if (!is_null($http_err_code)) {
    switch ($http_err_code) {
        case 404:
            $e = new ClientFence\Exception('Page :url not found', [':url' => $url], 404);
            $response = $app->show404($e);

            break;
        default:
            $e = new ClientFence\Exception('HTTP Error :err_code occurred while attempting to load :url', [':err_code' => $http_err_code, ':url' => $url], $http_err_code);
            $response = $app->errorResponse($e);
    }
} else {
    // If no HTTP error passed, run the app.
    $response = $app->run();
}

$di['cookie_queue']->applyToResponse($response);

emitResponse($response);
