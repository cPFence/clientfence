<?php

declare(strict_types=1);

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Tests\Helpers\container;

/** An Openprovider adapter answering "METHOD /path" from $replies (data, or a full reply with a code), recording each call. */
function openproviderAdapter(array $replies = [], string $password = 'secret-pw'): Registrar_Adapter_Openprovider
{
    $replies += [
        'POST /auth/login' => ['token' => 'tok-1'],
        'POST /customers' => ['handle' => 'AL000001-GB'],
        'GET /domains' => ['results' => [['id' => 42, 'domain' => ['name' => 'example', 'extension' => 'com']]]],
    ];
    $client = new MockHttpClient(function (string $method, string $url, array $options) use ($replies): MockResponse {
        $path = (string) preg_replace('#^/v1/#', '/', (string) parse_url($url, PHP_URL_PATH));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $body = json_decode((string) ($options['body'] ?? ''), true);
        $GLOBALS['openprovider_calls'][] = [$method . ' ' . $path, $method === 'GET' ? $query : $body, $url, $options['normalized_headers']['authorization'][0] ?? ''];
        $reply = $replies[$method . ' ' . $path] ?? [];
        $reply = $reply instanceof Closure ? $reply($url) : $reply;
        if ($reply instanceof MockResponse) {
            return $reply;
        }

        return new MockResponse((string) json_encode(isset($reply['code']) ? $reply : ['code' => 0, 'desc' => '', 'data' => $reply]), ['http_code' => isset($reply['code']) ? 500 : 200]);
    });
    $adapter = new class(['username' => 'reseller', 'password' => $password], $client) extends Registrar_Adapter_Openprovider {
        public function __construct(array $options, private readonly HttpClientInterface $client)
        {
            parent::__construct($options);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->client;
        }
    };
    $adapter->setLog(new Tests\Helpers\TestLogger());
    $GLOBALS['openprovider_calls'] = [];

    return $adapter;
}

function openproviderDomain(string $tld = '.com'): Registrar_Domain
{
    $contact = (new Registrar_Domain_Contact())->setFirstName('Ann')->setLastName('Lee')->setEmail('ann@example.com')
        ->setAddress1('12 Main St')->setCity('London')->setZip('N1 1AA')->setCountry('gb')->setTelCc('44')->setTel('020 7946 0000');

    return (new Registrar_Domain())->setSld('example')->setTld($tld)->setRegistrationPeriod(2)
        ->setNs1('ns1.example.net')->setNs2('ns2.example.net')->setContactRegistrar($contact);
}

function openproviderCall(string $route): array
{
    foreach ($GLOBALS['openprovider_calls'] as $call) {
        if ($call[0] === $route) {
            return $call;
        }
    }

    throw new RuntimeException('No call ' . $route);
}

test('a registration logs in, makes the contact handle and registers with the client\'s name servers and no auto-renewal', function (): void {
    openproviderAdapter()->registerDomain(openproviderDomain());

    expect(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['POST /auth/login', 'POST /customers', 'POST /domains'])
        ->and(openproviderCall('POST /auth/login')[1])->toBe(['username' => 'reseller', 'password' => 'secret-pw', 'ip' => '0.0.0.0'])
        ->and(openproviderCall('POST /customers')[3])->toBe('Authorization: Bearer tok-1')
        ->and(openproviderCall('POST /customers')[1]['phone'])->toBe(['country_code' => '+44', 'area_code' => '207', 'subscriber_number' => '9460000'])
        ->and(openproviderCall('POST /customers')[1]['address'])->toMatchArray(['street' => 'Main St', 'number' => '12', 'country' => 'GB'])
        ->and(openproviderCall('POST /domains')[1])->toMatchArray([
            'domain' => ['name' => 'example', 'extension' => 'com'], 'period' => 2, 'autorenew' => 'off', 'is_dnssec_enabled' => false, 'owner_handle' => 'AL000001-GB', 'billing_handle' => 'AL000001-GB',
            'name_servers' => [['name' => 'ns1.example.net', 'seq_nr' => 1], ['name' => 'ns2.example.net', 'seq_nr' => 2]],
        ]);
});

test('.us answers go on the handle, without a country for C31 (CF-824); the transfer sends the code only when there is one', function (): void {
    $adapter = openproviderAdapter();
    $adapter->transferDomain(openproviderDomain('.us')->setEpp('abc')->setFields(['nexus_category' => 'C31', 'nexus_country' => 'de', 'app_purpose' => 'P1']));
    expect(openproviderCall('POST /customers')[1]['extension_additional_data'])->toBe([['name' => 'us', 'data' => ['nexus_category' => 'C31', 'applicant_purpose' => 'P1']]])
        ->and(openproviderCall('POST /domains/transfer')[1])->toMatchArray(['auth_code' => 'abc', 'is_dnssec_enabled' => false, 'domain' => ['name' => 'example', 'extension' => 'us']]);

    $GLOBALS['openprovider_calls'] = [];
    $adapter->transferDomain(openproviderDomain('.uk'));
    expect(openproviderCall('POST /domains/transfer')[1])->not->toHaveKey('auth_code')
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->not->toContain('POST /auth/login');
});

test('a refused request is a registrar error with Openprovider\'s reason', function (): void {
    $adapter = openproviderAdapter(['POST /domains/42/renew' => ['code' => 399, 'desc' => 'Insufficient balance']]);

    expect(fn () => $adapter->renewDomain(openproviderDomain()))->toThrow(Registrar_Exception::class, 'Insufficient balance');
    expect(openproviderCall('GET /domains')[1])->toMatchArray(['full_name' => 'example.com']);
});

test('a registry refusal (399) shows its reason, not the pointer to a help page, and logs no more than before (CF-824)', function (): void {
    $adapter = openproviderAdapter(['POST /domains' => ['code' => 399, 'desc' => 'An error has occurred; please check https://openprovider.help/', 'data' => 'Invalid organization.']]);

    expect(fn () => $adapter->registerDomain(openproviderDomain()))->toThrow(Registrar_Exception::class, 'Openprovider refused the request: Invalid organization.')
        ->and(json_encode($adapter->getLog()->calls))->toContain('An error has occurred')->not->toContain('Invalid organization');
});

