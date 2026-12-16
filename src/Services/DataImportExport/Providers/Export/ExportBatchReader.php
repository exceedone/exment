<?php

namespace Exceedone\Exment\Services\DataImportExport\Providers\Export;

use ExmentAdminCore\Admin\Grid;
use ExmentAdminCore\Admin\Grid\Model as GridModel;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model as EloquentModel;

/**
 * Reads all the rows of an export ("all data" and the selected rows, not the current page) in
 * batches, without OFFSET.
 *
 * Before: the rows were read with chunk(100), which is "limit 100 offset N" for every page. The
 * database reads and throws away N rows for each of them, so a table of 500,000 rows was 5,000
 * queries, each slower than the one before, and every row read stayed in memory until the end.
 *
 * Now, two steps:
 * 1. the ids of the rows, in the order of the export, in one query (the same query as the list:
 *    the same filters, the same permission scopes, the same sorts, and the id last as the pages
 *    of the list do). Only integers are kept: about 16 bytes a row.
 * 2. the rows themselves, a batch of ids at a time ("where id in (...)" on the same query, so the
 *    filters and the scopes apply to every batch again), put back in the order of the ids.
 *
 * This is the same on MySQL, MariaDB and SQL Server: no OFFSET, no cursor kept open while other
 * queries run, and the ids are written into the SQL as integers (no limit of parameters).
 *
 * The order is the one of the list. Rows with the same value of the sorted column come by id
 * (before, without the id, their order was not defined and could change from one page of 100 to
 * the next, so a row could be exported twice or not at all). A row deleted while the export runs
 * is left out; a row added while it runs is not in the file.
 *
 * Not used (null, and the export reads as before) for the current page (it is read as the page
 * of the list), for a grouped query (a summary view), when the ids cannot be read, and when
 * "exment.export_batch_size" is 0.
 */
class ExportBatchReader
{
    public const DEFAULT_BATCH_SIZE = 1000;

    /**
     * The reader of a grid (false: read as before). Kept for the export: the providers of the child
     * tables read the same ids, not the query again.
     *
     * @var \WeakMap<object, ExportBatchReader|false>|null
     */
    protected static $readers;

    /**
     * The query of the list, with its filters and sorts (the scopes are applied when it runs).
     *
     * @var EloquentBuilder<EloquentModel>
     */
    protected $query;

    /** @var string */
    protected $keyName;

    /** @var string */
    protected $qualifiedKeyName;

    /**
     * The ids of the rows, in the order of the export.
     *
     * @var array<int, int>
     */
    protected $ids = [];

    /**
     * @param EloquentBuilder<EloquentModel> $query
     */
    protected function __construct(EloquentBuilder $query)
    {
        $this->query = $query;
        $this->keyName = strval($query->getModel()->getKeyName());
        $this->qualifiedKeyName = strval($query->getModel()->getQualifiedKeyName());
    }

    /**
     * The rows read together. 0: this reader is not used (the export reads as before).
     */
    public static function batchSize(): int
    {
        $size = config('exment.export_batch_size', static::DEFAULT_BATCH_SIZE);
        if (is_null($size) || $size === '') {
            return static::DEFAULT_BATCH_SIZE;
        }
        return max(0, intval($size));
    }

    /**
     * The reader of the grid of an export, or null when its rows are read as before.
     *
     * @param mixed $grid the grid of the export (ExmentAdminCore\Admin\Grid)
     */
    public static function forGrid($grid): ?ExportBatchReader
    {
        if (!($grid instanceof Grid) || static::batchSize() <= 0) {
            return null;
        }
        if (!isset(static::$readers)) {
            /** @var \WeakMap<object, ExportBatchReader|false> $readers */
            $readers = new \WeakMap();
            static::$readers = $readers;
        }
        if (isset(static::$readers[$grid])) {
            $reader = static::$readers[$grid];
            return $reader === false ? null : $reader;
        }

        $reader = null;
        try {
            $reader = static::make($grid);
        } catch (\Throwable $e) {
            // a query that cannot be read by its ids: as before
            \Log::warning('Export: the rows are read page by page (the batch reader could not be used). ' . $e->getMessage());
            $reader = null;
        }
        static::$readers[$grid] = $reader ?? false;
        return $reader;
    }

