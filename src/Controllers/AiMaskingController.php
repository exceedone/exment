<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Features;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Illuminate\Http\Request;

/**
 * The masking of the texts given to an AI (ISS03067), for every AI feature (BYO AI, MCP, the AI agents, and the
 * features registered with AiMasking::showSettingWhen()): on or off, the default types one by one, and the patterns, words and
 * labels of the administrators. The system administrators (Auth\Permission).
 */
class AiMaskingController extends SystemSettingPageControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_masking.header'), exmtrans('ai_masking.header'), exmtrans('ai_masking.description'), 'fa-eye-slash');
    }

    /**
     * The page answers "not found" while no feature that gives data to an AI is on (MCP, the AI
     * workers, or a feature registered with AiMasking::showSettingWhen()): the page of a feature turned off (Features::deny), as the other pages of BYO AI.
     *
     * @return Content|\Symfony\Component\HttpFoundation\Response
     */
    public function index(Request $request, Content $content)
    {
        if (!AiMasking::settingShown()) {
            return Features::deny(Features::AI_AGENT, $request);
        }
        return parent::index($request, $content);
    }

    protected function uri(): string
    {
        return 'ai_masking';
    }

    protected function group(): string
    {
        return AiMasking::SETTING;
    }

    protected function title(): string
    {
        return strval(exmtrans('ai_masking.header'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function values(): array
    {
        $settings = AiMasking::settings();
        return [
            'enabled' => $settings['enabled'] ? '1' : '0',
            'defaults' => array_values(array_diff(AiMasking::DEFAULTS, $settings['off'])),
            'patterns' => AiMasking::patternsText($settings['patterns']),
            'terms' => implode("\n", $settings['terms']),
            'labels' => implode("\n", $settings['labels']),
        ];
    }

    protected function setFields(WidgetForm $form): void
    {
        $form->descriptionHtml(esc_html(exmtrans('ai_masking.description')));
        $form->descriptionHtml(esc_html(exmtrans('ai_masking.scope')));
        $form->switchbool('enabled', exmtrans('ai_masking.enabled'))
            ->help(exmtrans('ai_masking.help.enabled'));
        $options = [];
        foreach (AiMasking::DEFAULTS as $name) {
            $options[$name] = exmtrans('ai_masking.patterns_default.' . $name);
        }
        $form->checkbox('defaults', exmtrans('ai_masking.defaults'))
            ->options($options)
            ->help(exmtrans('ai_masking.help.defaults'));
        $form->textarea('patterns', exmtrans('ai_masking.patterns'))
            ->rows(6)
            ->attribute(['placeholder' => exmtrans('ai_masking.patterns_placeholder')])
            ->help(exmtrans('ai_masking.help.patterns', ['max' => AiMasking::MAX_PATTERNS]));
        $form->textarea('terms', exmtrans('ai_masking.terms'))
            ->rows(4)
            ->attribute(['placeholder' => exmtrans('ai_masking.terms_placeholder')])
            ->help(exmtrans('ai_masking.help.terms', ['max' => AiMasking::MAX_TERMS]));
        $form->textarea('labels', exmtrans('ai_masking.labels'))
            ->rows(4)
            ->attribute(['placeholder' => exmtrans('ai_masking.labels_placeholder')])
            ->help(exmtrans('ai_masking.help.labels', ['max' => AiMasking::MAX_LABELS]));
    }

    /**
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|\Symfony\Component\HttpFoundation\Response
     */
    public function post(Request $request)
    {
        if (!AiMasking::settingShown()) {
            return Features::deny(Features::AI_AGENT, $request);
        }
        [$patterns, $errors] = AiMasking::parsePatterns(strval($request->get('patterns')));
        [$terms, $termErrors] = AiMasking::parseLines(strval($request->get('terms')), 'terms');
        [$labels, $labelErrors] = AiMasking::parseLines(strval($request->get('labels')), 'labels');
        $invalid = array_filter([
            'patterns' => implode(' ', $errors),
            'terms' => implode(' ', $termErrors),
            'labels' => implode(' ', $labelErrors),
        ], fn ($message) => $message !== '');
        if (count($invalid) > 0) {
            return back()->withInput()->withErrors($invalid);
        }
        $on = array_values(array_filter(array_map('strval', (array)$request->get('defaults', [])), fn ($v) => $v !== ''));
        AiMasking::save(boolval($request->get('enabled')), array_values(array_diff(AiMasking::DEFAULTS, $on)), $patterns, $terms, $labels);
        System::clearCache();
        admin_toastr(trans('admin.save_succeeded'));
        return redirect(admin_url($this->uri()));
    }
}
