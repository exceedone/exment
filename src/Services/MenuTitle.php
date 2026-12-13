<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\MenuType;

/**
 * The title of a menu Exment made, in the language of the user (ISS02858).
 *
 * admin_menu.title holds a text: the one of the language the site was installed in (or an update ran
 * in). A user who chose another language (7.2.4) kept reading the left menu in that first language.
 *
 * For the menus Exment itself made - the pages of the system (menu_type "system"), the groups
 * (menu_type "parent_node") and the tables the install makes (menu_type "table": base_info, user,
 * organization, information, mail_template, system_logs) - the title is shown in the language of the
 * user, as long as it is still a text Exment wrote: one of the titles the templates of the install
 * (system_template, templates/system_logs) or the language files (menu.system_definitions) have for
 * that menu, in any language. It is then answered from the same source in the language of the user, so a user in the
 * language the title was written in reads exactly the stored text.
 *
 * The language files (menu.system_definitions) name a menu by its menu_name, whatever its type: a table
 * or a custom menu an application made (e.g. the SaaS build, through its own language files) is shown in
 * the language of the user the same way, while its title is still one of those texts.
 *
 * A title somebody changed is no such text and is shown as it is. The menus of the other tables, of
 * the plugins and the custom ones are never touched.
 */
class MenuTitle
{
    /** the key of the titles in the cache of Laravel (with the times of the source files) */
    protected const CACHE_KEY = 'exment_menu_titles:';

    /** the titles of the install template, then the ones of the language files, then the menus named by a key of their own */
    protected const SOURCES = ['template', 'lang', 'keys'];

    /**
     * The menus an installer names with a lang key of its own (not menu.system_definitions):
     * "type|name" => key. The groups of MenuArranger are added from MenuArranger::TITLES (the
     * titles MenuArranger gives them, e.g. menu.arrange.title_master), with the titles of the
     * versions before as aliases. This source is read last: a title the install template or
     * menu.system_definitions knows (most of those aliases are there too) is answered by them,
     * as before; this one answers the rest (LINE, the safety check, a group MenuArranger renamed).
     */
    protected const KEYED = [
        MenuType::CUSTOM . '|line_link' => 'line.link_menu_title',
        MenuType::CUSTOM . '|safety_check' => 'safety.menu_title',
    ];

    /**
     * The titles menu.system_definitions gave a page of the system before (the wording of 8.0.0):
     * a menu that still has one of them is called as the page, in the language of the user.
     */
    public const RENAMED = [
        'system' => ['System Setting'],
        'feature' => ['Feature Management'],
        'loginuser' => ['LoginUser'],
        'role_group' => ['Role Group'],
    ];

    /** the types of the menus the language files (menu.system_definitions) name */
    protected const LANG_TYPES = [MenuType::SYSTEM, MenuType::PARENT_NODE, MenuType::TABLE, MenuType::CUSTOM];

    /** the templates the install (and the update) of Exment imports the menus of */
    protected const TEMPLATES = ['system_template', 'templates/system_logs'];

    /**
     * The known titles, for this request.
     *
     * @var array<string, array<string, array<int|string, string>>>|null "type|name" => source => locale => title (and "aliases" => the titles of the versions before)
     */
    protected static $known = null;

    /**
     * The rows of the menu with the titles in the language of the user.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param string|null $locale null: the language of the page
     * @return array<int, array<string, mixed>>
     */
    public static function localizeRows(array $rows, ?string $locale = null): array
    {
        foreach ($rows as $index => $row) {
            // the title the site gave this menu in the language (7.3, ISS02859), first
            $own = static::ownTitle($row, $locale);
            if ($own !== null) {
                $rows[$index]['title'] = $own;
                continue;
            }
            // a title of the install template: its text in the language (7.2.6)
            if (static::isTarget($row)) {
                $template = static::localize($row, $locale);
                if ($template !== array_get($row, 'title')) {
                    $rows[$index]['title'] = $template;
                    continue;
                }
            }
            // a menu of a table still called as its table: the name of the table in the language
            $table = static::tableTitle($row, $locale);
            if ($table !== null) {
                $rows[$index]['title'] = $table;
                continue;
            }
            // a menu of a plugin still called as its plugin: the name of the plugin in the language
            $plugin = static::pluginTitle($row, $locale);
            if ($plugin !== null) {
                $rows[$index]['title'] = $plugin;
            }
        }
        return $rows;
    }

