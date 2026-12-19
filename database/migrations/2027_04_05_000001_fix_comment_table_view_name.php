<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The comment table was named "Cocument" (and its column "Cocument detail") in the system template:
 * a site made with it has that name stored. It is put right ("Comment", "Comment detail"), only
 * where it is still the name of the template (a name the administrators changed is kept).
 * down(): nothing (the misspelt name is not put back).
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            if (!Schema::hasTable('custom_tables') || !Schema::hasTable('custom_columns')) {
                return;
            }
            $tableId = DB::table('custom_tables')->where('table_name', 'comment')->value('id');
            if (is_null($tableId)) {
                return;
            }
            DB::table('custom_tables')->where('id', $tableId)->where('table_view_name', 'Cocument')
                ->update(['table_view_name' => 'Comment']);
            DB::table('custom_columns')->where('custom_table_id', $tableId)->where('column_name', 'comment_detail')
                ->where('column_view_name', 'Cocument detail')->update(['column_view_name' => 'Comment detail']);
            \Exceedone\Exment\Model\System::clearCache();
        } catch (\Throwable $e) {
            \Log::warning('[fix_comment_table_view_name] ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
