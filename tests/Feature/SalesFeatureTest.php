<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomColumnMulti;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Notify;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentAutoValues;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Document\DocumentPresets;
use Exceedone\Exment\Services\Document\DocumentPrinter;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Installer\InitializeForm;
use Exceedone\Exment\Tests\TestDefine;

/**
 * Sales (CRM / SFA) in Feature management (ISS00321): a feature that installs a pack
 * (Services\FeaturePacks, templates/sales_pack). Off until it is turned on; "use" installs the
 * tables, the kanban of the deals, the dashboard, the menu, the notice and the role group at once;
 * installing again makes nothing twice and keeps what the site changed; /initialize asks for it.
 *
 * The install makes tables (DDL ends a transaction of MySQL), so this test does not run in a
 * transaction: it removes what it installed, and puts the setting of the features back.
 */
class SalesFeatureTest extends FeatureTestBase
{
    protected const TABLES = ['sales_customer', 'sales_customer_contact', 'sales_deal', 'sales_quote', 'sales_quote_detail', 'sales_contract', 'sales_activity', 'sales_item', 'sales_order', 'sales_delivery', 'sales_invoice', 'sales_receipt', 'sales_order_detail', 'sales_delivery_detail', 'sales_invoice_detail', 'sales_invoice_schedule', 'sales_invoice_schedule_detail'];
    protected const KANBAN = '5a1e5c0a7b3d4e2f9a01';
    protected const DASHBOARD = 'exment_sales_dashboard';
    protected const MONTHLY = '5a1e5c0a7b3d4e2f9a02';
    protected const ACTIVITIES = '5a1e5c0a7b3d4e2f9a04';
    protected const NOTIFY = 'e5967aaf67c9ae4b4398';

