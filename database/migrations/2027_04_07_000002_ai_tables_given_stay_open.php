<?php

use Exceedone\Exment\Services\Ai\AiTablesGivenBefore;
use Illuminate\Database\Migrations\Migration;

/**
 * A site that uses MCP or the AI workers already: the tables an AI is given now stay open to it ("Read"),
 * but the ones "Hidden from AI". On the other sites, and for a table made later, a table is closed until
 * a system administrator opens it. When this cannot be written, the tables are closed. down(): nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            AiTablesGivenBefore::keep();
        } catch (\Throwable $e) {
            \Log::warning('[ai_tables_given_stay_open] ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
