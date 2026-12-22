<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\PluginDistribution\AdminNotices;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Tells the administrators of a plugin that reads or writes the values of a table around Exment, in a way that finds
 * nothing on a table whose JSON `value` keeps no copy of the single-valued columns: SQL written by hand
 * (whereRaw('json_extract(value, ...)'), DB::select('select value ...'), DB::update('update ... set value = ?')), a search
 * in the whole JSON (`where('value', 'like', ...)`), a path on a subquery. (`where('value->code', ...)` of the query
 * builder is translated: ValuePath; a `value` read with DB::table() is whole: WholeValueRead.) Without it, the plugin shows an empty
 * list and nobody knows why.
 *
 * Two times:
 *  - when a plugin is installed or updated, and when its tables are chosen: one warning on the page, with the files and
 *    lines found, and the tables it uses while its config.json does not say "storage_physical_only_ready": true;
 *  - when such SQL of a plugin runs: the log, and the bell of the administrators, once a day for a plugin.
 *
 * It never stops anything, and no failure of it reaches the caller.
 */
final class PluginValueNotices
{
    /** The files and lines a warning names. */
    public const MAX_PLACES = 10;
    private const MAX_FILES = 3000;
    private const MAX_BYTES = 1048576;
    private const CACHE_KEY = 'exment_plugin_value_notice_';

    /** SQL functions on a JSON column (json_encode and json_decode are PHP) and the path operators. */
    private const SQL = '/\bjson_(?:extract|unquote|value|query|contains|contains_path|search|length|keys|set|remove|replace|insert|type|overlaps)\s*\(|->>?\s*\\\\?[\'"]\s*\$/i';
    /** What the builder cannot write to a typed column. */
    private const WRITE = '/->(?:increment|decrement)\s*\(\s*[\'"][\w.]*value->|->(?:upsert|insertUsing|insertOrIgnoreUsing)\s*\(.*[\'"]value[\'"]|[\'"]value->[^\'"]+[\'"]\s*=>\s*(?:\\\\?DB::raw|new\s+[\w\\\\]*Expression)\s*\(/';

    /** The whole JSON in SQL written by hand: a search in it, a read or a write of it. */
    private const WHOLE = '/where\w*\s*\(\s*[\'"][\w.]*(?<!\w)value[\'"]\s*,\s*[\'"](?:not\s+)?like\b|\bDB::(?:connection\([^)]*\)->)?(?:select|selectOne|scalar|update|insert|statement|affectingStatement|unprepared)\s*\([^;]*(?<![\w>$])value\b|(?<![\w>$])value`?\s+(?:not\s+)?like\b/i';

    // ------------------------------------------------------------------ the code of a plugin