    /** @var mixed the setting of the features before the test */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->removePack();
        $this->features = System::features();
        // a site that has not turned the sales on: no row of the feature saved, whatever the
        // database of the machine has (tearDown puts the settings back)
        $settings = Features::settings();
        unset($settings[Features::SALES]);
        System::features($settings);
        System::clearCache();
        Features::reset();
        config(['exment.features_locked' => '']);
        $this->login();
    }

    protected function tearDown(): void
    {
        $this->removePack();
        System::features($this->features);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function login(): LoginUser
    {
        System::clearRequestSession();
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->be($user);
        return $user;
    }

    protected function removePack(): void
    {
        System::clearCache();
        foreach (array_reverse(static::TABLES) as $name) {
            CustomTable::query()->where('table_name', $name)->get()->each(function ($table) {
                $table->delete();
            });
        }
        Dashboard::query()->where('dashboard_name', static::DASHBOARD)->get()->each(function ($dashboard) {
            $dashboard->dashboard_boxes()->delete();
            $dashboard->delete();
        });
        RoleGroup::query()->where('role_group_name', 'sales_member_group')->get()->each(function ($group) {
            RoleGroupPermission::query()->where('role_group_id', $group->id)->delete();
            $group->delete();
        });
        Menu::query()->whereIn('menu_name', ['sales', 'sales_dashboard'])->delete();
        Notify::query()->where('suuid', static::NOTIFY)->delete();
        System::clearCache();
    }

    /**
     * The names of the columns of the summaries of the pack ("件数", "見込み金額": the headers and
     * the axes of the dashboard) in the language of the reader: given on the import, and given to
     * a site that imported the pack before (TemplateNames), not to a name the site changed.
     */
    public function testTheNamesOfTheSummariesInTheLanguageOfTheReader(): void
    {
        $before = app()->getLocale();
        try {
            app()->setLocale('ja');
            FeaturePacks::install(Features::SALES);
            System::clearCache();
            $summaries = function () {
                $view = CustomView::query()->withoutGlobalScopes()->where('suuid', '5a1e5c0a7b3d4e2f9a03')->firstOrFail();
                return $view->custom_view_summaries()->orderBy('id')->get()->values();
            };
            $raw = fn ($item) => strval($item->getAttributes()['view_column_name'] ?? '');
            [$count, $amount] = [$summaries()[0], $summaries()[1]];
            $this->assertSame('件数', $raw($count));
            $this->assertSame('Deals', $count->options['name_locale_en'] ?? null);
            $this->assertNotEmpty($count->options['name_locale_vi'] ?? null);
            $this->assertSame('Expected amount', $amount->options['name_locale_en'] ?? null);

            // read in English, as stored on the pages that edit it
            app()->setLocale('en');
            \Exceedone\Exment\Services\NameLocales::reset();
            $this->assertSame('Deals', $summaries()[0]->view_column_name);
            $this->assertSame('件数', \Exceedone\Exment\Services\NameLocales::raw(fn () => $summaries()[0]->view_column_name));
            app()->setLocale('ja');
            \Exceedone\Exment\Services\NameLocales::reset();
            $this->assertSame('件数', $summaries()[0]->view_column_name);

            // a site that imported the pack before: no names of the languages; one name changed
            foreach ($summaries() as $item) {
                \DB::table($item->getTable())->where('id', $item->id)->update(['options' => json_encode(array_filter((array) $item->options, fn ($k) => strpos(strval($k), 'name_locale_') !== 0, ARRAY_FILTER_USE_KEY))]);
            }
            \DB::table($amount->getTable())->where('id', $amount->id)->update(['view_column_name' => '見込み（税抜）']);
            $dir = exment_package_path('templates/sales_pack');
            $this->assertGreaterThanOrEqual(1, \Exceedone\Exment\Services\TemplateImportExport\TemplateNames::apply($dir));
            [$count, $amount] = [$summaries()[0], $summaries()[1]];
            $this->assertSame('Deals', $count->options['name_locale_en'] ?? null);
            $this->assertArrayNotHasKey('name_locale_en', (array) $amount->options);
            // again: nothing more
            $this->assertSame(0, \Exceedone\Exment\Services\TemplateImportExport\TemplateNames::apply($dir));

            // the names of a table and of its columns, for a pack imported before: given, unless changed
            $quote = CustomTable::query()->where('table_name', 'sales_quote')->firstOrFail();
            $qcols = CustomColumn::query()->where('custom_table_id', $quote->id)->get();
            foreach (array_merge($qcols->all(), [$quote]) as $item) {
                \DB::table($item->getTable())->where('id', $item->id)->update(['options' => json_encode(array_filter((array) $item->options, fn ($k) => strpos(strval($k), 'name_locale_') !== 0, ARRAY_FILTER_USE_KEY))]);
            }
            $changed = $qcols->first(fn ($c) => $c->column_name !== 'subject') ?? $qcols->first();
            \DB::table($changed->getTable())->where('id', $changed->id)->update(['column_view_name' => '私たちの列']);
            $this->assertGreaterThanOrEqual(1, \Exceedone\Exment\Services\TemplateImportExport\TemplateNames::apply($dir));
            $quote = CustomTable::query()->whereKey($quote->id)->firstOrFail();
            $this->assertNotEmpty($quote->options['name_locale_en'] ?? null, 'the name of the table in English');
            $subject = CustomColumn::query()->where('custom_table_id', $quote->id)->where('column_name', 'subject')->first();
            if (isset($subject) && $subject->id !== $changed->id) {
                $this->assertNotEmpty($subject->options['name_locale_en'] ?? null, 'the name of a column in English');
            }
            $this->assertArrayNotHasKey('name_locale_en', (array) CustomColumn::query()->whereKey($changed->id)->firstOrFail()->options, 'a name the site changed');
            $this->assertSame(0, \Exceedone\Exment\Services\TemplateImportExport\TemplateNames::apply($dir));

            // the box of the lines of the quote form, and a name an older pack gave ("合計" for the total)
            $form = \Exceedone\Exment\Model\CustomForm::query()->where('custom_table_id', $quote->id)->firstOrFail();
            $detail = CustomTable::query()->where('table_name', 'sales_quote_detail')->firstOrFail();
            $block = \Exceedone\Exment\Model\CustomFormBlock::query()->where('custom_form_id', $form->id)->where('form_block_target_table_id', $detail->id)->firstOrFail();
            \DB::table($block->getTable())->where('id', $block->id)->update(['form_block_view_name' => '見積明細', 'options' => json_encode([])]);
            $total = CustomColumn::query()->where('custom_table_id', $quote->id)->where('column_name', 'total')->firstOrFail();
            \DB::table($total->getTable())->where('id', $total->id)->update(['column_view_name' => '合計', 'options' => json_encode(array_filter((array) $total->options, fn ($k) => strpos(strval($k), 'name_locale_') !== 0, ARRAY_FILTER_USE_KEY))]);
            $this->assertGreaterThanOrEqual(2, \Exceedone\Exment\Services\TemplateImportExport\TemplateNames::apply($dir));
            $blockOptions = (array) \Exceedone\Exment\Model\CustomFormBlock::query()->whereKey($block->id)->firstOrFail()->options;
            $this->assertSame('Chi tiết báo giá', $blockOptions['name_locale_vi'] ?? null);
            $totalOptions = (array) CustomColumn::query()->whereKey($total->id)->firstOrFail()->options;
            $this->assertNotEmpty($totalOptions['name_locale_vi'] ?? null, 'the total, named by an older pack');
            $this->assertArrayNotHasKey('name_locale_former_0', $totalOptions);
            // the language of the site keeps the name the site has ("合計", not the name of now)
            $this->assertArrayNotHasKey('name_locale_' . \Exceedone\Exment\Model\Menu::siteLocale(), $totalOptions);
            $this->assertSame(0, \Exceedone\Exment\Services\TemplateImportExport\TemplateNames::apply($dir));

            // the description of a table and the choices of a column, the same way
            $deal = fn () => CustomTable::query()->where('table_name', 'sales_deal')->firstOrFail();
            $stage = fn () => CustomColumn::query()->where('custom_table_id', $deal()->id)->where('column_name', 'stage')->firstOrFail();
            $this->assertSame('Follow each deal by stage and expected amount.', $deal()->options['description_locale_en'] ?? null);
            app()->setLocale('en');
            \Exceedone\Exment\Services\NameLocales::reset();
            $this->assertSame('Follow each deal by stage and expected amount.', $deal()->description);
            $this->assertSame('Lead', array_get($stage()->createSelectOptions(), 'lead'));
            app()->setLocale('ja');
            \Exceedone\Exment\Services\NameLocales::reset();
            $this->assertSame('問い合わせ', array_get($stage()->createSelectOptions(), 'lead'));
            // a site that imported the pack before: the description and the choices get them too;
            // choices the site changed do not
            $strip = function ($model) {
                $options = array_filter((array) $model->options, fn ($k) => !preg_match('/_locale_/', strval($k)), ARRAY_FILTER_USE_KEY);
                \DB::table($model->getTable())->where('id', $model->id)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
            };
            $strip($deal());
            $strip($stage());
            $this->assertGreaterThanOrEqual(2, \Exceedone\Exment\Services\TemplateImportExport\TemplateNames::apply($dir));
            $this->assertSame('Follow each deal by stage and expected amount.', $deal()->options['description_locale_en'] ?? null);
            $this->assertStringStartsWith('lead,Lead', strval($stage()->options['select_item_valtext_locale_en'] ?? ''));
            $strip($stage());
            $changed = $stage()->options;
            $changed['select_item_valtext'] = "lead,見込み\nproposal,提案\nquote,見積\nwon,受注\nlost,失注";
            \DB::table('custom_columns')->where('id', $stage()->id)->update(['options' => json_encode($changed, JSON_UNESCAPED_UNICODE)]);
            \Exceedone\Exment\Services\TemplateImportExport\TemplateNames::apply($dir);
            $this->assertArrayNotHasKey('select_item_valtext_locale_en', (array) $stage()->options);
        } finally {
            app()->setLocale($before);
            \Exceedone\Exment\Services\NameLocales::reset();
        }
    }

    /**
     * "Use" on the page of Feature management.
     */
    protected function postUse(bool $enabled): void
    {
        $row = ['present' => '1', 'all' => '1', 'menu' => '1'] + ($enabled ? ['enabled' => '1'] : []);
        $this->post(admin_url('feature'), ['features' => [Features::SALES => $row], 'complete' => '1'])->assertRedirect(admin_url('feature'));
        System::clearCache();
        Features::reset();
    }

    /**
     * @return array<string, int> what the pack made, counted
     */
    protected function counts(): array
    {
        $tableIds = CustomTable::query()->whereIn('table_name', static::TABLES)->pluck('id');
        return [
            'tables' => $tableIds->count(),
            'columns' => CustomColumn::query()->whereIn('custom_table_id', $tableIds)->count(),
            'labels' => CustomColumnMulti::query()->whereIn('custom_table_id', $tableIds)->count(),
            'views' => CustomView::query()->withoutGlobalScopes()->whereIn('custom_table_id', $tableIds)->count(),
            'dashboards' => Dashboard::query()->where('dashboard_name', static::DASHBOARD)->count(),
            'boxes' => Dashboard::query()->where('dashboard_name', static::DASHBOARD)->get()->sum(function ($d) {
                return $d->dashboard_boxes()->count();
            }),
            'menus' => Menu::query()->whereIn('menu_name', array_merge(['sales', 'sales_dashboard'], static::TABLES))->count(),
            'notifies' => Notify::query()->where('suuid', static::NOTIFY)->count(),
            'role_groups' => RoleGroup::query()->where('role_group_name', 'sales_member_group')->count(),
            'permissions' => RoleGroupPermission::query()->whereIn('role_group_id', RoleGroup::query()->where('role_group_name', 'sales_member_group')->pluck('id'))->count(),
        ];
    }

    public function testItIsOffUntilItIsTurnedOn(): void
    {
        $this->assertTrue(Features::exists(Features::SALES));
        $this->assertSame('sales_pack', Features::pack(Features::SALES));
        $this->assertContains(Features::SALES, FeaturePacks::keys());
        $this->assertFalse(Features::enabled(Features::SALES));
        $this->assertSame(0, $this->counts()['tables']);

        $html = (string) $this->get(admin_url('feature'))->assertOk()->getContent();
        $this->assertStringContainsString('name="features[sales][enabled]"', $html);
        $this->assertStringContainsString(e(Features::label(Features::SALES)), $html);
        // the switch of the row is not checked
        $this->assertSame(1, preg_match('/<input[^>]*name="features\[sales\]\[enabled\]"[^>]*>/', $html, $input));
        $this->assertStringNotContainsString('checked', strval($input[0] ?? ''));
    }

    public function testTheWordsOfTheRowAreInEveryLanguageWithoutPack(): void
    {
        $current = \App::getLocale();
        try {
            foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
                \App::setLocale($locale);
                foreach (['features.sales', 'features.sales_help', 'pack_note', 'who_pack', 'pack_installed', 'pack_failed', 'pack_install_header', 'pack_install_question', 'pack_install_help', 'menu_pack', 'menu_pack_link', 'pack_install_label', 'pack_incomplete'] as $key) {
                    $this->assertTrue(\Lang::has("exment::exment.feature.$key", $locale, false), "$locale: $key");
                    $text = strval(exmtrans("feature.$key"));
                    $this->assertDoesNotMatchRegularExpression('/パック|pack|Paket|paquete|팩|Gói|包/iu', $text, "$locale: $key");
                }
            }
        } finally {
            \App::setLocale($current);
        }
    }

    public function testUseInstallsEverything(): void
    {
        $this->postUse(true);

        $this->assertTrue(Features::enabled(Features::SALES));
        foreach (static::TABLES as $name) {
            $table = CustomTable::getEloquent($name);
            $this->assertNotNull($table, $name);
            $this->assertTrue(\Schema::hasTable(getDBTableName($table)), $name);
        }

        // the activities: kinds, linked to the customer and the deal, the date and time, the owner, the notes
        $activity = CustomTable::getEloquent('sales_activity');
        $columns = $activity->custom_columns()->pluck('column_type', 'column_name')->all();
        $this->assertSame(['activity_type' => 'select_valtext', 'subject' => 'text', 'activity_at' => 'datetime', 'customer' => 'select_table', 'deal' => 'select_table', 'owner' => 'user', 'note' => 'textarea', 'status' => 'select_valtext', 'contact' => 'select_table'], $columns);
        $kinds = CustomColumn::getEloquent('activity_type', $activity)->getOption('select_item_valtext');
        foreach (['visit', 'call', 'email', 'next'] as $kind) {
            $this->assertStringContainsString($kind . ',', strval($kinds));
        }
        $this->assertSame(strval(CustomTable::getEloquent('sales_customer')->id), strval(CustomColumn::getEloquent('customer', $activity)->getOption('select_target_table')));
        $this->assertSame(strval(CustomTable::getEloquent('sales_deal')->id), strval(CustomColumn::getEloquent('deal', $activity)->getOption('select_target_table')));

        // the kanban of the deals by stage, with the sums of the expected amounts
        $kanban = CustomView::query()->withoutGlobalScopes()->where('suuid', static::KANBAN)->firstOrFail();
        $deal = CustomTable::getEloquent('sales_deal');
        $this->assertSame(ViewKindType::KANBAN, strval($kanban->view_kind_type));
        $this->assertSame(strval(CustomColumn::getEloquent('stage', $deal)->id), strval($kanban->getOption('kanban_group_column_id')));
        $this->assertSame(strval(CustomColumn::getEloquent('expected_amount', $deal)->id), strval($kanban->getOption('kanban_sum_column_id')));

        // the dashboard: the chart of the month, the deals by owner, the activities, the quotes and contracts near their end
        $dashboard = Dashboard::query()->where('dashboard_name', static::DASHBOARD)->firstOrFail();
        $boxes = $dashboard->dashboard_boxes()->get();
        $this->assertCount(5, $boxes);
        $chart = $boxes->firstWhere('dashboard_box_type', 'chart');
        $this->assertNotNull($chart);
        $this->assertNotEmpty($chart->getOption('chart_axisx'));
        $this->assertNotEmpty($chart->getOption('chart_axisy'));
        foreach ($boxes as $box) {
            $this->assertNotEmpty($box->getOption('target_view_id'), strval($box->dashboard_box_view_name));
        }

        // the menu, the notice, the role group
        $parent = Menu::query()->where('menu_name', 'sales')->where('menu_type', 'parent_node')->firstOrFail();
        $this->assertSame(12, Menu::query()->where('parent_id', $parent->id)->count(), 'the 11 of 7.3.0 and the invoice schedules');
        $this->assertTheDashboardIsTheFirstItemOfTheMenu();
        $notify = Notify::query()->where('suuid', static::NOTIFY)->firstOrFail();
        $this->assertSame(strval(CustomTable::getEloquent('sales_contract')->id), strval($notify->target_id));
        $group = RoleGroup::query()->where('role_group_name', 'sales_member_group')->firstOrFail();
        $this->assertSame(17, RoleGroupPermission::query()->where('role_group_id', $group->id)->count());
    }

    public function testInstallingAgainMakesNothingTwiceAndKeepsTheChanges(): void
    {
        $this->postUse(true);
        $first = $this->counts();
        $this->assertSame(17, $first['tables']);

        // what the site changes after the install
        $customer = CustomTable::getEloquent('sales_customer');
        $customer->table_view_name = 'お客さま';
        $customer->save();
        $kanban = CustomView::query()->withoutGlobalScopes()->where('suuid', static::KANBAN)->firstOrFail();
        $kanban->view_view_name = '私のかんばん';
        $kanban->save();
        $label = CustomColumnMulti::query()->where('custom_table_id', $customer->id)->firstOrFail();
        $label->priority = 9;
        $label->save();
        $notify = Notify::query()->where('suuid', static::NOTIFY)->firstOrFail();
        $settings = (array) $notify->trigger_settings;
        $settings['notify_day'] = '60';
        $notify->trigger_settings = $settings;
        $notify->save();
        $group = RoleGroup::query()->where('role_group_name', 'sales_member_group')->firstOrFail();
        $group->role_group_view_name = '営業部';
        $group->save();
        $menu = Menu::query()->where('menu_name', 'sales')->firstOrFail();
        $menu->title = '営業部のメニュー';
        $menu->save();

        // off and on again (installs again), and once more directly
        $this->postUse(false);
        $this->assertSame(17, $this->counts()['tables'], 'turning it off removes nothing');
        $this->postUse(true);
        FeaturePacks::install(Features::SALES);
        System::clearCache();

        $this->assertSame($first, $this->counts());
        $this->assertSame('お客さま', CustomTable::query()->where('table_name', 'sales_customer')->value('table_view_name'));
        $this->assertSame('私のかんばん', CustomView::query()->withoutGlobalScopes()->where('suuid', static::KANBAN)->value('view_view_name'));
        $this->assertSame(9, intval(CustomColumnMulti::query()->whereKey($label->id)->value('priority')));
        $this->assertSame('60', strval(array_get((array) Notify::query()->where('suuid', static::NOTIFY)->firstOrFail()->trigger_settings, 'notify_day')));
        $this->assertSame('営業部', RoleGroup::query()->whereKey($group->id)->value('role_group_view_name'));
        $this->assertSame('営業部のメニュー', Menu::query()->whereKey($menu->id)->value('title'));
    }

    public function testASiteThatHadThePackGetsTheTablesOfTheDocumentsOnce(): void
    {
        $documents = FeaturePacks::ADDED_TABLES[Features::SALES]['7.3.0'];
        FeaturePacks::turnOn(Features::SALES);
        // installed now: the tables of the documents came with it
        $this->assertContains('7.3.0', FeaturePacks::addedVersions(Features::SALES));
        $this->assertSame([], FeaturePacks::addNewTables(Features::SALES));

        // a site that installed the pack of 7.3.0 rc3: no table of the documents, no column that selects one
        foreach (array_reverse($documents) as $name) {
            CustomTable::getEloquent($name)?->delete();
        }
        CustomColumn::query()->where('custom_table_id', CustomTable::getEloquent('sales_quote_detail')->id)->whereIn('column_name', ['item', 'item_code', 'sort_no', 'line_type'])->get()->each->delete();
        $settings = Features::settings();
        $settings[FeaturePacks::ADDED] = [];
        System::features($settings);
        System::clearCache();
        $group = RoleGroup::query()->where('role_group_name', 'sales_member_group')->firstOrFail();
        $before = RoleGroupPermission::query()->where('role_group_id', $group->id)->count();

        // the columns first (as the migration of the columns does): the one that selects the items waits for its table
        $made = FeaturePacks::addMissingColumns(Features::SALES);
        $this->assertNotContains('sales_quote_detail.item', $made);
        $this->assertContains('sales_quote_detail.item_code', $made);

        // the migration of the documents: the tables, then the columns that select them
        $this->assertEqualsCanonicalizing($documents, FeaturePacks::addNewTables(Features::SALES));
        $this->assertSame(['sales_quote_detail.item'], FeaturePacks::addMissingColumns(Features::SALES));
        System::clearCache();
        $items = CustomTable::getEloquent('sales_item');
        $this->assertNotNull($items);
        $this->assertSame(strval($items->id), strval(CustomColumn::getEloquent('item', CustomTable::getEloquent('sales_quote_detail'))->getOption('select_target_table')));
        $invoice = CustomTable::getEloquent('sales_invoice');
        $this->assertNotNull($invoice);
        $this->assertSame(13, CustomColumn::query()->where('custom_table_id', $invoice->id)->count());
        $this->assertTrue($this->inForm('sales_invoice', 'sales_invoice_detail', 'unit_price'));
        $parent = Menu::query()->where('menu_name', 'sales')->where('menu_type', 'parent_node')->firstOrFail();
        $this->assertSame(strval($parent->id), strval(Menu::query()->where('menu_type', 'table')->where('menu_name', 'sales_invoice')->value('parent_id')));
        $this->assertSame($before + count($documents), RoleGroupPermission::query()->where('role_group_id', $group->id)->count());

        // once: nothing again, and a table the site removes later does not come back
        $this->assertSame([], FeaturePacks::addNewTables(Features::SALES));
        CustomTable::getEloquent('sales_receipt')->delete();
        System::clearCache();
        $this->assertSame([], FeaturePacks::addNewTablesOfInstalled());
        $this->assertNull(CustomTable::getEloquent('sales_receipt'));
    }

    public function testTheNumberAndTheDueDateOfADocumentSavedEmpty(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        Features::save([DocumentLayouts::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        try {
            $customer = CustomTable::getEloquent('sales_customer')->getValueModel();
            $customer->setValue(['customer_name' => '株式会社お客様', 'customer_type' => 'customer']);
            $customer->save();
            $invoice = function (array $values) use ($customer) {
                $model = CustomTable::getEloquent('sales_invoice')->getValueModel();
                $model->setValue($values + ['customer' => $customer->id, 'subject' => '保守']);
                $model->save();
                return CustomTable::getEloquent('sales_invoice')->getValueModel($model->id);
            };

            // the number of the month of the invoice date; the due date at the end of the next month
            // (compared with the number given just before: another test of the site may have
            // numbered invoices of these months already, with every feature on)
            $first = $invoice(['invoice_date' => '2026-12-05']);
            $firstNo = strval($first->getValue('invoice_no'));
            $this->assertMatchesRegularExpression('/^INV-202612-\d{4}$/', $firstNo);
            $this->assertSame('2027-01-31', substr(strval($first->getValue('due_date')), 0, 10));
            $next = intval(substr($firstNo, -4)) + 1;
            $this->assertSame(sprintf('INV-202612-%04d', $next), $invoice(['invoice_date' => '2026-12-20'])->getValue('invoice_no'), 'the next number of the month');
            $this->assertMatchesRegularExpression('/^INV-202701-\d{4}$/', strval($invoice(['invoice_date' => '2027-01-10'])->getValue('invoice_no')), 'the number of the month of the date');

            // the closing day and the payment term of the customer: 20日締め翌々月末
            $customer->setValue(['closing_day' => '20', 'payment_term' => 'next_next_month_end']);
            $customer->save();
            // (a person changes the customer in a request before: not the one kept in this one)
            System::clearRequestSession();
            $this->assertSame('2027-03-31', substr(strval($invoice(['invoice_date' => '2026-12-25'])->getValue('due_date')), 0, 10));
            $customer->setValue(['closing_day' => null, 'payment_term' => null]);
            $customer->save();
            System::clearRequestSession();

            // what a person wrote stays; saved again, the number stays
            $own = $invoice(['invoice_date' => '2026-12-05', 'invoice_no' => 'MY-1', 'due_date' => '2026-12-15']);
            $this->assertSame('MY-1', $own->getValue('invoice_no'));
            $this->assertSame('2026-12-15', substr(strval($own->getValue('due_date')), 0, 10));
            $first->setValue('subject', '保守（直した）');
            $first->save();
            $this->assertSame($firstNo, CustomTable::getEloquent('sales_invoice')->getValueModel($first->id)->getValue('invoice_no'));

            // the payment term of the issuer
            DocumentLayouts::saveIssuer(['name' => '株式会社サンプル', 'payment_term' => 'month_end']);
            $this->assertSame('2026-12-31', substr(strval($invoice(['invoice_date' => '2026-12-05'])->getValue('due_date')), 0, 10));

            // a quote: its own numbers
            $quote = CustomTable::getEloquent('sales_quote')->getValueModel();
            $quote->setValue(['quote_title' => '見積', 'customer' => $customer->id, 'quote_date' => '2026-12-01']);
            $quote->save();
            $this->assertSame('Q-202612-0001', CustomTable::getEloquent('sales_quote')->getValueModel($quote->id)->getValue('quote_no'));

            // while the documents are not used: nothing is filled
            Features::save([DocumentLayouts::FEATURE => ['enabled' => false, 'role_groups' => null]]);
            System::clearCache();
            Features::reset();
            $off = $invoice(['invoice_date' => '2026-12-05']);
            $this->assertNull($off->getValue('invoice_no'));
            $this->assertNull($off->getValue('due_date'));
        } finally {
            \DB::table('document_number_sequences')->whereIn('sequence_key', ['invoice', 'quote'])->delete();
            DocumentIssuer::query()->delete();
        }
    }

    public function testTheDocumentsOfThePack(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        Features::save([DocumentLayouts::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        try {
            $this->assertTrue(DocumentPresets::salesPackWithoutDrafts());
            // the button of the page of the layouts
            $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
            $this->assertStringContainsString('id="document-layout-sales-pack"', strval($this->get(admin_url('document_layout'))->getContent()));
            $this->post(admin_urls('document_layout', 'sales_pack'))->assertRedirect(admin_url('document_layout'));
            $layouts = DocumentLayout::query()->get();
            $this->assertCount(5, $layouts);
            $this->assertTrue($layouts->every(fn ($layout) => $layout->status === DocumentLayout::STATUS_DRAFT));
            $this->assertFalse(DocumentPresets::salesPackWithoutDrafts());
            $this->assertSame([], DocumentPresets::createSalesPackDrafts());

            // an invoice of the pack: the lines with the quantity, the unit and the unit price
            DocumentLayouts::saveIssuer(['name' => '株式会社サンプル', 'address' => '東京都', 'registration_number' => 'T1234567890123', 'bank_account' => 'テスト銀行']);
            $customer = CustomTable::getEloquent('sales_customer')->getValueModel();
            $customer->setValue(['customer_name' => '株式会社お客様', 'customer_type' => 'customer', 'address' => '大阪府']);
            $customer->save();
            $invoice = CustomTable::getEloquent('sales_invoice')->getValueModel();
            $invoice->setValue(['customer' => $customer->id, 'invoice_date' => '2026-12-05', 'subject' => '保守', 'note' => 'よろしくお願いします']);
            $invoice->save();
            foreach ([['保守', 1, '式', 50000, 10], ['お弁当', 3, '個', 1080, 8]] as $i => [$name, $quantity, $unit, $price, $rate]) {
                $line = CustomTable::getEloquent('sales_invoice_detail')->getValueModel();
                $line->parent_id = $invoice->id;
                $line->parent_type = 'sales_invoice';
                $line->setValue(['sort_no' => $i + 1, 'item_name' => $name, 'quantity' => $quantity, 'unit' => $unit, 'unit_price' => $price, 'amount' => $quantity * $price, 'tax_rate' => $rate]);
                $line->save();
            }
            $layout = DocumentLayout::query()->where('custom_table_id', CustomTable::getEloquent('sales_invoice')->id)->firstOrFail();
            $layout = DocumentLayouts::activate($layout, \Exment::user());
            $record = CustomTable::getEloquent('sales_invoice')->getValueModel($invoice->id);
            $html = DocumentPrinter::html($layout, $record);
            $this->assertMatchesRegularExpression('/^INV-202612-\d{4}$/', strval($record->getValue('invoice_no')));
            foreach ([exmtrans('document_layout.presets.line.quantity'), exmtrans('document_layout.presets.line.unit'), exmtrans('document_layout.presets.line.unit_price'),
                // the number given to this invoice (others of the month may come before it)
                '株式会社お客様', '大阪府', strval($record->getValue('invoice_no')), '2027年1月31日', '¥50,000', '¥3,240', '¥5,259', '¥58,499', 'よろしくお願いします', 'テスト銀行'] as $text) {
                $this->assertStringContainsString($text, $html);
            }
            $this->assertStringStartsWith('%PDF-', DocumentPrinter::pdf($layout, $record)->content);

            // the summary of the mail and of the page where it is received: the amounts of the PDF
            $summary = DocumentPrinter::summary($layout, $record);
            $values = array_column($summary['rows'], 'value');
            foreach (['¥58,499', '¥53,240', '¥5,259'] as $amount) {
                $this->assertContains($amount, $values, $amount);
                $this->assertStringContainsString($amount, $html);
            }
        } finally {
            DocumentLayout::query()->delete();
            DocumentIssuer::query()->delete();
            \DB::table('document_number_sequences')->where('sequence_key', 'invoice')->delete();
        }
    }

    public function testTheDueDates(): void
    {
        $date = fn (string $day) => \Carbon\Carbon::parse($day);
        $this->assertSame('2027-02-28', DocumentAutoValues::dueDate($date('2027-01-31'), 'next_month_end')->format('Y-m-d'));
        $this->assertSame('2027-03-31', DocumentAutoValues::dueDate($date('2027-01-31'), 'next_next_month_end')->format('Y-m-d'));
        $this->assertSame('2027-01-31', DocumentAutoValues::dueDate($date('2027-01-05'), 'month_end')->format('Y-m-d'));
        $this->assertSame('2027-03-02', DocumentAutoValues::dueDate($date('2027-01-31'), 'days_30')->format('Y-m-d'));
        $this->assertSame('2027-02-28', DocumentAutoValues::dueDate($date('2027-01-31'), 'unknown')->format('Y-m-d'));
        // the closing day of the customer: 20日締め翌月末払い
        $this->assertSame('2027-01-31', DocumentAutoValues::dueDate($date('2026-12-20'), 'next_month_end', '20')->format('Y-m-d'));
        $this->assertSame('2027-02-28', DocumentAutoValues::dueDate($date('2026-12-21'), 'next_month_end', '20')->format('Y-m-d'));
        $this->assertSame('2027-01-20', DocumentAutoValues::closingDate($date('2026-12-21'), '20')->format('Y-m-d'));
        $this->assertSame('2026-12-31', DocumentAutoValues::closingDate($date('2026-12-21'), 'end')->format('Y-m-d'));
        $this->assertSame(499, DocumentAutoValues::multiply('1.50', '333'));
        $this->assertSame(-1000, DocumentAutoValues::multiply(1, -1000));
    }

    public function testTheOldFormulaOfTheTotalIsRemovedUnlessTheSiteChangedIt(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $total = fn () => CustomColumn::query()->where('custom_table_id', CustomTable::getEloquent('sales_quote')->id)->where('column_name', 'total')->firstOrFail();
        // a site of the 7.3.0 rc3 pack: the formula of the pack
        $column = $total();
        $column->setOption('calc_formula', FeaturePacks::OLD_FORMULAS['sales_quote.total']);
        $column->save();
        System::clearCache();
        $this->assertSame(['sales_quote.total'], FeaturePacks::removeOldFormulas());
        System::clearRequestSession();
        $this->assertNull($total()->getOption('calc_formula'));
        $this->assertSame([], FeaturePacks::removeOldFormulas());
        $this->assertSame([], FeaturePacks::notices());

        // a formula the site changed stays
        $column = $total();
        $column->setOption('calc_formula', '${sum:sales_quote_detail.amount} * 2');
        $column->save();
        System::clearCache();
        $this->assertSame([], FeaturePacks::removeOldFormulas());
        System::clearRequestSession();
        $this->assertSame('${sum:sales_quote_detail.amount} * 2', $total()->getOption('calc_formula'));
        // and the system administrators are told (the dashboard), until they close it
        $this->assertSame(['formula:sales_quote.total'], FeaturePacks::notices());
        $this->post(admin_url('feature/notices_known'), [], ['X-Requested-With' => 'XMLHttpRequest'])->assertStatus(200);
        $this->assertSame([], FeaturePacks::notices());
    }

    public function testASiteWithoutThePackGetsNoTable(): void
    {
        $this->assertSame([], FeaturePacks::addNewTablesOfInstalled());
        $this->assertNull(CustomTable::getEloquent('sales_invoice'));
    }

    public function testAMissingTableIsMadeAgainAndTheRoleGroupThereGetsItsPermission(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $group = RoleGroup::query()->where('role_group_name', 'sales_member_group')->firstOrFail();
        CustomTable::getEloquent('sales_activity')->delete();
        RoleGroupPermission::query()->where('role_group_id', $group->id)->whereNotIn('role_group_target_id', CustomTable::query()->pluck('id'))->delete();
        System::clearCache();
        $this->assertSame(16, RoleGroupPermission::query()->where('role_group_id', $group->id)->count());

        FeaturePacks::install(Features::SALES);
        System::clearCache();

        $activity = CustomTable::getEloquent('sales_activity');
        $this->assertNotNull($activity);
        $this->assertTrue(RoleGroupPermission::query()->where('role_group_id', $group->id)->where('role_group_target_id', $activity->id)->exists());
        $this->assertSame(1, RoleGroup::query()->where('role_group_name', 'sales_member_group')->count());
    }

    public function testTheInitializeScreenAsksAndItsCheckboxInstalls(): void
    {
        $options = (new InitializeForm())->featurePackOptions();
        $this->assertArrayHasKey(Features::SALES, $options);
        $this->assertSame(exmtrans('feature.pack_install_question', ['name' => Features::label(Features::SALES)]), $options[Features::SALES]);

        System::initialized(0);
        System::clearCache();
        try {
            $html = (string) $this->get(admin_url('initialize'))->assertOk()->getContent();
            $this->assertStringContainsString('name="feature_packs[]"', $html);
            $this->assertStringContainsString(e($options[Features::SALES]), $html);
            // the header of the section and the label of the checkbox are not the same words
            $this->assertNotSame(exmtrans('feature.pack_install_header'), exmtrans('feature.pack_install_label'));
            $this->assertStringContainsString(e(exmtrans('feature.pack_install_label')), $html);
        } finally {
            System::initialized(1);
            System::clearCache();
        }

        // the post of the form (after the administrator is saved) installs what is checked
        $this->assertSame([], FeaturePacks::installChosen(['', 'not_a_feature', Features::SALES]));
        System::clearCache();
        Features::reset();
        $this->assertTrue(Features::enabled(Features::SALES));
        $this->assertSame(17, $this->counts()['tables']);
        $this->assertSame(1, $this->counts()['dashboards']);
    }

    /**
     * The first item of the menu "営業・顧客" is the link to the sales dashboard, named in the 7 languages.
     */
    protected function assertTheDashboardIsTheFirstItemOfTheMenu(): Menu
    {
        $parent = Menu::query()->where('menu_name', 'sales')->where('menu_type', 'parent_node')->firstOrFail();
        $items = Menu::query()->where('menu_name', 'sales_dashboard')->get();
        $this->assertCount(1, $items);
        $item = $items->first();
        $this->assertSame('custom', strval($item->menu_type));
        $this->assertSame(intval($parent->id), intval($item->parent_id));
        // as the menu shows them (Menu::getAllNodesFromDatabase): order 0 last, then the order, then the id
        $first = Menu::query()->where('parent_id', $parent->id)->get()->sortBy(function ($menu) {
            return sprintf('%d-%010d-%010d', intval($menu->order) === 0 ? 1 : 0, intval($menu->order), intval($menu->id));
        })->first();
        $this->assertNotNull($first);
        $this->assertGreaterThan(0, intval($item->order), 'order 0 comes last');
        $this->assertSame(intval($item->id), intval($first->id), 'the first item of the menu');
        $dashboard = Dashboard::query()->where('dashboard_name', static::DASHBOARD)->firstOrFail();
        $this->assertSame('?dashboard=' . $dashboard->suuid, strval($item->uri));
        $options = is_array($item->options) ? $item->options : (array) json_decode(strval($item->options), true);
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
            $this->assertNotEmpty(array_get($options, 'name_locale_' . $locale), $locale);
        }
        $this->assertSame('営業のダッシュボード', array_get($options, 'name_locale_ja'));
        $this->assertSame('Sales dashboard', array_get($options, 'name_locale_en'));
        return $item;
    }

    public function testTheMenuLinksToTheDashboardOnceAndAddsItToAMenuThatLacksIt(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $item = $this->assertTheDashboardIsTheFirstItemOfTheMenu();
        $parentId = intval($item->parent_id);

        // again: not twice, and as the site left it
        $item->title = '私のダッシュボード';
        $item->save();
        FeaturePacks::install(Features::SALES);
        System::clearCache();
        $this->assertSame('私のダッシュボード', $this->assertTheDashboardIsTheFirstItemOfTheMenu()->title);

        // a menu "営業・顧客" without the link (as made before it): the link is added to it, first
        Menu::query()->where('menu_name', 'sales_dashboard')->delete();
        // the orders of a menu made by the template page before (from 1)
        $old = Menu::query()->where('parent_id', $parentId)->orderBy('order')->orderBy('id')->pluck('menu_name')->all();
        foreach ($old as $index => $name) {
            Menu::query()->where('parent_id', $parentId)->where('menu_name', $name)->update(['order' => $index + 1]);
        }
        $children = Menu::query()->where('parent_id', $parentId)->count();
        FeaturePacks::install(Features::SALES);
        System::clearCache();
        $this->assertSame($parentId, intval($this->assertTheDashboardIsTheFirstItemOfTheMenu()->parent_id));
        $this->assertSame($children + 1, Menu::query()->where('parent_id', $parentId)->count());
        $this->assertSame(1, Menu::query()->where('menu_name', 'sales')->count());
        // the others keep their order among them
        $this->assertSame($old, Menu::query()->where('parent_id', $parentId)->where('menu_name', '<>', 'sales_dashboard')->orderBy('order')->orderBy('id')->pluck('menu_name')->all());

        // the link opens the sales dashboard
        $this->login();
        $menu = Menu::query()->where('menu_name', 'sales_dashboard')->firstOrFail();
        $html = (string) $this->get(admin_url(strval($menu->uri)))->assertOk()->getContent();
        $dashboard = Dashboard::query()->where('dashboard_name', static::DASHBOARD)->firstOrFail();
        foreach ($dashboard->dashboard_boxes()->get() as $box) {
            $this->assertStringContainsString(e(strval($box->dashboard_box_view_name)), $html);
        }
    }

    /**
     * An install that stopped on the way: a dashboard without a box, views without parts. The next
     * install makes the missing parts; a view the site changed (a column taken out) stays so.
     */
    public function testARetryMakesTheMissingPartsOfTheViewsAndTheDashboard(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $dashboard = Dashboard::query()->where('dashboard_name', static::DASHBOARD)->firstOrFail();
        $view = function (string $suuid): CustomView {
            return CustomView::query()->withoutGlobalScopes()->where('suuid', $suuid)->firstOrFail();
        };
        $kanbanColumns = $view(static::KANBAN)->custom_view_columns()->count();
        $monthlySummaries = $view(static::MONTHLY)->custom_view_summaries()->count();
        $monthlySorts = $view(static::MONTHLY)->custom_view_sorts()->count();
        $activityColumns = $view(static::ACTIVITIES)->custom_view_columns()->count();
        $this->assertGreaterThan(1, $kanbanColumns);
        $this->assertGreaterThan(0, $monthlySummaries);
        $this->assertGreaterThan(0, $monthlySorts);

        // stopped on the way
        $dashboard->dashboard_boxes()->where('row_no', 2)->where('column_no', 1)->delete();
        $view(static::KANBAN)->custom_view_columns()->delete();
        $view(static::MONTHLY)->custom_view_summaries()->delete();
        $view(static::MONTHLY)->custom_view_sorts()->delete();
        // changed by the site: one column taken out of a view
        $view(static::ACTIVITIES)->custom_view_columns()->orderByDesc('order')->firstOrFail()->delete();
        $this->assertSame(4, $dashboard->dashboard_boxes()->count());

        FeaturePacks::install(Features::SALES);
        System::clearCache();

        $this->assertSame(5, $dashboard->dashboard_boxes()->count());
        $box = $dashboard->dashboard_boxes()->where('row_no', 2)->where('column_no', 1)->firstOrFail();
        $this->assertSame(strval($view(static::ACTIVITIES)->id), strval($box->getOption('target_view_id')));
        $this->assertSame($kanbanColumns, $view(static::KANBAN)->custom_view_columns()->count());
        $this->assertSame($monthlySummaries, $view(static::MONTHLY)->custom_view_summaries()->count());
        $this->assertSame($monthlySorts, $view(static::MONTHLY)->custom_view_sorts()->count());
        $this->assertSame($activityColumns - 1, $view(static::ACTIVITIES)->custom_view_columns()->count(), 'the change of the site stays');

        // and again: nothing twice
        FeaturePacks::install(Features::SALES);
        System::clearCache();
        $this->assertSame(5, $dashboard->dashboard_boxes()->count());
        $this->assertSame($kanbanColumns, $view(static::KANBAN)->custom_view_columns()->count());
        $this->assertSame($monthlySummaries, $view(static::MONTHLY)->custom_view_summaries()->count());
    }

    /**
     * The row on with its pack not all there (an install stopped by a timeout, or the row turned on
     * without the install): saving Feature management installs what is missing.
     */
    public function testSavingInstallsWhenTheRowIsOnAndThePackIsNotAllThere(): void
    {
        // on, without the install
        Features::save([Features::SALES => ['enabled' => true, 'role_groups' => null, 'menu' => true]]);
        System::clearCache();
        Features::reset();
        $this->assertTrue(FeaturePacks::incomplete(Features::SALES));
        $html = (string) $this->get(admin_url('feature'))->assertOk()->getContent();
        $this->assertStringContainsString(e(exmtrans('feature.pack_incomplete')), $html);

        $this->postUse(true);
        $this->assertFalse(FeaturePacks::incomplete(Features::SALES));
        $this->assertSame(17, $this->counts()['tables']);
        $this->assertSame(1, $this->counts()['dashboards']);
        $html = (string) $this->get(admin_url('feature'))->assertOk()->getContent();
        $this->assertStringNotContainsString(e(exmtrans('feature.pack_incomplete')), $html);

        $this->assertNotNull(FeaturePacks::installedAt(Features::SALES), 'the mark of a finished install');

        // installed: a table and the dashboard the site removes do not come back by a save
        CustomTable::getEloquent('sales_activity')->delete();
        Dashboard::query()->where('dashboard_name', static::DASHBOARD)->get()->each(function ($dashboard) {
            $dashboard->dashboard_boxes()->delete();
            $dashboard->delete();
        });
        System::clearCache();
        $this->assertFalse(FeaturePacks::incomplete(Features::SALES));
        $this->postUse(true);
        $this->assertNull(CustomTable::getEloquent('sales_activity'));
        $this->assertSame(0, $this->counts()['dashboards']);

        // an install that stopped on the way (no mark): the next save makes what is missing
        $this->forgetMark();
        $this->assertTrue(FeaturePacks::incomplete(Features::SALES));
        $this->postUse(true);
        $this->assertNotNull(CustomTable::getEloquent('sales_activity'));
        $this->assertSame(1, $this->counts()['dashboards']);
        $this->assertNotNull(FeaturePacks::installedAt(Features::SALES));
        $this->assertFalse(FeaturePacks::incomplete(Features::SALES));

        // all there: a save does not install again (a view the site removed stays removed)
        CustomView::query()->withoutGlobalScopes()->where('suuid', static::KANBAN)->get()->each(function ($view) {
            $view->deletingChildren();
            $view->delete();
        });
        $this->postUse(true);
        $this->assertFalse(CustomView::query()->withoutGlobalScopes()->where('suuid', static::KANBAN)->exists());
    }

    /**
     * The setting without the mark of the finished install (as before an install finished).
     */
    protected function forgetMark(): void
    {
        $settings = Features::settings();
        unset($settings[FeaturePacks::INSTALLED]);
        System::features($settings);
        System::clearCache();
        Features::reset();
        $this->assertNull(FeaturePacks::installedAt(Features::SALES));
    }

    /**
     * A site that installed the pack before the mark existed: all is there, so it is marked and
     * does not install again (what it removes later stays removed).
     */
    public function testASiteInstalledBeforeTheMarkIsMarked(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $this->forgetMark();
        $this->assertFalse(FeaturePacks::incomplete(Features::SALES));
        $this->assertNotNull(FeaturePacks::installedAt(Features::SALES));

        CustomTable::getEloquent('sales_activity')->delete();
        System::clearCache();
        $this->postUse(true);
        $this->assertNull(CustomTable::getEloquent('sales_activity'));
    }

    /**
     * The install of a feature that is on (its pack not all there) fails: the feature stays on
     * for its users. One turned on now goes back to off.
     */
    public function testAFailedRepairKeepsTheFeatureOn(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $this->forgetMark();
        CustomTable::getEloquent('sales_activity')->delete();
        System::clearCache();
        $this->assertTrue(FeaturePacks::incomplete(Features::SALES));

        $this->app->bind(\Exceedone\Exment\Services\TemplateImportExport\TemplateImporter::class, function () {
            return new class () extends \Exceedone\Exment\Services\TemplateImportExport\TemplateImporter {
                // @phpstan-ignore-next-line
                public function import($json, $system_flg = false, $is_update = false, $fromExcel = false)
                {
                    throw new \RuntimeException('the import fails (test)');
                }
            };
        });
        try {
            $this->post(admin_url('feature'), ['features' => [Features::SALES => ['present' => '1', 'all' => '1', 'menu' => '1', 'enabled' => '1']], 'complete' => '1'])
                ->assertRedirect(admin_url('feature'));
            System::clearCache();
            Features::reset();
            $this->assertTrue(Features::enabled(Features::SALES), 'already on: stays on');
            $this->assertNull(FeaturePacks::installedAt(Features::SALES));

            // turned on now: off again
            $this->postUse(false);
            $this->post(admin_url('feature'), ['features' => [Features::SALES => ['present' => '1', 'all' => '1', 'menu' => '1', 'enabled' => '1']], 'complete' => '1'])
                ->assertRedirect(admin_url('feature'));
            System::clearCache();
            Features::reset();
            $this->assertFalse(Features::enabled(Features::SALES), 'turned on now: off again');
        } finally {
            $this->app->offsetUnset(\Exceedone\Exment\Services\TemplateImportExport\TemplateImporter::class);
        }
    }

    /**
     * The dashboard made again (a new suuid): the link of the menu follows it.
     */
    public function testTheLinkOfTheMenuFollowsTheDashboardMadeAgain(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $before = Dashboard::query()->where('dashboard_name', static::DASHBOARD)->firstOrFail();
        $before->dashboard_boxes()->delete();
        $before->delete();
        FeaturePacks::install(Features::SALES);
        System::clearCache();

        $after = Dashboard::query()->where('dashboard_name', static::DASHBOARD)->firstOrFail();
        $this->assertNotSame(strval($before->suuid), strval($after->suuid));
        $this->assertSame('?dashboard=' . $after->suuid, strval(Menu::query()->where('menu_name', 'sales_dashboard')->value('uri')));
        $this->assertSame(1, Menu::query()->where('menu_name', 'sales_dashboard')->count());

        // a link the site changed to something else stays
        Menu::query()->where('menu_name', 'sales_dashboard')->update(['uri' => 'data/sales_deal']);
        FeaturePacks::install(Features::SALES);
        $this->assertSame('data/sales_deal', strval(Menu::query()->where('menu_name', 'sales_dashboard')->value('uri')));
    }

    /**
     * The columns of 7.3.1 (the date a deal was won, the next action, the status of an activity,
     * the tax rate of a quote line...): a new install has them, with their forms.
     */
    public function testANewInstallHasTheColumnsOf731(): void
    {
        FeaturePacks::turnOn(Features::SALES);

        foreach (static::COLUMNS_731 as $name => $type) {
            [$table, $column] = explode('.', strval($name));
            $this->assertSame($type, CustomColumn::getEloquent($column, CustomTable::getEloquent($table))?->column_type, $name);
        }
        $activity = CustomTable::getEloquent('sales_activity');
        $this->assertSame(strval(CustomTable::getEloquent('sales_customer_contact')->id), strval(CustomColumn::getEloquent('contact', $activity)->getOption('select_target_table')));
        $this->assertSame('done', strval(CustomColumn::getEloquent('status', $activity)->getOption('default')));
        $this->assertSame('10', strval(CustomColumn::getEloquent('tax_rate', CustomTable::getEloquent('sales_quote_detail'))->getOption('default')));

        // the form of the customers has the source, the lines of the quote have the tax rate
        $this->assertTrue($this->inForm('sales_customer', 'sales_customer', 'source'));
        $this->assertTrue($this->inForm('sales_quote', 'sales_quote_detail', 'tax_rate'));
        $this->assertSame([], FeaturePacks::addMissingColumns(Features::SALES), 'nothing is missing');
    }

    /**
     * A site that installed the pack of 7.3.0 (without the columns of 7.3.1): the update adds the
     * missing columns and puts them in the forms; a column the site has under the same name and
     * what the site changed stay; once more makes nothing.
     */
    /**
     * A sales pack of an older form while the feature is off (put in by a template, or by an older
     * version): nothing adds the missing columns by itself, the feature management and the page of
     * the document layouts say that turning it on adds them.
     */
    public function testANewLayoutOfATableOfThePackHasItsColumnsChosen(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        Features::save([\Exceedone\Exment\Services\Document\DocumentLayouts::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        System::clearCache();
        Features::reset();
        $this->be(\Exceedone\Exment\Model\LoginUser::findOrFail(\Exceedone\Exment\Tests\TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $html = strval($this->get(admin_urls('document_layout', 'create') . '?table=sales_quote')->assertOk()->getContent());
        $this->flushHeaders();
        $selected = function (string $id) use ($html): ?string {
            if (preg_match('#<select name="[^"]*" id="' . preg_quote($id, '#') . '"[^>]*>(.*?)</select>#s', $html, $m) !== 1) {
                return null;
            }
            return preg_match('#<option value="([^"]*)" selected>#', $m[1], $o) === 1 ? $o[1] : '';
        };
        // the kind of the table, and the columns of the same names
        $this->assertSame('quote', $selected('preset-kind'));
        $this->assertSame('quote_no', $selected('preset-number'));
        $this->assertSame('quote_date', $selected('preset-date'));
        $this->assertSame('sales_quote_detail', $selected('preset-lines'));
        $this->assertSame('sales_quote_detail:item_name', $selected('preset-line_name'));
        $this->assertSame('sales_quote_detail:tax_rate', $selected('preset-line_rate'));
        // a part the quote has not: empty
        $this->assertSame('', $selected('preset-due_date'));
    }

    public function testAnOlderPackIsTold(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $this->assertFalse(FeaturePacks::outdated(Features::SALES), 'on: the install adds what is missing');
        $this->removeColumn('sales_quote_detail', 'tax_rate');
        FeaturePacks::turnOff(Features::SALES);
        System::clearCache();
        Features::reset();
        $this->assertTrue(FeaturePacks::outdated(Features::SALES));
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $this->get(admin_url('feature'))->assertOk()->assertSee(strval(exmtrans('feature.pack_outdated')), false);
        Features::save([\Exceedone\Exment\Services\Document\DocumentLayouts::FEATURE => ['enabled' => true, 'role_groups' => null]]);
        Features::reset();
        $this->get(admin_url('document_layout'))->assertOk()->assertSee('document-layout-pack-outdated', false);
        $this->flushHeaders();
        // nothing added by itself
        $this->assertNull(CustomColumn::getEloquent('tax_rate', CustomTable::getEloquent('sales_quote_detail')));
        // a site without the pack: nothing to say
        Features::save([\Exceedone\Exment\Services\Document\DocumentLayouts::FEATURE => ['enabled' => false, 'role_groups' => null]]);
    }

    public function testTheUpdateAddsOnlyTheMissingColumns(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        // as 7.3.0 made it
        foreach (array_keys(static::COLUMNS_731) as $name) {
            [$table, $column] = explode('.', strval($name));
            $this->removeColumn($table, $column);
        }
        System::clearCache();
        $this->assertFalse($this->inForm('sales_quote', 'sales_quote_detail', 'tax_rate'));

        // what the site has: its own column won_date (text), a changed column of the pack
        $deal = CustomTable::getEloquent('sales_deal');
        $own = new CustomColumn();
        $own->custom_table_id = $deal->id;
        $own->column_name = 'won_date';
        $own->column_view_name = '受注の日（自分で作った）';
        $own->column_type = 'text';
        $own->save();
        $stage = CustomColumn::getEloquent('stage', $deal);
        $stage->column_view_name = '私たちの段階';
        $stage->save();
        System::clearCache();
        $counts = $this->counts();

        $made = FeaturePacks::addMissingColumnsOfInstalled();
        System::clearCache();

        $expected = array_values(array_diff(array_keys(static::COLUMNS_731), ['sales_deal.won_date']));
        $this->assertEqualsCanonicalizing($expected, $made);
        foreach (static::COLUMNS_731 as $name => $type) {
            [$table, $column] = explode('.', strval($name));
            $this->assertSame($name === 'sales_deal.won_date' ? 'text' : $type, CustomColumn::getEloquent($column, CustomTable::getEloquent($table))?->column_type, $name);
        }
        $this->assertSame(1, CustomColumn::query()->where('custom_table_id', $deal->id)->where('column_name', 'won_date')->count());
        $this->assertSame('受注の日（自分で作った）', CustomColumn::query()->whereKey($own->id)->value('column_view_name'));
        $this->assertSame('私たちの段階', CustomColumn::query()->whereKey($stage->id)->value('column_view_name'));
        $this->assertSame(strval(CustomTable::getEloquent('sales_customer_contact')->id), strval(CustomColumn::getEloquent('contact', CustomTable::getEloquent('sales_activity'))->getOption('select_target_table')));
        $this->assertTrue($this->inForm('sales_customer', 'sales_customer', 'source'));
        $this->assertTrue($this->inForm('sales_quote', 'sales_quote_detail', 'tax_rate'));
        // an added column has its names in the other languages of the pack, as an install gives them
        $rate = CustomColumn::getEloquent('tax_rate', CustomTable::getEloquent('sales_quote_detail'));
        $this->assertSame('Tax rate', $rate->getOption(\Exceedone\Exment\Services\NameLocales::key('en')), 'en');
        $this->assertSame('Thuế suất', $rate->getOption(\Exceedone\Exment\Services\NameLocales::key('vi')), 'vi');

        // only the columns are new: the tables, the views, the dashboard and the rest are as they were
        $after = $this->counts();
        $this->assertSame($counts['columns'] + count($expected), $after['columns']);
        unset($counts['columns'], $after['columns']);
        $this->assertSame($counts, $after);

        // once more: nothing
        $formColumns = \Exceedone\Exment\Model\CustomFormColumn::query()->count();
        $this->assertSame([], FeaturePacks::addMissingColumnsOfInstalled());
        $this->assertSame($formColumns, \Exceedone\Exment\Model\CustomFormColumn::query()->count());
    }

    /**
     * The update on a site without the pack makes nothing (not even a table).
     */
    public function testTheUpdateWithoutThePackMakesNothing(): void
    {
        $this->assertSame([], FeaturePacks::addMissingColumnsOfInstalled());
        $this->assertSame(0, $this->counts()['tables']);
    }

    /** The columns of the pack of 7.3.1: "table.column" => type */
    protected const COLUMNS_731 = [
        'sales_customer.source' => 'select_valtext',
        'sales_deal.won_date' => 'date',
        'sales_deal.lost_reason' => 'select_valtext',
        'sales_deal.next_action_date' => 'date',
        'sales_deal.source' => 'select_valtext',
        'sales_quote_detail.tax_rate' => 'select_valtext',
        'sales_activity.status' => 'select_valtext',
        'sales_activity.contact' => 'select_table',
    ];

    /**
     * Whether the form of a table has a column in its block of a table (the table itself, or its lines).
     */
    protected function inForm(string $formTable, string $blockTable, string $column): bool
    {
        $form = \Exceedone\Exment\Model\CustomForm::query()->where('custom_table_id', CustomTable::getEloquent($formTable)->id)->orderByDesc('default_flg')->orderBy('id')->first();
        if (!isset($form)) {
            return false;
        }
        $block = \Exceedone\Exment\Model\CustomFormBlock::query()->where('custom_form_id', $form->id)->where('form_block_target_table_id', CustomTable::getEloquent($blockTable)->id)->first();
        $target = CustomColumn::getEloquent($column, CustomTable::getEloquent($blockTable));
        return isset($block, $target) && \Exceedone\Exment\Model\CustomFormColumn::query()->where('custom_form_block_id', $block->id)
            ->where('form_column_type', \Exceedone\Exment\Enums\FormColumnType::COLUMN)->where('form_column_target_id', $target->id)->exists();
    }

    /**
     * A column of the pack taken out, with its place in the forms (as a site of 7.3.0 has it).
     */
    protected function removeColumn(string $table, string $column): void
    {
        $model = CustomColumn::getEloquent($column, CustomTable::getEloquent($table));
        if (!isset($model)) {
            return;
        }
        \Exceedone\Exment\Model\CustomFormColumn::query()->where('form_column_type', \Exceedone\Exment\Enums\FormColumnType::COLUMN)->where('form_column_target_id', $model->id)->delete();
        $model->delete();
        System::clearCache();
    }

    public function testTheKanbanAndTheDashboardRender(): void
    {
        FeaturePacks::turnOn(Features::SALES);
        $customer = CustomTable::getEloquent('sales_customer')->getValueModel();
        $customer->setValue(['customer_name' => 'ACME 商事', 'customer_type' => 'customer'])->save();
        foreach ([['提案の案件', 'proposal', 300000], ['見積の案件', 'quote', 200000], ['もう 1 つの提案', 'proposal', 100000]] as [$name, $stage, $amount]) {
            CustomTable::getEloquent('sales_deal')->getValueModel()->setValue([
                'deal_name' => $name, 'customer' => $customer->id, 'stage' => $stage,
                'expected_amount' => $amount, 'expected_date' => now()->format('Y-m-d'),
            ])->save();
        }
        $this->login();

        $kanban = (string) $this->get(admin_url('data/sales_deal') . '?view=' . static::KANBAN)->assertOk()->getContent();
        $this->assertStringContainsString('提案の案件', $kanban);
        $this->assertStringContainsString('"sum_column":"expected_amount"', $kanban);

        $dashboard = Dashboard::query()->where('dashboard_name', static::DASHBOARD)->firstOrFail();
        $home = (string) $this->get(admin_url('') . '?dashboard=' . $dashboard->suuid)->assertOk()->getContent();
        foreach ($dashboard->dashboard_boxes()->get() as $box) {
            $this->assertStringContainsString(e(strval($box->dashboard_box_view_name)), $home);
        }
    }
}
