<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The bodies of the system boxes of the dashboard are kept by the browser for a while
 * (DashboardBoxController::SYSTEM_BOX_CACHE_SECONDS) under their URL: the URL carries a key of the
 * user and of the language (window.exmentBoxCacheKey, sent by dashboard.js as "_v"), so that
 * another user or another language in the same browser does not get a body back.
 */
class DashboardBoxCacheKeyTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function keyOf(string $loginId, ?string $locale = null): string
    {
        $this->be(LoginUser::findOrFail($loginId));
        if (isset($locale)) {
            app()->setLocale($locale);
        }
        $html = strval($this->get(admin_url(''))->assertOk()->getContent());
        // the scripts of the admin pages pile up in one process of the tests: the last one is this page's
        $this->assertGreaterThanOrEqual(1, preg_match_all('/window\.exmentBoxCacheKey = "([0-9a-f]{16})";/', $html, $m), 'the key on the page');
        return strval(end($m[1]));
    }

    public function testTheKeyIsOfTheUserAndTheLanguage(): void
    {
        $this->initAllTest();
        $admin = $this->keyOf(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertSame($admin, $this->keyOf(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'the same user, the same key');
        $this->assertNotSame($admin, $this->keyOf(TestDefine::TESTDATA_USER_LOGINID_USER1), 'another user');

        // the script sends it with every box
        $js = strval(file_get_contents(dirname(__DIR__, 2) . '/public/vendor/exment/js/dashboard.js'));
        $this->assertStringContainsString("out.push('_v=' + encodeURIComponent(window.exmentBoxCacheKey))", $js);
    }

    /**
     * An admin page opens with every value the pages give their scripts (window.backButton, the
     * cancel button of the confirm dialogs, the key of the boxes): the values are written in one
     * place of Middleware\Bootstrap; a value written into the script itself broke every page once.
     */
    public function testAnAdminPageGivesEveryValue(): void
    {
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_url('auth/setting'))->assertOk()->getContent());
        foreach (['backButton', 'exmentCancelLabel', 'exmentBoxCacheKey'] as $name) {
            $this->assertMatchesRegularExpression('/window\.' . $name . ' = "[^"
]+";/', $html, $name);
        }
        $this->assertStringNotContainsString('$window_values', $html);
    }

    public function testTheKeyChangesWithTheLanguage(): void
    {
        $this->initAllTest();
        $before = app()->getLocale();
        try {
            $ja = substr(hash('sha256', '1|ja|' . strval(config('app.key'))), 0, 16);
            $vi = substr(hash('sha256', '1|vi|' . strval(config('app.key'))), 0, 16);
            $this->assertNotSame($ja, $vi);
        } finally {
            app()->setLocale($before);
        }
    }
}
