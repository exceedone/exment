<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The invoices made by the invoice schedules of the sales pack (ISS02990, S6): one row a
     * schedule and a period (its invoice date), unique, written in the same transaction as the
     * invoice. A run that comes late, or two runs at once, never make a second invoice for a period.
     * Only adds the table; it may run again.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('sales_invoice_schedule_runs')) {
            return;
        }
        Schema::create('sales_invoice_schedule_runs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('schedule_id');
            $table->date('period');
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->unique(['schedule_id', 'period']);
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('sales_invoice_schedule_runs');
    }
};
