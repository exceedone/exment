<?php

namespace Exceedone\Exment\Services\Ai;

use Carbon\Carbon;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Notifications\MailSender;
use Exceedone\Exment\Services\Storage\ValueKey;

/**
 * The limits of the cost of AI (BYO AI, ISS03119): what the site may spend on AI in a month, counted
 * over every use of AI by the server (the AI workers, AI-OCR, the chatbot), and what one person may
 * spend; the caps of one request (its cost, its output tokens); the prices of the models the
 * settings do not know (a local LLM...). Kept in the system setting of the guard (ai_guard, "cost").
 *
 * The monthly limit of the site: the screen, else .env (EXMENT_AI_AGENT_MONTHLY_COST_LIMIT), else
 * DEFAULT_MONTHLY_LIMIT (a site that set nothing is not left without a limit; the page says so).
 * 0 on the screen or in .env: no limit. A site that used the AI workers of the server before this
 * limit keeps no limit (keepNoLimitForSitesThatUsedAi(), at the upgrade; the page suggests one).
 * The limits of the number of requests and of the tokens (of the site, of a person; 0: none) stop
 * the models without a price too (a local LLM: its cost is 0). The daily limits of the number of
 * requests (of the site, of a person; 0: none, the default) stop new requests until the next day
 * (the day of the site). At WARN_PERCENT of the nearest limit
 * of the site the system administrators are told once a month (the bell and a mail); at 100% too,
 * and no new request is given to an AI (a request already working finishes).
 *
 * The cost is what Exment counts (the prices per million tokens), not the bill of the provider.
 * The limits are checked before a request: requests given to an AI at once may each pass, so the
 * month may end a little over the limit (at most the requests working then, each within the cap
 * of one request, max_cost_per_run). The month is that of the site (the time zone of the site:
 * the rows keep its local time).
 */
class AiCostLimits
{
    /** The monthly limit of the site when neither the screen nor .env sets one (US dollars). */
    public const DEFAULT_MONTHLY_LIMIT = 30.0;

    /** The percent of the monthly limit at which the administrators are warned. */
    public const WARN_PERCENT = 80;

    /** The part of the system setting of the guard. */
    public const PART = 'cost';

    /** Where the monthly limit of the site comes from. */
    public const SOURCE_SCREEN = 'screen';
    public const SOURCE_ENV = 'env';
    public const SOURCE_DEFAULT = 'default';

    /** The reasons of a request refused (the error code of a feature, the reason of a run). */
    public const MONTHLY_LIMIT = 'monthly_limit';
    public const MONTHLY_LIMIT_USER = 'monthly_limit_user';
    /** The daily limit of the requests (of the site, of the person) is reached. */
    public const DAILY_REQUESTS = 'daily_requests';
    public const DAILY_REQUESTS_USER = 'daily_requests_user';

    /** The features counted. */
    public const FEATURE_AGENT = 'agent';
    public const FEATURE_OCR = 'ocr';
    public const FEATURE_CHAT = 'chat';
    public const FEATURES = [self::FEATURE_AGENT, self::FEATURE_OCR, self::FEATURE_CHAT];

    /** The most models with a price on the screen. */
    public const MAX_PRICES = 30;

    /** The highest value of a limit or a price (US dollars). */
    public const MAX_AMOUNT = 1000000.0;

    // ---------------------------------------------------------------- the settings

    /**
     * The settings saved on the screen (null: not set there).
     *
     * @return array{monthly_limit: float|null, user_monthly_limit: float, max_cost_per_run: float|null, max_output_tokens: int|null, site_requests: int, site_tokens: int, user_requests: int, user_tokens: int, site_daily_requests: int, user_daily_requests: int, prices: array<string, array{input: float, output: float}>, notified: array<string, string>}
     */
    public static function settings(): array
    {
        return System::requestSession('ai_cost_settings', fn () => static::read());
    }

    public static function reset(): void
    {
        System::clearRequestSession('ai_cost_settings');
    }

