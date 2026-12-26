<?php

declare(strict_types=1);

use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Order\Entity\Order;
use ClientFence\Mod\Order\Service;
use ClientFence\Security\AuthenticationRequiredException;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;

/**
 * CF-456: a client paying the invoice of a suspended service (no staff signed in) gets the reactivation email,
 * built after the renewal so it shows the new due date, and with the client's view of the order.
 */
function orderEmailsWithoutStaff(?int $paidRenewalLine, array &$sent, string &$expires, string $status = 'active'): array
{
    $order = createEntity(Order::class, ['id' => 5, 'client_id' => 9]);
    $emailService = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $emailService->shouldReceive('sendTemplate')->andReturnUsing(function (array $email) use (&$sent): bool {
        $sent[] = $email;

        return true;
    });
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $isOrderClient = Mockery::on(fn ($identity): bool => $identity instanceof Client && $identity->getId() === 9);
    $service->shouldReceive('getOrderServiceData')->with($order, $isOrderClient)->andReturn([]);
    // The real audience filter: a staff note stays only in a staff or no-identity view.
    $audience = new ReflectionMethod(Service::class, 'withAudience');
    $service->shouldReceive('toApiArray')->with($order, true, $isOrderClient)->andReturnUsing(function (Order $o, bool $deep, Client $identity) use ($audience, $service, &$expires, $status): array {
        return $audience->invoke($service, ['id' => 5, 'client' => ['id' => 9], 'service_type' => 'hosting', 'status' => $status, 'expires_at' => $expires, 'notes' => 'staff note'], $identity);
    });

    $di = container();
    // A web request without staff: the service throws, it does not return null.
    $di['loggedin_admin'] = static fn () => throw new AuthenticationRequiredException('admin');
    $di['em']->getRepository(Order::class)->shouldReceive('find')->with(5)->andReturn($order);
    $di['dbal']->shouldReceive('fetchOne')->andReturn($paidRenewalLine);
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'email' ? $emailService : $service);
    $event = Mockery::mock(ClientFence\Event::class);
    $event->shouldReceive('getParameters')->andReturn(['id' => 5]);
    $event->shouldReceive('getDi')->andReturn($di);
    $service->shouldReceive('renewFromOrder');
    $di['logger'] = new ClientFence\Log();
    $di['events_manager'] = Mockery::mock(ClientFence\EventManager::class);
    $di['events_manager']->shouldReceive('fire')->andReturnUsing(fn (array $fired) => $fired['event'] === 'onAfterAdminOrderRenew' ? Service::onAfterAdminOrderRenew($event) : null);
    $service->setDi($di);

    return [$service, $event, $order];
}

test('the reactivation email goes out without staff, after the paid renewal with the new due date', function (): void {
    $sent = [];
    $expires = '2026-11-01 00:00:00';

    // Staff-free unsuspension with no paid renewal waiting: sent at once.
    [$service, $event] = orderEmailsWithoutStaff(null, $sent, $expires);
    $service->onAfterAdminOrderUnsuspend($event);
    expect(array_column($sent, 'code'))->toBe(['mod_servicehosting_unsuspended']);

    // Payment of the renewal invoice: unsuspend, then renew (Invoice\ServiceInvoiceItem).
    $sent = [];
    [$service, $event, $order] = orderEmailsWithoutStaff(30, $sent, $expires);
    $service->onAfterAdminOrderUnsuspend($event);
    expect($sent)->toBe([]);
    $expires = '2027-11-01 00:00:00';
    $service->renewOrder($order);
    expect(array_column($sent, 'code'))->toBe(['mod_servicehosting_unsuspended'])
        ->and($sent[0]['order']['expires_at'])->toBe('2027-11-01 00:00:00')
        ->and($sent[0]['to_client'])->toBe(9)
        ->and($sent[0]['order'])->not->toHaveKey('notes');

    // The next renewal of that order is a plain renewal again.
    $sent = [];
    $service->renewOrder($order);
    expect(array_column($sent, 'code'))->toBe(['mod_servicehosting_renewed']);
});

test('a service that another module suspends again as it is renewed gets the renewal email, not "available again" (CF-899)', function (): void {
    $sent = [];
    $expires = '2027-11-01 00:00:00';
    [$service, $event, $order] = orderEmailsWithoutStaff(30, $sent, $expires, 'suspended');
    $service->onAfterAdminOrderUnsuspend($event);
    $service->renewOrder($order);

    expect(array_column($sent, 'code'))->toBe(['mod_servicehosting_renewed']);
});
