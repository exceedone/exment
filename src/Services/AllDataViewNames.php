<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Enums\ViewKindType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The "all data" view a table gets by itself ("全件ビュー", "All data view"...) is named in the
 * language of the page that made it. It gets the names of the other languages of Exment in its
 * options (name_locale_<locale>), as the tables of a template do, so that a page in Vietnamese reads
 * "Chế độ xem : Tất cả dữ liệu" and not "全件ビュー".
 *
 * A view whose name a site changed is left as it is: only a name that is still the name of Exment
 * in one of its languages gets the others.
 */
class AllDataViewNames
{
    public const KEY = 'custom_view.alldata_view_name';

    /**
     * The name of the "all data" view in each language of Exment.
     *
     * @return array<string, string> locale => name
     */
    public static function names(): array
    {
        $names = [];
        foreach (UserLocale::installed() as $locale) {
            $name = trans("exment::exment." . static::KEY, [], $locale);
            if (is_string($name) && $name !== '' && $name !== 'exment::exment.' . static::KEY) {
                $names[$locale] = $name;
            }
        }
        return $names;
    }

    /**
     * The options with the names of the other languages, for a view named $stored. Null when the
     * name is not one of Exment's (the site changed it) or nothing is to be added.
     *
     * @param array<string, mixed>|null $options
     * @return array<string, mixed>|null
     */
    public static function give(?array $options, ?string $stored): ?array
    {
        $names = static::names();
        if (!is_string($stored) || !in_array($stored, $names, true)) {
            return null;
        }
        $options = $options ?? [];
        $added = false;
        foreach ($names as $locale => $name) {
            $key = NameLocales::key($locale);
            if ($name === $stored || isset($options[$key])) {
                continue;
            }
            $options[$key] = $name;
            $added = true;
        }
        return $added ? $options : null;
    }

    /**
     * The "all data" views a site has already (made before 7.3.1).
     *
     * @return int how many views got names
     */
    public static function applyAll(): int
    {
        if (!Schema::hasTable('custom_views') || !Schema::hasColumn('custom_views', 'options')) {
            return 0;
        }
        $count = 0;
        DB::table('custom_views')->where('view_kind_type', ViewKindType::ALLDATA)->orderBy('id')
            ->select(['id', 'view_view_name', 'options'])->chunk(200, function ($views) use (&$count) {
                foreach ($views as $view) {
                    $options = is_string($view->options) ? json_decode($view->options, true) : null;
                    $given = static::give(is_array($options) ? $options : null, $view->view_view_name);
                    if (isset($given)) {
                        DB::table('custom_views')->where('id', $view->id)->update(['options' => json_encode($given, JSON_UNESCAPED_UNICODE)]);
                        $count++;
                    }
                }
            });
        return $count;
    }
}
