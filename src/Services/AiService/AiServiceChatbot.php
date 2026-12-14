<?php

namespace Exceedone\Exment\Services\AiService;

use Carbon\Carbon;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\AiService\Chatbot\ChatbotByoShape;
use Exceedone\Exment\Services\AiService\Chatbot\ChatbotMarketShape;
use Illuminate\Support\Str;

/**
 * The chatbot (ISS03119, stage 3; no search of the files yet): a person asks a question on the page
 * of the chatbot, with the turns of the conversation before it; the AI chosen for the chatbot
 * (AiServiceFeatures) answers.
 *
 * - off by default: only when a system administrator chose the AI of exments.com for it (the
 *   connection on, and a site exments.com does not call back: 8.0 only polls), or a model of BYO AI
 *   (the AI workers on, the guard of BYO AI allows it, a key)
 * - sent: the question and the turns before it (the last ChatbotMarketShape::MAX_HISTORY), masked
 *   (AiMasking); no data of Exment (no table, no row, no file)
 * - kept (the send log, the same table as AI-OCR): the date, the person, the size and how many were
 *   masked; never the question nor the answer. The answer is kept encrypted only until the person who
 *   asked takes it, then forgotten. The conversation itself is kept by the page (the browser), not the
 *   server.
 * - the AI of exments.com: AiServiceRequests::submit() then the polling (the shape in
 *   Chatbot\ChatbotMarketShape only); BYO AI: AiProviders (the same client, key, limits and guard as the
 *   AI workers), at once, counted in the data given to AI and stopped by its daily limit.
 */
class AiServiceChatbot
{
    public const ACTION_TYPE = AiServiceFeatures::CHATBOT;

    /**
     * Whether the chatbot is there now (for every person who logged in).
     */
    public static function available(): bool
    {
        try {
            $via = AiServiceFeatures::via(AiServiceFeatures::CHATBOT);
        } catch (\Throwable $e) {
            return false;
        }
        // a site the service calls back cannot use the AI of exments.com (8.0 only polls); BYO AI is not concerned
        return !is_null($via) && ($via === AiServiceFeatures::BYO || !AiService::siteNeedsPoll());
    }

    /**
     * The turns before a question as the page gives them: the last ones, each a question and its
     * answer (texts cut to their longest), the others left out.
     *
     * @param mixed $history
     * @return array<int, array{question: string, answer: string}>
     */
    public static function history($history): array
    {
        if (!is_array($history)) {
            return [];
        }
        $turns = [];
        foreach ($history as $turn) {
            if (!is_array($turn) || !is_string($turn['question'] ?? null) || !is_string($turn['answer'] ?? null)) {
                continue;
            }
            $question = trim($turn['question']);
            $answer = trim($turn['answer']);
            if ($question === '' || $answer === '') {
                continue;
            }
            $turns[] = [
                'question' => mb_substr($question, 0, ChatbotMarketShape::MAX_TURN_TEXT),
                'answer' => mb_substr($answer, 0, ChatbotMarketShape::MAX_TURN_TEXT),
            ];
        }
        return array_slice($turns, -ChatbotMarketShape::MAX_HISTORY);
    }

    /**
     * Ask the AI chosen for the chatbot: the request waits for its result (the AI of exments.com), or
     * is answered at once (BYO AI).
     *
     * @param array<int, array{question: string, answer: string}> $history as history() gives it
     * @throws AiServiceException
     * @throws AiProviderException BYO AI could not answer (kept in the send log as failed)
     * @throws \InvalidArgumentException an empty or too long question
     */
    public static function submit(string $question, array $history = []): AiServiceRequest
    {
        $question = trim($question);
        if ($question === '' || mb_strlen($question) > ChatbotMarketShape::MAX_QUESTION) {
            throw new \InvalidArgumentException('The question is empty or too long.');
        }
        $via = AiServiceFeatures::via(AiServiceFeatures::CHATBOT);
        if (is_null($via)) {
            throw new AiServiceException(AiServiceException::DISABLED);
        }
        // masked before anything is sent; how many is kept in the send log
        AiMasking::takeTotal();
        $question = AiMasking::mask($question);
        $turns = [];
        foreach (static::history($history) as $turn) {
            $turns[] = ['question' => AiMasking::mask($turn['question']), 'answer' => AiMasking::mask($turn['answer'])];
        }
        $masked = AiMasking::takeTotal();

        if ($via === AiServiceFeatures::BYO) {
            return static::submitByo($question, $turns, $masked);
        }
        // the result of a site the service calls back cannot be asked for (8.0 only polls)
        if (AiService::siteNeedsPoll()) {
            throw new AiServiceException(AiServiceException::NEEDS_POLL);
        }
        $userId = intval(\Exment::getUserId());
        $body = ChatbotMarketShape::body((string)Str::uuid(), $userId, $question, $turns);
        $row = AiServiceRequests::submit(static::ACTION_TYPE, ChatbotMarketShape::PATH, $body);
        $row->bytes_sent = strlen(strval(json_encode($body['input_data'], JSON_UNESCAPED_UNICODE)));
        $row->masked = $masked;
        if (static::hasVia()) {
            $row->via = AiServiceRequest::VIA_SERVICE;
        }
        $row->save();
        return $row;
    }

