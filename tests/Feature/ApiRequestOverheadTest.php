<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\EditConflict;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The work each data API request does besides its own: no query of the schema for the storage
 * columns of custom_tables (one in every request before), and the ETag of a record made from the
 * record the request has read (it read the record a second time before).
 */
class ApiRequestOverheadTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const INSTALLED_SESSION_KEY = 'exment_storage_installed';

    protected const STORAGE_COLUMNS = ['storage_mode', 'storage_state', 'storage_generation'];

    /** @var array<int, string> the SQL run inside queriesOf() */
    protected array $queryLog = [];

    protected bool $listening = false;

    protected bool $recording = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::data_optimistic_lock(true);
        System::clearCache();
    }

    protected function tearDown(): void
    {
        // the next test works the answer out again from the schema
        TableStorage::forgetInstalled();
        System::clearCache();
        parent::tearDown();
    }

    protected function table(): CustomTable
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    protected function firstId(CustomTable $table): int
    {
        $id = intval($table->getValueModel()->query()->orderBy('id')->value('id'));
        $this->assertGreaterThan(0, $id);
        return $id;
    }

    /**
     * The SQL run by $run.
     *
     * @return array{0: mixed, 1: array<int, string>}
     */
    protected function queriesOf(\Closure $run): array
    {
        $this->queryLog = [];
        if (!$this->listening) {
            // one listener for the test: it fills the log only while $run runs
            $this->listening = true;
            DB::listen(function ($query) {
                if (!$this->recording) {
                    return;
                }
                // where it was asked from (the first frame of Exment), to tell an unexpected query apart
                $from = '';
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
                    $file = str_replace('\\', '/', strval($frame['file'] ?? ''));
                    if (str_contains($file, '/exment/src/')) {
                        $from = ' @ ' . basename($file) . ':' . strval($frame['line'] ?? '');
                        break;
                    }
                }
                $this->queryLog[] = $query->sql . $from;
            });
        }
        $this->recording = true;
        try {
            $result = $run();
        } finally {
            $this->recording = false;
        }
        return [$result, $this->queryLog];
    }

    /**
     * The queries of the schema (the column listing of a table) among $queries.
     *
     * @param array<int, string> $queries
     * @return array<int, string>
     */
    protected function schemaQueries(array $queries): array
    {
        return array_values(array_filter($queries, function ($sql) {
            return preg_match('/information_schema|sys\.columns|pragma_table_info/i', $sql) === 1;
        }));
    }

    /**
     * The custom_tables row as it was read before the migration that adds the storage columns.
     */
    protected function rowWithoutStorageColumns(CustomTable $table): CustomTable
    {
        $attributes = array_diff_key($table->getAttributes(), array_flip(static::STORAGE_COLUMNS));
        /** @var CustomTable $row */
        $row = (new CustomTable())->newFromBuilder($attributes);
        return $row;
    }

    /**
     * A data request answers whether the table refuses data access from the custom_tables row it
     * has loaded: before the migration (no columns) not refused, after it as the row says; no query
     * of the schema unless the row is in a refused state.
     */
    public function testTheRefusalIsReadFromTheLoadedRow(): void
    {
        $table = $this->table();
        $before = $this->rowWithoutStorageColumns($table);
        $refusing = $this->rowWithoutStorageColumns($table);
        $refusing->setRawAttributes(array_merge($refusing->getAttributes(), [
            'storage_mode' => 'physical',
            'storage_state' => StorageState::INITIALIZING,
            'storage_generation' => 1,
        ]), true);

        // before the migration: the schema has no storage columns (as installed() answers it then)
        TableStorage::forgetInstalled();
        System::setRequestSession(static::INSTALLED_SESSION_KEY, false);
        [$installed, $queries] = $this->queriesOf(fn () => TableStorage::installed());
        $this->assertFalse($installed);
        [$refused, $queries] = $this->queriesOf(fn () => TableStorage::refusesDataAccessOf($before));
        $this->assertFalse($refused, 'a row without the columns is JSON');
        $this->assertSame([], $queries, 'no query for a row without the columns');
        // a row that says "initializing" while the schema has no columns: not refused, as before
        $this->assertFalse(TableStorage::refusesDataAccessOf($refusing));

        // after the migration
        TableStorage::forgetInstalled();
        $this->assertTrue(TableStorage::installed());
        // a row in a refused state is read again from the database (it may be a model cached while the table was being
        // initialized): this table is not initializing there, so the access is not refused and the row follows it
        $this->assertFalse(TableStorage::refusesDataAccessOf($refusing), 'the database says the table is ready');
        $this->assertSame(TableStorage::fresh($table)->state(), $refusing->getAttribute('storage_state'), 'the loaded row follows the database');
        // the row of a table the schema has columns for, as the data requests read it
        $this->assertTrue(array_key_exists('storage_state', $table->getAttributes()), 'custom_tables rows carry the storage columns after the migration');

        // a JSON table: no query at all, whether the answer of installed() is known yet or not
        TableStorage::forgetInstalled();
        [$refused, $queries] = $this->queriesOf(fn () => TableStorage::refusesDataAccessOf($table));
        $this->assertFalse($refused);
        $this->assertSame([], $queries, 'no query for a JSON table');
        [$refused, $queries] = $this->queriesOf(fn () => TableStorage::refusesDataAccessOf($before));
        $this->assertFalse($refused);
        $this->assertSame([], $queries);
    }

    /**
     * A data API request (one record, a list) does not ask the schema for the storage columns:
     * in a new process (PHP-FPM) the answer of installed() is not known.
     */
    public function testADataRequestDoesNotAskTheSchema(): void
    {
        $table = $this->table();
        $id = $this->firstId($table);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);

        foreach ([
            exment_api_urls('api', 'data', $table->table_name, $id),
            exment_api_urls('api', 'data', $table->table_name) . '?count=5',
        ] as $url) {
            // a new request of a new process
            TableStorage::forgetInstalled();
            System::clearRequestSession();
            \Auth::forgetGuards();
            [$response, $queries] = $this->queriesOf(fn () => $this->withHeaders(['Authorization' => "Bearer $token"])->get($url));
            $response->assertOk();
            fwrite(STDERR, sprintf("\n[api overhead] GET %s: %d queries, %d of the schema\n", parse_url($url, PHP_URL_PATH) . (parse_url($url, PHP_URL_QUERY) ? '?' . parse_url($url, PHP_URL_QUERY) : ''), count($queries), count($this->schemaQueries($queries))));
            // the storage columns of custom_tables. (The column listings of hasColumn() are another
            // matter: kept for the request only, not in this change.)
            $storage = array_values(array_filter($this->schemaQueries($queries), fn ($sql) => str_contains($sql, "'custom_tables'") || str_contains($sql, '"custom_tables"')));
            $this->assertSame([], $storage, "$url asked the schema for the storage columns of custom_tables");
        }
    }

    /**
     * The ETag of one record (the optimistic lock) is made from the record the request has read:
     * the same ETag as reading it again, one query less (as many as with the lock off).
     */
    public function testTheETagOfARecordNeedsNoOtherQuery(): void
    {
        $table = $this->table();
        $id = $this->firstId($table);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);

        foreach (['', '?valuetype=text'] as $query) {
            $url = exment_api_urls('api', 'data', $table->table_name, $id) . $query;
            $counts = [];
            foreach ([true, false] as $lock) {
                System::data_optimistic_lock($lock);
                System::clearCache();
                // the record as the database has it (how the ETag was made before)
                $expected = EditConflict::etagOf(getModelName($table)::query()->find($id));

                // once to warm what is kept between requests, then the request counted
                $this->withHeaders(['Authorization' => "Bearer $token"])->get($url)->assertOk();
                System::clearRequestSession();
                \Auth::forgetGuards();
                [$response, $queries] = $this->queriesOf(fn () => $this->withHeaders(['Authorization' => "Bearer $token"])->get($url));
                $response->assertOk();
                $counts[$lock ? 'on' : 'off'] = count($queries);

                if ($lock) {
                    $this->assertSame($expected, $response->headers->get('ETag'), "the ETag of $url");
                } else {
                    $this->assertNull($response->headers->get('ETag'));
                }
            }
            fwrite(STDERR, sprintf("\n[api overhead] GET one record%s: %d queries with the ETag, %d without\n", $query, $counts['on'], $counts['off']));
            $this->assertSame($counts['off'], $counts['on'], "the ETag of $url reads nothing more (queries with the lock on / off)");
        }
    }
}
