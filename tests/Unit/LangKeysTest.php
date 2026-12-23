<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\UserLocale;

/**
 * Every installed language (each folder of resources/lang) has every text of ja (ISS02835).
 * As the command exment:checklang, which lists the missing keys.
 */
class LangKeysTest extends UnitTestBase
{
    public function testEveryInstalledLocaleHasTheKeysOfJa(): void
    {
        $ja = require exment_package_path('resources/lang/ja/exment.php');
        $this->assertIsArray($ja);
        $jaKeys = array_keys(array_dot($ja));

        $missing = [];
        foreach (UserLocale::installed() as $locale) {
            $path = exment_package_path("resources/lang/$locale/exment.php");
            if ($locale === 'ja' || !is_file($path)) {
                continue;
            }
            $lang = require $path;
            $this->assertIsArray($lang, "$locale/exment.php");
            $flat = array_dot($lang);
            foreach ($jaKeys as $key) {
                if (!array_key_exists($key, $flat)) {
                    $missing[$locale][] = $key;
                }
            }
        }

        $report = collect($missing)->map(function ($keys, $locale) {
            return "$locale: " . count($keys) . " missing (" . implode(', ', array_slice($keys, 0, 20)) . (count($keys) > 20 ? ', ...' : '') . ')';
        })->implode("\n");
        $this->assertEmpty($missing, "missing keys (php artisan exment:checklang lists all):\n" . $report);
    }

    /** The keys that were used without a text when the test was made. Not a list to add to. */
    private const WITHOUT_TEXT = [
        'template.upload_template_excel', 'template.help.upload_template_excel', 'login.message.oauth_provider_caution', 'login.options',
        'dashboard_box_system_pages.barcode', 'notify.target_id', 'common.design_setting', 'common.confirm_complete_setting', 'common.css_js_setting',
        'common.option_setting', 'custom_form_public.notify_target', 'custom_column.options.use_label_flg',
    ];

    /** A text that is not there is shown as its key ("exment::exment.common.manual"). With the test above: in every language. */
    public function testEveryTextThatIsUsedIsThere(): void
    {
        $ja = require exment_package_path('resources/lang/ja/exment.php');
        $this->assertIsArray($ja);

        $used = [];
        foreach (['src', 'resources/views'] as $folder) {
            foreach (\File::allFiles(exment_package_path($folder)) as $file) {
                if ($file->getExtension() === 'php' && preg_match_all('/\bexmtrans\(\s*([\'"])([\w\-]+(?:\.[\w\-]+)*)\1\s*[,)]/', $file->getContents(), $matches) > 0) {
                    foreach ($matches[2] as $key) {
                        $used[$key] = $file->getRelativePathname();
                    }
                }
            }
        }
        $this->assertGreaterThan(1000, count($used));
        $missing = array_filter($used, fn ($file, $key) => !array_has($ja, $key) && !in_array($key, self::WITHOUT_TEXT, true), ARRAY_FILTER_USE_BOTH);
        $this->assertSame([], $missing, 'used, but not in resources/lang/ja/exment.php');
    }
}
