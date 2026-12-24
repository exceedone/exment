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
 * A statement that names its tables, none of them one of Exment's data (exm__...), is about a table of the plugin with a column
 * "value" (settings kept as name and value): not told (ofOtherTables()).
 */
final class PluginSqlWrites
{
    /** A name in SQL, as text or made of a variable; `value`, also with the table in front of it. */
    private const VALUE = '(?<![\w>$\-])(?:[`"]?\w+[`"]?\.)?[`"]?value[`"]?';

    /** Where a statement says a table: `from x`, `update x`, `into x`, table(x), join(x, ...); NAMES: it is a name, whole. */
    private const TABLES = '/\b(?:from|join|update(?:\s+(?:ignore|low_priority))?|into)\s+(?!set\b)(\S+)|(?:::|->)(?:table|from|\w*join)\s*\(\s*([^,)]*)/i';
    private const NAMES = ['/^[`"]?(\w+)(?![\w{$])/', '/^[\'"](\w+)(?:\s+(?:as\s+)?\w+)?[\'"]\s*$/i'];
    /** A query of something else in the statement: its table is not seen there. */
    private const QUERY = '/(?:\$\w+\s*->\s*|(?<!\bDB)::)(?:query|newQuery|(?:or)?where|select|order|group|having|update|insert|upsert)/i';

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
        $code = implode('', static::statements($source));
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
     * The lines of the PHP statements that name their tables, none of them one of Exment's data. With a variable, no name at all,
     * or another query in the statement it cannot be said: not in it.
     *
     * @return array<int, int>
     */
    public static function ofOtherTables(string $source): array
    {
        $lines = [];
        $line = 1;
        foreach (static::statements($source) as $statement) {
            $begins = $line + substr_count($statement, "\n", 0, strspn($statement, " \t\r\n"));
            $line += substr_count($statement, "\n");
            if (!str_contains($statement, 'value') || preg_match_all(self::TABLES, $statement, $matches, PREG_SET_ORDER) < 1 || preg_match(self::QUERY, $statement) !== 0) {
                continue;
            }
            $other = array_filter($matches, function (array $match): bool {
                $call = ($match[2] ?? '') !== '';
                return preg_match(self::NAMES[$call ? 1 : 0], $call ? $match[2] : ($match[1] ?? ''), $name) === 1
                    && !str_starts_with(strtolower($name[1]), 'exm_') && !str_ends_with($name[1], '_');
            });
            if (count($other) === count($matches)) {
                array_push($lines, ...range($begins, $line));
            }
        }
        return $lines;
    }

    /**
     * The PHP statements of a source, each up to its ";" (one inside a text does not count), with the comments left out.
     *
     * @return array<int, string>
     */
    private static function statements(string $source): array
    {
        $out = [''];
        foreach (@token_get_all($source) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $out[count($out) - 1] .= is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($text, "\n")) : $text;
            if ($token === ';') {
                $out[] = '';
            }
        }
        return $out;
    }
}