    /**
     * @return array{monthly_limit: float|null, user_monthly_limit: float, max_cost_per_run: float|null, max_output_tokens: int|null, site_requests: int, site_tokens: int, user_requests: int, user_tokens: int, site_daily_requests: int, user_daily_requests: int, prices: array<string, array{input: float, output: float}>, notified: array<string, string>}
     */
    protected static function read(): array
    {
        $saved = static::guardSetting()[static::PART] ?? [];
        $saved = is_array($saved) ? $saved : [];
        $amount = fn ($value) => is_numeric($value) ? static::amountOf($value) : null;
        $prices = [];
        foreach ((array)($saved['prices'] ?? []) as $model => $price) {
            if (is_string($model) && static::validModel($model) && is_array($price) && is_numeric($price['input'] ?? null) && is_numeric($price['output'] ?? null)) {
                $prices[$model] = ['input' => static::amountOf($price['input']), 'output' => static::amountOf($price['output'])];
            }
        }
        $notified = [];
        foreach ((array)($saved['notified'] ?? []) as $level => $month) {
            $notified[strval($level)] = strval($month);
        }
        return [
            'monthly_limit' => $amount($saved['monthly_limit'] ?? null),
            'user_monthly_limit' => $amount($saved['user_monthly_limit'] ?? null) ?? 0.0,
            'max_cost_per_run' => $amount($saved['max_cost_per_run'] ?? null),
            'max_output_tokens' => is_numeric($saved['max_output_tokens'] ?? null) ? max(1, min(1000000, intval($saved['max_output_tokens']))) : null,
            'site_requests' => static::countOf($saved['site_requests'] ?? 0),
            'site_tokens' => static::countOf($saved['site_tokens'] ?? 0),
            'user_requests' => static::countOf($saved['user_requests'] ?? 0),
            'user_tokens' => static::countOf($saved['user_tokens'] ?? 0),
            'site_daily_requests' => static::countOf($saved['site_daily_requests'] ?? 0),
            'user_daily_requests' => static::countOf($saved['user_daily_requests'] ?? 0),
            'prices' => $prices,
            'notified' => $notified,
        ];
    }

    /**
     * Save the settings of the screen; a key not given is kept. monthly_limit, max_cost_per_run,
     * max_output_tokens: null is "not set here" (.env and the default are used).
     *
     * @param array{monthly_limit?: float|int|null, user_monthly_limit?: float|int, max_cost_per_run?: float|int|null, max_output_tokens?: int|null, site_requests?: int, site_tokens?: int, user_requests?: int, user_tokens?: int, site_daily_requests?: int, user_daily_requests?: int, prices?: array<string, array{input: float|int, output: float|int}>} $values
     */
    public static function save(array $values): void
    {
        $current = static::settings();
        $kept = $current['prices'];
        if (array_key_exists('prices', $values)) {
            $kept = [];
            foreach ((array)$values['prices'] as $model => $price) {
                if (count($kept) >= static::MAX_PRICES) {
                    break;
                }
                if (static::validModel(strval($model))) {
                    $kept[strval($model)] = ['input' => static::amountOf($price['input']), 'output' => static::amountOf($price['output'])];
                }
            }
        }
        $value = fn (string $key) => array_key_exists($key, $values) ? $values[$key] : $current[$key];
        $monthly = $value('monthly_limit');
        $perRun = $value('max_cost_per_run');
        $tokens = $value('max_output_tokens');
        static::put([
            'monthly_limit' => is_null($monthly) ? null : static::amountOf($monthly),
            'user_monthly_limit' => static::amountOf($value('user_monthly_limit')),
            'max_cost_per_run' => is_null($perRun) ? null : static::amountOf($perRun),
            'max_output_tokens' => is_null($tokens) ? null : max(1, min(1000000, intval($tokens))),
            'site_requests' => static::countOf($value('site_requests')),
            'site_tokens' => static::countOf($value('site_tokens')),
            'user_requests' => static::countOf($value('user_requests')),
            'user_tokens' => static::countOf($value('user_tokens')),
            'site_daily_requests' => static::countOf($value('site_daily_requests')),
            'user_daily_requests' => static::countOf($value('user_daily_requests')),
            'prices' => $kept,
            'notified' => $current['notified'],
        ]);
    }

