<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Storage\Disk\PluginDiskService;
use Exceedone\Exment\Storage\Disk\TemplateDiskService;

/**
 * Two operations of the same second (a plugin installed while a template is imported, two
 * uploads) each have their own folder in admin_tmp: the first to finish no longer deletes the
 * files of the other.
 */
class TmpFolderUniqueTest extends UnitTestBase
{
    public function testTwoOperationsOfTheSameSecondHaveTheirOwnFolder(): void
    {
        $dirs = [
            (new TemplateDiskService('a'))->tmpDiskItem()->dirName(),
            (new TemplateDiskService('a'))->tmpDiskItem()->dirName(),
            (new PluginDiskService())->tmpDiskItem()->dirName(),
            (new PluginDiskService())->tmpDiskItem()->dirName(),
        ];
        $this->assertCount(4, array_unique($dirs));
        foreach ($dirs as $dir) {
            $this->assertMatchesRegularExpression('/^\d{14}_[0-9a-zA-Z]+$/', $dir);
        }
    }
}
