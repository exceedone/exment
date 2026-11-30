<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Services\Document\DocumentPresets;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The view of all the data has its name in the other languages (ISS02998): a new one when it is
 * made, one already there by the migration while its name is still the one of Exment; a name
 * somebody changed is kept as it is. And a preset of a document keeps the language it was written
 * in (ISS02999).
 */
class AlldataViewNamesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function table(): CustomTable
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        return $table;
    }

    public function testTheNamesOfExment(): void
    {
        $names = CustomView::alldataNames();
        foreach (['ja', 'en', 'vi', 'zh_CN', 'ko', 'de', 'es'] as $locale) {
            $this->assertArrayHasKey($locale, $names);
        }
        $this->assertSame('All Data View', $names['en']);
        // the other languages of the Japanese name; none for a name somebody wrote
        $others = CustomView::alldataNameLocales($names['ja']);
        $this->assertSame($names['vi'], $others['name_locale_vi'] ?? null);
        $this->assertArrayNotHasKey('name_locale_ja', $others);
        $this->assertSame([], CustomView::alldataNameLocales('My own view'));
    }

    public function testANewViewOfAllTheData(): void
    {
        $view = CustomView::createDefaultView($this->table());
        $options = (array) $view->fresh()->options;
        $names = CustomView::alldataNames();
        $mine = strval(exmtrans('custom_view.alldata_view_name'));
        foreach ($names as $locale => $name) {
            if ($name !== $mine) {
                $this->assertSame($name, $options['name_locale_' . $locale] ?? null, $locale);
            }
        }
    }

    public function testTheMigrationForTheViewsThere(): void
    {
        $names = CustomView::alldataNames();
        /** @var CustomView $view */
        $view = CustomView::query()->where('custom_table_id', $this->table()->id)->where('view_kind_type', ViewKindType::ALLDATA)->firstOrFail();
        DB::table('custom_views')->where('id', $view->id)->update(['view_view_name' => $names['ja'], 'options' => json_encode(['name_locale_en' => 'Mine in English'])]);
        $renamed = CustomView::createDefaultView($this->table());
        DB::table('custom_views')->where('id', $renamed->id)->update(['view_view_name' => 'Somebody named it', 'options' => null]);

        $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_24_000000_add_alldata_view_name_locales.php';
        $migration->up();
        $migration->up();

        $options = json_decode(strval(DB::table('custom_views')->where('id', $view->id)->value('options')), true);
        $this->assertSame($names['vi'], $options['name_locale_vi'] ?? null);
        $this->assertSame($names['zh_CN'], $options['name_locale_zh_CN'] ?? null);
        // a language it had: kept
        $this->assertSame('Mine in English', $options['name_locale_en'] ?? null);
        $this->assertArrayNotHasKey('name_locale_ja', $options);
        // a name somebody changed: nothing
        $this->assertNull(DB::table('custom_views')->where('id', $renamed->id)->value('options'));
    }

    public function testAPresetKeepsItsLanguage(): void
    {
        $locale = app()->getLocale();
        try {
            app()->setLocale('vi');
            $definition = DocumentPresets::definition('quote', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, ['number' => 'integer', 'date' => 'date', 'subject' => 'text']);
            $this->assertSame('vi', $definition['locale'] ?? null);
        } finally {
            app()->setLocale($locale);
        }
    }
}
