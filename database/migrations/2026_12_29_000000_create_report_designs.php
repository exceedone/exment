<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('report_designs')) {
            Schema::create('report_designs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('custom_table_id')->index();
                $table->string('name', 100);
                $table->unsignedInteger('revision');
                $table->unsignedInteger('published')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('report_revisions')) {
            Schema::create('report_revisions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('report_id');
                $table->unsignedInteger('revision');
                $table->unsignedInteger('user_id');
                $table->string('name', 100);
                $table->longText('definition');
                $table->longText('bindings')->nullable();
                $table->text('prompts')->nullable();
                $table->string('output_event', 40)->nullable();
                $table->timestamp('created_at');
                $table->unique(['report_id', 'revision']);
            });
        }
        if (!Schema::hasTable('report_outputs')) {
            Schema::create('report_outputs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('report_id')->index();
                $table->unsignedInteger('revision');
                $table->unsignedInteger('user_id')->index();
                $table->unsignedInteger('pages');
                $table->string('sha256', 64);
                $table->timestamp('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_outputs');
        Schema::dropIfExists('report_revisions');
        Schema::dropIfExists('report_designs');
    }
};
