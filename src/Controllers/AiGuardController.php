<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\Ai\AnthropicProvider;
use Exceedone\Exment\Services\AiFeatures\ByoAiChat;
use Exceedone\Exment\Services\AiFeatures\AiFeatureAccess;
use Exceedone\Exment\Services\AiFeatures\AiFeatureLog;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcr;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Box;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Illuminate\Http\Request;

/**
 * The guard of BYO AI (ISS03067, stage 2): the AI apps a person may connect through MCP, what to do
 * with the others, and the providers and models the server may call. The system administrators
 * (Auth\Permission); "not found" while the feature of the AI workers is off (Features).
 *
 * The features of AI that use BYO AI (ISS03119): the model of AI-OCR (only the models that read
 * documents, AiVision) and of the chatbot (none by default: off), and what they sent (the send log,
 * never the data).
 *
 * The limits of the cost of AI (ISS03119, AiCostFields): the monthly limit of the site and of a
 * person, the caps of one request, the prices of the models not known, and the use of this month.
 */
class AiGuardController extends SystemSettingPageControllerBase
{
    use AiCostFields;

    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_guard.header'), exmtrans('ai_guard.header'), exmtrans('ai_guard.description'), 'fa-shield');
    }

    protected function uri(): string
    {
        return 'ai_guard';
    }

    protected function group(): string
    {
        return AiGuard::SETTING;
    }

    protected function title(): string
    {
        return strval(exmtrans('ai_guard.header'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function values(): array
    {
        $settings = AiGuard::settings();
        return [
            'clients_enabled' => $settings['clients']['enabled'] ? '1' : '0',
            'client_names' => implode("\n", $settings['clients']['names']),
            'clients_unknown' => $settings['clients']['unknown'],
            'server_enabled' => $settings['server']['enabled'] ? '1' : '0',
            'server_providers' => $settings['server']['providers'],
            'server_models' => $settings['server']['models'],
            'limit_site_mb' => intdiv($settings['limits']['site_bytes'], 1048576),
            'limit_agent_rows' => $settings['limits']['agent_rows'],
            'limit_user_rows' => $settings['limits']['user_rows'],
            'byo_ai_ocr_model' => ByoAiOcr::model(),
            'byo_ai_chat_model' => ByoAiChat::model(),
        ] + $this->costValues();
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $content = parent::index($request, $content);
        // what AI cost this month (an estimate)
        $content->row(new Box(strval(exmtrans('ai_guard.cost.usage_header')), static::costUsageHtml()));
        // what the features of AI sent (never the data)
        $content->row(new Box(strval(exmtrans('byo_ai_feature.sent.header')), AiFeatureLog::html()));
        // who may use the features that give data to an AI (Feature management)
        $content->row(new Box(strval(exmtrans('byo_ai_security.access.header')), AiFeatureAccess::html()));
        return $content;
    }

    /**
     * The models AI-OCR may use: those that read documents, allowed by the guard ('' : none, off).
     *
     * @return array<string, string>
     */
    public static function ocrModelOptions(): array
    {
        $options = ['' => strval(exmtrans('ai_guard.ocr.none'))];
        foreach (AiVision::selectableModels() as $model) {
            $options[$model] = $model;
        }
        return $options;
    }

    /**
     * The models the chatbot may use: those the guard allows ('' : none, off).
     *
     * @return array<string, string>
     */
    public static function chatModelOptions(): array
    {
        $options = ['' => strval(exmtrans('ai_guard.ocr.none'))];
        foreach (ByoAiChat::models() as $model) {
            $options[$model] = $model;
        }
        return $options;
    }

    /**
     * The models the server may be told to call: those of the prices of the settings, and the model
     * of the settings.
     *
     * @return array<string, string>
     */
    public static function modelOptions(): array
    {
        $models = array_map('strval', array_keys((array)config('exment.ai_agent.prices', [])));
        $models[] = strval(config('exment.ai_agent.model', AiProviders::DEFAULT_MODEL));
        $options = [];
        foreach ($models as $model) {
            if ($model !== '') {
                $options[$model] = $model;
            }
        }
        return $options;
    }

    protected function setFields(WidgetForm $form): void
    {
        $form->descriptionHtml(esc_html(exmtrans('ai_guard.description')));
        // the limit of the cost of the site: reached, near, or the default
        $banner = static::costBannerHtml();
        if ($banner !== '') {
            $form->descriptionHtml($banner);
        }

        $form->exmheader(exmtrans('ai_guard.allow.clients_header'))->hr();
        $form->switchbool('clients_enabled', exmtrans('ai_guard.allow.clients_enabled'))
            ->help(exmtrans('ai_guard.allow.help.clients_enabled'));
        $form->textarea('client_names', exmtrans('ai_guard.allow.client_names'))
            ->rows(5)
            ->attribute(['placeholder' => "Claude\nChatGPT\nMicrosoft Copilot"])
            ->help(exmtrans('ai_guard.allow.help.client_names', ['max' => AiGuard::MAX_CLIENTS]));
        $form->radio('clients_unknown', exmtrans('ai_guard.allow.clients_unknown'))
            ->options([
                AiGuard::UNKNOWN_REFUSE => exmtrans('ai_guard.allow.unknown_options.refuse'),
                AiGuard::UNKNOWN_FLAG => exmtrans('ai_guard.allow.unknown_options.flag'),
            ])
            ->default(AiGuard::UNKNOWN_REFUSE)
            ->help(exmtrans('ai_guard.allow.help.clients_unknown'));
        $form->descriptionHtml('<div class="alert alert-info" style="margin-bottom:0">' . esc_html(exmtrans('ai_guard.allow.help.self_declared')) . '</div>');

        $form->exmheader(exmtrans('ai_guard.allow.server_header'))->hr();
        $form->switchbool('server_enabled', exmtrans('ai_guard.allow.server_enabled'))
            ->help(exmtrans('ai_guard.allow.help.server_enabled'));
        $form->checkbox('server_providers', exmtrans('ai_guard.allow.server_providers'))
            ->options([AnthropicProvider::NAME => 'Anthropic'])
            ->help(exmtrans('ai_guard.allow.help.server_providers'));
        $form->checkbox('server_models', exmtrans('ai_guard.allow.server_models'))
            ->options(static::modelOptions())
            ->help(exmtrans('ai_guard.allow.help.server_models'));

        // the daily limits of the data given to AI (0: none)
        $form->exmheader(exmtrans('ai_guard.limits.header'))->hr();
        $form->descriptionHtml(esc_html(exmtrans('ai_guard.limits.help')));
        $form->number('limit_site_mb', exmtrans('ai_guard.limits.site_mb'))->min(0)->default(0);
        $form->number('limit_agent_rows', exmtrans('ai_guard.limits.agent_rows'))->min(0)->default(0);
        $form->number('limit_user_rows', exmtrans('ai_guard.limits.user_rows'))->min(0)->default(0);

        // AI-OCR: only a model that reads documents (none: off)
        $form->exmheader(exmtrans('ai_guard.ocr.header'))->hr();
        $form->select('byo_ai_ocr_model', exmtrans('ai_guard.ocr.model'))
            ->options(static::ocrModelOptions())
            ->disableClear()
            ->help(exmtrans('ai_guard.ocr.help'));

        // the chatbot: a model allowed (none: off)
        $form->exmheader(exmtrans('ai_guard.chat.header'))->hr();
        $form->select('byo_ai_chat_model', exmtrans('ai_guard.chat.model'))
            ->options(static::chatModelOptions())
            ->disableClear()
            ->help(exmtrans('ai_guard.chat.help'));

        // the limits of the cost of AI (all the uses by the server)
        $this->setCostFields($form);

        $form->descriptionHtml('<a href="' . esc_html(admin_url('ai_usage')) . '"><i class="fa fa-bar-chart" aria-hidden="true"></i> ' . esc_html(exmtrans('ai_usage.header')) . '</a>');
        $form->descriptionHtml('<a href="' . esc_html(admin_url('ai_masking')) . '"><i class="fa fa-eye-slash" aria-hidden="true"></i> ' . esc_html(exmtrans('ai_masking.header')) . '</a>');
    }

    /**
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function post(Request $request)
    {
        // the limits of the cost first: a wrong number saves nothing
        $errors = $this->saveCost($request);
        if (!is_null($errors)) {
            return back()->withInput()->withErrors($errors);
        }
        $list = fn (string $key) => array_values(array_filter(array_map('strval', (array)$request->get($key, [])), fn ($v) => $v !== ''));
        AiGuard::saveAllowed(
            boolval($request->get('clients_enabled')),
            AiGuard::namesOf(strval($request->get('client_names'))),
            strval($request->get('clients_unknown', AiGuard::UNKNOWN_REFUSE)),
            boolval($request->get('server_enabled')),
            array_values(array_intersect($list('server_providers'), [AnthropicProvider::NAME])),
            array_values(array_intersect($list('server_models'), array_keys(static::modelOptions())))
        );
        AiGuard::saveLimits(
            max(0, intval($request->get('limit_site_mb'))) * 1048576,
            max(0, intval($request->get('limit_agent_rows'))),
            max(0, intval($request->get('limit_user_rows')))
        );
        // after the models allowed: a model no longer allowed is not kept
        if ($request->has('byo_ai_ocr_model')) {
            ByoAiOcr::saveModel(strval($request->get('byo_ai_ocr_model')));
        }
        if ($request->has('byo_ai_chat_model')) {
            ByoAiChat::saveModel(strval($request->get('byo_ai_chat_model')));
        }
        admin_toastr(trans('admin.save_succeeded'));
        return redirect(admin_url($this->uri()));
    }
}
