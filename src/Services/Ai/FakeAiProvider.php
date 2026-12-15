<?php

namespace Exceedone\Exment\Services\Ai;

/**
 * A provider for the tests (of Exment and of the plugins): it answers what the test wrote, calls
 * the tools the test asked for, and keeps what it was asked. Nothing leaves the machine.
 *
 *     $fake = new FakeAiProvider([
 *         FakeAiProvider::tool('search_data', ['table_name' => 'sd_knowledge', 'q' => 'refund']),
 *         FakeAiProvider::answer(['values' => ['ai_reply_draft' => '...']]),
 *     ]);
 *     AiProviders::fake($fake);
 *
 * The steps are used in their order: tool calls until an answer (answer, text, refuse) or a
 * failure ends the run; the next run goes on with the steps left. The limits of the request are
 * checked as the real provider checks them.
 */
class FakeAiProvider implements AiProvider
{
    /** @var array<int, array<string, mixed>> the steps not used yet */
    protected array $steps;

    /** @var AiRequest[] the requests, in their order */
    public array $requests = [];

    /** @var array<int, array{name: string, input: array<string, mixed>, result: string}> the tool calls made, with what the tools gave */
    public array $toolCalls = [];

    /**
     * @param array<int, array<string, mixed>> $steps
     * @param AiUsage|null $usagePerTurn what each turn uses (default: 1000 input tokens, 100 output tokens)
     */
    public function __construct(array $steps = [], protected ?AiUsage $usagePerTurn = null)
    {
        $this->steps = array_values($steps);
    }

    /**
     * The model calls a tool.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function tool(string $name, array $input = []): array
    {
        return ['type' => 'tool', 'name' => $name, 'input' => $input];
    }

    /**
     * The model answers with data (the form asked for) or text.
     *
     * @param array<string, mixed>|string $answer
     * @return array<string, mixed>
     */
    public static function answer(array|string $answer): array
    {
        return ['type' => 'answer', 'answer' => $answer];
    }

    /**
     * The model declines.
     *
     * @return array<string, mixed>
     */
    public static function refuse(?string $category = null): array
    {
        return ['type' => 'refuse', 'category' => $category];
    }

    /**
     * The service fails (AiProviderException with the reason); $sent: the request had left for the
     * service (AiProviderException::$sent).
     *
     * @return array<string, mixed>
     */
    public static function fail(string $reason = AiProviderException::CONNECTION, bool $sent = false): array
    {
        return ['type' => 'fail', 'reason' => $reason, 'sent' => $sent];
    }

    public function name(): string
    {
        return 'fake';
    }

    /**
     * @param array<string, mixed> $step
     */
    public function push(array $step): self
    {
        $this->steps[] = $step;
        return $this;
    }

    public function run(AiRequest $request, ?callable $runTool = null): AiResponse
    {
        $this->requests[] = $request;
        $turnUsage = $this->usagePerTurn ?? new AiUsage(1000, 100);
        $usage = new AiUsage();
        $toolCalls = 0;
        $model = $request->model;

        while (true) {
            $step = array_shift($this->steps);
            if (!isset($step)) {
                throw new AiProviderException(AiProviderException::API, 'FakeAiProvider: no step left');
            }
            if ($step['type'] === 'fail') {
                // after some turns: what they used goes with the error, as the real providers
                throw (new AiProviderException(strval($step['reason']), 'FakeAiProvider: ' . $step['reason']))->asSent(!empty($step['sent']))
                    ->withUsage($usage, $toolCalls, $model);
            }
            $usage = $usage->plus($turnUsage);
            // the price of the settings, else the one entered on the screen (AiCostLimits): the cap of the cost of one request counts both
            $cost = AiCostLimits::costOf(AiProviders::cost($model, $usage), $model, $usage);
            $made = function (string $status, array $more = []) use (&$usage, &$toolCalls, &$cost, $model) {
                return new AiResponse(...array_merge([
                    'status' => $status,
                    'usage' => $usage,
                    'model' => $model,
                    'toolCalls' => $toolCalls,
                    'requestIds' => ['fake_' . count($this->requests)],
                    'cost' => $cost,
                ], $more));
            };

            if ($step['type'] === 'refuse') {
                return $made(AiResponse::STATUS_REFUSED, ['stopReason' => 'refusal', 'refusalCategory' => $step['category']]);
            }
            $limit = AnthropicProvider::limitReached($request, $usage, $cost);
            if (isset($limit)) {
                return $made(AiResponse::STATUS_LIMIT, ['limit' => $limit]);
            }
            if ($step['type'] === 'tool') {
                if (!isset($runTool)) {
                    return $made(AiResponse::STATUS_INCOMPLETE, ['stopReason' => 'tool_use']);
                }
                if ($toolCalls + 1 > $request->maxToolCalls) {
                    return $made(AiResponse::STATUS_LIMIT, ['limit' => 'tool_calls', 'stopReason' => 'tool_use']);
                }
                $toolCalls++;
                try {
                    $result = strval($runTool(strval($step['name']), (array)$step['input']));
                } catch (\Throwable $e) {
                    $result = 'The tool failed: ' . $e->getMessage();
                }
                $this->toolCalls[] = ['name' => strval($step['name']), 'input' => (array)$step['input'], 'result' => $result];
                continue;
            }

            $answer = $step['answer'];
            $text = is_array($answer) ? strval(json_encode($answer, JSON_UNESCAPED_UNICODE)) : strval($answer);
            if (!isset($request->outputSchema)) {
                return $made(AiResponse::STATUS_OK, ['text' => $text, 'stopReason' => 'end_turn']);
            }
            $data = json_decode($text, true);
            if (!is_array($data)) {
                return $made(AiResponse::STATUS_INVALID, ['text' => $text, 'stopReason' => 'end_turn']);
            }
            return $made(AiResponse::STATUS_OK, ['text' => $text, 'data' => $data, 'stopReason' => 'end_turn']);
        }
    }

    /**
     * The steps not used yet.
     */
    public function remaining(): int
    {
        return count($this->steps);
    }
}
