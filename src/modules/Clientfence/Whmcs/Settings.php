<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence\Whmcs;

use Doctrine\DBAL\Connection;

/**
 * ClientFence: the WHMCS settings the import carries once, at the first money step (Money::batch()): how email is sent
 * (CF-415), the CAPTCHA (CF-415), and the display name and options of the PayPal Billing Agreements and PayTabs
 * gateways (CF-423). What cannot be read or has no match here is a warning that names what to set by hand; a secret is
 * never written into a warning. API credentials are never carried: staff enter them, and saving the gateway checks
 * them with the provider.
 */
final class Settings
{
    /**
     * WHMCS gateway options => the same option of this install's gateway (Payment_Adapter_PayPalAutoPay and
     * Payment_Adapter_PayTabs getConfig()). WHMCS's own "name" and "convertto" are carried for both.
     */
    private const GATEWAY_OPTIONS = [
        Money::AGREEMENT_GATEWAY => [
            'onetimepayment' => 'pay_once', 'onetimepaymentbillingagreement' => 'pay_saved', 'manualbillingagreementcreation' => 'save_only',
            '000checkout' => 'free_orders', 'prefillpaypalemail' => 'prefill_email', 'logoimg' => 'logo_url',
        ],
        'paytabs' => ['Endpoint' => 'region'],
    ];

    /** WHMCS yes/no options: ticked is "on", unticked empty or missing (off). */
    private const SWITCHES = ['onetimepayment', 'onetimepaymentbillingagreement', 'manualbillingagreementcreation', '000checkout', 'prefillpaypalemail'];

    /** PayTabs regions this install's gateway offers. */
    private const PAYTABS_REGIONS = ['ARE', 'SAU', 'OMN', 'JOR', 'EGY', 'IRQ', 'KWT', 'QAT', 'MAR', 'GLOBAL'];

