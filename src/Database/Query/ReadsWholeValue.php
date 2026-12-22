<?php

namespace Exceedone\Exment\Database\Query;

use Exceedone\Exment\Services\Storage\WholeValueRead;

/**
 * `value` read by the code of a site with DB::table(), whole on every table (WholeValueRead). The queries of a model are
 * marked ($ofModel): the model completes its value itself.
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
        $whole = $this->ofModel ? null : WholeValueRead::columnsOf($this);
        if ($whole === null) {
            return parent::runSelect();
        }
        return $this->readWhole($whole, fn ($query) => $query->selectColumns());
    }

    /** @return array<int, mixed> */
    private function selectColumns(): array
    {
        return parent::runSelect();
    }

    /**
     * Run the select with the columns made for it. The list of the columns may be old: a column was dropped by another
     * process while this one runs. Then it is read again, once, and the query is run again; when that does not help, the
     * query is run as it was written (its own error, if it has one). Only a select comes here, never a write.
     *
     * @template T
     * @param array<int, mixed> $columns
     * @param \Closure(static): T $read
     * @return T
     */
    private function readWhole(array $columns, \Closure $read)
    {
        for ($again = false;; $again = true) {
            $query = clone $this;
            $query->ofModel = true;
            $query->columns = $columns;
            try {
                return $read($query);
            } catch (\Illuminate\Database\QueryException $ex) {
                // 42S22: no such column
                if (strval($ex->getCode()) !== '42S22') {
                    throw $ex;
                }
            }
            $columns = !$again && WholeValueRead::readColumnsAgain($this) ? WholeValueRead::columnsOf($this) : null;
            if ($columns === null) {
                $query = clone $this;
                $query->ofModel = true;
                return $read($query);
            }
        }
    }

    /**
     * @return \Illuminate\Support\LazyCollection<int, mixed>
     */
    public function cursor()
    {
        $whole = $this->ofModel ? null : WholeValueRead::columnsOf($this);
        if ($whole === null) {
            return parent::cursor();
        }
        $source = clone $this;
        return new \Illuminate\Support\LazyCollection(function () use ($source, $whole) {
            // the SQL runs when the first row is asked: an error of its columns comes before any row
            $rows = $source->readWhole($whole, function ($query) {
                $rows = (function () use ($query) {
                    yield from $query->cursor();
                })();
                $rows->valid();
                return $rows;
            });
            // a generator that has ended without a row cannot be given on
            if ($rows->valid()) {
                yield from $rows;
            }
        });
    }
}
