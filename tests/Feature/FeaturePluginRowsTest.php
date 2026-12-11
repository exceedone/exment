<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Feature management: every feature a plugin registers is on the page under its plugin (with a
 * plugin + requires, as ExmentLine), also when its plugin is not found by the name it gives; what
 * the search counts (the rows data-feature-row) is what the page draws in its tabs, and the hidden
 * features are neither drawn nor counted.
 */
class FeaturePluginRowsTest extends FeatureTestBase
{
    use DatabaseTransactions;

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

    public function testTheFeaturesOfAPluginAreDrawnAndCounted(): void
    {
        $plugin = Plugin::query()->orderBy('id')->first();
        $this->assertNotNull($plugin, 'the test data has a plugin');
        $name = strval($plugin->plugin_name);

        // as ExmentLine registers its features: the plugin by its name, one needs the other
        Features::register('exment_test_line.app', ['label' => 'Test LINE app', 'description' => 'Messages to LINE friends', 'plugin' => $name, 'existing' => false]);
        Features::register('exment_test_line.send', ['label' => 'Test LINE send', 'description' => 'Sends to LINE', 'plugin' => $name, 'requires' => 'exment_test_line.app', 'who' => false, 'existing' => false]);
        Features::register('exment_test_line.webhook', ['label' => 'Test LINE webhook', 'description' => 'Events from LINE', 'plugin' => $name, 'requires' => 'exment_test_line.app', 'who' => false, 'existing' => false]);
        // a plugin that is not there: its feature is drawn too, under the name it gives
        Features::register('exment_test_absent.desk', ['label' => 'Test LINE desk of an absent plugin']);
        $this->assertSame(Features::CATEGORY_PLUGIN, Features::category('exment_test_line.send'));
        $this->assertSame('exment_test_line.app', Features::definitions()['exment_test_line.send']['requires']);

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent());

        // every feature once, the hidden ones (no screen uses them yet) and the AI ones of a site
        // without the AI not at all
        $expected = [];
        foreach (Features::definitions() as $key => $definition) {
            $drawn = empty($definition['hidden'])
                && !(Features::category(strval($key)) === Features::CATEGORY_AI && !Features::aiEnabled());
            $this->assertSame($drawn ? 1 : 0, substr_count($html, 'name="features[' . $key . '][present]"'), strval($key));
            if ($drawn) {
                $expected[] = strval($key);
            }
        }
        foreach (['exment_test_line.app', 'exment_test_line.send', 'exment_test_line.webhook', 'exment_test_absent.desk'] as $key) {
            $this->assertContains($key, $expected);
        }

        // what the search counts is the rows of the features: one for each feature drawn
        $xpath = $this->xpath($html);
        $rows = $this->elements($xpath, '//tr[@data-feature-row]');
        $this->assertCount(count($expected), $rows);

        // each row counted is in a tab (the script shows the tabs where something is found)
        foreach ($rows as $row) {
            $this->assertCount(1, $this->elements($xpath, 'ancestor::*[@data-feature-pane]', $row), $row->getAttribute('data-feature-text'));
        }

        // a search for "line": the rows it counts are the rows of the plugin, under the row of the plugin
        $found = 0;
        foreach ($rows as $row) {
            $text = $row->getAttribute('data-feature-text');
            if (strpos($text, 'test line') === false) {
                continue;
            }
            $found++;
            $this->assertStringContainsString('exm-feature-child', $row->getAttribute('class'));
            $pane = $this->elements($xpath, 'ancestor::*[@data-feature-pane][1]', $row);
            $this->assertCount(1, $pane);
            $this->assertSame(Features::CATEGORY_PLUGIN, $pane[0]->getAttribute('data-feature-pane'));
            $parent = $this->elements($xpath, 'preceding-sibling::tr[@data-feature-plugin][1]', $row);
            $this->assertCount(1, $parent, $text);
            $this->assertStringContainsString(strpos($text, 'absent') !== false ? 'exment_test_absent' : mb_strtolower($name), $parent[0]->getAttribute('data-feature-text'));
        }
        $this->assertSame(4, $found);
        // the plugin not found is said so
        $this->assertStringContainsString('data-feature-plugin-not-found', $html);
        $this->assertStringContainsString(e(exmtrans('feature.plugin_not_found')), $html);
        // what a feature needs is said by its name
        $this->assertStringContainsString(e(exmtrans('feature.requires', ['name' => 'Test LINE app'])), $html);

        // the official plugins to install are not counted as features, and a search hides those that
        // do not match (they pushed the rows found far down the page)
        $this->assertCount(0, $this->elements($xpath, '//tr[@data-feature-bundled and @data-feature-row]'));
        $this->assertStringContainsString("form.querySelectorAll('tr[data-feature-bundled]')", $html);
        $this->assertStringContainsString('[data-feature-plugins-box]', $html);
    }

    /**
     * The count of each tab is kept on its badge (data-feature-count): the script shows the rows found
     * while searching, and this count again when the search is cleared. It is the rows the script
     * counts in the pane of the tab: the features (not the hidden ones), and for the plugins the plugins.
     */
    public function testTheTabCountsAreTheRowsTheScriptCounts(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent());
        $xpath = $this->xpath($html);

        $tabs = $this->elements($xpath, '//*[@data-feature-tab]');
        $this->assertNotEmpty($tabs);
        foreach ($tabs as $tab) {
            $name = $tab->getAttribute('data-feature-tab');
            $badges = $this->elements($xpath, './/*[@data-feature-count]', $tab);
            $this->assertCount(1, $badges, $name);
            $count = $badges[0]->getAttribute('data-feature-count');
            $this->assertSame($count, trim($badges[0]->textContent), $name);

            $panes = $this->elements($xpath, '//*[@data-feature-pane="' . $name . '"]');
            $this->assertCount(1, $panes, $name);
            $rows = $this->elements($xpath, $name === Features::CATEGORY_PLUGIN ? './/tr[@data-feature-plugin]' : './/tr[@data-feature-row]', $panes[0]);
            $this->assertSame(strval(count($rows)), $count, $name);
        }
        // the hidden features (where the version has them) are in no tab, so in no count
        foreach (Features::definitions() as $key => $definition) {
            if (!empty($definition['hidden'])) {
                $this->assertStringNotContainsString('name="features[' . $key . '][present]"', $html, strval($key));
            }
        }
        // the script that counts them while searching
        $this->assertStringContainsString('countTabs(searching);', $html);
        $this->assertStringContainsString('exm-feature-tab-none', $html);
    }

    /**
     * @return \DOMElement[]
     */
    protected function elements(\DOMXPath $xpath, string $query, ?\DOMNode $context = null): array
    {
        $list = $xpath->query($query, $context);
        $this->assertNotFalse($list, $query);
        $elements = [];
        foreach ($list as $node) {
            if ($node instanceof \DOMElement) {
                $elements[] = $node;
            }
        }
        return $elements;
    }

    protected function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new \DOMXPath($document);
    }
}
