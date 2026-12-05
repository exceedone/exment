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
 * The width of a column in the table of the lines (the form setting "table_width" of a column of a
 * 1:n block shown as a table; grid-input.js gives the header cell the width): auto at first; a
 * width set, the field of the line carries data-table-width; the setting is kept on saving; the
 * words in every language.
 */
class ChildColumnWidthTest extends UnitTestBase
{
    use DatabaseTransactions;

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

    public function testAutoAtFirst(): void
    {
        $this->prepare(null);
        $this->assertStringNotContainsString('data-table-width', $this->createPage());
    }

    public function testAWidthSetGoesOnTheFieldOfTheLine(): void
    {
        $this->prepare('wide');
        $content = $this->createPage();
        $this->assertStringContainsString('data-table-width="wide"', $content);
    }

    public function testAValueNotKnownIsLeftOut(): void
    {
        $this->prepare('huge" onmouseover="x');
        $content = $this->createPage();
        $this->assertStringNotContainsString('data-table-width', $content);
        $this->assertStringNotContainsString('onmouseover', $content);
    }

    public function testTheSettingIsKeptAndNamed(): void
    {
        $method = new \ReflectionMethod(\Exceedone\Exment\Services\FormSetting\FormColumn\Column::class, 'prepareSavingOptionsKeys');
        $method->setAccessible(true);
        $column = (new \ReflectionClass(\Exceedone\Exment\Services\FormSetting\FormColumn\Column::class))->newInstanceWithoutConstructor();
        $this->assertContains('table_width', $method->invoke($column));
        $root = dirname(__DIR__, 2);
        foreach (glob($root . '/resources/lang/*/exment.php') ?: [] as $file) {
            $words = require $file;
            foreach (['custom_form.table_width', 'custom_form.help.table_width', 'custom_form.table_width_options.auto', 'custom_form.table_width_options.narrow', 'custom_form.table_width_options.normal', 'custom_form.table_width_options.wide'] as $key) {
                $this->assertNotEmpty(array_get($words, $key), basename(dirname($file)) . ": $key");
            }
        }
        $this->assertStringContainsString('data-table-width', (string) file_get_contents($root . '/public/vendor/exment/js/grid-input.js'));
    }

    /** The lines of the sales pack: the name wide, quantity, unit and tax rate narrow. */
    public function testTheLinesOfTheSalesPackHaveTheirWidths(): void
    {
        $config = json_decode((string) file_get_contents(exment_package_path('templates/sales_pack/config.json')), true);
        $found = 0;
        foreach ($config['custom_forms'] as $form) {
            foreach ($form['custom_form_blocks'] as $block) {
                if (strval($block['form_block_type']) !== '1' || !in_array($block['form_block_target_table_name'], ['sales_quote_detail', 'sales_order_detail', 'sales_delivery_detail', 'sales_invoice_detail'], true)) {
                    continue;
                }
                $widths = [];
                foreach ($block['custom_form_columns'] as $column) {
                    $widths[$column['form_column_target_name']] = array_get($column, 'options.table_width');
                }
                $this->assertSame(['wide', 'narrow', 'narrow', 'narrow'], [$widths['item_name'] ?? null, $widths['quantity'] ?? null, $widths['unit'] ?? null, $widths['tax_rate'] ?? null], $block['form_block_target_table_name']);
                $found++;
            }
        }
        $this->assertSame(4, $found);
    }

    private function prepare(?string $width): void
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $form = $parent->getPriorityForm();
        $block = CustomFormBlock::where('custom_form_id', $form->id)->where('form_block_type', FormBlockType::ONE_TO_MANY)
            ->where('form_block_target_table_id', $child->id)->first();
        $column = CustomColumn::getEloquent('index_text', $child);
        if (!isset($block)) {
            $block = CustomFormBlock::create([
                'custom_form_id' => $form->id, 'form_block_view_name' => 'width-test-child-block',
                'form_block_type' => FormBlockType::ONE_TO_MANY, 'form_block_target_table_id' => $child->id, 'available' => 1,
            ]);
        }
        $options = is_array($block->options) ? $block->options : [];
        $options['hasmany_type'] = 1;
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['options' => json_encode($options), 'available' => 1]);
        $formColumn = CustomFormColumn::where('custom_form_block_id', $block->id)->where('form_column_type', FormColumnType::COLUMN)
            ->where('form_column_target_id', $column->id)->first();
        if (!isset($formColumn)) {
            $formColumn = CustomFormColumn::create([
                'custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN,
                'form_column_target_id' => $column->id, 'row_no' => 1, 'column_no' => 1, 'order' => 1,
            ]);
        }
        $columnOptions = is_array($formColumn->options) ? $formColumn->options : [];
        $columnOptions['table_width'] = $width;
        \DB::table('custom_form_columns')->where('id', $formColumn->id)->update(['options' => json_encode($columnOptions)]);
        System::clearRequestSession();
        System::clearCache();
    }

    private function createPage(): string
    {
        $login = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $response = $this->actingAs($login, 'admin')->get(admin_urls('data', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, 'create'));
        $response->assertOk();

        return (string) $response->getContent();
    }
}