    /**
     * At the upgrade (a migration): a site that used the AI workers of the server before these
     * limits, with no limit in .env, keeps no limit (0 saved as of the screen) instead of the
     * default; the page suggests a limit. A new site, or one that never used them, gets the
     * default. Whether it saved.
     */
    public static function keepNoLimitForSitesThatUsedAi(): bool
    {
        if (static::monthlyLimit()['source'] !== static::SOURCE_DEFAULT) {
            return false;
        }
        if (!AiAgentRun::tableExists() || !AiAgentRun::query()->whereNotNull('provider')->exists()) {
            return false;
        }
        static::save(['monthly_limit' => 0]);
        return true;
    }

    /**
     * The monthly limit of the site and where it comes from (0: no limit).
     *
     * @return array{limit: float, source: string}
     */
    public static function monthlyLimit(): array
    {
        $screen = static::settings()['monthly_limit'];
        if (!is_null($screen)) {
            return ['limit' => $screen, 'source' => static::SOURCE_SCREEN];
        }
        $env = config('exment.ai_agent.monthly_cost_limit');
        if (!is_null($env) && $env !== '' && is_numeric($env)) {
            return ['limit' => static::amountOf($env), 'source' => static::SOURCE_ENV];
        }
        return ['limit' => static::DEFAULT_MONTHLY_LIMIT, 'source' => static::SOURCE_DEFAULT];
    }

    /**
     * The monthly limit of one person (0: none).
     */
    public static function userMonthlyLimit(): float
    {
        return static::settings()['user_monthly_limit'];
    }

    /**
     * The cap of the cost of one request: the screen, else the settings (.env).
     */
    public static function maxCostPerRun(): float
    {
        return static::settings()['max_cost_per_run'] ?? max(0.0, floatval(config('exment.ai_agent.max_cost_per_run', 0)));
    }

    /**
     * The cap of the output tokens of one request: the screen, else the settings (.env).
     */
    public static function maxOutputTokens(): int
    {
        return static::settings()['max_output_tokens'] ?? max(1, intval(config('exment.ai_agent.max_output_tokens', 16000)));
    }

    /**
     * Give a request the caps of the screen (those of .env are already in it).
     */
    public static function cap(AiRequest $request): AiRequest
    {
        $settings = static::settings();
        if (!is_null($settings['max_cost_per_run'])) {
            $request->maxCost = $settings['max_cost_per_run'];
        }
        if (!is_null($settings['max_output_tokens'])) {
            $request->maxOutputTokens = $settings['max_output_tokens'];
        }
        return $request;
    }

    // ---------------------------------------------------------------- the prices

    /**
     * The prices of a model (US dollars per million tokens): those of the settings, else those of
     * the screen, else null (not known: counted as 0).
     *
     * @return array{input: float, output: float}|null
     */
    public static function pricesOf(string $model): ?array
    {
        $known = AiProviders::prices($model);
        if (isset($known)) {
            return ['input' => $known['input'], 'output' => $known['output']];
        }
        return static::settings()['prices'][$model] ?? null;
    }

    /**
     * The cost of what was used when the provider gave none (a model the settings do not know):
     * by the prices of the screen, else null.
     */
    public static function costOf(?float $given, string $model, AiUsage $usage): ?float
    {
        if (!is_null($given)) {
            return $given;
        }
        $price = static::settings()['prices'][$model] ?? null;
        if (!isset($price)) {
            return null;
        }
        return round(($usage->totalInputTokens() * $price['input'] + $usage->outputTokens * $price['output']) / 1000000, 6);
    }

