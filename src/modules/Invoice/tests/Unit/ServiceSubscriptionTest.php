<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Mod\Client\Service as ClientService;
use ClientFence\Mod\Currency\Repository\CurrencyRepository;
use ClientFence\Mod\Currency\Service as CurrencyService;
use ClientFence\Mod\Invoice\ServicePayGateway;
use ClientFence\Mod\Invoice\ServiceSubscription;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\Mod\Product\Service as ProductService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;

function createSubscriptionDbal(): Connection
{
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE subscription (id INTEGER PRIMARY KEY, rel_type TEXT, rel_id INTEGER, status TEXT, sid TEXT)');
    $connection->executeStatement('CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, rel_id INTEGER)');
    $connection->executeStatement('CREATE TABLE client_order_meta (client_order_id INTEGER, name TEXT, value TEXT)');
    $connection->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, amount REAL)');
    $connection->executeStatement("INSERT INTO subscription (id, rel_type, rel_id, status, sid) VALUES (7, 'invoice', 25, 'active', 'sub_123')");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, type, rel_id) VALUES (25, 'order', 10), (25, 'order', 11)");

    return $connection;
}

test('gets dependency injection container', function (): void {
    $service = new ServiceSubscription();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toBe($di);
});

test('creates a subscription', function (): void {
    $service = new ServiceSubscription();
    $subscriptionModel = new Model_Subscription();
    $subscriptionModel->loadBean(new Tests\Helpers\DummyBean());
    $newId = 10;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('dispense')
        ->atLeast()->once()
        ->andReturn($subscriptionModel);
    $dbMock->shouldReceive('store')
        ->atLeast()->once()
        ->andReturn($newId);

    $eventsMock = Mockery::mock('ClientFence\EventManager');
    $eventsMock->shouldReceive('fire')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['events_manager'] = $eventsMock;

    $service->setDi($di);

    $data = [
        'client_id' => 1,
        'gateway_id' => 2,
    ];

    $result = $service->create(new Model_Client(), new Model_PayGateway(), $data);
    expect($result)->toBeInt()->toBe($newId);
});

test('updates a subscription', function (): void {
    $service = new ServiceSubscription();
    $subscriptionModel = new Model_Subscription();
    $subscriptionModel->loadBean(new Tests\Helpers\DummyBean());
    $data = [
        'status' => '',
        'sid' => '',
        'period' => '',
        'amount' => '',
        'currency' => '',
    ];

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $result = $service->update($subscriptionModel, $data);
    expect($result)->toBeTrue();
});

test('cancels the stored subscription at the gateway when canceled status is saved', function (): void {
    $service = new ServiceSubscription();
    $subscriptionModel = new Model_Subscription();
    $subscriptionModel->loadBean(new Tests\Helpers\DummyBean());
    $subscriptionModel->status = 'canceled';
    $subscriptionModel->sid = 'sub_old';
    $subscriptionModel->pay_gateway_id = 2;

    $gatewayModel = new Model_PayGateway();
    $gatewayModel->loadBean(new Tests\Helpers\DummyBean());

    $adapter = new class {
        public ?string $canceledSubscriptionId = null;

        public function cancelSubscription(string $subscriptionId): void
        {
            $this->canceledSubscriptionId = $subscriptionId;
        }
    };

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')
        ->once()
        ->with($gatewayModel)
        ->andReturn($adapter);

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('PayGateway', 2, 'Payment gateway not found')
        ->andReturn($gatewayModel);
    $dbMock->shouldReceive('store')->once()->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $payGatewayService);
    $service->setDi($di);

    expect($service->update($subscriptionModel, ['status' => 'canceled', 'sid' => 'sub_new', 'skip_gateway' => true]))->toBeTrue()
        ->and($subscriptionModel->status)->toBe('canceled')
        ->and($subscriptionModel->sid)->toBe('sub_new')
        ->and($adapter->canceledSubscriptionId)->toBe('sub_old');
});

