<?php

namespace Exceedone\Exment\Tests\Unit;

/**
 * The lines of the bundled packs (quote, order, delivery and invoice lines, the lines of the
 * invoice schedules, expense lines, stocktake lines, procedure tasks, customer contacts, the
 * revisions of a contract) are shown as a table in their form, one line a row ("フォームをテーブル
 * 形式にする", options.hasmany_type), not one field a line; the sales lines keep the order of their
 * column sort_no. Every table of lines (a 1:n relation of the pack) has such a block in the form
 * of its parent: a table without a form of its own would get Exment's default form, one field a
 * line.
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
            'general' => ['general_pack'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('packs')]
    public function testEveryBlockOfLinesIsATable(string $pack): void
    {
        $config = json_decode((string) file_get_contents(exment_package_path("templates/$pack/config.json")), true);
        $this->assertIsArray($config);
        $columns = [];
        foreach ($config['custom_tables'] as $table) {
            $columns[$table['table_name']] = array_column($table['custom_columns'], 'column_type', 'column_name');
        }
        $blocks = [];
        foreach ($config['custom_forms'] ?? [] as $form) {
            foreach ($form['custom_form_blocks'] as $block) {
                if (strval($block['form_block_type']) !== '1') {
                    continue;
                }
                $name = $form['table_name'] . ' > ' . $block['form_block_target_table_name'];
                $blocks[] = $name;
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

        // every table of lines (1:n) is a block of the form of its parent
        $relations = [];
        foreach ($config['custom_relations'] ?? [] as $relation) {
            if (strval($relation['relation_type']) === '1') {
                $relations[] = $relation['parent_custom_table_name'] . ' > ' . $relation['child_custom_table_name'];
            }
        }
        $this->assertEqualsCanonicalizing($relations, $blocks, "$pack: the lines of every 1:n relation are a table in the form");
    }
}
