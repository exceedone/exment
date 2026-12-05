<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileNodeVersion;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\FileServer\Access;
use Exceedone\Exment\Services\FileServer\FileServerException;
use Exceedone\Exment\Services\FileServer\Governance;
use Exceedone\Exment\Services\FileServer\Library;
use Exceedone\Exment\Services\VersionThinning;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * The thinning of the versions on the file server (ISS02982, stage 2c): the older versions go to
 * the trash by the policy and are deleted with their objects after its days; the current version,
 * the marked ones and the files under a legal hold or a retention keep theirs; replacing a file
 * keeps up to the maximum of the policy while it is used.
 */
class VersionThinningFileServerTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var string[] */
    protected array $locals = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(Define::DISKNAME_ADMIN);
        config([
            'exment.features_locked' => '',
            'exment.file_server_meili' => false,
            'exment.file_server_notify_mail' => false,
            'exment.file_server_workspace_create' => 'all',
        ]);
        VersionThinning::reset();
        System::version_thinning([]);
        System::version_thinning_log([]);
        $this->turn(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        foreach ($this->locals as $local) {
            @unlink($local);
        }
        System::version_thinning([]);
        System::version_thinning_log([]);
        $this->turn(false);
        parent::tearDown();
    }

    protected function turn(bool $on): void
    {
        Features::save([VersionThinning::FEATURE => ['enabled' => $on, 'role_groups' => null]]);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
    }

    protected function library(): Library
    {
        return new Library(new Access(intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id), true));
    }

    protected function local(string $content): string
    {
        $path = Library::tempPath('test_');
        file_put_contents($path, $content);
        $this->locals[] = $path;
        return $path;
    }

    /**
     * A file with this many versions, the older ones made the days before (the newest first).
     *
     * @param array<string, mixed> $attributes of the workspace
     * @return array{0: FileWorkspace, 1: FileNode, 2: array<int, FileNodeVersion>}
     */
    protected function fileWithVersions(int $count, array $attributes = []): array
    {
        $library = $this->library();
        $ws = $library->createWorkspace(array_merge(['name' => 'VT ' . uniqid(), 'version_limit' => 50], $attributes));
        $node = $library->storeFile($ws, null, 'a.txt', $this->local('v1'));
        for ($i = 2; $i <= $count; $i++) {
            $node = $library->addVersion($ws, $node, $this->local('v' . $i));
        }
        $versions = FileNodeVersion::query()->where('node_id', $node->id)->orderByDesc('version_no')->get()->all();
        foreach ($versions as $i => $version) {
            $version->created_at = Carbon::now()->subDays($i);
            $version->save();
        }
        return [$ws->refresh(), $node->refresh(), $versions];
    }

    public function testTheNightThinsTheVersionsOfTheFileServer(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1, 'batch' => 100, 'trash_days' => 30]);
        [$ws, $node, $versions] = $this->fileWithVersions(5);
        $this->assertSame($versions[0]->id, $node->current_version_id);

        // the preview counts them apart from the attachments, and changes nothing
        $preview = VersionThinning::preview();
        $this->assertSame(3, $preview['file_versions']);
        $this->assertSame(1, $preview['files']);
        $this->assertCount(5, $node->versions()->get());

        $result = VersionThinning::run();
        $this->assertSame(3, $result['file_trashed']);
        // the current version and the newest older one stay; those in the trash are not listed nor opened
        $this->assertSame([$versions[0]->id, $versions[1]->id], $node->refresh()->versions()->get()->pluck('id')->all());
        try {
            $this->library()->version($ws, $node, $versions[4]->id);
            $this->fail('a version in the trash was opened');
        } catch (FileServerException $e) {
            // not found
            $this->assertInstanceOf(FileServerException::class, $e);
        }
        $this->assertSame(3, VersionThinning::trash()['file_count']);

        // brought back, then deleted for good with their objects after the days of the trash
        $this->assertSame(3, VersionThinning::restore());
        $this->assertCount(5, $node->versions()->get());
        VersionThinning::run();
        $disk = Library::disk();
        $this->assertTrue($disk->exists($versions[4]->path));
        $this->assertSame(0, VersionThinning::purgeFiles(null, Carbon::now()->addDays(29)));
        $this->assertSame(3, VersionThinning::purgeFiles(null, Carbon::now()->addDays(31)));
        $this->assertFalse($disk->exists($versions[4]->path));
        $this->assertTrue($disk->exists($versions[0]->path));
        $this->assertSame(2, FileNodeVersion::query()->where('node_id', $node->id)->count());
    }

    public function testThePreviewOfOnlyTheFileServerSaysNoAttachmentLine(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1, 'batch' => 100, 'trash_days' => 30]);
        $this->fileWithVersions(5);
        $this->assertSame(0, VersionThinning::preview()['versions'], 'no attachment to remove in the test data');
        // only the file server: its line, and neither "nothing to remove" nor "0 versions of 0 files"
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(admin_url('version_thinning') . '?preview=1')->assertOk()
            ->assertSee('data-preview-file-versions="3"', false)
            ->assertDontSee('data-preview-versions=', false)
            ->assertDontSee(exmtrans('version_thinning.preview_none'))
            ->assertDontSee(exmtrans('version_thinning.preview_result', ['versions' => 0, 'documents' => 0, 'size' => bytesToHuman(0), 'nights' => 0]));
    }

    public function testAMarkedVersionStays(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1]);
        [, $node, $versions] = $this->fileWithVersions(5);
        VersionThinning::mark($versions[3], true);
        VersionThinning::run();
        $this->assertSame([$versions[0]->id, $versions[1]->id, $versions[3]->id], $node->refresh()->versions()->get()->pluck('id')->all());
    }

    public function testAHeldOrRetainedFileKeepsItsVersions(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1]);
        [$ws, $node] = $this->fileWithVersions(4);
        Governance::setRules($this->library(), $ws, $node, ['legal_hold' => true]);
        $this->assertSame([], VersionThinning::fileCandidates());

        Governance::setRules($this->library(), $ws, $node->refresh(), ['legal_hold' => false]);
        $this->assertCount(2, VersionThinning::fileCandidates());
        Governance::setWorkspaceRules($this->library(), $ws, ['retention_days' => 30]);
        $this->assertSame([], VersionThinning::fileCandidates());
    }

    public function testAddingAVersionKeepsUpToTheMaximumWhileUsed(): void
    {
        VersionThinning::save(['max' => 500]);
        [, $node] = $this->fileWithVersions(5, ['version_limit' => 3]);
        $this->assertSame(5, FileNodeVersion::query()->where('node_id', $node->id)->count());

        // not used: the limit of the workspace, as before
        $this->turn(false);
        [, $other] = $this->fileWithVersions(5, ['version_limit' => 3]);
        $this->assertSame(3, FileNodeVersion::query()->where('node_id', $other->id)->count());
    }
}
