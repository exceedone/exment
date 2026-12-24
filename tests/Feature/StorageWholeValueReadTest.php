<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * `value` read by a plugin with DB::table() is whole on a table without the JSON copy (WholeValueRead): a plugin of
 * Exment 7 that reads it, changes a key and writes it back, copies a row, or decodes a list does the same on the three
 * kinds of tables. The code of Exment, and a query of a model, read what is stored.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageWholeValueReadTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    /** @var array<string, string>|null */
    private static $names;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync', 'exment.storage_value_path' => true]);
    }

    /** @return array<string, CustomTable> json, copy, only: with the same two rows */
    private function tables(): array
    {
        if (self::$names === null) {
            self::$names = [];
            foreach (['json', 'copy', 'only'] as $kind) {
                $name = 'hyb_wv_' . $kind . '_' . strtolower(\Illuminate\Support\Str::random(6));
                $table = $this->newTable($name, [
                    ['code', ColumnType::TEXT, []], ['qty', ColumnType::INTEGER, []], ['price', ColumnType::DECIMAL, []], ['day', ColumnType::DATE, []],
                    ['sel', ColumnType::SELECT, ['select_item' => "a\nb"]], ['tags', ColumnType::SELECT, ['select_item' => "a\nb", 'multiple_enabled' => '1']], ['empty', ColumnType::TEXT, []],
                ]);
                if ($kind !== 'json') {
                    $this->toPhysicalRead($table);
                }
                if ($kind === 'only') {
                    DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
                }
                self::$names[$kind] = $name;
            }
        }
        $this->isolatedStorageSetUp();
        System::clearCache();
        $tables = array_map(fn ($name) => CustomTable::getEloquent($name), self::$names);
        foreach ($tables as $table) {
            DB::table(getDBTableName($table))->delete();
            foreach ([['code' => '東京/1', 'qty' => '3', 'price' => '1.5', 'day' => '2026-01-02', 'sel' => 'a', 'tags' => ['a', 'b']], ['code' => 'B "q" \\ 日😀', 'qty' => '007', 'price' => 2, 'day' => '2026/1/2', 'sel' => ['x' => 1]]] as $i => $value) {
                DB::table(getDBTableName($table))->insert(['id' => $i + 1, 'suuid' => 'wv' . $i, 'value' => json_encode($value)]);
            }
            DB::table(getDBTableName($table))->insert([['id' => 3, 'suuid' => 'wv3', 'value' => '{}'], ['id' => 4, 'suuid' => 'wv4', 'value' => null]]);
        }
        return $tables;
    }

    /** Runs $body in a class of a plugin, with $db the name of the value table. */
    private function asPlugin(string $body, string $db): mixed
    {
        static $count = 0;
        $name = 'ZzWhole' . (++$count);
        $file = storage_path("app/zz_$name.php");
        file_put_contents($file, "<?php\nnamespace App\\Plugins\\$name;\nclass Plugin\n{\n    public function run(string \$db)\n    {\n        $body\n    }\n}\n");
        require $file;
        unlink($file);
        $class = "App\\Plugins\\$name\\Plugin";
        /** @var callable(string): mixed $run */
        $run = [new $class(), 'run'];
        return $run($db);
    }

    /** @return array<int, array<string, mixed>> */
    private function shown(CustomTable $table): array
    {
        $out = [];
        foreach ($table->getValueModel()->query()->orderBy('id')->get() as $row) {
            $value = array_filter((array)$row->value, fn ($v) => $v !== null);
            ksort($value);
            $out[$row->id] = $value;
        }
        return $out;
    }

    public function testEveryReadGivesTheWholeValue(): void
    {
        $decode = '$d = function ($j) { $v = json_decode(strval($j), true); if (is_array($v)) { ksort($v); } return $v; };';
        $reads = [
            'value()' => 'return $d(\DB::table($db)->where("id", 1)->value("value"));',
            'first()' => 'return $d(\DB::table($db)->where("id", 1)->first()->value);',
            'first of columns' => 'return $d(\DB::table($db)->where("id", 1)->first(["id", "value"])->value);',
            'the columns of the row' => '$r = array_keys((array)\DB::table($db)->where("id", 1)->first(["id", "value"])); return $r;',
            'get()' => 'return \DB::table($db)->orderBy("id")->get()->map(fn ($r) => $d($r->value))->all();',
            'pluck()' => 'return \DB::table($db)->orderBy("id")->pluck("value", "id")->map($d)->all();',
            'select as' => 'return \DB::table($db)->orderBy("id")->select("value as v")->get()->map(fn ($r) => $d($r->v))->all();',
            'alias' => 'return \DB::table("$db as t")->orderBy("t.id")->select("t.id", "t.value")->get()->map(fn ($r) => $d($r->value))->all();',
            'join' => 'return \DB::table("$db as a")->join("$db as b", "b.id", "=", "a.id")->orderBy("a.id")->select("a.value as x", "b.value as y")->get()->map(fn ($r) => [$d($r->x), $d($r->y)])->all();',
            'chunk' => '$o = []; \DB::table($db)->orderBy("id")->chunk(1, function ($rows) use (&$o, $d) { foreach ($rows as $r) { $o[] = $d($r->value); } }); return $o;',
            'paginate' => 'return collect(\DB::table($db)->orderBy("id")->paginate(1, ["id", "value"])->items())->map(fn ($r) => $d($r->value))->all();',
            'cursor' => '$o = []; foreach (\DB::table($db)->orderBy("id")->select("id", "value")->cursor() as $r) { $o[] = $d($r->value); } return $o;',
            'the base query of a model' => 'return \Exceedone\Exment\Model\CustomTable::allRecords(fn ($t) => getDBTableName($t) === $db)->first()->getValueModel()->query()->orderBy("id")->toBase()->get(["id", "value"])->map(fn ($r) => $d($r->value))->all();',
            'every column' => 'return \DB::table($db)->orderBy("id")->get()->map(fn ($r) => [$r->id, $r->suuid, $d($r->value)])->all();',
            'a row without values' => 'return \DB::table($db)->whereIn("id", [3, 4])->orderBy("id")->pluck("value")->map(fn ($v) => $v === null ? null : $d($v))->all();',
            'the text' => 'return \DB::table($db)->orderBy("id")->pluck("value")->map(fn ($v) => str_replace(" ", "", strval($v)))->all();',
            'with a condition' => 'return \DB::table($db)->where("value->qty", "007")->pluck("value")->map($d)->all();',
        ];
        $tables = $this->tables();
        // MySQL writes a JSON in one form; MariaDB keeps the text it is given
        if (\Exceedone\Exment\Services\Storage\PhysicalSchemaManager::driverFamily() !== 'mysql') {
            unset($reads['the text']);
        }
        foreach ($reads as $label => $body) {
            $json = $this->asPlugin($decode . $body, getDBTableName($tables['json']));
            $this->assertNotEmpty($json, $label);
            foreach (['copy', 'only'] as $kind) {
                $this->assertSame(json_encode($json), json_encode($this->asPlugin($decode . $body, getDBTableName($tables[$kind]))), "$label ($kind)");
            }
        }
    }

    public function testReadChangeWriteAndCopyWorkAsOnAJsonTable(): void
    {
        $writes = [
            'read, change, write' => '$v = json_decode(\DB::table($db)->where("id", 1)->value("value"), true); $v["code"] = "changed"; return \DB::table($db)->where("id", 1)->update(["value" => json_encode($v)]);',
            'a copy of some columns' => '$r = (array)\DB::table($db)->where("id", 1)->first(["suuid", "value"]); $r["id"] = 10; $r["suuid"] = "cp"; return \DB::table($db)->insert($r);',
            'every row in a loop' => 'foreach (\DB::table($db)->get(["id", "value"]) as $r) { $v = json_decode($r->value, true); $v["sel"] = "b"; \DB::table($db)->where("id", $r->id)->update(["value" => json_encode($v)]); } return 1;',
        ];
        foreach ($writes as $label => $body) {
            $shown = [];
            foreach ($this->tables() as $kind => $table) {
                $this->asPlugin($body, getDBTableName($table));
                $shown[$kind] = $this->shown($table);
                $table->getValueModel()->query()->find(1)->setValue('empty', 'saved')->save();
            }
            $this->assertEquals($shown['json'], $shown['copy'], $label);
            $this->assertEquals($shown['json'], $shown['only'], $label);
        }
    }

    /** What Exment reads itself is what is stored, also when a plugin called it; a model completes its value itself. */
    public function testTheCodeOfExmentReadsWhatIsStored(): void
    {
        $table = $this->tables()['only'];
        $db = getDBTableName($table);
        $this->assertSame(['tags'], array_keys(Projection::decode(DB::table($db)->where('id', 1)->value('value')) ?? []));

        $before = $this->shown($table);
        $this->asPlugin('$m = \Exceedone\Exment\Model\CustomTable::getEloquent("' . $table->table_name . '")->getValueModel()->query()->find(1); $m->setValue("code", "by the model")->save();'
            . ' \DB::table($db)->where("id", 1)->update(["value->qty" => 5]); \Exceedone\Exment\Model\ValueBulkWriter::setKey($db, 1, "price", "9"); return $m;', $db);
        $this->assertSame(['tags'], array_keys(Projection::decode(DB::table($db)->where('id', 1)->value('value')) ?? []), 'nothing of the typed columns in the JSON');
        $after = $this->shown($table);
        $this->assertSame(['by the model', '5', '9', $before[1]['day']], [$after[1]['code'], strval($after[1]['qty']), strval($after[1]['price']), $after[1]['day']]);
        $this->assertEquals($before[2], $after[2]);
    }

    public function testAnEncryptedColumnStaysEncryptedAndTheSwitchTurnsItOff(): void
    {
        $table = $this->tables()['only'];
        $db = getDBTableName($table);
        $read = 'return json_decode(\DB::table($db)->where("id", 1)->value("value"), true);';
        DB::table($db)->where('id', 1)->update(['value->empty' => \Exceedone\Exment\Services\Encryption\EncryptedValue::PREFIX . 'abc']);
        $this->assertSame(\Exceedone\Exment\Services\Encryption\EncryptedValue::PREFIX . 'abc', $this->asPlugin($read, $db)['empty']);
        config(['exment.storage_value_path' => false]);
        $this->assertSame(['tags'], array_keys($this->asPlugin($read, $db)));
    }

    /** A query without `value` or `*` is not looked at: its SQL is the one of before. */
    public function testTheOtherSelectsAreAsTheyWere(): void
    {
        $db = getDBTableName($this->tables()['only']);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->asPlugin('\DB::table($db)->where("id", 1)->value("suuid"); \DB::table($db)->where("id", 1)->first(["id", "value_original"]); \DB::table($db)->count(); \DB::table($db)->where("id", 1)->exists(); \DB::table("custom_tables")->limit(1)->get(); return 1;', $db);
        $this->assertCount(5, $queries);
        $this->assertStringNotContainsString('json_merge_patch', implode("\n", $queries));
    }

    /** `*` gives a row of the shape it has on a JSON table; a typed column is given when it is named. */
    public function testEveryColumnIsTheOnesOfAJsonTable(): void
    {
        $tables = $this->tables();
        $pcol = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent('code', $tables['only']));
        // the names of the index columns are of each table
        $keys = '$k = fn ($r) => array_values(array_filter(array_keys((array)$r), fn ($n) => !str_starts_with($n, "column_")));';
        $reads = [
            'first' => $keys . 'return $k(\DB::table($db)->where("id", 1)->first());',
            'get' => $keys . 'return $k(\DB::table($db)->select("*")->get()->first());',
            'alias' => $keys . 'return $k(\DB::table("$db as t")->select("t.*")->first());',
            'join' => $keys . 'return $k(\DB::table("$db as a")->join("$db as b", "a.id", "=", "b.id")->select("a.*", "b.suuid as other")->first());',
            'join of both' => $keys . 'return $k(\DB::table("$db as a")->join("$db as b", "a.id", "=", "b.id")->select("a.*", "b.*")->first());',
            'cursor' => $keys . 'foreach (\DB::table($db)->cursor() as $r) { return $k($r); } return null;',
            'join value' => 'return json_decode(\DB::table("$db as a")->join("$db as b", "a.id", "=", "b.id")->where("a.id", 1)->select("a.*")->first()->value, true)["code"];',
            'whole row written back' => '$r = array_filter((array)\DB::table($db)->where("id", 1)->first(), fn ($n) => !str_starts_with($n, "column_"), ARRAY_FILTER_USE_KEY); $v = json_decode($r["value"], true); $v["code"] = "back"; $r["value"] = json_encode($v); \DB::table($db)->where("id", 1)->update($r); $r["id"] = 20; $r["suuid"] = "c20"; \DB::table($db)->insert($r); $d = json_decode(\DB::table($db)->where("id", 20)->value("value"), true); ksort($d); return $d;',
        ];
        foreach ($reads as $label => $body) {
            $json = $this->asPlugin($body, getDBTableName($tables['json']));
            $this->assertNotEmpty($json, $label);
            foreach (['copy', 'only'] as $kind) {
                $this->assertSame($json, $this->asPlugin($body, getDBTableName($tables[$kind])), "$label ($kind)");
            }
        }
        $shown = array_map(fn ($table) => $this->shown($table), $tables);
        $this->assertEquals($shown['json'], $shown['copy']);
        $this->assertEquals($shown['json'], $shown['only']);

        $db = getDBTableName($tables['only']);
        $row = (array)$this->asPlugin('return \DB::table($db)->select("*", "' . $pcol . '")->where("id", 2)->first();', $db);
        $this->assertSame('B "q" \\ 日😀', $row[$pcol]);
        // a column added while the plugin runs
        $name = $this->asPlugin('\DB::table($db)->first(); \Illuminate\Support\Facades\Schema::table($db, fn ($t) => $t->string("zz_added")->nullable()); $r = array_key_exists("zz_added", (array)\DB::table($db)->first()); \Illuminate\Support\Facades\Schema::table($db, fn ($t) => $t->dropColumn("zz_added")); return $r;', $db);
        $this->assertTrue($name);
        // Exment itself, the attributes of a model in its code (a plugin sees the ones of Exment 7), a subquery and an "insert ... select": as before
        $this->assertArrayHasKey($pcol, (array)DB::table($db)->first());
        $this->assertArrayHasKey($pcol, $tables['only']->getValueModel()->query()->findOrFail(1)->getAttributes());
        $this->assertArrayNotHasKey($pcol, $this->asPlugin('return \Exceedone\Exment\Model\CustomTable::getEloquent("' . $tables['only']->table_name . '")->getValueModel()->query()->first()->getAttributes();', $db));
        $this->assertSame(1, $this->asPlugin('return \DB::query()->fromSub(\DB::table($db)->select("*"), "s")->where("' . $pcol . '", "back")->where("id", 1)->count();', $db));
    }

    /** Counts, exists, distinct, locks and an "insert ... select" of a plugin on the three kinds of tables. */
    public function testCountsLocksAndDistinctOfAPlugin(): void
    {
        $tables = $this->tables();
        \Schema::dropIfExists('zz_whole');
        \Schema::create('zz_whole', function ($table) {
            $table->integer('rec');
            $table->string('suuid')->nullable();
        });
        $code = 'function ($r) { return json_decode(strval($r->value), true)["code"] ?? null; }';
        $reads = [
            'count' => 'return [\DB::table($db)->count(), \DB::table($db)->count("*"), \DB::table($db)->select("*")->count(), \DB::table($db)->where("value->qty", "3")->count()];',
            'exists' => 'return [\DB::table($db)->where("value->qty", "3")->exists(), \DB::table($db)->where("value->qty", "4")->exists(), \DB::table($db)->where("id", 99)->doesntExist()];',
            'distinct value' => 'return \DB::table($db)->whereIn("id", [1, 2])->distinct()->select("value")->get()->map(' . $code . ')->sort()->values()->all();',
            'distinct *' => 'return \DB::table($db)->whereIn("id", [1, 2])->distinct()->orderBy("id")->get()->map(' . $code . ')->all();',
            'distinct count' => 'return \DB::table($db)->distinct()->count("value->code");',
            'lock for update' => 'return \DB::transaction(fn () => \DB::table($db)->where("id", 1)->lockForUpdate()->get()->map(' . $code . ')->all());',
            'shared lock' => 'return \DB::transaction(fn () => json_decode(\DB::table($db)->where("id", 1)->sharedLock()->value("value"), true)["code"]);',
            'insertUsing' => '\DB::table("zz_whole")->delete(); $n = \DB::table("zz_whole")->insertUsing(["rec", "suuid"], \DB::table($db)->where("value->qty", "3")->select("id", "suuid")); return [$n, \DB::table("zz_whole")->pluck("suuid")->all()];',
        ];
        try {
            foreach ($reads as $label => $body) {
                $json = $this->asPlugin($body, getDBTableName($tables['json']));
                $this->assertNotEmpty($json, $label);
                foreach (['copy', 'only'] as $kind) {
                    $this->assertSame($json, $this->asPlugin($body, getDBTableName($tables[$kind])), "$label ($kind)");
                }
            }
            // the subquery reads what is stored
            $db = getDBTableName($tables['only']);
            \Schema::table('zz_whole', fn ($table) => $table->text('value')->nullable());
            $sql = [];
            DB::listen(function ($query) use (&$sql) {
                $sql[] = $query->sql;
            });
            $this->asPlugin('return \DB::table("zz_whole")->insertUsing(["rec", "value"], \DB::table($db)->select("id", "value"));', $db);
            $this->assertStringNotContainsString('json_merge_patch', implode("\n", $sql));
        } finally {
            \Schema::dropIfExists('zz_whole');
        }
    }

    /** A cursor of a plugin that finds no row, one row, or more. */
    public function testACursorWithoutRowsGivesNothing(): void
    {
        foreach ($this->tables() as $kind => $table) {
            $db = getDBTableName($table);
            foreach (['["*"]', '["value"]', '["id"]'] as $columns) {
                foreach (['->where("id", 0)' => 0, '->where("id", 1)' => 1, '->whereIn("id", [1, 2, 3])' => 3] as $where => $count) {
                    $query = "\\DB::table(\$db)->select($columns){$where}->cursor()";
                    $this->assertSame([$count, $count, $count === 0], $this->asPlugin("\$n = 0; foreach ($query as \$row) { \$n++; } return [\$n, count({$query}" . '->all()), ' . "{$query}->first() === null];", $db), "$kind $columns $where");
                }
            }
        }
    }

    /** A plugin that writes the key of a column (getQueryKey(): `value->x` on a JSON table, the typed column on another). */
    public function testAWriteByTheKeyOfAColumnIsTheSame(): void
    {
        $tables = $this->tables();
        $columns = ['qty' => ['8', '009', 10, null], 'code' => ['by key', ''], 'empty' => ['1']];
        foreach ($tables as $kind => $table) {
            $db = getDBTableName($table);
            foreach ($columns as $name => $values) {
                $pcol = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent($name, $table));
                $key = $kind === 'json' ? "value->$name" : $pcol;
                foreach ($values as $value) {
                    foreach (['', "$db."] as $of) {
                        if ($kind === 'json' && $of !== '') {
                            continue;
                        }
                        // a text in another form is there before
                        DB::table($db)->where('id', 1)->update(['value->qty' => '007']);
                        $this->assertContains($this->asPlugin('return \DB::table($db)->where("id", 1)->update([' . var_export($of . $key, true) . ' => ' . var_export($value, true) . ']);', $db), [0, 1]);
                        $label = "$kind $of$name " . json_encode($value);
                        $shown = $this->shown($table)[1];
                        $this->assertSame($value === null ? '' : strval($value), strval($shown[$name] ?? ''), $label);
                        if ($name !== 'qty') {
                            $this->assertSame('007', $shown['qty'], $label);
                        }
                        if ($kind === 'copy') {
                            $this->assertSame([], \Exceedone\Exment\Services\Storage\PublicValueResolver::divergentColumns($table->getValueModel()->query()->find(1)), $label);
                        }
                        $table->getValueModel()->query()->find(1)->setValue('empty', 'saved')->save();
                    }
                }
            }
            if ($kind === 'json') {
                continue;
            }
            $qty = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent('qty', $table));
            DB::table($db)->where('id', 1)->update(['value->qty' => '007']);
            foreach (["increment('$qty', 2.5)", "update(['$qty' => \\DB::raw('$qty * 2')])", "update(['$qty' => '10A'])", "update(['value->qty' => '1', '$qty' => '2'])"] as $write) {
                try {
                    $this->asPlugin('return \DB::table($db)->where("id", 1)->' . $write . ';', $db);
                    $this->fail("$kind $write");
                } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                    $this->assertStringContainsString('write refused', $ex->getMessage());
                }
            }
            $this->assertSame('007', $this->shown($table)[1]['qty'], $kind);
            // a number added to: 8, 10, 15 (the text "007" goes)
            foreach (["increment('$qty')" => '8', "increment('$db.$qty', 2)" => '10', "update(['$qty' => \\DB::raw('$qty + 5')])" => '15'] as $write => $sum) {
                $this->assertSame(1, $this->asPlugin('return \DB::table($db)->where("id", 1)->' . $write . ';', $db));
                $this->assertSame(strval($sum), $this->shown($table)[1]['qty'], "$kind $write");
                $table->getValueModel()->query()->find(1)->setValue('empty', 'after')->save();
            }
            // the code of Exment, and an update that writes value_original itself: as they are
            DB::table($db)->where('id', 1)->update([$qty => 7]);
            $this->asPlugin("return \\DB::table(\$db)->where('id', 1)->update(['$qty' => 7, 'value_original' => '{\"qty\":\"0007\"}']);", $db);
            $this->assertSame('{"qty": "0007"}', str_replace('":"', '": "', strval(DB::table($db)->where('id', 1)->value('value_original'))));
        }
    }

    /** The key of a text column may have a COLLATE for its comparison (PhysicalTextSearch::binary()): no part of the name. */
    public function testAKeyWithACollationNamesTheColumn(): void
    {
        foreach (['copy', 'only'] as $kind) {
            $table = $this->tables()[$kind];
            $db = getDBTableName($table);
            $key = fn (string $name) => \Exceedone\Exment\Services\Storage\PhysicalTextSearch::binary(\Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent($name, $table)));
            $qty = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent('qty', $table));
            $code = $key('code');
            $empty = $key('empty');
            $writes = [
                "update(['$code' => 'x'])" => ['code' => 'x'],
                "update(['$code' => ''])" => ['code' => ''],
                "update(['$code' => null])" => ['code' => null],
                "update(['$db.$code' => 'y'])" => ['code' => 'y'],
                "update(['$code' => 'z', '$empty' => 'e'])" => ['code' => 'z', 'empty' => 'e'],
                "increment('$qty', 2, ['$code' => 'with'])" => ['code' => 'with', 'qty' => '5'],
                "updateOrInsert(['$code' => 'with'], ['$empty' => 'f'])" => ['code' => 'with', 'empty' => 'f'],
                "update(['value' => '{}', '$code' => 'beside'])" => $kind === 'only' ? ['code' => 'beside', 'tags' => null] : null,
            ];
            foreach ($writes as $write => $expected) {
                if ($expected === null) {
                    continue;
                }
                $before = $this->shown($table);
                $this->asPlugin('return \DB::table($db)->where("id", 1)->' . $write . ';', $db);
                $after = $this->shown($table);
                $this->assertEquals(array_filter(array_merge($before[1], $expected), fn ($v) => $v !== null), $after[1], "$kind $write");
                $this->assertEquals($before[2], $after[2], "$kind $write: the other rows");
                if ($kind === 'copy') {
                    $this->assertSame([], \Exceedone\Exment\Services\Storage\PublicValueResolver::divergentColumns($table->getValueModel()->query()->find(1)), $write);
                }
            }
            $this->asPlugin("return \\DB::table(\$db)->insert(['id' => 30, 'suuid' => 'c30', 'value' => '{\"qty\":\"1\"}', '$code' => 'inserted']);", $db);
            $this->assertEquals(['code' => 'inserted', 'qty' => '1'], $this->shown($table)[30], $kind);
            try {
                $this->asPlugin("return \\DB::table(\$db)->where('id', 1)->update(['$code' => 'a', '" . explode(' ', $code)[0] . "' => 'b']);", $db);
                $this->fail($kind);
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                $this->assertStringContainsString('two values', $ex->getMessage());
            }
        }
    }

    /** A value kept in value_original (the number 12 in a text, 007, a date with slashes) goes with a write by the key of its column. */
    public function testAWriteByTheKeyTakesTheKeptTextAway(): void
    {
        foreach (['copy', 'only'] as $kind) {
            $table = $this->tables()[$kind];
            $db = getDBTableName($table);
            $binary = \Exceedone\Exment\Services\Storage\PhysicalTextSearch::BINARY_SUFFIX;
            foreach (['code' => [12, 'new', $binary], 'qty' => ['007', '8', ''], 'price' => ['1.50', '2.5', ''], 'day' => ['2026/1/2', '2027-03-04', '']] as $name => [$kept, $new, $suffix]) {
                $key = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent($name, $table)) . $suffix;
                $writes = [
                    'DB::table()' => "return \\DB::table(\$db)->where('id', 1)->update(['$key' => '$new']);",
                    'the query of a model' => "return \\Exceedone\\Exment\\Model\\CustomTable::getEloquent('{$table->table_name}')->getValueQuery()->where('id', 1)->update(['$key' => '$new']);",
                ] + (in_array($name, ['qty', 'price'], true) ? ['increment' => "return \\DB::table(\$db)->where('id', 1)->increment('$key');"] : []);
                foreach ($writes as $how => $write) {
                    DB::table($db)->where('id', 1)->update(["value->$name" => $kept]);
                    $this->assertArrayHasKey($name, Projection::decode(DB::table($db)->where('id', 1)->value('value_original')) ?? [], "$kind $name");
                    $this->asPlugin($write, $db);
                    $label = "$kind $name $how";
                    $expected = $how === 'increment' ? ($name === 'qty' ? '8' : '2.5') : $new;
                    $this->assertArrayNotHasKey($name, Projection::decode(DB::table($db)->where('id', 1)->value('value_original')) ?? [], $label);
                    $row = $table->getValueModel()->query()->find(1);
                    $this->assertSame($expected, strval($row->getValue($name, \Exceedone\Exment\Enums\ValueType::PURE_VALUE)), $label);
                    $this->assertSame($expected, strval($this->shown($table)[1][$name]), "$label: a list");
                    $row->setValue('empty', $how)->save();
                }
            }
        }
    }

    /** `value` alone, through the model: the typed columns are read with it, and not shown. */
    public function testAModelReadsTheValueAlone(): void
    {
        $pick = 'function ($v) { $v = array_filter((array)$v, fn ($x) => $x !== null); ksort($v); return $v; }';
        $reads = [
            'pluck' => '$m->newQuery()->orderBy("id")->pluck("value")->map($p)->all()',
            'pluck with a key' => '$m->newQuery()->orderBy("id")->pluck("value", "id")->map($p)->all()',
            'pluck, by another column' => '$m->newQuery()->orderBy("id")->pluck("value", "suuid")->map($p)->all()',
            'pluck, the table in front' => '$m->newQuery()->orderBy("id")->pluck("$db.value")->map($p)->all()',
            'find' => '$p($m->newQuery()->select(["id", "value"])->find(1)->value)',
            'find of columns' => '$p($m->newQuery()->find(1, ["id", "value"])->value)',
            'first' => '$p($m->newQuery()->where("id", 1)->first(["value"])->value)',
            'value()' => '$p($m->newQuery()->where("id", 1)->value("value"))',
            'get' => '$m->newQuery()->orderBy("id")->get(["id", "value"])->map(fn ($r) => [$r->id, $p($r->value), $r->getValue("code")])->all()',
            'the table in front' => '$m->newQuery()->orderBy("$db.id")->get(["$db.id", "$db.value"])->map(fn ($r) => $p($r->value))->all()',
            'join' => '$m->newQuery()->join("$db as b", "b.id", "=", "$db.id")->orderBy("$db.id")->get(["$db.id", "$db.value"])->map(fn ($r) => $p($r->value))->all()',
            'alias' => '$m->newQuery()->from("$db as t")->withoutGlobalScopes()->orderBy("t.id")->get(["t.id", "t.value"])->map(fn ($r) => $p($r->value))->all()',
            'cursor' => 'collect(iterator_to_array($m->newQuery()->select("id", "value")->orderBy("id")->cursor()))->map(fn ($r) => $p($r->value))->all()',
            'lazy' => '$m->newQuery()->select("id", "value")->orderBy("id")->lazy(2)->map(fn ($r) => $p($r->value))->all()',
            'chunk' => '(function () use ($m, $p) { $o = []; $m->newQuery()->select("id", "value")->orderBy("id")->chunk(1, function ($rows) use (&$o, $p) { foreach ($rows as $r) { $o[] = $p($r->value); } }); return $o; })()',
            'paginate' => 'collect($m->newQuery()->orderBy("id")->paginate(2, ["id", "value"])->items())->map(fn ($r) => $p($r->value))->all()',
            'toArray()' => 'array_keys($m->newQuery()->select("id", "value")->find(1)->toArray())',
            'getAttributes()' => '(function () use ($m, $p) { $o = []; foreach ([["*"], ["id", "value"]] as $c) { $a = $m->newQuery()->select($c)->find(1)->getAttributes(); $o[] = [$p(json_decode($a["value"], true)), array_filter(array_keys($a), fn ($n) => str_starts_with($n, "pcol_") || $n === "value_original")]; } return $o; })()',
            'refresh()' => '(function () use ($m, $p) { $r = $m->newQuery()->find(1); $r->refresh(); return $p($r->value); })()',
            'json_encode' => '$p(json_decode(json_encode($m->newQuery()->select("id", "value")->find(1)), true)["value"])',
            'id alone' => '[$m->newQuery()->select("id")->find(1)->value, $m->newQuery()->find(1, ["id"])->toArray()]',
            'saved again' => '(function () use ($m, $p) { $r = $m->newQuery()->select("id", "value")->find(1); $r->setValue("code", "by itself")->save(); return $p($m->newQuery()->find(1)->value); })()',
        ];
        /** @var array<string, array<string, mixed>> $answers */
        $answers = [];
        foreach ($this->tables() as $kind => $table) {
            foreach ($reads as $label => $body) {
                DB::beginTransaction();
                $answers[$kind][$label] = $this->asPlugin("\$p = $pick; \$m = \\Exceedone\\Exment\\Model\\CustomTable::getEloquent('{$table->table_name}')->getValueModel(); return $body;", getDBTableName($table));
                DB::rollBack();
            }
        }
        foreach ($reads as $label => $body) {
            $this->assertNotEmpty($answers['json'][$label], $label);
            foreach (['copy', 'only'] as $kind) {
                $this->assertEquals($answers['json'][$label], $answers[$kind][$label], "$label ($kind)");
            }
        }
        // read without its values, given one and saved: refused where the others would go
        $only = $this->tables()['only'];
        $row = $only->getValueModel()->newQuery()->select('id')->find(1);
        try {
            $row->setValue('code', 'x')->save();
            $this->fail('saved');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertStringContainsString($only->table_name, $ex->getMessage());
        }
        // where the columns cannot be added: said, with the way out
        try {
            $this->tables()['only']->getValueModel()->newQuery()->distinct()->first(['id', 'value'])->value;
            $this->fail('distinct');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertStringContainsString("select('id', 'value->", $ex->getMessage());
        }
    }
}
