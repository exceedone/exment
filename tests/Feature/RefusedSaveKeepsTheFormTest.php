<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * A save that is refused goes back to the page it was sent from, with the reason and what was typed. After a save without
 * an answer that must be the page of the form: form_limit.js gives the page its address again (tests/js/form_limit.test.js).
 */
class RefusedSaveKeepsTheFormTest extends FeatureTestBase
{
    /** a table of its own for each run: creating one ends the transaction, so it stays */
    private string $name = '';

    public function testARefusedSaveGoesBackToTheFormWithTheReasonAndTheInput(): void
    {
        $this->initAllTest();
        $this->name = 'refused_' . strtolower(substr(uniqid(), -8));
        $this->actingAs(LoginUser::find(1), 'admin');
        $table = CustomTable::create(['table_name' => $this->name, 'table_view_name' => $this->name, 'options' => ['all_user_editable_flg' => '1']]);
        System::clearRequestSession();
        $model = $table->getValueModel();
        if (!$model instanceof CustomValue) {
            $this->fail('the table has a model');
        }
        Relation::morphMap([$this->name => get_class($model)]);
        CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => 'code', 'column_view_name' => 'code', 'column_type' => ColumnType::TEXT, 'options' => ['unique' => '1']]);
        CustomColumn::create(['custom_table_id' => $table->id, 'column_name' => 'memo', 'column_view_name' => 'memo', 'column_type' => ColumnType::TEXT, 'options' => []]);
        System::clearCache();
        $id = null;
        foreach (['a', 'b'] as $code) {
            $row = CustomTable::getEloquent($this->name)->getValueModel();
            $row->setValue(['code' => $code]);
            $row->save();
            $id = $row->id;
        }
        $url = admin_url('data/' . $this->name);
        foreach ([[$url, "$url/create", []], ["$url/$id", "$url/$id/edit", ['_method' => 'PUT']]] as [$to, $form, $method]) {
            $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'X-PJAX' => 'true', 'X-PJAX-Container' => '#pjax-container', 'Referer' => $form])
                ->post($to, $method + ['value' => ['code' => 'a', 'memo' => 'typed']]);
            $response->assertRedirect($form);
            $response->assertSessionHasErrors(['value.code']);
            $this->assertSame('typed', session()->getOldInput('value.memo'), $form);
        }
        $this->assertSame(2, $table->getValueModel()::count());
    }
}
