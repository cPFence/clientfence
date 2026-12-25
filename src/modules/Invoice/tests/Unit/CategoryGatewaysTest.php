<?php

declare(strict_types=1);

use ClientFence\Mod\Invoice\GatewayFees;
use ClientFence\Mod\Invoice\Receipts;
use ClientFence\Mod\Invoice\SavedCards;
use ClientFence\Mod\Invoice\Service;
use ClientFence\Mod\Invoice\ServicePayGateway;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;

function categoryGatewayFixture(): array
{
    $di = container();
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE product_category (id INTEGER PRIMARY KEY, gateways TEXT)');
    $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, product_category_id INTEGER, is_addon INTEGER DEFAULT 0)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, product_id INTEGER, config TEXT, group_id TEXT, client_id INTEGER)');
    $db->executeStatement('CREATE TABLE invoice_item (invoice_id INTEGER, id INTEGER PRIMARY KEY, type TEXT, unit TEXT, rel_id TEXT, task TEXT, price REAL, quantity REAL)');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, approved INTEGER, gateway_id INTEGER)');
    $db->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, currency TEXT, created_at TEXT, status TEXT, txn_status TEXT, gateway_id INTEGER)');
    foreach ([null, '[7,8]', '[8,9]', '[9]'] as $index => $list) {
        $id = $index + 1;
        $db->insert('product_category', ['id' => $id, 'gateways' => $list]);
        $db->insert('product', ['id' => $id, 'product_category_id' => $id]);
    }
    $db->insert('client_order', ['id' => 10, 'product_id' => 2]);
    $db->insert('invoice', ['id' => 5, 'status' => 'unpaid', 'approved' => 1]);
    $di['dbal'] = $db;
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 5;
    $invoice->currency = 'USD';
    $invoice->status = 'unpaid';

    return [$di, $invoice];
}

test('product category gateway lists intersect', function (array $products, ?array $expected): void {
    [$di] = categoryGatewayFixture();

    expect(ServicePayGateway::categoryGateways($di, $products))->toBe($expected);
})->with([
    'no list' => [[1], null],
    'one category' => [[2], [7, 8]],
    'two categories with one common gateway' => [[2, 3], [8]],
    'two disjoint categories' => [[2, 4], []],
]);

test('invoice payment methods and selection use only the gateways of the linked orders', function (string $type, array $expected): void {
    [$di, $invoice] = categoryGatewayFixture();
    $di['dbal']->insert('invoice_item', ['invoice_id' => 5, 'type' => $type, 'rel_id' => $type === 'order' ? '10' : null]);
    $gateways = [];
    foreach ([7 => 'Stripe', 8 => 'PayTabs', 9 => 'Custom'] as $id => $code) {
        $gateway = new Model_PayGateway();
        $gateway->loadBean(new Tests\Helpers\DummyBean());
        $gateway->id = $id;
        $gateway->allow_single = true;
        $gateway->accepted_currencies = '["USD"]';
        $gateway->gateway = $code;
        $gateways[] = $gateway;
    }
    $db = Mockery::mock(ClientFence\Database::class);
    $db->allows('find')->andReturn($gateways);
    $db->allows('findOne')->andReturn(null);
    $di['db'] = $db;
    $invoiceService = Mockery::mock(Service::class);
    $invoiceService->allows('getBalanceDue')->andReturn(10.0);
    $invoiceService->allows('isInvoiceTypeDeposit')->andReturn($type === 'deposit');
    $subscription = Mockery::mock();
    $subscription->allows('isSubscribable')->andReturn(false);
    $gatewayService = new ServicePayGateway();
    $gatewayService->setDi($di);
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => match ($sub) {
        'PayGateway' => $gatewayService,
        'Subscription' => $subscription,
        default => $invoiceService,
    });

    $methods = array_column(Receipts::paymentMethods($di, 10.0, 'USD', invoice: $invoice), null, 'id');
    expect(array_keys($methods))->toBe($expected)
        // Stripe's payment form is on our own page, PayTabs' is not (getConfig() 'on_site').
        ->and([$methods[7]['on_site'], $methods[8]['on_site']])->toBe([true, false]);
    if ($type === 'order') {
        expect(fn () => GatewayFees::choose($di, $invoice, 9))->toThrow(ClientFence\InformationException::class, 'Payment method not found');
    }
})->with([
    'order-linked invoice' => ['order', [7, 8]],
    'invoice with no products' => ['custom', [7, 8, 9]],
    'Add Funds' => ['deposit', [7, 8, 9]],
]);

