<?php

namespace Exceedone\Exment\Database\Query;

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
     * @return array<int, mixed>
     */
    protected function runSelect()
    {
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
