<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\DecimalText;
use Illuminate\Console\Command;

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
        {--show=20 : list this many values (table, id, column: old -> new); 0: none}';

    /**
     * @var string
     */
    protected $description = 'Rewrite decimal and currency values stored in the exponent form ("5.0E-5") as plain decimal text ("0.00005").';

    /** @var int values listed so far */
    protected $shown = 0;

    public function handle(): int
    {
        $tables = $this->tables();
        if ($tables === null) {
            return 1;
        }
        $dryRun = boolval($this->option('dry-run'));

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
                $value = $model->value;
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
                if (count($changes) === 0) {
                    continue;
                }
                $rows++;
                $values += count($changes);
                if ($dryRun) {
                    continue;
                }
                try {
                    foreach ($changes as $name => $fixed) {
                        $model->setValue($name, $fixed);
                    }
                    $model->timestamps = false;
                    $model->saveQuietly();
                } catch (\Throwable $ex) {
                    $errors++;
                    $this->error("{$table->table_name} id {$model->id}: " . $ex->getMessage());
                }
            }
        });
        return [$rows, $values, $errors];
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
