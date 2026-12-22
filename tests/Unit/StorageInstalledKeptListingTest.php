<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SchemaColumns;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every page asks whether the storage columns are installed (the menu of the conversion): "yes" comes
 * from the listing of the columns kept between requests, with no query of the schema. "No" is asked of
 * the schema each request.
 */
class StorageInstalledKeptListingTest extends UnitTestBase
{
    protected function tearDown(): void
    {
        TableStorage::forgetInstalled();
        SchemaColumns::changed();
        config(['exment.use_cache' => false]);
        System::clearRequestSession();
        parent::tearDown();
    }

    protected function nextRequest(): void
    {
        TableStorage::forgetInstalled();
        System::clearRequestSession();
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function caches(): array
    {
        return ['without the cache of Exment' => [false], 'with the cache of Exment' => [true]];
    }

    #[DataProvider('caches')]
    public function testYesIsNotAskedOfTheSchemaByEachRequest(bool $useCache): void
    {
        config(['exment.use_cache' => $useCache, 'cache.default' => 'array']);
        $this->nextRequest();
        $this->assertTrue(TableStorage::installed());

        $schema = [];
        DB::listen(function ($query) use (&$schema) {
            if (str_contains(strtolower($query->sql), 'information_schema') || str_contains(strtolower($query->sql), 'sys.')) {
                $schema[] = $query->sql;
            }
        });
        for ($i = 0; $i < 3; $i++) {
            $this->nextRequest();
            $this->assertTrue(TableStorage::installed());
        }
        $this->assertSame([], $schema);

        // the schema changed (a migration, a restore): read again
        SchemaColumns::changed();
        $this->nextRequest();
        $this->assertTrue(TableStorage::installed());
        $this->assertNotSame([], $schema);
    }

    /** a listing of before the migration never says "no" by itself */
    public function testNoIsAskedOfTheSchema(): void
    {
        config(['cache.default' => 'array']);
        $this->nextRequest();
        SchemaColumns::listing('custom_tables');
        // the listing this request has: without the columns
        System::setRequestSession(sprintf(\Exceedone\Exment\Model\Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, 'custom_tables'), ['id', 'table_name']);
        $this->assertTrue(TableStorage::installed());
    }
}
