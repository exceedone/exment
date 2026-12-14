<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\AiService\AiServiceChatbot;
use Exceedone\Exment\Services\AiService\AiServiceClient;
use Exceedone\Exment\Services\AiService\AiServiceException;
use Exceedone\Exment\Services\AiService\AiServiceFeatures;
use Exceedone\Exment\Services\AiService\AiServiceRequests;
use Exceedone\Exment\Services\AiService\Chatbot\ChatbotMarketShape;
use ExmentAdminCore\Admin\Facades\Admin;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The page of the chatbot (ISS03119, stage 3; no search of the files yet): a simple panel where a
 * person asks questions; the AI chosen for the chatbot answers (the AI of exments.com: the question
 * is sent, then the page asks for the result until it is answered; BYO AI: answered at once, taken
 * the same way).
 *
 * Not found while the chatbot has no AI (AiServiceChatbot::available: off by default). For every
 * person who logged in; an answer only for the person who asked, once. The conversation is kept by
 * the page (the browser), not the server.
 */
class AiServiceChatbotController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_service.chatbot.header'), exmtrans('ai_service.chatbot.header'), exmtrans('ai_service.chatbot.description'), 'fa-comments');
    }

    /**
     * @return Content|JsonResponse
     */
    public function index(Request $request, Content $content)
    {
        if (!AiServiceChatbot::available()) {
            return $this->notFound();
        }
        $this->AdminContent($content);
        static::script();
        $via = AiServiceFeatures::via(AiServiceFeatures::CHATBOT);
        $content->row(view('exment::ai_chat.index', [
            'url' => admin_url('ai_chat'),
            'via' => strval(exmtrans('ai_service.choices.' . ($via === AiServiceFeatures::BYO ? 'byo' : 'service'))),
            'max' => ChatbotMarketShape::MAX_QUESTION,
            'history' => ChatbotMarketShape::MAX_HISTORY,
        ])->render());
        return $content;
    }

    /**
     * Ask a question (with the turns before it).
     */
    public function ask(Request $request): JsonResponse
    {
        if (!AiServiceChatbot::available()) {
            return $this->notFound();
        }
        $question = $request->input('question');
        if (!is_string($question) || trim($question) === '' || mb_strlen(trim($question)) > ChatbotMarketShape::MAX_QUESTION) {
            return $this->error(strval(exmtrans('ai_service.chatbot.question_invalid', ['max' => ChatbotMarketShape::MAX_QUESTION])), 'question_invalid', 422);
        }
        try {
            $row = AiServiceChatbot::submit($question, AiServiceChatbot::history($request->input('history')));
        } catch (AiServiceException $e) {
            return $this->error($e->text(), $e->errorCode, 422, $this->buyUrl($e->errorCode, $e->buyUrl));
        } catch (AiProviderException $e) {
            // BYO AI: the reason only (the message of the provider is in the send log)
            return $this->error(AiServiceChatbot::byoFailedText('byo_' . $e->reason), 'byo_' . $e->reason, 422);
        } catch (\InvalidArgumentException $e) {
            return $this->error(strval(exmtrans('ai_service.chatbot.question_invalid', ['max' => ChatbotMarketShape::MAX_QUESTION])), 'question_invalid', 422);
        }
        return response()->json(['result' => true, 'request_id' => $row->request_id, 'status' => $row->status]);
    }

    /**
     * The state of a question: pending (ask again), completed (the answer, given once) or failed.
     */
    public function status(Request $request, string $requestId): JsonResponse
    {
        if (!AiServiceChatbot::available()) {
            return $this->notFound();
        }
        /** @var AiServiceRequest|null $row */
        $row = AiServiceRequest::query()
            ->where('request_id', $requestId)
            ->where('action_type', AiServiceChatbot::ACTION_TYPE)
            ->where('created_user_id', \Exment::getUserId())
            ->first();
        if (is_null($row)) {
            return $this->notFound();
        }
        // BYO AI answers at once: one still open was cut off (it is never asked of exments.com)
        if ($row->isOpen() && $row->via === AiServiceRequest::VIA_BYO) {
            $row->status = AiServiceRequest::FAILED;
            $row->error_code = 'byo_' . AiProviderException::API;
            $row->finished_at = Carbon::now();
            $row->save();
        }
        // the page asks often; the service only when the time of the request came (or it waited too long)
        if ($row->isOpen() && (is_null($row->next_poll_at) || Carbon::now()->greaterThanOrEqualTo($row->next_poll_at)
            || (isset($row->expires_at) && Carbon::now()->greaterThanOrEqualTo($row->expires_at)))) {
            $row = AiServiceRequests::poll($row);
        }
        if ($row->isOpen()) {
            return response()->json(['result' => true, 'status' => AiServiceRequest::PENDING]);
        }
        $answer = $row->status === AiServiceRequest::COMPLETED ? ChatbotMarketShape::answer($row->output()) : null;
        // given once: the answer is not kept
        if (!is_null($row->output_data)) {
            $row->setOutput(null);
            $row->save();
        }
        if (is_null($answer)) {
            $code = $row->status === AiServiceRequest::COMPLETED ? ChatbotMarketShape::FAILED_CODE : strval($row->error_code);
            if ($row->status === AiServiceRequest::COMPLETED) {
                // an answer that is not one (a failure of the AI of the market, or no text): kept as failed
                $row->status = AiServiceRequest::FAILED;
                $row->error_code = $code;
                $row->save();
            }
            return response()->json(array_filter([
                'result' => false,
                'status' => AiServiceRequest::FAILED,
                'code' => $code,
                'message' => str_starts_with($code, 'byo_') ? AiServiceChatbot::byoFailedText($code) : AiServiceChatbot::failureText($code),
                'buy_url' => $this->buyUrl($code),
            ], fn ($value) => !is_null($value)));
        }
        return response()->json([
            'result' => true,
            'status' => AiServiceRequest::COMPLETED,
            'answer' => $answer,
        ]);
    }

    protected function notFound(): JsonResponse
    {
        return response()->json(['result' => false, 'message' => 'not found'], 404);
    }

    /**
     * The page to buy credits, for a system administrator when the credits ran out: the one the
     * service gave with the error, else the one of the site kept from the connection test.
     */
    protected function buyUrl(string $code, ?string $given = null): ?string
    {
        if ($code !== AiServiceException::INSUFFICIENT_CREDITS) {
            return null;
        }
        $user = \Exment::user();
        if (!isset($user) || !$user->hasPermission(Permission::SYSTEM)) {
            return null;
        }
        if (!is_null($given)) {
            return $given;
        }
        try {
            $site = AiServiceClient::make()->cachedSite();
        } catch (\Throwable $e) {
            return null;
        }
        $credits = is_array($site) && is_array($site['credits'] ?? null) ? $site['credits'] : [];
        $url = $credits['buy_url'] ?? null;
        return is_string($url) ? AiServiceClient::safeUrl($url) : null;
    }

    protected function error(string $message, string $code, int $status, ?string $buyUrl = null): JsonResponse
    {
        return response()->json(array_filter([
            'result' => false,
            'code' => $code,
            'message' => $message,
            'buy_url' => $buyUrl,
        ], fn ($value) => !is_null($value)), $status);
    }

    /**
     * The panel: the conversation kept in the browser (the tab), the question sent with the last
     * turns, the answer asked for until it comes (11 minutes at most), shown as text.
     */
    protected static function script(): void
    {
        Admin::script(<<<'EOT'
(function () {
    var $panel = $('[data-ai-chat-url]');
    if (!$panel.length || $panel.data('ai-chat-ready')) {
        return;
    }
    $panel.data('ai-chat-ready', true);
    var url = String($panel.data('ai-chat-url'));
    var maxHistory = parseInt($panel.data('ai-chat-history'), 10) || 10;
    var storeKey = 'exment_ai_chat';
    var $log = $panel.find('[data-ai-chat-log]');
    var $form = $panel.find('[data-ai-chat-form]');
    var $input = $form.find('textarea');
    var $send = $form.find('button[type="submit"]');
    var turns = [];
    try {
        turns = JSON.parse(window.sessionStorage.getItem(storeKey) || '[]') || [];
    } catch (e) {
        turns = [];
    }
    var save = function () {
        try {
            window.sessionStorage.setItem(storeKey, JSON.stringify(turns.slice(-50)));
        } catch (e) {
        }
    };
    var bubble = function (role, text, error) {
        var $item = $('<div class="exm-ai-chat-item">').addClass('exm-ai-chat-' + role);
        var $text = $('<div class="exm-ai-chat-text">').text(text);
        if (error) {
            $text.addClass('text-danger');
        }
        $item.append($text);
        $log.append($item);
        $log.scrollTop($log.prop('scrollHeight'));
        return $item;
    };
    var render = function () {
        $log.empty();
        $.each(turns, function (i, turn) {
            bubble('question', turn.question);
            bubble('answer', turn.answer);
        });
    };
    var busy = function (on) {
        $send.prop('disabled', on);
        $input.prop('disabled', on);
    };
    var fail = function (res, $wait) {
        busy(false);
        res = res || {};
        var message = res.message || $panel.data('ai-chat-failed');
        $wait.remove();
        var $item = bubble('answer', message, true);
        if (res.buy_url && /^https:\/\//.test(res.buy_url)) {
            $item.append($('<a target="_blank" rel="noopener noreferrer">').attr('href', res.buy_url).text($panel.data('ai-chat-buy')));
        }
    };
    var poll = function (requestId, question, $wait, started, delay) {
        // the server asks exments.com only when the time of the request came (BYO AI: answered already)
        setTimeout(function () {
            if (Date.now() - started > 11 * 60 * 1000) {
                fail(null, $wait);
                return;
            }
            $.ajax({url: url + '/' + encodeURIComponent(requestId), method: 'GET', dataType: 'json'})
                .done(function (res) {
                    if (res.status === 'pending') {
                        poll(requestId, question, $wait, started, 3000);
                        return;
                    }
                    if (res.status === 'completed' && typeof res.answer === 'string') {
                        busy(false);
                        $wait.remove();
                        turns.push({question: question, answer: res.answer});
                        save();
                        bubble('answer', res.answer);
                        return;
                    }
                    fail(res, $wait);
                })
                .fail(function (xhr) { fail(xhr.responseJSON, $wait); });
        }, delay);
    };
    $form.on('submit', function (ev) {
        ev.preventDefault();
        var question = $.trim(String($input.val() || ''));
        if (question === '' || $send.prop('disabled')) {
            return;
        }
        $input.val('');
        bubble('question', question);
        var $wait = bubble('answer', $panel.data('ai-chat-waiting'));
        $wait.addClass('text-muted');
        busy(true);
        var started = Date.now();
        $.ajax({
            url: url,
            method: 'POST',
            dataType: 'json',
            contentType: 'application/json',
            data: JSON.stringify({_token: LA.token, question: question, history: turns.slice(-maxHistory)})
        }).done(function (res) {
            if (res && res.result && res.request_id) {
                poll(res.request_id, question, $wait, started, res.status === 'completed' ? 0 : 3000);
                return;
            }
            fail(res, $wait);
        }).fail(function (xhr) { fail(xhr.responseJSON, $wait); });
    });
    $input.on('keydown', function (ev) {
        if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) {
            ev.preventDefault();
            $form.trigger('submit');
        }
    });
    $panel.find('[data-ai-chat-clear]').on('click', function (ev) {
        ev.preventDefault();
        turns = [];
        save();
        render();
    });
    render();
})();
EOT);
    }
}
