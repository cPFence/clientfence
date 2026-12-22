<?php

declare(strict_types=1);

use ClientFence\Mod\Invoice\Controller\Admin;

use function Tests\Helpers\container;

test('the new invoice line starts taxed only when the setting is on and the client pays tax', function (?bool $setting, bool $enabled, bool $exempt, ?string $rate, bool $expected, bool $clientFound = true): void {
    $api = new class($rate) {
        public function __construct(private readonly ?string $rate)
        {
        }

        public function invoice_get(array $data): array
        {
            return ['id' => 5, 'client_id' => 7, 'taxrate' => $this->rate];
        }
    };
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->tax_exempt = $exempt;
    $db = Mockery::mock('Box_Database');
    $db->shouldReceive('load')->with('Client', 7)->andReturn($clientFound ? $client : null);
    $system = Mockery::mock();
    $system->shouldReceive('getParamValue')->with('tax_staff_lines', true)->andReturn($setting === null ? true : ($setting ? '1' : '0'));
    $invoices = Mockery::mock();
    $system->shouldReceive('getParamValue')->with('tax_enabled', false)->andReturn($enabled);
    $system->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $invoices->shouldReceive('pricesIncludeTax')->andReturn(false);

    $di = container();
    $di['api_admin'] = $api;
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn (string $name) => $name === 'system' ? $system : $invoices);

    $app = Mockery::mock(\ClientFence\App::class);
    $app->shouldReceive('render')->once()->with('mod_invoice_invoice', ['invoice' => ['id' => 5, 'client_id' => 7, 'taxrate' => $rate], 'tax_enabled' => $enabled, 'tax_new_line' => $expected, 'prices_include_tax' => false, 'refunds_manual' => false])->andReturn('ok');

    $controller = new Admin();
    $controller->setDi($di);

    expect($controller->get_invoice($app, 5))->toBe('ok');
})->with([
    'on, taxable client' => [true, true, false, '20', true],
    'exempt client' => [true, true, true, '20', false],
    'tax disabled' => [true, false, false, '20', false],
    'saved off' => [false, true, false, '20', false],
    'never saved' => [null, true, false, '7.5', true],
    'no rate' => [null, true, false, null, false],
    'zero rate' => [true, true, false, '0', false],
    'invalid rate' => [true, true, false, '20oops', false],
    'client gone' => [true, true, false, '20', false, false],
]);

test('an invoice of a site that cannot be served now still opens for staff, its lines as saved', function (): void {
    $api = new class {
        public function invoice_get(array $data): array
        {
            return ['id' => 5, 'client_id' => 7, 'taxrate' => '20'];
        }
    };
    $client = new Model_Client();
    $db = Mockery::mock('Box_Database');
    $db->shouldReceive('load')->with('Client', 7)->andReturn($client);
    $system = Mockery::mock();
    $system->shouldReceive('getParamValue')->with('tax_enabled', false)->andReturn(true);
    $system->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('manual');
    $invoices = Mockery::mock();
    $invoices->shouldReceive('pricesIncludeTax')->andThrow(new ClientFence\InformationException('Tax cannot be calculated on this site right now.'));

    $di = container();
    $di['api_admin'] = $api;
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn (string $name) => $name === 'system' ? $system : $invoices);

    $app = Mockery::mock(\ClientFence\App::class);
    $app->shouldReceive('render')->once()->with('mod_invoice_invoice', ['invoice' => ['id' => 5, 'client_id' => 7, 'taxrate' => '20'], 'tax_enabled' => false, 'tax_new_line' => false, 'prices_include_tax' => false, 'refunds_manual' => true])->andReturn('ok');

    $controller = new Admin();
    $controller->setDi($di);

    expect($controller->get_invoice($app, 5))->toBe('ok');
});
