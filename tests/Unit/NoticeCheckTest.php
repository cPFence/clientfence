<?php

declare(strict_types=1);

/**
 * ClientFence (CF-807): ipn.php refuses a notice its gateway did not send before it is recorded (Invoice/NoticeCheck.php),
 * and staff learn of it from the bell and System Health until a notice is accepted.
 */

namespace Tests\NoticeCheck;

use ClientFence\Mod\Activity\ApiLog;
use ClientFence\Mod\Clientfence\Notifications;
use ClientFence\Mod\Invoice\NoticeCheck;
use ClientFence\Mod\Invoice\ServiceTransaction;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class NoticeResponse extends \Error
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct();
    }
}

function emitResponse(Response $response): never
{
    throw new NoticeResponse($response);
}

const PAYPAL_NOTICE = ['txn_type' => 'web_accept', 'payment_status' => 'Pending', 'txn_id' => 'PP1', 'receiver_email' => 'shop@example.com', 'mc_gross' => '10.00', 'mc_currency' => 'USD'];

/**
 * Gateway #3 ("Card") with $class and $config as ipn.php sees it: deliver($request) returns the response, a recorded notice
 * is a row of `transaction`, processed by the adapter itself. $paypal: PayPal's answers, in order ('' = no answer).
 */
function world(string $class, array $config, array $paypal = []): object
{
    $world = new \stdClass();
    $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, name TEXT, gateway TEXT)');
    $db->executeStatement("INSERT INTO pay_gateway VALUES (3, 'Card', '" . substr($class, strlen('Payment_Adapter_')) . "')");
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, ipn TEXT)');
    $db->executeStatement('CREATE TABLE admin (id INTEGER PRIMARY KEY, status TEXT, system_name TEXT)');
    $db->executeStatement("INSERT INTO admin VALUES (1, 'active', NULL)");
    $db->executeStatement('CREATE TABLE ' . Notifications::TABLE . ' (audience TEXT, recipient_id INTEGER, kind TEXT, params TEXT, url TEXT, dedupe TEXT, created_at TEXT, read_at TEXT, UNIQUE (audience, recipient_id, dedupe))');
    $world->db = $db;
    $world->asked = 0;
    $http = new MockHttpClient(static function () use (&$paypal, $world): MockResponse {
        ++$world->asked;
        $answer = array_shift($paypal) ?? throw new \LogicException('PayPal was asked once too often');

        return $answer === '' ? throw new TransportException('Idle timeout') : new MockResponse($answer);
    });
    $di = \Tests\Helpers\container();
    $di['dbal'] = $db;
    $em = \Mockery::mock(\Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getConnection')->andReturn($db);
    $di['em'] = $em;
    $di['http_client'] = $http;
    $di['logger'] = new \Tests\Helpers\TestLogger();
    $gateway = new \Model_PayGateway();
    $transaction = new \Model_Transaction();
    $transaction->loadBean(new \Tests\Helpers\DummyBean());
    $transaction->status = \Model_Transaction::STATUS_RECEIVED;
    $di['db']->allows('getExistingModelById')->with('PayGateway', 3)->andReturn($gateway);
    $di['db']->allows('getExistingModelById')->with('Transaction', \Mockery::any())->andReturn($transaction);
    $di['db']->allows('load')->with('Admin', 1)->andReturn(new \Model_Admin());
    $di['db']->allows('load')->with('Transaction', \Mockery::any())->andReturnNull();

    $adapter = static function () use ($class, $config, $di): object {
        $adapter = new $class($config + ['gateway_id' => 3, 'test_mode' => false]);
        $adapter->setDi($di);

        return $adapter;
    };
    $gateways = \Mockery::mock();
    $gateways->allows('getPaymentAdapter')->andReturnUsing($adapter);
    $gateways->allows('invoiceReturnUrl')->with(5, 'abc')->andReturn('https://shop.example/invoice/abc');
    $service = \Mockery::mock(ServiceTransaction::class)->makePartial();
    $service->allows('create')->andReturnUsing(static function (array $ipn) use ($db): int {
        $db->insert('`transaction`', ['invoice_id' => $ipn['invoice_id'], 'ipn' => json_encode(['server' => ApiLog::noticeServer($ipn['server'])] + $ipn)]);

        return (int) $db->lastInsertId();
    });
    $world->processed = [];
    $service->allows('processTransaction')->andReturnUsing(static function (int $id) use ($world, $db, $adapter): void {
        $world->processed[] = $id;
        if ($world->process) {
            $adapter()->processTransaction($world->api, $id, json_decode((string) $db->fetchOne('SELECT ipn FROM `transaction` WHERE id = ?', [$id]), true), 3);
        }
    });
    $world->process = false;
    $service->setDi($di);
    $staff = \Mockery::mock();
    $staff->allows('hasPermission')->andReturn(true);
    $di['mod_service'] = $di->protect(static fn (string $module, string $name = '') => ['PayGateway' => $gateways, 'transaction' => $service][$name] ?? $staff);
    $world->di = $di;

    $source = (string) file_get_contents(PATH_ROOT . '/ipn.php');
    $receive = eval('namespace Tests\\NoticeCheck; use ClientFence; use Exception; use Throwable; use Payment_Adapter_GoCardless; use ClientFence\\Http\\ApiResponseFactory; use ClientFence\\Http\\ResponseFactory; use Symfony\\Component\\HttpFoundation\\JsonResponse; use Symfony\\Component\\HttpFoundation\\Response; return static function ($request, $di) { $apiResponseFactory = new ApiResponseFactory(); ' . substr($source, (int) strpos($source, '$invoiceID =')) . '};');
    $world->deliver = static function (Request $request) use ($receive, $di): Response {
        ApiLog::$webhookError = null;
        try {
            $receive($request, $di);
        } catch (NoticeResponse $e) {
            return $e->response;
        }

        return new Response('not answered', 500);
    };

    return $world;
}

