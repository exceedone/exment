<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The "New" button of a data list says its word at every width: the word is not inside an element
 * that a narrow screen hides (it was a "+" alone on a phone and a tablet).
 */
class NewButtonWordTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    public function testTheWordIsNotHiddenOnANarrowScreen(): void
    {
        foreach ([true, false] as $gridTool) {
            $html = view('exment::custom-value.new-button', ['table_name' => TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL, 'grid_tool' => $gridTool])->render();
            $this->assertStringContainsString(trans('admin.new') . '</span>', $html);
            // no class that hides by the width (d-none d-lg-block and the like)
            $this->assertDoesNotMatchRegularExpression('/\bd-none\b|\bhidden-xs\b|\bd-(sm|md|lg|xl)-/', $html);
            $this->assertStringContainsString('title="' . e(trans('admin.new')) . '"', $html);
            $this->assertStringContainsString($gridTool ? 'exm-grid-tool' : 'float-end', $html);
        }
    }

    public function testTheListHasTheButtonWithItsWord(): void
    {
        $table = TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL;
        $content = strval($this->get(admin_url("data/$table"))->assertOk()->getContent());
        // the link to the create page in the toolbar: found by its address, not by its whole markup
        // (the page gives the spaces before the word as characters, not as &nbsp;)
        $url = preg_quote(admin_url("data/$table/create"), '/');
        $this->assertSame(1, preg_match('/<a href="' . $url . '"[^>]*>(.*?)<\/a>/su', $content, $match), 'The list has a link to the create page.');
        $this->assertStringContainsString(trans('admin.new'), strip_tags($match[1]), 'The link says its word.');
        $this->assertDoesNotMatchRegularExpression('/\bd-none\b|\bhidden-xs\b|\bd-(sm|md|lg|xl)-/', $match[0], 'Nothing in it is hidden by the width.');
    }
}
