<?php

namespace Exceedone\Exment\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The buttons that ask before they do something (stop all of BYO AI and start it again, undo or stop a work of an AI
 * worker, delete the remembered devices): the page as the browser reads it has the whole question in data-confirm and a
 * whole script in onsubmit, in every language, and with quotes, an apostrophe and a tag in the text (a site may write
 * its own words). JsonInAttributeTest looks at all views.
 */
class ConfirmButtonsTest extends FeatureTestBase
{
    private const HOSTILE = 'Stop "all"? It\'s <b>final</b> & \\ "quoted"';

    /** the texts asked, as the views use them */
    private const TEXTS = ['ai_guard.stop.resume_all_confirm', 'ai_guard.stop.stop_all_confirm', 'ai_agent.run.undo_confirm',
        'ai_agent.run.undo_confirm_children', 'ai_agent.run.cancel_confirm', '2factor.message.devices_clear_confirm'];

    /** @return array<string, array{0: string}> */
    public static function languages(): array
    {
        $out = [];
        foreach (['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'] as $locale) {
            $out[$locale] = [$locale];
        }
        return $out;
    }

    /**
     * @dataProvider languages
     */
    #[DataProvider('languages')]
    public function testTheQuestionIsWholeInThePage(string $locale): void
    {
        app()->setLocale($locale);
        foreach (self::TEXTS as $key) {
            $text = exmtrans($key);
            $this->assertStringNotContainsString($key, $text, "$locale has the text $key");
        }
        $this->assertQuestions($locale);

        app('translator')->addLines(array_fill_keys(array_map(fn ($key) => 'exment.' . $key, self::TEXTS), self::HOSTILE), $locale, 'exment');
        $this->assertSame(self::HOSTILE, exmtrans(self::TEXTS[0]), 'the words of the site are used');
        $this->assertQuestions("$locale, own words");
    }

    private function assertQuestions(string $label): void
    {
        session()->start();
        $run = ['id' => 1, 'agent' => 'AI', 'status' => 'done', 'status_label' => 'done', 'created_at' => '2026-12-23', 'values' => [], 'notes' => [],
            'references' => [], 'undo_skipped' => [], 'url' => 'http://localhost/data/a/1', 'can_undo' => true, 'can_cancel' => true];
        $child = ['table' => 'a', 'label' => 'b', 'draft' => false, 'values' => []];
        $device = (object)['user_agent' => 'x', 'created_at' => '2026-12-23', 'last_used_at' => null, 'expires_at' => '2026-12-24'];
        $pages = [
            [view('exment::ai_agent.stop', ['stopped' => 'x', 'resume_url' => '/resume', 'stop_url' => '/stop', 'max' => 100]), ['ai_guard.stop.resume_all_confirm']],
            [view('exment::ai_agent.stop', ['stopped' => null, 'resume_url' => '/resume', 'stop_url' => '/stop', 'max' => 100]), ['ai_guard.stop.stop_all_confirm']],
            [view('exment::ai_agent._run', ['run' => $run, 'actions' => true]), ['ai_agent.run.undo_confirm', 'ai_agent.run.cancel_confirm']],
            [view('exment::ai_agent._run', ['run' => $run + ['children' => [$child]], 'actions' => true]), ['ai_agent.run.undo_confirm_children', 'ai_agent.run.cancel_confirm']],
            [view('exment::auth.2factor.remembered-devices', ['devices' => [$device], 'action' => '/devices']), ['2factor.message.devices_clear_confirm']],
        ];
        foreach ($pages as [$view, $keys]) {
            $html = $view->render();
            $page = new \DOMDocument();
            $this->assertTrue(@$page->loadHTML('<?xml encoding="UTF-8"?><html><body>' . $html . '</body></html>'));
            $forms = $page->getElementsByTagName('form');
            $this->assertCount(count($keys), $forms, "$label: " . implode(', ', $keys));
            foreach ($keys as $i => $key) {
                $form = $forms->item($i);
                $this->assertInstanceOf(\DOMElement::class, $form);
                $this->assertSame('return confirm(this.dataset.confirm);', $form->getAttribute('onsubmit'), "$label: $key");
                $this->assertSame(exmtrans($key), $form->getAttribute('data-confirm'), "$label: $key");
            }
        }
    }
}
