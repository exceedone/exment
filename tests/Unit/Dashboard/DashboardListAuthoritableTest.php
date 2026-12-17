<?php

namespace Exceedone\Exment\Tests\Unit\Dashboard;

use Exceedone\Exment\DashboardBoxItems\ListItem;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\Unit\Dashboard\Support\DashboardBoxFixtures;
use Exceedone\Exment\Tests\Unit\Security\SecurityRegressionTestCase;

/**
 * A list box draws an edit link for each row the user may edit (CustomView::convertDataTable()
 * asks enableEdit() per row). For a user who may not edit every row of the table, each row read
 * its shares (custom_value_authoritables) once or twice. The shares of the page are read in one
 * query, as the data list does; the box draws the same.
 *
 * The user is user2 of the test data on custom_value_view, whose rows are shared with users.
 */
class DashboardListAuthoritableTest extends SecurityRegressionTestCase
{
    use DashboardBoxFixtures;

    protected function asUser2(): void
    {
        $login = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->assertNotNull($login);
        app('auth')->forgetGuards();
        System::clearCache();
        System::clearRequestSession();
        \Exceedone\Exment\Middleware\Morph::defineMorphMap();
        $this->actingAs($login, 'admin');
    }

    /**
     * The shares of one row: the relation to the users / organizations through
     * custom_value_authoritables (CustomValue::getAuthoritable(), a pivot read).
     *
     * @param string[] $queries
     */
    protected function countRowShares(array $queries): int
    {
        return count((array) preg_grep('/join [`"\[]?\w*custom_value_authoritables.* as [`"\[]?pivot_|as [`"\[]?pivot_.*join [`"\[]?\w*custom_value_authoritables/i', $queries));
    }

    /**
     * The shares of the page (CustomTable::setGridAuthoritable()).
     *
     * @param string[] $queries
     */
    protected function countPageShares(array $queries): int
    {
        return count((array) preg_grep('/^select [^(]* from [`"\[]?\w*custom_value_authoritables[`"\]]? where /i', $queries));
    }

    public function test_a_list_box_reads_the_shares_of_its_page_together(): void
    {
        $this->asUser2();
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_VIEW);
        $this->assertNotNull($table);
        $this->assertTrue($table->hasPermission(Permission::AVAILABLE_ACCESS_CUSTOM_VALUE), 'user2 sees rows of the table');
        $this->assertFalse($table->hasPermission(Permission::AVAILABLE_ALL_EDIT_CUSTOM_VALUE), 'user2 may not edit every row: the shares decide');
        $view = CustomView::getAllData($table);
        $this->assertNotNull($view);

        $options = ['target_table_id' => $table->id, 'target_view_id' => $view->id, 'pager_count' => 20];
        [$html, $queries] = $this->render(new ListItem($this->box(DashboardBoxType::LIST, $options)));
        [$plain, $plainQueries] = $this->render(new class ($this->box(DashboardBoxType::LIST, $options)) extends ListItem {
            protected function prefetchAuthoritables($rows)
            {
            }
        });

        $this->assertSame($plain, $html, 'the box draws the same, with the same edit links');
        $this->assertGreaterThan(1, $this->countRowShares($plainQueries), 'without it: the shares read per row');
        $this->assertSame(0, $this->countRowShares($queries), 'no row reads its own shares');
        $this->assertSame(1, $this->countPageShares($queries), 'the shares of the page: one query');
        \Cache::flush();
    }
}
