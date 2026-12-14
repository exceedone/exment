<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Http;

/**
 * The host of the AI service of exments.com (ISS03119): only the setting
 * exment.ai_service.host (EXMENT_AI_SERVICE_HOST in .env), https://api.exments.com when it is
 * not set. Nothing reads it yet, so a page of the site sends no HTTP request to it (only the
 * new version check of packagist, Exment::fetchPackagistJson()).
 */
class AiServiceHostConfigTest extends FeatureTestBase
{
    private const ENV = 'EXMENT_AI_SERVICE_HOST';

    /**
     * The config file of the package, read again (with the env of the moment).
     *
     * @return array<string, mixed>
     */
    private function packageConfig(): array
    {
        return require exment_package_path('config/exment.php');
    }

    public function testTheDefaultHostIsApiExmentsCom(): void
    {
        $this->assertSame('https://api.exments.com', config('exment.ai_service.host'));

        $saved = [getenv(self::ENV), $_ENV[self::ENV] ?? null, $_SERVER[self::ENV] ?? null];
        try {
            putenv(self::ENV);
            unset($_ENV[self::ENV], $_SERVER[self::ENV]);
            $this->assertSame('https://api.exments.com', $this->packageConfig()['ai_service']['host']);
        } finally {
            $this->restoreEnv($saved);
        }
    }

    public function testTheHostIsTakenFromTheEnv(): void
    {
        $saved = [getenv(self::ENV), $_ENV[self::ENV] ?? null, $_SERVER[self::ENV] ?? null];
        try {
            putenv(self::ENV . '=https://ai.example.test');
            $_ENV[self::ENV] = 'https://ai.example.test';
            $_SERVER[self::ENV] = 'https://ai.example.test';
            $this->assertSame('https://ai.example.test', $this->packageConfig()['ai_service']['host']);
        } finally {
            $this->restoreEnv($saved);
        }
    }

    public function testAPageOfTheSiteSendsNoHttpRequest(): void
    {
        $this->initAllTest();
        Http::fake();

        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $this->get(admin_url(''))->assertOk();

        // the only request a page may send is the new version check of packagist (outside_api)
        Http::assertNotSent(fn ($request) => !str_contains((string) $request->url(), 'packagist.org/'));
    }

    /**
     * @param array{0: string|false, 1: mixed, 2: mixed} $saved
     */
    private function restoreEnv(array $saved): void
    {
        [$env, $envArray, $server] = $saved;
        putenv($env === false ? self::ENV : self::ENV . '=' . $env);
        if ($envArray === null) {
            unset($_ENV[self::ENV]);
        } else {
            $_ENV[self::ENV] = $envArray;
        }
        if ($server === null) {
            unset($_SERVER[self::ENV]);
        } else {
            $_SERVER[self::ENV] = $server;
        }
    }
}