test('does not call the gateway when canceling a subscription without a sid', function (): void {
    $service = new ServiceSubscription();
    $subscriptionModel = new Model_Subscription();
    $subscriptionModel->loadBean(new Tests\Helpers\DummyBean());
    $subscriptionModel->status = 'active';
    $subscriptionModel->sid = null;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')->once()->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(function (): void {
        throw new RuntimeException('The gateway should not be loaded');
    });
    $service->setDi($di);

    expect($service->update($subscriptionModel, ['status' => 'canceled']))->toBeTrue()
        ->and($subscriptionModel->status)->toBe('canceled');
});

test('schedules a subscription cancellation at the gateway', function (): void {
    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->sid = 'sub_123';
    $subscription->pay_gateway_id = 2;

    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());

    $adapter = new class {
        public ?string $scheduledSubscriptionId = null;

        public function cancelSubscriptionAtPeriodEnd(string $subscriptionId): void
        {
            $this->scheduledSubscriptionId = $subscriptionId;
        }
    };

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($gateway)->andReturn($adapter);

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->once()->with('PayGateway', 2, 'Payment gateway not found')->andReturn($gateway);
    $db->shouldReceive('store')->once()->with($subscription)->andReturn(1);

    $di = container();
    $di['db'] = $db;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $payGatewayService);

    $service = new ServiceSubscription();
    $service->setDi($di);
    $service->scheduleCancellation($subscription);

    expect($adapter->scheduledSubscriptionId)->toBe('sub_123')
        ->and($subscription->status)->toBe(ServiceSubscription::STATUS_PENDING_CANCELLATION);
});

test('updates subscription status from a gateway without calling the adapter', function (): void {
    $service = new ServiceSubscription();
    $subscriptionModel = new Model_Subscription();
    $subscriptionModel->loadBean(new Tests\Helpers\DummyBean());
    $subscriptionModel->status = 'active';

    $subscriptionId = 1;
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->once()
        ->with('Subscription', $subscriptionId, 'Subscription not found')
        ->andReturn($subscriptionModel);
    $dbMock->shouldReceive('store')->once()->andReturn(1);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(function (): void {
        throw new RuntimeException('The gateway should not be loaded');
    });
    $service->setDi($di);

    expect($service->updateStatusFromGateway($subscriptionId, 'canceled'))->toBeTrue()
        ->and($subscriptionModel->status)->toBe('canceled');
});

test('cancels subscriptions linked to an order and skips them on retry', function (): void {
    $subscriptionModel = new Model_Subscription();
    $subscriptionModel->loadBean(new Tests\Helpers\DummyBean());
    $subscriptionModel->status = 'active';

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 10;

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getExistingModelById')
        ->twice()
        ->with('Subscription', 7, 'Subscription not found')
        ->andReturn($subscriptionModel);

    $service = Mockery::mock(ServiceSubscription::class)->makePartial();
    $service->shouldReceive('cancel')->once()->with($subscriptionModel);
    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = createSubscriptionDbal();
    $service->setDi($di);

    expect($service->cancelForOrder($orderModel))->toBe(1);
    $subscriptionModel->status = 'canceled';
    expect($service->cancelForOrder($orderModel))->toBe(0);
});

