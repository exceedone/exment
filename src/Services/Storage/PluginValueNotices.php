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
 * (whereRaw('json_extract(value, ...)')), the JSON of a row decoded by the plugin itself, an upsert of the whole JSON.
 * (`where('value->code', ...)` of the query builder is translated: ValuePath.) Without it, the plugin shows an empty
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
    /** The JSON of a row decoded by the plugin: json_decode($row->value), json_decode($row['value']). */
    private const DECODE = '/\bjson_decode\s*\(\s*(?:strval\s*\(\s*|\(string\)\s*)?\$\w+(?:->\w+|\[[^\]]*\]|\?->\w+)*(?:\??->(?:value|getRawOriginal\(\s*[\'"]value[\'"]\s*\))|\[\s*[\'"]value[\'"]\s*\])\s*[,)]/';
    /** What the builder cannot write to a typed column. */
    private const WRITE = '/->(?:increment|decrement)\s*\(\s*[\'"][\w.]*value->|->upsert\s*\(.*[\'"]value[\'"]|[\'"]value->[^\'"]+[\'"]\s*=>\s*(?:\\\\?DB::raw|new\s+[\w\\\\]*Expression)\s*\(/';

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
            if ($sql || preg_match(self::DECODE, $line) === 1 || preg_match(self::WRITE, $line) === 1) {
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
    /** @var array<string, bool> what this process told already */
    private static $told = [];

    /**
     * Look at SQL that is about to run: a plugin asking the JSON of a table without the copy for a value that is not
     * there. Every query comes here: only a text search for almost all of them.
     */
    public static function watch(string $sql): void
    {
        if (!str_contains($sql, 'exm__') || (stripos($sql, 'json_') === false && !str_contains($sql, '->')) || self::$telling) {
            return;
        }
        try {
            // `value`, '$.code' or value->'$.code' (what ValuePath writes names value_original)
            if (preg_match_all('/\bvalue`?\s*(?:,|->>?)\s*\\\\?[\'"]\$\.\\\\?"?([^"\'\\\\.\[\]]+)/iu', $sql, $names) < 1 || preg_match_all('/\bexm__\w+/', $sql, $tables) < 1) {
                return;
            }
            foreach (array_unique($tables[0]) as $dbTable) {
                $table = ValuePath::withoutCopy($dbTable);
                // a write Exment splits itself takes an old key out of the JSON
                if ($table === null || StorageBulkWrite::isRunning($table)) {
                    continue;
                }
                foreach (array_unique($names[1]) as $name) {
                    if (StorageBulkWrite::typedColumn($table, $name) !== null) {
                        static::tell($table, $name);
                    } elseif (!isset(array_flip(array_map('strval', $table->custom_columns_cache->pluck('column_name')->all()))[$name])) {
                        static::log($table, $name);
                    }
                }
            }
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the check of a query of a plugin did not run: ' . $ex->getMessage());
        }
    }

    /** A plugin read or wrote a single-valued column of a table around Exment: the log and the bell, once a day. */
    public static function tell(CustomTable $table, string $column): void
    {
        $caller = static::caller('seen');
        if ($caller === null) {
            return;
        }
        [$name, $place] = $caller;
        $values = ['plugin' => $name, 'table' => strval($table->table_view_name), 'column' => $column, 'place' => $place];
        \Log::warning("[Exment] the plugin $name asks the JSON of the table {$table->table_name} for the column $column, which that table keeps in a typed column only ($place)");
        // not taken back with the work of the plugin, and not written into it
        DB::afterCommit(function () use ($values) {
            static::bell(strval(exmtrans('plugin.value_notice.title', $values)), strval(exmtrans('plugin.value_notice.seen', $values)) . "\n" . strval(exmtrans('plugin.value_notice.todo')));
        });
    }

    /** A name that is no column of the table: it may be a key of the plugin itself, so only the log. */
    private static function log(CustomTable $table, string $key): void
    {
        $caller = static::caller('unknown');
        if ($caller !== null) {
            \Log::info("[Exment] the plugin {$caller[0]} asks the JSON of the table {$table->table_name} for \"$key\", which is no column of it ({$caller[1]})");
        }
    }

    /**
     * The plugin whose code runs now and its file and line: null when it is not a plugin, or it was told of today.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function caller(string $kind): ?array
    {
        $namespace = NewTableStorage::callingPluginNamespace();
        if ($namespace === null || isset(self::$told["$kind $namespace"])) {
            return null;
        }
        self::$told["$kind $namespace"] = true;
        if (!Cache::add(self::CACHE_KEY . $kind . '_' . $namespace, 1, 86400)) {
            return null;
        }
        $at = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 64) as $frame) {
            if (str_starts_with(strval($frame['class'] ?? ''), 'App\\Plugins\\')) {
                break;
            }
            $at = isset($frame['file']) ? basename($frame['file']) . ':' . ($frame['line'] ?? 0) : $at;
        }
        return [$namespace, strval($at)];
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
