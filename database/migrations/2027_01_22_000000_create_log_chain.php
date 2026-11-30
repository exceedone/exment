<?php

use Exceedone\Exment\Services\LogManagement\LogConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * The chain of the logs (ISS00150, stage 2): for each row of a log, its HMAC and the HMAC of the
 * chain up to it, so that a row changed or taken out is found; and the cuts, where the old rows
 * were deleted on purpose (the retention), with the chain at that place. On the connection of the
 * logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = LogConnection::schema();
        if (!$schema->hasTable('log_chain')) {
            $schema->create('log_chain', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('table_name', 40);
                $table->unsignedBigInteger('row_id');
                $table->char('row_hash', 64);
                $table->char('chain_hash', 64);
                // which key made it (the keys can be changed: EXMENT_LOG_INTEGRITY_KEYS)
                $table->string('key_id', 32);
                $table->dateTime('created_at')->nullable();
                $table->unique(['table_name', 'row_id']);
            });
        }
        if (!$schema->hasTable('log_chain_cuts')) {
            $schema->create('log_chain_cuts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('table_name', 40)->index();
                // the rows up to it were deleted on purpose (the retention), the chain goes on from chain_hash
                $table->unsignedBigInteger('upto_row_id');
                // the last entry of the chain that went (the check goes on after it)
                $table->unsignedBigInteger('upto_chain_id')->default(0);
                $table->char('chain_hash', 64);
                $table->dateTime('created_at')->nullable();
            });
        } elseif (!$schema->hasColumn('log_chain_cuts', 'upto_chain_id')) {
            // made by a draft of this before the column
            $schema->table('log_chain_cuts', function (Blueprint $table) {
                $table->unsignedBigInteger('upto_chain_id')->default(0);
            });
        }
    }

    public function down(): void
    {
        LogConnection::schema()->dropIfExists('log_chain_cuts');
        LogConnection::schema()->dropIfExists('log_chain');
    }
};
