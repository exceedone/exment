<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Forms without templates (feature document_layout, off until it is turned on): the layouts of
     * the documents (document_layouts) and the issuers printed on them (document_issuers).
     * Only adds the tables; it may run again (a table already there is kept).
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('document_issuers')) {
            Schema::create('document_issuers', function (Blueprint $table) {
                $table->increments('id');
                // the name a layout uses ("issuer": "default"); one issuer now, more later
                $table->string('code', 32)->unique();
                $table->string('name', 200);
                $table->string('postal_code', 16)->nullable();
                $table->string('address', 500)->nullable();
                $table->string('tel', 32)->nullable();
                $table->string('fax', 32)->nullable();
                $table->string('email', 255)->nullable();
                // the registration number of a qualified invoice issuer: T and 13 digits
                $table->string('registration_number', 14)->nullable();
                $table->text('bank_account')->nullable();
                // files of Exment (files.uuid) only, never a URL nor a path of the server
                $table->string('logo_file_uuid', 36)->nullable();
                $table->string('seal_file_uuid', 36)->nullable();
                $table->boolean('is_default')->default(false);
                $table->integer('order')->default(0);
                $table->json('options')->nullable();
                $table->unsignedInteger('created_user_id')->nullable();
                $table->unsignedInteger('updated_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('document_layouts')) {
            Schema::create('document_layouts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('uuid', 36)->unique();
                $table->string('name', 100);
                $table->unsignedInteger('custom_table_id')->index();
                // the definition as it was written (JSON, checked by DocumentLayoutSchema)
                $table->longText('definition');
                // draft (saved, no button) or active (the button of the data). Only a person makes it active
                $table->string('status', 16)->default('draft')->index();
                $table->string('button_label', 100)->nullable();
                // who saved it last: screen, import, mcp
                $table->string('source', 16)->default('screen');
                $table->json('options')->nullable();
                $table->unsignedInteger('activated_user_id')->nullable();
                $table->dateTime('activated_at')->nullable();
                $table->unsignedInteger('created_user_id')->nullable();
                $table->unsignedInteger('updated_user_id')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('document_layouts');
        Schema::dropIfExists('document_issuers');
    }
};
