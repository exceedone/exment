<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The summary of an issued document (its title, issuer, addressee, fields and total as the PDF
     * shows them), kept when it is issued (ISS02990, S5): the mail that sends it and the page where
     * it is received show these values, so that they always agree with the PDF beside them, even
     * when the record is changed after. Only adds the column; it may run again.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('document_issues') && !Schema::hasColumn('document_issues', 'summary')) {
            Schema::table('document_issues', function (Blueprint $table) {
                $table->text('summary')->nullable();
            });
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('document_issues') && Schema::hasColumn('document_issues', 'summary')) {
            Schema::table('document_issues', function (Blueprint $table) {
                $table->dropColumn('summary');
            });
        }
    }
};
