<?php

namespace Exceedone\Exment\Services\Plugin;

use App\Http\Controllers\Controller;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;
use BadMethodCallException;
use Response;

class PluginPageController extends Controller
{
    // @phpstan-ignore-next-line
    protected $pluginPage;
    // @phpstan-ignore-next-line
    protected $plugin;

    public function __construct(?PluginPublicBase $pluginPage)
    {
        $this->pluginPage = $pluginPage;
        $this->plugin = isset($pluginPage) ? $pluginPage->_plugin() : null ;
    }

    /**
     * @param  string  $method
     * @param  array   $parameters
     * @return mixed
     *
     */
    // @phpstan-ignore-next-line
    public function __call($method, $parameters)
    {
        if (!$this->pluginPage) {
            abort(404);
        }

        if (!method_exists($this->pluginPage, $method)) {
            throw new BadMethodCallException(sprintf(
                'Method %s::%s does not exist.',
                static::class,
                $method
            ));
        }

        // create html
        // @phpstan-ignore-next-line
        $result = call_user_func_array([$this->pluginPage, $method], array_values($parameters));

        if ($result instanceof \Symfony\Component\HttpFoundation\Response) {
            return $result;
        }

        $content = new Content();
        $content->row($result);
        // @phpstan-ignore-next-line
        if (method_exists($this->pluginPage, '_showHeader') && $this->pluginPage->_showHeader()) {
            $content->header($this->plugin->plugin_view_name)
            ->headericon($this->plugin->getOption('icon')?? 'fa-pencil');
        }

        return $content;
    }

    // @phpstan-ignore-next-line
    public function _readPublicFile(Request $request, ...$args)
    {
        // reject any traversal segments before joining
        foreach ($args as $arg) {
            if (!is_string($arg) || $arg === '' || strpos($arg, "\0") !== false
                || $arg === '..' || $arg === '.'
                || strpos($arg, '/') !== false || strpos($arg, '\\') !== false) {
                abort(404);
            }
        }

        // no plugin for this url (an old url, or a plugin that was removed): not found, not an error
        if (!isset($this->plugin)) {
            abort(404);
        }

        // get file path
        $path = implode('/', $args);

        // get base path
        $base_path = $this->plugin->getFullPath();
        $publicDir = path_join($base_path, 'public');
        $filePath = path_join($publicDir, $path);

        // if not exists, return 404
        if (!\File::exists($filePath)) {
            abort(404);
        }

        // ensure resolved path is contained within the plugin's public directory
        $realFile = realpath($filePath);
        $realPublic = realpath($publicDir);
        if ($realFile === false || $realPublic === false
            || strpos($realFile, rtrim($realPublic, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0) {
            abort(404);
        }

        $file = \File::get($realFile);
        $extension = pathinfo($realFile)['extension'] ?? '';

        switch ($extension) {
            case 'css':
                $mimeType = 'text/css';
                break;
            case 'js':
                $mimeType = 'text/javascript';
                break;
            default:
                $mimeType = \File::mimeType($realFile);
                break;
        }

        // create response
        $response = Response::make($file, 200);
        // @phpstan-ignore-next-line
        $response->header("Content-Type", $mimeType);

        static::setPublicFileCache($request, $response, $realFile, $file);

        return $response;
    }

    /** How long the browser keeps a file whose URL carries its version (seconds): one year. */
    public const PUBLIC_FILE_MAX_AGE = 31536000;

    /**
     * The caching of a public file of a plugin (ISS03038). The pages ask for the JS and CSS of the
     * plugins on every page; without caching each was fetched again (a request through the login,
     * with its queries, each time).
     *
     * - The URL carries ?ver= the version of the file (PluginPublicBase::getAssetVersion(): a hash of
     *   its content, else the version of the plugin): a new file is a new URL, so the browser keeps
     *   it a year without asking again ("immutable").
     * - Otherwise (no ver, or another one): the browser keeps it but asks each time; the file is
     *   sent again only when it changed (ETag / Last-Modified, else 304 Not Modified).
     *
     * "private": the files are behind the login, so no shared cache (a proxy) keeps them.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Symfony\Component\HttpFoundation\Response $response
     * @param string $realFile
     * @param string $content
     * @return void
     */
    protected static function setPublicFileCache($request, $response, string $realFile, string $content): void
    {
        $response->setEtag(substr(md5($content), 0, 16));
        $mtime = @filemtime($realFile);
        if ($mtime !== false) {
            $response->setLastModified((new \DateTime())->setTimestamp($mtime));
        }

        $ver = $request->query('ver');
        $current = is_string($ver) && $ver !== '' ? PluginPublicBase::contentHash($realFile) : null;
        if (is_string($ver) && isset($current) && hash_equals($current, $ver)) {
            $response->headers->set('Cache-Control', 'private, max-age=' . static::PUBLIC_FILE_MAX_AGE . ', immutable');
        } else {
            $response->headers->set('Cache-Control', 'private, no-cache');
        }
        // the browser has this very file: 304, without the content
        if (static::ifNoneMatchHas($request, strval($response->getEtag()))) {
            $response->setNotModified();
        } elseif (!$request->headers->has('If-None-Match')) {
            // no ETag asked about: If-Modified-Since
            $response->isNotModified($request);
        }
    }

    /**
     * Whether the If-None-Match of the request names the ETag of the file.
     *
     * The comparison is the weak one (RFC 9110 13.1.2: "W/" is not looked at), over each tag of a
     * comma list, and "*" matches. A tag is also the same with a suffix of the compression added by
     * the web server: Apache mod_deflate sends the ETag of a compressed answer as "<etag>-gzip"
     * (mod_brotli "<etag>-br", others "<etag>;gzip"), and the browser sends that tag back; compared
     * exactly, the file was sent again (200) on each page instead of 304.
     *
     * @param \Illuminate\Http\Request $request
     * @param string $etag the ETag of the response, quoted ("..." or W/"...")
     * @return bool
     */
    public static function ifNoneMatchHas($request, string $etag): bool
    {
        $header = $request->headers->get('If-None-Match');
        if (!is_string($header) || trim($header) === '' || $etag === '') {
            return false;
        }
        $own = static::normalizeEtag($etag);
        if ($own === '') {
            return false;
        }
        foreach (explode(',', $header) as $tag) {
            $tag = trim($tag);
            if ($tag === '*') {
                return true;
            }
            if ($tag !== '' && static::normalizeEtag($tag) === $own) {
                return true;
            }
        }
        return false;
    }

    /**
     * An ETag without W/, its quotes and a suffix of the compression ("-gzip", "-br", ";gzip").
     *
     * @param string $tag
     * @return string
     */
    protected static function normalizeEtag(string $tag): string
    {
        $tag = trim($tag);
        if (strncasecmp($tag, 'W/', 2) === 0) {
            $tag = substr($tag, 2);
        }
        // the suffix is inside the quotes ("abc-gzip") with Apache; also outside ("abc"-gzip)
        $tag = strval(preg_replace('/(?:-gzip|-br|;gzip)$/i', '', $tag));
        $tag = trim($tag, '"');
        return strval(preg_replace('/(?:-gzip|-br|;gzip)$/i', '', $tag));
    }
}