test('an accented name is sent and looked up in its xn-- form (CF-824)', function (string $sld, string $ascii): void {
    $adapter = openproviderAdapter(['GET /domains' => ['results' => [['id' => 7, 'domain' => ['name' => $ascii, 'extension' => 'com']]]]]);
    $adapter->registerDomain(openproviderDomain()->setSld($sld));
    $adapter->renewDomain(openproviderDomain()->setSld($sld));

    // Openprovider reads a plain ß as ss: another domain.
    expect(openproviderCall('POST /domains')[1])->toMatchArray(['domain' => ['name' => $ascii, 'extension' => 'com']])
        ->and(openproviderCall('GET /domains')[1])->toMatchArray(['full_name' => $ascii . '.com'])
        ->and(openproviderCall('POST /domains/7/renew')[1])->toBe(['period' => 2]);
})->with([['bücher', 'xn--bcher-kva'], ['straße', 'xn--strae-oqa']]);

test('an accented .com or .net name is registered with a language that takes it; one we cannot place is refused before it is paid (CF-833)', function (string $sld, string $tld, ?string $script): void {
    $adapter = openproviderAdapter(['POST /domains/check' => ['results' => [['status' => 'free']]], 'GET /tlds/com' => ['supported_idn_scripts' => [['value' => 'FRE']]],
        'GET /tlds/me' => ['supported_idn_scripts' => [['value' => 'de']]], 'GET /tlds/eu' => ['supported_idn_scripts' => []]]);
    $domain = openproviderDomain($tld)->setSld($sld);
    if ($script === null) {
        expect(fn () => $adapter->isDomainAvailable($domain))->toThrow(Registrar_Exception::class, 'Internationalized domain names cannot be registered through Openprovider.');

        return;
    }
    expect($adapter->isDomainAvailable($domain))->toBeTrue();
    $adapter->registerDomain($domain);
    expect(openproviderCall('POST /domains')[1]['additional_data']['idn_script'] ?? '')->toBe($script);
})->with([
    ['bücher', '.com', 'FRE'], ['łódź', '.net', 'FRE'], ['їжак', '.com', 'FRE'], ['متجر', '.com', 'FRE'], ['दुकान', '.com', 'FRE'], ['桜', '.com', 'FRE'],
    ['東京タワー', '.com', 'JPN'], ['가게shop', '.com', 'KOR'], ['桜shop', '.com', 'JPN'], ['们shop', '.com', 'CHI'],
    ['магазинshop', '.com', null], ['가게東', '.com', null], ['bücher', '.me', null],
    ['bücher', '.eu', ''], ['shop', '.com', ''], ['shop', '.me', ''],
]);

test('a final dot of a name server is not sent (CF-824)', function (): void {
    openproviderAdapter()->modifyNs(openproviderDomain()->setNs1('ns1.example.net. '));

    expect(openproviderCall('PUT /domains/42')[1])->toBe(['name_servers' => [['name' => 'ns1.example.net', 'seq_nr' => 1], ['name' => 'ns2.example.net', 'seq_nr' => 2]]]);
});

test('changing the nameserver set turns DNSSEC off in the same request (CF-904)', function (string $old, bool $changed): void {
    $adapter = openproviderAdapter(['GET /domains/42' => [
        'is_dnssec_enabled' => true, 'name_servers' => [['name' => $old], ['name' => 'NS1.EXAMPLE.NET.']],
    ]]);

    expect($adapter->modifyNs(openproviderDomain()))->toBeTrue()
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['POST /auth/login', 'GET /domains', 'GET /domains/42', 'PUT /domains/42'])
        ->and(openproviderCall('PUT /domains/42')[1]['is_dnssec_enabled'] ?? null)->toBe($changed ? false : null);
})->with([['NS2.EXAMPLE.NET', false], ['ns2.old.example.net', true]]);

test('a failed login stops before any other call', function (): void {
    $adapter = openproviderAdapter(['POST /auth/login' => ['code' => 196, 'desc' => 'Authentication/Authorization Failed']]);

    expect(fn () => $adapter->lock(openproviderDomain()))->toThrow(Registrar_Exception::class, 'Authentication/Authorization Failed')
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['POST /auth/login']);
});

test('availability: free, taken and premium names', function (): void {
    expect(openproviderAdapter(['POST /domains/check' => ['results' => [['domain' => 'example.com', 'status' => 'free']]]])->isDomainAvailable(openproviderDomain()))->toBeTrue()
        ->and(openproviderAdapter(['POST /domains/check' => ['results' => [['domain' => 'example.com', 'status' => 'active']]]])->isDomainAvailable(openproviderDomain()))->toBeFalse()
        ->and(openproviderAdapter(['POST /domains/check' => ['results' => [['domain' => 'example.com', 'status' => 'active']]]])->isDomaincanBeTransferred(openproviderDomain()))->toBeTrue()
        ->and(fn () => openproviderAdapter(['POST /domains/check' => ['results' => [['domain' => 'example.com', 'status' => 'free', 'is_premium' => true]]]])->isDomainAvailable(openproviderDomain()))
        ->toThrow(Registrar_Exception::class, 'Premium')
        ->and(fn () => openproviderAdapter(['POST /domains/check' => ['results' => [['domain' => 'example.com', 'status' => 'active', 'is_premium' => true]]]])->isDomaincanBeTransferred(openproviderDomain()))
        ->toThrow(Registrar_Exception::class, 'Premium domains cannot be transferred');
});

test('a premium name without is_premium is refused, and a busy registry is no answer (CF-824)', function (): void {
    $check = fn (array $row) => openproviderAdapter(['POST /domains/check' => ['results' => [['domain' => 'example.com'] + $row]]]);
    $premium = ['premium' => ['price' => ['create' => 2441]]];
    $busy = $check(['status' => 'active', 'reason' => 'Registry is busy']);

    expect(fn () => $check(['status' => 'free'] + $premium)->isDomainAvailable(openproviderDomain()))->toThrow(Registrar_Exception::class, 'Premium domains cannot be registered')
        ->and(fn () => $check(['status' => 'active', 'reason' => 'in use'] + $premium)->isDomaincanBeTransferred(openproviderDomain()))->toThrow(Registrar_Exception::class, 'Premium domains cannot be transferred')
        ->and(fn () => $busy->isDomainAvailable(openproviderDomain()))->toThrow(Registrar_Exception::class, 'could not be checked')
        ->and(fn () => $busy->isDomaincanBeTransferred(openproviderDomain()))->toThrow(Registrar_Exception::class, 'could not be checked');
});

