<?php

namespace Exceedone\Exment\Tests\Unit;

/**
 * The screens of the bundled packs read as business screens: each main table opens on a list
 * of its key columns ("一覧", newest or alphabetical first), the totals of a quote, an order, a
 * delivery and an invoice come last in the order subtotal, tax, total (the number first), a line
 * that chooses an item gets the item's code, name, unit, price and tax rate, and quantities have
 * the thousands separator.
 */
class PackScreensTest extends UnitTestBase
{
    /**
     * @return array<string, mixed>
     */
    protected function config(string $pack): array
    {
        $config = json_decode((string) file_get_contents(exment_package_path("templates/$pack/config.json")), true);
        $this->assertIsArray($config);

        return $config;
    }

    /**
     * @return array<string, array{0: string, 1: string[]}>
     */
    public static function lists(): array
    {
        return [
            'sales' => ['sales_pack', ['sales_customer', 'sales_quote', 'sales_order', 'sales_delivery', 'sales_invoice', 'sales_receipt', 'sales_contract', 'sales_item']],
            'asset' => ['asset_pack', ['asset_item', 'asset_lending']],
            'hr' => ['hr_pack', ['hr_employee']],
            'contract' => ['contract_pack', ['legal_contract']],
        ];
    }

    /**
     * @param string[] $tables
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lists')]
    public function testTheMainTablesOpenOnAListOfTheirKeyColumns(string $pack, array $tables): void
    {
        $config = $this->config($pack);
        $columns = [];
        foreach ($config['custom_tables'] as $table) {
            $columns[$table['table_name']] = array_column($table['custom_columns'], 'column_name');
        }
        foreach ($tables as $name) {
            $defaults = array_values(array_filter($config['custom_views'] ?? [], function ($view) use ($name) {
                return $view['table_name'] === $name && strval($view['default_flg']) === '1';
            }));
            $this->assertCount(1, $defaults, "$name: one default view");
            $view = $defaults[0];
            $this->assertSame('0', strval($view['view_type']), "$name: a view of the system");
            $this->assertSame('0', strval($view['view_kind_type']), "$name: a list");
            $this->assertSame([], $view['custom_view_filters'], "$name: every row");
            $count = count($view['custom_view_columns']);
            $this->assertTrue($count >= 4 && $count <= 7, "$name: $count columns");
            foreach (array_merge($view['custom_view_columns'], $view['custom_view_sorts']) as $column) {
                $this->assertContains($column['view_column_target_name'], $columns[$name], $name);
            }
            $this->assertCount(1, $view['custom_view_sorts'], $name);
        }
        // every other language names the views at the same places
        foreach (['en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $lang) {
            $l = json_decode((string) file_get_contents(exment_package_path("templates/$pack/lang/$lang/lang.json")), true);
            $this->assertSame(array_column($config['custom_views'], 'suuid'), array_column($l['custom_views'] ?? [], 'suuid'), "$pack $lang");
        }
    }

    public function testTheTotalsComeLastAndTheNumberFirst(): void
    {
        $config = $this->config('sales_pack');
        $numbers = ['sales_quote' => 'quote_no', 'sales_order' => 'order_no', 'sales_delivery' => 'delivery_no', 'sales_invoice' => 'invoice_no'];
        foreach ($config['custom_forms'] as $form) {
            if (!isset($numbers[$form['table_name']])) {
                continue;
            }
            $number = $numbers[$form['table_name']];
            foreach ($form['custom_form_blocks'] as $block) {
                if (strval($block['form_block_type']) !== '0') {
                    continue;
                }
                $columns = $block['custom_form_columns'];
                usort($columns, function ($a, $b) {
                    return intval($a['order']) <=> intval($b['order']);
                });
                $names = array_column($columns, 'form_column_target_name');
                $this->assertSame($number, $names[0], $form['table_name']);
                $this->assertSame(['note', 'subtotal', 'tax', 'total'], array_slice($names, -4), $form['table_name']);
                unset($numbers[$form['table_name']]);
            }
        }
        $this->assertSame([], $numbers, 'every form found');
    }

    public function testALineGetsTheValuesOfTheItemItChooses(): void
    {
        $config = $this->config('sales_pack');
        $lines = 0;
        foreach ($config['custom_forms'] as $form) {
            foreach ($form['custom_form_blocks'] as $block) {
                $child = $block['form_block_target_table_name'];
                if (strval($block['form_block_type']) !== '1' || !in_array($child, ['sales_quote_detail', 'sales_order_detail', 'sales_delivery_detail', 'sales_invoice_detail'], true)) {
                    continue;
                }
                $lines++;
                $copied = [];
                foreach ($block['custom_form_columns'] as $column) {
                    // Exment: the "target" is the select column a person chooses (the item of the line), the
                    // "column" is the column of the chosen row that is copied (DefaultForm::setChangeDataArray)
                    if (array_get($column, 'options.changedata_target_column_name') === 'item') {
                        $this->assertSame($child, array_get($column, 'options.changedata_target_table_name'));
                        $this->assertSame('sales_item', array_get($column, 'options.changedata_column_table_name'));
                        $this->assertSame($column['form_column_target_name'], array_get($column, 'options.changedata_column_name'));
                        $copied[] = $column['form_column_target_name'];
                    }
                }
                sort($copied);
                $this->assertSame(['item_code', 'item_name', 'tax_rate', 'unit', 'unit_price'], $copied, $child);
            }
        }
        $this->assertSame(4, $lines);
    }

    public function testQuantitiesHaveTheThousandsSeparator(): void
    {
        foreach ($this->config('sales_pack')['custom_tables'] as $table) {
            foreach ($table['custom_columns'] as $column) {
                if ($column['column_name'] === 'quantity') {
                    $this->assertSame('1', strval(array_get($column, 'options.number_format')), $table['table_name']);
                }
            }
        }
    }
}
