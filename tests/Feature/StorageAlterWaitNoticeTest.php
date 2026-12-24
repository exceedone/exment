<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\AlterWaitNotice;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Illuminate\Support\Facades\DB;

/**
 * MariaDB copies a table to add a column to it while it has an index on a virtual column: told before, on a large table only.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageAlterWaitNoticeTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column', 'exment.storage_alter_wait_rows' => 3]);
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    private function table(string $state, bool $search): CustomTable
    {
        config(['exment.storage_physical_only' => $state === StorageState::CLEANED]);
        $name = 'hyb_wait_' . substr(md5(uniqid('', true)), 0, 6);
        (new TemplateImporter())->setStorageMode($state === StorageState::JSON ? StorageMode::JSON : StorageMode::PHYSICAL)->import(['custom_tables' => [[
            'table_name' => $name, 'table_view_name' => $name, 'description' => '', 'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
            'custom_columns' => [['column_name' => 'title', 'column_view_name' => 'title', 'column_type' => ColumnType::TEXT, 'options' => $search ? ['index_enabled' => '1'] : []]],
        ]]]);
        for ($i = 0; $i < 6; $i++) {
            $this->fresh($name)->getValueModel()->setValue(['title' => "t$i"])->save();
        }
        DB::statement('analyze table ' . DB::connection()->getQueryGrammar()->wrapTable(getDBTableName($this->fresh($name))));
        $table = $this->fresh($name);
        $this->assertSame($state, TableStorage::fresh($table)->state());
        return $table;
    }

    /** Whether the database copies the table for a new column: asked of the database itself */
    private function copies(CustomTable $table): bool
    {
        $db = DB::connection()->getQueryGrammar()->wrapTable(getDBTableName($table));
        try {
            DB::statement("alter table $db add column zz_try int null, algorithm=instant");
        } catch (\Illuminate\Database\QueryException $ex) {
            return true;
        }
        DB::statement("alter table $db drop column zz_try");
        return false;
    }

    /** @return array<string, array{0: string, 1: bool}> the state of the table, and whether its text has the search index */
    public static function tables(): array
    {
        return ['JSON' => [StorageState::JSON, true], 'with the copy' => [StorageState::PHYSICAL_READ, true],
            'typed columns only' => [StorageState::CLEANED, true], 'typed columns only, no text to search' => [StorageState::CLEANED, false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tables')]
    public function testItIsToldWhereTheDatabaseCopiesTheTableAndOnlyForALargeOne(string $state, bool $search): void
    {
        $isMariaDb = PhysicalSchemaManager::driverFamily() === 'mariadb';
        $table = $this->table($state, $search);
        $told = $isMariaDb && $state !== StorageState::JSON && $this->copies($table);
        $this->assertSame($told, AlterWaitNotice::of($table) !== null);
        if ($state === StorageState::PHYSICAL_READ) {
            $this->assertSame($isMariaDb, $told, 'a table with the copy: always on MariaDB');
        }

        $url = admin_url('column/' . $table->table_name);
        // the words of the question are set for the request; here both are in one process
        $create = strval($this->get("$url/create")->assertOk()->getContent());
        $list = strval($this->get($url)->assertOk()->getContent());
        foreach ([$list, $create] as $page) {
            $this->assertStringContainsString($table->table_name, $page);
            $this->assertSame($told, strpos($page, 'id="exment-alter-wait"') !== false);
        }
        $this->assertSame($told, strpos(strval(AlterWaitNotice::templateMessage()), strval($table->table_view_name)) !== false);
        $this->assertNotSame('admin.delete', trans('admin.delete'), 'the other words of the group are still there');
        if (!$told) {
            // deleting a column waits everywhere: in the question of the delete button only
            $delete = esc_html(exmtrans('storage_conversion.alter_wait_delete')) . '</span></span>"';
            $this->assertStringContainsString($delete, $list);
            $this->assertStringNotContainsString($delete, $create);
            config(['exment.storage_alter_wait_rows' => 100]);
            $this->assertNull(AlterWaitNotice::deleteMessage($table), 'a small table');
            return;
        }
        $this->assertStringContainsString('id="exment-alter-wait-template"', strval($this->get(admin_url('template'))->assertOk()->getContent()));
        $message = AlterWaitNotice::message($table);
        $this->assertStringContainsString(esc_html($message) . '</span></span>"', $list, 'the delete button asks with it');
        $this->assertStringContainsString('data-title="' . esc_html(exmtrans('storage_conversion.alter_wait_title')) . '"', $create, 'the words of the question (alter-wait.js)');
        $this->assertStringContainsString('js/alter-wait.js', $create);
        $this->assertSame($state === StorageState::PHYSICAL_READ, strpos(strval($message), strval(exmtrans('storage_conversion.alter_wait_copy'))) !== false);
        config(['exment.storage_alter_wait_rows' => 100]);
        $this->assertNull(AlterWaitNotice::message($table), 'a small table');
    }

    /** The search index of a long text turned on: its sort column keeps the text, and MariaDB before 11.2 holds the saves for it */
    public function testTheSearchIndexOfALongTextIsToldWhereItHoldsTheSaves(): void
    {
        $table = $this->table(StorageState::CLEANED, false);
        $column = \Exceedone\Exment\Model\CustomColumn::getEloquent('title', $table);
        $this->assertInstanceOf(\Exceedone\Exment\Model\CustomColumn::class, $column);
        $version = strval(DB::selectOne('select version() as v')->v ?? '');
        $told = PhysicalSchemaManager::driverFamily() === 'mariadb' && version_compare($version, '11.2', '<');
        $this->assertSame($told, AlterWaitNotice::searchMessage($table) !== null);
        $edit = strval($this->get(admin_url('column/' . $table->table_name . '/' . $column->id . '/edit'))->assertOk()->getContent());
        $this->assertSame($told, strpos($edit, 'id="exment-alter-wait-search" data-types="text"') !== false);
        $this->assertStringNotContainsString('id="exment-alter-wait"', $edit, 'a column is added and deleted at once');
        $this->assertTrue(AlterWaitNotice::searchAddsColumn($column));

        $column->setOption('index_enabled', '1');
        $column->save();
        $table = $this->fresh($table->table_name);
        $this->assertNull(AlterWaitNotice::of($table), 'also with the sort column: it is stored on MariaDB');
        $this->assertFalse(AlterWaitNotice::searchAddsColumn(\Exceedone\Exment\Model\CustomColumn::getEloquent('title', $table)));
        $this->assertNull(AlterWaitNotice::searchMessage($this->table(StorageState::PHYSICAL_READ, true)), 'a table with the copy: a virtual column, at once');
    }

    public function testTheSecondsGrowWithTheRecords(): void
    {
        $seconds = new \ReflectionMethod(AlterWaitNotice::class, 'seconds');
        $this->assertSame([5, 35, 70], [$seconds->invoke(null, 100000, false), $seconds->invoke(null, 1000000, false), $seconds->invoke(null, 2000000, false)]);
        $this->assertSame([10, 80, 160], [$seconds->invoke(null, 100000, true), $seconds->invoke(null, 1000000, true), $seconds->invoke(null, 2000000, true)]);
    }
}
