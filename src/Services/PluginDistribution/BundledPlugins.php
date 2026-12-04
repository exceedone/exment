<?php

namespace Exceedone\Exment\Services\PluginDistribution;

use Composer\Semver\Comparator;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * The free official plugins bundled with Exment (ISS00419): ExmentPM, IT
 * Support, Groupware. They come with the package
 * exceedone/exment-plugins-release (also in the zip of Exment for the sites
 * that are not on the internet), as signed releases:
 *
 *   releases/<name>-<version>.zip and releases/<name>-<version>.json (ReleaseVerifier)
 *
 * Nothing of them is installed, loaded or made (no tables) until a system
 * administrator chooses "use" (Admin setting → Feature management); then the
 * release is checked again and installed as an uploaded plugin is. Nothing is
 * installed or updated by itself: a newer bundled version is only shown, and
 * the version before an update is kept, to go back to it.
 *
 * One line of releases serves Exment 7.2 and 7.3 (the plugins support both): Exment 7.2
 * requires exceedone/exment-plugins-release ~7.2.0, Exment 7.3 ^7.2 (the 7.2.x releases now,
 * and a 7.3.x line too if the package is ever split).
 *
 * A site run by its provider (a SaaS) may keep the versions to itself:
 * EXMENT_BUNDLED_PLUGINS_UPDATES=false hides "use this version" and "back to
 * the version before" (installing stays).
 *
 * A plugin installed by hand before (the same uuid) is the same plugin: its
 * settings, menus and permissions stay, and it is updated in place when the
 * administrator chooses so. A plugin of the same name and another uuid is
 * another plugin: it is not touched.
 */
class BundledPlugins
{
    public const PACKAGE = 'exceedone/exment-plugins-release';

    /**
     * The bundled releases that could not be used (releases()): [file name => reason].
     *
     * @var array<string, string>
     */
    protected static $unusable = [];

    /**
     * The reason codes of $unusable (ReleaseException::reason(), "other" for another error):
     * [file name => code]. Not translated, so the same in every language.
     *
     * @var array<string, string>
     */
    protected static $unusableReasons = [];

    /** The versions kept to go back to (on the admin disk). */
    public const PREVIOUS_DIR = 'plugin_distribution/previous';

    public const STATUS_NOT_INSTALLED = 'not_installed';
    public const STATUS_INSTALLED = 'installed';
    public const STATUS_UPDATE = 'update';
    /** The plugin installed is newer than the one bundled (by hand). */
    public const STATUS_NEWER = 'newer';

    /**
     * The folder of the releases (null: the package is not there).
     */
    public static function path(): ?string
    {
        $path = config('exment.bundled_plugins_path');
        if (!is_string($path) || $path === '') {
            $path = null;
            try {
                if (class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled(static::PACKAGE)) {
                    $root = \Composer\InstalledVersions::getInstallPath(static::PACKAGE);
                    $path = isset($root) ? $root . '/releases' : null;
                }
            } catch (\Throwable $e) {
                $path = null;
            }
        }
        return isset($path) && is_dir($path) ? rtrim($path, '/\\') : null;
    }

    /**
     * The releases bundled that can be trusted and fit the site: for each
     * plugin (uuid), the newest one.
     *
     * @return array<string, array{record: array<string, mixed>, zip: string, json: string}>
     */
    public static function releases(): array
    {
        static::$unusable = [];
        static::$unusableReasons = [];
        $dir = static::path();
        if (!isset($dir)) {
            return [];
        }
        $found = [];
        foreach (glob($dir . '/*.json') ?: [] as $json) {
            $zip = substr($json, 0, -5) . '.zip';
            $record = json_decode(strval(@file_get_contents($json)), true);
            if (!is_array($record)) {
                continue;
            }
            try {
                static::verifyOnce($record, $zip, $json);
            } catch (\Throwable $e) {
                static::$unusable[basename($json)] = $e->getMessage();
                static::$unusableReasons[basename($json)] = $e instanceof ReleaseException ? $e->reason() : 'other';
                continue;
            }
            $uuid = strval($record['uuid']);
            if (!isset($found[$uuid]) || Comparator::greaterThan(strval($record['version']), strval($found[$uuid]['record']['version']))) {
                $found[$uuid] = ['record' => $record, 'zip' => $zip, 'json' => $json];
            }
        }
        return $found;
    }

