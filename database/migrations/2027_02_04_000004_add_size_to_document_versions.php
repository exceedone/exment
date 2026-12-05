<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The size of the file of an older version of an attachment (ISS02982, stage 2b): the storage
     * page counts it without reading every file. Null: not read yet (filled a part every night).
     */
    public function up(): void
    {
        if (!Schema::hasTable('document_versions') || Schema::hasColumn('document_versions', 'size')) {
            return;
        }
        Schema::table('document_versions', function (Blueprint $table) {
            $table->unsignedBigInteger('size')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('document_versions') && Schema::hasColumn('document_versions', 'size')) {
            Schema::table('document_versions', function (Blueprint $table) {
                $table->dropColumn('size');
            });
        }
    }
};
