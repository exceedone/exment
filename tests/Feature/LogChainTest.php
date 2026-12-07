<?php

namespace Exceedone\Exment\Tests\Feature;

use Carbon\Carbon;
use Exceedone\Exment\Model\LoginLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogChain;
use Exceedone\Exment\Services\LogManagement\LogConnection;
use Exceedone\Exment\Services\LogManagement\LogForward;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The chain of the logs (ISS00150, stage 2): no chain without a key; a row changed, a row
 * deleted, the chain changed and the last rows cut off are found; old rows deleted by the
 * retention leave a cut and the check goes on; a new key keeps the old entries checkable; the
 * copies go to a file set on the server, without the key; the page for administrators only.
 */
class LogChainTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.features_locked' => '']);
        Features::save([LogChain::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::log_chain_heads([]);
        System::log_chain_verified([]);
        LogChain::resetPass();
        System::clearCache();
        Features::reset();
        LogConnection::db()->table('log_chain')->delete();
        LogConnection::db()->table('log_chain_cuts')->delete();
        config(['exment.log_integrity_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        config(['exment.log_forward.driver' => 'none']);
        LogForward::reset();
    }

    protected function tearDown(): void
    {
        Features::save([LogChain::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::log_chain_heads([]);
        System::log_chain_verified([]);
        LogForward::reset();
        parent::tearDown();
    }

    /**
     * Login rows an hour ago (sealed: older than the minute of settling).
     *
     * @return array<int, int> their ids
     */
    protected function logins(int $times, string $ip = '192.0.2.9', ?Carbon $at = null): array
    {
        $ids = [];
        for ($i = 0; $i < $times; $i++) {
            $row = (new LoginLog())->forceFill(['login_name' => 'x' . $i, 'provider' => 'pure', 'result' => LoginLog::RESULT_FAILURE,
                'ip' => $ip, 'created_at' => ($at ?? Carbon::now()->subHour())->format('Y-m-d H:i:s')]);
            $row->save();
            $ids[] = intval($row->id);
        }
        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    protected function loginChain(): array
    {
        return LogChain::verify()['login_logs'];
    }

    public function testNoChainWithoutAKey(): void
    {
        config(['exment.log_integrity_keys' => '']);
        $this->logins(2);
        $this->assertSame([], LogChain::seal());
        $this->assertSame(0, LogConnection::db()->table('log_chain')->count());
        // a key too short or badly written is no key
        config(['exment.log_integrity_keys' => 'k1:' . base64_encode('short') . ',bad key']);
        $this->assertFalse(LogChain::hasKey());

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('log_integrity'))->assertOk()->assertSee('data-no-key="1"', false)->assertSee('data-key-state="no"', false);
    }

    public function testChangesAndDeletionsAreFound(): void
    {
        $ids = $this->logins(5);
        LogChain::seal();
        $r = $this->loginChain();
        $this->assertSame([], $r['changed']);
        $this->assertSame([], $r['deleted']);
        $this->assertSame([], $r['broken']);
        $this->assertFalse($r['cut_end']);
        $this->assertSame(0, $r['n_unchained']);
        $this->assertTrue($r['complete']);

        // a row changed
        LoginLog::query()->whereKey($ids[1])->update(['ip' => '203.0.113.1']);
        // a row deleted in the middle
        LoginLog::query()->whereKey($ids[2])->delete();
        // the chain itself changed: the hash of a row written again, without the key
        LogConnection::db()->table('log_chain')->where('table_name', 'login_logs')->where('row_id', $ids[3])->update(['row_hash' => str_repeat('0', 64)]);
        $r = $this->loginChain();
        $this->assertSame([$ids[1]], $r['changed']);
        $this->assertSame([$ids[2]], $r['deleted']);
        $this->assertContains($ids[3], $r['broken']);
        $this->assertFalse(LogChain::clean(LogChain::verify()));

        // the night: the administrators get the bell, the page shows it
        LogChain::runVerify();
        $admin = intval(((array)System::system_admin_users())[0]);
        $this->assertTrue(NotifyNavbar::withoutGlobalScopes()->where('target_user_id', $admin)->get()
            ->contains(fn ($bell) => strval($bell->notify_subject) === strval(exmtrans('log_integrity.bell_subject'))));
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('log_integrity'))->assertOk()->assertSee('data-clean="0"', false)->assertSee('data-key-state="yes"', false);
    }

    public function testAnOperationLogDeletedBySqlIsFound(): void
    {
        // a plugin (an operation log delete batch) or SQL deleting rows: no cut, so "deleted"
        $model = \Exceedone\Exment\Model\OperationLog::class;
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $row = (new $model())->forceFill(['user_id' => 1, 'path' => 'admin/test', 'method' => 'GET', 'ip' => '192.0.2.80', 'input' => '{}',
                'created_at' => Carbon::now()->subHour()->format('Y-m-d H:i:s'), 'updated_at' => Carbon::now()->subHour()->format('Y-m-d H:i:s')]);
            $row->save();
            $ids[] = intval($row->id);
        }
        LogChain::seal();
        $instance = new $model();
        $instance->getConnection()->table($instance->getTable())->where('id', $ids[1])->delete();
        LogChain::resetPass();
        $r = LogChain::verify()['operation_log'];
        $this->assertContains($ids[1], $r['deleted']);
        $this->assertFalse(LogChain::clean(['operation_log' => $r]));
    }

    public function testTheLastRowsCutOffAreFound(): void
    {
        $ids = $this->logins(3);
        LogChain::seal();
        // the last row and its entry deleted together
        LoginLog::query()->whereKey($ids[2])->delete();
        LogConnection::db()->table('log_chain')->where('table_name', 'login_logs')->where('row_id', $ids[2])->delete();
        $r = $this->loginChain();
        $this->assertSame([], $r['deleted']);
        $this->assertTrue($r['cut_end']);
    }

    public function testTheRetentionLeavesACut(): void
    {
        $ids = $this->logins(4);
        LogChain::seal();
        // the old rows deleted by the retention
        $old = LoginLog::query()->where('id', '<=', $ids[1])->pluck('id')->all();
        LoginLog::query()->whereIn('id', $old)->delete();
        $this->assertNotEmpty($old);
        LogChain::cut('login_logs', intval(max(array_merge([0], $old))));
        $this->assertSame(1, LogConnection::db()->table('log_chain_cuts')->where('table_name', 'login_logs')->count());
        // the newer rows go on being sealed and checked from the cut
        $more = $this->logins(2);
        LogChain::seal();
        $r = $this->loginChain();
        $this->assertSame([], $r['deleted']);
        $this->assertSame([], $r['broken']);
        $this->assertFalse($r['cut_end']);
        $this->assertSame(4, $r['checked']);
        $this->assertSame([], array_diff([$ids[2], $ids[3], $more[0], $more[1]], LogConnection::db()->table('log_chain')->where('table_name', 'login_logs')->pluck('row_id')->map(fn ($id) => intval($id))->all()));
    }

    public function testThePruneOfTheLogManagementLeavesACut(): void
    {
        $ids = $this->logins(2);
        LogChain::seal();
        // the retention of the login records deletes the rows older than its days
        $definitions = new \ReflectionMethod(\Exceedone\Exment\Services\LogManagement\LogCatalog::class, 'definitions');
        $definitions->setAccessible(true);
        $prune = $definitions->invoke(null)['login_log']['prune'];
        $prune(Carbon::now());
        $this->assertSame(0, LoginLog::query()->whereIn('id', $ids)->count());
        $cut = LogConnection::db()->table('log_chain_cuts')->where('table_name', 'login_logs')->orderByDesc('id')->first();
        $this->assertNotNull($cut);
        $this->assertSame($ids[1], intval($cut->upto_row_id));
        $r = $this->loginChain();
        $this->assertSame([], $r['deleted']);
        $this->assertFalse($r['cut_end']);
        // and the next rows go on from the cut
        $this->logins(1);
        LogChain::seal();
        $this->assertTrue(LogChain::clean(LogChain::verify()));
    }

    public function testARowThatCameLateIsSealedToo(): void
    {
        // written now (not settled: left for the next run), then a row of an hour ago with a greater id
        [$late] = $this->logins(1, '192.0.2.50', Carbon::now());
        [$early] = $this->logins(1, '192.0.2.51');
        LogChain::seal();
        $chained = fn () => LogConnection::db()->table('log_chain')->where('table_name', 'login_logs')->pluck('row_id')->map(fn ($id) => intval($id))->all();
        $this->assertContains($early, $chained());
        $this->assertNotContains($late, $chained());
        // the next run: the row below the greatest id chained is sealed all the same
        LogChain::seal(Carbon::now()->addMinutes(2));
        $this->assertContains($late, $chained());
        $r = $this->loginChain();
        $this->assertSame([], $r['broken']);
        $this->assertSame(0, $r['n_unchained']);
    }

    public function testARowNotChainedIsCounted(): void
    {
        // a row of 3 hours ago (older than the job seals late rows) whose entry was taken out
        [$old] = $this->logins(1, '192.0.2.60', Carbon::now()->subHours(3));
        LogChain::seal();
        LogConnection::db()->table('log_chain')->where('table_name', 'login_logs')->where('row_id', $old)->delete();
        $r = $this->loginChain();
        $this->assertContains($old, $r['unchained']);
        $this->assertFalse(LogChain::clean(['login_logs' => $r]));
    }

    public function testRowsNotSealedYetAreNotCounted(): void
    {
        // turned on over old rows: the job seals SEAL_LIMIT rows a run; a check before it catches up
        // counts nothing for the rows after the end of the chain
        $ids = $this->logins(3, '192.0.2.70', Carbon::now()->subHours(5));
        $r = $this->loginChain();
        $this->assertSame(0, $r['n_unchained']);
        $this->assertTrue(LogChain::clean(['login_logs' => $r]));
        LogChain::seal();
        LogChain::resetPass();
        // sealed: the entry of a row below the end taken out is found (the end kept with the head)
        LogConnection::db()->table('log_chain')->where('table_name', 'login_logs')->where('row_id', end($ids))->delete();
        $r = $this->loginChain();
        $this->assertContains(end($ids), $r['unchained']);
    }

    public function testTheCheckGoesOnFromWhereItStopped(): void
    {
        $this->logins(5);
        LogChain::seal();
        // a small piece: not all read, so not "no problem"
        $kept = LogChain::runVerify(2);
        $this->assertFalse($kept['complete']);
        $this->assertFalse($kept['clean']);
        $this->assertGreaterThan(0, $kept['tables']['login_logs']['left']);
        $this->assertTrue(LogChain::clean($kept['tables']));
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('log_integrity'))->assertOk()->assertSee('data-clean="partway"', false);
        // the next runs go on and end
        $checked = intval($kept['tables']['login_logs']['checked']);
        for ($i = 0; $i < 50 && !$kept['complete']; $i++) {
            $kept = LogChain::runVerify(2000);
        }
        $this->assertTrue($kept['complete']);
        $this->assertTrue($kept['clean']);
        // the pass went on (did not start again from the first)
        $this->assertGreaterThan($checked, intval($kept['tables']['login_logs']['checked']));
        // and the next pass starts again
        $this->assertSame([], array_filter((array)LogChain::verified()['tables'], fn ($r) => !$r['complete']));
    }

    public function testANewKeyKeepsTheOldEntries(): void
    {
        $this->logins(2);
        LogChain::seal();
        config(['exment.log_integrity_keys' => 'k2:' . base64_encode(str_repeat('b', 32)) . ',k1:' . base64_encode(str_repeat('a', 32))]);
        $this->logins(2);
        LogChain::seal();
        $this->assertSame(['k1', 'k2'], LogConnection::db()->table('log_chain')->where('table_name', 'login_logs')->distinct()->orderBy('key_id')->pluck('key_id')->all());
        $this->assertTrue(LogChain::clean(LogChain::verify()));
        // the old key taken away: its entries can no longer be checked
        config(['exment.log_integrity_keys' => 'k2:' . base64_encode(str_repeat('b', 32))]);
        $old = LogConnection::db()->table('log_chain')->where('table_name', 'login_logs')->where('key_id', 'k1')->count();
        $this->assertGreaterThanOrEqual(2, $old);
        $r = $this->loginChain();
        // not "changed": the old key is needed
        $this->assertSame([], $r['broken']);
        $this->assertSame($old, $r['n_no_key']);
    }

    public function testTheCopiesGoToAFileWithoutTheKey(): void
    {
        $path = sys_get_temp_dir() . '/exment-log-forward-' . uniqid() . '.log';
        config(['exment.log_forward.driver' => 'file', 'exment.log_forward.path' => $path]);
        LogForward::reset();
        $this->logins(1, '198.51.100.23');
        LogChain::seal();
        $text = strval(@file_get_contents($path));
        @unlink($path);
        $this->assertStringContainsString('login_logs', $text);
        $this->assertStringContainsString('198.51.100.23', $text);
        $this->assertStringNotContainsString(base64_encode(str_repeat('a', 32)), $text);
        // an unknown driver is none
        config(['exment.log_forward.driver' => 'http']);
        $this->assertSame('none', LogForward::driver());
    }

    public function testThePageIsForAdministrators(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertNotSame(200, $this->get(admin_url('log_integrity'))->getStatusCode());
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
        $this->logins(1);
        $this->post(admin_url('log_integrity/verify'))->assertRedirect();
        $this->assertTrue((bool)(LogChain::verified()['clean'] ?? false));
        $html = $this->get(admin_url('log_integrity'))->assertOk()->assertSee('data-clean="1"', false)->getContent();
        // never the key
        $this->assertStringNotContainsString(base64_encode(str_repeat('a', 32)), strval($html));

        Features::save([LogChain::FEATURE => ['enabled' => false, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $this->assertSame([], LogChain::seal());
    }
}
