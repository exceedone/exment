<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The locks of the file server in WebDAV (ISS02981, part 3): a client that edits a file (Office,
     * the Windows Explorer, the Finder of a Mac) locks it, and the others cannot write it while the
     * lock lasts. The uri is the path of the WebDAV tree (workspace/folders/file). The lock of a
     * file checks it out (checked_out: the check out it made, released with the lock), and the
     * saves while it lasts make one version (version_id: the version the lock made). A lock ends by
     * itself after its timeout; the rows ended are removed (with their check outs) when the locks
     * are read, and every day.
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
            $table->unsignedInteger('node_id')->nullable()->index();
            $table->unsignedInteger('version_id')->nullable();
            $table->boolean('checked_out')->default(false);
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
