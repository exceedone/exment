<?php

namespace Exceedone\Exment\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * All the records of a definition table (custom_columns, custom_form_columns ...) read for a
 * request, as rows: the model of a record is made when the record is asked for.
 *
 * A page asks a few columns of a site with a thousand; making the models of all of them, and
 * reading the keys of each through its model for the index, took longer than the rest of the
 * permission check it began with. The rows are the same as before, read at the same time; a model
 * is made once, so the same record is always the same object, also in all().
 */
class LazyRecords
{
    /**
     * A new model of the class, with what every model read from the database has. Each record is a
     * clone of it: making a model runs the initialization of its traits.
     *
     * @var Model
     */
    protected $prototype;

    /**
     * @var array<int|string, array<string, mixed>>
     */
    protected $rows;

    /**
     * The class of the collection of all the records.
     *
     * @var class-string
     */
    protected $collectionClass;

    /**
     * @var array<int|string, Model>
     */
    protected $models = [];

    /**
     * @var Collection<int|string, Model>|null
     */
    protected $all;

    /**
     * Fields => [index key => the keys of the rows].
     *
     * @var array<string, array<string, array<int|string>>>
     */
    protected $indexes = [];

    /**
     * @param Model $model a model of the class of the records
     * @param array<int|string, array<string, mixed>> $rows the attributes as the database gave them
     * @param class-string $collectionClass
     */
    public function __construct(Model $model, array $rows, string $collectionClass)
    {
        $this->prototype = $model->newInstance([], true);
        $this->rows = $rows;
        $this->collectionClass = $collectionClass;
    }

    /**
     * Whether the values of the fields can be read from the rows, without the model: columns with
     * no accessor and no cast that changes how the value reads as a string.
     *
     * @param array<string> $fields
     */
    public function canIndex(array $fields): bool
    {
        if (isset($this->indexes[implode('|', $fields)])) {
            return true;
        }
        $row = count($this->rows) > 0 ? $this->rows[array_key_first($this->rows)] : [];
        foreach ($fields as $field) {
            if (count($this->rows) > 0 && !array_key_exists($field, $row)) {
                return false;
            }
            if ($this->prototype->hasAnyGetMutator($field)) {
                return false;
            }
            if ($this->prototype->hasCast($field) && !$this->prototype->hasCast($field, ['int', 'integer', 'string'])) {
                return false;
            }
            if (in_array($field, $this->prototype->getDates(), true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The records with an index key, by their original keys.
     *
     * @param array<string> $fields
     * @param string $value the index key asked
     * @param \Closure(array<string, mixed>): string $indexKey the index key of a row
     * @return array<int|string, Model>
     */
    public function find(array $fields, string $value, \Closure $indexKey): array
    {
        $name = implode('|', $fields);
        if (!isset($this->indexes[$name])) {
            $index = [];
            foreach ($this->rows as $key => $row) {
                $index[$indexKey($row)][] = $key;
            }
            $this->indexes[$name] = $index;
        }

        $results = [];
        foreach ($this->indexes[$name][$value] ?? [] as $key) {
            $results[$key] = $this->model($key);
        }
        return $results;
    }

    /**
     * All the records (the models already made are the same objects in it).
     *
     * @return Collection<int|string, Model>
     */
    public function all(): Collection
    {
        if (!isset($this->all)) {
            $models = [];
            foreach (array_keys($this->rows) as $key) {
                $models[$key] = $this->model($key);
            }
            /** @var Collection<int|string, Model> $all */
            $all = new $this->collectionClass($models);
            $this->all = $all;
        }
        return $this->all;
    }

    /**
     * Whether a collection is the one of all().
     *
     * @param mixed $records
     */
    public function isAll($records): bool
    {
        return isset($this->all) && $this->all === $records;
    }

    /**
     * How many models were made (for the tests).
     */
    public function countMade(): int
    {
        return count($this->models);
    }

    /**
     * The model of a row, as Model::newFromBuilder() makes it.
     *
     * @param int|string $key
     */
    protected function model($key): Model
    {
        if (!isset($this->models[$key])) {
            $model = clone $this->prototype;
            $model->setRawAttributes($this->rows[$key], true);
            \Closure::bind(function () use ($model) {
                $model->fireModelEvent('retrieved', false);
            }, null, get_class($model))();
            $this->models[$key] = $model;
        }
        return $this->models[$key];
    }
}
