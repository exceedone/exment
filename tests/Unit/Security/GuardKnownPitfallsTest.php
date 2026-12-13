<?php

namespace Exceedone\Exment\Tests\Unit\Security;

/**
 * GUARD: three small mistakes that have broken this code before.
 *
 * 1. A PHP function named as a string, given to a Collection method that calls it with ($value, $key).
 *    `->pluck('id')->map('intval')` calls intval($value, $key): from the second item on, the key is read
 *    as the base and the ids come out wrong when the database returns strings (#2131/#2132).
 *    filter/reject/each/partition also pass the key, with no fallback.
 *    Use a closure: `->map(fn ($v) => intval($v))`.
 * 2. A regular expression without /u that uses \R, \v, \h, \X, \p{..}, \x{..} or a non-ASCII literal.
 *    Without /u PCRE reads bytes: \R and \v match 0x85 and \h matches 0xA0, which are the last bytes of
 *    many Japanese characters (「内」 is E5 86 85), so a text is cut inside a character (ISS03027).
 * 3. deleted_at (or withTrashed/onlyTrashed) on file_nodes, file_node_versions or document_versions:
 *    these tables have trashed_at, not deleted_at, and the query fails (#2904).
 *
 * No DB / no app boot: a static scan of src/ (and tests/ for 1).
 */
class GuardKnownPitfallsTest extends CodebaseGuardTestCase
{
    /**
     * Regular expressions reviewed as safe without /u, as "path|pattern".
     *
     * @var list<string>
     */
    protected const REGEX_ALLOWLIST = [
        // a mysqldump file, read as bytes (it need not be valid UTF-8); the line starts with ASCII
        'src/Database/MySqlConnection.php|#^/\*!50013 DEFINER=.*\*/\h*\R#m',
        // \h between two ASCII digits: a 0xA0 byte there cannot be part of a UTF-8 character
        'src/Enums/ColumnType.php|/\d{4}-\d{2}-\d{2}\h\d{2}:\d{2}:\d{2}$/',
    ];

    /** Collection methods that call the callback with ($value, $key); map() retries with one argument. */
    private const MAP_METHODS = 'map|transform|flatMap|mapWithKeys';
    private const FILTER_METHODS = 'filter|reject|each|partition';

    private static function lineOf(string $code, int $offset): int
    {
        return substr_count(substr($code, 0, $offset), "\n") + 1;
    }

    /**
     * Is calling the PHP function $name with ($value, $key) a mistake?
     */
    public static function isRiskyCallable(string $name, bool $retriedWithOneArgument): bool
    {
        if (!function_exists($name)) {
            return false;
        }
        $function = new \ReflectionFunction($name);
        if ($function->getNumberOfParameters() >= 2) {
            // the key becomes the second argument (intval's base, trim's characters, round's precision...)
            return true;
        }
        // a built-in function with one parameter throws ArgumentCountError; only map() catches it
        return !$retriedWithOneArgument && $function->isInternal();
    }

