<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Http;

use ClientFence\Environment;
use ClientFence\ErrorPage;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

final readonly class ExceptionResponseFactory
{
    public function create(\Throwable $exception): Response
    {
        // Kept raw: the JSON branch is escaped by json_encode and shown via
        // textContent. Only the HTML error page below needs HTML escaping.
        $message = $exception->getMessage();

        if (Environment::isTesting()) {
            return new Response($this->formatTestingMessage($exception), $this->getStatusCode($exception), [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        // ClientFence core patch: database, template and PHP errors can carry SQL and account names, so only staff
        // (known from the session, without querying a failing database) see them; application messages stay.
        $showDetails = !empty($_SESSION['admin']['id']);
        if (!$showDetails && !$exception instanceof \ClientFence\Exception) {
            // Twig wraps an application message thrown while rendering; show that inner message.
            $previous = $exception->getPrevious();
            $message = $previous instanceof \ClientFence\Exception ? $previous->getMessage() : 'An unexpected error occurred. Please contact support.';
        }

        if (defined('API_MODE')) {
            $code = $exception->getCode() ?: 9998;

            return new JsonResponse(['result' => null, 'error' => ['message' => $message, 'code' => $code]]);
        }

        if ($showDetails && defined('DEBUG') && DEBUG && (new Filesystem())->exists(PATH_VENDOR)) {
            return new Response($this->renderWhoops($exception), $this->getStatusCode($exception));
        }

        // ClientFence core patch: a visitor's error page follows the Powered by choice (same request-cached answer as the footer).
        try {
            $di = $GLOBALS['di'] ?? null;
            $poweredByShown = $showDetails || $di === null || \ClientFence\RequestCache::remember(
                $di,
                'powered_by_shown',
                fn (): bool => ($di['events_manager'] ?? null)?->fire(['event' => 'onBeforeClientPoweredBy', 'isolated' => true]) !== false,
            );
        } catch (\Throwable) {
            $poweredByShown = true;
        }

        // PDO exceptions can carry a string SQLSTATE instead of an application error code.
        $code = $exception->getCode();

        return new Response((new ErrorPage())->renderPage(is_int($code) ? $code : 0, htmlspecialchars($message), showInstanceId: $showDetails, poweredByShown: $poweredByShown), $this->getStatusCode($exception));
    }

    public function formatTestingMessage(\Throwable $exception): string
    {
        return $exception::class . ': ' . $exception->getMessage() . ' in ' . $exception->getFile() . ':' . $exception->getLine() . PHP_EOL;
    }

    private function renderWhoops(\Throwable $exception): string
    {
        $whoops = new Run();
        $prettyPage = new PrettyPageHandler();
        $prettyPage->setPageTitle('An error occurred');
        $prettyPage->addDataTable('ClientFence environment', [
            'PHP Version' => PHP_VERSION,
            'Error code' => $exception->getCode(),
            'Instance ID' => defined('INSTANCE_ID') ? INSTANCE_ID : 'Unknown',
        ]);
        $whoops->pushHandler($prettyPage);
        $whoops->allowQuit(false);
        $whoops->writeToOutput(false);

        return $whoops->handleException($exception);
    }

    private function getStatusCode(\Throwable $exception): int
    {
        // getCode() is documented as int, but e.g. PDOException returns a string SQLSTATE.
        $code = $exception->getCode();

        return is_int($code) && $code >= 400 && $code <= 599 ? $code : Response::HTTP_INTERNAL_SERVER_ERROR;
    }
}
