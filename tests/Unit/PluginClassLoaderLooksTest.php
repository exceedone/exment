<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\ClassLoader;

/**
 * The class loader of the plugins looks in the folder of the plugin of a class first, and in no
 * other folder once the class is there: each look at a file costs, more on a server with
 * open_basedir (no realpath cache). A class of another namespace in a folder of a plugin (a
 * library the plugin brings) is still found.
 */
class PluginClassLoaderLooksTest extends UnitTestBase
{
    /** @var string */
    protected $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/exment_class_loader_' . getmypid() . '_' . uniqid();
        @mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        \File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function testTheFolderOfTheClassFirstAndNoOtherOnceFound(): void
    {
        $suffix = 'L' . uniqid();
        $loader = new class () extends ClassLoader {
            /** @var array<string> */
            public $looked = [];

            protected function getFilePath($dir, $baseNamespace, $class): ?string
            {
                $this->looked[] = $dir;
                return parent::getFilePath($dir, $baseNamespace, $class);
            }
        };
        foreach (['A', 'B', 'C'] as $name) {
            @mkdir($this->root . '/' . $name, 0777, true);
            $loader->registerDir($this->root . '/' . $name, "App\\Plugins\\{$name}{$suffix}");
        }
        // a class of plugin C, in its folder
        file_put_contents($this->root . "/C/Thing.php", "<?php\nnamespace App\\Plugins\\C{$suffix};\n\nclass Thing\n{\n}\n");
        // a library that plugin A brings, of its own namespace
        @mkdir($this->root . "/A/Lib{$suffix}", 0777, true);
        file_put_contents($this->root . "/A/Lib{$suffix}/Tool.php", "<?php\nnamespace Lib{$suffix};\n\nclass Tool\n{\n}\n");

        $loader->loadClass("App\\Plugins\\C{$suffix}\\Thing");
        $this->assertTrue(class_exists("App\\Plugins\\C{$suffix}\\Thing", false));
        $this->assertSame([$this->root . '/C'], $loader->looked, 'only the folder of the plugin of the class');

        $loader->looked = [];
        $loader->loadClass("Lib{$suffix}\\Tool");
        $this->assertTrue(class_exists("Lib{$suffix}\\Tool", false), 'a library in the folder of a plugin');
        $this->assertSame([$this->root . '/A'], $loader->looked, 'no other folder once found');

        // a class that is nowhere: every folder, once each
        $loader->looked = [];
        $loader->loadClass("App\\Plugins\\B{$suffix}\\Missing");
        $this->assertSame([$this->root . '/B', $this->root . '/A', $this->root . '/C'], $loader->looked);
    }
}
