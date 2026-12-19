<?php

namespace Exceedone\Exment\Tests\Feature\Support\LegacyBoards;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * The page as it was before ISS03086 (all the rows read and added up in PHP), kept for the tests:
 * the page made by the database must give the same figures and lists.
 *
 * The page of general affairs (the general affairs pack made an application): the bookings of
 * today and of the next days, the rooms and equipment in use now, the filings and renewals not
 * done whose due date comes soon or has passed, and the inspections coming soon or past. Read from the tables of the pack, as the
 * person who looks may read them (the staff see the bookings, not the filings). Off until it is
 * turned on in Feature management.
 */
class LegacyGeneralApp
{
    public const FEATURE = 'general_app';

    public const RESOURCE = 'general_resource';
    public const BOOKING = 'general_booking';
    public const FILING = 'general_filing';
    public const INSPECTION = 'general_inspection';

    /** The days of bookings shown after today, and the days looked ahead for the filings. */
    public const BOOKING_DAYS = 7;

    public const FILING_DAYS = 60;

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
     * The figures and the lists of the page (a part is null when its table is not there or not readable).
     *
     * @return array<string, mixed>
     */
    public static function summary(?Carbon $now = null): array
    {
        $now = ($now ?? Carbon::now())->copy();
        $today = $now->copy()->startOfDay();
        $out = ['bookings' => null, 'filings' => null, 'inspections' => null];

        $bookings = static::table(static::BOOKING);
        if (isset($bookings)) {
            $until = $today->copy()->addDays(static::BOOKING_DAYS + 1);
            $rows = [];
            // the bookings that end after the start of today and start before the end of the days shown
            foreach ($bookings->getValueModel()->query()->where(ValueKey::of($bookings, 'start_at'), '<', $until->format('Y-m-d H:i:s'))->where(ValueKey::of($bookings, 'end_at'), '>', $today->format('Y-m-d H:i:s'))->get() as $booking) {
                /** @var CustomValue $booking */
                $start = static::time($booking->getValue('start_at'));
                $end = static::time($booking->getValue('end_at'));
                if (!isset($start, $end)) {
                    continue;
                }
                $rows[] = [
                    'id' => intval($booking->id), 'url' => $booking->getUrl(),
                    'start' => $start, 'end' => $end,
                    'resource' => strval($booking->getValue('resource', true)),
                    'title' => strval($booking->getValue('title')),
                    'booked_by' => strval($booking->getValue('booked_by', true)),
                    'now' => $start->lessThanOrEqualTo($now) && $end->greaterThan($now),
                    'today' => $start->lessThan($today->copy()->addDay()),
                ];
            }
            usort($rows, fn ($a, $b) => [$a['start'], $a['id']] <=> [$b['start'], $b['id']]);
            $resources = static::table(static::RESOURCE);
            $bookable = null;
            if (isset($resources)) {
                $bookable = 0;
                foreach ($resources->getValueModel()->query()->get() as $resource) {
                    /** @var CustomValue $resource */
                    if (boolval($resource->getValue('active'))) {
                        $bookable++;
                    }
                }
            }
            $out['bookings'] = [
                'today' => count(array_filter($rows, fn ($r) => $r['today'])),
                'now' => count(array_filter($rows, fn ($r) => $r['now'])),
                'bookable' => $bookable,
                'list' => array_slice($rows, 0, static::LIST_MAX),
                'url' => admin_url('data/' . static::BOOKING),
            ];
        }

        $filings = static::table(static::FILING);
        if (isset($filings)) {
            $rows = [];
            foreach ($filings->getValueModel()->query()->get() as $filing) {
                /** @var CustomValue $filing */
                if (strval($filing->getValue('status')) === 'done') {
                    continue;
                }
                $due = static::time($filing->getValue('due_date'));
                if (!isset($due) || $due->startOfDay()->greaterThan($today->copy()->addDays(static::FILING_DAYS))) {
                    continue;
                }
                $rows[] = [
                    'id' => intval($filing->id), 'url' => $filing->getUrl(), 'date' => $due,
                    'late' => $due->lessThan($today), 'days' => intval($today->diffInDays($due, false)),
                    'name' => strval($filing->getValue('filing_name')),
                    'type' => strval($filing->getValue('filing_type', true)),
                    'authority' => strval($filing->getValue('authority')),
                    'status' => strval($filing->getValue('status', true)),
                    'owner' => strval($filing->getValue('owner', true)),
                ];
            }
            usort($rows, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
            $out['filings'] = [
                'late' => count(array_filter($rows, fn ($r) => $r['late'])),
                'soon' => count(array_filter($rows, fn ($r) => !$r['late'] && $r['days'] <= 30)),
                'list' => array_slice($rows, 0, static::LIST_MAX),
                'url' => admin_url('data/' . static::FILING),
            ];
        }
        // the inspections: the next date within the days of the filings, or past (as the viewer may
        // read them: the staff see the ones they own, shared by the column of the owner)
        $inspections = static::table(static::INSPECTION);
        if (isset($inspections)) {
            $rows = [];
            foreach ($inspections->getValueModel()->query()->get() as $inspection) {
                /** @var CustomValue $inspection */
                $next = static::time($inspection->getValue('next_date'));
                if (!isset($next) || $next->startOfDay()->greaterThan($today->copy()->addDays(static::FILING_DAYS))) {
                    continue;
                }
                $rows[] = [
                    'id' => intval($inspection->id), 'url' => $inspection->getUrl(), 'date' => $next,
                    'late' => $next->lessThan($today),
                    'title' => strval($inspection->getValue('title')),
                    'target' => strval($inspection->getValue('target')),
                    'cycle' => strval($inspection->getValue('cycle', true)),
                    'owner' => strval($inspection->getValue('owner', true)),
                    'vendor' => strval($inspection->getValue('vendor')),
                ];
            }
            usort($rows, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
            $out['inspections'] = [
                'late' => count(array_filter($rows, fn ($r) => $r['late'])),
                'list' => array_slice($rows, 0, static::LIST_MAX),
                'url' => admin_url('data/' . static::INSPECTION),
            ];
        }
        return $out;
    }

    /** @param mixed $value */
    protected static function time($value): ?Carbon
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
