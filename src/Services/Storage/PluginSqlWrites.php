<?php

namespace Exceedone\Exment\Services\Storage;

/**
 * The writes of a plugin into `value` with SQL of its own, also over several lines (an UPDATE in a heredoc, in quotes put
 * together, given to DB::update(), statement(), unprepared() or prepare() of the PDO), and SQL expressions for `value` given to
 * the query builder. PluginValueNotices::scan() reads line by line and does not see them when no line has all of it.
 *
 * On a table with typed columns such an UPDATE gives no error and changes nothing that Exment shows, and the record cannot be
 * saved after it: this is the form that must not be missed. SQL that is made of variables only is not found.
 */
final class PluginSqlWrites
{
    /** A name in SQL, as text or made of a variable; `value`, also with the table in front of it. */
    private const VALUE = '(?<![\w>$\-])(?:[`"]?\w+[`"]?\.)?[`"]?value[`"]?';

    /** @var array<int, string> the group "table" is the name of the table when it is written there */
    private const STATEMENTS = [
        // UPDATE ... SET ... value =
        '/\bupdate\s+(?:(?:ignore|low_priority)\s+)?[`"]?(?<table>[a-z_]\w*)?[^;]{0,300}?\bset\b[^;]{0,1500}?' . self::VALUE . '\s*=(?![=>])/i',
        // INSERT / REPLACE INTO ... (..., value, ...)
        '/\b(?:insert\s+(?:ignore\s+)?into|replace\s+into)\s+[`"]?(?<table>[a-z_]\w*)?[^;()]{0,300}\([^;)]{0,900}?' . self::VALUE . '\s*[,)]/i',
        // 'value' => DB::raw(...), 'value->code' => new Expression(...)
        '/[\'"](?:\w+\.)?value(?:->[^\'"]+)?[\'"]\s*=>\s*(?:\\\\?DB::raw|new\s+[\w\\\\]*Expression)\s*\(/',
    ];

    /**
     * @param float|null $until the time (microtime) to stop at, null: none
     * @param array<string, string> $unread the files whose search ended without an answer are added ("search")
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
            // what is too large, or out of time, is told by the scan (a large file is read line by line there)
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || $file->getSize() > PluginValueNotices::MAX_BYTES || ($until !== null && microtime(true) > $until)) {
                continue;
            }
            $name = PluginValueNotices::nameIn($folder, $file->getPathname());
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
     * @return array<int, int> the lines the statements begin at
     * @throws \RuntimeException the search ended without an answer
     */
    public static function linesOf(string $source): array
    {
        if (!str_contains($source, 'value') || preg_match('/\b(?:update|insert|replace)\s|DB::raw|Expression/i', $source) !== 1) {
            return [];
        }
        $code = '';
        foreach (@token_get_all($source) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $code .= is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($text, "\n")) : $text;
        }
        $lines = [];
        foreach (self::STATEMENTS as $pattern) {
            if (preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
                throw new \RuntimeException(preg_last_error_msg());
            }
            foreach ($matches as $match) {
                $table = $match['table'][0] ?? '';
                // a table that is named, and is not one of Exment's data (a table of the plugin with a column "value")
                if ($table !== '' && !str_starts_with(strtolower($table), 'exm_')) {
                    continue;
                }
                $lines[] = substr_count(substr($code, 0, $match[0][1]), "\n") + 1;
            }
        }
        $lines = array_values(array_unique($lines));
        sort($lines);
        return $lines;
    }
}
