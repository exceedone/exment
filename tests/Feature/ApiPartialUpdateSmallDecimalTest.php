<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;

/**
 * An API update that sends a part of the columns (PUT api/data/{table}/{id}) of a record whose decimal and currency
 * columns hold small values (0.00005, 0.00000001): the columns not sent are validated with the values the record has
 * and kept. They were given to the validation as floats in the exponent form (5.0E-5), which the decimal validation
 * refused (400).
 */
class ApiPartialUpdateSmallDecimalTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const TABLE = 'custom_value_edit';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    public function testAnUpdateOfOneColumnKeepsTheSmallDecimals(): void
    {
        $table = CustomTable::getEloquent(static::TABLE);
        /** @var CustomValue|null $model */
        $model = $table->getValueModel()->query()->orderBy('id')->first();
        $this->assertNotNull($model);
        $model->setValue(['decimal' => '0.00005', 'currency' => '0.00000001'])->save();
        $id = (int)$model->id;

        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        System::clearRequestSession();
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->putJson(admin_urls('api', 'data', static::TABLE, $id), ['value' => ['text' => 'partial update']]);
        $response->assertStatus(200);

        System::clearRequestSession();
        $saved = CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->find($id);
        $this->assertInstanceOf(CustomValue::class, $saved);
        $this->assertSame('partial update', $saved->getValue('text'));
        $this->assertSame('0.00005', strval(array_get($saved->value, 'decimal')));
        $this->assertSame('0.00000001', strval(array_get($saved->value, 'currency')));
    }

    /** The values the validation of an update gets for the columns not sent: the small decimals as plain digits. */
    public function testTheMergedValuesArePlainDigits(): void
    {
        $table = CustomTable::getEloquent(static::TABLE);
        /** @var CustomValue|null $model */
        $model = $table->getValueModel()->query()->orderBy('id')->first();
        $this->assertNotNull($model);
        $model->setValue(['decimal' => '0.00005', 'currency' => '-0.00000001'])->save();

        $merged = $model->mergeValue(['text' => 'x']);
        $this->assertSame('0.00005', $merged['decimal']);
        $this->assertSame('-0.00000001', $merged['currency']);
        $this->assertSame('x', $merged['text']);
    }
}
