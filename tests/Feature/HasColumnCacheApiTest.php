<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The columns of the tables (hasColumn()) are kept from one request to the next (SchemaColumns):
 * after the first request, a data API request asks the schema nothing, with the cache of Exment
 * (EXMENT_USE_CACHE) or without it.
 */
class HasColumnCacheApiTest extends ApiTestBase
{
    use DatabaseTransactions;

    /** @var array<int, string> the SQL run while recording */
    protected array $queryLog = [];

    protected bool $listening = false;

    protected bool $recording = false;

    /** @var mixed */
    private $useCacheBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->useCacheBefore = config('exment.use_cache');
        config(['cache.default' => 'array']);
    }

    protected function tearDown(): void
    {
        config(['exment.use_cache' => $this->useCacheBefore]);
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * @return array<int, string> the queries of the schema run by $run
     */
    protected function schemaQueriesOf(\Closure $run): array
    {
        $this->queryLog = [];
        if (!$this->listening) {
            $this->listening = true;
            DB::listen(function ($query) {
                if ($this->recording && preg_match('/information_schema|sys\.columns|pragma_table_info/i', $query->sql) === 1) {
                    $this->queryLog[] = $query->sql;
                }
            });
        }
        $this->recording = true;
        try {
            $run();
        } finally {
            $this->recording = false;
        }
        return $this->queryLog;
    }

    public function testADataRequestAsksTheSchemaNothingAfterTheFirst(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertInstanceOf(CustomTable::class, $table);
        $id = intval($table->getValueModel()->query()->orderBy('id')->value('id'));
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);

        foreach ([false, true] as $useCache) {
            config(['exment.use_cache' => $useCache]);
            System::clearCache();
            foreach ([
                exment_api_urls('api', 'data', $table->table_name, $id),
                exment_api_urls('api', 'data', $table->table_name) . '?count=5',
            ] as $url) {
                $counts = [];
                // the first request (it reads the listings and keeps them), then the next one
                foreach (['first', 'next'] as $turn) {
                    System::clearRequestSession();
                    \Auth::forgetGuards();
                    $queries = $this->schemaQueriesOf(function () use ($url, $token) {
                        $this->withHeaders(['Authorization' => "Bearer $token"])->get($url)->assertOk();
                    });
                    $counts[$turn] = count($queries);
                    if ($turn === 'next') {
                        $this->assertSame([], $queries, "$url asked the schema again (EXMENT_USE_CACHE=" . ($useCache ? 'true' : 'false') . ')');
                    }
                }
                fwrite(STDERR, sprintf("\n[hasColumn] EXMENT_USE_CACHE=%s GET %s: %d queries of the schema in the first request, %d in the next\n", $useCache ? 'true' : 'false', strval(parse_url($url, PHP_URL_PATH)) . (parse_url($url, PHP_URL_QUERY) ? '?' . parse_url($url, PHP_URL_QUERY) : ''), $counts['first'], $counts['next']));
            }
        }
    }
}
