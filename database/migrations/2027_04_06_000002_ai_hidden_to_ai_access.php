<?php

use Exceedone\Exment\Services\Ai\AiDataFilter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The option of a table "Hidden from AI" (ai_hidden) became "What AI is given" (ai_access): a table an
 * administrator hid is kept closed, so that no feature opens it by itself (AiDataFilter::openByDefault()).
 * The other tables: nothing is written, a table nobody chose for is closed. A table that has its new
 * option keeps it.
 * down(): nothing (the old option is not read any more).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_tables') || !Schema::hasColumn('custom_tables', 'options')) {
            return;
        }
        $changed = false;
        foreach (DB::table('custom_tables')->where('options', 'like', '%"ai_hidden"%')->get(['id', 'options']) as $row) {
            $options = json_decode(strval($row->options), true);
            if (!is_array($options) || !array_key_exists('ai_hidden', $options)) {
                continue;
            }
            if (boolval($options['ai_hidden']) && empty($options[AiDataFilter::TABLE_OPTION])) {
                $options[AiDataFilter::TABLE_OPTION] = AiDataFilter::ACCESS_NONE;
            }
            unset($options['ai_hidden']);
            DB::table('custom_tables')->where('id', $row->id)->update(['options' => json_encode((object)$options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $changed = true;
        }
        if ($changed) {
            \Exceedone\Exment\Model\System::clearCache();
        }
    }

    public function down(): void
    {
    }
};
