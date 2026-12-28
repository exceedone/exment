<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\DataArchive\JsonText;
use PHPUnit\Framework\TestCase;

/**
 * The json of the rows of an archive with its \uXXXX as the characters (the search of an archive
 * made on MariaDB, where the json is kept as PHP wrote it).
 */
class DataArchiveJsonTextTest extends TestCase
{
    public function testTheEscapesBecomeTheCharacters(): void
    {
        $escaped = strval(json_encode(['text' => 'りんご', 'emoji' => "\u{1F34E}"]));
        $this->assertStringContainsString('\\u308a\\u3093\\u3054', $escaped);
        $plain = JsonText::unescape($escaped);
        $this->assertSame('{"text":"りんご","emoji":"' . "\u{1F34E}" . '"}', $plain);
        $this->assertSame(json_decode($escaped, true), json_decode($plain, true));
    }

    public function testTheJsonStaysTheSame(): void
    {
        // a quote, a backslash, a control character, U+2028, a lone surrogate and "\\u3042" (a backslash, then "u3042")
        $value = ['a' => "\"\\\n\u{2028}", 'b' => '\\u3042', 'c' => 'あ/い', 'd' => [], 'e' => new \stdClass(), 'f' => 1.5];
        $escaped = strval(json_encode($value));
        $plain = JsonText::unescape($escaped);
        $this->assertEquals(json_decode($escaped), json_decode($plain));
        $this->assertStringContainsString('あ\\/い', $plain);
        $this->assertStringContainsString('\\\\u3042', $plain);
        $this->assertStringContainsString('\\u2028', $plain);
        $this->assertStringContainsString('{}', $plain);

        $lone = '["\\ud83c x"]';
        $this->assertSame($lone, JsonText::unescape($lone));
    }

    public function testNotJsonStaysAsItIs(): void
    {
        foreach (['\\u308a\\u3093\\u3054', '{\\u308a', 'りんご', '', '"\\u308a"'] as $text) {
            $this->assertSame($text, JsonText::unescape($text));
        }
        $row = ['id' => 3, 'value' => '{"text":"\\u308a\\u3093\\u3054"}', 'memo' => '\\u308a', 'deleted_at' => null];
        $this->assertSame(['id' => 3, 'value' => '{"text":"りんご"}', 'memo' => '\\u308a', 'deleted_at' => null], JsonText::row($row));
    }
}
