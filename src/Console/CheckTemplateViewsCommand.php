<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckDefine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Checks the forms and views for what an import of a template left before 7.3.6 / 8.0.0.
 *
 * Such an import found the forms and views of the template by their suuid alone. When a form or
 * view of the site had the same suuid (the same template imported again with its table renamed),
 * the import took it over: it moved it to the new table and added the columns of the template to
 * it. What is left:
 * - forms and views holding columns of another table (the table they belonged to before);
 * - the same column more than once in a form block or a view (one more each import);
 * - the first table without a form or without its view of all the data.
 *
 * A table with columns and without a form or a view of all the data is reported (and given the
 * default ones with --fix), unless it is a system table (system tables such as document, comment
 * or base_info have no form or view by design). Exment makes both for every table it makes, so
 * such a table lost them (an import took them over, or they were deleted). When a form or view of
 * another table holds its columns, that is shown as well: it was probably this table's.
 *
 *   php artisan exment:check-template-views                 -- list the problems (nothing is changed)
 *   php artisan exment:check-template-views --fix           -- repair what is safe to repair
 *   php artisan exment:check-template-views --table=a,b     -- only these tables
 *
 * The repairs: remove what points at a column of another table, remove the second and later of
 * the same column, make the form and the view of all the data a table has not (as Exment makes
 * them for a new table). A form or view taken over is not moved back (which table it came from is
 * not certain): it is listed as "needs a person". Each table is repaired in one transaction.
 *
 * Exit code: 0 nothing found (or, with --fix, all repaired); 1 problems found (or something needs a person).
 */
class CheckTemplateViewsCommand extends Command
{
    use CommandTrait;

    public const LOG_PREFIX = 'exment:check-template-views: ';

    /**
     * The children of a view that name a column (view_column_type, view_column_table_id, view_column_target_id).
     */
    public const VIEW_CHILDREN = [
        'custom_view_columns',
        'custom_view_filters',
        'custom_view_sorts',
        'custom_view_summaries',
        'custom_view_grid_filters',
    ];

    /**
     * Not part of what a row says: two rows differing only in these are the same.
     */
    protected const NOT_COMPARED = [
        'id', 'suuid', 'order', 'priority', 'created_at', 'updated_at', 'deleted_at',
        'created_user_id', 'updated_user_id', 'deleted_user_id',
    ];

    /**
     * @var string
     */
    protected $signature = 'exment:check-template-views
                            {--fix : Repair what is safe to repair (without it, nothing is changed)}
                            {--table= : Only these tables (table names, separated by commas)}';

    /**
     * @var string
     */
    protected $description = 'Check the forms and views for what an import of a template left before 7.3.6 (columns of another table, the same column twice, a table without a form or a view of all the data), and repair it with --fix.';

    /** @var array<int, int> custom column id => its table id */
    protected $columnTables = [];

    /** @var array<int, array<int, bool>> table id => the tables a view of it can show columns of */
    protected $related = [];

    /** @var array<int, array<int, bool>> table id => its child tables (relations) */
    protected $children = [];

    /** @var array<int, string> table id => table name */
    protected $tableNames = [];

    /** @var array<int, array<string, array<int, string>>> table id => 'form'|'view' => the forms or views of other tables holding its columns */
    protected $takenFrom = [];

    /** @var array<int, bool> table id => a system table */
    protected $systemTables = [];

    /** @var bool looking for the taken-over forms and views only (nothing is written) */
    protected $scanning = false;

    /** @var int */
    protected $problems = 0;

    /** @var int */
    protected $needsPerson = 0;

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $fix = boolval($this->option('fix'));
        $this->problems = 0;
        $this->needsPerson = 0;

        $this->tableNames = DB::table('custom_tables')->orderBy('id')->pluck('table_name', 'id')
            ->mapWithKeys(function ($name, $id) {
                return [intval($id) => strval($name)];
            })->all();

        $only = array_values(array_filter(array_map('trim', explode(',', strval($this->option('table'))))));
        $targets = $this->tableNames;
        if (count($only) > 0) {
            $unknown = array_diff($only, $targets);
            if (count($unknown) > 0) {
                $this->error('no such table: ' . implode(', ', $unknown));
                return 1;
            }
            $targets = array_filter($targets, function ($name) use ($only) {
                return in_array($name, $only, true);
            });
        }

