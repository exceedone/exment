<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\OperationLog;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiEndpoint;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiModels;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\Ai\AnthropicProvider;
use Exceedone\Exment\Services\Ai\GeminiProvider;
use Exceedone\Exment\Services\Ai\OpenAiProvider;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\LogManagement\LogWriter;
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
 * The providers of BYO AI (ISS03119): the provider (Anthropic, OpenAI-compatible, Gemini), the key
 * of each (encrypted, never shown again; the screen first, then the server), the base URL of each (a
 * local LLM: Ollama, vLLM, LM Studio...; checked by AiEndpoint) and the models of each with what each can do (read images,
 * read PDFs, call tools: AiModels).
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
            'ai_provider' => AiProviders::providerName(),
            'ai_base_url_' . AnthropicProvider::NAME => strval(AiModels::screen(AnthropicProvider::NAME)['base_url'] ?? ''),
            'ai_base_url_' . OpenAiProvider::NAME => strval(AiModels::screen(OpenAiProvider::NAME)['base_url'] ?? ''),
            'ai_base_url_' . GeminiProvider::NAME => strval(AiModels::screen(GeminiProvider::NAME)['base_url'] ?? ''),
            'ai_openai_model' => AiProviders::model(OpenAiProvider::NAME),
            'ai_gemini_model' => AiProviders::model(GeminiProvider::NAME),
            // "a paid API key" as saved (shown again when the page is opened)
            'ai_gemini_paid' => boolval(AiModels::screen(GeminiProvider::NAME)['paid'] ?? false) ? '1' : '0',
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
     * The models the server may be told to call: those of the provider of the settings (AiModels),
     * and the model of the settings.
     *
     * @return array<string, string>
     */
    public static function modelOptions(): array
    {
        $models = AiModels::names();
        $model = AiProviders::model();
        if ($model !== '') {
            $models[] = $model;
        }
        $options = [];
        foreach ($models as $model) {
            $options[$model] = $model;
        }
        return $options;
    }

    /**
     * The names of the providers.
     *
     * @return array<string, string>
     */
    public static function providerOptions(): array
    {
        $options = [];
        foreach (AiProviders::PROVIDERS as $provider) {
            $options[$provider] = strval(exmtrans('ai_provider.names.' . $provider));
        }
        return $options;
    }

    /**
     * The models of a provider that may be the model of the AI workers: those that call tools.
     *
     * @return array<string, string>
     */
    public static function agentModelOptions(string $provider): array
    {
        $options = ['' => strval(exmtrans('ai_guard.ocr.none'))];
        foreach (AiModels::list($provider) as $model => $can) {
            if ($can[AiModels::TOOLS]) {
                $options[$model] = $model;
            }
        }
        return $options;
    }

    /**
     * The fields of the providers: the provider, and by provider its key, base URL and models. The
     * values saved here come first, then the server (.env), then the default: the page says which
     * is used (never the key).
     */
    protected function setProviderFields(WidgetForm $form): void
    {
        $form->exmheader(exmtrans('ai_provider.header'))->hr();
        $form->descriptionHtml('<p data-ai-provider-description><strong>' . esc_html(exmtrans('ai_provider.description')) . '</strong></p>'
            . '<p class="text-muted small">' . esc_html(exmtrans('ai_provider.help.description')) . '</p>');
        $form->radio('ai_provider', exmtrans('ai_provider.provider'))
            ->options(static::providerOptions())
            ->default(AnthropicProvider::NAME)
            ->help(exmtrans('ai_provider.help.provider') . ' ' . static::sourceText(AiProviders::providerSource(), 'EXMENT_AI_AGENT_PROVIDER'));

        foreach (AiProviders::PROVIDERS as $provider) {
            $form->exmheader(static::providerOptions()[$provider])->no(5);
            $this->setKeyFields($form, $provider);

            $env = 'EXMENT_AI_' . strtoupper($provider) . '_BASE_URL';
            $form->url('ai_base_url_' . $provider, exmtrans('ai_provider.base_url'))
                ->attribute(['placeholder' => AiProviders::defaultBaseUrl($provider)])
                ->help(exmtrans('ai_provider.help.base_url_' . ($provider === OpenAiProvider::NAME ? 'openai' : 'service'), ['url' => AiProviders::defaultBaseUrl($provider)]));
            $form->display('ai_base_url_state_' . $provider, exmtrans('ai_provider.base_url_used'))
                ->default(AiProviders::baseUrl($provider) . strval(exmtrans('ai_provider.paren', ['text' => static::sourceText(AiProviders::baseUrlSource($provider), $env)])));
            // the URL in use refused (as one of the server, .env, that this server does not allow): said here, not only when the AI is called
            $refused = static::baseUrlRefusalHtml($provider);
            if ($refused !== '') {
                $form->descriptionHtml($refused);
            }
            $form->descriptionHtml('<div class="alert alert-warning" style="margin-bottom:0" data-ai-provider-trust><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> '
                . esc_html(exmtrans('ai_provider.trust_note')) . '</div>');
            $form->descriptionHtml(static::dataUseHtml($provider));
            if ($provider === GeminiProvider::NAME) {
                $form->switchbool('ai_gemini_paid', exmtrans('ai_provider.gemini_paid'))
                    ->default('0')
                    ->help(exmtrans('ai_provider.help.gemini_paid'));
            }

            if ($provider === AnthropicProvider::NAME) {
                $form->display('ai_anthropic_models', exmtrans('ai_provider.models'))
                    ->default(implode(', ', AiModels::names($provider)))
                    ->help(exmtrans('ai_provider.help.anthropic_models'));
                continue;
            }
            $form->html(static::modelsTableHtml($provider), esc_html(exmtrans('ai_provider.models')));
            $form->select('ai_' . $provider . '_model', exmtrans('ai_provider.agent_model'))
                ->options(static::agentModelOptions($provider))
                ->disableClear()
                ->help(exmtrans('ai_provider.help.agent_model'));
        }
    }

    /**
     * Whether what is sent is used for training, for the base URL in use, with the page of the service.
     */
    public static function dataUseHtml(string $provider): string
    {
        [$kind, $url] = AiProviders::dataUse($provider);
        $warning = in_array($kind, [AiProviders::DATA_GEMINI_PAID_ONLY, AiProviders::DATA_CHECK_TERMS], true);
        $html = '<div class="alert alert-' . ($warning ? 'warning' : 'info') . '" style="margin-bottom:0" data-ai-data-use="' . esc_html($kind) . '">'
            . '<i class="fa fa-' . ($warning ? 'exclamation-triangle' : 'info-circle') . '" aria-hidden="true"></i> '
            . esc_html(exmtrans('ai_provider.data_use.' . $kind));
        if (isset($url)) {
            $html .= ' <a href="' . esc_html($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(exmtrans('ai_provider.data_use.policy')) . '</a>'
                . ' <span class="small">' . esc_html(exmtrans('ai_provider.paren', ['text' => strval(exmtrans('ai_provider.data_use.checked', ['date' => AiProviders::DATA_POLICIES_CHECKED]))])) . '</span>';
        }
        // another address than the service: its rules are checked by the administrator (not inside: the data does not leave)
        if (!AiProviders::officialEndpoint($provider) && !in_array($kind, [AiProviders::DATA_CHECK_TERMS, AiProviders::DATA_INTERNAL], true)) {
            $html .= '<br><span data-ai-data-use-check><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> ' . esc_html(exmtrans('ai_provider.data_use.check_terms')) . '</span>';
        }
        return $html . '</div>';
    }

    /**
     * The URL in use of a provider, when it is refused (the screen or the server: AiEndpoint), with
     * the reason; '' when it may be used or it is the URL of the service.
     */
    public static function baseUrlRefusalHtml(string $provider): string
    {
        if (AiProviders::baseUrlSource($provider) === AiProviders::SOURCE_DEFAULT) {
            return '';
        }
        $refusal = AiEndpoint::refusal(AiProviders::baseUrl($provider));
        if (is_null($refusal)) {
            return '';
        }
        return '<div class="alert alert-danger" style="margin-bottom:0" data-ai-base-url-refused="' . esc_html($provider) . '">'
            . '<i class="fa fa-ban" aria-hidden="true"></i> '
            . esc_html(exmtrans('ai_provider.base_url_refused', ['reason' => strval(exmtrans('ai_provider.url_errors.' . $refusal))])) . '</div>';
    }

    /**
     * Where a value comes from, in words (screen, the server with the name of its setting, the default).
     */
    public static function sourceText(?string $source, string $name): string
    {
        return strval(match ($source) {
            AiProviders::KEY_SCREEN => exmtrans('ai_provider.sources.screen'),
            AiProviders::KEY_SERVER => exmtrans('ai_provider.sources.server', ['name' => $name]),
            default => exmtrans('ai_provider.sources.default'),
        });
    }

    /**
     * The key of a provider: which is used (never the key), a new one, and to remove the one saved.
     */
    protected function setKeyFields(WidgetForm $form, string $provider): void
    {
        $source = AiProviders::keySource($provider);
        $name = AiProviders::SERVER_KEY_NAMES[$provider];
        $state = is_null($source)
            ? exmtrans(AiProviders::needsKey($provider) ? 'ai_provider.key_states.none' : 'ai_provider.key_states.none_local')
            : static::sourceText($source, $name);
        $form->display('ai_key_state_' . $provider, exmtrans('ai_provider.key'))->default(strval($state));
        $form->password('ai_key_new_' . $provider, exmtrans('ai_provider.key_new'))
            ->default('')
            ->attribute(['autocomplete' => 'new-password'])
            ->help(exmtrans('ai_provider.help.key', ['name' => $name]));
        if (!is_null(AiProviders::screenKey($provider))) {
            $form->switchbool('ai_key_clear_' . $provider, exmtrans('ai_provider.key_clear'))->default('0');
        }
    }

    /**
     * The models of a provider in a table: the name, and what each can do (checkboxes); empty
     * rows to add models.
     */
    public static function modelsTableHtml(string $provider): string
    {
        $name = 'ai_models[' . $provider . ']';
        $html = '<input type="hidden" name="ai_models_sent[' . esc_html($provider) . ']" value="1">'
            . '<table class="table table-condensed" data-ai-models="' . esc_html($provider) . '" style="max-width:720px"><thead><tr>'
            . '<th>' . esc_html(exmtrans('ai_provider.model_id')) . '</th>';
        foreach (AiModels::CAPABILITIES as $capability) {
            $html .= '<th class="text-center">' . esc_html(exmtrans('ai_provider.capabilities.' . $capability)) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        $rows = AiModels::list($provider);
        $index = 0;
        foreach (array_merge($rows, array_fill_keys(['', ' ', '  '], null)) as $model => $can) {
            $model = trim(strval($model));
            $html .= '<tr><td><input type="text" class="form-control input-sm" maxlength="' . AiModels::MAX_ID . '" name="' . esc_html($name . '[' . $index . '][id]') . '" value="' . esc_html($model) . '"'
                . ($model === '' ? ' placeholder="' . esc_html(exmtrans('ai_provider.model_placeholder')) . '"' : '') . '></td>';
            foreach (AiModels::CAPABILITIES as $capability) {
                $html .= '<td class="text-center"><input type="checkbox" value="1" name="' . esc_html($name . '[' . $index . '][' . $capability . ']') . '"'
                    . (is_array($can) && $can[$capability] ? ' checked' : '') . ' aria-label="' . esc_html(exmtrans('ai_provider.capabilities.' . $capability)) . '"></td>';
            }
            $html .= '</tr>';
            $index++;
        }
        $html .= '</tbody></table><span class="help-block"><i class="fa fa-info-circle"></i>&nbsp;' . esc_html(exmtrans('ai_provider.help.models', ['max' => AiModels::MAX_MODELS])) . '</span>';
        return $html;
    }

    /**
     * Save the providers (only what the page sent), or the error of a field.
     *
     * @return array<string, string>|null
     */
    protected function saveProviders(Request $request): ?array
    {
        $settings = AiModels::settings();
        $before = static::providerState();
        // checked first: nothing saved when one is wrong
        $keys = [];
        foreach (AiProviders::PROVIDERS as $provider) {
            $new = trim(strval($request->get('ai_key_new_' . $provider)));
            if (mb_strlen($new) > 500) {
                return ['ai_key_new_' . $provider => strval(exmtrans('ai_provider.key_invalid'))];
            }
            $keys[$provider] = $new;
        }
        foreach (AiProviders::PROVIDERS as $provider) {
            $screen = is_array($settings[$provider] ?? null) ? $settings[$provider] : [];
            $field = 'ai_base_url_' . $provider;
            // the addresses: never on the demo site (as the keys)
            if ($request->has($field) && !DemoMode::enabled()) {
                $url = trim(strval($request->get($field)));
                $normalized = $url === '' ? '' : AiProviders::normalizeBaseUrl($url);
                if (is_null($normalized)) {
                    return [$field => strval(exmtrans('ai_provider.base_url_invalid'))];
                }
                // the address checked now (and again before each call): never the metadata of a cloud, https to a public host.
                // Only an address changed: one saved before (refused since, as by EXMENT_AI_ALLOW_PRIVATE_BASE_URL) does not
                // stop the other settings from being saved; the page says it is refused (baseUrlRefusalHtml)
                $saved = trim(strval($screen['base_url'] ?? ''));
                $refusal = $normalized === '' || $normalized === $saved ? null : AiEndpoint::refusal($normalized);
                if (!is_null($refusal)) {
                    return [$field => strval(exmtrans('ai_provider.url_errors.' . $refusal))];
                }
                $screen['base_url'] = $normalized;
            }
            $settings[$provider] = $screen;
        }
        // a key of Gemini: only a paid one (the free tier may use the inputs to improve the products)
        if ($keys[GeminiProvider::NAME] !== '' && !boolval($request->get('ai_gemini_paid'))) {
            return ['ai_gemini_paid' => strval(exmtrans('ai_provider.gemini_paid_required'))];
        }
        // "a paid API key" kept, to be shown again when the page is opened
        if ($request->has('ai_gemini_paid')) {
            $settings[GeminiProvider::NAME]['paid'] = boolval($request->get('ai_gemini_paid'));
        }
        if ($request->has('ai_provider')) {
            $provider = strval($request->get('ai_provider'));
            $settings['provider'] = in_array($provider, AiProviders::PROVIDERS, true) ? $provider : AnthropicProvider::NAME;
        }
        foreach (AiModels::SCREEN_PROVIDERS as $provider) {
            if (boolval(array_get((array)$request->get('ai_models_sent', []), $provider))) {
                $rows = array_get((array)$request->get('ai_models', []), $provider, []);
                $models = [];
                foreach (AiModels::normalize(is_array($rows) ? array_values($rows) : []) as $id => $can) {
                    $models[] = ['id' => $id] + $can;
                }
                $settings[$provider]['models'] = $models;
            }
        }
        // the model of the AI workers after the models: one that calls tools, else none
        AiModels::save($settings);
        foreach (AiModels::SCREEN_PROVIDERS as $provider) {
            $key = 'ai_' . $provider . '_model';
            if ($request->has($key)) {
                $model = trim(strval($request->get($key)));
                $settings[$provider]['model'] = $model !== '' && AiModels::can($provider, $model, AiModels::TOOLS) ? $model : '';
            }
        }
        AiModels::save($settings);

        // the keys: never on the demo site
        if (!DemoMode::enabled()) {
            foreach (AiProviders::PROVIDERS as $provider) {
                if ($keys[$provider] !== '') {
                    AiProviders::saveScreenKey($keys[$provider], $provider);
                } elseif (boolval($request->get('ai_key_clear_' . $provider))) {
                    AiProviders::saveScreenKey(null, $provider);
                }
            }
        }
        System::clearCache();
        static::recordChanges($before, static::providerState());
        return null;
    }

    /**
     * What the operation log keeps of the providers: the provider, the base URL, the models and
     * where each key comes from (never a key).
     *
     * @return array<string, mixed>
     */
    public static function providerState(): array
    {
        $state = ['provider' => AiProviders::providerName()];
        foreach (AiProviders::PROVIDERS as $provider) {
            $state[$provider . '_base_url'] = AiProviders::baseUrl($provider);
        }
        foreach (AiModels::SCREEN_PROVIDERS as $provider) {
            $state[$provider . '_models'] = AiModels::list($provider);
            $state[$provider . '_model'] = AiProviders::model($provider);
        }
        foreach (AiProviders::PROVIDERS as $provider) {
            $key = AiProviders::key($provider);
            // a key changed is known by its fingerprint, which is not kept: only "changed"
            $state[$provider . '_key'] = [AiProviders::keySource($provider), isset($key) ? hash('sha256', $key) : null];
        }
        return $state;
    }

    /**
     * Keep what changed in the operation log (the keys only as set, changed or removed).
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function recordChanges(array $before, array $after): void
    {
        $changes = [];
        foreach ($after as $name => $value) {
            if (($before[$name] ?? null) === $value) {
                continue;
            }
            if (str_ends_with($name, '_key')) {
                $changes[$name] = is_null($value[1] ?? null) ? 'removed' : (is_null($before[$name][1] ?? null) ? 'set' : 'changed');
            } elseif (str_ends_with($name, '_models')) {
                $changes[$name] = array_keys((array)$value);
            } else {
                $changes[$name] = ['from' => $before[$name] ?? null, 'to' => $value];
            }
        }
        if (count($changes) === 0) {
            return;
        }
        try {
            $user = \Exment::user();
            LogWriter::insert(OperationLog::class, [
                'user_id' => isset($user) ? $user->id : 0,
                'path' => 'ai_guard/providers',
                'method' => 'POST',
                'ip' => LogPrivacy::ip(request()->getClientIp()),
                'input' => json_encode(['ai_providers' => $changes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('[AiGuardController] the record of the providers: ' . get_class($e));
        }
    }

    protected function setFields(WidgetForm $form): void
    {
        $form->descriptionHtml(esc_html(exmtrans('ai_guard.description')));
        // the limit of the cost of the site: reached, near, or the default
        $banner = static::costBannerHtml();
        if ($banner !== '') {
            $form->descriptionHtml($banner);
        }

        $this->setProviderFields($form);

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
            ->options(static::providerOptions())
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
            return back()->withInput($request->except(array_map(fn ($provider) => 'ai_key_new_' . $provider, AiProviders::PROVIDERS)))->withErrors($errors);
        }
        // then the providers: the models allowed and chosen below are those of the provider
        $error = $this->saveProviders($request);
        if (!is_null($error)) {
            return back()->withInput($request->except(array_map(fn ($provider) => 'ai_key_new_' . $provider, AiProviders::PROVIDERS)))->withErrors($error);
        }
        $list = fn (string $key) => array_values(array_filter(array_map('strval', (array)$request->get($key, [])), fn ($v) => $v !== ''));
        AiGuard::saveAllowed(
            boolval($request->get('clients_enabled')),
            AiGuard::namesOf(strval($request->get('client_names'))),
            strval($request->get('clients_unknown', AiGuard::UNKNOWN_REFUSE)),
            boolval($request->get('server_enabled')),
            array_values(array_intersect($list('server_providers'), AiProviders::PROVIDERS)),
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
