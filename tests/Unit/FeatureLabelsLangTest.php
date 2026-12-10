<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\UserLocale;

/**
 * The names and the descriptions of the features (Features: 'exment::exment.…') are texts of every
 * installed language, at the place the key says. A text put under another key (the texts of
 * mcp_build were under api_key.purposes) is shown as its key: on the page of the features, and in
 * the notice "new features" of the dashboard.
 */
class FeatureLabelsLangTest extends UnitTestBase
{
    public function testEveryTextOfAFeatureIsThereInEveryLanguage(): void
    {
        $source = (string) file_get_contents(exment_package_path('src/Services/Features.php'));
        preg_match_all("/'exment::exment\\.([a-z0-9_.]+)'/", $source, $found);
        // not the beginning of a key that is put together ('exment::exment.feature.features.' . $name)
        $keys = array_values(array_filter(array_unique($found[1]), fn ($key) => !str_ends_with($key, '.')));
        $this->assertGreaterThan(50, count($keys), 'the keys of Features.php');
        $this->assertContains('feature.features.mcp_build', $keys);

        $missing = [];
        foreach (UserLocale::installed() as $locale) {
            $path = exment_package_path("resources/lang/$locale/exment.php");
            if (!is_file($path)) {
                continue;
            }
            $lang = require $path;
            $this->assertIsArray($lang, "$locale/exment.php");
            foreach ($keys as $key) {
                $text = array_get($lang, $key);
                if (!is_string($text) || $text === '') {
                    $missing[] = "$locale: $key";
                }
            }
        }
        $this->assertSame([], $missing, 'texts of features that are not at their key');
    }
}
