<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\StorageCleanup;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\UnfitCells;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A column that takes several records, users or organizations, given a text of ids separated by commas ("1,2") by the API,
 * keeps it as one element (["1,2"]). Every one of them is shown, in the list, the detail, the API and getValue(), each with
 * the permission of the viewer; what is stored stays as it is. ISOLATED test database only (DDL, not transactional).
 */
class StorageReferenceListTextTest extends ApiTestBase
{
    use IsolatedStorageFixture;
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    private function table(string $kind): CustomTable
    {
        $several = ['multiple_enabled' => '1'];
        return $this->makeTable($kind, 'reflist', [
            ['refs', ColumnType::SELECT_TABLE, $several + ['select_target_table_name' => TestDefine::TESTDATA_TABLE_NAME_EDIT]],
            ['users', ColumnType::USER, $several],
            ['orgs', ColumnType::ORGANIZATION, $several],
            ['memo', ColumnType::TEXT, []],
        ]);
    }

    private function as(string $user): void
    {
        app('auth')->forgetGuards();
        // a call of the API before leaves its own login as the one Exment asks
        \Exment::setGuard(\Exceedone\Exment\Model\Define::AUTHENTICATE_KEY_WEB);
        System::clearRequestSession();
        $this->actingAs(LoginUser::findOrFail($user), 'admin');
        $this->assertSame($user, strval(\Exment::user()?->id));
    }

    /**
     * A record of the table referred to that the user sees, and one the user does not.
     *
     * @return array{0: int, 1: int}
     */
    private function seenAndHidden(string $user): array
    {
        $target = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $ids = DB::table(getDBTableName($target))->whereNull('deleted_at')->orderBy('id')->limit(200)->pluck('id')->all();
        $this->as($user);
        $found = [true => null, false => null];
        foreach ($ids as $id) {
            $found[$target->getValueModel($id) !== null] ??= intval($id);
        }
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertNotNull($found[true], 'a record the user sees');
        $this->assertNotNull($found[false], 'a record the user does not see');
        return [$found[true], $found[false]];
    }

    private function row(CustomTable $table, int $id): CustomValue
    {
        $row = $this->fresh($table->table_name)->getValueModel($id);
        $this->assertInstanceOf(CustomValue::class, $row);
        return $row;
    }

    /** @return array<int, int> the ids; -1 for the words "no permission" */
    private static function idsOf(mixed $values): array
    {
        return collect(is_list($values) ? $values : [$values])->filter()->map(fn ($value) => $value instanceof CustomValue ? intval($value->id) : -1)->values()->all();
    }

