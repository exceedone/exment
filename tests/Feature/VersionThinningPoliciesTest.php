<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\DocumentVersion;
use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileNodeVersion;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\FileServer\Access;
use Exceedone\Exment\Services\FileServer\Governance;
use Exceedone\Exment\Services\FileServer\Library;
use Exceedone\Exment\Services\VersionThinning;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Storage;

/**
 * The policies of the tables and of the folders (ISS02982, stage 2a): over the one of the site,
 * "keep all" or their own; the nearest folder above a file decides; replacing a file keeps up to
 * the maximum of its policy; the page saves the policies of the tables, the count confirmed first.
 */
class VersionThinningPoliciesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var string[] */
    protected array $locals = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Storage::fake(Define::DISKNAME_ADMIN);
        config(['exment.features_locked' => '', 'exment.file_server_meili' => false, 'exment.file_server_notify_mail' => false, 'exment.file_server_workspace_create' => 'all']);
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

    /**
     * An attachment of a table with older versions made the hours before (the newest first).
     *
     * @param array<int, int> $hoursAgo
     */
    protected function attachment(string $table, array $hoursAgo): int
    {
        $document = CustomTable::getEloquent(SystemTableName::DOCUMENT)->getValueModel();
        $document->parent_id = 1;
        $document->parent_type = $table;
        $document->setValue(['document_name' => 'a.txt', 'file_uuid' => 'vtp-' . uniqid()]);
        $document->save();
        $no = count($hoursAgo);
        foreach ($hoursAgo as $hours) {
            $version = new DocumentVersion(['document_id' => $document->id, 'version_no' => $no--, 'file_uuid' => 'vtp-' . uniqid(), 'document_name' => 'a.txt']);
            $version->created_at = Carbon::now()->subHours($hours);
            $version->save();
        }
        return intval($document->id);
    }

    protected function versionsOf(int $documentId): int
    {
        return DocumentVersion::query()->where('document_id', $documentId)->whereNull('trashed_at')->count();
    }

    public function testTheRulesOfAPolicy(): void
    {
        $this->assertNull(VersionThinning::normalizePolicy(null));
        $this->assertNull(VersionThinning::normalizePolicy(['mode' => 'inherit', 'count' => 3]));
        $this->assertNull(VersionThinning::normalizePolicy(['mode' => 'something']));
        $this->assertSame(['mode' => 'keep_all'], VersionThinning::normalizePolicy(['mode' => 'keep_all', 'count' => 3]));
        $this->assertSame(['mode' => 'count', 'count' => 3, 'days' => 365, 'max' => 500], VersionThinning::normalizePolicy(['mode' => 'count', 'count' => '3']));
        $site = VersionThinning::settings();
        $this->assertSame($site, VersionThinning::effective($site, null));
        $this->assertNull(VersionThinning::effective($site, ['mode' => 'keep_all']));
        $this->assertSame('count', VersionThinning::effective($site, ['mode' => 'count', 'count' => 2, 'days' => 0, 'max' => 9])['mode']);
    }

    public function testATableKeepsAllOrHasItsOwnPolicy(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1, 'batch' => 100]);
        $kept = $this->attachment(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, [1, 2, 3, 4]);
        $own = $this->attachment(TestDefine::TESTDATA_TABLE_NAME_EDIT, [1, 2, 3, 4]);
        $site = $this->attachment(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, [1, 2, 3, 4]);
        VersionThinning::saveTablePolicies([
            TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL => ['mode' => 'keep_all'],
            TestDefine::TESTDATA_TABLE_NAME_EDIT => ['mode' => 'count', 'count' => 3],
        ]);
        $this->assertSame(['mode' => 'keep_all'], VersionThinning::tablePolicy(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL));

        VersionThinning::run();
        $this->assertSame(4, $this->versionsOf($kept));
        $this->assertSame(3, $this->versionsOf($own));
        $this->assertSame(1, $this->versionsOf($site));

        // the record says by whose policy: one by the table's own, three by the site's
        $row = VersionThinning::log()[0];
        $sources = (array)($row['sources'] ?? []);
        ksort($sources);
        $this->assertSame(['site' => 3, 'table:' . TestDefine::TESTDATA_TABLE_NAME_EDIT => 1], $sources);
        $text = VersionThinning::sourcesText($row);
        $this->assertStringContainsString(strval(\Exceedone\Exment\Model\CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT)->table_view_name) . ' 1', $text);
        $this->assertStringContainsString(exmtrans('version_thinning.source_site') . ' 3', $text);

        // a template of the table carries its policy (it is in the options of the table)
        $exported = \Exceedone\Exment\Model\CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, true)->getTemplateExportItems();
        $this->assertSame(['mode' => 'keep_all'], array_get($exported, 'options.version_policy'));

        // replacing a file: no maximum for "keep all", its own maximum otherwise
        $this->assertSame(PHP_INT_MAX, VersionThinning::replaceLimit(VersionThinning::tablePolicy(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)));
        $this->assertSame(500, VersionThinning::replaceLimit(VersionThinning::tablePolicy(TestDefine::TESTDATA_TABLE_NAME_EDIT)));

        // back to the site
        VersionThinning::saveTablePolicies([TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL => ['mode' => 'inherit']]);
        $this->assertNull(VersionThinning::tablePolicy(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL));
    }

    public function testTheNearestFolderDecides(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1, 'batch' => 100]);
        $library = new Library(new Access(intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id), true));
        $ws = $library->createWorkspace(['name' => 'VTP ' . uniqid(), 'version_limit' => 50]);
        $outer = $library->createFolder($ws, null, 'Contracts');
        $inner = $library->createFolder($ws, $outer, 'Drafts');
        $file = function ($parent, string $name) use ($library, $ws) {
            $local = Library::tempPath('test_');
            file_put_contents($local, 'v1');
            $this->locals[] = $local;
            $node = $library->storeFile($ws, $parent, $name, $local);
            for ($i = 2; $i <= 4; $i++) {
                $local = Library::tempPath('test_');
                file_put_contents($local, 'v' . $i);
                $this->locals[] = $local;
                $node = $library->addVersion($ws, $node, $local);
            }
            return $node->refresh();
        };
        Governance::setRules($library, $ws, $outer, ['version_policy' => ['mode' => 'keep_all']]);
        Governance::setRules($library, $ws, $inner->refresh(), ['version_policy' => ['mode' => 'count', 'count' => 2]]);
        $inOuter = $file($outer->refresh(), 'contract.txt');
        $inInner = $file($inner->refresh(), 'draft.txt');
        $this->assertSame(['mode' => 'keep_all'], VersionThinning::folderPolicy($inOuter));
        $this->assertSame('count', VersionThinning::folderPolicy($inInner)['mode'] ?? null);
        // the night's map of the folders: a file of a folder already read costs no query
        $known = [];
        $this->assertSame(['mode' => 'keep_all'], VersionThinning::folderPolicy($inOuter, $known));
        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->assertSame(['mode' => 'keep_all'], VersionThinning::folderPolicy($inOuter, $known));
        $this->assertCount(0, \Illuminate\Support\Facades\DB::getQueryLog(), 'no query for a known folder');
        \Illuminate\Support\Facades\DB::disableQueryLog();

        VersionThinning::run();
        $count = fn (FileNode $n) => FileNodeVersion::query()->where('node_id', $n->id)->whereNull('trashed_at')->count();
        // 4 versions: the current one and 3 older; keep all / the 2 newest older + the current one
        $this->assertSame(4, $count($inOuter));
        $this->assertSame(3, $count($inInner));
    }

    public function testThePageSavesThePoliciesOfTheTables(): void
    {
        VersionThinning::save(['mode' => 'auto']);
        $this->attachment(TestDefine::TESTDATA_TABLE_NAME_EDIT, [1, 2, 3, 4]);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('version_thinning'))->assertOk()->assertSee('data-table-policy="' . TestDefine::TESTDATA_TABLE_NAME_EDIT . '"', false);

        // a policy that removes more: confirmed first
        $form = ['policies' => [TestDefine::TESTDATA_TABLE_NAME_EDIT => ['mode' => 'count', 'count' => 1, 'days' => 365, 'max' => 500]]];
        $this->post(admin_url('version_thinning/policies'), $form)->assertRedirect();
        $this->assertNull(VersionThinning::tablePolicy(TestDefine::TESTDATA_TABLE_NAME_EDIT));
        $this->post(admin_url('version_thinning/policies'), $form + ['confirm' => '3'])->assertRedirect();
        $saved = VersionThinning::normalizePolicy(\Exceedone\Exment\Model\CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT)->getOption('version_policy'));
        $this->assertSame('count', is_array($saved) ? $saved['mode'] : null);
        // fewer: saved at once
        $this->post(admin_url('version_thinning/policies'), ['policies' => [TestDefine::TESTDATA_TABLE_NAME_EDIT => ['mode' => 'keep_all']]])->assertRedirect();
        $this->assertSame(['mode' => 'keep_all'], VersionThinning::tablePolicy(TestDefine::TESTDATA_TABLE_NAME_EDIT));
    }
    public function testATableMadeStricterIsConfirmedEvenWhenAnotherIsMadeLooser(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 3, 'batch' => 100]);
        $loose = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;
        $strict = TestDefine::TESTDATA_TABLE_NAME_EDIT;
        $this->attachment($loose, [1, 2, 3, 4]);
        $this->attachment($strict, [1, 2, 3, 4]);
        VersionThinning::saveTablePolicies([$loose => ['mode' => 'count', 'count' => 1]]);
        // now: 3 of the first and 1 of the second go; after: none of the first, 3 of the second
        // (fewer in all, but 2 versions that stayed now go)
        $form = ['policies' => [$loose => ['mode' => 'keep_all'], $strict => ['mode' => 'count', 'count' => 1, 'days' => 365, 'max' => 500]]];
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->post(admin_url('version_thinning/policies'), $form)->assertRedirect();
        $this->assertSame('count', VersionThinning::tablePolicy($loose)['mode'] ?? null, 'not saved before the count is checked');
        $this->assertNull(VersionThinning::tablePolicy($strict));
        $this->post(admin_url('version_thinning/policies'), $form + ['confirm' => '3'])->assertRedirect();
        $this->assertSame(['mode' => 'keep_all'], VersionThinning::tablePolicy($loose));
        $strictPolicy = VersionThinning::tablePolicy($strict);
        $this->assertIsArray($strictPolicy);
        $this->assertSame('count', $strictPolicy['mode']);
    }

    public function testReplacingAnAttachmentOfAKeepAllTableKeepsEveryVersion(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1, 'max' => 2, 'batch' => 100]);
        config(['exment.document_version_limit' => 1]);
        $kept = $this->attachment(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, [1, 2, 3, 4, 5]);
        $site = $this->attachment(TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL, [1, 2, 3, 4, 5]);
        VersionThinning::saveTablePolicies([TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL => ['mode' => 'keep_all']]);
        // what replacing a file runs after keeping the old one (DocumentVersionService::prune)
        $prune = new \ReflectionMethod(\Exceedone\Exment\Services\DocumentVersionService::class, 'prune');
        $prune->setAccessible(true);
        $prune->invoke(null, $kept);
        $prune->invoke(null, $site);
        $this->assertSame(5, $this->versionsOf($kept), 'keep all: no maximum');
        $this->assertSame(2, $this->versionsOf($site), 'the site: its maximum (2), not the setting of the server (1)');
    }

    public function testOnlyTheSystemAdministratorsSetThePolicyOfAFolderAndItIsAudited(): void
    {
        VersionThinning::save(['mode' => 'auto']);
        $managerId = intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_DEV_USERB)->base_user_id);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_DEV_USERB));
        System::clearRequestSession();
        $manager = new Library(new Access($managerId, false));
        $ws = $manager->createWorkspace(['name' => 'VTP rules ' . uniqid()]);
        $folder = $manager->createFolder($ws, null, 'Shared');

        // the manager of the workspace: the policy stays as it is
        Governance::setRules($manager, $ws, $folder, ['version_policy' => ['mode' => 'count', 'count' => 1]]);
        $raw = $folder->refresh()->version_policy;
        $this->assertNull(VersionThinning::normalizePolicy($raw));
        $this->assertFalse(\Exceedone\Exment\Model\FileAuditLog::query()->where('node_id', $folder->id)->where('action', \Exceedone\Exment\Services\FileServer\Audit::SETTINGS)->exists());

        // a system administrator, through the rules of the page
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $url = admin_urls('file_server', $ws->id, 'nodes', $folder->id, 'rules');
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        // a count that is not a number: refused, and nothing is saved
        $this->post($url, ['version_policy_mode' => 'count', 'version_policy_count' => 'abc'])->assertStatus(422);
        $raw = $folder->refresh()->version_policy;
        $this->assertNull(VersionThinning::normalizePolicy($raw));
        $this->post($url, ['version_policy_mode' => 'count', 'version_policy_count' => '3', 'version_policy_days' => '0', 'version_policy_max' => '50'])->assertOk();
        $raw = $folder->refresh()->version_policy;
        $folderPolicy = VersionThinning::normalizePolicy($raw);
        $this->assertIsArray($folderPolicy);
        $this->assertSame(3, $folderPolicy['count'] ?? null);
        $log = \Exceedone\Exment\Model\FileAuditLog::query()->where('node_id', $folder->id)->where('action', \Exceedone\Exment\Services\FileServer\Audit::SETTINGS)->latest('id')->first();
        $this->assertNotNull($log, 'the change is in the audit log');
        $detail = json_decode(strval($log->detail), true);
        $this->assertSame('inherit', $detail['was'] ?? null);
        $this->assertSame(3, $detail['version_policy']['count'] ?? null);

        // the same policy again: no second line
        $this->post($url, ['version_policy_mode' => 'count', 'version_policy_count' => '3', 'version_policy_days' => '0', 'version_policy_max' => '50'])->assertOk();
        $this->assertSame(1, \Exceedone\Exment\Model\FileAuditLog::query()->where('node_id', $folder->id)->where('action', \Exceedone\Exment\Services\FileServer\Audit::SETTINGS)->count());
    }

    public function testTheWorkspaceDecidesWhenNoFolderHasAPolicy(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1, 'batch' => 100]);
        $library = new Library(new Access(intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id), true));
        $ws = $library->createWorkspace(['name' => 'VTP ws ' . uniqid(), 'version_limit' => 50]);
        $plain = $library->createFolder($ws, null, 'Plain');
        $own = $library->createFolder($ws, null, 'Own');
        $file = function ($parent, string $name) use ($library, $ws) {
            $local = Library::tempPath('test_');
            file_put_contents($local, 'v1');
            $this->locals[] = $local;
            $node = $library->storeFile($ws, $parent, $name, $local);
            for ($i = 2; $i <= 4; $i++) {
                $local = Library::tempPath('test_');
                file_put_contents($local, 'v' . $i);
                $this->locals[] = $local;
                $node = $library->addVersion($ws, $node, $local);
            }
            return $node->refresh();
        };
        Governance::setWorkspaceRules($library, $ws, ['version_policy' => ['mode' => 'keep_all']]);
        Governance::setRules($library, $ws, $own, ['version_policy' => ['mode' => 'count', 'count' => 2]]);
        $top = $file(null, 'top.txt');
        $inPlain = $file($plain->refresh(), 'plain.txt');
        $inOwn = $file($own->refresh(), 'own.txt');
        $this->assertSame(['mode' => 'keep_all'], VersionThinning::workspacePolicy($ws->refresh()));
        $source = null;
        $this->assertSame(['mode' => 'keep_all'], VersionThinning::fileServerPolicy($top, $known, $source));
        $this->assertSame('workspace', $source);
        VersionThinning::fileServerPolicy($inOwn, $known, $source);
        $this->assertSame('folder', $source);
        // replacing a file of the workspace: no limit, as "keep all"
        $this->assertSame(PHP_INT_MAX, VersionThinning::replaceLimit(VersionThinning::fileServerPolicy($inPlain)));

        VersionThinning::run();
        $count = fn (FileNode $n) => FileNodeVersion::query()->where('node_id', $n->id)->whereNull('trashed_at')->count();
        // the workspace keeps all (at its top and in a folder with no policy); the folder's own wins
        $this->assertSame(4, $count($top));
        $this->assertSame(4, $count($inPlain));
        $this->assertSame(3, $count($inOwn));
        $last = collect(VersionThinning::log())->first();
        $this->assertSame(1, $last['sources']['folder'] ?? null);

        // back to the site: the site's "count 1" removes the older ones but the newest
        Governance::setWorkspaceRules($library, $ws->refresh(), ['version_policy' => ['mode' => 'inherit']]);
        $this->assertNull(VersionThinning::workspacePolicy($ws->refresh()));
        VersionThinning::run();
        $this->assertSame(2, $count($top));
        $this->assertSame(2, $count($inPlain));
        $last = collect(VersionThinning::log())->first();
        $this->assertSame(4, $last['sources']['site'] ?? null);
    }

    public function testOnlyTheSystemAdministratorsSetThePolicyOfAWorkspaceAndItIsAudited(): void
    {
        VersionThinning::save(['mode' => 'auto']);
        $managerId = intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_DEV_USERB)->base_user_id);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_DEV_USERB));
        System::clearRequestSession();
        $manager = new Library(new Access($managerId, false));
        $ws = $manager->createWorkspace(['name' => 'VTP ws rules ' . uniqid()]);
        Governance::setWorkspaceRules($manager, $ws, ['version_policy' => ['mode' => 'count', 'count' => 1]]);
        $this->assertNull(VersionThinning::workspacePolicy($ws->refresh()));

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $url = admin_urls('file_server', $ws->id, 'settings');
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        // the members as the page sends them (the one who made it stays its manager)
        $form = ['name' => $ws->name, 'trash_days' => 30, 'version_limit' => 50, 'permissions' => [
            ['target_type' => \Exceedone\Exment\Model\FilePermission::TARGET_USER, 'target_id' => $managerId, 'level' => \Exceedone\Exment\Services\FileServer\Level::MANAGE],
        ]];
        $this->post($url, $form + ['version_policy_mode' => 'count', 'version_policy_count' => 'abc'])->assertStatus(422);
        $this->assertNull(VersionThinning::workspacePolicy($ws->refresh()));
        $response = $this->post($url, $form + ['version_policy_mode' => 'count', 'version_policy_count' => '3', 'version_policy_days' => '0', 'version_policy_max' => '50']);
        $this->assertSame(200, $response->getStatusCode(), strval($response->getContent()));
        $saved = VersionThinning::workspacePolicy($ws->refresh());
        $this->assertIsArray($saved);
        $this->assertSame(3, $saved['count'] ?? null);
        $log = \Exceedone\Exment\Model\FileAuditLog::query()->where('workspace_id', $ws->id)->whereNull('node_id')->where('action', \Exceedone\Exment\Services\FileServer\Audit::SETTINGS)->latest('id')->first();
        $this->assertNotNull($log, 'the change is in the audit log');
        $this->assertSame('inherit', json_decode(strval($log->detail), true)['was'] ?? null);
    }
}
