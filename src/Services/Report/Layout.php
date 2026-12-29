<?php

namespace Exceedone\Exment\Services\Report;

use InvalidArgumentException;

/** The same validation is used for drafts, imports, previews and published definitions. */
final class Layout
{
    public const TYPES = ['text', 'field', 'formula', 'line', 'rectangle', 'ellipse', 'check', 'barcode', 'page', 'date', 'break', 'image', 'seal', 'logo', 'subreport', 'chart', 'pivot'];
    public const BANDS = ['first', 'header', 'group', 'detail', 'subtotal', 'footer', 'last'];
    public const CODES = ['QRCODE,H', 'QRCODE,Q', 'QRCODE,M', 'QRCODE,L', 'DATAMATRIX', 'PDF417', 'C128', 'C39', 'EAN8', 'EAN13', 'I25', 'CODABAR', 'GS1-128', 'ITF-14'];
    /** @var array<string,Formula> */
    private array $formulas = [];
    /** @var array<string,Formula> */
    public array $conditions = [];
    /** @var list<string> */
    public array $fields = [];
    /** @var list<string> */
    public array $images = [];
    /** @var array<string,list<array<string,mixed>>> */
    public array $bands = [];
    /** @var array<string,float> */
    public array $heights = [];

    /** @var array<string,float> */
    public readonly array $margins;

