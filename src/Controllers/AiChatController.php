<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Services\AiFeatures\AiChat;
use Exceedone\Exment\Services\AiFeatures\AiFeatureCall;
use ExmentAdminCore\Admin\Facades\Admin;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The page of the chatbot (ISS03119): a simple panel where a person asks questions; an AI answers
 * (AiChat: at once with a provider that answers at once, else the page asks for the answer until it
 * comes).
 *
 * Not found while the chatbot is off (AiChat::enabled: off by default). An answer only for the
 * person who asked, once. The conversation is kept by the page (the browser), not the server.
 */
class AiChatController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_chat.header'), exmtrans('ai_chat.header'), exmtrans('ai_chat.description'), 'fa-comments');
    }

    /**
     * @return Content|JsonResponse
     */
    public function index(Request $request, Content $content)
    {
        if (!AiChat::enabled()) {
            return $this->notFound();
        }
        $this->AdminContent($content);
        static::script();
        $content->row(view('exment::ai_chat.index', [
            'url' => admin_url('ai_chat'),
            'max' => AiChat::MAX_QUESTION,
            'history' => AiChat::MAX_HISTORY,
            // the conversation in the tab belongs to this user only (a shared browser, a change of the user)
            'owner' => substr(hash_hmac('sha256', strval(\Exment::getUserId()), strval(config('app.key'))), 0, 16),
        ])->render());
        return $content;
    }

    /**
     * Ask a question (with the turns before it).
     */
    public function ask(Request $request): JsonResponse
    {
        if (!AiChat::enabled()) {
            return $this->notFound();
        }
        $question = $request->input('question');
        if (!is_string($question) || trim($question) === '' || mb_strlen(trim($question)) > AiChat::MAX_QUESTION) {
            return $this->error(strval(exmtrans('ai_chat.question_invalid', ['max' => AiChat::MAX_QUESTION])), 'question_invalid', 422);
        }
        try {
            $row = AiChat::submit($question, AiChat::history($request->input('history')));
        } catch (\InvalidArgumentException $e) {
            return $this->error(strval(exmtrans('ai_chat.question_invalid', ['max' => AiChat::MAX_QUESTION])), 'question_invalid', 422);
        }
        if ($row->status === AiFeatureRequest::FAILED) {
            // the reason only (the message of the provider is in the send log)
            return $this->error(AiFeatureCall::failureText($row->error_code), strval($row->error_code), 422);
        }
        return response()->json(['result' => true, 'request_id' => $row->request_id, 'status' => $row->status]);
    }

    /**
     * The state of a question: processing (ask again), completed (the answer, given once) or failed.
     */
    public function status(Request $request, string $requestId): JsonResponse
    {
        if (!AiChat::enabled()) {
            return $this->notFound();
        }
        /** @var AiFeatureRequest|null $row */
        $row = AiFeatureRequest::query()
            ->where('request_id', $requestId)
            ->where('feature', AiChat::LOG_FEATURE)
            ->where('created_user_id', \Exment::getUserId())
            ->first();
        if (is_null($row)) {
            return $this->notFound();
        }
        $row = AiChat::check($row);
        if ($row->isOpen()) {
            return response()->json(['result' => true, 'status' => AiFeatureRequest::PROCESSING]);
        }
        $answer = $row->status === AiFeatureRequest::COMPLETED ? AiChat::take($row) : null;
        if (is_null($answer)) {
            return response()->json([
                'result' => false,
                'status' => AiFeatureRequest::FAILED,
                'code' => $row->error_code ?? AiFeatureCall::NOT_READ,
                'message' => AiFeatureCall::failureText($row->error_code ?? AiFeatureCall::NOT_READ),
            ]);
        }
        return response()->json([
            'result' => true,
            'status' => AiFeatureRequest::COMPLETED,
            'answer' => $answer,
        ]);
    }

    protected function notFound(): JsonResponse
    {
        return response()->json(['result' => false, 'message' => 'not found'], 404);
    }

    protected function error(string $message, string $code, int $status): JsonResponse
    {
        return response()->json([
            'result' => false,
            'code' => $code,
            'message' => $message,
        ], $status);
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
    var storePrefix = 'exment_ai_chat';
    var storeKey = storePrefix + ':' + String($panel.data('ai-chat-owner') || '');
    // the conversations of other users (or of before) are not kept in this tab
    try {
        for (var i = window.sessionStorage.length - 1; i >= 0; i--) {
            var k = window.sessionStorage.key(i);
            if (k !== null && (k === storePrefix || k.indexOf(storePrefix + ':') === 0) && k !== storeKey) {
                window.sessionStorage.removeItem(k);
            }
        }
    } catch (e) {
    }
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
        $wait.remove();
        bubble('answer', res.message || $panel.data('ai-chat-failed'), true);
    };
    var poll = function (requestId, question, $wait, started, delay) {
        // answered already by a provider that answers at once; else asked again until the AI answered
        setTimeout(function () {
            if (Date.now() - started > 11 * 60 * 1000) {
                fail(null, $wait);
                return;
            }
            $.ajax({url: url + '/' + encodeURIComponent(requestId), method: 'GET', dataType: 'json'})
                .done(function (res) {
                    if (res.status === 'processing') {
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
