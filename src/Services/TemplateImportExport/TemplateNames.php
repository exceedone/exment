<?php

namespace Exceedone\Exment\Services\TemplateImportExport;

use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Services\NameLocales;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * What a template names in the other languages of the template, in the options of what it made:
 * - the names of the columns of its views (the headers of a list, the axes of a chart:
 *   view_column_name of custom_view_columns and custom_view_summaries): name_locale_<locale>
 * - the names of its tables and of their columns: name_locale_<locale>
 * - the description of its tables and of their columns: description_locale_<locale>
 * - the texts of the choices of its columns (select_valtext, the same values):
 *   select_item_valtext_locale_<locale>
 * - the labels of the buttons of its copies: label_locale_<locale>
 *
 * A template imported from now on gets them on its import (TemplateImporter::addNameLocales).
 * This gives them to what a site imported before (a sales pack of 7.3.0 rc, the logs of the
 * system...): what is still as the template has it (in any of its languages) gets the others.
 * What the site changed, and a language it has already, are left as they are. It may run again.
 */
class TemplateNames
{
    /**
     * The names an older version of a template gave (the site did not choose them): "table.column"
     * => the names. A column still with one of them gets the names of now in the other languages.
     */
    public const FORMER_NAMES = [
        // the total of the quotes of the sales pack, before "合計（税込）" (7.3.0 rc)
        'sales_quote.total' => ['合計'],
    ];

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
        return static::applyViews($dir) + static::applyTables($dir) + static::applyCopies($dir) + static::applyForms($dir)
            + static::applyMenus($dir);
    }

    /**
     * The titles of the groups and of the custom menus of one template folder (「総務」 of the
     * general affairs pack: "General affairs", "Hành chính"...), the same menu by its type and its
     * name, when the title is still as the template has it (in any of its languages). A title the
     * site changed, and a language the menu has already, are left as they are.
     *
     * @return int how many menus got titles
     */
    public static function applyMenus(string $dir): int
    {
        $versions = static::versions($dir);
        if (count($versions) < 2) {
            return 0;
        }
        $config = reset($versions);
        $count = 0;
        NameLocales::raw(function () use ($versions, $config, &$count) {
            foreach ((array) array_get($config, 'admin_menu', []) as $menu) {
                if (!TemplateImporter::takesNames($menu)) {
                    continue;
                }
                $model = \Exceedone\Exment\Model\Menu::query()->where('menu_type', $menu['menu_type'])->where('menu_name', $menu['menu_name'])->first();
                if (!isset($model)) {
                    continue;
                }
                $count += static::give($model, [
                    'name' => static::byLocale($versions, function ($v) use ($menu) {
                        $same = TemplateImporter::sameMenu($v, $menu);
                        return is_array($same) ? array_get($same, 'title') : null;
                    }),
                ], ['name' => $model->getAttributes()['title'] ?? null]);
            }
        });
        if ($count > 0) {
            \Exceedone\Exment\Model\System::clearCache();
        }
        return $count;
    }

    /**
     * The labels of the buttons of the copies of one template folder (the same copy: its suuid),
     * when the label is still as the template has it.
     *
     * @return int how many copies got labels
     */
    public static function applyCopies(string $dir): int
    {
        $versions = static::versions($dir);
        if (count($versions) < 2) {
            return 0;
        }
        $config = reset($versions);
        $count = 0;
        NameLocales::raw(function () use ($versions, $config, &$count) {
            foreach ((array) array_get($config, 'custom_copies', []) as $i => $copy) {
                $suuid = is_array($copy) ? array_get($copy, 'suuid') : null;
                if (!is_string($suuid) || $suuid === '') {
                    continue;
                }
                $model = \Exceedone\Exment\Model\CustomCopy::query()->where('suuid', $suuid)->first();
                if (!isset($model)) {
                    continue;
                }
                $options = $model->options;
                $count += static::give($model, [
                    'label' => static::byLocale($versions, fn ($v) => array_get($v, "custom_copies.$i.suuid") === $suuid ? array_get($v, "custom_copies.$i.options.label") : null),
                ], ['label' => is_array($options) ? array_get($options, 'label') : null]);
            }
        });
        return $count;
    }

    /**
     * The names of the columns of the views of one template folder.
     *
     * @return int how many columns got names
     */
    public static function applyViews(string $dir): int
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
     * The names of the blocks of the forms of one template folder (the box of the lines of a form:
     * "見積明細"), for the forms a site imported before: found by the suuid of the form and the table
     * of the block.
     *
     * @return int how many blocks got names
     */
    public static function applyForms(string $dir): int
    {
        $versions = static::versions($dir);
        if (count($versions) < 2) {
            return 0;
        }
        $config = reset($versions);
        $count = 0;
        DB::transaction(function () use ($versions, $config, &$count) {
            foreach ((array) array_get($config, 'custom_forms', []) as $f => $form) {
                $suuid = is_array($form) ? array_get($form, 'suuid') : null;
                if (!is_string($suuid) || $suuid === '') {
                    continue;
                }
                $formModel = \Exceedone\Exment\Model\CustomForm::query()->where('suuid', $suuid)->first();
                if (!isset($formModel)) {
                    continue;
                }
                foreach ((array) array_get($form, 'custom_form_blocks', []) as $b => $block) {
                    $target = is_array($block) ? array_get($block, 'form_block_target_table_name') : null;
                    $table = is_string($target) ? \Exceedone\Exment\Model\CustomTable::query()->where('table_name', $target)->first() : null;
                    if (!isset($table)) {
                        continue;
                    }
                    $blockModel = \Exceedone\Exment\Model\CustomFormBlock::query()->where('custom_form_id', $formModel->id)
                        ->where('form_block_target_table_id', $table->id)->first();
                    if (!isset($blockModel)) {
                        continue;
                    }
                    $same = fn ($v) => array_get($v, "custom_forms.$f.suuid") === $suuid
                        && array_get($v, "custom_forms.$f.custom_form_blocks.$b.form_block_target_table_name") === $target;
                    $count += static::give($blockModel, [
                        'name' => static::byLocale($versions, fn ($v) => $same($v) ? array_get($v, "custom_forms.$f.custom_form_blocks.$b.form_block_view_name") : null),
                    ], ['name' => $blockModel->getAttributes()['form_block_view_name'] ?? null]);
                }
            }
        });
        return $count;
    }

    /**
     * The description of the tables and of their columns, and the choices of the columns, of one
     * template folder.
     *
     * @return int how many tables and columns got something
     */
    public static function applyTables(string $dir): int
    {
        $versions = static::versions($dir);
        if (count($versions) < 2) {
            return 0;
        }
        $config = reset($versions);
        $count = 0;
        NameLocales::raw(function () use ($versions, $config, &$count) {
            foreach ((array) array_get($config, 'custom_tables', []) as $t => $table) {
                $name = is_array($table) ? array_get($table, 'table_name') : null;
                if (!is_string($name) || $name === '') {
                    continue;
                }
                $model = \Exceedone\Exment\Model\CustomTable::query()->where('table_name', $name)->first();
                if (!isset($model)) {
                    continue;
                }
                $sameTable = fn ($v) => array_get($v, "custom_tables.$t.table_name") === $name;
                $count += static::give($model, [
                    // the name of the table (a site that imported it before the names of the languages)
                    'name' => static::byLocale($versions, fn ($v) => $sameTable($v) ? array_get($v, "custom_tables.$t.table_view_name") : null),
                    'description' => static::byLocale($versions, fn ($v) => $sameTable($v) ? array_get($v, "custom_tables.$t.description") : null),
                ], [
                    'name' => $model->getAttributes()['table_view_name'] ?? null,
                    'description' => $model->getAttributes()['description'] ?? null,
                ]);

                foreach ((array) array_get($table, 'custom_columns', []) as $c => $column) {
                    $columnName = is_array($column) ? array_get($column, 'column_name') : null;
                    if (!is_string($columnName)) {
                        continue;
                    }
                    $columnModel = \Exceedone\Exment\Model\CustomColumn::query()->where('custom_table_id', $model->id)->where('column_name', $columnName)->first();
                    if (!isset($columnModel)) {
                        continue;
                    }
                    $same = fn ($v) => $sameTable($v) && array_get($v, "custom_tables.$t.custom_columns.$c.column_name") === $columnName;
                    $options = $columnModel->options;
                    $count += static::give($columnModel, [
                        'name' => static::byLocale($versions, fn ($v) => $same($v) ? array_get($v, "custom_tables.$t.custom_columns.$c.column_view_name") : null)
                            + static::formerNames("$name.$columnName"),
                        'description' => static::byLocale($versions, fn ($v) => $same($v) ? array_get($v, "custom_tables.$t.custom_columns.$c.description") : null),
                        'select_item_valtext' => strval($columnModel->column_type) === 'select_valtext'
                            ? static::byLocale($versions, fn ($v) => $same($v) ? array_get($v, "custom_tables.$t.custom_columns.$c.options.select_item_valtext") : null)
                            : [],
                    ], [
                        'name' => $columnModel->getAttributes()['column_view_name'] ?? null,
                        'description' => $columnModel->getAttributes()['description'] ?? null,
                        'select_item_valtext' => is_array($options) ? ($options['select_item_valtext'] ?? null) : null,
                    ]);
                }
            }
        });
        return $count;
    }

    /**
     * The former names of a column as "former_<n>" => name: give() takes a stored name equal to one
     * of them as the template's, and never writes them (their keys are not languages).
     *
     * @return array<string, string>
     */
    protected static function formerNames(string $key): array
    {
        $out = [];
        foreach (self::FORMER_NAMES[$key] ?? [] as $i => $name) {
            $out['former_' . $i] = $name;
        }
        return $out;
    }

    /**
     * Give a model the other languages of its fields that are still as the template has them.
     *
     * @param mixed $model a CustomTable, a CustomColumn or a CustomCopy
     * @param array<string, array<string, string>> $fields field => locale => value
     * @param array<string, mixed> $stored field => the stored value
     */
    protected static function give($model, array $fields, array $stored): int
    {
        $options = $model->options;
        $options = is_array($options) ? $options : [];
        $added = false;
        foreach ($fields as $field => $byLocale) {
            $mine = $stored[$field] ?? null;
            if (!is_string($mine) || trim($mine) === '' || !in_array(static::flat($mine), array_map([static::class, 'flat'], $byLocale), true)) {
                continue;
            }
            // matched only by a former name of the template (as "合計"): the site's language keeps the
            // name the site has, the other languages get the names of now
            $byFormer = !in_array(static::flat($mine), array_map([static::class, 'flat'], array_filter($byLocale, fn ($l) => !str_starts_with(strval($l), 'former_'), ARRAY_FILTER_USE_KEY)), true);
            $siteLocale = \Exceedone\Exment\Model\Menu::siteLocale();
            foreach ($byLocale as $locale => $value) {
                if (str_starts_with(strval($locale), 'former_')) {
                    continue;
                }
                if ($byFormer && strval($locale) === $siteLocale) {
                    continue;
                }
                // the name: name_locale_<locale> (as an import puts it); the other fields: <field>_locale_<locale>
                $key = $field === 'name' ? NameLocales::key($locale) : NameLocales::fieldKey($field, $locale);
                if (static::flat($value) === static::flat($mine) || isset($options[$key])) {
                    continue;
                }
                // the choices: only with the same values
                if ($field === 'select_item_valtext'
                    && \Exceedone\Exment\Model\CustomColumn::valtextKeys($value) !== \Exceedone\Exment\Model\CustomColumn::valtextKeys($mine)) {
                    continue;
                }
                $options[$key] = $value;
                $added = true;
            }
        }
        if (!$added) {
            return 0;
        }
        DB::table($model->getTable())->where('id', $model->id)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
        return 1;
    }

    /**
     * The template in each of its languages (config.json first, in the language it names), each
     * one merged as the import merges it (the order of config.json, the texts of the language).
     *
     * @return array<string, array<string, mixed>>
     */
    protected static function versions(string $dir): array
    {
        $config = static::read("$dir/config.json");
        if (!is_array($config)) {
            return [];
        }
        $configLocale = TemplateImporter::configLocale($config, $dir);
        $out = [$configLocale => $config];
        $importer = new class () extends TemplateImporter {
            /**
             * @param array<string, mixed> $config
             * @param array<string, mixed> $lang
             * @return array<string, mixed>
             */
            public function merged(array $config, array $lang): array
            {
                return $this->mergeTemplate($config, $lang);
            }
        };
        foreach (File::glob("$dir/lang/*/lang.json") ?: [] as $file) {
            $lang = static::read($file);
            $locale = basename(dirname($file));
            if (is_array($lang) && !isset($out[$locale])) {
                $out[$locale] = $importer->merged($config, $lang);
            }
        }
        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $versions
     * @return array<string, string> locale => value
     */
    protected static function byLocale(array $versions, callable $read): array
    {
        $out = [];
        foreach ($versions as $locale => $version) {
            $value = $read($version);
            if (is_string($value) && trim($value) !== '') {
                $out[$locale] = $value;
            }
        }
        return $out;
    }

    /** The same text whatever its line ends. */
    protected static function flat(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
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
        $configLocale = TemplateImporter::configLocale($config, $dir);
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
            foreach (static::KINDS as $kind => $relation) {
                $kind = strval($kind);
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
