<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Storage\PluginSqlWrites;
use Exceedone\Exment\Services\Storage\PluginValueNotices;
use Illuminate\Support\Facades\File;

/** The writes of a plugin into `value` with SQL of its own (PluginSqlWrites). */
class PluginSqlWritesTest extends UnitTestBase
{
    /** @return array<string, array{0: string, 1: int}> the code after "<?php" in line 1, the line the statement begins at */
    public static function writes(): array
    {
        return [
            'one line' => ['DB::update("update `$db` set value = json_set(value, \'$.a\', 1) where id = 1");', 2],
            'a heredoc' => ["\$sql = <<<SQL\n    UPDATE {\$table}\n       SET updated_at = now(),\n           `value` = JSON_SET(\n               `value`, '\$.a', ?)\n     WHERE id = ?\nSQL;\nDB::statement(\$sql, \$bind);", 3],
            'quotes put together' => ["DB::update('update ' . \$db\n    . ' set '\n    . 'value = ? where id = ?', [\$json, \$id]);", 2],
            'the PDO' => ["\$pdo->prepare(\"\n  update \$t t\n  set t.value = json_remove(t.value, '\$.a')\n\")->execute();", 3],
            'unprepared' => ["DB::unprepared(\"UPDATE exm__0123 SET\n  value = json_replace(value, '\$.a', 2)\");", 2],
            'an insert' => ["DB::statement(\"insert into \$t (id,\n  suuid, value)\n  values (?, ?, ?)\", \$row);", 2],
            'a replace' => ["DB::insert(\"replace into `\$t` (`id`, `value`) values (1, '{}')\");", 2],
            'an expression for the builder' => ["DB::table(\$t)->where('id', 1)->update([\n  'value' =>\n    DB::raw(\"json_set(value, '\$.a', 1)\"),\n]);", 3],
            'an expression for a key' => ["\$q->update(['value->a' => new \\Illuminate\\Database\\Query\\Expression(\n  '1 + 1')]);", 2],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('writes')]
    public function testAWriteIsFoundWhereItBegins(string $code, int $line): void
    {
        $this->assertSame([$line], PluginSqlWrites::linesOf("<?php\n" . $code));
        // also when a comment stands before it, and not when it is one
        $this->assertSame([$line + 2], PluginSqlWrites::linesOf("<?php\n// update x set\n/* value = 1 */\n" . $code));
        $this->assertSame([], PluginSqlWrites::linesOf("<?php\n/*\n" . str_replace('*/', '', $code) . "\n*/"));
    }

    /** @return array<string, array{0: string, 1: bool}> the code, whether it is told */
    public static function tables(): array
    {
        return [
            'update' => ["DB::update('update my_settings set value = ? where name = ?', [\$v, 'a']);", false],
            'insert' => ["DB::insert('insert into my_settings (name, value) values (?, ?)', \$row);", false],
            'the builder with an expression' => ["DB::table('my_settings')->where('name', 'a')->update(['value' => DB::raw('value + 1')]);", false],
            'an alias' => ["DB::table('my_settings as s')->update(['s.value' => DB::raw('value + 1')]);", false],
            'over several lines' => ["DB::statement(<<<SQL\n  update `my_settings`\n     set value =\n json_set(value, '\$.a', 1)\nSQL);", false],
            'a read' => ["\$rows = DB::select('select name, value from my_settings where value like ?', [\$w]);", false],
            'a search' => ["DB::table('my_settings')->where('value', 'like', \$w)->get();", false],
            'a variable' => ["DB::update(\"update \$table set value = ? where id = 1\", [\$v]);", true],
            'a variable in quotes put together' => ["DB::update('update ' . \$table . ' set value = ? where id = 1', [\$v]);", true],
            'a name made of a variable' => ["DB::update(\"update my_{\$x} set value = ? where id = 1\", [\$v]);", true],
            'a name put together' => ["DB::update('update my_' . \$x . ' set value = ? where id = 1', [\$v]);", true],
            'the builder with a variable' => ["DB::table(\$table)->update(['value' => DB::raw('1')]);", true],
            'the builder with a name put together' => ["DB::table('exm__' . \$suuid)->update(['value' => DB::raw('1')]);", true],
            'a constant' => ["DB::table(self::TABLE)->update(['value' => DB::raw('1')]);", true],
            'the data of Exment' => ["DB::update('update exm__0123 set value = ? where id = 1', [\$v]);", true],
            'both' => ["DB::update('update exm__0123 set value = (select value from my_settings limit 1)');", true],
            'its own from a table of a variable' => ["DB::insert(\"insert into my_settings (name, value) select id, value from \$table\");", true],
            'its own table in a search of something else' => ["\$q->whereRaw(\"json_extract(value, '\$.a') = 1 and id in (select id from my_links)\");", true],
            'its own table beside a model' => ["\$m::query()->whereRaw(\"json_extract(value, '\$.a') = 1\")->whereIn('id', DB::table('my_links')->select('id'));", true],
            'a model, and a table of its own' => ["\$table->getValueModel()->whereRaw(\"json_extract(value, '\$.a') = 1\")->whereIn('id', DB::table('my_links')->select('id'));", true],
            'a model by its name, and a table of its own' => ["CustomTable::getEloquent('customer')->getValueModel()->whereRaw(\"json_extract(value, '\$.a') = 1\")->join('my_links', 'a', 'b')->get();", true],
            'a new query, and a table of its own' => ["\$this->table->getValueModel()->newQuery()->whereRaw(\"json_extract(value, '\$.a') = 1\")->join('my_links', 'a', 'b')->get();", true],
            'a condition on a table of its own' => ["if (DB::table('my_links')->exists()) { \$rows = \$t->getValueModel()->whereRaw(\"json_extract(value, '\$.a') = 1\")->get(); }", true],
            'a condition without brackets' => ["if (DB::table('my_links')->exists()) \$rows = \$t->getValueModel()->whereRaw(\"json_extract(value, '\$.a') = 1\")->get();", true],
            'a model inside of a query on a table of its own' => ["DB::table('my_links')->whereIn('id', \$this->rows()->whereRaw(\"json_extract(value, '\$.a') = 1\")->pluck('id'))->get();", true],
            'something else beside a table of its own' => ["\$this->search(\"json_extract(value, '\$.a') = 1\") || DB::table('my_links')->exists();", true],
            'a database before the name' => ["DB::update('update mydb.exm__0123 set value = ? where id = 1', [\$v]);", true],
            'a database before the name, in quotes' => ["DB::update('update `mydb`.`exm__0123` set value = ? where id = 1', [\$v]);", true],
            'a prefix before the name' => ["DB::update('update pre_exm__0123 set value = ? where id = 1', [\$v]);", true],
            'two tables, a variable' => ["DB::update(\"update my_settings s, {\$db} t set t.value = ? where t.id = s.id\", [\$v]);", true],
            'two tables, the data of Exment' => ["DB::update('update my_settings s, exm__0123 t set t.value = ? where t.id = s.id', [\$v]);", true],
            'a read of two tables' => ["\$rows = DB::select(\"select t.value from my_settings s, {\$db} t where t.value like ?\", [\$w]);", true],
            'a read of two tables, put together' => ["\$rows = DB::select('select t.value from my_settings s, ' . \$db . ' t where t.value like ?', [\$w]);", true],
            'in a function' => ["function save(\$v) { if (\$v) { DB::table('my_settings')->where('id', \$this->id)->update(['value' => DB::raw('value + 1')]); } }", false],
            'with a return' => ["return DB::table('my_settings')->where('value', 'like', \"%{\$w}%\")->count();", false],
            'the text of a function' => ["DB::select(sprintf('select value from %s where id in (select id from my_links)', \$t));", true],
            'a sign for the name' => ["DB::select('select value from :t where id in (select id from my_links)');", true],
            'two in a line, one of them is told' => ["DB::table('my_settings')->where('value', 'like', 'a')->get(); DB::update(\"update \$table set value = 1\");", true],
            'another statement in the line' => ["DB::table('my_settings')->count(); DB::update(\"update \$table set value = 1\");", true],
        ];
    }

    /** A table of the plugin with a column "value" is not one of Exment's data, when its name is written there. */
    #[\PHPUnit\Framework\Attributes\DataProvider('tables')]
    public function testATableOfThePluginItselfIsNotTold(string $code, bool $told): void
    {
        $folder = storage_path('app/zz_sql_tables_' . getmypid());
        File::makeDirectory($folder, 0755, true, true);
        try {
            File::put($folder . '/A.php', "<?php\n" . $code . "\n");
            $this->assertSame($told ? ['A.php:2'] : [], PluginValueNotices::places($folder));
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /** getIndexColumnName() in a query is told by itself; not in a comment, a text or a function of that name. */
    public function testTheIndexColumn(): void
    {
        $folder = storage_path('app/zz_sql_index_' . getmypid());
        File::makeDirectory($folder . '/tools', 0755, true, true);
        try {
            File::put($folder . '/A.php', <<<'CODE'
<?php
// $title->getIndexColumnName()
$query->where($title->getIndexColumnName(), 'LIKE', 'Exment%');
$query->orderBy($title
    ->getindexcolumnname(false))->select($title?->getIndexColumnName());
$text = 'getIndexColumnName()'; $key = $title->getIndexQueryKey();
class A { public function getIndexColumnName() { return method_exists($this, 'getIndexColumnName'); } }
CODE);
            File::put($folder . '/tools/B.php', "<?php\n\$title->getIndexColumnName();\n");
            $this->assertSame(['A.php:3', 'A.php:5'], PluginValueNotices::indexColumns($folder));
            $this->assertSame([], PluginValueNotices::places($folder));
            $this->assertSame([], PluginValueNotices::indexColumns($folder . '/none'));
            $plugin = new \Exceedone\Exment\Model\Plugin();
            $plugin->forceFill(['plugin_name' => 'ZzIndex', 'plugin_view_name' => 'ZzIndex', 'uuid' => 'zz-index', 'options' => []]);
            $said = strval(PluginValueNotices::textOf($plugin, [], [], ['A.php:3']));
            $this->assertStringContainsString(strval(exmtrans('plugin.value_notice.index_column', ['places' => 'A.php:3'])), $said);
            $this->assertStringNotContainsString(strval(exmtrans('plugin.value_notice.todo')), $said);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /** The time is over: every file is told as not looked at, by each of the two looks. */
    public function testWhenTheTimeIsOver(): void
    {
        $folder = storage_path('app/zz_sql_time_' . getmypid());
        File::makeDirectory($folder, 0755, true, true);
        try {
            File::put($folder . '/A.php', "<?php\nDB::update(\"update \$t\n set value = 1\");\n");
            foreach (['in' => [PluginSqlWrites::class, 'in'], 'places' => [PluginValueNotices::class, 'places']] as $look) {
                $unread = [];
                $this->assertSame([], $look($folder, microtime(true) - 1, $unread));
                $this->assertSame(['A.php' => 'time'], $unread);
            }
        } finally {
            File::deleteDirectory($folder);
        }
    }

    public function testOtherCodeIsNotTold(): void
    {
        $code = <<<'CODE'
<?php
DB::table($t)->where('id', 1)->update(['value->a' => 1, 'updated_at' => now()]);
DB::table($t)->where('id', 1)->update(['value' => json_encode($value)]);
DB::update('update systems set value = ? where id = ?', [$text, $id]);
DB::statement("insert into gw_settings (name, value) values (?, ?)", $row);
DB::update("update `$t` set updated_at = now() where id = 1"); $value = 1; $row->value = 2;
$sql = "update $t set name = ?"; $set = ['value' => 5]; $this->value = $set['value'];
$rows = DB::select("select json_remove(value, '$.a') as value from exm__a");
$text = 'Update the settings'; $model->setValue('a', 1)->save();
CODE;
        $this->assertSame([], PluginSqlWrites::linesOf($code));
    }

    /** The places of a plugin: of both looks, each once, in the order of the files and lines. */
    public function testThePlacesOfAFolder(): void
    {
        $folder = storage_path('app/zz_sql_writes_' . getmypid());
        File::makeDirectory($folder . '/tools', 0755, true, true);
        try {
            $write = "DB::update(\"update \$t\n  set value =\n    ? where id = 1\");\n";
            File::put($folder . '/Plugin.php', "<?php\n\$q->whereRaw(\"json_extract(value, '\$.a') = 1\");\n" . str_repeat("\n", 7) . $write . "DB::update(\"update \$t set value = ?\");\n");
            File::put($folder . '/A.php', "<?php\n" . $write);
            File::put($folder . '/tools/T.php', "<?php\n" . $write);
            $unread = [];
            $this->assertSame(['A.php:2', 'Plugin.php:2', 'Plugin.php:10', 'Plugin.php:13'], PluginValueNotices::places($folder, null, $unread));
            $this->assertSame([], $unread);
            $this->assertSame([], PluginValueNotices::places($folder . '/none'));
        } finally {
            File::deleteDirectory($folder);
        }
    }
}
