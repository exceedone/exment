<?php

namespace Exceedone\Exment\Services\Guest;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;

/**
 * The data a user is in charge of (ISS02980, part 5): the records whose user columns (one user or
 * several) name the user. When a user becomes a guest, they may be given to another user: the
 * user is replaced in each of those columns (a column of several users keeps the others, and does
 * not name the new one twice). The records are saved without the notifications of a change.
 */
class GuestAssignments
{
    /** the records changed at most in one switch (more: done by hand, or in parts) */
    public const MAX = 5000;

    /**
     * @return \Illuminate\Support\Collection<int, CustomColumn>
     */
    protected static function userColumns()
    {
        return CustomColumn::query()->where('column_type', ColumnType::USER)->get()
            ->filter(fn (CustomColumn $column) => $column->custom_table_cache !== null);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<CustomValue>
     */
    protected static function queryOf(CustomColumn $column, int $userId)
    {
        $query = $column->custom_table_cache->getValueQuery();
        $key = $column->getQueryKey();
        if ($column->isMultipleEnabled()) {
            return $query->whereInArrayString($key, [$userId]);
        }
        return $query->where(function ($query) use ($key, $userId) {
            $query->where($key, $userId)->orWhere($key, strval($userId));
        });
    }

    /** how many records name the user in a user column */
    public static function count(int $userId): int
    {
        $count = 0;
        foreach (static::userColumns() as $column) {
            try {
                $count += static::queryOf($column, $userId)->count();
            } catch (\Throwable $e) {
                \Log::warning('[Guest] could not count the column ' . $column->column_name . ': ' . $e->getMessage());
            }
        }
        return $count;
    }

    /**
     * Give the records that name a user to another user.
     *
     * @return int the records changed
     * @throws \InvalidArgumentException more than MAX records
     */
    public static function transfer(int $userId, int $to): int
    {
        if (static::count($userId) > static::MAX) {
            throw new \InvalidArgumentException(strval(exmtrans('guest.switch.too_many_records', ['max' => static::MAX])));
        }
        $changed = 0;
        foreach (static::userColumns() as $column) {
            $name = $column->column_name;
            foreach (static::queryOf($column, $userId)->get() as $value) {
                /** @var CustomValue $value */
                $current = array_get((array) $value->value, $name);
                if ($column->isMultipleEnabled()) {
                    $ids = array_map('strval', array_filter((array)$current, fn ($id) => !is_null($id) && $id !== ''));
                    $ids = array_values(array_filter($ids, fn ($id) => $id !== strval($userId)));
                    if (!in_array(strval($to), $ids, true)) {
                        $ids[] = strval($to);
                    }
                    $new = $ids;
                } else {
                    $new = strval($to);
                }
                $value->setValue($name, $new);
                $value->saved_notify(false);
                $value->save();
                $changed++;
            }
        }
        return $changed;
    }
}
