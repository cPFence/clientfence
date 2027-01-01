<?php

declare(strict_types=1);

namespace ClientFence\Mod\Invoice;

/**
 * ClientFence: the PDF documents built with TCPDF (the account statement, quotes) in the language
 * of the reader, right to left for Arabic and Hebrew.
 *
 * TCPDF, not Dompdf (which invoice PDFs use): TCPDF joins Arabic letters and lays out right-to-left
 * text with the Unicode bidirectional algorithm. The font is DejaVu Sans (library/ClientFence/PdfFonts),
 * which has Latin, Arabic and Hebrew letters, or a font from SCRIPT_FONTS for a script it lacks.
 */
final class RtlPdf
{
    /** Languages written right to left. */
    public const RTL_LANGUAGES = \ClientFence\Twig\Extension\RtlDateExtension::RTL_LANGUAGES;

    /**
     * Fonts for scripts DejaVu Sans lacks, by locale or language: FreeSans (Devanagari, Bengali, for
     * names in a PDF labelled in English), FreeSerif (Thai, and Urdu's own letters) and the CID fonts whose letters the PDF reader supplies.
     */
    public const SCRIPT_FONTS = [
        'hi' => 'freesans', 'bn' => 'freesans', 'th' => 'freeserif', 'ur' => 'freeserif', 'ko' => 'cid0kr', 'ja' => 'cid0jp',
        'zh' => 'cid0cs', 'zh_TW' => 'cid0ct', 'zh_HK' => 'cid0ct',
    ];

    /** Languages whose PDFs are labelled in English: TCPDF cannot join their letters (or has no font for them). */
    public const ENGLISH_LANGUAGES = ['hi', 'bn', 'kn'];

    /** The locale a PDF's labels are written in. */
    public static function labels(string $locale): string
    {
        return in_array(strtolower(substr($locale, 0, 2)), self::ENGLISH_LANGUAGES, true) ? 'en_US' : $locale;
    }

    public static function isRtl(string $locale): bool
    {
        return in_array(strtolower(substr($locale, 0, 2)), self::RTL_LANGUAGES, true);
    }

    /**
     * CF-403: writes a Y-m-d date in the site's date format (month names in the label language), as
     * the same calendar day in every timezone; while none is chosen, unchanged, as the quote and
     * statement PDFs always printed it.
     *
     * @return callable(string): string
     */
    public static function day(string $locale): callable
    {
        $pattern = \ClientFence\Twig\Extension\RtlDateExtension::datePattern();
        $formatter = new \IntlDateFormatter(self::labels($locale), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, 'UTC', pattern: $pattern);

        return static fn (string $date): string => $pattern === null ? $date : (string) $formatter->format(new \DateTimeImmutable($date, new \DateTimeZone('UTC')));
    }

