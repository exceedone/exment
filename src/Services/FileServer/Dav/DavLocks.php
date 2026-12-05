<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Services\FileServer\FileServerException;
use Exceedone\Exment\Services\FileServer\Level;
use Illuminate\Support\Facades\DB;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Locks\Backend\AbstractBackend;
use Sabre\DAV\Locks\LockInfo;
use Sabre\DAV\Tree;

/**
 * The locks of WebDAV (ISS02981, part 3), on the check out of the file server:
 * - the lock of a file checks it out (Library::checkout): the screens show who edits it, and nobody
 *   else changes it there either; a file checked out by another user is not locked (423). A user
 *   who may only add (their own new file) locks it without a check out.
 * - the saves while a lock lasts make one version (DavFile::put: the version the lock made is
 *   replaced, not followed by another one).
 * - UNLOCK, or the end of the lock (its timeout, at most MAX_TIMEOUT), releases the check out it
 *   made (not one the user made on the screens before).
 * The rows are in the table file_dav_locks, compared in PHP (few rows: the same on every database).
 */
class DavLocks extends AbstractBackend
{
    public const TABLE = 'file_dav_locks';

    /** the longest a lock lasts (seconds): a client that stops does not keep a file locked */
    public const MAX_TIMEOUT = 3600;

    protected ?Tree $tree = null;

    public function __construct(protected DavContext $context)
    {
    }

    /** the tree of the request, to find the file of a path */
    public function setTree(Tree $tree): void
    {
        $this->tree = $tree;
    }

    /**
     * Remove the locks ended, and release the check outs they made (each request, and every day).
     */
    public static function removeExpired(): int
    {
        $rows = DB::table(static::TABLE)->whereRaw('created + timeout < ?', [time()])->get();
        foreach ($rows as $row) {
            static::release($row);
        }
        return count($rows);
    }

    /**
     * The lock of a user on a file that still lasts, if any.
     */
    public static function heldBy(?int $userId, FileNode $node): ?\stdClass
    {
        if (!isset($userId)) {
            return null;
        }
        $row = DB::table(static::TABLE)->where('node_id', $node->id)->where('user_id', $userId)
            ->orderByDesc('id')->get()->first(fn ($row) => intval($row->created) + intval($row->timeout) >= time());
        return $row instanceof \stdClass ? $row : null;
    }

    /** the version a lock made (its next saves replace it) */
    public static function madeVersion(int $lockId, ?int $versionId): void
    {
        DB::table(static::TABLE)->where('id', $lockId)->update(['version_id' => $versionId]);
    }

    /** whether the user of the request holds a lock (or is a system administrator) */
    protected function holds(\stdClass $row): bool
    {
        return intval($row->user_id) === intval($this->context->userId()) || $this->context->library->access()->isSystemAdmin();
    }

