<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Services\FileServer\FileServerException;
use Sabre\DAV\Exception;
use Sabre\DAV\Exception\NotFound;

/**
 * What Library refused, as WebDAV answers it (ISS02981): the message of the screens, with the
 * status a WebDAV client understands. Not found stays not found; the space of the workspace is
 * 507 (insufficient storage); a file checked out or held is 423 (locked); a file over the size of
 * one file is 413; anything else Library refuses (a name it cannot keep, a level too low, a file
 * that waits for an approval) is 403.
 */
class DavFailure extends Exception
{
    protected int $status = 403;

    public static function from(FileServerException $e): Exception
    {
        if ($e->status() === 404) {
            return new NotFound($e->getMessage());
        }
        $failure = new self($e->getMessage());
        $failure->status = match ($e->status()) {
            413 => 507,
            423 => 423,
            default => 403,
        };
        return $failure;
    }

    public static function tooLarge(): self
    {
        $failure = new self(exmtrans('file_server.error_too_large'));
        $failure->status = 413;
        return $failure;
    }

    public function getHTTPCode()
    {
        return $this->status;
    }
}