    /**
     * A new document with one page: the paper size of invoice PDFs (invoice_document_format), no
     * header or footer, DejaVu Sans (or the SCRIPT_FONTS font) 9 pt, 15 mm margins, right to left for those languages.
     */
    public static function document(\Pimple\Container $di, string $locale, string $title): \TCPDF
    {
        $rtl = self::isRtl($locale);
        $system = $di['mod_service']('system');
        $company = $system->getCompany();
        $format = strtoupper((string) $system->getParamValue('invoice_document_format', 'A4'));

        $pdf = new \TCPDF('P', 'mm', in_array($format, ['A4', 'LETTER', 'LEGAL'], true) ? $format : 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetCreator('ClientFence');
        $pdf->SetAuthor((string) ($company['name'] ?? ''));
        $pdf->SetTitle($title);
        $pdf->setRTL($rtl);
        $pdf->setLanguageArray(['a_meta_charset' => 'UTF-8', 'a_meta_dir' => $rtl ? 'rtl' : 'ltr', 'a_meta_language' => explode('_', $locale)[0], 'w_page' => '']);
        $pdf->SetFont(self::SCRIPT_FONTS[$locale] ?? self::SCRIPT_FONTS[strtolower(substr($locale, 0, 2))] ?? 'dejavusans', '', 9);
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->AddPage();

        return $pdf;
    }

    /** The logo at the start side, 15 mm high, with the text below it. */
    public static function logo(\TCPDF $pdf, string $logo): void
    {
        if ($logo === '') {
            return;
        }
        $svg = str_starts_with($logo, 'data:image/svg+xml;');
        if (str_starts_with($logo, 'data:')) {
            $logo = '@' . base64_decode(explode(',', $logo, 2)[1]);
        }
        $side = $pdf->getRTL() ? 'R' : 'L';
        if ($svg) {
            $pdf->ImageSVG(self::groupSvgLogo($logo), null, null, 0, 15, '', 'N', $side);
            // Drawing an SVG leaves the library's own font selected.
            $pdf->SetFont($pdf->getFontFamily(), '', 9);
        } else {
            $pdf->Image($logo, null, null, 0, 15, '', '', 'N', false, 300, $side);
        }
        $pdf->Ln(3);
    }

    // ClientFence: ImageSVG honours presentation attributes on a group but ignores them on the outer svg.
    private static function groupSvgLogo(string $logo): string
    {
        $quoted = '(?:"[^"]*"|\'[^\']*\')';
        if (!preg_match("~<!--.*?-->(*SKIP)(*F)|<svg(?=[\s>])(?:$quoted|[^>\"']++)*>~s", $logo, $tag, PREG_OFFSET_CAPTURE)) {
            return $logo;
        }
        [$opening, $start] = $tag[0];
        $end = strrpos($logo, '</svg');
        if ($end === false || $end < $start || str_ends_with($opening, '/>')) {
            return $logo;
        }
        if (!preg_match_all("~$quoted(*SKIP)(*F)|\s+(?:(?:fill|stroke)(?:-[\w-]+)?|style)\s*=\s*$quoted~", $opening, $attributes)) {
            return $logo;
        }
        // The library draws nothing in currentColor, which is black in a picture on its own.
        $group = '<g' . str_ireplace('currentColor', '#000000', implode('', $attributes[0])) . '>';
        $logo = substr_replace($logo, '</g>', $end, 0);

        return substr_replace($logo, $group, $start + strlen($opening), 0);
    }

    /**
     * Writes the document's HTML. In a right-to-left document TCPDF 7 neither mirrors tables nor keeps the order of a line
     * made of several pieces (bold, a link) in a box or table, so the cells are turned around here, a link becomes its
     * text and address, and a piece inside a sentence of a note becomes plain text. The <b> labels stay; only their space needs help.
     */
    public static function write(\TCPDF $pdf, string $html): void
    {
        if ($pdf->getRTL()) {
            $dom = new \DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8"?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
            foreach ($dom->getElementsByTagName('tr') as $row) {
                $row->replaceChildren(...array_reverse(iterator_to_array($row->childNodes)));
            }
            foreach (iterator_to_array($dom->getElementsByTagName('a')) as $link) {
                $address = $link->getAttribute('href');
                $link->replaceWith($link->textContent . (str_ends_with($address, str_replace(["\u{202A}", "\u{200E}", "\u{202C}"], '', $link->textContent)) ? '' : ' (' . $address . ')'));
            }
            $others = static fn (string $axis): string => $axis . '-sibling::node()[normalize-space()]';
            /** @var \DOMElement $piece */
            foreach ((new \DOMXPath($dom))->query('//*[self::strong or self::em or self::s or self::del or self::code][' . $others('preceding') . ' or ' . $others('following') . ']') as $piece) {
                $piece->replaceWith($piece->textContent);
            }
            $html = str_replace('</b> ', '</b>&nbsp;', implode('', array_map($dom->saveHTML(...), iterator_to_array($dom->getElementsByTagName('body')->item(0)->childNodes))));
        }
        $pdf->writeHTML($html, true, false, true, false, '');
    }

    /** A word of Latin letters or digits, with its punctuation ("UI", "LNK-308", "-$80.00"). */
    private const LATIN_WORD = '[^\s\p{Arabic}\p{Hebrew}]*[\p{Latin}0-9][^\s\p{Arabic}\p{Hebrew}]*';
    private const DIGIT_WORD = '/[^\s\p{Arabic}\p{Hebrew}]*[0-9][^\s\p{Arabic}\p{Hebrew}]*/u';
    /** The longest run of Latin words embedded whole in mixed text. */
    private const RUN_MAX = 30;

    /**
     * Text for the document's HTML, escaped. In a right-to-left document TCPDF's bidi splits
     * "CF-00002", reverses "+20 100 000 0000" and swaps the words of "UI design", so a value with
     * no right-to-left letters (an email, a phone number, an amount) is embedded left to right as a
     * whole. In mixed text a short run of Latin words (up to RUN_MAX characters, which fits a table
     * cell) is embedded whole, and in a longer run each word with a digit ("LNK-308", "-$80.00"):
     * TCPDF cannot wrap a long embedding inside right-to-left text, so put long Latin text (a
     * payment method, a note) on a line of its own. The mark after each embedding start keeps a
     * leading sign in place.
     *
     * @return \Closure(mixed): string
     */
    public static function text(bool $rtl): \Closure
    {
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $embed = static fn (string $run): string => "\u{202A}\u{200E}" . $run . "\u{202C}";

        return static function (mixed $value) use ($escape, $embed, $rtl): string {
            $value = (string) $value;
            if (!$rtl || $value === '') {
                return $escape($value);
            }
            if (preg_match('/[\p{Arabic}\p{Hebrew}]/u', $value) !== 1) {
                return $escape($embed($value));
            }

            // TCPDF infers paragraph direction from the first strong character, including an embedded LRM.
            return $escape("\u{200F}" . (string) preg_replace_callback('/' . self::LATIN_WORD . '(?:[ \t]+' . self::LATIN_WORD . ')*/u', static function (array $m) use ($embed): string {
                $run = $m[0];
                $words = preg_match('/\s/', $run) === 1;
                if ($words && mb_strlen($run) > self::RUN_MAX) {
                    return (string) preg_replace_callback(self::DIGIT_WORD, static fn (array $d): string => $embed($d[0]), $run);
                }

                // One word without digits needs no embedding.
                return $words || preg_match('/[0-9]/', $run) === 1 ? $embed($run) : $run;
            }, $value));
        };
    }

    /**
     * An amount as the client area shows it (Latin digits, Palisade's money macro), so pages, PDFs
     * and the numbers clients type agree in every language.
     */
    public static function money(\Pimple\Container $di, float $amount, string $currency): string
    {
        return (string) $di['mod_service']('currency')->formatCurrency($amount, $currency, [], 'en_US');
    }
}
