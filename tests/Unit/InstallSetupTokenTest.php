<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Installer\DatabaseForm;
use Exceedone\Exment\Services\Installer\SetupToken;

/**
 * The web installer: the one-time setup token (EXMENT_SETUP_TOKEN_SHA256), and the database
 * password never sent back to the browser.
 */
class InstallSetupTokenTest extends UnitTestBase
{
    protected function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    protected function tearDown(): void
    {
        config(['exment.setup_token_sha256' => null]);
        parent::tearDown();
    }

    public function testNoTokenIsAskedWithoutTheSetting(): void
    {
        config(['exment.setup_token_sha256' => null]);
        $this->assertFalse(SetupToken::required());
        $this->assertTrue(SetupToken::passed());

        // not a sha256: as not set
        config(['exment.setup_token_sha256' => 'abc']);
        $this->assertFalse(SetupToken::required());
    }

    public function testTheTokenIsAskedWithTheSetting(): void
    {
        $hash = hash('sha256', 'Tok3nOfTheServer');
        config(['exment.setup_token_sha256' => strtoupper($hash)]);
        $this->assertTrue(SetupToken::required());
        $this->assertSame($hash, SetupToken::expectedHash());

        session()->forget(SetupToken::SESSION_KEY);
        $this->assertFalse(SetupToken::passed());
        SetupToken::pass();
        $this->assertTrue(SetupToken::passed());

        // another token on the server: the browser must give it again
        config(['exment.setup_token_sha256' => hash('sha256', 'another')]);
        $this->assertFalse(SetupToken::passed());
    }

    public function testTheTokenMatchesItsHashOnly(): void
    {
        $hash = hash('sha256', 'Tok3nOfTheServer');
        $this->assertTrue(SetupToken::matches('Tok3nOfTheServer', $hash));
        $this->assertTrue(SetupToken::matches(" Tok3nOfTheServer\n", $hash), 'copied with spaces');
        $this->assertFalse(SetupToken::matches('tok3nofttheserver', $hash));
        $this->assertFalse(SetupToken::matches('', $hash));
        $this->assertFalse(SetupToken::matches(null, $hash));
        $this->assertFalse(SetupToken::matches('Tok3nOfTheServer', null));
    }

    public function testAnEmptyPasswordKeepsTheOneSet(): void
    {
        $this->assertSame('new', DatabaseForm::passwordToUse('new', 'old'));
        $this->assertSame('old', DatabaseForm::passwordToUse('', 'old'));
        $this->assertSame('old', DatabaseForm::passwordToUse(null, 'old'));
        $this->assertSame('', DatabaseForm::passwordToUse('', ''));
        $this->assertNull(DatabaseForm::passwordToUse(null, null));
    }

    public function testThePasswordIsNeverInTheForm(): void
    {
        $view = $this->read('resources/views/install/database.blade.php');
        $this->assertStringNotContainsString("old('password'", $view);
        $this->assertStringNotContainsString('$password)', $view);
        $this->assertStringContainsString('name="password" value=""', $view);

        $form = $this->read('src/Services/Installer/DatabaseForm.php');
        $this->assertDoesNotMatchRegularExpression('/^\s*return back\(\)->withInput\(\)->/m', $form, 'the password is not flashed into the session');
        $this->assertStringContainsString("\$args['password'] = null;", $form);
    }

    public function testTheTokenFieldIsOnTheFirstPage(): void
    {
        $view = $this->read('resources/views/install/lang.blade.php');
        $this->assertStringContainsString('@if(!empty($setup_token_required))', $view);
        $this->assertStringContainsString('name="setup_token" class="form-control" value=""', $view);

        $service = $this->read('src/Services/Installer/InstallService.php');
        $this->assertStringContainsString('if (!SetupToken::passed()) {', $service);
    }
}
