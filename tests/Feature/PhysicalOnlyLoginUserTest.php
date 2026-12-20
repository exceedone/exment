<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Enums\NotifySavedType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Providers\LoginUserProvider;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\ValueKey;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The login user on a site whose users table keeps no JSON copy of its single-valued columns (the system tables of a
 * new site physical only, EXMENT_TEST_FORCE_PHYSICAL_ONLY=all): the user is found by its code and its email
 * (LoginUserProvider), the login works, the base user and its label are read, the keys of the users table are its
 * typed columns, and what reads the login user (the name of a comment or share notification) has it.
 *
 * On any other site (the users table with its JSON copy) the same checks run on that table, and must hold as well.
 */
class PhysicalOnlyLoginUserTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const PASSWORD = 'Physonly-test-1234';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    public function testTheLoginUserIsFoundAndRead(): void
    {
        $users = CustomTable::getEloquent(SystemTableName::USER);
        $this->assertInstanceOf(CustomTable::class, $users);
        $code = 'physonly_' . short_uuid();
        $email = $code . '@example.com';

        /** @var CustomValue $user */
        $user = $users->getValueModel();
        $user->setValue(['user_code' => $code, 'user_name' => 'Name ' . $code, 'email' => $email]);
        $user->saved_notify(false);
        $user->save();
        $loginUser = new LoginUser();
        $loginUser->base_user_id = $user->id;
        $loginUser->password = self::PASSWORD;
        $loginUser->save();

        $users = $this->freshUsers();
        $raw = json_decode((string)DB::table(getDBTableName($users))->where('id', $user->id)->value('value'), true);
        $raw = is_array($raw) ? $raw : [];
        $codeColumn = CustomColumn::getEloquent('user_code', $users);
        $this->assertInstanceOf(CustomColumn::class, $codeColumn);
        if (ShadowlessQuery::appliesTo($users)) {
            // the users table without the JSON copy: the code is in its typed column only, every key reads it there
            $this->assertArrayNotHasKey('user_code', $raw, 'no JSON copy of the user code');
            $pcol = PhysicalNaming::stagingColumn($codeColumn);
            $this->assertTrue(str_starts_with($codeColumn->getQueryKey(), $pcol), 'getQueryKey: the typed column');
            $this->assertTrue(str_starts_with(ValueKey::of(SystemTableName::USER, 'user_code'), $pcol), 'ValueKey: the typed column');
        } else {
            $this->assertSame($code, $raw['user_code'] ?? null);
        }

        // found by the code and by the email
        foreach ([$code, $email] as $username) {
            $found = LoginUserProvider::findByCredential(['username' => $username, 'login_type' => LoginType::PURE]);
            $this->assertInstanceOf(LoginUser::class, $found, "found by $username");
            $this->assertSame(intval($loginUser->id), intval($found->id), "found by $username");
        }
        $this->assertSame([intval($user->id)], $users->getValueModel()->query()->where(ValueKey::of(SystemTableName::USER, 'email'), $email)->pluck('id')->map(fn ($id) => intval($id))->all());

        // the login, the base user and what reads it
        app('auth')->forgetGuards();
        $this->assertTrue(Auth::guard('admin')->attempt(['username' => $code, 'password' => self::PASSWORD, 'login_type' => LoginType::PURE]));
        $login = \Exment::user();
        $this->assertInstanceOf(LoginUser::class, $login);
        $base = $login->base_user;
        $this->assertInstanceOf(CustomValue::class, $base);
        $this->assertSame($code, $base->getValue('user_code'));
        $this->assertSame('Name ' . $code, $base->getValue('user_name'));
        $this->assertSame('Name ' . $code, $base->label);
        $this->assertSame($code, $login->user_code);
        $this->assertSame($email, $login->email);
        foreach ([NotifySavedType::COMMENT, NotifySavedType::SHARE] as $type) {
            $enum = NotifySavedType::getEnum($type);
            $this->assertInstanceOf(NotifySavedType::class, $enum);
            $this->assertSame('Name ' . $code, $enum->getTargetUserName($base), "the user of a $type notification");
        }
    }

    private function freshUsers(): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $users = CustomTable::getEloquent(SystemTableName::USER);
        $this->assertInstanceOf(CustomTable::class, $users);
        return $users;
    }
}
