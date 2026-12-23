<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Providers\Import\ImportParentLookup;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A value that names a record (the key of the parent or of a row of another table in an import, findKeys of the API, the
 * key of an update, CustomTable::findValue) finds the record whose stored text it is, the same on the three kinds of
 * tables: JSON ('json'), typed columns with the JSON copy ('copy') and typed columns only ('only').
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class StorageKeyLookupTest extends ApiTestBase
{
    use TablesOfEveryStorage;

    /** name => [ki, kd, kc, kdt, kt] */
    private const ROWS = [
        'P10' => ['10', '10', '10', '2026-01-10', '10:00:00'],
        'P0' => ['0', '0', '0', '2026-01-01', '00:00:00'],
        'P12' => ['12', '12.5', '12.5', '2026-01-12', '12:30:00'],
    ];
    private const KEYS = ['ki', 'kd', 'kc', 'kdt', 'kt'];

    /** @var array<int, string> id => name */
    private array $nameOf = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    /**
     * [column, the text given, the record found (null: none)] - 7.3.20 and the JSON tables of 8.0 give these.
     *
     * @return array<int, array{0: string, 1: string, 2: string|null}>
     */
    private static function cases(): array
    {
        $cases = [];
        foreach (['ki', 'kd', 'kc'] as $column) {
            foreach (['10' => 'P10', '0' => 'P0', '10 ' => 'P10', '10A' => null, 'abc' => null, '1,000' => null, '010' => null, '１０' => null, '+10' => null, '10.0' => null, '1e1' => null, '-0' => null, '[]' => null, '99999999999999999999' => null] as $value => $name) {
                $cases[] = [$column, strval($value), $name];
            }
        }
        foreach (['kd', 'kc'] as $column) {
            foreach (['12.5' => 'P12', '12.50' => null, '12.50000000' => null, '12' => null, '12.' => null] as $value => $name) {
                $cases[] = [$column, strval($value), $name];
            }
        }
        foreach (['2026-01-10' => 'P10', '2026-01-10x' => null, 'abc' => null, '2026/01/10' => null, '20260110' => null, '0' => null, '2026-01-10 00:00:00' => null, '2026-02-30' => null] as $value => $name) {
            $cases[] = ['kdt', strval($value), $name];
        }
        foreach (['00:00:00' => 'P0', '0' => null, 'x' => null, '10:00' => null] as $value => $name) {
            $cases[] = ['kt', strval($value), $name];
        }
        return $cases;
    }

    private function parentTable(string $kind, string $index = '1'): CustomTable
    {
        $options = $index === '1' ? ['index_enabled' => '1'] : [];
        $table = $this->makeTable($kind, 'hyb_klp_', [
            ['nm', ColumnType::TEXT, []],
            ['ki', ColumnType::INTEGER, $options],
            ['kd', ColumnType::DECIMAL, $options + ['decimal_digit' => '2']],
            ['kc', ColumnType::CURRENCY, $options + ['decimal_digit' => '2', 'currency_symbol' => 'USD']],
            ['kdt', ColumnType::DATE, $options],
            ['kt', ColumnType::TIME, $options],
        ]);
        $this->nameOf = [];
        foreach (self::ROWS as $name => $row) {
            $model = $table->getValueModel();
            $model->setValue(['nm' => $name] + array_combine(self::KEYS, $row))->save();
            $this->nameOf[intval($model->id)] = $name;
        }
        return $this->fresh($table->table_name);
    }

    /** @param mixed $id */
    private function rowName($id): ?string
    {
        return is_null($id) ? null : ($this->nameOf[intval($id)] ?? "id $id");
    }

    /** the parent of a row of an import */
    #[DataProvider('kinds')]
    public function testTheParentOfAnImport(string $kind): void
    {
        $parent = $this->parentTable($kind);
        $child = $this->makeTable($kind, 'hyb_klc_', [['title', ColumnType::TEXT, []]]);
        CustomRelation::create([
            'parent_custom_table_id' => $parent->id,
            'child_custom_table_id' => $child->id,
            'relation_type' => RelationType::ONE_TO_MANY,
        ]);
        $db = getDBTableName($child);
        $wrong = [];
        $import = function (string $column, array $values) use ($parent, $child, $db): array {
            $child = $this->fresh($child->table_name);
            $sheet = [['id', 'suuid', 'parent_id', 'parent_type', 'value.title'], ['ID', 'suuid', 'parent', 'parent type', 'title']];
            foreach ($values as $value) {
                $sheet[] = ['', '', $value, $parent->table_name, 'a'];
            }
            $result = (new CustomTableAction(['custom_table' => $child]))->import([
                $child->table_name => $sheet,
                Define::SETTING_SHEET_NAME => [['table_name', 'column_name', 'target_column_name'], ['table', 'column', 'target'], [$child->table_name, 'parent_id', $column]],
            ]);
            $linked = array_map(fn ($id) => $this->rowName($id), DB::table($db)->orderBy('id')->pluck('parent_id')->all());
            DB::table($db)->delete();
            return [is_array($result) && ($result['result'] ?? false) === true, $linked];
        };
        foreach (self::cases() as [$column, $value, $name]) {
            try {
                $found = $import($column, [$value]);
            } catch (\Throwable $ex) {
                $found = get_class($ex) . ': ' . mb_substr($ex->getMessage(), 0, 100);
            }
            if ($found !== ($name === null ? [false, []] : [true, [$name]])) {
                $wrong[] = "$column '$value': " . json_encode($found, JSON_UNESCAPED_UNICODE);
            }
        }
        // a value that names no record stops the whole file; good ones are linked together
        $this->assertSame([false, []], $import('ki', ['10', '10A']));
        $this->assertSame([true, ['P0', 'P12', 'P0']], $import('ki', ['0', '12', '0']));
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /** the parents of an import are read together: one query, not one for each row */
    #[DataProvider('kinds')]
    public function testTheParentsOfAnImportAreReadTogether(string $kind): void
    {
        $parent = $this->parentTable($kind);
        $values = ['10', '10A', 'abc', '0', '12', '1,000', '010', '１０', '10 '];
        $rows = [];
        for ($i = 0; $i < 300; $i++) {
            $rows[] = ['parent_id' => $values[$i % count($values)], 'parent_type' => $parent->table_name];
        }
        $lookup = new ImportParentLookup($rows);
        $found = [];
        DB::flushQueryLog();
        DB::enableQueryLog();
        foreach ($rows as $row) {
            $result = $lookup->resolve($parent, 'ki', $row['parent_id']);
            $this->assertNotNull($result);
            $found['v' . $row['parent_id']] = $result['found'] ? $this->rowName($result['id'] ?? 0) : null;
        }
        // the reads of the rows (the list of the columns of the table is read once, and kept)
        $log = array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], getDBTableName($parent)) && !str_contains($query['query'], 'information_schema'));
        DB::disableQueryLog();
        $this->assertCount(1, $log);
        $this->assertSame(['v10' => 'P10', 'v10A' => null, 'vabc' => null, 'v0' => 'P0', 'v12' => 'P12', 'v1,000' => null, 'v010' => null, 'v１０' => null, 'v10 ' => 'P10'], $found);
    }

    /** findKeys of the API (create and update) and the key of a select column in an import */
    #[DataProvider('kinds')]
    public function testTheKeyOfASelectColumn(string $kind): void
    {
        $target = $this->parentTable($kind);
        $table = $this->makeTable($kind, 'hyb_kls_', [['ref', ColumnType::SELECT_TABLE, ['index_enabled' => '1', 'select_target_table_name' => $target->table_name]]]);
        $db = getDBTableName($table);
        $item = $this->column($table, 'ref')->column_item;
        $this->assertInstanceOf(\Exceedone\Exment\ColumnItems\CustomColumns\SelectTable::class, $item);
        $wrong = [];
        foreach (self::cases() as [$column, $value, $name]) {
            try {
                $result = $item->getImportValue($value, ['target_column_name' => $column]);
                $found = $result['result'] ? $this->rowName($result['value']) : null;
            } catch (\Throwable $ex) {
                $found = get_class($ex);
            }
            if ($found !== $name) {
                $wrong[] = "findKeys $column '$value': " . json_encode($found);
            }
            // the list an import makes of its file: the value as it is written in the file
            System::clearRequestSession();
            try {
                $list = $item->getKeyAndIdList([['value' => ['ref' => $value]]], $column);
                $found = $this->rowName(array_get($list, rtrim($value, ' ')));
            } catch (\Throwable $ex) {
                $found = get_class($ex);
            }
            if ($found !== $name && $value !== '0') {
                $wrong[] = "list $column '$value': " . json_encode($found);
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));

        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);
        $headers = ['Authorization' => "Bearer $token"];
        $url = exment_api_urls('api', 'data', $table->table_name);
        $id = null;
        foreach ([['ki', '10', 'P10'], ['ki', '10A', null], ['ki', '１０', null], ['kd', '12.5', 'P12'], ['kdt', 'abc', null], ['kdt', '2026/01/10', null]] as [$column, $value, $name]) {
            $before = DB::table($db)->count();
            $response = $this->withHeaders($headers)->postJson($url, ['value' => ['ref' => $value], 'findKeys' => ['ref' => $column]]);
            $this->assertSame($name === null ? 400 : 201, $response->baseResponse->getStatusCode(), "create $column '$value'");
            $this->assertSame($before + ($name === null ? 0 : 1), DB::table($db)->count());
            if ($response->baseResponse->getStatusCode() === 201) {
                $id = DB::table($db)->max('id');
                $this->assertSame($name, $this->rowName(array_get($this->fresh($table->table_name)->getValueModel($id)->value, 'ref')));
            }
        }
        $response = $this->withHeaders($headers)->putJson("$url/$id", ['value' => ['ref' => '10A'], 'findKeys' => ['ref' => 'ki']]);
        $this->assertSame(400, $response->baseResponse->getStatusCode());
        $this->assertSame('P12', $this->rowName(array_get($this->fresh($table->table_name)->getValueModel($id)->value, 'ref')), 'the record is as it was');
    }

    /** findValue, and the records an import updates by a key */
    #[DataProvider('kinds')]
    public function testTheRecordOfAValue(string $kind): void
    {
        foreach (['1', '0'] as $index) {
            $table = $this->parentTable($kind, $index);
            $wrong = [];
            foreach (self::cases() as [$column, $value, $name]) {
                try {
                    $found = $table->findValue($column, $value);
                    $found = $found instanceof CustomValue ? $this->rowName($found->id) : null;
                } catch (\Throwable $ex) {
                    $found = get_class($ex);
                }
                if ($found !== $name) {
                    $wrong[] = "findValue $column '$value': " . json_encode($found);
                }
                try {
                    $matched = $table->getMatchedCustomValues([$value], "value.$column")[$value] ?? null;
                    $found = $matched instanceof CustomValue ? $this->rowName($matched->id) : null;
                } catch (\Throwable $ex) {
                    $found = get_class($ex);
                }
                // (an empty value - 0 too - is left out, and the text is the one of the file with its spaces, as in 7.3.
                // A date or a time in another form is the one a save stores: an import with it as its key updates the
                // record, and does not make a second one of the same day; as from 7.3.22)
                $dates = ['2026/01/10' => 'P10', '20260110' => 'P10', '2026-01-10 00:00:00' => 'P10', '10:00' => 'P10'];
                $matchedName = in_array($column, ['kdt', 'kt'], true) ? ($dates[$value] ?? $name) : $name;
                if ($found !== ($value === '0' || $value === '10 ' ? null : $matchedName)) {
                    $wrong[] = "getMatchedCustomValues $column '$value': " . json_encode($found);
                }
            }
            $this->assertSame([], $wrong, "index $index\n" . implode("\n", $wrong));
        }
    }

    /** a decimal typed with zeros at its end is stored without them; a text stored with them (a plugin) is found by it */
    #[DataProvider('kinds')]
    public function testADecimalWithZerosAtItsEnd(string $kind): void
    {
        $table = $this->parentTable($kind);
        $model = $table->getValueModel();
        $model->setValue(['nm' => 'typed', 'kd' => '77.00', 'kc' => '7.50'])->save();
        $id = intval($model->id);
        $value = $this->fresh($table->table_name)->getValueModel($id)->value;
        $this->assertSame(['77', '7.5'], [strval($value['kd']), strval($value['kc'])]);
        $find = fn (string $column, string $text): ?int => ($found = $this->fresh($table->table_name)->findValue($column, $text)) === null ? null : intval($found->id);
        $this->assertSame([$id, null, $id, null], [$find('kd', '77'), $find('kd', '77.00'), $find('kc', '7.5'), $find('kc', '7.50')]);

        // written around the save of the column, as it is: "10.00" in the JSON, and in value_original of a typed table
        $db = getDBTableName($table);
        if ($kind === 'json') {
            DB::table($db)->where('id', $id)->update(['value->kd' => '88.00']);
        } else {
            $pcol = 'pcol_' . $this->column($table, 'kd')->suuid;
            DB::table($db)->where('id', $id)->update([$pcol => '88', 'value_original' => json_encode(['kd' => '88.00'])] + ($kind === 'copy' ? ['value->kd' => '88.00'] : []));
        }
        $this->assertSame([$id, null], [$find('kd', '88.00'), $find('kd', '88')]);
        $this->assertSame('88.00', strval($this->fresh($table->table_name)->getValueModel($id)->value['kd']), 'what an export writes');
    }

    /** a number that was saved in another form keeps its text, and is found by that text */
    public function testTheStoredTextOfAValueSavedInAnotherForm(): void
    {
        $table = $this->parentTable('only');
        $db = getDBTableName($table);
        $key = $this->column($table, 'ki')->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_LOOKUP);
        $this->assertStringStartsWith('pcol_', $key);
        $id = array_search('P12', $this->nameOf, true);
        // as a save of the text "0012" (a plugin that writes the value itself) stores it
        DB::table($db)->where('id', $id)->update(['value_original' => json_encode(['ki' => '0012'])]);
        $find = fn (string $value) => $this->rowName($table->findValue('ki', $value)?->id);
        $this->assertSame('P12', $find('0012'));
        $this->assertNull($find('12'));
        $lookup = new ImportParentLookup([['parent_id' => '0012', 'parent_type' => $table->table_name], ['parent_id' => '12', 'parent_type' => $table->table_name]]);
        $this->assertTrue($lookup->resolve($table, 'ki', '0012')['found'] ?? null);
        $this->assertFalse($lookup->resolve($table, 'ki', '12')['found'] ?? null);

        // a text the column cannot hold (a plugin wrote a date in another form): kept, and found by the same text
        $date = $this->column($table, 'kdt')->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_LOOKUP);
        DB::table($db)->where('id', $id)->update([$date => null, 'value_original' => json_encode(['kdt' => '2026/01/12'])]);
        $this->assertSame('P12', $this->rowName($table->findValue('kdt', '2026/01/12')?->id));
        $this->assertNull($table->findValue('kdt', '2026/01/13'));
        $this->assertNull($table->findValue('kdt', '2026-01-12'));
        $lookup = new ImportParentLookup(array_map(fn ($text) => ['parent_id' => $text, 'parent_type' => $table->table_name], ['2026/01/12', 'abc', '2026-01-10']));
        $this->assertSame([true, false, true], array_map(fn ($text) => $lookup->resolve($table, 'kdt', $text)['found'] ?? null, ['2026/01/12', 'abc', '2026-01-10']));

        // numbers of more than 15 digits are not mixed up
        $kd = $this->column($table, 'kd')->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_LOOKUP);
        DB::table($db)->where('id', $id)->update([$kd => '12345678901234.12345678', 'value_original' => null]);
        $this->assertSame('P12', $this->rowName($table->findValue('kd', '12345678901234.12345678')?->id));
        $this->assertNull($table->findValue('kd', '12345678901234.12345677'));

        // a number of the JSON of the API is compared as a number
        $this->assertSame('P10', $this->rowName($table->findValue('ki', 10)?->id));
        $this->assertSame('P0', $this->rowName($table->findValue('kd', 0)?->id));

        // the index of the column is used
        $sql = \Exceedone\Exment\Services\Storage\KeyLookup::where(DB::table($db), $this->column($table, 'ki'), $key, '10')->toRawSql();
        $keys = array_map(fn ($row) => ((array)$row)['possible_keys'] ?? null, DB::select('explain ' . $sql));
        $this->assertStringContainsString('pcol_', strval($keys[0] ?? ''), $sql);
    }

    /**
     * A record saved with a date in another form (2026/01/12, by a plugin) is named by that text, not by 2026-01-12, as in
     * 7.3 - also one of a release candidate of 8.0, whose typed column is NULL: an import that does not find its key
     * makes a second record.
     */
    #[DataProvider('kinds')]
    public function testADateSavedInAnotherForm(string $kind): void
    {
        foreach (['1', '0'] as $index) {
            $table = $this->parentTable($kind, $index);
            $db = getDBTableName($table);
            $id = intval(array_search('P12', $this->nameOf, true));
            $pcol = $kind === 'json' ? null : 'pcol_' . $this->column($table, 'kdt')->suuid;
            foreach ($pcol === null ? ['saved'] : ['saved', 'of a release candidate'] as $how) {
                DB::table($db)->where('id', $id)->update(['value' => json_encode(['nm' => 'P12', 'ki' => '12', 'kd' => '12.5', 'kc' => '12.5', 'kdt' => '2026/01/12', 'kt' => '12:30:00'])]);
                if ($pcol !== null) {
                    $row = (array)DB::table($db)->where('id', $id)->first();
                    $this->assertSame(['2026-01-12', ['kdt' => '2026/01/12']], [$row[$pcol], json_decode($row['value_original'], true)]);
                    if ($how !== 'saved') {
                        DB::table($db)->where('id', $id)->update([$pcol => null]);
                    }
                }
                // another record of the same day, in the usual form
                $other = $table->getValueModel();
                $other->setValue(['nm' => 'other', 'kdt' => '2026-01-12'])->save();
                $this->nameOf[intval($other->id)] = 'other';

                $names = ['2026/01/12' => 'P12', '2026/01/12 ' => 'P12', '2026-01-12' => 'other', '2026/1/12' => null, '2026/01/13' => null, '2026-01-10' => 'P10', '2026/01/10' => null];
                $texts = array_map('strval', array_keys($names));
                $label = "$kind, index $index, $how";
                $fresh = fn () => $this->fresh($table->table_name);
                $this->assertSame($names, array_combine($texts, array_map(fn ($text) => $this->rowName($fresh()->findValue('kdt', $text)?->id), $texts)), "findValue: $label");
                $lookup = new ImportParentLookup(array_map(fn ($text) => ['parent_id' => $text, 'parent_type' => $table->table_name], $texts));
                $this->assertSame($names, array_combine($texts, array_map(function ($text) use ($lookup, $table) {
                    $found = $lookup->resolve($table, 'kdt', $text);
                    return ($found['found'] ?? false) ? $this->rowName($found['id'] ?? null) : null;
                }, $texts)), "the parents of an import: $label");
                $matched = $fresh()->getMatchedCustomValues(array_map('trim', $texts), 'value.kdt');
                unset($names['2026/01/12 ']);
                // no record with that text: the one of the day (as from 7.3.22)
                $names = array_merge($names, ['2026/1/12' => 'other', '2026/01/10' => 'P10']);
                $this->assertSame($names, array_combine(array_keys($names), array_map(fn ($text) => $this->rowName(($matched[$text] ?? null)?->id), array_keys($names))), "the records an import updates: $label");

                // an import with the date as its key changes the record, and makes none
                $before = DB::table($db)->count();
                $sheet = [['id', 'suuid', 'value.nm', 'value.kdt'], ['ID', 'suuid', 'nm', 'kdt'], ['', '', 'P12 again', '2026/01/12']];
                (new CustomTableAction(['custom_table' => $fresh(), 'primary_key' => 'value.kdt']))->import([$table->table_name => $sheet]);
                $this->assertSame($before, DB::table($db)->count(), "a second record: $label");
                $this->assertSame('P12 again', $fresh()->getValueModel($id)->value['nm'], $label);
                DB::table($db)->where('id', $other->id)->delete();
            }
        }
    }

    /** The day of a record in another form in a file: the record is changed, and a column without duplicates refuses it. */
    #[DataProvider('kinds')]
    public function testADateOfAFileInAnotherForm(string $kind): void
    {
        $table = $this->parentTable($kind);
        $db = getDBTableName($table);
        $import = function (array $dates, string $key) use ($table): bool {
            $sheet = [['id', 'suuid', 'value.nm', 'value.kdt'], ['ID', 'suuid', 'nm', 'kdt']];
            foreach ($dates as $date) {
                $sheet[] = ['', '', 'of the file', $date];
            }
            $result = (new CustomTableAction(['custom_table' => $this->fresh($table->table_name), 'primary_key' => $key]))->import([$table->table_name => $sheet]);
            return is_array($result) && ($result['result'] ?? false) === true;
        };
        foreach (['0', '1'] as $unique) {
            $this->column($table, 'kdt')->setOption('unique', $unique)->save();
            foreach (['2026/01/12', '2026-1-12', '20260112'] as $date) {
                DB::table($db)->where('id', '>', 3)->delete();
                $this->assertTrue($import([$date], 'value.kdt'), "$kind $unique $date");
                $this->assertSame(3, DB::table($db)->count(), "a second record: $kind $unique $date");
                $changed = $this->fresh($table->table_name)->getValueModel(intval(array_search('P12', $this->nameOf, true)));
                $this->assertSame(['of the file', '2026-01-12'], [$changed->value['nm'], $changed->value['kdt']]);
                // without the key
                $this->assertSame($unique === '0', $import([$date], 'id'), "$kind $unique $date");
                $this->assertSame($unique === '0' ? 4 : 3, DB::table($db)->count());
                $errors = $this->fresh($table->table_name)->validatorUniques(['value' => ['kdt' => $date]]);
                $this->assertCount(intval($unique), $errors, "$kind $date");
            }
        }
        // two rows of one file
        $this->assertFalse($import(['2027/02/12', '2027-02-12'], 'id'), $kind);
        $this->assertFalse($import(['20270212', '2027-02-12'], 'id'), $kind);
        $this->assertTrue($import(['2027/02/12', '2027-02-13', '2027/2/14'], 'id'), $kind);
    }
}
