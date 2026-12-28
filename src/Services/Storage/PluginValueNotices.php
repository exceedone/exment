<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Illuminate\Support\Facades\Storage;

/**
 * Tells the administrators of a plugin that reads or writes the values of a table around Exment, in a way that finds
 * nothing on a table whose JSON `value` keeps no copy of the single-valued columns: SQL written by hand
 * (whereRaw('json_extract(value, ...)'), DB::select('select value ...'), DB::update('update ... set value = ?')), a search
 * in the whole JSON (`where('value', 'like', ...)`), a write with an SQL expression. (`where('value->code', ...)` of the
 * query builder is translated, and so is increment('value->count'): ValuePath; a `value` read with DB::table() is whole: WholeValueRead.)
 *
 * The files of the plugin are read, nothing of it runs:
 *  - when a plugin is installed or updated, and when its settings are saved while it uses a table without the copy: one
 *    warning on the page and in the log, with the files and lines found, and the tables without the copy it uses;
 *  - at the end of exment:update, for the plugins the site has: the lines of the command, and the log.
 *
 * Only a line that was found makes the warning. Files that were not read make a notice of their own, which says that it
 * cannot be told. A plugin whose config.json does not say "storage_physical_only_ready": true, and nothing else, is not told
 * of: most plugins read the values through the model and work as they are. One that says it is ready is not looked at.
 *
 * A write into `value` is found over several lines too (PluginSqlWrites). Not found: a read over several lines when no line has
 * both, SQL made of variables, `select *` and json_decode().
 * Told with a sentence of its own: getIndexColumnName() in a query (indexColumns()).
 * It never stops anything, and no failure of it reaches the caller. Nothing is told while no table of the site can be in
 * typed columns (ConversionSwitch::pageReachable).
 */
final class PluginValueNotices
{
    /** The files and lines a warning names. */
    public const MAX_PLACES = 10;
    private const MAX_FILES = 3000;
    /** A larger file is not split into tokens: PHP needs about 90 times its size for it, and no memory left cannot be caught. */
    public const MAX_BYTES = 262144;
    /** A larger file is not read at all. */
    public const MAX_READ = 4194304;
    /** exment:update: the seconds for the plugins of the site together. */
    private const SECONDS = 20.0;
    /** A page that waits for the answer: the seconds for one plugin. */
    private const SECONDS_ON_A_PAGE = 10.0;

    /** SQL functions on a JSON column (json_encode and json_decode are PHP) and the path operators. */
    private const SQL = '/\bjson_(?:extract|unquote|value|query|contains|contains_path|search|length|keys|set|remove|replace|insert|type|overlaps)\s*\(|->>?\s*\\\\?[\'"]\s*\$/i';
    /** What the builder cannot write to a typed column (increment() and decrement() of a number are written there). */
    private const WRITE = '/->(?:upsert|insertUsing|insertOrIgnoreUsing)\s*\(.*[\'"]value[\'"]|[\'"]value->[^\'"]+[\'"]\s*=>\s*(?:\\\\?DB::raw|new\s+[\w\\\\]*Expression)\s*\(/';

    /** The whole JSON in SQL written by hand: a search in it, a read or a write of it. */
    private const WHOLE = '/where\w*\s*\(\s*[\'"][\w.]*(?<!\w)value[\'"]\s*,\s*[\'"](?:not\s+)?like\b|\bDB::(?:connection\([^)]*\)->)?(?:select|selectOne|scalar|update|insert|statement|affectingStatement|unprepared)\s*\([^;]*(?<![\w>$])value\b|(?<![\w>$])value`?\s+(?:not\s+)?like\b/i';

    // ------------------------------------------------------------------ the code of a plugin

