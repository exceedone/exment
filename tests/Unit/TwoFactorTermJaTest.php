<?php

namespace Exceedone\Exment\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The Japanese screens call the login with a code "二要素認証" everywhere (ISS03073): not
 * "2段階認証" / "2 段階認証" / "二段階認証" in some places and another word in others.
 */
class TwoFactorTermJaTest extends TestCase
{
    public function testJapaneseUsesOneTerm(): void
    {
        $path = dirname(__DIR__, 2) . '/resources/lang/ja/exment.php';
        $text = file_get_contents($path);
        $this->assertIsString($text);

        $this->assertDoesNotMatchRegularExpression('/(2|２)\s*段階認証|二段階認証/u', $text);

        $lang = require $path;
        $this->assertSame('二要素認証', $lang['2factor']['2factor']);
        $this->assertSame('二要素認証を使用する', $lang['2factor']['login_use_2factor']);
    }
}
