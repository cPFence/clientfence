<?php

declare(strict_types=1);

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

function createDynadotAdapter(HttpClientInterface $httpClient): Registrar_Adapter_Dynadot
{
    $adapter = new class($httpClient) extends Registrar_Adapter_Dynadot {
        public function __construct(private readonly HttpClientInterface $httpClient)
        {
            parent::__construct(['api_key' => 'live-secret', 'currency' => 'eur']);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->httpClient;
        }
    };
    $adapter->setLog(new Tests\Helpers\TestLogger());

    return $adapter;
}

test('a refused switch to do not renew still allows a Dynadot cancellation (CF-908)', function (): void {
    $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        expect($query)->toMatchArray(['command' => 'set_renew_option', 'domain' => 'example.com', 'renew_option' => 'donot']);

        return new MockResponse('{"SetRenewOptionResponse":{"ResponseCode":-1,"Error":"Domain not found"}}');
    });
    $adapter = createDynadotAdapter($httpClient);
    expect($adapter->deleteDomain((new Registrar_Domain())->setSld('example')->setTld('.com')))->toBeTrue()
        ->and($httpClient->getRequestsCount())->toBe(1)
        ->and(array_column($adapter->getLog()->calls, 'method'))->toContain('warn');
});

test('the price list reads the one-year price per action from tld_price, without logging the reply', function (): void {
    $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        expect($query)->toMatchArray(['command' => 'tld_price', 'currency' => 'EUR']);

        return new MockResponse((string) json_encode(['TldPriceResponse' => ['ResponseCode' => 0, 'Status' => 'success', 'PriceLevel' => 'Regular Pricing', 'Currency' => 'EUR', 'TldPrice' => [
            ['Tld' => 'com', 'Usage' => 'General', 'Price' => ['Unit' => '(Price/1 year)', 'Register' => '9.99', 'Renew' => '10.49', 'Transfer' => '9.49', 'Restore' => '60.00']],
            ['Tld' => 'ch', 'Usage' => 'Country', 'Price' => ['Unit' => '(Price/1 year)', 'Register' => '8.20', 'Renew' => '8.20', 'Transfer' => '--', 'Restore' => '--']],
        ]]]));
    });
    $adapter = createDynadotAdapter($httpClient);

    expect($adapter->getTldPrices())->toBe(['currency' => 'EUR', 'prices' => [
        '.com' => ['register' => 9.99, 'renew' => 10.49, 'transfer' => 9.49],
        '.ch' => ['register' => 8.2, 'renew' => 8.2, 'transfer' => null],
    ], 'remaining' => []])
        ->and(array_keys($adapter->getTldPrices(['.ch'])['prices']))->toBe(['.ch'])
        ->and(json_encode($adapter->getLog()->calls))->not->toContain('9.99');
});

test('the transfer status is the newest incoming transfer\'s: completed, cancelled failed, anything else pending', function (string $text, string $status): void {
    $httpClient = new MockHttpClient(function (string $method, string $url) use ($text): MockResponse {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        expect($query)->toMatchArray(['command' => 'get_transfer_status', 'domain' => 'example.com', 'transfer_type' => 'in']);

        return new MockResponse((string) json_encode(['GetTransferStatusResponse' => ['ResponseCode' => 0, 'Status' => 'success', 'TransferList' => [
            ['OrderId' => '100', 'TransferStatus' => 'completed'],
            ['OrderId' => '200', 'TransferStatus' => $text],
        ]]]));
    });

    expect(createDynadotAdapter($httpClient)->getTransferStatus((new Registrar_Domain())->setSld('example')->setTld('.com')))
        ->toBe(['status' => $status, 'message' => $text]);
})->with([
    'completed' => ['completed', Registrar_TransferStatus::COMPLETED],
    'cancelled' => ['cancelled', Registrar_TransferStatus::FAILED],
    'pending' => ['waiting', Registrar_TransferStatus::PENDING],
    'bad code' => ['auth code needed', Registrar_TransferStatus::PENDING],
    'unknown' => ['something new', Registrar_TransferStatus::PENDING],
]);

