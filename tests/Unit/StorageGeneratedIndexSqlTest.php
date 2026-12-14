<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageStatistics;

/**
 * ISS00064: on a converted table the index of a generated index column (column_<suuid>, read by the filters of
 * select and other string columns) is rebuilt as (column_<suuid>, deleted_at, id), and MariaDB collects the histograms of those
 * columns too. The statements are built from names, so MySQL and MariaDB are both checked here without a server.
 */
class StorageGeneratedIndexSqlTest extends UnitTestBase
{
    /** @return callable(string): string */
    private function wrap(): callable
    {
        return function (string $name): string {
            return '`' . $name . '`';
        };
    }

    /** The mode of a column with few values when none is set: by the database; a set value is used everywhere. */
    public function testTheLowCardinalityModeDependsOnTheDatabase(): void
    {
        $this->assertSame('skip', StorageAutoIndexer::defaultLowCardinalityMode('mariadb'));
        $this->assertSame('composite', StorageAutoIndexer::defaultLowCardinalityMode('mysql'));
        $this->assertSame('composite', StorageAutoIndexer::defaultLowCardinalityMode('sqlsrv'));

        $family = \Exceedone\Exment\Services\Storage\PhysicalSchemaManager::driverFamily();
        foreach ([null, '', 'unknown'] as $unset) {
            config(['exment.storage_auto_index_low_cardinality' => $unset]);
            $this->assertSame(StorageAutoIndexer::defaultLowCardinalityMode($family), StorageAutoIndexer::lowCardinalityMode());
        }
        foreach (['composite', 'skip', 'off', ' Skip '] as $set) {
            config(['exment.storage_auto_index_low_cardinality' => $set]);
            $this->assertSame(strtolower(trim($set)), StorageAutoIndexer::lowCardinalityMode(), 'the env value wins on every database');
        }
        config(['exment.storage_auto_index_low_cardinality' => null]);
    }

    public function testTheEnginesThatGetTheCompositeIndex(): void
    {
        $this->assertTrue(StorageAutoIndexer::supportsCompositeGeneratedIndex('mysql', '8.0.36'));
        $this->assertTrue(StorageAutoIndexer::supportsCompositeGeneratedIndex('mysql', '8.4.3'));
        $this->assertFalse(StorageAutoIndexer::supportsCompositeGeneratedIndex('mysql', '5.7.44'));
        $this->assertTrue(StorageAutoIndexer::supportsCompositeGeneratedIndex('mariadb', '10.5.0-MariaDB'));
        $this->assertTrue(StorageAutoIndexer::supportsCompositeGeneratedIndex('mariadb', '10.11.6-MariaDB-1:10.11.6+maria~ubu2204'));
        $this->assertTrue(StorageAutoIndexer::supportsCompositeGeneratedIndex('mariadb', '5.5.5-10.11.6-MariaDB'), 'the 5.5.5- of old clients is not the version');
        $this->assertTrue(StorageAutoIndexer::supportsCompositeGeneratedIndex('mariadb', '11.4.2-MariaDB'));
        $this->assertFalse(StorageAutoIndexer::supportsCompositeGeneratedIndex('mariadb', '10.4.34-MariaDB'));
        $this->assertFalse(StorageAutoIndexer::supportsCompositeGeneratedIndex('mariadb', '5.5.5-10.4.34-MariaDB'));
        $this->assertFalse(StorageAutoIndexer::supportsCompositeGeneratedIndex('sqlsrv', '16.00.1000'));
        $this->assertFalse(StorageAutoIndexer::supportsCompositeGeneratedIndex('mysql', null));
        $this->assertFalse(StorageAutoIndexer::supportsCompositeGeneratedIndex('mysql', 'unknown'));
    }

    public function testTheRebuildIsOneAlterUnderTheSameName(): void
    {
        $columns = StorageAutoIndexer::generatedIndexColumns('column_abc', true);
        $this->assertSame(['column_abc', 'deleted_at', 'id'], $columns);
        $expected = 'ALTER TABLE `exm__t` DROP INDEX `index_column_abc`, ADD INDEX `index_column_abc` (`column_abc`, `deleted_at`, `id`)';
        foreach (['mysql', 'mariadb'] as $family) {
            $this->assertSame($expected, StorageAutoIndexer::rebuildIndexSql($family, '`exm__t`', 'index_column_abc', $columns, $this->wrap()), $family);
        }
        $this->assertSame('ALTER TABLE `exm__t` DROP INDEX `index_column_abc`, ADD INDEX `index_column_abc` (`column_abc`, `id`)',
            StorageAutoIndexer::rebuildIndexSql('mariadb', '`exm__t`', 'index_column_abc', StorageAutoIndexer::generatedIndexColumns('column_abc', false), $this->wrap()),
            'a table without deleted_at');
        $this->assertNull(StorageAutoIndexer::rebuildIndexSql('sqlsrv', '[exm__t]', 'index_column_abc', $columns, $this->wrap()));
        $this->assertNull(StorageAutoIndexer::rebuildIndexSql('mysql', '`exm__t`', 'index_column_abc', [], $this->wrap()));
    }

