<?php

namespace Exceedone\Exment\Services\Sales;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\DB;

/**
 * The invoices made every month (ISS02990, S6), as Misoca's schedules: a schedule of the sales
 * pack (sales_invoice_schedule, its lines in sales_invoice_schedule_detail) makes a draft invoice
 * on its day, from its start date to its end date:
 * - the invoice date: the day of the schedule (1..28, or the end of the month), every N months
 * - made the days before it says (0: on the day); the due date N months after, on its day (empty:
 *   from the customer, as an invoice saved on the screen)
 * - the number, the amounts and the totals: as an invoice saved on the screen (DocumentAutoValues)
 * - the invoice is a draft: it is sent only when someone presses Send. Who made the schedule is
 *   told (the bell)
 * - a schedule stopped (active off), or after its end date, makes nothing; the next date moves on
 *   once an invoice is made, in the same transaction; each period is written once in
 *   sales_invoice_schedule_runs (unique): a run that comes late (the server was stopped that night)
 *   makes the periods missed once each, and never a second invoice for a period
 * Nothing while the feature invoice_schedule (off by default) or the sales pack is not used.
 */
class InvoiceSchedules
{
    public const FEATURE = 'invoice_schedule';

    public const TABLE = 'sales_invoice_schedule';
    public const LINES = 'sales_invoice_schedule_detail';

    /** one row a schedule and a period, unique: never a second invoice for a period */
    public const RUNS = 'sales_invoice_schedule_runs';

    /** the invoices one schedule may make in one run (dates missed while the job did not run) */
    public const MAX_CATCH_UP = 12;

    public static function usable(): bool
    {
        return Features::enabled(static::FEATURE) && Features::enabled(Features::SALES) && CustomTable::getEloquent(static::TABLE) !== null
            && CustomTable::getEloquent('sales_invoice') !== null;
    }

