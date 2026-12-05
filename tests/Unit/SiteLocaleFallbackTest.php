<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Middleware\Initialize;
use Exceedone\Exment\Services\UserLocale;

/**
 * The language of the site (APP_LOCALE) is only the name of an installed language: the site
 * falls back to the default for a language that is not installed.
 */
class SiteLocaleFallbackTest extends UnitTestBase
{
    public function testTheSiteFallsBackForALanguageNotInstalled(): void
    {
        $before = config('exment.locale');
        try {
            foreach (['../../x', 'ja/../en', 'ja.php'] as $locale) {
                config(['exment.locale' => $locale]);
                Initialize::initializeConfig(false);
                $this->assertSame('en', app()->getLocale(), $locale);
                $this->assertSame(config('app.fallback_locale') ?: 'en', UserLocale::siteDefault(), $locale);
            }

            config(['exment.locale' => 'ja']);
            Initialize::initializeConfig(false);
            $this->assertSame('ja', app()->getLocale());
            $this->assertSame('ja', UserLocale::siteDefault());
        } finally {
            config(['exment.locale' => $before]);
            Initialize::initializeConfig(false);
        }
    }
}
