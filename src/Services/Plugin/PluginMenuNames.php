<?php

namespace Exceedone\Exment\Services\Plugin;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\NameLocales;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The titles of the entries a plugin makes in the left menu (menu_type "plugin": 「資産のアプリ」 of
 * ExmentAssets, 「総務」 of ExmentGA...), in the language of the user.
 *
 * The apps make their entry themselves (their Menu.php) with the title in the language of the site,
 * so a user of another language read it in that language. The plugin gives the title in each
 * language: menu_title in its language files (resources/lang/<locale>/<file>.php), or
 * menu_title_<locale> in config.json. The install keeps them in the options of the plugin
 * (menu_title_locale_<locale>), and:
 * - the entries of the plugin whose title is still one of them get the names of the languages they
 *   have none in (name_locale_<locale> of their options, as Menu.php of ExmentGA gives them);
 * - MenuTitle shows such an entry in the language of the user, also one the plugin makes later.
 * A title the site changed is the site's own and stays as it is in every language.
 */
class PluginMenuNames
{
    /** The field of the options of the plugin: menu_title_locale_<locale> (NameLocales::fieldKey). */
    public const FIELD = 'menu_title';

    /** A folder of a language (en, vi, zh_CN). */
    protected const LOCALE_PATTERN = '/\A[a-z]{2,3}(?:_[A-Za-z]{2,4})?\z/';

    /**
     * The titles a plugin gives its entry of the menu, from the files of the plugin: locale => title.
     * menu_title of the language files (the file named as the plugin first: ga.php of ExmentGA,
     * crm.php of ExmentCRM), then menu_title_<locale> of config.json over them.
     *
     * @param string $dir the folder of the plugin (config.json is there)
     * @param array<string, mixed> $json config.json
     * @return array<string, string>
     */
    public static function read(string $dir, array $json): array
    {
        $names = [];
        $own = strtolower(strval(preg_replace('/\Aexment/i', '', strval(array_get($json, 'plugin_name')))));
        foreach (glob(path_join($dir, 'resources', 'lang', '*'), GLOB_ONLYDIR) ?: [] as $localeDir) {
            $locale = basename($localeDir);
            if (preg_match(static::LOCALE_PATTERN, $locale) !== 1) {
                continue;
            }
            $files = glob(path_join($localeDir, '*.php')) ?: [];
            usort($files, function ($a, $b) use ($own) {
                $ownA = strtolower(basename($a, '.php')) === $own ? 0 : 1;
                $ownB = strtolower(basename($b, '.php')) === $own ? 0 : 1;
                return $ownA <=> $ownB ?: strcmp($a, $b);
            });
            foreach ($files as $file) {
                $title = static::titleOf($file);
                if ($title !== null) {
                    $names[$locale] = $title;
                    break;
                }
            }
        }
        foreach ($json as $key => $value) {
            if (is_string($value) && trim($value) !== ''
                && preg_match('/\A' . static::FIELD . '_([a-z]{2,3}(?:_[A-Za-z]{2,4})?)\z/', strval($key), $m) === 1) {
                $names[$m[1]] = $value;
            }
        }
        ksort($names);
        return $names;
    }

    /**
     * The titles of the menu of the plugin from its files as they are on the server now (the update
     * of a site that installed it before), or null when they cannot be read.
     *
     * @return array<string, string>|null
     */
    public static function readInstalled(Plugin $plugin): ?array
    {
        try {
            $dir = $plugin->getLocalFullPath();
            $config = path_join($dir, 'config.json');
            $text = is_file($config) ? file_get_contents($config) : $plugin->getPluginFiledata('config.json');
            $json = json_decode(strval($text), true);
            return is_array($json) ? static::read($dir, $json) : null;
        } catch (\Throwable $e) {
            // the files are not there (or the disk is not reachable)
            return null;
        }
    }

