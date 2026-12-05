<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

/**
 * The names in WebDAV (ISS02981): a name of Exment as a name of a path ("/" cannot be in one).
 */
class DavNames
{
    /**
     * The files a computer writes for itself beside the files it is given (the "._" files and
     * ".DS_Store" of a Mac, "Thumbs.db" and "desktop.ini" of Windows): taken and not kept, so that
     * they do not fill the workspace or wait for an approval.
     */
    public static function ignored(string $name): bool
    {
        return str_starts_with($name, '._')
            || in_array(strtolower($name), ['.ds_store', 'thumbs.db', 'desktop.ini', '.localized'], true);
    }

    public static function safe(string $name): string
    {
        $name = str_replace(['/', '\\'], '_', $name);
        $name = trim($name);
        return $name === '' ? '_' : $name;
    }
}
