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
        $url = preg_quote(admin_url("data/$table/create"), '/');
        $this->assertMatchesRegularExpression(
            '/<a href="' . $url . '"[^>]*>\s*<i class="fa fa-plus p-1" aria-hidden="true"><\/i><span class="text-nowrap">(&nbsp;)*' . preg_quote(e(trans('admin.new')), '/') . '<\/span>/u',
            $content
        );
    }
}
