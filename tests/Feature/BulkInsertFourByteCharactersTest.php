<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * exment:bulkinsert keeps characters of 4 bytes (an emoji, a rare kanji): in the columns "value.xxx" of the csv, and in a
 * column "value" that has the JSON of the record itself.
 */
class BulkInsertFourByteCharactersTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const TABLE = TestDefine::TESTDATA_TABLE_NO_PERMISSION;
    protected const TEXTS = [990101 => '😀 と 𠮷野家', 990102 => '漢字かな ABC é', 990103 => '👨‍👩‍👧'];

    /** @var string|null */
    protected $folder = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        if (!(DB::connection() instanceof MySqlConnection)) {
            $this->markTestSkipped('LOAD DATA is of MySQL and MariaDB');
        }
        // the command loads tables with the JSON copy only
        if (\Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForTests()) {
            $this->markTestSkipped('every table is physical only (EXMENT_TEST_FORCE_PHYSICAL_ONLY)');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->folder)) {
            \File::deleteDirectory($this->folder);
            DB::table(getDBTableName(static::TABLE))->whereIn('id', array_keys(static::TEXTS))->delete();
        }
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function forms(): array
    {
        return ['a column of the csv for each column' => [false], 'the JSON of the record in one column' => [true]];
    }

    #[DataProvider('forms')]
    public function testTheTextsAreKept(bool $json): void
    {
        // LOAD DATA LOCAL passes over an ID that is there: without this a row left by a test before would be compared
        DB::table(getDBTableName(static::TABLE))->whereIn('id', array_keys(static::TEXTS))->delete();

        $name = 'four_byte_' . bin2hex(random_bytes(4));
        $this->folder = storage_path("app/bulkinsert/{$name}");
        \File::makeDirectory($this->folder, 0755, true);
        $csv = new \SplFileObject($this->folder . '/' . static::TABLE . '.csv', 'w');
        $csv->fputcsv(['id', 'suuid', $json ? 'value' : 'value.text'], escape: '');
        foreach (static::TEXTS as $id => $text) {
            $csv->fputcsv([$id, '', $json ? json_encode(['text' => $text], JSON_UNESCAPED_UNICODE) : $text], escape: '');
        }
        unset($csv);

        $code = \Artisan::call('exment:bulkinsert', ['dir' => $name]);
        $this->assertSame(0, $code, \Artisan::output());

        $rows = DB::table(getDBTableName(static::TABLE))->whereIn('id', array_keys(static::TEXTS))->orderBy('id')->pluck('value', 'id');
        $this->assertSame(static::TEXTS, $rows->map(function ($value) {
            return json_decode(strval($value), true)['text'] ?? null;
        })->all());
    }
}
