<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;

/**
 * templates/general_pack (総務パック): the bookings refer to the rooms and equipment by name, the
 * menu is for the role groups of the pack, the staff book but do not see the filings, nothing is
 * open to every user, and English names every table and column.
 */
class GeneralPackTemplateTest extends UnitTestBase
{
    /**
     * @return array<string, mixed>
     */
    protected function config(?string $locale = null): array
    {
        $base = exment_package_path('templates/general_pack');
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

    public function testTheTablesReferToEachOtherByName(): void
    {
        $config = $this->config();
        $tables = array_column($config['custom_tables'], 'table_name');
        $this->assertSame(['general_resource', 'general_booking', 'general_filing', 'general_inspection'], $tables);
        foreach ($config['custom_tables'] as $table) {
            foreach ($table['custom_columns'] as $column) {
                if ($column['column_type'] === 'select_table') {
                    $this->assertContains($column['options']['select_target_table_name'] ?? null, $tables, $table['table_name'] . '.' . $column['column_name']);
                }
            }
        }
        foreach ($config['custom_views'] as $view) {
            $this->assertContains($view['table_name'], $tables);
            foreach ($view['custom_view_columns'] as $column) {
                $names = array_column($config['custom_tables'][array_search($view['table_name'], $tables, true)]['custom_columns'], 'column_name');
                $this->assertContains($column['view_column_target_name'], $names, $view['table_name']);
            }
        }
        $suuids = array_merge(array_column($config['custom_views'], 'suuid'), array_column($config['notifies'], 'suuid'));
        $this->assertSame($suuids, array_unique($suuids));
    }

    public function testTheMenuIsForTheRoleGroupsOfThePack(): void
    {
        $config = $this->config();
        $menus = array_column($config['admin_menu'], null, 'menu_name');
        $group = $menus['general'] ?? null;
        $this->assertIsArray($group);
        $this->assertSame('52', strval($group['order']), 'after HR (50), before the contracts (55)');
        $this->assertSame(['general_admin_group', 'general_member_group'], array_get($group, 'options.visible_role_group_names'));
        $this->assertSame(['general_admin_group', 'general_member_group'], array_column($config['roles'], 'role_group_name'));
        $children = array_values(array_filter($config['admin_menu'], fn ($menu) => ($menu['parent_name'] ?? null) === 'general'));
        $this->assertSame(['general_resource', 'general_booking', 'general_filing', 'general_inspection'], array_column($children, 'menu_target_name'));
    }

    /**
     * General affairs edit everything; the staff see the rooms and all bookings, make bookings and
     * edit their own, and do not see the filings; nothing of the pack is open to every user.
     */
    public function testTheStaffBookButDoNotSeeTheFilings(): void
    {
        $config = $this->config();
        $roles = array_column($config['roles'], null, 'role_group_name');
        $admin = array_column($roles['general_admin_group']['role_group_permissions'], 'permissions', 'role_group_target_name');
        $this->assertSame(['general_resource', 'general_booking', 'general_filing', 'general_inspection'], array_keys($admin));
        $member = array_column($roles['general_member_group']['role_group_permissions'], 'permissions', 'role_group_target_name');
        $this->assertSame(['general_resource' => ['custom_value_view_all'], 'general_booking' => ['custom_value_edit', 'custom_value_view_all'], 'general_inspection' => ['custom_value_view']], $member);
        // the inspections: shared with their owner (a member sees the ones they own)
        $inspection = array_column($config['custom_tables'], null, 'table_name')['general_inspection'];
        $this->assertSame('owner', array_get($inspection, 'custom_column_multisettings.0.options.share_column_name'));
        foreach ($config['custom_tables'] as $table) {
            foreach (['all_user_editable_flg', 'all_user_viewable_flg', 'all_user_accessable_flg'] as $flag) {
                $this->assertFalse(boolval(array_get($table, "options.$flag")), $table['table_name'] . ' ' . $flag);
            }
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
                $items = array_get($column, 'options.select_item_valtext');
                if (is_string($items)) {
                    $this->assertDoesNotMatchRegularExpression('/[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]/u', $items, $table['table_name'] . '.' . $column['column_name']);
                }
            }
        }
    }
}
