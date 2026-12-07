<?php

namespace Exceedone\Exment\Services\SiteSpec;

/**
 * The design document as Markdown: a heading for each part, tables of their rows, and the
 * relations and the workflows drawn with Mermaid (GitHub, VS Code and many editors draw them).
 */
class MarkdownWriter
{
    /** @param array<string, mixed> $spec */
    public static function write(array $spec): string
    {
        $t = fn (string $key, array $params = []) => strval(exmtrans('site_spec.' . $key, $params));
        $yes = $t('yes');
        $out = [];
        $cover = $spec['cover'];
        $out[] = '# ' . $t('title', ['site' => $cover['site_name']]);
        $out[] = '';
        $out[] = static::table([$t('cover.version'), $t('cover.at'), $t('cover.by'), $t('cover.tables')], [[$cover['version'], $cover['at'], $cover['by'], strval($cover['tables'])]]);
        $out[] = '> ' . $t('secret_note');
        foreach ($spec['sections'] as $section => $data) {
            $out[] = '';
            $out[] = '## ' . $t('sections.' . $section);
            $out[] = '';
            if (is_array($data) && !empty($data['error'])) {
                $out[] = $t('error');
                continue;
            }
            if ((is_array($data) && count($data) === 0)) {
                $out[] = $t('none');
                continue;
            }
            $out[] = static::{'write' . ucfirst($section)}($data, $t, $yes);
        }
        return implode("\n", $out) . "\n";
    }

    /** @param array<int, array<string, mixed>> $tables */
    protected static function writeTables(array $tables, \Closure $t, string $yes): string
    {
        $out = [];
        foreach ($tables as $table) {
            $out[] = '### ' . static::e($table['label']) . ' (`' . $table['name'] . '`)';
            if ($table['description'] !== '') {
                $out[] = '';
                $out[] = static::e($table['description']);
            }
            $out[] = '';
            $rows = array_map(fn ($c) => [
                '`' . $c['name'] . '`', $c['label'], $c['type_label'],
                $c['required'] ? $yes : '', $c['unique'] ? $yes : '', $c['index'] ? $yes : '', $c['multiple'] ? $yes : '', $c['encrypted'] ? $yes : '',
                $c['choices'], $c['formula'],
            ], $table['columns']);
            $out[] = static::table([$t('column.name'), $t('column.label'), $t('column.type'), $t('column.required'), $t('column.unique'), $t('column.index'), $t('column.multiple'), $t('column.encrypted'), $t('column.choices'), $t('column.formula')], $rows);
            $out[] = '';
        }
        return implode("\n", $out);
    }

    /** @param array<string, mixed> $data */
    protected static function writeRelations(array $data, \Closure $t, string $yes): string
    {
        $out = [];
        if (count($data['relations']) + count($data['links']) > 0) {
            $out[] = '```mermaid';
            $out[] = 'flowchart LR';
            foreach ($data['relations'] as $r) {
                $out[] = '  ' . static::id($r['parent']) . '["' . static::q($r['parent_label']) . '"] ' . ($r['type'] === 'many_to_many' ? '<-->' : '-->') . ' ' . static::id($r['child']) . '["' . static::q($r['child_label']) . '"]';
            }
            foreach ($data['links'] as $l) {
                $out[] = '  ' . static::id($l['from']) . ' -.->|' . static::q($l['column']) . '| ' . static::id($l['to']);
            }
            $out[] = '```';
            $out[] = '';
        }
        $out[] = static::table([$t('relation.parent'), $t('relation.child'), $t('relation.type')], array_map(fn ($r) => [$r['parent_label'], $r['child_label'], $t('relation.' . $r['type'])], $data['relations']));
        if (count($data['links']) > 0) {
            $out[] = '';
            $out[] = static::table([$t('relation.from'), $t('relation.column'), $t('relation.to')], array_map(fn ($l) => ['`' . $l['from'] . '`', '`' . $l['column'] . '`', '`' . $l['to'] . '`'], $data['links']));
        }
        return implode("\n", $out);
    }

    /** @param array<int, array<string, mixed>> $forms */
    protected static function writeForms(array $forms, \Closure $t, string $yes): string
    {
        $out = [];
        foreach ($forms as $form) {
            $out[] = '### ' . static::e($form['table']) . ' / ' . static::e($form['name']) . ($form['default'] ? ' (' . $t('default') . ')' : '');
            foreach ($form['blocks'] as $block) {
                $out[] = '- ' . static::e($block['label'] !== '' ? $block['label'] : $block['table']) . ($block['available'] ? '' : ' (' . $t('off') . ')') . ': ' . static::e(implode(', ', $block['items']));
            }
            $out[] = '';
        }
        return implode("\n", $out);
    }

    /** @param array<int, array<string, mixed>> $views */
    protected static function writeViews(array $views, \Closure $t, string $yes): string
    {
        return static::table([$t('view.table'), $t('view.name'), $t('view.kind'), $t('view.columns'), $t('view.filters'), $t('view.sorts')], array_map(fn ($v) => [
            $v['table'], $v['name'] . ($v['default'] ? ' (' . $t('default') . ')' : ''), $v['kind'], implode(', ', $v['columns']), implode(' / ', $v['filters']), implode(', ', $v['sorts']),
        ], $views));
    }

