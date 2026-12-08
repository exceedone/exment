<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Meili\MeiliStatus;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Support\Facades\Bus;

/**
 * The state of the full-text search on the settings page (ISS02836): the checks in plain words
 * with what to do, [Test the connection], [Build the index] (refused while Meilisearch cannot
 * be used), the commands to paste; system administrators only. Meilisearch itself is not run:
 * MeiliStatus::$probe stands for it.
 */
class MeiliStatusPageTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        if (!class_exists(\Meilisearch\Client::class)) {
            $this->markTestSkipped('meilisearch/meilisearch-php is not installed');
        }
        config(['meilisearch.host' => 'http://127.0.0.1:7799', 'meilisearch.index' => 'exment_test']);
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        MeiliStatus::$probe = null;
        parent::tearDown();
    }

    /** @param array<string, mixed>|\Throwable $stats */
    protected function probe(bool $healthy, $stats): void
    {
        MeiliStatus::$probe = fn () => [$healthy, $stats];
    }

    /** @return array<string, string> key => state */
    protected function states(): array
    {
        $out = [];
        foreach (MeiliStatus::checks() as $check) {
            $out[$check['key']] = $check['state'];
        }
        return $out;
    }

    public function testTheChecksInTheirOrder(): void
    {
        // not reached: it stops there, with what to do
        $this->probe(false, new \RuntimeException('down'));
        $states = $this->states();
        $this->assertSame(MeiliStatus::NG, $states['reach']);
        $this->assertArrayNotHasKey('key', $states);
        $this->assertSame(MeiliStatus::NG, MeiliStatus::overall(MeiliStatus::checks()));

        // reached, but the key is wrong (the stats cannot be read)
        $this->probe(true, new \RuntimeException('401'));
        $states = $this->states();
        $this->assertSame([MeiliStatus::OK, MeiliStatus::NG], [$states['reach'], $states['key']]);

        // all there, the index empty: a warning, with the next step
        $this->probe(true, ['numberOfDocuments' => 0, 'isIndexing' => false]);
        $states = $this->states();
        $this->assertSame(MeiliStatus::OK, $states['key']);
        $this->assertSame(MeiliStatus::WARN, $states['index']);
        $this->assertArrayHasKey('worker', $states);
        $this->assertArrayHasKey('pdf', $states);
        $index = collect(MeiliStatus::checks())->firstWhere('key', 'index');
        $this->assertSame(exmtrans('meili_status.hint.index.warn', ['index' => 'exment_test']), $index['hint']);

        // filled
        $this->probe(true, ['numberOfDocuments' => 1234, 'isIndexing' => false]);
        $this->assertSame(MeiliStatus::OK, $this->states()['index']);

        // no address at all
        config(['meilisearch.host' => '']);
        $this->assertSame(['host' => MeiliStatus::NG], $this->states());
    }

    public function testThePageShowsTheStateAndTheCommands(): void
    {
        $this->probe(false, new \RuntimeException('down'));
        $this->get(admin_url('meili_setting'))->assertOk()
            ->assertSee('id="meili-status" data-state="ng"', false)
            // the address the server gives is not shown (MeiliStatus::hostShown)
            ->assertSee(exmtrans('meili_status.check.reach.ng', ['host' => exmtrans('meili_status.host_hidden')]))
            ->assertDontSee('127.0.0.1:7799')
            ->assertSee(exmtrans('meili_status.hint.reach.ng'))
            ->assertSee('install-meilisearch.sh')
            ->assertSee('install-meilisearch.ps1')
            ->assertSee(exmtrans('meili_status.button_test'))
            // the settings are still there, below
            ->assertSee('name="meili_host"', false);
    }

    /**
     * The address of Meilisearch: hidden when the server gives it (a shared service); shown when
     * the operator allows it, or when the site saved it itself on the settings page.
     */
    public function testTheAddressOfTheServerIsHiddenUnlessAllowed(): void
    {
        $this->probe(true, ['numberOfDocuments' => 1, 'isIndexing' => false]);
        \DB::table('systems')->where('system_name', 'meili_host')->delete();
        System::clearCache();

        $this->assertFalse(MeiliStatus::hostShown());
        $host = collect(MeiliStatus::checks())->firstWhere('key', 'host');
        $this->assertStringNotContainsString('7799', $host['text']);
        $this->assertStringContainsString(exmtrans('meili_status.host_hidden'), $host['text']);
        $this->get(admin_url('meili_setting'))->assertOk()
            ->assertDontSee('127.0.0.1:7799')
            ->assertSee(exmtrans('system.help.meili_host_hidden'));

        // the operator allows it (exment.meili_show_host, e.g. in /etc/exment/exment.php)
        config(['exment.meili_show_host' => true]);
        $this->assertTrue(MeiliStatus::hostShown());
        $this->get(admin_url('meili_setting'))->assertOk()->assertSee('127.0.0.1:7799');
        config(['exment.meili_show_host' => false]);

        // the site saved its own address: shown (the administrator of the site set it)
        System::meili_host('http://127.0.0.1:7788');
        System::clearCache();
        config(['meilisearch.host' => 'http://127.0.0.1:7788']);
        $this->assertTrue(MeiliStatus::hostShown());
        $this->get(admin_url('meili_setting'))->assertOk()->assertSee('127.0.0.1:7788');
    }

    public function testTheButtons(): void
    {
        Bus::fake();
        // cannot be used: the index is not built
        $this->probe(false, new \RuntimeException('down'));
        $this->post(admin_urls('meili_setting', 'test'))->assertRedirect(admin_url('meili_setting'));
        $this->post(admin_urls('meili_setting', 'reindex'))->assertRedirect(admin_url('meili_setting'));
        Bus::assertNotDispatched(\Exceedone\Exment\Jobs\ReindexMeiliTableJob::class);
        Bus::assertNotDispatched(\Exceedone\Exment\Jobs\ApplyMeiliSettingsJob::class);

        // reachable: the settings of the index, then the tables searched
        $this->probe(true, ['numberOfDocuments' => 0, 'isIndexing' => false]);
        $this->post(admin_urls('meili_setting', 'reindex'))->assertRedirect(admin_url('meili_setting'));
        Bus::assertDispatched(\Exceedone\Exment\Jobs\ApplyMeiliSettingsJob::class);
    }

    public function testOnlyTheSystemAdministrators(): void
    {
        Bus::fake();
        $this->probe(true, ['numberOfDocuments' => 0, 'isIndexing' => false]);
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->get(admin_url('meili_setting'), $ajax)->assertForbidden();
        $this->post(admin_urls('meili_setting', 'test'), [], $ajax)->assertForbidden();
        $this->post(admin_urls('meili_setting', 'reindex'), [], $ajax)->assertForbidden();
        Bus::assertNotDispatched(\Exceedone\Exment\Jobs\ApplyMeiliSettingsJob::class);
    }
}
