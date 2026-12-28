<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowStatus;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * The page of the expenses (the expenses of the request pack made an application): the claims of
 * the month and their amount, the claims waiting for approval, and the amounts of the month by
 * department and by account. Read from the tables of the pack, as the person who looks may read
 * them (an applicant sees their own claims, an approver all of them). Off until it is turned on
 * in Feature management. The counts and the sums are made by the database (BoardQuery).
 */
class ExpenseApp
{
    public const FEATURE = 'expense_app';

    public const EXPENSE = 'request_expense';
    public const DETAIL = 'request_expense_detail';

    /** The department of a claim (a column of the pack since 8.0; a site that installed it before may not have it). */
    public const DEPARTMENT = 'department';

    /** The rows shown in each list. */
    public const LIST_MAX = 50;

    public static function enabled(): bool
    {
        return Features::allowed(static::FEATURE);
    }

    /** A table of the pack the viewer may read, or null. */
    public static function table(string $name): ?CustomTable
    {
        $table = CustomTable::getEloquent($name);
        return $table instanceof CustomTable && $table->hasPermission() ? $table : null;
    }

    /**
     * The figures and the lists of the page (null when the table of the claims is not there or not readable).
     *
     * @return array<string, mixed>|null
     */
    public static function summary(?Carbon $today = null): ?array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $expenses = static::table(static::EXPENSE);
        if (!isset($expenses)) {
            return null;
        }
        $hasDepartment = CustomColumn::getEloquent(static::DEPARTMENT, $expenses) instanceof CustomColumn;
        $from = $today->copy()->startOfMonth();
        $to = $today->copy()->endOfMonth();

        // the claims of the month the viewer may read (the scope of the model), counted and added
        // up by the database (by department)
        $ofMonth = fn () => $expenses->getValueModel()->query()->where(ValueKey::of($expenses, 'apply_date'), '>=', $from->format('Y-m-d'))->where(ValueKey::of($expenses, 'apply_date'), '<=', $to->format('Y-m-d'));
        $monthCount = 0;
        $monthAmount = 0.0;
        $byDepartment = [];
        foreach (BoardQuery::groups($ofMonth(), $expenses, $hasDepartment ? [static::DEPARTMENT] : [], 'total') as $group) {
            $monthCount += $group['count'];
            $monthAmount += $group['sum'];
            if ($hasDepartment) {
                $department = strval($group['row']->getValue(static::DEPARTMENT, true));
                $department = $department !== '' ? $department : '-';
                $byDepartment[$department] = ($byDepartment[$department] ?? 0) + $group['sum'];
            }
        }
        arsort($byDepartment);

        // the amounts of the month by account: the lines of the claims of the month, as the viewer may read them
        $byAccount = null;
        $details = static::table(static::DETAIL);
        if (isset($details) && $monthCount > 0) {
            $byAccount = [];
            $claims = $ofMonth()->toBase()->select(getDBTableName($expenses) . '.id')->pluck('id')->map(fn ($id) => intval($id))->all();
            $lines = $details->getValueModel()->query()->whereIn('parent_id', $claims)->where('parent_type', static::EXPENSE);
            foreach (BoardQuery::groups($lines, $details, ['account'], 'amount') as $group) {
                $account = strval($group['row']->getValue('account', true));
                $account = $account !== '' ? $account : '-';
                $byAccount[$account] = ($byAccount[$account] ?? 0) + $group['sum'];
            }
            arsort($byAccount);
        } elseif (isset($details)) {
            $byAccount = [];
        }

        // the claims waiting for approval: the latest status is locked and not the completed one
        // (applied; a claim sent back is not locked), as the viewer may read them
        $waiting = [];
        $workflow = Workflow::getWorkflowByTable($expenses);
        if (isset($workflow)) {
            $statuses = WorkflowStatus::query()->where('workflow_id', $workflow->id)->get()
                ->filter(fn ($status) => boolval($status->datalock_flg) && !boolval($status->completed_flg))->pluck('id')->all();
            $ids = count($statuses) === 0 ? [] : \DB::table('workflow_values')->where('morph_type', static::EXPENSE)->where('latest_flg', 1)
                ->whereIn('workflow_status_to_id', $statuses)->pluck('morph_id')->all();
            if (count($ids) > 0) {
                foreach ($expenses->getValueModel()->query()->whereIn('id', $ids)->get() as $claim) {
                    /** @var CustomValue $claim */
                    $date = static::date($claim->getValue('apply_date'));
                    $waiting[] = [
                        'id' => intval($claim->id), 'url' => $claim->getUrl(),
                        'date' => $date, 'days' => isset($date) && $date->lessThanOrEqualTo($today) ? intval($date->diffInDays($today)) : 0,
                        'title' => strval($claim->getValue('title', true)),
                        'applicant' => strval($claim->created_user),
                        'department' => $hasDepartment ? strval($claim->getValue(static::DEPARTMENT, true)) : '',
                        'amount' => floatval($claim->getValue('total')),
                    ];
                }
            }
        }
        usort($waiting, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return [
            'month_count' => $monthCount,
            'month_amount' => $monthAmount,
            'waiting_count' => count($waiting),
            'waiting_amount' => array_sum(array_column($waiting, 'amount')),
            'waiting' => array_slice($waiting, 0, static::LIST_MAX),
            'has_department' => $hasDepartment,
            'by_department' => $byDepartment,
            'by_account' => $byAccount,
            'month' => $from->format('Y-m'),
            'url' => admin_url('data/' . static::EXPENSE),
        ];
    }

    /** @param mixed $value */
    protected static function date($value): ?Carbon
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