    #[DataProvider('kinds')]
    public function testEveryRecordOfTheTextIsShown(string $kind): void
    {
        [$seen, $hidden] = $this->seenAndHidden(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $table = $this->table($kind);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $ids = ['text' => 0, 'list' => 0];
        foreach (['text' => ["$seen,$hidden", '2,3', '1, 2'], 'list' => [["$seen", "$hidden"], ['2', '3'], ['1', '2']]] as $form => [$refs, $users, $orgs]) {
            $response = $this->withHeaders(['Authorization' => "Bearer $token"])->post(admin_urls('api', 'data', $table->table_name), ['value' => ['refs' => $refs, 'users' => $users, 'orgs' => $orgs, 'memo' => $form]]);
            $response->assertStatus(201);
            $ids[$form] = intval($response->json('id'));
        }
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $text = $this->row($table, $ids['text']);
        $this->assertSame(["$seen,$hidden"], array_values(toArray($text->value['refs'])), 'stored as it was given');
        $list = $this->row($table, $ids['list']);
        foreach (['refs' => [$seen, $hidden], 'users' => [2, 3], 'orgs' => [1, 2]] as $column => $expected) {
            foreach ([TestDefine::TESTDATA_USER_LOGINID_ADMIN, TestDefine::TESTDATA_USER_LOGINID_USER2] as $user) {
                $this->as($user);
                [$text, $list] = [$this->row($table, $ids['text']), $this->row($table, $ids['list'])];
                $this->assertNotSame('', strval($list->getValue($column, true)), $column);
                $this->assertSame($list->getValue($column, true), $text->getValue($column, true), "$column: the text, user $user");
                $this->assertSame(self::idsOf($list->getValue($column)), self::idsOf($text->getValue($column)), "$column: getValue(), user $user");
                foreach (['html', 'text'] as $way) {
                    $item = fn (CustomValue $row) => strval($this->column($table, $column)->column_item->setCustomValue($row)->{$way}());
                    $this->assertSame($item($list), $item($text), "$column: $way, user $user");
                }
                if ($user === TestDefine::TESTDATA_USER_LOGINID_ADMIN) {
                    $this->assertSame($expected, self::idsOf($text->getValue($column)), $column);
                }
            }
        }
        $this->as(TestDefine::TESTDATA_USER_LOGINID_USER2);
        $text = $this->row($table, $ids['text']);
        $this->assertSame([$seen, -1], self::idsOf($text->getValue('refs')), 'the record the user sees, and the words for the other');
        $this->assertStringContainsString(exmtrans('common.message.no_permission'), strval($text->getValue('refs', true)));
        $page = $this->get(admin_url("data/{$table->table_name}"));
        $page->assertStatus(200);
        $this->assertSame(2, substr_count((string)$page->getContent(), exmtrans('common.message.no_permission')), 'the list says so for both rows');
        // read, not written: the same text is stored, and other values are read as before
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $this->assertSame(["$seen,$hidden"], array_values(toArray($this->row($table, $ids['text'])->value['refs'])));
        foreach (['x,y', '1,,2', '1;2', '1.5,2'] as $other) {
            $row = $this->fresh($table->table_name)->getValueModel();
            $row->setValue(['refs' => [$other, "$seen"]]);
            $this->assertSame([$seen], self::idsOf($row->getValue('refs')), "'$other' is no list of ids");
        }
    }

    /** A table with such a text is converted: nothing is refused, counted as not fitting or lost, on the way to typed columns only. */
    public function testTheTextGoesThroughTheConversion(): void
    {
        $table = $this->table('json');
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $response = $this->withHeaders(['Authorization' => "Bearer $token"])->post(admin_urls('api', 'data', $table->table_name), ['value' => ['refs' => '1,2', 'users' => '2,3', 'orgs' => '1,2', 'memo' => 'x']]);
        $response->assertStatus(201);
        $id = intval($response->json('id'));
        $this->as(TestDefine::TESTDATA_USER_LOGINID_ADMIN);
        $columns = ['refs', 'users', 'orgs'];
        $stored = function () use ($table, $id, $columns): array {
            $value = json_decode(strval(DB::table(getDBTableName($table))->where('id', $id)->value('value')), true);
            return array_map(fn ($column) => $value[$column] ?? null, array_combine($columns, $columns));
        };
        $shown = fn () => array_map(fn ($column) => $this->row($table, $id)->getValue($column, true), array_combine($columns, $columns));
        [$before, $names] = [$stored(), $shown()];
        $this->assertSame(['refs' => ['1,2'], 'users' => ['2,3'], 'orgs' => ['1,2']], $before);

        $this->toPhysicalRead($this->fresh($table->table_name));
        $this->assertSame($before, $stored(), 'with the copy');
        $this->assertSame($names, $shown(), 'with the copy');
        $summary = UnfitCells::summary($this->fresh($table->table_name));
        $this->assertTrue($summary['complete']);
        $this->assertSame([0, []], [$summary['out_of_range_rows'], $summary['groups']], 'every value fits');

        $verify = app(StorageVerifier::class)->run($this->fresh($table->table_name), 500);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $verify['result'], (string)json_encode($verify));
        app(StorageTransitions::class)->startCleanup($this->fresh($table->table_name), $this->attestation());
        $clean = app(StorageCleanup::class)->run($this->fresh($table->table_name), 500);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $clean['result'], (string)json_encode($clean));
        app(StorageTransitions::class)->finishCleanup($this->fresh($table->table_name));
        $this->assertSame($before, $stored(), 'without the copy');
        $this->assertSame($names, $shown(), 'without the copy');
    }
}
