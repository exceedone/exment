<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\ScreenExtensions;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The hook data_show.tools: a package or a plugin adds a button to the page of a row (as
 * data_form.tools does to its form), with the table and the row.
 */
class DataShowToolsHookTest extends FeatureTestBase
{
    use DatabaseTransactions;

    /** @var array<int, array{0: string, 1: int}> the tables and rows the hook was called with */
    protected static $calls = [];

    protected static bool $added = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        static::$calls = [];
        // the callbacks stay for the process: added once, a button only on the table of the test
        if (!static::$added) {
            static::$added = true;
            ScreenExtensions::add('data_show.tools', function ($tools, $table, $row) {
                static::$calls[] = [strval($table->table_name), intval($row->id)];
                if ($table->table_name === TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL) {
                    $tools->append('<a class="btn btn-sm btn-default" id="data-show-tools-test">hook</a>');
                }
            });
        }
    }

    public function testAButtonOnThePageOfARow(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $row = $table->getValueModel();
        $row->setValue(['text' => 'show tools']);
        $row->save();

        $this->get(admin_urls('data', $table->table_name, $row->id))->assertOk()->assertSee('id="data-show-tools-test"', false);
        $this->assertContains([$table->table_name, intval($row->id)], static::$calls, 'called with the table and the row');
    }
}
