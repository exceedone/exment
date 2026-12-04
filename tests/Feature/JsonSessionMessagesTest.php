<?php

namespace Exceedone\Exment\Tests\Feature;

use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\MessageBag;

/**
 * The messages of the screens with a session kept as JSON (config session.serialization "json",
 * the default of the Laravel 13 skeleton): a session kept so has no object, so a MessageBag flashed
 * comes back as an array on the next request (ISS00349). The pages still show them. The toastr and
 * the alerts of the layout are in exment-admin-core (its tests run with JSON); here, the page of
 * Exment that reads a message of the session itself: the login page.
 */
class JsonSessionMessagesTest extends FeatureTestBase
{
    /**
     * A session kept as JSON, as the next request reads it: $flash is flashed and saved, then the
     * session is read again from its handler, and the application uses that one.
     *
     * @param array<string, mixed> $flash
     */
    protected function nextRequestWithJsonSession(array $flash): Store
    {
        $handler = new ArraySessionHandler(10);
        $first = new Store('exment_json_session_test', $handler, null, 'json');
        $first->start();
        foreach ($flash as $key => $value) {
            $first->flash($key, $value);
        }
        $first->save();

        $next = new Store('exment_json_session_test', $handler, $first->getId(), 'json');
        $next->start();
        // the session of the application is that one (the driver kept by the session manager)
        $manager = $this->app['session'];
        $manager->setDefaultDriver('json-test');
        $drivers = new \ReflectionProperty(\Illuminate\Support\Manager::class, 'drivers');
        $drivers->setAccessible(true);
        $drivers->setValue($manager, ['json-test' => $next]);
        $this->app->instance('session.store', $next);
        return $next;
    }

    public function testAMessageBagComesBackAsAnArray(): void
    {
        $next = $this->nextRequestWithJsonSession(['error' => new MessageBag(['message' => 'x'])]);
        // what the pages have to read
        $this->assertIsArray($next->get('error'));
        $this->assertSame(['message' => ['x']], $next->get('error'));
    }

    public function testTheErrorOfTheLoginPageIsShown(): void
    {
        $this->nextRequestWithJsonSession(['error' => new MessageBag(['message' => 'The page has expired (kept as JSON)'])]);
        $html = view('exment::auth.login', ['show_default_form' => true, 'show_default_login_provider' => false, 'login_providers' => [], 'form_providers' => [], 'errors' => new \Illuminate\Support\ViewErrorBag()])->render();
        $this->assertStringContainsString('The page has expired (kept as JSON)', $html);
    }
}
