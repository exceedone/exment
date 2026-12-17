<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\EditableUserInfoType;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;

/**
 * The user setting page (auth/setting) saves the columns of the user table set "editable" there
 * (#3213): they were shown, but a change was not saved. Only those: a column only shown there, or
 * not on the page, is not changed by a value added to the request, and the login stays the user's.
 *
 * Every request is sent as ajax: a refusal then answers with a status instead of ending in exit.
 */
class UserSettingEditableColumnsTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();

        // user_name may be changed, user_code and email are only shown; two columns of a site:
        // one editable, one not on the page
        $this->setEditable('user_name', EditableUserInfoType::EDIT);
        $this->setEditable('user_code', EditableUserInfoType::VIEW);
        $this->setEditable('email', EditableUserInfoType::VIEW);
        $this->makeColumn('lineworks_uid', EditableUserInfoType::EDIT);
        $this->makeColumn('staff_rank', EditableUserInfoType::NONE);
        System::clearCache();
        System::clearRequestSession();
    }

    protected function tearDown(): void
    {
        // the columns are cached for the request; the rollback does not clear that
        System::clearCache();
        System::clearRequestSession();
        parent::tearDown();
    }

    private function userTable(): CustomTable
    {
        return CustomTable::getEloquent(SystemTableName::USER);
    }

    private function setEditable(string $column_name, string $type): void
    {
        $column = CustomColumn::where('custom_table_id', $this->userTable()->id)->where('column_name', $column_name)->firstOrFail();
        $column->setOption('editable_userinfo', $type);
        $column->save();
    }

    private function makeColumn(string $column_name, string $type): void
    {
        $column = new CustomColumn();
        $column->custom_table_id = $this->userTable()->id;
        $column->column_name = $column_name;
        $column->column_view_name = $column_name;
        $column->column_type = 'text';
        $column->options = ['index_enabled' => '0', 'editable_userinfo' => $type];
        $column->save();

        // on the form of the user table too, as a column added on the screen
        $form = CustomForm::getDefault($this->userTable());
        $form_block = $form->custom_form_blocks()->where('form_block_type', FormBlockType::DEFAULT)->firstOrFail();
        $form_column = new CustomFormColumn();
        $form_column->custom_form_block_id = $form_block->id;
        $form_column->form_column_type = FormColumnType::COLUMN;
        $form_column->form_column_target_id = $column->id;
        $form_column->row_no = 1;
        $form_column->column_no = 1;
        $form_column->width = 2;
        $form_column->order = 1000;
        $form_column->save();
    }

    /**
     * The record of a user of the test data, by its user code (not by the id of its login).
     */
    private function userOf(string $user_code): CustomValue
    {
        System::clearRequestSession();
        $user = $this->userTable()->getValueModel()->query()->withoutGlobalScopes()->get()
            ->first(function ($user) use ($user_code) {
                return $user->getValue('user_code') === $user_code;
            });
        $this->assertInstanceOf(CustomValue::class, $user, "the user {$user_code}");

        return $user;
    }

    private function loginOf(string $user_code): LoginUser
    {
        /** @var LoginUser $login_user */
        $login_user = LoginUser::query()->where('base_user_id', $this->userOf($user_code)->id)->firstOrFail();

        return $login_user;
    }

    private function loginAs(string $user_code): LoginUser
    {
        $login_user = $this->loginOf($user_code);
        $this->be($login_user);
        System::clearRequestSession();

        return $login_user;
    }

    /**
     * @param array<string, mixed> $data
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function putSetting(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->put(admin_url('auth/setting'), $data, self::AJAX);
    }

    /**
     * Saved: back to the page (an error is shown on the page, with status 200).
     *
     * @param \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function assertSaved(\Illuminate\Testing\TestResponse $response): void
    {
        $this->assertSame(302, $response->getStatusCode(), substr((string) $response->getContent(), 0, 3000));
    }

    public function testTheEditableColumnIsSaved(): void
    {
        $this->loginAs('user2');
        $before = $this->userOf('user2');

        $html = (string) $this->get(admin_url('auth/setting'))->assertOk()->getContent();
        $this->assertStringContainsString('name="base_user[value][lineworks_uid]"', $html);
        $this->assertStringNotContainsString('name="base_user[value][staff_rank]"', $html);

        $this->assertSaved($this->putSetting([
            'base_user' => ['value' => [
                'user_name' => 'user2 renamed',
                'lineworks_uid' => 'testuser',
            ]],
        ]));

        $after = $this->userOf('user2');
        $this->assertSame('testuser', $after->getValue('lineworks_uid'));
        $this->assertSame('user2 renamed', $after->getValue('user_name'));
        // the other values of the user are kept
        $this->assertSame($before->getValue('email'), $after->getValue('email'));

        // changed again
        $this->assertSaved($this->putSetting([
            'base_user' => ['value' => [
                'user_name' => 'user2 renamed',
                'lineworks_uid' => 'testuser2',
            ]],
        ]));
        $this->assertSame('testuser2', $this->userOf('user2')->getValue('lineworks_uid'));
    }

    public function testAColumnNotEditableIsNotChangedEvenIfSent(): void
    {
        $before = $this->userOf('user2');
        $before->setValue('staff_rank', 'A');
        $before->save();
        $this->loginAs('user2');

        foreach ([
            // only shown on the page
            ['user_code' => 'changed-code'],
            ['email' => 'changed@example.com'],
            // not on the page
            ['staff_rank' => 'Z'],
        ] as $sent) {
            $response = $this->putSetting([
                'base_user' => ['value' => array_merge([
                    'user_name' => $before->getValue('user_name'),
                ], $sent)],
            ]);
            // refused by the validation (a column only shown) or saved without it: both keep the value
            $this->assertContains($response->getStatusCode(), [200, 302, 422], substr((string) $response->getContent(), 0, 3000));

            $after = $this->userOf('user2');
            $this->assertSame($before->getValue('user_code'), $after->getValue('user_code'));
            $this->assertSame($before->getValue('email'), $after->getValue('email'));
            $this->assertSame('A', $after->getValue('staff_rank'));
        }

        // with an editable column, it is saved and the other is not
        $this->assertSaved($this->putSetting([
            'base_user' => ['value' => [
                'user_name' => $before->getValue('user_name'),
                'lineworks_uid' => 'testuser',
                'staff_rank' => 'Z',
            ]],
        ]));
        $after = $this->userOf('user2');
        $this->assertSame('testuser', $after->getValue('lineworks_uid'));
        $this->assertSame('A', $after->getValue('staff_rank'));
    }

    public function testTheLoginAndAnotherUserAreNotChanged(): void
    {
        $user2 = $this->userOf('user2');
        $user1 = $this->userOf('user1');
        $login = $this->loginOf('user2');
        $login_id = $login->id;
        $login_before = [strval($login->base_user_id), strval($login->login_type), strval($login->login_provider)];
        $user1_name = $user1->getValue('user_name');
        $this->loginAs('user2');

        $this->assertSaved($this->putSetting([
            'base_user' => ['value' => [
                'user_name' => $user2->getValue('user_name'),
                'lineworks_uid' => 'testuser',
            ], 'id' => $user1->id],
            // the login itself
            'base_user_id' => $user1->id,
            'login_type' => 'ldap',
            'login_provider' => 'other',
        ]));

        $this->assertSame('testuser', $this->userOf('user2')->getValue('lineworks_uid'));

        /** @var LoginUser $login_after */
        $login_after = LoginUser::query()->findOrFail($login_id);
        $this->assertSame($login_before, [strval($login_after->base_user_id), strval($login_after->login_type), strval($login_after->login_provider)]);

        // another user is not changed
        $user1_after = $this->userOf('user1');
        $this->assertSame($user1_name, $user1_after->getValue('user_name'));
        $this->assertNull($user1_after->getValue('lineworks_uid'));
    }

    public function testTheEditPageOfTheUserStillSaves(): void
    {
        $this->loginAs('admin');
        $user = $this->userOf('user2');

        $response = $this->put(admin_url("data/user/{$user->id}"), [
            'value' => [
                'user_code' => $user->getValue('user_code'),
                'user_name' => $user->getValue('user_name'),
                'email' => $user->getValue('email'),
                'lineworks_uid' => 'from-the-edit-page',
                'staff_rank' => 'B',
            ],
        ], self::AJAX);
        $content = (string) $response->getContent();
        $this->assertLessThan(400, $response->getStatusCode(), $content);
        $this->assertStringNotContainsString('"errors"', $content, $content);

        $after = $this->userOf('user2');
        $this->assertSame('from-the-edit-page', $after->getValue('lineworks_uid'));
        $this->assertSame('B', $after->getValue('staff_rank'));
    }
}
