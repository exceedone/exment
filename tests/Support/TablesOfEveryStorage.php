<?php

namespace Exceedone\Exment\Tests\Support;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * The same test on the three kinds of tables: JSON ('json'), typed columns with the JSON copy ('copy', a converted table)
 * and typed columns only ('only', a new table of 8.0). The tables are made with DDL: ISOLATED test database only.
 */
trait TablesOfEveryStorage
{
    protected function setUpTablesOfEveryStorage(): void
    {
        $c = config('database.connections.' . config('database.default'));
        $legacy = (int)$c['port'] === 3408 && $c['database'] === 'hyb_p1_test';
        if (!($legacy || IsolatedConversionExecutionProvider::guardsPass($this->app)) || !app()->environment('testing')) {
            $this->markTestSkipped('isolated database only');
        }
        $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column']);
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        System::clearRequestSession();
    }

    /** @return array<string, array{0: string}> */
    public static function kinds(): array
    {
        return ['json' => ['json'], 'copy' => ['copy'], 'only' => ['only']];
    }

    protected function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table, $name);
        return $table;
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $columns
     */
    protected function makeTable(string $kind, string $prefix, array $columns): CustomTable
    {
        if ($kind === 'only' && DB::connection()->getDriverName() === 'sqlsrv') {
            $this->markTestSkipped('SQL Server has no table without the JSON copy');
        }
        config(['exment.storage_physical_only' => $kind === 'only']);
        $name = $prefix . $kind[0] . '_' . substr(md5(uniqid('', true)), 0, 6);
        (new TemplateImporter())->setStorageMode($kind === 'json' ? StorageMode::JSON : StorageMode::PHYSICAL)->import(['custom_tables' => [[
            'table_name' => $name,
            'table_view_name' => $name,
            'description' => '',
            'options' => ['search_enabled' => 1, 'all_user_editable_flg' => '1'],
            'custom_columns' => array_map(function ($column) {
                return ['column_name' => $column[0], 'column_view_name' => $column[0], 'column_type' => $column[1], 'options' => $column[2]];
            }, $columns),
        ]]]);
        $table = $this->fresh($name);
        $this->assertSame($kind !== 'json', TableStorage::fromModel($table)->readsPhysical(), "$name reads its typed columns");
        $this->assertSame($kind === 'only', ShadowlessQuery::appliesTo($table), "$name has no JSON copy");
        \Exceedone\Exment\Middleware\Morph::defineMorphMap();
        return $table;
    }

    protected function column(CustomTable $table, string $name): CustomColumn
    {
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        return $column;
    }
}