test('keeps manual gateway subscriptions active until PayPal confirms cancellation', function (string $path): void {
    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->id = 7;
    $subscription->sid = 'I-PAYPAL';
    $subscription->status = 'active';
    $subscription->pay_gateway_id = 2;
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 10;

    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->with('Subscription', 7, 'Subscription not found')->andReturn($subscription);
    $db->shouldReceive('getExistingModelById')->with('PayGateway', 2, 'Payment gateway not found')->andReturn($gateway);
    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('getPaymentAdapter')->with($gateway)
        ->andReturn(new Payment_Adapter_PayPalEmail(['email' => 'merchant@example.com']));
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db'] = $db;
    $di['dbal'] = createSubscriptionDbal();
    $service = new ServiceSubscription();
    $service->setDi($di);
    $di['mod_service'] = $di->protect(fn ($module, $sub) => $sub === 'Subscription' ? $service : $gatewayService);

    if ($path === 'notification') {
        $db->shouldReceive('store')->once()->with($subscription)->andReturn(7);
        $api = Mockery::mock();
        $api->shouldReceive('invoice_transaction_get')->once()->andReturn([
            'invoice_id' => 25, 'type' => 'subscr_cancel', 'txn_id' => 'CANCEL-1',
            'txn_status' => null, 'amount' => null, 'currency' => null,
        ]);
        $api->shouldReceive('invoice_get')->once()->with(['id' => 25])->andReturn(['id' => 25, 'client' => ['id' => 9]]);
        $api->shouldReceive('invoice_subscription_get')->once()->with(['sid' => 'I-PAYPAL'])->andReturn(['id' => 7]);
        $api->shouldReceive('invoice_transaction_update')->once();
        $adapter = new Payment_Adapter_PayPalEmail(['email' => 'merchant@example.com']);
        $adapter->setDi($di);
        $adapter->processTransaction($api, 42, [
            'get' => ['invoice_id' => 25, 'sig' => ClientFence\Tools::signCallbackParams(2, 25)],
            'post' => ['txn_type' => 'subscr_cancel', 'subscr_id' => 'I-PAYPAL'],
        ], 2);
        expect($subscription->status)->toBe('canceled');

        return;
    }

    $db->shouldNotReceive('store');
    if ($path === 'order') {
        $other = new Model_Subscription();
        $other->loadBean(new Tests\Helpers\DummyBean());
        $other->status = 'active';
        $di['dbal']->insert('subscription', ['id' => 8, 'rel_type' => 'invoice', 'rel_id' => 25, 'status' => 'active']);
        $db->shouldReceive('getExistingModelById')->with('Subscription', 8, 'Subscription not found')->andReturn($other);
        $service = Mockery::mock(ServiceSubscription::class)->makePartial();
        $service->setDi($di);
        $service->shouldReceive('cancel')->once()->with($other);
        expect($service->cancelForOrder($order))->toBe(1)
            ->and($di['logger']->calls[0]['method'])->toBe('warning')
            ->and($di['logger']->calls[0]['params'][0])->toContain('Order #10', 'subscription #7', 'I-PAYPAL');
    } else {
        expect(fn () => $path === 'update' ? $service->update($subscription, ['status' => 'canceled']) : $service->cancel($subscription))
            ->toThrow(ClientFence\InformationException::class, 'Cancel subscription I-PAYPAL in PayPal');
    }
    expect($subscription->status)->toBe('active');
})->with(['cancel', 'update', 'order', 'notification']);

test('finalizes a scheduled cancellation by canceling its order and service, unless it is paid past the gateway end', function (?string $expiresAt, bool $cancels): void {
    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->status = ServiceSubscription::STATUS_PENDING_CANCELLATION;
    $subscription->rel_type = 'invoice';
    $subscription->rel_id = 25;

    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->status = Model_ClientOrder::STATUS_ACTIVE;
    $order->expires_at = $expiresAt;

    $dbal = createSubscriptionDbal();
    $dbal->insert('client_order_meta', [
        'client_order_id' => 10,
        'name' => ClientFence\Mod\Order\Service::META_CANCEL_AT_PERIOD_END,
        'value' => '1',
    ]);

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->once()->with('Subscription', 7, 'Subscription not found')->andReturn($subscription);
    $db->shouldReceive('getExistingModelById')->once()->with('ClientOrder', 10, 'Order not found')->andReturn($order);
    $db->shouldReceive('store')->once()->with($subscription)->andReturn(7);

    $orderService = Mockery::mock(ClientFence\Mod\Order\Service::class);
    $orderService->shouldReceive('finalizeCancellationFromGateway')
        ->times($cancels ? 1 : 0)
        ->with($order, 'Subscription ended at the payment gateway')
        ->andReturn(true);
    $orderService->shouldReceive('saveStatusChange')->times($cancels ? 0 : 1)->with($order, Mockery::pattern('/stays active until then/'));

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $dbal;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $orderService);

    $service = new ServiceSubscription();
    $service->setDi($di);

    expect($service->finalizeCancellationFromGateway(7))->toBeTrue()
        ->and($subscription->status)->toBe('canceled');
})->with([
    'no expiry' => [null, true],
    'ends with the gateway period' => [date('Y-m-d H:i:s', time() + 3600), true],
    // A renewal paid outside the gateway (credit or by hand) keeps its paid month.
    'paid a month past the gateway end' => [date('Y-m-d H:i:s', time() + 30 * 86400), false],
]);

