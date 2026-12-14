<?php

namespace Exceedone\Exment\Services\TemplateImportExport;

use Composer\Semver\Comparator;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Exceedone\Exment\Services\PluginDistribution\BundledPlugins;
use Exceedone\Exment\Services\PluginDistribution\ReleaseVerifier;
use Exceedone\Exment\Services\ZipService;
use ExmentAdminCore\Admin\Auth\Database\OperationLog as OperationLogModel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * The plugins a template carries (feature "template_plugins", off at first).
 *
 * A business app moved to another site with a template needs its plugins too
 * (an event plugin that sets the status of the parent row ...). The export puts
 * them into the template zip:
 *
 * - plugins/<PluginName>/...  the files of the plugin, as in its own zip (config.json and the rest)
 * - plugins/<PluginName>.release.zip and .release.json: an official plugin as it was
 *   released and signed (ReleaseVerifier), when the site has that release
 *
 * and lists them in config.json: "plugins": [{"name", "version", "uuid", "signed"}].
 *
 * A plugin is PHP that runs on the site, so the import installs one only when the
 * feature is on, plugin uploads are allowed on the site (exment.plugin_upload_enabled,
 * off on a shared site), and a system administrator saw the list of the plugins and
 * chose "install the plugins too" (the console: --with-plugins). A signed release
 * (signed by a trusted key, checked here, not trusted from config.json) is not
 * installed without that choice either: a template uploaded from another page (the
 * initial setup ...) installs no plugin. Every plugin goes through the same code as an
 * uploaded plugin (PluginInstaller::uploadPlugin, BundledPlugins::installUploaded for
 * the signed ones), with the same checks. An installed plugin is never replaced by
 * the same or an older version. The plugins left out are told, with why.
 */
class TemplatePlugins
{
    public const FEATURE = 'template_plugins';

    /** The key of config.json of the template. */
    public const CONFIG_KEY = 'plugins';

    /** The folder of the plugins in the template zip. */
    public const DIR = 'plugins';

    public const RELEASE_ZIP = '.release.zip';
    public const RELEASE_JSON = '.release.json';

