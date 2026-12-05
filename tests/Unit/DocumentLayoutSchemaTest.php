<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Document\DocumentLayoutSchema;
use Exceedone\Exment\Services\Document\JsonLines;
use Exceedone\Exment\Services\Document\LayoutColumns;

/**
 * The schema of a document layout and its check (forms without templates, phase F2): a right
 * layout passes; a wrong one is refused with the path and the line of each error; the limits.
 * The tables are the ones of the sales pack, given by a fake LayoutColumns (no database).
 */
class DocumentLayoutSchemaTest extends UnitTestBase
{
    protected function columns(): LayoutColumns
    {
        return new class () implements LayoutColumns {
            /** @var array<string, array<string, string|null>> the columns, and the table they select */
            protected array $tables = [
                'sales_quote' => ['id' => null, 'quote_title' => null, 'customer' => 'customer', 'quote_date' => null, 'valid_until' => null, 'total' => null, 'note' => null, 'created_user' => 'user'],
                'sales_quote_detail' => ['item_name' => null, 'quantity' => null, 'unit' => null, 'unit_price' => null, 'amount' => null, 'tax_rate' => null, 'order' => null, 'product' => 'product'],
                'customer' => ['customer_name' => null, 'postal_code' => null, 'address' => null],
                'product' => ['product_name' => null],
                'user' => ['user_name' => null],
                'sales_contract' => ['contract_title' => null],
            ];

            public function tableExists(string $table): bool
            {
                return isset($this->tables[$table]);
            }

            public function columnExists(string $table, string $column): bool
            {
                return array_key_exists($column, $this->tables[$table] ?? []);
            }

            public function selectTargetTable(string $table, string $column): ?string
            {
                return $this->tables[$table][$column] ?? null;
            }

            public function isChildTable(string $parent, string $child): bool
            {
                return $parent === 'sales_quote' && $child === 'sales_quote_detail';
            }
        };
    }

    /**
     * The quote of the plan: every block.
     *
     * @return array<string, mixed>
     */
    protected function quote(): array
    {
        return [
            'schema' => 1,
            'table' => 'sales_quote',
            'paper' => ['size' => 'A4', 'orientation' => 'P', 'margin_mm' => 15],
            'font' => 'embedded',
            'issuer' => 'default',
            'file_name' => '見積書_{@value.quote_title}_{@system.date}',
            'blocks' => [
                ['type' => 'title', 'text' => '御見積書', 'align' => 'center', 'size' => 'large'],
                ['type' => 'two_columns',
                    'left' => [
                        ['type' => 'addressee', 'name' => '@value.customer.customer_name', 'suffix' => '御中',
                            'lines' => ['@value.customer.postal_code', '@value.customer.address']],
                    ],
                    'right' => [
                        ['type' => 'issuer', 'show' => ['name', 'address', 'tel', 'registration_number'], 'align' => 'right'],
                        ['type' => 'fields', 'items' => [
                            ['label' => '見積日', 'value' => '@value.quote_date', 'format' => 'date_ja'],
                            ['label' => '有効期限', 'value' => '@value.valid_until', 'format' => 'date_ja'],
                            ['label' => '担当', 'value' => '@value.created_user.user_name'],
                        ]],
                        ['type' => 'seal', 'width_mm' => 20, 'align' => 'right'],
                    ],
                ],
                ['type' => 'total', 'label' => '御見積金額（税込）', 'value' => '@tax.total_with_tax', 'format' => 'yen'],
                ['type' => 'text', 'text' => '下記のとおりお見積り申し上げます。', 'size' => 'small'],
                ['type' => 'items', 'source' => '@loop.sales_quote_detail',
                    'columns' => [
                        ['label' => 'No.', 'value' => '@row.no', 'align' => 'right', 'width' => 5],
                        ['label' => '品名', 'value' => '@row.item_name', 'width' => 40],
                        ['label' => '商品', 'value' => '@row.product.product_name'],
                        ['label' => '数量', 'value' => '@row.quantity', 'format' => 'number', 'align' => 'right'],
                        ['label' => '単位', 'value' => '@row.unit'],
                        ['label' => '単価', 'value' => '@row.unit_price', 'format' => 'yen', 'align' => 'right'],
                        ['label' => '金額', 'value' => '@row.amount', 'format' => 'yen', 'align' => 'right'],
                        ['label' => '税率', 'value' => '@row.tax_rate', 'format' => 'tax_mark'],
                    ],
                    'sort' => '@row.order', 'max_rows' => 500],
                ['type' => 'tax_summary', 'source' => '@loop.sales_quote_detail', 'amount' => '@row.amount', 'rate' => '@row.tax_rate',
                    'price_mode' => 'exclusive', 'rounding' => 'floor'],
                ['type' => 'note', 'label' => '備考', 'value' => '@value.note'],
                ['type' => 'spacer', 'height_mm' => 5],
                ['type' => 'text', 'text' => "お振込手数料はご負担ください。\n以上", 'visible' => false],
                ['type' => 'fields', 'items' => [['label' => '振込先', 'value' => '@issuer.bank_account']]],
            ],
        ];
    }

