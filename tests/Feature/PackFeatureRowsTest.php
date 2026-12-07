<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;

/**
 * The packs that were templates only (assets, HR, requests, contracts) are rows of Feature
 * management, as sales: off at first; a site that read the template before sees that its pack
 * lacks what the version of now has, and turning the row on adds only that (nothing twice).
 * Tables and columns are made outside a transaction: the test puts the features back itself.
 */
class PackFeatureRowsTest extends FeatureTestBase
{
    /** @var mixed the features as they were */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->features = System::features();
        config(['exment.features_locked' => '']);
        Features::reset();
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        System::features($this->features);
        System::clearCache();
        Features::reset();
        parent::tearDown();
    }

    protected function template(string $name, string $table): CustomTable
    {
        if (!CustomTable::getEloquent($table)) {
            (new TemplateImporter())->importTemplate([json_encode(['template_type' => 'local', 'template_name' => $name])]);
            System::clearCache();
        }
        $found = CustomTable::getEloquent($table);
        $this->assertInstanceOf(CustomTable::class, $found);
        return $found;
    }

    public function testTheRowsAreThereAndOffAtFirst(): void
    {
        foreach ([Features::ASSET => 'asset_pack', Features::HR => 'hr_pack', Features::REQUEST => 'request_pack', Features::CONTRACT => 'contract_pack'] as $key => $pack) {
            $this->assertTrue(Features::exists($key), $key);
            $this->assertSame($pack, Features::pack($key));
            $this->assertContains($key, FeaturePacks::keys());
            $this->assertFalse(Features::enabled($key), $key);
            $this->assertNotSame('exment::exment.feature.features.' . $key, exmtrans('feature.features.' . $key), 'a label');
        }
    }

    /**
     * The pack is read in the language of the site (APP_LOCALE), not of the page or the command
     * line: the same names whoever turns it on, from wherever. The language of the page is kept.
     */
    public function testThePackInTheLanguageOfTheSite(): void
    {
        $site = config('exment.locale');
        $page = app()->getLocale();
        $names = function (string $key): array {
            $config = FeaturePacks::config($key);
            return [
                'menu' => strval($config['admin_menu'][0]['title'] ?? ''),
                'role' => strval(($config['role_groups'] ?? $config['roles'] ?? [])[0]['role_group_view_name'] ?? ''),
            ];
        };
        try {
            config(['exment.locale' => 'ja']);
            app()->setLocale('en');
            $this->assertSame('資産管理', $names(Features::ASSET)['menu'], 'the site in Japanese, the page in English');
            $this->assertSame('en', app()->getLocale(), 'the language of the page is kept');

            config(['exment.locale' => 'en']);
            app()->setLocale('ja');
            $english = $names(Features::ASSET);
            $this->assertNotSame('資産管理', $english['menu'], 'the site in English, the page in Japanese');
            $this->assertNotSame('', $english['menu']);
            $this->assertSame('ja', app()->getLocale());
        } finally {
            config(['exment.locale' => $site]);
            app()->setLocale($page);
        }
    }

    /** A site that read the HR template before 7.4: the pack lacks a column; turning the row on adds it. */
    public function testTurningTheRowOnAddsWhatTheTemplateSiteLacks(): void
    {
        $table = $this->template('hr_pack', 'hr_employee');
        CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', 'qualification')->get()->each(fn ($column) => $column->delete());
        System::clearCache();
        $this->assertTrue(FeaturePacks::outdated(Features::HR), 'Feature management tells the pack is not up to date');
        // what turning it on adds, by the names of the page; the version of the pack
        $changes = FeaturePacks::pendingChanges(Features::HR);
        $this->assertSame([], $changes['tables']);
        $this->assertSame(['資格'], array_values($changes['columns'])[0] ?? null);
        $this->assertSame('7.4.0', FeaturePacks::version(Features::HR));
        $this->get(admin_url('feature'))->assertOk()->assertSee(exmtrans('feature.pack_changes_columns', ['table' => array_keys($changes['columns'])[0], 'columns' => '資格']));
        $groups = RoleGroup::query()->where('role_group_name', 'hr_admin_group')->count();
        $menus = Menu::query()->where('menu_name', 'hr')->count();

        FeaturePacks::turnOn(Features::HR);
        System::clearCache();

        $this->assertNotNull(CustomColumn::getEloquent('qualification', CustomTable::getEloquent('hr_employee')), 'the column is back');
        $this->assertSame([], FeaturePacks::pendingChanges(Features::HR)['columns']);
        $this->assertSame('7.4.0', FeaturePacks::installedVersion(Features::HR), 'the version installed is kept');
        $this->assertFalse(FeaturePacks::outdated(Features::HR));
        $this->assertSame($groups, RoleGroup::query()->where('role_group_name', 'hr_admin_group')->count(), 'no role group twice');
        $this->assertSame($menus, Menu::query()->where('menu_name', 'hr')->count(), 'no menu twice');
    }

    /** The request pack has a workflow: turning the row on over the template makes it no second time. */
    public function testTheWorkflowOfTheRequestPackIsNotMadeTwice(): void
    {
        $this->template('request_pack', 'request_expense');
        $config = json_decode((string) file_get_contents(exment_package_path('templates/request_pack/config.json')), true);
        $names = array_column($config['workflows'], 'workflow_view_name');
        $count = fn () => [
            Workflow::query()->whereIn('workflow_view_name', $names)->count(),
            CustomTable::query()->where('table_name', 'like', 'request\_%')->count(),
            RoleGroup::query()->whereIn('role_group_name', array_column($config['roles'], 'role_group_name'))->count(),
        ];
        $before = $count();

        FeaturePacks::turnOn(Features::REQUEST);
        System::clearCache();

        $this->assertTrue(Features::enabled(Features::REQUEST));
        $this->assertSame($before, $count());
    }
}
