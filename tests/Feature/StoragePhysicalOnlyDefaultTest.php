<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\PhysicalColumnLifecycle;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalOnlyDefault;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\PhysicalTableInitializer;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A new table created in typed columns keeps no JSON copy of its single-valued columns from the start (CLEANED) while
 * EXMENT_STORAGE_PHYSICAL_ONLY is on (the default of 8.0) on MySQL / MariaDB: the template import, the table made
 * first and given its columns afterwards (the table screen), and its columns added, changed and deleted afterwards.
 * Off, or on SQL Server: the copy is kept (PHYSICAL_READ), as before. The tables a plugin creates are physical only
 * only when its config.json says "storage_physical_only_ready": true (besides "storage_column_ready").
 * ISOLATED test database only (DDL, not transactional), like StorageNewTableMixedRelationTest.
 */
class StoragePhysicalOnlyDefaultTest extends ApiTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || \Exceedone\Exment\Tests\Support\IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column', 'exment.storage_physical_only' => true]);
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    // ------------------------------------------------------------------ helpers

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        return CustomTable::getEloquent($name);
    }

    private function suffix(): string
    {
        return substr(md5(uniqid('', true)), 0, 6);
    }

    /**
     * @param array<string, mixed> $extra more of the definition of the table
     * @return array<string, mixed>
     */
    private function template(string $name, array $extra = []): array
    {
        return ['custom_tables' => [$extra + [
            'table_name' => $name, 'table_view_name' => $name, 'description' => '', 'options' => ['search_enabled' => 1],
            'custom_columns' => [
                ['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => ['index_enabled' => 1]],
                ['column_name' => 'amount', 'column_view_name' => 'amount', 'column_type' => ColumnType::INTEGER, 'options' => []],
                ['column_name' => 'tags', 'column_view_name' => 'tags', 'column_type' => ColumnType::SELECT, 'options' => ['select_item' => "a\nb\nc", 'multiple_enabled' => 1]],
            ],
        ]]];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function addColumn(CustomTable $table, string $name, string $type, array $options = []): CustomColumn
    {
        $column = CustomColumn::create([
            'custom_table_id' => $table->id,
            'column_name' => $name,
            'column_view_name' => $name,
            'column_type' => $type,
            'options' => $options,
        ]);
        System::clearCache();
        System::clearRequestSession();
        return $column;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function saveRow(CustomTable $table, array $values): int
    {
        /** @var CustomValue $model */
        $model = $table->getValueModel();
        $model->setValue($values)->save();
        return (int)$model->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function rawJson(CustomTable $table, int $id): array
    {
        $raw = DB::table(getDBTableName($table))->where('id', $id)->value('value');
        $decoded = json_decode(strval($raw), true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return mixed
     */
    private function typed(CustomTable $table, int $id, string $column)
    {
        return DB::table(getDBTableName($table))->where('id', $id)->value(PhysicalNaming::stagingColumn(CustomColumn::getEloquent($column, $table)));
    }

    private function assertStorage(string $state, CustomTable $table, string $message): void
    {
        $storage = TableStorage::fresh($table);
        $this->assertSame([StorageMode::PHYSICAL, $state], [$storage->mode(), $storage->state()], $message);
    }

    private function publishedPhysicalOnly(CustomTable $table): bool
    {
        $row = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)
            ->where('from_state', StorageState::INITIALIZING)->orderByDesc('id')->first();
        $details = json_decode(strval($row->attestation ?? ''), true);
        return is_array($details) && ($details['physical_only'] ?? false) === true;
    }

    /** EXMENT_TEST_FORCE_PHYSICAL_ONLY makes every table physical only: what keeps the copy cannot be seen then. */
    private function skipWhenForced(): void
    {
        if (PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
    }

    // ------------------------------------------------------------------ the tests

    /** The setting of 8.0: on unless the server says otherwise. */
    public function testTheDefaultIsOn(): void
    {
        if (PhysicalOnlyDefault::envSet()) {
            $this->markTestSkipped('EXMENT_STORAGE_PHYSICAL_ONLY is set in this environment');
        }
        $config = require __DIR__ . '/../../config/exment.php';
        $config = is_array($config) ? $config : [];
        $this->assertTrue($config['storage_physical_only'] ?? null, 'on by default');
    }

    /**
     * A table made again from a definition (a template, the restore of a whole-table archive) with a column type of a
     * plugin: physical only all the same, the plugin column keeping its value in the JSON (no typed column, no blocker),
     * as when the column is added on the screen.
     */
    public function testATemplateTableWithAPluginColumnTypeStartsWithoutTheCopy(): void
    {
        $name = 'hyb_pod_p_' . $this->suffix();
        $template = $this->template($name);
        $template['custom_tables'][0]['custom_columns'][] = ['column_name' => 'color', 'column_view_name' => 'color', 'column_type' => 'plugin_test_plugin_column', 'options' => []];
        (new TemplateImporter())->import($template);
        $table = $this->fresh($name);
        $color = CustomColumn::getEloquent('color', $table);
        $this->assertInstanceOf(CustomColumn::class, $color, 'the plugin column is made');
        $this->assertTrue(PhysicalColumnType::keptInJson($color), 'kept in the JSON');
        $this->assertSame([], array_values(array_filter(app(PhysicalTableInitializer::class)->blockers($table, true), function ($b) {
            return ($b['code'] ?? null) === 'unsupported_column_type';
        })), 'no blocker for the column type of a plugin');
        $this->assertStorage(StorageState::CLEANED, $table, 'physical only, as a table without the plugin column');
        $this->assertFalse(Schema::hasColumn(getDBTableName($table), PhysicalNaming::stagingColumn($color)), 'no typed column for it');
        $this->assertTrue(Schema::hasColumn(getDBTableName($table), PhysicalNaming::stagingColumn(CustomColumn::getEloquent('title', $table))), 'the other columns typed');
    }

    /**
     * A table a template creates: CLEANED from the start; a row keeps its single-valued columns in their typed columns
     * only (the multi-valued column in the JSON); the public value is the same.
     */
    public function testATemplateTableStartsWithoutTheCopy(): void
    {
        $name = 'hyb_pod_t_' . $this->suffix();
        (new TemplateImporter())->import($this->template($name));
        $table = $this->fresh($name);
        $this->assertStorage(StorageState::CLEANED, $table, 'physical only from the start');
        $this->assertTrue($this->publishedPhysicalOnly($table), 'the storage history says physical only');

        $id = $this->saveRow($table, ['title' => 'Alpha', 'amount' => 12, 'tags' => ['a', 'b']]);
        $raw = $this->rawJson($table, $id);
        $this->assertArrayNotHasKey('title', $raw, 'no copy of a single-valued column');
        $this->assertArrayNotHasKey('amount', $raw, 'no copy of a single-valued column');
        $this->assertSame(['a', 'b'], $raw['tags'] ?? null, 'the multi-valued column in the JSON');
        $this->assertSame('Alpha', $this->typed($table, $id, 'title'));
        $this->assertEquals(12, $this->typed($table, $id, 'amount'));

        $table = $this->fresh($name);
        /** @var CustomValue $model */
        $model = $table->getValueModel()->find($id);
        $this->assertSame('Alpha', $model->getValue('title'));
        $this->assertEquals(12, $model->getValue('amount'));

        // an edit keeps it so
        $model->setValue('title', 'Beta')->save();
        $this->assertArrayNotHasKey('title', $this->rawJson($table, $id));
        $this->assertSame('Beta', $this->typed($table, $id, 'title'));
    }

    /**
     * A template imported, then a row posted through the API at once: the table is ready when the import returns (it is
     * made physical only within the import), 201. A model of the table kept from before (a cache made while the table
     * was being initialized) does not refuse the access either: the state is read again from the database.
     */
    public function testAnImportedTableTakesAPostAtOnce(): void
    {
        $name = 'hyb_pod_i_' . $this->suffix();
        (new TemplateImporter())->import($this->template($name));
        $this->assertStorage(StorageState::CLEANED, $this->fresh($name), 'ready when the import returns');

        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->post(exment_api_urls('api', 'data', $name), ['value' => ['title' => 'Alpha', 'amount' => 3]]);
        $response->assertStatus(201);

        // a model kept from the time the table was being initialized
        $stale = $this->fresh($name);
        $stale->forceFill(['storage_state' => StorageState::INITIALIZING, 'storage_mode' => StorageMode::JSON]);
        $this->assertFalse(TableStorage::refusesDataAccessOf($stale), 'the database says ready');
        $this->assertSame(StorageState::CLEANED, $stale->getAttribute('storage_state'), 'the loaded row follows the database');
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->post(exment_api_urls('api', 'data', $name), ['value' => ['title' => 'Beta', 'amount' => 4]]);
        $response->assertStatus(201);
        $this->assertSame(2, DB::table(getDBTableName($this->fresh($name)))->count());
    }

    /**
     * A template of several tables (one refers to another) imported by a user: every table is cleaned when the import
     * returns and takes a POST at once.
     */
    public function testEveryTableOfAnImportedTemplateIsReadyAtOnce(): void
    {
        $suffix = $this->suffix();
        $names = ['hyb_pod_ma_' . $suffix, 'hyb_pod_mb_' . $suffix, 'hyb_pod_mc_' . $suffix];
        $tables = [];
        foreach ($names as $i => $name) {
            $columns = [
                ['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => ['index_enabled' => 1]],
                ['column_name' => 'amount', 'column_view_name' => 'amount', 'column_type' => ColumnType::INTEGER, 'options' => []],
            ];
            if ($i === 2) {
                // the last table refers to the first one
                $columns[] = ['column_name' => 'ref', 'column_view_name' => 'ref', 'column_type' => ColumnType::SELECT_TABLE,
                    'options' => ['select_target_table_name' => $names[0]]];
            }
            $tables[] = ['table_name' => $name, 'table_view_name' => $name, 'description' => '', 'options' => ['search_enabled' => 1],
                'custom_columns' => $columns];
        }
        (new TemplateImporter())->import(['custom_tables' => $tables]);

        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $first = null;
        foreach ($names as $name) {
            $this->assertStorage(StorageState::CLEANED, $this->fresh($name), "$name is ready when the import returns");
            $value = ['title' => 'Alpha', 'amount' => 3];
            if ($name === $names[2] && isset($first)) {
                $value['ref'] = $first;
            }
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])
                ->post(exment_api_urls('api', 'data', $name), ['value' => $value]);
            $response->assertStatus(201);
            $answer = json_decode((string)$response->getContent(), true);
            $first = $first ?? intval(is_array($answer) ? ($answer['id'] ?? 0) : 0);
        }
    }

    /**
     * The screen of the templates (POST template/import with a zip, as the browser sends it): when it answers, every
     * table of the template exists with its columns, is cleaned and takes a POST of the API at once. The import runs
     * inside that request.
     */
    public function testTheImportScreenAnswersWhenEveryTableIsReady(): void
    {
        $suffix = $this->suffix();
        $names = ['hyb_pod_za_' . $suffix, 'hyb_pod_zb_' . $suffix, 'hyb_pod_zc_' . $suffix, 'hyb_pod_zd_' . $suffix];
        $tables = [];
        foreach ($names as $name) {
            $tables[] = ['table_name' => $name, 'table_view_name' => $name, 'description' => '', 'options' => ['search_enabled' => 1],
                'custom_columns' => [
                    ['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []],
                    ['column_name' => 'amount', 'column_view_name' => 'amount', 'column_type' => ColumnType::INTEGER, 'options' => []],
                ]];
        }
        $dir = storage_path('app/tmp/hyb_pod_zip_' . $suffix);
        \Illuminate\Support\Facades\File::ensureDirectoryExists($dir);
        $zipPath = $dir . '/template.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('config.json', (string)json_encode([
            'template_name' => 'hyb_pod_zip_' . $suffix, 'template_view_name' => 'hyb_pod_zip_' . $suffix, 'description' => '',
            'custom_tables' => $tables,
        ]));
        $zip->close();
        // a warm cache of the tables, as on a site in use: the list is read (and kept) before the import makes its tables
        config(['exment.use_cache' => true]);
        System::clearCache();
        $this->assertNotNull(CustomTable::getEloquent('user'));
        $this->assertNull(CustomTable::getEloquent($names[0]), 'not there before the import');
        CustomTable::allRecordsCache();
        try {
            $upload = new \Illuminate\Http\UploadedFile($zipPath, 'template.zip', 'application/zip', null, true);
            $this->post(admin_url('template/import'), ['upload_template' => $upload])->assertStatus(302);
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }

        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        foreach ($names as $name) {
            $table = $this->fresh($name);
            $this->assertNotNull(CustomColumn::getEloquent('amount', $table), "$name has its columns when the screen answers");
            $this->assertStorage(StorageState::CLEANED, $table, "$name is ready when the screen answers");
            $this->withHeaders(['Authorization' => "Bearer $token"])
                ->post(exment_api_urls('api', 'data', $name), ['value' => ['title' => 'Alpha', 'amount' => 3]])
                ->assertStatus(201);
        }
    }

    /**
     * The template of the rc19 check (207, 2026-12-20): two tables, the first one ("new") refers to the second one
     * ("tgt"), which comes later in the template. Imported through the screen (POST template/import with a zip): when
     * the screen answers, BOTH tables exist with their columns and are ready, and the API takes a POST for each of them
     * at once - the referenced table first, as the check did. Never 404 (and never a 503 either: the import, with the
     * initialization of its tables, runs inside the request; nothing is left for after the answer).
     */
    public function testTheImportScreenAnswersWhenAReferencedTableComesLater(): void
    {
        $suffix = $this->suffix();
        $new = 'hyb_pod_rn_' . $suffix;
        $tgt = 'hyb_pod_rt_' . $suffix;
        $tables = [
            ['table_name' => $new, 'table_view_name' => $new, 'description' => '', 'options' => ['search_enabled' => 1],
                'custom_columns' => [
                    ['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []],
                    ['column_name' => 'ref', 'column_view_name' => 'ref', 'column_type' => ColumnType::SELECT_TABLE,
                        'options' => ['select_target_table_name' => $tgt]],
                ]],
            ['table_name' => $tgt, 'table_view_name' => $tgt, 'description' => '', 'options' => ['search_enabled' => 1],
                'custom_columns' => [
                    ['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []],
                    ['column_name' => 'amount', 'column_view_name' => 'amount', 'column_type' => ColumnType::INTEGER, 'options' => []],
                ]],
        ];
        $dir = storage_path('app/tmp/hyb_pod_rzip_' . $suffix);
        \Illuminate\Support\Facades\File::ensureDirectoryExists($dir);
        $zipPath = $dir . '/template.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('config.json', (string)json_encode([
            'template_name' => 'hyb_pod_rzip_' . $suffix, 'template_view_name' => 'hyb_pod_rzip_' . $suffix, 'description' => '',
            'custom_tables' => $tables,
        ]));
        $zip->close();
        try {
            $upload = new \Illuminate\Http\UploadedFile($zipPath, 'template.zip', 'application/zip', null, true);
            $this->post(admin_url('template/import'), ['upload_template' => $upload])
                ->assertStatus(302)->assertSessionHasNoErrors();
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }

        // at once, the referenced table first (as the check of 207 did)
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $tgtResponse = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->post(exment_api_urls('api', 'data', $tgt), ['value' => ['title' => 'Target', 'amount' => 12]]);
        $this->assertReadyOrWaiting($tgtResponse, $tgt);
        $tgtAnswer = json_decode((string)$tgtResponse->getContent(), true);
        $tgtId = intval(is_array($tgtAnswer) ? ($tgtAnswer['id'] ?? 0) : 0);
        $newResponse = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->post(exment_api_urls('api', 'data', $new), ['value' => ['title' => 'New', 'ref' => $tgtId]]);
        $this->assertReadyOrWaiting($newResponse, $new);

        // and in fact ready: the import initialized both before the screen answered
        foreach ([$tgt, $new] as $name) {
            $table = $this->fresh($name);
            $this->assertNotNull(CustomColumn::getEloquent('title', $table), "$name has its columns when the screen answers");
            $this->assertStorage(StorageState::CLEANED, $table, "$name is ready when the screen answers");
        }
        $tgtResponse->assertStatus(201);
        $newResponse->assertStatus(201);
        $ref = CustomColumn::getEloquent('ref', $this->fresh($new));
        $this->assertSame((int)$this->fresh($tgt)->id, intval(array_get((array)$ref->options, 'select_target_table')), 'the reference points at the table that came later');
    }

    /**
     * While the import runs (its tables are made and claimed, their initialization not yet done), every table of the
     * template refuses its data - the API answers 503 with Retry-After, the table that is referenced as the one that
     * refers to it - never as a table that is not there once it was inserted.
     */
    public function testWhileTheImportRunsEveryTableWaits(): void
    {
        $this->skipWhenForced();
        $suffix = $this->suffix();
        $new = 'hyb_pod_wn_' . $suffix;
        $tgt = 'hyb_pod_wt_' . $suffix;
        $json = ['custom_tables' => [
            ['table_name' => $new, 'table_view_name' => $new, 'description' => '', 'options' => [],
                'custom_columns' => [
                    ['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []],
                    ['column_name' => 'ref', 'column_view_name' => 'ref', 'column_type' => ColumnType::SELECT_TABLE,
                        'options' => ['select_target_table_name' => $tgt]],
                ]],
            ['table_name' => $tgt, 'table_view_name' => $tgt, 'description' => '', 'options' => [],
                'custom_columns' => [['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []]]],
        ]];
        $importer = new class () extends TemplateImporter {
            /** @var array<string, bool> */
            public $seen = [];

            protected function initializeCreatedAsPhysical(array $table_names, bool $byExment = false): void
            {
                // the moment before the initialization: what a request of the API meets now
                foreach ($table_names as $name) {
                    \Exceedone\Exment\Model\System::clearCache();
                    $table = CustomTable::query()->where('table_name', $name)->first();
                    $this->seen[$name] = $table instanceof CustomTable && TableStorage::refusesDataAccessOf($table);
                }
                parent::initializeCreatedAsPhysical($table_names, $byExment);
            }
        };
        $importer->setStorageMode(StorageMode::PHYSICAL)->import($json);

        $this->assertSame([$new => true, $tgt => true], $importer->seen,'both tables exist and refuse their data (503) until they are initialized');
        foreach ([$new, $tgt] as $name) {
            $this->assertStorage(StorageState::CLEANED, $this->fresh($name), "$name is ready when the import returns");
        }
    }

    /**
     * 201, or 503 with Retry-After while the table is prepared; never 404 (the table is not there) nor 500.
     *
     * @param \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function assertReadyOrWaiting(\Illuminate\Testing\TestResponse $response, string $name): void
    {
        $status = $response->getStatusCode();
        $this->assertContains($status, [201, 503], "$name: 201, or 503 while it is prepared - got $status " . substr((string)$response->getContent(), 0, 300));
        if ($status === 503) {
            $response->assertHeader('Retry-After');
        }
    }

    /**
     * A new table to be made physical is inserted already closed to its data (initializing, in the same INSERT): a
     * request before its initialization gets 503 with Retry-After from the API, never a table that takes rows.
     */
    public function testANewTableIsInsertedClosedToItsData(): void
    {
        $this->skipWhenForced();
        $name = 'hyb_pod_n_' . $this->suffix();
        NewTableStorage::claimNewRows(true, function () use ($name) {
            CustomTable::create(['table_name' => $name, 'table_view_name' => $name, 'options' => ['search_enabled' => 1]]);
        });
        $table = $this->fresh($name);
        $this->assertSame([StorageMode::JSON, StorageState::INITIALIZING], [TableStorage::fresh($table)->mode(), TableStorage::fresh($table)->state()], 'inserted initializing');
        $table->createTable();
        $this->addColumn($table, 'title', ColumnType::TEXT);

        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->post(exment_api_urls('api', 'data', $name), ['value' => ['title' => 'Too early']])
            ->assertStatus(503)->assertHeader('Retry-After');

        $this->assertNull(NewTableStorage::apply($this->fresh($name), StorageMode::PHYSICAL, 1));
        $this->assertStorage(StorageState::CLEANED, $this->fresh($name), 'published physical only, as the claim asked');
        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->post(exment_api_urls('api', 'data', $name), ['value' => ['title' => 'Alpha']])
            ->assertStatus(201);
    }

    /**
     * An import that fails after it made its tables (they are claimed for their initialization) leaves no table closed
     * to its data: they go back to JSON tables that take rows, and the error goes on (the screen shows it).
     */
    public function testAFailedImportLeavesNoInitializingTable(): void
    {
        $this->skipWhenForced();
        $name = 'hyb_pod_x_' . $this->suffix();
        $importer = new class () extends TemplateImporter {
            protected function initializeCreatedAsPhysical(array $table_names, bool $byExment = false): void
            {
                throw new \Exceedone\Exment\Exceptions\StorageConversionException('the initialization failed (test)', []);
            }
        };
        try {
            $importer->setStorageMode(StorageMode::PHYSICAL)->import($this->template($name));
            $this->fail('the import fails');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertStringContainsString('the initialization failed (test)', $ex->getMessage(), 'the reason goes on');
        }
        $table = $this->fresh($name);
        $this->assertTrue(TableStorage::fresh($table)->isJson(), 'released: a JSON table');
        $this->assertSame(0, DB::table('custom_tables')->where('table_name', $name)->where('storage_state', StorageState::INITIALIZING)->count(), 'not left initializing');
        $id = $this->saveRow($table, ['title' => 'Alpha', 'amount' => 1]);
        $this->assertSame('Alpha', $this->rawJson($table, $id)['title'] ?? null, 'it takes rows');
    }

    /**
     * A template with a column type Exment does not know: refused with the reason, and no table is left closed to its
     * data - the import stops before it makes anything; and a failure after an INSERT (a column that cannot be made)
     * releases the tables the import claimed (absent, or JSON tables that take rows).
     */
    public function testAnUnknownColumnTypeLeavesNoInitializingTable(): void
    {
        $this->skipWhenForced();
        $suffix = $this->suffix();
        $tgt = 'hyb_pod_bt_' . $suffix;
        $new = 'hyb_pod_bn_' . $suffix;
        $json = ['custom_tables' => [
            ['table_name' => $tgt, 'table_view_name' => $tgt, 'description' => '', 'options' => [],
                'custom_columns' => [['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []]]],
            ['table_name' => $new, 'table_view_name' => $new, 'description' => '', 'options' => [],
                'custom_columns' => [
                    ['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => []],
                    ['column_name' => 'odd', 'column_view_name' => 'odd', 'column_type' => 'no_such_type', 'options' => []],
                ]],
        ]];
        try {
            (new TemplateImporter())->setStorageMode(StorageMode::PHYSICAL)->import($json);
            $this->fail('an unknown column type is refused');
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            $this->assertStringContainsString('no_such_type', $ex->getMessage(), 'the reason is told');
        }
        $this->assertSame(0, DB::table('custom_tables')->whereIn('table_name', [$tgt, $new])->count(), 'nothing was made');

        // a failure after the INSERT of claimed rows (inside claimNewRows): they are released
        $name = 'hyb_pod_bf_' . $suffix;
        $thrown = null;
        try {
            NewTableStorage::claimNewRows(true, function () use ($name) {
                CustomTable::create(['table_name' => $name, 'table_view_name' => $name, 'options' => []]);
                throw new \RuntimeException('a failure after the INSERT (test)');
            });
        } catch (\RuntimeException $ex) {
            $thrown = $ex->getMessage();
        }
        $this->assertSame('a failure after the INSERT (test)', $thrown, 'the failure goes on');
        $this->assertSame(0, DB::table('custom_tables')->where('table_name', $name)->where('storage_state', StorageState::INITIALIZING)->count(), 'not left initializing');
        $table = $this->fresh($name);
        $this->assertTrue(TableStorage::fresh($table)->isJson(), 'released: a JSON table');
        $table->createTable();
        $this->addColumn($table, 'title', ColumnType::TEXT);
        $id = $this->saveRow($this->fresh($name), ['title' => 'Alpha']);
        $this->assertSame('Alpha', $this->rawJson($this->fresh($name), $id)['title'] ?? null, 'it takes rows');
    }

    /**
     * A new table claimed for its initialization (right after the import made it, before its columns are finished)
     * refuses its data until it is published, then takes it: a row written meanwhile cannot leave it JSON.
     */
    public function testAClaimedTableWaitsForItsInitialization(): void
    {
        $this->skipWhenForced();
        $name = 'hyb_pod_w_' . $this->suffix();
        (new TemplateImporter())->setStorageMode(StorageMode::JSON)->import($this->template($name));
        $table = $this->fresh($name);
        $this->assertTrue(TableStorage::fresh($table)->isJson());

        $this->assertTrue(app(\Exceedone\Exment\Services\Storage\PhysicalTableInitializer::class)->claimNew($table, 1, true));
        $table = $this->fresh($name);
        $this->assertSame(StorageState::INITIALIZING, TableStorage::fresh($table)->state());
        try {
            $this->saveRow($table, ['title' => 'Too early']);
            $this->fail('the data of a claimed table is refused');
        } catch (\Exceedone\Exment\Exceptions\TableInitializingException $ex) {
            $this->assertSame($name, $ex->tableName());
        }
        // a column added meanwhile (the import finishes its columns after the claim)
        $this->addColumn($table, 'late', ColumnType::TEXT);

        $this->assertNull(NewTableStorage::apply($this->fresh($name), StorageMode::PHYSICAL, 1));
        $table = $this->fresh($name);
        $this->assertStorage(StorageState::CLEANED, $table, 'published as asked by the claim');
        $id = $this->saveRow($table, ['title' => 'Alpha', 'late' => 'kept']);
        $this->assertSame('kept', $this->typed($table, $id, 'late'));
    }

    /**
     * The table screen: the table is made first (NewTableStorage::apply), its columns afterwards. The columns of a
     * table without the copy are added and deleted; "holds values" reads the typed columns.
     */
    public function testTheColumnsOfATableWithoutTheCopy(): void
    {
        $name = 'hyb_pod_s_' . $this->suffix();
        CustomTable::create(['table_name' => $name, 'table_view_name' => $name, 'options' => ['search_enabled' => 1]]);
        $table = $this->fresh($name);
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $modelClass */
        $modelClass = ltrim(getModelName($table, true), '\\');
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$name => $modelClass]);
        $table->createTable();
        $this->assertNull(NewTableStorage::apply($this->fresh($name), StorageMode::PHYSICAL, 1));
        $table = $this->fresh($name);
        $this->assertStorage(StorageState::CLEANED, $table, 'the table screen: physical only');

        $this->addColumn($table, 'title', ColumnType::TEXT);
        $this->addColumn($table, 'note', ColumnType::TEXT);
        $this->addColumn($table, 'unused', ColumnType::TEXT);
        $table = $this->fresh($name);
        $db = getDBTableName($table);
        foreach (['title', 'note', 'unused'] as $column) {
            $this->assertTrue(Schema::hasColumn($db, PhysicalNaming::stagingColumn(CustomColumn::getEloquent($column, $table))), "the typed column of $column is added");
        }
        $this->assertStorage(StorageState::CLEANED, $table, 'still without the copy');

        $id = $this->saveRow($table, ['title' => 'Alpha', 'note' => 'kept']);
        $this->assertArrayNotHasKey('note', $this->rawJson($table, $id));
        $this->assertSame('kept', $this->typed($table, $id, 'note'));

        // the values are in the typed columns: the check of "holds values" reads them there
        $lifecycle = app(PhysicalColumnLifecycle::class);
        $this->assertTrue($lifecycle->holdsValues($table, 'note'), 'a value in the typed column');
        $this->assertFalse($lifecycle->holdsValues($table, 'unused'), 'no value');

        // a column may be deleted (its typed column dropped: the job runs in the call)
        $table = $this->fresh($name);
        $unused = CustomColumn::getEloquent('unused', $table);
        $typed = PhysicalNaming::stagingColumn($unused);
        $unused->delete();
        System::clearCache();
        $this->assertFalse(Schema::hasColumn($db, $typed), 'the typed column of a deleted column is dropped');

        $table = $this->fresh($name);
        /** @var CustomValue $model */
        $model = $table->getValueModel()->find($id);
        $this->assertSame('kept', $model->getValue('note'));
        $this->assertSame('Alpha', $model->getValue('title'));
    }

    /**
     * 8.0.0: a system table a new install makes in typed columns keeps the JSON copy (PHYSICAL_READ) while a new table
     * of the user is physical only.
     */
    public function testANewSystemTableKeepsTheCopy(): void
    {
        $this->skipWhenForced();
        $name = 'hyb_pod_y_' . $this->suffix();
        (new TemplateImporter())->setStorageMode(StorageMode::JSON)->import($this->template($name));
        DB::table('custom_tables')->where('table_name', $name)->update(['system_flg' => 1]);
        $table = $this->fresh($name);
        $this->assertTrue(\Exceedone\Exment\Services\Storage\ConversionEligibility::isSystemTable($table));
        $this->assertTrue(TableStorage::fresh($table)->isJson());

        // just made (the install: NewTableStorage::apply, as the system template, LINE and the safety check call it)
        $this->assertNull(NewTableStorage::apply($table, StorageMode::PHYSICAL, 1));
        $table = $this->fresh($name);
        $this->assertStorage(StorageState::PHYSICAL_READ, $table, 'a system table keeps the copy');
        $this->assertFalse($this->publishedPhysicalOnly($table));
        $id = $this->saveRow($table, ['title' => 'Alpha', 'amount' => 12]);
        $this->assertSame('Alpha', $this->rawJson($table, $id)['title'] ?? null, 'the JSON copy is written');
    }

    /**
     * 8.0.0: the tables Exment itself makes - its system template at the install and the update (information is one,
     * with system_flg 0) - keep the JSON copy; the same template imported by a user is physical only.
     */
    public function testTheTablesOfExmentsOwnTemplateKeepTheCopy(): void
    {
        $this->skipWhenForced();
        $suffix = $this->suffix();
        $own = $this->template('hyb_pod_e_' . $suffix, ['system_flg' => '0']); // as information in the system template
        (new TemplateImporter())->setStorageMode(StorageMode::PHYSICAL)->import($own, true);
        $table = $this->fresh('hyb_pod_e_' . $suffix);
        $this->assertFalse(\Exceedone\Exment\Services\Storage\ConversionEligibility::isSystemTable($table), 'not a system table by its flag');
        $this->assertStorage(StorageState::PHYSICAL_READ, $table, 'a table of the template of Exment keeps the copy');

        $user = $this->template('hyb_pod_f_' . $suffix);
        (new TemplateImporter())->setStorageMode(StorageMode::PHYSICAL)->import($user);
        $this->assertStorage(StorageState::CLEANED, $this->fresh('hyb_pod_f_' . $suffix), 'the same imported by a user: physical only');
    }

    /** Off: a new table keeps the copy (PHYSICAL_READ), as before. */
    public function testTheSettingOffKeepsTheCopy(): void
    {
        $this->skipWhenForced();
        config(['exment.storage_physical_only' => false]);
        $this->assertFalse(PhysicalOnlyDefault::enabled());
        $name = 'hyb_pod_o_' . $this->suffix();
        (new TemplateImporter())->import($this->template($name));
        $table = $this->fresh($name);
        $this->assertStorage(StorageState::PHYSICAL_READ, $table, 'off: the copy is kept');
        $this->assertFalse($this->publishedPhysicalOnly($table));

        $id = $this->saveRow($table, ['title' => 'Alpha', 'amount' => 12]);
        $raw = $this->rawJson($table, $id);
        $this->assertSame('Alpha', $raw['title'] ?? null, 'the JSON copy is written');
        $this->assertSame('Alpha', $this->typed($table, $id, 'title'));
    }

    /** SQL Server: the copy is kept whatever the setting (physical only is verified on MySQL / MariaDB only). */
    public function testSqlServerKeepsTheCopy(): void
    {
        $this->skipWhenForced();
        StorageDefaults::$driverForTest = 'sqlsrv';
        try {
            $this->assertFalse(PhysicalOnlyDefault::enabled(), 'not on SQL Server');
            $this->assertFalse(PhysicalOnlyDefault::forPluginConfig([PhysicalOnlyPlugins::READY_KEY => true]));
            $name = 'hyb_pod_q_' . $this->suffix();
            (new TemplateImporter())->setStorageMode(StorageMode::PHYSICAL)->setPhysicalOnly(true)->import($this->template($name));
            $this->assertStorage(StorageState::PHYSICAL_READ, $this->fresh($name), 'asked for physical only on SQL Server: the copy is kept');
        } finally {
            StorageDefaults::$driverForTest = null;
        }
    }

    /**
     * The tables of a plugin: physical only only when its config.json says "storage_physical_only_ready": true (and
     * "storage_column_ready": true makes them typed at all). The templates in the zip of a plugin
     * (PluginInstaller::templateInstall) and the tables its code creates (a class of the plugin on the stack).
     */
    public function testAPluginTableIsPhysicalOnlyOnlyWhenItSaysSo(): void
    {
        $this->skipWhenForced();
        // what the installer passes for the templates in the zip of a plugin
        $this->assertFalse(PhysicalOnlyDefault::forPluginConfig([]), 'nothing said: the copy');
        $this->assertFalse(PhysicalOnlyDefault::forPluginConfig(['storage_column_ready' => true]), 'typed but not physical only: the copy');
        $this->assertFalse(PhysicalOnlyDefault::forPluginConfig([PhysicalOnlyPlugins::READY_KEY => false]));
        $this->assertTrue(PhysicalOnlyDefault::forPluginConfig(['storage_column_ready' => true, PhysicalOnlyPlugins::READY_KEY => true]));
        $this->assertTrue(PhysicalOnlyDefault::forPluginConfig([PhysicalOnlyPlugins::READY_KEY => 'true']));
        config(['exment.storage_physical_only' => false]);
        $this->assertFalse(PhysicalOnlyDefault::forPluginConfig([PhysicalOnlyPlugins::READY_KEY => true]), 'the site is off: the copy');
        config(['exment.storage_physical_only' => true]);

        $suffix = $this->suffix();
        // the templates of a zip: the mode and physical only as the installer sets them from config.json
        foreach (['z0' => [['storage_column_ready' => true], StorageState::PHYSICAL_READ], 'z1' => [['storage_column_ready' => true, PhysicalOnlyPlugins::READY_KEY => true], StorageState::CLEANED]] as $key => [$json, $state]) {
            $name = 'hyb_pod_' . $key . '_' . $suffix;
            (new TemplateImporter())->setStorageMode(NewTableStorage::forPluginConfig($json))
                ->setPhysicalOnly(PhysicalOnlyDefault::forPluginConfig($json))->import($this->template($name));
            $this->assertStorage($state, $this->fresh($name), "the zip of a plugin ($key)");
        }

        // the code of a plugin (its setup imports a template): the options of the installed plugin decide
        require_once __DIR__ . '/../fixtures/StoragePluginProbe.php';
        $plugin = new Plugin();
        $plugin->plugin_name = 'ExmentStorageProbe';
        $plugin->plugin_view_name = 'Storage probe';
        $plugin->uuid = 'c7a1f4b3-4368-4d2e-8f9b-91b1d1e1f1a1';
        $plugin->author = 'Exment';
        $plugin->version = '1.0.0';
        $plugin->plugin_types = 'page';
        $plugin->active_flg = true;
        $cases = [
            'c' => [['storage_column_ready' => true], StorageMode::PHYSICAL, StorageState::PHYSICAL_READ, 'typed, not physical only: the copy'],
            'p' => [['storage_column_ready' => true, PhysicalOnlyPlugins::READY_KEY => true], StorageMode::PHYSICAL, StorageState::CLEANED, 'both: physical only'],
            'x' => [['storage_column_ready' => null, PhysicalOnlyPlugins::READY_KEY => true], StorageMode::JSON, StorageState::JSON, 'physical only without storage_column_ready: JSON'],
        ];
        try {
            foreach ($cases as $key => [$options, $mode, $state, $label]) {
                $plugin->options = $options;
                $plugin->save();
                $name = 'hyb_pod_p' . $key . '_' . $suffix;
                \App\Plugins\ExmentStorageProbe\StoragePluginProbe::import($this->template($name));
                $storage = TableStorage::fresh($this->fresh($name));
                $this->assertSame([$mode, $state], [$storage->mode(), $storage->state()], $label);
            }
            // a plugin that asks for the default of the site: typed, and still the copy without the key
            // (a key set to null goes: the saving of the options keeps the keys it is not given)
            $plugin->options = ['storage_column_ready' => null, PhysicalOnlyPlugins::READY_KEY => null];
            $plugin->save();
            $name = 'hyb_pod_pd_' . $suffix;
            \App\Plugins\ExmentStorageProbe\StoragePluginProbe::import($this->template($name), NewTableStorage::SITE_DEFAULT);
            $this->assertStorage(StorageState::PHYSICAL_READ, $this->fresh($name), 'the default of the site asked by a plugin: the copy');
        } finally {
            $plugin->delete();
        }

        // a table the user creates follows the site
        $name = 'hyb_pod_u_' . $suffix;
        (new TemplateImporter())->import($this->template($name));
        $this->assertStorage(StorageState::CLEANED, $this->fresh($name), 'the user: physical only');
    }
}
