<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Features;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Illuminate\Http\Request;

/**
 * The masking of the texts given to an AI (BYO AI, ISS03067): on or off, the default patterns
 * one by one, and the patterns of the administrators. The system administrators (Auth\Permission).
 */
class AiMaskingController extends SystemSettingPageControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_masking.header'), exmtrans('ai_masking.header'), exmtrans('ai_masking.description'), 'fa-eye-slash');
    }

    /**
     * The page answers "not found" while no feature that gives data to an AI is on (MCP, the AI
     * workers): the page of a feature turned off (Features::deny), as the other pages of BYO AI.
     *
     * @return Content|\Symfony\Component\HttpFoundation\Response
     */
    public function index(Request $request, Content $content)
    {
        if (!AiDataFilter::settingShown()) {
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
        ];
    }

    protected function setFields(WidgetForm $form): void
    {
        $form->descriptionHtml(esc_html(exmtrans('ai_masking.description')));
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
    }

    /**
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|\Symfony\Component\HttpFoundation\Response
     */
    public function post(Request $request)
    {
        if (!AiDataFilter::settingShown()) {
            return Features::deny(Features::AI_AGENT, $request);
        }
        [$patterns, $errors] = AiMasking::parsePatterns(strval($request->get('patterns')));
        if (count($errors) > 0) {
            return back()->withInput()->withErrors(['patterns' => implode(' ', $errors)]);
        }
        $on = array_values(array_filter(array_map('strval', (array)$request->get('defaults', [])), fn ($v) => $v !== ''));
        AiMasking::save(boolval($request->get('enabled')), array_values(array_diff(AiMasking::DEFAULTS, $on)), $patterns);
        System::clearCache();
        admin_toastr(trans('admin.save_succeeded'));
        return redirect(admin_url($this->uri()));
    }
}