test('reports end-of-period cancellation support for active gateway subscriptions', function (): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 10;

    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->sid = 'sub_123';
    $subscription->pay_gateway_id = 2;

    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $adapter = new class {
        public function cancelSubscriptionAtPeriodEnd(string $subscriptionId): void
        {
        }
    };

    $db = Mockery::mock(\ClientFence\Database::class);
    $db->shouldReceive('getExistingModelById')->once()->with('Subscription', 7, 'Subscription not found')->andReturn($subscription);
    $db->shouldReceive('getExistingModelById')->once()->with('PayGateway', 2, 'Payment gateway not found')->andReturn($gateway);

    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('getPaymentAdapter')->once()->with($gateway)->andReturn($adapter);

    $di = container();
    $di['db'] = $db;
    $di['dbal'] = createSubscriptionDbal();
    $di['mod_service'] = $di->protect(fn () => $gatewayService);

    $service = new ServiceSubscription();
    $service->setDi($di);

    expect($service->canCancelAtPeriodEndForOrder($order))->toBeTrue();
});

test('finds a subscription ID by gateway SID without throwing for missing records', function (): void {
    $dbal = Mockery::mock();
    $dbal->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT id FROM subscription WHERE sid = :sid', ['sid' => 'sub_123'])
        ->andReturn('7');
    $dbal->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT id FROM subscription WHERE sid = :sid', ['sid' => 'sub_missing'])
        ->andReturn(false);

    $di = container();
    $di['dbal'] = $dbal;

    $service = new ServiceSubscription();
    $service->setDi($di);

    expect($service->findIdBySid('sub_123'))->toBe(7)
        ->and($service->findIdBySid('sub_missing'))->toBeNull();
});

test('converts to api array', function (): void {
    $service = new ServiceSubscription();
    $subscriptionModel = new Model_Subscription();
    $subscriptionModel->loadBean(new Tests\Helpers\DummyBean());

    $clientModel = new Model_Client();
    $clientModel->loadBean(new Tests\Helpers\DummyBean());

    $gatewayModel = new Model_PayGateway();
    $gatewayModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('ClientFence\Database');
    $callCount = 0;
    $dbMock->shouldReceive('load')
        ->atLeast()->once()
        ->andReturnUsing(function () use ($clientModel, $gatewayModel, &$callCount) {
            return ++$callCount === 1 ? $clientModel : $gatewayModel;
        });

    $clientServiceMock = Mockery::mock(ClientService::class);
    $clientServiceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn([]);

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($clientServiceMock, $payGatewayService) {
        if ($serviceName == 'Client') {
            return $clientServiceMock;
        }
        if ($sub == 'PayGateway') {
            return $payGatewayService;
        }
    });
    $di['db'] = $dbMock;
    $service->setDi($di);

    $expected = [
        'id' => '',
        'sid' => '',
        'period' => '',
        'amount' => '',
        'currency' => '',
        'status' => '',
        'created_at' => '',
        'updated_at' => '',
        'client' => [],
        'gateway' => [],
    ];

    $result = $service->toApiArray($subscriptionModel);
    expect($result)->toBeArray();
    expect($result)->toHaveKey('id');
    expect($result)->toHaveKey('client');
    expect($result)->toHaveKey('gateway');
    expect($result['client'])->toBeArray();
    expect($result['gateway'])->toBeArray();
});