    /**
     * The title of one menu as the menu of the pages shows it to the user (localizeRows()), also
     * on the menu settings, where the names are as stored (NameLocales::OFF_PATHS): the tree of
     * the menu settings shows it, the form edits the stored title.
     *
     * @param array<string, mixed> $row
     * @param string|null $locale null: the language of the page
     * @return mixed the stored title when nothing translates
     */
    public static function shownTitle(array $row, ?string $locale = null)
    {
        return NameLocales::shown(function () use ($row, $locale) {
            $rows = static::localizeRows([$row], $locale);
            return array_get($rows, '0.title');
        });
    }

    /**
     * The title of a menu of a plugin in a language, or null: the title the plugin gives the entry it
     * made (PluginMenuNames: menu_title of its language files) while the title is still one of
     * them, or the name of the plugin (Plugin::getPluginViewNameAttribute) while the title is still
     * the stored name of the plugin. Before this, the names the entry has itself
     * (name_locale_<locale>, ownTitle()).
     *
     * @param array<string, mixed> $row
     */
    protected static function pluginTitle(array $row, ?string $locale): ?string
    {
        if (strval(array_get($row, 'menu_type')) !== MenuType::PLUGIN || !NameLocales::active()) {
            return null;
        }
        $target = array_get($row, 'menu_target');
        $plugin = is_nullorempty($target) ? null : \Exceedone\Exment\Model\Plugin::getEloquent($target);
        if (!isset($plugin)) {
            return null;
        }
        // the entry an app made with its title (「資産のアプリ」 of ExmentAssets): the title the
        // plugin gives it in the language (an entry without name_locale_<locale> of its own, as
        // one the plugin made after its install)
        $own = \Exceedone\Exment\Services\Plugin\PluginMenuNames::title($plugin, array_get($row, 'title'), $locale ?? strval(app()->getLocale()));
        if ($own !== null) {
            return $own;
        }
        $stored = $plugin->storedViewName();
        if ($stored === '' || trim(strval(array_get($row, 'title'))) !== trim($stored)) {
            return null;
        }
        $options = $plugin->options;
        $title = NameLocales::pick(is_array($options) ? $options : null, null, $locale ?? strval(app()->getLocale()));
        return is_string($title) ? $title : null;
    }

    /**
     * The title a menu was given in a language (its options: name_locale_<locale>), or null.
     *
     * @param array<string, mixed> $row
     */
    protected static function ownTitle(array $row, ?string $locale): ?string
    {
        $options = array_get($row, 'options');
        if (is_string($options)) {
            $options = json_decode_ex($options, true);
        }
        if (!is_array($options) || !NameLocales::active()) {
            return null;
        }
        $title = NameLocales::pick($options, null, $locale ?? strval(app()->getLocale()));
        return is_string($title) ? $title : null;
    }

    /**
     * The name of the table in a language, for a menu of a table whose title is still the stored
     * name of the table (the join of Menu::allNodes gives both), or null.
     *
     * @param array<string, mixed> $row
     */
    protected static function tableTitle(array $row, ?string $locale): ?string
    {
        if (strval(array_get($row, 'menu_type')) !== MenuType::TABLE || !NameLocales::active()) {
            return null;
        }
        $stored = array_get($row, 'table_view_name');
        if (!is_string($stored) || $stored === '' || trim(strval(array_get($row, 'title'))) !== trim($stored)) {
            return null;
        }
        $options = array_get($row, 'table_options');
        if (is_string($options)) {
            $options = json_decode_ex($options, true);
        }
        $title = NameLocales::pick(is_array($options) ? $options : null, null, $locale ?? strval(app()->getLocale()));
        return is_string($title) ? $title : null;
    }