test('a saved-card charge skips a gateway excluded by the invoice categories', function (): void {
    [$di, $invoice] = categoryGatewayFixture();
    $di['dbal']->insert('invoice_item', ['invoice_id' => 5, 'type' => 'order', 'rel_id' => '10']);
    $adapter = Mockery::mock(Payment_Adapter_Stripe::class);
    $adapter->allows('gatewayId')->andReturn(9);
    $adapter->shouldNotReceive('chargeSavedCard');

    expect(SavedCards::charge($di, $invoice, $adapter, true))->toBe(['paid' => false, 'error' => 'Payment method not found'])
        ->and($di['logger']->calls)->toContain(['method' => 'info', 'params' => ['Invoice #5: skipped saved payment method #9 excluded by product categories.', []]]);
});

test('hosted payment excludes a method restricted by the invoice categories', function (): void {
    [$di, $invoice] = categoryGatewayFixture();
    $di['dbal']->insert('invoice_item', ['invoice_id' => 5, 'type' => 'order', 'rel_id' => '10']);
    $service = Mockery::mock(ServicePayGateway::class);
    $service->allows('enabledFor')->andReturnArg(0);
    $di['mod_service'] = $di->protect(static fn (): object => $service);
    $controller = new ClientFence\Mod\Invoice\Controller\Client();
    $controller->setDi($di);

    expect((new ReflectionMethod($controller, 'offered'))->invoke($controller, $invoice, 9))->toBeFalse()
        ->and((new ReflectionMethod($controller, 'offered'))->invoke($controller, $invoice, 8))->toBeTrue();
});

test('hosted payment takes a gateway only for its currencies and while it is offered for one-time payments', function (array $gateway, bool $offered): void {
    [$di, $invoice] = categoryGatewayFixture();
    $model = new Model_PayGateway();
    $model->loadBean(new Tests\Helpers\DummyBean());
    foreach ($gateway + ['id' => 8, 'enabled' => 1, 'allow_single' => 1, 'accepted_currencies' => '["USD"]'] as $field => $value) {
        $model->{$field} = $value;
    }
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->allows('load')->with('PayGateway', 8)->andReturn($model);
    $service = new ServicePayGateway();
    $service->setDi($di);
    $di['mod_service'] = $di->protect(static fn (): object => $service);
    $controller = new ClientFence\Mod\Invoice\Controller\Client();
    $controller->setDi($di);

    expect((new ReflectionMethod($controller, 'offered'))->invoke($controller, $invoice, 8))->toBe($offered);
})->with([
    'offered' => [[], true],
    'another currency' => [['accepted_currencies' => '["EUR"]'], false],
    'hidden at checkout and on invoices' => [['allow_single' => 0], false],
    'off' => [['enabled' => 0], false],
]);

test('receipt uploads refuse a manual method excluded by the invoice categories', function (): void {
    [$di, $invoice] = categoryGatewayFixture();
    $di['dbal']->insert('invoice_item', ['invoice_id' => 5, 'type' => 'order', 'rel_id' => '10']);
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 3;
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->id = 9;
    $di['db']->allows('findOne')->with('Invoice', 'hash = ? AND client_id = ? AND approved = 1', ['receipt123', 3])->andReturn($invoice);
    $di['db']->allows('findOne')->with('PayGateway', 'id = ? AND enabled = 1', [9])->andReturn($gateway);
    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->allows('getAdapterClassName')->with($gateway)->andReturn(Payment_Adapter_Custom::class);
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['invoice:paygateway' => $gatewayService]));
    $api = new ClientFence\Mod\Invoice\Api\Client();
    $api->setDi($di);
    $api->setIdentity($client);

    expect(fn () => $api->receipt_send(['hash' => 'receipt123', 'gateway_id' => 9]))
        ->toThrow(ClientFence\InformationException::class, 'Payment method not found');
});

test('a paid service change invoice uses the category of the order on its upgrade record', function (): void {
    [$di, $invoice] = categoryGatewayFixture();
    $di['dbal']->executeStatement('CREATE TABLE client_order_upgrade (id INTEGER PRIMARY KEY, order_id INTEGER)');
    $di['dbal']->insert('client_order_upgrade', ['id' => 20, 'order_id' => 10]);
    $di['dbal']->insert('invoice_item', [
        'invoice_id' => 5, 'type' => Model_InvoiceItem::TYPE_HOOK_CALL,
        'task' => ClientFence\Mod\Order\Upgrades::EVENT, 'rel_id' => '{"upgrade_id":20}',
    ]);

    expect(ServicePayGateway::invoiceCategoryGateways($di, $invoice))->toBe([7, 8]);
});

