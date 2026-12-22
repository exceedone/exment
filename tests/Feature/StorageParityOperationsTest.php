<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\FilterOption;
use Exceedone\Exment\Enums\FilterType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SearchType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewFilter;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\DataArchive;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataArchive\ArchiveStore;
use Exceedone\Exment\Services\DataArchive\DataArchiver;
use Exceedone\Exment\Services\DataArchive\TableRows;
use Exceedone\Exment\Services\Storage\CellConverter;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Services\Trash;
use Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider;
use Exceedone\Exment\Tests\Support\StorageParityValues;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * 8.0 creates new tables with typed columns (ISS00064): the same operations on a JSON table and on a table with typed
 * columns must give the same results, for every column type (the multi-valued ones, a calc column, an auto number),
 * with the extreme values of StorageParityValues: the save (the model, the form, the API), the values read, the free
 * word search, the sort (both ways), every filter of a view that applies to the column, the CSV export, the import,
 * the REST API (a row, the list, query-column, orderby), the archive and its restore (DataArchiver), the trash and its
 * restore; the relations 1:n and n:n and the search through a select_table column; a table made by the way the
 * plugins make theirs; a system table (once system tables get typed columns).
 *
 * A difference is a bug, except those of a decided behaviour (listed apart, and asserted on their own in the tests at
 * the end):
 *  - L5 (CellConverter, 02 §15.5; PhysicalQueryRouting): a value its typed column cannot hold exactly (text in a
 *    number, a date that does not exist, more digits than DECIMAL(22,8), another form such as "2026/12/18") is kept
 *    as it was in value_original and read back as saved, but the filters and the sort of a NON-string column read the
 *    typed value (NULL when it cannot be held). The empty check (NULL_CHECK) and the string columns stay on the JSON.
 *  - "-0" is the number 0 in a typed column (CellConverter::decimalCanonical): "= 0" finds it; the JSON may not.
 *  - D-3: an empty text and null sort together (as StorageNewTableParityTest compares them).
 *
 * Every difference of a test is listed in its one failure. ISOLATED test database only (DDL, not transactional),
 * like StorageNewTableParityTest: run by tests/Support/run-storage-tests.sh.
 */
class StorageParityOperationsTest extends ApiTestBase
{
    private const SIDES = ['json' => StorageMode::JSON, 'physical' => StorageMode::PHYSICAL];

    /** The column types whose filters and sort stay on the JSON in a typed table (D-6, PhysicalQueryRouting). */
    private const STRING_TYPES = [
        ColumnType::TEXT, ColumnType::TEXTAREA, ColumnType::EDITOR, ColumnType::URL, ColumnType::EMAIL, ColumnType::SELECT,
        ColumnType::SELECT_VALTEXT, ColumnType::AUTO_NUMBER, ColumnType::BOOLEAN, ColumnType::FILE, ColumnType::IMAGE,
    ];

    /**
     * Differences that are intended (decided 2026-12-22), the pattern of the line => why. They are told in the release
     * notes, and do not fail the test. A line that is not needed any more is taken off by hand.
     */
    private const INTENDED = [
        "/^filter c_time .*\\((1|2)\\) '12:34'/" => 'a time without seconds finds the time: "12:34" is 12:34:00 (the JSON table compares texts)',
        "/^filter c_decimal .*\\((1|2)\\) '0\\.00000001'/" => 'a very small number is found (the JSON holds it as 1.0E-8, another text)',
        '/^sort c_(text|email) (asc|desc)/' => 'the order of emoji, and of texts too long for the typed column',
        '/^filter c_(text|email) .*\'😀\'.* the JSON table failed/' => 'MySQL refuses to search an index column of a JSON table (utf8mb3) for an emoji; a typed column finds it',
    ];

