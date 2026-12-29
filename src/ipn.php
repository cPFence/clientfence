<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'load.php';

use ClientFence\Http\ApiResponseFactory;
use ClientFence\Http\ResponseFactory;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/* @var Symfony\Component\HttpFoundation\Request $request */
global $request;

// ClientFence core patch: keep a gateway return without a session cookie from replacing the payer's session.
header_register_callback(static function () use ($request): void {
    if (!$request->cookies->has(session_name())) {
        header_remove('Set-Cookie');
    }
});

$di = include Path::join(PATH_ROOT, 'di.php');
$di['translate']();
$apiResponseFactory = new ApiResponseFactory();
// ClientFence core patch: the API request log keeps each gateway notice when ticked (Activity/ApiLog.php).
ClientFence\Mod\Activity\ApiLog::webhook($di, $request);

$invoiceID = $request->get('invoice_id');
if ($invoiceID !== null) {
    $invoiceID = filter_var($invoiceID, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($invoiceID === false) {
        emitResponse(new JsonResponse(['result' => null, 'error' => ['message' => 'Invalid invoice ID']], 400));
    }
}

$gatewayID = $request->get('gateway_id');

if ($gatewayID !== null) {
    $gatewayID = filter_var($gatewayID, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($gatewayID === false) {
        emitResponse(new JsonResponse(['result' => null, 'error' => ['message' => 'Invalid gateway ID']], 400));
    }
}

// ClientFence core patch (0.8.9 port): bound callback input before parsing or queuing it.
$rawBody = stream_get_contents($request->getContent(true), ClientFence\Mod\Invoice\ServiceTransaction::MAX_CALLBACK_BODY_SIZE + 1);
if ($rawBody === false || strlen($rawBody) > ClientFence\Mod\Invoice\ServiceTransaction::MAX_CALLBACK_BODY_SIZE) {
    emitResponse(new JsonResponse(['result' => null, 'error' => ['message' => 'Callback body is too large']], 413));
}

$ipn = [
    'invoice_id' => $invoiceID,
    'gateway_id' => $gatewayID,
    'source' => 'ipn',
    'get' => $request->query->all(),
    'post' => $request->request->all(),
    'server' => $request->server->all(),
    'http_raw_post_data' => $rawBody,
];

// ClientFence core patch: PayPal Auto-Pay's notices about a billing agreement (cancelled at PayPal) name no invoice.
if ($gatewayID !== null && $di['dbal']->fetchOne('SELECT gateway FROM pay_gateway WHERE id = ?', [$gatewayID]) === 'PayPalAutoPay') {
    $ipn['skip_validation'] = true;
}
// ClientFence core patch: PayU's payment webhooks (one address set in the PayU dashboard) name no invoice: its txnid does.
if ($gatewayID !== null && $di['dbal']->fetchOne('SELECT gateway FROM pay_gateway WHERE id = ?', [$gatewayID]) === 'PayU') {
    $ipn['skip_validation'] = true;
}

// ClientFence core patch: an adapter's noticeReply takes notices without an invoice and replies on every delivery.
$adapter = null;
if ($gatewayID !== null) {
    try {
        $adapter = $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($di['db']->getExistingModelById('PayGateway', $gatewayID));
    } catch (Throwable $adapterError) {
    }
}
$hasNoticeReply = $adapter !== null && is_callable([$adapter, 'noticeReply']);
if ($hasNoticeReply) {
    $ipn['skip_validation'] = true;
}

$contentType = $request->headers->get('Content-Type', '');
$isJsonWebhook = str_contains((string) $contentType, 'application/json') && !empty($rawBody);
if ($isJsonWebhook) {
    $ipn['skip_validation'] = true;
}

// ClientFence core patch (CF-807): a notice the gateway did not send is never recorded (Invoice/NoticeCheck.php); a browser still goes back to its invoice.
$refused = $adapter !== null && ClientFence\Mod\Invoice\NoticeCheck::refused($di, $gatewayID, $adapter, $ipn);
// ClientFence core patch (CF-939): a form's signature covers only some of its fields, and they are not in $rawBody when it is multipart.
if (($adapter === null || $ipn['post'] !== [] || !ClientFence\Mod\Invoice\NoticeCheck::$genuine) && max(strlen($rawBody), strlen(http_build_query($ipn['post']))) > ClientFence\Mod\Invoice\ServiceTransaction::MAX_UNPROVEN_SIZE) {
    emitResponse(new JsonResponse(['result' => null, 'error' => ['message' => 'Callback body is too large']], 413));
}

try {
    if ($refused) {
        throw new Exception('The payment notice is not genuine');
    }
    // GoCardless without its token or secret yet: the error is answered and nothing is recorded.
    if (isset($adapterError) && $di['dbal']->fetchOne('SELECT gateway FROM pay_gateway WHERE id = ?', [$gatewayID]) === 'GoCardless') {
        throw $adapterError;
    }
    $service = $di['mod_service']('invoice', 'transaction');

    // JSON webhooks (Stripe, etc.) require fast 2xx acknowledgment.
    // When running under FastCGI, decouple the HTTP response from processing:
    // create the transaction, send 200, then finish in the background via
    // fastcgi_finish_request().
    if ($isJsonWebhook && !$hasNoticeReply && function_exists('fastcgi_finish_request')) {
        $transactionId = $service->create($ipn);
        $response = $apiResponseFactory->create($transactionId);
        sendResponse($response);
        fastcgi_finish_request();

        // Process in the background; errors are logged on the transaction.
        $service->processAndCatchErrors((int) $transactionId);

        return;
    }

    $output = $service->createAndProcess($ipn);
    if ($hasNoticeReply && is_string($reply = $adapter->noticeReply($ipn))) {
        emitResponse(new Response($reply, 200, ['Content-Type' => 'text/html; charset=UTF-8']));
    }
    $response = $apiResponseFactory->create($output);
} catch (Exception $e) {
    ClientFence\Mod\Activity\ApiLog::$webhookError = $e->getMessage();
    $response = $apiResponseFactory->create(null, $e);
    if ($refused) {
        // The provider sends it again, so a corrected secret still gets it; GoCardless asks for 498.
        $response->setStatusCode($adapter instanceof Payment_Adapter_GoCardless ? 498 : 400);
    } elseif (ClientFence\Mod\Invoice\NoticeCheck::$unanswered) {
        // PayPal did not confirm its notice now: it sends the notice again.
        $response->setStatusCode(503);
    }
}

// redirect to invoice if gateways requires
if ($request->query->has('redirect') && $request->query->has('invoice_hash')) {
    $invoiceHash = $request->query->get('invoice_hash');
    // ClientFence core patch: back only to the invoice the address names and its hash matches, on the site the payer came back to.
    $url = $di['mod_service']('Invoice', 'PayGateway')->invoiceReturnUrl($invoiceID ?: null, is_string($invoiceHash) ? $invoiceHash : '');
    if ($url !== null) {
        // ClientFence core patch (CF-893): the webhook may have recorded the refusal before the browser came back.
        $setup = $ipn['get']['setup_intent'] ?? null;
        if ($adapter instanceof Payment_Adapter_Stripe && is_string($setup) && $di['dbal']->fetchOne(
            "SELECT 1 FROM `transaction` t JOIN invoice i ON i.id = t.invoice_id WHERE i.id = ? AND i.status = 'unpaid'
             AND t.gateway_id = ? AND t.txn_id = ? AND t.s_id IS NOT NULL AND t.status = 'error' AND t.txn_status = 'canceled'",
            [$invoiceID, $gatewayID, $setup]
        )) {
            $controller = new ClientFence\Mod\Invoice\Controller\Client();
            $controller->setDi($di);
            emitResponse($controller->movesOn('invoice/' . $invoiceHash, __trans('Your payment did not go through. You can try again.')));
        }
        emitResponse((new ResponseFactory())->redirect($url));
    }
}

emitResponse($response);