test('deleting a subscription stops an active gateway charge before removing the record', function (string $status, ?string $sid, ?string $adapter): void {
    $service = new ServiceSubscription();
    $subscriptionModel = new Model_Subscription();
    $subscriptionModel->loadBean(new Tests\Helpers\DummyBean());
    $subscriptionModel->status = $status;
    $subscriptionModel->sid = $sid;
    $subscriptionModel->pay_gateway_id = 2;

    $dbMock = Mockery::mock('ClientFence\Database');
    $gateway = $adapter ? new Model_PayGateway() : null;
    $dbMock->allows('load')->with('PayGateway', 2)->andReturn($gateway);
    $dbMock->allows('getExistingModelById')->with('PayGateway', 2, 'Payment gateway not found')->andReturn($gateway);
    $gateways = Mockery::mock(ServicePayGateway::class);
    $gateways->allows('getAdapterClassName')->andReturn($adapter);
    if ($adapter === Payment_Adapter_Stripe::class && $status === 'active' && $sid) {
        $stripe = Mockery::mock(Payment_Adapter_Stripe::class);
        $stripe->expects('cancelSubscription')->with($sid)->globally()->ordered();
        $gateways->expects('getPaymentAdapter')->with($gateway)->andReturn($stripe);
    }

    $eventsMock = Mockery::mock('ClientFence\EventManager');
    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn () => $gateways);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['events_manager'] = $eventsMock;
    $service->setDi($di);

    if ($adapter === Payment_Adapter_PayPalEmail::class) {
        $gateways->expects('getPaymentAdapter')->andReturn(new Payment_Adapter_PayPalEmail(['email' => 'merchant@example.com']));
        expect(fn () => $service->delete($subscriptionModel))->toThrow(ClientFence\InformationException::class, 'Cancel subscription I-PAYPAL in PayPal');

        return;
    }
    $dbMock->expects('trash')->with($subscriptionModel)->globally()->ordered();
    $eventsMock->expects('fire');
    expect($service->delete($subscriptionModel))->toBeTrue();
})->with([
    'active' => ['active', 'sub_1', Payment_Adapter_Stripe::class],
    'already canceled' => ['canceled', 'sub_1', Payment_Adapter_Stripe::class],
    'no subscription ID' => ['active', null, Payment_Adapter_Stripe::class],
    'removed gateway' => ['active', 'sub_1', null],
    'no cancellation method' => ['active', 'sub_1', Payment_Adapter_Custom::class],
    'PayPal without keys' => ['active', 'I-PAYPAL', Payment_Adapter_PayPalEmail::class],
]);

test('gets search query with various parameters', function (array $data, string $expectedSqlPart, array $expectedParams): void {
    $service = new ServiceSubscription();
    $di = container();

    $service->setDi($di);
    $result = $service->getSearchQuery($data);

    expect($result)->toBeArray();
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();

    expect($result[1])->toBe($expectedParams);
    expect(str_contains((string) $result[0], $expectedSqlPart))->toBeTrue();
})->with([
    [
        [], 'FROM subscription', [],
    ],
    [
        ['status' => 'active'], 'AND status = :status', [':status' => 'active'],
    ],
    [
        ['invoice_id' => '1'], 'AND invoice_id = :invoice_id', [':invoice_id' => '1'],
    ],
    [
        ['gateway_id' => '2'], 'AND gateway_id = :gateway_id', [':gateway_id' => '2'],
    ],
    [
        ['client_id' => '3'], 'AND client_id  = :client_id', [':client_id' => '3'],
    ],
    [
        ['currency' => 'EUR'], 'AND currency =  :currency', [':currency' => 'EUR'],
    ],
    [
        ['date_from' => '1234567'], 'AND UNIX_TIMESTAMP(created_at) >= :date_from', [':date_from' => '1234567'],
    ],
    [
        ['date_to' => '1234567'], 'AND UNIX_TIMESTAMP(created_at) <= :date_to', [':date_to' => '1234567'],
    ],
    [
        ['id' => '10'], 'AND id = :id', [':id' => '10'],
    ],
    [
        ['sid' => '10'], 'AND sid = :sid', [':sid' => '10'],
    ],
]);

test('returns false when invoice is not subscribable', function (): void {
    $service = new ServiceSubscription();
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $invoice_id = 2;
    $result = $service->isSubscribable($invoice_id);
    expect($result)->toBeBool()->toBeFalse();
});

test('only an invoice without a part payment can start a subscription', function (float $paid, bool $subscribable): void {
    $service = new ServiceSubscription();
    $dbMock = Mockery::mock('ClientFence\Database');

    $getAllResults = [
        ['type' => 'custom', 'period' => '1W', 'price' => 10, 'quantity' => 1],
        // The gateway fee (GatewayFees.php) has no period and is paid with each payment.
        ['type' => 'custom', 'period' => null, 'price' => 0.3, 'quantity' => 1, 'task' => 'gateway_fee'],
    ];
    $dbMock->shouldReceive('getAll')
        ->atLeast()->once()
        ->andReturn($getAllResults);

    $di = container();
    $di['db'] = $dbMock;
    $invoices = Mockery::mock(ClientFence\Mod\Invoice\Service::class);
    $invoices->expects('getAmountPaid')->with(2)->andReturn($paid);
    $di['mod_service'] = $di->protect(fn () => $invoices);
    $service->setDi($di);

    expect($service->isSubscribable(2))->toBe($subscribable);
})->with([[0.0, true], [2.5, false]]);

