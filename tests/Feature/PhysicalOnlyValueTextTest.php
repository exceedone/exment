<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A table without the JSON copy of the single-valued columns (physical only) whose JSON still has keys (a key that is
 * not a single-valued column): the row loaded, the row saved again inside its own save (an auto number), and the JSON
 * given back by the database written another way than Exment writes it (MySQL: `{"a": 1}`, keys in its own order)
 * all read every column from the typed columns, through the model and the API. Run in the physical-only test mode
 * (EXMENT_TEST_FORCE_PHYSICAL_ONLY); skipped where the table keeps the copy.
 */
class PhysicalOnlyValueTextTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const TABLE = 'all_columns_table';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        System::clearRequestSession();
    }

    protected function table(): CustomTable
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertInstanceOf(CustomTable::class, $table);
        if (!ShadowlessQuery::appliesTo($table)) {
            $this->markTestSkipped('the table keeps the JSON copy (the physical-only test mode makes it physical only)');
        }
        return $table;
    }

    protected function reload(CustomTable $table, int $id): CustomValue
    {
        System::clearRequestSession();
        $model = $table->getValueModel()->query()->find($id);
        $this->assertInstanceOf(CustomValue::class, $model);
        return $model;
    }

    public function testTheColumnsAreReadWhateverTheTextOfTheJson(): void
    {
        $table = $this->table();
        /** @var CustomValue $row */
        $row = $table->getValueModel();
        // the auto number saves the row again inside its own save
        $row->setValue(['text' => 'Alpha', 'integer' => 3, 'select' => 'foo'])->save();
        $id = intval($row->id);
        $this->assertSame('Alpha', $row->getValue('text'), 'the row saved (again inside its save)');
        $this->assertNotNull($row->getValue('auto_number'), 'the save inside the save wrote the auto number');

        // a key that is not a column, in the JSON as MySQL gives it back (spaces), written around Exment
        DB::table(getDBTableName($table))->where('id', $id)->update(['value' => '{"note": "kept", "aa": [1, 2]}']);
        $model = $this->reload($table, $id);
        $this->assertSame('Alpha', $model->getValue('text'), 'loaded');
        $this->assertEquals(3, $model->getValue('integer'));
        $this->assertSame('kept', array_get((array)$model->getAttribute('value'), 'note'), 'the key of the JSON');

        // the same JSON written another way (no spaces, the keys in another order): not a change in memory
        $model->setRawAttributes(array_merge($model->getAttributes(), ['value' => '{"aa":[1,2],"note":"kept"}']));
        $this->assertFalse($model->valueChangedInMemory(), 'the same JSON');
        $this->assertSame('Alpha', $model->getValue('text'), 'read from the typed column');

        // a save of it, and the API
        $model = $this->reload($table, $id);
        $model->setValue('integer', 4)->save();
        $this->assertSame('Alpha', $this->reload($table, $id)->getValue('text'), 'after a save');

        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(exment_api_urls('api', 'data', static::TABLE, $id))->assertOk();
        $this->assertSame('Alpha', $response->json('value.text'), 'the API');
        $this->assertEquals(4, $response->json('value.integer'));
    }
}