    /**
     * The places in the PHP files of a folder that read or write `value` around Exment.
     *
     * @return array<int, string> "file:line", in the order of the files
     */
    public static function scan(string $folder): array
    {
        $found = [];
        $files = 0;
        if (!is_dir($folder)) {
            return [];
        }
        $directory = new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS);
        // the libraries and the tools of a plugin are not run by Exment
        $wanted = new \RecursiveCallbackFilterIterator($directory, function ($file) {
            return !$file->isLink() && !($file->isDir() && in_array(strtolower($file->getFilename()), ['vendor', 'node_modules', 'tests', 'tools', '.git'], true));
        });
        $paths = [];
        foreach (new \RecursiveIteratorIterator($wanted) as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php' && $file->getSize() <= self::MAX_BYTES && ++$files <= self::MAX_FILES) {
                $paths[] = $file->getPathname();
            }
        }
        sort($paths);
        foreach ($paths as $path) {
            $name = ltrim(str_replace('\\', '/', substr($path, strlen($folder))), '/');
            foreach (static::linesOf(strval(file_get_contents($path))) as $line) {
                $found[] = $name . ':' . $line;
            }
        }
        return $found;
    }

    /**
     * The lines of a PHP source that read or write `value` around Exment (comments are left out).
     *
     * @return array<int, int>
     */
    public static function linesOf(string $source): array
    {
        if (!str_contains($source, 'value')) {
            return [];
        }
        $code = '';
        foreach (@token_get_all($source) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $code .= is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($text, "\n")) : $text;
        }
        $lines = [];
        foreach (explode("\n", $code) as $i => $line) {
            if (!str_contains($line, 'value')) {
                continue;
            }
            $sql = preg_match(self::SQL, $line) === 1 && preg_match('/\bvalue\b(?!\s*=>)/', $line) === 1;
            if ($sql || preg_match(self::WHOLE, $line) === 1 || preg_match(self::WRITE, $line) === 1) {
                $lines[] = $i + 1;
            }
        }
        return $lines;
    }

    /**
     * The warning of a plugin that was installed, updated or given its tables: null when there is nothing to tell (it
     * says it is ready, or nothing was found and it uses no table without the copy).
     *
     * @param array<int, string> $places scan()
     */
    public static function textOf(Plugin $plugin, array $places): ?string
    {
        if (PhysicalOnlyPlugins::isReady((array)($plugin->options ?? []))) {
            return null;
        }
        $texts = [];
        if (count($places) > 0) {
            $listed = implode(', ', array_slice($places, 0, self::MAX_PLACES)) . (count($places) > self::MAX_PLACES ? ', …' : '');
            $texts[] = strval(exmtrans('plugin.value_notice.code', ['places' => $listed]));
            $texts[] = strval(exmtrans('plugin.value_notice.todo'));
        }
        $tables = static::tablesOf($plugin);
        if (count($tables) > 0) {
            $texts[] = strval(exmtrans('plugin.value_notice.tables', ['tables' => implode(', ', $tables)]));
        }
        return count($texts) === 0 ? null : implode("\n", $texts);
    }

    /**
     * The names of the tables without the copy that a plugin uses (PhysicalOnlyPlugins).
     *
     * @return array<int, string>
     */
    private static function tablesOf(Plugin $plugin): array
    {
        $names = [];
        foreach (CustomTable::allRecordsCache() as $table) {
            if (ShadowlessQuery::appliesTo($table) && PhysicalOnlyPlugins::usesTable($plugin, $table)) {
                $names[] = strval($table->table_view_name);
            }
        }
        return $names;
    }

    /**
     * Warn on the page of what textOf() says of a plugin (and keep it in the log).
     *
     * @param string|null $folder the files of the plugin to look at, null: only its tables
     */
    public static function warn(Plugin $plugin, ?string $folder): void
    {
        try {
            $text = static::textOf($plugin, $folder === null ? [] : static::scan($folder));
            if ($text === null) {
                return;
            }
            $title = strval(exmtrans('plugin.value_notice.title', ['plugin' => strval($plugin->plugin_view_name ?: $plugin->plugin_name)]));
            \Log::warning('[Exment] ' . $title . ' ' . $text);
            if (!app()->runningInConsole() || app()->runningUnitTests()) {
                admin_warning($title, admin_html_message(implode('<br />', array_map('esc_html', explode("\n", $text)))));
            }
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the check of the plugin ' . strval($plugin->plugin_name) . ' did not run: ' . $ex->getMessage());
        }
    }

    // ------------------------------------------------------------------ the SQL that runs

    /** @var bool the notice itself is being written */
    private static $telling = false;
    /** @var array<string, bool> what this process told, or is about to tell, by the day */
    private static $told = [];

    /** A text of SQL: '...' or "...". */
    private const TEXT = '(?:\'(?:[^\'\\\\]|\\\\.|\'\')*+\'|"(?:[^"\\\\]|\\\\.)*+")';

    /**
     * Look at SQL that is about to run: a plugin asking the JSON of a table without the copy for a value that is not
     * there. Every query comes here: only a text search for almost all of them.
     */
    public static function watch(string $sql): void
    {
        if (!str_contains($sql, 'exm__') || !str_contains($sql, 'value') || self::$telling) {
            return;
        }
        try {
            static::lookAtWhole($sql);
            if (stripos($sql, 'json_') === false && !str_contains($sql, '->')) {
                return;
            }
            foreach (static::pathsOf($sql) as [$qualifier, $name]) {
                static::look($sql, $qualifier, $name);
            }
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the check of a query of a plugin did not run: ' . $ex->getMessage());
        }
    }

    /**
     * The names a query asks `value` for, each with the table or the alias written in front of it (null: none):
     * json_extract(b.value, '$.code'), json_contains(value, '"A"', '$.code'), value->>'$.code'. What ValuePath writes
     * reads value_original, which is not one of them.
     *
     * @return array<int, array{0: string|null, 1: string}>
     */
    public static function pathsOf(string $sql): array
    {
        $value = '(?<![\w`.])(?:`?(\w+)`?\.)?`?(?<!\w)value`?';
        $path = '\s*[\'"]\$\.(?:\\\\?"([^"\\\\]+)|([^"\'\\\\.\[\s]+))';
        // the arguments between the JSON and the path: a text, a number, a "?", null
        $between = '(?:\s*(?:' . self::TEXT . '|[\w?.:]+)\s*,)*?';
        $found = [];
        foreach (["/\\bjson_\\w+\\s*\\(\\s*$value\\s*,$between$path/iu", "/$value\\s*->>?$path/iu"] as $pattern) {
            preg_match_all($pattern, $sql, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($all as $m) {
                $name = strval($m[2] ?? $m[3] ?? '');
                $found[($m[1] ?? '') . '.' . $name] = [$m[1] ?? null, $name];
            }
        }
        return array_values($found);
    }

    /**
     * The value tables a query reads, by the name each is used under (its alias, or its own name). An alias used for two
     * tables (in two subqueries) has both.
     *
     * @return array<string, array<int, string>>
     */
    public static function namesOf(string $sql): array
    {
        preg_match_all('/`?\b(exm__\w+)`?(?:\s+(?:as\s+)?`?(\w+)`?)?/iu', $sql, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $names = [];
        foreach ($all as $m) {
            $table = strval($m[1]);
            $names[$table][$table] = $table;
            // `exm__a` as `a`; not the word after a table without an alias
            if (isset($m[2]) && preg_match('/^(?:where|on|using|set|inner|left|right|cross|join|natural|straight_join|order|group|having|limit|union|for|force|use|ignore|partition|window|lateral|values|and|or|as|is|not|in|like|between)$/i', $m[2]) !== 1) {
                $names[$m[2]][$table] = $table;
            }
        }
        return array_map('array_values', $names);
    }

    /**
     * The whole `value` of a table: a search in it (like), or SQL written by hand that reads or writes it. The query
     * builder is not looked at but for the search: what it reads is whole, what it writes is split or refused.
     */
    private static function lookAtWhole(string $sql): void
    {
        $dbTable = static::wholeValueOf($sql);
        if ($dbTable === null || !static::askedByAPlugin(!$dbTable['search'])) {
            return;
        }
        $table = $dbTable['write'] ? ValuePath::withTypedColumns($dbTable['table']) : ValuePath::withoutCopy($dbTable['table']);
        if ($table === null) {
            return;
        }
        static::once('seen', function (string $plugin, string $place) use ($table) {
            \Log::warning("[Exment] the plugin $plugin uses the whole JSON value of the table {$table->table_name} in SQL of its own, which does not reach the typed columns ($place)");
            $values = ['plugin' => $plugin, 'table' => strval($table->table_view_name), 'place' => $place];
            static::bell(strval(exmtrans('plugin.value_notice.title', $values)), strval(exmtrans('plugin.value_notice.seen_whole', $values)) . "\n" . strval(exmtrans('plugin.value_notice.todo')));
        });
    }

    /**
     * The value table whose whole `value` a query searches in, reads or writes, or null: none, or it is not sure which
     * table is meant (another table may have a column of that name).
     *
     * @return array{table: string, search: bool, write: bool}|null
     */
    public static function wholeValueOf(string $sql): ?array
    {
        $bare = static::withoutTexts($sql);
        $value = '(?<![\w`.>])(?:`?(\w+)`?\.)?`?(?<!\w)value`?';
        if (preg_match('/^\s*(?:update|insert|replace)\b/i', $bare) === 1) {
            // only the table that is written
            if (preg_match('/^\s*(?:update|insert|replace)\s+(?:(?:low_priority|high_priority|delayed|ignore|into)\s+)*`?(exm__\w+)`?(?:\s+(?:as\s+)?`?(?!set\b|values?\b|select\b)(\w+)`?)?(.*)$/isu', $bare, $m) !== 1) {
                return null;
            }
            $rest = $m[3];
            if (preg_match('/^\s*update\b/i', $bare) !== 1) {
                $names = preg_match('/^\s*\(([^()]*)\)/su', $rest, $list) === 1 ? preg_split('/\s*,\s*/', trim(str_replace('`', '', $list[1]))) : [];
                return in_array('value', (array)$names, true) ? ['table' => $m[1], 'search' => false, 'write' => true] : null;
            }
            $set = preg_match('/\bset\b(.*?)(?:\bwhere\b|$)/isu', $rest, $parts) === 1 ? $parts[1] : '';
            preg_match_all("/$value\\s*=/iu", $set, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($all as $found) {
                $of = $found[1] ?? null;
                if ($of === null ? static::readsOnlyExment($bare) : in_array($of, [$m[1], $m[2]], true)) {
                    return ['table' => $m[1], 'search' => false, 'write' => true];
                }
            }
            return null;
        }
        $search = preg_match_all("/$value\\s+(?:not\\s+)?like\\b/iu", $bare, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) > 0;
        if (!$search) {
            // the columns of the select
            if (preg_match('/^\s*select\b(.*?)\bfrom\b/isu', $bare, $select) !== 1) {
                return null;
            }
            preg_match_all("/$value\\s*(?=,|as\\b|$)/iu", trim($select[1]), $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        }
        foreach ($all as $found) {
            $tables = static::tablesNamed($bare, $found[1] ?? null);
            if (count($tables) > 0) {
                foreach ($tables as $dbTable) {
                    if (ValuePath::withoutCopy($dbTable) === null) {
                        continue 2;
                    }
                }
                return ['table' => $tables[0], 'search' => $search, 'write' => false];
            }
        }
        return null;
    }

    /** SQL without the texts in it: a table or a column named in one is none. */
    private static function withoutTexts(string $sql): string
    {
        return strval(preg_replace('/' . self::TEXT . '/su', "''", $sql) ?? $sql);
    }

    /** Whether every table a query names behind from, join and update is a value table of Exment. */
    private static function readsOnlyExment(string $bare): bool
    {
        // from a, b: not looked into
        if (preg_match('/\b(?:from|update)\s+`?\w+`?(?:\s+(?:as\s+)?`?\w+`?)?\s*,/iu', $bare) === 1) {
            return false;
        }
        preg_match_all('/\b(?:from|join|update)\s+`?(\w+)`?/iu', $bare, $all);
        foreach ($all[1] as $name) {
            if (!str_starts_with($name, 'exm__')) {
                return false;
            }
        }
        return count($all[1]) > 0;
    }

    /**
     * The value tables a name in front of `value` may mean: the table or the alias it is; every table when there is no
     * name, or the one of a subquery, and the query reads only tables of Exment. Empty: another table, or not sure.
     *
     * @return array<int, string>
     */
    private static function tablesNamed(string $bare, ?string $qualifier): array
    {
        $names = static::namesOf($bare);
        if ($qualifier !== null && isset($names[$qualifier])) {
            return count($names[$qualifier]) === 1 ? $names[$qualifier] : [];
        }
        $ofSubquery = $qualifier !== null && preg_match('/\)\s*(?:as\s+)?`?' . preg_quote($qualifier, '/') . '`?(?!\w)/iu', $bare) === 1;
        if (($qualifier !== null && !$ofSubquery) || !static::readsOnlyExment($bare)) {
            return [];
        }
        return array_values(array_unique(array_merge([], ...array_values($names))));
    }

    /**
     * Whether a class of a plugin runs the SQL itself, not Exment called by it.
     *
     * @param bool $byHand only SQL given to the connection (DB::select()), not the one of the query builder
     */
    private static function askedByAPlugin(bool $byHand): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            $class = strval($frame['class'] ?? '');
            if ($byHand && ($class === \Illuminate\Database\Query\Builder::class || is_subclass_of($class, \Illuminate\Database\Query\Builder::class))) {
                return false;
            }
            if ($class === '' || $class === self::class || str_starts_with($class, 'Illuminate\\') || str_starts_with($class, 'Exceedone\\Exment\\Database\\')) {
                continue;
            }
            return str_starts_with($class, 'App\\Plugins\\');
        }
        return false;
    }

    /** One name a query asks `value` for. */
    private static function look(string $sql, ?string $qualifier, string $name): void
    {
        $dbTables = static::tablesNamed(static::withoutTexts($sql), $qualifier);
        $typed = null;
        $certain = count($dbTables) > 0;
        $first = null;
        foreach ($dbTables as $dbTable) {
            $table = ValuePath::withoutCopy($dbTable);
            // a write Exment splits itself takes an old key out of the JSON
            if ($table !== null && StorageBulkWrite::isRunning($table)) {
                return;
            }
            if ($table === null) {
                // the JSON of this table may be the one that is asked
                $certain = false;
                continue;
            }
            $first ??= $table;
            if (StorageBulkWrite::typedColumn($table, $name) !== null) {
                $typed ??= $table;
            } elseif (in_array($name, array_map('strval', $table->custom_columns_cache->pluck('column_name')->all()), true)) {
                // a column that stays in the JSON here
                $certain = false;
            }
        }
        if ($typed !== null) {
            $certain ? static::tell($typed, $name) : static::log($typed, $name, 'which it may keep in a typed column only (the query reads several tables)');
        } elseif ($first !== null && $certain) {
            // it may be a key of the plugin itself
            static::log($first, $name, 'which is no column of it');
        }
    }

    /** A plugin read or wrote a single-valued column of a table around Exment: the log and the bell, once a day. */
    public static function tell(CustomTable $table, string $column): void
    {
        static::once('seen', function (string $plugin, string $place) use ($table, $column) {
            \Log::warning("[Exment] the plugin $plugin asks the JSON of the table {$table->table_name} for the column $column, which that table keeps in a typed column only ($place)");
            $values = ['plugin' => $plugin, 'table' => strval($table->table_view_name), 'column' => $column, 'place' => $place];
            static::bell(strval(exmtrans('plugin.value_notice.title', $values)), strval(exmtrans('plugin.value_notice.seen', $values)) . "\n" . strval(exmtrans('plugin.value_notice.todo')));
        });
    }

    /** What is not sure to be a fault: only the log. */
    private static function log(CustomTable $table, string $name, string $what): void
    {
        static::once('unknown', function (string $plugin, string $place) use ($table, $name, $what) {
            \Log::info("[Exment] the plugin $plugin asks the JSON of the table {$table->table_name} for \"$name\", $what ($place)");
        });
    }

    /**
     * Tell of the plugin whose code runs now, once a day (nothing when it is not a plugin). While a transaction of the
     * plugin runs, only this process remembers it: the cache may be a table of the same database, and a row of it written
     * there would stay locked until the plugin is done. The cache and the notice are written after the commit; after a
     * rollback nothing is, and the next time is told.
     *
     * @param \Closure(string, string): void $tell given the plugin and its file and line
     */
    private static function once(string $kind, \Closure $tell): void
    {
        $plugin = NewTableStorage::callingPluginNamespace();
        $mark = $kind . '_' . $plugin . '_' . date('Ymd');
        if ($plugin === null || isset(self::$told[$mark])) {
            return;
        }
        self::$told[$mark] = true;
        $place = '';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 64) as $frame) {
            if (str_starts_with(strval($frame['class'] ?? ''), 'App\\Plugins\\')) {
                break;
            }
            $place = isset($frame['file']) ? basename($frame['file']) . ':' . ($frame['line'] ?? 0) : $place;
        }
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(function () use ($mark) {
                unset(self::$told[$mark]);
            });
        }
        DB::afterCommit(function () use ($mark, $plugin, $place, $tell) {
            try {
                if (Cache::add(self::CACHE_KEY . $mark, 1, 86400)) {
                    $tell($plugin, $place);
                }
            } catch (\Throwable $ex) {
                \Log::warning('[Exment] the notice of the plugin ' . $plugin . ': ' . $ex->getMessage());
            }
        });
    }

    private static function bell(string $subject, string $body): void
    {
        self::$telling = true;
        try {
            foreach (AdminNotices::administrators() as $user) {
                $navbar = new NotifyNavbar();
                $navbar->fill([
                    'notify_id' => 0,
                    'target_user_id' => $user->id,
                    'notify_subject' => mb_substr($subject, 0, 200),
                    'notify_body' => mb_substr($body, 0, 2000),
                    'trigger_user_id' => null,
                ]);
                $navbar->save();
            }
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the notice to the administrators: ' . $ex->getMessage());
        } finally {
            self::$telling = false;
        }
    }

    /** The tests: forget what this process told. */
    public static function forget(): void
    {
        self::$told = [];
    }
}
