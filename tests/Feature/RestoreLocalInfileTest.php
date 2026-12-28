<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Controllers\BackupController;
use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Exceptions\BackupRestoreCheckException;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\BackupRestore\Backup;
use Exceedone\Exment\Services\BackupRestore\Restore;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The data of the custom tables (.tsv) of a backup are loaded with LOAD DATA LOCAL INFILE. When the
 * server or the client does not allow it, a restore is refused before anything is changed, with
 * the reason: by the command and on the screen.
 *
 * The backup of this test has one small table of its own.
 */
class RestoreLocalInfileTest extends FeatureTestBase
{
    protected const TABLE = 'exm__restore_local_infile_test';

    /** @var string|null */
    protected $zip = null;

    /** @var string|null */
    protected $dir = null;

    /** @var mixed the settings of the connection before the test */
    protected $configBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!(\DB::connection() instanceof MySqlConnection)) {
            $this->markTestSkipped('LOAD DATA LOCAL INFILE is of MySQL and MariaDB');
        }
        $this->configBefore = $this->configProperty()->getValue(\DB::connection());
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        if (isset($this->configBefore)) {
            $this->configProperty()->setValue(\DB::connection(), $this->configBefore);
            Schema::dropIfExists(static::TABLE);
        }
        if (isset($this->zip)) {
            $this->backup()->disk()->delete('list/' . $this->zip . '.zip');
        }
        if (isset($this->dir)) {
            \File::deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    protected function configProperty(): \ReflectionProperty
    {
        $property = new \ReflectionProperty(\Illuminate\Database\Connection::class, 'config');
        $property->setAccessible(true);
        return $property;
    }

    protected function backup(): Backup
    {
        $backup = new Backup();
        $backup->initBackupRestore();
        return $backup;
    }

    /**
     * The connection of PHP does not allow LOAD DATA LOCAL INFILE.
     */
    protected function clientOff(): void
    {
        $config = $this->configBefore;
        $config['options'][\PDO::MYSQL_ATTR_LOCAL_INFILE] = false;
        $this->configProperty()->setValue(\DB::connection(), $config);
    }

    /**
     * A backup with the definition of the table, and its data when $tsv.
     *
     * @return string the name of the backup
     */
    protected function makeZip(bool $tsv = true): string
    {
        $file = strval(tempnam(sys_get_temp_dir(), 'restore'));
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        $zip->addFromString('table_definition.sql', 'CREATE TABLE ' . static::TABLE . " (id int);\n-- Dump completed\n");
        if ($tsv) {
            $zip->addFromString(static::TABLE . '.tsv', "id\n1\n");
        }
        $zip->close();
        $this->zip = 'local-infile-test-' . bin2hex(random_bytes(4));
        $this->backup()->disk()->put('list/' . $this->zip . '.zip', strval(file_get_contents($file)));
        @unlink($file);
        return $this->zip;
    }

    protected function makeFolder(string $file): string
    {
        $this->dir = sys_get_temp_dir() . '/restore-local-infile-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        file_put_contents($this->dir . '/' . $file, "id\n1\n");
        return $this->dir;
    }

    /**
     * A connection whose server and client answer so.
     */
    protected function connection(bool $server, bool $client): MySqlConnection
    {
        $connection = new class (\DB::connection()->getPdo()) extends MySqlConnection {
            /** @var bool */
            public $server = true;
            /** @var bool */
            public $client = true;

            protected function isLocalInfileServer(): bool
            {
                return $this->server;
            }

            protected function isLocalInfileClient(): bool
            {
                return $this->client;
            }
        };
        $connection->server = $server;
        $connection->client = $client;
        return $connection;
    }

    protected function refusal(MySqlConnection $connection, string $dir): ?string
    {
        try {
            $connection->checkLocalInfile($dir);
            return null;
        } catch (BackupRestoreCheckException $e) {
            return $e->getMessage();
        }
    }

    public function testTheCommandRefusesBeforeAnythingIsChanged(): void
    {
        $name = $this->makeZip();
        $this->clientOff();

        $output = new BufferedOutput();
        $code = \Artisan::call('exment:restore', ['file' => $name, '--yes' => true], $output);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('LOAD DATA LOCAL INFILE', $output->fetch());
        $this->assertFalse(Schema::hasTable(static::TABLE), 'the table definition is not restored');
        $this->assertFalse(app()->isDownForMaintenance(), 'the site is up again');
    }

    public function testTheScreenSaysWhy(): void
    {
        $name = $this->makeZip();
        $this->clientOff();

        $response = $this->post(admin_url('backup/restore'), ['file' => $name]);

        $this->assertFalse($response->json('result'));
        $this->assertStringContainsString('LOAD DATA LOCAL INFILE', strval($response->json('toastr')));
        $this->assertFalse(Schema::hasTable(static::TABLE), 'the table definition is not restored');
        $this->assertTrue(\Auth::guard('admin')->check(), 'the user stays logged in');
    }

    /**
     * The reason may have the name of a file of the backup in it, and the screen shows it as HTML.
     */
    public function testTheScreenShowsTheReasonAsText(): void
    {
        $name = $this->makeZip();
        $this->app->instance(BackupController::class, new class () extends BackupController {
            public function __construct()
            {
                parent::__construct();
                $this->restore = new class () extends Restore {
                    /**
                     * @param string|null $file
                     */
                    public function execute($file = null, ?bool $tmp = null): int
                    {
                        throw new BackupRestoreCheckException('<b>name</b>.sql: 0 byte');
                    }
                };
            }
        });

        foreach (['backup/restore' => ['file' => $name], 'backup/import' => ['restore_zipfile' => $name, 'restore_keyword' => Define::RESTORE_CONFIRM_KEYWORD]] as $url => $data) {
            $response = $this->post(admin_url($url), $data);
            $this->assertFalse($response->json('result'), $url);
            $this->assertSame('&lt;b&gt;name&lt;/b&gt;.sql: 0 byte', $response->json('toastr'), $url);
        }
    }

    public function testTheReasonIsTheServerOrTheClient(): void
    {
        $dir = $this->makeFolder('exm__abc.tsv');
        $server = strval(exmtrans('backup.message.restore_local_infile_off'));
        $client = strval(exmtrans('backup.message.restore_local_infile_client'));
        $this->assertNotSame($server, $client);

        $this->assertStringContainsString($server, strval($this->refusal($this->connection(false, true), $dir)));
        $this->assertStringContainsString($server, strval($this->refusal($this->connection(false, false), $dir)));
        $this->assertStringContainsString($client, strval($this->refusal($this->connection(true, false), $dir)));
        $this->assertStringContainsString(strval(exmtrans('backup.message.local_infile_hint')), strval($this->refusal($this->connection(false, true), $dir)));
        $this->assertNull($this->refusal($this->connection(true, true), $dir));
    }

    public function testABackupWithoutTheDataOfTheTablesIsNotRefused(): void
    {
        $this->assertNull($this->refusal($this->connection(false, false), $this->makeFolder('plugins.sql')));
    }
}
