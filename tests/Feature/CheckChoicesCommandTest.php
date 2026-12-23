<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * exment:check-choices: the choice columns in which a label is the value of another choice, and the changes in the
 * history that look like one a save made. It reads only.
 */
class CheckChoicesCommandTest extends FeatureTestBase
{
    use DatabaseTransactions;

    private const TABLE = TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function tearDown(): void
    {
        System::clearCache();
        parent::tearDown();
    }

    private function choices(string $items): void
    {
        $column = CustomColumn::getEloquent('select_valtext', self::TABLE);
        $this->assertInstanceOf(CustomColumn::class, $column);
        CustomColumn::query()->where('id', $column->id)->firstOrFail()->setOption('select_item_valtext', $items)->save();
        System::clearCache();
        System::clearRequestSession();
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: int, 1: string}
     */
    private function check(array $options = []): array
    {
        $exit = Artisan::call('exment:check-choices', $options);

        return [$exit, Artisan::output()];
    }

    public function testAColumnWithoutSuchLabelsIsNotListed(): void
    {
        $this->choices("a,A\r\nb,B");
        [$exit, $output] = $this->check();

        $this->assertStringNotContainsString(self::TABLE . '.select_valtext:', $output);
        $this->assertSame(0, $exit, $output);
    }

    public function testTheColumnAndTheChangesOfTheHistoryAreListed(): void
    {
        $this->choices("1,2\r\n2,3\r\n3,x");
        $table = CustomTable::getEloquent(self::TABLE);
        $this->assertInstanceOf(CustomTable::class, $table);
        $id = intval($table->getValueModel()->newQuery()->firstOrFail()->id);
        $made = [];
        foreach ([['2', '1'], ['1', '2'], ['3', '1'], ['3', '2'], ['2', '2']] as $i => [$old, $new]) {
            $made["$old -> $new"] = 9000 + $i;
            DB::table('revisions')->insert(['suuid' => short_uuid(), 'revisionable_type' => self::TABLE, 'revisionable_id' => $id, 'revision_no' => 9000 + $i, 'key' => 'value',
                'old_value' => json_encode(['select_valtext' => $old, 'text' => 'a']), 'new_value' => json_encode(['select_valtext' => $new, 'text' => 'b']), 'created_at' => now(), 'updated_at' => now()]);
        }
        $before = DB::table('revisions')->count();

        [$exit, $output] = $this->check();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString(self::TABLE . '.select_valtext: 2 -> 1, 3 -> 2', $output);
        $this->assertStringNotContainsString('revision 90', $output, 'without the option no history');

        [, $output] = $this->check(['--history' => true]);
        foreach ($made as $change => $no) {
            in_array($change, ['2 -> 1', '3 -> 2'], true)
                ? $this->assertStringContainsString("record $id, revision $no, ", $output, $change)
                : $this->assertStringNotContainsString("revision $no,", $output, $change);
        }
        $this->assertSame($before, DB::table('revisions')->count());
    }
}
