<?php

namespace Exceedone\Exment\Services\Installer;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * A schema builder that makes nothing: it keeps the columns of the tables a migration would create.
 *
 * Bound as "db.schema" only while SkeletonMigrationReconciler reads one migration of the Laravel skeleton. A migration that
 * does anything but create tables is not one of those: $onlyCreates is false then.
 */
class RecordTablesSchema
{
    /** @var array<string, array<int, string>> table => its columns */
    public $tables = [];

    /** @var bool */
    public $onlyCreates = true;

    /** @var Builder */
    protected $builder;

    public function __construct(Builder $builder)
    {
        $this->builder = $builder;
    }

    /**
     * @param string $table
     * @param Closure $callback
     */
    public function create($table, Closure $callback): void
    {
        $blueprint = new Blueprint($this->builder->getConnection(), $table, $callback);
        $this->tables[$table] = array_map(fn ($column) => strval($column->get('name')), array_values($blueprint->getColumns()));
    }

    /** "Create it when it is not there": the columns are asked for in any case. */
    public function hasTable(): bool
    {
        return false;
    }

    /**
     * @param string $method
     * @param array<mixed> $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        $this->onlyCreates = false;
        return null;
    }
}