    /** @var array<string, string> side => table name */
    private array $names = [];
    /** @var array<string, array<int, int>> side => row index => id */
    private array $ids = [];
    /** @var array<int, array<string, mixed>> the rows saved (row index => column => value) */
    private array $rows = [];
    /** @var array<string, array<int, mixed>> the values of the fixture, by column */
    private array $valuesByColumn = [];
    /** @var array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private array $columns = [];
    /** @var array<int, array<string, mixed>> row index => the value of the JSON table as read back */
    private array $stored = [];
    /** @var array<string, array<int, string>> column => row index => why the typed column differs (L5, -0) */
    private array $decidedCells = [];
    /** @var array<int, string> */
    private array $bugs = [];
    /** @var array<int, string> */
    private array $decided = [];
    /** @var array<int, string> the JSON table (the reference) failed where it must work */
    private array $referenceFailures = [];
    /** @var array<int, string> what both tables refused alike (shown with a failure) */
    private array $notes = [];
    /** @var array<int, string> folders to remove */
    private array $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column']);
        // the rows of the two tables are saved one after the other: a column that is "now" by default must be the same
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        foreach (DataArchive::query()->get() as $archive) {
            ArchiveStore::delete(strval($archive->disk), strval($archive->path));
        }
        DataArchiver::$now = null;
        Carbon::setTestNow();
        foreach ($this->dirs as $dir) {
            if (\File::exists($dir)) {
                \File::deleteDirectory($dir);
            }
        }
        parent::tearDown();
    }

    // ================================================================ the tables and the rows

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        if (!($table instanceof CustomTable)) {
            $this->fail("the table $name is not there");
        }
        return $table;
    }

    private function sideTable(string $side): CustomTable
    {
        return $this->fresh($this->names[$side]);
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $columns
     * @return array<string, mixed>
     */
    private function template(string $name, array $columns): array
    {
        return ['custom_tables' => [[
            'table_name' => $name,
            'table_view_name' => $name,
            'description' => '',
            'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
            'custom_columns' => array_map(function ($column) {
                return ['column_name' => $column[0], 'column_view_name' => $column[0], 'column_type' => $column[1], 'options' => $column[2]];
            }, $columns),
        ]]];
    }

    /**
     * A JSON table and a typed table with these columns. $create makes one (the template import by default).
     *
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $columns
     * @param \Closure|null $create function (string $name, string $mode, array $template): void
     */
    private function createPair(string $prefix, array $columns, ?\Closure $create = null): void
    {
        $suffix = substr(md5(uniqid('', true)), 0, 6);
        $this->columns = $columns;
        foreach (self::SIDES as $side => $mode) {
            $name = $prefix . '_' . ($side === 'json' ? 'j' : 'c') . '_' . $suffix;
            $template = $this->template($name, $columns);
            if (isset($create)) {
                $create($name, $mode, $template);
            } else {
                (new TemplateImporter())->setStorageMode($mode)->import($template);
            }
            $this->names[$side] = $name;
            $this->assertSame($mode, TableStorage::fresh($this->fresh($name))->mode(), "$name is made $mode" . ($mode === StorageMode::PHYSICAL
                ? ' (not JSON in its place: ' . json_encode(NewTableStorage::takeNotes()) . ')' : ''));
            $this->ids[$side] = [];
        }
    }

    /**
     * The ids of the rows of the select_table columns, the users, the organizations.
     *
     * @return array<string, array<int, int>>
     */
    private function references(): array
    {
        $ids = function (string $table): array {
            return $this->fresh($table)->getValueModel()->query()->orderBy('id')->take(3)->pluck('id')->map(function ($id) {
                return intval($id);
            })->all();
        };
        return [
            'target' => $ids(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL),
            'user' => $ids(SystemTableName::USER),
            'org' => $ids(SystemTableName::ORGANIZATION),
        ];
    }

    /** The pair with every column type, and the rows of the extreme values (not saved yet). */
    private function allTypesPair(string $prefix, ?\Closure $create = null): void
    {
        $refs = $this->references();
        $this->createPair($prefix, StorageParityValues::columns(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL), $create);
        $this->valuesByColumn = StorageParityValues::valuesByColumn($refs['target'], $refs['user'], $refs['org']);
        $this->rows = StorageParityValues::rows($this->valuesByColumn);
    }

    /**
     * Save the rows through the model on both tables, side by side; a row saved on one only is a difference (and is
     * left out of what follows). Then what the JSON table holds, and the decided cells.
     */
    private function saveRowsByModel(): void
    {
        foreach ($this->rows as $i => $row) {
            $outcome = [];
            foreach (array_keys(self::SIDES) as $side) {
                try {
                    $model = $this->sideTable($side)->getValueModel();
                    $model->setValue($row);
                    $model->save();
                    $this->ids[$side][$i] = intval($model->id);
                    $outcome[$side] = 'saved';
                } catch (\Throwable $ex) {
                    $outcome[$side] = 'refused: ' . $this->scrub(get_class($ex) . ': ' . $ex->getMessage());
                }
            }
            $this->compareOutcome("model save row $i", $outcome, $row);
        }
        $this->readStored();
    }

    /**
     * @param array<string, string> $outcome side => what happened
     * @param array<string, mixed> $row
     */
    private function compareOutcome(string $label, array $outcome, array $row): void
    {
        if ($outcome['json'] !== $outcome['physical']) {
            $this->bugs[] = "$label: json {$outcome['json']} / physical {$outcome['physical']} | " . $this->short((string)json_encode($row, JSON_UNESCAPED_UNICODE), 300);
        } elseif (preg_match('/^(saved|201 |\d+ saved )/', $outcome['json']) !== 1) {
            $this->notes[] = "$label: both {$outcome['json']}";
        }
    }

    /**
     * The rows both tables have (saved on both).
     *
     * @return array<int, int>
     */
    private function common(): array
    {
        return array_values(array_intersect(array_keys($this->ids['json']), array_keys($this->ids['physical'])));
    }

    private function readStored(): void
    {
        $this->stored = [];
        $this->decidedCells = [];
        $json = $this->sideTable('json');
        $physical = $this->sideTable('physical');
        foreach ($this->common() as $i) {
            $model = $json->getValueModel()->find($this->ids['json'][$i]);
            $this->stored[$i] = $model instanceof CustomValue ? (array)$model->value : [];
        }
        foreach ($this->columns as [$name, $type]) {
            $column = CustomColumn::getEloquent($name, $physical);
            if (!($column instanceof CustomColumn) || PhysicalColumnType::of($column) === null) {
                continue;
            }
            foreach ($this->stored as $i => $value) {
                $raw = $value[$name] ?? null;
                if (is_null($raw)) {
                    continue;
                }
                if ($raw === '-0') {
                    // CellConverter::decimalCanonical: "-0" is the number 0 in a typed column
                    $this->decidedCells[$name][$i] = '-0 is 0';
                    continue;
                }
                if (in_array($type, self::STRING_TYPES, true)) {
                    continue;
                }
                $cell = CellConverter::convert($column, $raw);
                if (!$cell->isLossless()) {
                    $this->decidedCells[$name][$i] = 'L5 ' . ($cell->typed() === null ? 'NULL' : strval($cell->typed())) . ' (' . strval($cell->reason()) . ')';
                }
            }
        }
    }

    // ================================================================ comparing

    private function scrub(string $text): string
    {
        foreach ($this->names as $side => $name) {
            $text = str_replace([getDBTableName($name), $name], ['<db>', '<table>'], $text);
        }
        // the names of the classes of the models and of their relations are made of the hash of the table
        $text = (string)preg_replace(['/exm__[0-9a-f]+/', '/Class_[0-9a-f]+/', '/pivot__[0-9a-f_]+/'], ['<db>', 'Class_<hash>', 'pivot__<hash>'], $text);
        return $this->short($text, 300);
    }

    private function short(string $text, int $max = 120): string
    {
        $text = (string)preg_replace('/\s+/u', ' ', $text);
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '...' : $text;
    }

    /** What a row holds in a column, for a message. */
    private function cellText(int $i, string $column): string
    {
        return $this->short((string)json_encode($this->stored[$i][$column] ?? null, JSON_UNESCAPED_UNICODE), 40);
    }

    /**
     * @param array<int, int> $rows
     */
    private function rowsText(array $rows, ?string $column): string
    {
        return implode(', ', array_map(function ($i) use ($column) {
            return $i . (isset($column) ? '=' . $this->cellText($i, $column) : '');
        }, $rows));
    }

    /**
     * Ids of a side to row indexes (a row not of the fixture: -1).
     *
     * @param iterable<mixed> $ids
     * @return array<int, int>
     */
    private function indexes(string $side, iterable $ids): array
    {
        $flip = array_flip($this->ids[$side]);
        $out = [];
        foreach ($ids as $id) {
            $out[] = $flip[intval($id)] ?? -1;
        }
        return $out;
    }

    /**
     * @param mixed $rows a list of rows, or what failed
     */
    private function listText($rows): string
    {
        return is_array($rows) ? '[' . implode(',', $rows) . ']' : strval($rows);
    }

    /**
     * The same rows (in any order), or a difference: decided when it is only of the decided cells of $column.
     *
     * @param array<int, int>|string $a the rows of the JSON table, or what failed
     * @param array<int, int>|string $b the rows of the typed table, or what failed
     */
    private function sameRows(string $label, $a, $b, ?string $column, bool $nullCheck = false): void
    {
        if (is_string($a) || is_string($b)) {
            if ($a !== $b) {
                if (is_string($a) && !is_string($b)) {
                    $this->referenceFailures[] = "$label: the JSON table failed: $a";
                } else {
                    $this->bugs[] = "$label: json " . $this->listText($a) . ' / physical ' . $this->listText($b);
                }
            }
            return;
        }
        sort($a);
        sort($b);
        if ($a === $b) {
            return;
        }
        $onlyA = array_values(array_diff($a, $b));
        $onlyB = array_values(array_diff($b, $a));
        $decided = ($column !== null && !$nullCheck) ? ($this->decidedCells[$column] ?? []) : [];
        $explained = count(array_diff(array_merge($onlyA, $onlyB), array_keys($decided))) === 0;
        $text = "$label: only json [" . $this->rowsText($onlyA, $column) . '] only physical [' . $this->rowsText($onlyB, $column) . ']';
        if ($explained) {
            $this->decided[] = $text . ' (' . implode('; ', array_unique(array_intersect_key($decided, array_flip(array_merge($onlyA, $onlyB))))) . ')';
        } else {
            $this->bugs[] = $text;
        }
    }

    /**
     * The same order of the values of $column (rows with the same value in any order; an empty text and null are
     * both empty, D-3), or a difference: decided when it goes once the decided cells of $column are left out.
     *
     * @param array<int, int>|string $a
     * @param array<int, int>|string $b
     */
    private function sameOrder(string $label, $a, $b, string $column): void
    {
        if (is_string($a) || is_string($b)) {
            $this->sameRows($label, $a, $b, $column);
            return;
        }
        $keys = function (array $order, array $leaveOut) use ($column): array {
            $out = [];
            foreach ($order as $i) {
                if ($i < 0 || isset($leaveOut[$i])) {
                    continue;
                }
                $v = $this->stored[$i][$column] ?? null;
                $out[] = (is_null($v) || $v === '' || $v === []) ? '(empty)' : (string)json_encode($v, JSON_UNESCAPED_UNICODE);
            }
            return $out;
        };
        $sa = $a;
        $sb = $b;
        sort($sa);
        sort($sb);
        if ($sa !== $sb) {
            $this->sameRows($label . ' (rows)', $a, $b, $column);
            return;
        }
        if ($keys($a, []) === $keys($b, [])) {
            return;
        }
        $decided = $this->decidedCells[$column] ?? [];
        $text = "$label: json [" . implode(',', $a) . '] / physical [' . implode(',', $b) . ']';
        if (count($decided) > 0 && $keys($a, $decided) === $keys($b, $decided)) {
            $this->decided[] = $text . ' (the decided cells: ' . implode(', ', array_keys($decided)) . ')';
        } else {
            $this->bugs[] = $text . ' | values: ' . $this->short(implode(' ', array_map(function ($i) use ($column) {
                return $i . '=' . $this->cellText($i, $column);
            }, $sa)), 400);
        }
    }

    /**
     * Run $fn on both tables; a Throwable is its result (as text).
     *
     * @return array{json: mixed, physical: mixed}
     */
    private function onBoth(\Closure $fn): array
    {
        $out = [];
        foreach (array_keys(self::SIDES) as $side) {
            try {
                $out[$side] = $fn($side, $this->sideTable($side));
            } catch (\Throwable $ex) {
                $out[$side] = 'failed: ' . $this->scrub(get_class($ex) . ': ' . $ex->getMessage());
            }
        }
        return ['json' => $out['json'], 'physical' => $out['physical']];
    }

    /** The one failure of a test: the differences, the failures of the reference, and (then) the decided ones. */
    private function assertNoDifference(string $what): void
    {
        $cap = function (array $lines): string {
            $lines = array_values(array_unique($lines));
            $more = count($lines) > 120 ? "\n  ... and " . (count($lines) - 120) . ' more' : '';
            return '  ' . implode("\n  ", array_slice($lines, 0, 120)) . $more;
        };
        $intended = [];
        $unexpected = function (array $lines) use (&$intended): array {
            return array_values(array_filter($lines, function (string $line) use (&$intended) {
                foreach (self::INTENDED as $pattern => $why) {
                    if (preg_match($pattern . 'u', $line) === 1) {
                        $intended[] = "$line ($why)";
                        return false;
                    }
                }
                return true;
            }));
        };
        $this->bugs = $unexpected($this->bugs);
        $this->referenceFailures = $unexpected($this->referenceFailures);
        $message = '';
        if (count($this->bugs) > 0) {
            $message .= "JSON and typed tables differ ($what), " . count($this->bugs) . ":\n" . $cap($this->bugs) . "\n";
        }
        if (count($this->referenceFailures) > 0) {
            $message .= "The JSON table (the reference) failed ($what):\n" . $cap($this->referenceFailures) . "\n";
        }
        if ($message !== '' && count($this->notes) > 0) {
            $message .= 'Refused alike by both (not failures), ' . count($this->notes) . ":\n" . $cap($this->notes) . "\n";
        }
        if ($message !== '' && count($this->decided) > 0) {
            $message .= 'Differences of decided behaviours (L5 / -0, not failures), ' . count($this->decided) . ":\n" . $cap($this->decided) . "\n";
        }
        if ($message !== '' && count($intended) > 0) {
            $message .= 'Intended differences (not failures), ' . count($intended) . ":\n" . $cap($intended) . "\n";
        }
        $this->assertTrue($message === '', $message);
    }

    /**
     * Every request is one of its own: Laravel keeps the controller of a route, with the table of the request before,
     * for the next request of the same process (a test), so the row for the typed table would go into the JSON table.
     */
    private function nextRequest(): void
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        System::clearRequestSession();
    }

    // ================================================================ the operations

    /** The values read back (as saved, as text), the auto number and the calc column included. */
    private function compareValues(string $label): void
    {
        $json = $this->sideTable('json');
        $physical = $this->sideTable('physical');
        foreach ($this->common() as $i) {
            $a = $json->getValueModel()->query()->whereKey($this->ids['json'][$i])->first();
            $b = $physical->getValueModel()->query()->whereKey($this->ids['physical'][$i])->first();
            if (!($a instanceof CustomValue) || !($b instanceof CustomValue)) {
                $this->bugs[] = "$label row $i: json " . ($a instanceof CustomValue ? 'found' : 'missing') . ' / physical ' . ($b instanceof CustomValue ? 'found' : 'missing');
                continue;
            }
            foreach ($this->columns as [$column]) {
                $va = json_encode(array_get((array)$a->value, $column), JSON_UNESCAPED_UNICODE);
                $vb = json_encode(array_get((array)$b->value, $column), JSON_UNESCAPED_UNICODE);
                if ($va !== $vb) {
                    $this->bugs[] = "$label row $i $column value: json " . $this->short((string)$va, 80) . ' / physical ' . $this->short((string)$vb, 80);
                }
                try {
                    $ta = json_encode($a->getValue($column, true), JSON_UNESCAPED_UNICODE);
                    $tb = json_encode($b->getValue($column, true), JSON_UNESCAPED_UNICODE);
                } catch (\Throwable $ex) {
                    $this->bugs[] = "$label row $i $column text failed: " . $this->scrub($ex->getMessage());
                    continue;
                }
                if ($ta !== $tb) {
                    $this->bugs[] = "$label row $i $column text: json " . $this->short((string)$ta, 80) . ' / physical ' . $this->short((string)$tb, 80);
                }
            }
        }
    }

    /** @return array<int, string> the words of the free word search */
    private function searchWords(): array
    {
        return ['あ', 'ア', 'ｱ', '亜', 'A', 'a', '１', '0', '-0', '42', '1.5', '100000', '😀', '𠮷', "か\u{3099}", 'が', 'é', 'example', '例え',
            '2024-02-29', '1900', '12:34', 'zz', 'One', 'ok', 'parity', 'AN-', '%', '_', '長い文'];
    }

    private function compareSearch(): void
    {
        foreach ($this->searchWords() as $word) {
            $found = $this->onBoth(function (string $side, CustomTable $table) use ($word) {
                $ids = [];
                foreach ((is_iterable($rows = $table->searchValue($word, ['maxCount' => 1000])) ? $rows : []) as $row) {
                    $ids[] = $row instanceof CustomValue ? $row->id : 0;
                }
                return $this->indexes($side, $ids);
            });
            // the free word search reads the index columns of the JSON (the string columns) and the typed columns of the
            // others: a difference on a decided cell of any searched column is decided
            $this->sameSearch("search '$word'", $found['json'], $found['physical']);
        }
    }

    /**
     * @param array<int, int>|string $a
     * @param array<int, int>|string $b
     */
    private function sameSearch(string $label, $a, $b): void
    {
        if (is_string($a) || is_string($b)) {
            $this->sameRows($label, $a, $b, null);
            return;
        }
        $rows = array_values(array_unique(array_merge(array_diff($a, $b), array_diff($b, $a))));
        if (count($rows) === 0) {
            return;
        }
        $reasons = [];
        foreach ($rows as $i) {
            foreach ($this->decidedCells as $column => $cells) {
                if (isset($cells[$i])) {
                    $reasons[$i] = "$column " . $cells[$i];
                }
            }
        }
        $text = "$label: only json [" . implode(',', array_diff($a, $b)) . '] only physical [' . implode(',', array_diff($b, $a)) . ']';
        if (count($reasons) === count($rows)) {
            $this->decided[] = $text . ' (' . implode('; ', $reasons) . ')';
        } else {
            $this->bugs[] = $text;
        }
    }

    /**
     * The rows a view with this filter (and this sort) gives, in its order.
     *
     * @return array<int, int>
     */
    private function runView(string $side, CustomTable $table, string $column, ?int $condition, ?string $text, ?int $sort): array
    {
        $view = CustomView::create(['custom_table_id' => $table->id, 'view_view_name' => 'parity ' . substr(md5(uniqid('', true)), 0, 8),
            'view_type' => ViewType::SYSTEM, 'view_kind_type' => ViewKindType::DEFAULT]);
        $target = CustomColumn::getEloquent($column, $table);
        if (!is_null($condition)) {
            $filter = new CustomViewFilter();
            $filter->custom_view_id = $view->id;
            $filter->view_column_type = ConditionType::COLUMN;
            $filter->view_column_table_id = $table->id;
            $filter->view_column_target_id = $target->id;
            $filter->view_filter_condition = $condition;
            $filter->view_filter_condition_value_text = $text;
            $filter->save();
        }
        if (!is_null($sort)) {
            $order = new CustomViewSort();
            $order->custom_view_id = $view->id;
            $order->view_column_type = ConditionType::COLUMN;
            $order->view_column_table_id = $table->id;
            $order->view_column_target_id = $target->id;
            $order->sort = $sort;
            $order->priority = 1;
            $order->save();
        }
        System::clearCache();
        $query = $this->fresh($table->table_name)->getValueQuery();
        /** @var CustomView $found */
        $found = CustomView::find($view->id);
        $found->filterSortModel($query);
        return $this->indexes($side, $query->pluck('id')->all());
    }

    /** The column types whose values are numbers (or ids): a filter of the screen takes a number for them. */
    private const NUMBER_TYPES = [ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY, ColumnType::SELECT_TABLE, ColumnType::USER, ColumnType::ORGANIZATION];

    private function typeOf(string $column): string
    {
        foreach ($this->columns as [$name, $type]) {
            if ($name === $column) {
                return $type;
            }
        }
        return '';
    }

    /**
     * The values a filter is tried with: some the rows hold, and one they do not. A number column gets numbers only
     * (the screen takes a number there; a text compared with a number column is not a case of the screens).
     *
     * @return array<int, string|null>
     */
    private function probes(string $column, ?string $valueType, int $option): array
    {
        if ($valueType === 'none') {
            return [null];
        }
        if ($valueType === FilterType::NUMBER) {
            // the days of "last x days" ...
            return ['3'];
        }
        if ($valueType === FilterType::DAY) {
            // valid dates, and values that are not a date (a date that does not exist, a text): they must find
            // nothing on both tables (the screen takes a date, the API and a saved view may hold anything)
            return ['2024-02-29', '2038-01-19', Carbon::today()->format('Y-m-d'), '2026-02-30', 'x'];
        }
        if (in_array($option, [FilterOption::NUMBER_GT, FilterOption::NUMBER_LT, FilterOption::NUMBER_GTE, FilterOption::NUMBER_LTE], true)) {
            return ['0', '1.5', '-1'];
        }
        $number = in_array($this->typeOf($column), self::NUMBER_TYPES, true);
        if (in_array($option, [FilterOption::LIKE, FilterOption::NOT_LIKE], true)) {
            return ['a', '😀', '%'];
        }
        $values = [];
        foreach ($this->stored as $value) {
            $v = $value[$column] ?? null;
            foreach ((is_array($v) ? $v : [$v]) as $one) {
                if (!is_scalar($one) || strval($one) === '' || mb_strlen(strval($one)) >= 100 || in_array(strval($one), $values, true)) {
                    continue;
                }
                if ($number && !is_numeric($one)) {
                    continue;
                }
                $values[] = strval($one);
            }
        }
        $probes = array_slice($values, 0, 2);
        if (in_array($option, [FilterOption::EQ, FilterOption::NE], true)) {
            // the number 0 and its other forms
            $probes[] = '0';
            if ($this->typeOf($column) === ColumnType::TIME) {
                // a time without its seconds, and one that does not exist
                $probes[] = '12:34';
                $probes[] = '25:00:00';
            }
        }
        $probes[] = $number ? '99998' : 'not-in-the-rows';
        return array_values(array_unique($probes));
    }

    /** Every filter of a view that applies to each column, with its values. */
    private function compareFilters(): void
    {
        $physical = $this->sideTable('physical');
        foreach ($this->columns as [$name]) {
            $column = CustomColumn::getEloquent($name, $physical);
            $filterType = $column->column_item->getViewFilterType();
            $options = array_column(FilterOption::FILTER_OPTIONS()[$filterType] ?? [], 'id');
            foreach ($options as $option) {
                $option = intval($option);
                $valueType = FilterOption::VALUE_TYPE($option);
                if ($filterType === FilterType::YESNO) {
                    $probes = ['1', '0'];
                } else {
                    $probes = $this->probes($name, is_string($valueType) ? $valueType : null, $option);
                }
                $nullCheck = in_array($option, [FilterOption::NULL, FilterOption::NOT_NULL, FilterOption::DAY_NULL, FilterOption::DAY_NOT_NULL,
                    FilterOption::USER_NULL, FilterOption::USER_NOT_NULL], true);
                foreach ($probes as $probe) {
                    $rows = $this->onBoth(function (string $side, CustomTable $table) use ($name, $option, $probe) {
                        return $this->runView($side, $table, $name, $option, $probe, null);
                    });
                    $label = "filter $name " . FilterOption::getFilterOptionText($option) . "($option)" . (isset($probe) ? " '" . $this->short($probe, 30) . "'" : '');
                    $this->sameRows($label, $rows['json'], $rows['physical'], $name, $nullCheck);
                }
            }
        }
    }

    /** The sort of a view by each column, both ways. */
    private function compareSorts(): void
    {
        foreach ($this->columns as [$name]) {
            foreach ([1 => 'asc', -1 => 'desc'] as $sort => $way) {
                $rows = $this->onBoth(function (string $side, CustomTable $table) use ($name, $sort) {
                    return $this->runView($side, $table, $name, null, null, $sort);
                });
                $this->sameOrder("sort $name $way", $rows['json'], $rows['physical'], $name);
            }
        }
    }

    /** The search of the rows of another table through a select_table column (the "relation" of select_table). */
    private function compareSelectTableSearch(): void
    {
        $target = $this->fresh(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL);
        $refs = $this->references()['target'];
        foreach ($refs as $targetId) {
            $rows = $this->onBoth(function (string $side, CustomTable $table) use ($target, $targetId) {
                $options = ['maxCount' => 1000];
                $found = $target->searchRelationValue(SearchType::SELECT_TABLE, $targetId, $table, $options);
                $ids = [];
                foreach ((is_iterable($found) ? $found : []) as $row) {
                    $ids[] = $row instanceof CustomValue ? $row->id : 0;
                }
                return $this->indexes($side, $ids);
            });
            $this->sameRows("select_table search of $targetId", $rows['json'], $rows['physical'], 'c_seltable');
        }
    }

    // ================================================================ the tests

    /**
     * The model save of every column type with the extreme values, then the values read back, the free word search,
     * every filter of a view that applies, the sort both ways, the search through the select_table column.
     */
    public function testEveryColumnTypeSavedByTheModel(): void
    {
        $this->allTypesPair('par_m');
        $this->saveRowsByModel();
        $this->compareValues('model');
        $this->compareSearch();
        $this->compareFilters();
        $this->compareSorts();
        $this->compareSelectTableSearch();
        $this->assertNoDifference('saved by the model');
    }

    /**
     * The values through the API (POST /api/data) and the form of the screen (POST admin/data), one value per row
     * (a value refused alone, not with the others of a mixed row): saved alike or refused with the same errors, then
     * the same values. The form sends text (no null, no number); the file columns are not sent by the form (an
     * upload, not a value).
     */
    public function testTheSameRowsSavedByTheApiAndTheForm(): void
    {
        $this->allTypesPair('par_af');
        $this->rows = StorageParityValues::oneValueRows($this->valuesByColumn);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $this->assertNotEmpty($token, 'the API token');
        foreach ($this->rows as $i => $row) {
            $outcome = [];
            foreach (array_keys(self::SIDES) as $side) {
                $this->nextRequest();
                $response = $this->withHeaders(['Authorization' => "Bearer $token"])->postJson(exment_api_urls('api', 'data', $this->names[$side]), ['value' => $row]);
                $json = (array)json_decode(strval($response->getContent()), true);
                $errors = array_keys((array)($json['errors'] ?? []));
                sort($errors);
                $outcome[$side] = $response->getStatusCode() . ' ' . json_encode($errors);
                if ($response->getStatusCode() === 201 && isset($json['id'])) {
                    $this->ids[$side][$i] = intval($json['id']);
                }
            }
            $this->compareOutcome("API save row $i", $outcome, $row);
        }
        $this->readStored();
        $this->compareValues('API');
        $saved = count($this->common());
        $this->assertGreaterThan(0, $saved, 'the API saved some rows on both tables');

        // the form: the next rows (index + 1000)
        $files = ['c_image', 'c_file', 'm_image', 'm_file'];
        foreach ($this->rows as $i => $row) {
            if (count(array_diff(array_keys($row), $files)) === 0) {
                continue;
            }
            $form = [];
            foreach ($row as $column => $value) {
                if (in_array($column, $files, true)) {
                    continue;
                }
                if (is_array($value)) {
                    $form[$column] = array_map('strval', $value);
                } elseif (is_bool($value)) {
                    $form[$column] = $value ? '1' : '0';
                } else {
                    $form[$column] = is_null($value) ? '' : strval($value);
                }
            }
            $outcome = [];
            foreach (array_keys(self::SIDES) as $side) {
                $table = $this->sideTable($side);
                $max = intval($table->getValueModel()->query()->withoutGlobalScopes()->max('id'));
                System::clearRequestSession();
                // the form first: a request that starts with "value" is read as a has-one relation (FormReadOnlyKeptValuesTest)
                $this->nextRequest();
                $response = $this->post(admin_url('data/' . $this->names[$side]), ['formid' => CustomForm::getDefault($table)->suuid, 'value' => $form]);
                $errors = [];
                $session = session('errors');
                if ($session instanceof \Illuminate\Support\ViewErrorBag) {
                    $errors = $session->getBag('default')->keys();
                    sort($errors);
                }
                System::clearRequestSession();
                $made = $this->sideTable($side)->getValueModel()->query()->withoutGlobalScopes()->where('id', '>', $max)->orderByDesc('id')->value('id');
                if (!is_null($made)) {
                    $this->ids[$side][$i + 1000] = intval($made);
                }
                $outcome[$side] = $response->getStatusCode() . ' ' . (is_null($made) ? 'not saved' : 'saved') . ' ' . json_encode($errors);
                // the errors of this request must not stay for the next
                session()->forget('errors');
            }
            $this->compareOutcome("form save row $i", $outcome, $form);
        }
        $this->rows = $this->rows + array_combine(array_map(function ($i) {
            return $i + 1000;
        }, array_keys($this->rows)), $this->rows);
        $this->readStored();
        $this->compareValues('API and form');
        $this->assertGreaterThan($saved, count($this->common()), 'the form saved some rows on both tables');
        $this->assertNoDifference('saved by the API and the form');
    }

    /**
     * The REST API: a row, the list, orderby each column both ways, query-column (eq / ne / gt / lt / like) on each
     * column with "search index".
     */
    public function testTheRestApiReadsTheSame(): void
    {
        $this->allTypesPair('par_api');
        $this->saveRowsByModel();
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $get = function (string $url) use ($token): array {
            $this->nextRequest();
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])->get($url);
            $json = json_decode(strval($response->getContent()), true);
            if ($response->getStatusCode() !== 200 || !is_array($json)) {
                return ['status' => $response->getStatusCode(), 'error' => $this->scrub(strval($response->getContent()))];
            }
            return $json;
        };
        $valuesOf = function (string $side, array $json): array|string {
            if (isset($json['error'])) {
                return 'HTTP ' . $json['status'] . ' ' . $json['error'];
            }
            $out = [];
            $flip = array_flip($this->ids[$side]);
            foreach ((array)($json['data'] ?? []) as $row) {
                $out[] = ['row' => $flip[intval($row['id'] ?? 0)] ?? -1, 'value' => $row['value'] ?? null];
            }
            return $out;
        };

        // a row
        foreach ($this->common() as $i) {
            $rows = [];
            foreach (array_keys(self::SIDES) as $side) {
                $json = $get(exment_api_urls('api', 'data', $this->names[$side], $this->ids[$side][$i]));
                $rows[$side] = isset($json['error']) ? 'HTTP ' . $json['status'] . ' ' . $json['error'] : json_encode($json['value'] ?? null, JSON_UNESCAPED_UNICODE);
            }
            if ($rows['json'] !== $rows['physical']) {
                $this->bugs[] = "API row $i: json " . $this->short(strval($rows['json']), 300) . ' / physical ' . $this->short(strval($rows['physical']), 300);
            }
        }

        // the list
        $lists = [];
        foreach (array_keys(self::SIDES) as $side) {
            $lists[$side] = $valuesOf($side, $get(exment_api_urls('api', 'data', $this->names[$side]) . '?count=100'));
        }
        if (is_string($lists['json'])) {
            $this->referenceFailures[] = 'API list: ' . $lists['json'];
        } elseif (json_encode($lists['json']) !== json_encode($lists['physical'])) {
            $this->bugs[] = 'API list: ' . $this->short((string)json_encode($lists['json'], JSON_UNESCAPED_UNICODE), 200) . ' / physical ' . $this->short((string)json_encode($lists['physical'], JSON_UNESCAPED_UNICODE), 200);
        }

        // orderby
        foreach ($this->columns as [$name]) {
            foreach (['asc', 'desc'] as $way) {
                $order = [];
                foreach (array_keys(self::SIDES) as $side) {
                    $list = $valuesOf($side, $get(exment_api_urls('api', 'data', $this->names[$side]) . '?count=100&orderby=' . rawurlencode("$name $way")));
                    $order[$side] = is_string($list) ? $list : array_column($list, 'row');
                }
                $this->sameOrder("API orderby $name $way", $order['json'], $order['physical'], $name);
            }
        }

        // query-column
        foreach ($this->columns as [$name, $type, $options]) {
            if (!boolval($options['index_enabled'] ?? false)) {
                continue;
            }
            foreach (['eq', 'ne', 'gt', 'lt', 'like'] as $operator) {
                $probes = $operator === 'like' ? ['%a%', '%😀%'] : array_merge(array_slice($this->probes($name, null, FilterOption::EQ), 0, 2), ['1.5']);
                foreach (array_unique($probes) as $probe) {
                    $rows = ['json' => '', 'physical' => ''];
                    foreach (array_keys(self::SIDES) as $side) {
                        $list = $valuesOf($side, $get(exment_api_urls('api', 'data', $this->names[$side], 'query-column') . '?count=100&q=' . rawurlencode("$name $operator $probe")));
                        $rows[$side] = is_string($list) ? $list : array_column($list, 'row');
                    }
                    $this->sameRows("API query-column $name $operator '" . $this->short(strval($probe), 30) . "'", $rows['json'], $rows['physical'], $name);
                }
            }
        }
        $this->assertNoDifference('the REST API');
    }

    /**
     * The CSV export of both tables (the same file but the ids and the times), then the import of each value of the
     * fixture into both (one value per file: made or refused alike, then the same values).
     */
    public function testTheCsvExportAndImport(): void
    {
        $this->allTypesPair('par_csv');
        $this->saveRowsByModel();

        // the export
        $files = [];
        foreach (array_keys(self::SIDES) as $side) {
            $dir = storage_path(path_join_os('app', 'export', 'parity_' . $side . '_' . substr(md5(uniqid('', true)), 0, 6)));
            $this->dirs[] = $dir;
            \Exment::makeDirectory($dir);
            $code = \Artisan::call('exment:export', ['table_name' => $this->names[$side], '--dirpath' => $dir, '--format' => 'csv']);
            $found = glob($dir . DIRECTORY_SEPARATOR . '*.csv') ?: [];
            $files[$side] = ['code' => $code, 'rows' => count($found) > 0 ? $this->readCsv($found[0]) : []];
        }
        if ($files['json']['code'] !== 0 || count($files['json']['rows']) === 0) {
            $this->referenceFailures[] = 'CSV export of the JSON table: code ' . $files['json']['code'] . ', ' . count($files['json']['rows']) . ' lines';
        }
        $exported = [];
        foreach (array_keys(self::SIDES) as $side) {
            $exported[$side] = $this->csvComparable($side, $files[$side]['rows']);
        }
        foreach ($exported['json'] as $key => $line) {
            $other = $exported['physical'][$key] ?? null;
            if (!is_array($other)) {
                $this->bugs[] = "CSV export $key: only json";
                continue;
            }
            // only the cells that differ
            foreach (array_keys($line + $other) as $cell) {
                if (($line[$cell] ?? null) !== ($other[$cell] ?? null)) {
                    $this->bugs[] = "CSV export $key $cell: json " . $this->short((string)json_encode($line[$cell] ?? null, JSON_UNESCAPED_UNICODE), 100)
                        . ' / physical ' . $this->short((string)json_encode($other[$cell] ?? null, JSON_UNESCAPED_UNICODE), 100);
                }
            }
        }
        foreach (array_diff_key($exported['physical'], $exported['json']) as $key => $line) {
            $this->bugs[] = "CSV export $key: only physical " . $this->short((string)json_encode($line, JSON_UNESCAPED_UNICODE), 250);
        }

        // the import: one value per file (the import takes a file whole or not at all, so a value it refuses would
        // take the others with it), the same file into both tables; the rows made are rows 2000 + k
        $dirs = [];
        foreach (array_keys(self::SIDES) as $side) {
            $dirs[$side] = 'parity_' . $side . '_' . substr(md5(uniqid('', true)), 0, 6);
            $path = storage_path(path_join_os('app', 'import', $dirs[$side]));
            $this->dirs[] = $path;
            \Exment::makeDirectory($path);
        }
        $imported = 0;
        foreach (StorageParityValues::oneValueRows($this->valuesByColumn) as $k => $row) {
            $column = strval(array_key_first($row));
            $value = $row[$column];
            $cell = is_array($value) ? implode(',', array_map('strval', $value)) : (is_bool($value) ? ($value ? '1' : '0') : strval($value));
            $lines = [['id', 'value.' . $column], ['ID', $column], ['', $cell]];
            $outcome = [];
            foreach (array_keys(self::SIDES) as $side) {
                $before = intval($this->sideTable($side)->getValueModel()->query()->withoutGlobalScopes()->max('id'));
                $path = storage_path(path_join_os('app', 'import', $dirs[$side])) . DIRECTORY_SEPARATOR . $this->names[$side] . '.csv';
                $handle = fopen($path, 'wb');
                if ($handle === false) {
                    $this->fail('the file to import cannot be written');
                }
                foreach ($lines as $line) {
                    fputcsv($handle, $line, ',', '"', '');
                }
                fclose($handle);
                System::clearRequestSession();
                $code = \Artisan::call('exment:import', ['dir' => $dirs[$side]]);
                @unlink($path);
                $made = $this->sideTable($side)->getValueModel()->query()->withoutGlobalScopes()->where('id', '>', $before)->orderBy('id')->pluck('id')->all();
                if (count($made) === 1) {
                    $this->ids[$side][2000 + $k] = intval($made[0]);
                }
                $outcome[$side] = "code $code, " . count($made) . ' made';
            }
            if ($outcome['json'] !== $outcome['physical']) {
                $this->bugs[] = "CSV import of $column " . $this->short((string)json_encode($cell, JSON_UNESCAPED_UNICODE), 60) . ": json {$outcome['json']} / physical {$outcome['physical']}";
            }
            if (isset($this->ids['json'][2000 + $k])) {
                $imported++;
            }
            $this->rows[2000 + $k] = [$column => $cell];
        }
        if ($imported === 0) {
            $this->referenceFailures[] = 'CSV import into the JSON table: no value was imported';
        }
        $this->readStored();
        $this->compareValues('model and import');
        $this->assertNoDifference('the CSV export and import');
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function readCsv(string $path): array
    {
        $out = [];
        $content = strval(file_get_contents($path));
        // the BOM of the export
        if (strpos($content, "\xEF\xBB\xBF") === 0) {
            $content = substr($content, 3);
        }
        $handle = fopen('php://memory', 'w+b');
        if ($handle === false) {
            $this->fail('no memory stream');
        }
        fwrite($handle, $content);
        rewind($handle);
        while (($line = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $out[] = array_map('strval', $line);
        }
        fclose($handle);
        return $out;
    }

    /**
     * The lines of an export keyed by the row (header rows by their number), without the ids and the times.
     *
     * @param array<int, array<int, string>> $rows
     * @return array<string, array<string, string>>
     */
    private function csvComparable(string $side, array $rows): array
    {
        $header = $rows[0] ?? [];
        $out = [];
        $flip = array_flip($this->ids[$side]);
        foreach ($rows as $n => $line) {
            $keyed = [];
            foreach ($line as $index => $cell) {
                $key = strval($header[$index] ?? $index);
                if (in_array($key, ['id', 'suuid', 'created_at', 'updated_at', 'deleted_at', 'created_user', 'updated_user', 'created_user_id', 'updated_user_id'], true) && $n >= 2) {
                    continue;
                }
                $keyed[$key] = $this->scrub($cell);
            }
            $id = intval($line[array_search('id', $header, true) ?: 0] ?? 0);
            $out[$n < 2 ? "header $n" : 'row ' . ($flip[$id] ?? "id $id")] = $keyed;
        }
        return $out;
    }

    /** The archive of the rows (DataArchiver, the rows of a table) and their restore: the same rows, the same values. */
    public function testTheArchiveAndItsRestore(): void
    {
        $this->allTypesPair('par_arc');
        $this->saveRowsByModel();
        DataArchive::forgetTableExists();
        System::data_archive_driver(ArchiveStore::DRIVER_LOCAL);
        System::data_archive_policies([]);
        $before = Carbon::parse('2002-01-01');
        $snapshot = function (string $side): array {
            $out = [];
            $table = $this->sideTable($side);
            foreach ($this->ids[$side] as $i => $id) {
                $value = $table->getValueModel()->find($id);
                $out[$i] = $value instanceof CustomValue ? json_encode($value->value, JSON_UNESCAPED_UNICODE) : 'missing';
            }
            return $out;
        };
        $saved = ['json' => $snapshot('json'), 'physical' => $snapshot('physical')];
        $steps = $this->onBoth(function (string $side, CustomTable $table) use ($before) {
            // old rows (a time of the row, not its value)
            DB::table(getDBTableName($table))->update(['updated_at' => '2001-06-01 10:00:00']);
            TableRows::savePolicy($table, ['date_column' => 'updated_at', 'older_days' => 0, 'trash_days' => 30]);
            System::clearCache();
            $source = TableRows::keyOf($table);
            $preview = DataArchiver::preview($source, $before, 1, false);
            $archive = DataArchiver::archive($source, $before, intval($preview['count']), 1);
            $left = $this->fresh($table->table_name)->getValueModel()->query()->count();
            $restored = DataArchiver::restore($archive, 1);
            return "preview {$preview['count']}, deleted {$archive->deleted_count}, left $left, restored $restored";
        });
        if (is_string($steps['json']) && strpos($steps['json'], 'failed') === 0) {
            $this->referenceFailures[] = 'archive of the JSON table: ' . $steps['json'];
        } elseif ($steps['json'] !== $steps['physical']) {
            $this->bugs[] = "archive and restore: json {$steps['json']} / physical {$steps['physical']}";
        }
        $back = ['json' => $snapshot('json'), 'physical' => $snapshot('physical')];
        foreach (array_keys(self::SIDES) as $side) {
            foreach ($saved[$side] as $i => $value) {
                if ($back[$side][$i] !== $value) {
                    $this->bugs[] = "archive and restore $side row $i: before " . $this->short(strval($value), 150) . ' / after ' . $this->short(strval($back[$side][$i]), 150);
                }
            }
        }
        $this->compareValues('after the archive and its restore');
        $this->compareFilters();
        $this->assertNoDifference('the archive and its restore');
    }

    /** The trash (the delete of rows) and their restore (Trash::restore, the screen of the trash). */
    public function testTheTrashAndItsRestore(): void
    {
        $this->allTypesPair('par_tr');
        $this->saveRowsByModel();
        $trashed = array_slice($this->common(), 0, 6);
        $steps = $this->onBoth(function (string $side, CustomTable $table) use ($trashed) {
            foreach ($trashed as $i) {
                $value = $table->getValueModel()->find($this->ids[$side][$i]);
                if ($value instanceof CustomValue) {
                    $value->delete();
                }
            }
            $fresh = $this->fresh($table->table_name);
            $gone = 0;
            $inTrash = 0;
            foreach ($trashed as $i) {
                $gone += is_null($fresh->getValueModel()->find($this->ids[$side][$i])) ? 1 : 0;
                $value = $fresh->getValueModel($this->ids[$side][$i], true);
                $inTrash += ($value instanceof CustomValue && $value->trashed()) ? 1 : 0;
            }
            $listed = $this->indexes($side, $fresh->getValueModel()->query()->pluck('id')->all());
            sort($listed);
            $error = Trash::restore(array_map(function ($i) use ($fresh, $side) {
                return [$fresh, $this->ids[$side][$i]];
            }, $trashed));
            return "gone $gone, in the trash $inTrash, listed [" . implode(',', $listed) . '], restore: ' . ($error ?? 'done');
        });
        if (is_string($steps['json']) && strpos($steps['json'], 'failed') === 0) {
            $this->referenceFailures[] = 'trash of the JSON table: ' . $steps['json'];
        } elseif ($steps['json'] !== $steps['physical']) {
            $this->bugs[] = "trash and restore: json {$steps['json']} / physical {$steps['physical']}";
        }
        $this->compareValues('after the trash and its restore');
        $this->compareSearch();
        $this->assertNoDifference('the trash and its restore');
    }

    /**
     * The relations 1:n and n:n (a parent and a child of the same storage, JSON and typed side by side): the
     * children of a parent, the search of the children of a parent, a view of the children, the delete of a parent.
     */
    public function testTheRelationsOneToManyAndManyToMany(): void
    {
        $columns = [
            ['c_text', ColumnType::TEXT, ['index_enabled' => '1', 'freeword_search' => '1']],
            ['c_integer', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['c_decimal', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => '8']],
            ['c_date', ColumnType::DATE, ['index_enabled' => '1']],
        ];
        $values = StorageParityValues::rows([
            'c_text' => StorageParityValues::texts(),
            'c_integer' => StorageParityValues::integers(),
            'c_decimal' => StorageParityValues::decimals(),
            'c_date' => StorageParityValues::dates(),
        ]);
        foreach ([RelationType::ONE_TO_MANY => '1n', RelationType::MANY_TO_MANY => 'nn'] as $relationType => $label) {
            // the parents
            $this->createPair('par_p' . $label, $columns);
            $parents = $this->names;
            $parentIds = [];
            foreach (array_keys(self::SIDES) as $side) {
                for ($p = 0; $p < 3; $p++) {
                    $model = $this->sideTable($side)->getValueModel();
                    $model->setValue(['c_text' => "parent $p", 'c_integer' => strval($p)])->save();
                    $parentIds[$side][$p] = intval($model->id);
                }
            }
            // the children: row i belongs to parent i % 3 (n:n: also to parent (i + 1) % 3)
            $this->createPair('par_c' . $label, $columns);
            $relations = [];
            foreach (array_keys(self::SIDES) as $side) {
                $relations[$side] = CustomRelation::create(['parent_custom_table_id' => $this->fresh($parents[$side])->id,
                    'child_custom_table_id' => $this->sideTable($side)->id, 'relation_type' => $relationType]);
            }
            $this->rows = $values;
            foreach ($this->rows as $i => $row) {
                $outcome = [];
                foreach (array_keys(self::SIDES) as $side) {
                    try {
                        $model = $this->sideTable($side)->getValueModel();
                        if ($relationType === RelationType::ONE_TO_MANY) {
                            $model->parent_id = $parentIds[$side][$i % 3];
                            $model->parent_type = $parents[$side];
                        }
                        $model->setValue($row);
                        $model->save();
                        $this->ids[$side][$i] = intval($model->id);
                        if ($relationType === RelationType::MANY_TO_MANY) {
                            $pivot = CustomRelation::getRelationNamebyTables($this->fresh($parents[$side]), $this->sideTable($side));
                            foreach ([$i % 3, ($i + 1) % 3] as $p) {
                                DB::table($pivot)->insert(['parent_id' => $parentIds[$side][$p], 'child_id' => $model->id]);
                            }
                        }
                        $outcome[$side] = 'saved';
                    } catch (\Throwable $ex) {
                        $outcome[$side] = 'refused: ' . $this->scrub($ex->getMessage());
                    }
                }
                $this->compareOutcome("$label child save row $i", $outcome, $row);
            }
            $this->readStored();
            $this->compareValues("$label children");

            for ($p = 0; $p < 3; $p++) {
                // the children of the parent
                $children = $this->onBoth(function (string $side, CustomTable $table) use ($parents, $parentIds, $p, $relations) {
                    $parent = $this->fresh($parents[$side])->getValueModel()->find($parentIds[$side][$p]);
                    $this->assertInstanceOf(CustomValue::class, $parent);
                    $ids = [];
                    foreach ((is_iterable($found = $parent->getChildrenValues($relations[$side])) ? $found : []) as $child) {
                        $ids[] = $child instanceof CustomValue ? $child->id : 0;
                    }
                    return $this->indexes($side, $ids);
                });
                $this->sameRows("$label children of parent $p", $children['json'], $children['physical'], null);
                // the search of the children of the parent
                $searched = $this->onBoth(function (string $side, CustomTable $table) use ($parents, $parentIds, $p, $relationType) {
                    $options = ['maxCount' => 1000];
                    $found = $this->fresh($parents[$side])->searchRelationValue($relationType === RelationType::ONE_TO_MANY ? SearchType::ONE_TO_MANY : SearchType::MANY_TO_MANY,
                        $parentIds[$side][$p], $table, $options);
                    $ids = [];
                    foreach ((is_iterable($found) ? $found : []) as $child) {
                        $ids[] = $child instanceof CustomValue ? $child->id : 0;
                    }
                    return $this->indexes($side, $ids);
                });
                $this->sameRows("$label relation search of parent $p", $searched['json'], $searched['physical'], null);
            }
            $this->compareSorts();
            $this->compareFilters();

            // the delete of a parent: its children (1:n) go to the trash with it; n:n: they stay
            $deleted = $this->onBoth(function (string $side, CustomTable $table) use ($parents, $parentIds) {
                $parent = $this->fresh($parents[$side])->getValueModel()->find($parentIds[$side][0]);
                $this->assertInstanceOf(CustomValue::class, $parent);
                $parent->delete();
                $left = $this->indexes($side, $this->fresh($table->table_name)->getValueModel()->query()->pluck('id')->all());
                sort($left);
                return $left;
            });
            $this->sameRows("$label children left after the delete of parent 0", $deleted['json'], $deleted['physical'], null);
            $this->names = [];
            $this->ids = [];
        }
        $this->assertNoDifference('the relations');
    }

    /**
     * A table made the way a plugin makes its tables (its setup imports a template from a class of App\Plugins, with
     * NewTableStorage::SITE_DEFAULT to follow the site: typed columns; without it: JSON), the same as one of the
     * template import.
     */
    public function testATableMadeByThePathOfThePlugins(): void
    {
        require_once __DIR__ . '/../fixtures/StoragePluginProbe.php';
        config(['exment.storage_new_table_mode' => 'column']);
        $this->allTypesPair('par_plg', function (string $name, string $mode, array $template) {
            // a plugin: JSON unless it asks for the default of the site (D-7)
            \App\Plugins\ExmentStorageProbe\StoragePluginProbe::import($template, $mode === StorageMode::PHYSICAL ? NewTableStorage::SITE_DEFAULT : null);
        });
        $this->saveRowsByModel();
        $this->compareValues('plugin path');
        $this->compareSearch();
        $this->compareFilters();
        $this->compareSorts();
        $this->assertNoDifference('a table made by the path of the plugins');
    }

    /**
     * The flag "storage_column_ready" of an official plugin (its tables follow the site): not in this version yet.
     */
    public function testAPluginMarkedStorageColumnReady(): void
    {
        $found = false;
        foreach (['src/Services/Plugin/PluginInstaller.php', 'src/Services/Storage/NewTableStorage.php', 'src/Services/TemplateImportExport/TemplateImporter.php', 'src/Model/Plugin.php'] as $file) {
            $path = dirname(__DIR__, 2) . '/' . $file;
            if (is_file($path) && strpos(strval(file_get_contents($path)), 'storage_column_ready') !== false) {
                $found = true;
            }
        }
        if (!$found) {
            $this->markTestSkipped('"storage_column_ready" (the official plugins whose tables follow the site) is not in this version yet: '
                . 'testATableMadeByThePathOfThePlugins covers the path it will take (SITE_DEFAULT)');
        }
        $this->markTestIncomplete('"storage_column_ready" is in the code now: install an official plugin marked with it here and compare its tables '
            . '(the same checks as testATableMadeByThePathOfThePlugins)');
    }

    /**
     * A system table (user, organization) with typed columns, against a JSON table of the same columns: once system
     * tables get typed columns (R6 keeps them JSON in this version).
     */
    public function testASystemTableWithTypedColumns(): void
    {
        $physical = [];
        foreach ([SystemTableName::USER, SystemTableName::ORGANIZATION] as $name) {
            if (TableStorage::fresh($this->fresh($name))->mode() === StorageMode::PHYSICAL) {
                $physical[] = $name;
            }
        }
        if (count($physical) === 0) {
            $this->markTestSkipped('the system tables (user, organization) are JSON in this version (R6): this test runs once they get typed columns');
        }
        foreach ($physical as $systemName) {
            $system = $this->fresh($systemName);
            $columns = [];
            foreach ($system->custom_columns_cache as $column) {
                $options = (array)$column->options;
                unset($options['select_target_table']);
                $columns[] = [strval($column->column_name), strval($column->column_type), $options];
            }
            $suffix = substr(md5(uniqid('', true)), 0, 6);
            $mirror = 'par_sys_j_' . $suffix;
            (new TemplateImporter())->setStorageMode(StorageMode::JSON)->import($this->template($mirror, $columns));
            $this->names = ['json' => $mirror, 'physical' => $systemName];
            $this->columns = $columns;
            $this->ids = ['json' => [], 'physical' => []];
            $this->rows = [];
            $texts = StorageParityValues::texts();
            foreach (array_keys($texts) as $i) {
                $row = [];
                foreach ($columns as [$column, $type]) {
                    $row[$column] = $type === ColumnType::EMAIL ? "parity{$i}_{$suffix}@example.com" : (in_array($type, [ColumnType::TEXT, ColumnType::TEXTAREA], true)
                        ? (is_null($texts[$i]) || $texts[$i] === '' ? "parity {$i} {$suffix}" : $texts[$i] . " {$i} {$suffix}") : null);
                }
                $this->rows[$i] = $row;
            }
            $this->saveRowsByModel();
            // only the rows of the fixture: the system table has its own rows too
            $this->compareValues("system table $systemName");
            $this->compareSearch();
            $this->compareSorts();
        }
        $this->assertNoDifference('a system table');
    }

    /** What a row of a side holds in a column, as saved (not the text of the screen). */
    private function rawOf(string $side, int $i, string $column): mixed
    {
        $value = $this->sideTable($side)->getValueModel()->find($this->ids[$side][$i]);
        return $value instanceof CustomValue ? array_get((array)$value->value, $column) : 'missing';
    }

    /**
     * Decided (CellConverter::decimalCanonical, PhysicalQueryRouting L5): "-0" in a number column of a typed table is
     * the number 0, so the filter "= 0" finds it (the JSON table may not: it compares the text); its value is read
     * back as it was saved.
     */
    public function testMinusZeroIsZeroInATypedColumn(): void
    {
        $this->createPair('par_m0', [
            ['n', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['d', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => '2']],
        ]);
        $this->rows = [['n' => '-0', 'd' => '-0'], ['n' => '0', 'd' => '0'], ['n' => '1', 'd' => '1']];
        $this->saveRowsByModel();
        $this->assertSame([0, 1, 2], $this->common(), 'saved on both');
        $physical = $this->sideTable('physical');
        foreach (['n', 'd'] as $column) {
            $this->assertSame([0, 1], $this->sorted($this->runView('physical', $physical, $column, FilterOption::EQ, '0', null)), "$column = 0 finds -0 and 0");
            $this->assertSame($this->rawOf('json', 0, $column), $this->rawOf('physical', 0, $column), "$column: read back as saved");
        }
    }

    /**
     * Decided (L5, CellConverter): a value the typed column cannot hold (text in a number, a date that does not
     * exist, more integer digits than DECIMAL(22,8)) is saved: read back as it was (value_original), NULL in its typed
     * column, so the filters of the typed column do not find it; the empty check stays on the JSON (D-3, NULL_CHECK).
     */
    public function testAValueTheTypedColumnCannotHoldIsReadBackAsSaved(): void
    {
        $this->createPair('par_l5', [
            ['n', ColumnType::INTEGER, ['index_enabled' => '1']],
            ['d', ColumnType::DECIMAL, ['index_enabled' => '1', 'decimal_digit' => '8']],
            ['dt', ColumnType::DATE, ['index_enabled' => '1']],
        ]);
        $this->rows = [['n' => 'abc', 'd' => '123456789012345.5', 'dt' => '2026-02-30'], ['n' => '5', 'd' => '1.5', 'dt' => '2026-12-18']];
        $this->saveRowsByModel();
        $this->assertSame([0, 1], $this->common(), 'saved on both');
        $physical = $this->sideTable('physical');
        $filters = ['n' => [FilterOption::NUMBER_GT, '0'], 'd' => [FilterOption::NUMBER_GT, '0'], 'dt' => [FilterOption::DAY_ON_OR_AFTER, '2000-01-01']];
        $held = 0;
        foreach ($filters as $name => [$option, $text]) {
            $raw = $this->rawOf('physical', 0, $name);
            $this->assertSame($this->rawOf('json', 0, $name), $raw, "$name: read back as saved");
            $column = CustomColumn::getEloquent($name, $physical);
            if (!is_null($raw) && is_null(CellConverter::convert($column, $raw)->typed())) {
                // NULL in its typed column: the filter of the typed column does not find it
                $held++;
                $this->assertSame([1], $this->sorted($this->runView('physical', $physical, $name, $option, $text, null)), "$name: the filter does not find " . json_encode($raw));
            }
        }
        $this->assertGreaterThan(0, $held, 'a value its typed column cannot hold (123456789012345.5 has 15 integer digits)');
        // the empty check: as the JSON table
        foreach (['n' => FilterOption::NOT_NULL, 'd' => FilterOption::NOT_NULL, 'dt' => FilterOption::DAY_NOT_NULL] as $name => $option) {
            $this->assertSame($this->sorted($this->runView('json', $this->sideTable('json'), $name, $option, null, null)),
                $this->sorted($this->runView('physical', $physical, $name, $option, null, null)), "$name: not empty, as the JSON table says");
        }
    }

    /**
     * A search value its typed column cannot hold finds what it finds on the JSON table: a time column (its filter is
     * a free text) compared with "0" or a text must not find the rows of 00:00:00 (the database casts the text to
     * 00:00:00 when the filter reads the typed column), and "is not" must not leave them out; a day filter with a date
     * that does not exist or a text, as the JSON table. Fails until the filter of a typed column checks its search
     * value (the product fix is a separate pull request).
     */
    public function testASearchValueTheTypedColumnCannotHoldFindsWhatTheJsonFinds(): void
    {
        $this->createPair('par_sv', [
            ['tm', ColumnType::TIME, []],
            ['dt', ColumnType::DATE, []],
            ['dtm', ColumnType::DATETIME, []],
        ]);
        $this->rows = [
            ['tm' => '00:00:00', 'dt' => '2026-02-28', 'dtm' => '2026-02-28 00:00:00'],
            ['tm' => '12:34:56', 'dt' => '2026-03-02', 'dtm' => '2026-03-02 12:00:00'],
            ['tm' => null, 'dt' => null, 'dtm' => null],
        ];
        $this->saveRowsByModel();
        $this->assertSame([0, 1, 2], $this->common(), 'saved on both');
        $json = $this->sideTable('json');
        $physical = $this->sideTable('physical');
        $cases = [
            ['tm', FilterOption::EQ, '0'], ['tm', FilterOption::EQ, 'not-a-time'], ['tm', FilterOption::EQ, '25:00:00'],
            ['tm', FilterOption::NE, '0'], ['tm', FilterOption::NE, 'not-a-time'],
            ['dt', FilterOption::DAY_ON, '2026-02-30'], ['dt', FilterOption::DAY_ON, 'x'], ['dt', FilterOption::DAY_ON_OR_AFTER, 'x'],
            ['dtm', FilterOption::DAY_ON, '2026-02-30'], ['dtm', FilterOption::DAY_ON_OR_BEFORE, 'x'],
        ];
        $differences = [];
        foreach ($cases as [$column, $option, $text]) {
            try {
                $a = $this->sorted($this->runView('json', $json, $column, $option, $text, null));
            } catch (\Throwable $ex) {
                $a = 'failed: ' . $this->scrub($ex->getMessage());
            }
            try {
                $b = $this->sorted($this->runView('physical', $physical, $column, $option, $text, null));
            } catch (\Throwable $ex) {
                $b = 'failed: ' . $this->scrub($ex->getMessage());
            }
            if ($a !== $b) {
                $differences[] = "$column $option '$text': json " . $this->listText($a) . ' / physical ' . $this->listText($b);
            }
        }
        $this->assertSame([], $differences, 'a search value the typed column cannot hold');
    }

    /**
     * @param array<int, int> $rows
     * @return array<int, int>
     */
    private function sorted(array $rows): array
    {
        sort($rows);
        return $rows;
    }
}
