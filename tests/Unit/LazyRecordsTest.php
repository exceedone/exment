<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomColumnMulti;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomFormColumn;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewColumn;
use Exceedone\Exment\Model\CustomViewSort;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LazyRecords;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RelationTable;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The records of a definition table are kept as rows for the request, and a model is made for the
 * records asked for only (Model\LazyRecords): the same records, objects and changes as with a model
 * for each. Not transactional itself: nothing is kept in the store in a transaction.
 */
class LazyRecordsTest extends UnitTestBase
{
    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        System::clearCache();
        config(['exment.use_cache' => false]);
        System::clearRequestSession();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function caches(): array
    {
        return ['without the cache of Exment' => [false], 'with the cache of Exment' => [true]];
    }

    protected function useCache(bool $use): void
    {
        config(['exment.use_cache' => $use, 'cache.default' => 'array']);
        System::clearCache();
        if ($use) {
            // a request before keeps the records in the store
            foreach (static::classes() as $class) {
                $this->allOf($class);
            }
        }
        System::clearRequestSession();
    }

    /**
     * @return array<int, class-string<\Exceedone\Exment\Model\ModelBase>>
     */
    protected static function classes(): array
    {
        return [
            CustomTable::class, CustomColumn::class, CustomColumnMulti::class, CustomForm::class, CustomFormBlock::class, CustomFormColumn::class,
            CustomRelation::class, CustomView::class, CustomViewColumn::class, CustomViewSort::class, LoginSetting::class, Plugin::class, System::class,
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, \Exceedone\Exment\Model\ModelBase>
     */
    protected function allOf(string $class): \Illuminate\Support\Collection
    {
        /** @var callable(): \Illuminate\Support\Collection<int, \Exceedone\Exment\Model\ModelBase> $all */
        $all = [$class, 'allRecordsCache'];
        return $all();
    }

    protected function lazyOf(string $class): ?LazyRecords
    {
        return System::requestRecords(sprintf(Define::SYSTEM_KEY_SESSION_ALL_RECORDS, $class::getTableName()))[1];
    }

    #[DataProvider('caches')]
    public function testOnlyTheRecordAskedForIsMade(bool $useCache): void
    {
        $id = intval(CustomColumn::query()->max('id'));
        $this->useCache($useCache);

        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            $queries += str_contains($query->sql, 'custom_columns') ? 1 : 0;
        });
        $column = CustomColumn::getEloquent($id);
        $this->assertSame($id, $column->id);
        $lazy = $this->lazyOf(CustomColumn::class);
        $this->assertNotNull($lazy);
        $this->assertSame(1, $lazy->countMade());

        // the same object by another index, and in all the records
        $this->assertSame($column, CustomColumn::getEloquent($column->column_name, $column->custom_table_id));
        $this->assertSame(1, $lazy->countMade());
        $this->assertSame($column, CustomColumn::allRecordsCache()->first(fn ($c) => $c->id == $id));
        $this->assertSame($column, CustomColumn::allRecords()->first(fn ($c) => $c->id == $id));
        $this->assertSame($column, CustomColumn::getEloquent($id));
        $this->assertSame($useCache ? 0 : 1, $queries, 'the records are read once');
    }

    #[DataProvider('caches')]
    public function testTheRecordsAreTheSameAsTheModelsOfTheDatabase(bool $useCache): void
    {
        $this->useCache($useCache);
        foreach (static::classes() as $class) {
            $expected = $class::query()->get();
            $actual = $this->allOf($class);
            $this->assertSame($expected->keys()->all(), $actual->keys()->all(), $class);
            $this->assertSame(get_class($expected), get_class($actual), $class);
            foreach ($expected as $key => $model) {
                $this->assertSame(get_class($model), get_class($actual[$key]));
                $this->assertSame($model->getAttributes(), $actual[$key]->getAttributes(), "$class $key");
                $this->assertSame($model->getRawOriginal(), $actual[$key]->getRawOriginal(), "$class $key");
                $this->assertTrue($actual[$key]->exists);
                $this->assertFalse($actual[$key]->isDirty());
                $this->assertSame(DB::getDefaultConnection(), $actual[$key]->getConnection()->getName());
            }
        }
    }

    #[DataProvider('caches')]
    public function testTheRecordsOfAnIndexAreTheOnesOfEveryRecordChecked(bool $useCache): void
    {
        $this->useCache($useCache);
        foreach (CustomTable::query()->pluck('id') as $id) {
            $expected = CustomColumn::query()->get()->filter(fn ($c) => $c->custom_table_id == $id);
            $actual = CustomColumn::recordsCacheBy(['custom_table_id'], [strval($id)]);
            $this->assertSame($expected->map(fn ($c) => $c->id)->all(), $actual->map(fn ($c) => $c->id)->all());
        }
        foreach (CustomFormBlock::query()->pluck('id') as $id) {
            $expected = CustomFormColumn::query()->get()->filter(fn ($c) => $c->custom_form_block_id == $id);
            $actual = CustomFormColumn::recordsCacheBy(['custom_form_block_id'], [$id]);
            $this->assertSame($expected->map(fn ($c) => $c->id)->all(), $actual->map(fn ($c) => $c->id)->all());
        }
        $this->assertCount(0, CustomColumn::recordsCacheBy(['custom_table_id'], [null]));
        $this->assertCount(0, CustomColumn::recordsCacheBy(['column_name', 'custom_table_id'], ['no_such_column', 1]));
    }

