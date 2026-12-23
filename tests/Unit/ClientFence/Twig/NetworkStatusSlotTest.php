<?php

declare(strict_types=1);

use Tests\Support\StrictTemplateRenderer;

// ClientFence: the Network Status page shows a module's live state, and its summary agrees with it.
test('the network status summary takes the live state of a module into account', function (int $open, string $live, string $summary): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_THEMES . '/palisade/html/mod_support_network_status.html.twig', [
        'issues' => ['counts' => ['open' => $open], 'list' => [], 'page' => 1, 'pages' => 1],
        'group' => 'open',
    ], widgets: static fn (string $slot): string => $slot === 'client.support.network_status.before' ? $live : '');

    expect($html)->toContain($summary, $live)
        ->and(str_contains($html, 'ns-summary ns-ok'))->toBe($summary === 'All systems operational')
        ->and(str_contains($html, 'everything is running normally'))->toBe($live === '<p>up</p>');
})->with([
    'all up' => [0, '<p>up</p>', 'All systems operational'],
    'one down' => [0, '<p data-ns-down>down</p>', 'Some systems are not working'],
    'one down with an open issue' => [1, '<p data-ns-down>down</p>', 'Our team is working on it.'],
]);
