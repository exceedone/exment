<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\RestoreCommand;

/**
 * Lines of a text with Japanese are not cut inside a character: '/\R/' without the flag u also
 * takes the byte 0x85, which is inside characters of UTF-8 (内 is E5 86 85, 案 is E6 A1 88).
 * The log of a restore on the command line, and the columns of a table definition of a backup.
 */
class SplitLinesUtf8Test extends UnitTestBase
{
    public function testTheBugItself(): void
    {
        // what the old code did: the line is cut inside 内
        $this->assertCount(2, preg_split('/\R/', '案内') ?: []);
        $this->assertCount(1, preg_split('/\r\n|\r|\n/', '案内') ?: []);
    }

    public function testTheLogOfARestoreKeepsItsJapaneseLines(): void
    {
        $method = new \ReflectionMethod(RestoreCommand::class, 'lines');
        $method->setAccessible(true);
        $text = "リストアの案内\r\n内容を確かめました\n最後の行\r";
        $this->assertSame(['リストアの案内', '内容を確かめました', '最後の行', ''], $method->invoke(null, $text));
        // bytes that are not UTF-8 are kept, not lost
        $this->assertSame(["\xff\xfe", 'ok'], $method->invoke(null, "\xff\xfe\nok"));
    }

    public function testTheColumnsOfADefinitionWithAJapaneseComment(): void
    {
        $connection = \DB::connection();
        if (!$connection instanceof \Exceedone\Exment\Database\MySqlConnection) {
            $this->markTestSkipped('MySQL only');
        }
        $def = tempnam(sys_get_temp_dir(), 'exment-def-');
        $this->assertIsString($def);
        try {
            file_put_contents($def, implode("\n", [
                'CREATE TABLE `exm__sample` (',
                "  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '案内の番号',",
                "  `value` json DEFAULT NULL COMMENT '内容',",
                "  `column_name` varchar(768) GENERATED ALWAYS AS (json_unquote(json_extract(`value`,_utf8mb4'$.name'))) VIRTUAL COMMENT '内線',",
                "  `created_at` timestamp NULL DEFAULT NULL,",
                '  PRIMARY KEY (`id`)',
                ') ENGINE=InnoDB;',
                '',
            ]));
            $method = new \ReflectionMethod($connection, 'definitionColumns');
            $method->setAccessible(true);
            $this->assertSame(['id', 'value', 'created_at'], $method->invoke($connection, $def, 'exm__sample'));
        } finally {
            @unlink($def);
        }
    }
}
