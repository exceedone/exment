<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Export\CustomTableAction;
use Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\ValuePath;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * A table that reads its typed columns, whose JSON `value` has no copy of the single-valued columns (only the
 * multi-valued ones): every way out of a row (the model, getValue, toArray, the API, the CSV and XLSX exports, the
 * edit form) gives the same as when the JSON has the copy, and a save keeps the values it was loaded with.
 * The rows are saved as today (with the JSON copy); the copy is then removed in the database directly.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageShadowlessReadTest extends ApiTestBase
{
    use IsolatedStorageFixture;

    /** @var array<string, array{0: string, 1: array<string, mixed>}> name => type, options (single-valued) */
    private const SINGLE = [
        'text' => [ColumnType::TEXT, []],
        'textarea' => [ColumnType::TEXTAREA, []],
        'editor' => [ColumnType::EDITOR, []],
        'url' => [ColumnType::URL, []],
        'email' => [ColumnType::EMAIL, []],
        'sel' => [ColumnType::SELECT, ['select_item' => "a\nb\n0\nあ"]],
        'valtext' => [ColumnType::SELECT_VALTEXT, ['select_item_valtext' => "1,One\n2,Two\n0,Zero"]],
        'auto' => [ColumnType::AUTO_NUMBER, ['auto_number_type' => 'random25']],
        'bool' => [ColumnType::BOOLEAN, ['true_value' => 'on', 'true_label' => 'On', 'false_value' => 'off', 'false_label' => 'Off']],
        'yesno' => [ColumnType::YESNO, []],
        'int' => [ColumnType::INTEGER, []],
        'dec' => [ColumnType::DECIMAL, ['decimal_digit' => '2']],
        'cur' => [ColumnType::CURRENCY, ['decimal_digit' => '2', 'currency_symbol' => 'JPY1']],
        'day' => [ColumnType::DATE, []],
        'tm' => [ColumnType::TIME, []],
        'dt' => [ColumnType::DATETIME, []],
        'usr' => [ColumnType::USER, []],
        'org' => [ColumnType::ORGANIZATION, []],
        'file' => [ColumnType::FILE, []],
        'image' => [ColumnType::IMAGE, []],
    ];

    /** @var array<string, array{0: string, 1: array<string, mixed>}> name => type, options (multi-valued: stay in the JSON) */
    private const MULTI = [
        'tags' => [ColumnType::SELECT, ['select_item' => "a\nb\nc", 'multiple_enabled' => '1']],
        'users' => [ColumnType::USER, ['multiple_enabled' => '1']],
    ];

    /** a 1x1 PNG */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync']);
        config(['exment.storage_shadowless_read' => true]);
    }

    public function testEveryWayOutIsTheSameWithoutTheJsonCopy(): void
    {
        [$table, $ids] = $this->physicalTableWithRows('hyb_shl_' . substr(md5((string)microtime(true)), 0, 6));
        $db = getDBTableName($table);

        $before = $this->observe($table, $ids);
        $raw = $this->rawValues($db, [$ids['typical']])[$ids['typical']];
        foreach (array_keys(self::SINGLE) as $name) {
            $this->assertArrayHasKey($name, $raw, "the JSON copy of $name is written today");
        }
        $this->assertNotEmpty($this->valueOriginal($db, $ids['long']), 'the long row has value_original (a value the typed column cannot hold)');

        $this->removeSingleValuedKeys($table, $ids);
        $after = $this->observe($table, $ids);

        foreach (array_keys($before) as $way) {
            $this->assertSame($before[$way], $after[$way], "$way: the same without the JSON copy");
        }
    }

    /**
     * A save of a row without the JSON copy: not refused as changed outside Exment, the values a save does not set
     * are kept (taken from the typed columns), the revision has the whole value before, and the JSON copy is written.
     */
    public function testASaveKeepsTheValuesItWasLoadedWith(): void
    {
        [$table, $ids] = $this->physicalTableWithRows('hyb_shs_' . substr(md5((string)microtime(true)), 0, 6));
        $db = getDBTableName($table);
        $id = $ids['typical'];
        $beforeRaw = $this->rawValues($db, [$id])[$id];
        $before = $this->valuesOf($table, $id);

        $this->removeSingleValuedKeys($table, [$id]);
        $table = $this->freshTable($table->table_name);

        // only one column given: the others are taken from the row as it was loaded
        /** @var CustomValue $model */
        $model = $table->getValueModel()->find($id);
        $model->value = ['text' => 'Changed'];
        $model->save();

        $table = $this->freshTable($table->table_name);
        $after = $this->valuesOf($table, $id);
        $this->assertSame('Changed', $after['text']);
        unset($before['text'], $after['text'], $before['text (text)'], $after['text (text)']);
        $this->assertSame($before, $after, 'the columns the save did not set are kept');

        $raw = $this->rawValues($db, [$id])[$id];
        foreach (array_keys(self::SINGLE) as $name) {
            $this->assertArrayHasKey($name, $raw, "the JSON copy of $name is written again (the writes are not changed)");
        }

        $revision = DB::table('revisions')->where('revisionable_id', $id)->where('key', 'value')
            ->where('revisionable_type', $model->getMorphClass())->orderByDesc('id')->first();
        $this->assertNotNull($revision, 'a revision is kept');
        $old = json_decode((string)$revision->old_value, true);
        $this->assertIsArray($old);
        $this->assertSame(self::sorted($beforeRaw), self::sorted($old), 'the revision has the whole value before');

        // a second row through setValue
        $id = $ids['zero'];
        $before = $this->valuesOf($table, $id);
        $this->removeSingleValuedKeys($table, [$id]);
        $table = $this->freshTable($table->table_name);
        /** @var CustomValue $model */
        $model = $table->getValueModel()->find($id);
        $model->setValue('textarea', 'set')->save();
        $after = $this->valuesOf($this->freshTable($table->table_name), $id);
        $this->assertSame('set', $after['textarea']);
        unset($before['textarea'], $after['textarea'], $before['textarea (text)'], $after['textarea (text)']);
        $this->assertSame($before, $after);
    }

    /**
     * The API update of one column (PUT api/data/{table}/{id} with a part of the columns) of a row without the JSON
     * copy: the columns not sent are validated with the values the row has (taken from the typed columns) and kept.
     * The decimal and currency columns of the decimal golden table, with small, negative and plain values (a small
     * decimal not sent, 0.00005, was given to the validation as the float 5.0E-5 and refused, with the copy as well).
     */
    public function testAnApiUpdateOfOneColumnKeepsTheOthers(): void
    {
        $columns = [
            ['dn', ColumnType::DECIMAL, []],
            ['dnull', ColumnType::DECIMAL, ['decimal_digit' => null]],
            ['d2', ColumnType::DECIMAL, ['decimal_digit' => '2']],
            ['d5', ColumnType::DECIMAL, ['decimal_digit' => '5']],
            ['d8', ColumnType::DECIMAL, ['decimal_digit' => '8']],
            ['cur', ColumnType::CURRENCY, ['decimal_digit' => '5', 'currency_symbol' => 'JPY1']],
            ['curn', ColumnType::CURRENCY, ['currency_symbol' => 'JPY1']],
            ['num', ColumnType::INTEGER, []],
            ['tx', ColumnType::TEXT, []],
            ['ta', ColumnType::TEXTAREA, []],
        ];
        $name = 'hyb_shp_' . substr(md5((string)microtime(true)), 0, 6);
        $table = $this->newTable($name, $columns);
        $this->toPhysicalRead($table);
        $this->asAdmin();
        $table = $this->freshTable($name);
        $db = getDBTableName($table);
        $numbers = ['zero' => '0', 'small' => '0.00005', 'tiny' => '0.00000001', 'negative' => '-0.00012', 'plain' => '1.5'];
        $ids = [];
        foreach ($numbers as $key => $number) {
            $values = ['num' => '12', 'tx' => 'text ' . $key, 'ta' => 'before'];
            foreach (['dn', 'dnull', 'd2', 'd5', 'd8', 'cur', 'curn'] as $column) {
                $values[$column] = $number;
            }
            $model = $table->getValueModel();
            $model->setValue($values)->save();
            $ids[$key] = (int)$model->id;
        }
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $put = function (int $id, string $text) use ($table, $token) {
            System::clearCache();
            System::clearRequestSession();
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])
                ->putJson(admin_urls('api', 'data', $table->table_name, $id), ['value' => ['ta' => $text]]);
            $this->flushHeaders();
            return [$response->getStatusCode(), (string)$response->getContent()];
        };
        $publicOf = function (int $id) use ($name): array {
            $model = $this->freshTable($name)->getValueModel()->find($id);
            $value = $model instanceof CustomValue ? $model->value : null;
            $value = is_array($value) ? $value : [];
            unset($value['ta']);
            ksort($value);
            return $value;
        };
        $mergedOf = function (int $id) use ($name): string {
            $model = $this->freshTable($name)->getValueModel()->find($id);
            return $model instanceof CustomValue ? (string)json_encode($model->mergeValue(['ta' => 'x'])) : '';
        };

        $failures = [];
        foreach ($ids as $key => $id) {
            // with the JSON copy: as before
            $mergedWith = $mergedOf($id);
            [$statusWith, $bodyWith] = $put($id, 'with the copy');
            if ($statusWith !== 200) {
                $failures[] = "$key: with the copy $statusWith $bodyWith (merged $mergedWith)";
            }

            $before = $publicOf($id);
            $this->removeSingleValuedKeysOf($db, $id, array_column($columns, 0));
            $mergedWithout = $mergedOf($id);
            [$statusWithout, $bodyWithout] = $put($id, 'without the copy');

            if ($statusWithout !== $statusWith || $statusWithout !== 200) {
                $failures[] = "$key: with the copy $statusWith, without $statusWithout $bodyWithout (merged $mergedWithout)";
                continue;
            }
            if ($mergedWithout !== $mergedWith) {
                $failures[] = "$key: the values validated differ: $mergedWith / $mergedWithout";
            }
            $after = $publicOf($id);
            if ($after !== $before) {
                $failures[] = "$key: the columns not sent changed: " . json_encode($before) . ' / ' . json_encode($after);
            }
            $model = $this->freshTable($name)->getValueModel()->find($id);
            $this->assertInstanceOf(CustomValue::class, $model);
            $this->assertSame('without the copy', $model->getValue('ta'), "$key: the column sent is saved");
        }
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    /**
     * @param array<int, string> $names the columns whose keys are removed
     */
    private function removeSingleValuedKeysOf(string $db, int $id, array $names): void
    {
        $value = json_decode((string)DB::table($db)->where('id', $id)->value('value'), true);
        $value = is_array($value) ? array_diff_key($value, array_flip($names)) : [];
        ValuePath::asItIs(fn () => DB::table($db)->where('id', $id)->update(['value' => count($value) === 0 ? '{}' : json_encode($value)]));
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * The switch off: a row whose JSON lacks some of the columns is refused on save, as before. (One that lacks them all was
     * written by a save of a table without the copy, late: it is saved whole, StorageLateRowsTest.)
     */
    public function testWithTheSwitchOffASaveIsRefusedAsBefore(): void
    {
        config(['exment.storage_shadowless_read' => false]);
        [$table, $ids] = $this->physicalTableWithRows('hyb_sho_' . substr(md5((string)microtime(true)), 0, 6));
        $id = $ids['typical'];
        $before = $this->valuesOf($table, $id);
        $this->removeSingleValuedKeysOf(getDBTableName($table), $id, ['text']);
        $table = $this->freshTable($table->table_name);
        $this->assertSame($before, $this->valuesOf($table, $id), 'the value of a loaded row is read from its typed columns');

        /** @var CustomValue $model */
        $model = $table->getValueModel()->find($id);
        try {
            $model->setValue('text', 'Changed')->save();
            $this->fail('the save is refused as a row changed outside Exment');
        } catch (StorageConversionException $ex) {
            $this->assertNotEmpty($ex->details()['columns'] ?? [], 'the columns changed outside Exment');
            $this->assertStringContainsString('exment:storage-clean ' . $table->table_name . ' --repair --take=', $ex->reason(), 'what repairs it');
        }
    }

    // ------------------------------------------------------------------ the table and its rows

    /**
     * @return array{0: CustomTable, 1: array<string, int>}
     */
    private function physicalTableWithRows(string $name): array
    {
        $columns = [];
        foreach (array_merge(self::SINGLE, self::MULTI) as $column => [$type, $options]) {
            $columns[] = [$column, $type, $options];
        }
        $table = $this->newTable($name, $columns);
        $this->toPhysicalRead($table);
        $this->asAdmin();

        // a column added to the table that reads physical gets its typed column as well
        CustomColumn::create([
            'custom_table_id' => $table->id,
            'column_name' => 'late',
            'column_view_name' => 'late',
            'column_type' => ColumnType::TEXT,
            'options' => [],
        ]);
        $table = $this->freshTable($name);
        $db = getDBTableName($table);
        foreach (array_merge(array_keys(self::SINGLE), ['late']) as $column) {
            $custom_column = CustomColumn::getEloquent($column, $table);
            $this->assertInstanceOf(CustomColumn::class, $custom_column);
            $this->assertNotNull(PhysicalColumnType::of($custom_column), "$column has a typed column type");
            $this->assertTrue(Schema::hasColumn($db, PhysicalNaming::stagingColumn($custom_column)), "the typed column of $column exists");
        }
        foreach (array_keys(self::MULTI) as $column) {
            $custom_column = CustomColumn::getEloquent($column, $table);
            $this->assertInstanceOf(CustomColumn::class, $custom_column);
            $this->assertNull(PhysicalColumnType::of($custom_column), "$column stays in the JSON");
        }

        $long = str_repeat('長いテキスト、', 120) . 'end';
        $this->assertGreaterThan(768, mb_strlen($long));
        $rows = [
            'typical' => [
                'text' => 'Alpha', 'textarea' => "line1\nline2", 'editor' => '<p>Hello <b>world</b></p>',
                'url' => 'https://example.com/a?b=c&d=e', 'email' => 'a@example.com', 'sel' => 'b', 'valtext' => '2',
                'bool' => 'on', 'yesno' => '1', 'int' => '12', 'dec' => '1.25', 'cur' => '1200.5',
                'day' => '2024-01-02', 'tm' => '10:20:30', 'dt' => '2024-01-02 03:04:05', 'usr' => 1, 'org' => 1,
                'tags' => ['a', 'b'], 'users' => [1], 'late' => 'late text',
            ],
            'nulls' => array_fill_keys(array_merge(array_keys(self::SINGLE), array_keys(self::MULTI), ['late']), null),
            'empty' => [
                'text' => '', 'textarea' => '', 'editor' => '', 'url' => '', 'email' => '', 'sel' => '', 'valtext' => '',
                'tags' => [], 'late' => '',
            ],
            'zero' => [
                'text' => '0', 'textarea' => '0', 'editor' => '0', 'url' => '0', 'email' => '0', 'sel' => '0', 'valtext' => '0',
                'bool' => 'off', 'yesno' => '0', 'int' => '0', 'dec' => '0', 'cur' => '0', 'tm' => '00:00:00',
                'tags' => ['c'], 'late' => '0',
            ],
            'long' => [
                'text' => $long, 'textarea' => $long . "\n" . $long, 'editor' => '<p>' . $long . '</p>',
                'url' => 'https://example.com/' . str_repeat('x', 800),
                // longer than its typed column (varchar 255): kept in value_original
                'email' => str_repeat('m', 300) . '@example.com',
                'sel' => 'あ', 'int' => '0012', 'dec' => '1.50', 'cur' => '-0.5',
                'day' => '2024-02-29', 'dt' => '2024-12-31 23:59:59', 'usr' => 2, 'users' => [1, 2], 'late' => $long,
            ],
            'multibyte' => [
                'text' => '日本語のテキスト😀', 'textarea' => "Tiếng Việt\n한국어\n中文", 'editor' => '<p>ｶﾀｶﾅ＆全角</p>',
                'url' => 'https://例え.jp/パス', 'email' => 'ユーザー@例え.jp', 'sel' => 'あ', 'valtext' => '1',
                'int' => '-7', 'dec' => '-1234.56', 'late' => 'ベトナム語 Tiếng Việt',
            ],
        ];

        $ids = [];
        foreach ($rows as $key => $values) {
            $model = $table->getValueModel();
            $model->setValue($values);
            $model->save();
            $ids[$key] = (int)$model->id;
        }
        // the file columns: real files, as a form saves them
        foreach (['typical' => 'a.txt', 'long' => str_repeat('ファイル', 20) . '.txt', 'multibyte' => '日本語.txt'] as $key => $filename) {
            /** @var CustomValue $model */
            $model = $table->getValueModel()->find($ids[$key]);
            $file = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'body of ' . $key, $table->table_name, $filename);
            $file->saveCustomValueAndColumn($model->id, CustomColumn::getEloquent('file', $table), $table);
            $image = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, (string)base64_decode(self::PNG), $table->table_name, 'image.png');
            $image->saveCustomValueAndColumn($model->id, CustomColumn::getEloquent('image', $table), $table);
            $model->setValue(['file' => $file->path, 'image' => $image->path])->save();
        }
        return [$this->freshTable($name), $ids];
    }

    /**
     * Remove the keys of the single-valued columns from the JSON of the rows, in the database directly.
     *
     * @param array<int|string, int> $ids
     */
    private function removeSingleValuedKeys(CustomTable $table, array $ids): void
    {
        $db = getDBTableName($table);
        $single = array_merge(array_keys(self::SINGLE), ['late']);
        foreach ($ids as $id) {
            $value = json_decode((string)DB::table($db)->where('id', $id)->value('value'), true);
            $value = is_array($value) ? $value : [];
            $multi = [];
            foreach ($value as $name => $v) {
                if (!in_array($name, $single, true)) {
                    $multi[$name] = $v;
                }
            }
            ValuePath::asItIs(fn () => DB::table($db)->where('id', $id)->update(['value' => count($multi) === 0 ? '{}' : json_encode($multi)]));
        }
        foreach ($this->rawValues($db, $ids) as $id => $value) {
            foreach ($single as $name) {
                $this->assertArrayNotHasKey($name, $value, "row $id: no JSON copy of $name");
            }
        }
        if (isset($ids['typical'])) {
            $typical = $this->rawValues($db, [$ids['typical']])[$ids['typical']];
            $this->assertSame(['a', 'b'], $typical['tags'] ?? null, 'the multi-valued column stays in the JSON');
        }
        System::clearCache();
        System::clearRequestSession();
    }

    // ------------------------------------------------------------------ the ways out

    /**
     * @param array<string, int> $ids
     * @return array<string, mixed>
     */
    private function observe(CustomTable $table, array $ids): array
    {
        $this->asAdmin();
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $table = $this->freshTable($table->table_name);
        $out = [];
        foreach ($ids as $key => $id) {
            $table = $this->freshTable($table->table_name);
            /** @var CustomValue $model */
            $model = $table->getValueModel()->find($id);
            $value = $model->value;
            $out["value/$key"] = self::sorted(is_array($value) ? $value : []);
            $out["getValue/$key"] = $this->valuesOf($table, $id);
            $array = $model->toArray();
            $array['value'] = self::sorted(is_array($array['value'] ?? null) ? $array['value'] : []);
            $out["toArray/$key"] = json_encode($array);

            System::clearRequestSession();
            $api = json_decode((string)$this->withHeaders(['Authorization' => "Bearer $token"])
                ->get(admin_urls('api', 'data', $table->table_name, $id))->getContent(), true);
            $out["api/$key"] = self::sortedValue($api);
            System::clearRequestSession();
            $apiText = json_decode((string)$this->withHeaders(['Authorization' => "Bearer $token"])
                ->get(admin_urls('api', 'data', $table->table_name, $id) . '?valuetype=text')->getContent(), true);
            $out["api text/$key"] = self::sortedValue($apiText);
            $this->flushHeaders();

            $this->asAdmin();
            $out["form/$key"] = $this->formFields((string)$this->get(admin_urls('data', $table->table_name, $id, 'edit'))->getContent());
        }

        System::clearRequestSession();
        $list = json_decode((string)$this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(admin_urls('api', 'data', $table->table_name) . '?count=100&orderby=id')->getContent(), true);
        $this->flushHeaders();
        $rows = [];
        foreach ((is_array($list) ? ($list['data'] ?? []) : []) as $row) {
            $rows[(int)($row['id'] ?? 0)] = self::sortedValue($row);
        }
        ksort($rows);
        $out['api list'] = $rows;

        $this->asAdmin();
        $table = $this->freshTable($table->table_name);
        $out['csv'] = $this->csvRows($table);
        $out['xlsx'] = $this->xlsxRows($table);
        return $out;
    }

    /**
     * getValue of every column, as the value (json) and as the text.
     *
     * @return array<string, mixed>
     */
    private function valuesOf(CustomTable $table, int $id): array
    {
        System::clearRequestSession();
        /** @var CustomValue $model */
        $model = $table->getValueModel()->find($id);
        $out = [];
        foreach (array_merge(array_keys(self::SINGLE), array_keys(self::MULTI), ['late']) as $name) {
            $out[$name] = json_encode($model->getValue($name));
            $out["$name (text)"] = $model->getValue($name, true);
        }
        // the two columns the save test changes, as they are
        $out['text'] = $model->getValue('text');
        $out['textarea'] = $model->getValue('textarea');
        return $out;
    }

    /**
     * The fields of the columns in the edit form (each element whose name starts with value[, as HTML).
     *
     * @return array<int, string>
     */
    private function formFields(string $html): array
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);
        $nodes = $xpath->query('//*[starts-with(@name, "value[")]');
        $out = [];
        if ($nodes === false) {
            return $out;
        }
        foreach ($nodes as $node) {
            if ($node instanceof \DOMNode) {
                // the class each field gets is made at random for every page (class_<20 letters>)
                $out[] = (string)preg_replace('/\bclass_[a-z]{20}\b/', 'class_*', (string)$doc->saveHTML($node));
            }
        }
        $this->assertNotEmpty($out, 'the edit form has the fields of the columns');
        return $out;
    }

    /** @return array<int, array<string, string>> row id => header => the text of the CSV */
    private function csvRows(CustomTable $table): array
    {
        $format = new PhpSpreadSheet\Csv();
        $format->filebasename('shadowless')->background();
        $format->datalist($this->exportAction($table)->datalist());
        $files = $format->createFile();
        $handle = fopen($files[0]['path'], 'rb');
        if ($handle === false) {
            $this->fail('the CSV is not readable');
        }
        $rows = [];
        $header = null;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($header === null) {
                $header = $row;
                continue;
            }
            $named = [];
            foreach ($header as $index => $name) {
                $named[(string)$name] = (string)($row[$index] ?? '');
            }
            $id = intval($named['id'] ?? 0);
            if ($id > 0) {
                $rows[$id] = $named;
            }
        }
        fclose($handle);
        ksort($rows);
        $this->assertNotEmpty($rows, 'the CSV has the rows');
        return $rows;
    }

    /** @return array<int, array<string, string>> row id => header => type and value of the cell */
    private function xlsxRows(CustomTable $table): array
    {
        $format = new PhpSpreadSheet\Xlsx();
        $format->filebasename('shadowless')->background();
        $format->datalist($this->exportAction($table)->datalist());
        $files = $format->createFile();
        $sheet = IOFactory::load($files[0]['path'])->getSheet(0);
        $lastColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestColumn());
        $header = [];
        for ($col = 1; $col <= $lastColumn; $col++) {
            $header[$col] = (string)$sheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . '1')->getValue();
        }
        $idColumn = array_search('id', $header, true);
        $this->assertIsInt($idColumn, 'the XLSX has the id');
        $rows = [];
        for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
            $id = intval($sheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idColumn) . $row)->getValue());
            if ($id <= 0) {
                continue;
            }
            foreach ($header as $col => $name) {
                $cell = $sheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . $row);
                $rows[$id][$name] = $cell->getDataType() . ':' . var_export($cell->getValue(), true);
            }
        }
        ksort($rows);
        return $rows;
    }

    private function exportAction(CustomTable $table): CustomTableAction
    {
        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->usePaginate(false);
        return new CustomTableAction(['custom_table' => $table, 'grid' => $grid, 'add_setting' => false, 'add_relation' => false]);
    }

    // ------------------------------------------------------------------ helpers

    private function asAdmin(): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function freshTable(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    /**
     * @param array<int|string, int> $ids
     * @return array<int, array<string, mixed>> id => the stored JSON
     */
    private function rawValues(string $db, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $value = json_decode((string)DB::table($db)->where('id', $id)->value('value'), true);
            $out[$id] = is_array($value) ? $value : [];
        }
        return $out;
    }

    private function valueOriginal(string $db, int $id): string
    {
        $stored = DB::table($db)->where('id', $id)->value(PhysicalNaming::VALUE_ORIGINAL);
        return in_array($stored, [null, '', '{}', '[]', 'null'], true) ? '' : (string)$stored;
    }

    /**
     * The keys of a value in order (the order of the keys of a JSON object is not part of its value: MySQL keeps them
     * in its own order, MariaDB as written).
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private static function sorted(array $value): array
    {
        ksort($value);
        return $value;
    }

    /**
     * An answer of the API with its value in key order.
     *
     * @param mixed $answer
     * @return mixed
     */
    private static function sortedValue($answer)
    {
        if (is_array($answer) && is_array($answer['value'] ?? null)) {
            $answer['value'] = self::sorted($answer['value']);
        }
        return $answer;
    }
}
