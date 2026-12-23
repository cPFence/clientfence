<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence\Hostfact;

use ClientFence\InformationException;
use ClientFence\Mod\Clientfence\Whmcs\Snapshot as Base;
use Doctrine\DBAL\Connection;

/** HostFact's API records in the private SQLite snapshot the WHMCS import reads. */
final class Snapshot extends Base
{
    public const NAME = 'HostFact';
    public const STATE = 'hostfact_fetch';
    public const STEP = 'hostfact';
    public const FILE = 'hostfact-import.sqlite';

    public const STEPS = [
        'setup' => 'Currencies',
        'products' => 'Products and domain prices',
        'clients' => 'Clients',
        'subscriptions' => 'Subscriptions',
        'hosting' => 'Hosting',
        'domains' => 'Domains',
        'invoices' => 'Invoices',
    ];

    private const CONTROLLERS = ['products' => 'product', 'clients' => 'debtor', 'subscriptions' => 'subscription', 'hosting' => 'hosting', 'domains' => 'domain', 'invoices' => 'invoice'];
    private const PERIODS = ['' => 0, 'm' => 1, 'k' => 3, 'h' => 6, 'j' => 12, 't' => 24];
    private const HOSTING_STATUSES = [-1 => 'Pending', 1 => 'Pending', 3 => 'Pending', 4 => 'Active', 5 => 'Suspended', 7 => 'Pending', 9 => 'Terminated'];
    private const DOMAIN_STATUSES = [-1 => 'Pending', 1 => 'Pending', 3 => 'Pending Registration', 4 => 'Active', 5 => 'Expired', 6 => 'Pending', 7 => 'Pending', 8 => 'Cancelled', 9 => 'Cancelled'];
    private const INVOICE_STATUSES = [0 => 'Draft', 1 => 'Unpaid', 2 => 'Unpaid', 3 => 'Unpaid', 4 => 'Paid', 9 => 'Cancelled'];
    private const GATEWAYS = ['wire' => 'banktransfer', 'auth' => 'directdebit', 'paypal' => 'paypal', 'ideal' => 'ideal', 'other' => 'other'];

