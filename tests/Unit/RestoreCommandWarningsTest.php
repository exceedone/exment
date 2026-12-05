<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\RestoreCommand;
use Exceedone\Exment\Services\BackupRestore\Restore;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * exment:restore tells on the command line what the screen tells after a restore: the config files
 * of the backup skipped, and a backup whose table definition is cut short (its tables kept).
 */
class RestoreCommandWarningsTest extends UnitTestBase
{
    /**
     * @param array<int, string> $printed the lines of the progress already printed
     */
    protected function warningsOf(bool $configSkipped, bool $cutShort, array $printed = []): string
    {
        $restore = new class ($configSkipped, $cutShort) extends Restore {
            public function __construct(private bool $skipped, private bool $cut)
            {
            }

            public function isConfigSkipped(): bool
            {
                return $this->skipped;
            }

            public function isDefinitionCutShort(): bool
            {
                return $this->cut;
            }
        };
        $command = new RestoreCommand();
        $property = new \ReflectionProperty($command, 'restore');
        $property->setAccessible(true);
        $property->setValue($command, $restore);
        $lines = new \ReflectionProperty($command, 'printed');
        $lines->setAccessible(true);
        $lines->setValue($command, $printed);
        $buffer = new BufferedOutput();
        $command->setOutput(new OutputStyle(new ArrayInput([]), $buffer));
        $method = new \ReflectionMethod($command, 'warnAfterRestore');
        $method->setAccessible(true);
        $method->invoke($command);
        return $buffer->fetch();
    }

    public function testACutShortBackupIsTold(): void
    {
        $out = $this->warningsOf(false, true);
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_definition_incomplete')), $out);
        $this->assertStringNotContainsString(strval(exmtrans('backup.message.restore_config_skipped')), $out);
    }

    public function testBothAndNone(): void
    {
        $out = $this->warningsOf(true, true);
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_config_skipped')), $out);
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_definition_incomplete')), $out);
        $this->assertSame('', trim($this->warningsOf(false, false)));
    }

    public function testANoteThePrintedProgressSaidIsNotRepeated(): void
    {
        $cut = strval(exmtrans('backup.message.restore_definition_incomplete'));
        // the progress said it already ("[6/6] ... warning: ..."): not again at the end
        $out = $this->warningsOf(true, true, ['[6/6] 仕上げ  警告: ' . $cut]);
        $this->assertStringNotContainsString($cut, $out);
        $this->assertStringContainsString(strval(exmtrans('backup.message.restore_config_skipped')), $out);
    }
}
