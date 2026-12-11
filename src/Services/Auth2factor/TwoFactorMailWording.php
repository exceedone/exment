<?php

namespace Exceedone\Exment\Services\Auth2factor;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Enums\SystemTableName;

/**
 * The Japanese mail templates of the login with a code say "二要素認証", as the screens do
 * (ISS03073), not "2段階認証". A new site gets them from system_template/data/ja. An installed
 * site: a name, subject or body still exactly as Exment wrote it gets the new word; one somebody
 * changed stays.
 */
class TwoFactorMailWording
{
    public const OLD_WORD = '2段階認証';
    public const NEW_WORD = '二要素認証';

    /** The texts Exment wrote with the old word: mail_key_name => column => the texts. */
    public const OLD = [
        'verify_2factor' => [
            'mail_view_name' => ['2段階認証'],
            'mail_subject' => ['[${system:site_name}]2段階認証'],
        ],
        'verify_2factor_google' => [
            'mail_view_name' => ['Google2段階認証登録'],
            'mail_subject' => ['[${system:site_name}]Google2段階認証登録'],
        ],
        'verify_2factor_system' => [
            'mail_view_name' => ['2段階認証_システム疎通確認'],
            'mail_subject' => ['[${system:site_name}]2段階認証_システム疎通確認'],
        ],
    ];

    /**
     * The texts Exment wrote with the old word, by template and column: those above, and the
     * bodies (with the lines of the login, ISS00268, and those of 7.2.5 and older).
     *
     * @return array<string, array<string, array<int, string>>>
     */
    public static function oldTexts(): array
    {
        $texts = static::OLD;
        foreach (['verify_2factor_google', 'verify_2factor_system'] as $key) {
            $old = LoginMailTemplates::OLD[$key]['ja'];
            $texts[$key]['mail_body'] = [LoginMailTemplates::withLogin($old, 'ja'), $old];
        }
        return $texts;
    }

    /**
     * Give the new word to the texts still as Exment wrote them. Running it again changes nothing.
     *
     * @return array<int, string> "mail_key_name.column" of the texts changed
     */
    public static function upgrade(): array
    {
        $table = CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE);
        if (!isset($table)) {
            return [];
        }
        $changed = [];
        $oldTexts = static::oldTexts();
        foreach ($table->getValueModel()->newQuery()->get() as $template) {
            $key = strval($template->getValue('mail_key_name'));
            if (!isset($oldTexts[$key])) {
                continue;
            }
            $dirty = false;
            foreach ($oldTexts[$key] as $column => $olds) {
                $value = str_replace("\r\n", "\n", strval($template->getValue($column)));
                if (!in_array($value, $olds, true)) {
                    continue;
                }
                $template->setValue($column, str_replace(static::OLD_WORD, static::NEW_WORD, $value));
                $changed[] = "$key.$column";
                $dirty = true;
            }
            if ($dirty) {
                $template->save();
            }
        }
        return $changed;
    }
}
