<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\SystemRequire\Tuning\SearchIndexTuning;
use Exceedone\Exment\Services\SystemRequire\Tuning\ViewUsage;
use Exceedone\Exment\Tests\TestDefine;

/**
 * From how many rows the tuning page and the performance advice take a table as large:
 * 10,000 unless config exment.tuning.large_rows (EXMENT_TUNING_LARGE_ROWS) says otherwise.
 * And the text of "little change expected" says that a column with a search index is not counted.
 */
class TuningLargeRowsTest extends UnitTestBase
{
    /** @var mixed */
    private $before;

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = config('exment.tuning');
    }

    protected function tearDown(): void
    {
        config(['exment.tuning' => $this->before]);
        parent::tearDown();
    }

    /**
     * @phpstan-impure
     */
    private function largeRows(mixed $setting): int
    {
        config(['exment.tuning.large_rows' => $setting]);
        return SearchIndexTuning::largeRows();
    }

    /**
     * @phpstan-impure
     */
    private function current(): int
    {
        return SearchIndexTuning::largeRows();
    }

    public function testTheDefaultIsTenThousand(): void
    {
        // as config/exment.php gives it (no EXMENT_TUNING_LARGE_ROWS)
        $this->assertSame(SearchIndexTuning::LARGE_ROWS, $this->largeRows(10000));

        // not set, or not a number: the default
        config(['exment.tuning' => null]);
        $this->assertSame(SearchIndexTuning::LARGE_ROWS, $this->current());
        $this->assertSame(SearchIndexTuning::LARGE_ROWS, $this->largeRows(null));
        $this->assertSame(SearchIndexTuning::LARGE_ROWS, $this->largeRows(''));
        $this->assertSame(SearchIndexTuning::LARGE_ROWS, $this->largeRows('many'));
    }

    public function testTheConfigFileGivesTheDefault(): void
    {
        $config = require __DIR__ . '/../../config/exment.php';
        $this->assertSame(10000, intval(data_get($config, 'tuning.large_rows')));
    }

    public function testTheSettingIsUsed(): void
    {
        $this->assertSame(500, $this->largeRows(500));
        $this->assertSame(500, $this->largeRows('500'));
        $this->assertSame(250000, $this->largeRows(250000));
    }

    public function testNeverUnderTheFloor(): void
    {
        $this->assertSame(SearchIndexTuning::LARGE_ROWS_MIN, $this->largeRows(5));
        $this->assertSame(SearchIndexTuning::LARGE_ROWS_MIN, $this->largeRows(0));
        $this->assertSame(SearchIndexTuning::LARGE_ROWS_MIN, $this->largeRows(-1));
    }

    public function testTheViewsOfATableAreReadFromTheSetting(): void
    {
        /** @var CustomTable $table */
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT);
        $stats = ['tables' => [$table->table_name => ['rows' => 600]]];

        // the default: 600 rows are not a large table
        $this->assertSame([], (new ViewUsage($stats))->largeTables());

        config(['exment.tuning.large_rows' => 500]);
        $this->assertSame([intval($table->id) => 600], (new ViewUsage($stats))->largeTables());

        config(['exment.tuning.large_rows' => 601]);
        $this->assertSame([], (new ViewUsage($stats))->largeTables());
    }

    public function testLittleChangeSaysThatIndexedColumnsAreNotCounted(): void
    {
        $words = [
            'en' => 'search index',
            'ja' => '検索のインデックス',
            'de' => 'Suchindex',
            'es' => 'índice de búsqueda',
            'ko' => '검색 인덱스',
            'vi' => 'search index',
            'zh_CN' => '搜索索引',
        ];
        foreach ($words as $locale => $word) {
            $text = strval(trans('exment::exment.tuning.advice.estimate_gain_none', [], $locale));
            $this->assertStringContainsString($word, $text, $locale);
        }
    }
}
