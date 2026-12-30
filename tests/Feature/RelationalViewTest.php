<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\RelationalView\Catalog;
use Exceedone\Exment\Services\RelationalView\Query;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

class RelationalViewTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Features::reset();
        config(['exment.features_locked' => '']);
    }

    protected function tearDown(): void
    {
        Features::reset();
        System::clearCache();
        parent::tearDown();
    }

    public function testRoleGroupAccessIsRechecked(): void
    {
        $this->initAllTest();
        System::userview_available(true);
        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $groups = Features::roleGroupIds($user);
        $this->assertNotEmpty($groups);
        $url = admin_url('view/custom_value_view_all/relational');
        $this->get(admin_url('feature'))->assertOk()->assertSee('features[relational_views][role_groups][]');
        $this->post(admin_url('feature'), [
            'features' => [Features::RELATIONAL_VIEWS => [
                'present' => '1', 'enabled' => '1', 'all' => '0', 'role_groups' => [$groups[0]],
            ]],
            'complete' => '1',
        ])->assertRedirect();
        $this->assertSame([$groups[0]], Features::setting(Features::RELATIONAL_VIEWS)['role_groups']);
        System::clearRequestSession();
        $this->be($user);
        $this->get(admin_url('view/custom_value_view_all'))->assertOk()->assertSee('view/custom_value_view_all/relational');
        $this->get($url)->assertOk();
        $payload = [
            'action' => 'save',
            'name' => 'Personal',
            'definition' => ['branches' => [[
                'table' => (int)CustomTable::getEloquent('custom_value_view_all')->id,
                'columns' => [['field' => 'n0_id']],
            ]]],
        ];
        $this->postJson($url, $payload)->assertOk();
        Features::save([Features::RELATIONAL_VIEWS => ['enabled' => true, 'role_groups' => []]]);
        $this->get(admin_url('view/custom_value_view_all'))->assertOk()->assertDontSee('view/custom_value_view_all/relational');
        $this->get($url)->assertForbidden();
        foreach (['run', 'save', 'delete'] as $action) {
            $payload['action'] = $action;
            $this->postJson($url, $payload)->assertForbidden();
        }
    }

    public function testJoinedRowsAndCountsRespectRowPermissions(): void
    {
        $this->initAllTest();
        System::userview_available(true);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER2));
        Features::save([Features::RELATIONAL_VIEWS => ['enabled' => true]]);
        $url = admin_url('view/custom_value_view_all/relational');
        $target = CustomTable::getEloquent('custom_value_view');
        // User 2 sees only their ten rows in the second table. The first has
        // matching IDs for all 100 rows, including the 90 hidden ones.
        $visible = range(21, 30);
        $this->assertEqualsCanonicalizing($visible, $target->getValueQuery()->pluck('id')->all());
        $this->assertSame(100, $target->getValueQuery()->withoutGlobalScopes()->whereNull('deleted_at')->count());
        $branch = [
            'table' => (int)CustomTable::getEloquent('custom_value_view_all')->id,
            'joins' => [['table' => (int)$target->id, 'keys' => [['left' => 'n0_id', 'right' => 'n1_id']]]],
        ];
        foreach (['inner', 'left', 'right', 'full', 'cross'] as $type) {
            $branch['joins'][0]['type'] = $type;
            if ($type === 'cross') {
                unset($branch['joins'][0]['keys']);
                $branch['filters'] = [['field' => 'n0_id', 'op' => '=', 'value' => '1']];
            }
            $branch['columns'] = [['field' => 'n1_id']];
            $branch['distinct'] = true;
            $result = $this->postJson($url, ['action' => 'run', 'definition' => ['branches' => [$branch]]]);
            $result->assertOk()->assertJsonPath('more', false);
            $keepLeft = in_array($type, ['left', 'full'], true);
            $this->assertEqualsCanonicalizing($keepLeft ? [...$visible, null] : $visible, array_column($result->json('rows'), 'v0'), $type);

            $branch['distinct'] = false;
            $branch['columns'] = [['field' => 'n1_id', 'aggregate' => 'count'], ['aggregate' => 'count_all']];
            $result = $this->postJson($url, ['action' => 'run', 'definition' => ['branches' => [$branch]]]);
            $result->assertOk()->assertJsonCount(1, 'rows');
            $result->assertJsonPath('labels.1', exmtrans('relational_view.count_all'));
            $this->assertStringStartsWith(exmtrans('relational_view.count') . ' ', $result->json('labels.0'));
            $this->assertEquals(10, $result->json('rows.0.v0'), $type);
            $this->assertEquals($keepLeft ? 100 : 10, $result->json('rows.0.v1'), $type);
        }
    }

    public function testPersonalView(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent('parent_table');
        $url = admin_url('view/parent_table/relational');
        Features::save([Features::RELATIONAL_VIEWS => ['enabled' => false]]);
        $this->get($url)->assertNotFound();
        $this->postJson($url, ['action' => 'run'])->assertNotFound();
        Features::save([Features::RELATIONAL_VIEWS => ['enabled' => true]]);
        $payload = [
            'action' => 'save',
            'name' => 'Example',
            'definition' => ['branches' => [[
                'table' => (int)$table->id,
                'columns' => [['field' => 'n0_id', 'label' => 'Example ID']],
            ]]],
        ];
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('labels.0', 'Example ID');
        $this->get($url)->assertOk()->assertSee('Example ID');
        $payload['definition']['branches'][0]['columns'][0]['field'] = 'n0_unknown';
        $this->postJson($url, $payload)->assertStatus(422);
        $this->postJson($url, ['action' => 'delete', 'name' => 'Example'])->assertOk()->assertJsonMissingPath('saved.' . hash('sha256', 'Example'));
    }

    public function testDeepRelationsAndPermissionRecheck(): void
    {
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $catalog = new Catalog();
        $root = (int)CustomTable::getEloquent('parent_table')->id;
        $child = (int)CustomTable::getEloquent('child_table')->id;
        $edge = array_search(true, array_map(static fn ($item) => $item['from'] === $child && $item['to'] === $root, $catalog->edges), true);
        $this->assertIsString($edge);
        $joins = [];
        for ($i = 0; $i < 5; $i++) {
            $reverse = $i % 2 === 0;
            $joins[] = ['node' => $i, 'edge' => $edge, 'type' => 'inner', 'table' => $reverse ? $child : $root, 'reverse' => $reverse];
        }
        $branch = ['table' => $root, 'joins' => $joins, 'columns' => [['field' => 'n0_id'], ['field' => 'n4_id'], ['field' => 'n5_id']]];
        $rows = (new Query($catalog))->build($root, ['branches' => [$branch]])->limit(20)->get();
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertEquals($row->v0, $row->v1);
            $this->assertNotNull($row->v2);
        }

        // Replaying a saved definition must not grant access to a table
        // which is absent from the current viewer's catalogue.
        unset($catalog->schema[$child]);
        $this->expectException(\InvalidArgumentException::class);
        (new Query($catalog))->build($root, ['branches' => [$branch]]);
    }

    public function testPivotAndSelectTableEdges(): void
    {
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $catalog = new Catalog();
        $seen = [];
        foreach ($catalog->edges as $key => $edge) {
            $kind = $edge['label'] === 'N:M' ? 'pivot' : (isset($edge['key']) ? (!empty($edge['multiple']) ? 'multi' : 'single') : '');
            if (!$kind || isset($seen[$kind])) {
                continue;
            }
            $branch = [
                'table' => $edge['from'],
                'joins' => [['node' => 0, 'edge' => $key, 'type' => 'full', 'table' => $edge['to']]],
                'columns' => [['field' => 'n0_id'], ['field' => 'n1_id']],
            ];
            $rows = (new Query($catalog))->build($edge['from'], ['branches' => [$branch]])->limit(20)->get();
            if ($rows->isNotEmpty()) {
                $seen[$kind] = true;
            }
        }
        $this->assertEqualsCanonicalizing(['pivot', 'single', 'multi'], array_keys($seen));
    }

    public function testRestrictedTableCannotBeQueried(): void
    {
        $this->initAllTest();
        Features::save([Features::RELATIONAL_VIEWS => ['enabled' => true]]);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $url = admin_url('view/no_permission/relational');
        $this->get($url)->assertForbidden();
        $this->postJson($url, ['action' => 'run'])->assertForbidden();
    }

    public function testEncryptedFieldCannotBeSelectedOrFiltered(): void
    {
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent('parent_table');
        $id = (int)$table->id;
        $text = CustomColumn::getEloquent('text', $table);
        $field = 'n0_c' . $text->id;
        $integer = CustomColumn::getEloquent('integer', $table);
        $branch = [
            'table' => $id,
            'columns' => [['field' => $field], ['field' => 'n0_c' . $integer->id], ['field' => 'n0_id']],
        ];
        $rows = (new Query(new Catalog()))->build($id, [
            'branches' => [$branch],
            'sort' => [['index' => 2, 'direction' => 'desc']],
        ])->get();
        $this->assertNotEmpty($rows);
        $this->assertGreaterThan($rows->last()->v2, $rows->first()->v2);
        $text->setOption('encrypted', '1');
        $text->save();
        System::clearCache();
        try {
            $catalog = new Catalog();
            $this->assertArrayNotHasKey('c' . $text->id, $catalog->schema[$id]['fields']);
            $branch['columns'] = [['field' => 'n0_id']];
            $branch['filters'] = [['field' => $field, 'op' => 'null']];
            $this->expectException(\InvalidArgumentException::class);
            (new Query($catalog))->build($id, ['branches' => [$branch]]);
        } finally {
            System::clearCache();
        }
    }
}