        $this->load();
        $this->findTakenOver();

        $this->line($fix ? 'Checking and repairing the forms and views.' : 'Checking the forms and views (nothing is changed; --fix repairs).');
        foreach ($targets as $tableId => $tableName) {
            if ($fix) {
                DB::transaction(function () use ($tableId, $tableName) {
                    $this->checkTable($tableId, $tableName, true);
                });
                System::clearCache();
            } else {
                $this->checkTable($tableId, $tableName, false);
            }
        }

        if ($this->problems === 0 && $this->needsPerson === 0) {
            $this->info('No problems found.');
            return 0;
        }
        if ($fix) {
            $this->info("Repaired: {$this->problems}.");
            if ($this->needsPerson > 0) {
                $this->warn("Needs a person: {$this->needsPerson} (see above; it is in the log as well).");
                return 1;
            }
            return 0;
        }
        $this->warn("Problems found: {$this->problems}" . ($this->needsPerson > 0 ? ", needs a person: {$this->needsPerson}" : '') . '. Run again with --fix to repair what is safe to repair.');
        return 1;
    }

    /**
     * The columns, the relations and the select columns of the site.
     */
    protected function load(): void
    {
        $this->columnTables = [];
        foreach (DB::table('custom_columns')->get(['id', 'custom_table_id']) as $row) {
            $this->columnTables[intval($row->id)] = intval($row->custom_table_id);
        }

        $this->systemTables = [];
        foreach (DB::table('custom_tables')->where('system_flg', 1)->pluck('id') as $id) {
            $this->systemTables[intval($id)] = true;
        }

        $this->related = [];
        $this->children = [];
        foreach (array_keys($this->tableNames) as $id) {
            $this->related[$id] = [$id => true];
        }
        foreach (DB::table('custom_relations')->get(['parent_custom_table_id', 'child_custom_table_id']) as $row) {
            $parent = intval($row->parent_custom_table_id);
            $child = intval($row->child_custom_table_id);
            $this->link($parent, $child);
            $this->children[$parent][$child] = true;
        }

        // a select column links its table and the table it selects (both ways: a view shows the columns of both)
        $byName = array_flip($this->tableNames);
        $rows = DB::table('custom_columns')->whereIn('column_type', ColumnType::COLUMN_TYPE_SELECT_TABLE())->get(['custom_table_id', 'column_type', 'options']);
        foreach ($rows as $row) {
            $target = null;
            if ($row->column_type === ColumnType::USER) {
                $target = $byName[SystemTableName::USER] ?? null;
            } elseif ($row->column_type === ColumnType::ORGANIZATION) {
                $target = $byName[SystemTableName::ORGANIZATION] ?? null;
            } else {
                $value = $this->decode($row->options)['select_target_table'] ?? null;
                if (is_numeric($value)) {
                    $target = intval($value);
                } elseif (is_string($value) && $value !== '') {
                    $target = $byName[$value] ?? null;
                }
            }
            if (isset($target)) {
                $this->link(intval($row->custom_table_id), intval($target));
            }
        }
    }

    /**
     * The tables whose columns a form or view of another table holds (on all the tables, before
     * anything is repaired: a repair removes these columns).
     */
    protected function findTakenOver(): void
    {
        $this->takenFrom = [];
        $this->scanning = true;
        try {
            foreach ($this->tableNames as $tableId => $tableName) {
                $this->checkTable($tableId, $tableName, false);
            }
        } finally {
            $this->scanning = false;
            $this->problems = 0;
            $this->needsPerson = 0;
        }
    }

    /**
     * Where the form or view of a table seems to be (a form or view of another table holding its
     * columns), for the line saying it has none: '' when none is known.
     */
    protected function whereTaken(int $tableId, string $kind): string
    {
        $labels = array_values(array_unique($this->takenFrom[$tableId][$kind] ?? []));
        if (count($labels) === 0) {
            return '';
        }
        return ' (its ' . $kind . ' seems to be ' . implode(', ', $labels) . ': it holds columns of this table)';
    }

    /**
     * A table that has no form or no view of all the data by design (or may have none): a system
     * table, or a table of Exment's own.
     */
    protected function isSystemTable(int $tableId): bool
    {
        if (isset($this->systemTables[$tableId])) {
            return true;
        }
        $name = $this->tableNames[$tableId] ?? null;
        $names = array_merge(array_values(SystemTableName::toArray()), [SafetyCheckDefine::TABLE_EVENT, SafetyCheckDefine::TABLE_ANSWER]);
        return in_array($name, $names, true);
    }

    protected function link(int $a, int $b): void
    {
        $this->related[$a][$b] = true;
        $this->related[$b][$a] = true;
    }

    protected function checkTable(int $tableId, string $tableName, bool $fix): void
    {
        $lines = [];

        foreach (DB::table('custom_forms')->where('custom_table_id', $tableId)->orderBy('id')->get() as $form) {
            $this->checkForm($form, $tableId, $fix, $lines);
        }
        foreach (DB::table('custom_views')->where('custom_table_id', $tableId)->orderBy('id')->get() as $view) {
            $this->checkView($view, $tableId, $fix, $lines);
        }

        if ($this->scanning) {
            return;
        }

        // a table with columns without a form or a view of all the data (Exment makes both for a
        // new table): lost, never a system table (some have none by design)
        $checked = in_array($tableId, $this->columnTables, true) && !$this->isSystemTable($tableId);
        if ($checked && !DB::table('custom_forms')->where('custom_table_id', $tableId)->exists()) {
            $this->problems++;
            $where = $this->whereTaken($tableId, 'form');
            if ($fix) {
                System::clearCache();
                $form = CustomForm::getDefault(CustomTable::getEloquent($tableId));
                $lines[] = $this->done("no form{$where}: made the default form #{$form->id}", $tableName);
            } else {
                $lines[] = "no form{$where} (--fix makes the default form, as for a new table)";
            }
        }
        if ($checked && !DB::table('custom_views')->where('custom_table_id', $tableId)->where('view_kind_type', ViewKindType::ALLDATA)->exists()) {
            $this->problems++;
            $where = $this->whereTaken($tableId, 'view');
            if ($fix) {
                System::clearCache();
                $view = CustomView::getAllData(CustomTable::getEloquent($tableId));
                $lines[] = $this->done("no view of all the data{$where}: made view #{$view->id}", $tableName);
            } else {
                $lines[] = "no view of all the data{$where} (--fix makes it, as Exment does when the list is first opened)";
            }
        }

        if (count($lines) > 0) {
            $this->line('');
            $this->line("table {$tableName} (#{$tableId})");
            foreach ($lines as $line) {
                $this->line('  ' . $line);
            }
        }
    }

    /**
     * @param \stdClass $form
     * @param array<int, string> $lines
     */
    protected function checkForm($form, int $tableId, bool $fix, array &$lines): void
    {
        $formId = intval($form->id);
        $label = "form #{$formId} \"{$form->form_view_name}\"";
        $tableName = $this->tableNames[$tableId] ?? strval($tableId);
        /** @var array<int, bool> $others */
        $others = [];

        foreach (DB::table('custom_form_blocks')->where('custom_form_id', $formId)->orderBy('id')->get() as $block) {
            $blockId = intval($block->id);
            $target = is_null($block->form_block_target_table_id) ? $tableId : intval($block->form_block_target_table_id);
            // the default block is for the table of the form; a block of a relation, for one of its child tables
            $blockOk = intval($block->form_block_type) === FormBlockType::DEFAULT
                ? $target === $tableId
                : isset($this->children[$tableId][$target]);
            $columns = DB::table('custom_form_columns')->where('custom_form_block_id', $blockId)->orderBy('id')->get();

            if (!$blockOk) {
                $others[$target] = true;
                $this->problems++;
                $what = "{$label}: block #{$blockId} is for table " . $this->name($target) . ', not for this table (' . count($columns) . ' columns in it)';
                if ($fix) {
                    DB::table('custom_form_columns')->where('custom_form_block_id', $blockId)->delete();
                    DB::table('custom_form_blocks')->where('id', $blockId)->delete();
                    $lines[] = $this->done($what . ': removed with its columns', $tableName);
                } else {
                    $lines[] = $what;
                }
                continue;
            }

            $seen = [];
            $foreign = [];
            $repeats = [];
            foreach ($columns as $column) {
                if (intval($column->form_column_type) !== FormColumnType::COLUMN || is_null($column->form_column_target_id)) {
                    continue;
                }
                $columnId = intval($column->form_column_target_id);
                $columnTable = $this->columnTables[$columnId] ?? null;
                if (is_null($columnTable)) {
                    continue;
                }
                if ($columnTable !== $target) {
                    $others[$columnTable] = true;
                    $foreign[] = intval($column->id);
                    continue;
                }
                if (isset($seen[$columnId])) {
                    $repeats[] = intval($column->id);
                    continue;
                }
                $seen[$columnId] = true;
            }

            if (count($foreign) > 0) {
                $this->problems += count($foreign);
                $what = "{$label}: block #{$blockId} has " . count($foreign) . ' columns of another table (custom_form_columns ' . implode(', ', $foreign) . ')';
                if ($fix) {
                    DB::table('custom_form_columns')->whereIn('id', $foreign)->delete();
                    $lines[] = $this->done($what . ': removed', $tableName);
                } else {
                    $lines[] = $what;
                }
            }
            if (count($repeats) > 0) {
                $this->problems += count($repeats);
                $what = "{$label}: block #{$blockId} has the same column more than once (custom_form_columns " . implode(', ', $repeats) . ' repeat an earlier one)';
                if ($fix) {
                    DB::table('custom_form_columns')->whereIn('id', $repeats)->delete();
                    $lines[] = $this->done($what . ': removed, the first one kept', $tableName);
                } else {
                    $lines[] = $what;
                }
            }
        }

        // the conditions choosing the form: a condition on a column of another table is not removed
        // (without it, the form would be chosen for more data)
        $priorityIds = DB::table('custom_form_priorities')->where('custom_form_id', $formId)->pluck('id')->all();
        if (count($priorityIds) > 0) {
            $conditions = DB::table('conditions')
                ->where('morph_type', 'custom_form_priority')
                ->whereIn('morph_id', $priorityIds)
                ->where('condition_type', ConditionType::COLUMN)
                ->orderBy('id')->get(['id', 'target_column_id']);
            $bad = [];
            foreach ($conditions as $condition) {
                $columnTable = $this->columnTables[intval($condition->target_column_id)] ?? null;
                if (!is_null($columnTable) && !isset($this->related[$tableId][$columnTable])) {
                    $others[$columnTable] = true;
                    $bad[] = intval($condition->id);
                }
            }
            if (count($bad) > 0) {
                $this->needsPerson++;
                $lines[] = $this->personLine("{$label}: the conditions for choosing the form use columns of another table (conditions " . implode(', ', $bad) . '): set them again on the form page', $tableName);
            }
        }

        $this->tookOver('form', $label, $tableId, $others, $lines);
    }

    /**
     * @param \stdClass $view
     * @param array<int, string> $lines
     */
    protected function checkView($view, int $tableId, bool $fix, array &$lines): void
    {
        $viewId = intval($view->id);
        $label = "view #{$viewId} \"{$view->view_view_name}\"";
        $tableName = $this->tableNames[$tableId] ?? strval($tableId);
        /** @var array<int, bool> $others */
        $others = [];

        foreach (static::VIEW_CHILDREN as $child) {
            if (!Schema::hasTable($child)) {
                continue;
            }
            $query = DB::table($child)->where('custom_view_id', $viewId)->orderBy('id');
            if (Schema::hasColumn($child, 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $hasTableId = Schema::hasColumn($child, 'view_column_table_id');

            $seen = [];
            $foreign = [];
            $repeats = [];
            foreach ($query->get() as $row) {
                $other = $this->otherTable($row, $tableId, $hasTableId);
                if (!is_null($other)) {
                    $others[$other] = true;
                    $foreign[] = intval($row->id);
                    continue;
                }
                $key = $this->rowKey($row);
                if (isset($seen[$key])) {
                    $repeats[] = intval($row->id);
                    continue;
                }
                $seen[$key] = true;
            }

            if (count($foreign) > 0) {
                $this->problems += count($foreign);
                $what = "{$label}: {$child} " . implode(', ', $foreign) . ' point at another table';
                if ($fix) {
                    DB::table($child)->whereIn('id', $foreign)->delete();
                    $lines[] = $this->done($what . ': removed', $tableName);
                } else {
                    $lines[] = $what;
                }
            }
            if (count($repeats) > 0) {
                $this->problems += count($repeats);
                $what = "{$label}: {$child} " . implode(', ', $repeats) . ' repeat an earlier row exactly';
                if ($fix) {
                    DB::table($child)->whereIn('id', $repeats)->delete();
                    $lines[] = $this->done($what . ': removed, the first one kept', $tableName);
                } else {
                    $lines[] = $what;
                }
            }
        }

        $this->tookOver('view', $label, $tableId, $others, $lines);
    }

    /**
     * The table another than the view's own (or a table related to it) that a row of a view points at.
     *
     * @param \stdClass $row
     */
    protected function otherTable($row, int $tableId, bool $hasTableId): ?int
    {
        $related = $this->related[$tableId] ?? [$tableId => true];

        if (intval($row->view_column_type) === intval(ConditionType::COLUMN)) {
            $columnTable = $this->columnTables[intval($row->view_column_target_id)] ?? null;
            if (!is_null($columnTable) && !isset($related[$columnTable])) {
                return $columnTable;
            }
        } elseif ($hasTableId && is_numeric($row->view_column_table_id ?? null)) {
            // a system column (id, the dates...) of a table
            $other = intval($row->view_column_table_id);
            if (isset($this->tableNames[$other]) && !isset($related[$other])) {
                return $other;
            }
        }

        // a column of a parent or a selected table is shown through the view's own table
        $pivotTable = $this->decode($row->options ?? null)['view_pivot_table_id'] ?? null;
        if (is_numeric($pivotTable) && intval($pivotTable) !== $tableId && isset($this->tableNames[intval($pivotTable)])) {
            return intval($pivotTable);
        }
        return null;
    }

    /**
     * What a row says, without its id, order and dates.
     *
     * @param \stdClass $row
     */
    protected function rowKey($row): string
    {
        $values = (array) $row;
        foreach (static::NOT_COMPARED as $key) {
            unset($values[$key]);
        }
        if (array_key_exists('options', $values)) {
            $options = $this->decode($values['options']);
            $values['options'] = $this->sortKeys($options);
        }
        foreach ($values as $key => $value) {
            if (is_int($value) || is_float($value)) {
                $values[$key] = strval($value);
            }
        }
        ksort($values);
        return strval(json_encode($values));
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>
     */
    protected function sortKeys(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortKeys($item);
            } elseif (is_int($item) || is_float($item)) {
                $value[$key] = strval($item);
            }
        }
        ksort($value);
        return $value;
    }

    /**
     * @param mixed $value
     * @return array<mixed>
     */
    protected function decode($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * A form or view holding columns of other tables: taken over from one of them by an import.
     *
     * @param string $kind 'form' or 'view'
     * @param array<int, bool> $others
     * @param array<int, string> $lines
     */
    protected function tookOver(string $kind, string $label, int $tableId, array $others, array &$lines): void
    {
        $others = array_keys(array_intersect_key($others, $this->tableNames));
        if (count($others) === 0) {
            return;
        }
        if ($this->scanning) {
            foreach ($others as $other) {
                $this->takenFrom[$other][$kind][] = "{$label} of table " . $this->name($tableId);
            }
            return;
        }
        $names = implode(', ', array_map(function ($id) {
            return $this->name($id);
        }, $others));
        $this->needsPerson++;
        $lines[] = $this->personLine(
            "{$label} of table " . $this->name($tableId) . " held columns of table {$names}: it was probably that table's and was taken over by an import of a template. "
            . 'It is not moved back: check it, and make the form or view again on that table if it is missing there.',
            $this->tableNames[$tableId] ?? strval($tableId)
        );
    }

    protected function name(int $tableId): string
    {
        return ($this->tableNames[$tableId] ?? '?') . " (#{$tableId})";
    }

    protected function done(string $what, string $tableName): string
    {
        Log::info(static::LOG_PREFIX . "table {$tableName}: {$what}");
        return 'repaired: ' . $what;
    }

    protected function personLine(string $what, string $tableName): string
    {
        if ($this->scanning) {
            return '';
        }
        Log::warning(static::LOG_PREFIX . "table {$tableName}: needs a person: {$what}");
        return 'needs a person: ' . $what;
    }
}
