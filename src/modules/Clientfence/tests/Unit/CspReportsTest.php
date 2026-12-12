<?php

declare(strict_types=1);

/**
 * ClientFence: the script policy's violation reports (CspReports, /csp-report).
 */

use ClientFence\Mod\Clientfence\CspReports;

function cspReportBody(array $report): string
{
    return (string) json_encode(['csp-report' => $report + [
        'document-uri' => 'https://billing.example/invoice/abc?token=secret',
        'effective-directive' => 'script-src-elem',
        'blocked-uri' => 'https://cdn.example/x.js?v=1',
        'source-file' => 'https://billing.example/invoice/abc',
        'line-number' => 12,
    ]]);
}

test('a report is kept as one kind with a count, without query strings', function (): void {
    $file = sys_get_temp_dir() . '/cf-csp-' . bin2hex(random_bytes(4)) . '.json';

    try {
        expect(CspReports::record(cspReportBody([]), $file, 1000))->toBeTrue()
            ->and(CspReports::record(cspReportBody([]), $file, 2000))->toBeTrue()
            ->and(CspReports::record(cspReportBody([]), $file, 3000))->toBeTrue()
            ->and(CspReports::record(cspReportBody(['blocked-uri' => 'inline', 'line-number' => 3]), $file, 2000))->toBeTrue();

        // The inline kind came on one visit only, so it does not warn.
        $recent = CspReports::recent($file, 3000);
        expect($recent)->toBe([['page' => '/invoice/abc', 'directive' => 'script-src-elem', 'blocked' => 'https://cdn.example', 'source' => '/invoice/abc', 'line' => 12, 'count' => 3, 'visits' => 3, 'first' => 1000, 'last' => 3000]])
            // Only the last 7 days count.
            ->and(CspReports::recent($file, 3000 + 8 * 86400))->toBe([]);

        // Staff running the checks clear what the last run showed; a later kind seen on three visits still warns.
        foreach ([4000, 4100, 4200] as $at) {
            CspReports::record(cspReportBody(['line-number' => 7]), $file, $at);
        }
        CspReports::clear(3500, $file);
        expect(array_column(CspReports::recent($file, 4200), 'line'))->toBe([7]);
    } finally {
        @unlink($file);
    }
});

test('one visitor never makes a warning: a kind warns only after three separate visits', function (): void {
    $file = sys_get_temp_dir() . '/cf-csp-' . bin2hex(random_bytes(4)) . '.json';

    try {
        // One page view reports the same block several times in the same second.
        foreach ([1, 2, 3, 4, 5] as $i) {
            CspReports::record(cspReportBody(['blocked-uri' => 'inline']), $file, 1000);
        }
        CspReports::record(cspReportBody(['blocked-uri' => 'inline']), $file, 1030);
        expect(CspReports::recent($file, 1030))->toBe([]);

        CspReports::record(cspReportBody(['blocked-uri' => 'inline']), $file, 1100);
        expect(CspReports::recent($file, 1100))->toBe([]);

        CspReports::record(cspReportBody(['blocked-uri' => 'inline']), $file, 1200);
        expect(CspReports::recent($file, 1200)[0])->toMatchArray(['count' => 8, 'visits' => 3]);
    } finally {
        @unlink($file);
    }
});

test('a block on a page per record (an invoice) is one kind, and the count starts again after a quiet week', function (): void {
    $file = sys_get_temp_dir() . '/cf-csp-' . bin2hex(random_bytes(4)) . '.json';

    try {
        foreach (['aaa1', 'bbb2', 'ccc3'] as $i => $hash) {
            CspReports::record(cspReportBody(['document-uri' => 'https://billing.example/invoice/' . $hash, 'source-file' => 'https://billing.example/invoice/' . $hash, 'blocked-uri' => 'inline', 'line-number' => 40 + $i]), $file, 1000 + $i * 3600);
        }
        expect(CspReports::recent($file, 1000 + 2 * 3600))->toHaveCount(1)
            ->and(CspReports::recent($file, 1000 + 2 * 3600)[0])->toMatchArray(['page' => '/invoice/:id', 'source' => '/invoice/:id', 'visits' => 3]);

        // Visits long ago do not add up with a new one.
        $later = 1000 + 2 * 3600 + 8 * 86400;
        CspReports::record(cspReportBody(['document-uri' => 'https://billing.example/invoice/ddd4', 'source-file' => 'https://billing.example/invoice/ddd4', 'blocked-uri' => 'inline']), $file, $later);
        expect(CspReports::recent($file, $later))->toBe([]);
    } finally {
        @unlink($file);
    }
});

test('noise is not kept, and the list stays bounded', function (): void {
    $file = sys_get_temp_dir() . '/cf-csp-' . bin2hex(random_bytes(4)) . '.json';

    try {
        expect(CspReports::record('not json', $file))->toBeFalse()
            ->and(CspReports::record('123', $file))->toBeFalse()
            ->and(CspReports::record(cspReportBody(['source-file' => 'chrome-extension://abc/content.js']), $file))->toBeFalse()
            ->and(CspReports::record(cspReportBody(['blocked-uri' => 'inline', 'source-file' => 'about', 'line-number' => 1029]), $file))->toBeFalse()
            ->and(CspReports::record(cspReportBody(['blocked-uri' => 'inline', 'source-file' => 'about:srcdoc']), $file))->toBeFalse()
            ->and(CspReports::record(cspReportBody(['blocked-uri' => 'https://portal.example/cdn-cgi/challenge-platform/scripts/jsd/main.js']), $file))->toBeFalse()
            ->and(CspReports::record(str_repeat('x', 20000), $file))->toBeFalse();

        for ($i = 0; $i <= CspReports::MAX; ++$i) {
            CspReports::record(cspReportBody(['blocked-uri' => 'https://cdn' . $i . '.example/x.js', 'line-number' => $i]), $file, 1000 + $i);
        }
        $lines = array_column(array_values(json_decode((string) file_get_contents($file), true)), 'line');
        // The oldest kind made room for the newest.
        expect($lines)->toHaveCount(CspReports::MAX)
            ->and($lines)->not->toContain(0)
            ->and($lines)->toContain(CspReports::MAX);
    } finally {
        @unlink($file);
    }
});
