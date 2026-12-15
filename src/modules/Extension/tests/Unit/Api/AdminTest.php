<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use function Tests\Helpers\container;

test('getDi returns the dependency injection container', function (): void {
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());
    $di = container();
    $api->setDi($di);
    $getDi = $api->getDi();
    expect($getDi)->toBe($di);
});

test('activate offers the module landing page only with access and any declared view permission', function (bool $moduleAccess, ?bool $viewAccess, bool $redirect): void {
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());
    $staff = new Model_Admin();
    $api->setIdentity($staff);
    $staffService = $api->getDi()['mod_service']('Staff');
    $staffService->shouldReceive('hasPermission')->once()->with($staff, 'massmailer')->andReturn($moduleAccess);
    $staffService->shouldReceive('hasPermission')->with($staff, 'massmailer', 'view')
        ->times($moduleAccess && $viewAccess !== null ? 1 : 0)->andReturn($viewAccess ?? false);

    $data = ['type' => 'mod', 'id' => 'massmailer'];
    $result = $data + ['redirect' => true, 'has_settings' => false];
    $service = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $service->shouldReceive('activateExistingExtension')->once()->with($data)->andReturn($result);
    $service->shouldReceive('getSpecificModulePermissions')->with('massmailer')
        ->times($moduleAccess ? 1 : 0)->andReturn($viewAccess === null ? [] : ['view' => []]);
    $api->setService($service);

    expect($api->activate($data))->toBe(array_replace($result, ['redirect' => $redirect]));
})->with([
    'no module access' => [false, null, false],
    'module access without view' => [true, false, false],
    'module access with view' => [true, true, true],
    'module without a view permission' => [true, null, true],
]);

test('activate offers module settings only if staff can manage the activated module', function (bool $canManage): void {
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());
    $data = ['type' => 'mod', 'id' => 'example'];
    $result = $data + ['redirect' => false, 'has_settings' => true];
    $service = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $service->shouldReceive('activateExistingExtension')->once()->with($data)->ordered()->andReturn($result);
    $permission = $service->shouldReceive('hasManagePermission')->once()->with('example')->ordered();
    if (!$canManage) {
        $permission->andThrow(new ClientFence\InformationException('You do not have permission to perform this action', [], 403));
    }
    $api->setService($service);

    expect($api->activate($data))->toBe(array_replace($result, ['has_settings' => $canManage]));
})->with(['can manage settings' => [true], 'cannot manage settings' => [false]]);

test('configGet gets extension config', function (): void {
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());
    $serviceMock = Mockery::mock(ClientFence\Mod\Extension\Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getConfig')
        ->atLeast()
        ->once()
        ->with('mod_example')
        ->andReturn(['key' => 'value']);
    $serviceMock->shouldReceive('hasManagePermission')
        ->with('mod_example')
        ->atLeast()
        ->once()
        ->andReturn(true);

    $api->setService($serviceMock);

    $result = $api->config_get(['ext' => 'mod_example']);
    expect($result)->toBeArray();
    expect($result)->toBe(['key' => 'value']);
});

test('email config exposes transport secrets only to Super Administrators', function (bool $superAdministrator): void {
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());
    $api->getDi()['mod_service']('Staff')->shouldReceive('isSuperAdministrator')->andReturn($superAdministrator);
    $config = [
        'ext' => 'mod_email',
        'from_email' => 'billing@example.com',
        'smtp_password' => 'smtp-secret',
        'sendgrid_key' => 'sendgrid-secret',
        'custom_dsn' => 'smtp://user:secret@mail.example.com',
    ];
    $service = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $service->shouldReceive('hasManagePermission')->with('mod_email')->andReturnNull();
    $service->shouldReceive('getConfig')->with('mod_email')->andReturn($config);
    $api->setService($service);

    expect($api->config_get(['ext' => 'mod_email']))->toBe($superAdministrator ? $config : [
        'ext' => 'mod_email',
        'from_email' => 'billing@example.com',
    ]);
})->with(['limited staff' => [false], 'Super Administrator' => [true]]);

test('configSave saves extension config', function (): void {
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());
    $serviceMock = Mockery::mock(ClientFence\Mod\Extension\Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('hasManagePermission')
        ->with('mod_example')
        ->atLeast()
        ->once()
        ->andReturn(true);
    $serviceMock->shouldReceive('setConfig')
        ->atLeast()
        ->once()
        ->andReturn(true);

    $api->setService($serviceMock);

    $result = $api->config_save(['ext' => 'mod_example']);
    expect($result)->toBeTrue();
});

test('config get and save refuse an extension that is not named by a string', function (string $call): void {
    // CF-188 L-2: an array answered with the PHP type error, its class, file and line.
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());
    $serviceMock = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $serviceMock->shouldNotReceive('hasManagePermission', 'getConfig', 'setConfig');
    $api->setService($serviceMock);

    expect(fn () => $api->{$call}(['ext' => ['a']]))->toThrow(ClientFence\InformationException::class, 'Parameter "ext" was not passed');
})->with(['config_get', 'config_save']);

test('getList returns extensions list', function (): void {
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());
    $serviceMock = Mockery::mock(ClientFence\Mod\Extension\Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getExtensionsList')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $api->setService($serviceMock);

    $result = $api->get_list([]);
    expect($result)->toBeArray();
});

test('getNavigation returns admin navigation', function (): void {
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());
    $serviceMock = Mockery::mock(ClientFence\Mod\Extension\Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getAdminNavigation')
        ->atLeast()
        ->once()
        ->andReturn([]);

    $api->setService($serviceMock);

    $result = $api->get_navigation([]);
    expect($result)->toBeArray();
});

test('locale completion takes a numeric locale id as text', function (): void {
    $api = apiEndpoint(new ClientFence\Mod\Extension\Api\Admin());

    // A number was a PHP TypeError (with a file path) for staff.
    expect($api->locale_completion(['locale_id' => 123]))->toBe(0);
});
