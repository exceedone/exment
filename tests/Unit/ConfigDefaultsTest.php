<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\ExmentServiceProvider;
use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Services\ConfigDefaults;

/**
 * A site with its own config/exment.php, made by an older version: the settings added later inside
 * an array the site has (as 'backup_info', 'safety_check', 'operation_log') are filled in from the
 * package, so a line of .env as EXMENT_SAFETY_CHECK_WATCH_INTERVAL=10 is read. What the site has set
 * is kept, and a list of the site replaces the list of the package.
 */
class ConfigDefaultsTest extends UnitTestBase
{
    private const ENV = 'EXMENT_SAFETY_CHECK_WATCH_INTERVAL';

    /** @var array<mixed> */
    private $keptExment = [];

    /** @var array<mixed> */
    private $keptMeilisearch = [];

    /** @var array<string, mixed> */
    private $keptEnv = [];

    /** @var bool */
    private $keptCached = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keptExment = (array) config('exment');
        $this->keptMeilisearch = (array) config('meilisearch');
        $this->keptEnv = [
            'server' => $_SERVER[self::ENV] ?? null,
            'env' => $_ENV[self::ENV] ?? null,
            'getenv' => getenv(self::ENV),
        ];
        $this->keptCached = app()->configurationIsCached();
        ConfigDefaults::reset();
    }

    protected function tearDown(): void
    {
        $this->env(self::ENV, $this->keptEnv['server'], $this->keptEnv['env'], $this->keptEnv['getenv']);
        app()->instance('config_loaded_from_cache', $this->keptCached);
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

    public function testTheListsOfTheConfigOfThePackageAreNotMerged(): void
    {
        $package = ConfigDefaults::package('exment');
        $site = [
            'recaptcha_skip_ips' => ['203.0.113.7'],
            'api_strict_content_type_multipart' => [],
            'notify_webhook_retry_seconds' => [5],
            'operation_log' => ['mask_columns' => ['my_secret']],
            'secrets' => ['map' => ['MY_NAME' => ['database.connections.mysql.password']]],
            'document_layout' => ['number_formats' => ['invoice' => 'INV-{SEQ:4}']],
        ];
        $filled = ConfigDefaults::fill($site, $package);

        $this->assertSame(['203.0.113.7'], $filled['recaptcha_skip_ips']);
        $this->assertSame([], $filled['api_strict_content_type_multipart']);
        $this->assertSame([5], $filled['notify_webhook_retry_seconds']);
        $this->assertSame(['my_secret'], $filled['operation_log']['mask_columns'], 'the names of the package are not added to the list of the site');
        $this->assertSame(['MY_NAME' => ['database.connections.mysql.password']], $filled['secrets']['map']);
        $this->assertSame(['invoice' => 'INV-{SEQ:4}'], $filled['document_layout']['number_formats']);
        // around them, what the site does not have is there
        $this->assertSame($package['secrets']['provider'], $filled['secrets']['provider']);
        $this->assertSame($package['document_layout']['font_files'], $filled['document_layout']['font_files']);
        $this->assertSame($package['operation_log']['mask_path_prefixes'], $filled['operation_log']['mask_path_prefixes']);

        $meili = ConfigDefaults::package('meilisearch');
        $filledMeili = ConfigDefaults::fill(['settings' => ['searchable_attributes' => ['label'], 'synonyms' => ['pc' => ['computer']]]], $meili, 'meilisearch');
        $this->assertSame(['label'], $filledMeili['settings']['searchable_attributes']);
        $this->assertSame(['pc' => ['computer']], $filledMeili['settings']['synonyms']);
        $this->assertSame($meili['settings']['typo_one'], $filledMeili['settings']['typo_one']);
        $this->assertSame($meili['filter'], $filledMeili['filter']);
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
        $this->assertSame(
            $package['operation_log']['mask_columns_by_uri']['auth/reset*'],
            $filled['operation_log']['mask_columns_by_uri']['auth/reset*']
        );
        // REPLACED: removing an entry means something
        $this->assertSame(['api_setting' => true], $filled['operation_log']['mask_path_prefixes']);
        // an empty array of the site stays empty
        $emptied = ConfigDefaults::fill(['operation_log' => ['mask_path_prefixes' => [], 'mask_columns_by_uri' => []]], $package);
        $this->assertSame([], $emptied['operation_log']['mask_path_prefixes']);
        $this->assertSame([], $emptied['operation_log']['mask_columns_by_uri']);

        $this->assertSame(['exment.operation_log.mask_path_prefixes'], ConfigDefaults::REPLACED);
        foreach (ConfigDefaults::REPLACED as $path) {
            $this->assertTrue(ConfigDefaults::isSettings(ConfigDefaults::packageValue($path)), $path . ' is an array with names in the config of the package');
        }
    }

    // ---------------------------------------------------------------- the site with an older config/exment.php

    public function testTheProviderFillsTheConfigOfASiteMadeByAnOlderVersion(): void
    {
        $package = ConfigDefaults::package('exment');
        // config/exment.php of the site: the arrays as an older version wrote them
        config($this->olderSite());
        config(['meilisearch.settings' => ['searchable_attributes' => ['label'], 'typo_enabled' => false]]);
        $this->assertNull(config('exment.safety_check.watch_interval'), 'the case: the key is missing');
        $this->assertNull(config('exment.document_layout.font_files'));
        $this->assertNull(config('exment.operation_log.mask_columns_by_uri.mail_oauth_setting/*'));
        $this->assertFalse(array_key_exists('exclude_data_tables', (array) config('exment.backup_info')));

        $this->fillByProvider();

        $this->assertSame($package['safety_check']['watch_interval'], config('exment.safety_check.watch_interval'));
        $this->assertSame($package['document_layout']['font_files'], config('exment.document_layout.font_files'));
        $this->assertSame(['code', 'state'], config('exment.operation_log.mask_columns_by_uri.mail_oauth_setting/*'));
        foreach (['dump_options', 'restore_options', 'exclude_data_tables'] as $name) {
            $this->assertTrue(array_key_exists($name, (array) config('exment.backup_info')), $name);
            $this->assertSame($package['backup_info'][$name], config('exment.backup_info.' . $name));
        }
        $meili = ConfigDefaults::package('meilisearch');
        $this->assertSame($meili['settings']['typo_one'], config('meilisearch.settings.typo_one'));
        // what the site set
        $this->assertSame('/opt/mysql/bin', config('exment.backup_info.mysql_dir'));
        $this->assertSame('site.sql', config('exment.backup_info.def_file'));
        $this->assertSame('https://feed.example/history', config('exment.safety_check.feed_url'));
        $this->assertSame(3, config('exment.safety_check.feed_limit'));
        $this->assertSame('/fonts/site.ttf', config('exment.document_layout.font_file'));
        $this->assertSame(['my_secret'], config('exment.operation_log.mask_columns'));
        $this->assertSame(['id'], config('exment.operation_log.mask_columns_by_uri.api_setting*'));
        $this->assertSame(['api_setting' => true], config('exment.operation_log.mask_path_prefixes'));
        $this->assertSame(['label'], config('meilisearch.settings.searchable_attributes'));
        $this->assertFalse(config('meilisearch.settings.typo_enabled'));
        // twice: the same
        $once = [config('exment'), config('meilisearch')];
        $this->fillByProvider();
        $this->assertSame($once, [config('exment'), config('meilisearch')]);
    }

    public function testTheLineOfEnvIsReadOnASiteWithAnOlderConfig(): void
    {
        config($this->olderSite());
        // before the fill: the key is missing, and the line of .env was never read
        $this->env(self::ENV, '10', '10', '10');
        ConfigDefaults::reset();

        $this->fillByProvider();

        $this->assertEquals(10, config('exment.safety_check.watch_interval'), 'EXMENT_SAFETY_CHECK_WATCH_INTERVAL=10 reaches the config');

        // without the line: the default of the package
        config($this->olderSite());
        $this->env(self::ENV, null, null, false);
        ConfigDefaults::reset();

        $this->fillByProvider();

        $this->assertEquals(5, config('exment.safety_check.watch_interval'));
    }

    public function testAPatternAddedLaterIsMaskedInTheOperationLogOfASiteWithAnOlderConfig(): void
    {
        config($this->olderSite());
        $this->assertArrayNotHasKey('mail_oauth_setting/*', LogOperation::getHideColumnsByUri(), 'the case: not masked');

        $this->fillByProvider();

        $byUri = LogOperation::getHideColumnsByUri();
        $this->assertSame(['code', 'state'], $byUri['mail_oauth_setting/*'], 'masked as the package defines');
        $this->assertSame(['id'], $byUri['api_setting*'], 'the keys of the site on a pattern it has');
        $this->assertSame(['token'], $byUri['auth/reset*']);
        $this->assertArrayNotHasKey('oauth/*', $byUri, "'oauth/*' => [] of the site: not masked");
    }

    public function testACachedConfigIsNotFilledWhileRunning(): void
    {
        // as mergeConfigFrom(): "php artisan config:cache" wrote the settings, nothing is merged again
        // (the application remembers whether its config came from the cache)
        app()->instance('config_loaded_from_cache', true);
        $this->assertTrue(app()->configurationIsCached());
        config($this->olderSite());
        config(['meilisearch.settings' => ['typo_enabled' => false]]);
        $before = [config('exment'), config('meilisearch')];

        $this->fillByProvider();

        $this->assertNull(config('exment.safety_check.watch_interval'));
        $this->assertNull(config('exment.document_layout.font_files'));
        $this->assertSame(['typo_enabled' => false], config('meilisearch.settings'));
        $this->assertSame($before, [config('exment'), config('meilisearch')]);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The arrays of a config/exment.php written before 7.2.1 (no safety_check.watch_interval, no
     * backup_info.dump_options / restore_options / exclude_data_tables, no mail_oauth_setting/* in
     * the operation log), with a 'document_layout' of 7.3.0 (no font_files).
     *
     * @return array<string, mixed>
     */
    private function olderSite(): array
    {
        return [
            'exment.backup_info' => ['mysql_dir' => '/opt/mysql/bin', 'def_file' => 'site.sql'],
            'exment.safety_check' => ['feed_url' => 'https://feed.example/history', 'feed_limit' => 3],
            'exment.document_layout' => ['font_file' => '/fonts/site.ttf', 'number_formats' => []],
            'exment.operation_log' => [
                'mask_columns' => ['my_secret'],
                'mask_columns_by_uri' => ['api_setting*' => ['id'], 'oauth/*' => []],
                'mask_path_prefixes' => ['api_setting' => true],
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
