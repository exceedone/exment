<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sending an issued document by mail (ISS02990, S5): the mail has a link to a page where the
     * document is seen and its PDF downloaded, not the PDF itself.
     *
     * - document_deliveries: one sending of an issued document (document_issues) to one address:
     *   the hash of the key of its link (the key itself is not kept), until when, who sent it, the
     *   summary shown in the mail and on the page (kept as it was sent), when it was opened and
     *   downloaded first and how many times, revoked
     * - document_delivery_events: each opening and download (when, from where)
     * Only adds the tables; it may run again.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('document_deliveries')) {
            Schema::create('document_deliveries', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('document_issue_id')->index();
                $table->char('token_hash', 64)->unique();
                $table->string('to_email', 256);
                $table->string('to_name', 256)->nullable();
                $table->text('cc')->nullable();
                $table->string('subject', 512);
                $table->text('summary')->nullable();
                $table->dateTime('expires_at')->index();
                $table->unsignedInteger('sent_user_id')->nullable();
                $table->dateTime('first_opened_at')->nullable();
                $table->dateTime('last_opened_at')->nullable();
                $table->unsignedInteger('open_count')->default(0);
                $table->dateTime('first_downloaded_at')->nullable();
                $table->unsignedInteger('download_count')->default(0);
                $table->dateTime('revoked_at')->nullable();
                $table->unsignedInteger('revoked_user_id')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('document_delivery_events')) {
            Schema::create('document_delivery_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('document_delivery_id')->index();
                // open, download
                $table->string('event', 16);
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->dateTime('created_at')->nullable();
            });
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('document_delivery_events');
        Schema::dropIfExists('document_deliveries');
    }
};
