<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The storage class an older version was moved to on S3 (ISS02982, stage 2d): null while it is
     * in the standard class; marked so that it is not moved again.
     */
    public function up(): void
    {
        foreach (['document_versions', 'file_node_versions'] as $name) {
            if (!Schema::hasTable($name) || Schema::hasColumn($name, 'storage_class')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) {
                $table->string('storage_class', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['document_versions', 'file_node_versions'] as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'storage_class')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropColumn('storage_class');
                });
            }
        }
    }
};
