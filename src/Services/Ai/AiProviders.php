<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Model\System;

/**
 * The provider of the AI agents (ISS03067) as the settings say (config exment.ai_agent), its key,
 * the request with the limits of the settings, and the cost of a run.
 *
 * The key (decided with the owner): the server first (.env EXMENT_AI_ANTHROPIC_API_KEY, or the same
 * name in the secrets service of ServerSecrets); else the key saved on the screen, encrypted with
 * Secrets (the system setting ai_agent_anthropic_api_key, never shown again).
 *
 * The tests (and the tests of the plugins) give a fake: AiProviders::fake(new FakeAiProvider(...)).
 */
class AiProviders
{
    /** The system setting of the key entered on the screen (encrypted, Define::SYSTEM_SETTING_NAME_VALUE). */
    public const SCREEN_KEY_SETTING = 'ai_agent_anthropic_api_key';

    /** Where the key came from. */
    public const KEY_SERVER = 'server';
    public const KEY_SCREEN = 'screen';

    /** The model when the settings name none. */
    public const DEFAULT_MODEL = 'claude-opus-5-5';

    protected static ?AiProvider $fake = null;

    /**
     * The provider of the settings (the fake when a test gave one).
     *
     * @throws AiProviderException the provider is not known
     */
    public static function make(?string $name = null): AiProvider
    {
        if (isset(static::$fake)) {
            return static::$fake;
        }
        $name = $name ?? strval(config('exment.ai_agent.provider', AnthropicProvider::NAME));
        if ($name === '' || $name === AnthropicProvider::NAME) {
            return new AnthropicProvider();
        }
        throw new AiProviderException(AiProviderException::UNKNOWN_PROVIDER, 'The AI provider "' . $name . '" is not known.');
    }

    /**
     * For the tests: every make() gives this provider (null: as the settings say).
     */
    public static function fake(?AiProvider $provider): void
    {
        static::$fake = $provider;
    }

    public static function reset(): void
    {
        static::$fake = null;
    }

    /**
     * A request with the model and the limits of the settings (what is given is kept).
     *
     * @param array<int, array{name: string, description?: string, input_schema?: array<string, mixed>, strict?: bool}> $tools
     * @param array<string, mixed>|null $outputSchema
     * @param array<string, mixed> $overrides model, effort, fallbacks (models), max_output_tokens, max_input_tokens, max_tool_calls, max_cost, timeout
     */
    public static function request(string $system, string $user, array $tools = [], ?array $outputSchema = null, array $overrides = []): AiRequest
    {
        $setting = function (string $key, $default) use ($overrides) {
            if (array_key_exists($key, $overrides) && $overrides[$key] !== null && $overrides[$key] !== '') {
                return $overrides[$key];
            }
            $value = config('exment.ai_agent.' . $key);
            return is_null($value) || $value === '' ? $default : $value;
        };
        $model = strval($setting('model', static::DEFAULT_MODEL));
        return new AiRequest(
            system: $system,
            user: $user,
            tools: $tools,
            outputSchema: $outputSchema,
            model: $model,
            effort: static::effortOf($overrides['effort'] ?? config('exment.ai_agent.effort', 'medium')),
            fallbackModels: static::fallbackModelsOf($overrides['fallbacks'] ?? config('exment.ai_agent.fallbacks', ''), $model),
            maxOutputTokens: max(1, intval($setting('max_output_tokens', 16000))),
            maxInputTokens: max(1, intval($setting('max_input_tokens', 50000))),
            maxToolCalls: max(0, intval($setting('max_tool_calls', 10))),
            maxCost: max(0.0, floatval($setting('max_cost_per_run', 0))),
            timeout: max(1, intval($setting('timeout', 120))),
        );
    }

    /**
     * The models of the fallbacks (a list, or names with commas), without the model itself.
     *
     * @return string[]
     */
    public static function fallbackModelsOf(mixed $fallbacks, string $model): array
    {
        $list = is_array($fallbacks) ? $fallbacks : explode(',', strval($fallbacks));
        $models = [];
        foreach ($list as $name) {
            $name = trim(strval($name));
            // a model name: letters, digits, "-", ".", "_" (as claude-sonnet-5-5)
            if ($name !== '' && $name !== $model && preg_match('/\A[A-Za-z0-9._\-]+\z/', $name) === 1) {
                $models[] = $name;
            }
        }
        return array_values(array_unique($models));
    }

    /**
     * The effort as the service takes it ('' : not sent, the default of the model).
     */
    public static function effortOf(mixed $effort): string
    {
        $effort = strtolower(trim(strval($effort)));
        return in_array($effort, ['low', 'medium', 'high', 'xhigh', 'max'], true) ? $effort : '';
    }

    // ---------------------------------------------------------------- the key

    /**
     * The key of the service (null: none).
     */
    public static function anthropicKey(): ?string
    {
        return static::anthropicKeyWithSource()[0];
    }

    /**
     * Where the key comes from: server, screen, or null (no key). The key itself is not given.
     */
    public static function keySource(): ?string
    {
        return static::anthropicKeyWithSource()[1];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    protected static function anthropicKeyWithSource(): array
    {
        $server = trim(strval(config('exment.ai_agent.anthropic.api_key', '')));
        if ($server !== '') {
            return [$server, static::KEY_SERVER];
        }
        try {
            $screen = trim(strval(System::ai_agent_anthropic_api_key() ?? ''));
        } catch (\Throwable $e) {
            // the keys of the encrypted columns not reached: as no key (the reason is in the log, not the key)
            \Log::warning('[AiProviders] the key saved on the screen cannot be read: ' . get_class($e));
            $screen = '';
        }
        return $screen !== '' ? [$screen, static::KEY_SCREEN] : [null, null];
    }

    /**
     * Save the key entered on the screen (encrypted; null or '' removes it).
     */
    public static function saveScreenKey(?string $key): void
    {
        $key = is_null($key) ? '' : trim($key);
        System::ai_agent_anthropic_api_key($key === '' ? null : $key);
    }

    // ---------------------------------------------------------------- the cost

    /**
     * The prices of a model in US dollars per million tokens (config exment.ai_agent.prices), or
     * null when the settings do not know the model.
     *
     * @return array{input: float, output: float, cache_read: float, cache_write: float}|null
     */
    public static function prices(string $model): ?array
    {
        $prices = (array)config('exment.ai_agent.prices', []);
        $price = $prices[$model] ?? null;
        if (!is_array($price) || !isset($price['input'], $price['output'])) {
            return null;
        }
        $input = floatval($price['input']);
        return [
            'input' => $input,
            'output' => floatval($price['output']),
            // not given: as the service counts them (read: a tenth of the input, written: 1.25 times)
            'cache_read' => isset($price['cache_read']) ? floatval($price['cache_read']) : $input * 0.1,
            'cache_write' => isset($price['cache_write']) ? floatval($price['cache_write']) : $input * 1.25,
        ];
    }

    /**
     * The cost of what was used, in US dollars (null: the price of the model is not known).
     */
    public static function cost(string $model, AiUsage $usage): ?float
    {
        $prices = static::prices($model);
        if (!isset($prices)) {
            return null;
        }
        $cost = ($usage->inputTokens * $prices['input']
            + $usage->outputTokens * $prices['output']
            + $usage->cacheReadTokens * $prices['cache_read']
            + $usage->cacheWriteTokens * $prices['cache_write']) / 1000000;
        return round($cost, 6);
    }
}
