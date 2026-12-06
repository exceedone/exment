<?php

use Exceedone\Exment\Services\LogManagement\LogConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * The alerts of the logs (ISS00150): whether an alert was told (one within the quiet hours is
 * kept, not told).
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = LogConnection::schema();
        if ($schema->hasTable('log_alerts') && !$schema->hasColumn('log_alerts', 'notified')) {
            $schema->table('log_alerts', function (Blueprint $table) {
                $table->boolean('notified')->default(true);
            });
        }
    }

    public function down(): void
    {
        // dropped with the table
    }
};
