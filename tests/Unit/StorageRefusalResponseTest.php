<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Exceptions\StorageConversionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The answer to a refused change of the storage is made in one place, Exment::storageRefusal(), for the
 * screens (Exment::error) and the API (the exception handler) (ISS00064 H-18).
 */
class StorageRefusalResponseTest extends UnitTestBase
{
    /**
     * @param array<mixed> $headers
     */
    private function request(string $method, string $path, array $headers = []): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create('/' . ltrim($path, '/'), $method, [], [], [], $server);
        $request->setLaravelSession(app('session')->driver());
        $this->app->instance('request', $request);
        return $request;
    }

    private function refusal(): StorageConversionException
    {
        return new StorageConversionException('column update refused: table storage is json/dualwrite', ['column' => 'x']);
    }

    public function testAReadAndAnotherExceptionKeepTheDefaultAnswer(): void
    {
        $request = $this->request('GET', 'admin/data/foo/1/edit');
        $this->assertNull(\Exment::storageRefusal($request, $this->refusal()));
        $request = $this->request('POST', 'admin/data/foo');
        $this->assertNull(\Exment::storageRefusal($request, new \RuntimeException('x')));
    }

    public function testTheApiGetsJsonWithTheReason(): void
    {
        $request = $this->request('POST', admin_base_path('api/data/foo'), ['Accept' => 'application/json']);
        $response = \Exment::storageRefusal($request, $this->refusal());
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('column update refused: table storage is json/dualwrite', json_decode($response->getContent(), true)['message']);
    }

    public function testAScreenIsToldOnThePageItCameFrom(): void
    {
        $request = $this->request('POST', admin_base_path('data/foo'));
        $response = \Exment::storageRefusal($request, $this->refusal());
        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testAnAjaxScreenGetsTheToastrInTheAjaxAnswer(): void
    {
        $request = $this->request('POST', admin_base_path('data/foo'), ['X-Requested-With' => 'XMLHttpRequest']);
        $response = \Exment::storageRefusal($request, $this->refusal());
        $this->assertInstanceOf(JsonResponse::class, $response);
        $body = json_decode($response->getContent(), true);
        $this->assertFalse($body['result']);
        $this->assertStringContainsString('column update refused', $body['toastr']);
    }

    public function testBothEntryPointsUseIt(): void
    {
        $request = $this->request('POST', admin_base_path('data/foo'));
        $response = \Exment::error($request, $this->refusal(), function () {
            return 'not reached';
        });
        $this->assertInstanceOf(RedirectResponse::class, $response, 'Exment::error answers a screen');

        $request = $this->request('POST', admin_base_path('api/data/foo'), ['Accept' => 'application/json']);
        $response = \Exment::error($request, $this->refusal(), function ($request, $exception) {
            return \Exment::storageRefusal($request, $exception);
        });
        $this->assertInstanceOf(JsonResponse::class, $response, 'the API answer is the one of the handler callback');
    }
}
