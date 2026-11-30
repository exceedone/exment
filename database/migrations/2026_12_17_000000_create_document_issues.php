<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The documents issued from a layout (forms without templates, feature document_layout): each
     * PDF kept as an attachment of its record, with its SHA-256 (Services\Document\DocumentIssues),
     * so that a copy can be checked later to be the one issued. A row is never changed nor deleted
     * by Exment: a document issued again is a new row.
     * Only adds the table; it may run again (a table already there is kept).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('document_issues')) {
            return;
        }
        Schema::create('document_issues', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('document_layout_id')->index();
            $table->unsignedInteger('custom_table_id');
            $table->unsignedBigInteger('custom_value_id');
            // the attachment (files.uuid); the file row stays even if the attachment is removed later
            $table->string('file_uuid', 36)->index();
            $table->string('file_name', 255);
            $table->char('sha256', 64)->index();
            $table->unsignedInteger('size');
            $table->unsignedInteger('pages');
            $table->unsignedInteger('issued_user_id')->nullable();
            $table->timestamps();
            $table->index(['custom_table_id', 'custom_value_id']);
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('document_issues');
    }
};
