<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataArchive;
use Exceedone\Exment\Model\DataArchiveEvent;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataArchive\ArchiveException;
use Exceedone\Exment\Services\DataArchive\ArchiveStore;
use Exceedone\Exment\Services\DataArchive\DataArchiver;
use Exceedone\Exment\Services\DataArchive\TableArchiver;
use Exceedone\Exment\Services\DataArchive\TableRows;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The data archive of a whole table (ISS02970, part 3): the definition, the rows, their files,
 * comments and history go into one archive and the table is deleted; a restore makes it again.
 *
 * Tables are made and dropped, which commits in MySQL: no DatabaseTransactions. What a test makes
 * (its tables, the archives and their files, the menus, the records) is removed in tearDown.
 */
class DataArchiveWholeTableTest extends FeatureTestBase
{
    protected const TABLE = 'zz_iss2970_whole';
    protected const OTHER = 'zz_iss2970_other';
    protected const DIR = 'iss2970_whole_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->removeAll();
        DataArchive::forgetTableExists();
        System::data_archive_driver(ArchiveStore::DRIVER_LOCAL);
        System::clearCache();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        $this->removeAll();
        System::features([]);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function removeAll(): void
    {
        System::clearCache();
        $sources = [TableArchiver::keyOf(static::TABLE), TableArchiver::keyOf(static::OTHER)];
        foreach (DataArchive::query()->whereIn('source', $sources)->get() as $archive) {
            try {
                ArchiveStore::delete(strval($archive->disk), strval($archive->path));
            } catch (\Throwable $e) {
            }
            DataArchiveEvent::query()->where('data_archive_id', $archive->id)->delete();
            $archive->delete();
        }
        DataArchiveEvent::query()->whereIn('source', $sources)->delete();
        foreach ([static::OTHER, static::TABLE] as $name) {
            $table = CustomTable::query()->where('table_name', $name)->first();
            if (isset($table)) {
                CustomRelation::query()->where('parent_custom_table_id', $table->id)->orWhere('child_custom_table_id', $table->id)->delete();
                $table->delete();
            }
            Menu::query()->where('menu_name', $name)->delete();
            DB::table('files')->where('parent_type', $name)->delete();
            DB::table('revisions')->where('revisionable_type', $name)->delete();
            $comment = CustomTable::getEloquent(SystemTableName::COMMENT);
            DB::table(getDBTableName($comment))->where('parent_type', $name)->delete();
        }
        try {
            TableRows::disk()->deleteDirectory(static::DIR);
        } catch (\Throwable $e) {
        }
        System::clearCache();
    }