    /**
     * Make the invoices whose day has come.
     *
     * @return array{made: int, failed: int}
     */
    public static function run(?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::now())->copy()->startOfDay();
        if (!static::usable()) {
            return ['made' => 0, 'failed' => 0];
        }
        $made = 0;
        $failed = 0;
        $table = CustomTable::getEloquent(static::TABLE);
        foreach ($table->getValueQuery()->withoutGlobalScopes()->get() as $schedule) {
            /** @var CustomValue $schedule */
            for ($i = 0; $i < static::MAX_CATCH_UP; $i++) {
                try {
                    $invoice = static::makeOne($schedule, $today);
                } catch (\Throwable $e) {
                    \Log::warning('[Sales] the invoice schedule ' . $schedule->id . ' did not make its invoice: ' . $e->getMessage());
                    $failed++;
                    break;
                }
                if ($invoice === false) {
                    // the period was made by another run: its date moved on, look at the next one
                    continue;
                }
                if (!isset($invoice)) {
                    break;
                }
                $made++;
                static::tell($schedule, $invoice);
            }
        }
        return ['made' => $made, 'failed' => $failed];
    }

    /**
     * The next invoice date of a schedule: the one kept, or the first day on or after its start.
     */
    public static function nextDate(CustomValue $schedule): ?Carbon
    {
        $next = static::date($schedule->getValue('next_date'));
        if (isset($next)) {
            return $next;
        }
        $start = static::date($schedule->getValue('start_date'));
        if (!isset($start)) {
            return null;
        }
        $first = static::onDay($start->copy()->startOfMonth(), strval($schedule->getValue('invoice_day') ?? 'end'));
        return $first->lt($start) ? static::onDay($start->copy()->startOfMonth()->addMonthNoOverflow(), strval($schedule->getValue('invoice_day') ?? 'end')) : $first;
    }

    /** a day of the month of $month: 1..28, or the end */
    public static function onDay(Carbon $month, string $day): Carbon
    {
        $month = $month->copy()->startOfMonth();
        if ($day === 'end' || !is_numeric($day)) {
            return $month->endOfMonth()->startOfDay();
        }
        return $month->day(max(1, min(28, intval($day))));
    }

    /**
     * Make the invoice of the next date of a schedule when its day has come (null: not yet, ended,
     * stopped).
     */
    /**
     * @return CustomValue|false|null the invoice made; false: the period was made already (by a run
     *                                that came before or at the same time), its date moved on; null: nothing to make now
     */
    public static function makeOne(CustomValue $schedule, Carbon $today)
    {
        return DB::transaction(function () use ($schedule, $today) {
            // read again, locked: two runs at once make one invoice
            $table = CustomTable::getEloquent(static::TABLE);
            /** @var CustomValue|null $fresh */
            $fresh = $table->getValueQuery()->withoutGlobalScopes()->whereKey($schedule->id)->lockForUpdate()->first();
            if (!isset($fresh) || !boolval($fresh->getValue('active'))) {
                return null;
            }
            $next = static::nextDate($fresh);
            if (!isset($next)) {
                return null;
            }
            $end = static::date($fresh->getValue('end_date'));
            if (isset($end) && $next->gt($end)) {
                return null;
            }
            $before = max(0, intval($fresh->getValue('create_days_before')));
            if ($today->lt($next->copy()->subDays($before))) {
                return null;
            }

            $interval = max(1, min(12, intval($fresh->getValue('interval_months') ?: 1)));
            $following = static::onDay($next->copy()->startOfMonth()->addMonthsNoOverflow($interval), strval($fresh->getValue('invoice_day') ?? 'end'))->toDateString();
            // the period taken first (unique in the database): a run late or at the same time makes
            // no second invoice for it, and only moves the date on
            $taken = DB::table(static::RUNS)->insertOrIgnore([
                'schedule_id' => $fresh->id,
                'period' => $next->toDateString(),
                'created_at' => Carbon::now(),
            ]);
            if ($taken === 0) {
                $fresh->setValue('next_date', $following);
                $fresh->saved_notify(false);
                $fresh->save();
                $schedule->setRawAttributes($fresh->getAttributes());
                return false;
            }

            $invoice = CustomTable::getEloquent('sales_invoice')->getValueModel();
            $values = [
                // the raw id of the customer (getValue gives the record)
                'customer' => array_get((array)$fresh->value, 'customer'),
                'subject' => strval($fresh->getValue('subject') ?: $fresh->getValue('schedule_name')),
                'invoice_date' => $next->toDateString(),
                'status' => 'draft',
                'note' => $fresh->getValue('note'),
            ];
            if (!is_nullorempty($fresh->getValue('price_mode'))) {
                $values['price_mode'] = $fresh->getValue('price_mode');
            }
            $dueMonths = $fresh->getValue('due_months');
            if (is_numeric($dueMonths)) {
                $values['due_date'] = static::onDay($next->copy()->startOfMonth()->addMonthsNoOverflow(intval($dueMonths)), strval($fresh->getValue('due_day') ?? 'end'))->toDateString();
            }
            $invoice->setValue($values);
            $invoice->saved_notify(false);
            $invoice->save();

            $lines = CustomTable::getEloquent(static::LINES);
            foreach ($lines->getValueQuery()->withoutGlobalScopes()->where('parent_id', $fresh->id)->where('parent_type', static::TABLE)->get() as $line) {
                /** @var CustomValue $line */
                $copy = CustomTable::getEloquent('sales_invoice_detail')->getValueModel();
                $copy->parent_id = $invoice->id;
                $copy->parent_type = 'sales_invoice';
                $copy->setValue((array)$line->value);
                $copy->saved_notify(false);
                $copy->save();
            }
            // the totals from the lines, and the number (as a document saved on the screen)
            $invoice = CustomTable::getEloquent('sales_invoice')->getValueModel($invoice->id);
            $invoice->saved_notify(false);
            $invoice->save();

            DB::table(static::RUNS)->where('schedule_id', $fresh->id)->where('period', $next->toDateString())->update(['invoice_id' => $invoice->id]);
            $fresh->setValue([
                'next_date' => $following,
                'last_invoice' => $invoice->id,
                'last_created_at' => Carbon::now()->toDateTimeString(),
            ]);
            $fresh->saved_notify(false);
            $fresh->save();
            $schedule->setRawAttributes($fresh->getAttributes());
            return $invoice;
        });
    }

    /** who made the schedule is told that the invoice was made (the bell) */
    protected static function tell(CustomValue $schedule, CustomValue $invoice): void
    {
        $userId = $schedule->created_user_id;
        if (!is_numeric($userId)) {
            return;
        }
        try {
            $navbar = new NotifyNavbar();
            $navbar->fill([
                'notify_id' => 0,
                'parent_id' => $invoice->id,
                'parent_type' => 'sales_invoice',
                'target_user_id' => intval($userId),
                'notify_subject' => mb_substr(strval(exmtrans('sales_schedule.made_subject', ['name' => strval($schedule->getValue('schedule_name'))])), 0, 200),
                'notify_body' => mb_substr(strval(exmtrans('sales_schedule.made_body', [
                    'name' => strval($schedule->getValue('schedule_name')),
                    'date' => strval($invoice->getValue('invoice_date')),
                    'url' => $invoice->getUrl(),
                ])), 0, 2000),
                'trigger_user_id' => null,
            ]);
            $navbar->save();
        } catch (\Throwable $e) {
            \Log::warning('[Sales] the notice of an invoice made was not written: ' . get_class($e));
        }
    }

    /**
     * @param mixed $value
     */
    protected static function date($value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->startOfDay();
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
