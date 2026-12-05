<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Services\Site\Theme;
use Exceedone\Exment\Tests\TestDefine;

/**
 * ISS03011 stage 1 (7): a child theme is made on Appearance (a zip of a plugin of the type theme),
 * and a theme plugin is checked before it is installed.
 */
class SiteThemePluginTest extends FeatureTestBase
{
    /** @var array<string, mixed> */
    protected $featuresBefore = [];

    /** @var string|null */
    protected $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        $this->featuresBefore = Features::settings();
        unset($this->featuresBefore[Features::SITE_THEME]);
    }

    protected function tearDown(): void
    {
        System::features($this->featuresBefore);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
        if (!is_null($this->dir)) {
            \File::deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    public function testAChildThemeIsDownloadedAsAThemePlugin(): void
    {
        $this->useFeature(true);
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        $response = $this->get(admin_urls('appearance', 'child', Theme::STANDARD));
        $response->assertOk();
        $this->assertStringContainsString('standard_child.zip', strval($response->headers->get('Content-Disposition')));
        /** @var \Symfony\Component\HttpFoundation\BinaryFileResponse $file */
        $file = $response->baseResponse;
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file->getFile()->getPathname()) === true);
        $config = json_decode(strval($zip->getFromName('standard_child/config.json')), true);
        $theme = json_decode(strval($zip->getFromName('standard_child/theme.json')), true);
        $zip->close();
        $this->assertSame('theme', $config['plugin_type']);
        $this->assertSame('standard_child', $config['plugin_name']);
        $this->assertSame(Theme::STANDARD, $theme['parent']);
        $this->assertTrue(PluginInstaller::isTheme($config));

        // a theme that is not there
        $this->get(admin_urls('appearance', 'child', 'not-a-theme'))->assertNotFound();
    }

    public function testTheChildThemeAsMadePassesTheCheck(): void
    {
        $folder = $this->writeFolder('good', Theme::childFiles(Theme::STANDARD));
        $this->assertSame([], Theme::checkFolder($folder));
    }

    public function testAThemePluginWithProblemsIsRefused(): void
    {
        // no theme.json
        $this->assertCount(1, Theme::checkFolder($this->writeFolder('none', ['config.json' => '{}'])));
        // not JSON
        $this->assertCount(1, Theme::checkFolder($this->writeFolder('notjson', ['theme.json' => '{not json'])));

        $problems = Theme::checkFolder($this->writeFolder('bad', [
            'theme.json' => strval(json_encode([
                'name' => '../bad name',
                'parent' => ['not', 'a', 'name'],
                'variables' => ['--exm-ui-accent' => '#123456', '--other' => 'red', '--exm-ui-bg' => 'red; } body { display: none'],
            ])),
            'views/admin/partials/footer.blade.php' => '<footer>ok</footer>',
            'views/admin/form/text.blade.php' => 'a field of a form',
        ]));
        $text = implode("\n", $problems);
        $this->assertCount(4, $problems, $text);
        $this->assertStringContainsString('admin/form/text.blade.php', $text);
        $this->assertStringContainsString('--other', $text);
        $this->assertStringContainsString('--exm-ui-bg', $text);
        $this->assertStringNotContainsString('--exm-ui-accent', $text);
    }

    public function testThePluginTypes(): void
    {
        $this->assertTrue(PluginInstaller::isTheme(['plugin_type' => 'theme']));
        $this->assertTrue(PluginInstaller::isTheme(['plugin_type' => 'page, Theme']));
        $this->assertTrue(PluginInstaller::isTheme(['plugin_type' => ['style', 'theme']]));
        $this->assertFalse(PluginInstaller::isTheme(['plugin_type' => 'page']));
        $this->assertFalse(PluginInstaller::isTheme(null));
    }

    /**
     * @param array<string, string> $files
     */
    protected function writeFolder(string $name, array $files): string
    {
        if (is_null($this->dir)) {
            $this->dir = sys_get_temp_dir() . '/exment-theme-check-' . bin2hex(random_bytes(4));
            mkdir($this->dir, 0700);
        }
        $folder = $this->dir . '/' . $name;
        foreach ($files as $path => $content) {
            @mkdir(dirname($folder . '/' . $path), 0700, true);
            file_put_contents($folder . '/' . $path, $content);
        }
        @mkdir($folder, 0700, true);
        return $folder;
    }

    protected function useFeature(bool $enabled): void
    {
        $settings = Features::settings();
        $settings[Features::SITE_THEME] = ['enabled' => $enabled, 'role_groups' => null, 'menu' => true];
        System::features($settings);
        System::clearRequestSession();
        System::clearCache();
        Features::reset();
    }
}