    /**
     * A small table, made as a template installs it (so it has its default form and view).
     */
    protected function makeTable(string $name): CustomTable
    {
        $json = [
            'template_name' => $name,
            'custom_tables' => [[
                'table_name' => $name, 'table_view_name' => $name . ' view', 'description' => null,
                'system_flg' => '0', 'showlist_flg' => '1', 'order' => '0',
                'options' => ['icon' => 'fa-table', 'color' => null, 'revision_flg' => '1', 'revision_count' => '100', 'comment_flg' => '1', 'attachment_flg' => '1', 'search_enabled' => '1', 'one_record_flg' => '0', 'all_user_editable_flg' => '0', 'all_user_viewable_flg' => '0', 'all_user_accessable_flg' => '0'],
                'custom_columns' => [
                    ['column_name' => 'title', 'column_view_name' => 'Title', 'column_type' => ColumnType::TEXT, 'system_flg' => '0', 'order' => '1', 'options' => ['required' => '0', 'index_enabled' => '1', 'use_label_flg' => '1', 'string_length' => '256']],
                    ['column_name' => 'amount', 'column_view_name' => 'Amount', 'column_type' => ColumnType::INTEGER, 'system_flg' => '0', 'order' => '2', 'options' => ['required' => '0']],
                ],
            ]],
        ];
        (new TemplateImporter())->import($json);
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table);
        // its default form and view, as the screen makes them
        \Exceedone\Exment\Model\CustomForm::getDefault($table);
        \Exceedone\Exment\Model\CustomView::getAllData($table);
        System::clearCache();
        return $table;
    }

    /**
     * Rows (saved as the screen saves them: with their history), a file and a comment on the first.
     *
     * @return array<int, int> the ids
     */
    protected function rows(CustomTable $table): array
    {
        $ids = [];
        foreach ([['title' => 'first', 'amount' => 10], ['title' => 'second', 'amount' => 20]] as $value) {
            $row = $table->getValueModel();
            $row->setValue($value);
            $row->save();
            $ids[] = intval($row->id);
        }
        // a change, so the first row has a revision of an update too
        $first = $table->getValueModel($ids[0]);
        $first->setValue('amount', 11);
        $first->save();

        $uuid = (string)\Illuminate\Support\Str::uuid();
        DB::table('files')->insert([
            'uuid' => $uuid, 'local_dirname' => static::DIR, 'local_filename' => $uuid . '.txt', 'filename' => 'memo.txt',
            'parent_type' => $table->table_name, 'parent_id' => $ids[0], 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
        ]);
        TableRows::disk()->put(static::DIR . '/' . $uuid . '.txt', 'the memo of the whole table');
        $comment = CustomTable::getEloquent(SystemTableName::COMMENT);
        DB::table(getDBTableName($comment))->insert([
            'suuid' => short_uuid(), 'parent_type' => $table->table_name, 'parent_id' => $ids[0],
            'value' => json_encode(['comment_detail' => 'a comment of the whole table']), 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
        ]);
        return $ids;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function rowsOf(string $db): array
    {
        // without the generated columns of the indexes (column_<hash>): their names change with the
        // ids of the columns made again, their values come from "value"
        return DB::table($db)->orderBy('id')->get()->map(function ($row) {
            return array_filter((array)$row, function ($key) {
                return strpos(strval($key), 'column_') !== 0;
            }, ARRAY_FILTER_USE_KEY);
        })->all();
    }

    public function testATableGoesIntoAnArchiveAndComesBack(): void
    {
        $table = $this->makeTable(static::TABLE);
        $ids = $this->rows($table);
        $db = getDBTableName($table);
        $rows = $this->rowsOf($db);
        $columns = $table->custom_columns()->orderBy('column_name')->pluck('column_type', 'column_name')->all();
        $forms = $table->custom_forms()->count();
        $views = $table->custom_views()->withoutGlobalScope('showableViews')->count();
        $file = (array)DB::table('files')->where('parent_type', $table->table_name)->first();
        $revisions = DB::table('revisions')->where('revisionable_type', $table->table_name)->orderBy('id')->get()->map(function ($row) {
            return (array)$row;
        })->all();
        $comment = getDBTableName(CustomTable::getEloquent(SystemTableName::COMMENT));
        $this->assertGreaterThanOrEqual(3, count($revisions));
        $this->assertGreaterThan(0, $forms);
        $this->assertGreaterThan(0, $views);

        $preview = TableArchiver::preview($table);
        $this->assertSame(2, $preview['rows']);
        $this->assertSame(1, $preview['files']);
        $this->assertSame([], $preview['dependencies']['refuse']);

        $archive = TableArchiver::archive($table, 2, 1);
        $this->assertSame(DataArchive::KIND_TABLE, $archive->kind);
        $this->assertSame(DataArchive::STATUS_COMPLETED, $archive->status);
        $this->assertSame(2, intval($archive->row_count));
        $this->assertTrue(ArchiveStore::exists(strval($archive->disk), strval($archive->path)));

        // the table is gone, with what belonged to it
        System::clearCache();
        System::clearRequestSession();
        $this->assertNull(CustomTable::getEloquent(static::TABLE));
        $this->assertFalse(\Schema::hasTable($db));
        $this->assertFalse(DB::table('files')->where('uuid', $file['uuid'])->exists());
        $this->assertFalse(TableRows::disk()->exists(TableRows::pathOf($file)));
        $this->assertSame(0, DB::table($comment)->where('parent_type', static::TABLE)->count());
        $this->assertSame(0, DB::table('revisions')->where('revisionable_type', static::TABLE)->count());

        // back: the table, its columns, forms and views, the rows with the same ids and values
        $preview = TableArchiver::restorePreview($archive);
        $this->assertFalse($preview['exists']);
        $this->assertSame(2, $preview['insert']);
        $this->assertSame(2, DataArchiver::restore($archive, 1));
        System::clearCache();
        System::clearRequestSession();
        $back = CustomTable::getEloquent(static::TABLE);
        $this->assertNotNull($back);
        $this->assertSame($columns, $back->custom_columns()->orderBy('column_name')->pluck('column_type', 'column_name')->all());
        $this->assertSame($forms, $back->custom_forms()->count());
        $this->assertSame($views, $back->custom_views()->withoutGlobalScope('showableViews')->count());
        $this->assertEquals($rows, $this->rowsOf(getDBTableName($back)));
        $this->assertSame($ids, array_map('intval', array_column($this->rowsOf(getDBTableName($back)), 'id')));
        $this->assertSame('first', strval($back->getValueModel($ids[0])->getValue('title')));
        $this->assertSame(11, intval($back->getValueModel($ids[0])->getValue('amount')));

        // the file, the comment and the history
        $this->assertTrue(DB::table('files')->where('uuid', $file['uuid'])->exists());
        $this->assertSame('the memo of the whole table', TableRows::disk()->get(TableRows::pathOf($file)));
        $this->assertSame(1, DB::table($comment)->where('parent_type', static::TABLE)->where('parent_id', $ids[0])->count());
        $this->assertEquals($revisions, DB::table('revisions')->where('revisionable_type', static::TABLE)->orderBy('id')->get()->map(function ($row) {
            return (array)$row;
        })->all());
        $this->assertSame(DataArchive::STATUS_RESTORED, $archive->refresh()->status);
    }

    public function testARelationOrASelectingColumnIsRefused(): void
    {
        $table = $this->makeTable(static::TABLE);
        $other = $this->makeTable(static::OTHER);

        // a relation
        (new CustomRelation())->forceFill([
            'parent_custom_table_id' => $table->id, 'child_custom_table_id' => $other->id, 'relation_type' => RelationType::ONE_TO_MANY,
        ])->save();
        System::clearCache();
        $refuse = TableArchiver::dependencies($table)['refuse'];
        $this->assertCount(1, $refuse);
        $this->assertStringContainsString($other->table_view_name, $refuse[0]);
        try {
            TableArchiver::archive($table, null, 1);
            $this->fail('a table with a relation was archived');
        } catch (ArchiveException $e) {
            $this->assertStringContainsString($other->table_view_name, $e->text());
        }
        $this->assertNotNull(CustomTable::getEloquent(static::TABLE));
        CustomRelation::query()->where('parent_custom_table_id', $table->id)->delete();
        System::clearCache();

        // a column of another table selects it
        $column = new CustomColumn();
        $column->forceFill([
            'suuid' => short_uuid(), 'custom_table_id' => $other->id, 'column_name' => 'ref', 'column_view_name' => 'Ref',
            'column_type' => ColumnType::SELECT_TABLE, 'options' => ['select_target_table' => $table->id],
        ])->save();
        System::clearCache();
        $refuse = TableArchiver::dependencies($table)['refuse'];
        $this->assertCount(1, $refuse);
        $this->assertStringContainsString('Ref', $refuse[0]);
        $this->expectException(ArchiveException::class);
        TableArchiver::archive($table, null, 1);
    }

    public function testARestoreIsRefusedWhileATableOfThatNameIsThere(): void
    {
        $table = $this->makeTable(static::TABLE);
        $this->rows($table);
        $archive = TableArchiver::archive($table, 2, 1);
        System::clearCache();

        $this->makeTable(static::TABLE);
        $preview = TableArchiver::restorePreview($archive);
        $this->assertTrue($preview['exists']);
        $this->assertSame(0, $preview['insert']);
        try {
            DataArchiver::restore($archive, 1);
            $this->fail('a restore went over a table of the same name');
        } catch (ArchiveException $e) {
            $this->assertStringContainsString(static::TABLE, $e->text());
        }
        $this->assertSame(0, DB::table(getDBTableName(CustomTable::getEloquent(static::TABLE)))->count());
        $this->assertSame(DataArchive::STATUS_COMPLETED, $archive->refresh()->status);
    }

    public function testThePage(): void
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $table = $this->makeTable(static::TABLE);
        $this->rows($table);
        System::features([DataArchiver::FEATURE => ['enabled' => true]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();

        $this->get(admin_url('data_archive') . '?tab=table&table=' . static::TABLE, $ajax)->assertOk()
            ->assertSee('id="data-archive-whole"', false)->assertSee('id="data-archive-whole-run"', false);

        // the confirm text is wrong: nothing happens
        $this->post(admin_urls('data_archive', 'table_archive'), ['table' => static::TABLE, 'expected' => 2, 'confirm' => 'wrong'], $ajax)->assertRedirect();
        System::clearCache();
        $this->assertNotNull(CustomTable::getEloquent(static::TABLE));
        $this->assertSame(0, DataArchive::query()->where('source', TableArchiver::keyOf(static::TABLE))->count());

        // a user who is not a system administrator: 403
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->post(admin_urls('data_archive', 'table_archive'), ['table' => static::TABLE, 'expected' => 2, 'confirm' => static::TABLE], $ajax)->assertStatus(403);
        System::clearCache();
        $this->assertNotNull(CustomTable::getEloquent(static::TABLE));

        // the name: archived and deleted
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->post(admin_urls('data_archive', 'table_archive'), ['table' => static::TABLE, 'expected' => 2, 'confirm' => static::TABLE], $ajax)
            ->assertRedirect(admin_url('data_archive') . '?tab=archives');
        System::clearCache();
        System::clearRequestSession();
        $this->assertNull(CustomTable::getEloquent(static::TABLE));
        $archive = DataArchive::query()->where('source', TableArchiver::keyOf(static::TABLE))->firstOrFail();
        $this->assertSame(DataArchive::STATUS_COMPLETED, $archive->status);
        $this->get(admin_url('data_archive') . '?tab=archives', $ajax)->assertOk()->assertSee('data-archive="' . $archive->id . '"', false)->assertSee(static::TABLE);
    }
}