test('a renewal invoice cannot subscribe an order that already has another active subscription', function (int $relId, bool $subscribable): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 10;
    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->rel_id = $relId;

    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getAll')->once()->with(Mockery::any(), [':id' => 26])->andReturn([
        ['type' => 'order', 'rel_id' => 10, 'period' => '1M', 'price' => 20, 'quantity' => 1],
    ]);
    $db->shouldReceive('load')->once()->with('ClientOrder', 10)->andReturn($order);
    $db->shouldReceive('getExistingModelById')->once()->with('Subscription', 7, 'Subscription not found')->andReturn($subscription);
    $di = container();
    $di['db'] = $db;
    $di['dbal'] = createSubscriptionDbal();
    $service = new ServiceSubscription();
    $service->setDi($di);

    expect($service->isSubscribable(26))->toBe($subscribable);
})->with([
    'another invoice\'s subscription' => [25, false],
    'the invoice\'s own subscription' => [26, true],
]);

test('a domain invoice can subscribe only at its renewal price in the order currency', function (float $price, bool $subscribable, bool $priced = true, ?float $override = null, bool $inclusive = false): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 10;
    $order->product_id = 5;
    $order->service_type = 'domain';
    $order->status = Model_ClientOrder::STATUS_PENDING_SETUP;
    $order->currency = 'EUR';
    $config = ['action' => 'register', 'tld' => '.com', 'period' => '1Y'];
    $order->config = json_encode($config);
    $subscription = new Model_Subscription();
    $subscription->loadBean(new Tests\Helpers\DummyBean());
    $subscription->rel_id = 26;

    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('getAll')->once()->with(Mockery::any(), [':id' => 26])->andReturn([
        ['type' => 'order', 'rel_id' => 10, 'period' => '1Y', 'price' => $price, 'quantity' => 1],
    ]);
    $db->shouldReceive('load')->once()->with('ClientOrder', 10)->andReturn($order);
    $db->shouldReceive('getExistingModelById')->once()->with('Subscription', 7, 'Subscription not found')->andReturn($subscription);
    $product = (new Product())->setType(ProductService::DOMAIN);
    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')->once()->with(5)->andReturn($product);
    $productService->shouldReceive('inCurrency')->once()->with('EUR', null)->andReturnSelf();
    $renewal = $productService->shouldReceive('getProductRenewalLineConfig')->once()->with($product, $config);
    $priced ? $renewal->andReturn(['price' => 10.0, 'quantity' => 1]) : $renewal->andThrow(new ClientFence\Exception('Unknown TLD. Could not determine registration price'));
    $currencies = Mockery::mock(CurrencyRepository::class);
    $currencies->shouldReceive('getRateByCode')->atMost()->once()->with('EUR')->andReturn(2.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->atMost()->once()->andReturn($currencies);
    $di = container();
    $di['db'] = $db;
    $di['dbal'] = createSubscriptionDbal();
    if ($override !== null) {
        $di['dbal']->insert('client_order_meta', ['client_order_id' => 10, 'name' => 'domain_renewal_price', 'value' => $override]);
    }
    $di['dbal']->update('subscription', ['rel_id' => 26], ['id' => 7]);
    $di['dbal']->update('invoice_item', ['invoice_id' => 26], ['invoice_id' => 25]);
    $invoice = Mockery::mock(\ClientFence\Mod\Invoice\Service::class);
    $invoice->allows('pricesIncludeTax')->andReturn($inclusive);
    $invoice->allows('getAmountPaid')->andReturn(0.0);
    $tax = Mockery::mock(\ClientFence\Mod\Invoice\ServiceTax::class);
    if ($inclusive) {
        $db->shouldReceive('load')->once()->with('Client', 0)->andReturn(new Model_Client());
        $tax->shouldReceive('getLocationTaxRate')->once()->andReturn(20);
    }
    $di['mod_service'] = $di->protect(fn (string $module, ?string $sub = null) => match ($module) {
        'Product' => $productService,
        'Invoice' => $sub === 'Tax' ? $tax : $invoice,
        default => $currencyService,
    });
    $service = new ServiceSubscription();
    $service->setDi($di);

    expect($service->isSubscribable(26))->toBe($subscribable);
})->with([
    'registration 10, renewal 20' => [10.0, false],
    'registration 20, renewal 20' => [20.0, true],
    'agreed renewal amount' => [12.5, true, true, 12.5],
    'tax included in the agreed price' => [16.67, true, true, 20.0, true],
    'old net price matches the new gross amount' => [20.0, false, true, 20.0, true],
    'old price no longer matches' => [20.0, false, true, 12.5],
    'TLD no longer priced' => [20.0, false, false],
]);

