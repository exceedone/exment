<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The text of the attachments, for their search without Meilisearch (ISS02836): one row a
     * file, with the record it belongs to. On MySQL a FULLTEXT index with the ngram parser (words
     * of languages without spaces); on MariaDB and the others none (the search uses LIKE). Made
     * only when it is not there; the tables of before are not changed. A table made without its
     * index (the run stopped after the table was made) gets the index when this runs again.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('file_texts')) {
            static::addFulltextIndex();
            return;
        }
        Schema::create('file_texts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('file_uuid', 40)->unique();
            $table->string('parent_type', 100);
            $table->unsignedBigInteger('parent_id');
            // the key in the text of the record: __attachments, or __file_<column>
            $table->string('file_key', 120);
            $table->longText('text');
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });
        static::addFulltextIndex();
    }

    /** The FULLTEXT index on MySQL, when it is not there yet. */
    protected static function addFulltextIndex(): void
    {
        if (!static::mysqlWithNgram()) {
            return;
        }
        $prefixed = DB::getTablePrefix() . 'file_texts';
        if (count(DB::select('SHOW INDEX FROM ' . $prefixed . " WHERE Key_name = 'file_texts_text_fulltext'")) > 0) {
            return;
        }
        DB::statement('ALTER TABLE ' . $prefixed . ' ADD FULLTEXT INDEX file_texts_text_fulltext (text) WITH PARSER ngram');
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('file_texts');
    }

    /** MySQL itself (not MariaDB, which has no ngram parser). */
    protected static function mysqlWithNgram(): bool
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return false;
        }
        try {
            return stripos(strval(DB::selectOne('select version() as v')->v ?? ''), 'mariadb') === false;
        } catch (\Throwable $e) {
            return false;
        }
    }
};
