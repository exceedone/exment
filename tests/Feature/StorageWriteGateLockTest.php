<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Support\Facades\DB;

/**
 * The write gate reads custom_tables under a shared lock on every save (TableStorage::lockedForWrite).
 * Exment still takes MySQL 5.7.8, which has no FOR SHARE (MySQL 8.0.1 and later): the lock must be
 * the query builder's shared lock, LOCK IN SHARE MODE on MySQL and MariaDB (ISS00064 review, H-01).
 * The CI has no MySQL 5.7, so the SQL itself is checked. Reads one row inside a transaction that is
 * rolled back: nothing is written.
 */
class StorageWriteGateLockTest extends FeatureTestBase
{
    public function testLockedForWriteUsesSharedLockSyntaxOfEveryMysqlVersion(): void
    {
        if (!TableStorage::installed()) {
            $this->markTestSkipped('storage columns are not installed');
        }
        $tableId = DB::table('custom_tables')->value('id');
        if ($tableId === null) {
            $this->markTestSkipped('no custom table');
        }

        $sqls = [];
        DB::listen(function ($query) use (&$sqls) {
            $sqls[] = strtolower($query->sql);
        });

        DB::beginTransaction();
        try {
            $storage = TableStorage::lockedForWrite((int)$tableId);
        } finally {
            DB::rollBack();
        }

        $this->assertNotNull($storage);
        $locked = array_values(array_filter($sqls, function ($sql) {
            return strpos($sql, 'custom_tables') !== false && strpos($sql, 'storage_state') !== false;
        }));
        $this->assertCount(1, $locked, implode("\n", $sqls));
        $this->assertStringNotContainsString('for share', $locked[0]);

        $family = PhysicalSchemaManager::driverFamily();
        if (in_array($family, ['mysql', 'mariadb'], true)) {
            $this->assertStringContainsString('lock in share mode', $locked[0]);
        } elseif ($family === 'sqlsrv') {
            $this->assertStringContainsString('holdlock', $locked[0]);
        }
    }
}