    /**
     * Check a bundled release (the sha256 of its zip is the slow part), again
     * only when its files change: the result is kept by the time and size of
     * the zip, the record and the versions of Exment and PHP. Installing
     * checks it again in any case (installRelease).
     *
     * @param array<string, mixed> $record
     * @throws ReleaseException|\RuntimeException (a release that could not be used, kept for a day)
     */
    protected static function verifyOnce(array $record, string $zip, string $json): void
    {
        clearstatcache(true, $zip);
        $state = md5(implode('|', [
            $json,
            md5(strval(json_encode($record))),
            strval(@filemtime($zip)),
            strval(@filesize($zip)),
            strval(\Exment::version(false)),
            PHP_VERSION,
        ]));
        $key = 'exment_bundled_release_ok_' . $state;
        // a release that could not be used is not checked (and logged) again for a day either
        $ngKey = 'exment_bundled_release_ng_' . $state;
        $ng = null;
        try {
            if (Cache::get($key) === true) {
                return;
            }
            $ng = Cache::get($ngKey);
        } catch (\Throwable $e) {
            // no cache: checked
        }
        // kept as the reason code (and its detail): told again in the language of this request
        if (is_array($ng) && isset($ng['reason']) && is_string($ng['reason'])) {
            throw new ReleaseException($ng['reason'], strval($ng['detail'] ?? ''));
        }
        if (is_array($ng) && isset($ng['message'])) {
            throw new \RuntimeException(strval($ng['message']));
        }
        if (is_string($ng)) {
            throw new \RuntimeException($ng);
        }
        try {
            ReleaseVerifier::verify($record, $zip);
        } catch (\Throwable $e) {
            // one line in the log, once a day (the system administrators are told by AdminNotices)
            \Log::warning('[Exment] a bundled plugin is not used: ' . basename($json) . ': ' . $e->getMessage());
            try {
                Cache::put($ngKey, $e instanceof ReleaseException
                    ? ['reason' => $e->reason(), 'detail' => $e->detail()]
                    : ['message' => $e->getMessage()], now()->addDay());
            } catch (\Throwable $ex) {
                // not kept: checked again next time
            }
            throw $e;
        }
        try {
            Cache::put($key, true, now()->addDay());
        } catch (\Throwable $e) {
            // not kept: checked again next time
        }
    }

    /**
     * The bundled releases of this request that could not be used (releases()), as
     * [file name => reason]. AdminNotices tells the system administrators of them.
     *
     * @return array<string, string>
     */
    public static function unusable(): array
    {
        return static::$unusable;
    }

    /**
     * The reason codes of unusable(): [file name => code] (zip, version, signature, ...; "other"
     * for another error). They do not change with the language, so a notice is keyed by them.
     *
     * @return array<string, string>
     */
    public static function unusableReasons(): array
    {
        return static::$unusableReasons;
    }

    /**
     * The rows of Feature management: each bundled plugin, and what the site has of it.
     *
     * @param bool $withPrevious the versions kept to go back to (listed on the disk; not needed for the notices)
     * @return array<int, array<string, mixed>>
     */
    public static function rows(bool $withPrevious = true): array
    {
        $rows = [];
        foreach (static::releases() as $uuid => $release) {
            $record = $release['record'];
            $config = ReleaseVerifier::configOfZip($release['zip']);
            $plugin = static::installed($uuid);
            $installed = isset($plugin) ? strval($plugin->version) : null;
            $status = static::STATUS_NOT_INSTALLED;
            if (isset($installed)) {
                $status = static::STATUS_INSTALLED;
                if (static::newer(strval($record['version']), $installed)) {
                    $status = static::STATUS_UPDATE;
                } elseif (static::newer($installed, strval($record['version']))) {
                    $status = static::STATUS_NEWER;
                }
            }
            // a fix for the safety the site should take (signed: security_min, ISS00421 "5")
            $securityMin = $record['security_min'] ?? (!empty($record['security']) ? $record['version'] : null);
            $security = isset($installed) && is_string($securityMin) && $securityMin !== '' && static::newer($securityMin, $installed);
            $previous = $withPrevious && isset($installed) ? static::previousVersion($uuid, $installed) : null;
            $rows[] = [
                'uuid' => $uuid,
                'security' => $security,
                'security_note' => $security && is_string($record['security_note'] ?? null) ? mb_substr($record['security_note'], 0, 500) : null,
                'name' => strval($record['name']),
                'label' => static::localized($config, 'plugin_view_name') ?? strval($record['name']),
                'description' => static::localized($config, 'description') ?? '',
                'version' => strval($record['version']),
                'installed_version' => $installed,
                'active' => isset($plugin) && boolval($plugin->active_flg),
                'status' => $status,
                'previous' => $previous,
                // the version before is older than the first safe one: going back takes the fix away
                'previous_unsafe' => isset($previous) && is_string($securityMin) && $securityMin !== '' && static::newer($securityMin, $previous),
                // installed by hand (not from the bundle): an update replaces what was put in by hand
                'by_hand' => isset($installed) && !static::disk()->exists(static::PREVIOUS_DIR . '/' . $uuid . '/' . $installed . '.json'),
                'plugin_id' => isset($plugin) ? $plugin->id : null,
            ];
        }
        usort($rows, function ($a, $b) {
            return strcmp($a['label'], $b['label']);
        });
        return $rows;
    }

