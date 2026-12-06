<?php

namespace Exceedone\Exment\Tests\Unit;

/**
 * The lines of the bundled packs (quote, order, delivery and invoice lines, expense lines,
 * stocktake lines, procedure tasks, customer contacts) are shown as a table in their form, one
 * line a row ("フォームをテーブル形式にする", options.hasmany_type), not one field a line; the
 * sales lines keep the order of their column sort_no.
 */
class PackDetailFormsTest extends UnitTestBase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function packs(): array
    {
        return [
            'sales' => ['sales_pack'],
            'request' => ['request_pack'],
            'asset' => ['asset_pack'],
            'hr' => ['hr_pack'],
            'contract' => ['contract_pack'],
        ];
    }

    /**
     * @dataProvider packs
     */
    public function testEveryBlockOfLinesIsATable(string $pack): void
    {
        $config = json_decode((string) file_get_contents(exment_package_path("templates/$pack/config.json")), true);
        $this->assertIsArray($config);
        $columns = [];
        foreach ($config['custom_tables'] as $table) {
            $columns[$table['table_name']] = array_column($table['custom_columns'], 'column_type', 'column_name');
        }
        $blocks = 0;
        foreach ($config['custom_forms'] as $form) {
            foreach ($form['custom_form_blocks'] as $block) {
                if (strval($block['form_block_type']) !== '1') {
                    continue;
                }
                $blocks++;
                $name = $form['table_name'] . ' > ' . $block['form_block_target_table_name'];
                $this->assertSame('1', strval(array_get($block, 'options.hasmany_type')), $name);
                $sort = array_get($block, 'options.sort_column');
                if (isset($sort)) {
                    $this->assertContains($columns[$block['form_block_target_table_name']][$sort] ?? null, \Exceedone\Exment\Model\CustomFormBlock::sortColumnTypes(), "$name: $sort");
                }
                if (array_key_exists('sort_no', $columns[$block['form_block_target_table_name']] ?? [])) {
                    $this->assertSame('sort_no', $sort, "$name: the lines keep their order");
                }
            }
        }
        $this->assertGreaterThan(0, $blocks, "$pack has lines");
    }
}
