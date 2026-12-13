<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\Plugin\PluginPublicBase;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;

/**
 * The URLs of the JS and CSS change with an update, so that the browser does not keep the
 * old ones (no Ctrl+F5 after an update).
 */
class AssetVersionTest extends FeatureTestBase
{
    use TestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    public function testExmentFilesCarryTheVersionAndTheTimeOfTheFile(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $content = (string) $this->get(admin_url(''))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#vendor/exment/js/common\.js\?ver=[^"&]+&(amp;)?v=\d+"#', $content);
        $this->assertMatchesRegularExpression('#vendor/exment/js/customscript\.js\?ver=[^"&]+(&(amp;)?v=\d+)?"#', $content);
    }

    public function testTheFilesOfAPluginCarryItsVersion(): void
    {
        $plugin = new Plugin();
        $plugin->plugin_name = 'TestAssetVersion';
        $plugin->version = '1.2.3';
        $plugin->options = ['uri' => 'test_asset_version'];
        $public = new class ($plugin) extends PluginPublicBase {
            public function __construct(Plugin $plugin)
            {
                $this->plugin = $plugin;
            }
        };
        $url = strval($public->getCssJsUrl('js/app.js'));
        // no file to read: the version of the plugin
        $this->assertStringEndsWith('public/js/app.js?ver=1.2.3', $url);
    }

    public function testTheFilesOfAPluginCarryAHashOfTheirContent(): void
    {
        $dir = sys_get_temp_dir() . '/exment-plugin-asset-' . getmypid() . '-' . mt_rand();
        mkdir($dir . '/js', 0777, true);
        mkdir($dir . '/css', 0777, true);
        file_put_contents($dir . '/js/app.js', "console.log('one');\n");
        file_put_contents($dir . '/css/app.css', "body{color:red}\n");
        file_put_contents($dir . '/js/same.js', "console.log('one');\n");
        touch($dir . '/js/same.js', time() - 3600);

        try {
            $plugin = new Plugin();
            $plugin->plugin_name = 'TestAssetHash';
            $plugin->version = '1.2.3';
            $plugin->options = ['uri' => 'test_asset_hash'];
            $public = new class ($plugin, $dir) extends PluginPublicBase {
                public function __construct(Plugin $plugin, string $dir)
                {
                    $this->plugin = $plugin;
                    $this->publicFullPath = $dir;
                }
            };

            $js = strval($public->getCssJsUrl('js/app.js'));
            $hash = substr(strval(md5_file($dir . '/js/app.js')), 0, 12);
            $this->assertStringEndsWith('public/js/app.js?ver=' . $hash, $js);
            $this->assertStringEndsWith('public/css/app.css?ver=' . substr(strval(md5_file($dir . '/css/app.css')), 0, 12), strval($public->getCssJsUrl('css/app.css')));
            // the content counts, not the time or the place of the file
            $this->assertSame($hash, $public->getAssetVersion('js/same.js'));
            $this->assertSame($hash, $public->getAssetVersion('js/app.js'), 'asked again: the same');

            // an update that keeps the version in config.json: a new URL all the same
            file_put_contents($dir . '/js/app.js', "console.log('one, changed');\n");
            clearstatcache(true, $dir . '/js/app.js');
            $changed = $public->getAssetVersion('js/app.js');
            $this->assertNotSame($hash, $changed);
            $this->assertSame(substr(strval(md5_file($dir . '/js/app.js')), 0, 12), $changed);

            // a file that cannot be read, or a path out of the public folder: the version
            $this->assertSame('1.2.3', $public->getAssetVersion('js/none.js'));
            $this->assertSame('1.2.3', $public->getAssetVersion('../js/app.js'));
            $this->assertSame('1.2.3', $public->getAssetVersion('js/../../app.js'));
        } finally {
            foreach (['js/app.js', 'js/same.js', 'css/app.css'] as $f) {
                @unlink($dir . '/' . $f);
            }
            @rmdir($dir . '/js');
            @rmdir($dir . '/css');
            @rmdir($dir);
        }
    }
}
