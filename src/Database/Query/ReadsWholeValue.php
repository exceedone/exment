<?php

namespace Exceedone\Exment\Database\Query;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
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

    /** @var int|null TableStorage::looks() when the query was begun */
    private $begunAt = null;

    /**
     * @param mixed $table
     * @param string|null $as
     * @return $this
     */
    public function from($table, $as = null)
    {
        $this->begunAt = TableStorage::looks();
        return parent::from($table, $as);
    }

    /**
     * A query made some time ago (the parts of a long list) may name the typed columns of a table that has gone back to JSON
     * since: they are empty then, and its answer would be too. Refused in words. (A key like `value->code` is made into SQL
     * when the query runs, for the state of then.)
     */
    private function namesColumnsOfNow(): void
    {
        if ($this->begunAt === null || !is_string($this->from) || !str_starts_with($this->from, 'exm__')) {
            return;
        }
        TableStorage::lookWhenDue();
        if ($this->begunAt === TableStorage::looks()) {
            return;
        }
        $table = \Exceedone\Exment\Model\CustomTable::firstRecordCacheBy(['suuid'], [preg_split('/\s/u', substr($this->from, 5))[0] ?? '']);
        if ($table instanceof \Exceedone\Exment\Model\CustomTable && in_array(TableStorage::fromModel($table)->state(), [StorageState::JSON, StorageState::PROVISIONED], true)
            && preg_match('/\b' . PhysicalNaming::STAGING_PREFIX . '\w+/', $this->toSql()) === 1) {
            throw new \Exceedone\Exment\Exceptions\StorageConversionException(
                'read refused: ' . strval(exmtrans('storage_conversion.message_list_before_conversion', ['table' => strval($table->table_view_name)])),
                ['table' => $table->table_name]
            );
        }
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