    /** @param array<int, array<string, mixed>> $workflows */
    protected static function writeWorkflows(array $workflows, \Closure $t, string $yes): string
    {
        $out = [];
        foreach ($workflows as $w) {
            $out[] = '### ' . static::e($w['name']) . (count($w['tables']) > 0 ? ' (' . static::e(implode(', ', $w['tables'])) . ')' : '');
            $out[] = '';
            $out[] = '```mermaid';
            $out[] = 'stateDiagram-v2';
            foreach ($w['actions'] as $a) {
                $out[] = '  ' . static::state($a['from']) . ' --> ' . static::state($a['to']) . ' : ' . static::q($a['name']);
            }
            $out[] = '```';
            $out[] = '';
            $out[] = static::table([$t('workflow.action'), $t('workflow.from'), $t('workflow.to')], array_map(fn ($a) => [$a['name'], $a['from'], $a['to']], $w['actions']));
            $out[] = '';
        }
        return implode("\n", $out);
    }

    /** @param array<int, array<string, mixed>> $notifies */
    protected static function writeNotifies(array $notifies, \Closure $t, string $yes): string
    {
        return static::table([$t('notify.name'), $t('notify.trigger'), $t('notify.table'), $t('notify.active'), $t('notify.actions')], array_map(fn ($n) => [
            $n['name'], $n['trigger'], $n['table'], $n['active'] ? $yes : '', implode(' / ', $n['actions']),
        ], $notifies));
    }

    /** @param array<int, array<string, mixed>> $groups */
    protected static function writePermissions(array $groups, \Closure $t, string $yes): string
    {
        $out = [];
        foreach ($groups as $g) {
            $out[] = '### ' . static::e($g['name']) . ' (' . $t('permission.members', ['count' => $g['members']]) . ')';
            if (count($g['system']) > 0) {
                $out[] = '- ' . $t('permission.system') . ': ' . static::e(implode(', ', $g['system']));
            }
            foreach ($g['tables'] as $table => $labels) {
                $out[] = '- ' . static::e($table) . ': ' . static::e(implode(', ', $labels));
            }
            $out[] = '';
        }
        return implode("\n", $out);
    }

    /** @param array<int, array<string, mixed>> $menus */
    protected static function writeMenus(array $menus, \Closure $t, string $yes): string
    {
        return implode("\n", array_map(fn ($m) => str_repeat('  ', $m['depth']) . '- ' . static::e($m['title']), $menus));
    }

    /** @param array<int, array<string, mixed>> $plugins */
    protected static function writePlugins(array $plugins, \Closure $t, string $yes): string
    {
        return static::table([$t('plugin.name'), $t('plugin.version'), $t('plugin.active')], array_map(fn ($p) => [$p['name'], $p['version'], $p['active'] ? $yes : ''], $plugins));
    }

    /** @param array<int, array<string, mixed>> $features */
    protected static function writeFeatures(array $features, \Closure $t, string $yes): string
    {
        return static::table([$t('feature.name'), $t('feature.key'), $t('feature.enabled')], array_map(fn ($f) => [$f['label'], '`' . $f['key'] . '`', $f['enabled'] ? $yes : ''], $features));
    }

    /** @param array<int, array<string, mixed>> $settings */
    protected static function writeSettings(array $settings, \Closure $t, string $yes): string
    {
        return static::table([$t('setting.name'), $t('setting.group'), $t('setting.value')], array_map(fn ($s) => ['`' . $s['name'] . '`', $s['group'], $s['value']], $settings));
    }

    /**
     * @param string[] $head
     * @param array<int, array<int, string>> $rows
     */
    public static function table(array $head, array $rows): string
    {
        $line = fn (array $cells) => '| ' . implode(' | ', array_map(fn ($c) => static::cell(strval($c)), $cells)) . ' |';
        $out = [$line($head), '|' . str_repeat(' --- |', count($head))];
        foreach ($rows as $row) {
            $out[] = $line($row);
        }
        return implode("\n", $out);
    }

    /** A cell of a Markdown table: no line break, no pipe. */
    protected static function cell(string $value): string
    {
        return str_replace(['|', "\r\n", "\n", "\r"], ['\\|', ' ', ' ', ' '], $value);
    }

    /** Text out of a table: no line break that would start a new block. */
    protected static function e(string $value): string
    {
        return str_replace(["\r\n", "\n", "\r"], ' ', $value);
    }

    /** An id of Mermaid. */
    protected static function id(string $name): string
    {
        return 't_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name);
    }

    /** A state of Mermaid: its name in quotes is not allowed, so a safe id with the name as its label is not either; keep letters and numbers. */
    protected static function state(string $name): string
    {
        $id = preg_replace('/[^\p{L}\p{N}_]/u', '_', $name);
        return $id === '' || $id === null ? 's' : $id;
    }

    /** A label in Mermaid: no quote, no bracket. */
    protected static function q(string $value): string
    {
        return str_replace(['"', '[', ']', '|', "\n"], ["'", '(', ')', '/', ' '], $value);
    }
}
