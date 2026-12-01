<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileNodeVersion;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Services\FileServer\Audit;
use Exceedone\Exment\Services\FileServer\FileServerException;
use Exceedone\Exment\Services\FileServer\Governance;
use Exceedone\Exment\Services\FileServer\Library;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\File;

/**
 * A file of the file server in WebDAV (ISS02981): its current version, read from the disk of the
 * file server as a stream (never all in memory). Opening it is written in the audit log as a
 * download, with the WebDAV way and the name of the app password. Writing over it, renaming and
 * removing it go through Library as on the screens (part 2).
 */
class DavFile extends File
{
    protected ?FileNodeVersion $version = null;

    public function __construct(protected DavContext $context, protected FileWorkspace $workspace, protected FileNode $node, protected string $name)
    {
    }

    public function getName()
    {
        return $this->name;
    }

    protected function version(): FileNodeVersion
    {
        if (!isset($this->version)) {
            try {
                $this->version = $this->context->library->version($this->workspace, $this->node);
            } catch (FileServerException $e) {
                throw new NotFound();
            }
        }
        return $this->version;
    }

    public function get()
    {
        $library = $this->context->library;
        try {
            Governance::assertDownload($library->access(), $this->workspace, $this->node);
        } catch (FileServerException $e) {
            throw new Forbidden();
        }
        $version = $this->version();
        $stream = Library::disk()->readStream($version->path);
        if (!is_resource($stream)) {
            throw new NotFound();
        }
        Audit::log(Audit::DOWNLOAD, $this->workspace, $this->node, $this->context->userId(), $this->context->auditDetail(['version' => $version->version_no]));
        return $stream;
    }

    public function getSize()
    {
        return intval($this->node->size);
    }

    public function getContentType()
    {
        return $this->node->mime_type ?: 'application/octet-stream';
    }

    public function getETag()
    {
        return '"' . $this->node->id . '-' . intval($this->node->current_version_id) . '"';
    }

    public function getLastModified()
    {
        return isset($this->node->updated_at) ? $this->node->updated_at->getTimestamp() : null;
    }

    public function workspace(): FileWorkspace
    {
        return $this->workspace;
    }

    public function node(): FileNode
    {
        return $this->node;
    }

    /**
     * PUT over the file (ISS02981): a new version (Library::addVersion: the level to edit, a check
     * out of another user, the rule of the approval, the space of the workspace); the bytes of a
     * file the user has just made empty are its first version (Library::fillNewEmptyFile), and
     * the saves while one lock lasts make one version (Library::replaceLockedVersion).
     *
     * @param resource|string|null $data
     */
    public function put($data)
    {
        $path = DavUpload::toTemp($data);
        try {
            $library = $this->context->library;
            $lock = DavLocks::heldBy($this->context->userId(), $this->node);
            if (isset($lock, $lock->version_id) && intval($lock->version_id) === intval($this->node->current_version_id)) {
                // a save again while the same lock lasts: the version it made takes the bytes
                $this->node = $library->replaceLockedVersion($this->workspace, $this->node, intval($lock->version_id), $path);
                // the version in its place is a new row: the lock follows it
                DavLocks::madeVersion(intval($lock->id), intval($this->node->current_version_id));
            } else {
                // a file this user has just made empty (Windows, a LOCK of a new name): its first version
                $this->node = $library->fillNewEmptyFile($this->workspace, $this->node, $path)
                    ?? $library->addVersion($this->workspace, $this->node, $path);
                if (isset($lock)) {
                    DavLocks::madeVersion(intval($lock->id), intval($this->node->current_version_id));
                }
            }
        } catch (FileServerException $e) {
            throw DavFailure::from($e);
        } finally {
            @unlink($path);
        }
        $this->version = null;
        return $this->getETag();
    }

    /**
     * DELETE (ISS02981): into the trash (Library::trash), never removed for good.
     *
     * @return void
     */
    public function delete()
    {
        try {
            $this->context->library->trash($this->workspace, $this->node);
        } catch (FileServerException $e) {
            throw DavFailure::from($e);
        }
    }

    /**
     * MOVE in the same folder (ISS02981): Library::rename.
     *
     * @return void
     */
    public function setName($name)
    {
        DavMoves::rename($this->context, $this->workspace, $this->node, $name);
    }
}