    /** @param array<string,mixed> $definition */
    public function __construct(public readonly array $definition, DataSource $source)
    {
        $d = $definition;
        $this->check(strlen(json_encode($d, JSON_THROW_ON_ERROR)) <= 1048576);
        $this->check(!array_diff(array_keys($d), ['version', 'table', 'detail', 'width', 'height', 'margin', 'items', 'groups', 'heights', 'filters', 'filename', 'matches', 'backdrop', 'event', 'keep', 'newpage', 'margins']));
        $this->check(($d['version'] ?? null) === 1 && is_int($d['table'] ?? null) && is_string($d['detail'] ?? ''));
        $this->check(is_array($d['matches'] ?? []));
        if (isset($d['backdrop'])) {
            $this->check(is_string($d['backdrop']) && strlen($d['backdrop']) <= 750000);
            $bytes = base64_decode($d['backdrop'], true);
            if ($bytes === false) {
                throw new InvalidArgumentException();
            }
            if (str_starts_with($bytes, '%PDF-')) {
                $this->check(class_exists(\setasign\Fpdi\Tcpdf\Fpdi::class));
            } else {
                $this->checkImage($bytes);
            }
        }
        $source = $source->withMatches($d['matches'] ?? []);
        $source->target($d['table'], $d['detail'] ?? '');
        foreach (['width', 'height'] as $key) {
            $this->range($d[$key] ?? null, 25, 1000);
        }
        $this->range($d['margin'] ?? null, 0, min($d['width'], $d['height']) / 3);
        $sides = array_fill_keys(['top', 'right', 'bottom', 'left'], $d['margin']);
        $this->check(is_array($d['margins'] ?? []) && !array_diff_key($d['margins'] ?? [], $sides));
        $sides = ($d['margins'] ?? []) + $sides;
        foreach ($sides as $side => $value) {
            $this->range($value, 0, $d[in_array($side, ['left', 'right'], true) ? 'width' : 'height']);
        }
        $this->check($sides['left'] + $sides['right'] < $d['width']);
        $this->margins = array_map('floatval', $sides);
        $this->check(is_array($d['items'] ?? null) && array_is_list($d['items']) && count($d['items']) <= 250);
        $this->check(is_array($d['heights'] ?? null) && !array_diff(array_keys($d['heights']), self::BANDS));
        foreach (self::BANDS as $band) {
            $height = $d['heights'][$band] ?? 0;
            $this->range($height, 0, $d['height']);
            $this->heights[$band] = (float)$height;
            $this->bands[$band] = [];
        }
        $this->check($this->heights['detail'] >= 1 && array_sum($this->heights) + $sides['top'] + $sides['bottom'] <= $d['height'] + 0.001);
        $this->check(is_array($d['groups'] ?? []) && array_is_list($d['groups'] ?? []) && count($d['groups'] ?? []) <= 8);
        foreach ($d['groups'] ?? [] as $field) {
            $this->check(is_string($field));
            $this->fields[] = $field;
        }
        $this->check(is_array($d['filters'] ?? []) && array_is_list($d['filters'] ?? []) && count($d['filters'] ?? []) <= 16);
        foreach ($d['filters'] ?? [] as $f) {
            $this->check(is_array($f) && !array_diff(array_keys($f), ['field', 'op', 'value', 'prompt']) && is_string($f['field'] ?? null) && in_array($f['op'] ?? null, ['=', '<>', '>', '<', '>=', '<=', 'exists', 'missing'], true) && is_string($f['value'] ?? ''));
            $this->check(is_string($f['prompt'] ?? '') && mb_strlen($f['prompt'] ?? '') <= 80);
            if (trim($f['prompt'] ?? '') !== '') {
                $this->check(!in_array($f['op'], ['exists', 'missing'], true));
            }
            $this->fields[] = $f['field'];
        }
        $this->check(is_bool($d['keep'] ?? false) && is_bool($d['newpage'] ?? false));
        if (!empty($d['event'])) {
            $this->check(is_string($d['event']) && !self::prompts($d));
            $this->check(isset(ReportEvents::choices($source->table($d['table']))[$d['event']]));
        }
        if (isset($d['filename'])) {
            $this->check(is_string($d['filename']));
            $this->addFormula('filename', $d['filename']);
        }
        $seen = [];
        foreach ($d['items'] as $item) {
            $this->check(is_array($item) && !array_diff(array_keys($item), ['id', 'type', 'band', 'x', 'y', 'w', 'h', 'field', 'text', 'condition', 'size', 'color', 'background', 'style', 'align', 'valign', 'border', 'rotate', 'opacity', 'pad', 'spacing', 'font', 'leading', 'wrap', 'direction', 'vertical', 'fit', 'code', 'locked', 'group', 'image', 'format', 'level', 'report', 'keys', 'category', 'column', 'grow', 'readable', 'expression']));
            $id = $item['id'] ?? null;
            $this->check(is_string($id) && preg_match('/^f[0-9]{1,12}$/D', $id) && !isset($seen[$id]));
            $seen[$id] = true;
            $type = $item['type'] ?? '';
            $band = $item['band'] ?? '';
            $this->check(in_array($type, self::TYPES, true) && in_array($band, self::BANDS, true));
            foreach (['x', 'y', 'w', 'h'] as $key) {
                $this->range($item[$key] ?? null, in_array($key, ['w', 'h'], true) ? 0.1 : 0, 1000);
            }
            $this->check($item['x'] + $item['w'] <= $d['width'] - $sides['left'] - $sides['right'] + 0.001 && $item['y'] + $item['h'] <= $this->heights[$band] + 0.001);
            foreach (['size' => [3, 120], 'rotate' => [-360, 360], 'opacity' => [0, 1], 'pad' => [0, min($item['w'], $item['h']) / 2], 'spacing' => [0, 20], 'leading' => [1, 3], 'level' => [0, 7]] as $key => $limit) {
                $this->range($item[$key] ?? $limit[0], ...$limit);
            }
            foreach (['text', 'field', 'condition', 'group', 'image', 'style', 'color', 'background'] as $key) {
                $this->check(is_string($item[$key] ?? '') && strlen($item[$key] ?? '') <= ($key === 'image' ? 750000 : 4096));
            }
            $this->check(in_array($item['font'] ?? '', ['', 'dejavusans', 'dejavuserif', 'dejavusansmono'], true));
            $this->check(in_array($item['direction'] ?? '↘', ['↘', '↗', '→', '↓'], true));
            foreach (['border', 'wrap', 'fit', 'locked', 'vertical', 'grow', 'readable', 'expression'] as $key) {
                $this->check(is_bool($item[$key] ?? false));
            }
            foreach (['color', 'background'] as $key) {
                $this->check(preg_match('/^#[0-9a-f]{6}$/iD', $item[$key] ?? '#ffffff') === 1);
            }
            $this->check(preg_match('/^B?I?U?$/D', $item['style'] ?? '') === 1 && in_array($item['align'] ?? 'L', ['L', 'C', 'R'], true) && in_array($item['valign'] ?? 'M', ['T', 'M', 'B'], true));
            $this->check(in_array($item['code'] ?? 'C128', self::CODES, true) && in_array($item['format'] ?? 'text', ['text', 'yen', 'number', 'percent', 'date'], true));
            if ($type === 'subreport') {
                $this->check($band === 'detail' && is_int($item['report'] ?? null) && is_array($item['keys'] ?? null)
                    && array_is_list($item['keys']) && count($item['keys']) >= 1 && count($item['keys']) <= 8);
                foreach ($item['keys'] as $pair) {
                    $this->check(is_array($pair) && array_is_list($pair) && count($pair) === 2 && is_string($pair[0]) && is_string($pair[1]));
                }
            } else {
                $this->check(!isset($item['report']) && !isset($item['keys']));
            }
            if (in_array($type, ['pivot', 'chart'], true)) {
                $this->check(in_array($band, ['first', 'footer', 'subtotal', 'last'], true));
                foreach ($type === 'pivot' ? ['category', 'column', 'field'] : ['category', 'field'] as $axis) {
                    $this->check(is_string($item[$axis] ?? null) && $item[$axis] !== '');
                    $this->fields[] = $item[$axis];
                }
            }
            if (in_array($type, ['seal', 'logo'], true)) {
                // Only the issuer code belongs in the revision or the exported template.
                abort_unless(\Exceedone\Exment\Services\Features::allowed('document_layout'), 403);
                $this->check(!isset($item['image']));
                $model = $source->table($d['table'])->getValueModel() ?? throw new InvalidArgumentException();
                $context = new \Exceedone\Exment\Services\Document\ExmentDocumentContext($model, \Exment::user());
                $issuer = $context->issuer(trim($item['text'] ?? '') ?: null) ?? throw new InvalidArgumentException();
                abort_if($type === 'seal' && !$context->maySeal($issuer), 403);
                $uuid = $type === 'seal' ? $issuer->seal_file_uuid : $issuer->logo_file_uuid;
                $image = $context->image($uuid) ?? throw new InvalidArgumentException();
                $this->check(strlen($image) <= 1048576);
                $this->checkImage($image);
                $item['image'] = base64_encode($image);
            }
            if ($type === 'image' && !empty($item['field'])) {
                $this->check(!isset($item['image']));
                $this->images[] = $item['field'];
            } elseif ($type === 'image') {
                $image = base64_decode($item['image'] ?? '', true);
                $this->checkImage($image ?: '');
            }
            if (!empty($item['grow'])) {
                $this->check($type === 'field' && $band === 'detail');
            }
            if ($type === 'formula' || ($type === 'barcode' && !empty($item['expression']))) {
                $this->addFormula($id, $item['text'] ?? '');
            }
            if (($item['condition'] ?? '') !== '') {
                $this->conditions[$id] = new Formula($item['condition']);
            }
            if (($item['field'] ?? '') !== '' || $type === 'field') {
                $this->fields[] = $item['field'] ?? '';
            }
            $this->bands[$band][] = $item;
        }
        $pending = $this->formulas;
        $this->formulas = [];
        while ($pending) {
            $before = count($pending);
            foreach ($pending as $id => $formula) {
                if (!array_intersect($formula->fields, array_keys($pending))) {
                    $this->formulas[$id] = $formula;
                    unset($pending[$id]);
                }
            }
            $this->check(count($pending) < $before);
        }
        foreach (array_merge(array_values($this->formulas), array_values($this->conditions)) as $formula) {
            foreach ($formula->fields as $field) {
                if (!isset($this->formulas[$field])) {
                    $this->fields[] = $field;
                }
            }
        }
        $this->fields = array_values(array_unique($this->fields));
        foreach ($this->fields as $field) {
            $source->resolve($d['table'], $field);
        }
    }

