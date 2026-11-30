<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Illuminate\Support\Facades\DB;
use Sabre\DAV\Locks\Backend\AbstractBackend;
use Sabre\DAV\Locks\LockInfo;

/**
 * The locks of WebDAV in the database (ISS02981, part 3): the table file_dav_locks, as Sabre's PDO
 * backend keeps them, through the connection of Exment (MySQL, MariaDB, PostgreSQL, SQL Server).
 * A lock covers its path, and what is under it unless its depth is 0. A lock ends after its
 * timeout (at most MAX_TIMEOUT); the rows ended are removed when the locks are read.
 */
class DavLocks extends AbstractBackend
{
    public const TABLE = 'file_dav_locks';

    /** the longest a lock lasts (seconds): a client that stops does not keep a file locked */
    public const MAX_TIMEOUT = 3600;

    public function __construct(protected ?int $userId = null)
    {
    }

    /**
     * @param string $uri
     * @param bool $returnChildLocks
     * @return LockInfo[]
     */
    public function getLocks($uri, $returnChildLocks)
    {
        $now = time();
        DB::table(static::TABLE)->whereRaw('created + timeout < ?', [$now])->delete();

        $parents = [];
        $current = '';
        $parts = explode('/', $uri);
        array_pop($parts);
        foreach ($parts as $part) {
            $current = $current === '' ? $part : $current . '/' . $part;
            $parents[] = $current;
        }
        // few rows (the locks not ended): compared here, the same on every database
        $rows = DB::table(static::TABLE)->get()->filter(function ($row) use ($uri, $parents, $returnChildLocks) {
            $at = strval($row->uri);
            return $at === $uri
                || (intval($row->depth) !== 0 && in_array($at, $parents, true))
                || ($returnChildLocks && str_starts_with($at, $uri . '/'));
        });

        $locks = [];
        foreach ($rows as $row) {
            $lock = new LockInfo();
            $lock->owner = strval($row->owner ?? '');
            $lock->token = strval($row->token);
            $lock->timeout = intval($row->timeout);
            $lock->created = intval($row->created);
            $lock->scope = intval($row->scope);
            $lock->depth = intval($row->depth);
            $lock->uri = strval($row->uri);
            $locks[] = $lock;
        }
        return $locks;
    }

    /**
     * @param string $uri
     * @return bool
     */
    public function lock($uri, LockInfo $lockInfo)
    {
        $lockInfo->timeout = $lockInfo->timeout > 0 ? min(intval($lockInfo->timeout), static::MAX_TIMEOUT) : static::MAX_TIMEOUT;
        $lockInfo->created = time();
        $lockInfo->uri = $uri;
        $values = [
            'owner' => mb_substr(strval($lockInfo->owner), 0, 255),
            'timeout' => $lockInfo->timeout,
            'created' => $lockInfo->created,
            'scope' => intval($lockInfo->scope),
            'depth' => intval($lockInfo->depth),
            'uri' => $uri,
        ];
        $updated = DB::table(static::TABLE)->where('token', $lockInfo->token)->update($values);
        if ($updated === 0 && !DB::table(static::TABLE)->where('token', $lockInfo->token)->exists()) {
            DB::table(static::TABLE)->insert($values + ['token' => $lockInfo->token, 'user_id' => $this->userId]);
        }
        return true;
    }

    /**
     * @param string $uri
     * @return bool
     */
    public function unlock($uri, LockInfo $lockInfo)
    {
        return DB::table(static::TABLE)->where('uri', $uri)->where('token', $lockInfo->token)->delete() === 1;
    }
}
