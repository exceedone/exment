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
 * download, with the WebDAV way and the name of the app password. Read only in this part.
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

    /**
     * @return never
     */
    public function put($data)
    {
        throw new Forbidden();
    }

    /**
     * @return never
     */
    public function delete()
    {
        throw new Forbidden();
    }

    /**
     * @return never
     */
    public function setName($name)
    {
        throw new Forbidden();
    }
}
