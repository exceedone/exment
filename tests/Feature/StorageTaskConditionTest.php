<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Model\Condition;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\WorkflowAction;
use Exceedone\Exment\Model\WorkflowConditionHeader;
use Exceedone\Exment\Services\Workflow\WorkflowTaskService;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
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
}
