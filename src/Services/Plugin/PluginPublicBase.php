<?php

namespace Exceedone\Exment\Services\Plugin;

use Exceedone\Exment\Model\PublicForm;

/**
 * Plugin (Style, Script) base class
 */
class PluginPublicBase
{
    // @phpstan-ignore-next-line
    protected $plugin;

    /**
     * The full path of the plugin's public folder, as css() / js() found it (so that the URL
     * of each file does not look for the plugin's folder again).
     *
     * @var string|null
     */
    protected $publicFullPath = null;

    /**
     * The content hash of a file for this request: "path|mtime|size" => hash.
     *
     * @var array<string, string>
     */
    protected static $contentHashes = [];

    // @phpstan-ignore-next-line
    public function _plugin()
    {
        return $this->plugin;
    }

    /**
     * get css files
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    public function css($skipPath = false)
    {
        return $this->getCssJsFiles($skipPath ? null : 'css', 'css');
    }

    /**
     * get js path
     *
     * @param $skipPath
     * @return array
     */
    // @phpstan-ignore-next-line
    public function js($skipPath = false)
    {
        return $this->getCssJsFiles($skipPath ? null : 'js', 'js');
    }

    /**
     * get public path
     *
     * @param $path
     * @param $type
     * @return array|mixed[]
     */
    // @phpstan-ignore-next-line
    protected function getCssJsFiles($path, $type)
    {
        $base_path = $this->plugin->getFullPath('public');
        $this->publicFullPath = is_string($base_path) ? $base_path : null;
        $type_path = path_join($base_path, $path);
        if (!\File::exists($type_path)) {
            return [];
        }

        // get files
        $files = \File::allFiles($type_path);

        return collect($files)->filter(function ($file) use ($type) {
            // @phpstan-ignore-next-line
            return pathinfo($file)['extension'] == $type;
        })->map(function ($file) use ($base_path) {
            $path = trim(str_replace($base_path, '', $file->getPathName()), '/');
            return str_replace('\\', '/', $path);
        })->toArray();
    }

    /**
     * Get css and js url
     *
     * @param $fileName
     * @param bool $asPublicForm
     * @return mixed|string|null
     */
    // @phpstan-ignore-next-line
    public function getCssJsUrl($fileName, bool $asPublicForm = false)
    {
        if ($asPublicForm) {
            $public_form = PublicForm::getPublicFormByRequest();
            if (!$public_form) {
                return null;
            }

            $url = $public_form->getUrl();
        } else {
            $url = admin_urls();
        }

        $result = url_join($url, $this->plugin->getRouteUri(), 'public', $fileName);
        // a short hash of the file's content (else the version of the plugin): a new file is a
        // new URL, also when an update keeps the version in config.json
        $version = $this->getAssetVersion(strval($fileName));
        return $version === '' ? $result : $result . (strpos($result, '?') === false ? '?' : '&') . 'ver=' . rawurlencode($version);
    }

    /**
     * The "ver" of a file's URL: the first 12 characters of the md5 of its content, or the
     * version of the plugin (config.json) when the file cannot be read.
     *
     * The version in config.json is not always raised with each change of a file, so a URL made
     * from it stayed the same after an update and the browser kept the old file (until Ctrl+F5).
     * Not the time of the file either: a plugin kept on S3 is copied to the local disk of each
     * server, and each copy has another time.
     *
     * @param string $fileName the path under the plugin's public folder (as css() / js() give it)
     * @return string
     */
    public function getAssetVersion(string $fileName): string
    {
        $version = strval($this->plugin->version ?? '');
        $fileName = str_replace('\\', '/', $fileName);
        if ($fileName === '' || in_array('..', explode('/', $fileName), true)) {
            return $version;
        }
        try {
            $base = $this->publicFullPath ?? $this->plugin->getFullPath('public');
            if (!is_string($base) || $base === '') {
                return $version;
            }
            $this->publicFullPath = $base;
            $hash = static::contentHash(path_join($base, ltrim($fileName, '/')));
        } catch (\Throwable $e) {
            $hash = null;
        }

        return $hash ?? $version;
    }

    /**
     * The first 12 characters of the md5 of a file's content, or null when it cannot be read.
     * Kept for the request, and in the cache under the file's path, time and size: the file is
     * read once after it changes, not on every page.
     *
     * @param string $file
     * @return string|null
     */
    public static function contentHash(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $mtime = @filemtime($file);
        $size = @filesize($file);
        if ($mtime === false || $size === false) {
            return null;
        }
        $key = $file . '|' . $mtime . '|' . $size;
        if (isset(static::$contentHashes[$key])) {
            return static::$contentHashes[$key];
        }

        $cacheKey = 'exment_plugin_asset_hash:' . md5($key);
        $hash = null;
        try {
            $hit = \Cache::get($cacheKey);
            if (is_string($hit) && preg_match('/\A[0-9a-f]{12}\z/', $hit) === 1) {
                $hash = $hit;
            }
        } catch (\Throwable $e) {
            // no working cache: read the file
        }
        if ($hash === null) {
            $md5 = @md5_file($file);
            if (!is_string($md5) || $md5 === '') {
                return null;
            }
            $hash = substr($md5, 0, 12);
            try {
                \Cache::put($cacheKey, $hash, 60 * 60 * 24 * 30);
            } catch (\Throwable $e) {
                // kept for this request only
            }
        }

        return static::$contentHashes[$key] = $hash;
    }
}
