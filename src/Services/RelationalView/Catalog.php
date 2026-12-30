<?php

namespace Exceedone\Exment\Services\RelationalView;

use Exceedone\Exment\Database\Query\Grammars\GrammarInterface;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\BoardQuery;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Illuminate\Database\Query\Builder;

/**
 * Rebuild the catalogue for the viewer on every request. Only semantic IDs
 * travel to the client. Database names and expressions stay here.
 */
class Catalog
{
    /** @var array<int, CustomTable> */
    private array $tables = [];

    /** @var array<int, array<string, mixed>> */
    public array $schema = [];

    /** @var array<string, array<string, mixed>> */
    public array $edges = [];

    public function __construct()
    {
        foreach (CustomTable::allRecords() as $table) {
            if ($table->system_flg || !$table->hasPermission() || !$table->hasViewPermission()) {
                continue;
            }
            $id = (int)$table->id;
            $this->tables[$id] = $table;
            $fields = ['id' => ['label' => 'ID', 'number' => true]];
            foreach ($table->custom_columns_cache as $column) {
                if (EncryptedColumns::isEncrypted($column)
                    || in_array($column->column_type, [ColumnType::FILE, ColumnType::IMAGE, ColumnType::EDITOR], true)) {
                    continue;
                }
                $key = 'c' . $column->id;
                $fields[$key] = [
                    'label' => $column->column_view_name,
                    'number' => in_array($column->column_type, ColumnType::COLUMN_TYPE_CALC(), true),
                ];
                if ($column->column_type === ColumnType::SELECT_TABLE) {
                    $this->edges[$key] = ['from' => $id, 'to' => (int)$column->getOption('select_target_table'),
                        'label' => $column->column_view_name, 'key' => $key, 'multiple' => $column->isMultipleEnabled()];
                }
            }
            $this->schema[$id] = ['label' => $table->table_view_name, 'fields' => $fields];
        }
        foreach (CustomRelation::query()->get() as $relation) {
            $this->edges['r' . $relation->id] = [
                'from' => (int)$relation->child_custom_table_id,
                'to' => (int)$relation->parent_custom_table_id,
                'label' => (int)$relation->relation_type === RelationType::ONE_TO_MANY ? 'N:1' : 'N:M',
            ];
        }
        foreach ($this->edges as $key => $edge) {
            if (!isset($this->tables[$edge['from']], $this->tables[$edge['to']])) {
                unset($this->edges[$key]);
            }
        }
    }

    /** @param array<string, bool> $needed */
    public function source(int $id, string $prefix, array $needed): Builder
    {
        $table = $this->tables[$id];
        $name = getDBTableName($table);
        $query = $table->getValueQuery()->toBase()->select("$name.id as {$prefix}id");
        if (isset($needed['parent'])) {
            $query->addSelect("$name.parent_id as {$prefix}parent", "$name.parent_type as {$prefix}type");
        }
        foreach ($table->custom_columns_cache as $column) {
            $key = 'c' . $column->id;
            if (!isset($needed[$key])) {
                continue;
            }
            $sql = $this->schema[$id]['fields'][$key]['number']
                ? BoardQuery::number($table, $column->column_name)
                : BoardQuery::column($table, $column->column_name);
            $query->addSelect(BoardQuery::raw($sql . ' as ' . $prefix . $key));
        }
        return $query;
    }

    public function membership(int $tableId, string $key, string $child, string $parent): Builder
    {
        $table = $this->tables[$tableId];
        $name = getDBTableName($table);
        $query = $table->getValueQuery()->toBase()->select("$name.id")->whereColumn("$name.id", $child);
        $grammar = $query->getGrammar();
        foreach ($table->custom_columns_cache as $column) {
            if ('c' . $column->id === $key && $grammar instanceof GrammarInterface) {
                $grammar->whereInArrayColumn($query, $name, $parent, $name . '.' . $column->getQueryKey());
                return $query;
            }
        }
        throw new \InvalidArgumentException();
    }

    public function parentName(int $id): string
    {
        return $this->tables[$id]->table_name;
    }

    public function pivot(int $parent, int $child): string
    {
        return CustomRelation::getRelationNamebyTables($this->tables[$parent], $this->tables[$child]);
    }
}
