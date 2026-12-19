<?php

declare(strict_types=1);

namespace Tests\CallbackBody;

use ClientFence\Mod\Invoice\ServiceTransaction;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class CallbackBodyResponse extends \Error
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct();
    }
}

function emitResponse(Response $response): never
{
    throw new CallbackBodyResponse($response);
}

test('callback input is bounded before queuing and oversized bodies return 413', function (int $length): void {
    $source = file_get_contents(PATH_ROOT . '/ipn.php');
    $start = strpos($source, '$rawBody =');
    $end = strpos($source, '$ipn =', $start);
    $read = eval('namespace Tests\\CallbackBody; use ClientFence; use Symfony\\Component\\HttpFoundation\\JsonResponse; return static function ($request) {' . substr($source, $start, $end - $start) . 'return $rawBody;};');
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, str_repeat('x', $length));
    rewind($stream);
    $request = new Request(content: $stream);
    try {
        if ($length > ServiceTransaction::MAX_CALLBACK_BODY_SIZE) {
            try {
                $read($request);
                test()->fail('Oversized callback was accepted');
            } catch (CallbackBodyResponse $exception) {
                expect($exception->response->getStatusCode())->toBe(413)
                    ->and(ftell($stream))->toBe(ServiceTransaction::MAX_CALLBACK_BODY_SIZE + 1);
            }
        } else {
            expect(strlen($read($request)))->toBe($length);
        }
    } finally {
        fclose($stream);
    }
})->with([8, 1048576, 1048580]);

test('an adapter can reply to every delivery of a notice without an invoice', function (): void {
    $source = file_get_contents(PATH_ROOT . '/ipn.php');
    $receive = eval('namespace Tests\\CallbackBody; use ClientFence; use Exception; use Throwable; use ClientFence\\Http\\ApiResponseFactory; use ClientFence\\Http\\ResponseFactory; use Symfony\\Component\\HttpFoundation\\JsonResponse; use Symfony\\Component\\HttpFoundation\\Response; return static function ($request, $di) { $apiResponseFactory = new ApiResponseFactory(); ' . substr($source, strpos($source, '$invoiceID =')) . '};');

    $adapter = new class {
        public function noticeReply(array $ipn): string
        {
            return 'ACK ' . $ipn['post']['txn_id'];
        }
    };
    $gateway = new \Model_PayGateway();
    $gatewayService = \Mockery::mock(\ClientFence\Mod\Invoice\ServicePayGateway::class);
    $gatewayService->shouldReceive('getPaymentAdapter')->with($gateway)->twice()->andReturn($adapter);

    $transaction = new \Model_Transaction();
    $transaction->loadBean(new \Tests\Helpers\DummyBean());
    $transaction->status = \Model_Transaction::STATUS_RECEIVED;
    $di = \Tests\Helpers\container();
    $di['db']->shouldReceive('getExistingModelById')->with('PayGateway', 3)->andReturn($gateway);
    $di['db']->shouldReceive('getExistingModelById')->with('Transaction', 1)->andReturn($transaction);
    $di['dbal']->shouldReceive('fetchOne')->andReturn('NoticeGateway');

    $service = \Mockery::mock(ServiceTransaction::class)->makePartial();
    $service->shouldReceive('create')->twice()->with(\Mockery::on(static fn (array $ipn): bool => $ipn['invoice_id'] === null && $ipn['gateway_id'] === 3 && ($ipn['skip_validation'] ?? false) === true))->andReturn(1);
    $service->shouldReceive('processTransaction')->with(1)->once()->andReturnUsing(function () use ($transaction): void {
        $transaction->status = \Model_Transaction::STATUS_PROCESSED;
    });
    $service->setDi($di);
    $di['mod_service'] = $di->protect(static fn ($module, $name) => $name === 'PayGateway' ? $gatewayService : $service);

    for ($delivery = 0; $delivery < 2; ++$delivery) {
        $request = Request::create('/ipn.php?gateway_id=3', 'POST', ['txn_id' => 'payment'], server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: 'txn_id=payment');
        try {
            $receive($request, $di);
            test()->fail('Callback response was not emitted');
        } catch (CallbackBodyResponse $exception) {
            expect($exception->response->getStatusCode())->toBe(200)
                ->and($exception->response->headers->get('Content-Type'))->toBe('text/html; charset=UTF-8')
                ->and($exception->response->getContent())->toBe('ACK payment');
        }
    }
});
