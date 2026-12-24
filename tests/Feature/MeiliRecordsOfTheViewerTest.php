<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\ExmentServiceProvider;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Meili\ExmentIndexer;
use Exceedone\Exment\Tests\Support\MeiliServer;
use Exceedone\Exment\Tests\TestDefine;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the search shows a user who may see some records of a table and not the others: in the suggestions of the header, the
 * results, the counts and the list. Each test looks at both sides: a search that finds nothing at all would hide everything
 * too. On a table that keeps its values as JSON, and on one with typed columns only.
 *
 * Needs a running Meilisearch (MeiliServer), but for the test without one. Makes its own tables, without a transaction: a
 * change of a column is sent to the index after its commit.
 */
class MeiliRecordsOfTheViewerTest extends FeatureTestBase
{
    use MeiliServer;

    private const TABLE = 'meili_test_memo';
    private const WORD = 'quarterly';

    /** @var mixed the features before the test */
    private $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->features = System::features();
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        $this->dropMeiliIndex();
        $this->dropMeiliTables();
        $this->dropMeiliRoleGroups();
        System::features($this->features);
        config(['exment.data_encryption_keys' => '']);
        DataKeys::reset();
        ExmentIndexer::forgetIndexProbes();
        System::clearCache();
        parent::tearDown();
    }

    private function admin(): LoginUser
    {
        $admin = LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertInstanceOf(LoginUser::class, $admin);
        return $admin;
    }

    /** @return array<string, array{0: string}> */
    public static function kinds(): array
    {
        return ['JSON' => ['json'], 'typed columns only' => ['typed']];
    }

    /**
     * Six records with the word: three of the viewer, three of the administrator.
     *
     * @param array<int, string> $permissions
     * @return array{0: CustomTable, 1: LoginUser, 2: array<int, string>, 3: array<int, string>} the table, the viewer, their titles, the other titles
     */
    private function records(string $kind, array $permissions = ['custom_value_view', 'custom_value_edit']): array
    {
        $table = $this->makeMeiliTable(self::TABLE, [['title', ColumnType::TEXT, self::searched()], ['detail', ColumnType::TEXT, self::searched()]], $kind);
        $viewer = $this->viewerOf($table, $permissions);
        $mine = [];
        $others = [];
        foreach (['Amber', 'Birch', 'Cedar'] as $name) {
            $this->actAs($viewer);
            $mine[] = $title = self::WORD . " report $name";
            $table->getValueModel()->setValue(['title' => $title, 'detail' => "detail of $name"])->save();
            $this->actAs($this->admin());
            $others[] = $title = self::WORD . " secret $name";
            $table->getValueModel()->setValue(['title' => $title, 'detail' => "hidden of $name"])->save();
        }
        $this->assertSame(6, \DB::table(getDBTableName($table))->count());
        $this->actAs($viewer);
        return [$table, $viewer, $mine, $others];
    }

    /** @return array<int, string> the titles the header suggests */
    private function suggested(string $query): array
    {
        $out = array_map(fn ($row) => strval($row['value'] ?? ''), (array)$this->get(admin_url('search/header') . '?query=' . rawurlencode($query))->assertOk()->json());
        sort($out);
        return $out;
    }

    /** @return array{0: int, 1: string} how many the results say, and their HTML */
    private function results(string $query): array
    {
        $json = (array)$this->get(admin_url('search/list') . '?query=' . rawurlencode($query) . '&table_name=' . self::TABLE)->assertOk()->json();
        $this->assertStringNotContainsString(strval(exmtrans('search.partial_results')), strval($json['body'] ?? ''));
        return [intval($json['total'] ?? -1), strval($json['body'] ?? '')];
    }

    #[DataProvider('kinds')]
    public function testOnlyTheRecordsTheViewerMaySeeAreFound(string $kind): void
    {
        [$table, $viewer, $mine, $others] = $this->records($kind);
        $this->makeMeiliIndex($table);
        $this->actAs($viewer);

        // the header: each of theirs, none of the others, also when the hidden words are typed
        $this->assertSame($mine, $this->suggested(self::WORD));
        $this->assertSame([], $this->suggested('secret'));
        $this->assertSame([], $this->suggested('hidden'));

        // the results and their count
        [$total, $body] = $this->results(self::WORD);
        $this->assertSame(3, $total);
        foreach ($mine as $title) {
            $this->assertStringContainsString($title, $body);
        }
        $this->assertStringNotContainsString('secret', $body);
        $this->assertStringNotContainsString('hidden of', $body);
        $this->assertSame(0, $this->results('secret')[0]);

        // the counts beside the results: none for a table seen record by record
        $page = strval($this->get(admin_url('search') . '?query=' . self::WORD)->assertOk()->getContent());
        $this->assertStringContainsString('meili-filter', $page);
        $this->assertStringNotContainsString('name="tables[]" value="' . self::TABLE . '"', $page);
        $this->assertStringNotContainsString('secret', $page);

        // the search of the list
        $list = strval($this->get(admin_url('data/' . self::TABLE) . '?query=' . self::WORD)->assertOk()->getContent());
        foreach ($mine as $title) {
            $this->assertStringContainsString($title, $list);
        }
        $this->assertStringNotContainsString('secret', $list);

        // an administrator finds all six
        $this->actAs($this->admin());
        $all = array_merge($mine, $others);
        sort($all);
        $this->assertSame($all, $this->suggested(self::WORD));
        $this->assertSame(6, $this->results(self::WORD)[0]);
        $page = strval($this->get(admin_url('search') . '?query=' . self::WORD)->assertOk()->getContent());
        $this->assertMatchesRegularExpression('/name="tables\[\]"\s+value="' . self::TABLE . '".{0,400}?\b6\b/su', $page);
    }

    /** Without Meilisearch the header suggests the names of the records, no part of what is in them */
    #[DataProvider('kinds')]
    public function testWithoutMeilisearchTheHeaderSuggestsNamesOnly(string $kind): void
    {
        config(['meilisearch.global_search' => false]);
        [, , $mine] = $this->records($kind);

        $this->assertSame($mine, $this->suggested(self::WORD));
        // found by another column: the name of the record, not the text it was found by
        $rows = (array)$this->get(admin_url('search/header') . '?query=' . rawurlencode('detail of Birch'))->assertOk()->json();
        $this->assertSame([$mine[1]], array_column($rows, 'value'));
        $this->assertStringNotContainsString('detail of', strval(json_encode($rows)));
        $this->assertSame([], $this->suggested('secret'));
        $this->assertSame([], $this->suggested('hidden'));
    }

    /**
     * @param array<string, string> $options
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function saveColumn(CustomTable $table, string $name, array $options): \Illuminate\Testing\TestResponse
    {
        $column = CustomColumn::getEloquent($name, $table);
        $this->assertInstanceOf(CustomColumn::class, $column);
        return $this->from(admin_url('column/' . self::TABLE . "/{$column->id}/edit"))->put(admin_url('column/' . self::TABLE . "/{$column->id}"), [
            'column_view_name' => $name, 'column_type' => ColumnType::TEXT, 'options' => $options,
        ]);
    }

    /** What a site started with MEILISEARCH_REALTIME_SYNC does: a change of a record or a column goes to the index */
    private function keepIndexCurrent(): void
    {
        $index = config('meilisearch.index');
        config(['meilisearch.realtime_sync' => true]);
        $provider = $this->app->getProvider(ExmentServiceProvider::class);
        (new \ReflectionMethod($provider, 'bootMeilisearch'))->invoke($provider);
        config(['meilisearch.realtime_sync' => true, 'meilisearch.global_search' => true, 'meilisearch.index' => $index]);
    }

    /** An encrypted column is no target of the search: refused together, and what was found by it is gone */
    #[DataProvider('kinds')]
    public function testAnEncryptedColumnIsNotFound(string $kind): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32)), 'queue.default' => 'sync']);
        DataKeys::reset();
        System::features(array_merge((array)$this->features, [EncryptedColumns::FEATURE => ['enabled' => true, 'role_groups' => null, 'menu' => true]]));
        System::clearCache();
        [$table, , $mine] = $this->records($kind);
        $this->makeMeiliIndex($table);
        $this->keepIndexCurrent();
        $this->actAs($this->admin());
        $isEncrypted = function (): bool {
            System::clearCache();
            System::clearRequestSession();
            return EncryptedColumns::isEncrypted(CustomColumn::getEloquent('detail', CustomTable::getEloquent(self::TABLE)));
        };
        $this->assertContains($mine[1], $this->suggested('detail of Birch'));
        $this->assertStringContainsString($mine[1], $this->results('detail of Birch')[1]);

        // both at once: refused, and nothing changes
        $this->saveColumn($table, 'detail', self::searched() + ['encrypted' => '1', 'encrypted_key_backup' => '1'])->assertSessionHasErrors();
        $this->assertFalse($isEncrypted());
        $this->assertContains($mine[1], $this->suggested('detail of Birch'));

        // encrypted, and no target of the search any more
        $this->saveColumn($table, 'detail', ['index_enabled' => '0', 'freeword_search' => '0', 'encrypted' => '1', 'encrypted_key_backup' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($isEncrypted());
        foreach (['detail of Birch', 'Birch', 'hidden'] as $query) {
            $said = strval($this->get(admin_url('search/header') . '?query=' . rawurlencode($query))->assertOk()->getContent());
            $this->assertStringNotContainsString('detail of', $said, $query);
            $this->assertStringNotContainsString('hidden of', $said, $query);
            $this->assertStringNotContainsString('detail of', $this->results($query)[1], $query);
        }
        $this->assertSame(0, $this->results('hidden')[0]);
        // by its title it is found as before
        $this->assertSame([$mine[1]], array_values(array_filter($this->suggested('Birch'), fn ($title) => $title === $mine[1])));
    }
}
