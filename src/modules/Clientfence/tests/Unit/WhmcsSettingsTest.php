<?php

declare(strict_types=1);

/**
 * ClientFence: the WHMCS settings the import carries once (Whmcs/Settings.php): how email is sent and the reCAPTCHA
 * (CF-415), and the PayPal Billing Agreements and PayTabs gateways' names and options (CF-423). What cannot be read is a
 * warning that names what to set by hand, never with a secret in it. In-memory SQLite for WHMCS and ClientFence.
 */

use ClientFence\Mod\Clientfence\Whmcs\Cipher;
use ClientFence\Mod\Clientfence\Whmcs\Map;
use ClientFence\Mod\Clientfence\Whmcs\Settings;
use ClientFence\Mod\Clientfence\Whmcs\Source;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/** A value as WHMCS 9.1 encrypts some settings: "<hex IV>.<hex data>". */
function whmcsSettingsSealed(string $key, string $text): string
{
    $iv = str_repeat("\x07", 16);

    return bin2hex($iv) . '.' . bin2hex((string) openssl_encrypt($text, 'aes-256-cbc', substr(hash('sha256', $key), 0, 32), OPENSSL_RAW_DATA, $iv));
}

/**
 * @param array<string, string> $configuration tblconfiguration
 *
 * @return array{0: Connection, 1: array<string, array<string, mixed>>, 2: list<string>}
 */
function whmcsSettingsRun(array $configuration, ?Cipher $cipher, array $config = []): array
{
    $whmcs = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $whmcs->executeStatement('CREATE TABLE tblconfiguration (setting TEXT, value TEXT)');
    $whmcs->executeStatement('CREATE TABLE tblpaymentgateways (gateway TEXT, setting TEXT, value TEXT)');
    $whmcs->executeStatement('CREATE TABLE tblcurrencies (id INTEGER PRIMARY KEY, code TEXT)');
    foreach ($configuration as $setting => $value) {
        $whmcs->insert('tblconfiguration', ['setting' => $setting, 'value' => $value]);
    }
    $whmcs->insert('tblcurrencies', ['id' => 3, 'code' => 'EGP']);
    foreach ([
        'lcwsoftpaypalbillingagreements' => [
            'name' => 'PayPal', 'onetimepayment' => '', 'onetimepaymentbillingagreement' => 'on', 'manualbillingagreementcreation' => 'on',
            '000checkout' => 'on', 'logoimg' => 'https://example.test/logo.png', 'apiusername' => 'api-user', 'apipassword' => 'api-pass', 'convertto' => '',
        ],
        'paytabs' => ['name' => 'Credit, Debit Card or ApplePay', 'Endpoint' => 'EGY', 'MerchantId' => '123', 'MerchantKey' => 'server-key', 'alt_currency' => 'USD', 'convertto' => '3'],
    ] as $gateway => $values) {
        foreach ($values as $setting => $value) {
            $whmcs->insert('tblpaymentgateways', ['gateway' => $gateway, 'setting' => $setting, 'value' => $value]);
        }
    }

    $target = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $target->executeStatement('CREATE TABLE ' . Map::TABLE . ' (source TEXT, entity TEXT, source_id TEXT, target_id INTEGER, created_at TEXT, PRIMARY KEY (source, entity, source_id))');
    $target->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, gateway TEXT, name TEXT, config TEXT)');
    $target->executeStatement('CREATE TABLE currency (code TEXT PRIMARY KEY)');
    $target->insert('currency', ['code' => 'USD']);
    $target->insert('currency', ['code' => 'EGP']);
    $target->insert('pay_gateway', ['id' => 3, 'gateway' => 'PayPalAutoPay', 'name' => 'PayPal Auto-Pay', 'config' => null]);
    $target->insert('pay_gateway', ['id' => 4, 'gateway' => 'PayTabs', 'name' => 'PayTabs', 'config' => '{"region":"ARE","server_key":"kept"}']);

    $settings = new Settings(new Source($whmcs), $target, new Map($target), $cipher, static function (string $ext, array $changes) use (&$config): array {
        $before = $config[$ext] ?? [];
        if ($changes !== []) {
            $config[$ext] = array_replace($before, $changes);
        }

        return $before;
    });
    $settings->apply();

    return [$target, $config, $settings->warnings()];
}

