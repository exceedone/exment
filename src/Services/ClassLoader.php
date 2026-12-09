<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Services\Plugin\PluginBootGuard;

/**
 * Loading class for plugin.
 * *Plugin needs require, cannot use composer autoload.*
 * https://se-tomo.com/2018/12/19/%E3%80%90php%E3%80%91spl_autoload_register%E3%81%A8%E3%82%AA%E3%83%BC%E3%83%88%E3%83%AD%E3%83%BC%E3%83%89/
 */
class ClassLoader
{
    /**
     * Check target dirs
     *
     * @var array<string, array<string, string>>
     */
    protected $dirs = [];

    /**
     * Already called class, as the keys
     *
     * @var array<string, true>
     */
    protected $called = [];

    /**
     * @return void
     */
    public function register()
    {
        spl_autoload_register(array($this, 'loadClass'));
    }

    /**
     * @param string $dir
     * @param string $baseNamespace
     * @return $this
     */
    public function registerDir(string $dir, string $baseNamespace)
    {
        // a plugin is required several times in a request: a directory is looked in once (ISS00413)
        $this->dirs[$dir . "
" . $baseNamespace] = [
            'dir' => $dir,
            'baseNamespace' => $baseNamespace,
        ];

        return $this;
    }

    /**
     * @param string $class
     * @return void
     */
    public function loadClass($class)
    {
        // if already has called, exit,
        if (isset($this->called[$class])) {
            return;
        }
        // if namespace is "Exceedone\Exment\Model\Class_", not file, return
        if (strpos($class, "Exceedone\Exment\Model\Class_") === 0) {
            return;
        }

        $this->called[$class] = true;

        // the folder of the plugin of the class first, and no other folder once the class is
        // there: each look at a file costs, more on a server with open_basedir (no realpath cache)
        foreach ($this->dirsFor($class) as $dir) {
            // get filepath
            $file = $this->getFilePath($dir['dir'], $dir['baseNamespace'], $class);
            if (!$file) {
                continue;
            }
            try {
                require_once $file;
            } catch (\Throwable $th) {
                // the text has <br />: HTML, with the file and the error escaped
                admin_error_once(exmtrans('common.error'), admin_html_message(exmtrans('error.class_load_error', esc_html($file), esc_html($th->getMessage()))));
                // a file of a plugin that cannot be read (a ParseError) fails the same way on every
                // page: logged once for the plugin (PluginBootGuard), not with its stack on each request
                if ($th instanceof \CompileError) {
                    PluginBootGuard::reportClass($class, $th);
                } else {
                    \Log::error($th);
                }
            }
            if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false) || enum_exists($class, false)) {
                return;
            }
        }
    }

    /**
     * The folders to look in for a class: the ones whose namespace the class is in first, then
     * the others, each in the order registered.
     *
     * @param string $class
     * @return array<array<string, string>>
     */
    protected function dirsFor(string $class): array
    {
        $own = [];
        $others = [];
        foreach ($this->dirs as $dir) {
            $base = trim($dir['baseNamespace'], '\\');
            if ($base !== '' && strpos($class, $base . '\\') === 0) {
                $own[] = $dir;
            } else {
                $others[] = $dir;
            }
        }
        return array_merge($own, $others);
    }


    /**
     * Get file path for require.
     *
     * @param string $dir
     * @param string $baseNamespace
     * @param string $class
     * @return string|null
     */
    protected function getFilePath($dir, $baseNamespace, $class): ?string
    {
        // get default class path
        $defaultClassPath = $class . '.php';

        // removing base namespace class
        $removingClassPath = path_ltrim(str_replace($baseNamespace, '', $class), '')  . '.php';

        // the same path once (a class outside the namespace of the folder gives the same one twice)
        foreach (array_unique([$defaultClassPath, $removingClassPath]) as $path) {
            $file = path_join_os($dir, $path);
            $file = \Exment::replaceOsSeparator($file);

            if (!is_readable($file)) {
                continue;
            }

            $pathinfo = pathinfo($file);
            if (strpos($pathinfo['basename'], 'blade.php') !== false) {
                continue;
            }
            return $file;
        }

        return null;
    }
}
