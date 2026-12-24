<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Console\RestoreCommand;
use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Services\BackupRestore\Restore;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * A backup has the tables only, not the views (dumping a view needs the SHOW VIEW privilege):
 * a restore makes Exment's views (view_workflow_*) again (Restore::rebuildViews()).
 */
class RestoreViewsTest extends UnitTestBase
{
    /** the folder of the fake mysqldump / mysql */
    private ?string $fakeMysqlDir = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!(\DB::connection() instanceof MySqlConnection)) {
            $this->markTestSkipped('restore of the database runs on MySQL / MariaDB only');
        }
    }

    protected function tearDown(): void
    {
        if (!is_null($this->fakeMysqlDir)) {
            foreach (['mysqldump', 'mysql'] as $name) {
                @unlink("{$this->fakeMysqlDir}/{$name}");
            }
            @rmdir($this->fakeMysqlDir);
            $this->fakeMysqlDir = null;
        }

        parent::tearDown();
    }

    public function testTheViewsAreMadeAgain(): void
    {
        $restore = new Restore();
        $views = [SystemTableName::VIEW_WORKFLOW_START, SystemTableName::VIEW_WORKFLOW_VALUE_UNION];

        try {
            foreach ($views as $view) {
                \ExmentDB::dropView($view);
            }
            $this->assertSame([], $this->views());

            $this->assertTrue($this->callRestore($restore, 'rebuildViews'));
            $this->assertSame($views, $this->views());

            // again, over the views that are there (e.g. the views an older backup brought back)
            $this->assertTrue($this->callRestore($restore, 'rebuildViews'));
            $this->assertSame($views, $this->views());

            // the views can be read
            foreach ($views as $view) {
                $this->assertGreaterThanOrEqual(0, \DB::table($view)->count());
            }
        } finally {
            // the other tests need the views
            $this->callRestore($restore, 'rebuildViews');
        }
    }

    public function testARestoreMakesTheViewsAfterTheTables(): void
    {
        $this->fakeMysqlBin();

        $restore = new class () extends Restore {
            /** @var array<int, string> */
            public $steps = [];

            /** @param mixed $file */
            protected function unzipFile($file, ?bool $tmp = null): void
            {
                // the files only: the database part is not run here
                $dir = $this->diskService->tmpDiskItem()->dirFullPath();
                \File::ensureDirectoryExists($dir);
                \File::put(path_join($dir, 'restore_views_test.txt'), 'test');
            }

            protected function restoreDatabase(): void
            {
                $this->steps[] = 'restoreDatabase';
            }

            protected function importTsv(): void
            {
                $this->steps[] = 'importTsv';
            }

            protected function copyFiles(): bool
            {
                return true;
            }

            protected function updateEnv(): void
            {
            }

            protected function rebuildViews(): bool
            {
                $this->steps[] = 'rebuildViews';
                return true;
            }
        };
        $restore->initBackupRestore('restore_views_test');

        $this->assertSame(0, $restore->execute('restore_views_test', true));
        $this->assertSame(['restoreDatabase', 'importTsv', 'rebuildViews'], $restore->steps);
    }

    /**
     * The views could not be made (e.g. a database user without CREATE VIEW): the command says so.
     */
    public function testTheCommandTellsARestoreThatFinishedWithErrors(): void
    {
        foreach ([0 => 0, -1 => 1] as $result => $exitCode) {
            $restore = new class () extends Restore {
                /** @var int */
                public $result = 0;

                /** @param mixed $file */
                public function execute($file = null, ?bool $tmp = null): int
                {
                    return $this->result;
                }
            };
            $restore->result = $result;

            $command = app(RestoreCommand::class);
            $property = new \ReflectionProperty(RestoreCommand::class, 'restore');
            $property->setAccessible(true);
            $property->setValue($command, $restore);
            $command->setLaravel(app());

            $output = new BufferedOutput();
            $this->assertSame($exitCode, $command->run(new ArrayInput(['file' => 'restore_views_test', '--yes' => true]), $output));
            $this->assertSame($exitCode === 1, strpos($output->fetch(), 'Restore finished with errors.') !== false);
        }
    }

    /**
     * The views of the test database
     *
     * @return array<int, string>
     */
    private function views(): array
    {
        $rows = \DB::select("select TABLE_NAME as view_name from information_schema.TABLES where TABLE_SCHEMA = ? and TABLE_TYPE = 'VIEW' and TABLE_NAME like 'view\\_workflow\\_%' order by TABLE_NAME", [
            \DB::connection()->getDatabaseName(),
        ]);

        return array_map(function ($row) {
            return strval(((array)$row)['view_name']);
        }, $rows);
    }

    /**
     * A folder with a fake "mysqldump" and "mysql" that answer "--version" (ExmentDB::checkBackup())
     */
    private function fakeMysqlBin(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('the fake mysqldump is a shell script');
        }

        $dir = sys_get_temp_dir() . '/exment-fake-mysql-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        foreach (['mysqldump', 'mysql'] as $name) {
            file_put_contents("{$dir}/{$name}", "#!/bin/sh\necho '{$name}  Ver 8.0.0 (fake)'\nexit 0\n");
            chmod("{$dir}/{$name}", 0700);
        }
        $this->fakeMysqlDir = $dir;
        config(['exment.backup_info.mysql_dir' => $dir]);
    }

    /**
     * @param mixed ...$args
     * @return mixed
     */
    private function callRestore(Restore $restore, string $method, ...$args)
    {
        $reflection = new \ReflectionMethod(Restore::class, $method);
        $reflection->setAccessible(true);
        return $reflection->invoke($restore, ...$args);
    }
}
