<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Feature management: the rows of a tab under the headings of their groups (Features::GROUPS),
 * a link to the manual on every row of Exment's own features, and the features not used dimmed.
 * The hidden features stay out; every feature is drawn once (the counts of the tabs and of the
 * search count the rows data-feature-row).
 */
class FeatureGroupsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        Features::reset();
        config(['exment.features_locked' => '', 'exment.ai_enable' => true]);
    }

    protected function tearDown(): void
    {
        Features::reset();
        parent::tearDown();
    }

    public function testEveryFeatureOfExmentHasAGroup(): void
    {
        foreach (Features::definitions() as $key => $definition) {
            $key = strval($key);
            $group = Features::group($key);
            if (Features::category($key) === Features::CATEGORY_PLUGIN) {
                $this->assertNull($group, $key);
                continue;
            }
            $this->assertContains($group, Features::GROUPS, $key);
            // a feature of Exment is not left in "other" (give it a group in Features::GROUP_OF)
            if (empty($definition['hidden'])) {
                $this->assertNotSame(Features::GROUP_OTHER, $group, $key . ': give it a group in Features::GROUP_OF');
            }
        }
        $this->assertSame(Features::GROUP_SCREENS, Features::group(Features::STUDIO));
        $this->assertSame(Features::GROUP_NOTIFY, Features::group(Features::TEAMS_NOTIFY));
    }

    public function testAFeatureOfTheSiteMayNameItsGroup(): void
    {
        Features::register('exment_test_site.board', ['label' => 'Board', 'plugin' => false, 'group' => Features::GROUP_APPS]);
        Features::register('exment_test_site.other', ['label' => 'Other', 'plugin' => false, 'group' => 'nothing']);
        Features::register('exment_test.desk', ['label' => 'Desk', 'group' => Features::GROUP_APPS]);
        $this->assertSame(Features::GROUP_APPS, Features::group('exment_test_site.board'));
        $this->assertSame(Features::GROUP_OTHER, Features::group('exment_test_site.other'));
        // a feature of a plugin is under its plugin
        $this->assertNull(Features::group('exment_test.desk'));
    }

    public function testThePageHasTheGroupsTheManualsAndTheFeaturesNotUsed(): void
    {
        Features::save([
            Features::STUDIO => ['enabled' => true, 'role_groups' => null, 'menu' => true],
            Features::TEAMS_NOTIFY => ['enabled' => false, 'role_groups' => null, 'menu' => true],
        ]);
        System::clearCache();
        Features::reset();

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $html = strval($this->get(admin_url('feature'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent());
        $xpath = $this->xpath($html);

        // the headings of the groups of the tab of Exment's own features, in the order of GROUPS
        $heads = [];
        foreach ($this->elements($xpath, '//*[@data-feature-pane="core"]//tbody[@data-feature-group]') as $body) {
            $heads[] = $body->getAttribute('data-feature-group');
            $this->assertCount(1, $this->elements($xpath, './tr[@data-feature-group-head]', $body));
            // the count of the heading is the count of its rows
            $badge = $this->elements($xpath, './/*[@data-feature-group-count]', $body);
            $this->assertCount(1, $badge);
            $this->assertSame(count($this->elements($xpath, './tr[@data-feature-row]', $body)), intval($badge[0]->getAttribute('data-feature-group-count')));
        }
        $this->assertContains('core.apps', $heads);
        $this->assertContains('core.screens', $heads);
        $this->assertNotContains('core.other', $heads);
        $order = array_values(array_intersect(array_map(fn ($group) => 'core.' . $group, Features::GROUPS), $heads));
        $this->assertSame($order, $heads, 'the groups in the order of Features::GROUPS');
        $this->assertStringContainsString(e(exmtrans('feature.groups.apps')), $html);
        $this->assertStringContainsString('data-feature-group="integration.notify"', $html);
        // the tab of the AI: whose AI it is
        $groups = fn (\DOMXPath $page) => array_map(fn (\DOMElement $body) => $body->getAttribute('data-feature-group'), $this->elements($page, '//*[@data-feature-pane="ai"]//tbody[@data-feature-group]'));
        $this->assertSame(['ai.mcp', 'ai.byo_ai'], $groups($xpath));
        foreach (['mcp' => 4, 'byo_ai' => 3] as $group => $count) {
            $body = $this->elements($xpath, '//tbody[@data-feature-group="ai.' . $group . '"]')[0];
            $this->assertCount($count, $this->elements($xpath, './tr[@data-feature-row]', $body), $group);
            $this->assertSame(strval($count), $this->elements($xpath, './/*[@data-feature-group-count]', $body)[0]->getAttribute('data-feature-group-count'), $group);
        }

        // Studio under its heading, on and not dimmed; a feature not used is dimmed
        $studio = $this->row($xpath, Features::STUDIO);
        $this->assertSame('core.screens', $this->elements($xpath, 'ancestor::tbody[1]', $studio)[0]->getAttribute('data-feature-group'));
        $this->assertStringNotContainsString('exm-feature-off', $studio->getAttribute('class'));
        $this->assertStringContainsString('exm-feature-off', $this->row($xpath, Features::TEAMS_NOTIFY)->getAttribute('class'));

        // every row of Exment's own features has its manual (the page of Feature management when it has none of its own)
        foreach (Features::definitions() as $key => $definition) {
            if (!empty($definition['hidden']) || isset($definition['plugin'])) {
                continue;
            }
            $row = $this->row($xpath, strval($key));
            $this->assertCount(1, $this->elements($xpath, './/a[@data-feature-manual]', $row), strval($key));
        }
        $this->assertCount(1, $this->elements($xpath, '//tr[@data-feature-row][.//input[@name="features[automations][present]"]]//a[@data-feature-manual][@href="' . getManualUrl('feature') . '"]'));

        // the hidden features stay out, every other feature is drawn once
        foreach (Features::definitions() as $key => $definition) {
            $this->assertSame(empty($definition['hidden']) ? 1 : 0, substr_count($html, 'name="features[' . $key . '][present]"'), strval($key));
        }
        // the heading rows are not counted as features
        $this->assertCount(0, $this->elements($xpath, '//tr[@data-feature-group-head][@data-feature-row]'));
    }

    protected function row(\DOMXPath $xpath, string $key): \DOMElement
    {
        $rows = $this->elements($xpath, '//tr[@data-feature-row][.//input[@name="features[' . $key . '][present]"]]');
        $this->assertCount(1, $rows, $key);
        return $rows[0];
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
