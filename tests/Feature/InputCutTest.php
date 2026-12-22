<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\InputCut;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

/**
 * A form of which PHP dropped the end (max_input_vars) is refused as a whole, with the reason: a record
 * was saved with a part of its rows, a role group lost the permissions of its last tables. The requests
 * here are what PHP gives: the body as it was sent, and the fields it kept.
 */
class InputCutTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const LIMIT = 100;

    protected CustomTable $parent;
    protected CustomTable $child;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        InputCut::$limit = static::LIMIT;
        $this->parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $this->child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        $this->showTheRows();
    }

    /** The rows of the child table in the form of the parent. */
    protected function showTheRows(): void
    {
        $form = $this->parent->getPriorityForm();
        $values = ['custom_form_id' => $form->id, 'form_block_type' => FormBlockType::ONE_TO_MANY, 'form_block_target_table_id' => $this->child->id];
        $block = CustomFormBlock::where($values)->first() ?? CustomFormBlock::create($values + ['form_block_view_name' => 'rows', 'available' => 1]);
        \DB::table('custom_form_blocks')->where('id', $block->id)->update(['available' => 1]);
        foreach (['text', 'integer'] as $i => $name) {
            $column = CustomColumn::getEloquent($name, $this->child);
            $this->assertNotNull($column);
            if (!CustomFormColumn::where('custom_form_block_id', $block->id)->where('form_column_target_id', $column->id)->exists()) {
                CustomFormColumn::create(['custom_form_block_id' => $block->id, 'form_column_type' => FormColumnType::COLUMN, 'form_column_target_id' => $column->id, 'row_no' => 1, 'column_no' => 1, 'width' => 4, 'order' => 100 + $i]);
            }
        }
        System::clearCache();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        InputCut::$limit = null;
        System::clearRequestSession();
        System::clearCache();
        parent::tearDown();
    }

    /**
     * Send a form as a browser does: PHP keeps the first fields only.
     *
     * @param array<int, array{0: string, 1: string}> $fields the names and the values in their order
     * @param array<string, string> $headers
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function sendForm(string $url, array $fields, array $headers = [], string $type = 'application/x-www-form-urlencoded'): TestResponse
    {
        $body = implode('&', array_map(function ($field) {
            return urlencode($field[0]) . '=' . urlencode($field[1]);
        }, $fields));
        parse_str(implode('&', array_slice(explode('&', $body), 0, static::LIMIT)), $kept);
        $method = isset($kept['_method']) && $kept['_method'] === 'PUT' ? 'PUT' : 'POST';
        $server = $this->transformHeadersToServerVars(array_merge(['Content-Type' => $type], $headers));
        // a multipart body is not kept by PHP
        return $this->call($method, $url, $kept, [], [], $server, $type === 'application/x-www-form-urlencoded' ? $body : '');
    }

    /**
     * The fields of the form of the data with this many rows: 5 fields before the rows, 3 per row.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    protected function dataFields(int $rows, bool $edit = false): array
    {
        $relation = CustomRelation::getRelationByParentChild($this->parent, $this->child, RelationType::ONE_TO_MANY, true);
        $this->assertNotNull($relation);
        $name = $relation->getRelationName();
        $fields = [[InputCut::BEGIN, '1'], ['value[text]', 'cut form'], ['value[integer]', '1'], ['laravel_admin_escape', '']];
        for ($i = 0; $i < $rows; $i++) {
            $fields[] = [$name . '[new_' . $i . '][value][text]', 'row ' . $i];
            $fields[] = [$name . '[new_' . $i . '][value][integer]', '1'];
            $fields[] = [$name . '[new_' . $i . '][_remove_]', '0'];
        }
        $fields[] = ['_token', 'x'];
        if ($edit) {
            $fields[] = ['_method', 'PUT'];
        }
        $fields[] = [InputCut::END, '1'];
        return $fields;
    }

    protected function recordsOf(CustomTable $table): int
    {
        return $table->getValueModel()->query()->withoutGlobalScopes()->count();
    }

    public function testANewRecordIsNotSavedInPart(): void
    {
        $before = [$this->recordsOf($this->parent), $this->recordsOf($this->child)];
        // 40 rows: cut between two rows (4 + 32 * 3 = 100); one field more: inside a row
        foreach ([[], [['updated_at', '']]] as $more) {
            $response = $this->sendForm(admin_url('data/' . $this->parent->table_name), array_merge($more, $this->dataFields(40)));
            $response->assertRedirect(admin_url('data/' . $this->parent->table_name . '/create'));
            $this->assertStringContainsString('max_input_vars', $this->message());
        }
        $this->assertSame($before, [$this->recordsOf($this->parent), $this->recordsOf($this->child)]);

        // what arrived comes back, without the row that was cut
        $old = session()->getOldInput();
        $this->assertSame('cut form', array_get($old, 'value.text'));
        $rows = array_filter($old, function ($value, $key) {
            return is_array($value) && $key !== 'value';
        }, ARRAY_FILTER_USE_BOTH);
        $this->assertCount(1, $rows);
        $this->assertCount(31, reset($rows));
        $this->assertArrayNotHasKey(InputCut::BEGIN, $old);
    }

    public function testAFormThatIsWholeIsSaved(): void
    {
        $before = [$this->recordsOf($this->parent), $this->recordsOf($this->child)];
        // 4 + 31 * 3 + 2 = 99
        $this->sendForm(admin_url('data/' . $this->parent->table_name), $this->dataFields(31))->assertStatus(302);
        $this->assertSame([$before[0] + 1, $before[1] + 31], [$this->recordsOf($this->parent), $this->recordsOf($this->child)]);
    }

    /** "_method" is one of the last fields: no route takes the request, and nobody was told why. */
    public function testARecordThatExistsSaysWhyNothingWasSaved(): void
    {
        $record = $this->parent->getValueModel();
        $record->setValue(['text' => 'before', 'integer' => 3])->save();
        $url = admin_url('data/' . $this->parent->table_name . '/' . $record->id);
        $this->sendForm($url, $this->dataFields(40, true))->assertRedirect($url . '/edit');
        $this->assertStringContainsString('max_input_vars', $this->message());
        $this->assertSame('before', $this->parent->getValueModel($record->id)->getValue('text'));
    }

    public function testAScriptGetsTheReason(): void
    {
        $response = $this->sendForm(admin_url('data/' . $this->parent->table_name), $this->dataFields(40), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $response->assertStatus(413);
        $this->assertStringContainsString('max_input_vars', strval($response->json('message')));
        // through pjax: as a page
        $this->sendForm(admin_url('data/' . $this->parent->table_name), $this->dataFields(40), ['X-Requested-With' => 'XMLHttpRequest', 'X-PJAX' => 'true', 'X-PJAX-Container' => '#pjax-container'])
            ->assertRedirect(admin_url('data/' . $this->parent->table_name . '/create'));
    }

    /** With files PHP keeps no copy of what was sent: the last field, or the number of fields it kept. */
    public function testAFormWithFiles(): void
    {
        $before = $this->recordsOf($this->parent);
        $url = admin_url('data/' . $this->parent->table_name);
        $this->sendForm($url, $this->dataFields(40), [], 'multipart/form-data; boundary=x')->assertRedirect($url . '/create');
        $this->assertSame($before, $this->recordsOf($this->parent));

        $request = Request::create('/x', 'POST', [InputCut::BEGIN => '1', 'a' => '1'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        $this->assertTrue(InputCut::isCut($request), 'the last field is not there');
        $request = Request::create('/x', 'POST', [InputCut::BEGIN => '1', 'a' => '1', InputCut::END => '1'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        $this->assertFalse(InputCut::isCut($request));
        $request = Request::create('/x', 'POST', ['a' => range(1, static::LIMIT)], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        $this->assertTrue(InputCut::isCut($request), 'as many as PHP keeps');
    }

    /** The last field at the end: whole, however many fields there are. In between: the number decides. */
    public function testTheLastFieldSaysThatTheFormIsWhole(): void
    {
        $multipart = ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'];
        $fields = [InputCut::BEGIN => '1', 'a' => range(1, static::LIMIT - 2)];
        $this->assertFalse(InputCut::isCut(Request::create('/x', 'POST', $fields + [InputCut::END => '1'], [], [], $multipart)));
        $this->assertTrue(InputCut::isCut(Request::create('/x', 'POST', $fields + [InputCut::END => '1', '_token' => 'x'], [], [], $multipart)));
    }

    /** With files, and names sent twice, only the warning of PHP tells it. For this request only. */
    public function testTheWarningOfPhp(): void
    {
        $request = Request::create('/x', 'POST', ['a' => '1'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        foreach (['Input variables exceeded 1000.', 'Multipart body parts limit exceeded 1020.'] as $message) {
            $this->assertFalse(InputCut::isCut($request));
            // as PHP does it before a script runs: no handler, only error_get_last()
            set_error_handler(function () {
                return false;
            });
            @trigger_error('PHP Request Startup: ' . $message, E_USER_WARNING);
            restore_error_handler();
            $this->assertTrue(InputCut::isCut($request), $message);
        }
        $this->assertFalse(InputCut::isCut($request));
    }

    /**
     * A form that arrived whole is never refused: below and at the limit, with nested names, a name sent
     * more than once, empty values, and empty lists.
     */
    public function testWhatPhpReadsWholeIsNotRefused(): void
    {
        $send = function (array $names, int $count): bool {
            $pairs = [];
            for ($i = 0; $i < $count; $i++) {
                $pairs[] = str_replace('#', strval($i), $names[$i % count($names)]);
            }
            $body = implode('&', $pairs);
            parse_str(implode('&', array_slice($pairs, 0, static::LIMIT)), $kept);
            return InputCut::isCut(Request::create('/x', 'POST', $kept, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $body));
        };
        foreach ([['a#=1'], ['a[#][b][c][]=1'], ['same=0', 'same=1'], ['list[]='], ['a#=']] as $names) {
            $this->assertFalse($send($names, static::LIMIT - 1), $names[0]);
            $this->assertFalse($send($names, static::LIMIT), $names[0]);
            $this->assertTrue($send($names, static::LIMIT + 2), $names[0]);
        }
        // no limit known, or none
        InputCut::$limit = 0;
        $this->assertFalse($send(['a#=1'], 500));
        InputCut::$limit = -1;
        $this->assertFalse($send(['a#=1'], 500));
    }

    /** Pages of plugins, the API and what other systems send: no first field, judged by the number only. */
    public function testRequestsWithoutTheFirstFieldPass(): void
    {
        $this->post(admin_url('saml/login/none/acs'), ['SAMLResponse' => str_repeat('a', 5000)]);
        $this->assertStringNotContainsString('max_input_vars', $this->message());
        $this->postJson(admin_url('webapi/data/' . $this->parent->table_name), ['value' => array_fill(0, 300, 1)])->assertStatus(400);
        // a page opened before the update sends no first field
        $fields = array_values(array_filter($this->dataFields(10), function ($field) {
            return $field[0] !== InputCut::BEGIN && $field[0] !== InputCut::END;
        }));
        $before = $this->recordsOf($this->parent);
        $this->sendForm(admin_url('data/' . $this->parent->table_name), $fields);
        $this->assertSame($before + 1, $this->recordsOf($this->parent));
    }

    /** A page opened before the update: the number of fields alone, and it goes back where it came from. */
    public function testACutFormOfAnOldPageIsRefused(): void
    {
        $fields = array_values(array_filter($this->dataFields(40), function ($field) {
            return $field[0] !== InputCut::BEGIN && $field[0] !== InputCut::END;
        }));
        $before = $this->recordsOf($this->parent);
        $url = admin_url('data/' . $this->parent->table_name);
        $this->from($url . '/create')->sendForm($url, $fields)->assertRedirect($url . '/create');
        $this->assertStringContainsString('max_input_vars', $this->message());
        $this->assertSame($before, $this->recordsOf($this->parent));
    }

    public function testAnApiRequestGets413(): void
    {
        $fields = array_map(function ($i) {
            return ['value[x' . $i . ']', '1'];
        }, range(1, 150));
        $this->sendForm(admin_url('webapi/data/' . $this->parent->table_name), $fields)->assertStatus(413)->assertJsonStructure(['message']);
    }

    /** The preview has no page to go back to with the input. */
    public function testThePreviewGetsTheMessageOnly(): void
    {
        $back = admin_url('data/' . $this->parent->table_name . '/create');
        $this->from($back)->sendForm(admin_url('data/' . $this->parent->table_name . '/preview'), $this->dataFields(40))->assertRedirect($back);
        $this->assertStringContainsString('max_input_vars', $this->message());
        $this->assertEmpty(session()->getOldInput());
    }

    public function testWhatIsSentWithoutALoginIsNotKept(): void
    {
        \Auth::guard('admin')->logout();
        $this->sendForm(admin_url('data/' . $this->parent->table_name), $this->dataFields(40))->assertStatus(302);
        $this->assertEmpty(session()->getOldInput());
    }

    public function testPasswordsAreNotKeptAPassportNumberIs(): void
    {
        $kept = \Exment::inputToKeep(['passport_no' => '1', 'compass' => '1', 'userPassport' => '1', 'pass' => '1', 'userPass' => '1', 'passcode' => '1', 'db_pass' => '1', 'user_password' => '1', 'accessToken' => '1', 'client_secret' => '1', 'apiKey' => '1']);
        $this->assertSame(['passport_no', 'compass', 'userPassport'], array_keys($kept));
    }

    /** Larger than post_max_size: nothing of it arrives, not even the token. */
    public function testAFormThatIsTooLargeSaysSo(): void
    {
        $back = admin_url('data/' . $this->parent->table_name . '/create');
        $size = InputCut::sizeLimit() + 1048576;
        $server = ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'CONTENT_LENGTH' => strval($size), 'HTTP_REFERER' => $back];
        $this->call('POST', admin_url('data/' . $this->parent->table_name), [], [], [], $server)->assertRedirect($back);
        $this->assertStringContainsString('post_max_size', $this->message());
        $this->call('POST', admin_url('data/' . $this->parent->table_name), [], [], [], $server + ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])->assertStatus(413);
    }

    public function testJsonAndGetAreNotCut(): void
    {
        $many = array_fill(0, 500, 1);
        $this->assertFalse(InputCut::isCut(Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], strval(json_encode($many)))));
        $this->assertFalse(InputCut::isCut(Request::create('/x', 'GET', $many)));
        // a request of the API without the first field, with few fields
        $this->assertFalse(InputCut::isCut(Request::create('/x', 'POST', ['a' => 1], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'a=1')));
    }

    /**
     * The fields of the page of a role group in their order: the ids first, then the permissions.
     *
     * @param array<int, CustomTable> $tables
     * @return array<int, array{0: string, 1: string}>
     */
    protected function roleFields(array $tables, int $more): array
    {
        $fields = [['_method', 'PUT'], ['role_group_view_name', 'cut role'], ['description', 'changed'], ['role_group_order', '0']];
        foreach ($tables as $table) {
            $fields[] = ['table_permission[' . $table->table_name . '][id]', strval($table->id)];
        }
        for ($i = 0; $i < $more; $i++) {
            $fields[] = ['x[' . $i . ']', '1'];
        }
        foreach ($tables as $table) {
            $fields[] = ['table_permission[' . $table->table_name . '][permissions][]', 'custom_value_edit_all'];
            $fields[] = ['table_permission[' . $table->table_name . '][permissions][]', ''];
        }
        $fields[] = ['_token', 'x'];
        return $fields;
    }

    public function testARoleGroupKeepsItsPermissions(): void
    {
        $role_group = new RoleGroup();
        $role_group->role_group_name = 'cut_role';
        $role_group->role_group_view_name = 'cut role';
        $role_group->save();
        $tables = [$this->parent, $this->child];
        foreach ($tables as $table) {
            $permission = new RoleGroupPermission();
            $permission->role_group_id = $role_group->id;
            $permission->role_group_permission_type = RoleType::TABLE;
            $permission->role_group_target_id = $table->id;
            $permission->permissions = ['custom_value_edit_all'];
            $permission->save();
        }
        $permissions = function () use ($role_group): array {
            return RoleGroupPermission::where('role_group_id', $role_group->id)->orderBy('id')->get()->map(function ($permission) {
                return array_values(array_filter((array)$permission->permissions));
            })->all();
        };
        $url = admin_url('role_group/' . $role_group->id);

        // 4 + 2 + 92 + 2 = 100: the permissions of the second table are cut off
        $this->from($url . '/edit')->sendForm($url, $this->roleFields($tables, 92))->assertRedirect($url . '/edit');
        $this->assertStringContainsString('max_input_vars', $this->message());
        $this->assertSame([['custom_value_edit_all'], ['custom_value_edit_all']], $permissions());
        $this->assertNotSame('changed', RoleGroup::where('id', $role_group->id)->value('description'));
        $this->assertEmpty(session()->getOldInput(), 'the page shows the saved permissions');

        // the permissions of a table did not arrive for another reason: they stay
        InputCut::$limit = 0;
        $this->sendForm($url, $this->roleFields($tables, 92))->assertStatus(302);
        $this->assertSame('changed', RoleGroup::where('id', $role_group->id)->value('description'));
        $this->assertSame([['custom_value_edit_all'], ['custom_value_edit_all']], $permissions());

        // all are taken away
        $this->put($url, ['role_group_view_name' => 'cut role', 'role_group_order' => '0', 'table_permission' => [
            $this->parent->table_name => ['id' => $this->parent->id, 'permissions' => ['']],
        ]])->assertStatus(302);
        $this->assertSame([[], ['custom_value_edit_all']], $permissions());
    }

    public function testThePageHasTheLimitsAndTheTwoFields(): void
    {
        InputCut::$limit = null;
        $html = strval($this->get(admin_url('data/' . $this->parent->table_name . '/create'))->assertOk()->getContent());
        $this->assertStringContainsString('window.exmentFormLimit', $html);
        $begin = strpos($html, 'name="' . InputCut::BEGIN . '"');
        $end = strpos($html, 'name="' . InputCut::END . '"');
        $this->assertIsInt($begin);
        $this->assertIsInt($end);
        $this->assertGreaterThan(strpos($html, 'name="value[text]"'), $end);
        $this->assertLessThan(strpos($html, 'name="value[text]"'), $begin);
    }

    /** What the page shows the user on the next request (admin_error). */
    protected function message(): string
    {
        $error = session()->get('error');
        return $error instanceof \Illuminate\Support\MessageBag ? implode(' ', array_map(function ($messages) {
            return implode(' ', $messages);
        }, $error->toArray())) : strval(json_encode($error));
    }
}
