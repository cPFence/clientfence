<?php

declare(strict_types=1);

/**
 * ClientFence (CF-467): the "Your card is safe with ..." box on the Payment methods page and the invoice page, for the
 * gateways where the client types the card on the provider's own page and ClientFence keeps only its token and label
 * (card type, last 4 digits, expiry). Stripe is not one: its card form is on our page (Stripe Elements); nor is Mollie, which
 * also saves PayPal and SEPA accounts. Each gateway's
 * security page link and card marks are its config "trust", saved on the gateway's page as its fee (GatewayFees.php).
 */

namespace ClientFence\Mod\Invoice;

final class CardTrust
{
    /** The gateways that get the box, by adapter code, with their provider's name. */
    public const PROVIDERS = ['PayTabs' => 'PayTabs', 'Eway' => 'eWAY'];

    /** The card marks staff can show (public/gateways/marks/<key>.svg). */
    public const MARKS = ['visa' => 'Visa', 'mastercard' => 'Mastercard', 'amex' => 'American Express', 'applepay' => 'Apple Pay'];

    /** The settings as saved from the gateway's page: {url: an http(s) URL or '', marks: known keys}. A bad URL is refused. */
    public static function clean(array $trust): array
    {
        $url = trim((string) ($trust['url'] ?? ''));
        if ($url !== '' && (filter_var($url, FILTER_VALIDATE_URL) === false || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true))) {
            throw new \ClientFence\InformationException('The security page link must be a web address that starts with http:// or https://.');
        }

        return ['url' => $url, 'marks' => array_values(array_intersect(array_keys(self::MARKS), array_filter((array) ($trust['marks'] ?? []), 'is_string')))];
    }

    /** The box for $gateway's clients: {name, url, marks: [{label, src}]}, or null for a gateway that gets none. */
    public static function of(\Pimple\Container $di, \Model_PayGateway $gateway): ?array
    {
        $name = self::PROVIDERS[(string) $gateway->gateway] ?? null;
        if ($name === null) {
            return null;
        }
        $trust = json_decode((string) $gateway->config, true)['trust'] ?? [];
        try {
            $trust = self::clean(is_array($trust) ? $trust : []);
        } catch (\ClientFence\InformationException) {
            $trust = ['url' => '', 'marks' => []];
        }
        $base = \ClientFence\Site::current($di)->url . 'public/gateways/marks/';

        return [
            'name' => $name,
            'url' => $trust['url'],
            'marks' => array_map(static fn (string $key): array => ['label' => self::MARKS[$key], 'src' => $base . $key . '.svg'], $trust['marks']),
        ];
    }
}
