<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('report_tasks')) {
            return;
        }
        Schema::create('report_tasks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id')->index();
            $table->unsignedBigInteger('report_id');
            $table->unsignedInteger('revision');
            $table->string('frequency', 16);
            $table->string('state', 16);
            $table->dateTime('due_at');
            $table->longText('selection');
            $table->uuid('batch_id')->nullable()->index();
            $table->unsignedInteger('part')->nullable();
            $table->unsignedInteger('parts')->nullable();
            $table->boolean('mail')->default(false);
            $table->uuid('artifact')->nullable();
            $table->string('snapshot', 64)->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
            $table->index(['state', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_tasks');
    }
};
