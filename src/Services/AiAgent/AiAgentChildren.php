<?php

namespace Exceedone\Exment\Services\AiAgent;

use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Features;

/**
 * The rows an AI worker adds to a child table of the row of its work (BYO AI, ISS03067, stage 3):
 * for example the draft of a reply under a ticket.
 *
 * - the parent is always the row of the work, and the table one of the child tables (a relation
 *   one to many) of its table that the AI worker may write (AiAgent::rulesFor()): Exment decides
 *   them, never the AI
 * - the rows are saved as drafts: saved as the user of the AI with ai_draft() (CustomValue), so
 *   the saving tells nobody (no notification, no plugin "saved", no mention, no automation)
 * - the mark of a draft is who made it: a row made by the user of an AI worker and not saved by a
 *   person since (isDraft()). When a person saves it, it is no longer a draft, and that saving is
 *   told as the row being made (CustomValue::savedEvent(): proceeded())
 * - undo deletes the rows that are still drafts (a row a person saved since is kept)
 */
class AiAgentChildren
{
    /** The most rows one plan adds. */
    public const MAX_ROWS = 5;

    /** The rows of a child table given with the work (the newest). */
    public const ROWS_SHOWN = 20;

    /**
     * The child table of a table by its name: a relation one to many, a table made by people that AI
     * may write (null: not a child table an AI adds rows to).
     *
     * @param CustomTable|string|null $parent
     */
    public static function childTable($parent, string $childName): ?CustomTable
    {
        $child = static::readChildTable($parent, $childName);
        return AiDataFilter::tableWritable($child) ? $child : null;
    }

    /**
     * The same, with a child table that is opened to AI to be read only.
     *
     * @param CustomTable|string|null $parent
     */
    protected static function readChildTable($parent, string $childName): ?CustomTable
    {
        if ($childName === '') {
            return null;
        }
        $parentTable = CustomTable::getEloquent($parent);
        $child = CustomTable::getEloquent($childName);
        if (!$parentTable instanceof CustomTable || !$child instanceof CustomTable) {
            return null;
        }
        if (in_array(strval($child->table_name), SystemTableName::arrays(), true) || AiDataFilter::tableHidden($child)) {
            return null;
        }
        $relation = CustomRelation::getRelationByParentChild($parentTable, $child, RelationType::ONE_TO_MANY);
        return isset($relation) ? $child : null;
    }

    /**
     * Whether a table is a child table of another opened to AI (one read only too: the rules of a work
     * keep it, and AiAgentRun::writeRules() leaves it out while it is not written).
     *
     * @param CustomTable|string|null $parent
     */
    public static function isChildTable($parent, string $childName): bool
    {
        return static::readChildTable($parent, $childName) !== null;
    }

    /**
     * Add the rows of a plan under the row of the work, as drafts, as the user of now (the user
     * of the AI). In the transaction of the caller.
     *
     * @param array<int, array<string, mixed>> $children the children of a plan checked (table, values: {column, value})
     * @return array<int, int> the ids of the rows, in the order of the plan
     * @throws AiPlanException
     */
    public static function add(CustomValue $record, array $children): array
    {
        $ids = [];
        foreach ($children as $child) {
            $childTable = static::childTable($record->custom_table, strval($child['table'] ?? ''));
            if (!isset($childTable)) {
                throw new AiPlanException(['The table "' . strval($child['table'] ?? '') . '" is not a child table of the row of the work.']);
            }
            $values = [];
            foreach ((array)($child['values'] ?? []) as $value) {
                if (is_array($value) && isset($value['column'])) {
                    $values[strval($value['column'])] = $value['value'] ?? null;
                }
            }
            $model = $childTable->getValueModel();
            if (!isset($model)) {
                throw new AiPlanException(['The table "' . strval($child['table'] ?? '') . '" has no rows.']);
            }
            $model->setValue($childTable->setDefaultValue($values));
            $model->parent_id = intval($record->id);
            $model->parent_type = strval($record->custom_table_name);
            $model->ai_draft(true);
            $model->saveOrFail();
            $ids[] = intval($model->id);
        }
        return $ids;
    }

    /**
     * Whether a row is a draft of an AI worker: made by the user of an AI worker and not saved by a
     * person since.
     */
    public static function isDraft(CustomValue $value): bool
    {
        $created = $value->created_user_id;
        if (!is_numeric($created) || !isMatchString($created, $value->updated_user_id)) {
            return false;
        }
        return static::madeByAi($value, $created);
    }

