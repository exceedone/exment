<?php

namespace Exceedone\Exment\Services\SiteSpec;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The design document as an Excel book: a sheet for the cover and one for each part, a row for
 * each item (the columns of the tables on one sheet).
 */
class ExcelWriter
{
    /**
     * Write the book to a file.
     *
     * @param array<string, mixed> $spec
     */
    public static function write(array $spec, string $path): void
    {
        $t = fn (string $key, array $params = []) => strval(exmtrans('site_spec.' . $key, $params));
        $yes = $t('yes');
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);
        $cover = $spec['cover'];
        static::sheet($book, $t('cover.sheet'), [$t('cover.item'), $t('cover.value')], [
            [$t('title', ['site' => $cover['site_name']]), ''],
            [$t('cover.version'), $cover['version']],
            [$t('cover.at'), $cover['at']],
            [$t('cover.by'), $cover['by']],
            [$t('cover.tables'), strval($cover['tables'])],
            [$t('secret_note'), ''],
        ]);
        foreach ($spec['sections'] as $section => $data) {
            $title = $t('sections.' . $section);
            if (is_array($data) && !empty($data['error'])) {
                static::sheet($book, $title, [$title], [[$t('error')]]);
                continue;
            }
            [$head, $rows] = static::rows($section, $data, $t, $yes);
            static::sheet($book, $title, $head, $rows);
        }
        (new Xlsx($book))->save($path);
    }

    /**
     * @param mixed $data
     * @return array{0: string[], 1: array<int, array<int, string>>}
     */
    protected static function rows(string $section, $data, \Closure $t, string $yes): array
    {
        switch ($section) {
            case 'tables':
                $rows = [];
                foreach ($data as $table) {
                    foreach ($table['columns'] as $c) {
                        $rows[] = [$table['label'], $table['name'], $c['name'], $c['label'], $c['type_label'], $c['required'] ? $yes : '', $c['unique'] ? $yes : '', $c['index'] ? $yes : '', $c['multiple'] ? $yes : '', $c['encrypted'] ? $yes : '', $c['choices'], $c['formula'], $c['description']];
                    }
                }
                return [[$t('table.label'), $t('table.name'), $t('column.name'), $t('column.label'), $t('column.type'), $t('column.required'), $t('column.unique'), $t('column.index'), $t('column.multiple'), $t('column.encrypted'), $t('column.choices'), $t('column.formula'), $t('column.description')], $rows];
            case 'relations':
                $rows = array_map(fn ($r) => [$r['parent_label'], $r['child_label'], $t('relation.' . $r['type']), ''], $data['relations']);
                foreach ($data['links'] as $l) {
                    $rows[] = [$l['from'], $l['to'], $t('relation.link'), $l['column']];
                }
                return [[$t('relation.parent'), $t('relation.child'), $t('relation.type'), $t('relation.column')], $rows];
            case 'forms':
                $rows = [];
                foreach ($data as $form) {
                    foreach ($form['blocks'] as $block) {
                        $rows[] = [$form['table'], $form['name'] . ($form['default'] ? ' (' . $t('default') . ')' : ''), $block['label'] !== '' ? $block['label'] : $block['table'], $block['available'] ? $yes : '', implode(', ', $block['items'])];
                    }
                }
                return [[$t('view.table'), $t('form.name'), $t('form.block'), $t('form.available'), $t('form.items')], $rows];
            case 'views':
                return [[$t('view.table'), $t('view.name'), $t('view.kind'), $t('view.columns'), $t('view.filters'), $t('view.sorts')], array_map(fn ($v) => [$v['table'], $v['name'] . ($v['default'] ? ' (' . $t('default') . ')' : ''), $v['kind'], implode(', ', $v['columns']), implode(' / ', $v['filters']), implode(', ', $v['sorts'])], $data)];
            case 'workflows':
                $rows = [];
                foreach ($data as $w) {
                    foreach ($w['actions'] as $a) {
                        $rows[] = [$w['name'], implode(', ', $w['tables']), $a['name'], $a['from'], $a['to']];
                    }
                }
                return [[$t('workflow.name'), $t('view.table'), $t('workflow.action'), $t('workflow.from'), $t('workflow.to')], $rows];
            case 'notifies':
                return [[$t('notify.name'), $t('notify.trigger'), $t('notify.table'), $t('notify.active'), $t('notify.actions')], array_map(fn ($n) => [$n['name'], $n['trigger'], $n['table'], $n['active'] ? $yes : '', implode(' / ', $n['actions'])], $data)];
            case 'permissions':
                $rows = [];
                foreach ($data as $g) {
                    if (count($g['system']) > 0) {
                        $rows[] = [$g['name'], strval($g['members']), $t('permission.system'), implode(', ', $g['system'])];
                    }
                    foreach ($g['tables'] as $table => $labels) {
                        $rows[] = [$g['name'], strval($g['members']), $table, implode(', ', $labels)];
                    }
                    if (count($g['system']) + count($g['tables']) === 0) {
                        $rows[] = [$g['name'], strval($g['members']), '', ''];
                    }
                }
                return [[$t('permission.group'), $t('permission.member_count'), $t('permission.target'), $t('permission.permissions')], $rows];
            case 'menus':
                return [[$t('menu.title'), $t('menu.type')], array_map(fn ($m) => [str_repeat('　', $m['depth']) . $m['title'], $m['type']], $data)];
            case 'plugins':
                return [[$t('plugin.name'), $t('plugin.version'), $t('plugin.active')], array_map(fn ($p) => [$p['name'], $p['version'], $p['active'] ? $yes : ''], $data)];
            case 'features':
                return [[$t('feature.name'), $t('feature.key'), $t('feature.enabled')], array_map(fn ($f) => [$f['label'], $f['key'], $f['enabled'] ? $yes : ''], $data)];
            default:
                return [[$t('setting.name'), $t('setting.group'), $t('setting.value')], array_map(fn ($s) => [$s['name'], $s['group'], $s['value']], (array) $data)];
        }
    }

    /**
     * @param string[] $head
     * @param array<int, array<int, string>> $rows
     */
    protected static function sheet(Spreadsheet $book, string $title, array $head, array $rows): Worksheet
    {
        $sheet = $book->createSheet();
        // a title of a sheet: 31 characters at most, without : \ / ? * [ ]
        $sheet->setTitle(mb_substr(str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $title), 0, 31));
        // every cell as a string: a value that begins with "=" is not a formula
        foreach (array_merge([$head], $rows) as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                $sheet->setCellValueExplicit([$c + 1, $r + 1], strval($value), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        return $sheet;
    }
}