    /**
     * The places in the PHP files of a folder that read or write `value` around Exment.
     *
     * @param float|null $until the time (microtime) to stop at, null: none
     * @param array<string, string> $unread the files that were not looked at, and why: size, count, link (not followed), file (not
     *        readable), search (it ended without an answer), time
     * @return array<int, string> "file:line", in the order of the files
     */
    public static function scan(string $folder, ?float $until = null, array &$unread = []): array
    {
        $found = [];
        $files = 0;
        $unread = [];
        if (!is_dir($folder)) {
            return [];
        }
        $paths = [];
        foreach (static::filesIn($folder, $unread) as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }
            $why = $file->getSize() > self::MAX_READ ? 'size' : (++$files > self::MAX_FILES ? 'count' : null);
            if ($why === null) {
                $paths[] = $file->getPathname();
            } else {
                $unread[static::nameIn($folder, $file->getPathname())] = $why;
            }
        }
        sort($paths);
        foreach ($paths as $path) {
            $name = static::nameIn($folder, $path);
            if ($until !== null && microtime(true) > $until) {
                $unread[$name] = 'time';
                continue;
            }
            $source = @file_get_contents($path);
            if ($source === false) {
                $unread[$name] = 'file';
                continue;
            }
            try {
                foreach (static::linesOf($source) as $line) {
                    $found[] = $name . ':' . $line;
                }
            } catch (\RuntimeException $ex) {
                $unread[$name] = 'search';
            }
        }
        if (count($unread) > 0) {
            \Log::info('[Exment] the check of the plugin files in ' . basename($folder) . ': ' . count($unread) . ' files were not read: '
                . implode(', ', array_map(fn (string $name) => "$name ({$unread[$name]})", array_slice(array_keys($unread), 0, self::MAX_PLACES))));
        }
        return $found;
    }

    /**
     * The files of a plugin but the ones Exment does not run: its libraries (vendor, node_modules), and its tests and tools at
     * the top (src/Tools is code like any other).
     *
     * @param array<string, string> $unread gets the links, which are not followed, and the folders that cannot be read
     * @param array<int, string> $without more folders to leave out, by their path in lower case
     * @return \Iterator<\SplFileInfo>
     */
    public static function filesIn(string $folder, array &$unread, array $without = []): \Iterator
    {
        $without = array_merge(['tests', 'tools'], $without);
        $wanted = new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), function (\SplFileInfo $file) use ($folder, $without, &$unread): bool {
            $name = static::nameIn($folder, $file->getPathname());
            if ($file->isDir() && (in_array(strtolower($file->getFilename()), ['vendor', 'node_modules', '.git'], true) || in_array(strtolower($name), $without, true))) {
                return false;
            }
            if ($file->isLink()) {
                if ($file->isDir() || preg_match('#\.php$|^templates/(?:.+/)?config\.json$#iu', $name) === 1) {
                    $unread[$name] = 'link';
                }
                return false;
            }
            if ($file->isDir() && !$file->isReadable()) {
                $unread[$name] = 'file';
                return false;
            }
            return true;
        });
        return new \RecursiveIteratorIterator($wanted);
    }

    public static function nameIn(string $folder, string $path): string
    {
        return ltrim(str_replace('\\', '/', substr($path, strlen($folder))), '/');
    }

    /**
     * The lines of a PHP source that read or write `value` around Exment (comments are left out; of a large source only the
     * lines that begin as one).
     *
     * @return array<int, int>
     * @throws \RuntimeException the search failed
     */
    public static function linesOf(string $source): array
    {
        // splitting a source costs time and memory: only one that has such a line, in a comment or not
        $lines = static::linesIn($source);
        if (count($lines) === 0) {
            return [];
        }
        if (strlen($source) > self::MAX_BYTES) {
            $all = explode("\n", $source);
            return array_values(array_filter($lines, fn (int $line) => preg_match('~^\s*(?://|\#|/?\*)~', $all[$line - 1]) !== 1));
        }
        $code = '';
        foreach (@token_get_all($source) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $code .= is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($text, "\n")) : $text;
        }
        return static::linesIn($code);
    }

    /**
     * @return array<int, int> the numbers of the lines
     * @throws \RuntimeException a search ended without an answer (a very long line)
     */
    private static function linesIn(string $code): array
    {
        $lines = [];
        foreach (explode("\n", $code) as $i => $line) {
            if (!str_contains($line, 'value')) {
                continue;
            }
            $has = function (string $pattern) use ($line): bool {
                $answer = preg_match($pattern, $line);
                return $answer === false ? throw new \RuntimeException(preg_last_error_msg()) : $answer === 1;
            };
            if (($has(self::SQL) && $has('/\bvalue\b(?!\s*=>)/')) || $has(self::WHOLE) || $has(self::WRITE)) {
                $lines[] = $i + 1;
            }
        }
        return $lines;
    }

    /**
     * What is told of a plugin, the title in the first line: null when there is nothing to tell (it says it is ready, or no
     * line was found and every file was read).
     *
     * @param array<int, string> $places scan()
     * @param array<string, string> $unread scan(): the files that were not looked at
     * @param array<int, string> $index indexColumns()
     */
    public static function textOf(Plugin $plugin, array $places, array $unread = [], array $index = []): ?string
    {
        if (PhysicalOnlyPlugins::isReady((array)($plugin->options ?? [])) || (count($places) === 0 && count($unread) === 0 && count($index) === 0)) {
            return null;
        }
        $listed = fn (array $names): string => implode(', ', array_slice($names, 0, self::MAX_PLACES)) . (count($names) > self::MAX_PLACES ? ', …' : '');
        $name = strval($plugin->plugin_view_name ?: $plugin->plugin_name);
        $texts = [];
        if (count($places) + count($index) > 0) {
            $texts[] = exmtrans('plugin.value_notice.title', ['plugin' => $name]);
            if (count($places) > 0) {
                $texts[] = exmtrans('plugin.value_notice.code', ['places' => $listed($places)]);
                $texts[] = exmtrans('plugin.value_notice.todo');
            }
            if (count($index) > 0) {
                $texts[] = exmtrans('plugin.value_notice.index_column', ['places' => $listed($index)]);
            }
            $tables = static::tablesOf($plugin);
            if (count($tables) > 0) {
                $texts[] = exmtrans('plugin.value_notice.tables', ['tables' => implode(', ', $tables)]);
            }
        } else {
            $texts[] = exmtrans('plugin.value_notice.title_unread', ['plugin' => $name]);
        }
        if (count($unread) > 0) {
            $texts[] = exmtrans('plugin.value_notice.unread', ['files' => $listed(array_keys($unread))]);
        }
        return implode("\n", array_map('strval', $texts));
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
     * Tell on the page what textOf() says of a plugin (and keep it in the log).
     *
     * @param string|null $folder the files of the plugin to look at; null: its files on this server, when it uses a table
     *        without the copy (its settings were saved)
     */
    public static function warn(Plugin $plugin, ?string $folder): void
    {
        try {
            if (!ConversionSwitch::pageReachable(ConversionSwitch::availability()) || ($folder === null && count(static::tablesOf($plugin)) === 0)) {
                return;
            }
            $unread = [];
            $folder = $folder ?? Storage::disk(Define::DISKNAME_PLUGIN_LOCAL)->path($plugin->getPath());
            $until = microtime(true) + self::SECONDS_ON_A_PAGE;
            $places = static::places($folder, $until, $unread);
            $index = static::indexColumns($folder, $until);
            $text = static::textOf($plugin, $places, $unread, $index);
            $places = array_merge($places, $index);
            if ($text === null) {
                return;
            }
            static::log($text, $places);
            if (!app()->runningInConsole() || app()->runningUnitTests()) {
                [$title, $lines] = explode("\n", $text, 2);
                $message = admin_html_message(implode('<br />', array_map('esc_html', explode("\n", $lines))));
                count($places) > 0 ? admin_warning($title, $message) : admin_info($title, $message);
            }
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the check of the plugin ' . strval($plugin->plugin_name) . ' did not run: ' . $ex->getMessage());
        }
    }

    /**
     * The places that ask for the name of the index column of a column (getIndexColumnName()). It is made from the JSON: on a
     * table without the copy it may be empty in every record, or not there. getQueryKey() is the key on every table, also in 7.3.
     *
     * @param float|null $until the time (microtime) to stop at, null: none (the files after it are told by places())
     * @return array<int, string> "file:line", in the order of the files
     */
    public static function indexColumns(string $folder, ?float $until = null): array
    {
        $found = [];
        $unread = []; // told by places()
        foreach (is_dir($folder) ? static::filesIn($folder, $unread) : [] as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || $file->getSize() > self::MAX_BYTES || ($until !== null && microtime(true) > $until)) {
                continue;
            }
            $source = strval(@file_get_contents($file->getPathname()));
            if (stripos($source, 'getIndexColumnName') === false) {
                continue;
            }
            $before = null;
            foreach (@token_get_all($source) as $token) {
                // a call: not a comment, a text or a function of this name
                if (is_array($token) && $token[0] === T_STRING && strcasecmp($token[1], 'getIndexColumnName') === 0 && in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                    $found[] = static::nameIn($folder, $file->getPathname()) . ':' . $token[2];
                }
                $before = is_array($token) ? ($token[0] === T_WHITESPACE ? $before : $token[0]) : null;
            }
        }
        natcasesort($found);
        return array_values(array_unique($found));
    }

    /**
     * scan() without the lines about tables of the plugin itself, and the SQL writes over several lines (PluginSqlWrites).
     *
     * @param float|null $until the time (microtime) to stop at, null: none
     * @param array<string, string> $unread the files that were not looked at, and why
     * @return array<int, string> "file:line", in the order of the files
     */
    public static function places(string $folder, ?float $until = null, array &$unread = []): array
    {
        $places = [];
        $other = [];
        foreach (static::scan($folder, $until, $unread) as $place) {
            [$name, $line] = [substr($place, 0, intval(strrpos($place, ':'))), intval(substr($place, intval(strrpos($place, ':')) + 1))];
            if (!isset($other[$name])) {
                $source = strval(@file_get_contents($folder . '/' . $name));
                // the tables of the plugin itself; a large file is not split into tokens
                $other[$name] = strlen($source) > self::MAX_BYTES ? [] : PluginSqlWrites::ofOtherTables($source);
            }
            if (!in_array($line, $other[$name], true)) {
                $places[] = $place;
            }
        }
        $places = array_unique(array_merge($places, PluginSqlWrites::in($folder, $until, $unread)));
        natcasesort($places);
        return array_values($places);
    }

    /**
     * A warning when lines were found, else (files that were not read) an information.
     *
     * @param array<int, string> $places
     */
    private static function log(string $text, array $places): void
    {
        \Log::log(count($places) > 0 ? 'warning' : 'info', '[Exment] ' . $text);
    }

    /**
     * The active plugins of the site, for the end of exment:update: a text for each that has something to tell (kept in the
     * log too). Only the files on this server are read; a plugin that has none here (a cloud disk) is left out.
     *
     * @return array<int, string>
     */
    public static function ofTheSite(float $seconds = self::SECONDS): array
    {
        if (!ConversionSwitch::pageReachable(ConversionSwitch::availability())) {
            return [];
        }
        $until = microtime(true) + $seconds;
        $texts = [];
        $disk = Storage::disk(Define::DISKNAME_PLUGIN_LOCAL);
        foreach (Plugin::query()->where('active_flg', 1)->orderBy('plugin_name')->get() as $plugin) {
            try {
                if (microtime(true) > $until) {
                    \Log::info('[Exment] not every plugin was looked at for SQL of its own on the values: ' . strval($plugin->plugin_name) . ' and the ones after it');
                    break;
                }
                if (PhysicalOnlyPlugins::isReady((array)($plugin->options ?? []))) {
                    continue;
                }
                $unread = [];
                $places = static::places($disk->path($plugin->getPath()), $until, $unread);
                $index = static::indexColumns($disk->path($plugin->getPath()), $until);
                $text = static::textOf($plugin, $places, $unread, $index);
                if ($text !== null) {
                    static::log($text, array_merge($places, $index));
                    $texts[] = $text;
                }
            } catch (\Throwable $ex) {
                \Log::warning('[Exment] the check of the plugin ' . strval($plugin->plugin_name) . ' did not run: ' . $ex->getMessage());
            }
        }
        return $texts;
    }
}