test('gets subscription period', function (): void {
    $serviceMock = Mockery::mock(ServiceSubscription::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $period = '1W';
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')
        ->atLeast()->once()
        ->andReturn([['type' => 'custom', 'period' => $period, 'price' => 10, 'quantity' => 1]]);

    $di = container();
    $di['db'] = $dbMock;
    $serviceMock->setDi($di);

    $invoiceModel = new Model_Invoice();
    $invoiceModel->loadBean(new Tests\Helpers\DummyBean());

    $result = $serviceMock->getSubscriptionPeriod($invoiceModel);
    expect($result)->toBeString()->toBe($period);
});

test('has no subscription period beyond five years', function (string $period, ?string $expected): void {
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->once()->andReturn([['type' => 'custom', 'period' => $period, 'price' => 20, 'quantity' => 1]]);

    $di = container();
    $di['db'] = $dbMock;
    $service = new ServiceSubscription();
    $service->setDi($di);

    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 2;

    expect($service->getSubscriptionPeriod($invoice))->toBe($expected);
})->with([['5Y', '5Y'], ['6Y', null], ['10Y', null]]);

test('has no subscription period for an invoice with a discount line', function (): void {
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->once()->andReturn([
        ['type' => 'custom', 'period' => '1M', 'price' => 20, 'quantity' => 1],
        ['type' => 'custom', 'period' => null, 'price' => -5, 'quantity' => 1],
    ]);

    $di = container();
    $di['db'] = $dbMock;
    $service = new ServiceSubscription();
    $service->setDi($di);

    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 2;

    expect($service->getSubscriptionPeriod($invoice))->toBeNull();
});

test('unsubscribes', function (): void {
    $service = new ServiceSubscription();
    $subscriptionModel = new Model_Subscription();
    $subscriptionModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('store')
        ->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $service->unsubscribe($subscriptionModel);
});

test('a gateway can cancel or refund only with the method, and PayPal Email only with its REST API keys', function (): void {
    $keys = ['email' => 'merchant@example.com', 'test_mode' => false];

    expect(ServiceSubscription::gatewayCan(new stdClass(), 'cancelSubscription'))->toBeFalse()
        ->and(ServiceSubscription::gatewayCan(new class {
            public function cancelSubscription(string $id): void
            {
            }
        }, 'cancelSubscription'))->toBeTrue()
        ->and(ServiceSubscription::gatewayCan(new Payment_Adapter_PayPalEmail($keys), 'refundPayment'))->toBeFalse()
        ->and(ServiceSubscription::gatewayCan(new Payment_Adapter_PayPalEmail($keys + ['api_client_id' => 'id', 'api_secret' => 'secret']), 'refundPayment'))->toBeTrue();
});

test('a gateway that cannot find the subscription cannot cancel it', function (bool $found): void {
    $adapter = new class($found) {
        public function __construct(private bool $found)
        {
        }

        public function cancelSubscription(string $id): void
        {
        }

        public function canCancelSubscription(string $id): bool
        {
            return $this->found && $id === 'I-ACTIVE';
        }
    };

    expect(ServiceSubscription::gatewayCan($adapter, 'cancelSubscription', 'I-ACTIVE'))->toBe($found)
        ->and(ServiceSubscription::gatewayCan($adapter, 'cancelSubscription'))->toBeTrue();
})->with(['found at the gateway' => [true], 'unknown to the gateway' => [false]]);
