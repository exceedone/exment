<?php

namespace Exceedone\Exment\Services\Sync;

/**
 * The addresses that come from the other service (a link to its item, remote_url): only http and
 * https are kept and shown, so that a value such as "javascript:..." (from the service, or from an
 * account there that is not the person's any more) never becomes a link that runs on a click.
 */
class SyncUrls
{
    public static function safe(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $url = trim($url);
        if ($url === '' || mb_strlen($url) > 2000 || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }
        $scheme = strtolower(strval(parse_url($url, PHP_URL_SCHEME)));
        if (!in_array($scheme, ['http', 'https'], true) || strval(parse_url($url, PHP_URL_HOST)) === '') {
            return null;
        }
        return $url;
    }
}
