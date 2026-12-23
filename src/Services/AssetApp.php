<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;

/**
 * The page of the assets (the asset pack made an application): the assets and their states, what
 * is lent out and what is late to come back, the warranties and the maintenance that come soon, and
 * the counts and amounts by category. Read from the tables of the asset pack, as the person who
 * looks may read them (the permissions of each table). Off until it is turned on in Feature
 * management. The counts and the sums are made by the database (BoardQuery).
 */
class AssetApp
{
    public const FEATURE = 'asset_app';

    public const ITEM = 'asset_item';
    public const LENDING = 'asset_lending';

    /** The states of an asset shown as figures (a disposed asset is not counted). */
    public const STATES = ['in_use', 'stock', 'lending', 'repair'];

    /** The dates of an asset that come due (columns of the pack since 8.0; a site that installed it before may not have them). */
    public const DUE_COLUMNS = ['warranty_end', 'next_maintenance'];

    /** The days looked ahead for the warranties and the maintenance. */
    public const SOON_DAYS = 60;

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
    public static function summary(?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $out = ['items' => null, 'lending' => null];

        $items = static::table(static::ITEM);
        if (isset($items)) {
            $dueColumns = array_values(array_filter(static::DUE_COLUMNS, fn ($name) => CustomColumn::getEloquent($name, $items) instanceof CustomColumn));
            $states = array_fill_keys(static::STATES, 0);
            $byCategory = [];
            $count = 0;
            $amount = 0.0;
            // counted and added up by the database, by state and category; the disposed ones are
            // left out here (a JSON value may be missing or null: not in the query)
            foreach (BoardQuery::groups($items->getValueModel()->query(), $items, ['status', 'category'], 'purchase_price') as $group) {
                $item = $group['row'];
                $state = strval($item->getValue('status'));
                if ($state === 'disposed') {
                    continue;
                }
                $count += $group['count'];
                $amount += $group['sum'];
                if (isset($states[$state])) {
                    $states[$state] += $group['count'];
                }
                $category = strval($item->getValue('category', true));
                $category = $category !== '' ? $category : '-';
                $byCategory[$category] = ['count' => ($byCategory[$category]['count'] ?? 0) + $group['count'], 'amount' => ($byCategory[$category]['amount'] ?? 0) + $group['sum']];
            }
            // the warranties and the maintenance: only the assets with a date within the days (or past)
            $due = [];
            if (count($dueColumns) > 0) {
                $until = $today->copy()->addDays(static::SOON_DAYS + 1);
                $query = $items->getValueModel()->query()->where(function ($query) use ($items, $dueColumns, $until) {
                    foreach ($dueColumns as $column) {
                        $query->orWhere(fn ($query) => BoardQuery::before($query, $items, $column, $until));
                    }
                });
                foreach ($query->get() as $item) {
                    /** @var CustomValue $item */
                    if (strval($item->getValue('status')) === 'disposed') {
                        continue;
                    }
                    $category = strval($item->getValue('category', true));
                    $category = $category !== '' ? $category : '-';
                    foreach ($dueColumns as $column) {
                        $date = static::date($item->getValue($column));
                        if (isset($date) && $date->lessThanOrEqualTo($today->copy()->addDays(static::SOON_DAYS))) {
                            $due[] = static::row($item, [
                                'date' => $date, 'kind' => $column, 'late' => $date->lessThan($today),
                                'name' => trim(strval($item->getValue('asset_no', true)) . ' ' . strval($item->getValue('asset_name', true))),
                                'category' => $category, 'location' => strval($item->getValue('location', true)),
                            ]);
                        }
                    }
                }
            }
            ksort($byCategory);
            usort($due, fn ($a, $b) => $a['date'] <=> $b['date']);
            $out['items'] = [
                'count' => $count, 'amount' => $amount, 'states' => $states, 'by_category' => $byCategory,
                'due_columns' => $dueColumns, 'due' => array_slice($due, 0, static::LIST_MAX), 'due_count' => count($due),
                'url' => admin_url('data/' . static::ITEM),
            ];
        }

        $lending = static::table(static::LENDING);
        if (isset($lending)) {
            $lent = 0;
            $late = [];
            // the ones not returned yet: no date of return (a JSON value may be missing or null, an
            // empty text), counted by the database; the late ones read
            $notReturned = $lending->getValueModel()->query()->where(function ($query) use ($lending) {
                $column = BoardQuery::column($lending, 'return_date');
                $query->whereRaw(BoardQuery::raw('(' . $column . ' IS NULL OR ' . $column . ' < ? OR ' . $column . ' > ?)'), ['1000-01-01', '9999-12-31']);
            });
            foreach (BoardQuery::groups(clone $notReturned, $lending, ['return_date']) as $group) {
                if (strval($group['row']->getValue('return_date')) === '') {
                    $lent += $group['count'];
                }
            }
            foreach (BoardQuery::before($notReturned, $lending, 'due_date', $today)->get() as $row) {
                /** @var CustomValue $row */
                if (strval($row->getValue('return_date')) !== '') {
                    continue;
                }
                $dueDate = static::date($row->getValue('due_date'));
                if (isset($dueDate) && $dueDate->lessThan($today)) {
                    $late[] = static::row($row, [
                        'date' => $dueDate, 'days' => intval($dueDate->diffInDays($today)),
                        'asset' => strval($row->getValue('asset', true)), 'borrower' => strval($row->getValue('borrower', true)),
                        'lend_date' => static::date($row->getValue('lend_date')),
                    ]);
                }
            }
            usort($late, fn ($a, $b) => $a['date'] <=> $b['date']);
            $out['lending'] = ['out' => $lent, 'late_count' => count($late), 'late' => array_slice($late, 0, static::LIST_MAX), 'url' => admin_url('data/' . static::LENDING)];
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
