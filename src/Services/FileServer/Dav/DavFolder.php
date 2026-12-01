<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Services\FileServer\FileServerException;
use Exceedone\Exment\Services\FileServer\Governance;
use Sabre\DAV\Collection;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;

/**
 * A workspace (its top, $node null) or a folder of the file server in WebDAV (ISS02981). Its
 * children are what Library::children() gives the user (the levels of Access, the drafts), less the
 * files the user may only view (ViewOnly: the bytes are not given). Read only in this part: making,
 * renaming, moving and removing are refused (Sabre answers 403).
 */
class DavFolder extends Collection
{
    /** @var array<string, DavFolder|DavFile>|null */
    protected ?array $children = null;

    public function __construct(protected DavContext $context, protected FileWorkspace $workspace, protected ?FileNode $node, protected string $name)
    {
    }

    public function getName()
    {
        return $this->name;
    }

    public function getLastModified()
    {
        $at = isset($this->node) ? $this->node->updated_at : $this->workspace->updated_at;
        return isset($at) ? $at->getTimestamp() : null;
    }

    /**
     * @return array<string, DavFolder|DavFile>
     */
    protected function children(): array
    {
        if (!isset($this->children)) {
            try {
                $nodes = $this->context->library->children($this->workspace, $this->node);
            } catch (FileServerException $e) {
                throw new NotFound();
            }
            $this->children = [];
            $access = $this->context->library->access();
            foreach ($nodes as $node) {
                /** @var FileNode $node */
                $name = DavNames::safe($node->name);
                if (array_key_exists($name, $this->children)) {
                    // two names the same once "/" is replaced: the later one by its id
                    $name .= ' (' . $node->id . ')';
                }
                if ($node->isFolder()) {
                    $this->children[$name] = new DavFolder($this->context, $this->workspace, $node, $name);
                } elseif (Governance::canDownload($access, $this->workspace, $node)) {
                    $this->children[$name] = new DavFile($this->context, $this->workspace, $node, $name);
                }
            }
        }
        return $this->children;
    }

    public function getChildren()
    {
        return array_values($this->children());
    }

    public function getChild($name)
    {
        $child = $this->children()[$name] ?? null;
        if (!isset($child)) {
            throw new NotFound();
        }
        return $child;
    }

    public function childExists($name)
    {
        return array_key_exists($name, $this->children());
    }

    /**
     * @return never
     */
    public function createFile($name, $data = null)
    {
        throw new Forbidden();
    }

    /**
     * @return never
     */
    public function createDirectory($name)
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
