<?php

namespace Exceedone\Exment\Services\Report;

use Exceedone\Exment\Services\Document\DocumentPdf;
use Exceedone\Exment\Services\Document\DocumentPrinter;
use Exceedone\Exment\Services\Document\DocumentRenderer;
use InvalidArgumentException;
use TCPDF;

/** Plan in millimetres before drawing so page counts and page totals are exact. */
final class Printer
{
    /** @var list<array<string,mixed>> */
    private array $pages = [];
    private float $y = 0;
    private float $bottom;
    private string $font;
    private TCPDF $pdf;
    private int $drawn = 0;

    public function __construct(private Layout $layout)
    {
        $d = $layout->definition;
        $this->bottom = $d['height'] - $d['margin'] - $layout->heights['footer'];
    }

    private function start(int $index): void
    {
        if (count($this->pages) >= 100) {
            throw new InvalidArgumentException();
        }
        $this->pages[] = ['start' => $index, 'end' => $index, 'blocks' => []];
        $this->y = $this->layout->definition['margin'];
        $this->place('header', $index);
    }

    private function place(string $band, int $index, int $start = 0, int $end = 0, int $level = 0): void
    {
        $h = $this->layout->heights[$band];
        if (!$h) {
            return;
        }
        $page = count($this->pages) - 1;
        $this->pages[$page]['blocks'][] = [$band, $index, $this->y, $start, $end, $level];
        $this->pages[$page]['end'] = $index;
        $this->y += $h;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<float>
     */
    private function detailHeights(array $rows): array
    {
        $heights = array_fill(0, count($rows), $this->layout->heights['detail']);
        foreach ($this->layout->bands['detail'] as $item) {
            if (empty($item['grow'])) {
                continue;
            }
            $pdf = $this->pdf;
            $pdf->SetFont($this->font, $item['style'] ?? '', $item['size'] ?? 10);
            $pdf->setFontSpacing($item['spacing'] ?? 0);
            $pad = $item['pad'] ?? 0;
            $pdf->setCellPaddings($pad, $pad, $pad, $pad);
            foreach ($rows as $i => $row) {
                $value = $row[$item['field']];
                $text = is_array($value) ? implode(', ', $value) : (string)$value;
                if (!empty($item['vertical'])) {
                    $text = implode("\n", mb_str_split($text));
                }
                $heights[$i] = max($heights[$i], $item['y'] + $pdf->getStringHeight($item['w'], $text));
            }
        }
        return array_values($heights);
    }

    /** @param list<array<string,mixed>> $rows */
    private function plan(array $rows): void
    {
        $this->pages = [];
        $this->start(0);
        $this->place('first', 0);
        $groups = $this->layout->definition['groups'] ?? [];
        $h = $this->layout->heights;
        $heights = $this->detailHeights($rows);
        $ranges = [];
        $previous = [];
        foreach ($rows as $index => $row) {
            $current = array_map(static fn ($key) => $row[$key], $groups);
            $common = 0;
            while ($common < count($previous) && $previous[$common] === $current[$common]) {
                $common++;
            }
            for ($level = count($previous) - 1;$level >= $common;$level--) {
                $this->place('subtotal', $index - 1, $ranges[$level], $index - 1, $level);
            }
            $required = $heights[$index] + (count($groups) - $common) * $h['group'] + count($groups) * $h['subtotal'];
            $break = !$common && $groups && !empty($this->layout->definition['newpage']);
            if (!$common && $groups && !empty($this->layout->definition['keep'])) {
                $needed = $required;
                $previousKeys = $current;
                for ($next = $index + 1; isset($rows[$next]) && $rows[$next][$groups[0]] === $current[0]; $next++) {
                    $needed += $heights[$next];
                    $keys = array_map(static fn ($key) => $rows[$next][$key], $groups);
                    if ($keys !== $previousKeys) {
                        foreach ($keys as $level => $value) {
                            if ($previousKeys[$level] !== $value) {
                                $needed += (count($keys) - $level) * ($h['group'] + $h['subtotal']);
                                break;
                            }
                        }
                    }
                    $previousKeys = $keys;
                }
                $capacity = $this->bottom - $this->layout->definition['margin'] - $h['header'];
                $break = $break || ($needed <= $capacity && $this->y + $needed > $this->bottom);
            }
            foreach ($this->layout->bands['detail'] as $item) {
                if ($item['type'] === 'break' && (!isset($this->layout->conditions[$item['id']]) || $this->layout->conditions[$item['id']]->calculate($row))) {
                    $break = true;
                }
            }
            if ($index && ($break || $this->y + $required > $this->bottom + 0.001)) {
                $this->start($index);
                for ($level = 0;$level < $common;$level++) {
                    $this->place('group', $index, $ranges[$level], $index, $level);
                }
            }
            if ($this->y + $required > $this->bottom + 0.001) {
                throw new InvalidArgumentException();
            }
            for ($level = $common;$level < count($groups);$level++) {
                $ranges[$level] = $index;
                $this->place('group', $index, $index, $index, $level);
            }
            $this->place('detail', $index, $ranges[count($groups) - 1] ?? 0, $index);
            $page = count($this->pages) - 1;
            $lastBlock = count($this->pages[$page]['blocks']) - 1;
            $this->pages[$page]['blocks'][$lastBlock][10] = $heights[$index];
            $this->y += $heights[$index] - $h['detail'];
            $this->insertChildren($row, $index, count($groups) * $h['subtotal']);
            $previous = $current;
        }
        $last = count($rows) - 1;
        for ($level = count($groups) - 1;$level >= 0;$level--) {
            $this->place('subtotal', $last, $ranges[$level], $last, $level);
        }
        if ($this->y + $h['last'] > $this->bottom + 0.001) {
            $this->start($last);
        }
        $this->place('last', $last, 0, $last);
    }

    /** @param array<string,mixed> $row */
    private function insertChildren(array $row, int $index, float $reserve): void
    {
        foreach ($this->layout->bands['detail'] as $item) {
            $sub = $row['_sub'][$item['id']] ?? null;
            if (!$sub) {
                continue;
            }
            $condition = $this->layout->conditions[$item['id']] ?? null;
            if ($condition && !$condition->calculate($row)) {
                continue;
            }
            [$child,$lines] = $sub;
            $nested = new self($child);
            $nested->pdf = $this->pdf;
            $nested->font = $this->font;
            $nested->plan($lines);
            $scale = min(1.0, $item['w'] / ($child->definition['width'] - 2 * $child->definition['margin']));
            $left = $item['x'];
            $this->y += $item['y'] - $this->layout->heights['detail'];
            foreach ($nested->pages as $plan) {
                $blocks = $plan['blocks'];
                $blocks[] = ['footer', $plan['end'], 0, $plan['start'], $plan['end'], 0];
                foreach ($blocks as $block) {
                    [$kind,$line,,$start,$end,$level] = $block;
                    $owner = $block[6] ?? $child;
                    $factor = $scale * ($block[8] ?? 1.0);
                    $height = ($block[10] ?? $owner->heights[$kind]) * $factor;
                    if ($height <= 0) {
                        continue;
                    }
                    if ($this->y + $height + $reserve > $this->bottom) {
                        $this->start($index);
                    }
                    if ($this->y + $height + $reserve > $this->bottom) {
                        throw new InvalidArgumentException();
                    }
                    $page = count($this->pages) - 1;
                    $this->pages[$page]['blocks'][] = [$kind, $line, $this->y, $start, $end, $level, $owner, $block[7] ?? $lines,
                        $factor, $left + ($block[9] ?? 0) * $scale, $block[10] ?? null];
                    $this->y += $height;
                }
            }
            $this->y += $this->layout->heights['detail'] - $item['y'] - $item['h'];
        }
    }

    /** @param list<array<string,mixed>> $rows */
    public function render(array $rows, string $password = ''): DocumentPdf
    {
        $rows = $this->layout->filter($rows);
        if (!$rows) {
            throw new InvalidArgumentException();
        }
        $d = $this->layout->definition;
        $groups = $d['groups'] ?? [];
        if ($groups) {
            usort($rows, static function ($a, $b) use ($groups) {
                foreach ($groups as $key) {
                    if ($a[$key] !== $b[$key]) {
                        return strcmp((string)$a[$key], (string)$b[$key]);
                    }
                }
                return 0;
            });
        }
        [$this->font,$file,$fallback] = DocumentRenderer::font('embedded', [
            'font_file' => DocumentPrinter::fontFile(app()->getLocale()),
            'font_dir' => storage_path('app/document_fonts'),
        ]);
        $backdrop = base64_decode($d['backdrop'] ?? '');
        $isPdf = str_starts_with($backdrop, '%PDF-');
        $orientation = $d['width'] > $d['height'] ? 'L' : 'P';
        $size = [$d['width'], $d['height']];
        if ($isPdf) {
            [$pdf, $paint] = $this->openBackground($orientation, $size, $backdrop);
        } else {
            $pdf = new TCPDF($orientation, 'mm', $size, true, 'UTF-8', false);
        }
        $this->pdf = $pdf;
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);
        if ($password !== '') {
            $pdf->setProtection(['modify'], $password, null, 3);
        }
        if ($file) {
            foreach (['', 'B', 'I', 'BI'] as $style) {
                $pdf->AddFont($this->font, $style, $file);
            }
        }
        $this->plan($rows);
        $name = 'report';
        $this->drawn = 0;
        foreach ($this->pages as $page => $plan) {
            $pdf->AddPage();
            if (isset($paint)) {
                $paint();
            } elseif ($backdrop !== '') {
                $pdf->Image('@'.$backdrop, 0, 0, $d['width'], $d['height']);
            }
            $last = $plan['end'];
            $plan['blocks'][] = ['footer', $last, $this->bottom, $plan['start'], $last, 0];
            $pageRows = array_slice($rows, $plan['start'], $last - $plan['start'] + 1);
            foreach ($plan['blocks'] as $block) {
                [$band,$index,$y,$start,$end,$level] = $block;
                $owner = $block[6] ?? $this->layout;
                $records = $block[7] ?? $rows;
                $scope = array_slice($records, $start, $end - $start + 1);
                $context = [
                    'PAGE' => $page + 1, 'TOTALPAGES' => count($this->pages), 'ROWNUMBER' => $index + 1,
                    'GROUPCOUNT' => $scope, 'GROUPSUM' => $scope, 'PAGESUM' => isset($block[7]) ? $records : $pageRows,
                    'RUNNINGSUM' => array_slice($records, 0, $index + 1), 'PREVIOUS' => $records[$index - 1] ?? [], 'NEXT' => $records[$index + 1] ?? [],
                ];
                $row = $owner->calculate($records[$index], $context, $band);
                if (!isset($block[6]) && !$page && !$index && isset($row['filename'])) {
                    $name = preg_replace('/[^\pL\pN_-]+/u', '_', mb_substr((string)$row['filename'], 0, 60)) ?: 'report';
                }
                foreach ($owner->bands[$band] as $item) {
                    if (($item['level'] ?? 0) != $level || in_array($item['type'], ['break', 'subreport'], true)) {
                        continue;
                    }
                    $condition = $owner->conditions[$item['id']] ?? null;
                    if ($condition && !$condition->calculate($row, $context)) {
                        continue;
                    }
                    if (++$this->drawn > 10000) {
                        throw new InvalidArgumentException();
                    }
                    if ($item['type'] === 'image' && !empty($item['field'])) {
                        $item['image'] = $row['_pictures'][$item['field']] ?? null;
                        if (!$item['image']) {
                            continue;
                        }
                    }
                    $value = match ($item['type']) {
                        'formula' => $row[$item['id']],
                        'barcode' => !empty($item['expression']) ? $row[$item['id']] : (!empty($item['field']) ? $row[$item['field']] : ($item['text'] ?? '')),
                        'page' => ($page + 1).' / '.count($this->pages),
                        'date' => date('Y-m-d'),
                        default => !empty($item['field']) ? $row[$item['field']] : ($item['text'] ?? ''),
                    };
                    if (!empty($item['grow']) && isset($block[10])) {
                        $item['h'] = $block[10] - $item['y'];
                    }
                    if (isset($block[6])) {
                        $item['size'] = ($item['size'] ?? 10) * $block[8];
                        foreach (['x', 'y', 'w', 'h'] as $key) {
                            $item[$key] *= $block[8];
                        }
                        $item['x'] += $block[9];
                    }
                    if (in_array($item['type'], ['chart', 'pivot'], true)) {
                        $data = match ($band) {
                            'subtotal' => $scope,
                            'footer' => $context['PAGESUM'],
                            default => $records,
                        };
                        $grid = SummaryGrid::make($data, $item['category'], $item['field'], $item['type'] === 'pivot' ? $item['column'] : null);
                        $this->drawSummary($item, $d['margin'] + $item['x'], $y + $item['y'], $grid);
                        continue;
                    }
                    $this->draw($item, $d['margin'] + $item['x'], $y + $item['y'], is_array($value) ? implode(', ', $value) : (string)$value);
                }
            }
        }
        return new DocumentPdf($pdf->Output('', 'S'), count($this->pages), $name.'.pdf', $this->font, $fallback);
    }