test('the SMTP setup, the reCAPTCHA and the gateways\' names and options come from WHMCS; no secret is in a warning', function (): void {
    $cipher = Cipher::withKey('whmcs-key');
    [$target, $config, $warnings] = whmcsSettingsRun([
        'MailType' => 'mail',
        'MailConfig' => $cipher->encrypt((string) json_encode(['module' => 'SmtpMail', 'configuration' => ['host' => 'mail.example.test', 'port' => '587', 'secure' => 'tls', 'username' => 'billing@example.test', 'password' => 'smtp-pass']]), 'iv'),
        'CaptchaSetting' => 'offloggedin', 'CaptchaType' => 'recaptcha',
        'ReCAPTCHAPublicKey' => '6Lc-public', 'ReCAPTCHAPrivateKey' => whmcsSettingsSealed('whmcs-key', '6Lc-private'),
    ], $cipher);
    $gateway = fn (int $id): array => [$target->fetchOne('SELECT name FROM pay_gateway WHERE id = ?', [$id]), json_decode((string) $target->fetchOne('SELECT config FROM pay_gateway WHERE id = ?', [$id]), true)];

    expect($config['mod_email'])->toBe(['mailer' => 'smtp', 'smtp_host' => 'mail.example.test', 'smtp_port' => '587', 'smtp_username' => 'billing@example.test', 'smtp_password' => 'smtp-pass'])
        ->and($config['mod_antispam'])->toBe(['captcha_provider' => 'recaptcha_v2', 'captcha_recaptcha_publickey' => '6Lc-public', 'captcha_recaptcha_privatekey' => '6Lc-private'])
        // The API details stay for staff to enter; an empty WHMCS switch is off.
        ->and($gateway(3))->toEqual(['PayPal', ['pay_once' => '0', 'pay_saved' => '1', 'save_only' => '1', 'free_orders' => '1', 'prefill_email' => '0', 'logo_url' => 'https://example.test/logo.png']])
        ->and($gateway(4))->toEqual(['Credit, Debit Card or ApplePay', ['region' => 'EGY', 'server_key' => 'kept', 'convert_to' => 'EGP']])
        // CAPTCHA stays as it was here: the keys may not cover this site's domain.
        ->and($warnings)->toBe([
            'The WHMCS reCAPTCHA keys were copied but CAPTCHA was not switched on: check that the keys cover this site\'s domain, then switch it on under Settings > Antispam.',
            'Payment gateway "PayPal": its name and options came from WHMCS; enter its API details on its settings page (Payment Gateways) before turning it on.',
            'Payment gateway "Credit, Debit Card or ApplePay": its name and options came from WHMCS; enter its API details on its settings page (Payment Gateways) before turning it on.',
        ]);
});

test('a CAPTCHA already switched on here keeps its own provider and keys', function (): void {
    $cipher = Cipher::withKey('whmcs-key');
    [, $config, $warnings] = whmcsSettingsRun([
        'CaptchaSetting' => 'on', 'CaptchaType' => 'recaptcha',
        'ReCAPTCHAPublicKey' => '6Lc-public', 'ReCAPTCHAPrivateKey' => whmcsSettingsSealed('whmcs-key', '6Lc-private'),
    ], $cipher, ['mod_antispam' => ['captcha_enabled' => '1', 'captcha_provider' => 'turnstile']]);

    expect($config['mod_antispam'])->toBe(['captcha_enabled' => '1', 'captcha_provider' => 'turnstile'])
        ->and($warnings[0])->toBe('WHMCS\'s reCAPTCHA keys were not copied: this site already has a CAPTCHA switched on.');
});

test('what cannot be read or has no match here is a warning, and nothing is guessed', function (?Cipher $cipher, string $captcha, string $expected, string $auth = 'plain'): void {
    [, $config, $warnings] = whmcsSettingsRun([
        'MailConfig' => Cipher::withKey('whmcs-key')->encrypt('{"module":"SmtpMail","configuration":{"host":"mail.example.test","port":"587","auth_type":"' . $auth . '","password":"smtp-pass"}}', 'iv'),
        'CaptchaSetting' => 'on', 'CaptchaType' => $captcha,
        'ReCAPTCHAPublicKey' => '6Lc-public', 'ReCAPTCHAPrivateKey' => whmcsSettingsSealed('whmcs-key', '6Lc-private'),
    ], $cipher);

    expect($config)->toBe([])
        ->and($warnings)->toContain($expected)
        ->and(implode(' ', $warnings))->not->toContain('smtp-pass')->not->toContain('6Lc-private');
})->with([
    'no encryption key' => [null, 'recaptcha', 'The WHMCS reCAPTCHA keys could not be read (no WHMCS encryption key): enter them under Settings > Antispam.'],
    'another key' => [Cipher::withKey('other-key'), 'recaptcha', 'How WHMCS sent email could not be read: set it up under Settings > Email.'],
    'an invisible reCAPTCHA' => [null, 'invisible', 'WHMCS used its "invisible" CAPTCHA, which was not carried over: choose a CAPTCHA under Settings > Antispam.'],
    'an OAuth mail sign-in' => [Cipher::withKey('whmcs-key'), 'invisible', 'WHMCS sent email through "SmtpMail", which was not carried over: set it up under Settings > Email.', 'oauth2'],
]);
