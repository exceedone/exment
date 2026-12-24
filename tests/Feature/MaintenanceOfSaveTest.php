<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Middleware\MarkMaintenance;
use Exceedone\Exment\Middleware\MarkResponse;
use Exceedone\Exment\Services\InputCut;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Http\Request;

/**
 * A save while the site is in maintenance ("artisan down", an update): the 503 has the mark of Exment, so the page
 * (form_limit.js) can say that nothing was saved. A 503 of something else has no mark: it may have been saved.
 */
class MaintenanceOfSaveTest extends FeatureTestBase
{
    private function down(): void
    {
        // no file is written: another test, or a site beside it, is not in maintenance
        $this->app->instance(MaintenanceMode::class, new class () implements MaintenanceMode {
            /** @param array<string, mixed> $payload */
            public function activate(array $payload): void
            {
            }

            public function deactivate(): void
            {
            }

            public function active(): bool
            {
                return true;
            }

            /** @return array<string, mixed> */
            public function data(): array
            {
                return [];
            }
        });
    }

    public function testASaveInMaintenanceIsRefusedWithTheMark(): void
    {
        $this->down();
        $url = admin_url('data/user/1');
        foreach ([
            'the page (PJAX)' => ['X-Requested-With' => 'XMLHttpRequest', 'X-PJAX' => 'true', 'X-PJAX-Container' => '#pjax-container', 'Accept' => 'text/html, */*; q=0.01'],
            'a window or a button' => ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'],
        ] as $name => $headers) {
            $response = $this->withHeaders($headers)->post($url, ['_method' => 'PUT', 'value' => ['x' => '1']]);
            $response->assertStatus(503);
            $this->assertSame('1', $response->headers->get(MarkResponse::HEADER), $name);
        }
    }

    public function testOnlyTheMaintenanceGetsTheMark(): void
    {
        $answer = fn (int $status) => (new MarkMaintenance())->handle(Request::create('/admin', 'POST'), fn () => response('', $status));
        $this->assertFalse($answer(503)->headers->has(MarkResponse::HEADER), 'a 503 without the maintenance');
        $this->down();
        $this->assertTrue($answer(503)->headers->has(MarkResponse::HEADER));
        $this->assertFalse($answer(413)->headers->has(MarkResponse::HEADER), 'blocked_notice.js looks at the mark of the others');
    }

    public function testThePageHasTheWordsInEveryLanguage(): void
    {
        $texts = [];
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
            app()->setLocale($locale);
            $texts[$locale] = InputCut::scriptConfig()['textMaintenance'];
        }
        $this->assertCount(7, array_unique($texts));
        $this->assertStringNotContainsString('maintenance_of_save', implode($texts));
    }
}
