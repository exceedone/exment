<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "via" on the operation log and the change history (ISS00150): what came through an AI ("mcp": the
 * MCP server of Exment, "ai": an AI assistant or an AI tool that says so). Empty: as before.
 */
return new class extends Migration
{
    /**
     * @return array<int, string>
     */
    protected function tables(): array
    {
        return [strval(config('admin.database.operation_log_table') ?: 'admin_operation_log'), 'revisions'];
    }

    public function up(): void
    {
        foreach ($this->tables() as $table) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, 'via')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('via', 16)->nullable();
                });
            }
        }
        \Exceedone\Exment\Services\AiVia::reset();
    }

    public function down(): void
    {
        foreach ($this->tables() as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'via')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('via');
                });
            }
        }
        \Exceedone\Exment\Services\AiVia::reset();
    }
};
