<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\System;
use League\OAuth2\Server\AuthorizationServer;

/**
 * The authorization server of OAuth is made when a token is asked for, not when the application
 * boots. Made at boot it read the keys of OAuth and needed APP_KEY on every request and every
 * artisan command: with Passport 13, a site with the API on and a key missing could not run
 * any command, key:generate and passport:keys among them. Exment's grants are added when it is made.
 */
class OAuthServerMadeWhenUsedTest extends UnitTestBase
{
    public function testTheServerIsNotMadeAtBoot(): void
    {
        $this->assertTrue(boolval(System::api_available()), 'the API is on in the test data');
        $this->assertFalse($this->app->resolved(AuthorizationServer::class), 'not made by the boot of the providers');
    }

    public function testExmentsGrantsAreOnTheServerWhenItIsMade(): void
    {
        $server = $this->app->make(AuthorizationServer::class);
        $property = new \ReflectionProperty(AuthorizationServer::class, 'enabledGrantTypes');
        $grants = array_keys((array) $property->getValue($server));

        $this->assertContains('api_key', $grants, 'the grant of the API keys');
        $this->assertContains('password', $grants, 'the password grant of Exment');
    }
}
