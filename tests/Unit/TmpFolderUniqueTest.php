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

    public function testDeletingTheFolderOfOneOperationKeepsTheOther(): void
    {
        $services = [
            new TemplateDiskService('a'),
            new PluginDiskService(),
            new TemplateDiskService('a'),
            new PluginDiskService(),
        ];
        try {
            foreach ($services as $service) {
                $item = $service->tmpDiskItem();
                $item->disk()->put($item->dirName() . '/work.txt', 'x');
                $this->assertTrue($item->disk()->exists($item->dirName() . '/work.txt'));
            }

            // the first two finish: the folders of the two others are left as they are
            $services[0]->deleteTmpDirectory();
            $services[1]->deleteTmpDirectory();

            foreach ([0, 1] as $i) {
                $item = $services[$i]->tmpDiskItem();
                $this->assertFalse($item->disk()->exists($item->dirName() . '/work.txt'), "the file of operation {$i}");
                $this->assertFalse(is_dir($item->dirFullPath()), "the folder of operation {$i}: " . $item->dirFullPath());
            }
            foreach ([2, 3] as $i) {
                $item = $services[$i]->tmpDiskItem();
                $this->assertTrue($item->disk()->exists($item->dirName() . '/work.txt'));
            }
        } finally {
            foreach ($services as $service) {
                $item = $service->tmpDiskItem();
                $item->disk()->deleteDirectory($item->dirName());
            }
        }
    }
}
