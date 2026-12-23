<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * The most common way a plugin of Exment 7 writes: `value` read whole, one key changed, written back whole. In every form
 * of the read (FORMS) and for every kind of column (changes()): not refused, that key only is changed - in the typed
 * column, in value_original, in the JSON and in the columns searched by - and the row is the one a JSON table has.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageReadChangeWriteTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    /** name => type, options */
    public const COLUMNS = [
        'code' => ['text', ['index_enabled' => '1']], 'text' => ['text', []], 'none' => ['text', []], 'memo' => ['textarea', []], 'mail' => ['email', []], 'link' => ['url', []],
        'qty' => ['integer', ['index_enabled' => '1']], 'zeros' => ['integer', []], 'price' => ['decimal', ['decimal_digit' => 2]], 'cur' => ['currency', ['index_enabled' => '1']],
        'day' => ['date', ['index_enabled' => '1']], 'other-day' => ['date', []], 'at' => ['datetime', []], 'tm' => ['time', []], 'yn' => ['yesno', []],
        'sel' => ['select', ['select_item' => "a\nb\nc", 'index_enabled' => '1']], 'tags' => ['select', ['select_item' => "a\nb\nc", 'multiple_enabled' => '1']],
        'ref' => ['select_table', ['select_target_table_name' => 'user', 'index_enabled' => '1']], 'refs' => ['select_table', ['select_target_table_name' => 'user', 'multiple_enabled' => '1']],
        'usr' => ['user', []], 'usrs' => ['user', ['multiple_enabled' => '1']], 'org' => ['organization', []],
        'doc' => ['file', []], 'docs' => ['file', ['multiple_enabled' => '1']], 'pic' => ['image', []], 'secret' => ['text', ['encrypted' => '1']],
        'bool' => ['boolean', ['true_value' => 'on', 'true_label' => 'ON', 'false_value' => 'off', 'false_label' => 'OFF']], 'val' => ['select_valtext', ['select_item_valtext' => "1,One\n2,Two"]],
        'vals' => ['select_valtext', ['select_item_valtext' => "1,One\n2,Two", 'multiple_enabled' => '1']], 'html' => ['editor', []], 'auto' => ['auto_number', ['auto_number_type' => 'random25']],
    ];

    /** The changes tried with every form (all of them with RCW_ALL=1). */
    public const EVERYWHERE = ['nothing', 'code changed', 'none changed', 'zeros changed', 'price changed', 'other-day changed', 'tags changed', 'ref changed', 'secret changed', 'no column changed', 'price set to null', 'price taken out', 'tags taken out'];

    /** What a plugin does: $id the row, $change(array): array the change. The body of a function ($db, $table, $id, $change). */
    public const FORMS = [
        'value()' => '$v = json_decode(\DB::table($db)->where("id", $id)->value("value"), true); return \DB::table($db)->where("id", $id)->update(["value" => json_encode($change($v))]);',
        'first()' => '$r = \DB::table($db)->where("id", $id)->first(); return \DB::table($db)->where("id", $r->id)->update(["value" => json_encode($change(json_decode($r->value, true)))]);',
        'find()' => '$r = \DB::table($db)->find($id); return \DB::table($db)->where("id", $r->id)->update(["value" => json_encode($change(json_decode($r->value, true)), JSON_UNESCAPED_UNICODE)]);',
        'first of columns' => '$r = \DB::table($db)->where("id", $id)->first(["id", "value"]); return \DB::table($db)->where("id", $r->id)->update(["value" => json_encode($change(json_decode($r->value, true))), "updated_at" => now()]);',
        'select *' => '$r = \DB::table($db)->select("*")->where("id", $id)->get()->first(); return \DB::table($db)->where("id", $r->id)->update(["value" => json_encode($change(json_decode($r->value, true)))]);',
        'get(), every row' => 'foreach (\DB::table($db)->get() as $r) { \DB::table($db)->where("id", $r->id)->update(["value" => json_encode($change(json_decode($r->value, true)))]); }',
        'an alias' => '$r = \DB::table("$db as t")->where("t.id", $id)->select("t.id", "t.value")->first(); return \DB::table("$db as t")->where("t.id", $id)->update(["t.value" => json_encode($change(json_decode($r->value, true)))]);',
        'another name' => '$r = \DB::table($db)->where("id", $id)->select("value as v")->first(); return \DB::table($db)->where("id", $id)->update(["value" => json_encode($change(json_decode($r->v, true)))]);',
        'chunk()' => '\DB::table($db)->orderBy("id")->chunk(2, function ($rows) use ($db, $change) { foreach ($rows as $r) { \DB::table($db)->where("id", $r->id)->update(["value" => json_encode($change(json_decode($r->value, true)))]); } });',
        'chunkById()' => '\DB::table($db)->chunkById(1, function ($rows) use ($db, $change) { foreach ($rows as $r) { \DB::table($db)->where("id", $r->id)->update(["value" => json_encode($change(json_decode($r->value, true)))]); } });',
        'lazyById()' => 'foreach (\DB::table($db)->lazyById(2) as $r) { \DB::table($db)->where("id", $r->id)->update(["value" => json_encode($change(json_decode($r->value, true)))]); }',
        'pluck()' => 'foreach (\DB::table($db)->pluck("value", "id") as $i => $j) { \DB::table($db)->where("id", $i)->update(["value" => json_encode($change(json_decode($j, true)))]); }',
        'an array' => '$v = json_decode(\DB::table($db)->where("id", $id)->value("value"), true); return \DB::table($db)->where("id", $id)->update(["value" => $change($v)]);',
        'updateOrInsert()' => '$v = json_decode(\DB::table($db)->where("id", $id)->value("value"), true); return \DB::table($db)->updateOrInsert(["id" => $id], ["value" => json_encode($change($v))]);',
        'locked, in a transaction' => 'return \DB::transaction(function () use ($db, $id, $change) { $v = json_decode(\DB::table($db)->where("id", $id)->lockForUpdate()->value("value"), true); return \DB::table($db)->where("id", $id)->update(["value" => json_encode($change($v))]); });',
        'found by a value' => '$r = \DB::table($db)->where("id", $id)->where("value->sel", "a")->first(); return \DB::table($db)->where("id", $id)->where("value->sel", "a")->update(["value" => json_encode($change(json_decode($r->value, true)))]);',
        'the query of a model' => '$r = $table->getValueQuery()->toBase()->where("id", $id)->first(); return $table->getValueQuery()->where("id", $id)->update(["value" => json_encode($change(json_decode($r->value, true)))]);',
        'a model, value' => '$m = $table->getValueModel()->find($id); $m->value = $change($m->value); $m->save();',
        'a model, setValue()' => '$m = $table->getValueModel($id); $old = $m->value; $new = $change($old); foreach ($new + array_fill_keys(array_keys($old), null) as $k => $x) { if (!array_key_exists($k, $old) || $old[$k] !== $x) { $m->setValue($k, $x); } } $m->save();',
        'the rows of getValueQuery()' => 'foreach ($table->getValueQuery()->get() as $m) { $m->value = $change($m->value); $m->save(); }',
    ];

    /** @return array<int, array<string, mixed>> the values: as a save writes them, and as a plugin or an old import did */
    public static function rows(string $secret): array
    {
        return [
            1 => ['code' => 'A-1', 'text' => '東京 "x" \\ 😀', 'memo' => "l1\nl2", 'mail' => 'a@example.com', 'link' => 'https://example.com/?a=1&b=2', 'qty' => '3', 'zeros' => '10', 'price' => '12.5', 'cur' => '1000',
                'day' => '2027-02-01', 'other-day' => '2027-02-03', 'at' => '2027-02-01 10:11:12', 'tm' => '10:11:12', 'yn' => '1', 'sel' => 'a', 'tags' => ['a', 'b'], 'ref' => '1', 'refs' => ['1', '2'],
                'usr' => '2', 'usrs' => ['1'], 'org' => '1', 'doc' => 'exm__x/doc.pdf', 'docs' => ['exm__x/1.pdf', 'exm__x/2.pdf'], 'pic' => 'exm__x/p.png', 'secret' => $secret, 'bool' => 'on', 'val' => '1', 'vals' => ['1', '2'], 'html' => '<p>a &amp; "b"</p>', 'auto' => 'ABCDE-12345'],
            2 => ['code' => '', 'text' => '', 'memo' => 'null', 'mail' => 'b@example.com', 'link' => '', 'qty' => 7, 'zeros' => '007', 'price' => '12.50', 'cur' => 1000.5,
                'day' => '2027/2/1', 'other-day' => '2027/02/03', 'at' => '2027/02/01 10:11', 'tm' => '10:11', 'yn' => true, 'sel' => 'a', 'tags' => ['c'], 'ref' => 1, 'refs' => [2],
                'usr' => '02', 'usrs' => [], 'org' => 1, 'doc' => 'exm__x/doc2.pdf', 'docs' => [], 'pic' => 'exm__x/p2.png', 'secret' => $secret, 'bool' => 'off', 'val' => 2, 'vals' => ['2'], 'html' => '', 'auto' => 'FGHIJ-67890', 'no column' => ['deep' => ['x' => 1, 'y' => '']], 'no_column_2' => '05'],
            3 => ['code' => 'only', 'sel' => 'a', 'auto' => 'PQRST-24680'],
        ];
    }

    /** @return array<string, \Closure(array<string, mixed>): array<string, mixed>> */
    public static function changes(string $secret): array
    {
        $set = fn (string $key, $value) => function (array $v) use ($key, $value) {
            $v[$key] = $value;
            return $v;
        };
        $out = ['nothing' => fn (array $v) => $v];
        foreach (['code' => 'B 2', 'text' => '10A', 'none' => 'was empty', 'memo' => '', 'mail' => 'c@example.com', 'link' => 'https://example.com/', 'qty' => '5', 'zeros' => 11, 'price' => '0.10', 'cur' => '7.25',
            'day' => '2028-01-02', 'other-day' => '2028/1/2', 'at' => '2028-01-02 00:00:00', 'tm' => '23:59:59', 'yn' => '0', 'sel' => 'b', 'tags' => ['b', 'c'], 'ref' => '2', 'refs' => ['2'], 'usr' => '1', 'usrs' => ['2'],
            'org' => '2', 'doc' => 'exm__x/new.pdf', 'docs' => ['exm__x/3.pdf'], 'pic' => 'exm__x/n.png', 'secret' => $secret, 'bool' => 'other', 'val' => '3', 'vals' => ['1'], 'html' => '<b>n</b>', 'auto' => 'KLMNO-13579', 'no column' => 'x', 'a new key' => [1, 2]] as $key => $value) {
            $out["$key changed"] = $set($key, $value);
        }
        foreach (['code', 'zeros', 'price', 'day', 'other-day', 'tags', 'ref', 'doc', 'secret', 'no column', 'none'] as $key) {
            $out["$key set to null"] = $set($key, null);
            $out["$key taken out"] = function (array $v) use ($key) {
                unset($v[$key]);
                return $v;
            };
        }
        $out['code empty'] = $set('code', '');
        return $out;
    }

    /** @var array<string, string>|null */
    private static $names;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync', 'exment.storage_value_path' => true, 'exment.data_key_provider' => 'env', 'exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('k', 32))]);
        DataKeys::reset();
    }

    protected function tearDown(): void
    {
        DataKeys::reset();
        parent::tearDown();
    }

    /** @return array<string, CustomTable> */
    private function tables(): array
    {
        $fresh = function (string $name): CustomTable {
            System::clearCache();
            System::clearRequestSession();
            $this->isolatedStorageSetUp();
            return CustomTable::getEloquent($name);
        };
        if (self::$names === null) {
            $names = [];
            foreach (['json', 'copy', 'only'] as $kind) {
                $names[$kind] = 'hyb_rcw_' . $kind . '_' . strtolower(\Illuminate\Support\Str::random(6));
                $columns = [];
                foreach (self::COLUMNS as $name => [$type, $options]) {
                    $columns[] = [$name, $type, $options];
                }
                $table = $this->newTable($names[$kind], $columns);
                if ($kind === 'json') {
                    continue;
                }
                $this->toPhysicalRead($table);
                $table = $fresh($names[$kind]);
                foreach ($table->custom_columns_cache as $column) {
                    if (boolval($column->index_enabled)) {
                        app(StorageAutoIndexer::class)->ensureSearchIndex($table, $column);
                    }
                }
                if ($kind === 'only') {
                    DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
                    $table = $fresh($names[$kind]);
                    app(\Exceedone\Exment\Services\Storage\PhysicalSchemaManager::class)->ensureSortColumn($table, CustomColumn::getEloquent('code', $table));
                }
            }
            self::$names = $names;
        }
        $fresh(self::$names['json']);
        return array_map(fn ($name) => CustomTable::getEloquent($name), self::$names);
    }

    /** @return array<string, \Closure> the forms, as functions of a class of a plugin */
    private function forms(): array
    {
        static $plugin = null;
        if ($plugin === null) {
            $code = '';
            foreach (array_values(self::FORMS) as $i => $body) {
                $code .= "    public function form$i(string \$db, \$table, int \$id, \\Closure \$change)\n    {\n        $body\n    }\n";
            }
            $file = storage_path('app/zz_read_change_write.php');
            file_put_contents($file, "<?php\nnamespace App\\Plugins\\ZzReadChangeWrite;\nclass Plugin\n{\n$code}\n");
            require $file;
            unlink($file);
            $class = 'App\\Plugins\\ZzReadChangeWrite\\Plugin';
            // @phpstan-ignore class.notFound (written just above)
            $plugin = new $class();
        }
        $out = [];
        foreach (array_keys(self::FORMS) as $i => $label) {
            $out[$label] = fn (...$arguments) => $plugin->{"form$i"}(...$arguments);
        }
        return $out;
    }

    /**
     * Values as they are compared: an encrypted text by what it says (each save encrypts it in another way), and a yes/no as
     * a text: a save makes the text "1" a number, one that changes nothing else does not write it to a typed column.
     *
     * @param array<string, mixed> $places a value, or state() of a row
     * @return array<string, mixed>
     */
    private function told(array $places): array
    {
        array_walk_recursive($places, function (&$cell, $name) {
            $cell = EncryptedValue::isEncrypted($cell) ? 'encrypted: ' . EncryptedValue::decrypt($cell) : $cell;
            $cell = $name === 'yn' && is_int($cell) ? strval($cell) : $cell;
        });
        if (is_array($places['original'] ?? null) && ($places['original']['yn'] ?? null) === '1') {
            unset($places['original']['yn']);
        }
        return $places;
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private function sorted(array $value): array
    {
        ksort($value);
        return $value;
    }

    /**
     * The rows as each reader sees them, in one form (a JSON object has no order of its keys).
     *
     * @return array<int, array<string, mixed>>
     */
    private function state(CustomTable $table, string $kind): array
    {
        $db = getDBTableName($table);
        $plan = Projection::plan($table);
        $sorted = function ($json) {
            $json = Projection::decode($json);
            if ($json !== null) {
                ksort($json);
            }
            return $json;
        };
        $out = [];
        foreach (DB::table($db)->orderBy('id')->get() as $row) {
            $row = (array)$row;
            /** @var \Exceedone\Exment\Model\CustomValue $model */
            $model = $table->getValueModel()->query()->find($row['id']);
            $value = (array)$model->value;
            if ($kind === 'json') {
                $stored = $sorted($row['value']) ?? [];
                $projection = Projection::of($table, $stored);
                $expected = ['typed' => $projection->typed(), 'original' => $projection->original(), 'value' => $stored];
            } else {
                $expected = ['typed' => array_intersect_key($row, array_flip(array_column($plan, 0))), 'original' => $sorted($row[PhysicalNaming::VALUE_ORIGINAL]) ?? [], 'value' => $sorted($row['value']) ?? []];
            }
            ksort($value);
            ksort($expected['original']);
            // the typed columns by the name of the column: the suuids of the tables are their own
            $typed = [];
            foreach ($plan as [$pcol, $name]) {
                $typed[$name] = isset($expected['typed'][$pcol]) ? strval($expected['typed'][$pcol]) : null;
            }
            $out[$row['id']] = $this->told(['shown' => $value, 'typed' => $typed, 'original' => $expected['original'], 'value' => $expected['value']]);
        }
        return $out;
    }

    /** @return array<string, array<int, int>> the rows found by each value of the columns searched by */
    private function found(CustomTable $table): array
    {
        $db = getDBTableName($table);
        $out = [];
        foreach (['code' => ['A-1', 'B 2', '', 'only'], 'qty' => ['3', '7', '5'], 'cur' => ['1000', '1000.5', '7.25'], 'day' => ['2027-02-01', '2028-01-02'], 'sel' => ['a', 'b'], 'ref' => ['1', '2']] as $name => $values) {
            $column = CustomColumn::getEloquent($name, $table);
            foreach ($values as $value) {
                if ($name !== 'day') {
                    // (a typed column finds 2027/2/1 as 2027-02-01 too, also when nothing was written)
                    $out["$name $value"] = array_map('intval', DB::table($db)->where($column->getQueryKey(), $value)->orderBy('id')->pluck('id')->all());
                }
                $out["value->$name $value"] = array_map('intval', DB::table($db)->where("value->$name", $value)->orderBy('id')->pluck('id')->all());
            }
        }
        return $out;
    }

    public function testOneKeyOfAWholeValueIsChanged(): void
    {
        $secrets = [EncryptedValue::encrypt('first'), EncryptedValue::encrypt('second')];
        $tables = $this->tables();
        $forms = $this->forms();
        $changes = self::changes($secrets[1]);
        $answers = [];
        $wrong = [];
        $count = 0;
        foreach ($tables as $kind => $table) {
            $db = getDBTableName($table);
            DB::table($db)->delete();
            foreach (self::rows($secrets[0]) as $id => $value) {
                DB::table($db)->insert(['id' => $id, 'suuid' => "rcw$id", 'value' => json_encode($value), 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
            }
            $before = $this->state($table, $kind);
            // as a plugin reads them
            $raw = array_map(fn ($json) => (array)json_decode(strval($json), true), $kind === 'json' ? DB::table($db)->pluck('value', 'id')->all() : []);
            foreach ($forms as $form => $run) {
                foreach ($changes as $what => $change) {
                    // every change with the read by the query builder and with a model, a part of them with the other forms
                    if (!in_array($form, ['value()', 'a model, value'], true) && !in_array($what, self::EVERYWHERE, true) && !getenv('RCW_ALL')) {
                        continue;
                    }
                    foreach (str_contains(self::FORMS[$form], '$id') ? [1, 2] : [0] as $id) {
                        $label = "$form, $what, row $id";
                        $count++;
                        // getValueModel($id) keeps the model for the request
                        System::clearRequestSession();
                        DB::beginTransaction();
                        try {
                            $run($db, $table, $id, $change);
                            $state = $this->state($table, $kind);
                            // the found rows cost the most: once for each change
                            $answer = [$state, $form === 'value()' || $form === 'a model, value' ? $this->found($table) : null];
                        } catch (\Throwable $ex) {
                            $answer = get_class($ex) . ': ' . $ex->getMessage();
                            // a refused write has written nothing (a loop may have written the rows before it)
                            if ($id !== 0 && json_encode($before) !== json_encode($this->state($table, $kind))) {
                                $wrong[] = "$label ($kind): refused, but something is written";
                            }
                        } finally {
                            DB::rollBack();
                        }
                        if ($kind === 'json') {
                            $answers[$label] = $answer;
                            $this->assertIsArray($answer, $label . ' ' . json_encode($answer));
                            // the change was made: not a test of nothing (setValue() leaves a key without a column out)
                            $without = in_array("$what, $id", ['none set to null, 0', 'none set to null, 1', 'none set to null, 2', 'code empty, 2', 'no column set to null, 1'], true)
                                || ($form === 'a model, setValue()' && in_array($what, ['no column changed', 'no column set to null', 'a new key changed'], true));
                            // the query builder: exactly the change, in the rows it is made in
                            if (!str_starts_with($form, 'a model,') && !str_starts_with($form, 'the rows of')) {
                                foreach ($before as $i => $row) {
                                    $expected = $id === 0 || $id === $i ? $this->sorted($this->told($change($raw[$i]))) : $row['value'];
                                    if (json_encode($expected) !== json_encode($answer[0][$i]['value'] ?? null)) {
                                        $wrong[] = "$label: the row $i is not the changed one: " . json_encode($answer[0][$i]['value'] ?? null, JSON_UNESCAPED_UNICODE);
                                    }
                                }
                            }
                            if (!$without && preg_match('/ (changed|set to null|empty)$/', $what) === 1 && json_encode($before) === json_encode($answer[0])) {
                                $wrong[] = "$label: nothing was written";
                            }
                        } else {
                            $this->compare($label . " ($kind)", (array)$answers[$label], $answer, $kind, $table, $before, $wrong);
                        }
                    }
                }
            }
            $this->assertEquals($before, $this->state($table, $kind), $kind);
        }
        if (getenv('RCW_OUT')) {
            file_put_contents(strval(getenv('RCW_OUT')), json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        }
        if (getenv('RCW_WRONG')) {
            file_put_contents(strval(getenv('RCW_WRONG')), implode("\n", $wrong));
        }
        $this->assertSame([], array_slice($wrong, 0, 40), count($wrong) . ' of ' . $count . "\n" . implode("\n", array_slice($wrong, 0, 40)));
    }

    /** @return array<string, mixed> the values of the first row */
    private function shown(CustomTable $table): array
    {
        /** @var \Exceedone\Exment\Model\CustomValue $model */
        $model = $table->getValueModel()->query()->find(1);
        return (array)$model->value;
    }

    /** What empties a column: null, by the query builder and by a model. A key taken out of the value of a model stays, as in Exment 7. */
    public function testNullEmptiesAColumn(): void
    {
        $forms = $this->forms();
        $changes = self::changes(EncryptedValue::encrypt('second'));
        foreach ($this->tables() as $kind => $table) {
            $db = getDBTableName($table);
            DB::table($db)->delete();
            DB::table($db)->insert(['id' => 1, 'suuid' => 'rcwn', 'value' => json_encode(self::rows(EncryptedValue::encrypt('first'))[1])]);
            foreach (['value()' => [null, $kind === 'only' ? 'A-1' : null], 'a model, value' => [null, 'A-1'], 'a model, setValue()' => [null, null]] as $form => $expected) {
                foreach (['code set to null', 'code taken out'] as $i => $what) {
                    System::clearRequestSession();
                    DB::beginTransaction();
                    try {
                        $forms[$form]($db, $table, 1, $changes[$what]);
                    } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                        $this->assertSame(['only', 'value()', 'code taken out', ['code']], [$kind, $form, $what, $ex->details()['missing'] ?? null]);
                    }
                    $this->assertSame($expected[$i], $this->shown($table)['code'] ?? null, "$kind, $form, $what");
                    $this->assertSame('東京 "x" \\ 😀', $this->shown($table)['text']);
                    DB::rollBack();
                }
            }
        }
    }

    /**
     * @param array<mixed> $json the answer of the JSON table: [the rows, what is found]
     * @param mixed $answer
     * @param array<int, array<string, mixed>> $before the rows before the write
     * @param array<int, string> $wrong
     */
    private function compare(string $label, array $json, $answer, string $kind, CustomTable $table, array $before, array &$wrong): void
    {
        $single = array_map('strval', array_column(Projection::plan($table), 1));
        // a key taken out of the JSON cannot be told from one that was not read: refused on a table without the copy when
        // it holds a value (`null` empties it), by the query builder only
        $refused = $kind === 'only' && preg_match('/^(?!a model|the rows of)(.*), (.+) taken out, row (\d)/', $label, $m) === 1 && in_array($m[2], $single, true)
            && count(array_filter($m[3] === '0' ? $before : [$before[(int)$m[3]]], fn ($row) => isset($row['value'][$m[2]]) || isset($row['typed'][$m[2]]) || isset($row['original'][$m[2]]))) > 0;
        if (!is_array($answer) || $refused) {
            if (!$refused || !is_string($answer) || !str_contains($answer, "write refused: value of the table {$table->table_name}: ") || !str_contains($answer, '"missing":["' . $m[2] . '"]')) {
                $wrong[] = "$label: " . mb_substr((string)json_encode($answer), 0, 300);
            }
            return;
        }
        if (array_keys($json[0]) !== array_keys($answer[0])) {
            $wrong[] = "$label: the rows are " . json_encode(array_keys($answer[0])) . ', not ' . json_encode(array_keys($json[0]));
        }
        foreach ($json[0] as $id => $expected) {
            if ($kind === 'only') {
                $expected['value'] = array_diff_key($expected['value'], array_flip($single));
            }
            foreach ($expected as $place => $values) {
                $is = $answer[0][$id][$place] ?? [];
                foreach ($values + $is as $name => $ignored) {
                    $a = array_key_exists($name, $values) ? json_encode($values[$name], JSON_UNESCAPED_UNICODE) : '-';
                    $b = array_key_exists($name, $is) ? json_encode($is[$name], JSON_UNESCAPED_UNICODE) : '-';
                    // a single-valued column without a value: a null in a JSON, nothing in a typed column; read the same by getValue()
                    if ($a !== $b && !(in_array($name, $single, true) && in_array($a, ['null', '-'], true) && in_array($b, ['null', '-'], true))) {
                        $wrong[] = "$label: $place of $name in the row $id is $b, not $a";
                    }
                }
            }
        }
        if ($json[1] != $answer[1]) {
            $wrong[] = "$label: found " . json_encode(array_udiff_assoc($answer[1], $json[1], fn ($a, $b) => $a <=> $b)) . ', not ' . json_encode(array_udiff_assoc($json[1], $answer[1], fn ($a, $b) => $a <=> $b));
        }
    }
}
