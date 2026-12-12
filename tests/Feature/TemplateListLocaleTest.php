<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The list of the templates (webapi/template/search) shows the names of the templates in the
 * language of the user (their lang/<locale>/lang.json), not in the language of the site: the
 * route is in groups without exment.user-locale, so the list was read in the language of the
 * site (an English user saw "営業パック").
 */
class TemplateListLocaleTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    /** @var mixed */
    protected $localeBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->localeBefore = config('exment.locale');
        config(['exment.locale' => 'ja', 'exment.locale_from_browser' => false]);
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        UserLocale::clearCache();
        config(['exment.locale' => $this->localeBefore, 'exment.locale_from_browser' => null]);
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: array<int, string>, 2: array<int, string>}>
     */
    public static function locales(): array
    {
        return [
            'en' => ['en', ['Sales pack', 'Asset pack', 'Request pack', 'Contract pack', 'Client management', 'IoT log management', 'System Performance Log'], ['営業パック', '資産パック', '申請パック', '契約管理パック', '顧客管理', 'IoTログ管理', 'システムパフォーマンスログ']],
            'vi' => ['vi', ['Gói bán hàng', 'Gói tài sản', 'Nhật ký hiệu năng hệ thống'], ['営業パック', '資産パック', 'システムパフォーマンスログ']],
            'ja' => ['ja', ['営業パック', 'システムパフォーマンスログ'], ['Sales pack']],
        ];
    }

    /**
     * @param array<int, string> $expected
     * @param array<int, string> $notExpected
     */
    #[DataProvider('locales')]
    public function testTheTemplatesAreListedInTheLanguageOfTheUser(string $locale, array $expected, array $notExpected): void
    {
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user->setSettingValue(UserLocale::SETTING_KEY, $locale);
        UserLocale::clearCache();
        System::clearRequestSession();
        $this->be($user);

        $response = $this->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
        ])->post(admin_url('webapi/template/search'), [
            'name' => 'template',
            'column' => 'template',
        ]);
        $response->assertOk();
        $html = (string) $response->getContent();

        foreach ($expected as $name) {
            $this->assertStringContainsString(e($name), $html, "$locale: $name");
        }
        foreach ($notExpected as $name) {
            $this->assertStringNotContainsString(e($name), $html, "$locale: not $name");
        }
    }
}
