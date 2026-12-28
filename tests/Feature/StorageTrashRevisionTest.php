<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The revisions of a record that goes to the trash and comes back, on a JSON table, on a table that keeps the JSON copy
 * and on a table whose JSON keeps no copy of the single-valued columns (StorageState::CLEANED): each holds the whole
 * value, as the revision of a save does, and going back to it gives every value back. The number of queries of the
 * delete and of the restore does not grow.
 *
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageTrashRevisionTest extends ApiTestBase
{
    use IsolatedStorageFixture;

    private const MODES = ['json', 'physical', 'cleaned'];

    /** @var array<string, array{0: string, 1: array<string, mixed>}> name => type, options */
    private const COLUMNS = [
        'text' => [ColumnType::TEXT, []],
        'area' => [ColumnType::TEXTAREA, []],
        'int' => [ColumnType::INTEGER, []],
        'dec' => [ColumnType::DECIMAL, ['decimal_digit' => '2']],
        'day' => [ColumnType::DATE, []],
        'time' => [ColumnType::TIME, []],
        'dt' => [ColumnType::DATETIME, []],
        'sel' => [ColumnType::SELECT, ['select_item' => "a\nb\nc"]],
        'yesno' => [ColumnType::YESNO, []],
        'usr' => [ColumnType::USER, []],
        'email' => [ColumnType::EMAIL, []],
        'doc' => [ColumnType::FILE, []],
        'none' => [ColumnType::TEXT, []],
        'tags' => [ColumnType::SELECT, ['select_item' => "a\nb\nc", 'multiple_enabled' => '1']],
        'docs' => [ColumnType::FILE, ['multiple_enabled' => '1']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        config(['queue.default' => 'sync']);
    }

    protected function tearDown(): void
    {
        config(['exment.data_encryption_keys' => '']);
        DataKeys::reset();
        parent::tearDown();
    }

    /** A record deleted and restored, one instance and one for each step. */
    public function testTheRevisionsHoldTheWholeValue(): void
    {
        /** @var array<string, array<string, mixed>> $texts */
        $texts = [];
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'trv', self::COLUMNS);
            foreach (['one by one', 'one instance', 'just saved'] as $way) {
                $id = $this->add($table, $this->values());
                $saved = $this->valueOf($table, $id);
                $this->assertSame('1.5', $saved['dec'], "$mode: the values are saved");

                $model = $this->row($table, $id);
                if ($way === 'just saved') {
                    $model->setValue('text', 'Beta')->save();
                    $saved['text'] = 'Beta';
                }
                $model->delete();
                $model = $way === 'one by one' ? $this->row($table, $id) : $model;
                $model->restore();

                $revisions = $this->trashRevisions($table, $id);
                $this->assertCount(2, $revisions, "$mode, $way: the delete and the restore");
                foreach ($revisions as $revision) {
                    $this->assertNull($revision->getAttribute('old_value'));
                    $texts["$way, {$revision->getAttribute('revision_no')}"][$mode] = $revision->getAttribute('new_value');
                    $this->assertSame($saved, self::sorted($revision->getAttribute('new_value')), "$mode, $way: the whole value");
                }
                $this->assertSame($saved, $this->valueOf($table, $id), "$mode, $way: the record is as it was");
            }
        }
        foreach ($texts as $case => $text) {
            $this->assertSame($text['json'], $text['physical'], "$case: the same text as on a JSON table");
            $this->assertSame($text['json'], $text['cleaned'], "$case: the same text as on a JSON table");
        }
    }

    /** Going back to the revision of the delete and to that of the restore gives every value back. */
    public function testGoingBackGivesEveryValueBack(): void
    {
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'trb', self::COLUMNS);
            $id = $this->add($table, $this->values());
            $saved = $this->valueOf($table, $id);
            $this->row($table, $id)->delete();
            $this->row($table, $id)->restore();
            foreach ($this->trashRevisions($table, $id) as $revision) {
                $this->row($table, $id)->setValue(['text' => 'Gamma', 'int' => null, 'dec' => '9.99', 'day' => null, 'sel' => 'c', 'none' => 'x', 'tags' => ['c']])->save();
                $this->assertNotSame($saved, $this->valueOf($table, $id));

                $compared = $this->row($table, $id)->setRevision($revision->getAttribute('suuid'));
                $this->assertSame('Alpha', $compared->getValue('text'), "$mode: the value shown as the past one");

                $this->asAdmin();
                $this->forgetControllers();
                $this->post(admin_urls('data', $table->table_name, $id, 'compare'), ['revision' => $revision->getAttribute('suuid')])->assertRedirect();
                $this->assertSame($saved, $this->valueOf($table, $id), "$mode: every value is back");

                // the save that went back keeps the whole value of before and of after
                $last = $this->row($table, $id)->revisionHistory()->orderByDesc('id')->firstOrFail();
                $this->assertSame('Gamma', self::sorted($last->getAttribute('old_value'))['text'] ?? null, $mode);
                $this->assertSame($saved, self::sorted($last->getAttribute('new_value')), $mode);
            }
        }
    }

    /** The buttons of the list (one, several), the API and the delete for good. */
    public function testEachWayToDelete(): void
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'trw', self::COLUMNS);
            $ids = [];
            for ($i = 0; $i < 4; $i++) {
                $ids[] = $this->add($table, $this->values());
            }
            $saved = $this->valueOf($table, $ids[0]);

            // several on the list, and back
            $this->asAdmin();
            $this->forgetControllers();
            $this->delete(admin_urls('data', $table->table_name, $ids[0] . ',' . $ids[1]))->assertOk();
            $this->asAdmin();
            $this->forgetControllers();
            $this->post(admin_urls('data', $table->table_name, 'rowRestore'), ['id' => $ids[0] . ',' . $ids[1]])->assertOk()->assertJson(['result' => true]);

            // the API: two at once
            $this->forgetControllers();
            System::clearRequestSession();
            $this->withHeaders(['Authorization' => 'Bearer ' . $token])
                ->deleteJson(exment_api_urls('api', 'data', $table->table_name, $ids[2] . ',' . $ids[3]))->assertStatus(204);
            $this->flushHeaders();
            $this->asAdmin();

            foreach ($ids as $i => $id) {
                $revisions = $this->trashRevisions($table, $id);
                $this->assertCount($i < 2 ? 2 : 1, $revisions, $mode);
                foreach ($revisions as $revision) {
                    $this->assertSame($saved, self::sorted($revision->getAttribute('new_value')), "$mode: the record $i");
                }
            }

            // for good: no revision stays
            $this->row($table, $ids[3])->forceDelete();
            $this->assertSame(0, Revision::where('revisionable_type', $table->table_name)->where('revisionable_id', $ids[3])->count(), $mode);
        }
    }

    /** The child rows deleted with their parent. */
    public function testTheChildRows(): void
    {
        foreach (self::MODES as $mode) {
            $parent = $this->tableOf($mode, 'trp', ['text' => self::COLUMNS['text']]);
            $child = $this->tableOf($mode, 'trc', self::COLUMNS);
            CustomRelation::create(['parent_custom_table_id' => $parent->id, 'child_custom_table_id' => $child->id, 'relation_type' => RelationType::ONE_TO_MANY]);
            $parentId = $this->add($parent, ['text' => 'Parent']);
            $model = $this->freshTable($child->table_name)->getValueModel();
            $model->setAttribute('parent_id', $parentId);
            $model->setAttribute('parent_type', $parent->table_name);
            $model->setValue($this->values())->save();
            $childId = (int)$model->id;
            $saved = $this->valueOf($child, $childId);

            $this->row($parent, $parentId)->delete();
            $this->assertNotNull(DB::table(getDBTableName($child))->where('id', $childId)->value('deleted_at'), $mode);
            $revisions = $this->trashRevisions($child, $childId);
            $this->assertCount(1, $revisions, "$mode: the delete of the child");
            $this->assertSame($saved, self::sorted($revisions->firstOrFail()->getAttribute('new_value')), "$mode: the whole value of the child");

            $this->row($parent, $parentId)->restore();
            $this->assertSame(['text' => 'Parent'], $this->valueOf($parent, $parentId), $mode);
            $this->assertSame($saved, $this->valueOf($child, $childId), $mode);
        }
    }

    /** An encrypted column is in the revision as a save writes it. */
    public function testAnEncryptedColumn(): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'tre', ['text' => self::COLUMNS['text'], 'secret' => [ColumnType::TEXT, ['encrypted' => '1']]]);
            $id = $this->add($table, ['text' => 'Alpha', 'secret' => 'plain words']);
            $saved = self::sorted($this->row($table, $id)->revisionHistory()->orderByDesc('id')->firstOrFail()->getAttribute('new_value'));
            $this->assertTrue(EncryptedValue::isEncrypted($saved['secret'] ?? null), $mode);

            $this->row($table, $id)->delete();
            $this->row($table, $id)->restore();
            $revisions = $this->trashRevisions($table, $id);
            $this->assertCount(2, $revisions, $mode);
            foreach ($revisions as $revision) {
                $this->assertSame($saved, self::sorted($revision->getAttribute('new_value')), "$mode: as the save wrote it");
            }
            $this->row($table, $id)->setValue('secret', 'other')->save();
            $this->row($table, $id)->setRevision($revisions->reverse()->firstOrFail()->getAttribute('suuid'))->restore_revision()->save();
            $this->assertSame('plain words', $this->row($table, $id)->getValue('secret'), $mode);
        }
    }

    /** An encrypted column changed in memory, or another column, and deleted without a save: the whole value, the column encrypted. */
    public function testAnEncryptedColumnAndAChangeThatIsNotSaved(): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        $columns = array_intersect_key(self::COLUMNS, array_flip(['text', 'int', 'day', 'sel', 'tags'])) + ['secret' => [ColumnType::TEXT, ['encrypted' => '1']]];
        $expected = [];
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'trn', $columns);
            foreach ([['secret' => 'words never saved'], ['text' => 'Beta'], ['secret' => 'words never saved', 'int' => '77'], ['secret' => null]] as $case => $change) {
                $id = $this->add($table, array_intersect_key($this->values(), $columns) + ['secret' => 'plain words']);
                $this->row($table, $id)->setValue($change)->delete();

                $revision = $this->trashRevisions($table, $id)->firstOrFail();
                $text = strval($revision->getAttribute('new_value'));
                $this->assertStringNotContainsString('words', $text, "$mode, $case: the encrypted column");
                $values = array_filter(self::sorted($text), fn ($value) => $value !== null);
                $secret = $change['secret'] ?? (array_key_exists('secret', $change) ? null : 'plain words');
                if (isset($secret)) {
                    $this->assertTrue(EncryptedValue::isEncrypted($values['secret'] ?? null), "$mode, $case");
                    $this->assertSame($secret, EncryptedValue::decrypt($values['secret']), "$mode, $case");
                } else {
                    $this->assertArrayNotHasKey('secret', $values, "$mode, $case");
                }
                unset($values['secret']);
                $this->assertSame(['day', 'int', 'sel', 'tags', 'text'], array_keys($values), "$mode, $case: every other column is there");
                $expected[$case] ??= $values;
                $this->assertSame($expected[$case], $values, "$mode, $case: as on a JSON table");
                $this->assertStringNotContainsString('words', strval(json_encode(DB::table(getDBTableName($table))->where('id', $id)->first())), "$mode, $case: the row");
            }
        }
    }

    /** A value taken out and not saved before the delete does not come back in the revision. */
    public function testAValueChangedAndNotSaved(): void
    {
        $values = [];
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'tru', self::COLUMNS);
            $id = $this->add($table, $this->values());
            $this->row($table, $id)->setValue(['text' => null, 'int' => '77'])->delete();
            $values[$mode] = self::sorted($this->trashRevisions($table, $id)->firstOrFail()->getAttribute('new_value'));
        }
        $this->assertArrayNotHasKey('text', array_filter($values['json'], fn ($value) => $value !== null));
        $this->assertSame($values['json'], $values['physical']);
        $this->assertSame($values['json'], $values['cleaned']);
    }

    /** The delete and the restore of a record read its row no more than on a JSON table. */
    public function testTheNumberOfQueries(): void
    {
        $counts = [];
        foreach (self::MODES as $mode) {
            $table = $this->tableOf($mode, 'trq', self::COLUMNS);
            // the first one fills what is kept between requests
            foreach ([1, 2] as $round) {
                $id = $this->add($table, $this->values());
                $model = $this->row($table, $id);
                $counts[$mode]['delete'] = $this->queriesOf($table, fn () => $model->delete());
                $model = $this->row($table, $id);
                $counts[$mode]['restore'] = $this->queriesOf($table, fn () => $model->restore());
            }
        }
        $this->assertSame(['rows' => 1, 'revisions' => 2], $counts['json']['delete'], 'one UPDATE of the row; the number of the last revision and the new one');
        $this->assertSame($counts['json'], $counts['physical']);
        $this->assertSame($counts['json'], $counts['cleaned']);
    }

    /**
     * @return array{rows: int, revisions: int}
     */
    private function queriesOf(CustomTable $table, \Closure $do): array
    {
        $counts = new class () {
            public bool $on = true;
            public int $rows = 0;
            public int $revisions = 0;
        };
        $db = getDBTableName($table);
        DB::listen(function ($query) use ($counts, $db) {
            $counts->rows += $counts->on && str_contains($query->sql, $db) ? 1 : 0;
            $counts->revisions += $counts->on && preg_match('/[`"]revisions[`"]/', $query->sql) ? 1 : 0;
        });
        $do();
        $counts->on = false;
        return ['rows' => $counts->rows, 'revisions' => $counts->revisions];
    }

    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        return [
            'text' => 'Alpha', 'area' => "a\r\nb", 'int' => '0012', 'dec' => '1.50', 'day' => '2024-01-02', 'time' => '03:04:05', 'dt' => '2024-01-02 03:04:05',
            // longer than its typed column
            'sel' => 'b', 'yesno' => '1', 'usr' => '1', 'email' => str_repeat('m', 300) . '@example.com',
            'doc' => 'trash/one.txt', 'none' => null, 'tags' => ['a', 'b'], 'docs' => ['trash/two.txt', 'trash/three.txt'],
        ];
    }

    /**
     * The revisions of the delete and the restore: the last ones, without a value before.
     *
     * @return Collection<int, Revision>
     */
    private function trashRevisions(CustomTable $table, int $id): Collection
    {
        // the first one with a delete, and what follows
        $revisions = Revision::where('revisionable_type', $table->table_name)->where('revisionable_id', $id)->orderBy('id')->get();
        $deleted = $revisions->first(fn ($revision) => $revision->getAttribute('deleted_at') !== null);
        $this->assertNotNull($deleted, 'the revision of the delete');
        return $revisions->filter(fn ($revision) => $revision->getKey() >= $deleted->getKey() && $revision->getAttribute('old_value') === null)->values();
    }

    /**
     * @param mixed $json
     * @return array<string, mixed>
     */
    private static function sorted($json): array
    {
        $value = is_array($json) ? $json : json_decode(strval($json), true);
        $value = is_array($value) ? $value : [];
        ksort($value);
        return $value;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function add(CustomTable $table, array $values): int
    {
        $model = $this->freshTable($table->table_name)->getValueModel();
        $model->setValue($values)->save();
        return (int)$model->id;
    }

    /**
     * @param array<string, array{0: string, 1: array<string, mixed>}> $columns
     */
    private function tableOf(string $mode, string $prefix, array $columns): CustomTable
    {
        $name = 'hyb_' . $prefix . substr($mode, 0, 1) . '_' . substr(md5(uniqid('', true)), 0, 6);
        $defines = [];
        foreach ($columns as $column => [$type, $options]) {
            $defines[] = [$column, $type, $options];
        }
        $table = $this->newTable($name, $defines);
        if ($mode !== 'json') {
            $this->toPhysicalRead($table);
        }
        if ($mode === 'cleaned') {
            // an empty table: as after its cleanup
            DB::table('custom_tables')->where('id', $table->id)->update(['storage_state' => StorageState::CLEANED]);
        }
        $this->asAdmin();
        return $this->freshTable($name);
    }

    /** The record, in the trash or not. */
    private function row(CustomTable $table, int $id): CustomValue
    {
        $model = $this->freshTable($table->table_name)->getValueModel()->withTrashed()->find($id);
        $this->assertInstanceOf(CustomValue::class, $model);
        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private function valueOf(CustomTable $table, int $id): array
    {
        return self::sorted($this->row($table, $id)->value);
    }

    /**
     * The routes keep the controller of their first request, with its table.
     */
    private function forgetControllers(): void
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $route->controller = null;
        }
    }

    private function asAdmin(): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function freshTable(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }
}
