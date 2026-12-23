<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);
use ClientFence\Config;
use Doctrine\DBAL\DriverManager;

use ClientFence\Mod\Cron\Service;

use function Tests\Helpers\container;

class CronServiceApiDouble
{
    public ?string $method = null;
    public mixed $params = null;
    public array $methods = [];
    public ?string $throwOn = null;

    public function __call(string $method, array $arguments): void
    {
        $this->method = $method;
        $this->params = $arguments[0] ?? null;
        $this->methods[] = $method;
        if ($method === $this->throwOn) {
            throw new RuntimeException("Failed to run {$method}");
        }
    }
}

test('getDi returns dependency injection container', function (): void {
    $di = container();
    $service = new Service();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toEqual($di);
});

test('getCronInfo returns cron information array', function (): void {
    $systemServiceMock = Mockery::mock(ClientFence\Mod\System\Service::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->atLeast()->once();

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name): Mockery\MockInterface => $systemServiceMock);
    $service = new Service();
    $service->setDi($di);

    $result = $service->getCronInfo();
    expect($result)->toBeArray();
});

test('getLastExecutionTime returns string timestamp', function (): void {
    $systemServiceMock = Mockery::mock(ClientFence\Mod\System\Service::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn('2012-12-12 12:12:12');

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name): Mockery\MockInterface => $systemServiceMock);
    $service = new Service();
    $service->setDi($di);

    $result = $service->getLastExecutionTime();
    expect($result)->toBeString();
});

test('isLate returns boolean indicating if cron execution is late', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getLastExecutionTime')
        ->atLeast()->once()
        ->andReturn(date('Y-m-d H:i:s'));

    $result = $serviceMock->isLate();
    expect($result)->toBeBool();
    expect($result)->toBeFalse();
});

test('exec passes empty array when cron task has no params, and prints only when verbose', function (bool $verbose, string $output): void {
    $service = new Service();
    $service->verbose = $verbose;
    $api = new CronServiceApiDouble();

    $method = new ReflectionMethod(Service::class, '_exec');
    ob_start();
    $method->invoke($service, $api, 'invoice_batch_pay_with_credits');

    expect(ob_get_clean())->toBe($output);
    expect($api->method)->toBe('invoice_batch_pay_with_credits');
    expect($api->params)->toBe([]);
})->with([
    'quiet' => [false, ''],
    'verbose' => [true, "\e[32mSuccessfully ran invoice_batch_pay_with_credits([]).\e[0m\n"],
]);

test('runCrons isolates failures in core batch tasks', function (string $failedTask): void {
    $updateFinalization = Mockery::mock();
    $updateFinalization->shouldReceive('isRequired')->once()->andReturnFalse();

    $eventsManager = Mockery::mock('ClientFence\EventManager');
    $eventsManager->shouldReceive('fire')->twice();

    $systemService = Mockery::mock(ClientFence\Mod\System\Service::class);
    $systemService->shouldReceive('setParamValue')
        ->once()
        ->with('last_cron_exec', Mockery::type('string'), true);
    $systemService->shouldReceive('setParamValue')
        ->once()
        ->with('last_cron_failed', $failedTask, true);

    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('exec')->once()->andReturn(0);

    $api = new CronServiceApiDouble();
    $api->throwOn = $failedTask;
    $di = container();
    $di['api_system'] = $api;
    $di['db'] = $db;
    $di['events_manager'] = $eventsManager;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['update_finalization'] = $updateFinalization;

    $service = new Service();
    $service->setDi($di);

    ob_start();
    $result = $service->runCrons();
    ob_end_clean();

    $positions = array_flip($api->methods);
    expect($result)->toBe($failedTask === '')
        ->and($positions['invoice_batch_generate'])
        ->toBeLessThan($positions['invoice_batch_send_reminders'])
        ->and($positions['invoice_batch_send_reminders'])
        ->toBeLessThan($positions['invoice_batch_invoke_due_event'])
        ->and($api->methods)->toContain('email_batch_sendmail');
})->with([
    'invoice generation' => 'invoice_batch_generate',
    'invoice reminders' => 'invoice_batch_send_reminders',
    'invoice due events' => 'invoice_batch_invoke_due_event',
    'order suspension' => 'order_batch_suspend_expired',
    'order cancellation' => 'order_batch_cancel_suspended',
    'order cancellation (unpaid)' => 'order_batch_cancel_unpaid',
    'support ticket auto-close' => 'support_batch_ticket_auto_close',
    'password reminder expiry' => 'client_batch_expire_password_reminders',
    'cart expiry' => 'cart_batch_expire',
    'email queue' => 'email_batch_sendmail',
    'nothing fails' => '',
]);

