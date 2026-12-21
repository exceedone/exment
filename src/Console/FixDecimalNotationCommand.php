<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\DecimalText;
use Exceedone\Exment\Services\Storage\ShadowlessRead;
use Exceedone\Exment\Services\Storage\StorageBulkWrite;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Rewrite the values of the decimal and currency columns stored in the exponent form ("5.0E-5", "1.5E-7",
 * "1.0E+20": an earlier version saved a small or a large number that way) as plain decimal text ("0.00005",
 * "0.00000015", "100000000000000000000"). The digits are moved, never computed or cut: the number stays the same,
 * whatever the decimal places of the column are now.
 *
 * Only these cells are written: each row as a quiet save (no events, no revision, no notification, updated_at kept);
 * on a table converted to its typed columns the save writes them and value_original from the value, as every save does.
 * Deleted rows (the trash) included. Safe to run again: a value in plain text is left as it is. --dry-run counts the
 * values and changes nothing.
 *
 * --restore-from-revisions: also gives back the values that a save of 7.3.17 to 7.3.19 cut to 0 (a value stored with
 * more decimal places than the column has, such as "5.0E-5" in a 2-place column), from the history of the row
 * (restoreFromRevisions). Each value is listed (restore / kept / cannot restore); a site without the history (turned
 * off, or cleaned up) cannot give them back this way.
 */
class FixDecimalNotationCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exment:fix-decimal-notation
        {table? : table name or id (or --all)}
        {--all : every table}
        {--dry-run : only count the values that would be rewritten}
        {--show=20 : list this many values (table, id, column: old -> new); 0: none}
        {--restore-from-revisions : also give back the values a save cut to 0 (7.3.17 to 7.3.19), from the history of the rows}';

    /**
     * @var string
     */
    protected $description = 'Rewrite decimal and currency values stored in the exponent form ("5.0E-5") as plain decimal text ("0.00005").';

    /** @var int values listed so far */
    protected $shown = 0;

    /** @var bool --restore-from-revisions */
    protected $restore = false;

    /** @var array<int, array<string, int|null>> table id => column name => decimal places (null: not set) */
    protected $decimalDigits = [];

    /** @var array{restored: int, kept: int, cannot: int, nohistory: int} */
    protected $restoreCounts = ['restored' => 0, 'kept' => 0, 'cannot' => 0, 'nohistory' => 0];

    public function handle(): int
    {
        $tables = $this->tables();
        if ($tables === null) {
            return 1;
        }
        $dryRun = boolval($this->option('dry-run'));
        $this->restore = boolval($this->option('restore-from-revisions'));
        // the same instance of the command runs again in one process (Artisan::call, the tests): nothing kept from a run
        $this->shown = 0;
        $this->decimalDigits = [];
        $this->restoreCounts = ['restored' => 0, 'kept' => 0, 'cannot' => 0, 'nohistory' => 0];

        $totalRows = 0;
        $totalValues = 0;
        $failed = 0;
        foreach ($tables as $table) {
            $columns = $this->decimalColumns($table);
            if (count($columns) === 0) {
                continue;
            }
            [$rows, $values, $errors] = $this->fixTable($table, $columns, $dryRun);
            $totalRows += $rows;
            $totalValues += $values;
            $failed += $errors;
            if ($rows > 0 || $errors > 0) {
                $this->line(sprintf('%s: %d rows, %d values%s%s', $table->table_name, $rows, $values, $dryRun ? ' (dry run)' : ' rewritten', $errors > 0 ? ", {$errors} rows failed" : ''));
            }
        }
        $this->info(sprintf('%s: %d rows, %d values%s.', $dryRun ? 'To rewrite' : 'Rewritten', $totalRows, $totalValues, $failed > 0 ? ", {$failed} rows failed" : ''));
        if ($this->restore) {
            $this->info(sprintf(
                'Restore from revisions: %d restored, %d kept (set to 0 from a value the places do not cut to 0), %d cannot restore (the history does not show the value before 0), %d 0 without history (cannot tell).',
                $this->restoreCounts['restored'],
                $this->restoreCounts['kept'],
                $this->restoreCounts['cannot'],
                $this->restoreCounts['nohistory']
            ));
        }
        return $failed > 0 ? 1 : 0;
    }

    /**
     * @return array<int, CustomTable>|null
     */
    protected function tables(): ?array
    {
        $name = $this->argument('table');
        if (boolval($this->option('all'))) {
            return CustomTable::query()->orderBy('id')->get()->all();
        }
        if (is_nullorempty($name)) {
            $this->error('Name a table, or give --all.');
            return null;
        }
        $name = strval($name);
        $table = CustomTable::getEloquent(ctype_digit($name) ? intval($name) : $name);
        if (!($table instanceof CustomTable)) {
            $this->error("No table: {$name}");
            return null;
        }
        return [$table];
    }

    /**
     * @return array<int, string> the names of the decimal and currency columns
     */
    protected function decimalColumns(CustomTable $table): array
    {
        $names = [];
        foreach ($table->custom_columns_cache as $column) {
            /** @var CustomColumn $column */
            if (in_array((string)$column->column_type, [ColumnType::DECIMAL, ColumnType::CURRENCY], true)) {
                $names[] = (string)$column->column_name;
                $digit = array_get($column->options, 'decimal_digit');
                $this->decimalDigits[intval($table->id)][(string)$column->column_name] = is_nullorempty($digit) ? null : intval($digit);
            }
        }
        return $names;
    }

    /**
     * @param array<int, string> $columns
     * @return array{0: int, 1: int, 2: int} rows, values, rows that failed
     */
    protected function fixTable(CustomTable $table, array $columns, bool $dryRun): array
    {
        $rows = 0;
        $values = 0;
        $errors = 0;
        $table->getValueModel()->query()->withTrashed()->chunkById(500, function ($chunk) use ($table, $columns, $dryRun, &$rows, &$values, &$errors) {
            foreach ($chunk as $model) {
                /** @var CustomValue $model */
                // the value as it is stored (CustomValue::loadedValue): the public value reads the exponent form as plain
                // text already (CustomValue::resolvePublicValue), so it would find nothing to rewrite
                $value = $model->loadedValue();
                if (!is_array($value)) {
                    continue;
                }
                $changes = [];
                foreach ($columns as $name) {
                    if (!array_key_exists($name, $value)) {
                        continue;
                    }
                    $fixed = static::plainValue($value[$name]);
                    if ($fixed !== $value[$name]) {
                        $changes[$name] = $fixed;
                        $this->show($table, $model, $name, $value[$name], $fixed);
                    }
                }
                if ($this->restore) {
                    foreach ($this->restoreFromRevisions($table, $model, $value, $columns) as $name => $restored) {
                        $changes[$name] = $restored;
                    }
                }
                if (count($changes) === 0) {
                    continue;
                }
                if ($dryRun) {
                    $rows++;
                    $values += count($changes);
                    continue;
                }
                try {
                    foreach ($changes as $name => $fixed) {
                        $model->setValue($name, $fixed);
                    }
                    $model->timestamps = false;
                    $model->saveQuietly();
                    $left = $this->notWritten($table, $model, $changes);
                    if (count($left) > 0) {
                        $errors++;
                        $this->error("{$table->table_name} id {$model->id}: not written (" . implode(', ', $left) . ')');
                        continue;
                    }
                    $rows++;
                    $values += count($changes);
                } catch (\Throwable $ex) {
                    $errors++;
                    $this->error("{$table->table_name} id {$model->id}: " . $ex->getMessage());
                }
            }
        });
        return [$rows, $values, $errors];
    }

    /**
     * The columns whose stored value is not the value written, read again from the database. A table that keeps no
     * JSON copy of the single-valued columns: the save leaves a cell whose new text is the same number as before
     * ("0.00005" for "5.0E-5" in value_original; the row compares its values as numbers, CustomValue::
     * originalIsEquivalent): the typed column and value_original of the cell are written directly (StorageBulkWrite::
     * writeKey, as a set-based write of one key), then read again.
     *
     * @param array<string, mixed> $changes column name => value written
     * @return array<int, string> the columns not written
     */
    protected function notWritten(CustomTable $table, CustomValue $model, array $changes): array
    {
        $left = $this->differing($table, $model, $changes);
        if (count($left) === 0 || !ShadowlessRead::appliesTo($table)) {
            return $left;
        }
        $dbTable = getDBTableName($table);
        DB::transaction(function () use ($table, $dbTable, $model, $changes, $left) {
            foreach ($left as $name) {
                StorageBulkWrite::writeKey($table, $dbTable, $model->id, $name, $changes[$name], function () {
                    return 0;
                });
            }
        });
        return $this->differing($table, $model, $changes);
    }

    /**
     * @param array<string, mixed> $changes column name => value written
     * @return array<int, string> the columns whose value as stored (CustomValue::loadedValue) is not the value written
     */
    protected function differing(CustomTable $table, CustomValue $model, array $changes): array
    {
        $fresh = $table->getValueModel()->query()->withTrashed()->find($model->id);
        $stored = $fresh instanceof CustomValue ? ($fresh->loadedValue() ?? []) : [];
        $left = [];
        foreach ($changes as $name => $fixed) {
            // the same number, not in the exponent form (a typed column is given back in its own form: "0.00005")
            $now = $stored[$name] ?? null;
            $written = is_scalar($now) && !is_bool($now) && strpbrk(strval($now), 'eE') === false
                && DecimalText::plain($now) === DecimalText::plain($fixed);
            if (!$written && $now !== $fixed) {
                $left[] = (string)$name;
            }
        }
        return $left;
    }

    /**
     * The values of the decimal columns of a row that are 0 now and were cut to 0 by a save (the bug of 7.3.17 to
     * 7.3.19), from the history of the row: the most recent revision that changed the column to 0 must have changed it
     * from a value that is not 0 and that the places of the column cut to 0 ("5.0E-5" in a 2-place column). That value
     * is given back in plain text, with all its digits. A 0 set from any other value (a user set it), a 0 the history
     * does not show, and a row without history are left as they are (told and counted).
     *
     * @param array<string, mixed> $value the value of the row
     * @param array<int, string> $columns
     * @return array<string, string> column name => the value given back
     */
    protected function restoreFromRevisions(CustomTable $table, CustomValue $model, array $value, array $columns): array
    {
        $zeros = [];
        foreach ($columns as $name) {
            if (array_key_exists($name, $value) && static::isZero($value[$name])) {
                $zeros[] = $name;
            }
        }
        if (count($zeros) === 0) {
            return [];
        }
        // the history of the value, the most recent first
        $revisions = $model->revisionHistory()->where('key', 'value')
            ->orderBy('revision_no', 'desc')->orderBy('id', 'desc')
            ->get(['id', 'old_value', 'new_value']);
        $out = [];
        foreach ($zeros as $name) {
            $where = "{$table->table_name} id {$model->id} {$name}";
            $digit = $this->decimalDigits[intval($table->id)][$name] ?? null;
            if ($revisions->isEmpty()) {
                // a row without any revision (a value that was always 0, history off or all cleaned up): only counted,
                // listed with --show or -v
                $this->restoreCounts['nohistory']++;
                if ($this->input->hasParameterOption('--show') || $this->getOutput()->isVerbose()) {
                    $this->line("  {$where}: 0 without history (cannot tell)");
                }
                continue;
            }
            $found = false;
            foreach ($revisions as $revision) {
                $oldValue = json_decode_ex(strval($revision->getAttribute('old_value')), true);
                $newValue = json_decode_ex(strval($revision->getAttribute('new_value')), true);
                $old = is_array($oldValue) ? ($oldValue[$name] ?? null) : null;
                $new = is_array($newValue) ? ($newValue[$name] ?? null) : null;
                if (!static::isZero($new)) {
                    // the 0 is not the value this revision left: it was not set by a save with history
                    break;
                }
                if (static::isZero($old)) {
                    // 0 already before this revision: an earlier one set it
                    continue;
                }
                $found = true;
                $plain = is_scalar($old) && !is_bool($old) ? DecimalText::plain($old) : null;
                if ($digit !== null && is_string($plain) && is_numeric($plain) && DecimalText::plain($plain, $digit) === '0') {
                    $out[$name] = $plain;
                    $this->restoreCounts['restored']++;
                    $this->line("  {$where}: restore {$plain} (revision {$revision->getKey()})");
                } else {
                    $this->restoreCounts['kept']++;
                    $this->line("  {$where}: kept 0 (set from " . json_encode($old) . " in revision {$revision->getKey()})");
                }
                break;
            }
            if (!$found) {
                $this->restoreCounts['cannot']++;
                $this->line("  {$where}: cannot restore (no revision shows the change to 0)");
            }
        }
        return $out;
    }

    /**
     * Whether a value is the number 0 ("0", "0.00", "-0", 0).
     *
     * @param mixed $value
     */
    protected static function isZero($value): bool
    {
        if (!is_scalar($value) || is_bool($value) || $value === '') {
            return false;
        }
        return DecimalText::plain($value) === '0';
    }

    /**
     * The value with every number in the exponent form as plain decimal text (a list: each item); any other value as it
     * is (the same value, so the caller sees nothing to change).
     *
     * @param mixed $value
     * @return mixed
     */
    public static function plainValue($value)
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = static::plainValue($item);
            }
            return $out;
        }
        $hasExponent = (is_string($value) || is_float($value)) && strpbrk(strval($value), 'eE') !== false;
        if (!$hasExponent) {
            return $value;
        }
        $plain = DecimalText::plain($value);
        return (is_string($plain) && is_numeric($plain)) ? $plain : $value;
    }

    /**
     * @param mixed $old
     * @param mixed $new
     */
    protected function show(CustomTable $table, CustomValue $model, string $name, $old, $new): void
    {
        $limit = intval($this->option('show'));
        if ($this->shown >= $limit) {
            return;
        }
        $this->shown++;
        $this->line(sprintf('  %s id %s %s: %s -> %s', $table->table_name, strval($model->id), $name, json_encode($old), json_encode($new)));
    }
}
