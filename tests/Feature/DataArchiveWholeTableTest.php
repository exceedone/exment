<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\ShareTargetType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewColumn;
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
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\StorageBulkWrite;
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
    protected const PARENT_MENU = 'zz_iss2970_parent';

    /**
     * The settings before the test: nothing is rolled back here, so they are put back as they
     * were (the tests after this one need the features they had, e.g. the file server).
     *
     * @var array<string, mixed>
     */
    protected $settings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->removeAll();
        System::clearCache();
        $this->settings = ['features' => System::features(), 'data_archive_driver' => System::data_archive_driver()];
        DataArchive::forgetTableExists();
        System::data_archive_driver(ArchiveStore::DRIVER_LOCAL);
        System::clearCache();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        $this->removeAll();
        if (count($this->settings) > 0) {
            System::features($this->settings['features']);
            System::data_archive_driver($this->settings['data_archive_driver']);
        }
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
        Menu::query()->where('menu_name', static::PARENT_MENU)->delete();
        TableArchiver::$notes = [];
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
        // a table without the JSON copy of the single-valued columns (physical only): "value" as Exment reads it
        // (publicOfStored), without the typed columns (pcol_<hash>), whose names change as those of the indexes
        $table = StorageBulkWrite::tableOf($db);
        $shadowless = ShadowlessQuery::appliesTo($table) ? $table : null;
        return DB::table($db)->orderBy('id')->get()->map(function ($row) use ($shadowless) {
            $data = (array)$row;
            if ($shadowless !== null) {
                $data['value'] = PublicValueResolver::publicOfStored($shadowless, $data);
            }
            return array_filter($data, function ($key) {
                return strpos(strval($key), 'column_') !== 0 && strpos(strval($key), PhysicalNaming::STAGING_PREFIX) !== 0;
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

    /**
     * A personal view of $table, owned by $owner (the id of a row of the users), shared with them.
     */
    protected function personalView(CustomTable $table, string $name, int $owner): CustomView
    {
        $view = new CustomView();
        $view->forceFill([
            'custom_table_id' => $table->id, 'view_view_name' => $name, 'view_type' => ViewType::USER, 'view_kind_type' => ViewKindType::DEFAULT,
        ])->save();
        $column = new CustomViewColumn();
        $column->forceFill([
            'custom_view_id' => $view->id, 'view_column_type' => ConditionType::COLUMN, 'view_column_table_id' => $table->id,
            'view_column_target_id' => CustomColumn::getEloquent('title', $table)->id, 'order' => 1,
        ])->save();
        DB::table('custom_views')->where('id', $view->id)->update(['created_user_id' => $owner]);
        DB::table('data_share_authoritables')->where('parent_id', $view->id)->where('parent_type', ShareTargetType::VIEW()->toString())->delete();
        DB::table('data_share_authoritables')->insert([
            'parent_id' => $view->id, 'parent_type' => ShareTargetType::VIEW()->toString(), 'authoritable_type' => Permission::DATA_SHARE_EDIT,
            'authoritable_user_org_type' => SystemTableName::USER, 'authoritable_target_id' => $owner,
        ]);
        return $view;
    }

    /** an archive with values that are not converted yet: converted when it comes back, the history too */
    public function testTheEncryptedColumnsAreEncryptedWhenItComesBack(): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        \Exceedone\Exment\Services\Encryption\DataKeys::reset();
        try {
            $table = $this->makeTable(static::TABLE);
            $this->rows($table);
            DB::table('custom_columns')->where('custom_table_id', $table->id)->where('column_name', 'title')->update(['options->encrypted' => '1', 'options->index_enabled' => '0']);
            System::clearCache();
            System::clearRequestSession();
            $archive = TableArchiver::archive($this->tableOf(static::TABLE), 2, 1);
            System::clearCache();
            System::clearRequestSession();
            $this->assertSame(2, DataArchiver::restore($archive, 1));
            System::clearCache();
            System::clearRequestSession();
            $table = $this->tableOf(static::TABLE);
            $this->assertSame(['title' => ['rows' => 0, 'revisions' => 0]], \Exceedone\Exment\Services\Encryption\PlainValues::count($table));
            $this->assertSame(['first', 'second'], $table->getValueModel()->newQuery()->orderBy('id')->get()->map(fn ($row) => $row->getValue('title'))->all());
        } finally {
            config(['exment.data_encryption_keys' => '']);
            \Exceedone\Exment\Services\Encryption\DataKeys::reset();
        }
    }

    private function tableOf(string $name): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    public function testTheTableCanBeUsedAsBeforeAfterARestore(): void
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $table = $this->makeTable(static::TABLE);
        $ids = $this->rows($table);
        $user1 = intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id);
        $this->personalView($table, 'mine of user1', $user1);
        $this->personalView($table, 'of a user gone', 999999);
        $parent = Menu::create(['parent_id' => 0, 'order' => 90, 'title' => 'iss2970 parent', 'menu_type' => MenuType::PARENT_NODE, 'menu_name' => static::PARENT_MENU, 'uri' => '#']);
        Menu::create(['parent_id' => $parent->id, 'order' => 3, 'title' => 'whole table menu', 'icon' => 'fa-table', 'uri' => static::TABLE, 'menu_type' => MenuType::TABLE, 'menu_name' => static::TABLE, 'menu_target' => $table->id]);
        $oldId = intval($table->id);
        System::clearCache();

        $archive = TableArchiver::archive($table, 2, 1);
        System::clearCache();
        $this->assertSame(0, Menu::query()->where('menu_type', MenuType::TABLE)->where('menu_target', $oldId)->count());

        $this->assertSame(2, DataArchiver::restore($archive, 1));
        System::clearCache();
        System::clearRequestSession();
        $back = CustomTable::getEloquent(static::TABLE);
        $this->assertNotNull($back);
        $this->assertNotSame($oldId, intval($back->id));

        // the menu item is back under its parent, pointing at the new table
        $menu = Menu::query()->where('menu_type', MenuType::TABLE)->where('menu_name', static::TABLE)->firstOrFail();
        $this->assertSame(intval($back->id), intval($menu->menu_target));
        $this->assertSame(intval($parent->id), intval($menu->parent_id));
        $this->assertSame('whole table menu', $menu->title);

        // the personal view is back with its owner and its share; the one whose owner is gone is not
        $mine = CustomView::withoutGlobalScopes()->where('custom_table_id', $back->id)->where('view_view_name', 'mine of user1')->firstOrFail();
        $this->assertSame(strval(ViewType::USER), strval($mine->view_type));
        $this->assertSame($user1, intval($mine->created_user_id));
        $this->assertSame(1, $mine->custom_view_columns()->count());
        $this->assertSame([$user1], DB::table('data_share_authoritables')->where('parent_id', $mine->id)->where('parent_type', ShareTargetType::VIEW()->toString())->pluck('authoritable_target_id')->map(function ($id) {
            return intval($id);
        })->all());
        $this->assertFalse(CustomView::withoutGlobalScopes()->where('custom_table_id', $back->id)->where('view_view_name', 'of a user gone')->exists());

        // told: the menu and the view that did not come back; no default was needed
        $notes = implode(' ', TableArchiver::$notes);
        $this->assertStringContainsString(strval(exmtrans('data_archive.whole_notes.menu_back')), $notes);
        $this->assertStringContainsString(strval(exmtrans('data_archive.whole_notes.view_owner_missing', ['view' => 'of a user gone'])), $notes);
        $this->assertStringNotContainsString(strval(exmtrans('data_archive.whole_notes.default_form')), $notes);
        $this->assertSame($notes, strval($archive->refresh()->message));

        // the form opens and the list shows the rows
        $this->get(admin_url('data/' . static::TABLE . '/create'), $ajax)->assertOk();
        $this->get(admin_url('data/' . static::TABLE), $ajax)->assertOk()->assertSee('first')->assertSee('second');
        $this->get(admin_url('data/' . static::TABLE . '/' . $ids[0]), $ajax)->assertOk()->assertSee('first');
    }

    public function testAFormAndAViewAreMadeWhenNoneCameBack(): void
    {
        $table = $this->makeTable(static::TABLE);
        $this->rows($table);
        foreach ($table->custom_forms()->get() as $form) {
            $form->delete();
        }
        foreach (CustomView::withoutGlobalScopes()->where('custom_table_id', $table->id)->get() as $view) {
            $view->delete();
        }
        System::clearCache();
        $this->assertSame(0, $table->custom_forms()->count());

        $archive = TableArchiver::archive($table, 2, 1);
        System::clearCache();
        $this->assertSame(2, DataArchiver::restore($archive, 1));
        System::clearCache();
        System::clearRequestSession();
        $back = CustomTable::getEloquent(static::TABLE);
        $this->assertGreaterThan(0, $back->custom_forms()->count());
        $this->assertGreaterThan(0, CustomView::withoutGlobalScopes()->where('custom_table_id', $back->id)->count());
        $message = strval($archive->refresh()->message);
        $this->assertStringContainsString(strval(exmtrans('data_archive.whole_notes.default_form')), $message);
        $this->assertStringContainsString(strval(exmtrans('data_archive.whole_notes.default_view')), $message);
        $this->assertStringContainsString(strval(exmtrans('data_archive.whole_notes.default_form')), strval(DataArchiveEvent::query()->where('data_archive_id', $archive->id)->where('action', 'restore')->value('detail')));

        // the page tells it too
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->get(admin_url('data/' . static::TABLE . '/create'), $ajax)->assertOk();
        $this->get(admin_url('data/' . static::TABLE), $ajax)->assertOk()->assertSee('second');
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