    /**
     * ISS00064 (MariaDB 10.11, 1,000,000 rows, 2026-12-11): every automatic index of a typed column of a value table
     * is (column, deleted_at, id), whatever the shape, so `column = x AND deleted_at IS NULL` is one index and not an
     * index_merge with the deleted_at index; 'off' keeps the column alone, as before.
     */
    public function testTheIndexOfATypedColumnHasDeletedAtAndId(): void
    {
        foreach (['composite', 'skip'] as $mode) {
            config(['exment.storage_auto_index_low_cardinality' => $mode]);
            foreach (['single', 'composite'] as $shape) {
                $this->assertSame(['pcol_a', 'deleted_at', 'id'], StorageAutoIndexer::indexColumns(['staging_column' => 'pcol_a', 'shape' => $shape, 'soft_delete' => true]), "$mode $shape");
            }
            $this->assertSame(['pcol_a', 'id'], StorageAutoIndexer::indexColumns(['staging_column' => 'pcol_a', 'shape' => 'composite', 'soft_delete' => false]));
            $this->assertSame(['pcol_a'], StorageAutoIndexer::indexColumns(['staging_column' => 'pcol_a', 'shape' => 'single']));
        }
        config(['exment.storage_auto_index_low_cardinality' => 'off']);
        $this->assertSame(['pcol_a'], StorageAutoIndexer::indexColumns(['staging_column' => 'pcol_a', 'shape' => 'single', 'soft_delete' => true]));
        config(['exment.storage_auto_index_low_cardinality' => null]);
    }

    /** What exment:storage-reindex prints for each step of the chain (the end of the chain is not "skipped"). */
    public function testTheStepsOfTheReindexAreDescribed(): void
    {
        $describe = [\Exceedone\Exment\Console\StorageReindexCommand::class, 'describeStep'];
        $this->assertSame('index pidx_a made, 2 left to make',
            $describe(['outcome' => 'created', 'reason' => null, 'index_name' => 'pidx_a', 'remaining' => 2, 'generated' => []]));
        $this->assertSame('index pidx_a made, no index left to make; generated index columns rebuilt: 1, statistics refreshed',
            $describe(['outcome' => 'created', 'reason' => null, 'index_name' => 'pidx_a', 'remaining' => 0, 'generated' => ['index_column_s' => 'upgraded']]));
        $this->assertSame('no index left to make; generated index columns rebuilt: 14, statistics refreshed',
            $describe(['outcome' => 'skipped', 'reason' => 'nothing_to_create', 'index_name' => null, 'remaining' => 0, 'generated' => array_fill_keys(range(1, 14), 'upgraded')]));
        $this->assertSame('no index left to make; generated index columns rebuilt: 1, failed: 1, statistics refreshed',
            $describe(['outcome' => 'skipped', 'reason' => 'nothing_to_create', 'index_name' => null, 'remaining' => 0, 'generated' => ['a' => 'upgraded', 'b' => 'failed']]));
        $this->assertSame('the budget of indexes is used up (pidx_b not made); generated index columns rebuilt: 0, statistics refreshed',
            $describe(['outcome' => 'skipped', 'reason' => 'budget_exhausted', 'index_name' => 'pidx_b', 'remaining' => 0, 'generated' => []]));
        $this->assertSame('skipped (claim_in_progress)', $describe(['outcome' => 'skipped', 'reason' => 'claim_in_progress', 'index_name' => null, 'remaining' => 1]));
        $this->assertSame('failed (1205): pidx_c', $describe(['outcome' => 'failed', 'reason' => '1205', 'index_name' => 'pidx_c', 'remaining' => 1]));
    }

