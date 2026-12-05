<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\NameLocales;
use Exceedone\Exment\Tests\DatabaseTransactions;

/**
 * The texts of the other languages of a description or of the choices (TemplateNames) go when the
 * description or the choices are changed: every language then shows the new text. Those given in
 * the same save (a template imported again) stay; saving something else keeps them.
 */
class NameLocalesStaleTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    public function testTheRule(): void
    {
        $old = ['description_locale_en' => 'Old', 'description_locale_vi' => 'Cũ', 'other' => 1];
        // not changed: kept
        $this->assertSame($old, NameLocales::forgetOld($old, $old, 'description', "a\r\nb", "a\nb"));
        // changed: the old texts go, a text given with the change stays, other options stay
        $new = ['description_locale_en' => 'New', 'description_locale_vi' => 'Cũ', 'other' => 1];
        $this->assertSame(['description_locale_en' => 'New', 'description_locale_vi' => null, 'other' => 1], NameLocales::forgetOld(json_encode($old), $new, 'description', '旧', '新'));
    }

    public function testATableAndAColumn(): void
    {
        /** @var CustomTable $table */
        $table = CustomTable::query()->orderBy('id')->firstOrFail();
        $table->description = '説明';
        $table->setOption('description_locale_en', 'The description');
        $table->save();
        // something else saved: kept
        $table->setOption('description_locale_vi', 'Mô tả');
        $table->save();
        $this->assertSame('The description', $table->refresh()->getOption('description_locale_en'));
        // the description changed: the texts of the other languages go
        $table->description = '新しい説明';
        $table->save();
        $this->assertNull($table->refresh()->getOption('description_locale_en'));
        $this->assertNull($table->getOption('description_locale_vi'));

        /** @var CustomColumn $column */
        $column = CustomColumn::query()->where('custom_table_id', $table->id)->orderBy('id')->firstOrFail();
        $column->setOption('select_item_valtext', "1,赤\n2,青");
        $column->setOption('select_item_valtext_locale_en', "1,Red\n2,Blue");
        $column->description = '列の説明';
        $column->setOption('description_locale_en', 'About the column');
        $column->save();
        // the choices changed: their texts go, the description's stay
        $column->setOption('select_item_valtext', "1,赤\n2,青\n3,緑");
        $column->save();
        $column->refresh();
        $this->assertNull($column->getOption('select_item_valtext_locale_en'));
        $this->assertSame('About the column', $column->getOption('description_locale_en'));
        // the choices changed with their texts (a template): kept
        $column->setOption('select_item_valtext', "1,赤");
        $column->setOption('select_item_valtext_locale_en', "1,Red");
        $column->save();
        $this->assertSame("1,Red", $column->refresh()->getOption('select_item_valtext_locale_en'));
    }
}