    /**
     * Whether a saving is a person saving a draft of an AI worker (the row is no longer a draft):
     * that saving is told as the row being made. Read in the event "updated" (the values before
     * are still there).
     */
    public static function proceeded(CustomValue $value): bool
    {
        $created = $value->created_user_id;
        if (!is_numeric($created) || isset($value->deleted_user_id) || !isMatchString($created, $value->getOriginal('updated_user_id'))) {
            return false;
        }
        if (isMatchString($created, $value->updated_user_id)) {
            return false;
        }
        return static::madeByAi($value, $created) && !AiAgentUsers::isUser($value->updated_user_id);
    }

    /**
     * @param mixed $created
     */
    protected static function madeByAi(CustomValue $value, $created): bool
    {
        if (!AiAgentRun::tableExists() || !Features::enabled(Features::AI_AGENT)) {
            return false;
        }
        $table = $value->custom_table;
        if (!isset($table) || in_array(strval($table->table_name), SystemTableName::arrays(), true)) {
            return false;
        }
        return AiAgentUsers::isUser($created);
    }

    /**
     * Delete the rows a run added that are still drafts, as the person of now. A row a person saved
     * since, or one they may not delete, is kept; a row deleted already is passed over.
     *
     * @param array<int, mixed> $children the children of the plan written (table, id)
     * @return array{deleted: array<int, string>, kept: array<int, string>} "table #id"
     */
    public static function undo(array $children): array
    {
        $deleted = [];
        $kept = [];
        foreach ($children as $child) {
            if (!is_array($child) || !isset($child['table'], $child['id'])) {
                continue;
            }
            $name = strval($child['table']) . ' #' . intval($child['id']);
            $table = CustomTable::getEloquent(strval($child['table']));
            if (!$table instanceof CustomTable) {
                continue;
            }
            /** @var CustomValue|null $row */
            $row = $table->getValueQuery()->where('id', intval($child['id']))->first();
            if (!isset($row)) {
                continue;
            }
            if (!static::isDraft($row) || $row->enableDelete() !== true) {
                $kept[] = $name;
                continue;
            }
            // deleted as quietly as it was added
            $row->ai_draft(true);
            $row->saved_notify(false);
            $row->delete();
            $deleted[] = $name;
        }
        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /**
     * The child tables a run adds rows to, as the AI is given them: the name, the label, the
     * columns it may write, and the rows there are under the row of the work (the newest; as an
     * AI is given rows: AiDataFilter).
     *
     * @param \Closure(CustomValue): bool|null $reads whether the AI worker reads a row too (the AI of a person)
     * @param bool $withRows false: the tables and their columns only
     * @param \Closure|null $named fn(CustomTable): bool, the tables whose rows are named (AiDataFilter::references())
     * @return array<int, array<string, mixed>>
     */
    public static function forAi(AiAgentRun $run, CustomValue $record, ?\Closure $reads = null, bool $withRows = true, ?\Closure $named = null): array
    {
        $out = [];
        foreach ($run->writeRules()['children'] as $childName => $columns) {
            $childTable = static::childTable($record->custom_table, strval($childName));
            if (!isset($childTable)) {
                continue;
            }
            $rows = [];
            if ($withRows && $childTable->enableAccess() === true) {
                $query = $childTable->getValueQuery()
                    ->where('parent_id', intval($record->id))
                    ->where('parent_type', strval($record->custom_table_name))
                    ->orderByDesc('id')->limit(static::ROWS_SHOWN);
                foreach ($query->get() as $row) {
                    if (!$row instanceof CustomValue || (isset($reads) && !$reads($row))) {
                        continue;
                    }
                    $rows[] = [
                        'id' => intval($row->id),
                        'values' => AiDataFilter::values($row->value, $childTable, true),
                        'references' => (object)AiDataFilter::references($row, $named),
                        'created_at' => $row->created_at?->format('Y-m-d H:i:s'),
                        'draft' => static::isDraft($row),
                    ];
                }
            }
            $out[] = [
                'table' => strval($childTable->table_name),
                'label' => strval($childTable->table_view_name),
                'columns_you_may_write' => AiAgentPlans::columnsForAi($childTable, $columns),
                'rows' => $rows,
            ];
        }
        return $out;
    }
}
