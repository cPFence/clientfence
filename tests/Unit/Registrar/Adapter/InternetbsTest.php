<?php

declare(strict_types=1);

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

test('Internetbs normalizes stored phone numbers for every contact role', function (string $operation): void {
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
        parse_str($options['body'], $params);
        foreach (['Registrant', 'Admin', 'Technical', 'Billing'] as $role) {
            expect($params[$role . '_PhoneNumber'])->toBe('+225.0100000000');
        }

        return new MockResponse("status=SUCCESS\nproduct_0_status=SUCCESS");
    });
    $adapter = new class($httpClient) extends Registrar_Adapter_Internetbs {
        public function __construct(private readonly HttpClientInterface $httpClient)
        {
            parent::__construct(['apikey' => 'test-key', 'password' => 'test-password']);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->httpClient;
        }
    };
    $contact = (new Registrar_Domain_Contact())
        ->setTelCc('225')
        ->setTel("\u{202A}010 000-0000\u{202C}");
    $domain = (new Registrar_Domain())
        ->setSld('example')
        ->setTld('.com')
        ->setRegistrationPeriod(1)
        ->setContactRegistrar($contact);

    expect($adapter->{$operation}($domain))->toBeTrue()
        ->and($httpClient->getRequestsCount())->toBe(1);
})->with(['registerDomain', 'transferDomain', 'modifyContact']);

function createInternetbsAdapter(HttpClientInterface $httpClient): Registrar_Adapter_Internetbs
{
    return new class($httpClient) extends Registrar_Adapter_Internetbs {
        public function __construct(private readonly HttpClientInterface $httpClient)
        {
            parent::__construct(['apikey' => 'test-key', 'password' => 'test-password']);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->httpClient;
        }
    };
}

test('the order form asks the .us questions only for registration', function (string $adapter, array $fields): void {
    expect(array_keys($adapter::getDomainFields('.us')))->toBe($fields)
        ->and($adapter::getDomainFields('.com'))->toBe([])
        ->and($adapter::getDomainFields('.us', 'transfer'))->toBe([]);
})->with([
    [Registrar_Adapter_Namecheap::class, ['nexus_category', 'nexus_country', 'app_purpose']],
    [Registrar_Adapter_Internetbs::class, ['nexus_category', 'nexus_country', 'app_purpose']],
    [Registrar_Adapter_Resellerclub::class, ['nexus_category', 'app_purpose']],
]);

test('Internetbs sends the .us eligibility answers from the order', function (): void {
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
        parse_str($options['body'], $params);
        expect($url)->toEndWith('/Domain/Create')
            ->and($params)->toMatchArray(['Registrant_usPurpose' => 'P1', 'Registrant_usNexusCategory' => 'C31', 'Registrant_usNexusCountry' => 'DE']);

        return new MockResponse("status=SUCCESS\nproduct_0_status=SUCCESS");
    });
    $contact = (new Registrar_Domain_Contact())->setTelCc('49')->setTel('3012345678');
    $domain = (new Registrar_Domain())->setSld('example')->setTld('.us')->setRegistrationPeriod(1)->setContactRegistrar($contact)
        ->setFields(['nexus_category' => 'C31', 'nexus_country' => 'de', 'app_purpose' => 'P1']);

    expect(createInternetbsAdapter($httpClient)->registerDomain($domain))->toBeTrue()
        ->and($httpClient->getRequestsCount())->toBe(1);
});

test('Internetbs accepts successful and pending renewals for the paid period', function (string $status): void {
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($status): MockResponse {
        parse_str($options['body'], $params);
        expect(parse_url($url, PHP_URL_PATH))->toBe('/Domain/Renew')
            ->and($params['period'])->toBe('2Y');

        return new MockResponse("status={$status}\nproduct_0_status={$status}");
    });
    $domain = (new Registrar_Domain())->setSld('example')->setTld('.com')->setRegistrationPeriod(2);

    expect(createInternetbsAdapter($httpClient)->renewDomain($domain))->toBeTrue()
        ->and($httpClient->getRequestsCount())->toBe(1);
})->with(['SUCCESS', 'PENDING']);

test('Internetbs reads expiration dates when registrant fields are missing', function (array $contactFields): void {
    $response = "status=SUCCESS\nexpirationdate=2030-10-06\nnameserver_0=ns1.example.com";
    foreach ($contactFields as $field => $value) {
        $response .= "\ncontacts_registrant_{$field}={$value}";
    }
    $adapter = createInternetbsAdapter(new MockHttpClient(new MockResponse($response)));
    $domain = (new Registrar_Domain())->setSld('example')->setTld('.com')
        ->setContactRegistrar((new Registrar_Domain_Contact())->setState('Example State'));

    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    try {
        $result = $adapter->getDomainDetails($domain);
    } finally {
        restore_error_handler();
    }
    $contact = $result->getContactRegistrar();

    expect($result)->toBe($domain)
        ->and($result->getExpirationTime())->toBe(strtotime('2030-10-06'))
        ->and($result->getNs1())->toBe('ns1.example.com')
        ->and($contact->getAddress2())->toBe('')
        ->and($contact->getAddress3())->toBe('')
        ->and($contact->getCountry())->toBe('')
        ->and($contact->getEmail())->toBe($contactFields['email'] ?? '')
        ->and($contact->getTel())->toBe(($contactFields['phonenumber'] ?? '') === '+225.0100000000' ? '0100000000' : '')
        ->and($contact->getTelCc())->toBe(isset($contactFields['phonenumber']) ? '225' : '')
        ->and($contact->getState())->toBe('Example State');
})->with([
    'missing optional address fields' => [['firstname' => 'Test', 'email' => 'test@example.com', 'phonenumber' => '+225.0100000000', 'street' => 'Example Street', 'city' => 'Example City', 'postalcode' => '12345']],
    'missing all contact fields' => [[]],
    'phone without separator' => [['phonenumber' => '+225']],
]);

