<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\UserApiKey;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\FileServer\Access;
use Exceedone\Exment\Services\FileServer\Audit;
use Exceedone\Exment\Services\FileServer\Dav\DavCaptureSapi;
use Exceedone\Exment\Services\FileServer\Dav\DavContext;
use Exceedone\Exment\Services\FileServer\Dav\DavLocks;
use Exceedone\Exment\Services\FileServer\Dav\DavRoot;
use Exceedone\Exment\Services\FileServer\Dav\DavWin32Properties;
use Exceedone\Exment\Services\FileServer\Library;
use Exceedone\Exment\Services\IpAddress;
use Exceedone\Exment\Services\UserApiKeys;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\RateLimiter;
use Sabre\DAV\Server;
use Sabre\HTTP\Request as DavRequest;
use Sabre\HTTP\Response as DavResponse;
use Sabre\HTTP\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The file server in WebDAV (ISS02981): {admin}/dav/<workspace>/<folders>/<file>. Part 1 reads; part 2
 * writes (PUT, MKCOL, MOVE, COPY, DELETE), each through Library as the screens do; part 3 locks
 * (LOCK, UNLOCK: DavLocks) so that the clients that edit can write.
 *
 * - Only while the features "file server" and "file server in WebDAV" are on (404 otherwise).
 * - Only over https (403 otherwise), unless config exment.file_server_dav_allow_http.
 * - Signed in by Basic authentication with an app password: a personal key of the user made for
 *   WebDAV only (UserApiKeys::DAV_SCOPE), never the password of the screens (WebDAV clients cannot
 *   do SSO or two factors). The user name is the mail address or the code of the user.
 * - Failures are counted by address: too many in a minute, 429.
 * - The tree is Sabre's (sabre/dav) over Library and Access: the same levels, drafts and ViewOnly
 *   rules as the screens; a folder the user may not see is "not found".
 */
class FileServerDavController extends Controller
{
    /** the failed sign-ins of an address in a minute before 429 */
    public const FAILURES = 10;

    public const REALM = 'Exment';

