<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Invoice\Controller\Client;
use Symfony\Component\HttpFoundation\RedirectResponse;

use function Tests\Helpers\container;

test('invoice browser controller redirects denied invoice access to invoice list', function (): void {
    $api = new class {
        public function invoice_get(array $data): array
        {
            throw new ClientFence\InformationException('You do not have permission to perform this action', [], 403);
        }
    };

    $app = Mockery::mock(\ClientFence\App::class);
    $app->shouldReceive('redirect')
        ->once()
        ->with('invoice')
        ->andReturn(new RedirectResponse('/invoice'));

    $di = container();
    $di['api_guest'] = $api;
    $di['is_client_logged'] = true;

    $controller = new Client();
    $controller->setDi($di);

    $response = $controller->get_invoice($app, str_repeat('a', 32));

    expect($response)->toBeInstanceOf(RedirectResponse::class)
        ->and($response->headers->get('Location'))->toBe('/invoice');
});

test('a denied invoice link asks a signed-out visitor to sign in, so they come back to that invoice', function (string $method): void {
    $api = new class {
        public function invoice_get(array $data): array
        {
            throw new ClientFence\InformationException('You do not have permission to perform this action', [], 403);
        }

        public function invoice_pdf(array $data): never
        {
            $this->invoice_get($data);
        }
    };
    $di = container();
    $di['api_guest'] = $api;
    // The app turns this into the sign-in page and keeps the link as the return address.
    $di['is_client_logged'] = fn () => throw new ClientFence\Security\AuthenticationRequiredException('client');
    $app = Mockery::mock(\ClientFence\App::class);
    $app->shouldNotReceive('redirect');
    $controller = new Client();
    $controller->setDi($di);

    expect(fn () => $controller->{$method}($app, str_repeat('a', 32)))->toThrow(ClientFence\Security\AuthenticationRequiredException::class);
})->with(['get_invoice', 'get_invoice_print', 'get_pdf']);

test('an authorized user who is not the owner gets a 403 page when saving a payment method', function (): void {
    $di = container();
    $di['is_client_logged'] = true;
    $di['session'] = Mockery::mock(ClientFence\Session::class)
        ->shouldReceive('get')->with(ClientFence\Mod\Client\Users::SESSION)->andReturn(['user_id' => 71, 'client_id' => 72, 'version' => 1])
        ->shouldReceive('get')->with('client_id')->andReturn(72)->getMock();
    $db = Mockery::mock(Doctrine\DBAL\Connection::class);
    $db->shouldReceive('fetchAssociative')->andReturn(['status' => 'active', 'session_version' => 1, 'owner' => 0, 'permissions' => 'invoices', 'email' => 'user@example.com', 'first_name' => 'Test', 'last_name' => 'User']);
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldReceive('getConnection')->andReturn($db)->getMock();
    $controller = new Client();
    $controller->setDi($di);

    try {
        expect(fn () => $controller->get_paytabs_save(Mockery::mock(\ClientFence\App::class)))
            ->toThrow(fn (ClientFence\InformationException $e) => expect($e->getCode())->toBe(403));
    } finally {
        ClientFence\Mod\Client\Users::forget();
    }
});

test('a payment link that cannot start a payment sends the client to the invoice page', function (ClientFence\Exception $refusal): void {
    $api = new class($refusal) {
        public function __construct(private readonly ClientFence\Exception $refusal)
        {
        }

        public function invoice_get(array $data): array
        {
            return ['id' => 7, 'hash' => $data['hash']];
        }

        public function invoice_payment(array $data): never
        {
            throw $this->refusal;
        }
    };
    $hash = str_repeat('b', 32);
    $app = Mockery::mock(\ClientFence\App::class);
    $app->shouldReceive('getRequest')->andReturn(Symfony\Component\HttpFoundation\Request::create('/'));
    $app->shouldReceive('redirect')->once()->with('invoice/' . $hash)->andReturn(new RedirectResponse('/invoice/' . $hash));
    $app->shouldNotReceive('render');

    $di = container();
    $di['api_guest'] = $api;
    $controller = new Client();
    $controller->setDi($di);

    expect($controller->get_banklink($app, $hash, 2)->headers->get('Location'))->toBe('/invoice/' . $hash);
})->with([
    'a recurring-only gateway that cannot pay it once' => [fn () => new ClientFence\Exception('One-time payments are not enabled for the selected payment gateway', null, 815)],
    'an invoice not waiting for payment' => [fn () => new ClientFence\InformationException('This invoice is not waiting for payment.', null, 815)],
    'an unknown payment method' => [fn () => new ClientFence\InformationException('Payment method not found', null, 813)],
    'a switched-off payment method' => [fn () => new ClientFence\Exception('Payment method not enabled', null, 814)],
]);

/*
 * CF-468: every return from saving a method on a provider's page (/payment-methods/<gateway>/saved) is found from the
 * controller's routes, not listed by hand, so a new gateway's route fails here until a cancel there is handled.
 */
