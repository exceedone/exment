<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

/**
 * Characters of 4 bytes (an emoji, a rare kanji) are the same after a backup and a restore: in the data of a custom
 * table (.tsv, LOAD DATA) and of another table (.sql, mysqldump and mysql). The tables are of this test.
 */
class RestoreFourByteCharactersTest extends FeatureTestBase
{
    /** its data go to a .tsv, as those of every custom table (exm__) */
    protected const CUSTOM = 'exm__fourbytetest0000000';
    protected const OTHER = 'four_byte_test';

    protected const TEXTS = [1 => '😀 と 𠮷野家', 2 => '漢字かな ABC é', 3 => '', 4 => '{"memo":"𠮷","mark":"😀👨‍👩‍👧"}'];

    /** @var array<int, string> */
    protected $folders = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!(DB::connection() instanceof MySqlConnection)) {
            $this->markTestSkipped('mysqldump and LOAD DATA are of MySQL and MariaDB');
        }
        foreach ([static::CUSTOM, static::OTHER] as $table) {
            DB::statement("DROP TABLE IF EXISTS `{$table}`");
            DB::statement("CREATE TABLE `{$table}` (id int unsigned not null primary key, parent_id int unsigned null, memo text null,"
                . ' created_at timestamp null, updated_at timestamp null, deleted_at timestamp null,'
                . ' created_user_id int unsigned null, updated_user_id int unsigned null, deleted_user_id int unsigned null) default charset=utf8mb4');
            foreach (static::TEXTS as $id => $memo) {
                DB::table($table)->insert(['id' => $id, 'memo' => $memo]);
            }
            $this->assertSame(static::TEXTS, $this->texts($table), 'before');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->folders as $folder) {
            \File::deleteDirectory($folder);
        }
        if (DB::connection() instanceof MySqlConnection) {
            DB::statement('DROP TABLE IF EXISTS `' . static::CUSTOM . '`');
            DB::statement('DROP TABLE IF EXISTS `' . static::OTHER . '`');
        }
        parent::tearDown();
    }

    public function testTheDataOfACustomTable(): void
    {
        if (!in_array(strtolower(strval(((array)DB::selectOne('SELECT @@local_infile AS v'))['v'])), ['1', 'on'], true)) {
            $this->markTestSkipped('local_infile is off on this server');
        }
        $folder = $this->folder();
        $this->call_('backupTable', [$folder, static::CUSTOM]);
        DB::table(static::CUSTOM)->delete();

        \ExmentDB::importTsv($folder);
        $this->assertSame(static::TEXTS, $this->texts(static::CUSTOM));
    }

    /**
     * The same without LOAD DATA being allowed: what is asked of the server.
     */
    public function testTheDataOfACustomTableAreLoadedWithTheCharsetOfTheConnection(): void
    {
        $folder = $this->folder();
        $this->call_('backupTable', [$folder, static::CUSTOM]);

        $connection = $this->connection();
        $pdo = $connection->getPdo();
        $asked = new class () extends \PDO {
            /** @var array<int, string> */
            public $queries = [];

            public function __construct()
            {
            }

            public function exec(string $statement): int|false
            {
                $this->queries[] = $statement;
                return 0;
            }

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                return DB::connection('four_byte_test_real')->getPdo()->prepare($query, $options);
            }
        };
        config(['database.connections.four_byte_test_real' => config('database.connections.' . $connection->getName())]);
        try {
            $connection->setPdo($asked);
            \ExmentDB::importTsv($folder);
        } finally {
            $connection->setPdo($pdo);
            DB::purge('four_byte_test_real');
        }
        $load = array_values(preg_grep('/LOAD DATA/', $asked->queries) ?: []);
        $this->assertCount(1, $load);
        $this->assertStringContainsString("CHARACTER SET '" . config('database.connections.mysql.charset') . "'", $load[0]);
    }

    /**
     * mysqldump of MySQL 5.7 (and older ones of MariaDB) writes utf8mb3 when it is not told the charset: a client whose
     * default is that one stands for it.
     */
    public function testTheDataOfAnotherTable(): void
    {
        $this->clientsOfUtf8mb3();
        $folder = $this->folder();
        $this->call_('dumpDatabase', [$folder, static::OTHER]);
        $this->assertStringContainsString(static::TEXTS[1], strval(file_get_contents($folder . '/' . static::OTHER . '.sql')), 'in the backup');

        // the definition of a backup, with this table only
        file_put_contents($folder . '/' . config('exment.backup_info.def_file', 'table_definition.sql'), 'CREATE TABLE IF NOT EXISTS `' . static::OTHER . "` (id int);\n");
        DB::table(static::OTHER)->delete();
        \ExmentDB::restoreDatabase($folder);
        $this->assertSame(static::TEXTS, $this->texts(static::OTHER));
    }

    /**
     * @return array<int, string> the texts by id
     */
    protected function texts(string $table): array
    {
        return DB::table($table)->orderBy('id')->pluck('memo', 'id')->map(function ($memo) {
            return strval($memo);
        })->all();
    }

    /**
     * mysqldump and mysql, with utf8mb3 as their default; the options they are given come after it.
     */
    protected function clientsOfUtf8mb3(): void
    {
        $folder = $this->folder();
        foreach (['mysqldump', 'mysql'] as $name) {
            $real = trim(strval(shell_exec("command -v {$name} 2>/dev/null")));
            if ($real === '') {
                $this->markTestSkipped("no {$name} here");
            }
            file_put_contents("{$folder}/{$name}", "#!/bin/sh\ncase \"\$1\" in --version|--help) exec \"{$real}\" \"\$@\";; esac\nexec \"{$real}\" --default-character-set=utf8 \"\$@\"\n");
            chmod("{$folder}/{$name}", 0700);
        }
        config(['exment.backup_info.mysql_dir' => $folder]);
    }

    protected function connection(): MySqlConnection
    {
        $connection = DB::connection();
        $this->assertInstanceOf(MySqlConnection::class, $connection);
        return $connection;
    }

    /**
     * @param array<int, mixed> $arguments
     */
    protected function call_(string $method, array $arguments): void
    {
        $reflection = new \ReflectionMethod(MySqlConnection::class, $method);
        $reflection->setAccessible(true);
        $reflection->invoke($this->connection(), ...$arguments);
    }

    protected function folder(): string
    {
        $folder = sys_get_temp_dir() . '/four-byte-' . bin2hex(random_bytes(4));
        mkdir($folder, 0700);
        $this->folders[] = $folder;
        return $folder;
    }
}
