<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * A decimal or currency value stored in the exponent form by an earlier version ("5.0E-5") is given by the API and put
 * in the edit form as plain text ("0.00005"), with no change to the stored data; a save writes plain text.
 */
class ApiDecimalPlainTextTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const TABLE = 'custom_value_edit';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    /** a record whose decimal and currency are stored as an earlier version stored them */
    private function legacyRecord(): int
    {
        $table = CustomTable::getEloquent(static::TABLE);
        $id = (int)$table->getValueModel()->query()->orderBy('id')->value('id');
        $db = getDBTableName($table);
        $value = json_decode((string)DB::table($db)->where('id', $id)->value('value'), true);
        $this->assertIsArray($value);
        $value['decimal'] = '5.0E-5';
        $value['currency'] = '1.0E-8';
        DB::table($db)->where('id', $id)->update(['value' => json_encode($value)]);
        return $id;
    }

    public function testTheApiGivesPlainText(): void
    {
        $id = $this->legacyRecord();
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->getJson(admin_urls('api', 'data', static::TABLE, $id));
        $response->assertStatus(200);
        $response->assertJsonPath('value.decimal', '0.00005');
        $response->assertJsonPath('value.currency', '0.00000001');

        $stored = json_decode((string)DB::table(getDBTableName(CustomTable::getEloquent(static::TABLE)))->where('id', $id)->value('value'), true);
        $this->assertIsArray($stored);
        $this->assertSame('5.0E-5', $stored['decimal'] ?? null, 'no data migration');
    }

    public function testTheEditFormAndTheSaveUsePlainText(): void
    {
        $id = $this->legacyRecord();
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $page = $this->get(admin_urls('data', static::TABLE, $id, 'edit'));
        $page->assertStatus(200);
        $page->assertSee('0.00005', false);
        $page->assertDontSee('5.0E-5', false);
        $page->assertDontSee('1.0E-8', false);

        $model = CustomTable::getEloquent(static::TABLE)->getValueModel()->find($id);
        $this->assertNotNull($model);
        $model->setValue('decimal', '0.00005')->save();
        $stored = json_decode((string)DB::table(getDBTableName(CustomTable::getEloquent(static::TABLE)))->where('id', $id)->value('value'), true);
        $this->assertIsArray($stored);
        $this->assertSame('0.00005', $stored['decimal'] ?? null);
        $this->assertSame('0.00005', $model->getValue('decimal', true));
    }
}
