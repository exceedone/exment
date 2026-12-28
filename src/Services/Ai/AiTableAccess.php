<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;

/**
 * The tables opened to AI, for the page of the system administrators (ai_tables, opened from the top
 * of the tab "AI" of Feature management; for every AI that is given rows): the tables with what of them an AI is given, the tables they point to, their
 * columns, and saving what was chosen. What is kept is the option of the table and of the columns
 * (AiDataFilter), the same as on their own pages.
 */
class AiTableAccess
{
    /**
     * @return array<string, string> level => its name
     */
    public static function labels(): array
    {
        return [
            AiDataFilter::ACCESS_NONE => strval(exmtrans('ai_tables.none')),
            AiDataFilter::ACCESS_NAME => strval(exmtrans('ai_tables.name')),
            AiDataFilter::ACCESS_READ => strval(exmtrans('ai_tables.read')),
            AiDataFilter::ACCESS_WRITE => strval(exmtrans('ai_tables.write')),
        ];
    }

    /**
     * The levels a table may have: the users and the organizations are never written by an AI.
     *
     * @return array<string, string> level => its name
     */
    public static function labelsOf(?CustomTable $table): array
    {
        return isset($table) && !AiDataFilter::tableWriteChoosable($table) ? array_diff_key(static::labels(), [AiDataFilter::ACCESS_WRITE => null]) : static::labels();
    }

    /**
     * @return array<string, string> level of a column => its name
     */
    public static function columnLabels(): array
    {
        return array_combine(AiDataFilter::COLUMN_LEVELS, array_map(fn ($level) => strval(exmtrans('ai_tables.column_' . $level)), AiDataFilter::COLUMN_LEVELS));
    }

    /**
     * The tables that may be opened: the opened ones first, then by name.
     *
     * level: what was chosen ('': nobody chose); auto: what a feature opens then ('': nothing);
     * writable: whether it may be opened to be written.
     *
     * @return array<int, array{id: int, label: string, name: string, level: string, auto: string, writable: bool, links: array<int, int>}>
     */
    public static function tables(bool $withLinks = true): array
    {
        $out = [];
        foreach (CustomTable::allRecordsCache() as $table) {
            if (!AiDataFilter::tableChoosable($table)) {
                continue;
            }
            $out[] = [
                'id' => intval($table->id),
                'label' => strval($table->table_view_name),
                'name' => strval($table->table_name),
                'level' => AiDataFilter::chosenAccess($table) ?? '',
                'auto' => ($auto = AiDataFilter::defaultAccess($table)) === AiDataFilter::ACCESS_NONE ? '' : $auto,
                'writable' => AiDataFilter::tableWriteChoosable($table),
                'links' => $withLinks ? static::links($table) : [],
            ];
        }
        $rank = array_flip(array_reverse(AiDataFilter::ACCESS_LEVELS));
        usort($out, fn ($a, $b) => [$rank[static::level($a)], $a['label']] <=> [$rank[static::level($b)], $b['label']]);
        return $out;
    }

    /**
     * What of a table of tables() an AI is given.
     *
     * @param array{level: string, auto: string} $row
     */
    protected static function level(array $row): string
    {
        return $row['level'] ?: ($row['auto'] ?: AiDataFilter::ACCESS_NONE);
    }

    /**
     * The names of the tables opened, for the screens with a link to the page.
     *
     * @return array{write: array<int, string>, read: array<int, string>, name: array<int, string>, levels: array<string, string>, url: string}
     */
    public static function summary(): array
    {
        $tables = static::tables(false);
        $of = fn (string $level) => array_column(array_filter($tables, fn ($table) => static::level($table) === $level), 'label');
        return [
            'write' => $of(AiDataFilter::ACCESS_WRITE),
            'read' => $of(AiDataFilter::ACCESS_READ),
            'name' => $of(AiDataFilter::ACCESS_NAME),
            'levels' => static::labels(),
            'url' => admin_url('ai_tables'),
        ];
    }

    /**
     * The tables the columns an AI is given point to (without their names it reads ids only).
     *
     * @return array<int, int> ids
     */
    protected static function links(CustomTable $table): array
    {
        $ids = [];
        foreach (AiDataFilter::columns($table) as $column) {
            $target = ColumnType::isSelectTable($column->column_type) ? $column->select_target_table : null;
            if ($target instanceof CustomTable && $target->id !== $table->id && AiDataFilter::tableChoosable($target)) {
                $ids[intval($target->id)] = intval($target->id);
            }
        }
        return array_values($ids);
    }

    /**
     * The columns of a table: what an AI may do with each (AiDataFilter::COLUMN_LEVELS), as far as the
     * table is opened; AI-OCR follows them on a closed table too.
     *
     * @return array<int, array{id: int, label: string, name: string, level: string, masked: bool}>
     */
    public static function columns(CustomTable $table): array
    {
        $out = [];
        foreach ($table->custom_columns_cache as $column) {
            $out[] = [
                'id' => intval($column->id),
                'label' => strval($column->column_view_name),
                'name' => strval($column->column_name),
                'level' => AiDataFilter::columnLevel($column),
                'masked' => EncryptedColumns::isEncrypted($column),
            ];
        }
        return $out;
    }

    /**
     * Save what was chosen: the tables sent only (one made meanwhile stays as it is).
     *
     * @param array<int, array{level: string, columns: array<int, string>}> $rows id of the table => its level ('': not chosen), and id of the column => its level
     */
    public static function save(array $rows): void
    {
        \DB::transaction(function () use ($rows) {
            foreach ($rows as $id => $row) {
                $table = CustomTable::find($id);
                if (!$table instanceof CustomTable || !AiDataFilter::tableChoosable($table)) {
                    continue;
                }
                // the columns first: a table is not opened with a column taken out still in it
                foreach (count($row['columns']) > 0 ? $table->custom_columns()->get() : [] as $column) {
                    $level = $row['columns'][intval($column->id)] ?? null;
                    if (isset($level) && $level !== AiDataFilter::columnLevel($column)) {
                        AiDataFilter::setColumnLevel($column, $level);
                        $column->save();
                    }
                }
                if ((AiDataFilter::chosenAccess($table) ?? '') !== $row['level'] && ($row['level'] === '' || array_key_exists($row['level'], static::labelsOf($table)))) {
                    // null: taken away when it is saved (a key left out is put back from what was saved)
                    $table->setOption(AiDataFilter::TABLE_OPTION, $row['level'] ?: null);
                    $table->save();
                }
            }
        });
        System::clearCache();
        System::clearRequestSession();
    }
}
