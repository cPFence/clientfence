<?php

declare(strict_types=1);

/**
 * ClientFence: whether a hosting account's domains point to its server (panel feature "dns").
 * The panel names the domains and the addresses they should use (manager clientfenceDomains());
 * this class looks the domains up in public DNS from the portal, so the answer is the same for
 * every panel:
 *
 * - website: `ok` (its A/AAAA records are the server's), `cloudflare` (every address is in
 *   Cloudflare's proxy ranges, cloudflare-ranges.json: the server behind it cannot be seen),
 *   `elsewhere` (other addresses) or `none` (no A or AAAA record);
 * - mail: `ok` (an MX host resolves to the mail server), `both` (one does, but another mail
 *   service still wins, mxWins()), `elsewhere` (MX records point to another mail service) or
 *   `none` (no MX record).
 *
 * A mail server's domain has its own list of records to compare (records()).
 *
 * Enhance's own DNS status is not used: it calls every Cloudflare-proxied domain "ForeignServer".
 */

namespace ClientFence\Mod\Servicehosting\Panel;

final class Dns
{
    private const RANGES_FILE = __DIR__ . '/cloudflare-ranges.json';

    /** @var ?callable(string $name, int $type): list<array> tests replace the DNS lookups */
    public static $resolver;

    private static ?array $ranges = null;

    /** Slow name servers of one domain must not hold up the portal: the call ends with an error, so nothing wrong is shown or kept. */
    private const int MAX_SECONDS = 15;
    private static float $until = 0;

    /**
     * @param array{domains: list<array{domain: string, kind: string}>, web_ips: list<string>, mail_ips: list<string>, mail_host: string} $site
     *
     * @return list<array{domain: string, kind: string, web: array{status: string, addresses: list<string>}, mail: array{status: string, hosts: list<string>}}>
     */
    public static function check(array $site): array
    {
        self::$until = microtime(true) + self::MAX_SECONDS;
        $results = [];
        foreach ($site['domains'] as $domain) {
            $results[] = [
                'domain' => $domain['domain'],
                'kind' => $domain['kind'],
                'web' => self::web($domain['domain'], $site['web_ips']),
                'mail' => self::mail($domain['domain'], $site['mail_ips']),
            ];
        }

        return $results;
    }

    /**
     * The records a mail server's domain needs (PanelManager::clientfenceDomains()), each compared with public DNS:
     * `ok` (one found matches `match`, a pattern read without spaces; `value` is then that one), `missing` or
     * `different`, and the values `found`. An MX is not right while another host has the same or a lower priority
     * number; the other MX records of the list are ours too, so one that is not there while the mail comes to another of
     * them is `missing`. A domain has one SPF record only, so when it has another one `value` is that record with ours
     * merged into it.
     *
     * @param list<array{type: string, name: string, value: string, priority: ?int, purpose: string, required: bool, match: string}> $records
     *
     * @return list<array{type: string, name: string, value: string, priority: ?int, purpose: string, required: bool, status: string, found: list<string>}>
     */
    public static function records(array $records): array
    {
        self::$until = microtime(true) + self::MAX_SECONDS;
        $types = ['MX' => [DNS_MX, 'target'], 'CNAME' => [DNS_CNAME, 'target'], 'TXT' => [DNS_TXT, 'txt']];
        $mx = array_column(array_filter($records, static fn (array $r): bool => $r['type'] === 'MX'), 'match');
        foreach ($records as &$record) {
            [$type, $field] = $types[$record['type']];
            $rows = self::lookup($record['name'], $type);
            $found = array_column($rows, $field);
            if ($field === 'target') {
                $found = array_map(static fn (string $host): string => strtolower(rtrim($host, '.')), $found);
            }
            if ($record['purpose'] === 'spf') {
                $found = array_values(preg_grep('/^v=spf1(\s|$)/i', $found));
            }
            $matching = preg_grep($record['match'], preg_replace('/\s+/', '', $found));
            $right = array_key_first($matching);
            $elsewhere = true;
            if ($record['type'] === 'MX') {
                $ours = array_replace(...array_map(static fn (string $match): array => preg_grep($match, $found), $mx));
                $elsewhere = $ours === [] || !self::mxWins(array_column($rows, 'pri'), $ours);
                $right = $elsewhere ? null : $right;
            }
            if ($record['purpose'] === 'spf' && $found !== []) {
                $record['value'] = self::mergeSpf($record['value'], $found);
                // Two SPF records are an error even when one of them is right.
                $right = count($found) === 1 && ($right !== null || $record['value'] === $found[0]) ? 0 : null;
            }
            if ($right !== null) {
                $record['value'] = $found[$right];
            }
            $record['status'] = $right !== null ? 'ok' : ($found === [] || !$elsewhere ? 'missing' : 'different');
            $record['found'] = $found;
            unset($record['match']);
        }

        return $records;
    }

