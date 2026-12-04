<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The categories of the features (ISS01828): the tabs of Feature management. Each feature has
 * one (core, integration, ai, plugin); a feature of a plugin is with its plugin; a feature of the
 * site itself (the SaaS) registered with 'plugin' => false goes to the tab of its category.
 */
class FeatureCategoriesTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Features::reset();
        config(['exment.features_locked' => '']);
    }

    protected function tearDown(): void
    {
        Features::reset();
        parent::tearDown();
    }

    public function testEveryFeatureHasACategory(): void
    {
        foreach (Features::definitions() as $key => $definition) {
            $this->assertContains($definition['category'], Features::CATEGORIES, $key);
        }
        $this->assertSame(Features::CATEGORY_CORE, Features::category('studio'));
        $this->assertSame(Features::CATEGORY_INTEGRATION, Features::category('webhook_notify'));
        $this->assertSame(Features::CATEGORY_INTEGRATION, Features::category('data_sync'));
        $this->assertSame(Features::CATEGORY_AI, Features::category('mcp'));
    }

    public function testTheRulesOfACategory(): void
    {
        $this->assertSame('core', Features::categoryOf(null));
        $this->assertSame('core', Features::categoryOf('something'));
        $this->assertSame('ai', Features::categoryOf('ai'));
        // a feature of a plugin is with its plugin, whatever it names
        $this->assertSame('plugin', Features::categoryOf('ai', 'ExmentPM'));
        // nobody else names "plugin"
        $this->assertSame('core', Features::categoryOf('plugin'));
    }

    public function testAFeatureOfTheSiteGoesToItsTab(): void
    {
        // a site with the AI (the default)
        config(['exment.ai_enable' => true]);
        Features::register('chatbot', ['label' => 'Chatbot', 'plugin' => false, 'category' => Features::CATEGORY_AI]);
        Features::register('exment_test.desk', ['label' => 'Desk', 'category' => Features::CATEGORY_AI]);
        $definitions = Features::definitions();
        $this->assertNull($definitions['chatbot']['plugin']);
        $this->assertSame(Features::CATEGORY_AI, $definitions['chatbot']['category']);
        $this->assertSame('exment_test', $definitions['exment_test.desk']['plugin']);
        $this->assertSame(Features::CATEGORY_PLUGIN, $definitions['exment_test.desk']['category']);

        // the page: the tabs, the feature in the tab of AI
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent());
        foreach (['core', 'integration', 'ai', 'plugin'] as $category) {
            $this->assertStringContainsString('data-feature-tab="' . $category . '"', $html);
        }
        $start = strpos($html, 'data-feature-pane="ai"');
        $this->assertNotFalse($start);
        $pane = substr($html, intval($start));
        $end = strpos($pane, 'data-feature-pane="plugin"');
        $pane = $end === false ? $pane : substr($pane, 0, $end);
        $this->assertStringContainsString('name="features[chatbot]', $pane);
        $this->assertStringContainsString('name="features[mcp]', $pane);
        // one form: every tab is saved together
        $this->assertSame(1, substr_count($html, 'id="exm-feature-form"'));
    }

    /**
     * A site without the AI (EXMENT_AI_ENABLE=false): the features of the AI are kept off and are not
     * shown, nor is the tab of the AI; a save does not change what was set for them.
     */
    public function testWithoutTheAiTheFeaturesOfTheAiAreNotThere(): void
    {
        // on by default: an Exment site keeps MCP
        $this->assertTrue(Features::aiEnabled());
        config(['exment.ai_enable' => false]);
        $this->assertFalse(Features::aiEnabled());
        Features::save(['mcp' => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        \Exceedone\Exment\Model\System::clearCache();
        Features::reset();

        $this->assertTrue(Features::locked('mcp'));
        $this->assertTrue(Features::locked(\Exceedone\Exment\Services\LogManagement\McpLogs::FEATURE));
        $this->assertFalse(Features::enabled('mcp'));
        $this->assertFalse(Features::locked('studio'));
        $this->assertFalse(Features::locked('webhook_notify'));

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent());
        $this->assertStringNotContainsString('data-feature-tab="ai"', $html);
        $this->assertStringNotContainsString('data-feature-pane="ai"', $html);
        $this->assertStringNotContainsString('name="features[mcp]', $html);
        $this->assertStringContainsString('data-feature-tab="core"', $html);
        $this->assertStringContainsString('data-feature-tab="integration"', $html);

        // the card of the features of Insights: not there either
        $report = new \Exceedone\Exment\Services\Insights\InsightReport(\Carbon\Carbon::now()->subDays(7), \Carbon\Carbon::now(), false);
        $keys = array_column($report->features()['features'], 'key');
        $this->assertNotContains('mcp', $keys);
        $this->assertContains('studio', $keys);

        // the AI turned on again: what was set is there again
        config(['exment.ai_enable' => true]);
        $this->assertFalse(Features::locked('mcp'));
        $this->assertTrue(Features::enabled('mcp'));
        $this->assertContains('mcp', array_column($report->features()['features'], 'key'));
    }
}
