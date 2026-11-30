<?php

namespace Exceedone\Exment\Services\TemplateImportExport;

use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Services\NameLocales;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * The names of the columns of the views of a template (the headers of a list, the axes of a
 * chart: view_column_name of custom_view_columns and custom_view_summaries) in the other
 * languages of the template, as name_locale_<locale> in their options.
 *
 * A template imported from now on gets them on its import (TemplateImporter::addNameLocales).
 * This gives them to the views a site imported before (a sales pack of 7.3.0 rc, the logs of
 * the system...): a column whose stored name is still one of the template's (in any of its
 * languages) gets the others. A name the site changed, and a name in a language the column has
 * already, are left as they are. It may run again.
 */
class TemplateViewNames
{
    const KINDS = [
        'custom_view_columns' => 'custom_view_columns',
        'custom_view_summaries' => 'custom_view_summaries',
    ];

    /**
     * Every template of Exment with languages.
     *
     * @return int how many columns got names
     */
    public static function applyAll(): int
    {
        $count = 0;
        foreach (File::directories(exment_package_path('templates')) as $dir) {
            $count += static::apply($dir);
        }
        return $count;
    }

    /**
     * One template folder.
     *
     * @return int how many columns got names
     */
    public static function apply(string $dir): int
    {
        $names = static::namesOf($dir);
        if ($names === []) {
            return 0;
        }
        $count = 0;
        NameLocales::raw(function () use ($names, &$count) {
            foreach ($names as $suuid => $kinds) {
                $view = CustomView::query()->where('suuid', $suuid)->first();
                if (!isset($view)) {
                    continue;
                }
                foreach (static::KINDS as $kind => $relation) {
                    foreach ($view->{$relation} ?? [] as $item) {
                        $stored = $item->getAttributes()['view_column_name'] ?? null;
                        if (!is_string($stored) || trim($stored) === '') {
                            continue;
                        }
                        $byLocale = static::find($kinds[$kind] ?? [], $stored);
                        if ($byLocale === null) {
                            continue;
                        }
                        $options = $item->options;
                        $options = is_array($options) ? $options : [];
                        $added = false;
                        foreach ($byLocale as $locale => $name) {
                            $key = NameLocales::key($locale);
                            if ($name === $stored || isset($options[$key])) {
                                continue;
                            }
                            $options[$key] = $name;
                            $added = true;
                        }
                        if ($added) {
                            DB::table($item->getTable())->where('id', $item->id)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
                            $count++;
                        }
                    }
                }
            }
        });
        return $count;
    }

    /**
     * The names of the columns of the views of a template: suuid => kind => [[locale => name], ...].
     *
     * @return array<string, array<string, array<int, array<string, string>>>>
     */
    public static function namesOf(string $dir): array
    {
        $config = static::read("$dir/config.json");
        if (!is_array($config)) {
            return [];
        }
        $configLocale = array_get($config, 'locale');
        $configLocale = is_string($configLocale) && preg_match('/\A[A-Za-z_]+\z/', $configLocale) === 1 ? $configLocale : 'en';
        $languages = [];
        foreach (File::glob("$dir/lang/*/lang.json") ?: [] as $file) {
            $lang = static::read($file);
            if (is_array($lang)) {
                $languages[basename(dirname($file))] = $lang;
            }
        }
        if ($languages === []) {
            return [];
        }

        $out = [];
        foreach ((array) array_get($config, 'custom_views', []) as $view) {
            $suuid = is_array($view) ? array_get($view, 'suuid') : null;
            if (!is_string($suuid) || $suuid === '') {
                continue;
            }
            foreach (array_keys(static::KINDS) as $kind) {
                foreach ((array) array_get($view, $kind, []) as $item) {
                    if (!is_array($item) || !is_string(array_get($item, 'view_column_name'))) {
                        continue;
                    }
                    $names = [$configLocale => strval($item['view_column_name'])];
                    foreach ($languages as $locale => $lang) {
                        $name = static::nameIn($lang, $suuid, $kind, $item);
                        if (isset($name)) {
                            $names[$locale] = $name;
                        }
                    }
                    if (count($names) > 1) {
                        $out[$suuid][$kind][] = $names;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * The name of the same column in lang.json (the same view, the same table and target).
     *
     * @param array<string, mixed> $lang
     * @param array<string, mixed> $item
     */
    protected static function nameIn(array $lang, string $suuid, string $kind, array $item): ?string
    {
        foreach ((array) array_get($lang, 'custom_views', []) as $view) {
            if (!is_array($view) || array_get($view, 'suuid') !== $suuid) {
                continue;
            }
            foreach ((array) array_get($view, $kind, []) as $other) {
                if (is_array($other)
                    && array_get($other, 'view_column_table_name') === array_get($item, 'view_column_table_name')
                    && array_get($other, 'view_column_target_name') === array_get($item, 'view_column_target_name')) {
                    $name = array_get($other, 'view_column_name');
                    return is_string($name) && trim($name) !== '' ? $name : null;
                }
            }
        }
        return null;
    }

    /**
     * The names of the column whose name in one of the languages is $stored.
     *
     * @param array<int, array<string, string>> $items
     * @return array<string, string>|null
     */
    protected static function find(array $items, string $stored): ?array
    {
        foreach ($items as $names) {
            if (in_array($stored, $names, true)) {
                return $names;
            }
        }
        return null;
    }

    /**
     * @return mixed
     */
    protected static function read(string $path)
    {
        return is_file($path) ? json_decode_ex(File::get($path), true) : null;
    }
}