    /**
     * One SPF record of those found that also lets our servers send. Ours come first, and what the domain says about
     * all other servers (its "all" or redirect) stays.
     *
     * @param list<string> $found
     */
    private static function mergeSpf(string $ours, array $found): string
    {
        $rest = '/^([-~?+]?all|redirect=.*)$/i';
        $terms = preg_grep('/^v=spf1$/i', preg_split('/\s+/', trim(implode(' ', $found))), PREG_GREP_INVERT);
        $add = array_diff(preg_grep($rest, array_slice(explode(' ', $ours), 1), PREG_GREP_INVERT), $terms);

        return implode(' ', array_unique(['v=spf1', ...$add, ...preg_grep($rest, $terms, PREG_GREP_INVERT), ...array_slice(preg_grep($rest, $terms), 0, 1)]));
    }

    /**
     * @param list<string> $serverIps
     *
     * @return array{status: string, addresses: list<string>}
     */
    private static function web(string $domain, array $serverIps): array
    {
        $addresses = self::addresses($domain);
        if ($addresses === []) {
            return ['status' => 'none', 'addresses' => []];
        }
        $server = array_map([self::class, 'normal'], $serverIps);
        $ours = array_filter($addresses, static fn (string $ip): bool => in_array(self::normal($ip), $server, true));
        if (count($ours) === count($addresses)) {
            $status = 'ok';
        } elseif (array_filter($addresses, static fn (string $ip): bool => !self::cloudflare($ip)) === []) {
            $status = 'cloudflare';
        } else {
            $status = 'elsewhere';
        }

        return ['status' => $status, 'addresses' => $addresses];
    }

    /**
     * Whether the mail comes to our MX hosts: not while another host has the same or a lower priority number, as in an
     * unfinished move from another provider.
     *
     * @param list<int>          $priorities of every MX record
     * @param array<int, string> $ours       our hosts, under the keys their priorities have
     */
    private static function mxWins(array $priorities, array $ours): bool
    {
        $best = min(array_intersect_key($priorities, $ours));

        return array_filter(array_diff_key($priorities, $ours), static fn (int $other): bool => $other <= $best) === [];
    }

    /**
     * @param list<string> $mailIps
     *
     * @return array{status: string, hosts: list<string>}
     */
    private static function mail(string $domain, array $mailIps): array
    {
        // A lone "." is no host.
        $records = array_filter(self::lookup($domain, DNS_MX), static fn (array $r): bool => rtrim((string) ($r['target'] ?? ''), '.') !== '');
        usort($records, static fn (array $a, array $b): int => (int) ($a['pri'] ?? 0) <=> (int) ($b['pri'] ?? 0));
        $hosts = array_map(static fn (array $r): string => strtolower(rtrim((string) $r['target'], '.')), $records);
        if ($hosts === []) {
            return ['status' => 'none', 'hosts' => []];
        }
        $mail = array_map([self::class, 'normal'], $mailIps);
        $ours = array_filter($hosts, static fn (string $host): bool => array_intersect(array_map([self::class, 'normal'], self::addresses($host)), $mail) !== []);
        $status = $ours === [] ? 'elsewhere' : (self::mxWins(array_column($records, 'pri'), $ours) ? 'ok' : 'both');

        return ['status' => $status, 'hosts' => array_values(array_unique($hosts))];
    }

    /**
     * @return list<string> the A and AAAA addresses of a name
     */
    private static function addresses(string $name): array
    {
        $addresses = [];
        foreach (self::lookup($name, DNS_A) as $record) {
            if (!empty($record['ip'])) {
                $addresses[] = (string) $record['ip'];
            }
        }
        foreach (self::lookup($name, DNS_AAAA) as $record) {
            if (!empty($record['ipv6'])) {
                $addresses[] = (string) $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }

    private static function lookup(string $name, int $type): array
    {
        // A name that does not resolve gives a warning and false.
        $records = self::$resolver !== null ? (self::$resolver)($name, $type) : @dns_get_record($name, $type);
        if (microtime(true) > self::$until) {
            throw new \RuntimeException('DNS did not answer within ' . self::MAX_SECONDS . ' seconds');
        }

        return is_array($records) ? $records : [];
    }

    private static function cloudflare(string $ip): bool
    {
        self::$ranges ??= json_decode((string) file_get_contents(self::RANGES_FILE), true) ?: [];
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return false;
        }
        foreach (strlen($binary) === 4 ? self::$ranges['ipv4'] ?? [] : self::$ranges['ipv6'] ?? [] as $range) {
            [$network, $bits] = explode('/', (string) $range) + [1 => ''];
            $net = @inet_pton($network);
            if ($net === false || strlen($net) !== strlen($binary)) {
                continue;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (strncmp($binary, $net, $bytes) !== 0) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($binary[$bytes]) ^ ord($net[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }

        return false;
    }

    private static function normal(string $ip): string
    {
        $binary = @inet_pton($ip);

        return $binary === false ? strtolower($ip) : (string) inet_ntop($binary);
    }
}
