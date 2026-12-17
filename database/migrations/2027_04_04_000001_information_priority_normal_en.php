<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The priority of the notices (information.priority): its English choice "3" was "usually" (a
 * wrong word for 「通常」); it is "normal" now (system_template/config.json).
 *
 * A site keeps the choices it was installed with: in English as the choices themselves (a site
 * installed in English) or as select_item_valtext_locale_en (a site installed in another
 * language). Each is changed only when it is still exactly as the install gave it; choices the
 * site changed are left as they are. It may run again. down(): nothing.
 */
return new class extends Migration
{
    protected const OLD = ['1,very low', '2,low', '3,usually', '4,high', '5,very high'];

    protected const NEW = ['1,very low', '2,low', '3,normal', '4,high', '5,very high'];

    public function up(): void
    {
        try {
            if (!Schema::hasTable('custom_tables') || !Schema::hasTable('custom_columns')) {
                return;
            }
            $tableId = DB::table('custom_tables')->where('table_name', 'information')->value('id');
            if (!isset($tableId)) {
                return;
            }
            $column = DB::table('custom_columns')->where('custom_table_id', $tableId)->where('column_name', 'priority')->first();
            if (!isset($column) || !is_string($column->options)) {
                return;
            }
            $options = json_decode($column->options, true);
            if (!is_array($options)) {
                return;
            }
            $changed = false;
            foreach (['select_item_valtext', 'select_item_valtext_locale_en'] as $key) {
                $value = $options[$key] ?? null;
                if (!is_string($value)) {
                    continue;
                }
                foreach (["\n", "\r\n"] as $eol) {
                    if ($value === implode($eol, static::OLD)) {
                        $options[$key] = implode($eol, static::NEW);
                        $changed = true;
                    }
                }
            }
            if (!$changed) {
                return;
            }
            DB::table('custom_columns')->where('id', $column->id)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
            \Exceedone\Exment\Model\System::clearCache();
        } catch (\Throwable $e) {
            \Log::warning('[information_priority_normal_en] ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
