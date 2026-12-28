<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;

/**
 * A relation of two tables made from the MCP server, as a table is (TableBuilder): first the plan
 * (plan_relation: checked, nothing made), shown to the person; then add_relation with the same
 * request and the confirmation of the plan. Between two tables made by people only, a new
 * relation only (two tables related already, in either direction, are refused), as the relation
 * page allows it: one parent of one_to_many for a child, and no loop. A many_to_many relation has
 * its pivot table, made when the relation is saved (CustomRelation). Kept in the operation log.
 */
class RelationBuilder
{
    /** The types an AI names, and the types of Exment. */
    public const TYPES = [
        'one_to_many' => RelationType::ONE_TO_MANY,
        'many_to_many' => RelationType::MANY_TO_MANY,
    ];

    /**
     * The request as a plan (a ToolError says what is wrong).
     *
     * @param array<string, mixed> $args
     * @return array{parent: string, child: string, type: string}
     */
    public static function plan(CustomTable $parent, CustomTable $child, array $args): array
    {
        foreach (['parent' => $parent, 'child' => $child] as $key => $table) {
            if (in_array($table->table_name, SystemTableName::arrays(), true)) {
                throw new ToolError("$key: relations are made here between the tables made by people, not with the tables of the system.");
            }
        }
        if (intval($parent->id) === intval($child->id)) {
            throw new ToolError('parent and child: two different tables.');
        }
        $type = strval($args['type'] ?? '');
        if (!array_key_exists($type, static::TYPES)) {
            throw new ToolError('type: one_to_many or many_to_many.');
        }
        $between = CustomRelation::query()->where(function ($query) use ($parent, $child) {
            $query->where('parent_custom_table_id', $parent->id)->where('child_custom_table_id', $child->id);
        })->orWhere(function ($query) use ($parent, $child) {
            $query->where('parent_custom_table_id', $child->id)->where('child_custom_table_id', $parent->id);
        })->exists();
        if ($between) {
            throw new ToolError("The tables \"{$parent->table_name}\" and \"{$child->table_name}\" have a relation already: a relation that is there is not changed here.");
        }
        // as the relation page (loopRelation): the two tables are not related through others
        if (static::reaches(intval($parent->id), intval($child->id), 'parent_custom_table_id', 'child_custom_table_id')
            || static::reaches(intval($parent->id), intval($child->id), 'child_custom_table_id', 'parent_custom_table_id')) {
            throw new ToolError("The tables \"{$parent->table_name}\" and \"{$child->table_name}\" are related through other tables already: the relation would make a loop.");
        }
        if ($type === 'one_to_many') {
            $other = CustomRelation::query()->where('child_custom_table_id', $child->id)->where('relation_type', RelationType::ONE_TO_MANY)->first();
            if (isset($other)) {
                $otherParent = CustomTable::getEloquent($other->parent_custom_table_id);
                throw new ToolError("The table \"{$child->table_name}\" is the child of " . (AiDataFilter::tableHidden($otherParent) ? 'another table' : '"' . strval($otherParent->table_name ?? '') . '"') . ' (one_to_many) already: a table has one parent of one_to_many. Use many_to_many.');
            }
        }
        return ['parent' => strval($parent->table_name), 'child' => strval($child->table_name), 'type' => $type];
    }

    /**
     * Whether a table reaches another through the relations, one way (down: from a parent to its
     * children; up: from a child to its parents).
     *
     * @param array<int, bool> $seen
     */
    protected static function reaches(int $from, int $to, string $fromKey, string $toKey, array &$seen = []): bool
    {
        if (isset($seen[$from])) {
            return false;
        }
        $seen[$from] = true;
        foreach (CustomRelation::query()->where($fromKey, $from)->pluck($toKey) as $next) {
            if (intval($next) === $to || static::reaches(intval($next), $to, $fromKey, $toKey, $seen)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Make the relation of a plan (and, for many_to_many, its pivot table), and keep it in the
     * operation log.
     *
     * @param array{parent: string, child: string, type: string} $plan
     */
    public static function add(CustomTable $parent, CustomTable $child, array $plan, LoginUser $user): CustomRelation
    {
        $relation = new CustomRelation();
        $relation->parent_custom_table_id = $parent->id;
        $relation->child_custom_table_id = $child->id;
        $relation->relation_type = static::TYPES[$plan['type']];
        // the pivot table of many_to_many is made when it is saved (CustomRelation::boot); not in a
        // transaction (MySQL commits at a CREATE TABLE)
        $relation->save();
        static::addBlock($parent, $child, intval($relation->relation_type));
        System::clearCache();
        TableBuilder::log('mcp/add_relation', $plan, $user);
        \Exceedone\Exment\Services\SchemaUpdates::record(TableBuilder::OWNER, ['relations' => [static::item($plan['parent'], $plan['child'])]]);
        return $relation;
    }

    /**
     * The block of the child in the default form of the parent, as the form page adds it: for
     * one_to_many, the rows of the child entered as a table on the page of the parent (with the
     * columns of the child); for many_to_many, the select of the rows of the child. A relation
     * removed takes its blocks with it (CustomRelation::deletingChildren).
     */
    protected static function addBlock(CustomTable $parent, CustomTable $child, int $type): void
    {
        System::clearRequestSession();
        $form = \Exceedone\Exment\Model\CustomForm::getDefault($parent);
        $blockType = $type === RelationType::ONE_TO_MANY ? \Exceedone\Exment\Enums\FormBlockType::ONE_TO_MANY : \Exceedone\Exment\Enums\FormBlockType::MANY_TO_MANY;
        if ($form->custom_form_blocks()->where('form_block_type', $blockType)->where('form_block_target_table_id', $child->id)->exists()) {
            return;
        }
        $block = new \Exceedone\Exment\Model\CustomFormBlock();
        $block->custom_form_id = $form->id;
        $block->form_block_type = $blockType;
        $block->form_block_target_table_id = $child->id;
        $block->form_block_view_name = $child->table_view_name;
        $block->available = true;
        if ($blockType !== \Exceedone\Exment\Enums\FormBlockType::ONE_TO_MANY) {
            $block->save();
            return;
        }
        // the rows as a table (as the form page sets it for a child block)
        $block->setOption('hasmany_type', '1');
        $block->save();
        $order = 1;
        foreach ($child->custom_columns()->orderBy('order')->get() as $column) {
            $formColumn = new \Exceedone\Exment\Model\CustomFormColumn();
            $formColumn->custom_form_block_id = $block->id;
            $formColumn->form_column_type = \Exceedone\Exment\Enums\FormColumnType::COLUMN;
            $formColumn->form_column_target_id = $column->id;
            $formColumn->order = $order++;
            $formColumn->row_no = 1;
            $formColumn->column_no = 1;
            $formColumn->width = 2;
            $formColumn->save();
        }
    }

    /** How SchemaUpdates keeps a relation: "parent>child". */
    public static function item(string $parent, string $child): string
    {
        return $parent . '>' . $child;
    }
}
