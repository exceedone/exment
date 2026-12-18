<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider;
use Exceedone\Exment\Tests\TestDefine;

/**
 * A time, a date or a date and time that is none ('25:00:00', '2026-02-30', '2026-13-01') is refused by the form, the
 * API and the import with the message of the column, on a JSON table and on a typed table alike. Saved by the model
 * (a plugin), it is kept as it was. Before, the save read it with Carbon and ended in a server error (500).
 *
 * ISOLATED test database only (DDL, not transactional): run by tests/Support/run-storage-tests.sh.
 */
class StorageInvalidDateTimeValueTest extends ApiTestBase
{
    /** column => the values that are none of its type */
    private const INVALID = [
        't' => ['25:00:00', '24:00', '12:60'],
        'd' => ['2026-02-30', '2026-13-01'],
        'dt' => ['2026-02-30 10:00:00', '2026-13-01 10:00:00', '2026-12-18 25:00:00'],
    ];

    /** @var array<string, string> mode => table name */
    private array $names = [];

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
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();

        $suffix = substr(md5(uniqid('', true)), 0, 6);
        foreach ([StorageMode::JSON, StorageMode::PHYSICAL] as $mode) {
            $name = 'hyb_idt_' . $mode[0] . '_' . $suffix;
            (new TemplateImporter())->setStorageMode($mode)->import(['custom_tables' => [[
                'table_name' => $name,
                'table_view_name' => $name,
                'description' => '',
                'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
                'custom_columns' => [
                    ['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []],
                    ['column_name' => 't', 'column_view_name' => 't', 'column_type' => ColumnType::TIME, 'options' => ['index_enabled' => '1']],
                    ['column_name' => 'd', 'column_view_name' => 'd', 'column_type' => ColumnType::DATE, 'options' => ['index_enabled' => '1']],
                    ['column_name' => 'dt', 'column_view_name' => 'dt', 'column_type' => ColumnType::DATETIME, 'options' => []],
                ],
            ]]]);
            $this->assertSame($mode, TableStorage::fresh($this->fresh($name))->mode(), $name);
            $this->names[$mode] = $name;
        }
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table, $name);
        return $table;
    }

    private function rowCount(string $name): int
    {
        return $this->fresh($name)->getValueModel()->query()->withoutGlobalScopes()->count();
    }

    public function testTheApiRefusesItWithTheMessageOfTheColumn(): void
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        foreach ($this->names as $mode => $name) {
            foreach (self::INVALID as $column => $values) {
                foreach ($values as $value) {
                    $before = $this->rowCount($name);
                    $response = $this->withHeaders(['Authorization' => "Bearer $token"])
                        ->postJson(exment_api_urls('api', 'data', $name), ['value' => ['title' => 'x', $column => $value]]);
                    $content = strval($response->getContent());
                    $this->assertSame(400, $response->getStatusCode(), "$mode $column '$value': $content");
                    // the errors of one row: [{"<column>": "<message>"}]
                    $keys = [];
                    foreach ((array)(json_decode($content, true)['errors'] ?? []) as $key => $error) {
                        $keys = array_merge($keys, is_array($error) ? array_keys($error) : [$key]);
                    }
                    $this->assertNotEmpty(array_filter($keys, function ($key) use ($column) {
                        return strval($key) === $column || str_ends_with(strval($key), ".$column");
                    }), "$mode $column '$value': the error of the column: $content");
                    $this->assertSame($before, $this->rowCount($name), "$mode $column '$value': not saved");
                }
            }
            // a value of the type is saved
            $this->withHeaders(['Authorization' => "Bearer $token"])
                ->postJson(exment_api_urls('api', 'data', $name), ['value' => ['title' => 'ok', 't' => '23:59:59', 'd' => '2024-02-29', 'dt' => '2026-12-18 10:00:00']])
                ->assertStatus(201);
        }
    }

    public function testTheFormRefusesItWithTheMessageOfTheColumn(): void
    {
        foreach ($this->names as $mode => $name) {
            foreach (self::INVALID as $column => $values) {
                foreach ($values as $value) {
                    $form = CustomForm::getDefault($this->fresh($name));
                    $this->assertNotNull($form);
                    $before = $this->rowCount($name);
                    session()->forget('errors');
                    System::clearRequestSession();
                    $response = $this->post(admin_url('data/' . $name), ['formid' => $form->suuid, 'value' => ['title' => 'x', $column => $value]]);
                    $this->assertLessThan(500, $response->getStatusCode(), "$mode $column '$value'");
                    $response->assertSessionHasErrors("value.$column");
                    $this->assertSame($before, $this->rowCount($name), "$mode $column '$value': not saved");
                }
            }
        }
        session()->forget('errors');
    }

    public function testTheImportRefusesTheRowWithTheMessageOfTheColumn(): void
    {
        foreach ($this->names as $mode => $name) {
            foreach (self::INVALID as $column => $values) {
                foreach ($values as $value) {
                    $table = $this->fresh($name);
                    $before = $this->rowCount($name);
                    $result = (new CustomTableAction(['custom_table' => $table]))->import([$name => [
                        ['id', 'value.title', "value.$column"],
                        ['ID', 'title', $column],
                        ['', 'x', $value],
                    ]]);
                    // the answer of the screen: {"result": false, "errors": {"import_error_message": {"message": "row 1 : ... (<column>) ..."}}}
                    if ($result instanceof \Symfony\Component\HttpFoundation\Response) {
                        $result = json_decode(strval($result->getContent()), true);
                    }
                    $this->assertIsArray($result, "$mode $column '$value'");
                    $text = json_encode($result, JSON_UNESCAPED_UNICODE);
                    $this->assertFalse(boolval($result['result'] ?? false), "$mode $column '$value': $text");
                    $this->assertStringContainsString("($column)", strval(data_get($result, 'errors.import_error_message.message')), "$mode $column '$value': the error of the column: $text");
                    $this->assertSame($before, $this->rowCount($name), "$mode $column '$value': not saved");
                }
            }
        }
    }

    /**
     * Saved by the model (a plugin): never a server error. A time that is none is kept as it was (the typed table
     * reads it back as saved); a date is kept as it was too where PHP cannot read it (a day that does not exist,
     * PHP reads as the days after: as before).
     */
    public function testTheModelSavesItWithoutAnError(): void
    {
        foreach ($this->names as $mode => $name) {
            foreach (['t' => '25:00:00', 'd' => '2026-13-01', 'dt' => '2026-13-01 10:00:00'] as $column => $value) {
                $model = $this->fresh($name)->getValueModel();
                $model->setValue(['title' => 'model', $column => $value]);
                $model->save();
                $read = $this->fresh($name)->getValueModel(intval($model->id));
                $this->assertNotNull($read);
                if ($column === 't') {
                    $this->assertSame($value, $read->getValue($column), "$mode $column");
                } else {
                    $this->assertIsString($read->getValue($column), "$mode $column");
                }
                // and its page and the list show it (as it is)
                $this->get(admin_urls('data', $name, $model->id))->assertOk();
            }
            $this->get(admin_urls('data', $name))->assertOk();
        }
    }
}
