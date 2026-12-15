<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\ExmentServiceProvider;
use Exceedone\Exment\Services\Ai\AiEndpoint;
use Exceedone\Exment\Services\ConfigDefaults;

/**
 * A site with its own config/exment.php, made by an older version: the settings added later inside
 * an array the site has (as 'ai_agent') are filled in from the package, so a line of .env as
 * EXMENT_AI_ALLOW_PRIVATE_BASE_URL=false is read. What the site has set is kept, and a list of the
 * site replaces the list of the package.
 */
class ConfigDefaultsTest extends UnitTestBase
{
    private const ENV = 'EXMENT_AI_ALLOW_PRIVATE_BASE_URL';

    /** @var array<mixed> */
    private $keptExment = [];

    /** @var array<mixed> */
    private $keptMeilisearch = [];

    /** @var array<string, mixed> */
    private $keptEnv = [];

    /** @var string|null */
    private $cachePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keptExment = (array) config('exment');
        $this->keptMeilisearch = (array) config('meilisearch');
        $this->keptEnv = [
            'server' => $_SERVER[self::ENV] ?? null,
            'env' => $_ENV[self::ENV] ?? null,
            'getenv' => getenv(self::ENV),
            'cache_server' => $_SERVER['APP_CONFIG_CACHE'] ?? null,
            'cache_env' => $_ENV['APP_CONFIG_CACHE'] ?? null,
            'cache_getenv' => getenv('APP_CONFIG_CACHE'),
        ];
        AiEndpoint::$resolver = fn (string $host) => [
            'public.test' => ['93.184.216.34'],
            'ollama.test' => ['192.168.1.10'],
            'nat64private.test' => ['64:ff9b::a00:5'],
        ][$host] ?? [];
        ConfigDefaults::reset();
    }

    protected function tearDown(): void
    {
        $this->env(self::ENV, $this->keptEnv['server'], $this->keptEnv['env'], $this->keptEnv['getenv']);
        $this->env('APP_CONFIG_CACHE', $this->keptEnv['cache_server'], $this->keptEnv['cache_env'], $this->keptEnv['cache_getenv']);
        if (isset($this->cachePath)) {
            @unlink($this->cachePath);
        }
        AiEndpoint::$resolver = null;
        ConfigDefaults::reset();
        config(['exment' => $this->keptExment, 'meilisearch' => $this->keptMeilisearch]);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- the rule

    public function testAMissingSettingInsideAnArrayOfTheSiteGetsTheValueOfThePackage(): void
    {
        $package = [
            'top' => 'package',
            'new_top' => 'package',
            'group' => [
                'old' => 'package',
                'new' => 'package',
                'inner' => ['old' => 1, 'new' => 2],
                'new_inner' => ['a' => 1],
            ],
        ];
        $site = [
            'top' => 'site',
            'group' => [
                'old' => 'site',
                'inner' => ['old' => 10],
                'only_site' => 'site',
            ],
            'only_site' => 'site',
        ];
        $filled = ConfigDefaults::fill($site, $package);

        $this->assertSame('site', $filled['top']);
        $this->assertSame('package', $filled['new_top']);
        $this->assertSame('site', $filled['only_site']);
        $this->assertSame('site', $filled['group']['old'], 'what the site set is kept');
        $this->assertSame('package', $filled['group']['new'], 'a setting added later');
        $this->assertSame(['old' => 10, 'new' => 2], $filled['group']['inner'], 'two levels down too');
        $this->assertSame(['a' => 1], $filled['group']['new_inner']);
        $this->assertSame('site', $filled['group']['only_site']);
    }

    public function testAValueTheSiteSetIsKeptWhateverItIs(): void
    {
        $package = ['group' => ['a' => 'package', 'b' => true, 'c' => 5, 'd' => ['x' => 1], 'e' => ['x' => 1], 'f' => 'package']];
        $site = ['group' => ['a' => null, 'b' => false, 'c' => 0, 'd' => [], 'e' => 'text', 'f' => ['x' => 1]]];
        $this->assertSame($site, ConfigDefaults::fill($site, $package));
        // a site without the array at all gets the whole array of the package (as before)
        $this->assertSame($package, ConfigDefaults::fill([], $package));
        // an array of the site where the package has a single value, or nothing
        $this->assertSame(['group' => ['x' => 1], 'own' => ['y' => 2]], ConfigDefaults::fill(['group' => ['x' => 1], 'own' => ['y' => 2]], ['group' => 'text']));
    }

    public function testAListOfTheSiteReplacesTheListOfThePackage(): void
    {
        $package = [
            'hosts' => ['a.example', 'b.example'],
            'group' => [
                'list' => ['one', 'two', 'three'],
                'by_name' => ['first/*' => ['id', 'secret'], 'second/*' => ['code']],
                'numbers' => [5 => 'five', 7 => 'seven'],
                'mixed' => ['name' => 'package', 0 => 'zero', 'new' => 'package'],
            ],
        ];
        $site = [
            'hosts' => ['c.example'],
            'group' => [
                'list' => ['one'],
                'by_name' => ['first/*' => ['id']],
                'numbers' => [5 => 'FIVE'],
                'mixed' => ['name' => 'site'],
            ],
        ];
        $filled = ConfigDefaults::fill($site, $package);

        $this->assertSame(['c.example'], $filled['hosts']);
        $this->assertSame(['one'], $filled['group']['list'], 'a list is one value: nothing of the package is added');
        $this->assertSame(['id'], $filled['group']['by_name']['first/*'], 'a list inside an array of names too');
        $this->assertSame(['code'], $filled['group']['by_name']['second/*'], 'a name that is missing is added');
        $this->assertSame([5 => 'FIVE'], $filled['group']['numbers'], 'numbers as keys: one value');
        $this->assertSame(['name' => 'site'], $filled['group']['mixed'], 'a number among the keys of the package: one value');
        // an empty list of the site stays empty
        $this->assertSame(['group' => ['list' => []]], ConfigDefaults::fill(['group' => ['list' => []]], ['group' => ['list' => ['one']]]));
    }

    public function testTheExceptionsOfTheRule(): void
    {
        $package = ConfigDefaults::package('exment');
        $site = [
            'operation_log' => [
                'mask_columns' => ['my_secret'],
                'mask_columns_by_uri' => ['api_setting*' => ['id'], 'oauth/*' => []],
                'mask_path_prefixes' => ['api_setting' => true],
            ],
            'ai_agent' => [
                'openai' => ['models' => ['my-model' => ['tools' => true]]],
                'gemini' => ['api_key' => 'site-key'],
                'prices' => ['claude-opus-5-5' => ['input' => 1.0, 'output' => 2.0], 'my-model' => ['input' => 0.5, 'output' => 0.5]],
            ],
        ];
        $filled = ConfigDefaults::fill($site, $package);

        // the operation log: a list of the site is the list; a pattern the site does not have is masked as in the package
        $this->assertSame(['my_secret'], $filled['operation_log']['mask_columns']);
        $this->assertSame(['id'], $filled['operation_log']['mask_columns_by_uri']['api_setting*']);
        $this->assertSame([], $filled['operation_log']['mask_columns_by_uri']['oauth/*'], 'switched off by the site: stays off');
        $this->assertSame(
            $package['operation_log']['mask_columns_by_uri']['mail_oauth_setting/*'],
            $filled['operation_log']['mask_columns_by_uri']['mail_oauth_setting/*']
        );
        // REPLACED: removing an entry means something
        $this->assertSame(['api_setting' => true], $filled['operation_log']['mask_path_prefixes']);
        $this->assertSame(['my-model' => ['tools' => true]], $filled['ai_agent']['openai']['models']);
        $this->assertSame($package['ai_agent']['openai']['base_url'], $filled['ai_agent']['openai']['base_url']);
        $this->assertArrayHasKey('base_url', $filled['ai_agent']['openai']);
        $this->assertSame('site-key', $filled['ai_agent']['gemini']['api_key']);
        $this->assertSame($package['ai_agent']['gemini']['models'], $filled['ai_agent']['gemini']['models'], 'not written by the site: the models of the package');
        // ENTRIES: a model without a price gets one; a price of the site is not filled inside
        $this->assertSame(['input' => 1.0, 'output' => 2.0], $filled['ai_agent']['prices']['claude-opus-5-5']);
        $this->assertSame(['input' => 0.5, 'output' => 0.5], $filled['ai_agent']['prices']['my-model']);
        $this->assertSame($package['ai_agent']['prices']['claude-sonnet-5-5'], $filled['ai_agent']['prices']['claude-sonnet-5-5']);

        foreach (array_merge(ConfigDefaults::REPLACED, ConfigDefaults::ENTRIES) as $path) {
            $this->assertTrue(ConfigDefaults::isSettings(ConfigDefaults::packageValue($path)), $path . ' is an array with names in the config of the package');
        }
    }

    // ---------------------------------------------------------------- the site with an older config/exment.php

    public function testTheProviderFillsTheConfigOfASiteMadeByAnOlderVersion(): void
    {
        $package = ConfigDefaults::package('exment');
        // config/exment.php of the site: 'ai_agent' and 'backup_info' as an older version wrote them
        config(['exment.ai_agent' => $this->olderAiAgent(), 'exment.backup_info' => ['mysql_dir' => '/opt/mysql/bin', 'def_file' => 'site.sql']]);
        $this->assertNull(config('exment.ai_agent.allow_private_base_url'), 'the case: the key is missing');
        $this->assertNull(config('exment.ai_agent.openai.models'));

        $this->fillByProvider();

        $this->assertSame($package['ai_agent']['allow_private_base_url'], config('exment.ai_agent.allow_private_base_url'));
        $this->assertSame($package['ai_agent']['retry_wait_ms'], config('exment.ai_agent.retry_wait_ms'));
        $this->assertSame($package['ai_agent']['openai'], config('exment.ai_agent.openai'));
        $this->assertSame($package['ai_agent']['gemini'], config('exment.ai_agent.gemini'));
        $this->assertTrue(array_key_exists('vision_models', (array) config('exment.ai_agent')));
        $this->assertTrue(array_key_exists('exclude_data_tables', (array) config('exment.backup_info')));
        // what the site set
        $this->assertSame('site-model', config('exment.ai_agent.model'));
        $this->assertSame(45, config('exment.ai_agent.timeout'));
        $this->assertSame('site-key', config('exment.ai_agent.anthropic.api_key'));
        $this->assertSame(['input' => 9.0, 'output' => 9.0], config('exment.ai_agent.prices.claude-opus-5-5'));
        $this->assertSame('/opt/mysql/bin', config('exment.backup_info.mysql_dir'));
        $this->assertSame('site.sql', config('exment.backup_info.def_file'));
        // twice: the same
        $once = config('exment');
        $this->fillByProvider();
        $this->assertSame($once, config('exment'));
    }

    public function testTheLineOfEnvIsReadOnASiteWithAnOlderConfig(): void
    {
        config(['exment.ai_agent' => $this->olderAiAgent()]);
        // before the fill: the key is missing, and the addresses were all taken
        $this->env(self::ENV, 'false', 'false', 'false');
        ConfigDefaults::reset();

        $this->fillByProvider();

        $this->assertFalse(config('exment.ai_agent.allow_private_base_url'), 'EXMENT_AI_ALLOW_PRIVATE_BASE_URL=false reaches the config');
        $this->assertPrivateRefused();
    }

    public function testWithoutTheLineOfEnvALocalLlmIsAllowed(): void
    {
        config(['exment.ai_agent' => $this->olderAiAgent()]);
        $this->env(self::ENV, null, null, false);
        ConfigDefaults::reset();

        $this->fillByProvider();

        $this->assertTrue(config('exment.ai_agent.allow_private_base_url'));
        $this->assertPrivateAllowed();
    }

    public function testACachedConfigIsNotFilledWhileRunning(): void
    {
        // as mergeConfigFrom(): "php artisan config:cache" wrote the settings, nothing is merged again
        $this->cachePath = sys_get_temp_dir() . '/exment_config_defaults_' . uniqid('', true) . '.php';
        file_put_contents($this->cachePath, '<?php return [];');
        $this->env('APP_CONFIG_CACHE', $this->cachePath, $this->cachePath, $this->cachePath);
        $this->assertTrue(app()->configurationIsCached());
        config(['exment.ai_agent' => $this->olderAiAgent()]);

        $this->fillByProvider();

        $this->assertNull(config('exment.ai_agent.allow_private_base_url'));
        $this->assertSame($this->olderAiAgent(), config('exment.ai_agent'));
    }

    // ---------------------------------------------------------------- the switch of the private addresses, on its own

    public function testAConfigWithoutTheKeyTakesTheValueOfThePackageNotAllowed(): void
    {
        // a config cache made before the key existed: the fill did not run
        config(['exment.ai_agent' => $this->olderAiAgent()]);
        $this->assertNull(config('exment.ai_agent.allow_private_base_url'));

        // the environment says false: refused, without the key in the config
        $this->env(self::ENV, 'false', 'false', 'false');
        ConfigDefaults::reset();
        $this->assertFalse(ConfigDefaults::value('exment.ai_agent.allow_private_base_url'));
        $this->assertFalse(AiEndpoint::privateAllowed());
        $this->assertPrivateRefused();

        // nothing set: the default of the package (a local LLM)
        $this->env(self::ENV, null, null, false);
        ConfigDefaults::reset();
        $this->assertTrue(AiEndpoint::privateAllowed());
        $this->assertPrivateAllowed();
    }

    public function testTheSwitchAllowsOnlyWhenItSaysSo(): void
    {
        foreach ([[true, true], [1, true], ['1', true], ['true', true], ['on', true], ['yes', true],
            [false, false], [0, false], ['0', false], ['false', false], ['off', false], ['no', false], ['', false], ['disabled', false]] as [$value, $allowed]) {
            config(['exment.ai_agent.allow_private_base_url' => $value]);
            $this->assertSame($allowed, AiEndpoint::privateAllowed(), var_export($value, true));
        }
        config(['exment.ai_agent.allow_private_base_url' => false]);
        $this->assertPrivateRefused();
        config(['exment.ai_agent.allow_private_base_url' => true]);
        $this->assertPrivateAllowed();
    }

    // ---------------------------------------------------------------- helpers

    private function assertPrivateRefused(): void
    {
        foreach (['http://127.0.0.1:11434/v1', 'https://127.0.0.1/v1', 'http://10.0.0.5:11434/v1', 'https://10.0.0.5/v1', 'http://192.168.1.10/v1',
            'http://[::1]:11434/v1', 'https://[64:ff9b::10.0.0.5]/v1', 'https://[64:ff9b::7f00:1]/v1', 'https://nat64private.test/v1',
            'http://ollama.test:11434/v1'] as $url) {
            $this->assertSame(AiEndpoint::PRIVATE_BLOCKED, AiEndpoint::refusal($url), $url);
        }
        $this->assertNull(AiEndpoint::refusal('https://public.test/v1'), 'a public address with https is taken');
        $this->assertNull(AiEndpoint::refusal('https://8.8.8.8/v1'));
        $this->assertNull(AiEndpoint::refusal('https://api.openai.com/v1'));
    }

    private function assertPrivateAllowed(): void
    {
        foreach (['http://127.0.0.1:11434/v1', 'http://10.0.0.5:11434/v1', 'http://ollama.test:11434/v1', 'https://nat64private.test/v1'] as $url) {
            $this->assertNull(AiEndpoint::refusal($url), $url);
        }
        $this->assertNull(AiEndpoint::refusal('https://public.test/v1'));
        $this->assertSame(AiEndpoint::BLOCKED, AiEndpoint::refusal('http://169.254.169.254/'), 'the metadata of a cloud: never');
    }

    /**
     * 'ai_agent' as a version before the other providers wrote it: no openai, no gemini, no
     * allow_private_base_url, no retry_wait_ms, no vision_models.
     *
     * @return array<string, mixed>
     */
    private function olderAiAgent(): array
    {
        return [
            'provider' => 'anthropic',
            'model' => 'site-model',
            'effort' => 'medium',
            'fallbacks' => '',
            'anthropic' => ['api_key' => 'site-key', 'base_url' => null],
            'timeout' => 45,
            'max_retries' => 2,
            'max_input_tokens' => 50000,
            'max_output_tokens' => 16000,
            'max_tool_calls' => 10,
            'max_cost_per_run' => 1.0,
            'monthly_cost_limit' => 0,
            'keep_full_text' => false,
            'keep_full_text_days' => 30,
            'prices' => [
                'claude-opus-5-5' => ['input' => 9.0, 'output' => 9.0],
            ],
        ];
    }

    /**
     * The fill of the service provider, as register() runs it after mergeConfigFrom().
     */
    private function fillByProvider(): void
    {
        $provider = new ExmentServiceProvider(app());
        $method = new \ReflectionMethod($provider, 'fillConfigDefaults');
        $method->invoke($provider);
    }

    /**
     * A variable of the environment as env() reads it (null / false: not set).
     *
     * @param string|null $server
     * @param string|null $env
     * @param string|false|null $getenv
     */
    private function env(string $name, $server, $env, $getenv): void
    {
        if (is_null($server)) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }
        if (is_null($env)) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
        if (is_string($getenv)) {
            putenv($name . '=' . $getenv);
        } else {
            putenv($name);
        }
    }
}