    /**
     * The title of a row of the menu in a language. The stored title when the menu is not one of
     * Exment, when the title was changed, or when that language has no title for it.
     *
     * @param array<string, mixed> $row menu_type, menu_name, title
     * @param string|null $locale null: the language of the page
     * @return mixed the stored title as it is when nothing translates
     */
    public static function localize(array $row, ?string $locale = null)
    {
        $stored = array_get($row, 'title');
        if (!is_string($stored) || !static::isTarget($row)) {
            return $stored;
        }
        $titles = array_get(static::known(), static::key($row));
        if (!is_array($titles)) {
            return $stored;
        }
        $locale = $locale ?? strval(app()->getLocale());
        $text = trim($stored);
        foreach (static::SOURCES as $source) {
            $byLocale = array_get($titles, $source, []);
            if (!is_array($byLocale)) {
                continue;
            }
            // a menu named by a key of its own also knows the titles of the versions before
            $aliases = $source === 'keys' ? (array) array_get($titles, 'aliases', []) : ($source === 'lang' ? (array) array_get($titles, 'lang_aliases', []) : []);
            if (!in_array($text, $byLocale, true) && !in_array($text, $aliases, true)) {
                continue;
            }
            $title = array_get($byLocale, $locale);
            // a language the source does not have: the stored text
            return is_string($title) && $title !== '' ? $title : $stored;
        }
        return $stored;
    }

    /**
     * Whether a row may be a menu Exment (or an application) made: a page of the system, a group, a
     * table or a custom menu (only the ones the templates of the install or the language files name
     * are known, see build()).
     *
     * @param array<string, mixed> $row
     */
    public static function isTarget(array $row): bool
    {
        $type = strval(array_get($row, 'menu_type'));
        return in_array($type, static::LANG_TYPES, true)
            && !is_nullorempty(array_get($row, 'menu_name'));
    }

    /**
     * Whether the title of a menu is answered here in each language (a menu of the install
     * templates or of the language files: "sales", "admin"...). A template gives its other menus
     * their names in the languages (TemplateImporter::addNameLocales, TemplateNames::applyMenus).
     *
     * @param array<string, mixed> $row menu_type, menu_name
     */
    public static function knows(array $row): bool
    {
        return static::isTarget($row) && array_key_exists(static::key($row), static::known());
    }