    public function testTheStatisticsStatementsOfEachEngine(): void
    {
        $wrap = $this->wrap();
        $typed = [['pcol_a'], ['idx_pcol_a']];
        $generated = [['column_s', 'column_u'], ['index_column_s', 'index_column_u']];

        $this->assertSame(['ANALYZE TABLE `t`'], StorageStatistics::buildStatements('mysql', '`t`', $wrap, $typed[0], $typed[1], $generated[0], $generated[1]),
            'MySQL: the persistent statistics of the table and every index, no histogram statement');
        $this->assertSame(['UPDATE STATISTICS [t]'], StorageStatistics::buildStatements('sqlsrv', '[t]', $wrap, $typed[0], $typed[1], $generated[0], $generated[1]));

        $this->assertSame([
            'ANALYZE TABLE `t` PERSISTENT FOR COLUMNS (`pcol_a`) INDEXES (`idx_pcol_a`)',
            'ANALYZE TABLE `t` PERSISTENT FOR COLUMNS (`column_s`, `column_u`) INDEXES (`index_column_s`, `index_column_u`)',
        ], StorageStatistics::buildStatements('mariadb', '`t`', $wrap, $typed[0], $typed[1], $generated[0], $generated[1]),
            'MariaDB: the typed columns first, the generated index columns in a statement of their own');

        $this->assertSame([
            'ANALYZE TABLE `t`',
            'ANALYZE TABLE `t` PERSISTENT FOR COLUMNS (`column_s`) INDEXES (`index_column_s`)',
        ], StorageStatistics::buildStatements('mariadb', '`t`', $wrap, [], [], ['column_s'], ['index_column_s']), 'only string columns indexed');

        $this->assertSame(['ANALYZE TABLE `t`'], StorageStatistics::buildStatements('mariadb', '`t`', $wrap, [], [], [], []));
    }

    /** What each statement names: the report of exment:storage-reindex prints it. */
    public function testTheStatisticsPlanNamesTheGeneratedIndexColumns(): void
    {
        $wrap = $this->wrap();
        $this->assertSame([
            ['sql' => 'ANALYZE TABLE `t` PERSISTENT FOR COLUMNS (`pcol_a`) INDEXES (`idx_pcol_a`)', 'kind' => 'typed', 'columns' => ['pcol_a']],
            ['sql' => 'ANALYZE TABLE `t` PERSISTENT FOR COLUMNS (`column_status`) INDEXES (`index_column_status`)', 'kind' => 'generated', 'columns' => ['column_status']],
        ], StorageStatistics::buildPlan('mariadb', '`t`', $wrap, ['pcol_a'], ['idx_pcol_a'], ['column_status'], ['index_column_status']));
        $this->assertSame([['sql' => 'ANALYZE TABLE `t`', 'kind' => 'table', 'columns' => []]],
            StorageStatistics::buildPlan('mysql', '`t`', $wrap, ['pcol_a'], ['idx_pcol_a'], ['column_status'], ['index_column_status']), 'MySQL as before');
    }

    /**
     * MariaDB makes no histogram while the session's histogram_size is 0 (the default before 10.4, or a server so
     * set): the session gets one for the statistics and its value back afterwards. A value set by the server is kept.
     */
    public function testTheSessionGetsAHistogramSizeOnMariaDbOnly(): void
    {
        $this->assertSame([
            ['SET SESSION histogram_size = ' . StorageStatistics::DEFAULT_HISTOGRAM_SIZE],
            ['SET SESSION histogram_size = 0'],
        ], StorageStatistics::sessionSettings('mariadb', ['histogram_size' => 0]));
        $this->assertSame([[], []], StorageStatistics::sessionSettings('mariadb', ['histogram_size' => 254]));
        $this->assertSame([[], []], StorageStatistics::sessionSettings('mariadb', ['histogram_size' => 100]), 'a size set by the server is used');
        $this->assertSame([[], []], StorageStatistics::sessionSettings('mariadb', ['histogram_size' => null]), 'unknown: the session as it is');
        $this->assertSame([[], []], StorageStatistics::sessionSettings('mysql', ['histogram_size' => 0]));
        $this->assertSame([[], []], StorageStatistics::sessionSettings('sqlsrv', []));
    }

    /** ANALYZE TABLE reports a failure in its result rows, not as an error of the statement. */
    public function testTheResultRowsOfAnalyzeAreJudged(): void
    {
        $ok = (object)['Table' => 'db.t', 'Op' => 'analyze', 'Msg_type' => 'status', 'Msg_text' => 'OK'];
        $eis = (object)['Table' => 'db.t', 'Op' => 'analyze', 'Msg_type' => 'status', 'Msg_text' => 'Engine-independent statistics collected'];
        $error = ['Table' => 'db.t', 'Op' => 'analyze', 'Msg_type' => 'Error', 'Msg_text' => 'Lock wait timeout exceeded; try restarting transaction'];

        $this->assertSame(['error' => null, 'collected' => true, 'messages' => ['status: Engine-independent statistics collected', 'status: OK']],
            StorageStatistics::readResult([$eis, $ok], true));
        $this->assertSame('not_collected', StorageStatistics::readResult([$ok], true)['error'], 'PERSISTENT FOR without the statistics collected');
        $this->assertNull(StorageStatistics::readResult([$ok], false)['error'], 'a plain ANALYZE TABLE');
        $result = StorageStatistics::readResult([$error, $ok], true);
        $this->assertSame('result_error', $result['error']);
        $this->assertFalse($result['collected']);
        $this->assertSame('error: Lock wait timeout exceeded; try restarting transaction', $result['messages'][0]);
    }
}
