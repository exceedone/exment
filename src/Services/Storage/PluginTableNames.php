<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Illuminate\Support\Facades\Storage;

/**
 * Which tables a plugin uses, as its own files say it. The record of the plugin that created a table
 * (PluginTableStorage::CREATOR_OPTION) is written from 8.0 on: the tables of a plugin on a site from 7.3 have none, and
 * nothing would tell that a plugin works on them.
 *
 * Read, never run:
 *  - the templates of the plugin (templates/.../config.json): the tables with the names in them are its tables;
 *  - the names written in its PHP files ('sd_ticket'), and the tables its settings name: it uses them, as far as can be
 *    seen. A setup may put letters in front of the names (ab_pm_issue): the end of the name of a table counts, for a
 *    name of a template and for one of several words;
 *  - no file on this server, a file that was not read (its size, a failure), or SQL of its own on the values and not one
 *    table of the site named: it cannot be said.
 *
 * Kept for the process. A failure to read is "it cannot be said", never "it uses none".
 */
final class PluginTableNames
{
    private const MAX_FILES = 3000;

    /** @var array<string, array{read: bool, unread: array<string, string>, templates: array<string, string>, names: array<string, string>, keys: array<string, string>, sql: bool}> by the plugin and when it was changed */
    private static $kept = [];

    /**
     * The template of the plugin that has the table ("templates/a/config.json"), or null. Also null when the plugin was set up
     * with letters in front of the names: a table "project" is somebody else's when the settings name "ab_project".
     */
    public static function template(Plugin $plugin, CustomTable $table): ?string
    {
        $name = strval($table->table_name);
        $place = static::files($plugin)['templates'][$name] ?? null;
        if ($place === null) {
            return null;
        }
        $chosen = [];
        $options = [(array)($plugin->custom_options ?? []), (array)($plugin->options ?? [])];
        array_walk_recursive($options, function ($value) use (&$chosen) {
            $chosen[] = is_scalar($value) ? strval($value) : '';
        });
        $longer = array_filter($chosen, fn (string $value) => strlen($value) > strlen($name) && str_ends_with($value, $name) && CustomTable::getEloquent($value) instanceof CustomTable);
        return count($longer) > 0 && !in_array($name, $chosen, true) ? null : $place;
    }

    /** The place a plugin names the table: a file, or "options" (its settings). Null: it does not. */
    public static function place(Plugin $plugin, CustomTable $table): ?string
    {
        if (static::inOptions((array)($plugin->custom_options ?? []), $table) || static::inOptions((array)($plugin->options ?? []), $table)) {
            return 'options';
        }
        $name = strval($table->table_name);
        $of = static::files($plugin);
        return static::ofName($name, $of['templates'], true) ?? static::ofName($name, $of['names'], false)
            // 'customer' => '...' is most often a word of a text; 'sd_ticket' => is a table
            ?? (str_contains($name, '_') ? $of['keys'][$name] ?? null : null);
    }

    /** Whether nothing can be said about the tables of the plugin. */
    public static function unknown(Plugin $plugin): bool
    {
        $of = static::files($plugin);
        if (!$of['read']) {
            return true;
        }
        if (!$of['sql']) {
            return false;
        }
        foreach (CustomTable::allRecordsCache() as $table) {
            if (static::place($plugin, $table) !== null) {
                return false;
            }
        }
        return true;
    }

    /** The words for the files of a plugin that were not read, with why ("Data.php: larger than 4 MB"); null: every one was. */
    public static function unread(Plugin $plugin): ?string
    {
        $of = static::files($plugin);
        if ($of['read']) {
            return null;
        }
        if (count($of['unread']) === 0) {
            return strval(exmtrans('storage_conversion.plugin_unread.none'));
        }
        $texts = [];
        foreach (array_slice($of['unread'], 0, 3, true) as $name => $why) {
            $texts[] = $name . ': ' . strval(exmtrans('storage_conversion.plugin_unread.' . $why, ['mb' => PluginValueNotices::MAX_READ / 1048576, 'count' => self::MAX_FILES]));
        }
        return implode('; ', $texts) . (count($of['unread']) > 3 ? '; …' : '');
    }

    /** The tests, and after a plugin was changed in this process. */
    public static function forget(): void
    {
        self::$kept = [];
    }

