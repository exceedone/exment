<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Model\System;

/**
 * The provider of the AI agents (ISS03067) as the settings say (config exment.ai_agent), its key,
 * the request with the limits of the settings, and the cost of a run.
 *
 * The providers of BYO AI (ISS03119): anthropic, openai (OpenAI and the APIs of the same form, as a
 * local LLM: Ollama, vLLM, LM Studio) and gemini. The connection is set on the screen of the
 * administrators (decided with the owner, 12/14): the value saved on the screen if there is one,
 * else the server (.env, or the secrets service of ServerSecrets), else the default. So: the
 * provider (EXMENT_AI_AGENT_PROVIDER), and by provider its key (EXMENT_AI_<PROVIDER>_API_KEY; on the
 * screen encrypted with Secrets, never shown again), its base URL (EXMENT_AI_<PROVIDER>_BASE_URL;
 * checked by AiEndpoint) and its models (AiModels).
 *
 * The tests (and the tests of the plugins) give a fake: AiProviders::fake(new FakeAiProvider(...)).
 */
class AiProviders
{
    /** The system setting of the key entered on the screen (encrypted, Define::SYSTEM_SETTING_NAME_VALUE). */
    public const SCREEN_KEY_SETTING = 'ai_agent_anthropic_api_key';

    /** The providers known. */
    public const PROVIDERS = [AnthropicProvider::NAME, OpenAiProvider::NAME, GeminiProvider::NAME];

    /** The system settings of the keys entered on the screen, by provider (encrypted). */
    public const SCREEN_KEY_SETTINGS = [
        AnthropicProvider::NAME => 'ai_agent_anthropic_api_key',
        OpenAiProvider::NAME => 'ai_openai_api_key',
        GeminiProvider::NAME => 'ai_gemini_api_key',
    ];

    /** The names of the keys on the server (.env, ServerSecrets), by provider. */
    public const SERVER_KEY_NAMES = [
        AnthropicProvider::NAME => 'EXMENT_AI_ANTHROPIC_API_KEY',
        OpenAiProvider::NAME => 'EXMENT_AI_OPENAI_API_KEY',
        GeminiProvider::NAME => 'EXMENT_AI_GEMINI_API_KEY',
    ];

