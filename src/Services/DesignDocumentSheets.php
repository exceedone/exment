<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The design document as an Excel book (ISS02953, PR 2): the same contents as the Markdown, one
 * sheet for the cover, the tables, the columns of each table, the relations, the forms, the views,
 * the workflows, the notices, the permissions, the menu, the plugins and the features.
 *
 * The same secrets are masked (DesignDocument::mask(), the default of an encrypted column). Every
 * cell is written as text, so a value that begins with "=", "+", "-" or "@" never becomes a
 * formula in Excel.
 */
class DesignDocumentSheets extends DesignDocument
{
    /** the longest name of a sheet in Excel */
    protected const SHEET_NAME_MAX = 31;

    /**
     * The sheets: name => [header, rows].
     *
     * @param string[]|null $tableNames
     * @param string[]|null $sections
     * @return array<string, array{0: string[], 1: array<int, array<int, string>>}>
     */
    public static function sheets(?array $tableNames = null, ?array $sections = null, ?string $by = null): array
    {
        $sections = $sections === null ? static::SECTIONS : array_values(array_intersect(static::SECTIONS, $sections));
        $tables = static::tables($tableNames);
        $sheets = [];
        $sheets[exmtrans('design_document.sheet_cover')] = [['', ''], [
            [exmtrans('design_document.cover_site'), strval(System::site_name())],
            [exmtrans('design_document.cover_version'), strval(\Exment::getExmentCurrentVersion())],
            [exmtrans('design_document.cover_at'), now()->format('Y-m-d H:i')],
            [exmtrans('design_document.cover_by'), strval($by ?? '')],
            [exmtrans('design_document.cover_scope'), $tableNames === null ? exmtrans('design_document.scope_all') : implode(', ', $tables->pluck('table_name')->all())],
            ['', exmtrans('design_document.secrets_note')],
        ]];
        foreach ($sections as $section) {
            try {
                foreach (static::sectionSheets($section, $tables, $tableNames === null) as $name => $sheet) {
                    $sheets[$name] = $sheet;
                }
            } catch (\Throwable $e) {
                \Log::warning('design document: a sheet could not be made', ['section' => $section, 'exception' => $e]);
                $sheets[exmtrans('design_document.sections.' . $section)] = [[''], [[exmtrans('design_document.part_failed')]]];
            }
        }
        return $sheets;
    }

