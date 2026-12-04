<?php

namespace Exceedone\Exment\Services\Site;

use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\View;

/**
 * The themes of the site (ISS03011 stage 1). A theme is a folder with
 *
 * - theme.json: name, label, areas (only "site" in stage 1), parent (for a child theme), settings
 * - views/: the views it puts in place of Exment's, only those of ALLOWED_VIEWS
 * - assets/: its stylesheets, images and fonts (served by ThemeAssetController; theme.json "css"
 *   names the stylesheets put on the pages)
 *
 * The bundled theme "standard" is the look of Exment as it is: it puts no view in place. A theme
 * comes as a plugin of the type "theme", or from a folder of config('exment.site_theme_paths').
 *
 * With the feature "site_theme", on the screens of the site (not the settings, not the API), the
 * views are looked for in the child theme, then its parents, then Exment itself.
 */
class Theme
{
    public const STANDARD = 'standard';

    /**
     * The views a theme may put in place (the frame of the pages). The parts inside a page (the
     * fields of a form, the grids) are not: an update of Exment would break a theme that has them.
     * Paths under views/ of a theme.
     */
    public const ALLOWED_VIEWS = [
        'admin/index.blade.php',
        'admin/partials/header.blade.php',
        'admin/partials/sidebar.blade.php',
        'admin/partials/menu.blade.php',
        'admin/partials/footer.blade.php',
        'exment/auth/layout.blade.php',
    ];

    /** How many parents are followed at most (a loop of parents stops here). */
    protected const MAX_DEPTH = 3;

    /** @var array<int, string>|null the folders put in front of the views on this request */
    protected static $applied = null;

    /**
     * The name of the theme of the site (EXMENT_SITE_THEME; the screen to choose it is a later PR).
     */
    public static function activeName(): string
    {
        $forced = static::forcedName();
        if (!is_null($forced)) {
            return $forced;
        }
        try {
            $chosen = strval(\Exceedone\Exment\Model\System::site_theme());
        } catch (\Throwable $e) {
            $chosen = '';
        }
        return $chosen !== '' && !is_null(static::folder($chosen)) ? $chosen : static::STANDARD;
    }

