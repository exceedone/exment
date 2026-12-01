<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

/**
 * The names in WebDAV (ISS02981): a name of Exment as a name of a path ("/" cannot be in one).
 */
class DavNames
{
    public static function safe(string $name): string
    {
        $name = str_replace(['/', '\\'], '_', $name);
        $name = trim($name);
        return $name === '' ? '_' : $name;
    }
}
