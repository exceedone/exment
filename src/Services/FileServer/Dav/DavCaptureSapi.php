<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;

/**
 * The answer of Sabre kept, not sent: Laravel sends it (FileServerDavController).
 */
class DavCaptureSapi extends Sapi
{
    public static ?ResponseInterface $response = null;

    /**
     * @return void
     */
    public static function sendResponse(ResponseInterface $response)
    {
        static::$response = $response;
    }
}
