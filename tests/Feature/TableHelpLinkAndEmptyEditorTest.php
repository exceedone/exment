<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\ColumnItems\CustomColumns\Editor;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\UserLocale;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Two small things of the screens:
 *
 * - Custom table, new: the link of the help of "Use ID as Label" was built with a language key
 *   that does not exist, so it ended with the raw key ("...column?id=exment::exment.custom_column
 *   .options.use_label_flg"). It goes to the heading of that setting on the manual page "table".
 * - A form with an editor column and no value yet (a new notice): Editor::replaceImgUrl() passed
 *   null to preg_match_all() (E_DEPRECATED on PHP 8.1+, a TypeError on PHP 9).
 *
 * The language of the user is set inside the test transaction and rolled back.
 */
class TableHelpLinkAndEmptyEditorTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var string|null */
    protected $configLocale;
    /** @var string */
    protected $appLocale;
    /** @var string|null */
    protected $manualUrl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->configLocale = config('exment.locale');
        $this->appLocale = app()->getLocale();
        $this->manualUrl = config('exment.manual_url');
    }

    protected function tearDown(): void
    {
        config(['exment.locale' => $this->configLocale, 'exment.manual_url' => $this->manualUrl]);
        app()->setLocale($this->appLocale);
        UserLocale::clearCache();
        System::clearCache();
        parent::tearDown();
    }

    /**
     * The headings are those of the manual: https://exment.net/docs/ja/table.html and
     * https://exment.net/docs/table.html (the manual turns "#/ja/table?id=<heading>" into
     * "ja/table.html#<the anchor of the heading>").
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function localeProvider(): array
    {
        return [
            'ja' => ['ja', 'https://exment.net/docs/#/ja/table?id=IDをラベルに使用する', 'IDをラベルに使用する'],
            'en' => ['en', 'https://exment.net/docs/#/table?id=Use ID for labels', 'Use ID as Label'],
        ];
    }

    #[DataProvider('localeProvider')]
    public function testTheHelpOfUseLabelIdLinksToTheManual(string $locale, string $url, string $label): void
    {
        $html = $this->tableCreatePage($locale);

        // the page is in the language asked for
        $this->assertStringContainsString($label, $html);

        // the help of the field: from its hidden input to the end of the help text
        $this->assertSame(1, preg_match('/name="options\[use_label_id_flg\]".*?<span[^>]*>(?<help>.*?)<\/span>/su', $html, $match));
        $help = $match['help'] ?? '';
        $this->assertStringNotContainsString('custom_column.options.', $help);
        $this->assertStringNotContainsString('exment::', $help);

        // one link, to the heading of the manual (the page writes the href percent-encoded)
        $this->assertSame(1, preg_match_all('/<a\s[^>]*href="(?<href>[^"]*)"/u', $help, $links));
        $this->assertSame($url, rawurldecode(html_entity_decode($links['href'][0], ENT_QUOTES | ENT_HTML5)));

        // no raw key in a link of the page
        $this->assertDoesNotMatchRegularExpression('/href="[^"]*(?:exment::|custom_column\.options\.)/u', $html);
    }

    /**
     * Every language has the heading; the ones without a manual of their own use the English one.
     */
    public function testEveryLanguageHasTheHeadingOfTheManual(): void
    {
        foreach (['de', 'en', 'es', 'ja', 'ko', 'vi', 'zh_CN'] as $locale) {
            $key = 'exment::exment.custom_table.help.use_label_id_flg_id';
            $this->assertSame(
                $locale === 'ja' ? 'IDをラベルに使用する' : 'Use ID for labels',
                trans($key, [], $locale),
                $locale
            );
        }
    }

    public function testReplaceImgUrlLeavesAnEmptyValueAsItIs(): void
    {
        [$values, $deprecations] = $this->captureDeprecations(function () {
            return [
                Editor::replaceImgUrl(null),
                Editor::replaceImgUrl(''),
                Editor::replaceImgUrl('<p>text</p>'),
                Editor::replaceImgUrl('<p><img src="https://example.com/a.png" alt="a"></p>'),
            ];
        });

        $this->assertSame([], $deprecations);
        $this->assertNull($values[0]);
        $this->assertSame('', $values[1]);
        $this->assertSame('<p>text</p>', $values[2]);
        $this->assertSame('<p><img src="https://example.com/a.png" alt="a"></p>', $values[3]);
    }

    public function testANewNoticeFormRendersWithoutADeprecation(): void
    {
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        [$response, $deprecations] = $this->captureDeprecations(function () {
            return $this->get(admin_url('data/information/create'));
        });

        $response->assertOk();
        // the editor of the body is on the page
        $this->assertStringContainsString('value[body]', (string) $response->getContent());
        $this->assertSame([], $deprecations);
    }

    protected function tableCreatePage(string $locale): string
    {
        config(['exment.locale' => $locale, 'exment.manual_url' => 'https://exment.net/docs/#/']);
        app()->setLocale($locale);
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $user->setSettingValue(UserLocale::SETTING_KEY, $locale);
        UserLocale::clearCache();
        System::clearRequestSession();
        $this->be($user);

        $response = $this->get(admin_url('table/create'));
        $response->assertOk();

        return (string) $response->getContent();
    }

    /**
     * Run $callback and return [its result, every deprecation it raised in Editor.php or about a
     * null passed to an internal function]. Unrelated framework deprecations are ignored.
     *
     * @param callable $callback
     * @return array{0: mixed, 1: array<string>}
     */
    protected function captureDeprecations(callable $callback): array
    {
        $captured = [];
        set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$captured) {
            if (basename($errfile) === 'Editor.php' || str_contains($errstr, 'preg_match_all(): Passing null')) {
                $captured[] = $errstr . ' @ ' . basename($errfile) . ':' . $errline;
            }
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);

        try {
            $result = $callback();
        } finally {
            restore_error_handler();
        }

        return [$result, $captured];
    }
}
