<?php

namespace Exceedone\Exment\Tests\Support;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Model\RoleGroupUserOrganization;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Meili\DocumentMapper;
use Exceedone\Exment\Services\Meili\ExmentIndexer;
use Exceedone\Exment\Services\Meili\MeiliClientFactory;
use Exceedone\Exment\Services\Meili\MeiliIndexOwnership;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\EnabledConversion;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Exceedone\Exment\Tests\TestDefine;
use Meilisearch\Client;

/**
 * For the tests that need a running Meilisearch, and tables of their own.
 *
 * Without a server they are skipped. In the group of the CI that has one (EXMENT_TEST_MEILISEARCH=1, unittest.yml) nothing
 * is skipped: what is missing fails.
 */
trait MeiliServer
{
    /** @var array<string, int> the tables made by this test: name => id */
    private $meiliTables = [];

    /** @var string|null the index of this test */
    private $meiliIndex = null;

    /** Something the test needs is not there: skipped, or a failure in the group that has a Meilisearch. */
    protected function meiliMissing(string $what): never
    {
        if (boolval(getenv('EXMENT_TEST_MEILISEARCH'))) {
            $this->fail('this group has a Meilisearch, nothing is skipped: ' . $what);
        }
        $this->markTestSkipped($what);
    }

    protected function meiliClient(): Client
    {
        $client = MeiliClientFactory::make();
        try {
            $client->health();
        } catch (\Throwable $e) {
            $this->meiliMissing('needs a running Meilisearch: ' . $e->getMessage());
        }
        return $client;
    }

    /** An index of this test with the records of these tables, as exment:meili-index writes it; the search uses it. */
    protected function makeMeiliIndex(CustomTable ...$tables): void
    {
        $client = $this->meiliClient();
        $this->meiliIndex = 'exment_test_' . substr(md5(uniqid('', true)), 0, 10);
        config(['meilisearch.global_search' => true, 'meilisearch.index' => $this->meiliIndex]);
        ExmentIndexer::forgetIndexProbes();
        $indexer = new ExmentIndexer($client, new DocumentMapper(), $this->meiliIndex, 100);
        $indexer->ensureIndex();
        $user = \Auth::guard('admin')->user();
        $this->actAs(null);
        foreach ($tables as $table) {
            $ids = \DB::table(getDBTableName($table))->whereNull('deleted_at')->orderBy('id')->pluck('id')->all();
            $this->assertSame(count($ids), $indexer->reindexIds($table, $ids));
        }
        ExmentIndexer::markIndexBuilt($this->meiliIndex);
        $this->actAs($user instanceof LoginUser ? $user : null);
        $this->assertTrue(ExmentIndexer::indexIsBuilt());
    }

    protected function dropMeiliIndex(): void
    {
        if ($this->meiliIndex === null) {
            return;
        }
        $client = MeiliClientFactory::make();
        foreach ([$this->meiliIndex, MeiliIndexOwnership::markerIndexName($this->meiliIndex)] as $name) {
            try {
                $client->waitForTask($client->deleteIndex($name)['taskUid'], 30000);
            } catch (\Throwable $e) {
                fwrite(STDERR, "\ncould not drop the index $name: " . $e->getMessage() . "\n");
            }
        }
        $this->meiliIndex = null;
        ExmentIndexer::forgetIndexProbes();
    }

