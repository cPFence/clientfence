<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence;

/**
 * What ClientFence Pro adds to five staff lists, shown there greyed out with a Pro label
 * (mod_clientfence_pro_choices.html.twig). Each constant is code => name shown; the names are not translated.
 */
class ProChoices
{
    public const PANELS = [
        'TwentyI' => '20i',
        'AaPanel' => 'aaPanel',
        'AdminBolt' => 'AdminBolt',
        'ApisCP' => 'ApisCP',
        'Froxlor' => 'Froxlor',
        'InterWorx' => 'InterWorx',
        'ISPConfig' => 'ISPConfig',
        'Ispmanager' => 'ispmanager',
        'KeyHelp' => 'KeyHelp',
        'LiveConfig' => 'LiveConfig',
        'PanelAlpha' => 'PanelAlpha',
        'SolidCP' => 'SolidCP',
        'SPanel' => 'SPanel',
        'Virtualmin' => 'Virtualmin',
        'Webuzo' => 'Webuzo',
    ];

    public const GATEWAYS = [
        'TwoCheckout' => '2Checkout',
        'Adyen' => 'Adyen',
        'AuthorizeNet' => 'Authorize.net',
        'Barion' => 'Barion',
        'Billplz' => 'Billplz',
        'BitPay' => 'BitPay',
        'Bkash' => 'bKash',
        'Blockonomics' => 'Blockonomics',
        'Braintree' => 'Braintree',
        'BtcPay' => 'BTCPay Server',
        'Cashfree' => 'Cashfree',
        'CheckoutCom' => 'Checkout.com',
        'CoinGate' => 'CoinGate',
        'CoinPayments' => 'CoinPayments',
        'Duitku' => 'Duitku',
        'FastSpring' => 'FastSpring',
        'Flutterwave' => 'Flutterwave',
        'Ifthenpay' => 'Ifthenpay',
        'Iyzico' => 'iyzico',
        'Kashier' => 'Kashier',
        'MercadoPago' => 'Mercado Pago',
        'Midtrans' => 'Midtrans',
        'Moneris' => 'Moneris',
        'MyFatoorah' => 'MyFatoorah',
        'Nexi' => 'Nexi Checkout',
        'Omise' => 'Omise',
        'PagBank' => 'PagBank (PagSeguro)',
        'PayFast' => 'PayFast',
        'Paymob' => 'Paymob',
        'PayMongo' => 'PayMongo',
        'Paynl' => 'Pay.nl',
        'Payrexx' => 'Payrexx',
        'Paysera' => 'Paysera',
        'Paystack' => 'Paystack',
        'PayTR' => 'PayTR',
        'PayuLatam' => 'PayU Latam',
        'Pesapal' => 'Pesapal',
        'Przelewy24' => 'Przelewy24',
        'Razorpay' => 'Razorpay',
        'Revolut' => 'Revolut',
        'Skrill' => 'Skrill',
        'Square' => 'Square',
        'SslCommerz' => 'SSLCommerz',
        'Viva' => 'Viva.com',
        'Wallee' => 'wallee / PostFinance Checkout',
        'Transbank' => 'Webpay Plus (Transbank)',
        'Xendit' => 'Xendit',
    ];

    public const REGISTRARS = [
        'Route53domains' => 'Amazon Route 53 Domains',
        'Ascio' => 'Ascio',
        'Crazydomains' => 'Crazy Domains',
        'Domainnameapi' => 'DomainNameAPI',
        'Dondominio' => 'DonDominio',
        'Eurodns' => 'EuroDNS',
        'Gandi' => 'Gandi',
        'Godaddy' => 'GoDaddy',
        'Internetx' => 'InterNetX (AutoDNS)',
        'Joker' => 'Joker.com',
        'Metunic' => 'METUnic',
        'Mijnhost' => 'mijn.host',
        'Namecom' => 'Name.com',
        'Nameisp' => 'NameISP',
        'Netim' => 'Netim',
        'Netistrar' => 'Netistrar',
        'Onlinenic' => 'OnlineNIC',
        'Oxxa' => 'Oxxa',
        'Resellercamp' => 'ResellerCamp',
        'Tppwholesale' => 'TPP Wholesale',
        'Transip' => 'TransIP',
        'Webnic' => 'WebNIC',
    ];

    public const PRODUCT_TYPES = [
        'cloudstorage' => 'Cloud storage',
        'dedicated' => 'Dedicated servers',
        'licensereseller' => 'License reseller',
        'vps' => 'VPS',
    ];

    public const DNS_PROVIDERS = [
        'route53' => 'Amazon Route 53',
        'bunny' => 'Bunny DNS',
    ];

    /**
     * The names of one list this site does not have, for Super Administrators while no Pro key is saved; else none.
     *
     * @return array<string, string>
     */
    public static function missing(\Pimple\Container $di, Pro $pro, string $list): array
    {
        if (!Setup::allowed($di) || $pro->key() !== null) {
            return [];
        }
        $adapters = static fn (string $dir): array => $di['mod_service']('extension')->getModuleAdapterFiles($dir);
        [$choices, $have] = match ($list) {
            'panels' => [self::PANELS, $adapters('Server/Manager')],
            'gateways' => [self::GATEWAYS, $adapters('Payment/Adapter')],
            'registrars' => [self::REGISTRARS, $adapters('Registrar/Adapter')],
            'product_types' => [self::PRODUCT_TYPES, $di['mod_service']('product')->getTypes()],
            'dns_providers' => [self::DNS_PROVIDERS, $di['mod_service']('servicednshosting')->getProviderNames()],
            // ClientFence core patch (CF-1063): the scheduled cancellation list also shows the disabled staff action.
            'orders' => [['stop_cancellation' => 'Stop'], []],
            'invoices' => [['renewal_reminders' => 'Renewal Reminders'], []],
            'order_terms' => [['terms_agreement' => 'Terms agreement'], []],
            'ticket_reply' => [['reply_status' => 'Ticket reply options'], []],
            default => [[], []],
        };

        return array_diff_ukey($choices, $have, strcasecmp(...));
    }
}
