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
    protected function warningsOf(bool $configSkipped, bool $cutShort): string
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
}
