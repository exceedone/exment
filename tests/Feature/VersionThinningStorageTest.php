<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DocumentVersion;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\VersionThinning;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The storage of the older versions (ISS02982, stage 2b): the sizes not known filled a part at a
 * time, the count in all, by table and by user, what went by month, and the page.
 */
class VersionThinningStorageTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        VersionThinning::reset();
        foreach (['version_thinning', 'version_thinning_log', 'version_thinning_stats', 'version_thinning_monthly'] as $key) {
            System::{$key}([]);
        }
        Features::save([VersionThinning::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        foreach (['version_thinning', 'version_thinning_log', 'version_thinning_stats', 'version_thinning_monthly'] as $key) {
            System::{$key}([]);
        }
        Features::save([VersionThinning::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    /**
     * An attachment of a table with older versions of these sizes (null: not read yet), the newest first.
     *
     * @param array<int, int|null> $sizes
     */
    protected function attachment(string $table, array $sizes, ?int $user = null): int
    {
        $document = CustomTable::getEloquent(SystemTableName::DOCUMENT)->getValueModel();
        $document->parent_id = 1;
        $document->parent_type = $table;
        $document->setValue(['document_name' => 'a.txt', 'file_uuid' => 'vts-' . uniqid()]);
        $document->save();
        $no = count($sizes);
        foreach ($sizes as $i => $size) {
            $version = new DocumentVersion(['document_id' => $document->id, 'version_no' => $no--, 'file_uuid' => 'vts-' . uniqid(), 'document_name' => 'a.txt', 'created_user_id' => $user]);
            $version->size = $size;
            $version->created_at = Carbon::now()->subHours($i + 1);
            $version->save();
        }
        return intval($document->id);
    }

    public function testTheStorageIsCounted(): void
    {
        $user = intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1)->base_user_id);
        $this->attachment(TestDefine::TESTDATA_TABLE_NAME_EDIT, [100, 200, 300], $user);
        $this->attachment(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, [1000, null]);

        // a size not read yet: filled (a file not on the disk: 0)
        $before = DocumentVersion::query()->whereNull('size')->count();
        $this->assertGreaterThanOrEqual(1, $before);
        $stats = VersionThinning::makeStats();
        $this->assertGreaterThanOrEqual(1, $stats['documents']['unknown']);
        $this->assertSame($before, VersionThinning::fillSizes());
        $this->assertSame(0, DocumentVersion::query()->whereNull('size')->count());

        $stats = VersionThinning::makeStats();
        $tables = array_column($stats['tables'], null, 'name');
        $this->assertSame(3, $tables[TestDefine::TESTDATA_TABLE_NAME_EDIT]['versions']);
        $this->assertSame(600, $tables[TestDefine::TESTDATA_TABLE_NAME_EDIT]['bytes']);
        $this->assertSame(1000, $tables[TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL]['bytes']);
        // the largest first
        $this->assertSame(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, $stats['tables'][0]['name']);
        $users = array_column($stats['users'], null, 'id');
        $this->assertSame(600, $users[$user]['bytes']);
        $this->assertSame($stats, VersionThinning::stats());
    }

    public function testWhatWentIsKeptByMonth(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1, 'batch' => 100]);
        $this->attachment(TestDefine::TESTDATA_TABLE_NAME_EDIT, [100, 200, 300, 400]);
        $result = VersionThinning::run();
        $this->assertSame(3, $result['trashed']);
        $month = Carbon::now()->format('Y-m');
        $this->assertSame(3, VersionThinning::monthly()[$month]['trashed']);
        VersionThinning::restore();
        $this->assertSame(3, VersionThinning::monthly()[$month]['restored']);
        // the night counted the storage too
        $this->assertNotEmpty(VersionThinning::stats());
    }

    public function testThePageShowsTheStorage(): void
    {
        $this->attachment(TestDefine::TESTDATA_TABLE_NAME_EDIT, [100, 200]);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('version_thinning'))->assertOk()->assertSee('data-storage-empty', false);
        $this->post(admin_url('version_thinning/stats'))->assertRedirect();
        $this->get(admin_url('version_thinning'))->assertOk()->assertSee('data-storage-totals', false)->assertSee('data-storage-part="tables"', false)
            // the versions above have no creator: "Unknown", not "#0"
            ->assertSee(exmtrans('version_thinning.creator_unknown'))->assertDontSee('<td>#0</td>', false);
    }

    public function testADeletedCreatorIsByNameInTheTrashAndUnknownWhenGone(): void
    {
        // a user in the trash: still by name
        $user = CustomTable::getEloquent(SystemTableName::USER)->getValueModel();
        $user->setValue(['user_code' => 'vts' . uniqid(), 'user_name' => 'VT Trashed User', 'email' => 'vts' . uniqid() . '@test.com.test']);
        $user->save();
        $this->attachment(TestDefine::TESTDATA_TABLE_NAME_EDIT, [100, 200], intval($user->id));
        $user->delete();
        // a user deleted for good (no row any more): "Unknown", not the number
        $gone = intval(CustomTable::getEloquent(SystemTableName::USER)->getValueModel()->query()->withTrashed()->max('id')) + 1000;
        $this->attachment(TestDefine::TESTDATA_TABLE_NAME_EDIT, [300, 400], $gone);

        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->post(admin_url('version_thinning/stats'))->assertRedirect();
        $this->get(admin_url('version_thinning'))->assertOk()
            ->assertSee('VT Trashed User')
            ->assertSee(exmtrans('version_thinning.creator_unknown'))
            ->assertDontSee('<td>#' . $gone . '</td>', false);
    }
}