    /**
     * The languages Exment has (the folders of resources/lang).
     *
     * @return array<int, string>
     */
    public static function locales(): array
    {
        $locales = [];
        foreach (glob(static::packagePath('resources/lang') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $locales[] = basename($dir);
        }
        sort($locales);
        return $locales;
    }

    /**
     * Forget the known titles (the tests; a change of the source files changes the key by itself).
     */
    public static function reset(): void
    {
        static::$known = null;
    }

    /**
     * @return array<string, array<string, array<int|string, string>>>
     */
    protected static function known(): array
    {
        if (isset(static::$known)) {
            return static::$known;
        }
        $key = static::CACHE_KEY . static::sourceStamp();
        try {
            $known = \Exceedone\Exment\Services\PlainCache::remember($key, 86400, function () {
                return static::build();
            });
        } catch (\Throwable $ex) {
            // no cache that works: read the sources
            $known = null;
        }
        static::$known = is_array($known) ? $known : static::build();
        return static::$known;
    }

    /**
     * Read the titles of the install template and of the language files, in every language.
     *
     * @return array<string, array<string, array<int|string, string>>>
     */
    protected static function build(): array
    {
        $known = [];

        // the templates of the install: config.json is English, lang/<locale>/lang.json the other languages
        foreach (static::templateFiles() as $locale => $files) {
            foreach ($files as $file) {
                $json = is_file($file) ? json_decode(strval(file_get_contents($file)), true) : null;
                foreach ((array)array_get((array)$json, 'admin_menu', []) as $menu) {
                    if (!is_array($menu) || !static::isTarget($menu) || !is_string(array_get($menu, 'title')) || trim($menu['title']) === '') {
                        continue;
                    }
                    $known[static::key($menu)]['template'][$locale] = trim($menu['title']);
                }
            }
        }

        // the language files: the pages of the system and the groups an update adds (Menu::systemTitle),
        // and the menus an application names there (a table or a custom menu of the same menu_name)
        foreach (static::definitions() as $locale => $definitions) {
            foreach ($definitions as $name => $title) {
                if (!is_string($title) || trim($title) === '') {
                    continue;
                }
                foreach (static::LANG_TYPES as $type) {
                    $known[$type . '|' . $name]['lang'][$locale] = trim($title);
                }
            }
        }

        // the titles the language files gave the pages of the system before (RENAMED)
        foreach (static::RENAMED as $name => $before) {
            $known[MenuType::SYSTEM . '|' . $name]['lang_aliases'] = $before;
        }

        // the menus named by a key of their own: the groups MenuArranger renames, LINE and the safety check
        foreach (static::keyedTitles() as $key => $keyed) {
            $known[$key]['keys'] = $keyed['locales'];
            $known[$key]['aliases'] = $keyed['aliases'];
        }
        return $known;
    }

    /**
     * The menus named by a lang key of their own, in every language: "type|name" =>
     * locales (locale => title) and aliases (the titles of the versions before).
     *
     * @return array<string, array{locales: array<string, string>, aliases: array<int, string>}>
     */
    protected static function keyedTitles(): array
    {
        $keys = [];
        foreach (MenuArranger::TITLES as $name => [$aliases, $langKey]) {
            $type = $name === 'home' ? MenuType::SYSTEM : MenuType::PARENT_NODE;
            $keys[$type . '|' . $name] = [$langKey, $aliases];
        }
        foreach (static::KEYED as $key => $langKey) {
            $keys[$key] = [$langKey, []];
        }

        $all = [];
        foreach ($keys as $key => [$langKey, $aliases]) {
            $locales = [];
            foreach (static::locales() as $locale) {
                $title = trans('exment::exment.' . $langKey, [], $locale);
                if (is_string($title) && trim($title) !== '' && !str_starts_with($title, 'exment::')) {
                    $locales[$locale] = trim($title);
                }
            }
            if (count($locales) > 0) {
                $all[$key] = ['locales' => $locales, 'aliases' => $aliases];
            }
        }
        return $all;
    }

    /**
     * menu.system_definitions of each language (with the texts an application adds to the language files).
     *
     * @return array<string, array<mixed>>
     */
    protected static function definitions(): array
    {
        $all = [];
        foreach (static::locales() as $locale) {
            $definitions = trans('exment::exment.menu.system_definitions', [], $locale);
            if (is_array($definitions)) {
                $all[$locale] = $definitions;
            }
        }
        return $all;
    }

    /**
     * The files of the templates of the install, by language.
     *
     * @return array<string, array<int, string>>
     */
    protected static function templateFiles(): array
    {
        $files = [];
        foreach (static::TEMPLATES as $template) {
            $base = static::packagePath($template);
            $files['en'][] = $base . '/config.json';
            foreach (glob($base . '/lang/*/lang.json') ?: [] as $file) {
                $files[basename(dirname($file))][] = $file;
            }
        }
        return $files;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected static function key(array $row): string
    {
        return strval(array_get($row, 'menu_type')) . '|' . strval(array_get($row, 'menu_name'));
    }

    /**
     * The times of the source files: an update of Exment changes them, and the key with them. With the
     * texts of the language files, which an application may give from files of its own.
     */
    protected static function sourceStamp(): string
    {
        $stamp = [];
        $files = array_merge(
            array_merge(...array_values(static::templateFiles())),
            glob(static::packagePath('resources/lang') . '/*/exment.php') ?: []
        );
        foreach ($files as $file) {
            // one look at the file (the time and the size together)
            $stat = @stat($file);
            $stamp[] = $file . ':' . (is_array($stat) ? $stat['mtime'] . ':' . $stat['size'] : '0');
        }
        $stamp[] = md5(strval(json_encode(static::definitions())));
        $stamp[] = md5(strval(json_encode(static::keyedTitles())));
        $stamp[] = md5(strval(json_encode(static::RENAMED)));
        return md5(implode('|', $stamp));
    }

    protected static function packagePath(string $path): string
    {
        return dirname(__DIR__, 2) . '/' . $path;
    }
}
