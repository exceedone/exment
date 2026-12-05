<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reviews of the data sync: an item a connector does not write until a person decides
 * (SyncWriteResult::review), for example a contact that may be a customer already there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sync_reviews')) {
            return;
        }
        Schema::create('sync_reviews', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('sync_mapping_id')->unsigned()->index();
            $table->string('remote_id', 191);
            $table->string('remote_label', 255)->nullable();
            $table->json('candidates')->nullable();
            $table->string('decision', 64)->nullable();
            $table->integer('decided_user_id')->unsigned()->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['sync_mapping_id', 'remote_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_reviews');
    }
};