    /**
     * The plugin of the uuid installed on the site (active or not).
     */
    /**
     * A text of the config.json of a plugin in the language of the user: "<field>_<locale>"
     * (description_vi, plugin_view_name_en...), then "<field>_<language>" (zh for zh_CN), then
     * "<field>" itself. Null when there is none.
     *
     * @param array<string, mixed> $config
     */
    public static function localized(array $config, string $field, ?string $locale = null): ?string
    {
        $locale = $locale ?? strval(app()->getLocale());
        $tries = array_unique(array_filter([$locale, explode('_', $locale)[0]], fn ($v) => $v !== ''));
        foreach ($tries as $loc) {
            $text = $config[$field . '_' . $loc] ?? null;
            if (is_string($text) && trim($text) !== '') {
                return $text;
            }
        }
        $text = $config[$field] ?? null;
        return is_string($text) && trim($text) !== '' ? $text : null;
    }

    public static function installed(string $uuid): ?Plugin
    {
        return Plugin::query()->where('uuid', $uuid)->first();
    }

    /**
     * Whether "use this version" and "back to the version before" are shown
     * (a SaaS may keep the versions to itself: EXMENT_BUNDLED_PLUGINS_UPDATES=false).
     */
    public static function updatesAllowed(): bool
    {
        return boolval(config('exment.bundled_plugins_updates', true));
    }