test('a failed credit step still ends the run, is saved for System Health and keeps its own error', function (bool $saveFails): void {
    $updateFinalization = Mockery::mock();
    $updateFinalization->shouldReceive('isRequired')->once()->andReturnFalse();
    $eventsManager = Mockery::mock('ClientFence\EventManager');
    $eventsManager->shouldReceive('fire')->once()->andThrow(new RuntimeException('module down'));
    $systemService = Mockery::mock(ClientFence\Mod\System\Service::class);
    $save = $systemService->shouldReceive('setParamValue')->once()->with('last_cron_failed', 'onBeforeAdminCronRun,invoice_batch_pay_with_credits', true);
    if ($saveFails) {
        $save->andThrow(new LogicException('database gone'));
    }
    // A health run saved just now, so Health::runIfDue() only reads it.
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchOne')->times($saveFails ? 0 : 1)->andReturn(json_encode(['ran_at' => date('Y-m-d H:i:s'), 'version' => ClientFence\Version::CLIENTFENCE, 'checks' => []]));
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $api = new CronServiceApiDouble();
    $api->throwOn = 'invoice_batch_pay_with_credits';
    $di = container();
    $di['api_system'] = $api;
    $di['em'] = $em;
    $di['events_manager'] = $eventsManager;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['update_finalization'] = $updateFinalization;
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->runCrons())->toThrow(RuntimeException::class, 'Failed to run invoice_batch_pay_with_credits')
        ->and($api->methods)->toBe(['hook_batch_connect', 'invoice_batch_pay_with_credits']);
})->with(['saved' => false, 'saving fails too' => true]);

test('runCrons restores the previous cron context when update finalization interrupts execution', function (): void {
    $updateFinalization = Mockery::mock()->shouldIgnoreMissing();
    $updateFinalization->shouldReceive('isRequired')->once()->andReturn(true);

    $di = container();
    $di['update_finalization'] = $updateFinalization;

    $service = new Service();
    $service->setDi($di);

    try {
        $service->runCrons();
    } catch (ClientFence\InformationException) {
        // Expected: update finalization is pending, cron tasks are skipped.
    }

    expect(isset($di['is_cron']))->toBeFalse();
});

// ClientFence: a run that finds another one going does nothing and says so (cron.php, cron:run).
test('runCrons marks a run skipped while another one holds the cron lock', function (): void {
    $db = Mockery::mock(Doctrine\DBAL\Connection::class);
    $db->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MariaDBPlatform());
    $db->shouldReceive('getDatabase')->andReturn('clientfence');
    $db->shouldReceive('fetchOne')->once()->with('SELECT GET_LOCK(?, ?)', [\ClientFence\Tools::lockName($db, 'fb:cron'), 0])->andReturn(0);
    $di = container();
    $di['dbal'] = $db;

    $service = new Service();
    $service->setDi($di);

    expect($service->runCrons())->toBeTrue()
        ->and($service->skipped)->toBeTrue();
});

