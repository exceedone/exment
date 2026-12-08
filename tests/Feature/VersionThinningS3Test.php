<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DocumentVersion;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\VersionThinning;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The older versions to STANDARD_IA on S3 (ISS02982, stage 2d): only after "ia_days", only of
 * 128 KB or more, not in the trash, each once; nothing with 0 days or when the disk is not S3.
 * The move of an object is faked (useMover): the copy onto itself is S3's.
 */
class VersionThinningS3Test extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, string> the paths moved */
    protected array $moved = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        VersionThinning::reset();
        System::version_thinning([]);
        Features::save([VersionThinning::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        VersionThinning::useMover(null);
        System::version_thinning([]);
        Features::save([VersionThinning::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function fake(): void
    {
        VersionThinning::useMover(function (string $disk, string $path) {
            $this->moved[] = $path;
            return true;
        });
    }

    /**
     * An older version of an attachment, with its file record, made the days before, of a size.
     */
    protected function version(int $daysAgo, int $size, bool $trashed = false): DocumentVersion
    {
        $document = CustomTable::getEloquent(SystemTableName::DOCUMENT)->getValueModel();
        $document->parent_id = 1;
        $document->parent_type = TestDefine::TESTDATA_TABLE_NAME_EDIT;
        $document->setValue(['document_name' => 'a.txt', 'file_uuid' => 'vt3-' . uniqid()]);
        $document->save();
        $uuid = (string) \Illuminate\Support\Str::uuid();
        $file = new ExmentFile();
        $file->uuid = $uuid;
        $file->local_dirname = 'vt3';
        $file->local_filename = $uuid . '.bin';
        $file->filename = 'a.bin';
        $file->save();
        $version = new DocumentVersion(['document_id' => $document->id, 'version_no' => 1, 'file_uuid' => $uuid, 'document_name' => 'a.bin']);
        $version->size = $size;
        $version->created_at = Carbon::now()->subDays($daysAgo);
        $version->save();
        if ($trashed) {
            DocumentVersion::query()->whereKey($version->id)->update(['trashed_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        }
        return $version;
    }

    public function testTheOldLargeVersionsGoToTheCheaperClassOnce(): void
    {
        $this->fake();
        VersionThinning::save(['ia_days' => 90]);
        $old = $this->version(120, 200000);
        $young = $this->version(30, 200000);
        $small = $this->version(120, 1000);
        $trashed = $this->version(120, 200000, true);

        $this->assertSame(1, VersionThinning::moveToIa());
        $this->assertSame([ExmentFile::getData($old->file_uuid)->path], $this->moved);
        $this->assertSame(VersionThinning::IA_CLASS, $old->refresh()->storage_class);
        foreach ([$young, $small, $trashed] as $version) {
            $this->assertNull($version->refresh()->storage_class);
        }
        // each once
        $this->assertSame(0, VersionThinning::moveToIa());
        $this->assertCount(1, $this->moved);
    }

    public function testNothingWithZeroDaysOrWithoutS3(): void
    {
        $this->version(120, 200000);
        // 0 days (the default): nothing, even on S3
        $this->fake();
        $this->assertSame(0, VersionThinning::settings()['ia_days']);
        $this->assertSame(0, VersionThinning::moveToIa());
        // not S3 (the disk of the tests): nothing, and the setting is not shown
        VersionThinning::useMover(null);
        VersionThinning::save(['ia_days' => 90]);
        $this->assertFalse(VersionThinning::onS3());
        $this->assertSame(0, VersionThinning::moveToIa());
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(admin_url('version_thinning'))->assertOk()->assertDontSee('data-ia-days', false);
    }
}
