<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Sabre\DAV\PropPatch;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;

/**
 * The properties the Windows Explorer sets after it writes a file (its times and attributes,
 * Win32*): taken and not kept (ISS02981, part 3). Refused, the Explorer says the copy failed,
 * although the file was written. Nothing else of PROPPATCH is taken.
 */
class DavWin32Properties extends ServerPlugin
{
    public const NS = 'urn:schemas-microsoft-com:';

    public const NAMES = ['Win32CreationTime', 'Win32LastAccessTime', 'Win32LastModifiedTime', 'Win32FileAttributes'];

    /**
     * @return void
     */
    public function initialize(Server $server)
    {
        $server->on('propPatch', [$this, 'propPatch']);
    }

    public function getPluginName()
    {
        return 'exment-win32-properties';
    }

    /**
     * @param string $path
     * @return void
     */
    public function propPatch($path, PropPatch $propPatch)
    {
        $names = array_map(fn ($name) => '{' . static::NS . '}' . $name, static::NAMES);
        $propPatch->handle($names, fn () => true);
    }
}
