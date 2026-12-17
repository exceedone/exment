<?php

namespace Exceedone\Exment\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The help links that open a heading of a manual page ("...#/column?id=<heading>").
 *
 * getManualUrl() opens the Japanese manual for ja and the English one for every other language,
 * so the heading has to be in that language too. It was the text of the user's language: in
 * German, Spanish, Korean, Vietnamese and Chinese the English page has no such heading and the
 * link opened the top of the page. Three texts were not the heading of the manual at all.
 *
 * The headings are those of https://exment.net/docs/ (the manual turns "#/ja/page?id=<heading>"
 * into "ja/page.html#<the anchor of the heading>").
 */
class ManualAnchorLinkTest extends FeatureTestBase
{
    /** @var string */
    protected $appLocale;
    /** @var string|null */
    protected $manualUrl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->appLocale = app()->getLocale();
        $this->manualUrl = config('exment.manual_url');
        config(['exment.manual_url' => 'https://exment.net/docs/#/']);
    }

    protected function tearDown(): void
    {
        config(['exment.manual_url' => $this->manualUrl]);
        app()->setLocale($this->appLocale);
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function localeProvider(): array
    {
        return ['de' => ['de'], 'en' => ['en'], 'es' => ['es'], 'ja' => ['ja'], 'ko' => ['ko'], 'vi' => ['vi'], 'zh_CN' => ['zh_CN']];
    }

    #[DataProvider('localeProvider')]
    public function testTheHeadingIsInTheLanguageOfTheManualThatOpens(string $locale): void
    {
        app()->setLocale($locale);
        $ja = $locale === 'ja';

        // a text that is also a label of the screen: the label stays in the user's language
        $this->assertSame($ja ? '検索インデックス' : 'Index Enabled', \Exment::getManualAnchor('custom_column.options.index_enabled'));
        $this->assertSame(trans('exment::exment.custom_column.options.index_enabled', [], $locale), exmtrans('custom_column.options.index_enabled'));

        $this->assertSame($ja ? 'タスクスケジュール' : 'Task Schedule', \Exment::getManualAnchor('common.help.task_schedule_id'));
        $this->assertSame($ja ? 'データ自動共有設定' : 'Data Share Setting', \Exment::getManualAnchor('custom_table.custom_column_multi.share_settings'));
        $this->assertSame($ja ? 'メンテナンスモードの解除' : 'Release maintenance mode', \Exment::getManualAnchor('error.maintenance_id'));

        // the link of "more help" (getMoreTag) uses it
        $url = ($ja ? 'https://exment.net/docs/#/ja/' : 'https://exment.net/docs/#/') . 'column?id=' . ($ja ? '計算式' : 'Calc Formula');
        $this->assertStringContainsString('href="' . $url . '"', \Exment::getMoreTag('column', 'custom_column.options.calc_formula'));
    }

    /**
     * The three texts that were not a heading of the manual page.
     */
    #[DataProvider('localeProvider')]
    public function testTheTextsAreTheHeadingsOfTheManual(string $locale): void
    {
        app()->setLocale($locale);
        $ja = $locale === 'ja';

        // notify.html "## 一覧画面表示" / "## List screen display"
        $this->assertSame($ja ? '一覧画面表示' : 'List screen display', \Exment::getManualAnchor('notify.notify_moved_tag'));
        // notify_webhook.html "## Slack ID設定方法" / "## How to set the Slack ID"
        $this->assertSame($ja ? 'slack-id設定方法' : 'How to set the Slack ID', \Exment::getManualAnchor('notify.mention_setting_manual_id'));
        // data_import_export.html "### 別テーブルのデータの指定方法変更" / its anchor in English
        $this->assertSame(
            $ja ? '別テーブルのデータの指定方法変更' : 'Change of specification method of data of parent table',
            \Exment::getManualAnchor('custom_column.help.select_import_column_id_key')
        );
    }

    /**
     * No link is built with the text of the user's language any more.
     */
    public function testNoLinkUsesTheTextOfTheUsersLanguageAsTheHeading(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if (preg_match('/\?id=[\'"]\s*\.\s*exmtrans\(/', (string) file_get_contents($file->getPathname())) === 1) {
                $found[] = $file->getFilename();
            }
        }
        $this->assertSame([], $found);
    }
}
