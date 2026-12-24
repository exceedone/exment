<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\RelationalView\Catalog;
use Exceedone\Exment\Services\RelationalView\Query;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;

class RelationalViewTest extends FeatureTestBase
{
    use DatabaseTransactions;

    public function testPersonalView(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $table = CustomTable::getEloquent('parent_table');
        $url = admin_url('view/parent_table/relational');
        config(['exment.relational_views' => false]);
        $this->get($url)->assertNotFound();
        config(['exment.relational_views' => true]);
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
        config(['exment.relational_views' => true]);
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
