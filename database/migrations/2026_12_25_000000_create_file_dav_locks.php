<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The locks of the file server in WebDAV (ISS02981, part 3): a client that edits a file (Office,
     * the Windows Explorer, the Finder of a Mac) locks it, and the others cannot write it while the
     * lock lasts. The uri is the path of the WebDAV tree (workspace/folders/file). A lock ends by
     * itself after its timeout; the rows ended are removed when the locks are read.
     * Only adds the table; it may run again (a table already there is kept).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('file_dav_locks')) {
            return;
        }
        Schema::create('file_dav_locks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('token', 100)->unique();
            $table->text('uri');
            $table->string('owner', 255)->nullable();
            // seconds from created (created is a Unix time, as Sabre gives it)
            $table->unsignedInteger('timeout');
            $table->unsignedBigInteger('created')->index();
            $table->unsignedTinyInteger('scope');
            $table->unsignedTinyInteger('depth');
            $table->unsignedInteger('user_id')->nullable();
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('file_dav_locks');
    }
};