    /** @return array<string, mixed> */
    public static function fetch(\Pimple\Container $di, string $url, #[\SensitiveParameter] string $key, float $seconds = 0.0, bool $restart = false): array
    {
        return self::read($di, static fn (Connection $db): self => new self(new Api($di, $url, $key), $db, $di['em']->getConnection()), $seconds, $restart);
    }

    private function __construct(private readonly Api $api, Connection $db, private readonly Connection $target)
    {
        parent::__construct($db);
    }

    /** @return array{0: ?int, 1: int} next offset and rows read */
    protected function page(string $step, int $offset): array
    {
        if ($step === 'setup') {
            return [null, $this->setup()];
        }
        $controller = self::CONTROLLERS[$step];
        [$rows, $total] = match ($step) {
            'clients' => $this->detailPage($controller, $offset, 5),
            'invoices' => $this->detailPage($controller, $offset, 10),
            default => $this->api->page($controller, $offset),
        };
        foreach ($rows as $row) {
            match ($step) {
                'products' => $this->product($row),
                'clients' => $this->client($this->api->one('debtor', (int) $row['Identifier']) + $row),
                'subscriptions' => $this->subscription($row),
                'hosting' => $this->hosting($row),
                'domains' => $this->domain($row),
                'invoices' => $this->invoice(isset($row['InvoiceLines']) ? $row : $this->api->one('invoice', (int) $row['Identifier']) + $row),
                default => throw new \LogicException('Unknown step ' . $step),
            };
        }
        $next = $offset + count($rows);

        return [$next >= $total ? null : $next, count($rows)];
    }

    /** @return array{0: list<array<string, mixed>>, 1: int} */
    private function detailPage(string $controller, int $offset, int $size): array
    {
        $key = ['kind' => $controller, 'uuid' => (string) $offset];
        $saved = $this->db->fetchAssociative('SELECT value, extra FROM snapshot_lookup WHERE kind = ? AND uuid = ?', array_values($key));
        if ($saved !== false) {
            $this->db->delete('snapshot_lookup', $key);

            return [json_decode($saved['value'], true, flags: JSON_THROW_ON_ERROR), (int) $saved['extra']];
        }
        [$rows, $total] = $this->api->page($controller, $offset);
        $pages = array_chunk($rows, $size);
        // Keep the rest of the API page so a time slice only waits for a few show calls.
        foreach (array_slice($pages, 1) as $i => $page) {
            $this->lookup($controller, (string) ($offset + ($i + 1) * $size), json_encode($page, JSON_THROW_ON_ERROR), (string) $total);
        }

        return [$pages[0] ?? [], $total];
    }

    private function setup(): int
    {
        $currency = $this->target->fetchAssociative('SELECT code, format_pattern, fraction_digits FROM currency WHERE is_default = 1');
        if ($currency === false) {
            throw new InformationException('Set a default currency before reading HostFact.');
        }
        [$prefix, $suffix] = explode('{amount}', ($currency['format_pattern'] ?? '') ?: '{amount}', 2);
        $this->db->insert('tblcurrencies', [
            'id' => 1, 'code' => $currency['code'], 'prefix' => $prefix, 'suffix' => $suffix,
            'format' => $currency['fraction_digits'] !== null && (int) $currency['fraction_digits'] === 0 ? 4 : 1,
            'rate' => 1.0, '"default"' => 1,
        ]);
        $this->db->insert('tblconfiguration', ['setting' => 'Version', 'value' => '8.0.0 (HostFact)']);
        $this->db->insert('tblconfiguration', ['setting' => 'SequentialInvoiceNumbering', 'value' => 'on']);
        $this->warn(__trans('HostFact gives no currency. All amounts are imported in the default currency, :currency.', [':currency' => $currency['code']]));

        return 1;
    }

    private function debtorCountry(int $id): ?string
    {
        $country = $this->db->fetchOne('SELECT country FROM tblclients WHERE id = ?', [$id]);
        if ($country !== false) {
            return (string) $country;
        }

        $skipped = $this->value('missing_debtor', (string) $id);
        if ($skipped === null) {
            try {
                $debtor = $this->api->one('debtor', $id);
            } catch (InformationException $e) {
                if ($e->getCode() !== Api::DEBTOR_NOT_FOUND) {
                    throw $e;
                }
                $debtor = null;
            }
            if ($debtor !== null) {
                return $this->client($debtor + ['Identifier' => $id]);
            }
        }
        $this->lookup('missing_debtor', (string) $id, (string) ((int) $skipped + 1));

        return null;
    }

    /** @param array<string, mixed> $c */
    private function client(array $c): string
    {
        $id = (int) $c['Identifier'];
        $created = (string) $c['Created'];
        $country = strtoupper((string) ($c['Country'] ?? ''));
        $language = ($c['DefaultLanguage'] ?? '') === 'en_EN' ? 'english' : (string) ($c['DefaultLanguage'] ?? '');
        $active = ($c['ActiveLogin'] ?? '') === 'yes';
        $email = array_map('trim', explode(';', (string) ($c['EmailAddress'] ?? ''), 2));
        if (!empty($email[1])) {
            $this->warn(__trans('HostFact debtor :debtor has several email addresses. Only the first was imported.', [':debtor' => $c['DebtorCode']]));
        }
        $groups = array_values($c['Groups'] ?? []);
        foreach ($groups as $group) {
            $this->db->executeStatement('INSERT INTO tblclientgroups (id, groupname) VALUES (?, ?) ON CONFLICT(id) DO NOTHING', [(int) $group['id'], $group['GroupName']]);
        }
        if (count($groups) > 1) {
            $this->warn(__trans('HostFact debtor :debtor belongs to several groups. Only the first membership was imported.', [':debtor' => $c['DebtorCode']]));
        }
        $phone = trim((string) ($c['PhoneNumber'] ?? ''));
        $mobile = trim((string) ($c['MobileNumber'] ?? ''));
        $notes = [];
        foreach ([
            __trans('Debtor code') => (string) $c['DebtorCode'],
            __trans('Company number') => (string) ($c['CompanyNumber'] ?? ''),
            __trans('Website') => (string) ($c['Website'] ?? ''),
            __trans('Mobile number') => $phone !== '' ? $mobile : '',
        ] as $label => $value) {
            if ($value !== '') {
                $notes[] = $label . ': ' . $value;
            }
        }
        // Clients use Forgot password to set their own password.
        $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT, ['cost' => 4]);
        $this->db->insert('tblclients', [
            'id' => $id, 'firstname' => (string) ($c['Initials'] ?? ''), 'lastname' => (string) ($c['SurName'] ?? ''),
            'companyname' => (string) ($c['CompanyName'] ?? ''), 'email' => $email[0],
            'address1' => (string) ($c['Address'] ?? ''), 'postcode' => (string) ($c['ZipCode'] ?? ''),
            'city' => (string) ($c['City'] ?? ''), 'country' => $country, 'phonenumber' => $phone !== '' ? $phone : $mobile,
            'tax_id' => (string) ($c['TaxNumber'] ?? ''), 'taxexempt' => ($c['Taxable'] ?? '') === 'no' ? 1 : 0,
            'language' => $language, 'datecreated' => substr($created, 0, 10), 'created_at' => $created,
            'currency' => 1, 'status' => $active ? 'Active' : 'Inactive', 'password' => $hash,
            'groupid' => (int) ($groups[0]['id'] ?? 0), 'notes' => implode("\n", $notes),
        ]);
        if (!empty($c['Comment'])) {
            $this->db->insert('tblnotes', ['userid' => $id, 'created' => $created, 'modified' => $c['Modified'] ?? $created, 'note' => $c['Comment'], 'sticky' => 0]);
        }
        if ($active) {
            $this->db->insert('tblusers', [
                'id' => $id, 'first_name' => (string) ($c['Initials'] ?? ''), 'last_name' => (string) ($c['SurName'] ?? ''),
                'email' => $email[0], 'password' => $hash, 'language' => $language, 'created_at' => $created,
            ]);
            $this->db->insert('tblusers_clients', ['auth_user_id' => $id, 'client_id' => $id, 'owner' => 1, 'created_at' => $created]);
        }
        foreach (array_map('trim', explode(';', (string) ($c['InvoiceEmailAddress'] ?? ''))) as $address) {
            if ($address !== '' && strcasecmp($address, $email[0]) !== 0) {
                $this->db->insert('tblcontacts', ['userid' => $id, 'email' => $address, 'invoiceemails' => 1, 'created_at' => $created]);
            }
        }

        return $country;
    }

