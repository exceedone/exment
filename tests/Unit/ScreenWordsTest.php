<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Tests\TestCase;

/**
 * Words of the screens that were shown as their keys: every trigger of a notification (the
 * public form ones were missing), the caution of an OAuth provider (the code asked for another
 * key), and the hidden text of a split button.
 */
class ScreenWordsTest extends UnitTestBase
{
    public const LOCALES = ['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'];

    public function testEveryTriggerOfANotificationHasItsWords(): void
    {
        foreach (static::LOCALES as $locale) {
            foreach (array_keys(NotifyTrigger::toArray()) as $name) {
                $this->assertWords('notify.notify_trigger_options.' . strtolower($name), $locale);
            }
        }
    }

    public function testTheCautionOfAnOAuthProviderAndTheSplitButtonHaveTheirWords(): void
    {
        foreach (static::LOCALES as $locale) {
            $this->assertWords('login.message.login_provider_caution', $locale);
            $this->assertWords('common.toggle_dropdown', $locale);
        }
        $code = (string) file_get_contents(__DIR__ . '/../../src/Services/Login/OAuth/OAuthService.php');
        $this->assertStringNotContainsString('oauth_provider_caution', $code);
    }

    protected function assertWords(string $key, string $locale): void
    {
        $full = 'exment::exment.' . $key;
        $this->assertNotSame($full, trans($full, [], $locale), "$key ($locale)");
    }
}