test('the house number comes from either address line; an address without one is refused', function (): void {
    $adapter = openproviderAdapter();
    $domain = openproviderDomain();
    $domain->getContactRegistrar()->setAddress1('Acme House')->setAddress2('12b Main St');
    $adapter->registerDomain($domain);
    expect(openproviderCall('POST /customers')[1]['address'])->toMatchArray(['street' => 'Acme House, Main St', 'number' => '12b']);

    $GLOBALS['openprovider_calls'] = [];
    $domain->getContactRegistrar()->setAddress1('Hauptstr. 7')->setAddress2('Hinterhaus');
    $adapter->registerDomain($domain);
    expect(openproviderCall('POST /customers')[1]['address'])->toMatchArray(['street' => 'Hauptstr., Hinterhaus', 'number' => '7']);

    $GLOBALS['openprovider_calls'] = [];
    $domain->getContactRegistrar()->setAddress1('123 Main St')->setAddress2('Suite 200');
    $adapter->registerDomain($domain);
    expect(openproviderCall('POST /customers')[1]['address'])->toMatchArray(['street' => 'Main St, Suite 200', 'number' => '123']);

    $GLOBALS['openprovider_calls'] = [];
    $domain->getContactRegistrar()->setAddress1('324, Main St')->setAddress2('Flat 2');
    $adapter->registerDomain($domain);
    expect(openproviderCall('POST /customers')[1]['address'])->toMatchArray(['street' => 'Main St, Flat 2', 'number' => '324']);

    $GLOBALS['openprovider_calls'] = [];
    $domain->getContactRegistrar()->setAddress1('Flat #2')->setAddress2('324 Main St');
    $adapter->registerDomain($domain);
    expect(openproviderCall('POST /customers')[1]['address'])->toMatchArray(['street' => 'Flat #2, Main St', 'number' => '324']);

    $domain->getContactRegistrar()->setAddress1('Rose Cottage')->setAddress2('High Street');
    expect(fn () => $adapter->registerDomain($domain))->toThrow(Registrar_Exception::class, 'house number');
});

test('a house number with a slash or hyphen part is the house number (CF-381, GitHub #118)', function (string $line1, string $street, string $number): void {
    $domain = openproviderDomain();
    $domain->getContactRegistrar()->setAddress1($line1);
    openproviderAdapter()->registerDomain($domain);

    expect(openproviderCall('POST /customers')[1]['address'])->toMatchArray(['street' => $street, 'number' => $number]);
})->with([
    'slash letter' => ['Via San Giovanni 29/C', 'Via San Giovanni', '29/C'],
    'range' => ['12-14 Main St', 'Main St', '12-14'],
    'range with letters' => ['12a-14b Main St', 'Main St', '12a-14b'],
    'slash number' => ['Calle Mayor 2/4', 'Calle Mayor', '2/4'],
    'plain' => ['12 Main St', 'Main St', '12'],
    'number last' => ['Hauptstr. 12', 'Hauptstr.', '12'],
    'letter' => ['12A Main St', 'Main St', '12A'],
    'comma after' => ['324, Main St', 'Main St', '324'],
    'No. before' => ['House No.324, Main St', 'House No., Main St', '324'],
    'hash before' => ['#324 Main St', '# Main St', '324'],
    'a number that stands alone wins' => ['Flat 3, 12 Main St', 'Flat 3, Main St', '12'],
]);

test('a lost registration reply or a duplicate checks the status of the registration for this order (CF-382, CF-903)', function (MockResponse|array $reply, string $error): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->id = 15;
    $row = ['id' => 42, 'status' => 'REQ', 'comments' => 'ClientFence order 15', 'domain' => ['name' => 'example', 'extension' => 'com']];
    $adapter = fn (array $rows) => openproviderAdapter(['POST /domains' => $reply, 'GET /domains' => ['results' => $rows]])->setOrder($order);

    expect($adapter([$row])->registerDomain(openproviderDomain()))->toBeNull()
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['POST /auth/login', 'POST /customers', 'POST /domains', 'GET /domains'])
        ->and(openproviderCall('POST /domains')[1])->toMatchArray(['comments' => 'ClientFence order 15']);

    expect(fn () => $adapter([array_replace($row, ['status' => 'FAI'])])->registerDomain(openproviderDomain()))
        ->toThrow(Registrar_Exception::class, 'Delete the failed request at Openprovider');
    foreach ([null, ['comments' => 'ClientFence order 1'], ['comments' => ''], ['status' => 'DEL'], ['domain' => ['name' => 'my-example', 'extension' => 'com']]] as $other) {
        expect(fn () => $adapter($other === null ? [] : [array_replace($row, $other)])->registerDomain(openproviderDomain()))->toThrow(Registrar_Exception::class, $error);
    }
})->with([
    'lost' => [new MockResponse('', ['error' => 'Idle timeout reached']), 'Could not reach Openprovider'],
    'duplicate' => [['code' => 346, 'desc' => 'Reseller cannot add duplicate domain'], 'duplicate domain'],
]);

test('a registration returns the status of the accepted request (CF-903)', function (string $status, ?bool $expected): void {
    $adapter = openproviderAdapter(['POST /domains' => ['status' => $status]]);
    if ($status === 'FAI') {
        expect(fn () => $adapter->registerDomain(openproviderDomain()))->toThrow(Registrar_Exception::class, 'Delete the failed request at Openprovider');
    } else {
        expect($adapter->registerDomain(openproviderDomain()))->toBe($expected);
    }
})->with([['REQ', null], ['SCH', null], ['PEN', null], ['ACT', true], ['FAI', null]]);

test('a refused registration is an error without an account lookup (CF-382)', function (): void {
    $adapter = openproviderAdapter(['POST /domains' => ['code' => 399, 'desc' => 'Insufficient balance']]);

    expect(fn () => $adapter->registerDomain(openproviderDomain()))->toThrow(Registrar_Exception::class, 'Insufficient balance')
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->not->toContain('GET /domains');
});

test('a .it company owner is sent with its VAT number; a person, a company without one or another extension is sent without (CF-383, GitHub #120)', function (): void {
    $adapter = openproviderAdapter();
    $domain = openproviderDomain('.it');
    $domain->getContactRegistrar()->setCompany('Rossi Srl')->setVatNumber(' IT01234567890 ');
    $adapter->registerDomain($domain);
    expect(openproviderCall('POST /customers')[1])->toMatchArray(['company_name' => 'Rossi Srl', 'vat' => 'IT01234567890']);

    $GLOBALS['openprovider_calls'] = [];
    $domain->getContactRegistrar()->setCompany('');
    $adapter->registerDomain($domain);
    expect(openproviderCall('POST /customers')[1])->not->toHaveKey('vat');

    $GLOBALS['openprovider_calls'] = [];
    $domain->getContactRegistrar()->setCompany('Rossi Srl')->setVatNumber('');
    $adapter->registerDomain($domain);
    expect(openproviderCall('POST /customers')[1])->not->toHaveKey('vat');

    $GLOBALS['openprovider_calls'] = [];
    $com = openproviderDomain('.com');
    $com->getContactRegistrar()->setCompany('Rossi Srl')->setVatNumber('IT01234567890');
    $adapter->registerDomain($com);
    expect(openproviderCall('POST /customers')[1])->not->toHaveKey('vat');
});