    /** @param array<string, mixed> $p */
    private function product(array $p): void
    {
        $code = (string) $p['ProductCode'];
        $name = trim((string) $p['ProductName']);
        $period = (string) ($p['PricePeriod'] ?? '');
        $months = self::PERIODS[$period] ?? null;
        $tax = (float) ($p['TaxPercentage'] ?? 0);
        $this->taxRule($tax);
        $price = (float) $p['PriceExcl'];
        if ($p['ProductType'] === 'domain') {
            $years = $months === null ? 0 : intdiv($months, 12);
            if (!isset(self::DOMAIN_COLUMNS[$years])) {
                $this->warn(__trans('HostFact domain product ":product" uses period ":period". Only whole-year domain prices are imported.', [':product' => $name, ':period' => $period]));

                return;
            }
            $this->domainPrice('.' . ltrim(strtolower((string) $p['ProductTld']), '.'), $years, $price);

            return;
        }
        $id = $this->id('product', $code);
        $hosting = $p['ProductType'] === 'hosting';
        if ($hosting && !empty($p['PackageID'])) {
            $this->lookup('package', (string) $p['PackageID'], (string) $id);
        }
        $this->db->insert('tblproducts', [
            'id' => $id, 'type' => $hosting ? 'hostingaccount' : 'other', 'gid' => 0, 'name' => $name,
            'description' => (string) (($p['ProductDescription'] ?? '') ?: ($p['ProductKeyPhrase'] ?? '')),
            'paytype' => $months === 0 ? 'onetime' : 'recurring', 'tax' => $tax > 0 ? 1 : 0,
        ]);
        if ($months === null) {
            $this->warn(__trans('HostFact product ":product": its ":period" price was skipped because ClientFence does not bill that period.', [':product' => $name, ':period' => $period]));

            return;
        }
        $this->db->insert('tblpricing', [
            'type' => 'product', 'currency' => 1, 'relid' => $id, self::PRICE_COLUMNS[$months] ?? 'monthly' => $price,
            'msetupfee' => 0, 'qsetupfee' => 0, 'ssetupfee' => 0, 'asetupfee' => 0, 'bsetupfee' => 0,
        ]);
    }

