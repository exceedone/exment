<?php

namespace Exceedone\Exment\Services\ChangeApproval;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\ChangeSet;
use Exceedone\Exment\Model\ChangeSetItem;
use Exceedone\Exment\Model\CustomTable;

/**
 * The mark "made by AI" on the pages of the settings of a table (ISS03149): the last change set of
 * AI applied to the table, its number and who approved it. Nothing is added to the models of the
 * settings: it is read from the items of the change sets. Only while the feature is on.
 */
class ChangeSetMarks
{
    /**
     * The last change set of AI applied to a table (or to a column of it), or null.
     */
    public static function lastAi(CustomTable $table, ?string $column = null): ?ChangeSet
    {
        if (!ChangeApproval::enabled()) {
            return null;
        }
        $items = ChangeSetItem::query()->select('change_set_id')->where('table_name', $table->table_name);
        if (isset($column)) {
            $items->where('kind', 'column')->where('target', $table->table_name . '.' . $column);
        }
        $set = ChangeSet::query()->where('status', ChangeSet::APPLIED)->where('is_ai', true)->whereIn('id', $items)->orderByDesc('id')->first();
        return $set instanceof ChangeSet ? $set : null;
    }

    /**
     * The mark as HTML (escaped), or "" when there is none.
     */
    public static function html(CustomTable $table, ?string $column = null): string
    {
        $set = static::lastAi($table, $column);
        if (!isset($set)) {
            return '';
        }
        $approver = isset($set->decided_by) ? getModelName(SystemTableName::USER)::query()->withoutGlobalScopes()->find($set->decided_by) : null;
        $name = $approver instanceof \Exceedone\Exment\Model\CustomValue ? strval($approver->getValue('user_name')) : '-';
        $text = strval(exmtrans('change_set.mark', ['number' => $set->number(), 'approver' => $name]));
        return '<p class="text-info" data-change-set-mark="' . intval($set->id) . '"><span class="label label-info">' . e(strval(exmtrans('change_set.ai_mark'))) . '</span> '
            . '<a href="' . e(ChangeSets::url($set)) . '">' . e($text) . '</a></p>';
    }
}