    // ---------------------------------------------------------------- what was spent

    /**
     * What this month used: the cost (US dollars), the requests given to an AI and their tokens
     * (input and output); of the site, or of one person (a base user id).
     *
     * @return array{cost: float, requests: int, tokens: int}
     */
    public static function totals(?int $userId = null, ?Carbon $now = null): array
    {
        return static::totalsSince(($now ?? Carbon::now())->copy()->startOfMonth(), $userId);
    }

    /**
     * The requests given to an AI today (the day of the site): of the site, or of one person.
     */
    public static function requestsToday(?int $userId = null, ?Carbon $now = null): int
    {
        return static::totalsSince(($now ?? Carbon::now())->copy()->startOfDay(), $userId)['requests'];
    }

    /**
     * What was used from a time on: of the site, or of one person.
     *
     * @return array{cost: float, requests: int, tokens: int}
     */
    protected static function totalsSince(Carbon $start, ?int $userId = null): array
    {
        $totals = ['cost' => 0.0, 'requests' => 0, 'tokens' => 0];
        if (AiAgentRun::tableExists()) {
            // the runs given to an AI by the server (the AI of a person through MCP is not paid here):
            // those with a provider or a cost
            $query = AiAgentRun::query()->where('created_at', '>=', $start)
                ->where(fn ($q) => $q->whereNotNull('provider')->orWhereNotNull('cost'));
            if (isset($userId)) {
                $query->where('requested_user_id', $userId);
            }
            $row = $query->selectRaw('COUNT(*) as n_requests, SUM(input_tokens + cache_read_tokens + cache_write_tokens + output_tokens) as sum_tokens, SUM(cost) as sum_cost')
                ->toBase()->first();
            if (isset($row)) {
                $totals['cost'] += floatval($row->sum_cost);
                $totals['requests'] += intval($row->n_requests);
                $totals['tokens'] += intval($row->sum_tokens);
            }
        }
        foreach (static::featureRows($start, $userId) as $row) {
            $totals['cost'] += $row['cost'];
            $totals['requests']++;
            $totals['tokens'] += $row['input'] + $row['output'];
        }
        $totals['cost'] = round($totals['cost'], 6);
        return $totals;
    }

    /**
     * The cost of this month (US dollars): of the site, or of one person (a base user id).
     */
    public static function spent(?int $userId = null, ?Carbon $now = null): float
    {
        return static::totals($userId, $now)['cost'];
    }

    /**
     * The limits of the site (0: none): cost, requests, tokens.
     *
     * @return array{cost: float, requests: int, tokens: int}
     */
    public static function siteLimits(): array
    {
        $settings = static::settings();
        return ['cost' => static::monthlyLimit()['limit'], 'requests' => $settings['site_requests'], 'tokens' => $settings['site_tokens']];
    }

    /**
     * The limits of one person (0: none): cost, requests, tokens.
     *
     * @return array{cost: float, requests: int, tokens: int}
     */
    public static function userLimits(): array
    {
        $settings = static::settings();
        return ['cost' => $settings['user_monthly_limit'], 'requests' => $settings['user_requests'], 'tokens' => $settings['user_tokens']];
    }