/** A JSON webhook to gateway #3 with $headers. */
function json(string $body, array $headers = []): Request
{
    return Request::create('/ipn.php?gateway_id=3', 'POST', server: ['CONTENT_TYPE' => 'application/json'] + $headers, content: $body);
}

/** PayPal's form post to gateway #3 about invoice #5. */
function paypal(array $fields): Request
{
    $sig = \ClientFence\Tools::signCallbackParams(3, 5);

    return Request::create('/ipn.php?gateway_id=3&invoice_id=5&sig=' . rawurlencode($sig), 'POST', $fields, content: http_build_query($fields));
}

function stripeSignature(string $body, string $secret, ?int $time = null): array
{
    $time ??= time();

    return ['HTTP_STRIPE_SIGNATURE' => "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$body}", $secret)];
}

function rows(object $world): int
{
    return (int) $world->db->fetchOne('SELECT COUNT(*) FROM `transaction`');
}

const STRIPE = ['api_key' => 'sk', 'pub_key' => 'pk', 'webhook_secret' => 'whsec_1'];
const EVENT = '{"id":"evt_1","object":"event","type":"payment_intent.payment_failed","data":{"object":{"id":"pi_1","object":"payment_intent"}}}';

test('a Stripe notice that is not signed with the webhook secret gets 400 and is never recorded', function (array $config, array $headers): void {
    $world = world('Payment_Adapter_Stripe', $config);
    $response = ($world->deliver)(json(EVENT, $headers));

    expect($response->getStatusCode())->toBe(400)
        ->and((string) $response->getContent())->toContain('The payment notice is not genuine')
        ->and(rows($world))->toBe(0)
        ->and(ApiLog::$webhookError)->toBe('The payment notice is not genuine');
})->with([
    'no signature' => [STRIPE, []],
    'another secret' => [STRIPE, stripeSignature(EVENT, 'whsec_other')],
    'an old signature' => [STRIPE, stripeSignature(EVENT, 'whsec_1', time() - 3600)],
    'no secret here' => [['webhook_secret' => ''] + STRIPE, stripeSignature(EVENT, '')],
]);

