<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * The page of the people (the HR pack made an application): the headcount by state, type and
 * department, the joining and leaving to come, and the contracts and qualifications that end soon.
 *
 * The rows are personal data: every part reads its table through its model, so the permissions of
 * the person who looks decide the rows counted and shown (the role of the table, and the rows
 * shared with them for a person who may see only some rows). A table they may not read is left
 * out. Off until it is turned on in Feature management.
 */
class HrApp
{
    public const FEATURE = 'hr_app';

    public const EMPLOYEE = 'hr_employee';
    public const PROCEDURE = 'hr_procedure';

    /** The states of a person counted in the headcount (the retired are not). */
    public const STATES = ['active', 'leave'];

    /** The kinds of procedure shown as the joining and leaving to come. */
    public const PLAN_TYPES = ['join', 'leave'];

    /** The dates of a person that come due (columns of the pack since 8.0; a site that installed it before may not have them). */
    public const DUE_COLUMNS = ['contract_end', 'qualification_expiry'];

    /** The days looked ahead for the plans, and for the contracts and qualifications. */
    public const PLAN_DAYS = 30;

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
        $out = ['people' => null, 'plans' => null];

        $employees = static::table(static::EMPLOYEE);
        if (isset($employees)) {
            $dueColumns = array_values(array_filter(static::DUE_COLUMNS, fn ($name) => CustomColumn::getEloquent($name, $employees) instanceof CustomColumn));
            $states = array_fill_keys(static::STATES, 0);
            $byType = [];
            $byDepartment = [];
            // the rows the viewer may read (the scope of the model), counted by the database by
            // state, type and department; the retired are left out here
            foreach (BoardQuery::groups($employees->getValueModel()->query(), $employees, ['status', 'employment_type', 'department']) as $group) {
                $person = $group['row'];
                $state = strval($person->getValue('status'));
                if (!isset($states[$state])) {
                    continue;
                }
                $states[$state] += $group['count'];
                $type = strval($person->getValue('employment_type', true));
                $type = $type !== '' ? $type : '-';
                $byType[$type] = ($byType[$type] ?? 0) + $group['count'];
                $department = strval($person->getValue('department', true));
                $department = $department !== '' ? $department : '-';
                $byDepartment[$department] = ($byDepartment[$department] ?? 0) + $group['count'];
            }
            // the contracts and the qualifications: only the people with a date within the days (or past)
            $due = [];
            if (count($dueColumns) > 0) {
                $until = $today->copy()->addDays(static::SOON_DAYS + 1);
                $query = $employees->getValueModel()->query()->where(function ($query) use ($employees, $dueColumns, $until) {
                    foreach ($dueColumns as $column) {
                        $query->orWhere(fn ($query) => BoardQuery::before($query, $employees, $column, $until));
                    }
                });
                foreach ($query->get() as $person) {
                    /** @var CustomValue $person */
                    if (!isset($states[strval($person->getValue('status'))])) {
                        continue;
                    }
                    $type = strval($person->getValue('employment_type', true));
                    $type = $type !== '' ? $type : '-';
                    $department = strval($person->getValue('department', true));
                    $department = $department !== '' ? $department : '-';
                    foreach ($dueColumns as $column) {
                        $date = static::date($person->getValue($column));
                        if (isset($date) && $date->lessThanOrEqualTo($today->copy()->addDays(static::SOON_DAYS))) {
                            $due[] = static::row($person, [
                                'date' => $date, 'kind' => $column, 'late' => $date->lessThan($today),
                                'name' => static::name($person), 'department' => $department,
                                'detail' => $column === 'qualification_expiry' ? strval($person->getValue('qualification', true)) : $type,
                            ]);
                        }
                    }
                }
            }
            ksort($byType);
            ksort($byDepartment);
            usort($due, fn ($a, $b) => $a['date'] <=> $b['date']);
            $out['people'] = [
                'count' => array_sum($states), 'states' => $states, 'by_type' => $byType, 'by_department' => $byDepartment,
                'due_columns' => $dueColumns, 'due' => array_slice($due, 0, static::LIST_MAX), 'due_count' => count($due),
                'url' => admin_url('data/' . static::EMPLOYEE),
            ];
        }

        $procedures = static::table(static::PROCEDURE);
        if (isset($procedures)) {
            $plans = [];
            // only the plans whose date comes within the days (or is past)
            $query = BoardQuery::before($procedures->getValueModel()->query()->whereIn(ValueKey::of($procedures, 'procedure_type'), static::PLAN_TYPES), $procedures, 'scheduled_date', $today->copy()->addDays(static::PLAN_DAYS + 1));
            foreach ($query->get() as $procedure) {
                /** @var CustomValue $procedure */
                if (strval($procedure->getValue('status')) === 'done') {
                    continue;
                }
                $date = static::date($procedure->getValue('scheduled_date'));
                if (!isset($date) || $date->greaterThan($today->copy()->addDays(static::PLAN_DAYS))) {
                    continue;
                }
                $person = strval($procedure->getValue('person_name', true));
                $plans[] = static::row($procedure, [
                    'date' => $date, 'late' => $date->lessThan($today),
                    'type' => strval($procedure->getValue('procedure_type')),
                    'type_text' => strval($procedure->getValue('procedure_type', true)),
                    'name' => $person !== '' ? $person : strval($procedure->getValue('employee', true)),
                    'status_text' => strval($procedure->getValue('status', true)),
                    'owner' => strval($procedure->getValue('owner', true)),
                ]);
            }
            usort($plans, fn ($a, $b) => $a['date'] <=> $b['date']);
            $out['plans'] = [
                'join' => count(array_filter($plans, fn ($p) => $p['type'] === 'join')),
                'leave' => count(array_filter($plans, fn ($p) => $p['type'] === 'leave')),
                'list' => array_slice($plans, 0, static::LIST_MAX),
                'url' => admin_url('data/' . static::PROCEDURE),
            ];
        }
        return $out;
    }

    /** The name of a person: the user of the row, or the employee number. */
    protected static function name(CustomValue $person): string
    {
        $name = strval($person->getValue('user', true));
        return $name !== '' ? $name : strval($person->getValue('employee_no', true));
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
