<?php

namespace Exceedone\Exment\Services\AiFeatures;

use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiResponse;
use Exceedone\Exment\Services\Features;

/**
 * The chatbot (ISS03119; no search of the files yet): a person asks a question on the page of the
 * chatbot, with the turns of the conversation before it; an AI answers.
 *
 * - off by default: the feature "Chatbot" (Feature management, which needs BYO AI on the server, the
 *   feature of the AI agents) and a model chosen on the page of the guard of BYO AI (none by
 *   default). The guard (the site stopped, the providers and the models allowed, the daily limits)
 *   and the key of BYO AI apply.
 * - the AI is called as every feature of AI calls it (AiFeatureCall: AiProviders, the provider of
 *   the settings), the turns before the question in AiRequest::$history
 * - sent: the question and the turns before it (the last MAX_HISTORY), masked (AiMasking); no data
 *   of Exment (no table, no row, no file)
 * - kept (the send log, Model\AiFeatureRequest): the date, the person, the size and how many were
 *   masked; never the question nor the answer. The answer is kept encrypted only until the person
 *   who asked takes it, then forgotten. The conversation itself is kept by the page (the browser).
 */
class ByoAiChat
{
    public const FEATURE = Features::BYO_AI_CHAT;

    /** The name of the feature in the send log. */
    public const LOG_FEATURE = 'chat';

    /** The longest question, the longest text of a turn before it, and the turns sent. */
    public const MAX_QUESTION = 4000;
    public const MAX_TURN_TEXT = 4000;
    public const MAX_HISTORY = 10;

    /** The longest answer given. */
    public const MAX_ANSWER = 20000;

    /**
     * Whether the chatbot is used now (for the login user): the feature allowed, a model chosen and
     * still allowed, and an AI that can be called.
     */
    public static function enabled(): bool
    {
        try {
            if (!Features::allowed(static::FEATURE)) {
                return false;
            }
            $model = static::model();
            return $model !== '' && in_array($model, static::models(), true) && AiFeatureCall::ready();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The models the chatbot may use: those the settings know (their prices, and the model of the
     * settings), when the guard of BYO AI allows the provider and the model.
     *
     * @return array<int, string>
     */
    public static function models(): array
    {
        $provider = AiFeatureCall::provider();
        if (is_null($provider) || !AiGuard::providerAllowed($provider->name())) {
            return [];
        }
        $models = array_map('strval', array_keys((array)config('exment.ai_agent.prices', [])));
        $models[] = strval(config('exment.ai_agent.model', AiProviders::DEFAULT_MODEL));
        $out = [];
        foreach ($models as $model) {
            $model = trim($model);
            if ($model !== '' && preg_match('/\A[A-Za-z0-9._\-]+\z/', $model) === 1 && AiGuard::modelAllowed($model)) {
                $out[] = $model;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * The model of the chatbot ('' : none chosen, off).
     */
    public static function model(): string
    {
        try {
            return trim(strval(System::byo_ai_chat_model() ?? ''));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Save the model of the chatbot: one of the models it may use, else none.
     */
    public static function saveModel(?string $model): void
    {
        $model = trim(strval($model));
        System::byo_ai_chat_model($model !== '' && in_array($model, static::models(), true) ? $model : '');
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
                'question' => mb_substr($question, 0, static::MAX_TURN_TEXT),
                'answer' => mb_substr($answer, 0, static::MAX_TURN_TEXT),
            ];
        }
        return array_slice($turns, max(0, count($turns) - static::MAX_HISTORY));
    }

    /**
     * The instructions (the same for every question).
     */
    public static function system(): string
    {
        return "You are the chatbot of Exment, a web database for business, talking with a person who uses it.\n"
            . "- Answer in the language of the question, clearly and briefly, as plain text.\n"
            . "- You cannot see or change the data of Exment: do not say you did. When you do not know, say so.\n"
            . "- Some parts of the messages were hidden before they were sent (shown as " . AiMasking::MASK . "): do not guess them.";
    }

    /**
     * Ask the AI: the request of the send log, completed (its answer kept encrypted until the person
     * takes it), failed, or processing (a provider that answers later).
     *
     * @param array<int, array{question: string, answer: string}> $history as history() gives it
     * @throws \InvalidArgumentException an empty or too long question
     */
    public static function submit(string $question, array $history = []): AiFeatureRequest
    {
        $question = trim($question);
        if ($question === '' || mb_strlen($question) > static::MAX_QUESTION) {
            throw new \InvalidArgumentException('The question is empty or too long.');
        }
        // masked before anything is sent; how many is kept in the send log
        AiMasking::takeTotal();
        $question = AiMasking::mask($question);
        $turns = [];
        foreach (static::history($history) as $turn) {
            $turns[] = ['role' => 'user', 'content' => AiMasking::mask($turn['question'])];
            $turns[] = ['role' => 'assistant', 'content' => AiMasking::mask($turn['answer'])];
        }
        $masked = AiMasking::takeTotal();
        $bytes = strlen($question);
        foreach ($turns as $turn) {
            $bytes += strlen($turn['content']);
        }

        $model = static::model();
        $request = AiProviders::request(static::system(), $question, [], null, [
            'model' => $model,
            'fallbacks' => AiGuard::allowedModels(AiProviders::fallbackModelsOf(config('exment.ai_agent.fallbacks', ''), $model)),
            'max_tool_calls' => 0,
        ]);
        $request->history = $turns;
        return AiFeatureCall::start(static::LOG_FEATURE, $request, [
            'bytes' => $bytes,
            'masked' => $masked,
        ], fn (AiResponse $response) => static::keep($response));
    }

    /**
     * Ask again for a question still processing (a provider that answers later).
     */
    public static function check(AiFeatureRequest $row): AiFeatureRequest
    {
        return AiFeatureCall::check($row, fn (AiResponse $response) => static::keep($response));
    }

    /**
     * What is kept of an answer: its text (null: no text, not an answer).
     *
     * @return array{answer: string}|null
     */
    protected static function keep(AiResponse $response): ?array
    {
        $text = trim($response->text);
        return $text === '' ? null : ['answer' => mb_substr($text, 0, static::MAX_ANSWER)];
    }

    /**
     * The answer, given once (then forgotten); null: none.
     */
    public static function take(AiFeatureRequest $row): ?string
    {
        $output = AiFeatureCall::take($row);
        $answer = is_array($output) ? ($output['answer'] ?? null) : null;
        return is_string($answer) && $answer !== '' ? $answer : null;
    }
}
