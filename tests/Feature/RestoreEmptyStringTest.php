<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Model\Define;
use Illuminate\Support\Facades\DB;

/**
 * The tsv of a backup keeps an empty string and NULL apart: a restore (importTsv) gives back the
 * same values, in the typed columns (pcol_) and value_original of a physical table as in the
 * other columns. A backup before this wrote both as an empty field; its tsv still restores as
 * before (an empty field of an internal column is NULL).
 *
 * Checked on a table of its own (exm__zz...), so the data of the site is not touched.
 * MySQL and MariaDB with LOAD DATA LOCAL INFILE allowed.
 */
class RestoreEmptyStringTest extends FeatureTestBase
{
    public function testTsvLineKeepsNullAndEmptyApart(): void
    {
        $this->assertSame("NULL\t\t\"NULL\"\t\"null\"\t1\t0\ta b\n", MySqlConnection::tsvLine([null, '', 'NULL', 'null', true, false, 'a b']));
        $this->assertSame("\"a\tb\"\t\"x\"\"y\"\t\"l1\nl2\"\t\"r\r\"\n", MySqlConnection::tsvLine(["a\tb", 'x"y', "l1\nl2", "r\r"]));
    }

    public function testARestoreKeepsEmptyStringsAndNulls(): void
    {
        $connection = DB::connection();
        if (!($connection instanceof MySqlConnection)) {
            $this->markTestSkipped('LOAD DATA is MySQL / MariaDB only');
        }
        $enabled = \Closure::bind(function () {
            /** @phpstan-ignore-next-line */
            return $this->localInfileEnabled();
        }, $connection, get_class($connection))();
        if (!$enabled[0] || !$enabled[1]) {
            $this->markTestSkipped('LOAD DATA LOCAL INFILE is not allowed on this database');
        }

        $table = 'exm__zzrestoreempty' . substr(md5(uniqid('', true)), 0, 8);
        $dir = storage_path('app/restore_empty_' . substr(md5(uniqid('', true)), 0, 8));
        \File::ensureDirectoryExists($dir);
        DB::statement("create table `$table` (
            `id` bigint unsigned not null auto_increment primary key,
            `suuid` varchar(20) not null,
            `parent_id` bigint unsigned null,
            `parent_type` varchar(255) null,
            `value` json null,
            `value_original` json null,
            `pcol_aaa` varchar(768) null,
            `pcol_bbb` mediumtext null,
            `pcol_ccc` bigint null,
            `pcol_ddd` decimal(20, 4) null,
            `pcol_eee` date null,
            `pcol_fff` datetime null,
            `pcol_ggg` time null,
            `pcol_hhh` json null,
            `created_at` timestamp null,
            `updated_at` timestamp null,
            `deleted_at` timestamp null,
            `created_user_id` bigint unsigned null,
            `updated_user_id` bigint unsigned null,
            `deleted_user_id` bigint unsigned null
        )");
        try {
            $rows = [
                // empty strings in the text columns, NULL in the others
                ['id' => 1, 'suuid' => 'r1', 'parent_id' => null, 'parent_type' => '', 'value' => '{"cc": "", "n": null}', 'value_original' => null,
                    'pcol_aaa' => '', 'pcol_bbb' => '', 'pcol_ccc' => null, 'pcol_ddd' => null, 'pcol_eee' => null, 'pcol_fff' => null, 'pcol_ggg' => null, 'pcol_hhh' => null,
                    'created_at' => '2026-12-18 10:00:00', 'updated_at' => '2026-12-18 10:00:00', 'deleted_at' => null, 'created_user_id' => 1, 'updated_user_id' => 1, 'deleted_user_id' => null],
                // NULL everywhere it can be
                ['id' => 2, 'suuid' => 'r2', 'parent_id' => null, 'parent_type' => null, 'value' => null, 'value_original' => null,
                    'pcol_aaa' => null, 'pcol_bbb' => null, 'pcol_ccc' => null, 'pcol_ddd' => null, 'pcol_eee' => null, 'pcol_fff' => null, 'pcol_ggg' => null, 'pcol_hhh' => null,
                    'created_at' => null, 'updated_at' => null, 'deleted_at' => null, 'created_user_id' => null, 'updated_user_id' => null, 'deleted_user_id' => null],
                // values, the word NULL and the characters a tsv encloses
                ['id' => 3, 'suuid' => 'r3', 'parent_id' => 5, 'parent_type' => 'NULL', 'value' => '{"t": "a\"b"}', 'value_original' => '{"x": 1}',
                    'pcol_aaa' => "a\tb \"c\" NULL", 'pcol_bbb' => "line1\nline2\r\n\\N", 'pcol_ccc' => 0, 'pcol_ddd' => '1.5000', 'pcol_eee' => '2026-12-18', 'pcol_fff' => '2026-12-18 09:08:07', 'pcol_ggg' => '00:00:00', 'pcol_hhh' => '[]',
                    'created_at' => '2026-12-18 10:00:00', 'updated_at' => '2026-12-18 11:00:00', 'deleted_at' => '2026-12-18 12:00:00', 'created_user_id' => 1, 'updated_user_id' => 2, 'deleted_user_id' => 2],
                // the text NULL in a typed text column
                ['id' => 4, 'suuid' => 'r4', 'parent_id' => null, 'parent_type' => null, 'value' => '{}', 'value_original' => null,
                    'pcol_aaa' => 'null', 'pcol_bbb' => ' ', 'pcol_ccc' => -3, 'pcol_ddd' => '0.0000', 'pcol_eee' => null, 'pcol_fff' => null, 'pcol_ggg' => null, 'pcol_hhh' => '""',
                    'created_at' => null, 'updated_at' => null, 'deleted_at' => null, 'created_user_id' => null, 'updated_user_id' => null, 'deleted_user_id' => null],
            ];
            DB::table($table)->insert($rows);
            $before = $this->rowsOf($table);

            // the backup of the table, and the version file Backup writes with it
            $backup = \Closure::bind(function ($dir, $table) {
                /** @phpstan-ignore-next-line */
                return $this->backupTable($dir, $table);
            }, $connection, get_class($connection));
            $this->assertSame(4, $backup($dir, $table));
            \File::put($dir . '/' . Define::BACKUP_VERSION_FILE, strval(json_encode(['tsv_null' => MySqlConnection::TSV_NULL_WORD])));

            $connection->importTsv($dir);
            $this->assertSame($before, $this->rowsOf($table), 'every column is restored as it was: an empty string stays empty, NULL stays NULL');

            // a tsv of an older backup (no tsv_null in its version file): an empty field of an internal column is NULL,
            // and the restore does not stop on it
            \File::put($dir . '/' . Define::BACKUP_VERSION_FILE, '{}');
            \File::put($dir . '/' . $table . '.tsv', implode("\t", array_keys($rows[0])) . "\n"
                . "1\tr1\t\t\t{}\t\tt\t\t\t\t\t\t\t\t2026-12-18 10:00:00\t2026-12-18 10:00:00\t\t1\t1\t\n");
            $connection->importTsv($dir);
            $old = (array)DB::table($table)->where('id', 1)->first();
            $this->assertSame('t', $old['pcol_aaa']);
            foreach (['value_original', 'pcol_bbb', 'pcol_ccc', 'pcol_ddd', 'pcol_eee', 'pcol_fff', 'pcol_ggg', 'pcol_hhh'] as $column) {
                $this->assertNull($old[$column], $column);
            }
        } finally {
            DB::statement("drop table if exists `$table`");
            \File::deleteDirectory($dir);
        }
    }

    /**
     * The rows as strings (NULL kept), JSON decoded so the spacing of the server does not count.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function rowsOf(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(function ($row) {
            $array = [];
            foreach ((array)$row as $key => $value) {
                if (in_array($key, ['value', 'value_original', 'pcol_hhh'], true) && is_string($value)) {
                    $value = json_decode($value, true);
                } elseif (!is_null($value)) {
                    $value = strval($value);
                }
                $array[$key] = $value;
            }
            return $array;
        })->all();
    }
}