    /**
     * The sheets of one part.
     *
     * @param \Illuminate\Support\Collection<int, CustomTable> $tables
     * @return array<string, array{0: string[], 1: array<int, array<int, string>>}>
     */
    protected static function sectionSheets(string $section, \Illuminate\Support\Collection $tables, bool $all): array
    {
        $tableIds = $tables->pluck('id')->map('intval')->all();
        switch ($section) {
            case 'tables':
                $sheets = [];
                $list = [];
                foreach ($tables as $table) {
                    $list[] = [strval($table->table_name), strval($table->table_view_name), strval($table->description ?? ''), strval($table->custom_columns()->count())];
                }
                $sheets[exmtrans('design_document.sections.tables')] = [[exmtrans('design_document.table_name'), exmtrans('design_document.table_view_name'), exmtrans('design_document.table_description'), exmtrans('design_document.column_count')], $list];
                $relations = [];
                foreach (\Exceedone\Exment\Model\CustomRelation::query()->where(fn ($q) => $q->whereIn('parent_custom_table_id', $tableIds)->orWhereIn('child_custom_table_id', $tableIds))->get() as $relation) {
                    $parent = CustomTable::getEloquent($relation->parent_custom_table_id);
                    $child = CustomTable::getEloquent($relation->child_custom_table_id);
                    if (isset($parent, $child)) {
                        $relations[] = [strval($parent->table_view_name), strval($child->table_view_name), intval($relation->relation_type) === \Exceedone\Exment\Enums\RelationType::MANY_TO_MANY ? 'n:n' : '1:n'];
                    }
                }
                $sheets[exmtrans('design_document.relations')] = [[exmtrans('design_document.relation_parent'), exmtrans('design_document.relation_child'), exmtrans('design_document.relation_type')], $relations];
                foreach ($tables as $table) {
                    $rows = [];
                    foreach ($table->custom_columns()->orderBy('order')->orderBy('id')->get() as $column) {
                        $rows[] = [
                            strval($column->column_name), strval($column->column_view_name), static::columnTypeLabel(strval($column->column_type)),
                            boolval($column->getOption('required')) ? '✓' : '', boolval($column->getOption('unique')) ? '✓' : '', boolval($column->getOption('index_enabled')) ? '✓' : '',
                            static::columnDetail($column),
                        ];
                    }
                    // one sheet per table, named after it
                    $sheets[strval($table->table_view_name)] = [[
                        exmtrans('design_document.column_name'), exmtrans('design_document.column_view_name'), exmtrans('design_document.column_type'),
                        exmtrans('common.required'), exmtrans('custom_column.options.unique'), exmtrans('custom_column.options.index_enabled'), exmtrans('design_document.column_detail'),
                    ], $rows];
                }
                return $sheets;
            case 'forms':
                $rows = [];
                foreach ($tables as $table) {
                    foreach ($table->custom_forms as $form) {
                        foreach ($form->custom_form_blocks as $block) {
                            if (!boolval($block->available)) {
                                continue;
                            }
                            foreach ($block->custom_form_columns()->orderBy('row_no')->orderBy('column_no')->orderBy('order')->get() as $formColumn) {
                                $rows[] = [strval($table->table_view_name), strval($form->form_view_name), strval($block->form_block_view_name ?: $table->table_view_name), static::formColumnLabel($formColumn)];
                            }
                        }
                    }
                }
                return [exmtrans('design_document.sections.forms') => [[exmtrans('design_document.table_view_name'), exmtrans('design_document.form_name'), exmtrans('design_document.form_block'), exmtrans('design_document.form_item')], $rows]];
            case 'views':
                $rows = [];
                foreach ($tables as $table) {
                    foreach ($table->custom_views as $view) {
                        $rows[] = [
                            strval($table->table_view_name), strval($view->view_view_name),
                            implode(', ', $view->custom_view_columns->map(fn ($c) => static::viewTargetLabel($c->view_column_type, $c->view_column_target_id, $table))->filter()->all()),
                            implode(' / ', $view->custom_view_filters->map(fn ($f) => static::viewTargetLabel($f->view_column_type, $f->view_column_target_id, $table) . ' ' . strval(\Exceedone\Exment\Enums\FilterOption::getFilterOptionText($f->view_filter_condition) ?? $f->view_filter_condition) . (is_nullorempty($f->view_filter_condition_value_text) ? '' : ' ' . static::scalarText($f->view_filter_condition_value_text)))->all()),
                            implode(', ', $view->custom_view_sorts->map(fn ($s) => static::viewTargetLabel($s->view_column_type, $s->view_column_target_id, $table) . (intval($s->sort) < 0 ? ' ↓' : ' ↑'))->all()),
                            implode(', ', $view->custom_view_summaries->map(fn ($s) => static::viewTargetLabel($s->view_column_type, $s->view_column_target_id, $table) . ' (' . strval($s->view_summary_condition) . ')')->all()),
                        ];
                    }
                }
                return [exmtrans('design_document.sections.views') => [[exmtrans('design_document.table_view_name'), exmtrans('design_document.view_name'), exmtrans('design_document.view_columns'), exmtrans('design_document.view_filters'), exmtrans('design_document.view_sorts'), exmtrans('design_document.view_summaries')], $rows]];
            case 'workflows':
                $rows = [];
                foreach (Workflow::query()->orderBy('id')->get() as $workflow) {
                    $used = $workflow->workflow_tables->pluck('custom_table_id')->map('intval')->all();
                    if (!$all && !array_intersect($used, $tableIds)) {
                        continue;
                    }
                    $statuses = ['start' => strval($workflow->start_status_name)];
                    foreach ($workflow->workflow_statuses()->orderBy('order')->get() as $status) {
                        $statuses[strval($status->id)] = strval($status->status_name);
                    }
                    foreach ($workflow->workflow_actions as $action) {
                        $from = strval($action->status_from);
                        $headers = $action->workflow_condition_headers;
                        foreach ((is_iterable($headers) ? $headers : []) as $header) {
                            $to = strval(array_get($header, 'status_to'));
                            $rows[] = [strval($workflow->workflow_view_name), strval($action->action_name), $statuses[$from] ?? $from, $statuses[$to] ?? $to];
                        }
                    }
                }
                return [exmtrans('design_document.sections.workflows') => [[exmtrans('design_document.workflow_name'), exmtrans('design_document.workflow_action'), exmtrans('design_document.workflow_from'), exmtrans('design_document.workflow_to')], $rows]];
            case 'notifies':
                $rows = [];
                foreach (Notify::query()->orderBy('id')->get() as $notify) {
                    $tableId = in_array($notify->notify_trigger, \Exceedone\Exment\Enums\NotifyTrigger::CUSTOM_TABLES()) ? intval($notify->target_id) : 0;
                    if (!$all && $tableId > 0 && !in_array($tableId, $tableIds, true)) {
                        continue;
                    }
                    $actions = [];
                    foreach ((array)($notify->action_settings ?? []) as $setting) {
                        $actions[] = static::scalarText(static::mask((array)$setting));
                    }
                    $rows[] = [strval($notify->notify_view_name), strval($notify->notify_trigger), $tableId > 0 ? strval(optional(CustomTable::getEloquent($tableId))->table_view_name) : '', implode(' / ', $actions)];
                }
                return [exmtrans('design_document.sections.notifies') => [[exmtrans('design_document.notify_name'), exmtrans('design_document.notify_trigger'), exmtrans('design_document.notify_target'), exmtrans('design_document.notify_actions')], $rows]];
            case 'role_groups':
                $rows = [];
                foreach (RoleGroup::query()->orderBy('id')->get() as $group) {
                    foreach ($group->role_group_permissions as $permission) {
                        $type = strval($permission->role_group_permission_type);
                        $target = $type;
                        if ($type === \Exceedone\Exment\Enums\RoleGroupType::TABLE) {
                            if (!in_array(intval($permission->role_group_target_id), $tableIds, true)) {
                                continue;
                            }
                            $target = strval(optional(CustomTable::getEloquent($permission->role_group_target_id))->table_view_name);
                        }
                        $permissions = $permission->permissions;
                        $rows[] = [strval($group->role_group_view_name), $target, implode(', ', array_map('strval', is_array($permissions) ? $permissions : stringToArray($permissions)))];
                    }
                }
                return [exmtrans('design_document.sections.role_groups') => [[exmtrans('design_document.role_group'), exmtrans('design_document.role_target'), exmtrans('design_document.role_permissions')], $rows]];
            case 'menu':
                $rows = [];
                $menu = \DB::table(strval(config('admin.database.menu_table', 'admin_menu')))->orderBy('parent_id')->orderBy('order')->orderBy('id')->get(['id', 'parent_id', 'title', 'menu_type']);
                $children = $menu->groupBy('parent_id');
                $walk = function ($parent, int $depth) use (&$walk, &$rows, $children) {
                    foreach ($children->get($parent, collect()) as $row) {
                        $rows[] = [str_repeat('    ', $depth) . strval($row->title), strval($row->menu_type)];
                        if ($depth < 5) {
                            $walk($row->id, $depth + 1);
                        }
                    }
                };
                $walk(0, 0);
                return [exmtrans('design_document.sections.menu') => [[exmtrans('design_document.menu_title'), exmtrans('design_document.menu_type')], $rows]];
            case 'plugins':
                $rows = [];
                foreach (Plugin::query()->orderBy('id')->get() as $plugin) {
                    $types = $plugin->plugin_types;
                    $rows[] = [strval($plugin->plugin_view_name ?: $plugin->plugin_name), strval($plugin->version), is_array($types) ? implode(', ', array_map('strval', $types)) : strval($types), boolval($plugin->active_flg) ? '✓' : ''];
                }
                return [exmtrans('design_document.sections.plugins') => [[exmtrans('design_document.plugin_name'), exmtrans('design_document.plugin_version'), exmtrans('design_document.plugin_types'), exmtrans('design_document.plugin_active')], $rows]];
            case 'features':
                $rows = [];
                foreach (Features::definitions() as $key => $definition) {
                    $key = strval($key);
                    if (str_starts_with($key, Features::PLUGIN_PREFIX)) {
                        continue;
                    }
                    $label = array_get($definition, 'label');
                    $rows[] = [is_string($label) && $label !== '' ? strval(trans($label)) : $key, $key, Features::enabled($key) ? '✓' : ''];
                }
                return [exmtrans('design_document.sections.features') => [[exmtrans('design_document.feature_name'), 'key', exmtrans('design_document.feature_used')], $rows]];
        }
        return [];
    }