test('an unpaid invoice cannot be saved with a payment method excluded by its categories', function (): void {
    [$di, $invoice] = categoryGatewayFixture();
    $di['dbal']->insert('invoice_item', ['invoice_id' => 5, 'type' => 'order', 'rel_id' => '10']);
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->enabled = 1;
    $di['db']->shouldReceive('load')->with('PayGateway', 9)->andReturn($gateway);
    $stored = 0;
    $di['db']->allows('store')->andReturnUsing(function () use (&$stored): int {
        return ++$stored;
    });
    $di['mod_service'] = $di->protect(fn (): object => new stdClass());
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows('pricesIncludeTax')->andReturn(false);
    $service->allows('refreshStatus');
    $service->setDi($di);

    expect(fn () => $service->updateInvoice($invoice, ['gateway_id' => 9]))
        ->toThrow(ClientFence\InformationException::class, 'Payment method not found')
        ->and($stored)->toBe(0);

    // The method it already had (set before the category was limited) does not block other edits.
    $invoice->gateway_id = 9;
    try {
        $service->updateInvoice($invoice, ['gateway_id' => 9]);
    } catch (Throwable $e) {
        // Later steps of the save need services this test does not set up.
    }
    expect(isset($e) ? $e->getMessage() : '')->not->toBe('Payment method not found')
        ->and($stored)->toBeGreaterThan(0);
});

test('a renewal does not preselect a gateway excluded by its product category', function (): void {
    [$di] = categoryGatewayFixture();
    $gateway = Mockery::mock(ServicePayGateway::class);
    $gateway->allows('enabledFor')->andReturn(9);
    $subscription = Mockery::mock();
    $subscription->allows('hasGatewaySubscriptionForOrder')->andReturn(false);
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $sub === 'Subscription' ? $subscription : $gateway);
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 10;
    $order->gateway_id = 9;
    $order->currency = 'USD';
    $service = new Service();
    $service->setDi($di);

    expect($service->renewalGatewayId($order))->toBeNull();
});

test('a renewal that would empty the grouped gateway intersection gets its own invoice', function (): void {
    [$di, $invoice] = categoryGatewayFixture();
    $db = $di['dbal'];
    $db->executeStatement('ALTER TABLE client_order ADD COLUMN unpaid_invoice_id INTEGER');
    $db->executeStatement('ALTER TABLE invoice ADD COLUMN paid_at TEXT');
    $db->insert('client_order', ['id' => 11, 'product_id' => 3]);
    $db->insert('client_order', ['id' => 12, 'product_id' => 4]);
    $orders = [];
    foreach ([10, 11, 12] as $id) {
        $order = new Model_ClientOrder();
        $order->loadBean(new Tests\Helpers\DummyBean());
        $order->id = $id;
        $order->client_id = 7;
        $order->currency = 'USD';
        $order->expires_at = '2030-01-01 10:00:00';
        $orders[$id] = $order;
    }
    $di['db']->allows('getExistingModelById')->andReturnUsing(fn (string $model, int $id): Model_ClientOrder => $orders[$id]);
    $subscriptions = Mockery::mock();
    $subscriptions->allows('hasGatewaySubscriptionForOrder')->andReturn(false);
    $di['mod_service'] = $di->protect(fn (): object => $subscriptions);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('generateForOrderLocked')->once()->with($orders[10], null, null, false)->andReturn($invoice);
    $service->shouldReceive('generateForOrderLocked')->once()->with($orders[11], null, $invoice, false)->andReturn($invoice);
    $service->allows('finishRenewalInvoice', 'applyPartCreditToRenewal', 'approveInvoice');
    $service->shouldReceive('renewInvoice')->once()->with($orders[12], [])->andReturn(6);
    $service->setDi($di);

    expect($service->batchRenewalInvoice([10, 11, 12]))->toBe(['invoice_ids' => [5, 6], 'skipped_order_ids' => []]);
});

test('the one-page checkout offers only the payment methods of its product category', function (): void {
    [$di] = categoryGatewayFixture();
    $gateways = [];
    foreach ([7, 8, 9] as $id) {
        $gateway = new Model_PayGateway();
        $gateway->loadBean(new Tests\Helpers\DummyBean());
        $gateway->id = $id;
        $gateway->allow_single = true;
        $gateway->accepted_currencies = '["USD"]';
        $gateway->gateway = 'Custom';
        $gateways[] = $gateway;
    }
    $db = Mockery::mock(ClientFence\Database::class);
    $db->allows('find')->andReturn($gateways);
    $di['db'] = $db;
    $gatewayService = new ServicePayGateway();
    $gatewayService->setDi($di);
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $gatewayService);
    $api = new ClientFence\Mod\Invoice\Api\Guest();
    $api->setDi($di);

    expect(array_column($api->payment_methods(['amount' => 10, 'currency' => 'USD', 'product_id' => 2]), 'id'))->toBe([7, 8])
        ->and(array_column($api->payment_methods(['amount' => 10, 'currency' => 'USD', 'product_id' => 1]), 'id'))->toBe([7, 8, 9]);
});

