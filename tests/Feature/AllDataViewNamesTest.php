<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Services\AllDataViewNames;
use Exceedone\Exment\Services\NameLocales;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

/**
 * The "all data" view a table gets by itself has its name in each language of Exment: a page in
 * Vietnamese reads the Vietnamese name, not "全件ビュー". The views made before get them by a
 * migration; a view the site renamed is left as it is.
 */
class AllDataViewNamesTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private string $before = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->before = app()->getLocale();
    }

    protected function tearDown(): void
    {
        app()->setLocale($this->before);
        NameLocales::reset();
        parent::tearDown();
    }

    protected function nameIn(CustomView $view, string $locale): string
    {
        app()->setLocale($locale);
        NameLocales::reset();
        return strval(CustomView::findOrFail($view->id)->view_view_name);
    }

    public function testANewViewHasItsNameInEachLanguage(): void
    {
        app()->setLocale('ja');
        $view = CustomView::createDefaultView('information');
        $options = (array) CustomView::findOrFail($view->id)->options;
        $this->assertSame(trans('exment::exment.custom_view.alldata_view_name', [], 'vi'), $options['name_locale_vi'] ?? null);
        $this->assertSame(trans('exment::exment.custom_view.alldata_view_name', [], 'en'), $options['name_locale_en'] ?? null);
        // the language it was named in is the name itself
        $this->assertArrayNotHasKey('name_locale_ja', $options);

        $this->assertSame('全件ビュー', $this->nameIn($view, 'ja'));
        $this->assertSame(trans('exment::exment.custom_view.alldata_view_name', [], 'vi'), $this->nameIn($view, 'vi'));
    }

    public function testTheViewsMadeBefore(): void
    {
        app()->setLocale('ja');
        $old = CustomView::createDefaultView('information');
        $renamed = CustomView::createDefaultView('information');
        // as a site before 7.3.1 has them: no names of other languages; and one renamed by the site
        DB::table('custom_views')->where('id', $old->id)->update(['options' => json_encode(['pager_count' => 20])]);
        DB::table('custom_views')->where('id', $renamed->id)->update(['options' => null, 'view_view_name' => '営業の全件']);

        $this->assertGreaterThanOrEqual(1, AllDataViewNames::applyAll());
        $options = (array) CustomView::findOrFail($old->id)->options;
        $this->assertSame(trans('exment::exment.custom_view.alldata_view_name', [], 'vi'), $options['name_locale_vi'] ?? null);
        $this->assertSame(20, $options['pager_count'] ?? null, 'the other options stay');
        $this->assertNull(DB::table('custom_views')->where('id', $renamed->id)->value('options'), 'a name the site chose is left as it is');

        // again: nothing more
        $this->assertSame(0, AllDataViewNames::applyAll());
        // a name the site gave in a language stays
        $mine = ['name_locale_vi' => 'Tất cả (của tôi)'];
        $this->assertSame('Tất cả (của tôi)', AllDataViewNames::give($mine, '全件ビュー')['name_locale_vi'] ?? null);
    }
}
