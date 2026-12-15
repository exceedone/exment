<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Middleware\SecurityHeaders;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The pages of a signed-in user are sent with "Cache-Control: no-store": after the logout, the
 * "Back" of the browser does not show the page of the user from its cache. Responses that choose
 * their own caching (a file with max-age, a public asset) keep it; other types than HTML are not
 * changed.
 */
class AdminPageNoStoreTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    public function testThePagesOfASignedInUserAreNotStored(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $response = $this->get(admin_url(''));
        $response->assertOk();
        $this->assertStringContainsString('no-store', strval($response->headers->get('Cache-Control')));
        $this->assertStringContainsString('private', strval($response->headers->get('Cache-Control')));
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
    }

    public function testOtherResponsesKeepTheirCaching(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $middleware = new SecurityHeaders();
        $request = Request::create(admin_url('files/x'));

        // a file with its own max-age
        $file = $middleware->handle($request, fn () => new Response('x', 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=600']));
        $this->assertStringContainsString('max-age=600', strval($file->headers->get('Cache-Control')));
        $this->assertStringNotContainsString('no-store', strval($file->headers->get('Cache-Control')));

        // an HTML that chose its own caching
        $html = $middleware->handle($request, fn () => new Response('<p>x</p>', 200, ['Content-Type' => 'text/html', 'Cache-Control' => 'public, max-age=3600']));
        $this->assertStringNotContainsString('no-store', strval($html->headers->get('Cache-Control')));

        // not HTML (JSON of the ajax): not changed here
        $json = $middleware->handle($request, fn () => new Response('{}', 200, ['Content-Type' => 'application/json']));
        $this->assertStringNotContainsString('no-store', strval($json->headers->get('Cache-Control')));

        // a page without a signed-in user (the login page): not changed here
        \Auth::guard('admin')->logout();
        $page = $middleware->handle($request, fn () => new Response('<p>x</p>', 200, ['Content-Type' => 'text/html']));
        $this->assertStringNotContainsString('no-store', strval($page->headers->get('Cache-Control')));
    }

    /**
     * Downloads, exports and attachments (a file or a stream) and redirects are sent as before.
     */
    public function testFilesStreamsAndRedirectsAreNotChanged(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
        $middleware = new SecurityHeaders();
        $request = Request::create(admin_url('files/x'));

        // a file sent from the disk, even when it is an HTML file
        $binary = $middleware->handle($request, fn () => new BinaryFileResponse(__FILE__, 200, ['Content-Type' => 'text/html']));
        $this->assertStringNotContainsString('no-store', strval($binary->headers->get('Cache-Control')));
        $this->assertNull($binary->headers->get('Pragma'));

        // a stream (an export, a file of a cloud disk)
        $stream = $middleware->handle($request, fn () => new StreamedResponse(function () {
        }, 200, ['Content-Type' => 'text/html']));
        $this->assertStringNotContainsString('no-store', strval($stream->headers->get('Cache-Control')));
        $this->assertNull($stream->headers->get('Pragma'));

        // a redirect
        $redirect = $middleware->handle($request, fn () => redirect(admin_url('')));
        $this->assertStringNotContainsString('no-store', strval($redirect->headers->get('Cache-Control')));
    }
}
