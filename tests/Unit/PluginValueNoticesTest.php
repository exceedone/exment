<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Storage\PluginValueNotices;
use Illuminate\Support\Facades\File;

/**
 * The code of a plugin that reads or writes `value` around Exment is found with its file and line
 * (PluginValueNotices::scan); the query builder, the model and a comment are not such code.
 */
class PluginValueNoticesTest extends UnitTestBase
{
    /** @var string */
    private $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = storage_path('app/zz_value_notice_' . getmypid());
        File::deleteDirectory($this->folder);
        File::makeDirectory($this->folder . '/views', 0755, true);
        File::makeDirectory($this->folder . '/vendor/lib', 0755, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    public function testTheLinesAreFound(): void
    {
        $code = [
            '<?php',
            '$q->whereRaw("json_unquote(json_extract(value, \'$.code\')) = ?", [$code]);',
            '$q->orderByRaw(\'JSON_EXTRACT(`value`, "$.day") desc\');',
            '$q->selectRaw("value->>\'$.name\' as name");',
            '$rows = DB::select("select value->>\'$.name\' as name from exm__a");',
            '$rows = DB::select("select id, value from " . $table);',
            '\DB::update("update $table set value = ? where id = ?", [$json, $id]);',
            '$q->where(\'value\', \'like\', "%$word%");',
            '$q->orWhere("t.value", "LIKE", $word);',
            '$q->whereRaw("t.value like ?", [$word]);',
            'DB::table($t)->upsert([\'id\' => 1, \'value\' => $json], [\'id\']);',
            '$q->update([\'value->qty\' => \DB::raw("qty + 1")]);',
        ];
        $this->assertSame(range(2, count($code)), PluginValueNotices::linesOf(implode("\n", $code)));
    }

    public function testOtherCodeIsNotTold(): void
    {
        $code = <<<'CODE'
<?php
// json_extract(value, '$.code') was used before
/*
 * json_decode($row->value)
 */
$q->where('value->code', $code)->orderBy('value->day')->update(['value->code' => 'A']);
$q->whereJsonContains('value->tags', 'a');
$name = $row->getValue('name'); $all = $row->value; $v = json_decode(DB::table($t)->where('id', 1)->value('value'), true); $v = json_decode($row->value, true);
$q->where('code', 'like', $value); $rows = DB::select('select id from t where a = ?', [$value]); $q->update(['value' => json_encode($v)]); $table->findValue('code', 1);
$json = json_encode(['value' => $value]); $data = json_decode($response->body(), true)['value'];
$options = json_decode($plugin->options, true); $x = ['value' => json_decode($text, true)];
$q->whereRaw("json_extract(options, '$.icon') = ?", ['a']);
$items = array_map(fn ($item) => $item->value->name, $list);
$q->where('id', 1)->increment('value->count', 5); $q->decrement('t.value->count');
CODE;
        $this->assertSame([], PluginValueNotices::linesOf($code));
    }

    public function testAFolderIsScannedWithoutItsLibraries(): void
    {
        File::put($this->folder . '/Plugin.php', "<?php\n\n\$q->whereRaw(\"json_extract(value, '\$.a') = 1\");\n");
        File::put($this->folder . '/views/list.blade.php', "<p>text</p>\n@php \$x = 1; @endphp\n<?php \$rows = DB::select(\"select json_value(value, '\$.a') from exm__b\"); ?>\n");
        File::put($this->folder . '/vendor/lib/Lib.php', "<?php\n\$q->whereRaw(\"json_extract(value, '\$.a') = 1\");\n");
        File::put($this->folder . '/script.js', "json_extract(value, '$.a')");
        $this->assertSame(['Plugin.php:3', 'views/list.blade.php:3'], PluginValueNotices::scan($this->folder));
        $this->assertSame([], PluginValueNotices::scan($this->folder . '/none'));
    }

    /**
     * A large file is read line by line and not split into tokens (the memory of it could end the request). A file that was not
     * looked at is counted, with one line in the log.
     */
    public function testLargeFiles(): void
    {
        $line = "\$q->whereRaw(\"json_extract(value, '\$.a') = 1\");\n";
        File::put($this->folder . '/A.php', "<?php\n" . $line);
        File::put($this->folder . '/Large.php', "<?php\n" . $line . "// $line * $line" . str_repeat('// ' . str_repeat('x', 97) . "\n", 2700) . $line);
        File::put($this->folder . '/Under.php', "<?php\n" . $line . str_repeat("\$a = [1, 2];\n", intdiv(PluginValueNotices::MAX_BYTES - 100, 13)));
        $this->assertGreaterThan(PluginValueNotices::MAX_BYTES, filesize($this->folder . '/Large.php'));
        $this->assertLessThanOrEqual(PluginValueNotices::MAX_BYTES, filesize($this->folder . '/Under.php'));
        $told = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($event) use (&$told) {
            $told[] = $event->message;
        });
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $unread = ['of before' => 'x'];
        $this->assertSame(['A.php:2', 'Large.php:2', 'Large.php:2705', 'Under.php:2'], PluginValueNotices::scan($this->folder, null, $unread));
        $this->assertLessThan(64, (memory_get_peak_usage() - $before) / 1048576, 'the memory of the largest file that is split (MB)');
        $this->assertSame([[], []], [$unread, $told]);

        // over the limit; and a line so long that the search gives up
        File::put($this->folder . '/Huge.php', "<?php\n" . $line . str_repeat('x', PluginValueNotices::MAX_READ));
        $limit = ini_set('pcre.backtrack_limit', '1000');
        $jit = ini_set('pcre.jit', '0');
        try {
            File::put($this->folder . '/Line.php', '<?php DB::select(' . str_repeat('"a" . ', 5000) . "\n" . ' value');
            File::put($this->folder . '/LongLine.php', '<?php DB::select(' . str_repeat('"a" . ', 5000) . ' $value');
            $this->assertSame(['A.php:2', 'Large.php:2', 'Large.php:2705', 'Under.php:2'], PluginValueNotices::scan($this->folder, null, $unread));
        } finally {
            ini_set('pcre.backtrack_limit', strval($limit));
            ini_set('pcre.jit', strval($jit));
        }
        ksort($unread);
        $this->assertSame(['Huge.php' => 'size', 'LongLine.php' => 'search'], $unread);
        $this->assertCount(1, $told);
        $this->assertStringContainsString('2 files were not read: Huge.php (size), LongLine.php (search)', $told[0]);
        PluginValueNotices::scan($this->folder, 0.0, $unread);
        $this->assertSame(['size' => 1, 'time' => 5], array_count_values($unread), 'no time left');
    }
}
