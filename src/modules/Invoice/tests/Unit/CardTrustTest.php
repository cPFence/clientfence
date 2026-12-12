<?php

declare(strict_types=1);

/**
 * ClientFence (CF-467): the "Your card is safe with ..." box (CardTrust.php) and its settings on the gateway's page.
 */

use ClientFence\InformationException;
use ClientFence\Mod\Invoice\CardTrust;
use ClientFence\Mod\Invoice\ServicePayGateway;

use function Tests\Helpers\container;

function cardTrustGateway(string $code, array $config = []): Model_PayGateway
{
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->gateway = $code;
    $gateway->config = json_encode($config);

    return $gateway;
}

test('only the gateways whose card form is the provider\'s own page get the box, named after the provider', function (string $code, ?string $name): void {
    $trust = CardTrust::of(container(), cardTrustGateway($code, ['trust' => ['url' => 'https://example.com/security', 'marks' => ['visa', 'applepay']]]));

    expect($trust === null ? null : $trust['name'])->toBe($name);
    if ($trust !== null) {
        expect($trust['url'])->toBe('https://example.com/security')
            ->and($trust['marks'])->toBe([
                ['label' => 'Visa', 'src' => SYSTEM_URL . 'public/gateways/marks/visa.svg'],
                ['label' => 'Apple Pay', 'src' => SYSTEM_URL . 'public/gateways/marks/applepay.svg'],
            ]);
    }
})->with([
    'PayTabs' => ['PayTabs', 'PayTabs'],
    'eWAY' => ['Eway', 'eWAY'],
    'Mollie: also PayPal, SEPA and iDEAL' => ['Mollie', null],
    'Stripe: its card form is on our page' => ['Stripe', null],
    'GoCardless: Direct Debit' => ['GoCardless', null],
    'PayPal' => ['PayPalEmail', null],
    'bank transfer' => ['Custom', null],
]);

test('every card mark is shipped', function (): void {
    foreach (array_keys(CardTrust::MARKS) as $key) {
        expect(is_file(PATH_ROOT . "/public/gateways/marks/{$key}.svg"))->toBeTrue($key);
    }
});

test('the gateway page saves the link and marks, and refuses a link that is not http or https', function (array $trust, array|string $expected): void {
    $gateway = cardTrustGateway('PayTabs');
    $db = Mockery::mock('ClientFence\Database');
    $db->shouldReceive('store');
    $di = container();
    $di['db'] = $db;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['loggedin_admin'] = new Model_Admin();
    $service = new ServicePayGateway();
    $service->setDi($di);

    if (is_string($expected)) {
        expect(fn () => $service->update($gateway, ['config' => ['trust' => $trust]]))->toThrow(InformationException::class);

        return;
    }
    expect($service->update($gateway, ['config' => ['trust' => $trust]]))->toBeTrue()
        ->and(json_decode((string) $gateway->config, true)['trust'])->toBe($expected);
})->with([
    'link and marks' => [['url' => ' https://example.com/security ', 'marks' => ['mastercard', 'visa', 'unknown']], ['url' => 'https://example.com/security', 'marks' => ['visa', 'mastercard']]],
    'no link, no marks' => [['url' => ''], ['url' => '', 'marks' => []]],
    'mail link refused' => [['url' => 'mailto:team@example.com'], 'refused'],
    'other scheme refused' => [['url' => 'ftp://example.com/'], 'refused'],
    'not a web address refused' => [['url' => 'example.com/security'], 'refused'],
]);
