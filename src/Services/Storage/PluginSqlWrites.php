<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Illuminate\Support\Facades\Storage;

/**
 * The writes of a plugin into `value` with SQL of its own, also over several lines (an UPDATE in a heredoc, in quotes put
 * together, given to DB::update(), statement(), unprepared() or prepare() of the PDO), and SQL expressions for `value` given to
 * the query builder. PluginValueNotices::scan() reads line by line and does not see them when no line has all of it.
 *
 * On a table with typed columns such an UPDATE gives no error and changes nothing that Exment shows, and the record cannot be
 * saved after it: this is the form that must not be missed. SQL that is made of variables only is not found, nor an UPDATE with
 * a ";" in a text before `value`.
 *
 * A statement that is only about named tables which are not Exment's data (exm__...) is about a table of the plugin with a
 * column "value" (settings kept as name and value): not told. In doubt it is told (ofOtherTables()).
 */
final class PluginSqlWrites
{
    /** A name in SQL, as text or made of a variable; `value`, also with the table in front of it. */
    private const VALUE = '(?<![\w>$\-])(?:[`"]?\w+[`"]?\.)?[`"]?value[`"]?';

    /** Where SQL (1) or the query builder (2: a name in quotes and nothing else, or its beginning) says a table. */
    private const TABLES = '/\b(?:from|join|update(?:\s+(?:ignore|low_priority))?|into)\s+(?!set\b)([`"]?[a-z_]\w*|\S)|(?:::|->)(?:table|from\w*|\w*join\w*)\s*\(\s*(([\'"])[a-z_]\w*(?:\s+(?:as\s+)?\w+)?\3(?=\s*[,)])|\S)/i';
    /** What the arguments of a statement about another table must not have: a query of something else. */
    private const QUERY = '/(?:->|::)\s*(?:query|newQuery|table|(?:or)?where|having|select|order|group|union|join|leftJoin|rightJoin|crossJoin|update|insert|upsert|statement|unprepared)|getValueModel|getModelName|getEloquent|getDBTableName|CustomTable/i';

    /** @var array<int, string> */
    private const STATEMENTS = [
        // UPDATE ... SET ... value =
        '/\bupdate\s+(?:(?:ignore|low_priority)\s+)?[^;]{0,300}?\bset\b[^;]{0,1500}?' . self::VALUE . '\s*=(?![=>])/i',
        // INSERT / REPLACE INTO ... (..., value, ...)
        '/\b(?:insert\s+(?:ignore\s+)?into|replace\s+into)\s+[^;()]{0,300}\([^;)]{0,900}?' . self::VALUE . '\s*[,)]/i',
        // 'value' => DB::raw(...), 'value->code' => new Expression(...)
        '/[\'"](?:\w+\.)?value(?:->[^\'"]+)?[\'"]\s*=>\s*(?:\\\\?DB::raw|new\s+[\w\\\\]*Expression)\s*\(/',
    ];

