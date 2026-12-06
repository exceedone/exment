<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\TableEmoji;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The emoji of a table (ISS00357): only a short picture is kept; the left menu shows it in place
 * of the icon of the menu of its table, escaped; the icon when there is none.
 */
class TableEmojiTest extends FeatureTestBase
{
    use DatabaseTransactions;

    public function testWhatMayBeKept(): void
    {
        foreach (['', '📁', '👨‍👩‍👧', '🇯🇵', '✅'] as $value) {
            $this->assertTrue(TableEmoji::valid($value), $value);
        }
        foreach (['abc', '1', '<b>', '📁 x', '"', "📁'", str_repeat('📁', TableEmoji::MAX_LENGTH + 1), '日本'] as $value) {
            $this->assertFalse(TableEmoji::valid($value), $value);
        }
    }

    public function testTheLeftMenu(): void
    {
        $this->initAllTest();
        $menu = \DB::table(config('admin.database.menu_table'))->where('menu_type', MenuType::TABLE)->first();
        $this->assertNotNull($menu, 'a menu of a table in the test data');
        /** @var CustomTable $table */
        $table = CustomTable::query()->findOrFail($menu->menu_target);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));

        System::clearCache();
        $html = \Exment::sidebarMenuHtml();
        $this->assertStringNotContainsString('exm-menu-emoji', $html, 'no emoji: the icons');

        $table->setOption('emoji', '📦');
        $table->save();
        System::clearCache();
        $html = \Exment::sidebarMenuHtml();
        $this->assertStringContainsString('<span class="exm-menu-emoji" aria-hidden="true">📦</span>', $html);
        $this->assertSame('📦', TableEmoji::ofTable(CustomTable::getEloquent($table->id)));

        // a value that is not kept (written by hand into the options): the icon
        $table->setOption('emoji', '<script>');
        $table->save();
        System::clearCache();
        $this->assertNull(TableEmoji::ofTable(CustomTable::getEloquent(intval($table->id))));
        $this->assertStringNotContainsString('<script>', \Exment::sidebarMenuHtml());
    }
}
