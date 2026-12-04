<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Exceptions\RestoreFailedException;

/**
 * A backup before 7.2.9 could have a table definition cut short: mysqldump stopped at a view the
 * user could not read without SHOW VIEW, and the tables after it (workflow_*) are not in the file.
 * Restore keeps those tables instead of dropping them, and loads their data into them; data that
 * does not fit stops the restore before anything is changed.
 */
class RestoreDefinitionCutShortTest extends UnitTestBase
{
    /** a table of this test, dropped again in tearDown() */
    protected const DUMMY_TABLE = 'exm__cutshorttest00000000';

    /** @var array<int, string> the files and the folders of this test */
    protected $made = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!(\DB::connection() instanceof MySqlConnection)) {
            $this->markTestSkipped('restore of the database runs on MySQL / MariaDB only');
        }
    }

    /** a custom table and a relation of an older backup, not in its definition */
    protected const OLD_SUUID = 'a0b1c2d3e4f5a6b7c8d9';
    protected const OLD_SUUID_2 = 'f0e1d2c3b4a5f6e7d8c9';

    protected function tearDown(): void
    {
        \DB::statement('DROP TABLE IF EXISTS `' . static::DUMMY_TABLE . '`');
        \DB::statement('DROP TABLE IF EXISTS `exm__' . static::OLD_SUUID . '`');
        \DB::statement('DROP TABLE IF EXISTS `pivot__' . static::OLD_SUUID . '_' . static::OLD_SUUID_2 . '`');
        foreach (array_reverse($this->made) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }

        parent::tearDown();
    }

    public function testTheEndOfTheDumpIsKnown(): void
    {
        $this->assertTrue(MySqlConnection::isDefinitionComplete($this->file('complete.sql', $this->definition(['custom_tables'], true))));
        $this->assertFalse(MySqlConnection::isDefinitionComplete($this->file('cut.sql', $this->definition(['custom_tables'], false))));
        $this->assertFalse(MySqlConnection::isDefinitionComplete($this->file('empty.sql', '')));
        $this->assertFalse(MySqlConnection::isDefinitionComplete(sys_get_temp_dir() . '/exment-not-there.sql'));
    }

    public function testACutShortDefinitionKeepsTheTablesItDoesNotHave(): void
    {
        \DB::statement('CREATE TABLE `' . static::DUMMY_TABLE . '` (`id` int unsigned NOT NULL)');

        // mysqldump stopped at view_workflow_start: the tables after it are not in the definition
        $backupTables = array_values(array_filter(\Schema::getTableListing(), function ($table) {
            return strcmp(strtolower($table), 'view_workflow_start') < 0 && $table !== static::DUMMY_TABLE;
        }));
        $this->assertNotContains('workflow_values', $backupTables);

        $this->callConnection('dropTablesNotInBackup', [$backupTables, false]);

        foreach (['workflows', 'workflow_values', 'workflow_actions', static::DUMMY_TABLE] as $table) {
            $this->assertTrue(\Schema::hasTable($table), "{$table} is kept");
        }
    }

    public function testACompleteDefinitionDropsTheTablesItDoesNotHave(): void
    {
        \DB::statement('CREATE TABLE `' . static::DUMMY_TABLE . '` (`id` int unsigned NOT NULL)');

        $backupTables = array_values(array_diff(\Schema::getTableListing(), [static::DUMMY_TABLE]));
        $this->callConnection('dropTablesNotInBackup', [$backupTables, true]);

        $this->assertFalse(\Schema::hasTable(static::DUMMY_TABLE), 'the Exment table the backup does not have is dropped');
        $this->assertTrue(\Schema::hasTable('workflow_values'));
    }

    public function testTheDataOfTheTablesNotInTheDefinitionMustFit(): void
    {
        $count = count(\Schema::getColumnDefinitions('workflow_values'));
        // a row with a comma, brackets and an escaped quote in a string
        $values = array_merge(["1", "'a, (b) \\' c'"], array_fill(0, $count - 2, 'NULL'));
        $insert = 'INSERT INTO `workflow_values` VALUES (' . implode(',', $values) . '),(2,NULL);' . "\n";

        // fits: the data go into the table the database has
        $dir = $this->folder(['workflow_values.sql' => "LOCK TABLES `workflow_values` WRITE;\n" . $insert, 'workflows.sql' => "-- no data\n"]);
        $this->callConnection('checkTablesNotInDefinition', [$dir, $dir . '/table_definition.sql']);

        // a column more than the table
        $dir = $this->folder(['workflow_values.sql' => str_replace('),(2,NULL)', ',NULL),(2,NULL)', $insert)]);
        $this->assertCutShortRefused($dir, 'workflow_values');

        // the rows on lines of their own (mysqldump of MariaDB)
        $lines = 'INSERT INTO `workflow_values` VALUES' . "\n(" . implode(',', $values) . "),\n(2,NULL);\n";
        $dir = $this->folder(['workflow_values.sql' => $lines]);
        $this->callConnection('checkTablesNotInDefinition', [$dir, $dir . '/table_definition.sql']);
        $dir = $this->folder(['workflow_values.sql' => str_replace("),\n(2,NULL)", ",NULL),\n(2,NULL)", $lines)]);
        $this->assertCutShortRefused($dir, 'workflow_values');

        // a table the database does not have
        $dir = $this->folder(['workflow_noview_missing.sql' => "INSERT INTO `workflow_noview_missing` VALUES (1);\n"]);
        $this->assertCutShortRefused($dir, 'workflow_noview_missing');

        // the header of a tsv is not the columns of the table
        $dir = $this->folder(['workflows.tsv' => "id\tnot_a_column\n"]);
        $this->assertCutShortRefused($dir, 'workflows');

        // a complete definition: nothing to check
        $dir = $this->folder(['workflow_noview_missing.sql' => "INSERT INTO `workflow_noview_missing` VALUES (1);\n"], true);
        $this->callConnection('checkTablesNotInDefinition', [$dir, $dir . '/table_definition.sql']);
    }

    /**
     * A backup of an older version (6.2) whose mysqldump stopped before the table of a custom
     * table: the table is made from the table settings the backup has (custom_tables), like
     * custom_values of the backup, and its data goes into it. Without its table settings, or with
     * columns that are not the ones of custom_values, it is stopped as before.
     */
    public function testATableOfACustomTableNotInTheDefinitionIsMade(): void
    {
        $exm = 'exm__' . static::OLD_SUUID;
        $pivot = 'pivot__' . static::OLD_SUUID . '_' . static::OLD_SUUID_2;
        $columns = $this->storedColumns('custom_values');
        $relationColumns = $this->storedColumns('custom_relation_values');
        $settings = "INSERT INTO `custom_tables` VALUES (1,'" . static::OLD_SUUID . "','old_table'),(2,'" . static::OLD_SUUID_2 . "','other');
";
        $pivotInsert = 'INSERT INTO `' . $pivot . '` VALUES (' . implode(',', array_fill(0, count($relationColumns), '1')) . ');' . "
";

        $dir = $this->folder([
            'custom_tables.sql' => $settings,
            $exm . '.tsv' => implode("	", $columns) . "
",
            $pivot . '.sql' => $pivotInsert,
        ], false, $this->valueTablesDefinition($columns, $relationColumns));
        $def = $dir . '/table_definition.sql';
        $this->callConnection('checkTablesNotInDefinition', [$dir, $def]);

        $this->assertSame([$exm => 'custom_values', $pivot => 'custom_relation_values'], $this->property('tablesToMake'));
        $checks = $this->mysql()->restoreChecks();
        $this->assertFalse($checks[0]['complete']);
        $this->assertStringContainsString('made like custom_values', json_encode($checks) ?: '');
        // no value of the data in what the check tells
        $this->assertStringNotContainsString('old_table', json_encode($checks) ?: '');

        // made before the data is loaded, like the table of its kind
        $this->callConnection('makeTablesNotInDefinition', []);
        $this->assertTrue(\Schema::hasTable($exm));
        $this->assertTrue(\Schema::hasTable($pivot));
        $this->assertSame($columns, $this->storedColumns($exm));
        $this->assertSame([$exm => 'custom_values', $pivot => 'custom_relation_values'], $this->mysql()->tablesMade());
        \DB::statement('DROP TABLE IF EXISTS `' . $exm . '`');
        \DB::statement('DROP TABLE IF EXISTS `' . $pivot . '`');

        // the backup has no table settings of it: a broken backup, stopped as before
        $dir = $this->folder(['custom_tables.sql' => "INSERT INTO `custom_tables` VALUES (2,'" . static::OLD_SUUID_2 . "','other');
", $exm . '.tsv' => implode("	", $columns) . "
"], false, $this->valueTablesDefinition($columns, $relationColumns));
        $this->assertCutShortRefused($dir, $exm);

        // other columns than custom_values of the backup
        $dir = $this->folder(['custom_tables.sql' => $settings, $exm . '.tsv' => "id	not_a_column
"], false, $this->valueTablesDefinition($columns, $relationColumns));
        $this->assertCutShortRefused($dir, $exm);

        // the columns of the version of the backup (custom_values in its definition), not of this one
        $older = array_values(array_diff($columns, ['deleted_user_id']));
        $dir = $this->folder(['custom_tables.sql' => $settings, $exm . '.tsv' => implode("	", $older) . "
"], false, $this->valueTablesDefinition($older, $relationColumns));
        $this->callConnection('checkTablesNotInDefinition', [$dir, $dir . '/table_definition.sql']);
        $this->assertArrayHasKey($exm, $this->property('tablesToMake'));
    }

    /**
     * @return array<int, string> the stored (not generated) columns of a table, lower cased
     */
    protected function storedColumns(string $table): array
    {
        return collect(\Schema::getColumnDefinitions($table))->filter(function ($column) {
            return !boolval($column['virtual']);
        })->map(function ($column) {
            return strtolower($column['column_name']);
        })->values()->all();
    }

    /**
     * A definition cut short with custom_values and custom_relation_values (as mysqldump writes them).
     *
     * @param array<int, string> $columns
     * @param array<int, string> $relationColumns
     */
    protected function valueTablesDefinition(array $columns, array $relationColumns): string
    {
        $block = function (string $table, array $columns) {
            $lines = array_map(function ($column) {
                return '  `' . $column . '` varchar(255) DEFAULT NULL';
            }, $columns);
            return "DROP TABLE IF EXISTS `{$table}`;
CREATE TABLE `{$table}` (
" . implode(",
", $lines) . ",
  `column_x` varchar(768) GENERATED ALWAYS AS (1) VIRTUAL
) ENGINE=InnoDB;
";
        };

        return "-- MySQL dump
" . $block('custom_relation_values', $relationColumns) . $block('custom_tables', ['id']) . $block('custom_values', $columns)
            . "
--
-- Table structure for table `exm__" . static::OLD_SUUID . "`
--
";
    }

    protected function mysql(): MySqlConnection
    {
        $connection = \DB::connection();
        $this->assertInstanceOf(MySqlConnection::class, $connection);

        return $connection;
    }

    /**
     * @return mixed
     */
    protected function property(string $name)
    {
        $reflection = new \ReflectionProperty(MySqlConnection::class, $name);
        $reflection->setAccessible(true);

        return $reflection->getValue(\DB::connection());
    }

    protected function assertCutShortRefused(string $dir, string $table): void
    {
        try {
            $this->callConnection('checkTablesNotInDefinition', [$dir, $dir . '/table_definition.sql']);
            $this->fail('the data of a cut short backup that does not fit is refused');
        } catch (RestoreFailedException $e) {
            $this->assertFalse($e->databaseChanged(), 'refused before anything is changed');
            $this->assertStringContainsString($table, $e->getMessage());
        }
    }

    /**
     * A table definition as mysqldump writes it, cut short at a view when not $complete.
     *
     * @param array<int, string> $tables
     */
    protected function definition(array $tables, bool $complete): string
    {
        $sql = "-- MySQL dump\n";
        foreach ($tables as $table) {
            $sql .= "DROP TABLE IF EXISTS `{$table}`;\nCREATE TABLE `{$table}` (\n  `id` int unsigned NOT NULL\n);\n";
        }
        if ($complete) {
            return $sql . "\n-- Dump completed on 2026-11-29  7:05:41\n";
        }
        return $sql . "\n--\n-- Temporary view structure for view `view_workflow_start`\n--\n";
    }

    /**
     * A folder of an unzipped backup: a definition without the workflow tables, and $files.
     *
     * @param array<string, string> $files
     */
    protected function folder(array $files, bool $complete = false, ?string $definition = null): string
    {
        $dir = sys_get_temp_dir() . '/exment-cut-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $this->made[] = $dir;
        $files['table_definition.sql'] = $definition ?? $this->definition(['custom_tables', 'migrations'], $complete);
        foreach ($files as $name => $contents) {
            file_put_contents("{$dir}/{$name}", $contents);
            $this->made[] = "{$dir}/{$name}";
        }

        return $dir;
    }

    protected function file(string $name, string $contents): string
    {
        $path = sys_get_temp_dir() . '/exment-cut-' . bin2hex(random_bytes(4)) . '-' . $name;
        file_put_contents($path, $contents);
        $this->made[] = $path;

        return $path;
    }

    /**
     * @param array<int, mixed> $args
     * @return mixed
     */
    protected function callConnection(string $method, array $args)
    {
        $reflection = new \ReflectionMethod(MySqlConnection::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs(\DB::connection(), $args);
    }
}