    /**
     * menu_title of a language file of the plugin, or null.
     */
    protected static function titleOf(string $file): ?string
    {
        ob_start();
        try {
            $lines = (static function (string $__file) {
                return require $__file;
            })($file);
        } catch (\Throwable $e) {
            return null;
        } finally {
            ob_end_clean();
        }
        $title = is_array($lines) ? ($lines[static::FIELD] ?? null) : null;
        return is_string($title) && trim($title) !== '' ? $title : null;
    }

    /**
     * The options of the plugin with the titles (menu_title_locale_<locale>). The ones of a version
     * before that this one no longer gives are null (the saving of the options would put a key left
     * out back).
     *
     * @param array<string, mixed> $options
     * @param array<string, string> $names
     * @return array<string, mixed>
     */
    public static function options(array $options, array $names): array
    {
        $prefix = NameLocales::fieldKey(static::FIELD, '');
        foreach (array_keys($options) as $key) {
            if (str_starts_with(strval($key), $prefix)) {
                $options[$key] = null;
            }
        }
        foreach ($names as $locale => $name) {
            $options[NameLocales::fieldKey(static::FIELD, strval($locale))] = $name;
        }
        return $options;
    }

    /**
     * The titles the install kept in the options of the plugin: locale => title.
     *
     * @return array<string, string>
     */
    public static function of(Plugin $plugin): array
    {
        $options = $plugin->options;
        $prefix = NameLocales::fieldKey(static::FIELD, '');
        $names = [];
        foreach (is_array($options) ? $options : [] as $key => $value) {
            if (str_starts_with(strval($key), $prefix) && is_string($value) && trim($value) !== '') {
                $names[substr(strval($key), strlen($prefix))] = $value;
            }
        }
        ksort($names);
        return $names;
    }

    /**
     * Whether a title is one the plugin gives its entry (in any language).
     *
     * @param array<string, string> $names
     * @param mixed $title
     */
    public static function isPluginTitle(array $names, $title): bool
    {
        $title = trim(strval($title));
        if ($title === '') {
            return false;
        }
        foreach ($names as $name) {
            if (trim($name) === $title) {
                return true;
            }
        }
        return false;
    }

    /**
     * The title of an entry of the plugin in a language, while its title is one the plugin gives;
     * else (a title the site changed, a language the plugin has no title in) null.
     *
     * @param mixed $title the title of the entry
     */
    public static function title(Plugin $plugin, $title, string $locale): ?string
    {
        $names = static::of($plugin);
        if (!static::isPluginTitle($names, $title)) {
            return null;
        }
        $name = $names[$locale] ?? null;
        return is_string($name) && trim($name) !== '' ? $name : null;
    }

    /**
     * Give the entries of the plugin in the menu (menu_type "plugin" of the plugin) whose title is
     * still one the plugin gives the names of the languages they have none in (name_locale_<locale>,
     * as Menu.php of ExmentGA). A name the site gave in a language and a title the site changed stay.
     * It may run again.
     *
     * @param array<string, string>|null $names null: the ones kept in the options of the plugin
     * @return int how many entries got names
     */
    public static function applyMenus(Plugin $plugin, ?array $names = null): int
    {
        $names = $names ?? static::of($plugin);
        if (count($names) === 0 || !Schema::hasTable('admin_menu')) {
            return 0;
        }
        $count = 0;
        $menus = DB::table('admin_menu')->where('menu_type', MenuType::PLUGIN)
            ->where('menu_target', strval($plugin->id))->get(['id', 'title', 'options']);
        foreach ($menus as $menu) {
            if (static::giveNames($menu, $names)) {
                $count++;
            }
        }
        if ($count > 0) {
            System::clearCache();
        }
        return $count;
    }