    /** a field with an accessor or a cast (json, boolean) is read through the model */
    public function testAFieldWithACastIsReadThroughTheModel(): void
    {
        $this->useCache(false);
        LoginSetting::recordsBy(['active_flg'], [true]);
        $lazy = $this->lazyOf(LoginSetting::class);
        $this->assertNotNull($lazy);
        $this->assertFalse($lazy->canIndex(['active_flg']) && LoginSetting::query()->exists());
        $this->assertSame(
            LoginSetting::query()->get()->filter(fn ($s) => $s->active_flg)->pluck('id')->values()->all(),
            LoginSetting::recordsBy(['active_flg'], [true])->pluck('id')->values()->all()
        );
        CustomColumn::getEloquent(1);
        $this->assertFalse($this->lazyOf(CustomColumn::class)->canIndex(['options']));
        $this->assertTrue($this->lazyOf(CustomColumn::class)->canIndex(['column_type']));
    }

    /** a model read with a relation each time (CustomFormColumn::$with) is read as before from the database */
    public function testAModelWithARelationIsReadWithIt(): void
    {
        $this->useCache(false);
        $column = CustomFormColumn::recordsCacheBy(['custom_form_block_id'], [CustomFormBlock::query()->min('id')])->first();
        $this->assertNull($this->lazyOf(CustomFormColumn::class));
        $this->assertTrue($column->relationLoaded('custom_column'));
    }

    #[DataProvider('caches')]
    public function testAChangeIsSeenAtOnce(bool $useCache): void
    {
        $this->useCache($useCache);
        $column = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL)->custom_columns_cache->first();
        $before = $column->column_view_name;
        $name = fn ($id): string => strval(CustomColumn::getEloquent($id)->column_view_name);
        try {
            $column->column_view_name = 'lazy changed';
            $column->save();
            $seen = [$name($column->id)];
            // the next request, from the store or the database
            System::clearRequestSession();
            CustomColumn::allRecordsCache();
            System::clearRequestSession();
            $seen[] = $name($column->id);
            $this->assertSame(['lazy changed', 'lazy changed'], $seen);
        } finally {
            $column->column_view_name = $before;
            $column->save();
        }
        $this->assertSame($before, $name($column->id));

        // one key forgotten: the rows with it
        System::clearCache(sprintf(Define::SYSTEM_KEY_SESSION_ALL_RECORDS, CustomColumn::getTableName()));
        $this->assertNull($this->lazyOf(CustomColumn::class));
    }

    /** permissions: given, taken away, and of two users in one process */
    public function testTheChangeOfAPermissionIsSeenAtOnceForEachUser(): void
    {
        $this->useCache(true);
        DB::beginTransaction();
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NO_PERMISSION);
        $can = function (string $loginId) use ($table) {
            System::clearRequestSession();
            $user = LoginUser::findOrFail($loginId);
            $this->be($user);
            return CustomTable::getEloquent($table->table_name)->hasPermission('custom_value_edit_all')
                && $user->allPermissions()->contains(fn ($p) => $p->getRoleType() == RoleType::TABLE && $p->getTableName() === $table->table_name);
        };
        $this->assertFalse($can(TestDefine::TESTDATA_USER_LOGINID_USER1));

        $user = LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1);
        $group = RoleGroup::create(['role_group_name' => 'lazy_records', 'role_group_view_name' => 'lazy_records']);
        $permission = new RoleGroupPermission();
        $permission->role_group_id = $group->id;
        $permission->role_group_permission_type = RoleType::TABLE;
        $permission->role_group_target_id = $table->id;
        $permission->permissions = ['custom_value_edit_all'];
        $permission->save();
        $member = new RoleGroupUserOrganization();
        $member->role_group_id = $group->id;
        $member->role_group_user_org_type = 'user';
        $member->role_group_target_id = $user->base_user_id;
        $member->save();

        $this->assertTrue($can(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $this->assertFalse($can(TestDefine::TESTDATA_USER_LOGINID_USER2));
        $this->assertTrue($can(TestDefine::TESTDATA_USER_LOGINID_USER1));

        $permission->permissions = [];
        $permission->save();
        $this->assertFalse($can(TestDefine::TESTDATA_USER_LOGINID_USER1));
    }

    /** a plugin turned off and on again */
    public function testAPluginTurnedOffIsSeenAtOnce(): void
    {
        $this->useCache(true);
        $plugin = Plugin::query()->where('active_flg', 1)->firstOrFail();
        $active = function () use ($plugin): bool {
            System::clearRequestSession();
            return boolval(Plugin::recordsCacheBy(['id'], [$plugin->id])->first()->active_flg);
        };
        $this->assertTrue($active());
        try {
            $plugin->active_flg = 0;
            $plugin->save();
            $this->assertFalse($active());
        } finally {
            $plugin->active_flg = 1;
            $plugin->save();
        }
        $this->assertTrue($active());
    }

    /** the tables that select a table: found by the type of the columns, in the order of the columns */
    public function testTheTablesThatSelectATableAreTheSame(): void
    {
        $this->useCache(false);
        $found = 0;
        foreach (CustomTable::query()->get() as $table) {
            $expected = CustomColumn::query()->get()->filter(function ($column) use ($table) {
                return ColumnType::isSelectTable($column) && isMatchString(array_get($column->select_target_table, 'id'), $table->id) && $column->index_enabled
                    && boolval($column->custom_table->getOption('search_enabled'));
            })->pluck('id')->values()->all();
            $actual = RelationTable::getRelationTables($table, false)
                ->filter(fn ($relation) => isset($relation->selectTablePivotColumn))
                ->map(fn ($relation) => $relation->selectTablePivotColumn->id)->values()->all();
            $this->assertSame($expected, $actual, $table->table_name);
            $found += count($actual);
        }
        $this->assertGreaterThan(0, $found);
    }
}
