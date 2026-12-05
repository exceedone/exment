<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The numbers of the documents (forms without templates, feature document_layout): the last
     * number given for each kind of document and period (Services\Document\DocumentNumbers).
     * Only adds the table; it may run again (a table already there is kept).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('document_number_sequences')) {
            return;
        }
        Schema::create('document_number_sequences', function (Blueprint $table) {
            $table->increments('id');
            // the kind of document (quote, invoice...) or another name a plugin chooses
            $table->string('sequence_key', 64);
            // the period the numbers start again from 1: 202612 (a month), 2026 (a year), '' (never)
            $table->string('period', 8)->default('');
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();
            $table->unique(['sequence_key', 'period']);
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('document_number_sequences');
    }
};
