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
        return static::installed() && Features::enabled(Features::FILE_SERVER_DAV) && Library::featureEnabled()
            && ($request->isSecure() || boolval(config('exment.file_server_dav_allow_http', false)));
    }

    /**
     * Whether the library of WebDAV (sabre/dav, a dependency of Exment from 7.3.1) is installed. A
     * site that updated Exment without "composer update" does not have it.
     */
    public static function installed(): bool
    {
        return static::$installed ?? class_exists(\Sabre\DAV\Server::class);
    }

    /** @var bool|null for the tests: as if the library were (not) installed */
    public static ?bool $installed = null;

    /** WebDAV is on, but its library is missing: "composer update" is needed. */
    public static function needsUpdate(): bool
    {
        return !static::installed() && Features::enabled(Features::FILE_SERVER_DAV) && Library::featureEnabled();
    }

    /** Told once a day in the log (each request of a WebDAV client would write it otherwise). */
    public static function logNeedsUpdate(): void
    {
        if (\Illuminate\Support\Facades\Cache::add('exment_dav_needs_update_logged', 1, 86400)) {
            \Log::warning('WebDAV of the file server is on, but sabre/dav is not installed. Run "composer update" for Exment 7.3.1 or later.');
        }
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
            // the workspace: its name, unless another workspace has the same one (then as the tree tells)
            $current = null;
            $name = DavNames::safe($workspace->name);
            if (FileWorkspace::query()->where('name', $workspace->name)->count() <= 1) {
                $current = new DavFolder($context, $workspace, null, $name);
            } else {
                foreach ((new DavRoot($context))->getChildren() as $child) {
                    if ($child instanceof DavFolder && $child->workspaceId() === intval($workspace->id)) {
                        $current = $child;
                        break;
                    }
                }
            }
            if (!isset($current)) {
                return null;
            }
            $names[] = $current->getName();
            // each folder: its name; the folders of a level are read only where two have the same name
            foreach (isset($folder) ? $folder->ancestorsAndSelf() : [] as $node) {
                $siblings = FileNode::query()->where('workspace_id', $workspace->id)->whereNull('trashed_at')
                    ->where('name', $node->name);
                isset($node->parent_id) ? $siblings->where('parent_id', $node->parent_id) : $siblings->whereNull('parent_id');
                $next = null;
                if ($siblings->count() <= 1) {
                    $next = new DavFolder($context, $workspace, $node, DavNames::safe($node->name));
                } else {
                    foreach ($current->getChildren() as $child) {
                        if ($child instanceof DavFolder && $child->nodeId() === intval($node->id)) {
                            $next = $child;
                            break;
                        }
                    }
                }
                if (!isset($next)) {
                    return null;
                }
                $names[] = $next->getName();
                $current = $next;
            }
        } catch (\Sabre\DAV\Exception $e) {
            // not in the tree of the user
            return null;
        }
        return url(FileServerDavController::baseUri() . implode('/', array_map('rawurlencode', $names))) . '/';
    }
}
