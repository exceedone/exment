<?php

namespace Exceedone\Exment\Database\Query;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\WholeValueRead;

/**
 * `value` read by the code of a site with DB::table(), whole on every table (WholeValueRead). The queries of a model are
 * marked ($ofModel): the model completes its value itself, from the typed columns, which are read with
 * it when the query names `value` (`pluck('value')`, `find(1, ['id', 'value'])`).
 *
 * @mixin \Illuminate\Database\Query\Builder
 */
trait ReadsWholeValue
{
    /** @var bool the query of a model (ModelBase::newEloquentBuilder) */
    public $ofModel = false;

    /**
     * @var bool a question of the conversion itself about a column by its name in the database (does it hold a value?): what is
     *      stored is the answer, whatever the state of the table is
     */
    public $ofStoredColumns = false;

    /** @var array{0: int, 1: int}|null when the query was begun: TableStorage::looks(), changes() */
    private $begunAt = null;

    /**
     * @param mixed $table
     * @param string|null $as
     * @return $this
     */
    public function from($table, $as = null)
    {
        $this->begunAt = [TableStorage::looks(), TableStorage::changes()];
        return parent::from($table, $as);
    }

    /**
     * A query made some time ago (the parts of a long list) may name columns that are empty since a conversion: the typed
     * columns of a table that has gone back to JSON, or an index column (column_...) made of the JSON of a table whose JSON
     * keeps no copy any more. Its answer would be empty too, and a list would end in the middle: refused in words. (A key like
     * `value->code` is made into SQL when the query runs, for the state of then.)
     *
     * Only when this process learned another state of the table since the query was made; for any code but Exment's also when it
     * learned it before: the name of a column may have been taken long ago (`$key = $column->getQueryKey()` before a loop).
     */
    private function namesColumnsOfNow(): void
    {
        if ($this->ofStoredColumns || $this->begunAt === null || !is_string($this->from) || !str_starts_with($this->from, 'exm__')) {
            return;
        }
        TableStorage::lookWhenDue();
        [$looks, $changes] = $this->begunAt;
        if ($looks === TableStorage::looks() && TableStorage::changes() === 0) {
            return;
        }
        $sql = $this->toSql();
        if (preg_match_all('/\bexm__(\w+)/u', $sql, $names) < 1
            || preg_match_all('/\b(?:' . PhysicalNaming::STAGING_PREFIX . '|' . PhysicalNaming::VIRTUAL_PREFIX . ')\w+/u', $sql, $columns) < 1) {
            return;
        }
        foreach (array_unique($names[1]) as $suuid) {
            $table = CustomTable::firstRecordCacheBy(['suuid'], [$suuid]);
            if ($table instanceof CustomTable && TableStorage::changedSince($table, 0) && count(array_intersect(ShadowlessQuery::emptyNow($table), $columns[0])) > 0
                && (TableStorage::changedSince($table, $changes) || self::askedOutsideOfExment())) {
                throw new \Exceedone\Exment\Exceptions\StorageConversionException(
                    'read refused: ' . strval(exmtrans('storage_conversion.message_list_before_conversion', ['table' => strval($table->table_view_name)])),
                    ['table' => $table->table_name]
                );
            }
        }
    }

    /**
     * Whether the code that asks is not Exment's: the nearest file on the stack that is none of Laravel, of the admin screens
     * (they ask for whoever called them) or of the query builder of Exment. A plugin, a package, a script without a class.
     */
    private static function askedOutsideOfExment(): bool
    {
        $exment = str_replace('\\', '/', dirname(__DIR__, 3)) . '/';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
            $file = str_replace('\\', '/', strval($frame['file'] ?? ''));
            if ($file === '' || str_starts_with($file, $exment . 'src/Database/') || preg_match('#/(?:vendor/laravel|vendor/illuminate|laravel-admin|exment-admin-core)/#u', $file) === 1) {
                continue;
            }
            return !str_starts_with($file, $exment);
        }
        return false;
    }

    /** @return bool */
    public function exists()
    {
        $this->namesColumnsOfNow();
        return parent::exists();
    }

    /**
     * @return array<int, mixed>
     */
    protected function runSelect()
    {
        $this->namesColumnsOfNow();
        $whole = $this->ofModel ? WholeValueRead::columnsOfModel($this) : WholeValueRead::columnsOf($this);
        if ($whole === null) {
            return parent::runSelect();
        }
        $columns = $this->columns;
        $this->columns = $whole;
        try {
            return parent::runSelect();
        } finally {
            $this->columns = $columns;
        }
    }

    /**
     * @return \Illuminate\Support\LazyCollection<int, mixed>
     */
    public function cursor()
    {
        $this->namesColumnsOfNow();
        $whole = $this->ofModel ? WholeValueRead::columnsOfModel($this) : WholeValueRead::columnsOf($this);
        if ($whole === null) {
            return parent::cursor();
        }
        // the SQL is made when the first row is asked: a copy of the query with these columns
        $query = clone $this;
        $query->ofModel = true;
        $query->columns = $whole;
        return $query->cursor();
    }
}
