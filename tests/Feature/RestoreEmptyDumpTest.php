<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Exceptions\BackupRestoreCheckException;
use Exceedone\Exment\Services\BackupRestore\Backup;
use Illuminate\Testing\PendingCommand;

/**
 * A backup whose mysqldump failed has .sql files that are empty, or have only the first lines of
 * mysqldump. A restore of it is refused before anything is changed; a good one is not refused.
 */
class RestoreEmptyDumpTest extends FeatureTestBase
{
    /** the first and the last lines of a file of mysqldump, and of mariadb-dump */
    protected const HEAD = "-- MySQL dump 10.13  Distrib 8.4.10, for Linux (aarch64)\n--\n/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n";
    protected const FOOT = "/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n\n-- Dump completed on 2026-12-24 10:00:00\n";
    protected const MARIADB_HEAD = "/*M!999999\\- enable the sandbox mode */ \n-- MariaDB dump 10.19-11.8.9-MariaDB, for debian-linux-gnu (aarch64)\n--\n/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n";

    /** a table of this test, which a backup does not have */
    protected const TABLE = 'exm__restoreemptydump0000';

    /** @var string|null */
    protected $zip = null;

    /** @var array<int, string> */
    protected $folders = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!(\DB::connection() instanceof MySqlConnection)) {
            $this->markTestSkipped('mysqldump is of MySQL and MariaDB');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->zip)) {
            $this->backup()->disk()->delete('list/' . $this->zip . '.zip');
        }
        \DB::statement('DROP TABLE IF EXISTS `' . static::TABLE . '`');
        foreach ($this->folders as $folder) {
            \File::deleteDirectory($folder);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}> the files changed, and the file the text names
     */
    public static function badFiles(): array
    {
        return [
            'every file is empty' => [['table_definition.sql' => '', 'custom_tables.sql' => ''], '.sql: 0 byte'],
            'one table is empty' => [['custom_tables.sql' => ''], 'custom_tables.sql: 0 byte'],
            'every file has the first lines only' => [['table_definition.sql' => self::HEAD, 'custom_tables.sql' => self::HEAD], '.sql: the dump is not complete'],
            'the definition has the first lines only' => [['table_definition.sql' => self::HEAD], 'table_definition.sql: the dump is not complete'],
            'one table has the first lines only' => [['custom_tables.sql' => self::HEAD], 'custom_tables.sql: the dump is not complete'],
            'one table has the first lines of mariadb-dump only' => [['custom_tables.sql' => self::MARIADB_HEAD], 'custom_tables.sql: the dump is not complete'],
            'one table stops in its rows' => [['custom_tables.sql' => self::HEAD . "INSERT INTO `custom_tables` VALUES (1),(2"], 'custom_tables.sql: the dump is not complete'],
        ];
    }

    /**
     * @dataProvider badFiles
     * @param array<string, string> $files
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badFiles')]
    public function testTheRestoreIsRefusedBeforeAnythingIsChanged(array $files, string $reason): void
    {
        $before = [\DB::table('custom_tables')->count(), \DB::table('migrations')->count()];
        $this->assertGreaterThan(0, $before[0]);

        $pending = $this->artisan('exment:restore', ['file' => $this->makeZip(array_merge($this->goodFiles(), $files)), '--yes' => true]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsOutputToContain($reason)->assertExitCode(1)->run();

        $this->assertSame($before, [\DB::table('custom_tables')->count(), \DB::table('migrations')->count()]);
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function testABackupWithoutTheDefinitionIsRefused(): void
    {
        $files = $this->goodFiles();
        unset($files['table_definition.sql']);

        $this->expectException(BackupRestoreCheckException::class);
        $this->expectExceptionMessage('table_definition.sql: not found');
        $this->connection()->checkRestore($this->makeFolder($files));
    }

    public function testAGoodBackupIsNotRefused(): void
    {
        $this->connection()->checkRestore($this->makeFolder($this->goodFiles()));
        // a definition that stops at a view: the tables before it are there
        $this->connection()->checkRestore($this->makeFolder(array_merge($this->goodFiles(), ['table_definition.sql' => self::HEAD . "CREATE TABLE `custom_tables` (`id` int);\n"])));
        // the files only
        $this->connection()->checkRestore($this->makeFolder(['plugin.txt' => 'a file of a folder']));
        // nothing was refused
        $this->addToAssertionCount(3);
    }

    /**
     * mysqldump of a user without SHOW VIEW stops at the first view: the tables after it (workflow_*)
     * are not in the definition, but their data are in the backup. They are not dropped.
     */
    public function testATableNotInADefinitionCutShortIsKept(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('the fake mysql is a shell script');
        }
        $mysql = $this->makeFolder(['mysql' => "#!/bin/sh\nexit 0\n"]);
        chmod($mysql . '/mysql', 0700);
        config(['exment.backup_info.mysql_dir' => $mysql]);
        // every table there is, but not the one of this test
        $definition = implode('', array_map(function ($table) {
            return "CREATE TABLE `{$table}` (`id` int);\n";
        }, array_diff(\Schema::getTableListing(), [static::TABLE])));

        foreach (['' => true, self::FOOT => false] as $end => $kept) {
            \DB::statement('CREATE TABLE IF NOT EXISTS `' . static::TABLE . '` (`id` int)');
            $this->connection()->restoreDatabase($this->makeFolder(['table_definition.sql' => self::HEAD . $definition . $end]));
            $this->assertSame($kept, \Schema::hasTable(static::TABLE), $kept ? 'cut short: kept' : 'whole: dropped, as before');
        }
    }

    /**
     * @return array<string, string>
     */
    protected function goodFiles(): array
    {
        return [
            'table_definition.sql' => self::HEAD . "CREATE TABLE `custom_tables` (`id` int);\n" . self::FOOT,
            'custom_tables.sql' => self::HEAD . "INSERT INTO `custom_tables` VALUES (1);\n" . self::FOOT,
            // mariadb-dump, a table without a row, dumps without comments (skip-comments, compact), a view
            'custom_forms.sql' => self::MARIADB_HEAD . "INSERT INTO `custom_forms` VALUES (1);\n" . self::FOOT,
            'roles.sql' => self::HEAD . "LOCK TABLES `roles` WRITE;\nUNLOCK TABLES;\n" . self::FOOT,
            'custom_views.sql' => "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE */;\nINSERT INTO `custom_views` VALUES (1);\n/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n",
            'custom_columns.sql' => "INSERT INTO `custom_columns` VALUES (1);\n",
            'view_workflow_start.sql' => '',
        ];
    }

    protected function connection(): MySqlConnection
    {
        $connection = \DB::connection();
        $this->assertInstanceOf(MySqlConnection::class, $connection);
        return $connection;
    }

    protected function backup(): Backup
    {
        $backup = new Backup();
        $backup->initBackupRestore();
        return $backup;
    }

    /**
     * @param array<string, string> $files
     */
    protected function makeFolder(array $files): string
    {
        $folder = sys_get_temp_dir() . '/restore-empty-dump-' . bin2hex(random_bytes(4));
        mkdir($folder, 0700);
        $this->folders[] = $folder;
        foreach ($files as $name => $text) {
            file_put_contents("{$folder}/{$name}", $text);
        }
        return $folder;
    }

    /**
     * @param array<string, string> $files
     * @return string the name of the backup
     */
    protected function makeZip(array $files): string
    {
        $file = strval(tempnam(sys_get_temp_dir(), 'restore'));
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $text) {
            $zip->addFromString($name, $text);
        }
        $zip->close();
        $this->zip = 'empty-dump-test-' . bin2hex(random_bytes(4));
        $this->backup()->disk()->put('list/' . $this->zip . '.zip', strval(file_get_contents($file)));
        @unlink($file);
        return $this->zip;
    }
}
