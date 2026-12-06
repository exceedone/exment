<?php

namespace Exceedone\Exment\Services\SiteSpec;

/**
 * The design document as a PDF (TCPDF, as the audit report): the cover, then a table for each
 * part, with the same rows as the Excel book. The diagrams are in the Markdown only. A part of
 * more than ROWS_MAX rows shows the first ones and says that the Excel book has them all.
 */
class PdfWriter
{
    public const ROWS_MAX = 2000;

    /** @param array<string, mixed> $spec */
    public static function write(array $spec): string
    {
        $t = fn (string $key, array $params = []) => strval(exmtrans('site_spec.' . $key, $params));
        $yes = $t('yes');
        $cover = $spec['cover'];

        $pdf = new \TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('Exment');
        $pdf->SetTitle($t('title', ['site' => $cover['site_name']]));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(true, 12);
        $pdf->SetFont(static::font(), '', 8);
        $pdf->AddPage();

        $pdf->writeHTML('<h1>' . e($t('title', ['site' => $cover['site_name']])) . '</h1>'
            . '<p>' . e($t('cover.version')) . ': ' . e($cover['version'])
            . '<br>' . e($t('cover.at')) . ': ' . e($cover['at'])
            . '<br>' . e($t('cover.by')) . ': ' . e($cover['by'])
            . '<br>' . e($t('cover.tables')) . ': ' . e(strval($cover['tables'])) . '</p>'
            . '<p>' . e($t('secret_note')) . '<br>' . e($t('pdf_diagrams')) . '</p>');

        foreach ($spec['sections'] as $section => $data) {
            $html = '<h2>' . e($t('sections.' . $section)) . '</h2>';
            if (is_array($data) && !empty($data['error'])) {
                $pdf->writeHTML($html . '<p>' . e($t('error')) . '</p>');
                continue;
            }
            [$head, $rows] = ExcelWriter::rows($section, $data, $t, $yes);
            if (count($rows) === 0) {
                $pdf->writeHTML($html . '<p>' . e($t('none')) . '</p>');
                continue;
            }
            $html .= '<table border="0.3" cellpadding="2"><thead><tr style="background-color:#eeeeee;">';
            foreach ($head as $label) {
                $html .= '<th>' . e($label) . '</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach (array_slice($rows, 0, static::ROWS_MAX) as $row) {
                $html .= '<tr nobr="true">';
                foreach ($row as $cell) {
                    $html .= '<td>' . e(strval($cell)) . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
            if (count($rows) > static::ROWS_MAX) {
                $html .= '<p>' . e($t('pdf_more', ['count' => static::ROWS_MAX, 'total' => count($rows)])) . '</p>';
            }
            $pdf->writeHTML($html);
        }
        return strval($pdf->Output('', 'S'));
    }

    /** A font of TCPDF with the letters of the language (and the Latin ones), as the audit report. */
    protected static function font(): string
    {
        switch (\App::getLocale()) {
            case 'vi':
                return 'dejavusans';
            case 'ko':
                return 'cid0kr';
            case 'zh_CN':
                return 'cid0cs';
        }
        return 'cid0jp';
    }
}