    /**
     * @return array<array{line:int, code:string}>
     */
    public static function detectCollectionCallables(string $code): array
    {
        $code = self::stripComments($code);
        $violations = [];
        $pattern = '/->(' . self::MAP_METHODS . '|' . self::FILTER_METHODS . ')\(\s*([\'"])([A-Za-z_][A-Za-z0-9_\\\\]*)\2\s*\)/';
        if (preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $m) {
                $retried = preg_match('/^(?:' . self::MAP_METHODS . ')$/', $m[1][0]) === 1;
                if (static::isRiskyCallable($m[3][0], $retried)) {
                    $violations[] = ['line' => self::lineOf($code, $m[0][1]), 'code' => $m[0][0]];
                }
            }
        }
        return $violations;
    }

    /**
     * @return array<array{line:int, code:string}>
     */
    public static function detectRegexWithoutU(string $code): array
    {
        $code = self::stripComments($code);
        $violations = [];
        // the first argument when it is a literal: '...' or "..." (with its quotes)
        $pattern = '/\bpreg_(?:match_all|match|replace_callback|replace|split|grep)\s*\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/s';
        if (!preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $closing = ['(' => ')', '{' => '}', '[' => ']', '<' => '>'];
        foreach ($matches as $m) {
            $literal = substr($m[1][0], 1, -1);
            if ($literal === '') {
                continue;
            }
            $end = strrpos($literal, $closing[$literal[0]] ?? $literal[0]);
            if ($end === false || $end === 0) {
                continue;
            }
            $flags = substr($literal, $end + 1);
            $body = substr($literal, 1, $end - 1);
            if (str_contains($flags, 'u')) {
                continue;
            }
            if (preg_match('/\\\\{1,2}(?:R|v|h|X|[pP]\{|x\{)/', $body) === 1 || preg_match('/[^\x00-\x7F]/', $body) === 1) {
                $violations[] = ['line' => self::lineOf($code, $m[0][1]), 'code' => $literal];
            }
        }
        return $violations;
    }

    /**
     * @return array<array{line:int, code:string}>
     */
    public static function detectDeletedAtOnTrashedAtTables(string $code): array
    {
        $code = self::stripComments($code);
        $violations = [];
        $offset = 0;
        foreach (explode(';', $code) as $statement) {
            if (preg_match('/file_nodes|file_node_versions|document_versions|\b(?:FileNode|FileNodeVersion|DocumentVersion)::/', $statement) === 1
                && preg_match('/deleted_at|\b(?:withTrashed|onlyTrashed)\s*\(/', $statement) === 1) {
                $violations[] = ['line' => self::lineOf($code, $offset + strlen($statement) - strlen(ltrim($statement))), 'code' => trim($statement)];
            }
            $offset += strlen($statement) + 1;
        }
        return $violations;
    }

    /**
     * @return string[]
     */
    private static function testFiles(): array
    {
        $files = [];
        $rii = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(self::srcDir()) . DIRECTORY_SEPARATOR . 'tests', \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($rii as $f) {
            if ($f->isFile() && strtolower($f->getExtension()) === 'php' && $f->getRealPath() !== realpath(__FILE__)) {
                $files[] = $f->getPathname();
            }
        }
        sort($files);
        return $files;
    }

    /**
     * @param string[] $files
     * @param callable(string): array<array{line:int, code:string}> $detector
     * @param string[] $allowlist
     * @return string[]
     */
    private static function scan(array $files, callable $detector, array $allowlist = []): array
    {
        $found = [];
        foreach ($files as $file) {
            $rel = str_replace(DIRECTORY_SEPARATOR, '/', self::rel($file));
            foreach ($detector((string) file_get_contents($file)) as $v) {
                if (in_array($rel . '|' . $v['code'], $allowlist, true)) {
                    continue;
                }
                $found[] = "{$rel}:{$v['line']}  {$v['code']}";
            }
        }
        return $found;
    }

    public function test_no_php_function_name_given_to_a_collection_method_that_passes_the_key(): void
    {
        $found = self::scan(array_merge(self::phpFiles(), self::testFiles()), [self::class, 'detectCollectionCallables']);
        $this->assertSame([], $found, "Use a closure, e.g. ->map(fn (\$v) => intval(\$v)):\n - " . implode("\n - ", $found));
    }

    public function test_no_regex_on_bytes_that_can_cut_a_japanese_character(): void
    {
        $found = self::scan(self::phpFiles(), [self::class, 'detectRegexWithoutU'], static::REGEX_ALLOWLIST);
        $this->assertSame([], $found, "Add the u flag (and handle a null/false result):\n - " . implode("\n - ", $found));
    }

    public function test_no_deleted_at_on_the_tables_with_trashed_at(): void
    {
        $found = self::scan(self::phpFiles(), [self::class, 'detectDeletedAtOnTrashedAtTables']);
        $this->assertSame([], $found, "file_nodes, file_node_versions and document_versions have trashed_at:\n - " . implode("\n - ", $found));
    }

    public function test_the_detectors_catch_the_shapes_that_broke_before(): void
    {
        // 1. map('intval') reads the key as the base: the '10' at key 2 is read in base 2
        $this->assertSame([0 => 10, 2 => 2], collect([0 => '10', 2 => '10'])->map('intval')->all());
        $this->assertSame([0 => 10, 2 => 10], collect([0 => '10', 2 => '10'])->map(fn ($v) => intval($v))->all());
        $this->assertNotEmpty(self::detectCollectionCallables('$ids = $rows->pluck("id")->map(\'intval\')->all();'));
        $this->assertNotEmpty(self::detectCollectionCallables('$names = $rows->map(\'trim\');'));
        $this->assertNotEmpty(self::detectCollectionCallables('$names = $rows->filter(\'strlen\');'));
        // strval has one parameter: map() retries it with the value only (Arr::map catches ArgumentCountError)
        $this->assertSame(['1', '2', '3'], collect([1, 2, 3])->map('strval')->all());
        $this->assertSame([], self::detectCollectionCallables('$names = $rows->map(\'strval\')->all();'));
        $this->assertSame([], self::detectCollectionCallables('$ids = $rows->map(fn ($v) => intval($v));'));
        $this->assertSame([], self::detectCollectionCallables('$ids = array_map(\'intval\', $rows);'));
        $this->assertSame([], self::detectCollectionCallables('$first = $errors->first(\'uri\');'));

        // 2. without u, \R cuts 「内」 (E5 86 85) before its last byte
        $text = "会社案内\nhttps://example.com";
        $this->assertCount(3, preg_split('/\R/', $text) ?: []);
        $this->assertSame(['会社案内', 'https://example.com'], preg_split('/\R/u', $text));
        $this->assertNotEmpty(self::detectRegexWithoutU('$lines = preg_split(\'/\R/\', $text);'));
        $this->assertNotEmpty(self::detectRegexWithoutU('$s = preg_replace(\'/\h+/\', " ", $text);'));
        $this->assertNotEmpty(self::detectRegexWithoutU('$s = preg_split(\'/[、,]/\', $text);'));
        $this->assertSame([], self::detectRegexWithoutU('$lines = preg_split(\'/\R/u\', $text);'));
        $this->assertSame([], self::detectRegexWithoutU('$s = preg_replace(\'#<br\s*/?>#i\', "\n", $text);'));

        // 3. deleted_at on file_nodes
        $this->assertNotEmpty(self::detectDeletedAtOnTrashedAtTables("\$n = \\DB::table('file_nodes')->where('id', \$id)\n    ->whereNull('deleted_at')->first();"));
        $this->assertNotEmpty(self::detectDeletedAtOnTrashedAtTables('$n = FileNode::withTrashed()->find($id);'));
        $this->assertSame([], self::detectDeletedAtOnTrashedAtTables("\$n = \\DB::table('file_nodes')->whereNull('trashed_at')->first();\n\$u = \\DB::table('users')->whereNull('deleted_at')->first();"));
        $this->assertSame([], self::detectDeletedAtOnTrashedAtTables("// file_nodes has no deleted_at\n\$n = FileNode::query()->whereNull('trashed_at')->first();"));
    }
}
