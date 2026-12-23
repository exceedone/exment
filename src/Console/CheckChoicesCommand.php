<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\ColumnItems\CustomColumns\SelectValtext;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Finds the choice columns ("value,label") in which a label of one choice is the value of another. Before 8.0.0 every save
 * of a record, also of another column, could change such a value into the other choice. Reads only.
 *
 * With --history, the records whose history has exactly such a change. It cannot be told from a change a person made:
 * they are to be looked at.
 *
 * Exit code: 0 no such column; 1 there are some.
 */
class CheckChoicesCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:check-choices {--history : also list the records whose history has such a change}';

    /**
     * @var string
     */
    protected $description = 'List the choice columns in which a label is the value of another choice (reads only).';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        $found = 0;
        foreach (CustomColumn::query()->where('column_type', ColumnType::SELECT_VALTEXT)->orderBy('id')->get() as $column) {
            // a list was never changed by a save
            $overlaps = boolval($column->getOption('multiple_enabled')) ? [] : SelectValtext::overlaps($column->createSelectOptions());
            $table = $column->custom_table;
            if (count($overlaps) === 0 || is_null($table)) {
                continue;
            }
            $found++;
            $this->line("{$table->table_name}.{$column->column_name}: " . implode(', ', array_map(fn ($from, $to) => "$from -> $to", array_keys($overlaps), $overlaps)));
            if (boolval($this->option('history'))) {
                $this->history($table->table_name, $column->column_name, $overlaps);
            }
        }
        $this->line($found === 0 ? 'No choice column has a label that is the value of another choice.' : "Columns found: $found");

        return $found === 0 ? 0 : 1;
    }

    /**
     * @param array<int|string, int|string> $overlaps
     */
    private function history(string $table, string $column, array $overlaps): void
    {
        DB::table('revisions')->where('revisionable_type', $table)->where('key', 'value')->whereNotNull('old_value')->whereNotNull('new_value')
            ->select(['id', 'revisionable_id', 'revision_no', 'old_value', 'new_value', 'created_at'])
            ->chunkById(500, function ($rows) use ($column, $overlaps) {
                foreach ($rows as $row) {
                    $old = self::valueOf($row->old_value, $column);
                    $new = self::valueOf($row->new_value, $column);
                    if ($old !== '' && array_key_exists($old, $overlaps) && $new === strval($overlaps[$old])) {
                        $this->line("  record {$row->revisionable_id}, revision {$row->revision_no}, {$row->created_at}: $old -> $new");
                    }
                }
            });
    }

    private static function valueOf(string $json, string $column): string
    {
        $value = json_decode($json, true);
        $value = is_array($value) ? ($value[$column] ?? null) : null;

        return is_scalar($value) ? strval($value) : '';
    }
}