/** A contact change on example.com, whose owner handle AL000001-GB is Ann Lee of $company. */
function openproviderOwner(string $company = ''): Registrar_Adapter_Openprovider
{
    return openproviderAdapter(['POST /customers' => ['handle' => 'AL000099-GB'], 'GET /domains/42' => ['id' => 42, 'owner_handle' => 'AL000001-GB'],
        'GET /customers/AL000001-GB' => ['handle' => 'AL000001-GB', 'name' => ['first_name' => 'Ann', 'last_name' => 'Lee'], 'company_name' => $company]]);
}

test('a contact change keeps the owner handle and updates its details; admin, tech and billing that are the owner get the same handle (CF-384, CF-824, GitHub #121)', function (): void {
    $domain = openproviderDomain();
    $domain->getContactRegistrar()->setFirstName(' ann ')->setEmail('new@example.com')->setAddress1('7 New Road');
    openproviderOwner()->modifyContact($domain);

    expect(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['POST /auth/login', 'GET /domains', 'GET /domains/42', 'GET /customers/AL000001-GB', 'PUT /customers/AL000001-GB', 'PUT /domains/42'])
        ->and(openproviderCall('PUT /customers/AL000001-GB')[1])->toMatchArray(['email' => 'new@example.com'])
        ->and(openproviderCall('PUT /customers/AL000001-GB')[1]['address'])->toMatchArray(['street' => 'New Road', 'number' => '7'])
        ->and(openproviderCall('PUT /customers/AL000001-GB')[1])->not->toHaveKeys(['name', 'company_name'])
        ->and(openproviderCall('PUT /domains/42')[1])->toBe(['admin_handle' => 'AL000001-GB', 'tech_handle' => 'AL000001-GB', 'billing_handle' => 'AL000001-GB']);
});

test('a contact change keeps the registry\'s answers the order does not have, and a new answer replaces its own (CF-828)', function (string $tld, array $fields, array $stored, ?array $sent): void {
    $adapter = openproviderAdapter(['GET /domains' => ['results' => [['id' => 42, 'domain' => ['name' => 'example', 'extension' => substr($tld, 1)]]]],
        'GET /domains/42' => ['id' => 42, 'owner_handle' => 'AL000001-GB'],
        'GET /customers/AL000001-GB' => ['name' => ['first_name' => 'Ann', 'last_name' => 'Lee'], 'extension_additional_data' => $stored]]);
    $adapter->modifyContact(openproviderDomain($tld)->setFields($fields));

    expect(openproviderCall('GET /customers/AL000001-GB')[1])->toBe(['with_additional_data' => 'true'])
        ->and(openproviderCall('PUT /customers/AL000001-GB')[1]['extension_additional_data'] ?? null)->toBe($sent);
})->with(function (): array {
    $eu = fn (string $country): array => ['name' => 'eu', 'data' => ['country_of_citizenship' => $country]];
    $us = fn (string $category): array => ['name' => 'us', 'data' => ['nexus_category' => $category, 'applicant_purpose' => 'P1']];

    return [
        '.eu without an answer' => ['.eu', [], [$eu('DE')], [$eu('DE')]],
        '.eu with a new answer' => ['.eu', ['eu_citizenship' => 'FR'], [$eu('DE')], [$eu('FR')]],
        '.us without answers' => ['.us', [], [$us('C12')], [$us('C12')]],
        '.us with new answers, .eu kept' => ['.us', ['nexus_category' => 'C11', 'app_purpose' => 'P1'], [$eu('DE'), $us('C12')], [$eu('DE'), $us('C11')]],
        'nothing stored or answered' => ['.us', [], [], null],
    ];
});

test('a default contact keeps its handle until its details change (CF-824)', function (string $city, string $handle): void {
    $adapter = openproviderAdapter(['POST /customers' => ['handle' => 'AL000099-GB'], 'GET /domains/42' => ['id' => 42, 'owner_handle' => 'AL000001-GB', 'admin_handle' => 'DH000002-GB'],
        'GET /customers/AL000001-GB' => ['name' => ['first_name' => 'Ann', 'last_name' => 'Lee']],
        'GET /customers/DH000002-GB' => ['handle' => 'DH000002-GB', 'company_name' => 'Host Ltd', 'email' => 'domains@host.example', 'name' => ['first_name' => 'Sam', 'last_name' => 'Host', 'full_name' => 'Sam Host'],
            'phone' => ['country_code' => '+44', 'area_code' => '113', 'subscriber_number' => '4960000'],
            'address' => ['street' => 'Port Road', 'number' => '5', 'zipcode' => 'LS1 4AP', 'city' => $city, 'country' => 'GB']]]);
    $adapter->modifyContact(Tests\Helpers\withDefaultContact(openproviderDomain()));

    expect(openproviderCall('PUT /domains/42')[1])->toBe(['admin_handle' => $handle, 'tech_handle' => $handle, 'billing_handle' => $handle])
        ->and(in_array('POST /customers', array_column($GLOBALS['openprovider_calls'], 0), true))->toBe($handle === 'AL000099-GB');
})->with(['same' => ['Leeds', 'DH000002-GB'], 'changed' => ['York', 'AL000099-GB']]);

test('a new owner name or company is refused before anything changes (CF-384)', function (string $first, string $company): void {
    $domain = openproviderDomain();
    $domain->getContactRegistrar()->setFirstName($first)->setCompany($company);
    $adapter = openproviderOwner('Lee Ltd');

    expect(fn () => $adapter->modifyContact($domain))->toThrow(Registrar_Exception::class, 'owner change')
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['POST /auth/login', 'GET /domains', 'GET /domains/42', 'GET /customers/AL000001-GB']);
})->with([
    'name' => ['Bob', 'Lee Ltd'],
    'company' => ['Ann', 'Other Ltd'],
    'company removed' => ['Ann', ''],
]);

