<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Controllers\PluginController;
use Exceedone\Exment\Model\Define;
use Illuminate\Support\Facades\Storage;

class PluginDeleteFolderTest extends UnitTestBase
{
    public function testTheFolderIsDeletedOnEveryPluginDisk(): void
    {
        $disks = [Define::DISKNAME_PLUGIN_SYNC, Define::DISKNAME_PLUGIN_LOCAL, Define::DISKNAME_ADMIN];
        foreach ($disks as $name) {
            Storage::fake($name);
            Storage::disk($name)->put('SamplePlugin/Plugin.php', '<?php');
            Storage::disk($name)->put('OtherPlugin/Plugin.php', '<?php');
        }

        PluginController::deletePluginFolder('SamplePlugin');

        foreach ($disks as $name) {
            $this->assertFalse(Storage::disk($name)->exists('SamplePlugin'), $name);
            $this->assertTrue(Storage::disk($name)->exists('OtherPlugin/Plugin.php'), $name);
        }
    }

    public function testTheRootOfADiskIsNeverDeleted(): void
    {
        Storage::fake(Define::DISKNAME_PLUGIN_SYNC);
        Storage::disk(Define::DISKNAME_PLUGIN_SYNC)->put('OtherPlugin/Plugin.php', '<?php');

        foreach (['', '/', '.', '../OtherPlugin'] as $folder) {
            PluginController::deletePluginFolder($folder);
        }

        $this->assertTrue(Storage::disk(Define::DISKNAME_PLUGIN_SYNC)->exists('OtherPlugin/Plugin.php'));
    }

    public function testTheFolderIsReadBeforeTheRowIsDeleted(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/PluginController.php');
        $start = strpos($source, 'public function destroy(');
        $this->assertNotFalse($start);
        $body = substr($source, $start, (int) strpos($source, 'public function deleteFolder(') - $start);
        $this->assertLessThan(
            strpos($body, '->destroy($i)'),
            strpos($body, '$plugin->getPath()'),
            'the folder is read before the row is deleted'
        );
    }
}