    /** The reasons a plugin is not installed (template.plugin_reasons.<reason>). */
    public const REASON_FEATURE_OFF = 'feature_off';
    public const REASON_NOT_SIGNED = 'not_signed';
    public const REASON_NOT_CHOSEN = 'not_chosen';
    public const REASON_NOT_ADMIN = 'not_admin';
    public const REASON_UPLOAD_DISABLED = 'upload_disabled';
    public const REASON_NOT_NEWER = 'not_newer';
    public const REASON_SAME_NAME = 'same_name';
    public const REASON_UPDATES_OFF = 'updates_off';
    public const REASON_TOO_LARGE = 'too_large';
    public const REASON_INVALID = 'invalid';
    public const REASON_ERROR = 'error';

    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE);
    }

    // export ------------------------------------------------------------------

    /**
     * The plugins that may be chosen on the export page: [id => name (version)], the name in the
     * language of the user (the export page has the names as stored, NameLocales::OFF_PATHS: the
     * plugin is chosen by its id, the name is a label only).
     *
     * @return array<int|string, string>
     */
    public static function options(): array
    {
        return Plugin::query()->get()->mapWithKeys(function ($plugin) {
            return [$plugin->id => $plugin->viewNameIn() . ' (' . $plugin->plugin_name . ' ' . $plugin->version . ')'];
        })->sort(function ($a, $b) {
            return strnatcasecmp(strval($a), strval($b));
        })->toArray();
    }

    /**
     * The plugins carried when none is chosen: those whose target tables are among the
     * tables exported (none given: all the tables).
     *
     * @param array<int, string> $tableNames
     * @return array<int, int>
     */
    public static function defaultIds(array $tableNames): array
    {
        return Plugin::query()->get()->filter(function ($plugin) use ($tableNames) {
            $targets = array_filter((array)array_get($plugin, 'options.target_tables', []));
            if (count($targets) === 0) {
                return false;
            }
            return count($tableNames) === 0 || count(array_intersect($targets, $tableNames)) > 0;
        })->map(function ($plugin) {
            return intval($plugin->id);
        })->values()->toArray();
    }

    /**
     * Put the plugins into the template zip; the list for config.json.
     *
     * @param array<int, int|string> $pluginIds
     * @return array<int, array{name: string, version: string, uuid: string, signed: bool}>
     */
    public static function export(ZipArchive $zip, array $pluginIds): array
    {
        $list = [];
        $ids = array_values(array_unique(array_map('intval', array_filter($pluginIds, function ($id) {
            return is_numeric($id);
        }))));
        foreach (Plugin::query()->whereIn('id', $ids)->orderBy('id')->get() as $plugin) {
            $name = strval($plugin->getPath());
            if (!static::validName($name)) {
                continue;
            }
            $entry = [
                'name' => $name,
                'version' => strval($plugin->version),
                'uuid' => strval($plugin->uuid),
                'signed' => false,
            ];

            // an official plugin as it was released and signed, when the site has that release
            $release = static::releaseOfInstalled($plugin);
            if (isset($release)) {
                $zip->addFromString(static::DIR . '/' . $name . static::RELEASE_ZIP, $release['zip']);
                $zip->addFromString(static::DIR . '/' . $name . static::RELEASE_JSON, $release['json']);
                $entry['signed'] = true;
                $list[] = $entry;
                continue;
            }

            try {
                $dir = $plugin->getLocalFullPath();
            } catch (\Throwable $e) {
                \Log::warning('[Exment] template export: the files of the plugin ' . $plugin->plugin_name . ' are not found: ' . $e->getMessage());
                continue;
            }
            if (!File::isDirectory($dir)) {
                continue;
            }
            foreach (File::allFiles($dir, true) as $file) {
                $relative = str_replace('\\', '/', $file->getRelativePathname());
                if ($relative === '' || ZipService::isUnsafeZipEntryName($relative)) {
                    continue;
                }
                if ($relative === 'config.json') {
                    $zip->addFromString(static::DIR . '/' . $name . '/config.json', static::exportedConfig($plugin, strval(File::get($file->getPathname()))));
                    continue;
                }
                $zip->addFile($file->getPathname(), static::DIR . '/' . $name . '/' . $relative);
            }
            $list[] = $entry;
        }
        return $list;
    }

    /**
     * The config.json of a plugin as exported: with the target tables and the events an
     * administrator set on this site, so that the plugin works the same on the other one.
     */
    protected static function exportedConfig(Plugin $plugin, string $json): string
    {
        $config = json_decode($json, true);
        if (!is_array($config)) {
            return $json;
        }
        foreach (['target_tables', 'event_triggers'] as $key) {
            $value = array_get($plugin, 'options.' . $key);
            if (is_array($value) && count($value) > 0) {
                $config[$key] = array_values($value);
            }
        }
        return strval(json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    /**
     * The signed release of the version installed, when the site has it (bundled with
     * Exment, or kept when it was installed as a release).
     *
     * @return array{zip: string, json: string}|null
     */
    protected static function releaseOfInstalled(Plugin $plugin): ?array
    {
        $uuid = strtolower(strval($plugin->uuid));
        $version = strval($plugin->version);
        try {
            $release = BundledPlugins::releases()[$uuid] ?? null;
            if (isset($release) && strval($release['record']['version']) === $version) {
                $zip = file_get_contents($release['zip']);
                $json = file_get_contents($release['json']);
                if ($zip !== false && $json !== false) {
                    return ['zip' => $zip, 'json' => $json];
                }
            }
            $disk = Storage::disk(\Exceedone\Exment\Model\Define::DISKNAME_ADMIN);
            $base = BundledPlugins::PREVIOUS_DIR . '/' . $uuid . '/' . $version;
            if ($disk->exists($base . '.json') && $disk->exists($base . '.zip')) {
                return ['zip' => strval($disk->get($base . '.zip')), 'json' => strval($disk->get($base . '.json'))];
            }
        } catch (\Throwable $e) {
            // carried as files
        }
        return null;
    }

    // import ------------------------------------------------------------------

    /**
     * The plugins a template carries, as they are in its files (the folder's config.json
     * and the signed record count, not what the template's config.json says).
     *
     * @param array<string, mixed> $json config.json of the template
     * @param string $basePath the folder the template was extracted to
     * @return array<int, array{name: string, version: string, uuid: string, signed: bool, valid: bool, folder: string|null, release_zip: string|null, release_json: string|null}>
     */
    public static function carried(array $json, string $basePath): array
    {
        $items = array_get($json, static::CONFIG_KEY);
        if (!is_array($items)) {
            return [];
        }
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = strval(array_get($item, 'name', ''));
            $row = [
                'name' => $name,
                'version' => strval(array_get($item, 'version', '')),
                'uuid' => strval(array_get($item, 'uuid', '')),
                'signed' => false,
                'valid' => false,
                'folder' => null,
                'release_zip' => null,
                'release_json' => null,
            ];
            if (!static::validName($name)) {
                $result[] = $row;
                continue;
            }

            // signed: the record verifies (a trusted key, the zip as signed, this site's versions)
            $releaseZip = path_join($basePath, static::DIR, $name . static::RELEASE_ZIP);
            $releaseJson = path_join($basePath, static::DIR, $name . static::RELEASE_JSON);
            if (is_file($releaseZip) && is_file($releaseJson)) {
                $record = json_decode(strval(file_get_contents($releaseJson)), true);
                try {
                    if (!is_array($record)) {
                        throw new \RuntimeException('record');
                    }
                    ReleaseVerifier::verify($record, $releaseZip);
                    $row['signed'] = true;
                    $row['valid'] = true;
                    $row['uuid'] = strval($record['uuid']);
                    $row['version'] = strval($record['version']);
                    $row['release_zip'] = $releaseZip;
                    $row['release_json'] = $releaseJson;
                    $result[] = $row;
                    continue;
                } catch (\Throwable $e) {
                    // not signed: as files below, if they are there
                }
            }

            $folder = path_join($basePath, static::DIR, $name);
            $config = is_file(path_join($folder, 'config.json')) ? json_decode(strval(file_get_contents(path_join($folder, 'config.json'))), true) : null;
            if (is_array($config) && is_string($config['uuid'] ?? null) && $config['uuid'] !== '') {
                $row['valid'] = true;
                $row['folder'] = $folder;
                $row['uuid'] = strval($config['uuid']);
                $row['version'] = strval($config['version'] ?? '');
                $row['name'] = static::validName(strval($config['plugin_name'] ?? '')) ? strval($config['plugin_name']) : $name;
            }
            $result[] = $row;
        }
        return $result;
    }

    /**
     * Copy the plugins of an extracted template to a folder of their own (null: it carries none).
     *
     * @param array<string, mixed> $json config.json of the template
     */
    public static function stage(array $json, string $basePath): ?string
    {
        $from = path_join($basePath, static::DIR);
        if (!is_array(array_get($json, static::CONFIG_KEY)) || !File::isDirectory($from)) {
            return null;
        }
        $dir = static::tmpDir();
        File::copyDirectory($from, path_join($dir, static::DIR));
        return $dir;
    }

    /**
     * The plugins of a template zip, for the import page before it is imported. Only
     * config.json and the signed records are read; the zip is checked as on import.
     *
     * @return array<int, array{name: string, version: string, uuid: string, signed: bool, valid: bool, installed: string|null}>|null null: not a template zip
     */
    public static function preview(string $zipPath): ?array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return null;
        }
        $dir = static::tmpDir();
        try {
            if (ZipService::validateZipEntries($zip) !== null) {
                return null;
            }
            $json = $zip->getFromName('config.json');
            $config = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($config)) {
                return null;
            }
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = strval($zip->getNameIndex($i));
                if (preg_match('#\A' . static::DIR . '/[A-Za-z0-9_]+(\.release\.(zip|json)|/config\.json)\z#', $entry) === 1) {
                    $entries[] = $entry;
                }
            }
            if (count($entries) > 0) {
                $zip->extractTo($dir, $entries);
            }
            $rows = [];
            foreach (static::carried($config, $dir) as $row) {
                $installed = $row['uuid'] !== '' ? Plugin::getPluginByUUID($row['uuid']) : null;
                $rows[] = [
                    'name' => $row['name'],
                    'version' => $row['version'],
                    'uuid' => $row['uuid'],
                    'signed' => $row['signed'],
                    'valid' => $row['valid'],
                    'installed' => isset($installed) ? strval($installed->version) : null,
                ];
            }
            return $rows;
        } finally {
            $zip->close();
            File::deleteDirectory($dir);
        }
    }

    /**
     * Install the plugins the template carries, as the rules say.
     *
     * @param array<string, mixed> $json config.json of the template
     * @param string $basePath the folder the template was extracted to
     * @param bool $withPlugins "install the plugins too" was chosen (needed for every plugin, signed or not)
     * @param bool $console from the console (the person runs it on the server)
     * @return array<int, array{name: string, version: string, signed: bool, installed: bool, reason: string|null, detail: string|null}>
     */
    public static function install(array $json, string $basePath, bool $withPlugins, bool $console = false): array
    {
        $carried = static::carried($json, $basePath);
        if (count($carried) === 0) {
            return [];
        }
        $enabled = static::enabled();
        $user = \Exment::user();
        $admin = $console || (isset($user) && $user->hasPermission(Permission::SYSTEM));

        $results = [];
        foreach ($carried as $row) {
            $reason = null;
            $detail = null;
            if (!$enabled) {
                $reason = static::REASON_FEATURE_OFF;
            } elseif (!$row['valid']) {
                $reason = static::REASON_INVALID;
            } else {
                [$reason, $detail] = static::installOne($row, $withPlugins, $admin);
            }
            $results[] = [
                'name' => $row['name'],
                'version' => $row['version'],
                'signed' => $row['signed'],
                'installed' => $reason === null,
                'reason' => $reason,
                'detail' => $detail,
            ];
        }

        static::log(strval(array_get($json, 'template_name', '')), $results, $user);
        return $results;
    }

    /**
     * @param array{name: string, version: string, uuid: string, signed: bool, valid: bool, folder: string|null, release_zip: string|null, release_json: string|null} $row
     * @return array{0: string|null, 1: string|null} the reason it was not installed (null: installed), more of it
     */
    protected static function installOne(array $row, bool $withPlugins, bool $admin): array
    {
        $installed = Plugin::getPluginByUUID($row['uuid']);
        // never the same or an older version over the one installed
        if (isset($installed) && !static::newer($row['version'], strval($installed->version))) {
            return [static::REASON_NOT_NEWER, strval($installed->version)];
        }
        // a plugin of the same name and another uuid is another plugin
        $sameName = Plugin::getPluginByName($row['name']);
        if (!isset($installed) && isset($sameName)) {
            return [static::REASON_SAME_NAME, null];
        }
        // a shared site (SaaS) turns plugin uploads off: the plugins of a template neither, signed or not
        if (DemoMode::enabled() || !config('exment.plugin_upload_enabled', true)) {
            return [static::REASON_UPLOAD_DISABLED, null];
        }
        // PHP that runs on the site: only when a system administrator saw the list and chose so
        if (!$withPlugins) {
            return [$row['signed'] ? static::REASON_NOT_CHOSEN : static::REASON_NOT_SIGNED, null];
        }
        if (!$admin) {
            return [static::REASON_NOT_ADMIN, null];
        }

        $maxSize = intval(\Exment::getUploadMaxFileSize());

        if ($row['signed'] && isset($row['release_zip'], $row['release_json'])) {
            if (isset($installed) && !BundledPlugins::updatesAllowed()) {
                return [static::REASON_UPDATES_OFF, null];
            }
            if ($maxSize > 0 && intval(filesize($row['release_zip'])) > $maxSize) {
                return [static::REASON_TOO_LARGE, null];
            }
            try {
                BundledPlugins::installUploaded($row['release_zip'], $row['release_json']);
                return [null, null];
            } catch (\Throwable $e) {
                \Log::warning('[Exment] template plugin ' . $row['name'] . ': ' . $e->getMessage());
                return [static::REASON_ERROR, $e->getMessage()];
            }
        }

        if (!isset($row['folder'])) {
            return [static::REASON_INVALID, null];
        }

        // the folder as a plugin zip, installed as an uploaded one (every check, every side effect)
        $dir = static::tmpDir();
        try {
            $zipPath = path_join($dir, $row['name'] . '.zip');
            static::zipFolder($row['folder'], $zipPath);
            if ($maxSize > 0 && intval(filesize($zipPath)) > $maxSize) {
                return [static::REASON_TOO_LARGE, null];
            }

            session()->forget('errorMess');
            PluginInstaller::uploadPlugin(new UploadedFile($zipPath, basename($zipPath), 'application/zip', null, true));
            $error = session()->pull('errorMess');
            \Exceedone\Exment\Model\System::clearCache();
            \Exceedone\Exment\Model\System::clearRequestSession();
            $plugin = Plugin::getPluginByUUID($row['uuid']);
            if (isset($error) || !isset($plugin) || strval($plugin->version) !== $row['version']) {
                return [static::REASON_ERROR, is_string($error) ? $error : null];
            }
            return [null, null];
        } catch (\Throwable $e) {
            \Log::warning('[Exment] template plugin ' . $row['name'] . ': ' . $e->getMessage());
            return [static::REASON_ERROR, null];
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * Keep the plugins installed from a template in the operation log (who, which).
     *
     * @param array<int, array{name: string, version: string, signed: bool, installed: bool, reason: string|null, detail: string|null}> $results
     * @param mixed $user
     */
    protected static function log(string $templateName, array $results, $user): void
    {
        $installed = array_values(array_filter($results, function ($result) {
            return $result['installed'];
        }));
        if (count($installed) === 0) {
            return;
        }
        $detail = [
            'template' => $templateName,
            'plugins' => array_map(function ($result) {
                return ['name' => $result['name'], 'version' => $result['version'], 'signed' => $result['signed']];
            }, $installed),
        ];
        \Log::info('[Exment] plugins installed from a template', $detail + ['user_id' => $user->id ?? null]);
        try {
            $request = app()->runningInConsole() && !app()->runningUnitTests() ? null : request();
            OperationLogModel::create([
                'user_id' => $user->id ?? 0,
                'path' => 'template/import/plugins',
                'method' => isset($request) ? substr($request->method(), 0, 10) : 'CLI',
                'ip' => isset($request) ? strval(\Exceedone\Exment\Services\LogManagement\LogPrivacy::ip($request->getClientIp())) : '127.0.0.1',
                'input' => json_encode($detail, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            // the log file has it
        }
    }

    /**
     * The messages of the results, for the page or the console: [installed, left out].
     *
     * @param array<int, array{name: string, version: string, signed: bool, installed: bool, reason: string|null, detail: string|null}> $results
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    public static function messages(array $results): array
    {
        $installed = [];
        $leftOut = [];
        foreach ($results as $result) {
            $params = ['name' => $result['name'], 'version' => $result['version']];
            if ($result['installed']) {
                $installed[] = strval(exmtrans('template.plugin_installed', $params));
                continue;
            }
            $reason = strval(exmtrans('template.plugin_reasons.' . $result['reason']));
            if (in_array($result['reason'], [static::REASON_NOT_NEWER, static::REASON_ERROR], true) && isset($result['detail']) && $result['detail'] !== '') {
                $reason .= ' (' . $result['detail'] . ')';
            }
            $leftOut[] = strval(exmtrans('template.plugin_left_out', $params + ['reason' => $reason]));
        }
        return [$installed, $leftOut];
    }

    /**
     * The tables the plugins of a template work on (their target tables) that are neither on the
     * site nor in the template, once it is imported. The import goes on: the plugin does nothing
     * for them until they are there; this is told.
     *
     * @param array<string, mixed> $json config.json of the template
     * @param string $basePath the folder the plugins were staged to (stage())
     * @return array<int, array{name: string, tables: array<int, string>}>
     */
    public static function missingTables(array $json, string $basePath): array
    {
        $missing = [];
        foreach (static::carried($json, $basePath) as $row) {
            if (!$row['valid']) {
                continue;
            }
            $targets = [];
            // as the template carries it (the target tables set on the site it came from)
            if (isset($row['folder'])) {
                $config = json_decode(strval(@file_get_contents(path_join($row['folder'], 'config.json'))), true);
                $targets = array_merge($targets, (array) array_get(is_array($config) ? $config : [], 'target_tables', []));
            }
            // as it is installed here
            $plugin = $row['uuid'] !== '' ? Plugin::getPluginByUUID($row['uuid']) : null;
            if (isset($plugin)) {
                $targets = array_merge($targets, (array) array_get($plugin, 'options.target_tables', []));
            }
            $tables = [];
            foreach ($targets as $target) {
                if (!is_string($target) || trim($target) === '' || in_array($target, $tables, true)) {
                    continue;
                }
                if (!\Exceedone\Exment\Model\CustomTable::query()->where('table_name', $target)->exists()) {
                    $tables[] = $target;
                }
            }
            if (count($tables) > 0) {
                $missing[] = ['name' => $row['name'], 'tables' => $tables];
            }
        }
        return $missing;
    }

    /**
     * The messages of missingTables(), for the page or the console.
     *
     * @param array<int, array{name: string, tables: array<int, string>}> $missing
     * @return array<int, string>
     */
    public static function missingTablesMessages(array $missing): array
    {
        return array_map(function ($row) {
            return strval(exmtrans('template.plugin_missing_tables', ['name' => $row['name'], 'tables' => implode(', ', $row['tables'])]));
        }, $missing);
    }

    // helpers ------------------------------------------------------------------

    /**
     * The name of a plugin folder in the template: letters, digits and "_" only.
     */
    public static function validName(string $name): bool
    {
        return preg_match('/\A[A-Za-z0-9_]{1,100}\z/', $name) === 1;
    }

    protected static function newer(string $a, string $b): bool
    {
        if ($b === '') {
            return true;
        }
        try {
            return Comparator::greaterThan($a, $b);
        } catch (\Throwable $e) {
            return version_compare($a, $b, '>');
        }
    }

    protected static function zipFolder(string $folder, string $zipPath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('zip');
        }
        foreach (File::allFiles($folder, true) as $file) {
            if ($file->isLink()) {
                continue;
            }
            $zip->addFile($file->getPathname(), str_replace('\\', '/', $file->getRelativePathname()));
        }
        $zip->close();
    }

    protected static function tmpDir(): string
    {
        $dir = path_join(sys_get_temp_dir(), 'exment_template_plugins_' . short_uuid());
        File::makeDirectory($dir, 0700, true);
        return $dir;
    }
}
