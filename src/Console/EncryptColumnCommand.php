<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Encryption\ColumnConverter;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Encryption\PlainLogs;
use Exceedone\Exment\Services\Encryption\PlainValues;
use Illuminate\Console\Command;

/**
 * Convert the values already there of an encrypted column now, instead of the queue (ISS00148):
 * encrypt them when its option "encrypted" is on, decrypt them when it is off.
 *
 *   php artisan exment:encrypt-column table_name column_name
 *
 * Find the values of the encrypted columns that are not in the encrypted form yet, and convert them (the rows, the
 * deleted ones too, and their history), whoever wrote them: also a program that writes the JSON itself (DB::table()).
 * Restart the queue workers and PHP-FPM after an update. The archive of the rows deleted for good and the logs of the
 * operations are counted by --check, and changed only when asked for:
 *
 *   php artisan exment:encrypt-column --all --check
 *   php artisan exment:encrypt-column --all
 *   php artisan exment:encrypt-column --all --archives --logs
 */
class EncryptColumnCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:encrypt-column
                            {table? : The table name (without a column: every encrypted column of it)}
                            {column? : The column name}
                            {--all : Every encrypted column of every table}
                            {--check : Only count the values that are not encrypted; nothing is changed}
                            {--archives : Encrypt them in the archive of the rows deleted for good}
                            {--logs : Mask them in the logs of the operations}
                            {--force : --logs also when the logs are sealed (their check reports the changed entries)}';

    /**
     * @var string
     */
    protected $description = 'Encrypt (or decrypt) the values of a column as its option "encrypted" says.';

    public function __construct()
    {
        parent::__construct();
        $this->initExmentCommand();
    }

    public function handle(): int
    {
        DataKeys::reset();
        if (boolval($this->option('all')) || boolval($this->option('check')) || boolval($this->option('archives')) || boolval($this->option('logs')) || is_null($this->argument('column'))) {
            return $this->plainValues();
        }
        $table = CustomTable::getEloquent(strval($this->argument('table')));
        /** @var CustomColumn|null $column */
        $column = isset($table) ? CustomColumn::getEloquent(strval($this->argument('column')), $table) : null;
        if (!isset($table, $column)) {
            $this->error('No such table or column.');
            return 1;
        }
        $encrypt = EncryptedColumns::isEncrypted($column);
        if ($encrypt && !DataKeys::hasKey()) {
            $this->error('No key: set DATA_ENCRYPTION_KEYS first (php artisan exment:data-key generate).');
            return 1;
        }
        $result = ColumnConverter::all($table, $column->column_name, $encrypt);
        $this->line(($encrypt ? 'Encrypted: ' : 'Decrypted: ') . $result['converted']);
        if ($result['unreadable'] > 0) {
            $this->warn("{$result['unreadable']} values have a key that is not in DATA_ENCRYPTION_KEYS: left as they are.");
        }
        if (count($result['tooLong']) > 0) {
            $this->warn(ColumnConverter::tooLongLine("{$table->table_name}.{$column->column_name}", $result['tooLong'], $encrypt));
        }
        return 0;
    }

    /**
     * Count the values that are not converted yet (--check), or convert them. No value is shown.
     */
    protected function plainValues(): int
    {
        $name = $this->argument('table');
        if (is_null($name) !== boolval($this->option('all'))) {
            $this->error('Name a table, or give --all.');
            return 1;
        }
        $table = is_null($name) ? null : CustomTable::getEloquent(strval($name));
        if (!is_null($name) && !isset($table)) {
            $this->error('No such table or column.');
            return 1;
        }
        $only = $this->argument('column');
        $check = boolval($this->option('check'));
        $logs = boolval($this->option('logs'));
        if ($logs && !$check && !boolval($this->option('force')) && PlainLogs::sealed()) {
            $this->error('The logs are sealed: their check would report every entry changed here. Nothing was changed; add --force to change them.');
            return 1;
        }
        try {
            $total = 0;
            $position = null;
            $tooLong = [];
            foreach (PlainValues::run($table, is_null($only) ? null : strval($only), !$check, null, $position, $tooLong) as $column => $counts) {
                $this->line("{$column}: {$counts['rows']} rows, {$counts['revisions']} in the history");
                $total += array_sum($counts);
            }
            foreach ($tooLong as $column => $ids) {
                $this->warn(ColumnConverter::tooLongLine($column, $ids));
            }
            if ($check || boolval($this->option('archives'))) {
                $archives = PlainValues::archives($table, !$check);
                $total += $archives;
                $this->told('archive of the deleted rows', $archives, $check, '--archives');
            }
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }
        $this->info(($check ? 'Not encrypted: ' : 'Encrypted: ') . $total);
        if ($check || $logs) {
            foreach (PlainLogs::run(!$check) as $log => $count) {
                $this->told($log, $count, $check, '--logs');
            }
        }
        return 0;
    }

    protected function told(string $where, int $count, bool $check, string $option): void
    {
        if ($count > 0) {
            $this->line("{$where}: {$count} entries" . ($check ? " (not changed without {$option})" : ''));
        }
    }
}
