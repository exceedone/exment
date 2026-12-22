<?php

namespace Exceedone\Exment\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Headers for the admin pages (and the login pages):
 * - X-Frame-Options: another site may not show them in a frame (clickjacking).
 *   EXMENT_X_FRAME_OPTIONS changes it ("DENY"), or turns it off ("" for none).
 * - X-Content-Type-Options: nosniff, so a file is not read as another type.
 * - Cache-Control: no-store on the pages (HTML) of a signed-in user, so that the browser keeps
 *   no copy: after the logout, "Back" does not show the page of the user from the cache.
 *   A response that sets its own caching (a file with max-age, a public asset) is kept.
 * Public forms are not under this middleware, so they can still be embedded.
 * A header a response sets itself is kept.
 */
class SecurityHeaders
{
    /**
     * @param Request $request
     * @param Closure $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if (!is_object($response) || !isset($response->headers)) {
            return $response;
        }

        $frame = config('exment.x_frame_options', 'SAMEORIGIN');
        if (!is_nullorempty($frame) && !$response->headers->has('X-Frame-Options')) {
            $response->headers->set('X-Frame-Options', $frame);
        }
        if (!$response->headers->has('X-Content-Type-Options')) {
            $response->headers->set('X-Content-Type-Options', 'nosniff');
        }
        if (static::isPageOfUser($response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');
        }
        return $response;
    }

    /**
     * A page (HTML) shown to a signed-in user, without caching of its own: Symfony's default
     * "no-cache, private" lets the browser keep the page and show it again with "Back".
     *
     * @param mixed $response
     */
    protected static function isPageOfUser($response): bool
    {
        if (!$response instanceof \Symfony\Component\HttpFoundation\Response
            || $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            || $response instanceof \Symfony\Component\HttpFoundation\StreamedResponse
            || $response->isRedirection()) {
            return false;
        }
        $type = strtolower(strval($response->headers->get('Content-Type', 'text/html')));
        if (!str_contains($type, 'text/html')) {
            return false;
        }
        // caching the response chose itself (max-age, public, no-store already) is kept
        foreach (['max-age', 's-maxage', 'public', 'no-store'] as $directive) {
            if ($response->headers->hasCacheControlDirective($directive)) {
                return false;
            }
        }
        try {
            return \Admin::guard()->check();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
