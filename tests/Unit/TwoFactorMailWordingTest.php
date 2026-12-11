<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Auth2factor\LoginMailTemplates;
use Exceedone\Exment\Services\Auth2factor\TwoFactorMailWording;

/**
 * The Japanese mail templates of the login with a code say "二要素認証" as the screens do
 * (ISS03073). New sites: system_template/data/ja/mail_template.xlsx. Installed sites: the
 * texts still exactly as Exment wrote them get the new word; changed ones stay.
 */
class TwoFactorMailWordingTest extends UnitTestBase
{
    /**
     * The rows of the Japanese mail templates of a new site: mail_key_name => column => text.
     *
     * @return array<string, array<string, string>>
     */
    protected function newSiteTemplates(): array
    {
        $path = dirname(__DIR__, 2) . '/system_template/data/ja/mail_template.xlsx';
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
        $rows = $sheet->toArray(null, false, false, false);
        $header = array_map('strval', $rows[0] ?? []);
        $templates = [];
        foreach (array_slice($rows, 2) as $row) {
            $values = [];
            foreach ($header as $index => $name) {
                if (str_starts_with($name, 'value.')) {
                    $values[substr($name, 6)] = str_replace('\n', "\n", strval($row[$index] ?? ''));
                }
            }
            if (($values['mail_key_name'] ?? '') !== '') {
                $templates[$values['mail_key_name']] = $values;
            }
        }
        return $templates;
    }

    public function testANewSiteGetsTheNewWord(): void
    {
        $templates = $this->newSiteTemplates();
        foreach ($templates as $key => $values) {
            foreach ($values as $column => $text) {
                $this->assertDoesNotMatchRegularExpression('/(2|２)\s*段階認証|二段階認証/u', $text, "$key.$column");
            }
        }
        // each text Exment wrote before is the new text with the old word
        foreach (TwoFactorMailWording::oldTexts() as $key => $columns) {
            $this->assertArrayHasKey($key, $templates);
            foreach ($columns as $column => $olds) {
                $this->assertStringContainsString(TwoFactorMailWording::NEW_WORD, $templates[$key][$column], "$key.$column");
                $this->assertSame(str_replace(TwoFactorMailWording::OLD_WORD, TwoFactorMailWording::NEW_WORD, $olds[0]), $templates[$key][$column], "$key.$column");
            }
        }
    }

    public function testTheOldTextsAreKeptForTheComparison(): void
    {
        // LoginMailTemplates::OLD (7.2.5 and older) is not changed: the upgrade compares with it
        $this->assertStringContainsString('Google2段階認証を登録します。', LoginMailTemplates::OLD['verify_2factor_google']['ja']);
        $this->assertStringContainsString('システム全体で2段階認証を開始する', LoginMailTemplates::OLD['verify_2factor_system']['ja']);
    }

    public function testTheUpgradeChangesOnlyTheTextsAsExmentWroteThem(): void
    {
        $table = CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE);
        $this->assertNotNull($table);
        $find = function (string $key) use ($table) {
            return $table->getValueModel()->newQuery()->get()->first(function ($template) use ($key) {
                return $template->getValue('mail_key_name') === $key;
            });
        };
        foreach (['verify_2factor', 'verify_2factor_google', 'verify_2factor_system'] as $key) {
            $this->assertNotNull($find($key), $key);
        }
        $old = TwoFactorMailWording::oldTexts();

        \DB::beginTransaction();
        try {
            // as Exment wrote them (the body of google with \r\n, as a browser sends it)
            $find('verify_2factor')
                ->setValue('mail_view_name', $old['verify_2factor']['mail_view_name'][0])
                ->setValue('mail_subject', $old['verify_2factor']['mail_subject'][0])
                ->save();
            $find('verify_2factor_google')
                ->setValue('mail_view_name', $old['verify_2factor_google']['mail_view_name'][0])
                ->setValue('mail_subject', '【当社】Google2段階認証登録')
                ->setValue('mail_body', str_replace("\n", "\r\n", $old['verify_2factor_google']['mail_body'][0]))
                ->save();
            // 7.2.5 and older: the body without the lines of the login
            $find('verify_2factor_system')
                ->setValue('mail_view_name', '2段階認証_システム疎通確認（社内）')
                ->setValue('mail_subject', $old['verify_2factor_system']['mail_subject'][0])
                ->setValue('mail_body', LoginMailTemplates::OLD['verify_2factor_system']['ja'])
                ->save();

            $changed = TwoFactorMailWording::upgrade();
            sort($changed);
            $this->assertSame([
                'verify_2factor.mail_subject',
                'verify_2factor.mail_view_name',
                'verify_2factor_google.mail_body',
                'verify_2factor_google.mail_view_name',
                'verify_2factor_system.mail_body',
                'verify_2factor_system.mail_subject',
            ], $changed);

            $this->assertSame('二要素認証', $find('verify_2factor')->getValue('mail_view_name'));
            $this->assertSame('[${system:site_name}]二要素認証', $find('verify_2factor')->getValue('mail_subject'));

            $google = $find('verify_2factor_google');
            $this->assertSame('Google二要素認証登録', $google->getValue('mail_view_name'));
            $this->assertSame('【当社】Google2段階認証登録', $google->getValue('mail_subject'), 'a changed text stays');
            $body = strval($google->getValue('mail_body'));
            $this->assertStringContainsString('Google二要素認証を登録します。', $body);
            $this->assertStringContainsString('${login_ip}', $body);
            $this->assertStringNotContainsString('2段階認証', $body);

            $system = $find('verify_2factor_system');
            $this->assertSame('2段階認証_システム疎通確認（社内）', $system->getValue('mail_view_name'), 'a changed text stays');
            $this->assertSame('[${system:site_name}]二要素認証_システム疎通確認', $system->getValue('mail_subject'));
            $this->assertSame(str_replace('2段階認証', '二要素認証', LoginMailTemplates::OLD['verify_2factor_system']['ja']), $system->getValue('mail_body'));

            // a second time: nothing more
            $this->assertSame([], TwoFactorMailWording::upgrade());
            $this->assertSame('二要素認証', $find('verify_2factor')->getValue('mail_view_name'));
        } finally {
            \DB::rollBack();
        }
    }
}
