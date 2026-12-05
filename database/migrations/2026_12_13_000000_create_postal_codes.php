<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The postal code data of Japan Post kept on the server (Services\Lookup\PostalImporter). An
     * import writes its rows with an import id of its own, and the lookups read the rows of the
     * import in use (system setting lookup_postal_import_id): the rows of the import before are
     * deleted after the new one is in use.
     */
    public function up(): void
    {
        if (!Schema::hasTable('postal_codes')) {
            Schema::create('postal_codes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('import_id');
                // 1: an area (KEN_ALL), 2: an office with a postal code of its own (JIGYOSYO)
                $table->unsignedTinyInteger('kind')->default(1);
                $table->string('postal_code', 7);
                $table->string('jis_code', 5)->nullable();
                $table->string('prefecture', 10);
                $table->string('city', 100);
                $table->string('town', 255)->nullable();
                $table->string('town_note', 255)->nullable();
                $table->string('street', 255)->nullable();
                $table->string('office_name', 255)->nullable();
                $table->string('prefecture_kana', 20)->nullable();
                $table->string('city_kana', 100)->nullable();
                $table->string('town_kana', 255)->nullable();
                $table->string('office_kana', 255)->nullable();
                // the prefecture, the city, the town (and the office) in one: the search by an address
                $table->string('search_text', 500)->nullable();
                $table->index(['import_id', 'postal_code']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('postal_codes');
    }
};