    /**
     * @param float|null $until the time (microtime) to stop at, null: none
     * @param array<string, string> $unread the files whose search ended without an answer are added ("search"), and the ones the time did not reach ("time")
     * @return array<int, string> "file:line" of the beginning of each statement
     */
    public static function in(string $folder, ?float $until = null, array &$unread = []): array
    {
        $found = [];
        if (!is_dir($folder)) {
            return [];
        }
        $links = []; // told by the scan
        foreach (PluginValueNotices::filesIn($folder, $links) as $file) {
            // what is too large is told by the scan (a large file is read line by line there)
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || $file->getSize() > PluginValueNotices::MAX_BYTES) {
                continue;
            }
            $name = PluginValueNotices::nameIn($folder, $file->getPathname());
            if ($until !== null && microtime(true) > $until) {
                $unread[$name] ??= 'time';
                continue;
            }
            try {
                foreach (static::linesOf(strval(@file_get_contents($file->getPathname()))) as $line) {
                    $found[] = $name . ':' . $line;
                }
            } catch (\RuntimeException $ex) {
                $unread[$name] = 'search';
            }
        }
        return $found;
    }

    /**
     * The active plugins with such a write that use the table, or of which nothing can be said (exment:storage-clean says after
     * a repair who may write into the table again). A plugin that could not be looked at is left out.
     *
     * @return array<string, array<int, string>> the name of the plugin => in()
     */
    public static function ofPluginsOf(CustomTable $table, float $seconds = 10.0): array
    {
        $until = microtime(true) + $seconds;
        $found = [];
        foreach (Plugin::query()->where('active_flg', 1)->orderBy('plugin_name')->get() as $plugin) {
            try {
                $places = static::in(Storage::disk(Define::DISKNAME_PLUGIN_LOCAL)->path($plugin->getPath()), $until);
                if (count($places) > 0 && (PhysicalOnlyPlugins::usesTable($plugin, $table) || PluginTableNames::place($plugin, $table) !== null || PluginTableNames::unknown($plugin))) {
                    $found[strval($plugin->plugin_name)] = $places;
                }
            } catch (\Throwable $ex) {
                \Log::warning('[Exment] the files of the plugin ' . strval($plugin->plugin_name) . ' could not be looked at: ' . $ex->getMessage());
            }
        }
        return $found;
    }

    /**
     * @return array<int, int> the lines the statements begin at
     * @throws \RuntimeException the search ended without an answer
     */
    public static function linesOf(string $source): array
    {
        if (!str_contains($source, 'value') || preg_match('/\b(?:update|insert|replace)\s|DB::raw|Expression/i', $source) !== 1) {
            return [];
        }
        $code = implode('', array_map(fn (array $tokens) => implode('', array_column($tokens, 1)), static::statements($source)));
        $lines = [];
        foreach (self::STATEMENTS as $pattern) {
            if (preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
                throw new \RuntimeException(preg_last_error_msg());
            }
            foreach ($matches as $match) {
                $lines[] = substr_count(substr($code, 0, $match[0][1]), "\n") + 1;
            }
        }
        $lines = array_values(array_diff(array_unique($lines), static::ofOtherTables($source)));
        sort($lines);
        return $lines;
    }

    /**
     * The lines of the PHP statements that are only about tables which are not Exment's data: one DB::... and nothing else in the
     * statement, with the tables named in it, SQL without a variable, no "exm_" anywhere and no other query. In every other
     * case it cannot be said, and the lines are not among these: a warning too many can be read, a missing one is not noticed.
     *
     * @return array<int, int>
     */
    public static function ofOtherTables(string $source): array
    {
        $lines = [];
        $others = [];
        $line = 1;
        foreach (static::statements($source) as $tokens) {
            $text = implode('', array_column($tokens, 1));
            $begins = $line + substr_count($text, "\n", 0, strspn($text, " \t\r\n"));
            $line += substr_count($text, "\n");
            if (!str_contains($text, 'value')) {
                continue;
            }
            if (static::isOfOtherTables($text, $tokens)) {
                array_push($lines, ...range($begins, $line));
            } else {
                array_push($others, ...range($begins, $line));
            }
        }
        return array_values(array_diff($lines, $others));
    }

    /**
     * @param array<int, array{0: int|null, 1: string}> $tokens the tokens of the statement: the kind (null: a sign) and the text
     */
    private static function isOfOtherTables(string $text, array $tokens): bool
    {
        // return DB::...; $rows = DB::...; DB::...;
        if (preg_match('/^\s*(?:<\?php\s+)?(?:return\s+)?(?:\$\w+(?:->\w+)?\s*=\s*)?\\\\?DB::(?=\w)/', $text, $start) !== 1 || stripos($text, 'exm_') !== false) {
            return false;
        }
        // one chain of calls up to the ";": DB::table(...)->where(...)->update(...)
        if (preg_match('/^\w+(\((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|(?1))*+\))(?:\s*->\s*\w+(?1))*\s*;$/s', substr($text, strlen($start[0]))) !== 1) {
            return false;
        }
        // what is inside of the calls: DB::raw() is not a query
        $depth = 0;
        $inside = '';
        $quoted = null; // a text with variables, or a heredoc
        $variable = false;
        $before = '';
        foreach ($tokens as $i => [$kind, $part]) {
            $sql = fn (string $string): bool => preg_match('/\b(?:from|join|update|into)\b/i', $string) === 1;
            if ($quoted === null && ($part === '"' || $kind === T_START_HEREDOC)) {
                $quoted = '';
                $variable = $depth > 1; // as the text of a function: sprintf(), str_replace()
            } elseif ($quoted !== null) {
                if ($part === '"' || $kind === T_END_HEREDOC) {
                    if ($variable && $sql($quoted)) {
                        return false;
                    }
                    $quoted = null;
                } else {
                    $variable = $variable || $kind === T_VARIABLE;
                    $quoted .= $part;
                }
                $before = $part;
                continue;
            } elseif ($kind === T_CONSTANT_ENCAPSED_STRING && $sql($part)) {
                // put together with something else, or the text of a function: sprintf(), str_replace()
                $next = $i + 1;
                while (($tokens[$next][0] ?? null) === T_WHITESPACE) {
                    $next++;
                }
                if ($depth > 1 || $before === '.' || ($tokens[$next][1] ?? '') === '.') {
                    return false;
                }
            }
            if ($kind === null && $part === ')') {
                $depth--;
            }
            $inside .= $depth > 0 && $kind !== T_CONSTANT_ENCAPSED_STRING ? $part : '';
            if ($kind === null && $part === '(') {
                $depth++;
            }
            $before = $kind === T_WHITESPACE ? $before : $part;
        }
        if (preg_match(self::QUERY, $inside) !== 0 || preg_match_all(self::TABLES, $text, $matches, PREG_SET_ORDER) < 1) {
            return false;
        }
        // table($x), table(self::X), table('my_' . $x)
        return count(array_filter($matches, fn (array $match): bool => isset($match[2]) ? !isset($match[3]) : preg_match('/\w/', $match[1] ?? '') !== 1)) === 0;
    }

    /**
     * The PHP statements of a source as their tokens, each up to its ";" or to a bracket "{" or "}" (one inside a text does not
     * count), with the comments left out.
     *
     * @return array<int, array<int, array{0: int|null, 1: string}>>
     */
    private static function statements(string $source): array
    {
        $out = [[]];
        $inText = 0; // "{$x}"
        foreach (@token_get_all($source) as $token) {
            [$kind, $text] = is_array($token) ? $token : [null, $token];
            if (in_array($kind, [T_COMMENT, T_DOC_COMMENT], true)) {
                [$kind, $text] = [T_WHITESPACE, str_repeat("\n", substr_count($text, "\n"))];
            }
            $out[count($out) - 1][] = [$kind, $text];
            if (in_array($kind, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $inText++;
            } elseif ($text === '}' && $inText > 0) {
                $inText--;
            } elseif ($kind === null && in_array($text, [';', '{', '}'], true)) {
                $out[] = [];
            }
        }
        return $out;
    }
}
