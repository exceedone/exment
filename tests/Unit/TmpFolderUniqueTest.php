<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Storage\Disk\PluginDiskService;
use Exceedone\Exment\Storage\Disk\TemplateDiskService;
use Illuminate\Support\Facades\Storage;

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
        // the disk itself: tmpDiskItem()->disk() makes the folder again when it is missing
        $disk = Storage::disk(Define::DISKNAME_ADMIN_TMP);
        try {
            foreach ($services as $service) {
                $item = $service->tmpDiskItem();
                $item->disk()->put($item->dirName() . '/work.txt', 'x');
                $this->assertTrue($disk->exists($item->dirName() . '/work.txt'));
            }

            // the first two finish: their files and their folders are deleted, the folders and
            // the files of the two others are left as they are
            $services[0]->deleteTmpDirectory();
            $services[1]->deleteTmpDirectory();

            foreach ([0, 1] as $i) {
                $dir = $services[$i]->tmpDiskItem()->dirName();
                $this->assertFalse($disk->exists($dir . '/work.txt'), "the file of operation {$i}");
                $this->assertFalse($disk->exists($dir), "the folder of operation {$i}");
            }
            foreach ([2, 3] as $i) {
                $dir = $services[$i]->tmpDiskItem()->dirName();
                $this->assertTrue($disk->exists($dir), "the folder of operation {$i}");
                $this->assertTrue($disk->exists($dir . '/work.txt'), "the file of operation {$i}");
            }

            // admin_tmp itself is kept
            $this->assertTrue(is_dir($disk->path('')));
        } finally {
            foreach ($services as $service) {
                $disk->deleteDirectory($service->tmpDiskItem()->dirName());
            }
        }
    }
}