    public function handle(Request $request): Response
    {
        if (!Features::enabled(Features::FILE_SERVER_DAV) || !Library::featureEnabled()) {
            abort(404);
        }
        // the library of WebDAV missing (Exment updated without "composer update"): told, not a 500
        if (!\Exceedone\Exment\Services\FileServer\Dav\DavAddress::installed()) {
            \Exceedone\Exment\Services\FileServer\Dav\DavAddress::logNeedsUpdate();
            return response(strval(exmtrans('file_server.dav_needs_update')), 503, ['Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => '3600']);
        }
        // https only: the app password goes in every request (Basic). Plain http only when the site
        // allows it (a test site of its own); behind a proxy, the proxy must be trusted (TrustProxies)
        if (!$request->isSecure() && !boolval(config('exment.file_server_dav_allow_http', false))) {
            return response('WebDAV needs https.', 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $limiter = 'dav-fail:' . UserApiKeys::siteHash() . ':' . IpAddress::limiterKey($request->ip());
        if (RateLimiter::tooManyAttempts($limiter, static::FAILURES)) {
            return response('', 429, ['Retry-After' => strval(RateLimiter::availableIn($limiter))]);
        }
        $name = $request->getUser();
        $password = $request->getPassword();
        $signed = is_string($name) && is_string($password) ? UserApiKeys::authenticateDav($request, $name, $password) : null;
        if (!isset($signed)) {
            if (is_string($name) || is_string($password)) {
                RateLimiter::hit($limiter, 60);
            }
            return response('', 401, ['WWW-Authenticate' => 'Basic realm="' . static::REALM . '", charset="UTF-8"']);
        }
        [$login, $key] = $signed;
        // the users the site lets use the API (ApiUsers): an app password is a way into the data as
        // the API is (a key made before the limit stops with it)
        if (!\Exceedone\Exment\Services\ApiUsers::allows($login)) {
            return response('', 403);
        }

        return $this->serve($request, $login, $key);
    }

    protected function serve(Request $request, LoginUser $login, UserApiKey $key): Response
    {
        // the user of the request (what reads \Exment::user() sees them)
        \Auth::guard('admin')->setUser($login);
        $access = new Access(intval($login->base_user_id), boolval($login->hasPermission(Permission::SYSTEM)));
        $context = new DavContext(new Library($access), $key);

        $server = new Server(new DavRoot($context));
        $server->setBaseUri(static::baseUri());
        $server->debugExceptions = false;
        // LOCK and UNLOCK (part 3): the clients that edit (Office, the Windows Explorer, the Finder of
        // a Mac) write only on a server that locks
        $locks = new DavLocks($context);
        $locks->setTree($server->tree);
        $server->addPlugin(new \Sabre\DAV\Locks\Plugin($locks));
        $server->addPlugin(new DavWin32Properties());
        $server->sapi = new DavCaptureSapi();
        $server->httpRequest = new DavRequest(
            $request->getMethod(),
            $request->getRequestUri(),
            static::headers($request),
            // the body as a stream: a file sent with PUT is never read all into memory
            $request->getContent(true)
        );
        $server->httpResponse = new DavResponse();
        DavCaptureSapi::$response = null;
        // what Library writes in the audit log meanwhile says it came by WebDAV, with which app password
        Audit::within($context->auditDetail(), function () use ($server) {
            $server->start();
        });

        return static::toResponse(DavCaptureSapi::$response ?? $server->httpResponse);
    }

    /** The path of the WebDAV tree: /{admin prefix}/dav/ */
    public static function baseUri(): string
    {
        return '/' . trim(url_join(strval(config('admin.route.prefix')), 'dav'), '/') . '/';
    }

    /**
     * @return array<string, string>
     */
    protected static function headers(Request $request): array
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            // never the credentials into Sabre (nothing of it needs them)
            if (strtolower($name) === 'authorization') {
                continue;
            }
            $headers[$name] = implode(', ', (array) $values);
        }
        return $headers;
    }

    /**
     * The types a browser runs or draws as a page (HTML, SVG, XML...): sent as a file to keep.
     */
    public const ACTIVE_TYPES = ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml',
        'text/javascript', 'application/javascript', 'application/ecmascript', 'text/ecmascript', 'application/x-shockwave-flash',
        'text/xsl', 'application/xslt+xml', 'application/rdf+xml', 'application/mathml+xml', 'text/vtt', 'multipart/x-mixed-replace'];

    protected static function toResponse(ResponseInterface $answer): Response
    {
        $headers = [];
        foreach ($answer->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }
        // a file of the file server is never a page of this site, whatever its type (an HTML or
        // an SVG put on it, then opened by its address in a browser that knows the app password):
        // the type as it says, no script, no frame; the active types are sent to keep
        $headers['X-Content-Type-Options'] = 'nosniff';
        $headers['Content-Security-Policy'] = "sandbox; default-src 'none'";
        $type = '';
        foreach ($headers as $name => $value) {
            if (strtolower(strval($name)) === 'content-type') {
                $type = strtolower(trim(explode(';', strval($value))[0]));
            }
        }
        if (in_array($type, static::ACTIVE_TYPES, true) || str_ends_with($type, '+xml')) {
            $headers['Content-Disposition'] = 'attachment';
        }
        $status = intval($answer->getStatus());
        $body = $answer->getBody();
        if (is_resource($body)) {
            // a part of a file (Range: a video, a large file resumed): Sabre has moved the stream to its
            // start and says its length; only that many bytes are sent (the stream goes to the end)
            $length = $answer->getHeader('Content-Length');
            $length = is_numeric($length) ? intval($length) : null;
            return new StreamedResponse(function () use ($body, $length) {
                if (isset($length)) {
                    $left = $length;
                    while ($left > 0 && !feof($body)) {
                        $chunk = fread($body, min($left, 1024 * 1024));
                        if ($chunk === false || $chunk === '') {
                            break;
                        }
                        $left -= strlen($chunk);
                        echo $chunk;
                    }
                } else {
                    fpassthru($body);
                }
                if (is_resource($body)) {
                    fclose($body);
                }
            }, $status, $headers);
        }
        return new Response(is_string($body) ? $body : strval($answer->getBodyAsString()), $status, $headers);
    }
}