    /**
     * A table of this test, found by the search. Made with DDL (which ends an open transaction): dropMeiliTables() removes it.
     *
     * @param array<int, array{0: string, 1: string, 2?: array<string, mixed>}> $columns name, type, options
     * @param string $kind 'json', or 'typed' (typed columns without the JSON copy, a new table of 8.0)
     */
    protected function makeMeiliTable(string $name, array $columns, string $kind = 'json'): CustomTable
    {
        $this->removeMeiliTable($name); // left by a run that was stopped
        config(['exment.storage_physical_only' => $kind === 'typed']);
        if ($kind === 'typed') {
            // as on a new site of 8.0; the installation of the tests has it off
            $this->app->instance(ConversionAvailability::class, new EnabledConversion());
        }
        (new TemplateImporter())->setStorageMode($kind === 'typed' ? StorageMode::PHYSICAL : StorageMode::JSON)->import(['custom_tables' => [[
            'table_name' => $name,
            'table_view_name' => $name,
            'description' => '',
            'options' => ['search_enabled' => 1],
            'custom_columns' => array_map(fn ($c) => ['column_name' => $c[0], 'column_view_name' => $c[0], 'column_type' => $c[1], 'options' => $c[2] ?? []], $columns),
        ]]]);
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        $this->meiliTables[$name] = intval($table->id);
        // (a run of the CI makes every table with typed columns only: EXMENT_TEST_FORCE_PHYSICAL_ONLY)
        $this->assertSame($kind === 'typed' || boolval(getenv('EXMENT_TEST_FORCE_PHYSICAL_ONLY')), ShadowlessQuery::appliesTo($table), "$name keeps its values as asked");
        \Exceedone\Exment\Middleware\Morph::defineMorphMap();
        return $table;
    }

    protected function dropMeiliTables(): void
    {
        foreach (array_reverse(array_keys($this->meiliTables)) as $name) {
            $this->removeMeiliTable(strval($name));
        }
        $this->meiliTables = [];
    }

    private function removeMeiliTable(string $name): void
    {
        $table = CustomTable::where('table_name', $name)->first();
        if ($table instanceof CustomTable) {
            \DB::table('custom_value_authoritables')->where('parent_type', $name)->delete();
            RoleGroupPermission::where('role_group_permission_type', RoleType::TABLE)->where('role_group_target_id', $table->id)->delete();
            foreach (['custom_table_storage_transitions', 'custom_table_storage_runs'] as $of) {
                if (\Schema::hasTable($of)) {
                    \DB::table($of)->where('custom_table_id', $table->id)->delete();
                }
            }
            $table->delete();
            System::clearCache();
            System::clearRequestSession();
        }
    }

    /** @return array<string, string> the options of a column the search finds */
    protected static function searched(): array
    {
        return ['index_enabled' => '1', 'freeword_search' => '1'];
    }

    /**
     * A user who is no administrator and gets these permissions on the table, by a role group of the test.
     *
     * @param array<int, string> $permissions
     */
    protected function viewerOf(CustomTable $table, array $permissions, string $loginId = TestDefine::TESTDATA_USER_LOGINID_USER2): LoginUser
    {
        $user = LoginUser::find($loginId);
        $this->assertInstanceOf(LoginUser::class, $user);
        $group = RoleGroup::create(['role_group_name' => 'meili_test_' . $loginId . '_' . $table->id, 'role_group_view_name' => 'meili test']);
        RoleGroupPermission::create([
            'role_group_id' => $group->id,
            'role_group_permission_type' => RoleType::TABLE,
            'role_group_target_id' => $table->id,
            'permissions' => $permissions,
        ]);
        RoleGroupUserOrganization::create([
            'role_group_id' => $group->id,
            'role_group_user_org_type' => SystemTableName::USER,
            'role_group_target_id' => $user->getUserId(),
        ]);
        System::clearCache();
        $this->actAs($user);
        $this->assertFalse(boolval(\Exment::user()?->isAdministrator()), 'no administrator');
        $this->assertSame(count(array_intersect($permissions, Permission::AVAILABLE_ALL_CUSTOM_VALUE)) > 0, $table->hasPermission(Permission::AVAILABLE_ALL_CUSTOM_VALUE), 'all the records, or only their own');
        return $user;
    }

    protected function actAs(?LoginUser $user): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        if ($user !== null) {
            $this->be($user, 'admin');
        }
        System::clearRequestSession();
    }

    /** The role groups viewerOf() made. */
    protected function dropMeiliRoleGroups(): void
    {
        foreach (RoleGroup::where('role_group_name', 'like', 'meili\_test\_%')->get() as $group) {
            RoleGroupPermission::where('role_group_id', $group->id)->delete();
            RoleGroupUserOrganization::where('role_group_id', $group->id)->delete();
            $group->delete();
        }
    }
}
