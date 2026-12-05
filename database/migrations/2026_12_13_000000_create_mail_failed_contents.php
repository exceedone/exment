<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The mails that could not be sent, as they can be sent again (the page "Failed mails and
     * queue"). A row for a row "failed" of the mail send log: the mail itself, encrypted with the
     * key of the application (only when the send log may keep its body), or why it is not kept;
     * the tries, and who sent it again and when.
     */
    public function up(): void
    {
        if (!Schema::hasTable('mail_failed_contents')) {
            Schema::create('mail_failed_contents', function (Blueprint $table) {
                $table->bigIncrements('id');
                // the id of the row of the mail send log (mail_send_log)
                $table->unsignedBigInteger('mail_send_log_id');
                // the mail (from, to, subject, body, attachments...), encrypted; null when not kept
                $table->longText('content')->nullable();
                // why the mail is not kept: no_body, password, expired, resent
                $table->string('reason', 32)->nullable();
                $table->unsignedInteger('tries')->default(1);
                $table->dateTime('resent_at')->nullable();
                // the id of the user who sent it again
                $table->string('resent_by', 32)->nullable();
                $table->timestamps();
                $table->index('mail_send_log_id');
                $table->index('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_failed_contents');
    }
};
