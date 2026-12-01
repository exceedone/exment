<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Services\FileServer\FileServerException;
use Exceedone\Exment\Services\FileServer\Governance;
use Sabre\DAV\Collection;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICopyTarget;
use Sabre\DAV\IMoveTarget;
use Sabre\DAV\INode;

/**
 * A workspace (its top, $node null) or a folder of the file server in WebDAV (ISS02981). Its
 * children are what Library::children() gives the user (the levels of Access, the drafts), less the
 * files the user may only view (ViewOnly: the bytes are not given). Making, renaming, moving,
 * copying and removing go through Library as on the screens (part 2).
 */
class DavFolder extends Collection implements IMoveTarget, ICopyTarget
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

    public function workspaceId(): int
    {
        return intval($this->workspace->id);
    }

    /** The folder, or null for the top of the workspace. */
    public function nodeId(): ?int
    {
        return isset($this->node) ? intval($this->node->id) : null;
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

    public function workspace(): FileWorkspace
    {
        return $this->workspace;
    }

    public function node(): ?FileNode
    {
        return $this->node;
    }

    /**
     * PUT of a new file (ISS02981): Library::storeNewFile, as a file made on the screens (the level
     * to add, the space of the workspace, a draft in a folder that needs an approval, the audit
     * log). The files a computer writes for itself are taken and not kept.
     *
     * @param resource|string|null $data
     */
    public function createFile($name, $data = null)
    {
        if (DavNames::ignored($name)) {
            return null;
        }
        $library = $this->context->library;
        $path = DavUpload::toTemp($data);
        try {
            $node = $library->storeNewFile($this->workspace, $this->node, $library->newName($name), $path);
        } catch (FileServerException $e) {
            throw DavFailure::from($e);
        } finally {
            @unlink($path);
        }
        $this->children = null;
        return (new DavFile($this->context, $this->workspace, $node, $name))->getETag();
    }

    /**
     * MKCOL (ISS02981): Library::createFolder (the level to add).
     *
     * @return void
     */
    public function createDirectory($name)
    {
        $library = $this->context->library;
        try {
            $library->createFolder($this->workspace, $this->node, $library->newName($name));
        } catch (FileServerException $e) {
            throw DavFailure::from($e);
        }
        $this->children = null;
    }

    /**
     * DELETE (ISS02981): into the trash with all that is in it (Library::trash: the level to edit,
     * of everything in it, holds and retention), never removed for good. A workspace is not removed.
     *
     * @return void
     */
    public function delete()
    {
        if (!isset($this->node)) {
            throw new Forbidden();
        }
        try {
            $this->context->library->trash($this->workspace, $this->node);
        } catch (FileServerException $e) {
            throw DavFailure::from($e);
        }
    }

    /**
     * MOVE in the same folder (ISS02981): Library::rename. A workspace is not renamed.
     *
     * @return void
     */
    public function setName($name)
    {
        if (!isset($this->node)) {
            throw new Forbidden();
        }
        DavMoves::rename($this->context, $this->workspace, $this->node, $name);
    }

    /**
     * MOVE into this folder (ISS02981): Library::move (and rename) in the same workspace. Between
     * two workspaces it is refused, as on the screens (it would be a copy that skips the rules of
     * the drafts and of the downloads).
     */
    public function moveInto($targetName, $sourcePath, INode $sourceNode)
    {
        $source = DavMoves::source($this->workspace, $sourceNode);
        DavMoves::move($this->context, $this->workspace, $source, $this->node, $targetName);
        $this->children = null;
        return true;
    }

    /**
     * COPY into this folder (ISS02981): Library::copy (a copy is a download into the workspace:
     * the rules of the downloads and of the drafts), in the same workspace only. A folder with
     * "Depth: 0" is copied without what is in it (a new empty folder).
     *
     * @param int $depth
     */
    public function copyInto($targetName, $sourcePath, INode $sourceNode, $depth = PHP_INT_MAX)
    {
        $source = DavMoves::source($this->workspace, $sourceNode);
        if ($source->isFolder() && intval($depth) === 0) {
            $this->createDirectory($targetName);
            return true;
        }
        DavMoves::copy($this->context, $this->workspace, $source, $this->node, $targetName);
        $this->children = null;
        return true;
    }
}
