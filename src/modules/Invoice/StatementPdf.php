<?php

declare(strict_types=1);

namespace ClientFence\Mod\Invoice;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * ClientFence: the account statement (Statement.php) as a PDF, in the language of the request
 * (RtlPdf: TCPDF, right to left for Arabic and Hebrew). An installed custom-statement.twig replaces
 * this layout (CustomPdf).
 */
final class StatementPdf
{
    /** Languages written right to left. */
    public const RTL_LANGUAGES = RtlPdf::RTL_LANGUAGES;

    public static function response(\Pimple\Container $di, array $statement, string $locale): Response
    {
        $name = 'statement-' . $statement['client']['id'] . ($statement['to'] !== '' ? '-' . $statement['to'] : '') . '.pdf';
        $response = new Response(self::render($di, $statement, $locale));
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public static function render(\Pimple\Container $di, array $statement, string $locale): string
    {
        // On the client's site (ClientFence\Site::forDocument()).
        return \ClientFence\Site::within($di, \ClientFence\Site::forDocument($di, 'client', (int) $statement['client']['id']), static fn (): string => \ClientFence\Translate::with(RtlPdf::labels($locale), static function () use ($di, $statement, $locale): string {
            // ClientFence core patch: PDF presentation uses the statement's owning site.
            $presentation = PdfPresentation::resolve($di, 'statement', $locale);
            // The seller name and address in the statement client's language (GitHub #51).
            $company = $di['mod_service']('system')->getCompany($statement['client']['lang'] ?: null);
            // ClientFence core patch (CF-1066): the company logo, as on invoices; a brand's page promises none without its own PDF logo.
            $logo = \ClientFence\Site::current($di)->key === null ? $di['mod_service']('invoice')->pdfLogo($presentation, $company) : ($presentation['logo'] ?? '');
            if (CustomPdf::wanted('statement', $presentation)) {
                // Dompdf has the fonts for every language: labels in $locale, as custom invoices.
                return \ClientFence\Translate::with($locale, static fn (): string => CustomPdf::render($di, 'statement', [
                    'statement' => $statement, 'company' => $company, 'logo_source' => $logo, 'locale' => $locale, 'today' => date('Y-m-d'),
                ]));
            }
            $pdf = RtlPdf::document($di, $locale, __trans('Account statement'));
            RtlPdf::logo($pdf, $logo);
            $money = static fn (float $amount): string => RtlPdf::money($di, $amount, $statement['currency']);
            RtlPdf::write($pdf, self::html($statement, $company, $money, RtlPdf::isRtl($locale), RtlPdf::day($locale)));

            return $pdf->Output('statement.pdf', 'S');
        }));
    }

    public static function isRtl(string $locale): bool
    {
        return RtlPdf::isRtl($locale);
    }

    private static function html(array $statement, array $company, callable $money, bool $rtl, callable $day): string
    {
        // In right-to-left documents RtlPdf::write() mirrors the columns; the amounts keep to the end side.
        $end = $rtl ? 'left' : 'right';
        $start = $rtl ? 'right' : 'left';
        $text = RtlPdf::text($rtl);

        $seller = array_filter([
            $company['name'] ?? '',
            trim(($company['address_1'] ?? '') . ' ' . ($company['address_2'] ?? '') . ' ' . ($company['address_3'] ?? '')),
            $company['email'] ?? '',
            $company['tel'] ?? '',
        ], static fn ($line): bool => trim((string) $line) !== '');
        $client = $statement['client'];
        $buyer = array_filter([$client['company'], $client['name'], $client['email']], static fn ($line): bool => trim((string) $line) !== '');
        $period = $statement['from'] === '' && $statement['to'] === ''
            ? __trans('All dates')
            : ($statement['from'] ? $day($statement['from']) : __trans('Account opening')) . ' – ' . $day($statement['to'] ?: date('Y-m-d'));

        $html = '<h1 style="font-size:16pt;">' . $text(__trans('Account statement')) . '</h1>'
            . '<table cellpadding="2"><tr>'
            . '<td width="50%" align="' . $start . '"><b>' . $text(__trans('From')) . '</b><br>' . implode('<br>', array_map($text, $seller)) . '</td>'
            . '<td width="50%" align="' . $start . '"><b>' . $text(__trans('To')) . '</b><br>' . implode('<br>', array_map($text, $buyer)) . '<br>' . $text(__trans('Client number')) . ': ' . $text($client['id']) . '</td>'
            . '</tr></table><br>'
            . '<table cellpadding="2"><tr>'
            . '<td width="50%">' . $text(__trans('Statement period')) . ': ' . $text($period) . '</td>'
            . '<td width="20%">' . $text(__trans('Currency')) . ': ' . $text($statement['currency']) . '</td>'
            . '<td width="30%">' . $text(__trans('Date')) . ': ' . $text($day(date('Y-m-d'))) . '</td>'
            . '</tr></table><br>';

        $html .= '<table cellpadding="4" border="0.3" style="border-color:#bbbbbb;">'
            . '<tr style="background-color:#f2f4f7;">'
            . '<td width="25%">' . $text(__trans('Opening balance')) . '<br><b>' . $text($money($statement['opening'])) . '</b></td>'
            . '<td width="25%">' . $text(__trans('Billed')) . '<br><b>' . $text($money($statement['debit'])) . '</b></td>'
            . '<td width="25%">' . $text(__trans('Paid')) . '<br><b>' . $text($money($statement['credit'])) . '</b></td>'
            . '<td width="25%">' . $text(__trans('Closing balance')) . '<br><b>' . $text($money($statement['closing'])) . '</b></td>'
            . '</tr></table><br>';

        $html .= '<table cellpadding="3" border="0.3" style="border-color:#bbbbbb;">'
            . '<tr style="background-color:#f2f4f7;font-weight:bold;">'
            . '<td width="14%">' . $text(__trans('Date')) . '</td>'
            . '<td width="41%">' . $text(__trans('Description')) . '</td>'
            . '<td width="15%" align="' . $end . '">' . $text(__trans('Debit')) . '</td>'
            . '<td width="15%" align="' . $end . '">' . $text(__trans('Credit')) . '</td>'
            . '<td width="15%" align="' . $end . '">' . $text(__trans('Balance')) . '</td></tr>';
        if ($statement['from'] !== '') {
            $html .= '<tr><td>' . $text($day($statement['from'])) . '</td><td>' . $text(__trans('Opening balance')) . '</td><td></td><td></td>'
                . '<td align="' . $end . '">' . $text($money($statement['opening'])) . '</td></tr>';
        }
        foreach ($statement['lines'] as $line) {
            $detail = $line['detail'] !== null ? '<br><span style="color:#555555;font-size:8pt;">' . $text($line['detail']) . '</span>' : '';
            $html .= '<tr nobr="true"><td>' . $text($day($line['date'])) . '</td><td>' . $text($line['title']) . $detail . '</td>'
                . '<td align="' . $end . '">' . ($line['debit'] > 0 ? $text($money($line['debit'])) : '') . '</td>'
                . '<td align="' . $end . '">' . ($line['credit'] > 0 ? $text($money($line['credit'])) : '') . '</td>'
                . '<td align="' . $end . '">' . $text($money($line['balance'])) . '</td></tr>';
        }
        if ($statement['lines'] === []) {
            $html .= '<tr><td colspan="5">' . $text(__trans('No invoices, payments or credit in this period.')) . '</td></tr>';
        }
        $html .= '<tr style="font-weight:bold;"><td></td><td>' . $text(__trans('Closing balance')) . '</td>'
            . '<td align="' . $end . '">' . $text($money($statement['debit'])) . '</td>'
            . '<td align="' . $end . '">' . $text($money($statement['credit'])) . '</td>'
            . '<td align="' . $end . '">' . $text($money($statement['closing'])) . '</td></tr></table>';

        return $html . '<p style="color:#666666;font-size:8pt;">' . $text(__trans('A balance below zero is the amount due; above zero is account credit.')) . '</p>';
    }
}