test('a cancel or refusal on any provider page for saving a method brings the client back with a plain message', function (Throwable $refusal, string $next, string $back): void {
    // The only save returns not driven here, each with the reason a cancel on the provider's page never reaches it.
    // Path => [its handler, reason]: a route is skipped only when both match.
    $allowed = [
        '/payment-methods/paypal/saved' => ['get_paypal_saved', 'cancelling at PayPal goes to the vault\'s cancel_url (payment-methods); this return only follows an approval'],
        '/payment-methods/paypal-autopay/saved' => ['get_autopay_saved', 'cancelling the agreement at PayPal goes to its cancel_url (the start page); this return only follows an approval'],
        '/payment-methods/gocardless/saved' => ['get_gocardless_saved', 'leaving GoCardless\'s page goes to the flow\'s exit_uri (payment-methods); this return only follows a finished set-up'],
    ];
    $routes = [];
    $app = Mockery::mock(\ClientFence\App::class)->shouldIgnoreMissing();
    foreach (['get', 'post'] as $verb) {
        $app->allows($verb)->andReturnUsing(function (string $url, string $method) use (&$routes, $verb): void {
            if (preg_match('#^/payment-methods/[^/]+/saved$#', $url) === 1) {
                $routes[] = [strtoupper($verb), $url, $method];
            }
        });
    }
    (new Client())->register($app);
    $isAllowed = fn (array $route): bool => ($allowed[$route[1]][0] ?? null) === $route[2];
    foreach ($allowed as $path => [$handler]) {
        expect(in_array([$path, $handler], array_map(fn (array $route): array => [$route[1], $route[2]], $routes), true))
            ->toBeTrue("The allowed save return {$path} ({$handler}) is no longer a route: remove it from the allow-list.");
    }
    $driven = array_filter($routes, fn (array $route): bool => !$isAllowed($route));
    expect($driven)->not->toBeEmpty('No save return was checked.');

    foreach ($driven as [$verb, $url, $method]) {
        // The gateway the handler looks up (SavedCards::<gateway>()) is enabled, and its adapter refuses whatever it is asked.
        $di = container();
        $di['db'] = Mockery::mock();
        $di['db']->allows('findOne')->andReturnUsing(function (string $type, string $where, array $values): Model_PayGateway {
            $gateway = new Model_PayGateway();
            $gateway->loadBean(new Tests\Helpers\DummyBean());
            $gateway->gateway = (string) ($values[0] ?? '');

            return $gateway;
        });
        $payGateway = Mockery::mock();
        $payGateway->allows('getPaymentAdapter')->andReturnUsing(function (Model_PayGateway $gateway) use ($refusal): object {
            $class = 'Payment_Adapter_' . $gateway->gateway;
            $adapter = Mockery::mock($class);
            // Saved methods on (option(), canVault()); every call to the provider refuses.
            $answers = ['option' => true, 'canVault' => true, 'gatewayId' => 1];
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $public) {
                if ($public->isStatic() || str_starts_with($public->name, '__')) {
                    continue;
                }
                array_key_exists($public->name, $answers) ? $adapter->allows($public->name)->andReturn($answers[$public->name]) : $adapter->allows($public->name)->andThrow($refusal);
            }

            return $adapter;
        });
        $di['mod_service'] = $di->protect(fn (string $mod, string $sub = '') => strtolower($mod) . $sub === 'invoicePayGateway' ? $payGateway : throw new RuntimeException('no ' . $mod));
        $di['url'] = new class {
            public function link(string $path, array $params = []): string
            {
                return '/' . $path;
            }
        };
        $di['logger'] = new class {
            public array $calls = [];

            public function __call(string $name, array $arguments): void
            {
                $this->calls[] = sprintf(...$arguments);
            }
        };
        // What a provider sends back after a cancel: its own reference, whichever name the gateway uses, in the query of a
        // GET and the body of a POST; `next` is always in the return address.
        $refs = ['ref' => 'r1', 'AccessCode' => 'abcdefghij12', 'cart' => 'cf-client-7-save1-0123456789abcdef', 'br' => 'BRQ1', 'token' => 't1', 'tranRef' => 'TST1'];
        $request = Symfony\Component\HttpFoundation\Request::create($url . '?' . http_build_query(['next' => $next] + ($verb === 'GET' ? $refs : [])), $verb, $verb === 'POST' ? $refs : []);
        $return = Mockery::mock(\ClientFence\App::class);
        $return->allows('getRequest')->andReturn($request);
        $controller = new Client();
        $controller->setDi($di);
        $fix = "{$verb} {$url} ({$method}): route it through methodSaved(), or add it to the allow-list (\$allowed) with the reason a cancel never reaches it.";

        try {
            $page = (string) $controller->{$method}($return)->getContent();
        } catch (Throwable $e) {
            throw new RuntimeException("A cancel on the provider's page ends on the error page ({$e->getMessage()}). {$fix}", 0, $e);
        }

        expect(str_contains($page, 'location.replace("' . $back . '")'))->toBeTrue($fix)
            ->and(preg_match('#sessionStorage\.setItem\("flash-message","Your (card|payment method) was not saved\. You can try again\."\)#', $page))->toBe(1, $fix)
            ->and(str_contains($page, 'Cancelled'))->toBeFalse($fix)
            ->and($di['logger']->calls)->toBe(['Payment method not saved: Provider answer: Cancelled (321)'], $fix);
    }
})->with([
    'refused, from a free order' => [fn () => new ClientFence\InformationException('Provider answer: :error', [':error' => 'Cancelled (321)']), 'order/service/manage/5', '/order/service/manage/5'],
    'provider not answering, with a next address of another site' => [fn () => new Payment_Exception('Provider answer: :error', [':error' => 'Cancelled (321)']), 'https://example.com', '/payment-methods'],
]);