    /** Where the key came from. */
    public const KEY_SERVER = 'server';
    public const KEY_SCREEN = 'screen';
    /** Neither: the default (of a provider, a base URL). */
    public const SOURCE_DEFAULT = 'default';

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
        $name = $name ?? static::providerName();
        if ($name === '' || $name === AnthropicProvider::NAME) {
            return new AnthropicProvider();
        }
        if ($name === OpenAiProvider::NAME) {
            return new OpenAiProvider();
        }
        if ($name === GeminiProvider::NAME) {
            return new GeminiProvider();
        }
        throw new AiProviderException(AiProviderException::UNKNOWN_PROVIDER, 'The AI provider "' . $name . '" is not known.');
    }

    /**
     * The name of the provider of the settings: the one chosen on the screen, else the server
     * (config exment.ai_agent.provider), else anthropic.
     */
    public static function providerName(): string
    {
        return static::providerWithSource()[0];
    }

    /**
     * Where the provider comes from: screen, server or default.
     */
    public static function providerSource(): string
    {
        return static::providerWithSource()[1];
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected static function providerWithSource(): array
    {
        $screen = AiModels::screenProvider();
        if ($screen !== '') {
            return [$screen, static::KEY_SCREEN];
        }
        $server = trim(strval(config('exment.ai_agent.provider', '')));
        if ($server !== '') {
            return [$server, static::KEY_SERVER];
        }
        return [AnthropicProvider::NAME, static::SOURCE_DEFAULT];
    }

    /**
     * The model of the AI workers (and the default of a request) of a provider: Anthropic, the
     * model of the settings; the others, the one chosen on the screen, else the server
     * (config exment.ai_agent.<provider>.model) ('' : none).
     */
    public static function model(?string $provider = null): string
    {
        $provider = $provider ?? static::providerName();
        if ($provider === AnthropicProvider::NAME || $provider === '') {
            $model = trim(strval(config('exment.ai_agent.model', '')));
            return $model === '' ? static::DEFAULT_MODEL : $model;
        }
        $screen = trim(strval(AiModels::screen($provider)['model'] ?? ''));
        if ($screen !== '') {
            return $screen;
        }
        return trim(strval(config('exment.ai_agent.' . $provider . '.model', '')));
    }

    /**
     * The base URL of a provider: the one saved on the screen, else the server, else the URL of the service.
     */
    public static function baseUrl(string $provider): string
    {
        return static::baseUrlWithSource($provider)[0];
    }

    /**
     * Where the base URL of a provider comes from: screen, server or default.
     */
    public static function baseUrlSource(string $provider): string
    {
        return static::baseUrlWithSource($provider)[1];
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected static function baseUrlWithSource(string $provider): array
    {
        $screen = trim(strval(AiModels::screen($provider)['base_url'] ?? ''));
        if ($screen !== '') {
            return [$screen, static::KEY_SCREEN];
        }
        $server = trim(strval(config('exment.ai_agent.' . $provider . '.base_url', '')));
        if ($server !== '') {
            return [$server, static::KEY_SERVER];
        }
        return [static::defaultBaseUrl($provider), static::SOURCE_DEFAULT];
    }

    /**
     * The base URL of the service of a provider.
     */
    public static function defaultBaseUrl(string $provider): string
    {
        return match ($provider) {
            OpenAiProvider::NAME => OpenAiProvider::DEFAULT_BASE_URL,
            GeminiProvider::NAME => GeminiProvider::DEFAULT_BASE_URL,
            AnthropicProvider::NAME => AnthropicProvider::DEFAULT_BASE_URL,
            default => '',
        };
    }

    /** Whether the data sent is used for training (ISS03119), as each service says it. */
    public const DATA_NOT_TRAINED = 'not_trained';
    public const DATA_AZURE = 'azure';
    public const DATA_GEMINI_PAID_ONLY = 'gemini_paid_only';
    public const DATA_INTERNAL = 'internal';
    public const DATA_CHECK_TERMS = 'check_terms';

    /** The day the pages of the services were checked (shown with them). */
    public const DATA_POLICIES_CHECKED = '2026-12-14';

    /** The pages of the services that say it (checked on DATA_POLICIES_CHECKED). */
    public const DATA_POLICIES = [
        AnthropicProvider::NAME => 'https://privacy.claude.com/en/articles/7996868-is-my-data-used-for-model-training',
        OpenAiProvider::NAME => 'https://developers.openai.com/api/docs/guides/your-data',
        self::DATA_AZURE => 'https://learn.microsoft.com/en-us/azure/ai-foundry/responsible-ai/openai/data-privacy',
        GeminiProvider::NAME => 'https://ai.google.dev/gemini-api/terms',
    ];

    /**
     * Whether what is sent to a provider (at its base URL in use) is used for training, as the
     * service says: the kind (DATA_*) and the page that says it (null: none).
     *
     * - the APIs of Anthropic and OpenAI, Azure OpenAI: not used for training by default
     * - Gemini: the free tier may use the inputs to improve the products: paid keys only
     * - OpenAI-compatible elsewhere: inside (localhost, a private address) the data does not leave;
     *   else the terms of that company
     *
     * @return array{0: string, 1: string|null}
     */
    public static function dataUse(string $provider): array
    {
        $url = static::baseUrl($provider);
        if ($provider === AnthropicProvider::NAME) {
            return static::baseUrlSource($provider) === static::SOURCE_DEFAULT || strtolower(strval(parse_url($url, PHP_URL_HOST))) === 'api.anthropic.com'
                ? [static::DATA_NOT_TRAINED, static::DATA_POLICIES[$provider]]
                : (AiEndpoint::internal($url) ? [static::DATA_INTERNAL, null] : [static::DATA_CHECK_TERMS, null]);
        }
        if ($provider === GeminiProvider::NAME) {
            return [static::DATA_GEMINI_PAID_ONLY, static::DATA_POLICIES[$provider]];
        }
        if (static::isOpenAiHost($url)) {
            return [static::DATA_NOT_TRAINED, static::DATA_POLICIES[OpenAiProvider::NAME]];
        }
        if (AiEndpoint::azure($url)) {
            return [static::DATA_AZURE, static::DATA_POLICIES[static::DATA_AZURE]];
        }
        return AiEndpoint::internal($url) ? [static::DATA_INTERNAL, null] : [static::DATA_CHECK_TERMS, null];
    }

    /**
     * Whether the base URL in use of a provider is the address of its service (else the rules of
     * the address, for training and keeping, are checked by the administrator).
     */
    public static function officialEndpoint(string $provider): bool
    {
        $host = strtolower(strval(parse_url(static::baseUrl($provider), PHP_URL_HOST)));
        $official = strtolower(strval(parse_url(static::defaultBaseUrl($provider), PHP_URL_HOST)));
        return $official !== '' && $host === $official;
    }

    /**
     * Whether a URL is the API of OpenAI (else another server of the same form, as a local LLM).
     */
    public static function isOpenAiHost(string $url): bool
    {
        $host = strtolower(strval(parse_url($url, PHP_URL_HOST)));
        return $host === 'api.openai.com';
    }

    /**
     * A base URL as the screen takes it: http or https, a host, no user, no query (null: not one).
     */
    public static function normalizeBaseUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || mb_strlen($url) > 500 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower(strval($parts['scheme'] ?? '')), ['http', 'https'], true)
            || strval($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        return rtrim($url, '/');
    }

    /**
     * Whether a provider needs a key: OpenAI-compatible with another base URL (a local LLM) may have none.
     */
    public static function needsKey(?string $provider = null): bool
    {
        $provider = $provider ?? static::providerName();
        if ($provider === OpenAiProvider::NAME) {
            return static::isOpenAiHost(static::baseUrl($provider));
        }
        return true;
    }

    /**
     * Whether the provider can be called: known, and its key there when it needs one.
     */
    public static function ready(?string $provider = null): bool
    {
        $provider = $provider ?? static::providerName();
        if (!in_array($provider, static::PROVIDERS, true)) {
            // a provider given by a test or a plugin: its own key
            return true;
        }
        return !static::needsKey($provider) || !is_null(static::key($provider));
    }

    /**
     * Whether the AI workers may run on the server: the provider ready, its model calls tools
     * (and answers in a JSON form), and the guard of BYO AI allows them.
     */
    public static function serverReady(): bool
    {
        return static::ready() && AiGuard::serverRefusal() === null;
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
        $model = isset($overrides['model']) && $overrides['model'] !== '' ? strval($overrides['model']) : static::model();
        $fallbacks = static::fallbackModelsOf($overrides['fallbacks'] ?? config('exment.ai_agent.fallbacks', ''), $model);
        $provider = static::providerName();
        if ($provider !== AnthropicProvider::NAME) {
            // the fallbacks of another provider: only its models
            $fallbacks = array_values(array_intersect($fallbacks, AiModels::names($provider)));
        }
        return new AiRequest(
            system: $system,
            user: $user,
            tools: $tools,
            outputSchema: $outputSchema,
            model: $model,
            effort: static::effortOf($overrides['effort'] ?? config('exment.ai_agent.effort', 'medium')),
            fallbackModels: $fallbacks,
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
            // a model name (as claude-sonnet-5-5, llama3.2:3b)
            if ($name !== $model && AiModels::validId($name)) {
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
     * The key of Anthropic (null: none).
     */
    public static function anthropicKey(): ?string
    {
        return static::keyWithSource(AnthropicProvider::NAME)[0];
    }

    /**
     * The key of a provider (the provider of the settings when none is given; null: none).
     */
    public static function key(?string $provider = null): ?string
    {
        return static::keyWithSource($provider ?? static::providerName())[0];
    }

    /**
     * Where the key of a provider comes from: server, screen, or null (no key). The key itself is not given.
     */
    public static function keySource(?string $provider = null): ?string
    {
        return static::keyWithSource($provider ?? static::providerName())[1];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    protected static function keyWithSource(string $provider): array
    {
        $setting = static::SCREEN_KEY_SETTINGS[$provider] ?? null;
        if (!isset($setting)) {
            return [null, null];
        }
        try {
            $screen = trim(strval(static::screenKeyOf($provider) ?? ''));
        } catch (\Throwable $e) {
            // the keys of the encrypted columns not reached: as no key (the reason is in the log, not the key)
            \Log::warning('[AiProviders] the key saved on the screen cannot be read: ' . get_class($e));
            $screen = '';
        }
        if ($screen !== '') {
            return [$screen, static::KEY_SCREEN];
        }
        $server = trim(strval(config('exment.ai_agent.' . $provider . '.api_key', '')));
        return $server !== '' ? [$server, static::KEY_SERVER] : [null, null];
    }

    /**
     * The key of a provider saved on the screen (null: none; the key is never shown).
     */
    public static function screenKey(string $provider): ?string
    {
        try {
            $key = trim(strval(static::screenKeyOf($provider) ?? ''));
        } catch (\Throwable $e) {
            return null;
        }
        return $key === '' ? null : $key;
    }

    /**
     * Save the key of a provider entered on the screen (encrypted; null or '' removes it).
     */
    public static function saveScreenKey(?string $key, string $provider = AnthropicProvider::NAME): void
    {
        $setting = static::SCREEN_KEY_SETTINGS[$provider] ?? null;
        if (!isset($setting)) {
            return;
        }
        $key = is_null($key) ? '' : trim($key);
        $key = $key === '' ? null : $key;
        if ($provider === OpenAiProvider::NAME) {
            System::ai_openai_api_key($key);
        } elseif ($provider === GeminiProvider::NAME) {
            System::ai_gemini_api_key($key);
        } else {
            System::ai_agent_anthropic_api_key($key);
        }
    }

    /**
     * The key of a provider saved on the screen (decrypted).
     */
    protected static function screenKeyOf(string $provider): ?string
    {
        $key = match ($provider) {
            OpenAiProvider::NAME => System::ai_openai_api_key(),
            GeminiProvider::NAME => System::ai_gemini_api_key(),
            default => System::ai_agent_anthropic_api_key(),
        };
        return is_string($key) ? $key : null;
    }

    /**
     * A message without the keys in use (of every provider, of the screen or of the server) and
     * without what has the form of a key of the services: what is kept of an error (the records,
     * the log of the server) never has a key, whatever its form (as the key of a gateway of the
     * same API at another base URL).
     */
    public static function withoutKeys(string $message): string
    {
        foreach (static::PROVIDERS as $provider) {
            $key = static::key($provider);
            // not a "key" too short to be one: it would hide ordinary words
            if (isset($key) && strlen($key) >= 8) {
                $message = str_replace($key, '***', $message);
            }
        }
        return preg_replace('/(sk-[A-Za-z0-9_\-]{6,}|AIza[0-9A-Za-z_\-]{10,})/', '***', $message) ?? '';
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