    /**
     * The theme the server decides (EXMENT_SITE_THEME), or null: Appearance shows it read-only.
     */
    public static function forcedName(): ?string
    {
        $name = config('exment.site_theme');
        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * The themes that can be chosen: the bundled ones, the folders of site_theme_paths and the
     * active plugins of the type theme.
     *
     * @return array<string, array{name: string, label: string, description: string, parent: ?string, folder: string, source: string, problems: array<int, string>, outdated: array<int, string>}>
     */
    public static function available(): array
    {
        $names = [];
        foreach (glob(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $names[basename($dir)] = 'bundled';
        }
        $paths = config('exment.site_theme_paths', []);
        foreach (is_array($paths) ? $paths : [] as $name => $dir) {
            $names[strval($name)] = $names[strval($name)] ?? 'folder';
        }
        try {
            foreach (Plugin::getByPluginTypes(PluginType::THEME) as $plugin) {
                if ($plugin instanceof Plugin) {
                    $names[strval($plugin->plugin_name)] = $names[strval($plugin->plugin_name)] ?? 'plugin';
                }
            }
        } catch (\Throwable $e) {
            // no plugins table (the installer)
        }

        $themes = [];
        foreach ($names as $name => $source) {
            $folder = static::folder(strval($name));
            if (is_null($folder)) {
                continue;
            }
            $definition = static::definition($folder);
            $problems = static::disallowedViews($folder);
            $outdated = count($problems) === 0 ? static::outdatedViews($folder) : [];
            $themes[strval($name)] = [
                'name' => strval($name),
                'label' => static::localized($definition, 'label', strval($name)),
                'description' => static::localized($definition, 'description', ''),
                'parent' => isset($definition['parent']) && $definition['parent'] !== '' ? strval($definition['parent']) : null,
                'folder' => $folder,
                'source' => $source,
                'problems' => $problems,
                'outdated' => $outdated,
            ];
        }
        // standard first, then by name
        uksort($themes, function ($a, $b) {
            return [$a !== static::STANDARD, $a] <=> [$b !== static::STANDARD, $b];
        });
        return $themes;
    }

    /**
     * The folder of a theme, or null when there is no such theme.
     */
    public static function folder(string $name): ?string
    {
        if (!preg_match('/\A[a-z0-9_-]{1,64}\z/i', $name)) {
            return null;
        }
        $bundled = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . $name;
        if (is_file($bundled . DIRECTORY_SEPARATOR . 'theme.json')) {
            return $bundled;
        }
        $paths = config('exment.site_theme_paths', []);
        if (is_array($paths) && isset($paths[$name]) && is_file(strval($paths[$name]) . DIRECTORY_SEPARATOR . 'theme.json')) {
            return strval($paths[$name]);
        }
        try {
            $plugin = Plugin::getPluginByName($name);
            if ($plugin instanceof Plugin && $plugin->active_flg && $plugin->matchPluginType(PluginType::THEME)) {
                $dir = $plugin->getFullPath();
                if (is_string($dir) && is_file($dir . DIRECTORY_SEPARATOR . 'theme.json')) {
                    return $dir;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /**
     * theme.json of a theme folder ([] when it cannot be read).
     *
     * @return array<string, mixed>
     */
    public static function definition(string $folder): array
    {
        $json = json_decode(strval(@file_get_contents($folder . DIRECTORY_SEPARATOR . 'theme.json')), true);
        return is_array($json) ? $json : [];
    }

    /**
     * The folders of a theme and its parents, the child first.
     *
     * @return array<int, string>
     */
    public static function chain(string $name): array
    {
        $folders = [];
        for ($i = 0; $i < static::MAX_DEPTH && $name !== ''; $i++) {
            $folder = static::folder($name);
            if (is_null($folder) || in_array($folder, $folders, true)) {
                break;
            }
            $folders[] = $folder;
            $name = strval(static::definition($folder)['parent'] ?? '');
        }
        return $folders;
    }

    /**
     * The views of a theme folder that are not allowed ([] when it is good).
     *
     * @return array<int, string>
     */
    public static function disallowedViews(string $folder): array
    {
        $views = $folder . DIRECTORY_SEPARATOR . 'views';
        if (!is_dir($views)) {
            return [];
        }
        $bad = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($views) + 1));
            // a hidden file (.keep, .gitkeep) keeps a folder: not a view
            if (str_starts_with($file->getFilename(), '.')) {
                continue;
            }
            if (!in_array($relative, static::ALLOWED_VIEWS, true)) {
                $bad[] = $relative;
            }
        }
        sort($bad);
        return $bad;
    }

    /**
     * The file of Exment (or of the host, resources/views/vendor/admin) that a view of a theme puts
     * in place, without any theme in front ("admin/partials/footer.blade.php" => its path), or null.
     */
    public static function originalView(string $relative): ?string
    {
        $relative = str_replace('\\', '/', $relative);
        if (!in_array($relative, static::ALLOWED_VIEWS, true)) {
            return null;
        }
        [$namespace, $rest] = explode('/', $relative, 2);
        $finder = View::getFinder();
        if (!$finder instanceof \Illuminate\View\FileViewFinder) {
            return null;
        }
        $paths = static::$originalHints[$namespace] ?? array_values($finder->getHints()[$namespace] ?? []);
        foreach ($paths as $path) {
            // only the folders of Exment and the host, not a theme's (when one is applied now)
            if (in_array(rtrim(strval($path), '/\\'), array_map(fn ($a) => rtrim($a, '/\\'), static::$applied ?? []), true)) {
                continue;
            }
            $file = rtrim(strval($path), '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rest);
            if (is_file($file)) {
                return $file;
            }
        }
        return null;
    }

    /** The sha256 of a view (the line ends made \n, so a checkout on Windows gives the same). */
    public static function viewHash(string $file): string
    {
        return hash('sha256', str_replace("\r\n", "\n", strval(@file_get_contents($file))));
    }

    /**
     * The sha256 of the views of the frame as this Exment has them (relative path => sha256), for
     * theme.json "based_on" of a theme: what its views were made from.
     *
     * @return array<string, string>
     */
    public static function originalHashes(): array
    {
        $hashes = [];
        foreach (static::ALLOWED_VIEWS as $relative) {
            $file = static::originalView($relative);
            if (!is_null($file)) {
                $hashes[$relative] = static::viewHash($file);
            }
        }
        return $hashes;
    }

    /**
     * The views of a theme folder made from a view of Exment that has changed since (theme.json
     * "based_on" has the sha256 of the view it was made from, or a list of them, and Exment's is
     * none of them now): after
     * an update of Exment, the theme may need to take the change. Views without "based_on" are not
     * told (nothing to compare with).
     *
     * @return array<int, string>
     */
    public static function outdatedViews(string $folder): array
    {
        $basedOn = static::definition($folder)['based_on'] ?? [];
        if (!is_array($basedOn) || count($basedOn) === 0) {
            return [];
        }
        $outdated = [];
        foreach (static::ALLOWED_VIEWS as $relative) {
            $mine = $folder . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            // one sha256, or several (the view of Exment and the one of the host, both fine)
            $known = array_values(array_filter((array) ($basedOn[$relative] ?? []), 'is_string'));
            if (!is_file($mine) || count($known) === 0) {
                continue;
            }
            $original = static::originalView($relative);
            if (!is_null($original) && !in_array(static::viewHash($original), array_map('strtolower', $known), true)) {
                $outdated[] = $relative;
            }
        }
        return $outdated;
    }

    /**
     * Put the views of the theme in front of Exment's, on a screen of the site with the feature
     * on. Nothing on the settings, the API, or with the feature off. A theme with a view that is
     * not allowed is left out (told in the log).
     */
    public static function apply(): void
    {
        // the views as Exment has them, again (a process that answers many requests, e.g. the
        // tests or Octane, keeps the view finder)
        static::reset();
        if (!SiteMenu::enabled() || AreaMap::current() !== AreaMap::SITE) {
            return;
        }
        $chain = static::chain(static::activeName());
        // the parents first, so that the child ends in front
        foreach (array_reverse($chain) as $folder) {
            $bad = static::disallowedViews($folder);
            if (count($bad) > 0) {
                \Log::warning('A theme has views that it may not put in place; the theme is not used.', ['theme' => basename($folder), 'views' => $bad]);
                static::$applied = [];
                return;
            }
            foreach (['admin', 'exment'] as $namespace) {
                $dir = $folder . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . $namespace;
                if (is_dir($dir)) {
                    View::prependNamespace($namespace, $dir);
                    static::$applied[] = $dir;
                }
            }
        }
        // the views found before (the paths are kept by name) are looked for again
        $finder = View::getFinder();
        if ($finder instanceof \Illuminate\View\FileViewFinder) {
            $finder->flush();
        }
    }

    /**
     * The CSS variables of the theme (theme.json "variables", the parents first, the child over
     * them), only the variables of the modern design (--exm-ui-*, --exm-grid-*) and only values
     * that cannot leave the declaration. Empty when no theme is applied on this request.
     *
     * @param bool $login for the login page (an area of its own, with the look of the site)
     * @return array<string, string>
     */
    public static function variables(bool $login = false): array
    {
        if (!SiteMenu::enabled() || (!$login && AreaMap::current() !== AreaMap::SITE)) {
            return [];
        }
        $values = [];
        foreach (array_reverse(static::chain(static::activeName())) as $folder) {
            if (count(static::disallowedViews($folder)) > 0) {
                return [];
            }
            $variables = static::definition($folder)['variables'] ?? [];
            if (!is_array($variables)) {
                continue;
            }
            foreach ($variables as $name => $value) {
                if (static::isVariable(strval($name), $value)) {
                    $values[strval($name)] = trim(strval($value));
                }
            }
        }
        return $values;
    }

    /**
     * Whether a pair can be written as a CSS variable of the theme.
     *
     * @param mixed $value
     */
    public static function isVariable(string $name, $value): bool
    {
        if (!preg_match('/\A--exm-(ui|grid)-[a-z0-9-]{1,40}\z/', $name)) {
            return false;
        }
        if (!is_string($value) && !is_numeric($value)) {
            return false;
        }
        $value = trim(strval($value));
        // a color, a length, a font list: nothing that ends the declaration or the style element
        return $value !== '' && strlen($value) <= 200 && !preg_match('/[;{}<>\\\\]|\/\*|url\s*\(|expression\s*\(/i', $value);
    }

    /**
     * The style of the variables of the theme, after modern.css ('' when there are none). The
     * selector is stronger than the accents of the skins (.skin-red etc. on <body>), and leaves the
     * dark mode (body.exm-dark) its own values.
     */
    public static function variablesCss(bool $login = false): string
    {
        $values = static::variables($login);
        if (count($values) === 0) {
            return '';
        }
        $lines = [];
        foreach ($values as $name => $value) {
            $lines[] = '  ' . $name . ': ' . $value . ';';
        }
        $block = implode("\n", $lines);
        // the dark mode keeps its own values: chosen (body.exm-dark), or following a dark OS
        // (body.exm-dark-auto: the theme's values only while the OS is light)
        return ":root, :root body:not(.exm-dark):not(.exm-dark-auto) {\n" . $block . "\n}\n"
            . "@media (prefers-color-scheme: light) {\n:root body.exm-dark-auto {\n" . $block . "\n}\n}";
    }

    /**
     * The problems of a theme folder before it is installed (a plugin of the type theme), or []:
     * theme.json is there and is JSON, its name is a name, it has only the views it may put in
     * place, and its variables are variables of the design with safe values.
     *
     * @return array<int, string>
     */
    public static function checkFolder(string $folder): array
    {
        $file = $folder . DIRECTORY_SEPARATOR . 'theme.json';
        if (!is_file($file)) {
            return [strval(exmtrans('appearance.check.no_json'))];
        }
        $json = json_decode(strval(@file_get_contents($file)), true);
        if (!is_array($json)) {
            return [strval(exmtrans('appearance.check.bad_json'))];
        }
        $problems = [];
        $name = strval($json['name'] ?? '');
        if (!preg_match('/\A[a-z0-9_-]{1,64}\z/i', $name)) {
            $problems[] = strval(exmtrans('appearance.check.bad_name'));
        }
        $parent = $json['parent'] ?? null;
        if (!is_null($parent) && (!is_string($parent) || !preg_match('/\A[a-z0-9_-]{1,64}\z/i', $parent))) {
            $problems[] = strval(exmtrans('appearance.check.bad_parent'));
        }
        $bad = static::disallowedViews($folder);
        if (count($bad) > 0) {
            $problems[] = strval(exmtrans('appearance.theme.problems', ['views' => implode(', ', $bad)]));
        }
        $css = $json['css'] ?? [];
        if (!is_array($css) || count(array_filter($css, fn ($p) => !is_string($p) || !preg_match('#\A[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*\.css\z#', $p))) > 0) {
            $problems[] = strval(exmtrans('appearance.check.bad_css'));
        }
        $variables = $json['variables'] ?? [];
        if (!is_array($variables)) {
            $problems[] = strval(exmtrans('appearance.check.bad_variables', ['names' => 'variables']));
        } else {
            $badVariables = [];
            foreach ($variables as $key => $value) {
                if (!static::isVariable(strval($key), $value)) {
                    $badVariables[] = strval($key);
                }
            }
            if (count($badVariables) > 0) {
                $problems[] = strval(exmtrans('appearance.check.bad_variables', ['names' => implode(', ', $badVariables)]));
            }
        }
        return $problems;
    }

    /**
     * A child theme of a theme, as the files of a plugin of the type theme (path => content), to
     * be zipped and downloaded. Nothing is written on the server.
     *
     * @return array<string, string>
     */
    public static function childFiles(string $parent): array
    {
        $name = substr($parent . '_child', 0, 64);
        $label = strval(static::definition(strval(static::folder($parent)))['label'] ?? $parent);
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $readme = '# ' . $name . "\n\n"
            . 'A child theme of `' . $parent . '`. Put in `views/` only the views of the frame that you change ('
            . implode(', ', static::ALLOWED_VIEWS) . "), and set colors with `variables` in theme.json (the CSS variables --exm-ui-* of the modern design).\n"
            . "`based_on` in theme.json has the sha256 of Exment's views when this was made: when an update of Exment changes a view you copied, the appearance page tells you (take the change, then put the new sha256 there).\n"
            . "Zip this folder and add it on the plugins page.\n";
        return [
            'config.json' => strval(json_encode([
                'plugin_name' => $name,
                'plugin_view_name' => $label . ' (child)',
                'description' => 'A child theme of ' . $parent,
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'version' => '1.0.0',
                'plugin_type' => 'theme',
            ], $flags)) . "\n",
            'theme.json' => strval(json_encode([
                'name' => $name,
                'label' => $label . ' (child)',
                'description' => '',
                'areas' => ['site'],
                'parent' => $parent,
                'variables' => new \stdClass(),
                'css' => ['style.css'],
                'settings' => new \stdClass(),
                // the views of the frame of this Exment: a view copied into views/ is told on the
                // appearance page when Exment's changes in an update
                'based_on' => static::originalHashes() ?: new \stdClass(),
            ], $flags)) . "\n",
            'views/admin/partials/.keep' => '',
            'assets/style.css' => "/* the styles of " . $name . " (after the variables of the theme) */\n",
            'README.md' => $readme,
        ];
    }

    /**
     * The files of assets/ a theme may serve, by extension: the type sent. Nothing that runs
     * (no JavaScript, no HTML): a theme is the look of the site.
     */
    public const ASSET_TYPES = [
        'css' => 'text/css; charset=UTF-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
    ];

    /**
     * The file of assets/ of the active theme (the child first, then its parents) for a path, or
     * null: only the active theme and its parents, only the types of ASSET_TYPES, only a file
     * inside assets/ (no "..", no hidden file).
     */
    public static function assetFile(string $theme, string $path): ?string
    {
        if ($theme !== static::activeName() || !preg_match('#\A[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*\.[A-Za-z0-9]{1,5}\z#', $path)) {
            return null;
        }
        if (!array_key_exists(strtolower(pathinfo($path, PATHINFO_EXTENSION)), static::ASSET_TYPES)) {
            return null;
        }
        foreach (static::chain($theme) as $folder) {
            if (count(static::disallowedViews($folder)) > 0) {
                return null;
            }
            $base = realpath($folder . DIRECTORY_SEPARATOR . 'assets');
            $file = $base === false ? false : realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));
            if ($base !== false && $file !== false && is_file($file) && str_starts_with($file, rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * The address of a file of assets/ of the active theme (anyone may read it: the login page
     * uses it too), with the time of the file so that a new one is read again; null when there is
     * no such file.
     */
    public static function assetUrl(string $path): ?string
    {
        $theme = static::activeName();
        $file = static::assetFile($theme, $path);
        if (is_null($file)) {
            return null;
        }
        return admin_url('theme-assets/' . $theme . '/' . $path) . '?v=' . substr(md5(strval(@filemtime($file)) . $file), 0, 8);
    }

    /**
     * The stylesheets of the theme (theme.json "css": paths under assets/), the parents first,
     * after its variables: on the screens of the site and on the login page, with the feature on.
     *
     * @param bool $login for the login page (an area of its own, with the look of the site)
     * @return array<int, string>
     */
    public static function cssUrls(bool $login = false): array
    {
        if (!SiteMenu::enabled() || (!$login && AreaMap::current() !== AreaMap::SITE)) {
            return [];
        }
        $urls = [];
        foreach (array_reverse(static::chain(static::activeName())) as $folder) {
            if (count(static::disallowedViews($folder)) > 0) {
                return [];
            }
            $css = static::definition($folder)['css'] ?? [];
            foreach (is_array($css) ? $css : [] as $path) {
                $url = is_string($path) && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'css' ? static::assetUrl($path) : null;
                if (!is_null($url) && !in_array($url, $urls, true)) {
                    $urls[] = $url;
                }
            }
        }
        return $urls;
    }

    /** @var array<string, array<int, string>>|null the folders of the namespaces before a theme */
    protected static $originalHints = null;

    /**
     * Put the folders of the views back as Exment has them.
     */
    public static function reset(): void
    {
        $finder = View::getFinder();
        if (!$finder instanceof \Illuminate\View\FileViewFinder) {
            static::$applied = [];
            return;
        }
        $hints = $finder->getHints();
        if (is_null(static::$originalHints)) {
            static::$originalHints = [
                'admin' => array_values($hints['admin'] ?? []),
                'exment' => array_values($hints['exment'] ?? []),
            ];
        }
        if (count(static::$applied ?? []) > 0) {
            foreach (static::$originalHints as $namespace => $paths) {
                if (count($paths) > 0) {
                    $finder->replaceNamespace($namespace, $paths);
                }
            }
            $finder->flush();
        }
        static::$applied = [];
    }

    /**
     * The folders put in front of the views on this request (for the tests and the screen).
     *
     * @return array<int, string>
     */
    public static function applied(): array
    {
        return static::$applied ?? [];
    }

    /**
     * The kinds of the values a theme lets the administrators set (theme.json "settings", ISS03027),
     * with their limit: the length of a text, the number of links.
     */
    public const SETTING_TYPES = ['text' => 200, 'textarea' => 2000, 'url' => 2000, 'links' => 10];

    /**
     * The values a theme lets the administrators set (theme.json "settings": a key, its "type",
     * "label" / "label_<locale>", "help", "default"), its parents' first, the child's over them.
     * A key is lower case letters, digits and _; an unknown type is left out.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function settingDefinitions(?string $name = null): array
    {
        $name = $name ?? static::activeName();
        $definitions = [];
        foreach (array_reverse(static::chain($name)) as $folder) {
            $settings = static::definition($folder)['settings'] ?? [];
            if (!is_array($settings)) {
                continue;
            }
            foreach ($settings as $key => $definition) {
                $key = strval($key);
                // a definition is an object ({"type": ...}); a plain value or a list (the Corporate
                // theme of 7.3.3 wrote its footer links so) is not one
                if (!preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $key) || !is_array($definition) || array_is_list($definition)) {
                    continue;
                }
                $type = strval($definition['type'] ?? 'text');
                if (!array_key_exists($type, static::SETTING_TYPES)) {
                    continue;
                }
                $definition['type'] = $type;
                $definition['label'] = static::localized($definition, 'label', $key);
                $definition['help'] = static::localized($definition, 'help', '');
                $definitions[$key] = $definition;
            }
        }
        return $definitions;
    }

    /**
     * The values of the settings of a theme (the active one by default): what the administrators
     * saved, else the default of theme.json, each cleaned for its type. A view of a theme reads them
     * with Theme::setting('footer_links') and writes them escaped ({{ }}).
     *
     * @return array<string, mixed>
     */
    public static function settings(?string $name = null): array
    {
        $name = $name ?? static::activeName();
        $all = static::storedSettings();
        $stored = is_array($all[$name] ?? null) ? $all[$name] : [];
        $values = [];
        foreach (static::settingDefinitions($name) as $key => $definition) {
            $value = array_key_exists($key, $stored) ? $stored[$key] : ($definition['default'] ?? null);
            $values[$key] = static::cleanSetting($definition['type'], $value);
        }
        return $values;
    }

    /**
     * One value of the settings of the active theme, or $default when the theme has no such setting.
     *
     * @param mixed $default
     * @return mixed
     */
    public static function setting(string $key, $default = null)
    {
        $values = static::settings();
        return array_key_exists($key, $values) ? $values[$key] : $default;
    }

    /**
     * The saved settings of all the themes, as arrays (the system settings give JSON as objects).
     *
     * @return array<string, mixed>
     */
    protected static function storedSettings(): array
    {
        $all = json_decode(strval(json_encode(System::site_theme_settings() ?? [])), true);
        return is_array($all) ? $all : [];
    }

    /**
     * The values a view of a theme may use (ISS03027), the same on every request of every user:
     * a view is put in front of Exment's own and may later be written out as a static page, so it
     * reads nothing of the request or of the user from here (the user's name, the menu: the
     * partials of Exment that the theme keeps, or JavaScript on the page). Write them escaped.
     *
     * - site_name, site_name_short: the system settings
     * - logo, logo_mini: the URLs of the logos of the system settings ('' when not set)
     * - year: this year (for a copyright)
     * - settings: Theme::settings() of the active theme (theme.json "settings")
     *
     * @return array{site_name: string, site_name_short: string, logo: string, logo_mini: string, year: string, settings: array<string, mixed>}
     */
    public static function values(): array
    {
        return [
            'site_name' => strval(System::site_name()),
            'site_name_short' => strval(System::site_name_short()),
            'logo' => strval(System::site_logo() ?? ''),
            'logo_mini' => strval(System::site_logo_mini() ?? ''),
            'year' => date('Y'),
            'settings' => static::settings(),
        ];
    }

    /**
     * Save the settings of a theme: only its keys, each cleaned for its type. A key not given keeps
     * its value.
     *
     * @param array<string, mixed> $input
     */
    public static function saveSettings(string $name, array $input): void
    {
        $values = [];
        foreach (static::settingDefinitions($name) as $key => $definition) {
            if (array_key_exists($key, $input)) {
                $values[$key] = static::cleanSetting($definition['type'], $input[$key]);
            }
        }
        $all = static::storedSettings();
        $all[$name] = array_merge(is_array($all[$name] ?? null) ? $all[$name] : [], $values);
        System::site_theme_settings($all);
    }

    /**
     * A value made fit for its type: a text on one line, cut to its length; a URL of http(s) or of
     * this site (else ''); links as a list of label and URL (a link without both is left out).
     *
     * @param mixed $value
     * @return mixed
     */
    public static function cleanSetting(string $type, $value)
    {
        if ($type === 'links') {
            $links = [];
            foreach (is_array($value) ? $value : [] as $link) {
                if (!is_array($link)) {
                    continue;
                }
                $label = static::cleanSetting('text', $link['label'] ?? '');
                $url = static::cleanUrl($link['url'] ?? null);
                if ($label === '' || is_null($url)) {
                    continue;
                }
                $links[] = ['label' => $label, 'url' => $url];
                if (count($links) >= static::SETTING_TYPES['links']) {
                    break;
                }
            }
            return $links;
        }
        if ($type === 'url') {
            return static::cleanUrl($value) ?? '';
        }
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }
        $text = strval($value);
        if ($type === 'text') {
            $text = str_replace(["\r\n", "\r", "\n"], ' ', $text);
        } else {
            $text = str_replace("\r\n", "\n", $text);
        }
        return mb_substr(trim($text), 0, static::SETTING_TYPES[$type] ?? 200);
    }

    /**
     * A URL a theme may link to: http(s)://host..., a path of this site (/...) or a place on the
     * page (#...), nothing else (no javascript:, no //host), no space or quote. Null when it is not one.
     *
     * @param mixed $value
     */
    public static function cleanUrl($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $url = trim($value);
        if ($url === '' || strlen($url) > static::SETTING_TYPES['url'] || preg_match('/[\s"\'<>\\\\`]/', $url)) {
            return null;
        }
        if (preg_match('#\Ahttps?://[^/]#i', $url) || preg_match('#\A/(?![/\\\\])#', $url) || str_starts_with($url, '#')) {
            return $url;
        }
        return null;
    }

    /**
     * Links written one on a line as "label | URL" (the field of Appearance), as a list.
     *
     * @return array<int, array{label: string, url: string}>
     */
    public static function parseLinks(string $text): array
    {
        $links = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $at = strrpos($line, '|');
            if ($at === false) {
                continue;
            }
            $links[] = ['label' => trim(substr($line, 0, $at)), 'url' => trim(substr($line, $at + 1))];
        }
        return $links;
    }

    /**
     * Links as the text of the field of Appearance ("label | URL", one on a line).
     *
     * @param mixed $links
     */
    public static function formatLinks($links): string
    {
        $lines = [];
        foreach (is_array($links) ? $links : [] as $link) {
            if (is_array($link)) {
                $lines[] = strval($link['label'] ?? '') . ' | ' . strval($link['url'] ?? '');
            }
        }
        return implode("\n", $lines);
    }

    /**
     * A text of theme.json in the language of the screen: "label_<locale>" / "description_<locale>"
     * (as "label_vi", "label_zh_CN"), else the text without a language.
     *
     * @param array<string, mixed> $definition
     */
    public static function localized(array $definition, string $key, string $default): string
    {
        $locale = strval(app()->getLocale());
        foreach ([$locale, explode('_', str_replace('-', '_', $locale))[0]] as $l) {
            $value = $definition[$key . '_' . $l] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
        $value = $definition[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : $default;
    }
}