test('domain details, the transfer code, and a domain missing from the account', function (): void {
    $adapter = openproviderAdapter(['GET /domains/42' => ['creation_date' => '2024-01-02 10:00:00', 'expiration_date' => '2027-01-02 00:00:00', 'is_locked' => true,
        'renewal_date' => '2026-12-29 00:00:00', 'is_private_whois_enabled' => false, 'name_servers' => [['name' => 'NS1.EXAMPLE.NET', 'seq_nr' => 1], ['name' => 'ns2.example.net', 'seq_nr' => 2]]],
        'GET /domains/42/authcode' => ['auth_code' => 'Xy9#k', 'success' => true]]);
    $details = $adapter->getDomainDetails(openproviderDomain());

    expect(date('Y-m-d', $details->getRegistrationTime()))->toBe('2024-01-02')
        ->and(date('Y-m-d', $details->getExpirationTime()))->toBe('2026-12-29')
        ->and($details->getLocked())->toBeTrue()
        ->and($details->getPrivacyEnabled())->toBeFalse()
        ->and([$details->getNs1(), $details->getNs2()])->toBe(['ns1.example.net', 'ns2.example.net'])
        ->and($adapter->getEpp(openproviderDomain()))->toBe('Xy9#k');

    expect(fn () => openproviderAdapter(['GET /domains' => ['results' => []]])->unlock(openproviderDomain()))->toThrow(Registrar_Exception::class, 'not found');
});

test('the transfer code asks for the external code; an empty one is reset once and read again (CF-385, GitHub #124)', function (): void {
    $reads = 0;
    $adapter = openproviderAdapter(['GET /domains/42/authcode' => function () use (&$reads): array {
        return ['auth_code' => ++$reads === 1 ? '' : 'New#Code1'];
    }]);

    expect($adapter->getEpp(openproviderDomain()))->toBe('New#Code1')
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['POST /auth/login', 'GET /domains', 'GET /domains/42/authcode', 'POST /domains/42/authcode/reset', 'GET /domains/42/authcode'])
        ->and(openproviderCall('GET /domains/42/authcode')[1])->toBe(['auth_code_type' => 'external'])
        ->and(openproviderCall('POST /domains/42/authcode/reset')[1])->toBe(['id' => 42, 'auth_code_type' => 'external']);
});

test('the transfer code distinguishes emails from unsupported reads and resets', function (array $read, array $reset, bool $resetSent, string $expected): void {
    $adapter = openproviderAdapter(['GET /domains/42/authcode' => $read, 'POST /domains/42/authcode/reset' => $reset,
        'GET /domains' => ['results' => [['id' => 42, 'domain' => ['name' => 'example', 'extension' => 'uk']]]]]);

    expect($adapter->getEpp(openproviderDomain('.uk')))->toBe($expected)
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->toBe(array_merge(
            ['POST /auth/login', 'GET /domains', 'GET /domains/42/authcode'], $resetSent ? ['POST /domains/42/authcode/reset'] : [], isset($reset['success']) ? ['GET /domains/42/authcode'] : []
        ));
})->with([
    'cannot reset' => [['auth_code' => ''], ['code' => 338, 'desc' => 'Not supported'], true, ''],
    'read sent email' => [['code' => 393, 'desc' => 'Sent to owner'], [], false, Registrar_AdapterAbstract::EPP_EMAILED],
    'reset sent email' => [['code' => 319, 'desc' => 'Cannot be requested'], ['success' => true], true, Registrar_AdapterAbstract::EPP_EMAILED],
    'reset reports sent' => [['auth_code' => ''], ['code' => 393, 'desc' => 'Sent to owner'], true, Registrar_AdapterAbstract::EPP_EMAILED],
]);

test('a failed transfer code read is an error without a reset (CF-385)', function (): void {
    $adapter = openproviderAdapter(['GET /domains/42/authcode' => ['code' => 320, 'desc' => 'Domain is locked']]);

    expect(fn () => $adapter->getEpp(openproviderDomain()))->toThrow(Registrar_Exception::class, 'Domain is locked')
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->not->toContain('POST /domains/42/authcode/reset');
});

test('test mode uses the sandbox; a cancel requests auto-renewal off even if refused (CF-902)', function (): void {
    $adapter = openproviderAdapter(['PUT /domains/42' => fn () => count($GLOBALS['openprovider_calls']) === 2 ? ['code' => 327, 'desc' => 'Not active'] : []]);
    $adapter->enableTestMode();
    $adapter->enablePrivacyProtection(openproviderDomain());
    expect($GLOBALS['openprovider_calls'][0][2])->toStartWith('https://api.sandbox.openprovider.nl/v1/auth/login')
        ->and(openproviderCall('PUT /domains/42')[1])->toBe(['is_private_whois_enabled' => true]);

    $GLOBALS['openprovider_calls'] = [];
    expect($adapter->deleteDomain(openproviderDomain()))->toBeTrue()
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['GET /domains', 'PUT /domains/42'])
        ->and(openproviderCall('PUT /domains/42')[1])->toBe(['autorenew' => 'off']);
});

test('sync turns auto-renewal off only when the order is due by the registrar deadline (CF-902)', function (?string $due, string $autoRenew, bool $off): void {
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $order->expires_at = $due;
    $renewal = '2027-01-02 10:00:00';
    $adapter = openproviderAdapter(['GET /domains/42' => ['autorenew' => $autoRenew, 'renewal_date' => $renewal]])->setOrder($order);

    expect($adapter->getDomainDetails(openproviderDomain())->getExpirationTime())->toBe(strtotime($renewal))
        ->and(in_array('PUT /domains/42', array_column($GLOBALS['openprovider_calls'], 0), true))->toBe($off);
})->with([
    ['2027-01-02 10:00:00', 'default', true],
    ['2027-01-02 23:00:00', 'default', true],
    ['2027-01-03 09:00:00', 'on', false],
    ['2027-01-02 09:00:00', 'off', false],
    [null, 'default', false],
]);

test('the order form asks what the registry of .it, .es, .ca and .eu needs, for registrations and transfers (CF-828, GitHub #122)', function (string $tld, string $field, bool $required): void {
    foreach (['register', 'transfer'] as $action) {
        $fields = Registrar_Adapter_Openprovider::getDomainFields($tld, $action);
        expect(array_keys($fields))->toBe([$field])->and($fields[$field]['required'] ?? false)->toBe($required);
    }
})->with([['.it', 'it_reg_code', true], ['.es', 'es_id_number', true], ['.com.es', 'es_id_number', true], ['.nom.es', 'es_id_number', true],
    ['.org.es', 'es_id_number', true], ['.ca', 'ca_presence', true], ['.eu', 'eu_citizenship', false]]);

