<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataArchive;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataArchive\ArchiveStore;
use Exceedone\Exment\Services\DataArchive\DataArchiver;
use Exceedone\Exment\Services\DataArchive\TableRows;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\ValuePath;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The data archive of the rows of a custom table (ISS02970, part 2): with their files and
 * comments; the rows with child rows or in a relation n:n stay; the search; some rows back, then all.
 * The database is rolled back; the files are removed.
 */
class DataArchiveTableTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const BEFORE = '2002-01-01';
    protected const DIR = 'iss2970_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        DataArchive::forgetTableExists();
        System::data_archive_driver(ArchiveStore::DRIVER_LOCAL);
        System::data_archive_policies([]);
        System::clearCache();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        foreach (DataArchive::query()->get() as $archive) {
            ArchiveStore::delete(strval($archive->disk), strval($archive->path));
        }
        try {
            TableRows::disk()->deleteDirectory(static::DIR);
        } catch (\Throwable $e) {
        }
        DataArchiver::$now = null;
        System::features([]);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function table(string $name): CustomTable
    {
        $table = CustomTable::getEloquent($name);
        $this->assertNotNull($table);
        return $table;
    }

    /**
     * Make $count rows of $table old (2001), and give the first one a file and a comment.
     *
     * @return array<int, int> the ids
     */
    protected function oldRows(CustomTable $table, int $count, bool $belonging = true): array
    {
        $db = getDBTableName($table);
        $ids = DB::table($db)->whereNull('deleted_at')->orderBy('id')->limit($count)->pluck('id')->map(function ($id) {
            return intval($id);
        })->all();
        $this->assertCount($count, $ids);
        DB::table($db)->whereIn('id', $ids)->update(['updated_at' => '2001-06-01 10:00:00']);
        if ($belonging) {
            $uuid = (string)\Illuminate\Support\Str::uuid();
            DB::table('files')->insert([
                'uuid' => $uuid, 'local_dirname' => static::DIR, 'local_filename' => $uuid . '.txt', 'filename' => 'memo.txt',
                'parent_type' => $table->table_name, 'parent_id' => $ids[0], 'created_at' => '2001-06-01 10:00:00', 'updated_at' => '2001-06-01 10:00:00',
            ]);
            TableRows::disk()->put(static::DIR . '/' . $uuid . '.txt', 'the memo of iss2970');
            $comment = CustomTable::getEloquent(SystemTableName::COMMENT);
            DB::table(getDBTableName($comment))->insert([
                'suuid' => short_uuid(), 'parent_type' => $table->table_name, 'parent_id' => $ids[0],
                'value' => json_encode(['comment_detail' => 'a comment of iss2970']), 'created_at' => '2001-06-01 10:00:00', 'updated_at' => '2001-06-01 10:00:00',
            ]);
        }
        return $ids;
    }

    public function testRowsFilesAndCommentsGoAndComeBack(): void
    {
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $db = getDBTableName($table);
        $ids = $this->oldRows($table, 3);
        $file = (array)DB::table('files')->where('parent_type', $table->table_name)->where('parent_id', $ids[0])->where('local_dirname', static::DIR)->first();
        $path = TableRows::pathOf($file);
        $comment = getDBTableName(CustomTable::getEloquent(SystemTableName::COMMENT));
        $original = DB::table($db)->whereIn('id', $ids)->orderBy('id')->get()->map(function ($row) {
            return (array)$row;
        })->all();

        TableRows::savePolicy($table, ['date_column' => 'updated_at', 'older_days' => 0, 'trash_days' => 30]);
        System::clearCache();
        $source = TableRows::keyOf($table);
        $this->assertArrayHasKey($source, \Exceedone\Exment\Services\DataArchive\Sources::all());
        $this->assertSame(30, DataArchiver::policy($source)['trash_days']);

        $preview = DataArchiver::preview($source, Carbon::parse(static::BEFORE), 1);
        $this->assertSame(3, $preview['count']);
        $this->assertSame(['2001-06' => 3], $preview['months']);

        $archive = DataArchiver::archive($source, Carbon::parse(static::BEFORE), 3, 1);
        $this->assertSame(DataArchive::KIND_TABLE_ROWS, $archive->kind);
        $this->assertSame(intval($table->id), intval($archive->custom_table_id));
        $this->assertSame(3, $archive->deleted_count);
        $this->assertSame(0, DB::table($db)->whereIn('id', $ids)->count());
        $this->assertFalse(DB::table('files')->where('uuid', $file['uuid'])->exists());
        $this->assertFalse(TableRows::disk()->exists($path));
        $this->assertSame(0, DB::table($comment)->where('parent_type', $table->table_name)->where('parent_id', $ids[0])->count());

        // the search finds the row; only it comes back, with its file and comment
        $found = DataArchiver::search($archive, '', 50);
        $this->assertCount(3, $found['rows']);
        $one = DataArchiver::restore($archive, 1, [$ids[0]]);
        $this->assertSame(1, $one);
        $this->assertSame(1, DB::table($db)->whereIn('id', $ids)->count());
        $this->assertTrue(DB::table('files')->where('uuid', $file['uuid'])->exists());
        $this->assertSame('the memo of iss2970', TableRows::disk()->get($path));
        $this->assertSame(1, DB::table($comment)->where('parent_type', $table->table_name)->where('parent_id', $ids[0])->count());
        $this->assertSame(DataArchive::STATUS_COMPLETED, $archive->refresh()->status);

        // then the rest, as they were
        $this->assertSame(2, DataArchiver::restore($archive, 1));
        $this->assertSame(DataArchive::STATUS_RESTORED, $archive->refresh()->status);
        $back = DB::table($db)->whereIn('id', $ids)->orderBy('id')->get()->map(function ($row) {
            return (array)$row;
        })->all();
        $this->assertEquals($original, $back);
        $this->assertSame(1, DB::table('files')->where('uuid', $file['uuid'])->count());
    }

    /**
     * The search finds Japanese text in the json kept with \uXXXX (MariaDB keeps it as PHP wrote it),
     * and the rows come back as they were.
     */
    public function testTheSearchFindsTextKeptWithUnicodeEscapes(): void
    {
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $db = getDBTableName($table);
        $ids = $this->oldRows($table, 3, false);
        // written out as MariaDB keeps it (json_encode), as MySQL gives it, and another text
        // (the JSON as it is given: on a table in typed columns only, a write that leaves out the other columns is refused)
        ValuePath::asItIs(function () use ($db, $ids) {
            DB::table($db)->where('id', $ids[0])->update(['value' => '{"text":"りんごとみかん"}']);
            DB::table($db)->where('id', $ids[1])->update(['value' => json_encode(['text' => 'あおりんご'], JSON_UNESCAPED_UNICODE)]);
            DB::table($db)->where('id', $ids[2])->update(['value' => json_encode(['text' => 'ばなな'])]);
        });
        $original = DB::table($db)->whereIn('id', $ids)->orderBy('id')->pluck('value', 'id')->all();

        TableRows::savePolicy($table, ['date_column' => 'updated_at', 'older_days' => 0, 'trash_days' => 30]);
        System::clearCache();
        $archive = DataArchiver::archive(TableRows::keyOf($table), Carbon::parse(static::BEFORE), 3, 1);
        $this->assertSame(0, DB::table($db)->whereIn('id', $ids)->count());

        $idsOf = function (string $text) use ($archive): array {
            return array_map(function ($row) {
                return intval($row['id']);
            }, DataArchiver::search($archive, $text, 50)['rows']);
        };
        $this->assertSame([$ids[0], $ids[1]], $idsOf('りんご'));
        $this->assertSame([$ids[0]], $idsOf('みかん'));
        $this->assertSame([$ids[2]], $idsOf('ばなな'));
        $this->assertSame([], $idsOf('ぶどう'));
        $this->assertCount(3, $idsOf(''));

        $this->assertSame(3, DataArchiver::restore($archive, 1));
        if (ShadowlessQuery::appliesTo($table)) {
            // a table without the JSON copy of the single-valued columns (physical only): the archive kept the texts
            // written into the JSON, and they come back in the typed column (the JSON keeps no single value)
            $texts = DB::table($db)->whereIn('id', $ids)->orderBy('id')->get()->map(function ($row) use ($table) {
                return (PublicValueResolver::publicOfStored($table, (array)$row) ?? [])['text'] ?? null;
            })->all();
            $this->assertSame(['りんごとみかん', 'あおりんご', 'ばなな'], $texts);
            return;
        }
        $back = DB::table($db)->whereIn('id', $ids)->orderBy('id')->pluck('value', 'id')->all();
        $this->assertSame($original, $back);
        $this->assertSame(['text' => 'りんごとみかん'], json_decode(strval($back[$ids[0]]), true));
    }

    public function testTheRowsThatStay(): void
    {
        // rows with child rows (1:n) stay
        $parent = $this->table(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $db = getDBTableName($parent);
        DB::table($db)->whereNull('deleted_at')->update(['updated_at' => '2001-06-01 10:00:00']);
        $child = getDBTableName($this->table(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE));
        $withChildren = DB::table($child)->where('parent_type', $parent->table_name)->distinct()->pluck('parent_id')->all();
        $all = DB::table($db)->whereNull('deleted_at')->count();
        TableRows::savePolicy($parent, ['date_column' => 'updated_at']);
        System::clearCache();
        $preview = DataArchiver::preview(TableRows::keyOf($parent), Carbon::parse(static::BEFORE), 1, false);
        $this->assertSame($all - DB::table($db)->whereNull('deleted_at')->whereIn('id', $withChildren)->count(), $preview['count']);
        $this->assertGreaterThan(0, count($withChildren));

        // a deleted row (in the trash) stays
        $edit = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $ids = $this->oldRows($edit, 2, false);
        DB::table(getDBTableName($edit))->where('id', $ids[1])->update(['deleted_at' => '2001-07-01 00:00:00']);
        TableRows::savePolicy($edit, ['date_column' => 'updated_at']);
        System::clearCache();
        $this->assertSame(1, DataArchiver::preview(TableRows::keyOf($edit), Carbon::parse(static::BEFORE), 1, false)['count']);
    }

    public function testThePolicyOfATableAndThePages(): void
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $ids = $this->oldRows($table, 2);
        System::features([DataArchiver::FEATURE => ['enabled' => true]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();

        $this->get(admin_url('data_archive') . '?tab=sources&table=' . $table->table_name, $ajax)->assertOk()
            ->assertSee('id="data-archive-table-policy"', false);
        $this->post(admin_urls('data_archive', 'table_policy'), ['table' => $table->table_name, 'date_column' => 'updated_at', 'older_days' => '', 'trash_days' => 60], $ajax)->assertRedirect();
        System::clearCache();
        $this->assertSame(60, TableRows::policy($table)['trash_days']);
        // the policies of the logs keep the table
        DataArchiver::savePolicies(['revisions' => ['older_days' => 10]]);
        System::clearCache();
        $this->assertSame(60, TableRows::policy($table)['trash_days']);
        $this->assertSame(10, DataArchiver::policy('revisions')['older_days']);

        $source = TableRows::keyOf($table);
        $this->get(admin_url('data_archive'), $ajax)->assertOk()->assertSee('data-source="' . $source . '"', false)->assertSee(strval($table->table_view_name));
        $this->post(admin_urls('data_archive', 'run'), ['source' => $source, 'before' => static::BEFORE, 'expected' => 2], $ajax)->assertRedirect();
        $archive = DataArchive::query()->where('source', $source)->firstOrFail();
        $this->get(admin_url('data_archive') . '?tab=archives', $ajax)->assertOk()->assertSee('data-search="' . $archive->id . '"', false);
        $this->get(admin_url('data_archive') . '?tab=search&archive=' . $archive->id, $ajax)->assertOk()
            ->assertSee('data-row="' . $ids[0] . '"', false)->assertSee('data-row="' . $ids[1] . '"', false);
        $this->post(admin_urls('data_archive', $archive->id, 'restore'), ['ids' => [$ids[1]]], $ajax)->assertRedirect();
        $this->assertSame([$ids[1]], DB::table(getDBTableName($table))->whereIn('id', $ids)->pluck('id')->map(function ($id) {
            return intval($id);
        })->all());

        // removed
        $this->post(admin_urls('data_archive', 'table_policy'), ['table' => $table->table_name, 'remove' => 1], $ajax)->assertRedirect();
        System::clearCache();
        $this->assertArrayNotHasKey($source, \Exceedone\Exment\Services\DataArchive\Sources::all());
    }
}