test('a registration makes one contact for the client and one for the default contact on admin, tech and billing (CF-240)', function (): void {
    $calls = [];
    $httpClient = new MockHttpClient(function (string $method, string $url) use (&$calls): MockResponse {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $calls[] = $query;

        return new MockResponse((string) json_encode($query['command'] === 'create_contact'
            ? ['CreateContactResponse' => ['ResponseCode' => '0', 'CreateContactContent' => ['ContactId' => 100 + count($calls)]]]
            : ['RegisterResponse' => ['ResponseCode' => '0']]));
    });
    $contact = (new Registrar_Domain_Contact())->setFirstName('Ann')->setLastName('Lee')->setEmail('ann@example.com')
        ->setAddress1('12 Main St')->setCity('London')->setZip('N1 1AA')->setCountry('gb')->setTelCc('44')->setTel('2079460000');
    createDynadotAdapter($httpClient)->registerDomain(Tests\Helpers\withDefaultContact((new Registrar_Domain())->setSld('example')->setTld('.com')->setRegistrationPeriod(1)->setContactRegistrar($contact)));

    expect(array_column($calls, 'command'))->toBe(['create_contact', 'create_contact', 'register'])
        ->and([$calls[0]['email'], $calls[1]['email'], $calls[1]['organization']])->toBe(['ann@example.com', 'domains@host.example', 'Host Ltd'])
        ->and($calls[2])->toMatchArray(['registrant_contact' => '101', 'admin_contact' => '102', 'technical_contact' => '102', 'billing_contact' => '102']);
});

/** A Dynadot adapter that answers domain_info and get_contact with the owner $owner, recording each call's query. */
function dynadotOwnerAdapter(array &$calls, array $owner): Registrar_Adapter_Dynadot
{
    return createDynadotAdapter(new MockHttpClient(function (string $method, string $url) use (&$calls, $owner): MockResponse {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $calls[] = $query;

        return new MockResponse((string) json_encode(match ($query['command']) {
            'domain_info' => ['DomainInfoResponse' => ['ResponseCode' => 0, 'DomainInfo' => ['Whois' => ['Registrant' => ['ContactId' => '0']]]]],
            'get_contact' => ['GetContactResponse' => ['ResponseCode' => 0, 'GetContact' => ['ContactId' => '0'] + $owner]],
            'create_contact' => ['CreateContactResponse' => ['ResponseCode' => '0', 'CreateContactContent' => ['ContactId' => 200 + count($calls)]]],
            default => [ucfirst($query['command']) . 'Response' => ['ResponseCode' => '0']],
        }));
    }));
}

function dynadotOwnerDomain(): Registrar_Domain
{
    $contact = (new Registrar_Domain_Contact())->setFirstName('Ann')->setLastName('Lee')->setEmail('ann@example.com')
        ->setAddress1('1 New Road')->setCity('Bath')->setZip('BA1 1AA')->setCountry('gb')->setTelCc('44')->setTel('2079460000');

    return Tests\Helpers\withDefaultContact((new Registrar_Domain())->setSld('example')->setTld('.com')->setContactRegistrar($contact));
}

test('a contact change edits the owner\'s Dynadot contact in place and gives only admin, tech and billing a new contact (CF-390)', function (): void {
    $calls = [];
    dynadotOwnerAdapter($calls, ['Name' => 'ANN LEE', 'Organization' => ''])->modifyContact(dynadotOwnerDomain());

    expect(array_column($calls, 'command'))->toBe(['domain_info', 'get_contact', 'edit_contact', 'create_contact', 'set_whois'])
        ->and($calls[2])->toMatchArray(['contact_id' => '0', 'name' => 'ANN LEE', 'address1' => '1 New Road', 'city' => 'Bath'])->not->toHaveKey('organization')
        ->and($calls[4])->toMatchArray(['registrant_contact' => '0', 'admin_contact' => '204', 'technical_contact' => '204', 'billing_contact' => '204']);
});

test('a new owner name or company is refused at Dynadot before anything is written (CF-390)', function (array $owner): void {
    $calls = [];
    $adapter = dynadotOwnerAdapter($calls, $owner);

    expect(fn () => $adapter->modifyContact(dynadotOwnerDomain()))
        ->toThrow(Registrar_Exception::class, 'The domain owner\'s name or company cannot be changed here: at Dynadot that can be an owner change with a fee.')
        ->and(array_column($calls, 'command'))->toBe(['domain_info', 'get_contact']);
})->with([
    'another name' => [['Name' => 'Bob Lee', 'Organization' => '']],
    'another company' => [['Name' => 'Ann Lee', 'Organization' => 'Lee Ltd']],
]);
