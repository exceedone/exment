<?php

use Exceedone\Exment\Services\Ai\AiCostLimits;
use Illuminate\Database\Migrations\Migration;

/**
 * The limits of the cost of AI (ISS03119): a new site gets the monthly limit of 30 US dollars by
 * default. A site that already used the AI workers of the server with no limit in .env keeps no
 * limit (0 saved, as of the screen of the guard of BYO AI); the page suggests a limit. Nothing
 * else changes. down(): nothing (the setting stays as the administrators may have changed it).
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            AiCostLimits::keepNoLimitForSitesThatUsedAi();
        } catch (\Throwable $e) {
            \Log::warning('[ai_cost_limit_keep_no_limit] ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
