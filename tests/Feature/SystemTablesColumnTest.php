<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DataArchive;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataArchive\ArchiveStore;
use Exceedone\Exment\Services\DataArchive\DataArchiver;
use Exceedone\Exment\Services\DataArchive\TableRows;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SafetyCheck\SafetyCheckDefine;
use Exceedone\Exment\Services\Storage\ConversionEligibility;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalTableInitializer;
use Exceedone\Exment\Services\Storage\Projection;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * 8.0 (owner 2026-12-18): the system tables of a new site (users, organizations, comments, documents, mail templates,
 * the mail log, LINE, the safety check, ...) are made with typed columns, as the tables of the users. The site of these
 * tests is installed so (php artisan exment:inittest --system-tables-column; the test data stays JSON): the CI job
 * "systables" runs this file first and last, and the tests of the login, the users, the organizations, the API, the
 * mails, the comments, ... in between (tests/Support/system-tables-column-suite.php). On a site installed as usual
 * (JSON system tables) every test here is skipped.
 *
 * Every row of a typed table has its typed columns equal to the conversion of its JSON (Projection): what a write
 * that does not go through the save of a record would break (ISS00064 D-7).
 */
class SystemTablesColumnTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** The rows are of 2001: older than every other row of the tests. */
    protected const BEFORE = '2002-01-01';

    protected const DIR = 'systables_column_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $user = CustomTable::getEloquent(SystemTableName::USER);
        if (!($user instanceof CustomTable) || !TableStorage::fresh($user)->readsPhysical()) {
            $this->markTestSkipped('the system tables are JSON: install the site with php artisan exment:inittest --system-tables-column');
        }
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
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    /**
     * The system tables an install makes.
     *
     * @return array<int, string>
     */
    protected function systemTableNames(): array
    {
        return [
            SystemTableName::USER, SystemTableName::ORGANIZATION, SystemTableName::COMMENT, SystemTableName::DOCUMENT,
            SystemTableName::BASEINFO, SystemTableName::MAIL_TEMPLATE, SystemTableName::MAIL_SEND_LOG, 'information',
            SystemTableName::LINE_FLEX_TEMPLATE, SystemTableName::LINE_SEND_LOG,
            SafetyCheckDefine::TABLE_EVENT, SafetyCheckDefine::TABLE_ANSWER,
        ];
    }

    protected function table(string $name): CustomTable
    {
        System::clearCache();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table, $name);
        return $table;
    }

    /**
     * Every row of $table (or the rows $ids): its typed columns and value_original are the conversion of its JSON.
     *
     * @param array<int, int|string>|null $ids
     * @return int the rows checked
     */
    protected function assertTypedColumnsFollowTheJson(CustomTable $table, ?array $ids = null): int
    {
        $db = getDBTableName($table);
        $query = DB::table($db)->orderBy('id');
        if (isset($ids)) {
            $query->whereIn('id', $ids);
        }
        $checked = 0;
        // a table without the JSON copy of the single-valued columns (EXMENT_TEST_FORCE_PHYSICAL_ONLY=all): the JSON has
        // none of them, the typed columns are the value
        $physicalOnly = ShadowlessQuery::appliesTo($table);
        foreach ($query->get() as $row) {
            $row = (array)$row;
            $projection = Projection::of($table, Projection::decode($row['value'] ?? null));
            if ($physicalOnly) {
                foreach ($projection->typed() as $pcol => $typed) {
                    $this->assertArrayHasKey($pcol, $row, "{$table->table_name}: the typed column $pcol");
                    $this->assertNull($typed, "{$table->table_name} #{$row['id']}: no JSON copy of $pcol");
                }
                $checked++;
                continue;
            }
            foreach ($projection->typed() as $pcol => $typed) {
                $this->assertArrayHasKey($pcol, $row, "{$table->table_name}: the typed column $pcol");
                $this->assertSame(
                    is_null($typed) ? null : strval($typed),
                    is_null($row[$pcol]) ? null : strval($row[$pcol]),
                    "{$table->table_name} #{$row['id']}: the typed column $pcol follows the JSON"
                );
            }
            $original = Projection::decode($row[PhysicalNaming::VALUE_ORIGINAL] ?? null) ?? [];
            $this->assertEquals($projection->original(), $original, "{$table->table_name} #{$row['id']}: value_original follows the JSON");
            $checked++;
        }
        return $checked;
    }

    /**
     * @param array<int, mixed> $ids
     * @return array<int, string>
     */
    protected function ids(array $ids): array
    {
        return array_map(function ($id) {
            return strval($id);
        }, $ids);
    }

    public function testTheSystemTablesOfANewSiteAreInTypedColumns(): void
    {
        foreach ($this->systemTableNames() as $name) {
            $storage = TableStorage::fresh($this->table($name));
            // without the JSON copy of the single-valued columns (EXMENT_TEST_FORCE_PHYSICAL_ONLY=all): cleaned
            $state = ShadowlessQuery::appliesTo($this->table($name)) ? StorageState::CLEANED : StorageState::PHYSICAL_READ;
            $this->assertSame([StorageMode::PHYSICAL, $state], [$storage->mode(), $storage->state()], $name);
        }

        // they are still system tables: the screen of the conversion does not take them
        $user = $this->table(SystemTableName::USER);
        $this->assertTrue(ConversionEligibility::isSystemTable($user));
        $this->assertFalse(ConversionEligibility::check($user)->isEligible());
        $codes = array_column(app(PhysicalTableInitializer::class)->blockers($user), 'code');
        $this->assertContains('system_table', $codes);
    }

    /**
     * What the install, the test data (users, organizations, mail templates, ...) and every test run before this one
     * wrote: the typed columns follow the JSON in every row of every system table.
     */
    public function testEveryRowOfTheSystemTablesFollowsItsJson(): void
    {
        $rows = 0;
        foreach ($this->systemTableNames() as $name) {
            $rows += $this->assertTypedColumnsFollowTheJson($this->table($name));
        }
        $this->assertGreaterThan(0, $rows);
        $this->assertGreaterThan(0, DB::table(getDBTableName($this->table(SystemTableName::USER)))->count(), 'the users of the test data');
        $this->assertGreaterThan(0, DB::table(getDBTableName($this->table(SystemTableName::MAIL_TEMPLATE)))->count(), 'the mail templates of the install');
    }

    public function testUsersAndOrganizationsKeepTheirTypedColumns(): void
    {
        $orgTable = $this->table(SystemTableName::ORGANIZATION);
        $parent = $orgTable->getValueModel();
        $parent->setValue(['organization_code' => 'systables_parent', 'organization_name' => 'parent']);
        $parent->save();
        $other = $orgTable->getValueModel();
        $other->setValue(['organization_code' => 'systables_other', 'organization_name' => 'other']);
        $other->save();
        $child = $orgTable->getValueModel();
        $child->setValue(['organization_code' => 'systables_child', 'organization_name' => 'child', 'parent_organization' => $parent->id]);
        $child->save();

        // the tree: read from the typed column, the same rows as from the JSON
        $column = CustomColumn::getEloquent('parent_organization', $orgTable);
        $this->assertInstanceOf(CustomColumn::class, $column);
        $db = getDBTableName($orgTable);
        $key = $column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_GENERAL);
        $this->assertSame(PhysicalNaming::stagingColumn($column), $key, 'the parent is read from its typed column');
        $typed = $this->ids(DB::table($db)->where($key, $parent->id)->orderBy('id')->pluck('id')->all());
        // without the JSON copy the JSON has no parent: the rows the typed column gives are the rows of the test
        $json = ShadowlessQuery::appliesTo($orgTable) ? $typed : [];
        foreach (ShadowlessQuery::appliesTo($orgTable) ? [] : DB::table($db)->orderBy('id')->get(['id', 'value']) as $row) {
            $value = Projection::decode($row->value) ?? [];
            if (strval($value['parent_organization'] ?? '') === strval($parent->id)) {
                $json[] = strval($row->id);
            }
        }
        $this->assertSame([strval($child->id)], $typed);
        $this->assertSame($json, $typed);

        // moved under another parent
        $child = getModelName(SystemTableName::ORGANIZATION)::findOrFail($child->id);
        $child->setValue('parent_organization', $other->id);
        $child->save();
        $this->assertSame([], DB::table($db)->where($key, $parent->id)->pluck('id')->all());
        $this->assertSame([strval($child->id)], $this->ids(DB::table($db)->where($key, $other->id)->pluck('id')->all()));

        // a user made and renamed
        $userTable = $this->table(SystemTableName::USER);
        $user = $userTable->getValueModel();
        $user->setValue(['user_code' => 'systables_user', 'user_name' => 'before', 'email' => 'systables_user@example.com']);
        $user->save();
        $user = getModelName(SystemTableName::USER)::findOrFail($user->id);
        $user->setValue('user_name', 'after');
        $user->save();
        $this->assertSame('after', getModelName(SystemTableName::USER)::findOrFail($user->id)->getValue('user_name'));
        // found by its code and its e-mail (the login, the import, the SSO), as on a JSON table
        $this->assertSame(intval($user->id), intval(getModelName(SystemTableName::USER)::where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'email'), 'systables_user@example.com')->value('id')));
        $this->assertSame(intval($user->id), intval(getModelName(SystemTableName::USER)::where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::USER, 'user_code'), 'systables_user')->value('id')));

        $this->assertTypedColumnsFollowTheJson($orgTable, [$parent->id, $other->id, $child->id]);
        $this->assertTypedColumnsFollowTheJson($userTable, [$user->id]);

        // deleted (the trash) and back
        $user->delete();
        $this->assertNull(getModelName(SystemTableName::USER)::find($user->id));
        $trashed = getModelName(SystemTableName::USER)::withTrashed()->findOrFail($user->id);
        $trashed->restore();
        $this->assertNotNull(getModelName(SystemTableName::USER)::find($user->id));
        $this->assertTypedColumnsFollowTheJson($userTable, [$user->id]);
    }

    public function testTheMailTemplatesAreFoundByTheirKey(): void
    {
        foreach ([MailKeyName::CREATE_USER, MailKeyName::RESET_PASSWORD, MailKeyName::RESET_PASSWORD_ADMIN] as $key) {
            $template = getModelName(SystemTableName::MAIL_TEMPLATE)::where(\Exceedone\Exment\Services\Storage\ValueKey::of(\Exceedone\Exment\Enums\SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), $key)->first();
            $this->assertNotNull($template, $key);
            $this->assertNotEmpty($template->getValue('mail_subject'), $key);
        }
    }

    /**
     * The comments of rows archived come back with their typed columns (ArchiveBelonging: the archive holds the
     * columns of custom_values only).
     */
    public function testCommentsComeBackFromTheArchiveWithTheirTypedColumns(): void
    {
        DataArchive::forgetTableExists();
        System::data_archive_driver(ArchiveStore::DRIVER_LOCAL);
        System::data_archive_policies([]);
        System::clearCache();

        $table = $this->table(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $db = getDBTableName($table);
        $id = intval(DB::table($db)->whereNull('deleted_at')->orderBy('id')->value('id'));
        $this->assertGreaterThan(0, $id);
        $record = getModelName($table)::findOrFail($id);
        $record->addComment('a comment of the system tables in typed columns');
        DB::table($db)->where('id', $id)->update(['updated_at' => '2001-06-01 10:00:00']);

        $commentTable = $this->table(SystemTableName::COMMENT);
        $comments = getDBTableName($commentTable);
        $commentIds = DB::table($comments)->where('parent_type', $table->table_name)->where('parent_id', $id)->pluck('id')->all();
        $this->assertNotEmpty($commentIds);
        $this->assertTypedColumnsFollowTheJson($commentTable, $commentIds);

        TableRows::savePolicy($table, ['date_column' => 'updated_at', 'older_days' => 0, 'trash_days' => 30]);
        System::clearCache();
        $source = TableRows::keyOf($table);
        $preview = DataArchiver::preview($source, Carbon::parse(static::BEFORE), 1);
        $this->assertSame(1, $preview['count']);
        $archive = DataArchiver::archive($source, Carbon::parse(static::BEFORE), 1, 1);
        $this->assertSame(0, DB::table($comments)->whereIn('id', $commentIds)->count(), 'the comments went with the row');

        $this->assertSame(1, DataArchiver::restore($archive, 1));
        $this->assertSame(count($commentIds), DB::table($comments)->whereIn('id', $commentIds)->count(), 'the comments came back');
        $this->assertSame(count($commentIds), $this->assertTypedColumnsFollowTheJson($commentTable, $commentIds));
        $pcol = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('comment_detail', $commentTable));
        $this->assertSame('a comment of the system tables in typed columns', strval(DB::table($comments)->whereIn('id', $commentIds)->orderByDesc('id')->value($pcol)));
    }

    /**
     * The mail log (a system table that is a source of the archive) comes back with its typed columns.
     */
    public function testTheMailLogComesBackFromTheArchiveWithItsTypedColumns(): void
    {
        DataArchive::forgetTableExists();
        System::data_archive_driver(ArchiveStore::DRIVER_LOCAL);
        System::data_archive_policies([]);
        System::clearCache();

        $logTable = $this->table(SystemTableName::MAIL_SEND_LOG);
        $db = getDBTableName($logTable);
        $this->assertSame(0, DB::table($db)->where('created_at', '<', static::BEFORE)->count());
        $ids = [];
        foreach (['first', 'second'] as $i => $subject) {
            $log = $logTable->getValueModel();
            $log->setValue([
                'mail_from' => 'from@example.com', 'mail_to' => 'to@example.com', 'mail_subject' => $subject, 'mail_body' => 'body',
                'user' => TestDefine::TESTDATA_USER_LOGINID_ADMIN, 'send_datetime' => '2001-06-0' . ($i + 1) . ' 10:00:00',
            ]);
            $log->save();
            $ids[] = intval($log->id);
        }
        DB::table($db)->whereIn('id', $ids)->update(['created_at' => '2001-06-01 10:00:00']);
        $this->assertSame(2, $this->assertTypedColumnsFollowTheJson($logTable, $ids));

        $archive = DataArchiver::archive('mail_send_log', Carbon::parse(static::BEFORE), 2, 1);
        $this->assertSame(2, intval($archive->deleted_count));
        $this->assertSame(0, DB::table($db)->whereIn('id', $ids)->count());

        $this->assertSame(2, DataArchiver::restore($archive, 1));
        $this->assertSame(2, $this->assertTypedColumnsFollowTheJson($logTable, $ids));
        $pcol = PhysicalNaming::stagingColumn(CustomColumn::getEloquent('send_datetime', $logTable));
        $this->assertNotNull(DB::table($db)->where('id', $ids[0])->value($pcol), 'the typed column of the date was made again');
    }
}
