<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FileServer\Access;
use Exceedone\Exment\Services\FileServer\FileSearch;
use Exceedone\Exment\Services\FileServer\FileSearchIndex;
use Exceedone\Exment\Services\FileServer\Library;
use Exceedone\Exment\Services\Meili\MeiliClientFactory;
use Exceedone\Exment\Services\Meili\MeiliConnection;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Exceedone\Exment\Tests\TestTrait;
use Illuminate\Testing\PendingCommand;
use Symfony\Component\Process\Process;

/**
 * The name of the index of Meilisearch of the file server (ISS03032): a name of this site only
 * for a new site, "exment_files" kept for a site that has its folders and files in it, and the
 * name of the config before both. Meilisearch itself is not run: FileSearchIndex::$probe, or the
 * stand-in of tests/tmpfile/fake_meilisearch.
 */
class FileSearchIndexNameTest extends FeatureTestBase
{
    use TestTrait;
    use DatabaseTransactions;

    private const SETTING = 'file_server_meili_index';

    /** @var string|null|false the row of the setting before the test (false: none) */
    private $rowBefore = false;

    private ?Process $server = null;

    private string $requestLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        // the setting of the site is put back after the test, also where nothing is rolled back
        $row = \DB::table(SystemTableName::SYSTEM)->where('system_name', self::SETTING)->first();
        $this->rowBefore = isset($row) ? $row->system_value : false;
        \DB::table(SystemTableName::SYSTEM)->where('system_name', self::SETTING)->delete();
        config(['exment.file_server_meili_index' => null, 'exment.file_server_meili' => false]);
        System::clearCache();
        FileSearchIndex::forget();
        FileSearchIndex::$probe = null;
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(1);
            $this->server = null;
        }
        if ($this->requestLog !== '' && is_file($this->requestLog)) {
            unlink($this->requestLog);
        }
        FileSearchIndex::$probe = null;
        FileSearchIndex::forget();
        MeiliClientFactory::forgetUnreachable();
        \DB::table(SystemTableName::SYSTEM)->where('system_name', self::SETTING)->delete();
        if ($this->rowBefore !== false) {
            \DB::table(SystemTableName::SYSTEM)->insert(['system_name' => self::SETTING, 'system_value' => $this->rowBefore]);
        }
        System::clearCache();
        parent::tearDown();
    }

    private function savedRaw(): ?string
    {
        $value = \DB::table(SystemTableName::SYSTEM)->where('system_name', self::SETTING)->value('system_value');
        return is_null($value) ? null : strval($value);
    }

    private function siteName(): string
    {
        return MeiliConnection::siteFileIndexName();
    }

    public function testTheNameOfTheSite(): void
    {
        $name = $this->siteName();
        $this->assertMatchesRegularExpression('/\Aexment_[0-9a-f]{12}_files\z/', $name);
        // the same 12 characters as the index of the data, and another index
        $this->assertSame(MeiliConnection::siteIndexName() . '_files', $name);
        $this->assertNotSame(FileSearchIndex::LEGACY, $name);
        $this->assertStringNotContainsString(strval(config('app.key')), $name);
    }

    /** A new site, or one that sets up Meilisearch now: nothing of it in "exment_files". */
    public function testANewSiteGetsAnIndexOfItsOwn(): void
    {
        $asked = 0;
        FileSearchIndex::$probe = function () use (&$asked) {
            $asked++;
            return false;
        };
        $this->assertSame($this->siteName(), FileSearch::indexName());
        $this->assertSame($this->siteName(), $this->savedRaw());

        // decided once: kept, whatever "exment_files" holds later
        System::clearCache();
        FileSearchIndex::$probe = function () use (&$asked) {
            $asked++;
            return true;
        };
        $this->assertSame($this->siteName(), FileSearch::indexName());
        $this->assertSame(1, $asked);
    }

    /** A site that has its folders and files in "exment_files": the name stays, no reindex. */
    public function testAnExistingSiteKeepsTheOldName(): void
    {
        $asked = 0;
        FileSearchIndex::$probe = function () use (&$asked) {
            $asked++;
            return true;
        };
        $this->assertSame('exment_files', FileSearch::indexName());
        $this->assertSame('exment_files', $this->savedRaw());

        System::clearCache();
        FileSearchIndex::$probe = function () use (&$asked) {
            $asked++;
            return false;
        };
        $this->assertSame('exment_files', FileSearch::indexName());
        $this->assertSame(1, $asked);

        // only when the administrator asks: the index of this site from now on
        $this->assertSame($this->siteName(), FileSearchIndex::useSiteName());
        System::clearCache();
        $this->assertSame($this->siteName(), FileSearch::indexName());
        $this->assertSame($this->siteName(), $this->savedRaw());
    }

    /** Meilisearch cannot be asked: the name as before, and nothing decided. */
    public function testNothingIsDecidedWhileMeilisearchCannotBeAsked(): void
    {
        FileSearchIndex::$probe = fn () => null;
        $this->assertSame('exment_files', FileSearch::indexName());
        $this->assertNull($this->savedRaw());

        FileSearchIndex::$probe = fn () => false;
        $this->assertSame($this->siteName(), FileSearch::indexName());
        $this->assertSame($this->siteName(), $this->savedRaw());
    }

    public function testTheNameOfTheConfigWins(): void
    {
        FileSearchIndex::$probe = function () {
            $this->fail('Meilisearch is not asked while the config names the index');
        };
        config(['exment.file_server_meili_index' => 'my_files']);
        $this->assertSame('my_files', FileSearch::indexName());
        $this->assertNull($this->savedRaw());

        // also over the name the site decided before
        System::file_server_meili_index($this->siteName());
        System::clearCache();
        $this->assertSame('my_files', FileSearch::indexName());
        config(['exment.file_server_meili_index' => 'exment_files']);
        $this->assertSame('exment_files', FileSearch::indexName());

        // the config empty again: the name of the site is back
        config(['exment.file_server_meili_index' => '']);
        $this->assertSame($this->siteName(), FileSearch::indexName());
    }

    /** Whether the documents of "exment_files" are the folders and files of this site. */
    public function testTheDocumentsOfAnotherSiteAreNotTaken(): void
    {
        $userId = intval(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN)->base_user_id);
        $library = new Library(new Access($userId, true));
        $workspace = $library->createWorkspace(['name' => 'Index names']);
        $a = $library->createFolder($workspace, null, 'Contracts 2026');
        $b = $library->createFolder($workspace, null, 'Estimates 2026');

        $mine = [
            ['id' => $a->id, 'workspace_id' => $workspace->id, 'name' => 'Contracts 2026'],
            ['id' => $b->id, 'workspace_id' => $workspace->id, 'name' => 'Estimates 2026'],
        ];
        $this->assertTrue(FileSearchIndex::sampleIsOurs($mine));
        // one renamed since: still this site
        $this->assertTrue(FileSearchIndex::sampleIsOurs([$mine[0], ['id' => $b->id, 'workspace_id' => $workspace->id, 'name' => 'Old name']]));
        // the same ids with other names or another workspace: another site
        $this->assertFalse(FileSearchIndex::sampleIsOurs([
            ['id' => $a->id, 'workspace_id' => $workspace->id, 'name' => 'Somebody else'],
            ['id' => $b->id, 'workspace_id' => $workspace->id + 1000, 'name' => 'Estimates 2026'],
        ]));
        $this->assertFalse(FileSearchIndex::sampleIsOurs([['id' => 0, 'workspace_id' => 0, 'name' => '']]));
        $this->assertFalse(FileSearchIndex::sampleIsOurs([]));
    }

    /** The command: the name used is shown, and --site-index moves the site to its own index. */
    public function testTheCommandMovesTheSiteToItsOwnIndex(): void
    {
        if (!Library::featureEnabled()) {
            $this->markTestSkipped('the file server is not used in this run');
        }
        FileSearchIndex::$probe = fn () => true;
        $this->assertSame('exment_files', FileSearch::indexName());

        // the name of the config: refused, nothing changed
        config(['exment.file_server_meili_index' => 'my_files']);
        $this->runArtisan('exment:file-server-index', ['--no-text' => true, '--site-index' => true])->assertExitCode(1)->run();
        $this->assertSame('exment_files', $this->savedRaw());

        config(['exment.file_server_meili_index' => null]);
        $this->runArtisan('exment:file-server-index', ['--no-text' => true, '--site-index' => true])
            ->expectsOutputToContain($this->siteName())
            ->assertExitCode(0)
            ->run();
        System::clearCache();
        $this->assertSame($this->siteName(), $this->savedRaw());
        $this->assertSame($this->siteName(), FileSearch::indexName());
    }

    /**
     * Against the stand-in: "exment_files" is only read, and the folders and files go to the
     * index of this site. No other index is written to or cleared.
     */
    public function testOnlyTheIndexOfThisSiteIsWritten(): void
    {
        if (!class_exists(\Meilisearch\Client::class)) {
            $this->markTestSkipped('meilisearch/meilisearch-php is not installed');
        }
        // "exment_files" is there with documents, and none of them is of this site
        $this->startFakeMeilisearch(5);
        config(['exment.file_server_meili' => true]);

        $this->assertSame($this->siteName(), FileSearch::indexName());
        $this->assertSame($this->siteName(), $this->savedRaw());
        $this->assertNotEmpty($this->requests('GET', '/indexes/exment_files/stats'));

        // a folder that is gone: taken out of the index of this site
        FileSearch::sync([2147483000]);

        $written = array_values(array_filter($this->requests(), function (array $request) {
            // the documents of "exment_files" are read with a GET, or a POST to .../documents/fetch
            return $request['method'] !== 'GET' && !str_ends_with(strval($request['path']), '/documents/fetch');
        }));
        $this->assertNotEmpty($written);
        foreach ($written as $request) {
            $this->assertStringStartsWith('/indexes/' . $this->siteName() . '/', strval($request['path']));
        }
        foreach ($this->requests() as $request) {
            $this->assertNotSame('DELETE', $request['method']);
        }
    }

    public function testMeilisearchDown(): void
    {
        if (!class_exists(\Meilisearch\Client::class)) {
            $this->markTestSkipped('meilisearch/meilisearch-php is not installed');
        }
        // nothing listens on port 1
        config(['meilisearch.host' => 'http://127.0.0.1:1', 'meilisearch.key' => null]);
        $this->assertSame('exment_files', FileSearch::indexName());
        $this->assertNull($this->savedRaw());
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function runArtisan(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        // artisan() only answers an int when console output mocking is off
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    /**
     * Serve the stand-in on a free port and point the meilisearch config at it.
     */
    private function startFakeMeilisearch(int $documents): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            $this->fail("no free port: {$errstr}");
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $this->requestLog = (string) tempnam(sys_get_temp_dir(), 'fake_meilisearch');
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__) . '/tmpfile/fake_meilisearch/router.php'],
            null,
            [
                'FAKE_MEILI_LOG' => $this->requestLog,
                'FAKE_MEILI_HITS' => '[]',
                'FAKE_MEILI_DOCS' => (string) $documents,
            ]
        );
        $this->server->start();

        $ready = false;
        for ($i = 0; $i < 50 && !$ready; $i++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($connection !== false) {
                fclose($connection);
                $ready = true;
            } else {
                usleep(100000);
            }
        }
        $this->assertTrue($ready, 'the stand-in Meilisearch did not start: ' . $this->server->getErrorOutput());

        config(['meilisearch.host' => "http://127.0.0.1:{$port}", 'meilisearch.key' => null]);
    }

    /**
     * The requests the stand-in received, oldest first (all, or with this method and path).
     *
     * @return array<int, array<string, mixed>>
     */
    private function requests(?string $method = null, ?string $path = null): array
    {
        $lines = file($this->requestLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return collect($lines === false ? [] : $lines)
            ->map(fn (string $line) => json_decode($line, true))
            ->filter(fn ($request) => is_array($request)
                && ($method === null || ($request['method'] ?? null) === $method)
                && ($path === null || ($request['path'] ?? null) === $path))
            ->values()
            ->all();
    }
}
