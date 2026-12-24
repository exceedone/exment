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