    /**
     * @param array<string,mixed> $item
     * @param list<list<string>> $grid
     */
    private function drawSummary(array $item, float $x, float $y, array $grid): void
    {
        $chart = $item['type'] === 'chart';
        if (count($grid) < 2) {
            throw new InvalidArgumentException();
        }
        $width = $item['w'] / ($chart ? 4 : count($grid[0]));
        if ($chart) {
            array_shift($grid);
        }
        $height = $item['h'] / count($grid);
        if ($height < 2 || $width < 4 || ($this->drawn += count($grid) * count($grid[0])) > 10000) {
            throw new InvalidArgumentException();
        }
        $values = array_map('floatval', array_column($grid, 1));
        $low = min([0, ...$values]);
        $high = max([0, ...$values]);
        foreach ($grid as $i => $line) {
            $top = $y + $i * $height;
            if ($chart && $high > $low) {
                $unit = 2 * $width / ($high - $low);
                $this->pdf->SetFillColor(...$this->rgb($item['color'] ?? '#2864a7'));
                $this->pdf->Rect($x + $width + (min(0, $values[$i]) - $low) * $unit, $top + 0.2 * $height, abs($values[$i]) * $unit, 0.6 * $height, 'F');
            }
            foreach ($line as $j => $text) {
                $cell = ['type' => 'text', 'border' => !$chart, 'size' => $item['size'] ?? 9, 'w' => $width, 'h' => $height, 'align' => $j ? 'R' : 'L'];
                if (!$chart && !$i) {
                    $cell['background'] = '#e7edf3';
                }
                $this->draw($cell, $x + ($chart && $j ? 3 : $j) * $width, $top, $text);
            }
        }
    }

