<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Installer\DatabaseForm;
use Exceedone\Exment\Services\Installer\SetupToken;
use Exceedone\Exment\Tests\DatabaseTransactions;

/**
 * The first setup (admin/initialize) asks for the setup token too, when the server asks for one
 * (EXMENT_SETUP_TOKEN_SHA256); and the database step keeps the password already set only for the
 * same server, database and user.
 * The system is put back to "installed, not initialized" inside the test transaction.
 */
class InitializeSetupTokenTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TOKEN = 'Tok3nOfTheServer';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::initialized(0);
        System::clearCache();
    }

    protected function tearDown(): void
    {
        config(['exment.setup_token_sha256' => null]);
        System::clearCache();
        parent::tearDown();
    }

    protected function askToken(): string
    {
        $hash = hash('sha256', static::TOKEN);
        config(['exment.setup_token_sha256' => $hash]);
        return $hash;
    }

    /**
     * A first setup that does not succeed: a success writes EXMENT_INITIALIZE into .env, which
     * would change the CI app for every later test (as InitializeScreenCoverageTest).
     *
     * @return array<string, string>
     */
    protected function administrator(): array
    {
        return [
            'user_code' => 'admin_by_token_test',
            'user_name' => 'Admin',
            'email' => 'admin_by_token_test@example.com',
        ];
    }

    public function testWithoutTheSettingTheInitializePageIsAsBefore(): void
    {
        config(['exment.setup_token_sha256' => null]);

        $html = (string) $this->get(admin_url('initialize'))->assertOk()->getContent();
        $this->assertStringContainsString('name="user_code"', $html);
        $this->assertStringNotContainsString('name="setup_token"', $html);
    }

    public function testWithTheSettingTheInitializePageAsksForTheTokenFirst(): void
    {
        $this->askToken();

        $html = (string) $this->get(admin_url('initialize'))->assertOk()->getContent();
        $this->assertStringContainsString('name="setup_token"', $html);
        $this->assertStringContainsString('action="' . admin_url('initialize') . '"', $html);
        $this->assertStringNotContainsString('name="user_code"', $html);
        $this->assertStringNotContainsString('name="password"', $html);
    }

    public function testAPostWithoutTheTokenSavesNothing(): void
    {
        $this->askToken();
        $users = LoginUser::count();

        // the whole first setup posted directly, without the token
        $this->post(admin_url('initialize'), $this->administrator() + [
            'password' => 'Admin1234!',
            'password_confirmation' => 'Admin1234!',
        ])->assertRedirect(admin_url('initialize'))
            ->assertSessionHasErrors(['setup_token'])
            ->assertSessionMissing(SetupToken::SESSION_KEY);

        // a wrong token
        $this->post(admin_url('initialize'), ['setup_token' => 'wrong'] + $this->administrator())
            ->assertRedirect(admin_url('initialize'))
            ->assertSessionHasErrors(['setup_token'])
            ->assertSessionMissing(SetupToken::SESSION_KEY);

        $this->assertSame($users, LoginUser::count());
        System::clearCache();
        $this->assertFalse(boolval(System::initialized()));
    }

    public function testTheRightTokenOpensTheInitializePage(): void
    {
        $hash = $this->askToken();

        $this->post(admin_url('initialize'), ['setup_token' => static::TOKEN])
            ->assertRedirect(admin_url('initialize'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas(SetupToken::SESSION_KEY, $hash);

        $html = (string) $this->get(admin_url('initialize'))->assertOk()->getContent();
        $this->assertStringContainsString('name="user_code"', $html);
        $this->assertStringNotContainsString('name="setup_token"', $html);
    }

    public function testOnceAcceptedThePostIsTheFirstSetup(): void
    {
        $hash = $this->askToken();
        $users = LoginUser::count();

        // accepted: the post goes to the first setup, whose validation answers (not the token)
        $this->withSession([SetupToken::SESSION_KEY => $hash])
            ->post(admin_url('initialize'), [])
            ->assertRedirect()
            ->assertSessionHasErrors(['user_code', 'user_name', 'email', 'password'])
            ->assertSessionDoesntHaveErrors(['setup_token']);

        $this->assertSame($users, LoginUser::count());
    }

    public function testTheDatabasePasswordIsKeptForTheSameConnectionOnly(): void
    {
        $current = [
            'host' => 'db.example.invalid',
            'port' => '3306',
            'database' => 'exment',
            'username' => 'exment_user',
            'password' => 'SecretOfTheEnv',
        ];
        $entered = [
            'connection' => 'mysql',
            'host' => 'db.example.invalid',
            'port' => '3306',
            'database' => 'exment',
            'username' => 'exment_user',
            'password' => '',
        ];

        // the same everything: the password of the .env is kept
        $this->assertSame('SecretOfTheEnv', DatabaseForm::currentPasswordFor($entered, $current));
        $this->assertSame('SecretOfTheEnv', DatabaseForm::passwordToUse('', DatabaseForm::currentPasswordFor($entered, $current)));
        // a port as a number in the config
        $this->assertSame('SecretOfTheEnv', DatabaseForm::currentPasswordFor($entered, ['port' => 3306] + $current));

        // a changed host, port, database or user: an empty password stays empty
        foreach (['host' => 'other.example.invalid', 'port' => '3307', 'database' => 'other', 'username' => 'other'] as $key => $value) {
            $changed = array_merge($entered, [$key => $value]);
            $this->assertNull(DatabaseForm::currentPasswordFor($changed, $current), $key);
            $this->assertSame('', DatabaseForm::passwordToUse('', DatabaseForm::currentPasswordFor($changed, $current)), $key);
        }

        // a password entered is always the one used
        $this->assertSame('typed', DatabaseForm::passwordToUse('typed', DatabaseForm::currentPasswordFor($entered, $current)));
    }
}