test('a signed Stripe notice and the return of the client are recorded and processed', function (): void {
    $world = world('Payment_Adapter_Stripe', STRIPE);
    expect(($world->deliver)(json(EVENT, stripeSignature(EVENT, 'whsec_1')))->getStatusCode())->toBe(200)
        ->and(rows($world))->toBe(1);

    $return = ($world->deliver)(Request::create('/ipn.php?gateway_id=3&invoice_id=5&invoice_hash=abc&redirect=1&payment_intent=pi_1&redirect_status=succeeded'));
    expect($return->headers->get('Location'))->toBe('https://shop.example/invoice/abc')
        ->and($world->processed)->toBe([1, 2]);
});

test('a GoCardless notice is recorded only when signed, and answered 498 when not', function (): void {
    $world = world('Payment_Adapter_GoCardless', ['access_token' => 'T', 'webhook_secret' => 'GC']);
    expect(($world->deliver)(json('{"events":[]}', ['HTTP_WEBHOOK_SIGNATURE' => 'forged']))->getStatusCode())->toBe(498)
        ->and(rows($world))->toBe(0)
        ->and(($world->deliver)(json('{"events":[]}', ['HTTP_WEBHOOK_SIGNATURE' => hash_hmac('sha256', '{"events":[]}', 'GC')]))->getStatusCode())->toBe(200)
        ->and(rows($world))->toBe(1);
});

test('the client PayU sends back with a wrong hash is not recorded and still lands on the invoice', function (): void {
    $world = world('Payment_Adapter_PayU', ['merchant_key' => 'K', 'merchant_salt' => 'S']);
    $fields = ['status' => 'failure', 'txnid' => 'cf5-0a1b2c3d', 'amount' => '10.00', 'hash' => 'forged'];
    $request = static fn (array $fields): Request => Request::create('/ipn.php?gateway_id=3&invoice_id=5&invoice_hash=abc&redirect=1', 'POST', $fields, content: http_build_query($fields));

    expect(($world->deliver)($request($fields))->headers->get('Location'))->toBe('https://shop.example/invoice/abc')
        ->and(rows($world))->toBe(0);
    // A real payment that failed stays recorded.
    $fields['hash'] = hash('sha512', 'S|failure||||||||||||||10.00|cf5-0a1b2c3d|K');
    expect(($world->deliver)($request($fields))->headers->get('Location'))->toBe('https://shop.example/invoice/abc')
        ->and(rows($world))->toBe(1);
});

test('PayPal decides about its notice before it is recorded, and is asked once', function (string $class, array $config, array $fields, string $answer, int $status, int $rows, ?string $error): void {
    withAppEnv('prod', function () use ($class, $config, $fields, $answer, $status, $rows, $error): void {
        $world = world($class, $config, [$answer]);
        $world->process = true;
        $world->api = \Mockery::mock()->shouldIgnoreMissing();
        $world->api->allows('invoice_transaction_get')->andReturn(['invoice_id' => 5, 'type' => '', 'txn_id' => '', 'txn_status' => '', 'amount' => 0, 'currency' => '']);
        $world->api->allows('invoice_get')->andReturn(['id' => 5, 'currency' => 'USD', 'client' => ['id' => 7]]);
        foreach (['txn_id', 'txn_status', 'type', 'amount', 'status', 'error', 'note', 'updated_at'] as $column) {
            $world->db->executeStatement("ALTER TABLE `transaction` ADD COLUMN {$column} TEXT");
        }
        $response = ($world->deliver)(paypal($fields));

        expect($response->getStatusCode())->toBe($status)
            ->and(rows($world))->toBe($rows)
            ->and($world->asked)->toBe(1)
            ->and(json_decode((string) $response->getContent(), true)['error']['message'] ?? null)->toBe($error);
    });
})->with([
    'genuine' => ['Payment_Adapter_PayPalEmail', ['email' => 'shop@example.com'], PAYPAL_NOTICE, 'VERIFIED', 200, 1, null],
    'fake' => ['Payment_Adapter_PayPalEmail', ['email' => 'shop@example.com'], PAYPAL_NOTICE, 'INVALID', 400, 0, 'The payment notice is not genuine'],
    'to another account' => ['Payment_Adapter_PayPalEmail', ['email' => 'shop@example.com'], ['receiver_email' => 'other@example.com'] + PAYPAL_NOTICE, 'VERIFIED', 400, 0, 'The payment notice is not genuine'],
    'names no account' => ['Payment_Adapter_PayPalEmail', ['email' => 'shop@example.com'], ['receiver_email' => ''] + PAYPAL_NOTICE, 'VERIFIED', 200, 1, 'IPN is invalid'],
    'no answer' => ['Payment_Adapter_PayPalEmail', ['email' => 'shop@example.com'], PAYPAL_NOTICE, '', 503, 1, 'Idle timeout'],
    'an error page' => ['Payment_Adapter_PayPalEmail', ['email' => 'shop@example.com'], PAYPAL_NOTICE, '<html>', 503, 1, 'PayPal did not answer _notify-validate'],
    'Auto-Pay, genuine' => ['Payment_Adapter_PayPalAutoPay', ['api_username' => 'U', 'api_password' => 'P', 'api_signature' => 'S'], ['payment_status' => 'Refunded'] + PAYPAL_NOTICE, 'VERIFIED', 200, 1, null],
    'Auto-Pay, fake' => ['Payment_Adapter_PayPalAutoPay', ['api_username' => 'U', 'api_password' => 'P', 'api_signature' => 'S'], PAYPAL_NOTICE, 'INVALID', 400, 0, 'The payment notice is not genuine'],
    'Auto-Pay, an error page' => ['Payment_Adapter_PayPalAutoPay', ['api_username' => 'U', 'api_password' => 'P', 'api_signature' => 'S'], PAYPAL_NOTICE, '<html>', 503, 1, 'PayPal did not answer _notify-validate'],
    'Auto-Pay, no answer' => ['Payment_Adapter_PayPalAutoPay', ['api_username' => 'U', 'api_password' => 'P', 'api_signature' => 'S'], PAYPAL_NOTICE, '', 503, 1, 'Idle timeout'],
]);

