<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The periodic review of the users and their permissions (ISS00151, stage 2): a review (who
 * started it, by when, open or closed) and its items (a person as they were when it started, who
 * looks at them, and what was decided: keep, remove, change).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('access_reviews')) {
            Schema::create('access_reviews', function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 256);
                // open, closed
                $table->string('status', 16)->default('open')->index();
                $table->date('due_on')->nullable();
                $table->unsignedInteger('created_user_id')->nullable();
                $table->dateTime('closed_at')->nullable()->index();
                $table->unsignedInteger('closed_user_id')->nullable();
                // the reviewers were reminded before the due date
                $table->dateTime('reminded_at')->nullable();
                // started by the schedule (not by a person)
                $table->boolean('automatic')->default(false);
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('access_review_items')) {
            Schema::create('access_review_items', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('access_review_id')->index();
                $table->unsignedInteger('base_user_id')->index();
                // who looks at the person (null: the system administrators)
                $table->unsignedInteger('reviewer_user_id')->nullable()->index();
                // the person as they were: role groups, organizations, last sign-in, API keys, administrator
                $table->text('snapshot')->nullable();
                // keep, remove, change (null: not yet)
                $table->string('decision', 16)->nullable();
                $table->text('comment')->nullable();
                $table->dateTime('decided_at')->nullable();
                $table->unsignedInteger('decided_user_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('access_review_items');
        Schema::dropIfExists('access_reviews');
    }
};