    /** WHMCS CaptchaType => this install's CAPTCHA provider (both reCAPTCHA types use WHMCS's ReCAPTCHA keys). */
    private const CAPTCHAS = ['recaptcha' => 'recaptcha_v2', 'recaptchav3' => 'recaptcha_v3'];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param \Closure(string, array<string, mixed>): array<string, mixed> $config merges settings into a module's and returns the earlier ones (Run::mergeConfig())
     */
    public function __construct(
        private readonly Source $source,
        private readonly Connection $db,
        private readonly Map $map,
        private readonly ?Cipher $cipher,
        private readonly \Closure $config,
    ) {
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function apply(): void
    {
        if (!$this->source->hasTable('tblconfiguration')) {
            return;
        }
        $this->mail();
        $this->captcha();
        if ($this->source->hasTable('tblpaymentgateways')) {
            foreach (array_keys(self::GATEWAY_OPTIONS) as $module) {
                $this->gateway($module);
            }
        }
    }

    /** WHMCS 8+ keeps its mail setup in MailConfig (encrypted JSON: the mail module and its settings). */
    private function mail(): void
    {
        $stored = $this->setting('MailConfig');
        if ($stored === '') {
            // An older WHMCS: its SMTP settings are not read.
            if (strtolower($this->setting('MailType')) === 'smtp') {
                $this->warn('WHMCS sent email through an SMTP server: set it up under Settings > Email.');
            }

            return;
        }
        $mail = json_decode($stored, true);
        if (!is_array($mail)) {
            $plain = $this->cipher?->decrypt($stored);
            $mail = $plain === null ? null : json_decode($plain, true);
        }
        if (!is_array($mail)) {
            $this->warn(sprintf('How WHMCS sent email could not be read%s: set it up under Settings > Email.', $this->cipher === null ? ' (no WHMCS encryption key)' : ''));

            return;
        }
        $module = (string) ($mail['module'] ?? '');
        $smtp = is_array($mail['configuration'] ?? null) ? $mail['configuration'] : [];
        $host = trim((string) ($smtp['host'] ?? ''));
        $port = (int) ($smtp['port'] ?? 0);
        if ($module === 'PhpMail') {
            // PHP mail is how this install sends by default.
            return;
        }
        // Only a password sign-in: an OAuth one (auth_type other than "plain") has no match here.
        $auth = strtolower(trim((string) ($smtp['auth_type'] ?? '')));
        if ($module !== 'SmtpMail' || !in_array($auth, ['', 'plain'], true) || preg_match('/\A[A-Za-z0-9.-]+\z/', $host) !== 1 || $port < 1 || $port > 65535) {
            $this->warn(sprintf('WHMCS sent email through "%s", which was not carried over: set it up under Settings > Email.', mb_substr($module === '' ? 'unknown' : $module, 0, 50)));

            return;
        }
        // The connection's encryption (WHMCS "secure") is chosen by the port: TLS on 465, STARTTLS when offered.
        ($this->config)('mod_email', [
            'mailer' => 'smtp', 'smtp_host' => $host, 'smtp_port' => (string) $port,
            'smtp_username' => trim((string) ($smtp['username'] ?? '')), 'smtp_password' => (string) ($smtp['password'] ?? ''),
        ]);
    }

    private function captcha(): void
    {
        // CaptchaSetting: "on", "offloggedin" (this install never asks a signed-in client), or off.
        if (!in_array(strtolower($this->setting('CaptchaSetting')), ['on', 'offloggedin'], true)) {
            return;
        }
        $type = strtolower($this->setting('CaptchaType'));
        $provider = self::CAPTCHAS[$type] ?? null;
        if ($provider === null) {
            $this->warn(sprintf('WHMCS used its "%s" CAPTCHA, which was not carried over: choose a CAPTCHA under Settings > Antispam.', mb_substr($type === '' ? 'default' : $type, 0, 50)));

            return;
        }
        // A CAPTCHA already switched on here keeps its own provider and keys.
        if (!empty(($this->config)('mod_antispam', [])['captcha_enabled'])) {
            $this->warn('WHMCS\'s reCAPTCHA keys were not copied: this site already has a CAPTCHA switched on.');

            return;
        }
        $public = $this->read($this->setting('ReCAPTCHAPublicKey'));
        $private = $this->read($this->setting('ReCAPTCHAPrivateKey'));
        if ($public === null || $public === '' || $private === null || $private === '') {
            $this->warn(sprintf('The WHMCS reCAPTCHA keys could not be read%s: enter them under Settings > Antispam.', $this->cipher === null ? ' (no WHMCS encryption key)' : ''));

            return;
        }
        // Not switched on: the keys work only on the domains registered for them, so on another host every sign-in would be refused.
        ($this->config)('mod_antispam', ['captcha_provider' => $provider, 'captcha_recaptcha_publickey' => $public, 'captcha_recaptcha_privatekey' => $private]);
        $this->warn('The WHMCS reCAPTCHA keys were copied but CAPTCHA was not switched on: check that the keys cover this site\'s domain, then switch it on under Settings > Antispam.');
    }

    /** A WHMCS gateway's display name and the options that mean the same here, onto this install's gateway. */
    private function gateway(string $module): void
    {
        $whmcs = $this->source->rows('SELECT setting, value FROM tblpaymentgateways WHERE gateway = ?', [$module]);
        if ($whmcs === []) {
            return;
        }
        $id = Money::gatewayId($this->db, $this->map, $module, $this->warn(...));
        $row = $id === null ? false : $this->db->fetchAssociative('SELECT name, config FROM pay_gateway WHERE id = ?', [$id]);
        if ($row === false) {
            return;
        }
        $values = array_column($whmcs, 'value', 'setting');
        $unread = [];
        $value = function (string $setting) use ($values, &$unread): ?string {
            $read = $this->read((string) ($values[$setting] ?? ''));
            if ($read === null) {
                $unread[] = $setting;
            }

            return $read;
        };
        $options = [];
        foreach (self::GATEWAY_OPTIONS[$module] as $setting => $option) {
            $read = $value($setting);
            $options[$option] = match (true) {
                $read === null => null,
                in_array($setting, self::SWITCHES, true) => in_array(strtolower($read), ['on', '1', 'yes'], true) ? '1' : '0',
                $option === 'region' => in_array($read, self::PAYTABS_REGIONS, true) ? $read : null,
                default => $read,
            };
        }
        // Convert To For Processing: a WHMCS currency id, carried when this install has the currency.
        $currency = (int) $value('convertto');
        $code = $currency > 0 ? strtoupper(trim((string) $this->source->value('SELECT code FROM tblcurrencies WHERE id = ?', [$currency]))) : '';
        $options['convert_to'] = $code !== '' && $this->db->fetchOne('SELECT 1 FROM currency WHERE code = ?', [$code]) !== false ? $code : null;
        $name = mb_substr(trim((string) $value('name')), 0, 255);
        $config = json_decode((string) ($row['config'] ?? ''), true);
        $this->db->update('pay_gateway', [
            'name' => $name === '' ? $row['name'] : $name,
            'config' => json_encode(array_replace(is_array($config) ? $config : [], array_filter($options, static fn (?string $v): bool => $v !== null)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ], ['id' => $id]);
        $label = $name === '' ? $module : $name;
        if ($unread !== []) {
            $this->warn(sprintf('Payment gateway "%s": some WHMCS options could not be read%s (%s); check them on its settings page.', $label, $this->cipher === null ? ' (no WHMCS encryption key)' : '', implode(', ', $unread)));
        }
        $this->warn(sprintf('Payment gateway "%s": its name and options came from WHMCS; enter its API details on its settings page (Payment Gateways) before turning it on.', $label));
    }

    /** A tblconfiguration value ('' when none). */
    private function setting(string $name): string
    {
        return trim((string) $this->source->value('SELECT value FROM tblconfiguration WHERE setting = ?', [$name]));
    }

    /** A WHMCS setting as stored: WHMCS 9.1 encrypts some ("<hex IV>.<hex data>"); null when it cannot be read. */
    private function read(string $value): ?string
    {
        return preg_match('/\A[0-9a-f]{32}\.[0-9a-f]+\z/', $value) === 1 ? $this->cipher?->decrypt($value) : $value;
    }

    private function warn(string $message): void
    {
        $this->warnings[] = $message;
    }
}
