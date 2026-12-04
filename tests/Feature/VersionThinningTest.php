<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\DocumentVersion;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DocumentVersionService;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\VersionThinning;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The thinning of the older versions of the attachments (ISS02982): the three policies (the newest
 * and the marked ones always stay, at most "max"), the night puts them in the trash, the trash is
 * brought back or emptied after its days, a preview changes nothing, a policy that removes more is
 * confirmed first; off at first.
 */
class VersionThinningTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** A document id no attachment has (the versions are rows of their own). */
    protected const DOC = 990000001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        VersionThinning::reset();
        $this->turn(true);
        System::version_thinning([]);
        System::version_thinning_log([]);
        $this->be(LoginUser::where('id', TestDefine::TESTDATA_USER_LOGINID_ADMIN)->firstOrFail());
    }

    protected function tearDown(): void
    {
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
     * Older versions of one attachment made at these ages (the newest first).
     *
     * @param array<int, int> $hoursAgo
     * @return array<int, DocumentVersion>
     */
    protected function versions(array $hoursAgo, int $doc = self::DOC): array
    {
        $out = [];
        $no = count($hoursAgo);
        foreach ($hoursAgo as $hours) {
            $version = new DocumentVersion(['document_id' => $doc, 'version_no' => $no--, 'file_uuid' => 'vt-' . $doc . '-' . $no, 'document_name' => 'a.txt']);
            $version->created_at = Carbon::now()->subHours($hours);
            $version->save();
            $out[] = $version;
        }
        return $out;
    }

    /**
     * @param array<int, array{0: int, 1?: bool}> $ages hours ago, keep
     * @return array<int, array{id: int, created_at: Carbon, keep: bool}>
     */
    protected function list(array $ages, Carbon $now): array
    {
        $out = [];
        foreach ($ages as $i => $age) {
            $out[] = ['id' => $i + 1, 'created_at' => $now->copy()->subHours($age[0]), 'keep' => $age[1] ?? false];
        }
        return $out;
    }

    public function testTheAutomaticPolicyKeepsMoreOfTheNewer(): void
    {
        // in UTC: the spans are counted from the epoch (a week from a Thursday; this day is one)
        $now = Carbon::create(2026, 12, 3, 12, 0, 0, 'UTC');
        $at = fn (int $days, int $minutes = 0) => $now->copy()->subDays($days)->subMinutes($minutes);
        $list = [];
        foreach ([
            [$at(0, 60)], [$at(0, 120)], [$at(20)],             // 1-3: the last 30 days, all stay
            [$at(40, 10)], [$at(40, 20)], [$at(41)],            // 4-6: 30-60 days, one an hour (5: the hour of 4)
            [$at(100, 60)], [$at(100, 120)], [$at(120), true],  // 7-9: 60-180 days, one a day (8: the day of 7; 9 marked)
            [$at(400)], [$at(400, 60)], [$at(420)],             // 10-12: one a week (11: the week of 10)
        ] as $i => $row) {
            $list[] = ['id' => $i + 1, 'created_at' => $row[0], 'keep' => $row[1] ?? false];
        }
        $settings = VersionThinning::DEFAULTS;
        $remove = VersionThinning::plan($list, $settings, $now);
        sort($remove);
        $this->assertSame([5, 8, 11], $remove);

        // at most "max": the oldest not marked go; the newest and the marked stay
        $remove = VersionThinning::plan($list, ['max' => 3] + $settings, $now);
        $this->assertNotContains(1, $remove);
        $this->assertNotContains(9, $remove);
        $this->assertCount(count($list) - 3, $remove);
    }

    public function testTheCountAndTheAge(): void
    {
        $now = Carbon::now();
        $list = $this->list([[1], [2], [3, true], [4], [5]], $now);
        $this->assertSame([4, 5], VersionThinning::plan($list, ['mode' => 'count', 'count' => 2] + VersionThinning::DEFAULTS, $now));

        $list = $this->list([[24 * 500], [24 * 10], [24 * 400], [24 * 400, true]], $now);
        // the newest (even when old) and the marked stay
        $this->assertSame([3], VersionThinning::plan($list, ['mode' => 'days', 'days' => 365] + VersionThinning::DEFAULTS, $now));
        $this->assertSame([], VersionThinning::plan($list, ['mode' => 'days', 'days' => 0] + VersionThinning::DEFAULTS, $now));
    }

    public function testTheNightPutsInTheTrashThenEmptiesIt(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 2, 'batch' => 100, 'trash_days' => 30]);
        $versions = $this->versions([1, 2, 3, 4, 5]);

        // the preview changes nothing
        $preview = VersionThinning::preview();
        $this->assertSame(3, $preview['versions']);
        $this->assertSame(1, $preview['documents']);
        $this->assertCount(5, DocumentVersionService::versions(self::DOC));

        $result = VersionThinning::run();
        $this->assertSame(3, $result['trashed']);
        $this->assertSame([$versions[0]->id, $versions[1]->id], DocumentVersionService::versions(self::DOC)->pluck('id')->all());
        $this->assertSame(3, VersionThinning::trash()['count']);
        $this->assertSame(3, intval(VersionThinning::log()[0]['trashed']));
        // a version in the trash cannot be marked or opened from the list

        // brought back
        $this->assertSame(3, VersionThinning::restore(self::DOC));
        $this->assertCount(5, DocumentVersionService::versions(self::DOC));

        // in the trash past its days: deleted for good
        VersionThinning::run();
        $this->assertSame(0, VersionThinning::purge(null, Carbon::now()->addDays(29)));
        $this->assertSame(3, VersionThinning::purge(null, Carbon::now()->addDays(31)));
        $this->assertSame(2, DocumentVersion::query()->where('document_id', self::DOC)->count());
    }

    public function testAMarkedVersionStaysAndTheBatchIsANight(): void
    {
        VersionThinning::save(['mode' => 'count', 'count' => 1, 'batch' => 2]);
        $versions = $this->versions([1, 2, 3, 4, 5]);
        VersionThinning::mark($versions[3], true);

        $this->assertSame(2, VersionThinning::run()['trashed']);
        $this->assertSame(1, VersionThinning::run()['trashed']);
        $this->assertSame(0, VersionThinning::run()['trashed']);
        $this->assertSame([$versions[0]->id, $versions[3]->id], DocumentVersionService::versions(self::DOC)->pluck('id')->all());
    }

    public function testReplacingKeepsUpToTheMaximumWhileUsed(): void
    {
        config(['exment.document_version_limit' => 10]);
        VersionThinning::save(['max' => 500]);
        $this->assertSame(500, VersionThinning::replaceLimit());
        $this->turn(false);
        $this->assertNull(VersionThinning::replaceLimit());
    }

    public function testThePageConfirmsAPolicyThatRemovesMore(): void
    {
        $this->versions([1, 2, 3, 4, 5]);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('version_thinning'))->assertOk()->assertSee('version-thinning-settings', false);
        $this->get(admin_url('version_thinning') . '?preview=1')->assertOk()->assertSee('data-preview-versions="0"', false)
            // nothing to remove: said so, not "0 versions of 0 files ... (0 nights)"
            ->assertSee(exmtrans('version_thinning.preview_none'))->assertDontSee(exmtrans('version_thinning.preview_result', ['versions' => 0, 'documents' => 0, 'size' => bytesToHuman(0), 'nights' => 0]));

        $form = ['mode' => 'count', 'count' => 2, 'days' => 365, 'max' => 500, 'batch' => 100, 'trash_days' => 30];
        $this->post(admin_url('version_thinning/settings'), $form)->assertRedirect();
        $this->assertSame('auto', VersionThinning::settings()['mode']);
        $this->post(admin_url('version_thinning/settings'), $form + ['confirm' => '3'])->assertRedirect();
        $this->assertSame('count', VersionThinning::settings()['mode']);

        $this->post(admin_url('version_thinning/run'))->assertRedirect();
        $this->assertSame(3, VersionThinning::trash()['count']);
        $this->post(admin_url('version_thinning/restore'))->assertRedirect();
        $this->assertSame(0, VersionThinning::trash()['count']);

        // off at first: no page, the night does nothing
        $this->turn(false);
        $this->get(admin_url('version_thinning'))->assertNotFound();
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('exment:version-thin', ['action' => 'schedule']));
        $this->assertSame(0, VersionThinning::trash()['count']);
    }
}