    /**
     * @param array<string, string> $places the file by the name
     * @param bool $every the end of the name counts for every name, not only for one of several words
     */
    private static function ofName(string $name, array $places, bool $every): ?string
    {
        if (isset($places[$name])) {
            return $places[$name];
        }
        for ($i = 1; $i < strlen($name) - 3; $i++) {
            $end = substr($name, $i);
            if (isset($places[$end]) && ($every || str_contains($end, '_'))) {
                return $places[$end];
            }
        }
        return null;
    }

    /** @param array<mixed> $options */
    private static function inOptions(array $options, CustomTable $table): bool
    {
        foreach ($options as $key => $value) {
            if (is_array($value) ? static::inOptions($value, $table) : (strval($value) === strval($table->table_name)
                || (is_string($key) && stripos($key, 'table') !== false && strval($value) === strval($table->id)))) {
                return true;
            }
        }
        return false;
    }

    /** @return array{read: bool, unread: array<string, string>, templates: array<string, string>, names: array<string, string>, keys: array<string, string>, sql: bool} */
    private static function files(Plugin $plugin): array
    {
        $id = strval($plugin->uuid) . ' ' . strval($plugin->plugin_name) . ' ' . strval($plugin->updated_at);
        if (isset(self::$kept[$id])) {
            return self::$kept[$id];
        }
        $of = ['read' => false, 'unread' => [], 'templates' => [], 'names' => [], 'keys' => [], 'sql' => false];
        try {
            $folder = Storage::disk(Define::DISKNAME_PLUGIN_LOCAL)->path($plugin->getPath());
            $of = is_dir($folder) ? static::read($folder) : $of;
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the files of the plugin ' . strval($plugin->plugin_name) . ' could not be read: ' . $ex->getMessage());
        }
        return self::$kept[$id] = $of;
    }

    /** @return array{read: bool, unread: array<string, string>, templates: array<string, string>, names: array<string, string>, keys: array<string, string>, sql: bool} */
    public static function read(string $folder): array
    {
        $of = ['read' => true, 'unread' => [], 'templates' => [], 'names' => [], 'keys' => [], 'sql' => false];
        $files = 0;
        $wanted = new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), function ($file) {
            return !$file->isLink() && !($file->isDir() && in_array(strtolower($file->getFilename()), ['vendor', 'node_modules', 'tests', 'tools', 'lang', '.git'], true));
        });
        foreach (new \RecursiveIteratorIterator($wanted) as $file) {
            $name = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($folder))), '/');
            $template = preg_match('#^templates/(?:.+/)?config\.json$#iu', $name) === 1;
            if (!$file->isFile() || (!$template && strtolower($file->getExtension()) !== 'php')) {
                continue;
            }
            // not every file was looked at: it cannot be said that the plugin uses none
            $why = $file->getSize() > PluginValueNotices::MAX_READ ? 'size' : (++$files > self::MAX_FILES ? 'count' : null);
            $text = $why === null ? @file_get_contents($file->getPathname()) : false;
            if (!is_string($text)) {
                $of['unread'][$name] = $why ?? 'file';
                continue;
            }
            if ($template) {
                $json = json_decode($text, true);
                if (!is_array($json)) {
                    $of['unread'][$name] = 'json';
                }
                foreach (is_array($json) ? (array)($json['custom_tables'] ?? []) : [] as $table) {
                    if (is_array($table) && is_string($table['table_name'] ?? null) && $table['table_name'] !== '') {
                        $of['templates'][$table['table_name']] ??= $name;
                    }
                }
                continue;
            }
            if (preg_match_all('/([\'"])([A-Za-z][A-Za-z0-9_-]{1,63})\1(\s*=>)?/', $text, $all, PREG_SET_ORDER) === false) {
                $of['unread'][$name] = 'search';
                continue;
            }
            foreach ($all as $m) {
                $of[isset($m[3]) ? 'keys' : 'names'][$m[2]] ??= $name;
            }
        }
        $unread = [];
        $of['sql'] = count(PluginValueNotices::scan($folder, null, $unread)) > 0;
        $of['unread'] += $unread;
        $of['read'] = count($of['unread']) === 0;
        return $of;
    }
}