test('the answers go where Openprovider keeps them, on the client\'s owner handle or the domain (CF-828)', function (string $tld, array $fields, string $company, array $customer, ?array $domainData): void {
    $domain = Tests\Helpers\withDefaultContact(openproviderDomain($tld)->setFields($fields)->setEpp('code'));
    $domain->getContactRegistrar()->setCompany($company);
    foreach (['registerDomain' => 'POST /domains', 'transferDomain' => 'POST /domains/transfer'] as $action => $route) {
        $adapter = openproviderAdapter();
        $adapter->{$action}($domain);
        $sent = array_values(array_filter($GLOBALS['openprovider_calls'], fn (array $call) => $call[0] === 'POST /customers'));
        $data = array_map(fn (array $call): array => array_intersect_key($call[1], array_flip(['vat', 'additional_data', 'extension_additional_data'])), $sent);

        // .it and .es want a number of every contact, which only the client gives: no handle for the default contact.
        expect($data)->toBe(in_array($tld, ['.it', '.es'], true) ? [$customer] : [$customer, []])
            ->and(openproviderCall($route)[1]['additional_data'] ?? null)->toBe($domainData);
    }
})->with([
    '.it person' => ['.it', ['it_reg_code' => ' RSSMRA80A01H501U '], '', ['additional_data' => ['social_security_number' => 'RSSMRA80A01H501U']], null],
    '.it company without a VAT number in its profile' => ['.it', ['it_reg_code' => 'IT01234567890'], 'Rossi Srl', ['vat' => 'IT01234567890'], null],
    '.es person' => ['.es', ['es_id_number' => '12345678Z'], '', ['additional_data' => ['social_security_number' => '12345678Z']], null],
    '.es company' => ['.es', ['es_id_number' => 'B12345674'], 'Prueba SL', ['additional_data' => ['company_registration_number' => 'B12345674']], null],
    '.ca' => ['.ca', ['ca_presence' => 'CCT'], '', [], ['legal_type' => 'CCT']],
    '.eu citizen living outside the EU' => ['.eu', ['eu_citizenship' => 'DE'], '', ['extension_additional_data' => [['name' => 'eu', 'data' => ['country_of_citizenship' => 'DE']]]], null],
    '.eu without an answer' => ['.eu', [], '', [], null],
    'another extension' => ['.com', ['es_id_number' => ''], '', [], null],
]);

test('a renewal refused as too early keeps its code (CF-827)', function (): void {
    $adapter = openproviderAdapter(['POST /domains/42/renew' => ['code' => 19307, 'desc' => 'This domain can only be renewed within 28 days from its expiration.']]);

    expect(fn () => $adapter->renewDomain(openproviderDomain()))->toThrow(Registrar_Exception::class, 'within 28 days', Registrar_Adapter_Openprovider::TOO_EARLY);
});

test('the renewal of an expired domain says that it must be restored and until when; another inactive one keeps Openprovider\'s reason (CF-829)', function (array $info, string $error): void {
    $adapter = openproviderAdapter(['POST /domains/42/renew' => ['code' => 327, 'desc' => 'NOT active'], 'GET /domains/42' => ['id' => 42] + $info]);

    expect(fn () => $adapter->renewDomain(openproviderDomain()))->toThrow(Registrar_Exception::class, $error)
        ->and(array_column($GLOBALS['openprovider_calls'], 0))->not->toContain('POST /domains/42/restore');
})->with([
    'expired' => [['status' => 'DEL', 'restorable_until' => '2027-02-01 15:27:29'], 'example.com has expired and must be restored at Openprovider, for an extra fee, before it can be renewed. This is possible until 2027-02-01.'],
    'expired, no date' => [['status' => 'DEL', 'restorable_until' => ''], 'NOT active'],
    'not registered yet' => [['status' => 'REQ', 'restorable_until' => ''], 'NOT active'],
]);

test('an unpaid registrar deadline allows one soft-quarantine restore or tells staff what to do (CF-901)', function (string $status, int $years, ?string $error): void {
    $adapter = openproviderAdapter(['POST /domains/42/renew' => ['code' => 327, 'desc' => 'NOT active'], 'GET /domains/42' => [
        'status' => $status, 'soft_quarantine_expiry_date' => date('Y-m-d H:i:s', strtotime('+1 day')),
    ]]);
    $renew = fn () => $adapter->renewDomain(openproviderDomain()->setRegistrationPeriod($years));
    if ($error === null) {
        expect($renew())->toBeTrue()
            ->and(openproviderCall('POST /domains/42/restore')[1])->toBe(['id' => 42]);
    } else {
        expect($renew)->toThrow(Registrar_Exception::class, $error);
    }
    expect(array_slice(array_column($GLOBALS['openprovider_calls'], 0), 2))->toBe(
        $error === null ? ['POST /domains/42/renew', 'GET /domains/42', 'POST /domains/42/restore'] : ['POST /domains/42/renew', 'GET /domains/42']
    );
})->with([
    ['DEL', 1, null],
    ['DEL', 2, 'add the remaining years'],
    ['RRQ', 1, 'is being processed'],
]);

test('extensions that need registry answers are refused and not offered in the price list', function (): void {
    $extensions = ['dk', 'se', 'nu', 'pt', 'com.pt', 'com'];
    $price = ['create_price' => ['reseller' => ['price' => '10.00', 'currency' => 'EUR']]];
    $adapter = openproviderAdapter(['GET /tlds' => ['results' => array_map(fn (string $name) => ['name' => $name, 'prices' => $price], $extensions)]]);
    $tlds = array_map(fn (string $name) => '.' . $name, $extensions);

    foreach (array_slice($tlds, 0, -1) as $tld) {
        expect(fn () => $adapter->isDomainAvailable(openproviderDomain($tld)))->toThrow(Registrar_Exception::class, 'need registry details');
    }
    expect($GLOBALS['openprovider_calls'])->toBe([])
        ->and(array_keys($adapter->getTldPrices($tlds)['prices']))->toBe($tlds)
        ->and($adapter->getTldPrices()['prices'])->not->toBeEmpty()
        ->and(end($GLOBALS['openprovider_calls'])[2])->toContain('extensions=com&')->not->toContain('extensions=com.pt')->not->toContain('extensions=dk');
});