    /**
     * @param array<string,mixed> $definition
     * @return array<int,string>
     */
    public static function prompts(array $definition): array
    {
        $prompts = [];
        foreach ($definition['filters'] ?? [] as $index => $filter) {
            $label = trim($filter['prompt'] ?? '');
            if ($label !== '') {
                $prompts[$index] = $label;
            }
        }
        return $prompts;
    }

    /** @param array<int,mixed> $parameters */
    public function bind(array $parameters, DataSource $source): self
    {
        $definition = $this->definition;
        $prompts = self::prompts($definition);
        $this->check(!array_diff_key($parameters, $prompts) && !array_diff_key($prompts, $parameters));
        foreach ($parameters as $index => $value) {
            $this->check(is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255);
            $definition['filters'][$index]['value'] = $value;
        }
        return $parameters ? new self($definition, $source) : $this;
    }

    private function checkImage(string $image): void
    {
        $info = @getimagesizefromstring($image);
        $this->check($info && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) && $info[0] * $info[1] <= 4000000);
    }

    private function addFormula(string $id, string $text): void
    {
        $this->formulas[$id] = new Formula($text);
    }

    private function check(bool $valid): void
    {
        if (!$valid) {
            throw new InvalidArgumentException();
        }
    }

    private function range(mixed $value, float $min, float $max): void
    {
        $this->check((is_int($value) || is_float($value)) && $value >= $min && $value <= $max);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public function calculate(array $row, array $context, ?string $band = null): array
    {
        $needed = ['filename' => true];
        if ($band !== null) {
            foreach ($this->bands[$band] as $item) {
                $needed[$item['id']] = true;
                foreach ($this->conditions[$item['id']]->fields ?? [] as $key) {
                    $needed[$key] = true;
                }
            }
            foreach (array_reverse($this->formulas, true) as $id => $formula) {
                if (isset($needed[$id])) {
                    foreach ($formula->fields as $field) {
                        $needed[$field] = true;
                    }
                }
            }
        }
        foreach ($this->formulas as $id => $formula) {
            if ($band !== null && !isset($needed[$id])) {
                continue;
            }
            $row[$id] = $formula->calculate($row, $context);
        }
        return $row;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public function filter(array $rows): array
    {
        foreach ($this->definition['filters'] ?? [] as $filter) {
            $rows = array_filter($rows, static function ($row) use ($filter) {
                $v = $row[$filter['field']];
                $value = $filter['value'] ?? '';
                if (is_array($v) && in_array($filter['op'], ['exists', 'missing'], true)) {
                    return ($filter['op'] === 'exists') === (count($v) > 0);
                }
                if (is_array($v)) {
                    throw new InvalidArgumentException();
                }
                if ($v === null) {
                    return $filter['op'] === 'missing';
                }
                return match ($filter['op']) {
                    'exists' => true, 'missing' => false,
                    '=' => (string)$v === $value, '<>' => (string)$v !== $value,
                    '>' => Formula::compare($v, $value) > 0,'<' => Formula::compare($v, $value) < 0,'>=' => Formula::compare($v, $value) >= 0,'<=' => Formula::compare($v, $value) <= 0,default => throw new InvalidArgumentException(),
                };
            });
        }
        return array_values($rows);
    }
}
