<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;

/**
 * templates/ga_pack (総務パック, ISS02968): contracts and documents, inspection schedules. Its
 * tables refer to nothing outside the pack, English names every table and column, and its
 * permissions start narrow: general affairs sees everything, staff see only what they are in
 * charge of (the column "owner" shares the row with that user), nothing is open to every user.
 */
class GaPackTemplateTest extends UnitTestBase
{
    /**
     * @return array<string, mixed>
     */
    protected function config(?string $locale = null): array
    {
        $base = exment_package_path('templates/ga_pack');
        $json = (string) file_get_contents("$base/config.json");
        if (is_null($locale)) {
            $config = json_decode($json, true);
            $this->assertIsArray($config);
            return $config;
        }
        $current = \App::getLocale();
        try {
            \App::setLocale($locale);
            return (new TemplateImporter())->getMergeJson($json, ['basePath' => $base]);
        } finally {
            \App::setLocale($current);
        }
    }

    public function testTheTablesAndTheMenu(): void
    {
        $config = $this->config();
        $this->assertSame(['ga_contract', 'ga_inspection'], array_column($config['custom_tables'], 'table_name'));
        $menus = array_column($config['admin_menu'], null, 'menu_name');
        $this->assertSame('parent_node', $menus['ga']['menu_type']);
        $this->assertSame(['ga_admin_group', 'ga_member_group'], array_get($menus['ga'], 'options.visible_role_group_names'));
        $this->assertArrayHasKey('ga', \Exceedone\Exment\Model\Define::MENU_GROUP_DEFINITION, 'the group of the feature map');
        $this->assertSame(strval(\Exceedone\Exment\Model\Define::MENU_GROUP_DEFINITION['ga']['order']), strval($menus['ga']['order']));
    }

    /**
     * Not like the HR pack before 7.3.4: no role sees every row unless it is general affairs.
     */
    public function testTheStaffSeeOnlyWhatTheyAreInChargeOf(): void
    {
        $config = $this->config();
        $roles = array_column($config['roles'], null, 'role_group_name');
        $this->assertSame(['ga_admin_group', 'ga_member_group'], array_keys($roles));
        foreach ($roles['ga_admin_group']['role_group_permissions'] as $permission) {
            $this->assertSame(['custom_value_edit_all'], $permission['permissions']);
        }
        foreach ($roles['ga_member_group']['role_group_permissions'] as $permission) {
            // only the rows made by the person or shared with them; never *_all, never edit
            $this->assertSame(['custom_value_view'], $permission['permissions'], $permission['role_group_target_name']);
        }
        foreach ($config['custom_tables'] as $table) {
            foreach (['all_user_editable_flg', 'all_user_viewable_flg', 'all_user_accessable_flg'] as $flag) {
                $this->assertFalse(boolval(array_get($table, "options.$flag")), $table['table_name'] . ' ' . $flag);
            }
            $this->assertTrue(boolval(array_get($table, 'options.share_setting_sync')), $table['table_name'] . ': a new owner replaces the old one');
            $shares = array_values(array_filter($table['custom_column_multisettings'], function ($m) {
                return strval($m['multisetting_type']) === '4';
            }));
            $this->assertCount(1, $shares, $table['table_name']);
            $this->assertSame('owner', $shares[0]['options']['share_column_name']);
            $this->assertSame($table['table_name'], $shares[0]['options']['share_table_name']);
            $this->assertSame(['1', '2'], $shares[0]['options']['share_trigger_type']);
            $this->assertSame('2', $shares[0]['options']['share_permission'], 'shared to view, not to edit');
            $owner = array_values(array_filter($table['custom_columns'], function ($c) {
                return $c['column_name'] === 'owner';
            }));
            $this->assertSame('user', $owner[0]['column_type']);
            $this->assertSame('1', $owner[0]['options']['required']);
        }
    }

    public function testEnglishGivesEveryTableAndColumnAName(): void
    {
        $config = $this->config('en');
        $this->assertSame('General affairs pack', $config['template_view_name']);
        foreach ($config['custom_tables'] as $table) {
            $this->assertDoesNotMatchRegularExpression('/[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]/u', $table['table_view_name'], $table['table_name']);
            foreach ($table['custom_columns'] as $column) {
                $this->assertDoesNotMatchRegularExpression('/[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]/u', $column['column_view_name'], $table['table_name'] . '.' . $column['column_name']);
            }
        }
    }

    public function testEveryLanguageNamesTheSameThings(): void
    {
        $base = exment_package_path('templates/ga_pack');
        $config = $this->config();
        foreach (['en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $lang) {
            $l = json_decode((string) file_get_contents("$base/lang/$lang/lang.json"), true);
            $this->assertIsArray($l, $lang);
            $this->assertSame(array_column($config['custom_tables'], 'table_name'), array_column($l['custom_tables'], 'table_name'), $lang);
            foreach ($config['custom_tables'] as $i => $table) {
                $this->assertSame(array_column($table['custom_columns'], 'column_name'), array_column($l['custom_tables'][$i]['custom_columns'], 'column_name'), "$lang {$table['table_name']}");
            }
            $this->assertSame(array_column($config['roles'], 'role_group_name'), array_column($l['roles'], 'role_group_name'), $lang);
            $this->assertSame(array_column($config['admin_menu'], 'menu_name'), array_column($l['admin_menu'], 'menu_name'), $lang);
        }
    }
}