    /**
     * Ask the AI of the site's own key (BYO AI), now: the request is kept in the send log, completed
     * (its answer kept encrypted until the person takes it) or failed.
     *
     * @param array<int, array{question: string, answer: string}> $turns masked
     * @throws AiProviderException
     */
    protected static function submitByo(string $question, array $turns, int $masked): AiServiceRequest
    {
        $userId = intval(\Exment::getUserId());
        $model = AiServiceFeatures::byoModel(AiServiceFeatures::CHATBOT);
        $system = ChatbotByoShape::system();
        $history = ChatbotByoShape::history($turns);
        $bytes = strlen($question);
        foreach ($history as $turn) {
            $bytes += strlen($turn['content']);
        }

        $now = Carbon::now();
        $row = new AiServiceRequest();
        $row->fill([
            'request_id' => (string)Str::uuid(),
            'action_type' => static::ACTION_TYPE,
            'status' => AiServiceRequest::PROCESSING,
            'attempts' => 0,
            'expires_at' => $now->copy()->addMinutes(AiServiceRequests::PENDING_MINUTES),
            'created_user_id' => $userId,
            'bytes_sent' => $bytes,
            'masked' => $masked,
        ]);
        if (static::hasVia()) {
            $row->via = AiServiceRequest::VIA_BYO;
        }

        // the daily limit of the data given to AI (the guard of BYO AI): nothing sent
        $limit = AiGuard::limitReached(null, $userId);
        if (!is_null($limit)) {
            $row->bytes_sent = 0;
            static::failByo($row, new AiProviderException('daily_limit', $limit));
        }
        $row->save();

        $label = AiVision::provider() . ' ' . $model . ' chatbot';
        try {
            $request = AiProviders::request($system, $question, [], null, [
                'model' => $model,
                'fallbacks' => AiGuard::allowedModels(AiProviders::fallbackModelsOf(config('exment.ai_agent.fallbacks', ''), $model)),
                'max_tool_calls' => 0,
            ]);
            $request->history = $history;
            $response = AiProviders::make()->run($request);
            if (!$response->ok() || trim($response->text) === '') {
                // refused, a limit of the settings, cut, or no text: nothing shown
                throw new AiProviderException(AiProviderException::API, 'The chatbot did not answer: ' . $response->status);
            }
        } catch (AiProviderException $e) {
            AiSent::flush(AiSent::CHANNEL_SERVER, $userId, $label, $bytes);
            static::failByo($row, $e);
        }
        $row->setOutput(ChatbotByoShape::output($response->text));
        $row->usage = strval(json_encode([
            'provider' => AiVision::provider(),
            'model' => $response->model !== '' ? $response->model : $model,
            'input_tokens' => $response->usage->totalInputTokens(),
            'output_tokens' => $response->usage->outputTokens,
        ]));
        $row->status = AiServiceRequest::COMPLETED;
        $row->finished_at = Carbon::now();
        $row->save();
        AiSent::flush(AiSent::CHANNEL_SERVER, $userId, $label, $bytes, [
            'input' => $response->usage->totalInputTokens(),
            'output' => $response->usage->outputTokens,
        ]);
        return $row;
    }

    /**
     * Keep a question of BYO AI as failed (the reason, never the question), and throw.
     *
     * @return never
     * @throws AiProviderException
     */
    protected static function failByo(AiServiceRequest $row, AiProviderException $e)
    {
        $row->status = AiServiceRequest::FAILED;
        $row->error_code = mb_substr('byo_' . $e->reason, 0, 50);
        $row->error_message = mb_substr($e->getMessage(), 0, AiServiceRequest::ERROR_LENGTH);
        $row->finished_at = Carbon::now();
        $row->save();
        throw $e;
    }

    /** @var bool|null whether the column "via" is there (asked once a process) */
    protected static ?bool $hasVia = null;

    protected static function hasVia(): bool
    {
        try {
            return static::$hasVia ??= \Illuminate\Support\Facades\Schema::hasColumn('ai_service_requests', 'via');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The text of a failure for the person (the code of the contract, or "could not answer" with its code).
     */
    public static function failureText(string $code): string
    {
        if (in_array($code, AiServiceException::CODES, true)) {
            return AiServiceException::textOf($code);
        }
        return strval(exmtrans('ai_service.chatbot.failed', ['code' => strval(preg_replace('/[^a-z0-9_]/', '', $code))]));
    }

    /**
     * The text of a question of BYO AI that failed (byo_ and the reason).
     */
    public static function byoFailedText(string $code): string
    {
        $reason = substr($code, 4);
        $key = in_array($reason, ['not_installed', 'no_key', 'auth', 'timeout', 'connection', 'rate_limit', 'unavailable', 'daily_limit'], true) ? $reason : 'api';
        // the same reasons as AI-OCR with BYO AI, but "could not answer" for the others
        return strval($key === 'api' ? exmtrans('ai_service.chatbot.byo_failed') : exmtrans('ai_service.ocr.byo_errors.' . $key));
    }
}
