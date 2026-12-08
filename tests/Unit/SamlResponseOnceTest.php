<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Login\Saml\SamlAuthOnce;
use Exceedone\Exment\Services\Login\Saml\SamlResponseOnce;
use OneLogin\Saml2\Auth;

/**
 * A SAML response is accepted once: the IDs of the response and of its assertion are kept until
 * the assertion expires.
 */
class SamlResponseOnceTest extends UnitTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(Auth::class) || !class_exists('\\Aacotroneo\\Saml2\\Saml2Auth')) {
            $this->markTestSkipped('onelogin/php-saml or aacotroneo/laravel-saml2 is not installed.');
        }
    }

    /**
     * An Auth of onelogin after a valid response with these IDs.
     */
    protected function auth(?string $messageId, ?string $assertionId, ?int $notOnOrAfter = null): Auth
    {
        $auth = $this->createStub(Auth::class);
        $auth->method('getLastMessageId')->willReturn($messageId);
        $auth->method('getLastAssertionId')->willReturn($assertionId);
        $auth->method('getLastAssertionNotOnOrAfter')->willReturn($notOnOrAfter ?? time() + 300);
        $auth->method('getErrors')->willReturn([]);
        $auth->method('isAuthenticated')->willReturn(true);
        return $auth;
    }

    protected function id(): string
    {
        return '_' . bin2hex(random_bytes(16));
    }

    public function testTheSameResponseIsAcceptedOnce(): void
    {
        $message = $this->id();
        $assertion = $this->id();
        $this->assertTrue(SamlResponseOnce::accept($this->auth($message, $assertion)));
        $this->assertFalse(SamlResponseOnce::accept($this->auth($message, $assertion)));
    }

    public function testAnotherResponseIsAccepted(): void
    {
        $this->assertTrue(SamlResponseOnce::accept($this->auth($this->id(), $this->id())));
        $this->assertTrue(SamlResponseOnce::accept($this->auth($this->id(), $this->id())));
    }

    public function testTheSameAssertionInAnotherResponseIsRefused(): void
    {
        $assertion = $this->id();
        $this->assertTrue(SamlResponseOnce::accept($this->auth($this->id(), $assertion)));
        $this->assertFalse(SamlResponseOnce::accept($this->auth($this->id(), $assertion)));
    }

    public function testAResponseWithoutIdsIsRefused(): void
    {
        $this->assertFalse(SamlResponseOnce::accept($this->auth(null, null)));
        $this->assertFalse(SamlResponseOnce::accept($this->auth('', '')));
    }

    public function testTheIdsAreKeptUntilTheAssertionExpires(): void
    {
        $this->assertSame(SamlResponseOnce::MIN_SECONDS, SamlResponseOnce::seconds(time() - 3600));
        $this->assertSame(SamlResponseOnce::MAX_SECONDS, SamlResponseOnce::seconds(null));
        $this->assertSame(SamlResponseOnce::MAX_SECONDS, SamlResponseOnce::seconds(time() + 7 * 86400));
        $seconds = SamlResponseOnce::seconds(time() + 3600);
        $this->assertGreaterThanOrEqual(3600 + SamlResponseOnce::CLOCK_DRIFT - 2, $seconds);
        $this->assertLessThanOrEqual(3600 + SamlResponseOnce::CLOCK_DRIFT, $seconds);
    }

    public function testTheAssertionConsumerServiceRefusesTheSecondTime(): void
    {
        $message = $this->id();
        $assertion = $this->id();
        $first = $this->acs($message, $assertion);
        $this->assertNull($first);

        $second = $this->acs($message, $assertion);
        $this->assertIsArray($second);
        $this->assertSame('Could not authenticate', $second['error']);
    }

    /**
     * The assertion consumer service for a valid response with these IDs.
     *
     * @return array<string, mixed>|null
     */
    protected function acs(string $message, string $assertion): ?array
    {
        return (new SamlAuthOnce($this->auth($message, $assertion)))->acs();
    }
}