    /**
     * Write the book to a file (a temporary one when none is given) and give its path.
     *
     * @param string[]|null $tableNames
     * @param string[]|null $sections
     */
    public static function xlsx(?array $tableNames = null, ?array $sections = null, ?string $by = null, ?string $path = null): string
    {
        return static::write(static::sheets($tableNames, $sections, $by), $path);
    }

    /**
     * Write sheets (name => [header, rows]) to a book, every cell as text; the path of the file.
     *
     * @param array<string, array{0: string[], 1: array<int, array<int, string>>}> $sheets
     */
    public static function write(array $sheets, ?string $path = null): string
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);
        $names = [];
        foreach ($sheets as $name => [$header, $rows]) {
            $sheet = $book->createSheet();
            $sheet->setTitle(static::sheetName($name, $names));
            $line = 1;
            if (array_filter($header, fn ($h) => $h !== '')) {
                static::writeRow($sheet, $line++, $header);
                $sheet->getStyle('A1:' . Coordinate::stringFromColumnIndex(max(1, count($header))) . '1')->getFont()->setBold(true);
                $sheet->freezePane('A2');
            }
            foreach ($rows as $row) {
                static::writeRow($sheet, $line++, $row);
            }
            for ($i = 1; $i <= max(count($header), 1); $i++) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
            }
        }
        if ($book->getSheetCount() > 0) {
            $book->setActiveSheetIndex(0);
        }
        $path = $path ?? (tempnam(sys_get_temp_dir(), 'design') ?: sys_get_temp_dir() . '/design-' . uniqid() . '.xlsx');
        (new Xlsx($book))->save($path);
        return $path;
    }

    /**
     * One row, every cell as text (no formula, whatever its first character).
     *
     * @param array<int, string> $values
     */
    protected static function writeRow(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $line, array $values): void
    {
        $column = 1;
        foreach ($values as $value) {
            // the text kept as it is: one line per row of the book, long text cut at Excel's limit
            $text = mb_substr(strval($value), 0, 32000);
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($column++) . $line, $text, DataType::TYPE_STRING);
        }
    }

    /**
     * A name Excel takes: no []:*?/\ , at most 31 characters, not used yet in the book.
     *
     * @param string[] $used
     */
    protected static function sheetName(string $name, array &$used): string
    {
        $base = trim(str_replace(['[', ']', ':', '*', '?', '/', '\\'], '_', $name), "' ");
        $base = $base === '' ? 'sheet' : mb_substr($base, 0, static::SHEET_NAME_MAX);
        $candidate = $base;
        for ($i = 2; in_array(mb_strtolower($candidate), $used, true); $i++) {
            $suffix = ' (' . $i . ')';
            $candidate = mb_substr($base, 0, static::SHEET_NAME_MAX - mb_strlen($suffix)) . $suffix;
        }
        $used[] = mb_strtolower($candidate);
        return $candidate;
    }
}