    /**
     * Keep optional FPDI types local to the integration.
     * @param array{float,float} $size
     * @return array{TCPDF,\Closure():void}
     */
    private function openBackground(string $orientation, array $size, string $backdrop): array
    {
        if (!class_exists(\setasign\Fpdi\Tcpdf\Fpdi::class) || !class_exists(\setasign\Fpdi\PdfParser\StreamReader::class)) {
            throw new InvalidArgumentException('PDF backgrounds require FPDI');
        }
        try {
            $pdf = $this->backgroundDriver(\setasign\Fpdi\Tcpdf\Fpdi::class, $orientation, $size);
            if (!method_exists($pdf, 'setSourceFile') || !method_exists($pdf, 'importPage') || !method_exists($pdf, 'useTemplate')) {
                throw new InvalidArgumentException();
            }
            $pdf->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($backdrop));
            $template = $pdf->importPage(1);
            return [$pdf, static function () use ($pdf, $template, $size): void {
                $pdf->useTemplate($template, 0, 0, $size[0], $size[1]);
            }];
        } catch (\Exception $e) {
            throw new InvalidArgumentException('Invalid background', 0, $e);
        }
    }

    /** @param array{float,float} $size */
    private function backgroundDriver(string $driver, string $orientation, array $size): TCPDF
    {
        if (!is_subclass_of($driver, TCPDF::class)) {
            throw new InvalidArgumentException();
        }
        return new $driver($orientation, 'mm', $size, true, 'UTF-8', false);
    }

    /** @return list<int> */
    private function rgb(string $color): array
    {
        return array_map(static fn ($v) => (int)hexdec($v), str_split(substr($color, 1), 2));
    }

    /** @param array<string,mixed> $item */
    private function draw(array $item, float $x, float $y, string $text): void
    {
        $p = $this->pdf;
        $w = $item['w'];
        $h = $item['h'];
        $p->StartTransform();
        $p->SetAlpha($item['opacity'] ?? 1);
        $p->Rotate($item['rotate'] ?? 0, $x + $w / 2, $y + $h / 2);
        $p->SetDrawColor(...$this->rgb($item['color'] ?? '#000000'));
        $p->SetTextColor(...$this->rgb($item['color'] ?? '#000000'));
        $fill = isset($item['background']);
        $p->SetFillColor(...$this->rgb($item['background'] ?? '#ffffff'));
        switch ($item['type']) {
            case 'line':
                $p->Line($x, $y, $x + $w, $y + $h);
                break;
            case 'ellipse':
                $p->Ellipse($x + $w / 2, $y + $h / 2, $w / 2, $h / 2, 0, 0, 360, $fill ? 'DF' : 'D');
                break;
            case 'rectangle':
                $p->Rect($x, $y, $w, $h, $fill ? 'DF' : 'D');
                break;
            case 'seal':
            case 'logo':
            case 'image':
                $p->Image('@'.base64_decode($item['image']), $x, $y, $w, $h);
                break;
            case 'barcode':
                $code = $item['code'] ?? 'C128';
                if ($text === '' || strlen($text) > 512) {
                    throw new InvalidArgumentException();
                }
                if (!empty($item['readable'])) {
                    $h -= 5;
                    if ($h < 3) {
                        throw new InvalidArgumentException();
                    }
                    $p->SetFont($this->font, '', 8);
                    $p->SetXY($x, $y + $h);
                    $p->Cell($w, 5, $text, 0, 0, 'C', false, '', 1);
                }
                if (in_array($code, ['DATAMATRIX', 'PDF417'], true) || str_starts_with($code, 'QRCODE')) {
                    $p->write2DBarcode($text, $code, $x, $y, $w, $h, ['padding' => $item['pad'] ?? 1, 'bgcolor' => [255, 255, 255]]);
                } else {
                    [$code,$text] = Barcode::encode($code, $text);
                    $p->write1DBarcode($text, $code, $x, $y, $w, $h, 0.35, ['fitwidth' => true, 'stretch' => true, 'hpadding' => $item['pad'] ?? 2, 'text' => false]);
                }
                break;
            default:
                if ($item['type'] === 'check') {
                    $text = $text ? '☑' : '□';
                }
                if (($item['format'] ?? '') === 'date') {
                    $text = mb_substr($text, 0, 10);
                }
                if (is_numeric($text) && in_array($item['format'] ?? '', ['yen', 'number', 'percent'], true)) {
                    if ($item['format'] === 'percent') {
                        $text = (new Formula('[n]*100'))->calculate(['n' => $text]).'%';
                    } else {
                        $parts = explode('.', $text, 2);
                        $parts[0] = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
                        $text = ($item['format'] === 'yen' ? '¥' : '').implode('.', $parts);
                    }
                }
                if ($item['vertical'] ?? false) {
                    $text = implode("\n", mb_str_split($text));
                }
                $pad = $item['pad'] ?? 0;
                $p->setCellPaddings($pad, $pad, $pad, $pad);
                $p->setFontSpacing($item['spacing'] ?? 0);
                $p->SetFont($this->font, $item['style'] ?? '', $item['size'] ?? 10);
                $p->MultiCell($w, $h, $text, (int)($item['border'] ?? false), $item['align'] ?? 'L', $fill, 1, $x, $y, true, 0, false, true, $h, $item['valign'] ?? 'M', $item['fit'] ?? true);
        }
        $p->StopTransform();
    }
}