test('session cleanup removes expired sessions even without a creation timestamp', function (): void {
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

    try {
        $connection->executeStatement('CREATE TABLE session (id TEXT PRIMARY KEY, modified_at INTEGER, created_at INTEGER)');
        $now = time();
        $maxAge = $now - Config::getProperty('security.session_lifespan', 7200);
        $sessions = [
            ['id' => 'expired-single-request', 'modified_at' => $maxAge - 60, 'created_at' => null],
            ['id' => 'active-single-request', 'modified_at' => $now, 'created_at' => null],
            ['id' => 'expired-idle', 'modified_at' => $maxAge - 60, 'created_at' => $now],
            ['id' => 'expired-age', 'modified_at' => $now, 'created_at' => $maxAge - 60],
            ['id' => 'active', 'modified_at' => $now, 'created_at' => $now],
            ['id' => 'legacy-expired', 'modified_at' => null, 'created_at' => $maxAge - 60],
        ];
        foreach ($sessions as $session) {
            $connection->insert('session', $session);
        }

        $db = Mockery::mock(ClientFence\Database::class);
        $db->shouldReceive('exec')->once()->andReturnUsing(
            function (string $sql, array $params) use ($connection): int {
                $bindings = [];
                foreach ($params as $name => $value) {
                    $bindings[ltrim($name, ':')] = $value;
                }

                return $connection->executeStatement($sql, $bindings);
            },
        );
        $di = container();
        $di['db'] = $db;
        $service = new Service();
        $service->setDi($di);

        $removed = (new ReflectionMethod(Service::class, 'clearOldSessions'))->invoke($service);

        expect($removed)->toBe(4)
            ->and($connection->fetchFirstColumn('SELECT id FROM session ORDER BY id'))
            ->toBe(['active', 'active-single-request']);
    } finally {
        $connection->close();
    }
});

test('a throwing module at the cron start, the listener connect or the cron end does not stop the run but fails it', function (): void {
    $updateFinalization = Mockery::mock();
    $updateFinalization->shouldReceive('isRequired')->once()->andReturnFalse();
    // A module that throws, for example while a server it calls is down.
    $eventsManager = Mockery::mock('ClientFence\EventManager');
    $fired = [];
    $eventsManager->shouldReceive('fire')->twice()->andReturnUsing(function (array $data) use (&$fired): never {
        $fired[] = $data;

        throw new RuntimeException('module down');
    });
    $systemService = Mockery::mock(ClientFence\Mod\System\Service::class);
    $systemService->shouldReceive('setParamValue')->once()->with('last_cron_exec', Mockery::type('string'), true);
    $systemService->shouldReceive('setParamValue')->once()->with('last_cron_failed', 'hook_batch_connect,onBeforeAdminCronRun,onAfterAdminCronRun', true);
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('exec')->once()->andReturn(0);
    $api = new CronServiceApiDouble();
    $api->throwOn = 'hook_batch_connect';
    $di = container();
    $di['api_system'] = $api;
    $di['db'] = $db;
    $di['events_manager'] = $eventsManager;
    $di['logger'] = $logger = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['update_finalization'] = $updateFinalization;
    $service = new Service();
    $service->setDi($di);

    ob_start();
    $result = $service->runCrons();
    ob_end_clean();

    $warnings = array_column(array_filter($logger->calls, fn (array $call): bool => $call['method'] === 'warning'), 'params');
    // The run goes on to every task, and its result still reports the failed steps.
    expect($result)->toBeFalse()
        ->and($fired)->toBe([['event' => 'onBeforeAdminCronRun', 'isolated' => true], ['event' => 'onAfterAdminCronRun', 'isolated' => true]])
        ->and($api->methods)->toContain('invoice_batch_pay_with_credits', 'invoice_batch_generate', 'email_batch_sendmail')
        ->and(array_map(fn (array $params): string => $params[0], $warnings))->toBe([
            'Cron step hook_batch_connect failed: RuntimeException: Failed to run hook_batch_connect',
            'Cron step onBeforeAdminCronRun failed: RuntimeException: module down',
            'Cron step onAfterAdminCronRun failed: RuntimeException: module down',
            'Finished executing cron jobs, but the following tasks failed: hook_batch_connect, onBeforeAdminCronRun, onAfterAdminCronRun.',
        ]);
});
