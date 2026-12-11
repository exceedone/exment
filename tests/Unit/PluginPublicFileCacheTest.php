<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\Plugin\PluginPageController;
use Exceedone\Exment\Services\Plugin\PluginPublicBase;
use Illuminate\Http\Request;

/**
 * The public files of a plugin (its JS and CSS) are kept by the browser (ISS03038). The pages ask
 * for them on every page with ?ver= the version of the file; they were sent "no-cache", so each page
 * fetched them again, each fetch a request through the login with its queries.
 *
 * - ?ver= the version of the file: kept a year, not asked again (immutable);
 * - no ver, or another one: asked each time, 304 while the file is the same (ETag / Last-Modified).
 */
class PluginPublicFileCacheTest extends UnitTestBase
{
    /** @var string */
    protected $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'exment_pfc_' . uniqid('', true);
        @mkdir($this->root . '/public/js', 0777, true);
        file_put_contents($this->root . '/public/js/app.js', 'console.log(1);');
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/public/js/app.js');
        @rmdir($this->root . '/public/js');
        @rmdir($this->root . '/public');
        @rmdir($this->root);
        parent::tearDown();
    }

    public function testAFileOfItsVersionIsKeptAYear(): void
    {
        $ver = PluginPublicBase::contentHash($this->root . '/public/js/app.js');
        $this->assertNotNull($ver);

        $response = $this->controller()->_readPublicFile(Request::create('/admin/plugins/x/public/js/app.js', 'GET', ['ver' => $ver]), 'js', 'app.js');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('console.log(1);', $response->getContent());
        $this->assertSame('text/javascript', $response->headers->get('Content-Type'));
        $this->assertTrue($response->headers->hasCacheControlDirective('immutable'));
        $this->assertSame('31536000', strval($response->headers->getCacheControlDirective('max-age')));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'), 'behind the login: no shared cache');
        $this->assertFalse($response->headers->hasCacheControlDirective('no-cache'));
    }

    public function testAFileOfAnotherVersionIsAskedAgain(): void
    {
        foreach ([[], ['ver' => '1.0.0'], ['ver' => 'abcdefabcdef']] as $query) {
            $response = $this->controller()->_readPublicFile(Request::create('/admin/plugins/x/public/js/app.js', 'GET', $query), 'js', 'app.js');

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('console.log(1);', $response->getContent());
            $this->assertTrue($response->headers->hasCacheControlDirective('no-cache'), strval(json_encode($query)));
            $this->assertFalse($response->headers->hasCacheControlDirective('immutable'));
            $this->assertNotEmpty($response->headers->get('ETag'));
            $this->assertNotEmpty($response->headers->get('Last-Modified'));
        }
    }

    public function testTheSameFileIsNotSentAgain(): void
    {
        $first = $this->controller()->_readPublicFile(Request::create('/admin/plugins/x/public/js/app.js'), 'js', 'app.js');
        $etag = strval($first->headers->get('ETag'));

        $request = Request::create('/admin/plugins/x/public/js/app.js', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => $etag]);
        $response = $this->controller()->_readPublicFile($request, 'js', 'app.js');
        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', strval($response->getContent()));

        // the file changed: sent again
        file_put_contents($this->root . '/public/js/app.js', 'console.log(2);');
        $response = $this->controller()->_readPublicFile($request, 'js', 'app.js');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('console.log(2);', $response->getContent());
    }

    public function testATagOfTheCompressionIsTheSameFile(): void
    {
        $first = $this->controller()->_readPublicFile(Request::create('/admin/plugins/x/public/js/app.js'), 'js', 'app.js');
        $etag = strval($first->headers->get('ETag'));
        $bare = trim($etag, '"');
        $this->assertNotSame('', $bare);

        // Apache mod_deflate sends the ETag as "<etag>-gzip" and the browser sends it back
        $sameFile = [
            '"' . $bare . '-gzip"',
            '"' . $bare . '-br"',
            '"' . $bare . ';gzip"',
            'W/"' . $bare . '-gzip"',
            'W/"' . $bare . '"',
            '"' . $bare . '"-gzip',
            '"other", "' . $bare . '-gzip"',
            '"other",W/"' . $bare . '-br" , "more"',
            '*',
        ];
        foreach ($sameFile as $ifNoneMatch) {
            $request = Request::create('/admin/plugins/x/public/js/app.js', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => $ifNoneMatch]);
            $response = $this->controller()->_readPublicFile($request, 'js', 'app.js');
            $this->assertSame(304, $response->getStatusCode(), $ifNoneMatch);
            $this->assertSame('', strval($response->getContent()), $ifNoneMatch);
        }

        $otherFile = [
            '"other-gzip"',
            '"' . $bare . 'x-gzip"',
            '"' . $bare . '-gzipx"',
            '"' . substr($bare, 1) . '-gzip"',
            '"-gzip"',
            '""',
        ];
        foreach ($otherFile as $ifNoneMatch) {
            $request = Request::create('/admin/plugins/x/public/js/app.js', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => $ifNoneMatch]);
            $response = $this->controller()->_readPublicFile($request, 'js', 'app.js');
            $this->assertSame(200, $response->getStatusCode(), $ifNoneMatch);
            $this->assertSame('console.log(1);', $response->getContent(), $ifNoneMatch);
        }

        // a tag that does not match: If-Modified-Since is not looked at (RFC 9110 13.1.3)
        $request = Request::create('/admin/plugins/x/public/js/app.js', 'GET', [], [], [], [
            'HTTP_IF_NONE_MATCH' => '"other"',
            'HTTP_IF_MODIFIED_SINCE' => gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT',
        ]);
        $this->assertSame(200, $this->controller()->_readPublicFile($request, 'js', 'app.js')->getStatusCode());

        // no If-None-Match: If-Modified-Since as before
        $request = Request::create('/admin/plugins/x/public/js/app.js', 'GET', [], [], [], [
            'HTTP_IF_MODIFIED_SINCE' => gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT',
        ]);
        $this->assertSame(304, $this->controller()->_readPublicFile($request, 'js', 'app.js')->getStatusCode());

        // the file changed: the old tag with -gzip is another file
        file_put_contents($this->root . '/public/js/app.js', 'console.log(2);');
        $request = Request::create('/admin/plugins/x/public/js/app.js', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => '"' . $bare . '-gzip"']);
        $response = $this->controller()->_readPublicFile($request, 'js', 'app.js');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('console.log(2);', $response->getContent());
    }

    public function testTheFilesAreReadWithoutThePageBootstrap(): void
    {
        $groups = app('router')->getMiddlewareGroups();
        $this->assertSame(['admin.auth', 'admin.auth-2factor'], $groups['admin_plugin_public'] ?? null, 'the login is checked as before; no page is readied for a file');
    }

    /** A controller whose plugin reads its files from $this->root. */
    protected function controller(): PluginPageController
    {
        $controller = new PluginPageController(null);
        $plugin = new class ($this->root) {
            /** @var string|null */
            public $version = '1.0.0';

            public function __construct(private string $root)
            {
            }

            // @phpstan-ignore-next-line - stub of Plugin::getFullPath(...$pass_array)
            public function getFullPath(...$args)
            {
                return $this->root;
            }
        };
        (new \ReflectionProperty(PluginPageController::class, 'plugin'))->setValue($controller, $plugin);
        return $controller;
    }
}