    /**
     * For a plugin that makes its own entry in the menu (its Menu.php): make it, or give the one it
     * made before its names, with the title in each language. The title of a new entry is the one of
     * the language of the site (else English, else the first); every language gets
     * name_locale_<locale>. An entry that is there keeps its title and its place; while its title is
     * still one of $names it gets the names of the languages it has none in (a title the site changed
     * and a name the site gave stay). The titles are kept in the options of the plugin too
     * (menu_title_locale_<locale>), so MenuTitle shows them. It may run on every request: it writes
     * only what changed.
     *
     *     \Exceedone\Exment\Services\Plugin\PluginMenuNames::ensure($plugin, 'exment_assets', [
     *         'ja' => '資産のアプリ', 'en' => 'Assets app',
     *     ], ['group' => 'asset', 'icon' => 'fa-cubes', 'order' => 1]);
     *
     * @param string $menuName menu_name of the entry (one name for each entry of the plugin)
     * @param array<string, string> $names locale => title
     * @param array<string, mixed> $menu for a new entry: group (a group of the menu, Menu::groupParentId), icon, order
     * @return int|null the id of the entry, null when there is no title or no menu
     */
    public static function ensure(Plugin $plugin, string $menuName, array $names, array $menu = []): ?int
    {
        $names = array_filter($names, function ($name, $locale) {
            return trim(strval($name)) !== '' && preg_match(static::LOCALE_PATTERN, strval($locale)) === 1;
        }, ARRAY_FILTER_USE_BOTH);
        if (count($names) === 0 || $menuName === '' || !Schema::hasTable('admin_menu')) {
            return null;
        }
        ksort($names);

        // the titles in the options of the plugin (MenuTitle reads them there)
        $kept = static::of($plugin);
        $merged = array_merge($kept, $names);
        ksort($merged);
        if ($merged !== $kept) {
            $options = $plugin->options;
            $options = array_filter(static::options(is_array($options) ? $options : [], $merged), function ($v) {
                return $v !== null;
            });
            DB::table('plugins')->where('id', $plugin->id)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
            $plugin->options = $options;
            System::clearCache();
        }

        $row = DB::table('admin_menu')->where('menu_type', MenuType::PLUGIN)->where('menu_name', $menuName)->first(['id', 'title', 'options']);
        if (isset($row)) {
            if (static::giveNames($row, $names)) {
                System::clearCache();
            }
            return intval($row->id);
        }

        $site = \Exceedone\Exment\Services\UserLocale::siteDefault();
        $title = $names[$site] ?? $names['en'] ?? reset($names);
        $group = array_get($menu, 'group');
        $parentId = is_string($group) && $group !== '' ? \Exceedone\Exment\Model\Menu::groupParentId($group) : null;
        $options = [];
        foreach ($names as $locale => $name) {
            $options[NameLocales::key(strval($locale))] = $name;
        }
        $id = DB::table('admin_menu')->insertGetId([
            'parent_id' => $parentId ?? 0,
            'order' => intval(array_get($menu, 'order', isset($parentId) ? 1 : 30)),
            'title' => $title,
            'icon' => strval(array_get($menu, 'icon', 'fa-cube')),
            'uri' => '',
            'menu_type' => MenuType::PLUGIN,
            'menu_name' => $menuName,
            'menu_target' => strval($plugin->id),
            'options' => json_encode($options, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        System::clearCache();
        return intval($id);
    }

    /**
     * One entry: the names of the languages it has none in, while its title is one of $names.
     *
     * @param object $menu a row of admin_menu (id, title, options)
     * @param array<string, string> $names
     * @return bool whether it got names
     */
    protected static function giveNames($menu, array $names): bool
    {
        if (!static::isPluginTitle($names, data_get($menu, 'title'))) {
            return false;
        }
        $options = json_decode(strval(data_get($menu, 'options') ?? ''), true);
        $options = is_array($options) ? $options : [];
        $new = $options;
        foreach ($names as $locale => $name) {
            $key = NameLocales::key(strval($locale));
            if (!isset($new[$key]) || !is_string($new[$key]) || trim($new[$key]) === '') {
                $new[$key] = $name;
            }
        }
        if ($new === $options) {
            return false;
        }
        DB::table('admin_menu')->where('id', data_get($menu, 'id'))->update(['options' => json_encode($new, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        return true;
    }
}
