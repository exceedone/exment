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
 * The page of the contracts (the contract pack of 8.0, made an application): the contracts in
 * force, the ones that end soon, the ones whose notice of cancellation is due soon, and their
 * amounts. Read from the table of the pack ("legal_contract"), as the person who looks may read it
 * (the permissions of the table). Off until it is turned on in Feature management.
 */
class LegacyContractApp
{
    public const FEATURE = 'contract_app';

    /** The table of the contract pack. */
    public const TABLE = 'legal_contract';

    /** The states of a contract in force. */
    public const IN_FORCE = ['active', 'renewing'];

    /** The days looked ahead for the contracts that end, and for the notices. */
    public const SOON_DAYS = 90;

    public const NOTICE_DAYS = 30;

    /** The rows shown in each list. */
    public const LIST_MAX = 50;

    public static function enabled(): bool
    {
        return Features::allowed(static::FEATURE);
    }

    /** The table of the pack, or null when the pack is not installed. */
    public static function table(): ?CustomTable
    {
        $table = CustomTable::getEloquent(static::TABLE);
        return $table instanceof CustomTable ? $table : null;
    }

    /**
     * The figures and the lists of the page.
     *
     * @return array{in_force: int, end_30: int, end_90: int, notice_soon: int, amount: float, by_type: array<string, array{count: int, amount: float}>, ending: array<int, array<string, mixed>>, notices: array<int, array<string, mixed>>}
     */
    public static function summary(CustomTable $table, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $rows = [];
        // the permissions of the table are those of the person who looks (the query of the model)
        foreach ($table->getValueModel()->query()->whereIn(ValueKey::of($table, 'status'), static::IN_FORCE)->get() as $value) {
            /** @var CustomValue $value */
            $end = static::date($value->getValue('end_date'));
            $notice = intval($value->getValue('notice_period'));
            $rows[] = [
                'id' => intval($value->id),
                'contract_no' => strval($value->getValue('contract_no')),
                'title' => strval($value->getValue('title')),
                'partner' => strval($value->getValue('partner')),
                'type' => strval($value->getValue('contract_type')),
                'type_text' => strval($value->getValue('contract_type', true)),
                'status_text' => strval($value->getValue('status', true)),
                'end_date' => $end,
                'auto_renewal' => boolval($value->getValue('auto_renewal')),
                'notice_period' => $notice,
                // the last day to tell the other party (the end date less the days of notice)
                'notice_by' => isset($end) && $notice > 0 ? $end->copy()->subDays($notice) : null,
                'amount' => floatval($value->getValue('amount')),
                'url' => $value->getUrl(),
            ];
        }

        $within = fn (?Carbon $date, int $days) => isset($date) && $date->greaterThanOrEqualTo($today) && $date->lessThanOrEqualTo($today->copy()->addDays($days));
        $byType = [];
        foreach ($rows as $row) {
            $key = $row['type_text'] !== '' ? $row['type_text'] : '-';
            $byType[$key] = ['count' => ($byType[$key]['count'] ?? 0) + 1, 'amount' => ($byType[$key]['amount'] ?? 0) + $row['amount']];
        }
        ksort($byType);

        $ending = array_values(array_filter($rows, fn ($row) => $within($row['end_date'], static::SOON_DAYS)));
        usort($ending, fn ($a, $b) => $a['end_date'] <=> $b['end_date']);
        // the notices due within the days, and those already past for a contract that has not ended
        // (the one to act on first: it may still be told, late, or it renews)
        $notices = array_values(array_filter($rows, fn ($row) => isset($row['notice_by'], $row['end_date'])
            && $row['notice_by']->lessThanOrEqualTo($today->copy()->addDays(static::NOTICE_DAYS))
            && $row['end_date']->greaterThanOrEqualTo($today)));
        foreach ($notices as &$notice) {
            $notice['notice_late'] = $notice['notice_by']->lessThan($today);
        }
        unset($notice);
        usort($notices, fn ($a, $b) => $a['notice_by'] <=> $b['notice_by']);

        return [
            'in_force' => count($rows),
            'end_30' => count(array_filter($rows, fn ($row) => $within($row['end_date'], 30))),
            'end_90' => count($ending),
            'notice_soon' => count($notices),
            'amount' => array_sum(array_column($rows, 'amount')),
            'by_type' => $byType,
            'ending' => array_slice($ending, 0, static::LIST_MAX),
            'notices' => array_slice($notices, 0, static::LIST_MAX),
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