    protected static function make(Grid $grid): ?ExportBatchReader
    {
        $model = $grid->model();
        if (!($model instanceof GridModel) || static::isPaginated($model)) {
            return null;
        }
        // the query of the grid was built already (read as before by somebody): as before
        /** @var mixed $eloquent a model at first; a query, a page or the rows once it was read */
        $eloquent = $model->eloquent();
        if (!($eloquent instanceof EloquentModel)) {
            return null;
        }

        // the query of the list: the filters of the request and every query of the grid, as
        // Grid\Model::chunk() builds it
        /** @var mixed $query */
        $query = $grid->getFilter()->getModel()->getQueryBuilder();
        if ($query instanceof EloquentModel) {
            $query = $query->newQuery();
        }
        if (!($query instanceof EloquentBuilder)) {
            return null;
        }
        if ($query->getModel()->getKeyType() !== 'int') {
            return null;
        }
        $base = $query->getQuery();
        if (!empty($base->groups) || !empty($base->havings) || !empty($base->unions) || !empty($base->aggregate)
            || $base->distinct !== false || !is_null($base->limit) || !is_null($base->offset)) {
            return null;
        }

        $reader = new self($query);
        $reader->readIds();
        return $reader;
    }

    /**
     * Whether the grid reads one page (the current page).
     *
     */
    protected static function isPaginated(GridModel $model): bool
    {
        // no getter in the grid: read as it is (an error: read as before, see forGrid)
        $property = new \ReflectionProperty($model, 'usePaginate');
        return boolval($property->getValue($model));
    }

    /**
     * Step 1: the ids in the order of the export, in one query.
     */
    protected function readIds(): void
    {
        $query = clone $this->query;
        $query->setEagerLoads([]);
        // the id last, as the pages of the list (ExtendedBuilder::orderByIdLast)
        if (method_exists($query, 'withIdOrderedLast')) {
            $query->withIdOrderedLast();
        }
        // the scopes (the permission of the user, not deleted) are applied here
        $base = $query->toBase();
        if (empty($base->orders)) {
            $base->orderBy($this->qualifiedKeyName, 'asc');
        }

        try {
            // the id only
            $idOnly = clone $base;
            $idOnly->select([$this->qualifiedKeyName]);
            $this->ids = $this->idsOf($idOnly);
        } catch (\Illuminate\Database\QueryException $e) {
            // a sort that needs a column of the list (an alias): the columns of the list are kept
            $this->ids = $this->idsOf($base);
        }
    }

    /**
     * @return array<int, int>
     */
    protected function idsOf(\Illuminate\Database\Query\Builder $base): array
    {
        $ids = [];
        foreach ($base->cursor() as $row) {
            $ids[] = intval(((array)$row)[$this->keyName] ?? 0);
        }
        return $ids;
    }

    /**
     * The ids of all the rows, in the order of the export.
     *
     * @return array<int, int>
     */
    public function ids(): array
    {
        return $this->ids;
    }

    public function count(): int
    {
        return count($this->ids);
    }

    /**
     * Step 2: the rows, a batch at a time, in the order of the ids. Each batch is the query of
     * the list again (filters, scopes, eager loads) for its ids; nothing of a batch is kept here
     * after the next one is asked for.
     *
     * @return \Generator<int, EloquentCollection<int, EloquentModel>, mixed, void>
     */
    public function batches(?int $size = null): \Generator
    {
        $size = $size ?? static::batchSize();
        if ($size <= 0) {
            $size = static::DEFAULT_BATCH_SIZE;
        }
        $total = count($this->ids);
        for ($offset = 0; $offset < $total; $offset += $size) {
            $slice = array_slice($this->ids, $offset, $size);

            $query = clone $this->query;
            // the order is the one of the ids
            $query->getQuery()->reorder();
            $query->getQuery()->whereIntegerInRaw($this->qualifiedKeyName, $slice);

            $found = [];
            foreach ($query->get() as $record) {
                $found[$record->getKey()] = $record;
            }
            $records = [];
            foreach ($slice as $id) {
                if (isset($found[$id])) {
                    $records[] = $found[$id];
                }
            }
            unset($found, $query);

            yield $this->query->getModel()->newCollection($records);

            unset($records);
            gc_collect_cycles();
        }
    }
}
