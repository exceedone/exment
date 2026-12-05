<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Services\FileServer\FileServerException;
use Illuminate\Support\Facades\DB;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\INode;

/**
 * MOVE and COPY in WebDAV (ISS02981): Library::rename, move and copy, as on the screens. In the same
 * workspace only (the screens neither move nor copy between two workspaces); a new name and a new
 * folder at once are one change (both or neither).
 */
class DavMoves
{
    /**
     * The folder or file of the file server a MOVE or a COPY starts from: one of this workspace
     * (never a workspace itself, never one of another workspace).
     */
    public static function source(FileWorkspace $workspace, INode $node): FileNode
    {
        if (!($node instanceof DavFile || $node instanceof DavFolder)) {
            throw new Forbidden();
        }
        $source = $node->node();
        if (!isset($source) || intval($node->workspace()->id) !== intval($workspace->id)) {
            throw new Forbidden();
        }
        return $source;
    }

    public static function rename(DavContext $context, FileWorkspace $workspace, FileNode $node, string $name): void
    {
        $library = $context->library;
        try {
            $library->rename($workspace, $node, $library->newName($name));
        } catch (FileServerException $e) {
            throw DavFailure::from($e);
        }
    }

    public static function move(DavContext $context, FileWorkspace $workspace, FileNode $node, ?FileNode $target, string $name): void
    {
        $library = $context->library;
        try {
            DB::transaction(function () use ($library, $workspace, $node, $target, $name) {
                if ($name !== $node->name) {
                    $library->rename($workspace, $node, $library->newName($name));
                }
                $library->move($workspace, $node, $target);
            });
        } catch (FileServerException $e) {
            throw DavFailure::from($e);
        }
    }

    public static function copy(DavContext $context, FileWorkspace $workspace, FileNode $node, ?FileNode $target, string $name): void
    {
        $library = $context->library;
        try {
            DB::transaction(function () use ($library, $workspace, $node, $target, $name) {
                $copy = $library->copy($workspace, $node, $target);
                if ($copy->name !== $name) {
                    $library->rename($workspace, $copy, $library->newName($name));
                }
            });
        } catch (FileServerException $e) {
            throw DavFailure::from($e);
        }
    }
}
