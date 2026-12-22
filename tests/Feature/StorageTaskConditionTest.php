<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Model\Condition;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Model\WorkflowAction;
use Exceedone\Exment\Model\WorkflowConditionHeader;
use Exceedone\Exment\Services\Workflow\WorkflowTaskService;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The conditions of a workflow action in the list of tasks: a record with 0 or NO has a value, on every kind of table, and
 * the list gives the records the record page gives.
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class StorageTaskConditionTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    /** [code, num, amount, day, moment, at, flag, name] */
    private const ROWS = [
        ['10', '10', '12.5', '2026-02-28', '2026-02-28 00:00:00', '00:00:00', '1', 'ten'],
        ['0', '0', '0', '2026-03-01', '2026-03-01 09:30:00', '09:30:00', '0', 'zero'],
        ['1', '1', '50', '2026-12-31', '2026-12-31 23:59:59', '23:59:59', '1', 'one'],
        ['1000', '-3', '-2.25', '2026-01-15', '2026-01-15 12:00:00', '12:00:00', '0', 'thousand'],
        [null, null, null, null, null, null, '0', 'empty'],
    ];
    private const NAMES = ['code', 'num', 'amount', 'day', 'moment', 'at', 'flag', 'name'];

    /** @var array<int, int> id => row index */
    private array $rowOf = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    private function filled(string $kind): CustomTable
    {
        $index = ['index_enabled' => '1'];
        $table = $this->makeTable($kind, 'hyb_tcm_', [
            ['code', ColumnType::INTEGER, $index],
            ['num', ColumnType::INTEGER, $index],
            ['amount', ColumnType::DECIMAL, $index + ['decimal_digit' => '2']],
            ['day', ColumnType::DATE, $index],
            ['moment', ColumnType::DATETIME, $index],
            ['at', ColumnType::TIME, $index],
            ['flag', ColumnType::YESNO, $index],
            ['name', ColumnType::TEXT, $index],
        ]);
        $this->rowOf = [];
        foreach (self::ROWS as $k => $row) {
            $model = $table->getValueModel();
            foreach (self::NAMES as $i => $name) {
                if ($row[$i] !== null) {
                    $model->setValue($name, $row[$i]);
                }
            }
            $model->save();
            $this->rowOf[intval($model->id)] = $k;
        }
        return $this->fresh($table->table_name);
    }

    /**
     * @param mixed $query
     * @return array<int, int> row indexes
     */
    private function rows($query): array
    {
        return $this->indexes($query->pluck('id')->all());
    }

    /**
     * @param array<mixed> $ids
     * @return array<int, int>
     */
    private function indexes(array $ids): array
    {
        $rows = array_map(function ($id) {
            return $this->rowOf[intval($id)];
        }, array_values($ids));
        sort($rows);
        return $rows;
    }

    /** the conditions of a workflow action, in SQL, keep the records the record page keeps: 0 and NO are values */
    #[DataProvider('kinds')]
    public function testTheTaskListKeepsTheRecordsWithZeroAndNo(string $kind): void
    {
        $table = $this->filled($kind);
        $name = getDBTableName($table);
        $planHeaders = new \ReflectionMethod(WorkflowTaskService::class, 'conditionHeaders');
        $whereHeaders = new \ReflectionMethod(WorkflowTaskService::class, 'whereExecutionCondition');
        $service = new WorkflowTaskService();
        $records = $table->getValueModel()->query()->orderBy('id')->get();

        $cases = [
            ['flag', FilterOption::EQ, '0', [1, 3, 4]],
            ['flag', FilterOption::EQ, '1', [0, 2]],
            ['flag', FilterOption::NE, '1', [1, 3, 4]],
            ['num', FilterOption::NUMBER_LTE, '0', [1, 3]],
            ['num', FilterOption::EQ, '0', [1]],
            ['num', FilterOption::NULL, null, [4]],
            ['num', FilterOption::NOT_NULL, null, [0, 1, 2, 3]],
            ['amount', FilterOption::NUMBER_LT, '20', [0, 1, 3]],
            ['amount', FilterOption::EQ, '12.5', [0]],
            ['amount', FilterOption::LIKE, '0', [1, 2]],
            ['amount', FilterOption::LIKE, '2.5', [0]],
            ['amount', FilterOption::NOT_LIKE, '0', [0, 3, 4]],
            ['day', FilterOption::DAY_ON_OR_AFTER, '2026-02-28', [0, 1, 2]],
            ['day', FilterOption::DAY_NULL, null, [4]],
            ['moment', FilterOption::DAY_ON_OR_BEFORE, '2026-02-28', [0, 3]],
            ['name', FilterOption::EQ, 'zero', [1]],
        ];
        $wrong = [];
        foreach ($cases as [$column, $operator, $value, $expected]) {
            $header = new WorkflowConditionHeader();
            $header->setOption('condition_join', 'and');
            $header->setOption('condition_reverse', '0');
            $header->setRelation('workflow_conditions', collect([new Condition([
                'condition_type' => ConditionType::COLUMN,
                'condition_key' => $operator,
                'target_column_id' => $this->column($table, $column)->id,
                'condition_value' => $value,
            ])]));
            $action = new class () extends WorkflowAction {
                /** @var WorkflowConditionHeader */
                public $testHeader;

                /** @return \Illuminate\Support\Collection<int, WorkflowConditionHeader> */
                public function getWorkflowConditionHeadersCacheAttribute()
                {
                    return new \Illuminate\Support\Collection([$this->testHeader]);
                }
            };
            $action->testHeader = $header;
            $page = $this->indexes($records->filter(fn ($record) => $header->isMatchCondition($record))->pluck('id')->all());
            $headers = $planHeaders->invoke(null, $action, $table, $name);
            try {
                $list = $this->rows(DB::table($name)->where(function ($query) use ($whereHeaders, $service, $headers, $table) {
                    $whereHeaders->invoke($service, $query, $headers, $table);
                }));
            } catch (\Illuminate\Database\QueryException $ex) {
                $list = mb_substr($ex->getMessage(), 0, 120);
            }
            if ($page !== $expected || $list !== $expected) {
                $wrong[] = "$column " . FilterOption::getFilterOptionText($operator) . " $value: page " . json_encode($page) . ', list ' . json_encode($list) . ', expected ' . json_encode($expected);
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /**
     * With a workflow on the table: the list, its count, the count of the unread tasks (the number at the top of the
     * page), "mark all as read" and the button on the record agree, for a record with 0 or NO in the condition column.
     */
    #[DataProvider('kinds')]
    public function testTheListTheCountAndTheRecordAgree(string $kind): void
    {
        $table = $this->makeTable($kind, 'hyb_tcw_', [
            ['urgent', ColumnType::YESNO, ['index_enabled' => '1']],
            ['num', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['amount', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => '2']],
            ['price', ColumnType::CURRENCY, ['index_enabled' => '1', 'currency_symbol' => 'USD']],
            ['day', ColumnType::DATE, ['index_enabled' => '1']],
        ]);
        $names = [];
        foreach (['R0' => ['0', '0', '2026-01-01'], 'RB' => ['0', '20000', '2026-02-01'], 'R5' => ['1', '5', null]] as $name => [$urgent, $number, $day]) {
            $model = $table->getValueModel();
            $model->setValue(array_filter(['urgent' => $urgent, 'num' => $number, 'amount' => $number, 'price' => $number, 'day' => $day], fn ($value) => !is_null($value)))->save();
            $names[intval($model->id)] = $name;
        }

        // the common workflow of the test data on this table; its start action is run by the user of the test
        $workflow = Workflow::getWorkflowByTable(CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL));
        $this->assertNotNull($workflow);
        DB::table('workflow_tables')->insert(['workflow_id' => $workflow->id, 'custom_table_id' => $table->id, 'active_flg' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $action = WorkflowAction::query()->where('workflow_id', $workflow->id)->where('status_from', Define::WORKFLOW_START_KEYNAME)->orderBy('id')->firstOrFail();
        WorkflowAction::query()->where('workflow_id', $workflow->id)->where('status_from', Define::WORKFLOW_START_KEYNAME)->where('id', '<>', $action->id)->delete();
        DB::table('workflow_actions')->where('id', $action->id)->update(['ignore_work' => 0, 'options' => json_encode(array_merge((array)$action->options, ['work_target_type' => 'fix', 'flow_next_type' => 'some', 'flow_next_count' => '1']))]);
        DB::table('workflow_authorities')->where('workflow_action_id', $action->id)->delete();
        DB::table('workflow_authorities')->insert(['related_id' => \Exment::getUserId(), 'related_type' => 'user', 'workflow_action_id' => $action->id]);
        $header = WorkflowConditionHeader::query()->where('workflow_action_id', $action->id)->firstOrFail();
        WorkflowConditionHeader::query()->where('workflow_action_id', $action->id)->where('id', '<>', $header->id)->delete();

        $wrong = [];
        foreach ([
            ['urgent', FilterOption::EQ, '0', ['R0', 'RB']],
            ['urgent', FilterOption::EQ, '1', ['R5']],
            ['num', FilterOption::NUMBER_LTE, '10000', ['R0', 'R5']],
            ['amount', FilterOption::NUMBER_LTE, '10000', ['R0', 'R5']],
            ['price', FilterOption::NUMBER_LTE, '10000', ['R0', 'R5']],
            ['num', FilterOption::NOT_NULL, null, ['R0', 'RB', 'R5']],
            ['day', FilterOption::DAY_ON_OR_BEFORE, '2026-01-31', ['R0']],
            ['day', FilterOption::DAY_NULL, null, ['R5']],
            ['day', FilterOption::DAY_NOT_NULL, null, ['R0', 'RB']],
        ] as [$column, $operator, $value, $expected]) {
            Condition::query()->where('morph_type', 'workflow_condition_header')->where('morph_id', $header->id)->delete();
            $condition = new Condition(['condition_type' => ConditionType::COLUMN, 'condition_key' => $operator, 'target_column_id' => $this->column($table, $column)->id, 'condition_value' => $value]);
            $condition->setAttribute('morph_type', 'workflow_condition_header');
            $condition->setAttribute('morph_id', $header->id);
            $condition->save();
            DB::table('workflow_task_reads')->delete();
            $table = $this->fresh($table->table_name);

            $service = new WorkflowTaskService(['custom_table_id' => $table->id]);
            $nameOf = fn (iterable $ids): array => collect($ids)->map(fn ($id) => $names[intval($id)] ?? "id $id")->unique()->sort()->values()->all();
            $offered = array_keys(array_filter($names, fn ($name, $id) => $table->getValueModel($id)->getWorkflowActions(true, true)->contains(fn ($offer) => intval($offer->id) === intval($action->id)), ARRAY_FILTER_USE_BOTH));
            $unread = $service->countUnseen();
            $found = [
                'record page' => $nameOf($offered),
                'list' => $nameOf(collect($service->getTasks())->pluck('morph_id')),
                'page of the list' => $nameOf(collect($service->getPage(1, 50)['rows'])->pluck('morph_id')),
            ];
            $all = $service->countAll();
            $service->markAllSeen();
            $found['marked as read'] = $nameOf(DB::table('workflow_task_reads')->where('custom_table_id', $table->id)->pluck('morph_id'));
            sort($expected);
            foreach ($found as $where => $list) {
                if ($list !== $expected) {
                    $wrong[] = "$column " . FilterOption::getFilterOptionText($operator) . " $value: $where " . json_encode($list) . ', expected ' . json_encode($expected);
                }
            }
            if ([$unread, $all, $service->countUnseen()] !== [count($expected), count($expected), 0]) {
                $wrong[] = "$column " . FilterOption::getFilterOptionText($operator) . " $value: unread $unread, all $all, unread after " . $service->countUnseen();
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }
}
