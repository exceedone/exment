<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\File as ExmentFile;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * The files put on the disk for a file column by a save that is rolled back: their rows of the
 * table files go back with the save, and the files themselves are removed here.
 *
 * A file is removed only when the outermost transaction has been rolled back and the table files
 * has no row of it. In every other case (no transaction, a part rolled back inside a save that is
 * committed, a connection that was lost) it is left: a file too many does no harm.
 */
class UploadCleanup
{
    /** The transactions around everything: 0, or that of a test. */
    public static int $outerLevel = 0;

    /** @var array<string, array<string, string>> the paths by uuid, for each connection */
    protected array $files = [];

    public function __construct()
    {
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) {
            if ($event->connection->transactionLevel() <= static::$outerLevel) {
                unset($this->files[$event->connectionName]);
            }
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) {
            if ($event->connection->transactionLevel() <= static::$outerLevel) {
                $this->remove(strval($event->connectionName));
            }
        });
    }

    /**
     * A file was, or is about to be, put on the disk in the transaction of now.
     */
    public static function watch(ExmentFile $file): void
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() <= static::$outerLevel) {
            return;
        }
        app()->singletonIf(static::class);
        app(static::class)->files[strval($connection->getName())][strval($file->uuid)] = strval($file->path);
    }

    protected function remove(string $connectionName): void
    {
        $files = $this->files[$connectionName] ?? [];
        unset($this->files[$connectionName]);
        if (empty($files)) {
            return;
        }
        try {
            // from the database that is written to: a replica may be behind
            $kept = ExmentFile::query()->useWritePdo()->whereIn('uuid', array_keys($files))->pluck('uuid')->all();
        } catch (\Throwable $e) {
            return;
        }
        // SQL Server gives the number of a file in capitals
        $kept = array_flip(array_map(fn ($uuid) => strtolower(strval($uuid)), $kept));
        ExmentFile::deletePathsAfterCommit(array_values(array_diff_key(array_change_key_case($files), $kept)));
    }
}
