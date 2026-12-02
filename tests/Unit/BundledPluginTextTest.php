<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\PluginDistribution\BundledPlugins;

/**
 * The description and the name of a bundled plugin in the language of the user, from its
 * config.json ("description_<locale>", "plugin_view_name_<locale>"), else as it is.
 */
class BundledPluginTextTest extends UnitTestBase
{
    public function testTheTextOfTheLanguageFirst(): void
    {
        $config = [
            'description' => 'プロジェクト管理',
            'description_en' => 'Project management',
            'description_vi' => 'Quản lý dự án',
            'description_zh' => '项目管理',
            'plugin_view_name' => 'Exment Plugin PM（プロジェクト管理）',
            'plugin_view_name_en' => 'Exment Plugin PM (Project management)',
        ];
        $this->assertSame('Quản lý dự án', BundledPlugins::localized($config, 'description', 'vi'));
        $this->assertSame('Project management', BundledPlugins::localized($config, 'description', 'en'));
        // zh_CN falls back to zh
        $this->assertSame('项目管理', BundledPlugins::localized($config, 'description', 'zh_CN'));
        // no text of the language: as it is
        $this->assertSame('プロジェクト管理', BundledPlugins::localized($config, 'description', 'de'));
        $this->assertSame('プロジェクト管理', BundledPlugins::localized($config, 'description', 'ja'));
        $this->assertSame('Exment Plugin PM (Project management)', BundledPlugins::localized($config, 'plugin_view_name', 'en'));
        $this->assertSame('Exment Plugin PM（プロジェクト管理）', BundledPlugins::localized($config, 'plugin_view_name', 'ko'));
        // an empty text of the language does not hide the one there is
        $this->assertSame('プロジェクト管理', BundledPlugins::localized(['description' => 'プロジェクト管理', 'description_es' => ' '], 'description', 'es'));
        $this->assertNull(BundledPlugins::localized([], 'description', 'en'));
    }
}
