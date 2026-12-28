<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * The page of the sales outlook (the sales pack made an application): the deals going on and their
 * stages, the orders of the month and of the last months, the invoices not paid and those past
 * their due date, and the deals whose next action comes soon. Read from the tables of the sales
 * pack, as the person who looks may read them (the permissions of each table). Off until it is
 * turned on in Feature management. The counts and the sums are made by the database (BoardQuery).
 */
class SalesApp
{
    public const FEATURE = 'sales_app';

    public const DEAL = 'sales_deal';
    public const ORDER = 'sales_order';
    public const INVOICE = 'sales_invoice';

    /** The stages of a deal going on, in their order. */
    public const OPEN_STAGES = ['lead', 'proposal', 'quote'];

    /** The states of an invoice that is not paid yet. */
    public const UNPAID = ['issued', 'sent', 'partially_paid', 'overdue'];

    /** The days looked ahead for the next actions of the deals. */
    public const NEXT_DAYS = 7;

    /** The months of the orders shown. */
    public const MONTHS = 6;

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
     * The figures and the lists of the page (a part is empty when its table is not there or not readable).
     *
     * @return array<string, mixed>
     */
    public static function summary(?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $out = [
            'deals' => null, 'orders' => null, 'invoices' => null,
        ];

        $deals = static::table(static::DEAL);
        if (isset($deals)) {
            $stages = array_fill_keys(static::OPEN_STAGES, ['count' => 0, 'amount' => 0.0, 'label' => '']);
            // the deals going on, counted and added up by the database, by stage
            $open = $deals->getValueModel()->query()->whereIn(ValueKey::of($deals, 'stage'), static::OPEN_STAGES);
            foreach (BoardQuery::groups($open, $deals, ['stage'], 'expected_amount') as $group) {
                $stage = strval($group['row']->getValue('stage'));
                if (isset($stages[$stage])) {
                    $stages[$stage]['count'] += $group['count'];
                    $stages[$stage]['amount'] += $group['sum'];
                    $stages[$stage]['label'] = strval($group['row']->getValue('stage', true));
                }
            }
            // the next actions: only the deals whose date comes within the days (or is past)
            $next = [];
            $soon = BoardQuery::before($deals->getValueModel()->query()->whereIn(ValueKey::of($deals, 'stage'), static::OPEN_STAGES), $deals, 'next_action_date', $today->copy()->addDays(static::NEXT_DAYS + 1));
            foreach ($soon->get() as $deal) {
                /** @var CustomValue $deal */
                if (!isset($stages[strval($deal->getValue('stage'))])) {
                    continue;
                }
                $action = static::date($deal->getValue('next_action_date'));
                if (isset($action) && $action->lessThanOrEqualTo($today->copy()->addDays(static::NEXT_DAYS))) {
                    $next[] = static::row($deal, ['date' => $action, 'name' => strval($deal->getValue('deal_name', true)), 'stage' => strval($deal->getValue('stage', true)), 'owner' => strval($deal->getValue('owner', true)), 'amount' => floatval($deal->getValue('expected_amount')), 'late' => $action->lessThan($today)]);
                }
            }
            // won this month: only the deals won since the start of the month
            $wonMonth = ['count' => 0, 'amount' => 0.0];
            $won = BoardQuery::after($deals->getValueModel()->query()->where(ValueKey::of($deals, 'stage'), 'won'), $deals, 'won_date', $today->copy()->startOfMonth());
            foreach ($won->get() as $deal) {
                /** @var CustomValue $deal */
                $date = static::date($deal->getValue('won_date'));
                if (strval($deal->getValue('stage')) === 'won' && isset($date) && $date->isSameMonth($today)) {
                    $wonMonth['count']++;
                    $wonMonth['amount'] += floatval($deal->getValue('expected_amount'));
                }
            }
            usort($next, fn ($a, $b) => $a['date'] <=> $b['date']);
            $out['deals'] = [
                'open_count' => array_sum(array_column($stages, 'count')),
                'open_amount' => array_sum(array_column($stages, 'amount')),
                'stages' => $stages,
                'won_month' => $wonMonth,
                'next' => array_slice($next, 0, static::LIST_MAX),
                'url' => admin_url('data/' . static::DEAL),
            ];
        }

        $orders = static::table(static::ORDER);
        if (isset($orders)) {
            $from = $today->copy()->startOfMonth()->subMonths(static::MONTHS - 1);
            $months = [];
            for ($m = 0; $m < static::MONTHS; $m++) {
                $months[$from->copy()->addMonths($m)->format('Y-m')] = 0.0;
            }
            // added up by the database, by day and status (not the canceled ones)
            $query = $orders->getValueModel()->query()->where(ValueKey::of($orders, 'order_date'), '>=', $from->format('Y-m-d'));
            foreach (BoardQuery::groups($query, $orders, ['order_date', 'status'], 'total') as $group) {
                if (strval($group['row']->getValue('status')) === 'canceled') {
                    continue;
                }
                $date = static::date($group['row']->getValue('order_date'));
                if (isset($date) && array_key_exists($date->format('Y-m'), $months)) {
                    $months[$date->format('Y-m')] += $group['sum'];
                }
            }
            $out['orders'] = ['months' => $months, 'month' => $months[$today->format('Y-m')] ?? 0.0, 'url' => admin_url('data/' . static::ORDER)];
        }

        $invoices = static::table(static::INVOICE);
        if (isset($invoices)) {
            $unpaid = 0.0;
            foreach (BoardQuery::groups($invoices->getValueModel()->query()->whereIn(ValueKey::of($invoices, 'status'), static::UNPAID), $invoices, [], 'total') as $group) {
                $unpaid += $group['sum'];
            }
            // past their due date: only the ones due before today
            $overdue = [];
            foreach (BoardQuery::before($invoices->getValueModel()->query()->whereIn(ValueKey::of($invoices, 'status'), static::UNPAID), $invoices, 'due_date', $today)->get() as $invoice) {
                /** @var CustomValue $invoice */
                $total = floatval($invoice->getValue('total'));
                $due = static::date($invoice->getValue('due_date'));
                if (isset($due) && $due->lessThan($today)) {
                    $overdue[] = static::row($invoice, ['date' => $due, 'name' => trim(strval($invoice->getValue('invoice_no', true)) . ' ' . strval($invoice->getValue('subject', true))), 'customer' => strval($invoice->getValue('customer', true)), 'amount' => $total, 'days' => intval($due->diffInDays($today))]);
                }
            }
            usort($overdue, fn ($a, $b) => $a['date'] <=> $b['date']);
            $out['invoices'] = [
                'unpaid' => $unpaid,
                'overdue_count' => count($overdue),
                'overdue_amount' => array_sum(array_column($overdue, 'amount')),
                'overdue' => array_slice($overdue, 0, static::LIST_MAX),
                'url' => admin_url('data/' . static::INVOICE),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    protected static function row(CustomValue $value, array $values): array
    {
        return $values + ['id' => intval($value->id), 'url' => $value->getUrl()];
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
