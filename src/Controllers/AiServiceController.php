<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AiService\AiService;
use Exceedone\Exment\Services\AiService\AiServiceClient;
use Exceedone\Exment\Services\AiService\AiServiceException;
use Exceedone\Exment\Services\AiService\AiServiceFeatures;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Form\Tools;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Box;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Illuminate\Http\Request;

/**
 * The page "exments.com AI" (ISS03119): the host of the AI service, the token of the site (kept
 * encrypted, only its last 4 characters shown), the search of the attachments, and the connection
 * test (the site, the plan and the credits of exments.com). What .env sets is shown, not changed.
 *
 * Only the system administrators (Auth\Permission), and only while the feature is on (else not
 * found, Features).
 */
class AiServiceController extends SystemSettingPageControllerBase
{
    /** The session key of the result of the last connection test. */
    public const TEST_SESSION = 'exment_ai_service_test';

    /** The features of the service the page names (GET /api/ai/site: features). */
    public const FEATURES = ['chatbot', 'rag', 'ocr', 'assistant'];

    /** The requests the page shows. */
    public const SENT_ROWS = 50;

    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_service.header'), exmtrans('ai_service.header'), exmtrans('ai_service.description'), 'fa-cloud');
    }

    protected function uri(): string
    {
        return 'ai_service';
    }

    protected function group(): string
    {
        return 'ai_service';
    }

    protected function title(): string
    {
        return strval(exmtrans('ai_service.header'));
    }

    /**
     * @return Content|\Symfony\Component\HttpFoundation\Response
     */
    public function index(Request $request, Content $content)
    {
        if (!AiService::enabled()) {
            return Features::deny(AiService::FEATURE, $request);
        }
        $this->AdminContent($content);
        // the connection, in a box of its own (its HTML, its links and the button of the test are
        // not those of a field of the form)
        $content->row(new Box(strval(exmtrans('ai_service.status_header')), $this->statusHtml()));
        $box = new Box($this->title(), $this->form());
        $box->tools(new Tools\SystemChangePageMenu());
        $content->row($box);
        // what was sent (never the data): the last requests
        $content->row(new Box(strval(exmtrans('ai_service.sent.header')), static::sentHtml()));
        return $content;
    }

    /**
     * @return array<string, mixed>
     */
    protected function values(): array
    {
        return [
            'ai_service_host' => strval(System::ai_service_host() ?? ''),
            'ai_service_rag' => AiService::rag() ? '1' : '0',
            'ai_service_ocr' => AiServiceFeatures::choice(AiServiceFeatures::OCR),
            'ai_service_chatbot' => AiServiceFeatures::choice(AiServiceFeatures::CHATBOT),
        ];
    }

    protected function setFields(WidgetForm $form): void
    {
        $form->descriptionHtml(esc_html(exmtrans('ai_service.description')));

        if (AiService::hostSource() === AiService::SOURCE_SERVER) {
            $form->display('ai_service_host_server', exmtrans('ai_service.host'))
                ->default(AiService::host() !== '' ? AiService::host() : exmtrans('ai_service.host_invalid'))
                ->help(exmtrans('ai_service.from_env', ['name' => 'EXMENT_AI_SERVICE_HOST']));
        } else {
            $form->text('ai_service_host', exmtrans('ai_service.host'))
                ->rules(['nullable', 'max:200'])
                ->attribute(['placeholder' => AiService::DEFAULT_HOST])
                ->help(exmtrans('ai_service.help.host', ['default' => AiService::DEFAULT_HOST]));
        }

        $last4 = AiService::keyLast4();
        $state = is_null($last4) ? exmtrans('ai_service.key_unset') : exmtrans('ai_service.key_set', ['last4' => $last4]);
        if (AiService::keySource() === AiService::SOURCE_SERVER) {
            $form->display('ai_service_key_state', exmtrans('ai_service.key'))
                ->default($state)
                ->help(exmtrans('ai_service.from_env', ['name' => 'EXMENT_AI_SERVICE_KEY']));
        } else {
            $form->display('ai_service_key_state', exmtrans('ai_service.key'))->default($state);
            $form->password('ai_service_key_new', exmtrans('ai_service.key_new'))
                ->default('')
                ->rules(['nullable', 'max:500'])
                ->attribute(['autocomplete' => 'new-password'])
                ->help(exmtrans('ai_service.help.key'));
            if (!is_null($last4)) {
                $form->switchbool('ai_service_key_clear', exmtrans('ai_service.key_clear'))->default(false);
            }
        }

        $form->display('ai_service_callback', exmtrans('ai_service.callback'))
            ->default(exmtrans('ai_service.callback_options.' . AiService::callback()))
            ->help(exmtrans('ai_service.help.callback'));

        if (AiService::ragSource() === AiService::SOURCE_SERVER) {
            $form->display('ai_service_rag_server', exmtrans('ai_service.rag'))
                ->default(AiService::rag() ? exmtrans('common.yes') : exmtrans('common.no'))
                ->help(exmtrans('ai_service.from_env', ['name' => 'EXMENT_AI_SERVICE_RAG']));
        } else {
            $form->switchbool('ai_service_rag', exmtrans('ai_service.rag'))
                ->help(exmtrans('ai_service.help.rag'));
        }

        // which AI each feature uses (only the features wired to the service)
        $form->radio('ai_service_ocr', exmtrans('ai_service.ocr.choice'))
            ->options([
                AiServiceFeatures::SERVICE => exmtrans('ai_service.choices.service'),
                AiServiceFeatures::BYO => exmtrans('ai_service.choices.byo'),
            ])
            ->default(AiServiceFeatures::BYO)
            ->help(exmtrans('ai_service.ocr.choice_help'));
        $form->radio('ai_service_chatbot', exmtrans('ai_service.chatbot.choice'))
            ->options([
                AiServiceFeatures::SERVICE => exmtrans('ai_service.choices.service'),
                AiServiceFeatures::BYO => exmtrans('ai_service.choices.byo'),
            ])
            ->default(AiServiceFeatures::BYO)
            ->help(exmtrans('ai_service.chatbot.choice_help'));
    }

    /**
     * The last requests sent to the service: the date, the feature, the person, the table, the size,
     * how many were masked, and the state (never what was sent or answered).
     */
    public static function sentHtml(?string $via = null): string
    {
        $rows = [];
        try {
            if (AiServiceRequest::tableExists()) {
                $query = AiServiceRequest::query()->orderByDesc('id')->limit(static::SENT_ROWS);
                // BYO AI only (the page of the guard of BYO AI)
                if ($via === AiServiceRequest::VIA_BYO) {
                    $query->where('via', AiServiceRequest::VIA_BYO);
                }
                $rows = $query->get();
            }
        } catch (\Throwable $e) {
            $rows = [];
        }
        if (count($rows) === 0) {
            return '<p class="text-muted" data-ai-service-sent>' . esc_html(exmtrans('ai_service.sent.empty')) . '</p>';
        }
        $html = '<p class="text-muted small">' . esc_html(exmtrans('ai_service.sent.help', ['count' => static::SENT_ROWS])) . '</p>'
            . '<table class="table table-condensed" data-ai-service-sent><thead><tr>';
        foreach (['date', 'feature', 'via', 'user', 'target', 'size', 'masked', 'credits', 'status'] as $column) {
            $html .= '<th>' . esc_html(exmtrans('ai_service.sent.' . $column)) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            /** @var AiServiceRequest $row */
            $feature = in_array($row->action_type, static::FEATURES, true) ? strval(exmtrans('ai_service.features.' . $row->action_type)) : strval($row->action_type);
            $status = strval(exmtrans('ai_service.sent.statuses.' . (in_array($row->status, AiServiceRequest::STATUSES, true) ? $row->status : AiServiceRequest::PENDING)));
            if ($row->status === AiServiceRequest::FAILED && !is_nullorempty($row->error_code)) {
                $status .= ' (' . strval($row->error_code) . ')';
            }
            $html .= '<tr>'
                . '<td>' . esc_html(strval($row->created_at)) . '</td>'
                . '<td>' . esc_html($feature) . '</td>'
                . '<td>' . esc_html(strval(exmtrans('ai_service.choices.' . ($row->via === AiServiceRequest::VIA_BYO ? 'byo' : 'service')))) . '</td>'
                . '<td>' . esc_html(is_null($row->created_user_id) ? '-' : strval(getUserName(strval($row->created_user_id)))) . '</td>'
                . '<td>' . esc_html(static::targetName($row->target)) . '</td>'
                . '<td>' . esc_html(is_null($row->bytes_sent) ? '-' : bytesToHuman($row->bytes_sent)) . '</td>'
                . '<td>' . esc_html(is_null($row->masked) ? '-' : strval($row->masked)) . '</td>'
                . '<td>' . esc_html(is_null($credits = $row->creditsUsed()) ? '-' : strval(round($credits, 2))) . '</td>'
                . '<td>' . esc_html($status) . '</td>'
                . '</tr>';
        }
        return $html . '</tbody></table>';
    }

    protected static function targetName(?string $tableName): string
    {
        if (is_nullorempty($tableName)) {
            return '-';
        }
        $table = \Exceedone\Exment\Model\CustomTable::getEloquent($tableName);
        return isset($table) ? strval($table->table_view_name) : strval($tableName);
    }

    /**
     * The connection: the result of the last test (or the site kept), and the button of the test.
     */
    protected function statusHtml(): string
    {
        $html = '';
        // the service calls this site back (push): 8.0 only polls, so AI-OCR cannot be used
        if (AiService::siteNeedsPoll()) {
            $html .= '<p class="text-danger" data-ai-service-needs-poll><i class="fa fa-exclamation-triangle"></i> '
                . esc_html(AiServiceException::textOf(AiServiceException::NEEDS_POLL)) . '</p>';
        }
        $test = session(static::TEST_SESSION);
        $site = null;
        if (is_array($test) && !boolval($test['ok'] ?? false)) {
            $html .= '<p class="text-danger" data-ai-service-error="' . esc_html(strval($test['code'] ?? '')) . '"><i class="fa fa-exclamation-triangle"></i> '
                . esc_html(AiServiceException::textOf(strval($test['code'] ?? ''))) . '</p>';
            $buyUrl = AiServiceClient::safeUrl($test['buy_url'] ?? null);
            if (!is_null($buyUrl)) {
                $html .= '<p><a href="' . esc_html($buyUrl) . '" target="_blank" rel="noopener noreferrer">' . esc_html(exmtrans('ai_service.buy')) . '</a></p>';
            }
        } else {
            try {
                $site = AiServiceClient::make()->cachedSite();
            } catch (\Throwable $e) {
                $site = null;
            }
        }
        if (is_array($site)) {
            $html .= $this->siteHtml($site);
        } elseif (!is_array($test)) {
            $html .= '<p class="text-muted">' . esc_html(exmtrans(AiService::configured() ? 'ai_service.not_tested' : 'ai_service.not_configured')) . '</p>';
        }
        $html .= '<form method="post" action="' . esc_html(admin_url('ai_service/test')) . '" data-ai-service-test>'
            . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
            . '<button type="submit" class="btn btn-sm btn-default"><i class="fa fa-plug"></i> ' . esc_html(exmtrans('ai_service.test')) . '</button> '
            . '<span class="text-muted small">' . esc_html(exmtrans('ai_service.help.test')) . '</span></form>';
        return $html;
    }

    /**
     * @param array<string, mixed> $site the answer of GET /api/ai/site (AiServiceClient::normalizeSite)
     */
    protected function siteHtml(array $site): string
    {
        $rows = [];
        $name = strval(array_get($site, 'site.name'));
        $kind = strval(array_get($site, 'site.kind'));
        $rows[strval(exmtrans('ai_service.site'))] = esc_html($name . ($kind !== '' ? ' (' . $kind . ')' : ''));
        $active = boolval(array_get($site, 'subscription.active'));
        $plan = strval(array_get($site, 'subscription.plan'));
        $periodEnd = strval(array_get($site, 'subscription.period_end'));
        $rows[strval(exmtrans('ai_service.plan'))] = $active
            ? esc_html($plan . ($periodEnd !== '' ? ' / ' . exmtrans('ai_service.period_end', ['date' => $periodEnd]) : ''))
            : '<span class="text-warning">' . esc_html(exmtrans('ai_service.subscription_inactive')) . '</span>';
        $features = [];
        foreach ((array)array_get($site, 'features', []) as $feature => $on) {
            if ($on) {
                $features[] = esc_html(in_array($feature, static::FEATURES, true) ? strval(exmtrans('ai_service.features.' . $feature)) : strval($feature));
            }
        }
        $rows[strval(exmtrans('ai_service.features_header'))] = count($features) > 0 ? implode(', ', $features) : '-';
        $available = array_get($site, 'credits.available');
        $credits = is_null($available) ? '-' : esc_html(number_format(intval($available)));
        if (boolval(array_get($site, 'credits.low'))) {
            $credits = '<span class="text-warning" data-ai-service-low-credits><i class="fa fa-exclamation-triangle"></i> ' . $credits . ' ' . esc_html(exmtrans('ai_service.credits_low')) . '</span>';
            $buyUrl = AiServiceClient::safeUrl(array_get($site, 'credits.buy_url'));
            if (!is_null($buyUrl)) {
                $credits .= ' <a href="' . esc_html($buyUrl) . '" target="_blank" rel="noopener noreferrer" data-ai-service-buy>' . esc_html(exmtrans('ai_service.buy')) . '</a>';
            }
        }
        $rows[strval(exmtrans('ai_service.credits'))] = $credits;
        $tokenLast4 = strval(array_get($site, 'token.last4'));
        $expires = strval(array_get($site, 'token.expires_at'));
        if ($tokenLast4 !== '' || $expires !== '') {
            $rows[strval(exmtrans('ai_service.token'))] = esc_html(($tokenLast4 !== '' ? '****' . $tokenLast4 : '') . ($expires !== '' ? ' / ' . exmtrans('ai_service.token_expires', ['date' => $expires]) : ''));
        }
        $html = '<table class="table table-condensed" data-ai-service-site style="max-width:640px"><tbody>';
        foreach ($rows as $label => $value) {
            $html .= '<tr><th style="width:30%">' . esc_html(strval($label)) . '</th><td>' . $value . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /**
     * Save the host, the search and the token (a new one, or cleared, or kept).
     *
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|\Symfony\Component\HttpFoundation\Response
     */
    public function post(Request $request)
    {
        if (!AiService::enabled()) {
            return Features::deny(AiService::FEATURE, $request);
        }
        if (DemoMode::enabled()) {
            admin_toastr(exmtrans('demo_mode.message_system_setting'), 'error');
            return redirect(admin_url($this->uri()));
        }
        if (AiService::hostSource() === AiService::SOURCE_SCREEN) {
            $host = trim(strval($request->input('ai_service_host')));
            if ($host !== '' && is_null(AiService::normalizeHost($host))) {
                return back()->withInput($request->except(['ai_service_key_new']))->withErrors(['ai_service_host' => exmtrans('ai_service.host_invalid')]);
            }
            System::ai_service_host($host === '' ? null : AiService::normalizeHost($host));
        }
        if (AiService::ragSource() === AiService::SOURCE_SCREEN) {
            System::ai_service_rag(boolval($request->input('ai_service_rag')));
        }
        if ($request->has('ai_service_ocr')) {
            AiServiceFeatures::save(AiServiceFeatures::OCR, strval($request->input('ai_service_ocr')));
        }
        if ($request->has('ai_service_chatbot')) {
            AiServiceFeatures::save(AiServiceFeatures::CHATBOT, strval($request->input('ai_service_chatbot')));
        }
        if (AiService::keySource() !== AiService::SOURCE_SERVER) {
            $new = trim(strval($request->input('ai_service_key_new')));
            if (mb_strlen($new) > 500) {
                return back()->withErrors(['ai_service_key_new' => exmtrans('ai_service.key_invalid')]);
            }
            if ($new !== '') {
                AiService::saveScreenKey($new);
            } elseif (boolval($request->input('ai_service_key_clear'))) {
                AiService::saveScreenKey(null);
            }
        }
        AiServiceClient::forgetSite();
        System::clearCache();
        session()->forget(static::TEST_SESSION);
        admin_toastr(trans('admin.save_succeeded'));
        return redirect(admin_url($this->uri()));
    }

    /**
     * The connection test: GET /api/ai/site now. JSON for a request that asks it, else back to the
     * page with the result.
     *
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|\Symfony\Component\HttpFoundation\Response
     */
    public function test(Request $request)
    {
        if (!AiService::enabled()) {
            return Features::deny(AiService::FEATURE, $request);
        }
        try {
            $site = AiServiceClient::make()->site(true);
            $result = ['ok' => true, 'site' => $site];
            session()->forget(static::TEST_SESSION);
        } catch (AiServiceException $e) {
            $result = ['ok' => false, 'code' => $e->errorCode, 'message' => $e->text(), 'buy_url' => $e->buyUrl];
            session()->flash(static::TEST_SESSION, $result);
        }
        if ($request->expectsJson()) {
            return response()->json($result, $result['ok'] ? 200 : 422);
        }
        if ($result['ok']) {
            admin_toastr(exmtrans('ai_service.test_ok'));
        } else {
            admin_toastr(strval($result['message']), 'error');
        }
        return redirect(admin_url($this->uri()));
    }
}
