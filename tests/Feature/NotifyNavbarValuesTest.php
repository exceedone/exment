<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\NotifyAction;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\NotifyTarget;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\NotifyService;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\HtmlString;

/**
 * The values in the body of a notification of the page are text; the body is shown as cleaned HTML.
 */
class NotifyNavbarValuesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const BAD = '<b>A & B</b> <a href="http://example.invalid/">click</a> <img src="http://example.invalid/a.png">';
    protected const BAD_ESCAPED = '&lt;b&gt;A &amp; B&lt;/b&gt; &lt;a href=&quot;http://example.invalid/&quot;&gt;click&lt;/a&gt; &lt;img src=&quot;http://example.invalid/a.png&quot;&gt;';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        config(['queue.default' => 'sync']);
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    protected function record(string $text): CustomValue
    {
        $record = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST)->getValueModel();
        $record->setValue(['text' => $text]);
        $record->saved_notify(false);
        $record->save();
        return $record->refresh();
    }

    protected function user(): CustomValue
    {
        return LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user;
    }

    protected function last(): NotifyNavbar
    {
        return NotifyNavbar::withoutGlobalScopes()->orderByDesc('id')->firstOrFail();
    }

    public function testAValueMakesNoTags(): void
    {
        NotifyService::notifyNavbar([
            'subject' => '${value:text}', 'body' => "<i>I</i> \${value:text}\n\${p} \${tag}", 'user' => $this->user(), 'custom_value' => $this->record(static::BAD),
            'prms' => ['p' => '<u>', 'tag' => new HtmlString('<em>E</em>')],
        ]);
        $bell = $this->last();
        $this->assertSame('<i>I</i> ' . static::BAD_ESCAPED . "\n&lt;u&gt; <em>E</em>", $bell->notify_body);
        // the subject is text, the page escapes it
        $this->assertSame(static::BAD, $bell->notify_subject);

        // on the page: the text of the value, no link and no picture of it
        $page = strval($this->get(admin_urls('notify_navbar', $bell->id) . '?content=1')->assertOk()->getContent());
        $this->assertStringContainsString('<i>I</i> &lt;b&gt;A &amp; B&lt;/b&gt;', $page);
        $this->assertStringNotContainsString('<a href="http://example.invalid/', $page);
        $this->assertStringNotContainsString('<img src="http://example.invalid/', $page);
        $this->assertStringNotContainsString('&amp;lt;b', $page);
    }

    public function testALongValueFitsInTheColumn(): void
    {
        foreach ([str_repeat('<&"', 600), str_repeat('あ', 1990) . '<<<<'] as $text) {
            NotifyService::notifyNavbar(['subject' => 'S', 'body' => '${p}', 'user' => $this->user(), 'prms' => ['p' => $text]]);
            $body = strval($this->last()->notify_body);
            $this->assertLessThanOrEqual(2000, mb_strlen($body));
            $this->assertGreaterThan(1980, mb_strlen($body));
            $this->assertSame(1, preg_match('/(?:;|あ)\z/u', $body), mb_substr($body, -12));
        }
    }

    /** the dialog "send mail": the page gets the source as the mail does */
    public function testTheBodyOfTheDialog(): void
    {
        $record = $this->record('a');
        $notify = Notify::where('active_flg', 1)->firstOrFail();
        $notify->action_settings = [['notify_action' => NotifyAction::SHOW_PAGE, 'notify_action_target' => ['created_user']]];
        $target = NotifyTarget::getModelAsUser(CustomTable::getEloquent(SystemTableName::USER)->getValueModel($this->user()->id));
        $this->assertNotNull($target);
        $notify->notifyButtonClick($record, [$target->notifyKey()], 'S dialog', '<i>I</i> ' . NotifyService::toMailSource('<b>x</b>'));
        $this->assertSame('S dialog', $this->last()->notify_subject);
        $this->assertSame('<i>I</i> &lt;b&gt;x&lt;/b&gt;', $this->last()->notify_body);
    }
}
