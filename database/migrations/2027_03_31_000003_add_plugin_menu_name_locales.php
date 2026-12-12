<?php

use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\Plugin\PluginMenuNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The titles of the entries the plugins made in the menu (「資産のアプリ」 of ExmentAssets, 「総務」 of
 * ExmentGA...) in the other languages, for the plugins a site installed before: the install keeps
 * them in the options of the plugin from now on (PluginMenuNames), read from the language files of
 * the plugin (menu_title). An entry whose title is still one the plugin gives gets the names of
 * the languages it has none in (name_locale_<locale>); a title the site changed and a name the
 * site gave in a language stay. A plugin whose files cannot be read is left as it is (its next
 * update gives them). It may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('plugins') || !Schema::hasTable('admin_menu')) {
            return;
        }
        foreach (DB::table('plugins')->get(['id', 'options']) as $row) {
            try {
                $plugin = Plugin::query()->where('id', $row->id)->first();
                if (!isset($plugin)) {
                    continue;
                }
                $names = PluginMenuNames::readInstalled($plugin);
                if (!is_array($names) || count($names) === 0) {
                    continue;
                }
                $options = json_decode(strval($row->options ?? ''), true);
                $options = is_array($options) ? $options : [];
                $new = array_filter(PluginMenuNames::options($options, $names), fn ($v) => $v !== null);
                if ($new != $options) {
                    DB::table('plugins')->where('id', $row->id)->update(['options' => json_encode($new, JSON_UNESCAPED_UNICODE)]);
                }
                PluginMenuNames::applyMenus($plugin, $names);
            } catch (\Throwable $e) {
                // the files are not there (or the disk is not reachable): left as it is
                continue;
            }
        }
        try {
            \Exceedone\Exment\Model\System::clearCache();
        } catch (\Throwable $e) {
            // no cache to forget
        }
    }

    public function down(): void
    {
        // the names in the other languages stay: they change nothing a site wrote
    }
};