test('a notice processed later asks PayPal again', function (): void {
    expect(NoticeCheck::ask('a=1', static fn (): bool => false))->toBeFalse()
        ->and(NoticeCheck::confirmed('a=1', static fn () => throw new \LogicException('asked again')))->toBeFalse()
        ->and(NoticeCheck::confirmed('a=1', static fn (): bool => true))->toBeTrue()
        ->and(NoticeCheck::ask('a=1', static fn (): bool => true))->toBeTrue()
        ->and(NoticeCheck::confirmed('a=2', static fn (): ?bool => null))->toBeFalse();
});

test('an adapter without the check, or one that fails at it, leaves the notice to processing', function (): void {
    $world = world('Payment_Adapter_Stripe', STRIPE);
    $broken = new class {
        public function noticeGenuine(array $ipn): bool
        {
            throw new \RuntimeException('no key');
        }
    };
    expect(NoticeCheck::refused($world->di, 3, new \stdClass(), []))->toBeFalse()
        ->and(NoticeCheck::refused($world->di, 3, $broken, []))->toBeFalse()
        ->and($world->db->fetchOne('SELECT COUNT(*) FROM mod_clientfence_state'))->toBe(0);
});

test('staff are told of refused notices, once an hour, until one is accepted', function (): void {
    $world = world('Payment_Adapter_Stripe', STRIPE);
    $bell = static fn (): array => $world->db->fetchAllAssociative('SELECT kind, params, url, read_at IS NULL AS unread FROM ' . Notifications::TABLE);
    $refuse = static fn (): Response => ($world->deliver)(json(EVENT));
    $accept = static fn (): Response => ($world->deliver)(json(EVENT, stripeSignature(EVENT, 'whsec_1')));
    $row = ['kind' => 'notice_refused', 'params' => '{"gateway":"Card"}', 'url' => 'invoice/gateway/3'];

    $accept();
    expect($bell())->toBe([])->and(NoticeCheck::refusing($world->di))->toBe([]);
    $refuse();
    $refuse();
    expect($bell())->toBe([$row + ['unread' => 1]])->and(NoticeCheck::refusing($world->di))->toBe([3 => 'Card'])
        ->and(Notifications::text('notice_refused', ['gateway' => 'Card']))->toBe('Card refuses payment notices as not genuine: check its settings');
    $accept();
    expect($bell())->toBe([$row + ['unread' => 0]])->and(NoticeCheck::refusing($world->di))->toBe([]);

    // Health stops warning a week after the last refused notice, and about a deleted gateway.
    $refuse();
    $world->db->update('mod_clientfence_state', ['updated_at' => date('Y-m-d H:i:s', strtotime('-8 days'))], ['name' => 'payment_notices_3']);
    expect(NoticeCheck::refusing($world->di))->toBe([]);
    $refuse();
    $world->db->executeStatement('DELETE FROM pay_gateway');
    expect(NoticeCheck::refusing($world->di))->toBe([]);
});