test('a TLD that Openprovider does not transfer has no transfer price', function (): void {
    $price = ['reseller' => ['currency' => 'USD', 'price' => 88]];
    $row = fn (string $name, array $more): array => ['name' => $name, 'prices' => ['create_price' => $price, 'transfer_price' => $price]] + $more;
    $adapter = openproviderAdapter(['GET /tlds' => ['results' => [$row('pk', ['transfer_available' => false]), $row('com', ['transfer_available' => true]), $row('net', [])]]]);

    expect(array_column($adapter->getTldPrices(['.pk', '.com', '.net'])['prices'], 'transfer'))->toBe([null, 88.0, 88.0]);
});

test('the order form asks the .us questions only, for registrations and transfers', function (): void {
    expect(array_keys(Registrar_Adapter_Openprovider::getDomainFields('.us')))->toBe(['nexus_category', 'app_purpose'])
        ->and(array_keys(Registrar_Adapter_Openprovider::getDomainFields('.us', 'transfer')))->toBe(['nexus_category', 'app_purpose'])
        ->and(Registrar_Adapter_Openprovider::getDomainFields('.com'))->toBe([]);
});

test('the price list discovers active names and fetches reseller prices one slice at a time', function (): void {
    $names = array_merge(['com'], array_map(fn (int $i): string => 't' . $i, range(1, 74)), ['ch']);
    $name = fn (string $tld): array => ['name' => $tld];
    $price = fn (float $usd, float $gbp): array => ['product' => ['currency' => 'USD', 'price' => $usd], 'reseller' => ['currency' => 'GBP', 'price' => $gbp]];
    $priced = fn (string $tld): array => ['name' => $tld, 'prices' => ['create_price' => $price(10.5, 9.7), 'renew_price' => $price(11.0, 10.15), 'transfer_price' => $price(10.5, 9.7)]];
    $ch = $priced('ch');
    // A slice with only a renewal price still reports the reseller currency.
    unset($ch['prices']['create_price'], $ch['prices']['transfer_price']);
    $first = array_slice($names, 0, 75);
    $batch = 'extensions=' . implode('&extensions=', $first);
    $adapter = openproviderAdapter(['GET /tlds' => fn (string $url): array => match (parse_url($url, PHP_URL_QUERY)) {
        'status=ACT&limit=1000&offset=0' => ['total' => 76, 'results' => array_map($name, array_slice($names, 0, 10))],
        'status=ACT&limit=1000&offset=10' => ['total' => 76, 'results' => array_map($name, array_slice($names, 10))],
        $batch . '&status=ACT&with_price=true&limit=75' => ['results' => array_map($priced, $first)],
        'extensions=ch&status=ACT&with_price=true&limit=75' => ['results' => [$ch, ['name' => 'xyz'], ['name' => 'abc', 'min_period' => 1, 'max_period' => 10, 'prices' => []]]],
    }]);

    $result = $adapter->getTldPrices();
    expect($result['currency'])->toBe('GBP')
        ->and(array_keys($result['prices']))->toBe(array_map(fn (string $tld): string => '.' . $tld, $first))
        ->and($result['prices']['.com'])->toBe(['register' => 9.7, 'renew' => 10.15, 'transfer' => 9.7, 'min_years' => 1])
        ->and($result['remaining'])->toBe(['.ch'])
        ->and($GLOBALS['openprovider_calls'])->toHaveCount(4);

    expect($adapter->getTldPrices($result['remaining']))->toBe(['currency' => 'GBP', 'prices' => ['.ch' => ['register' => null, 'renew' => 10.15, 'transfer' => null, 'min_years' => 1]], 'remaining' => []])
        ->and($GLOBALS['openprovider_calls'])->toHaveCount(5);
});

test('the registration cost is the account\'s own price, without a promotion (CF-822)', function (): void {
    $price = fn (float $amount): array => ['reseller' => ['currency' => 'USD', 'price' => $amount]];
    $tld = fn (string $name, array $prices, int $years = 1): array => ['name' => $name, 'min_period' => $years, 'prices' => $prices + ['renew_price' => $price(1.45)]];
    $adapter = openproviderAdapter(['GET /tlds' => ['results' => [
        $tld('com.es', ['create_price' => $price(2.23), 'reseller_price' => $price(1.45)]),
        $tld('org.es', ['create_price' => $price(4.43), 'reseller_price' => $price(0.99) + ['promotion_details' => ['non_promo_price' => $price(1.45)]]]),
        $tld('es', ['create_price' => $price(4.43)]),
        $tld('ai', ['create_price' => $price(218), 'reseller_price' => $price(200), 'renew_price' => $price(180)], 2),
    ]]]);

    expect(array_map(fn (array $costs): ?float => $costs['register'], $adapter->getTldPrices(['.com.es', '.org.es', '.es', '.ai'])['prices']))
        ->toBe(['.com.es' => 1.45, '.org.es' => 1.45, '.es' => 4.43, '.ai' => 110.0]);
});

test('the price list preserves the registration quote at a multi-year minimum', function (): void {
    $price = fn (int $amount): array => ['reseller' => ['currency' => 'USD', 'price' => $amount]];
    $adapter = openproviderAdapter(['GET /tlds' => ['results' => [[
        'name' => 'ai',
        'min_period' => 2,
        'prices' => ['create_price' => $price(218), 'renew_price' => $price(180), 'transfer_price' => $price(80)],
    ]]]]);

    expect($adapter->getTldPrices(['.ai'])['prices']['.ai'])->toBe(['register' => 128.0, 'renew' => 90.0, 'transfer' => 80.0, 'min_years' => 2]);
});

test('the price list keeps the longest term Openprovider sells, when it is a real one (CF-826)', function (): void {
    $row = fn (string $name, array $terms): array => ['name' => $name, 'prices' => ['create_price' => ['reseller' => ['currency' => 'EUR', 'price' => 5]]]] + $terms;
    $adapter = openproviderAdapter(['GET /tlds' => ['results' => [
        $row('nl', ['min_period' => 1, 'max_period' => 1]),
        $row('ai', ['min_period' => 2, 'max_period' => 2]),
        // Openprovider lists one TLD with a maximum below its minimum.
        $row('odd', ['min_period' => 3, 'max_period' => 1]),
        $row('none', ['min_period' => 1]),
    ]]]);

    expect(array_map(fn (array $costs): ?int => $costs['max_years'] ?? null, $adapter->getTldPrices(['.nl', '.ai', '.odd', '.none'])['prices']))
        ->toBe(['.nl' => 1, '.ai' => 2, '.odd' => null, '.none' => null]);
});

