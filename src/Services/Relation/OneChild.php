<?php

namespace Exceedone\Exment\Services\Relation;

use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\ImportUniqueCheckIndex;
use Illuminate\Support\Facades\DB;

/**
 * "One child per parent" on a one-to-many relation (ISS02875, GitHub #995): a 1:1 relation made of
 * the 1:n one, with the option one_child of the relation. Nothing of the data changes; the saves
 * that would give a parent a second child are refused, wherever they come from:
 * - the form of the child, the API, the import, the data sync (CustomTable::validateValue and
 *   CustomValue::validateSaving): childErrors();
 * - the form of the parent with its child rows: rowsErrors();
 * - turning the option on while a parent has two children or more: settingErrors().
 */
class OneChild
{
    public static function enabled(?CustomRelation $relation): bool
    {
        return isset($relation)
            && isMatchString($relation->relation_type, RelationType::ONE_TO_MANY)
            && boolval($relation->getOption('one_child'));
    }

    /**
     * The errors of a record of the child table whose parent already has a child.
     *
     * @param array<string, mixed> $value the input: parent_id and parent_type at its top (API, import)
     * @param \Exceedone\Exment\Model\CustomValue|null $custom_value the record saved (null: a new one)
     * @param array<string, mixed> $options uniqueCheckIndex, uniqueCheckRowKey: the rows of the same import and this one;
     *                                      uniqueCheckSiblings: the other rows, when there is no index;
     *                                      skipOneChild: a row of the parent's form (counted there)
     * @return array<string, array<int, string>>
     */
    public static function childErrors(CustomTable $child, array $value, $custom_value = null, array $options = []): array
    {
        if (boolval(array_get($options, 'skipOneChild'))) {
            return [];
        }
        $parentId = array_get($value, 'parent_id');
        if (is_nullorempty($parentId) && isset($custom_value)) {
            $parentId = $custom_value->parent_id;
        }
        if (is_nullorempty($parentId)) {
            return [];
        }
        $parentType = array_get($value, 'parent_type');
        if (is_nullorempty($parentType) && isset($custom_value)) {
            $parentType = $custom_value->parent_type;
        }

        foreach (CustomRelation::getRelationsByChild($child, RelationType::ONE_TO_MANY) as $relation) {
            if (!static::enabled($relation)) {
                continue;
            }
            $parent = $relation->parent_custom_table_cache;
            if (!isset($parent) || (!is_nullorempty($parentType) && !isMatchString($parentType, $parent->table_name))) {
                continue;
            }
            $selfId = isset($custom_value) && $custom_value->exists ? $custom_value->id : null;
            $taken = static::childrenQuery($child, $parent, $parentId)
                ->when(!is_null($selfId), fn ($query) => $query->where('id', '<>', $selfId))
                ->exists();
            // the other rows of the same import with the same parent
            if (!$taken) {
                foreach ((array) array_get($options, 'uniqueCheckSiblings', []) as $sibling) {
                    if (isMatchString(array_get($sibling, 'parent_id'), $parentId)
                        && (is_nullorempty(array_get($sibling, 'parent_type')) || isMatchString(array_get($sibling, 'parent_type'), $parent->table_name))) {
                        $taken = true;
                        break;
                    }
                }
            }
            // an import: name the rows of the file with the same parent
            $index = array_get($options, 'uniqueCheckIndex');
            $lines = !$taken && $index instanceof ImportUniqueCheckIndex ? $index->linesOfParent($parentId) : [];
            if (count($lines) > 1 && in_array(array_get($options, 'uniqueCheckRowKey'), $lines, true)) {
                return ['parent_id' => [exmtrans('custom_relation.message.one_child_same_file', [
                    'parent' => $parent->table_view_name,
                    'count' => count($lines),
                    'rows' => implode(', ', array_map(fn ($line) => intval($line) + 1, array_slice($lines, 0, 10))) . (count($lines) > 10 ? ', ...' : ''),
                ])]];
            }
            if ($taken) {
                return ['parent_id' => [exmtrans('custom_relation.message.one_child_taken', ['parent' => $parent->table_view_name])]];
            }
        }
        return [];
    }

    /**
     * The form of the parent: at most one child row of a relation with one child.
     *
     * @param array<int|string, mixed> $rows the rows posted (the removed ones left out)
     * @return array<string, array<int, string>>
     */
    public static function rowsErrors(CustomRelation $relation, array $rows, string $relationName): array
    {
        if (!static::enabled($relation) || count($rows) <= 1) {
            return [];
        }
        return [$relationName => [exmtrans('custom_relation.message.one_child_rows', ['child' => $relation->child_custom_table_cache->table_view_name ?? ''])]];
    }

    /**
     * The settings of the relation: the option turned on while a parent has two children or more.
     *
     * @return string|null the error, null when it can be turned on
     */
    public static function settingError(?CustomTable $parent, ?CustomTable $child): ?string
    {
        if (!isset($parent) || !isset($child)) {
            return null;
        }
        $count = DB::query()->fromSub(
            DB::table(getDBTableName($child))
                ->select('parent_id')
                ->where('parent_type', $parent->table_name)
                ->whereNull('deleted_at')
                ->whereNotNull('parent_id')
                ->groupBy('parent_id')
                ->havingRaw('count(*) > 1'),
            'many'
        )->count();
        return $count > 0 ? exmtrans('custom_relation.message.one_child_existing', ['count' => number_format($count)]) : null;
    }

    /** The children of a parent (the deleted ones left out), without the permissions of the viewer. */
    protected static function childrenQuery(CustomTable $child, CustomTable $parent, mixed $parentId): \Illuminate\Database\Query\Builder
    {
        return DB::table(getDBTableName($child))
            ->where('parent_type', $parent->table_name)
            ->where('parent_id', $parentId)
            ->whereNull('deleted_at');
    }
}
