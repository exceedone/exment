<?php

use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\Plugin\PluginInstaller;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The name and the description of the plugins a site installed before, in the other languages
 * their config.json gives (plugin_view_name_en, description_vi...): the install keeps them in the
 * options from now on (PluginInstaller::localeOptions), and Plugin shows them in the language of
 * the page (Feature management, the list of the plugins, the menu, the permissions of a role
 * group). Read from the config.json of the files of each plugin; a plugin whose files cannot be
 * read is left as it is (its next update gives them). It may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('plugins')) {
            return;
        }
        foreach (DB::table('plugins')->get(['id', 'options']) as $row) {
            try {
                $plugin = Plugin::query()->where('id', $row->id)->first();
                if (!isset($plugin)) {
                    continue;
                }
                $json = json_decode(strval($plugin->getPluginFiledata('config.json')), true);
                if (!is_array($json)) {
                    continue;
                }
                $options = json_decode(strval($row->options ?? ''), true);
                $options = is_array($options) ? $options : [];
                $new = array_filter(PluginInstaller::localeOptions($json, $options), fn ($v) => $v !== null);
                if ($new != $options) {
                    DB::table('plugins')->where('id', $row->id)->update(['options' => json_encode($new, JSON_UNESCAPED_UNICODE)]);
                }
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