test('the transfer status reads the domain\'s status: ACT completed, FAI failed, REQ, SCH, PEN or anything else pending', function (string $code, string $status): void {
    $adapter = openproviderAdapter(['GET /domains/42' => ['id' => 42, 'status' => $code]]);

    expect($adapter->getTransferStatus(openproviderDomain()))->toBe(['status' => $status, 'message' => $code])
        ->and(openproviderCall('GET /domains')[1])->toMatchArray(['full_name' => 'example.com']);
})->with([
    'completed' => ['ACT', Registrar_TransferStatus::COMPLETED],
    'failed' => ['FAI', Registrar_TransferStatus::FAILED],
    'requested' => ['REQ', Registrar_TransferStatus::PENDING],
    'awaiting approval' => ['PEN', Registrar_TransferStatus::PENDING],
    'unknown' => ['XYZ', Registrar_TransferStatus::PENDING],
]);

test('with a default contact, admin, tech and billing get a second handle and the owner stays the client (CF-240)', function (): void {
    openproviderAdapter()->registerDomain(Tests\Helpers\withDefaultContact(openproviderDomain()));
    $customers = array_values(array_filter($GLOBALS['openprovider_calls'], fn (array $call) => $call[0] === 'POST /customers'));

    expect(array_map(fn (array $call) => $call[1]['email'], $customers))->toBe(['ann@example.com', 'domains@host.example'])
        ->and($customers[1][1]['company_name'])->toBe('Host Ltd')
        ->and($customers[1][1]['address'])->toMatchArray(['street' => 'Port Road', 'number' => '5', 'city' => 'Leeds'])
        ->and(openproviderCall('POST /domains')[1])->toHaveKeys(['owner_handle', 'admin_handle', 'tech_handle', 'billing_handle']);
});

test('the .us nexus answers go on the client\'s owner handle only, never on the default contact\'s (CF-240)', function (): void {
    openproviderAdapter()->registerDomain(Tests\Helpers\withDefaultContact(openproviderDomain('.us')->setFields(['nexus_category' => 'C11', 'app_purpose' => 'P1'])));
    $customers = array_values(array_filter($GLOBALS['openprovider_calls'], fn (array $call) => $call[0] === 'POST /customers'));

    expect($customers[0][1]['email'])->toBe('ann@example.com')
        ->and($customers[0][1]['extension_additional_data'])->toBe([['name' => 'us', 'data' => ['nexus_category' => 'C11', 'applicant_purpose' => 'P1']]])
        ->and($customers[1][1]['email'])->toBe('domains@host.example')
        ->and($customers[1][1])->not->toHaveKey('extension_additional_data');
});

/** An adapter with the application's cache, as the shop makes one for each name (CF-838). */
function openproviderSharing(Symfony\Component\Cache\Adapter\ArrayAdapter $cache, array $replies = [], string $password = 'secret-pw'): Registrar_Adapter_Openprovider
{
    $di = container();
    $di['cache'] = $cache;
    $calls = $GLOBALS['openprovider_calls'] ?? [];
    $adapter = openproviderAdapter($replies, $password);
    $GLOBALS['openprovider_calls'] = $calls;
    $adapter->getLog()->setDi($di);

    return $adapter;
}

test('adapters share one sign-in, stored encrypted, until the password or the test mode changes (CF-838)', function (): void {
    $GLOBALS['openprovider_calls'] = [];
    $cache = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $signIns = fn (): int => count(array_keys(array_column($GLOBALS['openprovider_calls'], 0), 'POST /auth/login', true));

    openproviderSharing($cache)->lock(openproviderDomain());
    openproviderSharing($cache)->lock(openproviderDomain());
    expect($signIns())->toBe(1)
        ->and(openproviderCall('PUT /domains/42')[3])->toBe('Authorization: Bearer tok-1')
        ->and($cache->getValues())->toHaveCount(1)
        ->and(serialize($cache->getValues()))->not->toContain('tok-1')->not->toContain('secret-pw');

    openproviderSharing($cache, password: 'new-pw')->lock(openproviderDomain());
    expect($signIns())->toBe(2);

    openproviderSharing($cache)->enableTestMode()->lock(openproviderDomain());
    expect($signIns())->toBe(3);

    // The connection test (Servicedomain registrar_test_connection) always signs in.
    $adapter = openproviderSharing($cache);
    $adapter->forgetSignIn();
    $adapter->lock(openproviderDomain());
    expect($signIns())->toBe(4);
});

test('a refused token is replaced and the call repeated exactly once (CF-838)', function (Closure $refusal): void {
    $GLOBALS['openprovider_calls'] = [];
    $cache = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    openproviderSharing($cache, ['POST /auth/login' => ['token' => 'tok-old']])->lock(openproviderDomain());

    $GLOBALS['openprovider_calls'] = [];
    $tries = 0;
    openproviderSharing($cache, ['POST /domains' => function () use (&$tries, $refusal) {
        return ++$tries === 1 ? $refusal() : ['id' => 43];
    }])->registerDomain(openproviderDomain());
    expect(array_map(fn (array $call): string => $call[0] . ' ' . $call[3], $GLOBALS['openprovider_calls']))->toBe([
        'POST /customers Authorization: Bearer tok-old', 'POST /domains Authorization: Bearer tok-old',
        'POST /auth/login ', 'POST /domains Authorization: Bearer tok-1',
    ]);

    $GLOBALS['openprovider_calls'] = [];
    expect(fn () => openproviderSharing($cache, ['POST /domains' => $refusal])->registerDomain(openproviderDomain()))
        ->toThrow(Registrar_Exception::class);
    expect(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['POST /customers', 'POST /domains', 'POST /auth/login', 'POST /domains']);
})->with([
    'code 196' => [fn (): array => ['code' => 196, 'desc' => 'Authentication/Authorization Failed']],
    'HTTP 401' => [fn (): MockResponse => new MockResponse('', ['http_code' => 401])],
]);

test('a refused sign-in is not kept (CF-838)', function (): void {
    $GLOBALS['openprovider_calls'] = [];
    $cache = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    expect(fn () => openproviderSharing($cache, ['POST /auth/login' => ['code' => 196, 'desc' => 'Authentication/Authorization Failed']])->lock(openproviderDomain()))
        ->toThrow(Registrar_Exception::class, 'Authorization Failed');
    expect(array_column($GLOBALS['openprovider_calls'], 0))->toBe(['POST /auth/login'])
        ->and(array_filter($cache->getValues()))->toBe([])
        ->and(openproviderSharing($cache)->lock(openproviderDomain()))->toBeTrue();
});
