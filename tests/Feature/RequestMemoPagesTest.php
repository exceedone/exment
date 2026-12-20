<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The pages a user opens every day make the features of Exment (Features::core()) once in the
 * request (8.0 made them 53 times on the dashboard of a site with 7 plugins), and show the same
 * as before.
 */
class RequestMemoPagesTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        Features::reset();
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function coreBuilds(): int
    {
        $property = new \ReflectionProperty(Features::class, 'coreBuilds');
        return intval($property->getValue());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pages(): array
    {
        return [
            'dashboard' => [''],
            'grid' => ['data/' . TestDefine::TESTDATA_TABLE_NAME_VIEW_ALL],
            'search' => ['search?query=' . rawurlencode('テスト')],
        ];
    }

    #[DataProvider('pages')]
    public function testThePageMakesTheFeaturesOnce(string $path): void
    {
        foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER1] as $loginId) {
            $this->be(LoginUser::findOrFail($loginId));
            // as at the start of a request
            Features::reset();
            System::clearRequestSession();
            $before = $this->coreBuilds();
            $response = $this->get(admin_url($path));
            $this->assertContains($response->getStatusCode(), [200, 302], "$path as $loginId");
            $builds = $this->coreBuilds() - $before;
            fwrite(STDERR, sprintf("\n[request memo] /admin/%s as %s: Features::core() made %d time(s)\n", $path, $loginId, $builds));
            $this->assertLessThanOrEqual(1, $builds, "/admin/$path as $loginId");
        }
    }
}
