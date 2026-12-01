<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Controllers\FileServerDavController;
use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\FileServer\Library;

/**
 * The address of a workspace or a folder in WebDAV (ISS02981), to give to Explorer, Finder or Office
 * ("WebDAV address" on the folder page). Its names are the ones the WebDAV tree gives the user (the
 * same DavRoot and DavFolder: "/" replaced, two of the same name told apart by their id).
 */
class DavAddress
{
    /** Whether WebDAV answers this request's site (the features, and https unless allowed). */
    public static function available(?\Illuminate\Http\Request $request = null): bool
    {
        $request = $request ?? request();
        return Features::enabled(Features::FILE_SERVER_DAV) && Library::featureEnabled()
            && ($request->isSecure() || boolval(config('exment.file_server_dav_allow_http', false)));
    }

    /**
     * The full address, or null when WebDAV is not available, or the folder is not in the user's tree.
     */
    public static function of(Library $library, FileWorkspace $workspace, ?FileNode $folder = null): ?string
    {
        if (!static::available()) {
            return null;
        }
        $context = new DavContext($library);
        $names = [];
        try {
            $current = null;
            foreach ((new DavRoot($context))->getChildren() as $child) {
                if ($child instanceof DavFolder && $child->workspaceId() === intval($workspace->id)) {
                    $current = $child;
                    break;
                }
            }
            if (!isset($current)) {
                return null;
            }
            $names[] = $current->getName();
            foreach (isset($folder) ? $folder->ancestorsAndSelf() : [] as $node) {
                $next = null;
                foreach ($current->getChildren() as $child) {
                    if ($child instanceof DavFolder && $child->nodeId() === intval($node->id)) {
                        $next = $child;
                        break;
                    }
                }
                if (!isset($next)) {
                    return null;
                }
                $names[] = $next->getName();
                $current = $next;
            }
        } catch (\Sabre\DAV\Exception $e) {
            return null;
        }
        return url(FileServerDavController::baseUri() . implode('/', array_map('rawurlencode', $names))) . '/';
    }
}