test('a refused notice is refused also when it cannot be noted', function (): void {
    $world = world('Payment_Adapter_Stripe', STRIPE);
    $world->db->executeStatement('DROP TABLE mod_clientfence_state');
    expect(($world->deliver)(json(EVENT))->getStatusCode())->toBe(400)
        ->and(($world->deliver)(json(EVENT, stripeSignature(EVENT, 'whsec_1')))->getStatusCode())->toBe(200)
        ->and(rows($world))->toBe(1);
});

test('opening the callback address in a browser is refused without telling staff, a real GET notice is told', function (string $class, array $config, int $status, array $paypal): void {
    withAppEnv('prod', function () use ($class, $config, $status, $paypal): void {
        $world = world($class, $config, $paypal);
        $told = static fn (): int => (int) $world->db->fetchOne('SELECT (SELECT COUNT(*) FROM mod_clientfence_state) + (SELECT COUNT(*) FROM ' . Notifications::TABLE . ')');
        expect(($world->deliver)(Request::create('/ipn.php?gateway_id=3'))->getStatusCode())->toBe($status)
            ->and(rows($world))->toBe(0)
            ->and($told())->toBe(0)
            // With any other parameter it is a notice.
            ->and(($world->deliver)(Request::create('/ipn.php?gateway_id=3&key=forged&requestId=1'))->getStatusCode())->toBe($status)
            ->and($told())->toBe(2);
    });
})->with([
    'GoCardless' => ['Payment_Adapter_GoCardless', ['access_token' => 'T', 'webhook_secret' => 'GC'], 498, []],
    'PayPal Email' => ['Payment_Adapter_PayPalEmail', ['email' => 'shop@example.com'], 400, ['INVALID', 'INVALID']],
    'PayPal Auto-Pay' => ['Payment_Adapter_PayPalAutoPay', ['api_username' => 'U', 'api_password' => 'P', 'api_signature' => 'S'], 400, []],
]);

test('GoCardless without its secret yet answers the error and records nothing, another gateway records it', function (): void {
    $world = world('Payment_Adapter_GoCardless', ['access_token' => 'T']);
    $response = ($world->deliver)(json('{"events":[]}'));
    expect((string) $response->getContent())->toContain('not fully configured')
        ->and(rows($world))->toBe(0)
        ->and($world->db->fetchOne('SELECT COUNT(*) FROM ' . Notifications::TABLE))->toBe(0);

    $stripe = world('Payment_Adapter_Stripe', ['pub_key' => 'pk']);
    ($stripe->deliver)(json(EVENT));
    expect(rows($stripe))->toBe(1);
});

/** RedBean's part of ServiceTransaction::create() and the PayPal adapter on the SQLite tables of $db. */
class Beans
{
    public function __construct(private readonly \Doctrine\DBAL\Connection $db)
    {
    }

    public function getExistingModelById(string $type, int $id): object
    {
        return $this->findOne($type, 'id = ?', [$id]) ?? throw new \RuntimeException("$type #$id not found");
    }

    public function load(string $type, int $id): ?object
    {
        return $this->findOne($type, 'id = ?', [$id]);
    }

    public function findOne(string $type, string $where, array $params): ?object
    {
        $table = ['Transaction' => '"transaction"', 'Invoice' => 'invoice', 'PayGateway' => 'pay_gateway', 'Admin' => 'admin'][$type];
        $row = $this->db->fetchAssociative("SELECT * FROM {$table} WHERE {$where}", $this->named($params));

        return $row === false ? null : $this->dispense($type, $row);
    }