    /**
     * Whether a use reached one of the limits (0: none).
     *
     * @param array{cost: float, requests: int, tokens: int} $totals
     * @param array{cost: float, requests: int, tokens: int} $limits
     */
    protected static function reached(array $totals, array $limits): bool
    {
        foreach (['cost', 'requests', 'tokens'] as $key) {
            if ($limits[$key] > 0 && $totals[$key] >= $limits[$key]) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the site has a limit at all.
     */
    public static function hasSiteLimit(): bool
    {
        return max(static::siteLimits()) > 0;
    }

    /**
     * A use against its limits in words, part by part: "cost: $8.50 / $10.00", "requests: 5 (no
     * limit)", "tokens: 1,100 (no limit)" (as the language says).
     *
     * @param array{cost: float, requests: int, tokens: int} $totals
     * @param array{cost: float, requests: int, tokens: int} $limits
     */
    public static function describe(array $totals, array $limits): string
    {
        $parts = [];
        foreach (['cost', 'requests', 'tokens'] as $key) {
            $value = static::valueText($key, $totals[$key]);
            $value = $limits[$key] > 0
                ? strval(exmtrans('ai_guard.cost.value_of', ['value' => $value, 'limit' => static::valueText($key, $limits[$key])]))
                : strval(exmtrans('ai_guard.cost.value_no_limit', ['value' => $value]));
            $parts[] = strval(exmtrans('ai_guard.cost.part_' . $key, ['value' => $value]));
        }
        return implode(strval(exmtrans('ai_guard.cost.separator')), $parts);
    }

    /**
     * One value in words: the cost as money, the requests as a count, the tokens as a number.
     *
     * @param float|int $value
     */
    protected static function valueText(string $key, $value): string
    {
        return match ($key) {
            'cost' => static::money(floatval($value)),
            'requests' => strval(exmtrans('ai_guard.cost.requests_count', ['count' => number_format(intval($value))])),
            default => number_format(intval($value)),
        };
    }

    /**
     * The limit of the site the use is nearest to, and its percent (null: no limit): the cost,
     * the requests or the tokens.
     *
     * @param array{cost: float, requests: int, tokens: int}|null $totals
     * @return array{key: string, percent: int}|null
     */
    public static function nearest(?array $totals = null): ?array
    {
        $limits = static::siteLimits();
        $totals = $totals ?? static::totals();
        $nearest = null;
        foreach (['cost', 'requests', 'tokens'] as $key) {
            if ($limits[$key] > 0) {
                $percent = intval(floor($totals[$key] * 100 / $limits[$key]));
                if (is_null($nearest) || $percent > $nearest['percent']) {
                    $nearest = ['key' => $key, 'percent' => $percent];
                }
            }
        }
        return $nearest;
    }

    /**
     * The requests of the features of this month that were given to an AI (with what they used).
     *
     * @return \Generator<int, array{feature: string, user_id: int, model: string, input: int, output: int, cost: float, priced: bool}>
     */
    protected static function featureRows(Carbon $start, ?int $userId = null): \Generator
    {
        if (!AiFeatureRequest::tableExists()) {
            return;
        }
        $query = AiFeatureRequest::query()->where('created_at', '>=', $start)->whereNotNull('usage')
            ->select(['id', 'feature', 'created_user_id', 'model', 'usage']);
        if (isset($userId)) {
            $query->where('created_user_id', $userId);
        }
        foreach ($query->cursor() as $row) {
            /** @var AiFeatureRequest $row */
            $usage = $row->usageArray();
            yield [
                'feature' => strval($row->feature),
                'user_id' => intval($row->created_user_id),
                'model' => strval($usage['model'] ?? $row->model ?? ''),
                'input' => max(0, intval($usage['input_tokens'] ?? 0)),
                'output' => max(0, intval($usage['output_tokens'] ?? 0)),
                'cost' => is_numeric($usage['cost'] ?? null) ? floatval($usage['cost']) : 0.0,
                'priced' => is_numeric($usage['cost'] ?? null),
            ];
        }
    }

    /**
     * What was used this month: the total, by feature, by person (the largest), by model.
     *
     * @return array{total: array{requests: int, input: int, output: int, cost: float}, features: array<string, array{requests: int, input: int, output: int, cost: float}>, users: array<int, array{requests: int, input: int, output: int, cost: float}>, models: array<string, array{requests: int, input: int, output: int, cost: float, priced: bool}>}
     */
    public static function usage(?Carbon $now = null, int $topUsers = 10): array
    {
        $start = ($now ?? Carbon::now())->copy()->startOfMonth();
        $zero = ['requests' => 0, 'input' => 0, 'output' => 0, 'cost' => 0.0];
        $out = ['total' => $zero, 'features' => array_fill_keys(static::FEATURES, $zero), 'users' => [], 'models' => []];
        $plus = function (array $sum, array $row): array {
            $sum['requests'] += $row['requests'];
            $sum['input'] += $row['input'];
            $sum['output'] += $row['output'];
            $sum['cost'] += $row['cost'];
            return $sum;
        };
        $add = function (array $row) use (&$out, $zero, $plus) {
            $feature = in_array($row['feature'], static::FEATURES, true) ? $row['feature'] : static::FEATURE_CHAT;
            $out['total'] = $plus($out['total'], $row);
            $out['features'][$feature] = $plus($out['features'][$feature], $row);
            $out['users'][$row['user_id']] = $plus($out['users'][$row['user_id']] ?? $zero, $row);
            $out['models'][$row['model']] = $plus($out['models'][$row['model']] ?? ($zero + ['priced' => true]), $row);
            if (!$row['priced']) {
                $out['models'][$row['model']]['priced'] = false;
            }
        };
        if (AiAgentRun::tableExists()) {
            // only the runs given to an AI by the server (the AI of a person through MCP costs nothing here)
            $rows = AiAgentRun::query()->where('created_at', '>=', $start)
                ->where(fn ($q) => $q->whereNotNull('provider')->orWhereNotNull('cost'))
                ->groupBy('requested_user_id', 'model')
                ->selectRaw('requested_user_id, model, COUNT(*) as n_requests, SUM(input_tokens + cache_read_tokens + cache_write_tokens) as sum_input, SUM(output_tokens) as sum_output, SUM(cost) as sum_cost, COUNT(cost) as n_priced')
                ->toBase()->get();
            foreach ($rows as $row) {
                $add([
                    'feature' => static::FEATURE_AGENT,
                    'user_id' => intval($row->requested_user_id),
                    'model' => strval($row->model),
                    'requests' => intval($row->n_requests),
                    'input' => intval($row->sum_input),
                    'output' => intval($row->sum_output),
                    'cost' => floatval($row->sum_cost),
                    'priced' => intval($row->n_priced) === intval($row->n_requests),
                ]);
            }
        }
        foreach (static::featureRows($start) as $row) {
            $add($row + ['requests' => 1]);
        }
        $round = function (array $sums) {
            foreach ($sums as $key => $sum) {
                $sums[$key]['cost'] = round($sum['cost'], 6);
            }
            return $sums;
        };
        $out['total']['cost'] = round($out['total']['cost'], 6);
        $out['features'] = $round($out['features']);
        $out['models'] = $round($out['models']);
        uasort($out['models'], fn ($a, $b) => $b['cost'] <=> $a['cost'] ?: $b['requests'] <=> $a['requests']);
        $users = $round($out['users']);
        uasort($users, fn ($a, $b) => $b['cost'] <=> $a['cost'] ?: $b['requests'] <=> $a['requests']);
        $out['users'] = array_slice($users, 0, max(1, $topUsers), true);
        /** @var array{total: array{requests: int, input: int, output: int, cost: float}, features: array<string, array{requests: int, input: int, output: int, cost: float}>, users: array<int, array{requests: int, input: int, output: int, cost: float}>, models: array<string, array{requests: int, input: int, output: int, cost: float, priced: bool}>} $out */
        return $out;
    }

    /**
     * The percent of the nearest limit of the site (the cost, the requests, the tokens) this month
     * used (null: no limit).
     *
     * @param array{cost: float, requests: int, tokens: int}|null $totals
     */
    public static function percent(?array $totals = null): ?int
    {
        return static::nearest($totals)['percent'] ?? null;
    }

    // ---------------------------------------------------------------- the stop

    /**
     * Why a new request to an AI is refused now (MONTHLY_LIMIT, MONTHLY_LIMIT_USER, DAILY_REQUESTS,
     * DAILY_REQUESTS_USER), or null. When what was spent cannot be read, as reached (nothing more
     * is spent).
     */
    public static function refusal(?int $userId): ?string
    {
        try {
            $limits = static::siteLimits();
            if (max($limits) > 0 && static::reached(static::totals(), $limits)) {
                return static::MONTHLY_LIMIT;
            }
            $limits = static::userLimits();
            if (max($limits) > 0 && isset($userId) && $userId > 0 && static::reached(static::totals($userId), $limits)) {
                return static::MONTHLY_LIMIT_USER;
            }
            // the daily limits of the number of requests (0: none)
            $settings = static::settings();
            if ($settings['site_daily_requests'] > 0 && static::requestsToday() >= $settings['site_daily_requests']) {
                return static::DAILY_REQUESTS;
            }
            if ($settings['user_daily_requests'] > 0 && isset($userId) && $userId > 0 && static::requestsToday($userId) >= $settings['user_daily_requests']) {
                return static::DAILY_REQUESTS_USER;
            }
        } catch (\Throwable $e) {
            \Log::warning('[AiCostLimits] what was spent on AI cannot be read: ' . get_class($e));
            return static::MONTHLY_LIMIT;
        }
        return null;
    }

    /**
     * The words for a person of a request refused (in the language of the page).
     */
    public static function refusalText(string $reason): string
    {
        $key = match ($reason) {
            static::MONTHLY_LIMIT_USER => 'refused_user',
            static::DAILY_REQUESTS => 'refused_daily',
            static::DAILY_REQUESTS_USER => 'refused_daily_user',
            default => 'refused',
        };
        return strval(exmtrans('ai_guard.cost.' . $key));
    }

    /**
     * What is kept with a request refused (the send log, the run), in English: which limit.
     */
    public static function refusalNote(string $reason): string
    {
        return in_array($reason, [static::DAILY_REQUESTS, static::DAILY_REQUESTS_USER], true)
            ? 'The daily limit of the requests to AI is reached.'
            : 'The monthly limit of the cost of AI is reached.';
    }

    // ---------------------------------------------------------------- the warning

    /**
     * After a request was paid: tell the system administrators (the bell) once a month when the
     * site reaches WARN_PERCENT of its limit, and once when it reaches the limit. Never fails.
     */
    public static function afterUse(?Carbon $now = null): void
    {
        try {
            $now = $now ?? Carbon::now();
            $percent = static::percent(static::totals(null, $now));
            if (is_null($percent)) {
                return;
            }
            $level = $percent >= 100 ? '100' : ($percent >= static::WARN_PERCENT ? '80' : null);
            $month = $now->format('Y-m');
            if (is_null($level)) {
                return;
            }
            // kept as "p80", "p100" (a key of digits would be a number)
            $notified = static::settings()['notified'];
            if (($notified['p' . $level] ?? null) === $month) {
                return;
            }
            // two requests that end at once tell once (the setting is read and written apart)
            if (!\Cache::add('exment_ai_cost_notified_' . $level . '_' . $month, true, 3600)) {
                return;
            }
            $notified['p' . $level] = $month;
            if ($level === '100') {
                // past the limit at once: no warning of 80% after it
                $notified['p80'] = $month;
            }
            $saved = static::guardSetting()[static::PART] ?? [];
            $saved = is_array($saved) ? $saved : [];
            $saved['notified'] = $notified;
            static::put($saved);
            // the link is in the mail template (page_url) and the bell is on the site: not in the text
            $values = ['usage' => static::describe(static::totals(null, $now), static::siteLimits()), 'percent' => $percent];
            static::tell(
                strval(exmtrans('ai_guard.cost.notify_' . $level . '_subject', $values)),
                strval(exmtrans('ai_guard.cost.notify_' . $level . '_body', $values))
            );
        } catch (\Throwable $e) {
            \Log::warning('[AiCostLimits] the warning of the cost: ' . get_class($e));
        }
    }

    /**
     * Tell the system administrators with the bell and a mail (as the alerts of the logs).
     */
    protected static function tell(string $subject, string $body): void
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', (array)(System::system_admin_users() ?? []))), fn ($id) => $id > 0));
        if (count($ids) === 0) {
            return;
        }
        $model = getModelName(SystemTableName::USER);
        $admins = $model::query()->withoutGlobalScopes()->whereIn('id', $ids)->get();
        foreach ($admins as $admin) {
            try {
                $navbar = new NotifyNavbar();
                $navbar->fill([
                    'notify_id' => 0,
                    'target_user_id' => $admin->id,
                    'notify_subject' => mb_substr($subject, 0, 200),
                    'notify_body' => mb_substr($body, 0, 2000),
                    'trigger_user_id' => null,
                ]);
                $navbar->save();
            } catch (\Throwable $e) {
                \Log::warning('[AiCostLimits] the bell to user ' . $admin->id . ': ' . get_class($e));
            }
        }
        try {
            static::ensureMailTemplate();
            foreach ($admins as $admin) {
                $email = strval($admin->getValue('email'));
                if ($email === '') {
                    continue;
                }
                MailSender::make(MailKeyName::AI_COST_LIMIT, $email)
                    ->prms(['ai_subject' => $subject, 'ai_body' => $body, 'page_url' => admin_url('ai_guard')])
                    ->send();
            }
        } catch (\Throwable $e) {
            \Log::warning('[AiCostLimits] the mail of the limit: ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * The mail template of the warnings (made when missing, in the language of the site).
     */
    public static function ensureMailTemplate(): void
    {
        $model = getModelName(SystemTableName::MAIL_TEMPLATE);
        if ($model::withoutGlobalScopes()->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::AI_COST_LIMIT)->exists()) {
            return;
        }
        CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
            'mail_key_name' => MailKeyName::AI_COST_LIMIT,
            'mail_view_name' => exmtrans('ai_guard.cost.mail_view_name'),
            'mail_template_type' => 'body',
            'mail_subject' => exmtrans('ai_guard.cost.mail_subject'),
            'mail_body' => exmtrans('ai_guard.cost.mail_body'),
        ])->save();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * An amount of US dollars as the pages show it.
     */
    public static function money(float $amount): string
    {
        return '$' . number_format($amount, $amount > 0 && $amount < 1 ? 4 : 2);
    }

    /**
     * An amount: 0 or more, at most MAX_AMOUNT, 6 decimals.
     *
     * @param mixed $value
     */
    public static function amountOf($value): float
    {
        return round(min(static::MAX_AMOUNT, max(0.0, floatval($value))), 6);
    }

    /**
     * A count (requests, tokens): 0 or more.
     *
     * @param mixed $value
     */
    public static function countOf($value): int
    {
        return is_numeric($value) ? max(0, min(PHP_INT_MAX, intval($value))) : 0;
    }

    /**
     * A model name: letters, digits, "-", ".", "_", ":", "/" (as llama3.1:8b, org/model).
     */
    public static function validModel(string $model): bool
    {
        return $model !== '' && mb_strlen($model) <= 100 && preg_match('/\A[A-Za-z0-9._\-:\/]+\z/', $model) === 1;
    }

    /**
     * The system setting of the guard as an array.
     *
     * @return array<string, mixed>
     */
    protected static function guardSetting(): array
    {
        try {
            $saved = System::ai_guard();
        } catch (\Throwable $e) {
            return [];
        }
        $saved = is_object($saved) ? json_decode(strval(json_encode($saved)), true) : $saved;
        return is_array($saved) ? $saved : [];
    }

    /**
     * Save the part of the cost (the other parts of the guard are kept).
     *
     * @param array<string, mixed> $value
     */
    protected static function put(array $value): void
    {
        $saved = static::guardSetting();
        $saved[static::PART] = $value;
        System::ai_guard($saved);
        System::clearCache();
        static::reset();
        AiGuard::reset();
    }
}
