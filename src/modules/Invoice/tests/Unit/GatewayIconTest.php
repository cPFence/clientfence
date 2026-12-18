<?php

declare(strict_types=1);

/**
 * ClientFence (CF-464): payment gateway icons (ServicePayGateway::icon(), saveIcon(), removeIcon()).
 */

use ClientFence\InformationException;
use ClientFence\Mod\Clientfence\Branding;
use ClientFence\Mod\Invoice\ServicePayGateway;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function Tests\Helpers\container;

function gatewayIconModel(string $code): Model_PayGateway
{
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    // Far above any real gateway, so a test never touches another icon.
    $gateway->id = random_int(900000, 999999);
    $gateway->gateway = $code;

    return $gateway;
}

function gatewayIconUpload(string $content): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'gateway-icon-');
    file_put_contents($path, $content);

    return new UploadedFile($path, 'icon.png', 'image/png', null, true);
}

function gatewayIconPng(): string
{
    ob_start();
    imagepng(imagecreatetruecolor(32, 32));

    return (string) ob_get_clean();
}

test('a gateway icon is the uploaded one, else the built-in one of its code, else none', function (string $code, bool $uploaded, ?string $expected): void {
    $gateway = gatewayIconModel($code);
    $directory = PATH_ROOT . '/' . Branding::DIR;
    if (!is_dir($directory)) {
        mkdir($directory, 0o755, true);
    }
    $custom = Branding::DIR . '/gateway-' . $gateway->id . '.png';
    if ($uploaded) {
        file_put_contents(PATH_ROOT . '/' . $custom, gatewayIconPng());
    }

    try {
        $url = ServicePayGateway::icon(container(), $gateway);
        if ($uploaded) {
            expect($url)->toStartWith(SYSTEM_URL . $custom . '?v=');
        } else {
            expect($url)->toBe($expected === null ? null : SYSTEM_URL . 'public/gateways/' . $expected);
        }
    } finally {
        ServicePayGateway::removeIcon((int) $gateway->id);
    }
})->with([
    'uploaded beats the built-in one' => ['Stripe', true, null],
    'uploaded for a gateway without a built-in one' => ['SomeModuleGateway', true, null],
    'PayPal Email' => ['PayPalEmail', false, 'paypal.svg'],
    'PayPal subscriptions' => ['PayPalAutoPay', false, 'paypal.svg'],
    'Stripe' => ['Stripe', false, 'stripe.svg'],
    'bank transfer' => ['Custom', false, 'bank.svg'],
    'bank transfer in another currency' => ['CustomConvert', false, 'bank.svg'],
    'card gateway' => ['Mollie', false, 'card.svg'],
    'gateway without one' => ['SomeModuleGateway', false, null],
]);

test('a gateway uses the icon shipped by its module when present', function (): void {
    $gateway = gatewayIconModel('ZzIconPay');
    $module = PATH_MODS . '/Zzgatewayicontest';
    $dir = $module . '/Payment/Adapter';
    $adapter = $dir . '/ZzIconPay.php';
    $assets = $module . '/assets';
    $icon = $assets . '/ZzIconPay.svg';
    mkdir($dir, 0o755, true);
    touch($adapter);
    mkdir($assets, 0o755);

    try {
        file_put_contents($icon, '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $extension = Mockery::mock(ClientFence\Mod\Extension\Service::class);
        $extension->shouldReceive('getModuleAdapterFiles')->with('Payment/Adapter')->andReturn(['ZzIconPay' => $adapter]);
        $di = container();
        $di['mod_service'] = $di->protect(fn (): object => $extension);

        expect(ServicePayGateway::icon($di, $gateway))->toBe(SYSTEM_URL . 'modules/Zzgatewayicontest/assets/ZzIconPay.svg');
        unlink($icon);
        expect(ServicePayGateway::icon($di, $gateway))->toBeNull();
    } finally {
        if (is_file($icon)) {
            unlink($icon);
        }
        unlink($adapter);
        rmdir($assets);
        rmdir($dir);
        rmdir(dirname($dir));
        rmdir($module);
    }
});

test('every built-in gateway icon is shipped', function (): void {
    foreach (array_unique(ServicePayGateway::DEFAULT_ICONS) as $file) {
        expect(is_file(PATH_ROOT . '/public/gateways/' . $file))->toBeTrue($file);
    }
});

test('an uploaded SVG icon is cleaned and replaces a PNG one; a refused file keeps it; removing it brings the built-in one back', function (): void {
    $gateway = gatewayIconModel('Stripe');
    $id = (int) $gateway->id;
    $directory = PATH_ROOT . '/' . Branding::DIR;
    if (!is_dir($directory)) {
        mkdir($directory, 0o755, true);
    }
    file_put_contents($directory . "/gateway-{$id}.png", gatewayIconPng());
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new ServicePayGateway();
    $service->setDi($di);
    $svg = gatewayIconUpload('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><script>alert(1)</script><rect width="20" height="20" onload="alert(1)"/></svg>');
    $text = gatewayIconUpload('this is not an image');

    try {
        expect($service->saveIcon($gateway, $svg))->toStartWith(SYSTEM_URL . Branding::DIR . "/gateway-{$id}.svg?v=")
            ->and(is_file($directory . "/gateway-{$id}.png"))->toBeFalse()
            ->and(file_get_contents($directory . "/gateway-{$id}.svg"))->toContain('<rect')->not->toMatch('/<script|onload=/');

        expect(fn () => $service->saveIcon($gateway, $text))->toThrow(InformationException::class)
            ->and(fn () => $service->saveIcon($gateway, null))->toThrow(InformationException::class)
            ->and(ServicePayGateway::iconFile($id))->toBe(Branding::DIR . "/gateway-{$id}.svg");

        ServicePayGateway::removeIcon($id);
        expect(ServicePayGateway::iconFile($id))->toBeNull()
            ->and(ServicePayGateway::icon(container(), $gateway))->toBe(SYSTEM_URL . 'public/gateways/stripe.svg');
    } finally {
        ServicePayGateway::removeIcon($id);
        foreach ([$svg, $text] as $file) {
            if (is_file($file->getPathname())) {
                unlink($file->getPathname());
            }
        }
    }
});

test('a copied gateway keeps the uploaded icon', function (): void {
    $gateway = gatewayIconModel('Custom');
    $id = (int) $gateway->id;
    $newId = $id + 1;
    $directory = PATH_ROOT . '/' . Branding::DIR;
    if (!is_dir($directory)) {
        mkdir($directory, 0o755, true);
    }
    file_put_contents($directory . "/gateway-{$id}.png", gatewayIconPng());
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('dispense')->andReturn(gatewayIconModel('Custom'));
    $db->shouldReceive('store')->andReturn($newId);
    $di = container();
    $di['db'] = $db;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new ServicePayGateway();
    $service->setDi($di);

    try {
        expect($service->copy($gateway))->toBe($newId)
            ->and(ServicePayGateway::iconFile($newId))->toBe(Branding::DIR . "/gateway-{$newId}.png");
    } finally {
        ServicePayGateway::removeIcon($id);
        ServicePayGateway::removeIcon($newId);
    }
});