test('Internetbs reads French registrant names with and without leading TLD dots', function (string $tld, ?string $entityName, string $expectedName): void {
    $fields = ['status=SUCCESS', 'expirationdate=2030-10-06', 'contacts_registrant_firstname=Test', 'contacts_registrant_lastname=Registrant'];
    if ($entityName !== null) {
        $fields[] = 'contacts_registrant_dotfrcontactentityname=' . $entityName;
    }
    $adapter = createInternetbsAdapter(new MockHttpClient(new MockResponse(implode("\n", $fields))));
    $domain = (new Registrar_Domain())->setSld('example')->setTld($tld);

    expect($adapter->getDomainDetails($domain)->getContactRegistrar()->getName())->toBe($expectedName);
})->with([
    'dotted French TLD' => ['.fr', 'French Entity', 'French Entity'],
    'French TLD without leading dot' => ['fr', 'French Entity', 'French Entity'],
    'missing French entity name' => ['.fr', null, 'Test Registrant'],
    'other TLD uses ordinary name' => ['.com', 'French Entity', 'Test Registrant'],
]);

test('Internetbs reads the one-year price per operation from the JSON price list, in its currency', function (): void {
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
        parse_str($options['body'], $params);
        expect(parse_url($url, PHP_URL_PATH))->toBe('/Account/PriceList/Get')
            ->and($params)->toMatchArray(['version' => '2', 'ResponseFormat' => 'JSON']);

        return new MockResponse((string) json_encode(['transactid' => 'abc', 'status' => 'SUCCESS', 'currency' => 'EUR', 'pricelevel' => 'Basic', 'product' => [
            ['type' => 'com', 'operation' => 'registration', 'period' => ['1' => '8.49', '2' => '8.45']],
            ['type' => 'com', 'operation' => 'renewal', 'period' => ['1' => '8.99']],
            ['type' => 'com', 'operation' => 'transfer', 'period' => ['1' => '7.99']],
            ['type' => 'com', 'operation' => 'restore', 'period' => ['1' => '80.00']],
            ['type' => '.eu', 'operation' => 'registration', 'period' => ['1' => '4.50']],
            ['type' => 'eu', 'operation' => 'renewal', 'period' => ['1' => '4.50']],
        ]]));
    });
    $adapter = createInternetbsAdapter($httpClient);

    expect($adapter->getTldPrices())->toBe(['currency' => 'EUR', 'prices' => [
        '.com' => ['register' => 8.49, 'renew' => 8.99, 'transfer' => 7.99],
        '.eu' => ['register' => 4.5, 'renew' => 4.5, 'transfer' => null],
    ], 'remaining' => []])
        ->and(array_keys($adapter->getTldPrices(['.eu'])['prices']))->toBe(['.eu']);
});

test('Internetbs turns a failed JSON reply into a registrar error', function (): void {
    $adapter = createInternetbsAdapter(new MockHttpClient(new MockResponse('{"status":"FAILURE","message":"Invalid API key"}')));

    expect(fn () => $adapter->getTldPrices())->toThrow(Registrar_Exception::class, 'Invalid API key');
});

test('the transfer status reads Domain/Info: a registered name completed, PENDING TRANSFER or anything else pending', function (string $domainStatus, string $status): void {
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($domainStatus): MockResponse {
        parse_str($options['body'], $params);
        expect($url)->toEndWith('/Domain/Info')
            ->and($params)->toMatchArray(['domain' => 'example.com']);

        return new MockResponse("transactid=abc\nstatus=SUCCESS\ndomain=example.com\ndomainstatus=" . $domainStatus);
    });
    $domain = (new Registrar_Domain())->setSld('example')->setTld('.com');

    expect(createInternetbsAdapter($httpClient)->getTransferStatus($domain))->toBe(['status' => $status, 'message' => $domainStatus]);
})->with([
    'completed' => ['REGISTERED', Registrar_TransferStatus::COMPLETED],
    'completed and locked' => ['REGISTRAR LOCKED', Registrar_TransferStatus::COMPLETED],
    'pending' => ['PENDING TRANSFER', Registrar_TransferStatus::PENDING],
    'unknown' => ['SOMETHING NEW', Registrar_TransferStatus::PENDING],
]);

test('Internetbs sends the default contact for Admin, Technical and Billing and the client as Registrant (CF-240)', function (string $operation): void {
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
        parse_str($options['body'], $params);
        expect([$params['Registrant_Email'], $params['Admin_Email'], $params['Technical_Organization'], $params['Billing_City']])
            ->toBe(['ann@example.com', 'domains@host.example', 'Host Ltd', 'Leeds']);

        return new MockResponse("status=SUCCESS\nproduct_0_status=SUCCESS");
    });
    $contact = (new Registrar_Domain_Contact())->setFirstName('Ann')->setEmail('ann@example.com')->setTelCc('44')->setTel('2079460000');
    $domain = Tests\Helpers\withDefaultContact((new Registrar_Domain())->setSld('example')->setTld('.com')->setRegistrationPeriod(1)->setContactRegistrar($contact));

    expect(createInternetbsAdapter($httpClient)->{$operation}($domain))->toBeTrue()
        ->and($httpClient->getRequestsCount())->toBe(1);
})->with(['registerDomain', 'transferDomain', 'modifyContact']);
