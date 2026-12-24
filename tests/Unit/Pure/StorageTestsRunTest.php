<?php

namespace Exceedone\Exment\Tests\Unit\Pure;

/**
 * A test that needs the isolated database of the storage tests (IsolatedStorageFixture, TablesOfEveryStorage) skips on
 * every other database. It runs only in the jobs "storage", which take the files of tests/Support/run-storage-tests.sh:
 * Storage...Test and the files named there. A file that is in neither would skip in every job, and nobody would see it.
 */
class StorageTestsRunTest extends PureTestBase
{
    /** the test of the provider, and this one: they only name what the others need */
    protected const OTHERS = ['Unit/IsolatedConversionExecutionProviderTest.php', 'Unit/Pure/StorageTestsRunTest.php'];

    public function testEveryTestOfTheIsolatedDatabaseIsRunByTheStorageJobs(): void
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tests(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), 'Test.php')) {
                $name = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($this->tests()))), '/');
                $files[$name] = strval(file_get_contents($file->getPathname()));
            }
        }
        $needs = array_filter($files, [static::class, 'needsTheIsolatedDatabase']);
        $this->assertGreaterThan(50, count($needs), 'the tests are found');

        $this->assertSame([], static::notRun(array_keys($needs), $this->patterns()), 'these skip in every job: name them Storage...Test, or add them to FILES of tests/Support/run-storage-tests.sh');
    }

    /**
     * The files named in the script are named in unittest.yml too: a pull request that changes one of them runs the
     * storage jobs, and does not run it in the job "changed", where it would skip.
     */
    public function testTheWorkflowKnowsTheFilesOfTheScript(): void
    {
        $workflow = dirname($this->tests()) . '/.github/workflows/unittest.yml';
        $this->assertFileExists($workflow);
        $text = strval(file_get_contents($workflow));

        $named = array_filter($this->patterns(), fn (string $pattern) => !str_contains($pattern, '*'));
        $this->assertNotSame([], $named);
        foreach ($named as $file) {
            $this->assertStringContainsString("'tests/{$file}'", $text, "storage_test() of unittest.yml: $file");
            $this->assertMatchesRegularExpression('#STORAGE_PATHS: >-(?:\n {12}.*)*\btests/' . preg_quote($file, '#') . '\b#', str_replace("\r\n", "\n", $text), "STORAGE_PATHS of unittest.yml: $file");
        }
    }

    public function testATestThatWouldSkipEverywhereIsFound(): void
    {
        $this->assertTrue(static::needsTheIsolatedDatabase("class A extends B\n{\n    use TablesOfEveryStorage;\n"));
        $this->assertTrue(static::needsTheIsolatedDatabase("class A extends B\n{\n    use DatabaseTransactions, IsolatedStorageFixture;\n"));
        $this->assertFalse(static::needsTheIsolatedDatabase("use Exceedone\\Exment\\Tests\\Support\\TablesOfEveryStorage;\n// TablesOfEveryStorage\n"));

        $patterns = ['Feature/Storage*Test.php', 'Feature/NamedTest.php'];
        $files = ['Feature/StorageATest.php', 'Feature/NamedTest.php', 'Feature/OtherTest.php', 'Unit/StorageATest.php', static::OTHERS[0]];
        $this->assertSame(['Feature/OtherTest.php', 'Unit/StorageATest.php'], static::notRun($files, $patterns));
    }

    protected static function needsTheIsolatedDatabase(string $source): bool
    {
        return preg_match('/^\s+use\s[^;{]*\b(?:IsolatedStorageFixture|TablesOfEveryStorage)\b/m', $source) === 1
            || str_contains($source, 'IsolatedConversionExecutionProvider::guardsPass(');
    }

    /**
     * @param array<int, string> $files
     * @param array<int, string> $patterns
     * @return array<int, string>
     */
    protected static function notRun(array $files, array $patterns): array
    {
        return array_values(array_filter($files, function (string $file) use ($patterns) {
            foreach (array_merge($patterns, static::OTHERS) as $pattern) {
                if (fnmatch($pattern, $file, FNM_PATHNAME)) {
                    return false;
                }
            }
            return true;
        }));
    }

    /**
     * FILES of run-storage-tests.sh, from the folder tests.
     *
     * @return array<int, string>
     */
    protected function patterns(): array
    {
        $script = strval(file_get_contents($this->tests() . '/Support/run-storage-tests.sh'));
        $list = preg_match('/^FILES="([^"]+)"/m', $script, $match) === 1 ? trim($match[1]) : '';
        $this->assertNotSame('', $list, 'FILES of run-storage-tests.sh');

        return array_map(fn (string $path) => str_replace('$TESTS/', '', $path), preg_split('/\s+/', $list) ?: []);
    }

    protected function tests(): string
    {
        return dirname(__DIR__, 2);
    }
}
