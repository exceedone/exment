<?php

namespace Exceedone\Exment\Services\AiService\Chatbot;

/**
 * The shape of the chatbot with BYO AI (ISS03119, stage 3): the same question and turns as for the
 * AI of exments.com (masked the same way) become the instructions and the turns of the conversation
 * of the provider of BYO AI; the answer is kept as the output_data of the market ({answer}), so the
 * person gets it the same way (ChatbotMarketShape::answer).
 */
class ChatbotByoShape
{
    /**
     * The instructions (the same for every question).
     */
    public static function system(): string
    {
        return "You are the chatbot of Exment, a web database for business, talking with a person who uses it.\n"
            . "- Answer in the language of the question, clearly and briefly, as plain text.\n"
            . "- You cannot see or change the data of Exment: do not say you did. When you do not know, say so.\n"
            . "- Some parts of the messages were hidden before they were sent (shown as " . \Exceedone\Exment\Services\Ai\AiMasking::MASK . "): do not guess them.";
    }

    /**
     * The turns of the conversation before the question, as the providers take them.
     *
     * @param array<int, array{question: string, answer: string}> $history the oldest first
     * @return array<int, array{role: string, content: string}>
     */
    public static function history(array $history): array
    {
        $turns = [];
        foreach ($history as $turn) {
            $question = strval($turn['question']);
            $answer = strval($turn['answer']);
            if (trim($question) === '' || trim($answer) === '') {
                continue;
            }
            $turns[] = ['role' => 'user', 'content' => $question];
            $turns[] = ['role' => 'assistant', 'content' => $answer];
        }
        return $turns;
    }

    /**
     * The answer as the output_data of the market.
     *
     * @return array{answer: string}
     */
    public static function output(string $text): array
    {
        return ['answer' => mb_substr(trim($text), 0, ChatbotMarketShape::MAX_ANSWER)];
    }
}