test('only the site\'s first GoCardless gateway is offered, listed, paid with and preselected', function (?array $offered, int $first, int $other): void {
    [$di, $invoice] = categoryGatewayFixture();
    $di['dbal']->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
    $di['dbal']->executeStatement('ALTER TABLE invoice ADD COLUMN client_id INTEGER');
    $di['dbal']->executeStatement('ALTER TABLE client_order ADD COLUMN site TEXT');
    $di['dbal']->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $di['dbal']->insert('client_order', ['id' => 11, 'product_id' => 1]);
    $gateways = [];
    foreach ([6 => 'Custom', 7 => 'GoCardless', 8 => 'GoCardless', 9 => 'GoCardless'] as $id => $code) {
        $gateways[$id] = Tests\Helpers\model(Model_PayGateway::class, ['id' => $id, 'name' => $code, 'gateway' => $code, 'enabled' => 1, 'allow_single' => 1, 'allow_recurrent' => 0, 'accepted_currencies' => '["USD"]']);
    }
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    // Listed in the order set on Payment Gateways, the last one first: "first" is still the lowest id.
    $di['db']->allows('find')->andReturn(array_reverse($gateways));
    $di['db']->allows('load')->andReturnUsing(fn (string $type, int $id): ?object => $gateways[$id] ?? null);
    $di['db']->allows('findOne')->andReturnUsing(fn (string $type, string $where): ?object => match ($type) {
        // The lowest id of the kind among those the site offers ("id IN (...)").
        'PayGateway' => $gateways[preg_match('/id IN \(([\d,]+)\)/', $where, $ids) === 1 ? min(array_diff(explode(',', $ids[1]), ['6'])) : 7],
        'Invoice' => $invoice,
        default => null,
    });
    $gatewayService = new ServicePayGateway();
    $gatewayService->setDi($di);
    $subscription = Mockery::mock();
    $subscription->allows(['isSubscribable' => false, 'hasGatewaySubscriptionForOrder' => false]);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->allows(['getBalanceDue' => 10.0, 'isInvoiceTypeDeposit' => false, 'checkInvoiceAuth' => null]);
    $service->setDi($di);
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => match ($sub) {
        'PayGateway' => $gatewayService,
        'Subscription' => $subscription,
        default => $service,
    });
    if ($offered !== null) {
        Tests\Helpers\offeringSite($di, ['gateway' => $offered]);
    }
    $renewal = fn (int $gatewayId): ?int => $service->renewalGatewayId(Tests\Helpers\model(Model_ClientOrder::class, ['id' => 11, 'gateway_id' => $gatewayId, 'currency' => 'USD']));

    expect(array_column(Receipts::paymentMethods($di, 10.0, 'USD', invoice: $invoice), 'id'))->toBe([$first, 6])
        ->and(array_column(Receipts::paymentMethods($di, 10.0, 'USD'), 'id'))->toBe([$first, 6])
        ->and(array_keys($gatewayService->getActive(['format' => 'pairs'])))->toBe([$first, 6])
        ->and(fn () => GatewayFees::choose($di, $invoice, $other))->toThrow(ClientFence\InformationException::class, 'Payment method not found')
        // Back to the invoice page, before the gateway and its fee are put on the invoice.
        ->and(fn () => $service->processInvoice(['hash' => 'abc', 'gateway_id' => $other]))->toThrow(ClientFence\Exception::class, 'Payment method not found', 815)
        ->and($di['dbal']->fetchOne('SELECT gateway_id FROM invoice WHERE id = 5'))->toBeNull()
        ->and($renewal($first))->toBe($first)
        ->and($renewal($other))->toBeNull();

    // Staff still see every gateway.
    unset($di['request']);
    $di['request'] = Symfony\Component\HttpFoundation\Request::create('/api/admin/order/update');
    expect(array_keys($gatewayService->getActive(['format' => 'pairs'])))->toBe([9, 8, 7, 6]);
})->with([
    'no site module' => [null, 7, 8],
    'site that offers the second and third' => [[6, 8, 9], 8, 9],
]);
