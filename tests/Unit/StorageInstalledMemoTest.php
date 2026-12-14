<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\TableStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Before the storage migration every save and every query of a value asked the schema whether the storage
 * columns exist, one query each, because only a positive answer was kept (ISS00064 H-16). A negative answer
 * is now kept for the request, and the migration forgets it. Run against a throw-away in-memory SQLite
 * connection whose custom_tables has no storage columns: the application's own database is not touched.
 */
class StorageInstalledMemoTest extends UnitTestBase
{
    /** @var string */
    private $previous;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is needed');
        }
        $this->previous = DB::getDefaultConnection();
        config(['database.connections.h16_memory' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge('h16_memory');
        DB::setDefaultConnection('h16_memory');
        Schema::connection('h16_memory')->create('custom_tables', function ($table) {
            $table->increments('id');
        });
        TableStorage::forgetInstalled();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->previous);
        DB::purge('h16_memory');
        TableStorage::forgetInstalled();
        parent::tearDown();
    }

    /** @return int[] the number of schema queries after each call */
    private function asking(int $times): array
    {
        $count = 0;
        DB::connection('h16_memory')->listen(function () use (&$count) {
            $count++;
        });
        $seen = [];
        for ($i = 0; $i < $times; $i++) {
            $this->assertFalse(TableStorage::installed());
            $seen[] = $count;
        }
        return $seen;
    }

    public function testANegativeAnswerIsKeptForTheRequest(): void
    {
        $seen = $this->asking(5);
        $this->assertGreaterThan(0, $seen[0], 'the first call asks the schema');
        $this->assertSame(array_fill(0, 5, $seen[0]), $seen, 'the next calls of the request do not');

        // a new request asks again
        System::clearRequestSession();
        $this->assertFalse(TableStorage::installed());
    }

    public function testTheMigrationForgetsTheAnswerAndAPositiveOneIsKeptForTheProcess(): void
    {
        $this->assertFalse(TableStorage::installed());

        Schema::connection('h16_memory')->table('custom_tables', function ($table) {
            $table->string('storage_mode')->default('json');
            $table->string('storage_state')->default('json');
            $table->integer('storage_generation')->default(0);
        });
        // without forgetting, the request still holds the old answer
        $this->assertFalse(TableStorage::installed());

        TableStorage::forgetInstalled();
        $this->assertTrue(TableStorage::installed());
        $count = 0;
        DB::connection('h16_memory')->listen(function () use (&$count) {
            $count++;
        });
        $this->assertTrue(TableStorage::installed());
        $this->assertSame(0, $count, 'a positive answer is not asked again');
    }
}
