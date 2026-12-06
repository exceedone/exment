<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Middleware\Initialize;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Admin;
use Illuminate\Support\ViewErrorBag;

/**
 * The lines of a child table typed like a spreadsheet (the option "grid_input" of the child
 * table, grid-input.js): off at first; on, the table of the lines in the form carries
 * data-grid-input and the hint of the keys; only the table style of the 1:n block; the script is
 * loaded, the option is on the settings of a table, and every language has the words.
 */
class ChildGridInputTest extends UnitTestBase
{
    use DatabaseTransactions;

    private const PARENT_TABLE = TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE;
    private const CHILD_TABLE = TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE;
    private const JS_PATH = 'vendor/exment/js/grid-input.js';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
        System::clearCache();
        Admin::$script = [];
        Admin::$deferredScript = [];
        \Admin::bootstrap();
        Initialize::registeredLaravelAdmin();
        view()->share('errors', new ViewErrorBag());
    }

    protected function tearDown(): void
    {
        System::clearRequestSession();
        System::clearCache();
        Admin::$script = [];
        Admin::$deferredScript = [];
        parent::tearDown();
    }

    public function testOffAtFirst(): void
    {
        $this->prepare(1, null);
        $content = $this->createPage();
        $this->assertStringContainsString('has-many-table-', $content, 'precondition: the table style is drawn');
        $this->assertStringNotContainsString('data-grid-input', $content);
        $this->assertStringNotContainsString(exmtrans('custom_table.grid_input_hint'), $content);
    }

    public function testOnTheTableOfTheLinesHasTheAttributeAndTheHint(): void
    {
        $this->prepare(1, '1');
        $content = $this->createPage();
        $this->assertSame(1, preg_match('#<table[^>]*has-many-table[^>]*>#', $content, $m));
        $this->assertStringContainsString('data-grid-input="1"', $m[0] ?? '');
        $this->assertStringContainsString(e(exmtrans('custom_table.grid_input_hint')), $content);
    }

    public function testOnlyTheTableStyle(): void
    {
        $this->prepare(0, '1');
        $content = $this->createPage();
        $this->assertStringNotContainsString('data-grid-input', $content, 'the block style is not a grid');
    }

    public function testTheScriptTheSettingAndTheWords(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString("'" . self::JS_PATH . "'", (string) file_get_contents($root . '/src/Middleware/Bootstrap.php'));
        $this->assertFileExists($root . '/public/' . self::JS_PATH);
        $this->assertStringContainsString("switchbool('grid_input'", (string) file_get_contents($root . '/src/Controllers/CustomTableController.php'));
        $js = (string) file_get_contents($root . '/public/' . self::JS_PATH);
        // nothing here saves or sends: the form is checked by Exment when it is saved
        $this->assertStringNotContainsString('$.ajax', $js);
        $this->assertStringNotContainsString('fetch(', $js);
        foreach (glob($root . '/resources/lang/*/exment.php') ?: [] as $file) {
            $words = require $file;
            foreach (['custom_table.grid_input', 'custom_table.grid_input_hint', 'custom_table.help.grid_input'] as $key) {
                $this->assertNotEmpty(array_get($words, $key), basename(dirname($file)) . ": $key");
            }
        }
    }

    /**
     * The form of the parent table with a 1:n block of the child table in the given style
     * (1: table, 0: block), and the option of the child table.
     */
    private function prepare(int $hasmanyType, ?string $gridInput): void
    {
        $parent = CustomTable::getEloquent(self::PARENT_TABLE);
        $child = CustomTable::getEloquent(self::CHILD_TABLE);
        $form = $parent->getPriorityForm();
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', FormBlockType::ONE_TO_MANY)
            ->where('form_block_target_table_id', $child->id)->first();
        if (!isset($block)) {
            $block = CustomFormBlock::create([
                'custom_form_id' => $form->id, 'form_block_view_name' => 'grid-test-child-block',
                'form_block_type' => FormBlockType::ONE_TO_MANY, 'form_block_target_table_id' => $child->id, 'available' => 1,
            ]);
            CustomFormColumn::create([
                'custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN,
                'form_column_target_id' => CustomColumn::getEloquent('index_text', $child)->id, 'row_no' => 1, 'column_no' => 1, 'order' => 1,
            ]);
        }
        $options = is_array($block->options) ? $block->options : [];
        $options['hasmany_type'] = $hasmanyType;
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['options' => json_encode($options), 'available' => 1]);
        $child->setOption('grid_input', $gridInput);
        $child->save();
        System::clearRequestSession();
        System::clearCache();
    }

    private function createPage(): string
    {
        $login = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $response = $this->actingAs($login, 'admin')->get(admin_urls('data', self::PARENT_TABLE, 'create'));
        $response->assertOk();

        return (string) $response->getContent();
    }
}
