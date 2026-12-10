<?php

namespace Exceedone\Exment\Services\Plugin;

use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Model\Plugin;

/**
 * The steps that run for every active plugin on each page: the views and the translations at the
 * boot, the routes, the scripts and the styles, the scheduled batches. An error of one plugin in
 * them is logged once and that plugin is left out of the step, so that Exment and the other
 * plugins keep working. Not for the requests of a plugin itself: their errors are shown as before.
 */
class PluginBootGuard
{
    /** the same error of a plugin is not logged again for this time (seconds) */
    public const LOG_SECONDS = 600;

    /**
     * The commands that run without the classes of the plugins made at the boot (their views, their
     * routes): the commands that bring a site back. A plugin whose file stops PHP when it is read
     * (an error that cannot be caught, e.g. an encoded plugin without its license on this server)
     * would stop them too. The commands they run in the same process (e.g. config:clear,
     * route:clear and migrate in exment:update) run without them as well.
     */
    public const SKIP_BOOT_COMMANDS = ['exment:update', 'cache:clear'];

    /** @var array<string, int> the errors logged in this process (by cacheKey()), and when */
    protected static $logged = [];

    /** @var array<string, array<string, bool>> the keys of the errors logged in this process, by the plugin */
    protected static $keys = [];

    /**
     * Run a step for one plugin.
     *
     * @param mixed $plugin the Plugin, the class of the plugin (PluginBase), or null
     * @param string $step what is done, for the log (e.g. "views", "routes")
     * @param \Closure $callback
     * @param mixed $default returned when the step failed
     * @return mixed
     */
    public static function run($plugin, string $step, \Closure $callback, $default = null)
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            static::report($plugin, $step, $e);
            return $default;
        }
    }

    /**
     * Whether the classes of the plugins are not made at the boot of this process: only a command
     * of SKIP_BOOT_COMMANDS run by artisan ("php artisan exment:update"). Never in a web request,
     * a queue worker, another command or the tests.
     *
     * @param array<mixed>|null $argv the arguments of the console (default: $_SERVER['argv'])
     * @return bool
     */
    public static function skipsBoot(?array $argv = null): bool
    {
        try {
            if (!app()->runningInConsole()) {
                return false;
            }
            $argv = $argv ?? ($_SERVER['argv'] ?? null);
            if (!is_array($argv) || count($argv) < 2 || basename(str_replace('\\', '/', strval(reset($argv)))) !== 'artisan') {
                return false;
            }
            $command = (new \Symfony\Component\Console\Input\ArgvInput(array_values(array_map('strval', $argv))))->getFirstArgument();
            return is_string($command) && in_array($command, static::SKIP_BOOT_COMMANDS, true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Log that a plugin was left out of a step: the same error of a plugin in the same step once in
     * LOG_SECONDS (in the process, and in the cache while it can be used); another error of it is
     * logged too. No stack trace, so that a broken plugin does not fill the log.
     *
     * @param mixed $plugin the Plugin, the class of the plugin (PluginBase), the name of the plugin, or null
     * @param string $step
     * @param \Throwable|string $error
     * @return void
     */
    public static function report($plugin, string $step, $error): void
    {
        try {
            $model = static::model($plugin);
            $name = $model->plugin_name ?? (is_object($plugin) ? get_class($plugin) : (is_string($plugin) && $plugin !== '' ? $plugin : 'unknown'));
            $reason = $error instanceof \Throwable
                ? get_class($error) . ': ' . $error->getMessage() . ' at ' . static::relativePath($error->getFile()) . ':' . $error->getLine()
                : strval($error);

            // a file of the plugin that cannot be read (a ParseError) fails the same way in each
            // step that loads the plugin: it is logged once for the plugin, not once for each step
            $keyStep = $error instanceof \CompileError ? '*' : $step;

            // a long process (a queue worker) logs it again after the time too
            $key = static::cacheKey($name, $keyStep, $reason);
            if (isset(static::$logged[$key]) && time() - static::$logged[$key] < static::LOG_SECONDS) {
                return;
            }
            static::$logged[$key] = time();
            static::$keys[$name][$key] = true;
            try {
                if (!\Cache::add($key, 1, static::LOG_SECONDS)) {
                    return;
                }
            } catch (\Throwable $e) {
                // without the cache: once in this process
            }

            $message = "[Exment] plugin {$name}: skipped in this request (failed in: {$step}). {$reason}";
            if (!is_null($hint = static::typesHint($model))) {
                $message .= " ({$hint})";
            }
            \Log::error($message);
        } catch (\Throwable $e) {
            // the log never stops the page
        }
    }

    /**
     * Log a class of a plugin whose file cannot be read (a ParseError), found when the class is
     * loaded (ClassLoader): as report() logs it, once for the plugin, without the stack trace. The
     * class loader catches the error itself, so the steps of the plugin never see it.
     *
     * @param string $class the class that was loaded (App\Plugins\<the plugin>\...)
     * @param \Throwable $error
     * @return void
     */
    public static function reportClass(string $class, \Throwable $error): void
    {
        $plugin = null;
        try {
            if (preg_match('/^App\\\\Plugins\\\\([^\\\\]+)\\\\/', $class, $matches) === 1) {
                $namespace = 'App\\Plugins\\' . $matches[1];
                $plugin = collect(Plugin::allRecordsCache(function ($model) use ($namespace) {
                    return $model->getNameSpace() === $namespace;
                }, false))->first();
                $plugin = $plugin instanceof Plugin ? $plugin : $matches[1];
            }
        } catch (\Throwable $e) {
            $plugin = null;
        }
        static::report($plugin ?? $class, 'class loaded', $error);
    }

    /**
     * The key of the cache that keeps an error of a plugin in a step from being logged again.
     */
    public static function cacheKey(string $pluginName, string $step, string $reason): string
    {
        return 'exment_plugin_boot_error_' . md5($pluginName . '|' . $step . '|' . md5($reason));
    }

    /**
     * Log the plugins again (for the tests).
     *
     * @param array<string> $pluginNames whose errors logged in this process are forgotten in the cache too
     */
    public static function forget(array $pluginNames = []): void
    {
        static::$logged = [];
        foreach ($pluginNames as $name) {
            foreach (array_keys(static::$keys[$name] ?? []) as $key) {
                try {
                    \Cache::forget($key);
                } catch (\Throwable $e) {
                }
            }
            unset(static::$keys[$name]);
        }
    }

    /**
     * The path of a file from the root of the site.
     */
    protected static function relativePath(string $path): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/') . '/';
        $path = str_replace('\\', '/', $path);
        return strpos($path, $base) === 0 ? substr($path, strlen($base)) : $path;
    }

    /**
     * When the plugin types of the site differ from the config.json of the plugin's files (the
     * files were replaced by another version without uploading it), what to do.
     *
     * @param Plugin|null $plugin
     * @return string|null
     */
    public static function typesHint(?Plugin $plugin): ?string
    {
        if (is_null($plugin)) {
            return null;
        }
        try {
            $path = $plugin->getFullPath('config.json');
            if (is_null($path) || !\File::exists($path)) {
                return null;
            }
            $json = json_decode_ex(\File::get($path), true);
            if (!is_array($json)) {
                return null;
            }
            $files = static::normalizeTypes(array_get($json, 'plugin_type'));
            $site = static::normalizeTypes($plugin->plugin_types);
            if (empty($files) || static::sorted($files) === static::sorted($site)) {
                return null;
            }

            return "the installed files expect type '" . implode(',', $files) . "' but the site has '" . implode(',', $site)
                . "'; upload the plugin again or update plugin_types (then clear the cache)";
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The names of the types ("batch", "page"), from the names of config.json or the values of the
     * database ("1,4").
     *
     * @param mixed $types "page,batch", "1,4" or an array
     * @return array<string>
     */
    protected static function normalizeTypes($types): array
    {
        $types = is_array($types) ? $types : explode(',', strval($types));
        $types = array_values(array_unique(array_filter(array_map(function ($type) {
            $type = trim(strval($type));
            $enum = $type === '' ? null : PluginType::getEnum($type);
            return isset($enum) ? $enum->lowerKey() : strtolower($type);
        }, $types), function ($type) {
            return $type !== '';
        })));
        return $types;
    }

    /**
     * @param array<string> $types
     * @return array<string>
     */
    protected static function sorted(array $types): array
    {
        sort($types);
        return $types;
    }

    /**
     * @param mixed $plugin
     * @return Plugin|null
     */
    protected static function model($plugin): ?Plugin
    {
        if ($plugin instanceof Plugin) {
            return $plugin;
        }
        if (!is_object($plugin)) {
            return null;
        }
        if (method_exists($plugin, '_plugin')) {
            $model = $plugin->_plugin();
            return $model instanceof Plugin ? $model : null;
        }

        // a class that is no class of a plugin (e.g. of a version of other types): by its namespace
        if (preg_match('/^(App\\\\Plugins\\\\[^\\\\]+)\\\\/', get_class($plugin), $matches) !== 1) {
            return null;
        }
        $namespace = $matches[1];
        $found = collect(Plugin::allRecordsCache(function ($model) use ($namespace) {
            return $model->getNameSpace() === $namespace;
        }, false))->first();
        return $found instanceof Plugin ? $found : null;
    }
}