    protected static function newer(string $a, string $b): bool
    {
        try {
            return Comparator::greaterThan($a, $b);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Install the bundled release of a plugin, or update it to it (the
     * administrator chose it). The version before is kept.
     *
     * @throws ReleaseException|\RuntimeException
     */
    public static function install(string $uuid): Plugin
    {
        $release = static::releases()[$uuid] ?? null;
        if (!isset($release)) {
            throw new ReleaseException('not_found', $uuid);
        }
        $plugin = static::installed($uuid);
        if (isset($plugin) && !static::newer(strval($release['record']['version']), strval($plugin->version))) {
            // the same version or newer is there: nothing to do
            return $plugin;
        }
        return static::installRelease($release['record'], $release['zip']);
    }

    /**
     * Install or update an official plugin from a release downloaded by hand
     * (its zip and its signed record, from where the releases are published):
     * checked as a bundled release is, and the version before is kept. Only
     * a newer version than the one installed (going back is by "back to the
     * version before" only).
     *
     * @throws ReleaseException|\RuntimeException
     */
    public static function installUploaded(string $zipPath, string $jsonPath): Plugin
    {
        $record = json_decode(strval(@file_get_contents($jsonPath)), true);
        if (!is_array($record)) {
            throw new ReleaseException('format');
        }
        ReleaseVerifier::verify($record, $zipPath);
        $plugin = static::installed(strval($record['uuid']));
        if (isset($plugin) && !static::newer(strval($record['version']), strval($plugin->version))) {
            throw new ReleaseException('not_newer', strval($plugin->version));
        }
        return static::installRelease($record, $zipPath);
    }

    /**
     * Install or update a plugin from a release of the plugin market (ISS00420): the zip is
     * checked again, the version before is kept, as for a bundled plugin.
     *
     * @param array<string, mixed> $record
     * @throws ReleaseException|\RuntimeException
     */
    public static function installFromMarket(array $record, string $zipPath): Plugin
    {
        return static::installRelease($record, $zipPath);
    }

    /**
     * Go back to the version kept before the last update.
     *
     * @throws ReleaseException|\RuntimeException
     */
    public static function rollback(string $uuid): Plugin
    {
        $plugin = static::installed($uuid);
        $previous = isset($plugin) ? static::previousVersion($uuid, strval($plugin->version)) : null;
        if (!isset($plugin) || !isset($previous)) {
            throw new ReleaseException('no_previous', $uuid);
        }
        $disk = static::disk();
        $base = static::PREVIOUS_DIR . '/' . $uuid . '/' . $previous;
        $record = json_decode(strval($disk->get($base . '.json')), true);
        if (!is_array($record)) {
            throw new ReleaseException('no_previous', $uuid);
        }
        $local = tempnam(sys_get_temp_dir(), 'exment_plugin_');
        if ($local === false || file_put_contents($local, strval($disk->get($base . '.zip'))) === false) {
            throw new ReleaseException('no_previous', $uuid);
        }
        try {
            $plugin = static::installRelease($record, $local, true);
        } finally {
            @unlink($local);
        }
        return $plugin;
    }

    /**
     * The newest version kept that is older than the installed one.
     */
    public static function previousVersion(string $uuid, string $installed): ?string
    {
        $disk = static::disk();
        $best = null;
        foreach ($disk->files(static::PREVIOUS_DIR . '/' . $uuid) as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }
            $version = basename($file, '.json');
            if (static::newer($installed, $version) && (!isset($best) || static::newer($version, $best))) {
                $best = $version;
            }
        }
        return $best;
    }

    /**
     * @param array<string, mixed> $record
     */
    protected static function installRelease(array $record, string $zip, bool $rollback = false): Plugin
    {
        // a copy first: the one checked is the one installed and kept
        $local = static::tempCopy($zip);
        try {
            ReleaseVerifier::verify($record, $local);
            $bytes = file_get_contents($local);
            if ($bytes === false) {
                throw new ReleaseException('zip');
            }
            $uuid = strval($record['uuid']);
            $before = static::installed($uuid);
            // a plugin of the same name and another uuid is another plugin
            $sameName = Plugin::query()->where('plugin_name', strval($record['name']))->first();
            if (!isset($before) && isset($sameName)) {
                throw new ReleaseException('same_name', strval($record['name']));
            }

            session()->forget('errorMess');
            PluginInstaller::uploadPlugin(new UploadedFile($local, basename($zip), 'application/zip', null, true));
        } finally {
            @unlink($local);
        }
        $error = session()->pull('errorMess');
        \Exceedone\Exment\Model\System::clearCache();
        \Exceedone\Exment\Model\System::clearRequestSession();
        $plugin = static::installed($uuid);
        if (isset($error) || !isset($plugin) || strval($plugin->version) !== strval($record['version'])) {
            throw new \RuntimeException(strval($error ?: exmtrans('plugin_distribution.error_install')));
        }
        if (!isset($before) && !boolval($plugin->active_flg)) {
            $plugin->active_flg = true;
            $plugin->save();
        }
        if (!isset($before)) {
            static::turnOnItsFeatures($plugin);
        }

        // keep this version, to go back to it after a later update
        $disk = static::disk();
        $base = static::PREVIOUS_DIR . '/' . $uuid . '/' . strval($record['version']);
        if (!$disk->exists($base . '.json')) {
            $disk->put($base . '.zip', $bytes);
            $disk->put($base . '.json', strval(json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        }
        return $plugin;
    }

    /**
     * "Use" of a plugin: its main features (registered with "existing") are
     * turned on too, so that one press starts it. Those an administrator has
     * decided on already stay as they are.
     */
    protected static function turnOnItsFeatures(Plugin $plugin): void
    {
        try {
            // the plugin registers its features when its class is made
            foreach (\Exceedone\Exment\Enums\PluginType::PLUGIN_TYPE_PUBLIC_CLASS() as $type) {
                if ($plugin->matchPluginType($type)) {
                    $plugin->getClass($type, ['throw_ex' => false]);
                }
            }
            $values = [];
            foreach (\Exceedone\Exment\Services\Features::definitions() as $key => $definition) {
                $key = strval($key);
                if (!$definition['existing'] || !\Exceedone\Exment\Services\Features::isNew($key)) {
                    continue;
                }
                $owner = \Exceedone\Exment\Services\Features::pluginOf($key);
                if (isset($owner) && $owner->id === $plugin->id) {
                    $values[$key] = ['enabled' => true, 'role_groups' => null, 'menu' => true];
                }
            }
            if (count($values) > 0) {
                \Exceedone\Exment\Services\Features::save($values);
                \Exceedone\Exment\Model\System::clearCache();
            }
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the features of the plugin ' . $plugin->plugin_name . ': ' . $e->getMessage());
        }
    }

    protected static function tempCopy(string $zip): string
    {
        $local = tempnam(sys_get_temp_dir(), 'exment_plugin_');
        if ($local === false || !copy($zip, $local)) {
            throw new \RuntimeException(strval(exmtrans('plugin_distribution.error_install')));
        }
        return $local;
    }

    /**
     * @return \Illuminate\Contracts\Filesystem\Filesystem
     */
    protected static function disk()
    {
        return Storage::disk(Define::DISKNAME_ADMIN);
    }
}