    /** a key shown in the place of the key of a lock of another user: not the key, the same each time */
    public static function maskedToken(string $token): string
    {
        $hash = hash('sha256', 'exment-dav-lock:' . $token);
        return 'opaquelocktoken:' . substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-' . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }

    /**
     * A row removed, and the check out it made released (when the file is still checked out by
     * the user of the lock: a manager may have released it already).
     */
    protected static function release(\stdClass $row): void
    {
        DB::table(static::TABLE)->where('id', $row->id)->delete();
        if (!boolval($row->checked_out) || !isset($row->node_id)) {
            return;
        }
        FileNode::query()->whereKey($row->node_id)->where('checked_out_user_id', $row->user_id)
            ->update(['checked_out_user_id' => null, 'checked_out_at' => null]);
    }

    /**
     * @param string $uri
     * @param bool $returnChildLocks
     * @return LockInfo[]
     */
    public function getLocks($uri, $returnChildLocks)
    {
        static::removeExpired();

        $parents = [];
        $current = '';
        $parts = explode('/', $uri);
        array_pop($parts);
        foreach ($parts as $part) {
            $current = $current === '' ? $part : $current . '/' . $part;
            $parents[] = $current;
        }
        // the rows of this path, of the folders above it and (asked) of what is under it, in the
        // database: what is under "a/b" is from "a/b/" up to "a/b0" ("/" comes just before "0")
        $rows = DB::table(static::TABLE)->where(function ($query) use ($uri, $parents, $returnChildLocks) {
            $query->whereIn('uri', array_merge([$uri], $parents));
            if ($returnChildLocks) {
                $query->orWhere(function ($query) use ($uri) {
                    $query->where('uri', '>=', $uri . '/')->where('uri', '<', $uri . '0');
                });
            }
        })->get()->filter(function ($row) use ($uri, $parents, $returnChildLocks) {
            $at = strval($row->uri);
            return $at === $uri
                || (intval($row->depth) !== 0 && in_array($at, $parents, true))
                || ($returnChildLocks && str_starts_with($at, $uri . '/'));
        });

        $locks = [];
        foreach ($rows as $row) {
            $lock = new LockInfo();
            $lock->owner = strval($row->owner ?? '');
            // the key of a lock of another user is not shown (lockdiscovery): it would let them
            // release it; their requests still meet the lock (they have not its key)
            $lock->token = $this->holds($row) ? strval($row->token) : static::maskedToken(strval($row->token));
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
     * A new lock, or one made longer (the same token).
     *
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
        // made longer: only by who holds it (or a system administrator)
        $held = DB::table(static::TABLE)->where('token', $lockInfo->token)->first();
        if ($held instanceof \stdClass) {
            if (!$this->holds($held)) {
                throw new \Sabre\DAV\Exception\Forbidden();
            }
            DB::table(static::TABLE)->where('token', $lockInfo->token)->update($values);
            return true;
        }
        [$node, $checkedOut] = $this->checkOut($uri);
        DB::table(static::TABLE)->insert($values + [
            'token' => $lockInfo->token,
            'user_id' => $this->context->userId(),
            'node_id' => isset($node) ? $node->id : null,
            'checked_out' => $checkedOut,
        ]);
        return true;
    }

    /**
     * The file of a new lock, checked out by the user (when it is not already, and the user may
     * edit it); a folder is locked without a check out.
     *
     * @return array{0: FileNode|null, 1: bool} the file, and whether this lock checked it out
     */
    protected function checkOut(string $uri): array
    {
        try {
            $dav = isset($this->tree) ? $this->tree->getNodeForPath($uri) : null;
        } catch (NotFound $e) {
            $dav = null;
        }
        if (!($dav instanceof DavFile)) {
            return [null, false];
        }
        $node = $dav->node();
        $workspace = $dav->workspace();
        $library = $this->context->library;
        $userId = $this->context->userId();
        if (isset($node->checked_out_user_id)) {
            if (intval($node->checked_out_user_id) !== $userId) {
                throw DavFailure::from(new FileServerException(exmtrans('file_server.error_checked_out', ['name' => $node->name]), 423));
            }
            // checked out on the screens already: kept as it is when the lock ends
            return [$node, false];
        }
        if (!$library->access()->can($workspace, $node, Level::EDIT)) {
            return [$node, false];
        }
        try {
            $library->checkout($workspace, $node);
        } catch (FileServerException $e) {
            throw DavFailure::from($e);
        }
        return [$node, true];
    }

    /**
     * @param string $uri
     * @return bool
     */
    public function unlock($uri, LockInfo $lockInfo)
    {
        $row = DB::table(static::TABLE)->where('token', $lockInfo->token)->first();
        if (!($row instanceof \stdClass) || strval($row->uri) !== $uri) {
            return false;
        }
        // only who holds it (or a system administrator) releases it, and the check out it made
        if (!$this->holds($row)) {
            throw new \Sabre\DAV\Exception\Forbidden();
        }
        static::release($row);
        if (boolval($row->checked_out) && isset($row->node_id)) {
            $node = FileNode::query()->whereKey(intval($row->node_id))->first();
            $workspace = $node instanceof FileNode ? FileWorkspace::query()->whereKey($node->workspace_id)->first() : null;
            if ($node instanceof FileNode && $workspace instanceof FileWorkspace) {
                \Exceedone\Exment\Services\FileServer\Audit::log(\Exceedone\Exment\Services\FileServer\Audit::CHECKIN, $workspace, $node, $this->context->userId());
            }
        }
        return true;
    }
}
