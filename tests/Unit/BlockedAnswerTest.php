<?php

namespace Exceedone\Exment\Tests\Unit;

/**
 * An ajax answer that did not come from Exment (a firewall or a proxy in front of the site): the
 * notice of blocked_notice.js says so, and the handlers of the calls do not show an error of their own.
 */
class BlockedAnswerTest extends UnitTestBase
{
    protected function source(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path));
    }

    public function testTheNoticeTellsTheAnswersApart(): void
    {
        $js = $this->source('public/vendor/exment/js/blocked_notice.js');
        // a JSON answer without the mark is still Exment's; a page is not
        $this->assertStringContainsString("return !hasMark && isJson !== true && STATUSES.indexOf(Number(status)) >= 0;", $js);
        // a page where JSON was asked, without an error status (the sign-in page of a proxy)
        $this->assertStringContainsString("return !!expectsJson && !json && Number(xhr.status) >= 200 && Number(xhr.status) < 300", $js);
        $this->assertStringContainsString('isBlockedXhr: isBlockedXhr,', $js);
        $this->assertStringContainsString('fromXhr: fromXhr,', $js);
        // shown once for an answer
        $this->assertStringContainsString('xhr.exmentBlockedShown = true;', $js);
    }

    public function testTheHandlersOfTheCallsLeaveItToTheNotice(): void
    {
        foreach (['src/Web/ts/common.ts', 'public/vendor/exment/js/common.js'] as $path) {
            $source = $this->source($path);
            $start = strpos($source, 'static CallbackExmentAjax(res, resolve = null) {');
            $this->assertNotFalse($start, $path);
            $this->assertStringContainsString('CommonEvent.isBlockedAnswer(res)', substr($source, $start, 400), $path);
            $this->assertStringContainsString('notice.isBlockedXhr(xhr, true)', $source, $path);
        }
        foreach (['src/Web/ts/modal.ts', 'public/vendor/exment/js/modal.js'] as $path) {
            $source = $this->source($path);
            $blocked = strpos($source, 'Exment.CommonEvent.isBlockedAnswer(res)');
            $this->assertNotFalse($blocked, $path);
            $this->assertLessThan(strpos($source, 'Exment.CommonEvent.UndefinedError();', $blocked), $blocked, $path);
        }
    }

    public function testTheNoticeIsInEveryLanguage(): void
    {
        foreach (['ja', 'en', 'vi', 'zh_CN', 'ko', 'de', 'es'] as $locale) {
            $texts = trans('exment::exment.blocked_notice', [], $locale);
            $this->assertIsArray($texts, $locale);
            foreach (['title', 'body', 'details', 'help', 'close'] as $key) {
                $this->assertNotEmpty($texts[$key] ?? null, "$locale: $key");
            }
        }
    }
}
