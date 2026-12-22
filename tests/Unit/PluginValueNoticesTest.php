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
            '$q->increment(\'value->count\');',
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

    /** The names a query asks `value` for, with the table or the alias in front. */
    public function testThePathsOfAQuery(): void
    {
        $cases = [
            'json_extract(value, \'$.code\') = 1' => [[null, 'code']],
            'json_unquote(json_extract(`b`.`value`, \'$."code"\')) = ?' => [['b', 'code']],
            'json_extract(exm__a.value, "$.code[0].x")' => [['exm__a', 'code']],
            'b.value->>\'$.code\' = 1 and value->"$.day" > 2' => [['b', 'code'], [null, 'day']],
            'json_contains(value, \'"A"\', \'$.code\')' => [[null, 'code']],
            'json_contains(value, ?, \'$.code\')' => [[null, 'code']],
            'json_search(a.value, \'one\', \'x, (y)\', null, \'$.code\')' => [['a', 'code']],
            'json_contains_path(value, \'one\', \'$.code\')' => [[null, 'code']],
            'json_extract(`value_original`, \'$."code"\')' => [],
            'json_extract(options, \'$.value\')' => [],
            'json_contains_path(`value_original`, \'one\', \'$."code"\') then json_extract(`value_original`, \'$."code"\')' => [],
            'json_length(value) > 1' => [],
        ];
        foreach ($cases as $sql => $paths) {
            $this->assertSame($paths, PluginValueNotices::pathsOf("select * from exm__a where $sql"), $sql);
        }
    }

    public function testTheTablesOfAQuery(): void
    {
        $this->assertSame(['exm__a' => ['exm__a'], 'a' => ['exm__a'], 'exm__b' => ['exm__b'], 'b' => ['exm__b']], PluginValueNotices::namesOf('select * from `exm__a` as `a` inner join `exm__b` as `b` on `a`.`id` = `b`.`id` where `a`.`id` > 1'));
        $this->assertSame(['exm__a' => ['exm__a'], 'exm__b' => ['exm__b'], 'x' => ['exm__b']], PluginValueNotices::namesOf('select * from exm__a left join exm__b x on x.id = exm__a.id order by x.id'));
        $this->assertSame(['exm__a' => ['exm__a'], 't' => ['exm__a', 'exm__b'], 'exm__b' => ['exm__b']], PluginValueNotices::namesOf('select * from exm__a t where t.id in (select t.id from exm__b as t where 1 = 1)'));
    }
}
