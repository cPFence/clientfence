<?php

declare(strict_types=1);

use ClientFence\Mod\Invoice\RtlPdf;

test('RTL PDF glyphs keep numbers, invoice IDs and signed amounts in order', function (string $address, string $label, string $visualLabel, bool $joinsLetters): void {
    $text = RtlPdf::text(true);
    $visual = [];
    foreach ([$address, $label . ': 752-267-353', $label . ': CF-00002 / -$80.00'] as $line) {
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->setRTL(true);
        $pdf->SetFont('dejavusans', '', 9);
        $pdf->AddPage();
        $pdf->Cell(0, 10, html_entity_decode($text($line), ENT_QUOTES, 'UTF-8'));

        preg_match_all('/stream\r?\n(.*?)\r?\n?endstream/s', $pdf->Output('test.pdf', 'S'), $streams);
        $commands = implode("\n", array_map(static fn (string $stream): string => (string) @gzuncompress($stream), $streams[1]));
        expect(preg_match('/ Td \((.*?)\) Tj/s', $commands, $match))->toBe(1);
        // The text is written as glyph numbers; the font's .ctg.z file has the glyph number of each letter.
        $letters = array_flip(unpack('n*', gzuncompress(file_get_contents(K_PATH_FONTS . 'dejavusans.ctg.z'))));
        $numbers = unpack('n*', strtr($match[1], ['\\(' => '(', '\\)' => ')', '\\\\' => '\\', '\\r' => "\r"]));
        $glyphs = implode('', array_map(static fn (int $number): string => mb_chr($letters[$number] - 1), $numbers));
        if ($joinsLetters) {
            expect($glyphs)->toMatch('/[\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFC}]/u');
        }
        $visual[] = trim(str_replace(["\u{200E}", "\u{200F}"], '', Normalizer::normalize($glyphs, Normalizer::FORM_KC)));
    }

    expect($visual[0])->toEndWith('7440')
        ->and($visual[1])->toStartWith('752-267-353 ')
        ->and($visual[1])->toEndWith($visualLabel)
        ->and($visual[2])->toContain('CF-00002')
        ->and($visual[2])->toContain('-$80.00');
})->with([
    'Arabic' => ['7440 – حي الكوثر – مكة المكرمة', 'الرقم الضريبي', 'مقرلا', true],
    'Hebrew' => ['7440 – רחוב הרצל – תל אביב', 'מספר מס', 'רפסמ', false],
    'Persian' => ['7440 – خیابان آزادی – تهران', 'شماره مالیاتی', 'هرامش', true],
]);

test('a right-to-left document gets its table cells turned around and each note line in one piece', function (): void {
    $html = '<table><tr><td width="60%">أ</td><td>2</td></tr></table>'
        . '<div><p><strong>كله</strong></p><p>قبل <strong>وسط</strong> <strong>ثم <a href="https://example.com/a">هنا</a></strong> بعد <a href="mailto:a@example.com">' . RtlPdf::text(true)('a@example.com') . '</a></p><b>البنك:</b> Bank</div>';
    $write = static function (bool $rtl) use ($html): string {
        $written = '';
        $pdf = Mockery::mock(TCPDF::class);
        $pdf->shouldReceive('getRTL')->andReturn($rtl);
        $pdf->shouldReceive('writeHTML')->once()->andReturnUsing(static function (string $html) use (&$written): void {
            $written = $html;
        });
        RtlPdf::write($pdf, $html);

        return $written;
    };

    expect($write(false))->toBe($html)
        ->and($write(true))->toBe('<table><tr><td>2</td><td width="60%">أ</td></tr></table>'
            . '<div><p><strong>كله</strong></p><p>قبل وسط ثم هنا (https://example.com/a) بعد ' . RtlPdf::text(true)('a@example.com') . '</p><b>البنك:</b>&nbsp;Bank</div>');
});