    private function domainPrice(string $extension, int $years, float $price): void
    {
        $id = $this->existing('tld', $extension);
        $values = [self::DOMAIN_COLUMNS[$years] => $price];
        if ($id === null) {
            $id = $this->id('tld', $extension);
            $this->db->insert('tbldomainpricing', ['id' => $id, 'extension' => $extension]);
            foreach (['domainregister', 'domainrenew'] as $type) {
                $this->db->insert('tblpricing', ['type' => $type, 'currency' => 1, 'relid' => $id] + $values);
            }
        } else {
            foreach (['domainregister', 'domainrenew'] as $type) {
                $this->db->update('tblpricing', $values, ['type' => $type, 'relid' => $id]);
            }
        }
    }

    /** @param array<string, mixed> $s */
    private function subscription(array $s): void
    {
        $type = (string) $s['PeriodicType'];
        if (!in_array($type, ['other', 'domain', 'hosting'], true)) {
            $this->lookup('skipped_subscription', (string) $s['Identifier'], $type);

            return;
        }
        if ($this->debtorCountry((int) $s['Debtor']) === null) {
            return;
        }
        if ($type === 'other') {
            $this->service($s);
        } else {
            $this->lookup($type . '_subscription', (string) $s['Reference'], json_encode($s, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    private function billing(string $type, array $record): array
    {
        $listed = $this->value($type . '_subscription', (string) $record['Identifier']);

        return ($record['Subscription'] ?? []) + ($listed === null ? [] : json_decode($listed, true, flags: JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $h */
    private function hosting(array $h): void
    {
        if ($this->debtorCountry((int) $h['Debtor']) === null) {
            return;
        }
        if ((int) $h['Status'] === 7) {
            $this->warn(__trans('HostFact hosting account :name had an error in HostFact: check it after the import.', [':name' => ($h['Username'] ?? '') ?: $h['Domain']]));
        }
        $this->service($this->billing('hosting', $h), $h);
    }

    /**
     * @param array<string, mixed>      $s
     * @param array<string, mixed>|null $hosting
     */
    private function service(array $s, ?array $hosting = null): void
    {
        $reference = (string) ($hosting['Identifier'] ?? $s['Identifier']);
        $period = (string) ($s['Periodic'] ?? '');
        $count = (int) ($s['Periods'] ?? 1);
        $months = $this->months($period, $count);
        $cycle = $months === 0 ? 'One Time' : (self::CYCLES[$months] ?? null);
        if ($cycle === null) {
            $this->warn(__pluralTrans('HostFact service #:id was skipped because ClientFence does not bill :count period of type ":period".', 'HostFact service #:id was skipped because ClientFence does not bill :count periods of type ":period".', $count, [':id' => $reference, ':count' => $count, ':period' => $period]));

            return;
        }
        $code = (string) ($s['ProductCode'] ?? '');
        $product = $this->existing('product', $code);
        $terminated = ($s['Status'] ?? '') === 'terminated';
        $status = $hosting === null ? ($terminated ? 'Terminated' : 'Active') : (self::HOSTING_STATUSES[(int) $hosting['Status']] ?? 'Pending');
        if ($hosting !== null && (int) $hosting['Status'] === 1 && $s !== [] && !$terminated) {
            $status = 'Active';
            $this->lookup('active_hosting', $reference, '');
        }
        $hostingProduct = $product !== null && $this->db->fetchOne('SELECT type FROM tblproducts WHERE id = ?', [$product]) === 'hostingaccount';
        if ($hosting !== null && !$hostingProduct) {
            $product = (int) ($this->value('package', (string) ($hosting['Package'] ?? '')) ?? $product);
        }
        $needsGenericProduct = $hosting === null
            ? $hostingProduct || ($product === null && !$terminated)
            : $product === 0 && !in_array((int) $hosting['Status'], [8, 9], true);
        if ($needsGenericProduct) {
            $kind = $hosting === null ? 'subscription' : 'hosting';
            $product = (int) $this->value('fallback_product', $kind);
            if ($product === 0) {
                $this->db->insert('tblproducts', [
                    'type' => $hosting === null ? 'other' : 'hostingaccount', 'gid' => 0,
                    'name' => $hosting === null ? __trans('HostFact subscription') : __trans('HostFact hosting'),
                    'paytype' => 'recurring', 'tax' => 0,
                ]);
                $product = (int) $this->db->lastInsertId();
                $this->lookup('fallback_product', $kind, (string) $product);
            }
        }
        $id = $this->id('service', ($hosting === null ? 'subscription:' : 'hosting:') . $reference);
        $start = (string) ($s['StartPeriod'] ?? '');
        $qty = (float) ($s['Number'] ?? 1);
        $amount = round($qty * (float) ($s['PriceExcl'] ?? 0) * max(1, $count) * (1 - (float) ($s['DiscountPercentage'] ?? 0) / 100), 2);
        $notes = (string) ($s['Description'] ?? $hosting['PackageName'] ?? '');
        if (!empty($hosting['Server'])) {
            $notes = trim($notes . "\n" . __trans('HostFact server #:id', [':id' => $hosting['Server']]));
        }
        $this->db->insert('tblhosting', [
            'id' => $id, 'userid' => (int) ($hosting['Debtor'] ?? $s['Debtor']), 'packageid' => $product ?? 0,
            'domain' => (string) ($hosting['Domain'] ?? ''), 'username' => (string) ($hosting['Username'] ?? ''),
            'qty' => $qty >= 1 && floor($qty) === $qty ? (int) $qty : 1, 'firstpaymentamount' => $amount, 'amount' => $amount,
            'billingcycle' => $cycle, 'regdate' => $start, 'nextduedate' => $start ?: (string) ($s['EndPeriod'] ?? ''),
            'termination_date' => ($s['TerminationDate'] ?? '') ?: null, 'notes' => $notes,
            'domainstatus' => $status,
            'donotrenew' => $terminated || !empty($s['TerminationDate']) ? 1 : 0,
        ]);
        if (!empty($s['Identifier'])) {
            $this->lookup('subscription_link', (string) $s['Identifier'], 'Hosting', (string) $id);
        }
    }

    /** @param array<string, mixed> $d */
    private function domain(array $d): void
    {
        $debtor = (int) $d['Debtor'];
        if ($this->debtorCountry($debtor) === null) {
            return;
        }
        $id = (int) $d['Identifier'];
        $name = strtolower(trim((string) $d['Domain']));
        $tld = '.' . ltrim(strtolower((string) $d['Tld']), '.');
        if (!str_ends_with($name, $tld)) {
            $name .= $tld;
        }
        $s = $this->billing('domain', $d);
        $unbilled = $s === [];
        if ($unbilled) {
            $this->lookup('unbilled_domain', (string) $id, '');
        }
        $period = (string) ($s['Periodic'] ?? '');
        $months = $this->months($period, (int) ($s['Periods'] ?? 1));
        if ($months === null || $months % 12 !== 0 || $months > 120) {
            $this->warn(__trans('HostFact domain ":domain" was skipped because its ":period" term does not fit a domain billing period in ClientFence.', [':domain' => $name, ':period' => $period]));

            return;
        }
        $amount = round((float) ($s['PriceExcl'] ?? 0) * (1 - (float) ($s['DiscountPercentage'] ?? 0) / 100), 2);
        $expires = (string) ($d['ExpirationDate'] ?? '');
        $notes = [];
        if (!empty($d['Registrar'])) {
            $notes[] = __trans('HostFact registrar #:id', [':id' => $d['Registrar']]);
        }
        if (!empty($d['HostingID'])) {
            $notes[] = __trans('HostFact hosting account #:id', [':id' => $d['HostingID']]);
        }
        $this->db->insert('tbldomains', [
            'id' => $id, 'userid' => $debtor, 'domain' => $name, 'registrationperiod' => max(1, intdiv($months, 12)),
            'registrationdate' => (string) (($d['RegistrationDate'] ?? '') ?: ($s['StartPeriod'] ?? '')),
            'expirydate' => $expires, 'nextduedate' => (string) (($s['StartPeriod'] ?? '') ?: ($s['EndPeriod'] ?? '') ?: $expires),
            'recurringamount' => $amount, 'firstpaymentamount' => $amount, 'status' => self::DOMAIN_STATUSES[(int) $d['Status']] ?? 'Pending',
            'registrar' => (string) ($d['RegistrarName'] ?? ''), 'additionalnotes' => implode("\n", $notes),
            'donotrenew' => $unbilled || ($d['DomainAutoRenew'] ?? 'on') === 'off' || ($s['Status'] ?? '') === 'terminated' || !empty($s['TerminationDate']) ? 1 : 0,
        ]);
        if (!empty($s['Identifier'])) {
            $this->lookup('subscription_link', (string) $s['Identifier'], 'Domain', (string) $id);
        }
    }

    private function months(string $period, int $count): ?int
    {
        return isset(self::PERIODS[$period]) ? self::PERIODS[$period] * max(1, $count) : null;
    }

    /** @param array<string, mixed> $i */
    private function invoice(array $i): void
    {
        $id = (int) $i['Identifier'];
        $client = (int) $i['Debtor'];
        $country = $this->debtorCountry($client);
        if ($country === null) {
            return;
        }
        $number = (string) ($i['InvoiceCode'] ?? '');
        $status = (int) $i['Status'];
        $tax = (float) ($i['AmountTax'] ?? 0);
        $subtotal = (float) $i['AmountExcl'];
        $total = (float) $i['AmountIncl'];
        $notes = trim((string) ($i['Description'] ?? '') . "\n" . (string) ($i['Comment'] ?? ''));
        $lines = [];
        $taxedNet = 0.0;
        $linked = [];
        foreach ($i['InvoiceLines'] as $line) {
            // HostFact's line totals already include every billed period and the rounded line discount.
            $amount = round(((float) $line['NoDiscountAmountExcl'] + (float) $line['DiscountAmountExcl']) * (1 - (float) ($i['Discount'] ?? 0) / 100), 2);
            $rate = (float) ($line['TaxPercentage'] ?? 0);
            $taxed = $tax != 0.0 && $rate > 0;
            if ($taxed) {
                $taxedNet += $amount;
                $this->taxRule($rate, $country);
            }
            $description = (string) (($line['Description'] ?? '') ?: ($line['ProductCode'] ?? ''));
            if (!empty($line['StartPeriod']) && !empty($line['EndPeriod'])) {
                $description .= sprintf(' (%s - %s)', $line['StartPeriod'], $line['EndPeriod']);
            } elseif (!empty($line['Date']) && $line['Date'] !== $i['Date']) {
                $description .= ' (' . $line['Date'] . ')';
            }
            $item = ['description' => trim($description), 'amount' => $amount, 'taxed' => (int) $taxed];
            if ($status === 8) {
                $item['amount'] = -$amount;
                $lines[] = $item;

                continue;
            }
            $subscription = (string) ($line['PeriodicID'] ?? '');
            $link = isset($linked[$subscription]) ? false : $this->db->fetchAssociative(
                "SELECT value, extra FROM snapshot_lookup WHERE kind = 'subscription_link' AND uuid = ?
                AND ((value = 'Hosting' AND EXISTS (SELECT 1 FROM tblhosting WHERE id = snapshot_lookup.extra AND userid = ?))
                  OR (value = 'Domain' AND EXISTS (SELECT 1 FROM tbldomains WHERE id = snapshot_lookup.extra AND userid = ?)))",
                [$subscription, $client, $client],
            );
            $lines[] = $item + ['type' => $link['value'] ?? '', 'relid' => (int) ($link['extra'] ?? 0)];
            if ($link !== false && $status >= 0 && $status <= 3 && !empty($line['StartPeriod']) && $line['StartPeriod'] < ($line['EndPeriod'] ?? '')) {
                $this->lookup('open_period', $link['value'] . ':' . $link['extra'] . ':' . $id, $line['StartPeriod'], $line['EndPeriod']);
            }
            $linked[$subscription] = true;
        }
        $taxRate = $taxedNet != 0.0 ? round($tax / $taxedNet * 100, 4) : 0.0;
        if ($status === 8) {
            $this->db->insert('tblbillingnotes', [
                'id' => $id, 'note_type' => 'credit', 'custom_number' => $number, 'client_id' => $client,
                'date_issued' => $i['Date'], 'subtotal' => -$subtotal, 'total' => -$total, 'taxrate' => $taxRate, 'status' => 'Closed', 'notes' => $notes,
            ]);
            foreach ($lines as $line) {
                $this->db->insert('tblbillingnoteitems', ['billingnote_id' => $id] + $line);
            }

            return;
        }
        $gateway = self::GATEWAYS[$i['PaymentMethod'] ?? ''] ?? '';
        $paidOn = (string) ($i['PayDate'] ?? '');
        $this->db->insert('tblinvoices', [
            'id' => $id, 'userid' => $client, 'invoicenum' => $status === 0 ? '' : $number, 'date' => $i['Date'], 'duedate' => (string) ($i['PayBefore'] ?? ''),
            'datepaid' => $paidOn ?: '0000-00-00 00:00:00', 'subtotal' => $subtotal, 'tax' => $tax, 'total' => $total,
            'taxrate' => $taxRate, 'status' => self::INVOICE_STATUSES[$status] ?? 'Unpaid', 'paymentmethod' => $gateway, 'notes' => $notes,
        ]);
        foreach ($lines as $line) {
            $this->db->insert('tblinvoiceitems', ['invoiceid' => $id, 'userid' => $client] + $line);
        }
        $paid = $status === 4 ? $total : (float) ($i['AmountPaid'] ?? 0);
        if ($paid != 0.0) {
            $this->db->insert('tblaccounts', [
                'userid' => $client, 'currency' => 1, 'gateway' => $gateway, 'date' => $paidOn ?: ($status === 4 ? $i['Date'] : ''), 'description' => __trans('Invoice Payment'),
                'amountin' => max(0, $paid), 'amountout' => max(0, -$paid), 'transid' => (string) ($i['TransactionID'] ?? ''), 'invoiceid' => $id,
            ]);
        }
        if ($status === 3) {
            $this->warn(__trans('HostFact invoice :invoice is part paid. HostFact gives no payment history, so its paid amount was imported as one payment.', [':invoice' => $number]));
        }
    }

    private function taxRule(float $rate, string $country = ''): void
    {
        if ($rate > 0) {
            $this->lookup('tax', $country . ':' . $rate, (string) $rate, $country);
        }
    }

    protected function finish(): void
    {
        // Only consecutive open periods can move a due date back without crossing a paid period.
        foreach ($this->db->fetchAllAssociative("SELECT uuid, value AS start_date, extra AS end_date FROM snapshot_lookup WHERE kind = 'open_period' ORDER BY extra DESC") as $period) {
            [$type, $id] = explode(':', $period['uuid'], 3);
            $table = $type === 'Hosting' ? 'tblhosting' : 'tbldomains';
            $this->db->executeStatement("UPDATE $table SET nextduedate = ? WHERE id = ? AND nextduedate = ?", [$period['start_date'], $id, $period['end_date']]);
        }

        $unbilled = (int) $this->db->fetchOne("SELECT COUNT(*) FROM snapshot_lookup WHERE kind = 'unbilled_domain'");
        if ($unbilled > 0) {
            $this->warn(__trans(':count HostFact domains have no subscription, so HostFact did not bill them: they were imported with automatic renewal off.', [':count' => $unbilled]));
        }
        $activeHosting = (int) $this->db->fetchOne("SELECT COUNT(*) FROM snapshot_lookup WHERE kind = 'active_hosting'");
        if ($activeHosting > 0) {
            $this->warn(__trans(':count HostFact hosting accounts in status 1 have an active subscription: they were imported as active.', [':count' => $activeHosting]));
        }
        foreach ($this->db->fetchAllAssociative("SELECT value AS type, COUNT(*) AS count FROM snapshot_lookup WHERE kind = 'skipped_subscription' GROUP BY value") as $skipped) {
            $this->warn(__trans(':count HostFact subscriptions of type ":type" were skipped.', [':count' => $skipped['count'], ':type' => $skipped['type']]));
        }
        foreach ($this->db->fetchAllAssociative("SELECT uuid AS debtor, value AS count FROM snapshot_lookup WHERE kind = 'missing_debtor'") as $skipped) {
            $this->warn(__trans('HostFact debtor #:debtor was not found. Skipped :count records for this debtor.', [':debtor' => $skipped['debtor'], ':count' => $skipped['count']]));
        }
        $count = (int) $this->db->fetchOne("SELECT COUNT(*) FROM tblhosting WHERE packageid IN (SELECT value FROM snapshot_lookup WHERE kind = 'fallback_product')");
        if ($count > 0) {
            $this->warn(__trans('Assigned :count HostFact services without a suitable catalogue product to generic products.', [':count' => $count]));
        }

        $rules = $this->db->fetchAllAssociative("SELECT value AS rate, extra AS country FROM snapshot_lookup WHERE kind = 'tax' AND (extra <> '' OR value NOT IN (SELECT value FROM snapshot_lookup WHERE kind = 'tax' AND extra <> '')) ORDER BY extra, CAST(value AS REAL)");
        if ($rules === []) {
            return;
        }
        foreach ($rules as $rule) {
            $this->db->insert('tbltax', ['level' => '1', 'name' => __trans('VAT :rate%', [':rate' => $rule['rate']]), 'state' => '', 'country' => $rule['country'], 'taxrate' => (float) $rule['rate']]);
        }
        $this->db->insert('tblconfiguration', ['setting' => 'TaxType', 'value' => 'Exclusive']);
        $this->warn(__trans('HostFact rates were copied from products and invoices. Tax stays switched off. Check the tax rules before turning on Enable Tax Support under System > Tax Rules.'));
    }
}