    public function dispense(string $type, array $row = []): object
    {
        $model = new ('Model_' . $type)();
        $model->loadBean(new \Tests\Helpers\DummyBean());
        foreach ($row as $name => $value) {
            $model->{$name} = $value;
        }

        return $model;
    }

    public function store(object $model): int
    {
        $row = [];
        foreach (['gateway_id', 'invoice_id', 'txn_id', 'ipn_hash', 'status', 'ipn', 'error', 'error_code', 'updated_at'] as $name) {
            $row[$name] = $model->{$name};
        }
        if ($model->id) {
            $this->db->update('"transaction"', $row, ['id' => $model->id]);

            return (int) $model->id;
        }
        $this->db->insert('"transaction"', $row);

        return (int) $this->db->lastInsertId();
    }

    public function getAll(string $sql, array $params): array
    {
        return $this->db->fetchAllAssociative(str_replace('FROM transaction', 'FROM "transaction"', $sql), $this->named($params));
    }

    private function named(array $params): array
    {
        return array_combine(array_map(static fn (int|string $key): int|string => is_string($key) ? ltrim($key, ':') : $key, array_keys($params)), $params);
    }
}

/** The system API's calls of the PayPal adapter on the SQLite tables of $db. */
class Api
{
    public array $paid = [];

    public function __construct(private readonly \Doctrine\DBAL\Connection $db)
    {
    }

    public function invoice_transaction_get(array $data): array
    {
        return (array) $this->db->fetchAssociative('SELECT * FROM "transaction" WHERE id = ?', [$data['id']]);
    }

    public function invoice_transaction_update(array $data): void
    {
        $this->db->update('"transaction"', array_diff_key($data, ['id' => 1]), ['id' => $data['id']]);
    }

    public function invoice_get(array $data): array
    {
        return ['id' => $data['id'], 'currency' => 'USD', 'client' => ['id' => 7]];
    }

    public function client_balance_add_funds(array $data): void
    {
        $this->db->insert('client_balance', ['client_id' => $data['id'], 'type' => $data['type'], 'rel_id' => $data['rel_id'], 'amount' => $data['amount']]);
    }

    public function invoice_pay_with_credits(array $data): void
    {
        $this->paid[] = $data['id'];
    }
}

