<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence;

/**
 * ClientFence: the enforced script policy's violation reports (report-uri /csp-report).
 * Kept as up to MAX kinds of violation in data/csp-reports.json, each with a count; System Health lists
 * those of the last 7 days. "Run checks now" clears those the last run already showed. Only paths and origins are
 * kept, never query strings.
 */
final class CspReports
{
    public const MAX = 100;

    /** Separate visits (reports at least a minute apart, within a week) before a kind warns: one page view never does. */
    public const VISITS = 3;

    public static function file(): string
    {
        return PATH_DATA . '/csp-reports.json';
    }

    /** Records one browser report (application/csp-report body); false when it is not one or is noise. */
    public static function record(string $body, ?string $file = null, ?int $now = null): bool
    {
        if (strlen($body) > 16384) {
            return false;
        }
        $data = json_decode($body, true);
        $report = is_array($data) ? ($data['csp-report'] ?? null) : null;
        if (!is_array($report)) {
            return false;
        }
        $blocked = (string) ($report['blocked-uri'] ?? '');
        $source = (string) ($report['source-file'] ?? '');
        // Browser extensions inject their own scripts; nothing the portal can fix.
        if (preg_match('#(chrome|moz|safari|safari-web|ms-browser)-extension:#i', $blocked . ' ' . $source)) {
            return false;
        }
        // An extension's script in a blank frame it added reports its source as "about" (about:blank, about:srcdoc); the
        // portal runs no script in such a frame (its email previews are sandboxed without scripts).
        if (preg_match('#^about(:|$)#i', $source)) {
            return false;
        }
        // Cloudflare injects its own scripts under /cdn-cgi/ (bot detection); the portal never serves that path.
        if (str_starts_with(self::path($blocked), '/cdn-cgi/') || str_starts_with(self::path($source), '/cdn-cgi/')) {
            return false;
        }
        $entry = [
            'page' => self::shape(self::path((string) ($report['document-uri'] ?? ''))),
            'directive' => mb_substr((string) ($report['effective-directive'] ?? $report['violated-directive'] ?? ''), 0, 60),
            'blocked' => self::origin($blocked),
            'source' => self::shape(self::path($source)),
        ];
        // One kind per page type: a record's id (an invoice's hash) and the line (an invoice's line count) do not split it.
        $key = sha1((string) json_encode($entry));
        $entry['line'] = (int) ($report['line-number'] ?? 0);
        $now ??= time();

        $handle = @fopen($file ?? self::file(), 'c+');
        if ($handle === false) {
            return false;
        }

        try {
            flock($handle, LOCK_EX);
            $all = json_decode((string) stream_get_contents($handle), true);
            $all = is_array($all) ? $all : [];
            if (!isset($all[$key]) && count($all) >= self::MAX) {
                uasort($all, static fn (array $a, array $b): int => $a['last'] <=> $b['last']);
                array_shift($all);
            }
            $seen = $all[$key] ?? null;
            // A visit is a report at least a minute after the last one; after a quiet week the count starts again.
            $visits = $seen === null || $now - (int) $seen['last'] > 7 * 86400 ? 1 : (int) ($seen['visits'] ?? 1) + ($now - (int) $seen['last'] >= 60 ? 1 : 0);
            $all[$key] = $entry + ['count' => (int) ($seen['count'] ?? 0) + 1, 'visits' => $visits, 'first' => (int) ($seen['first'] ?? $now), 'last' => $now];
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($all, JSON_UNESCAPED_SLASHES));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return true;
    }

    /** Forgets the kinds last reported at or before $before: staff saw them, so only new reports warn again. */
    public static function clear(int $before, ?string $file = null): void
    {
        $handle = @fopen($file ?? self::file(), 'c+');
        if ($handle === false) {
            return;
        }

        try {
            flock($handle, LOCK_EX);
            $all = json_decode((string) stream_get_contents($handle), true);
            $kept = array_filter(is_array($all) ? $all : [], static fn ($entry): bool => is_array($entry) && (int) ($entry['last'] ?? 0) > $before);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode((object) $kept, JSON_UNESCAPED_SLASHES));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The kinds reported in the last $days days on at least VISITS separate visits, most frequent first.
     *
     * @return list<array{page: string, directive: string, blocked: string, source: string, line: int, count: int, visits: int, first: int, last: int}>
     */
    public static function recent(?string $file = null, ?int $now = null, int $days = 7): array
    {
        $all = is_file($file ?? self::file()) ? json_decode((string) file_get_contents($file ?? self::file()), true) : [];
        $since = ($now ?? time()) - $days * 86400;
        $recent = array_values(array_filter(is_array($all) ? $all : [], static fn ($entry): bool => is_array($entry) && (int) ($entry['last'] ?? 0) >= $since && (int) ($entry['visits'] ?? 1) >= self::VISITS));
        usort($recent, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $recent;
    }

    // A path segment with a digit (an id, a hash, a date) as ":id".
    private static function shape(string $path): string
    {
        return (string) preg_replace('#/[^/]*\d[^/]*#', '/:id', $path);
    }

    private static function path(string $uri): string
    {
        return mb_substr((string) (parse_url($uri, PHP_URL_PATH) ?? ''), 0, 200);
    }

    // A keyword (inline, eval) as it is, a URL as its origin.
    private static function origin(string $uri): string
    {
        $host = parse_url($uri, PHP_URL_HOST);

        return mb_substr(is_string($host) ? parse_url($uri, PHP_URL_SCHEME) . '://' . $host : $uri, 0, 100);
    }
}