    /**
     * Validate an array with the fake columns, and give the codes by path.
     *
     * @param array<mixed> $definition
     * @return array<string, array<int, string>>
     */
    protected function codes(array $definition): array
    {
        return DocumentLayoutSchema::validate($definition, $this->columns())->codes();
    }

    public function testTheQuoteOfThePlanPasses(): void
    {
        $result = DocumentLayoutSchema::validate($this->quote(), $this->columns());
        $this->assertSame([], $result->messages());
        $this->assertTrue($result->ok());
        $this->assertSame($this->quote(), $result->definition());

        // the same as JSON text
        $json = json_encode($this->quote(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertTrue(DocumentLayoutSchema::validateJson($json, $this->columns())->ok());

        // without the columns: the form only
        $this->assertTrue(DocumentLayoutSchema::validate($this->quote())->ok());
    }

    public function testTheSmallestLayout(): void
    {
        $this->assertTrue(DocumentLayoutSchema::validate(['schema' => 1, 'table' => 'sales_quote', 'blocks' => [['type' => 'title', 'text' => '見積書']]], $this->columns())->ok());
    }

    public function testTheSealOverTheText(): void
    {
        $seal = fn (array $keys) => ['schema' => 1, 'table' => 'sales_quote', 'blocks' => [['type' => 'seal'] + $keys]];
        // not used unless asked
        $this->assertTrue(DocumentLayoutSchema::validate($seal([]), $this->columns())->ok());
        $this->assertTrue(DocumentLayoutSchema::validate($seal(['overlap' => true, 'offset_x_mm' => 2, 'offset_y_mm' => 0, 'opacity' => 85, 'width_mm' => 18]), $this->columns())->ok());
        $this->assertSame([
            'blocks[0].overlap' => ['type'],
            'blocks[0].offset_x_mm' => ['range'],
            'blocks[0].offset_y_mm' => ['type'],
            'blocks[0].opacity' => ['range'],
        ], $this->codes($seal(['overlap' => 'yes', 'offset_x_mm' => 101, 'offset_y_mm' => 1.5, 'opacity' => 10])));
        // only on a seal
        $this->assertSame(['blocks[0].overlap' => ['unknown_key']], $this->codes(['schema' => 1, 'table' => 'sales_quote', 'blocks' => [['type' => 'title', 'text' => 'X', 'overlap' => true]]]));
    }

    public function testTheFieldsWithLines(): void
    {
        $fields = fn ($border) => ['schema' => 1, 'table' => 'sales_quote', 'blocks' => [['type' => 'fields', 'border' => $border, 'items' => [['label' => 'A', 'value' => '@value.quote_title']]]]];
        $this->assertTrue(DocumentLayoutSchema::validate($fields(true), $this->columns())->ok());
        $this->assertSame(['blocks[0].border' => ['type']], $this->codes($fields('yes')));
    }

    public function testEveryBlockTypeIsInTheQuote(): void
    {
        $types = [];
        $walk = function (array $blocks) use (&$walk, &$types) {
            foreach ($blocks as $block) {
                $types[$block['type']] = true;
                foreach (['left', 'right'] as $side) {
                    if (isset($block[$side])) {
                        $walk($block[$side]);
                    }
                }
            }
        };
        $walk($this->quote()['blocks']);
        $this->assertEqualsCanonicalizing(DocumentLayoutSchema::blockTypes(), array_keys($types));
    }

    public function testTheRequiredKeys(): void
    {
        $this->assertSame([
            'schema' => ['required'],
            'table' => ['required'],
            'blocks' => ['required'],
        ], $this->codes([]));

        $this->assertSame([
            'blocks[0].text' => ['required'],
            'blocks[1].type' => ['required'],
            'blocks[2].columns' => ['required'],
        ], $this->codes(['schema' => 1, 'table' => 'sales_quote', 'blocks' => [
            ['type' => 'title'],
            ['text' => 'no type'],
            ['type' => 'items', 'source' => '@loop.sales_quote_detail'],
        ]]));
    }

    public function testUnknownBlocksAndKeysAreRefused(): void
    {
        $definition = $this->quote();
        $definition['color'] = 'red';
        $definition['paper']['dpi'] = 300;
        $definition['blocks'][0]['html'] = '<b>x</b>';
        $definition['blocks'][] = ['type' => 'html', 'html' => '<script>alert(1)</script>'];
        $definition['blocks'][] = ['type' => 'php', 'code' => 'phpinfo()'];
        $definition['blocks'][4]['columns'][1]['onclick'] = 'x';

        $this->assertSame([
            'color' => ['unknown_key'],
            'paper.dpi' => ['unknown_key'],
            'blocks[0].html' => ['unknown_key'],
            'blocks[4].columns[1].onclick' => ['unknown_key'],
            'blocks[10].type' => ['unknown_block'],
            'blocks[11].type' => ['unknown_block'],
        ], $this->codes($definition));
    }

    public function testWrongTypesAndValues(): void
    {
        $definition = $this->quote();
        $definition['schema'] = 2;
        $definition['paper'] = ['size' => 'A3', 'orientation' => 'portrait', 'margin_mm' => '15'];
        $definition['font'] = 'arial';
        $definition['issuer'] = 'Head Office';
        $definition['blocks'][0]['align'] = 'justify';
        $definition['blocks'][0]['text'] = 123;
        $definition['blocks'][2]['format'] = 'html';
        $definition['blocks'][4]['max_rows'] = 5000;
        $definition['blocks'][4]['columns'][0]['width'] = 0;
        $definition['blocks'][5]['rounding'] = 'truncate';
        $definition['blocks'][5]['price_mode'] = 'gross';
        $definition['blocks'][7]['height_mm'] = 1.5;
        $definition['blocks'][8]['visible'] = 'no';

        $this->assertSame([
            'schema' => ['range'],
            'paper.size' => ['enum'],
            'paper.orientation' => ['enum'],
            'paper.margin_mm' => ['type'],
            'font' => ['enum'],
            'issuer' => ['code'],
            'blocks[0].text' => ['type'],
            'blocks[0].align' => ['enum'],
            'blocks[2].format' => ['enum'],
            'blocks[4].columns[0].width' => ['range'],
            'blocks[4].max_rows' => ['range'],
            'blocks[5].price_mode' => ['enum'],
            'blocks[5].rounding' => ['enum'],
            'blocks[7].height_mm' => ['type'],
            'blocks[8].visible' => ['type'],
        ], $this->codes($definition));
    }

    public function testObjectsAndListsMustBeTheRightOnes(): void
    {
        $this->assertSame(['blocks' => ['type']], $this->codes(['schema' => 1, 'table' => 'sales_quote', 'blocks' => ['type' => 'title']]));
        $this->assertSame(['blocks[0]' => ['type']], $this->codes(['schema' => 1, 'table' => 'sales_quote', 'blocks' => ['title']]));
        $this->assertSame(['paper' => ['type']], $this->codes(['schema' => 1, 'table' => 'sales_quote', 'paper' => ['A4'], 'blocks' => [['type' => 'title', 'text' => 'x']]]));
        $this->assertSame(['blocks' => ['too_few']], $this->codes(['schema' => 1, 'table' => 'sales_quote', 'blocks' => []]));
    }

    public function testReferencesAreCheckedForTheirPlace(): void
    {
        $definition = $this->quote();
        // a row outside the lines, a value in the lines, a loop where a value is
        $definition['blocks'][2]['value'] = '@row.amount';
        $definition['blocks'][4]['columns'][1]['value'] = '@value.quote_title';
        $definition['blocks'][6]['value'] = '@loop.sales_quote_detail';
        // not a reference at all, and code
        $definition['blocks'][1]['left'][0]['name'] = 'customer_name';
        $definition['blocks'][9]['items'][0]['value'] = '${value:note}';
        $definition['blocks'][4]['source'] = '@loop.sales_quote_detail.amount';
        // the names after @tax, @issuer, @system
        $definition['blocks'][1]['right'][1]['items'][0]['value'] = '@tax.discount';
        $definition['blocks'][1]['right'][1]['items'][1]['value'] = '@issuer.password';
        $definition['blocks'][1]['right'][1]['items'][2]['value'] = '@system.env';

        $this->assertSame([
            'blocks[1].left[0].name' => ['reference'],
            'blocks[1].right[1].items[0].value' => ['reference'],
            'blocks[1].right[1].items[1].value' => ['reference'],
            'blocks[1].right[1].items[2].value' => ['reference'],
            'blocks[2].value' => ['reference'],
            'blocks[4].source' => ['reference'],
            'blocks[4].columns[1].value' => ['reference'],
            'blocks[6].value' => ['reference'],
            'blocks[9].items[0].value' => ['reference'],
        ], $this->codes($definition));
    }

    public function testUnknownTablesAndColumnsAreRefused(): void
    {
        $definition = $this->quote();
        $definition['file_name'] = '見積書_{@value.title}';
        $definition['blocks'][1]['left'][0]['name'] = '@value.customer.name';      // no column "name" in customer
        $definition['blocks'][1]['left'][0]['lines'][0] = '@value.quote_title.x';  // quote_title selects no table
        $definition['blocks'][4]['columns'][2]['value'] = '@row.price';            // no column in the detail
        $definition['blocks'][5]['source'] = '@loop.sales_contract';               // not a child table
        $definition['blocks'][6]['value'] = '@value.memo';

        $this->assertSame([
            'file_name' => ['unknown_column'],
            'blocks[1].left[0].name' => ['unknown_column'],
            'blocks[1].left[0].lines[0]' => ['not_select_table'],
            'blocks[4].columns[2].value' => ['unknown_column'],
            'blocks[5].source' => ['not_child_table'],
            'blocks[6].value' => ['unknown_column'],
        ], $this->codes($definition));

        // an unknown table: said once, the columns are not checked against it
        $definition = $this->quote();
        $definition['table'] = 'sales_order';
        $this->assertSame(['table' => ['unknown_table']], $this->codes($definition));

        $definition['table'] = 'sales quote; drop table';
        $this->assertSame(['table' => ['type']], $this->codes($definition));
    }

    public function testTheTaxComesFromOneTaxSummary(): void
    {
        $definition = $this->quote();
        unset($definition['blocks'][5]);
        $definition['blocks'] = array_values($definition['blocks']);
        $this->assertSame(['blocks[2].value' => ['tax_without_summary']], $this->codes($definition));

        $definition = $this->quote();
        $definition['blocks'][] = $definition['blocks'][5];
        $this->assertSame(['blocks[10]' => ['tax_summary_twice']], $this->codes($definition));
    }

    public function testTheNoteAndTheFileName(): void
    {
        $definition = $this->quote();
        $definition['blocks'][6] = ['type' => 'note', 'label' => '備考'];
        $this->assertSame(['blocks[6]' => ['note_empty']], $this->codes($definition));

        foreach (['../../etc/passwd', '見積書_{@value.quote_title', 'a<b>', "a\nb", 'C:\\x'] as $name) {
            $definition = $this->quote();
            $definition['file_name'] = $name;
            $this->assertSame(['file_name' => ['file_name']], $this->codes($definition), $name);
        }
        $definition = $this->quote();
        $definition['file_name'] = '{@row.amount}';
        $this->assertSame(['file_name' => ['reference']], $this->codes($definition));
    }

    public function testTheErrorsOfAJsonTextHaveTheirLine(): void
    {
        $json = <<<'JSON'
{
  "schema": 1,
  "table": "sales_quote",
  "blocks": [
    {"type": "title", "text": "御見積書"},
    {
      "type": "items",
      "source": "@loop.sales_quote_detail",
      "columns": [
        {"label": "品名", "value": "@row.item_name"},
        {"label": "価格",
         "value": "@row.price"}
      ],
      "colour": "red"
    },
    {"type": "chart"}
  ]
}
JSON;
        $errors = DocumentLayoutSchema::validateJson($json, $this->columns())->errors();
        $this->assertSame([
            ['blocks[1].columns[1].value', 12, 'unknown_column'],
            ['blocks[1].colour', 14, 'unknown_key'],
            ['blocks[2].type', 16, 'unknown_block'],
        ], array_map(fn ($error) => [$error['path'], $error['line'], $error['code']], $errors));

        // the message says where, and what (in the language of the site)
        $locale = \App::getLocale();
        \App::setLocale('ja');
        $messages = DocumentLayoutSchema::validateJson($json, $this->columns())->messages();
        $this->assertSame('blocks[1].columns[1].value（12 行目）: テーブル「sales_quote_detail」に列「price」がありません。', $messages[0]);
        $this->assertStringContainsString('知らないキー「colour」です。', $messages[1]);
        \App::setLocale('en');
        $messages = DocumentLayoutSchema::validateJson($json, $this->columns())->messages();
        $this->assertSame('blocks[1].columns[1].value (line 12): The table "sales_quote_detail" has no column "price".', $messages[0]);
        \App::setLocale($locale);

        // a key not written: the line of the object it is missing from
        $errors = DocumentLayoutSchema::validateJson("{\n\"schema\": 1,\n\"table\": \"sales_quote\",\n\"blocks\": [\n\n  {\"type\": \"title\"}\n]}", $this->columns())->errors();
        $this->assertSame([['blocks[0].text', 6, 'required']], array_map(fn ($error) => [$error['path'], $error['line'], $error['code']], $errors));
    }

    public function testTheLanguageOfTheDocument(): void
    {
        // a language the users of the site may choose
        $site = \Exceedone\Exment\Services\UserLocale::siteDefault();
        $this->assertTrue(DocumentLayoutSchema::validate(['locale' => $site] + $this->quote(), $this->columns())->ok());
        // another value: refused, with its line
        $json = "{\n\"schema\": 1,\n\"table\": \"sales_quote\",\n\"locale\": \"xx\",\n\"blocks\": [{\"type\": \"title\", \"text\": \"T\"}]\n}";
        $errors = DocumentLayoutSchema::validateJson($json, $this->columns())->errors();
        $this->assertSame([['locale', 4, 'enum']], array_map(fn ($error) => [$error['path'], $error['line'], $error['code']], $errors));
    }

    public function testBrokenJson(): void
    {
        $cases = [
            // text, line, code
            ["{\n  \"schema\": 1,\n  \"table\": \"sales_quote\"\n  \"blocks\": []\n}", 4, 'json_invalid'],   // no comma
            ["{\n  \"schema\": 1,\n}", 3, 'json_invalid'],                                                    // a comma at the end
            ["{\n  \"schema\": 1,\n  \"schema\": 1\n}", 3, 'duplicate_key'],
            ['', 1, 'json_invalid'],
            ['{"schema": 01}', 1, 'json_invalid'],
            ["{'schema': 1}", 1, 'json_invalid'],
            ['{"schema": 1} {}', 1, 'json_invalid'],
            ['[1, 2]', 1, 'type'],
            ['"text"', 1, 'type'],
        ];
        foreach ($cases as [$json, $line, $code]) {
            $errors = DocumentLayoutSchema::validateJson($json, $this->columns())->errors();
            $this->assertCount(1, $errors, $json);
            $this->assertSame([$line, $code], [$errors[0]['line'], $errors[0]['code']], $json);
        }
    }

    public function testTheLimits(): void
    {
        // the size
        $definition = $this->quote();
        $definition['blocks'][8]['text'] = str_repeat('あ', 2000);
        $this->assertTrue(DocumentLayoutSchema::validate($definition, $this->columns())->ok());
        $definition['blocks'][8]['text'] = str_repeat('あ', 2001);
        $this->assertSame(['blocks[8].text' => ['too_long']], $this->codes($definition));

        $big = $this->quote();
        for ($i = 0; $i < 40; $i++) {
            $big['blocks'][] = ['type' => 'text', 'text' => str_repeat('x', 2000)];
        }
        $this->assertSame(['' => ['too_large']], $this->codes($big));
        $this->assertSame(['' => ['too_large']], DocumentLayoutSchema::validateJson(json_encode($big) ?: '')->codes());

        // the number of blocks: 100 at the top, 200 in all
        $definition = $this->quote();
        $definition['blocks'] = array_fill(0, 100, ['type' => 'spacer', 'height_mm' => 1]);
        $this->assertTrue(DocumentLayoutSchema::validate($definition, $this->columns())->ok());
        $definition['blocks'][] = ['type' => 'spacer', 'height_mm' => 1];
        $this->assertSame(['blocks' => ['too_many']], $this->codes($definition));

        $column = ['type' => 'two_columns', 'left' => array_fill(0, 20, ['type' => 'spacer', 'height_mm' => 1]), 'right' => []];
        $definition['blocks'] = array_fill(0, 10, $column);
        $this->assertSame(['blocks[9].left[10]' => ['too_many_blocks']], $this->codes($definition));

        // the lists
        $definition = $this->quote();
        $definition['blocks'][4]['columns'] = array_fill(0, 13, ['label' => 'x', 'value' => '@row.amount']);
        $this->assertSame(['blocks[4].columns' => ['too_many']], $this->codes($definition));
    }

    public function testNestingIsLimited(): void
    {
        $inner = ['type' => 'two_columns', 'left' => [['type' => 'title', 'text' => 'x']], 'right' => []];
        $definition = ['schema' => 1, 'table' => 'sales_quote', 'blocks' => [
            ['type' => 'two_columns', 'left' => [$inner], 'right' => []],
        ]];
        $this->assertSame([
            'blocks[0].left[0].left' => ['nesting'],
            'blocks[0].left[0].right' => ['nesting'],
        ], $this->codes($definition));

        // a JSON nested deeper than the schema could ever be: refused before it is read
        $deep = str_repeat('[', 40) . str_repeat(']', 40);
        $errors = DocumentLayoutSchema::validateJson('{"schema": 1, "table": "sales_quote", "blocks": ' . $deep . '}')->errors();
        $this->assertSame(['too_deep'], array_column($errors, 'code'));
        $nested = ['x'];
        for ($i = 0; $i < 14; $i++) {
            $nested = [$nested];
        }
        $this->assertSame(['' => ['too_deep']], $this->codes(['blocks' => $nested]));
    }

    public function testJsonLinesPaths(): void
    {
        $scan = JsonLines::scan("{\n\"a\": [\n1,\n{\"b\": \"x\\\"y\"}\n],\n\"c\": {}\n}");
        $this->assertNull($scan['error']);
        $this->assertSame(['' => 1, 'a' => 2, 'a[0]' => 3, 'a[1]' => 4, 'a[1].b' => 4, 'c' => 6], $scan['lines']);
    }
}
