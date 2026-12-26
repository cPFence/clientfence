<?php

declare(strict_types=1);

/**
 * ClientFence (CF-862): a browser's number field drops a comma while it is typed ("15,50" became 1550), so an amount,
 * price or percentage is typed in a text field and checked by the server. It has no inputmode="decimal": on a phone set to a
 * country that writes 15,50 that keypad has a comma and no dot, so no part of a whole number could be typed.
 */

/** @return list<string> the number fields that take a part of a whole number, as "file: name" */
function fractionNumberFields(): array
{
    $files = (new Symfony\Component\Finder\Finder())->files()->name(['*.twig', '*.js'])->exclude(['node_modules', 'build', 'tests', 'vendor'])->in([PATH_MODS, PATH_THEMES]);
    $found = [];
    foreach ($files as $file) {
        // A tag of a template, or the attributes a script gives a field it makes.
        preg_match_all('/<input\b(?:\{\{.*?\}\}|\{%.*?%\}|[^>])*>|\{[^{}]*\btype: *[\'"]number[\'"][^{}]*\}/s', $file->getContents(), $tags);
        foreach ($tags[0] as $tag) {
            if (preg_match('/\btype(?:=|: *)[\'"]number[\'"]/', $tag) === 1 && preg_match('/\bstep(?:=|: *)[\'"]?(?:any|0?\.\d)/', $tag) === 1) {
                $found[] = $file->getFilename() . ': ' . (preg_match('/\bname="([^"]*)"/', $tag, $name) === 1 ? $name[1] : $tag);
            }
        }
    }
    sort($found);

    return $found;
}

test('no amount, price or percentage is typed in a number field', function (): void {
    // Scores, not amounts.
    expect(fractionNumberFields())->toBe([
        'mod_antispam_settings.html.twig: captcha_recaptcha_v3_threshold',
        'mod_order_settings_fraud_check.html.twig: limit',
    ]);
});

test('no field asks a phone for the keypad without a dot', function (): void {
    $files = (new Symfony\Component\Finder\Finder())->files()->name(['*.twig', '*.js'])->exclude(['node_modules', 'build', 'tests', 'vendor'])->in([PATH_MODS, PATH_THEMES])->contains('/inputmode[=:"\' ]+decimal/i');
    expect(array_map(static fn (SplFileInfo $file): string => $file->getFilename(), array_values(iterator_to_array($files))))->toBe([]);
});

test('the amount typed on the Add funds page keeps its comma, so it is refused and never 1550', function (): void {
    expect((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/payments.js'))->not->toContain('[,');
});
