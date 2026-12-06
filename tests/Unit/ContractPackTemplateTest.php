<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;

/**
 * templates/contract_pack (契約管理パック, ISS02940): contracts and their amendments hang
 * together, the end of a contract is told 90 and 30 days before, a contract is approved by
 * application, legal check and decision, nothing depends on the ids of the site it was made on,
 * and every language names every table and column.
 */
class ContractPackTemplateTest extends UnitTestBase
{
    /**
     * @return array<string, mixed>
     */
    protected function config(?string $locale = null): array
    {
        $base = exment_package_path('templates/contract_pack');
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

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>|null the first item whose $key is $value
     */
    protected function first(array $items, string $key, string $value): ?array
    {
        foreach ($items as $item) {
            if (strval($item[$key] ?? '') === $value) {
                return $item;
            }
        }
        return null;
    }

    public function testTheTablesHangTogetherByName(): void
    {
        $config = $this->config();
        $tables = array_column($config['custom_tables'], 'table_name');
        $this->assertSame(['legal_contract', 'legal_contract_revision'], $tables);
        $this->assertSame([['legal_contract', 'legal_contract_revision']], array_map(function ($relation) {
            return [$relation['parent_custom_table_name'], $relation['child_custom_table_name']];
        }, $config['custom_relations']));
        // the import of the amendments finds their contract by its number
        $this->assertSame('contract_no', $config['custom_relations'][0]['options']['parent_import_column_name']);
        // no id of the site it was made on
        $this->assertDoesNotMatchRegularExpression('/"(custom_table_id|custom_column_id|role_group_id|workflow_id|parent_id)"\s*:\s*"?\d/', (string) file_get_contents(exment_package_path('templates/contract_pack/config.json')));
        // the tables of the sales pack are not touched
        foreach ($tables as $table) {
            $this->assertStringStartsWith('legal_', $table);
        }
    }

    public function testTheMenuIsForTheContractRoleGroups(): void
    {
        $config = $this->config();
        $group = $this->first($config['admin_menu'], 'menu_name', 'legal_contract_menu');
        $this->assertIsArray($group);
        $this->assertSame('parent_node', $group['menu_type']);
        $this->assertSame('55', strval($group['order']), 'after the HR pack (50)');
        $this->assertSame(['legal_admin_group', 'legal_member_group'], array_get($group, 'options.visible_role_group_names'));
        $this->assertSame(['legal_admin_group', 'legal_member_group'], array_column($config['roles'], 'role_group_name'));
        // the people in charge see their own contracts only
        $member = $config['roles'][1];
        $this->assertSame(['custom_value_edit'], array_unique(array_merge(...array_column($member['role_group_permissions'], 'permissions'))));
    }

    public function testTheEndIsToldAndTheContractIsApproved(): void
    {
        $config = $this->config();
        $days = [];
        foreach ($config['notifies'] as $notify) {
            if (array_get($notify, 'trigger_settings.notify_target_column_name') === 'end_date') {
                $days[] = intval($notify['trigger_settings']['notify_day']);
                $this->assertSame('-1', strval($notify['trigger_settings']['notify_beforeafter']), 'before the end');
                $this->assertContains('column:legal_contract.staff', $notify['action_settings'][0]['notify_action_target']);
            }
        }
        $this->assertSame([90, 30], $days);

        $this->assertCount(1, $config['workflows']);
        $workflow = $config['workflows'][0];
        $this->assertSame(['legal_contract'], array_column($workflow['workflow_tables'], 'table_name'));
        $this->assertSame(['申請', '法務の確認 OK', '差し戻し', '決裁', '差し戻し（決裁）', '再申請'], array_column($workflow['workflow_actions'], 'action_name'));
        $statuses = array_column($workflow['workflow_statuses'], 'status_name');
        foreach ($workflow['workflow_actions'] as $action) {
            $from = $action['status_from_name'];
            $this->assertTrue($from === 'start' || in_array($from, $statuses, true), $action['action_name']);
            $this->assertContains($action['workflow_condition_headers'][0]['status_to'], $statuses, $action['action_name']);
        }
        // the decision completes it
        $completed = array_values(array_filter($workflow['workflow_statuses'], fn ($status) => strval($status['completed_flg']) === '1'));
        $this->assertSame(['承認済み'], array_column($completed, 'status_name'));
    }

    public function testTheViews(): void
    {
        $config = $this->config();
        $names = array_column($config['custom_views'], 'view_view_name');
        $this->assertContains('終了日が近い契約（90 日）', $names);
        $kanban = $this->first($config['custom_views'], 'view_kind_type', '5');
        $this->assertIsArray($kanban);
        $this->assertSame('legal_contract.status', $kanban['options']['kanban_group_column']);
    }

    public function testEveryLanguageNamesEveryTableAndColumn(): void
    {
        $japanese = '/[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]/u';
        foreach (['en', 'de', 'es', 'ko', 'vi'] as $locale) {
            $config = $this->config($locale);
            $this->assertDoesNotMatchRegularExpression($japanese, $config['template_view_name'], $locale);
            foreach ($config['custom_tables'] as $table) {
                $this->assertDoesNotMatchRegularExpression($japanese, $table['table_view_name'], "$locale {$table['table_name']}");
                foreach ($table['custom_columns'] as $column) {
                    $this->assertDoesNotMatchRegularExpression($japanese, $column['column_view_name'], "$locale {$table['table_name']}.{$column['column_name']}");
                }
            }
        }
        $this->assertSame('Contract pack', $this->config('en')['template_view_name']);
        $this->assertSame('合同管理包', $this->config('zh_CN')['template_view_name']);
    }
}
