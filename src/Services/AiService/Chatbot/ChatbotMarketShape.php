<?php

namespace Exceedone\Exment\Services\AiService\Chatbot;

/**
 * The shape of the chatbot of exments.com (ISS03119, stage 3; no search of the files): what is sent
 * and what comes back. Only this class knows it, so a change of the market changes only this class.
 *
 * As the market has it now (exment-market, ChatbotController::getAiResponse and its asynchronous
 * submission, ChatbotCallbackPayloadBuilder, the poll of ISS03120 #62; not merged yet, so the shape
 * may still change):
 *
 * - POST {host}/api/chatbot/ask-ai, JSON: request_id (a UUID made by the site), user_id (an integer),
 *   mode "extended" (the chatbot without the search of the files), input_data {question,
 *   history: [{question, answer}], answer_choices: []}; session_id is optional (not sent)
 * - answer 202: {status: "accepted", request_id, queue, message}. The market answers at once (200,
 *   no request_id) only when its asynchronous chatbot is turned off: read as a bad answer.
 * - the result (GET /api/ai/requests/{id}): output_data {question, ai_response, answer} ("answer" is
 *   the same text as "ai_response")
 * - a failure: status "failed", error "Chatbot processing failed.", error_code "insufficient_credits"
 *   only when the credits ran out
 * - the version of the shape: "version" sent with the request, and read from the result when the
 *   market gives it (none: version 1). A result of a newer major version is not used.
 */
class ChatbotMarketShape
{
    public const PATH = 'chatbot/ask-ai';

    /** The version of this shape (sent; a result without one is read as version 1). */
    public const VERSION = 1;

    /** The chatbot without the search of the files (RAG is "rag", a later stage). */
    public const MODE = 'extended';

    /** The longest question, and the longest text of a turn of the history. */
    public const MAX_QUESTION = 4000;
    public const MAX_TURN_TEXT = 4000;

    /** The most turns of the history sent with a question (the last ones). */
    public const MAX_HISTORY = 10;

    /** The longest answer kept. */
    public const MAX_ANSWER = 20000;

    /**
     * The market answers a failure of its AI as a completed result that starts so (DynamicAiTextService):
     * read as a failure, never shown (it may carry the error of the provider).
     */
    public const FAILED_PREFIX = 'AI chat failed';

    /** The code of a failure the site keeps for such an answer, or an answer without its text. */
    public const FAILED_CODE = 'chatbot_failed';

    /**
     * The body of the request.
     *
     * @param array<int, array{question: string, answer: string}> $history the turns before, the oldest first (masked)
     * @return array<string, mixed>
     */
    public static function body(string $requestId, int $userId, string $question, array $history): array
    {
        return [
            'request_id' => $requestId,
            'user_id' => $userId,
            'mode' => static::MODE,
            'input_data' => [
                'question' => $question,
                'history' => array_values(array_map(fn (array $turn) => [
                    'question' => strval($turn['question']),
                    'answer' => strval($turn['answer']),
                ], $history)),
                'answer_choices' => [],
            ],
            'version' => static::VERSION,
        ];
    }

    /**
     * Whether a result is of a version this site reads: none given is version 1; "1", 1 or "1.x"
     * are read; a newer major version is not.
     *
     * @param array<string, mixed> $body
     */
    public static function versionSupported(array $body): bool
    {
        $version = $body['version'] ?? null;
        if (is_null($version) || $version === '') {
            return true;
        }
        if (!is_scalar($version) || preg_match('/\A[vV]?(\d{1,4})(\.\d+)*\z/', strval($version), $match) !== 1) {
            return false;
        }
        return intval($match[1]) <= static::VERSION;
    }

    /**
     * The text of the answer from the output_data of the result (null: none, or a failure of the AI
     * of the market given as an answer).
     *
     * @param mixed $output
     */
    public static function answer($output): ?string
    {
        if (!is_array($output)) {
            return null;
        }
        foreach (['answer', 'ai_response'] as $key) {
            $value = $output[$key] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            if (str_starts_with($value, static::FAILED_PREFIX)) {
                return null;
            }
            return mb_substr($value, 0, static::MAX_ANSWER);
        }
        return null;
    }
}