test('a payment PayPal did not confirm at first is asked for again and credited once, on the row of the repeated notice', function (): void {
    withAppEnv('prod', function (): void {
        $world = world('Payment_Adapter_PayPalEmail', ['email' => 'shop@example.com'], ['', 'VERIFIED', 'VERIFIED']);
        $db = $world->db;
        $db->executeStatement('DROP TABLE `transaction`');
        $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, gateway_id INTEGER, txn_id TEXT, txn_status TEXT, type TEXT, amount TEXT, currency TEXT, status TEXT, error TEXT, error_code INTEGER, ipn TEXT, ipn_hash TEXT, updated_at TEXT)');
        $db->executeStatement('CREATE INDEX transaction_ipn_hash_idx ON `transaction` (ipn_hash)');
        $db->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, amount TEXT)');
        $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, currency TEXT, status TEXT, approved INTEGER)');
        $db->executeStatement("INSERT INTO invoice VALUES (5, 7, 'USD', 'unpaid', 1)");
        unset($world->di['db']);
        $world->di['db'] = new Beans($db);
        $world->di['request'] = Request::create('/');
        $world->di['events_manager'] = \Mockery::mock()->shouldIgnoreMissing();
        $invoices = \Mockery::mock();
        $invoices->allows('getBalanceDue')->andReturn(10.0);
        $invoices->allows('validatePaymentAmount');
        $invoices->allows('isInvoiceTypeDeposit')->andReturn(false);
        $gateways = $world->di['mod_service']('Invoice', 'PayGateway');
        $staff = $world->di['mod_service']('staff');
        $world->api = new Api($db);
        // The real service: create() with its duplicate check, createAndProcess() with its error; only the lock and the fees are left out.
        $service = \Mockery::mock(ServiceTransaction::class)->makePartial();
        $service->allows('processTransaction')->andReturnUsing(static function (int $id) use ($world, $db, $gateways): void {
            $gateways->getPaymentAdapter(null)->processTransaction($world->api, $id, json_decode((string) $db->fetchOne('SELECT ipn FROM `transaction` WHERE id = ?', [$id]), true), 3);
        });
        $service->setDi($world->di);
        unset($world->di['mod_service']);
        $world->di['mod_service'] = $world->di->protect(static fn (string $module, string $name = '') => match (true) {
            $name === 'PayGateway' => $gateways,
            $name === 'transaction' => $service,
            $module === 'Invoice' => $invoices,
            default => $staff,
        });

        $deliver = static function (int $port) use ($world): int {
            $notice = paypal(['payment_status' => 'Completed'] + PAYPAL_NOTICE);
            // As a web server sets them: they differ in every request, and are part of the row's hash.
            $notice->server->add(['REMOTE_PORT' => (string) $port, 'REQUEST_TIME_FLOAT' => 1766600000.5 + $port]);

            return ($world->deliver)($notice)->getStatusCode();
        };
        $list = static fn (): array => $db->fetchAllAssociative('SELECT id, status, txn_id, amount FROM `transaction` ORDER BY id');
        $credits = static fn (): int => (int) $db->fetchOne('SELECT COUNT(*) FROM client_balance');

        expect($deliver(40001))->toBe(503)
            ->and($list())->toBe([['id' => 1, 'status' => 'error', 'txn_id' => null, 'amount' => null]])
            ->and($credits())->toBe(0);
        expect($deliver(40002))->toBe(200)
            ->and($list())->toBe([
                ['id' => 1, 'status' => 'error', 'txn_id' => null, 'amount' => null],
                ['id' => 2, 'status' => 'processed', 'txn_id' => 'PP1', 'amount' => '10.00'],
            ])
            ->and($credits())->toBe(1)
            ->and($world->api->paid)->toBe([5]);

        // Staff who press Process on the first row do not credit the payment again.
        expect(fn () => $service->processTransaction(1))->toThrow(\Payment_Exception::class, 'Cannot process duplicate IPN')
            ->and($credits())->toBe(1)
            ->and($world->api->paid)->toBe([5]);
    });
});

test('a large notice is recorded only when the gateway proves that it sent it', function (): void {
    $large = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'other', 'pad' => str_repeat('x', ServiceTransaction::MAX_UNPROVEN_SIZE)]);
    $world = world('Payment_Adapter_Stripe', STRIPE);
    expect(($world->deliver)(json($large, stripeSignature($large, STRIPE['webhook_secret'])))->getStatusCode())->toBe(200)
        ->and((int) $world->db->fetchOne('SELECT COUNT(*) FROM `transaction`'))->toBe(1);

    // Without a payment method nothing can prove it.
    foreach (['/ipn.php', '/ipn.php?gateway_id=3'] as $address) {
        $request = Request::create($address, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $large);
        expect(($world->deliver)($request)->getStatusCode())->toBe(413)
            ->and((int) $world->db->fetchOne('SELECT COUNT(*) FROM `transaction`'))->toBe(1);
    }
    // Nor a form its gateway proved: the proof does not cover every field.
    $form = world('Payment_Adapter_PayU', ['merchant_key' => 'K', 'merchant_salt' => 'S']);
    $signed = ['status' => 'failure', 'txnid' => 'cf5-0a1b2c3d', 'amount' => '10.00', 'hash' => hash('sha512', 'S|failure||||||||||||||10.00|cf5-0a1b2c3d|K')];
    expect(($form->deliver)(Request::create('/ipn.php?gateway_id=3&invoice_id=5', 'POST', $signed + ['pad' => $large]))->getStatusCode())->toBe(413)
        ->and(NoticeCheck::$genuine)->toBeTrue()
        ->and(rows($form))->toBe(0);
    expect(($world->deliver)(Request::create('/ipn.php', 'POST', ['pad' => $large]))->getStatusCode())->toBe(413)
        ->and(($world->deliver)(Request::create('/ipn.php', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"id":1}'))->getStatusCode())->toBe(200);
});
