<?php

namespace Exceedone\Exment\Services\Ai;

use Carbon\Carbon;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\NotifyNavbar;
use Exceedone\Exment\Model\System;

/**
 * The limits of the cost of AI (BYO AI, ISS03119): what the site may spend on AI in a month, counted
 * over every use of AI by the server (the AI workers, AI-OCR, the chatbot), and what one person may
 * spend; the caps of one request (its cost, its output tokens); the prices of the models the
 * settings do not know (a local LLM...). Kept in the system setting of the guard (ai_guard, "cost").
 *
 * The monthly limit of the site: the screen, else .env (EXMENT_AI_AGENT_MONTHLY_COST_LIMIT), else
 * DEFAULT_MONTHLY_LIMIT (a site that set nothing is not left without a limit; the page says so).
 * 0 on the screen or in .env: no limit. At WARN_PERCENT the system administrators are told once a
 * month (the bell); at 100% no new request is given to an AI (a request already working finishes).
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
     * @return array{monthly_limit: float|null, user_monthly_limit: float, max_cost_per_run: float|null, max_output_tokens: int|null, prices: array<string, array{input: float, output: float}>, notified: array<string, string>}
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
     * @return array{monthly_limit: float|null, user_monthly_limit: float, max_cost_per_run: float|null, max_output_tokens: int|null, prices: array<string, array{input: float, output: float}>, notified: array<string, string>}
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
            'prices' => $prices,
            'notified' => $notified,
        ];
    }

    /**
     * Save the settings of the screen (null: not set there, .env and the default are used).
     *
     * @param array<string, array{input: float, output: float}> $prices
     */
    public static function save(?float $monthlyLimit, float $userMonthlyLimit, ?float $maxCostPerRun, ?int $maxOutputTokens, array $prices): void
    {
        $current = static::settings();
        $kept = [];
        foreach ($prices as $model => $price) {
            if (count($kept) >= static::MAX_PRICES) {
                break;
            }
            if (static::validModel(strval($model))) {
                $kept[strval($model)] = ['input' => static::amountOf($price['input']), 'output' => static::amountOf($price['output'])];
            }
        }
        static::put([
            'monthly_limit' => is_null($monthlyLimit) ? null : static::amountOf($monthlyLimit),
            'user_monthly_limit' => static::amountOf($userMonthlyLimit),
            'max_cost_per_run' => is_null($maxCostPerRun) ? null : static::amountOf($maxCostPerRun),
            'max_output_tokens' => is_null($maxOutputTokens) ? null : max(1, min(1000000, $maxOutputTokens)),
            'prices' => $kept,
            'notified' => $current['notified'],
        ]);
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
     * The cost of this month (US dollars): of the site, or of one person (a base user id).
     */
    public static function spent(?int $userId = null, ?Carbon $now = null): float
    {
        $start = ($now ?? Carbon::now())->copy()->startOfMonth();
        $total = 0.0;
        if (AiAgentRun::tableExists()) {
            $query = AiAgentRun::query()->where('created_at', '>=', $start);
            if (isset($userId)) {
                $query->where('requested_user_id', $userId);
            }
            $total += floatval($query->sum('cost'));
        }
        foreach (static::featureRows($start, $userId) as $row) {
            $total += $row['cost'];
        }
        return round($total, 6);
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
            $rows = AiAgentRun::query()->where('created_at', '>=', $start)->whereNotNull('provider')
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
        return $out;
    }

    /**
     * The percent of the monthly limit of the site spent (null: no limit).
     */
    public static function percent(?float $spent = null): ?int
    {
        $limit = static::monthlyLimit()['limit'];
        if ($limit <= 0) {
            return null;
        }
        return intval(floor(($spent ?? static::spent()) * 100 / $limit));
    }

    // ---------------------------------------------------------------- the stop

    /**
     * Why a new request to an AI is refused now (MONTHLY_LIMIT, MONTHLY_LIMIT_USER), or null. When
     * what was spent cannot be read, as reached (nothing more is spent).
     */
    public static function refusal(?int $userId): ?string
    {
        try {
            $limit = static::monthlyLimit()['limit'];
            if ($limit > 0 && static::spent() >= $limit) {
                return static::MONTHLY_LIMIT;
            }
            $userLimit = static::userMonthlyLimit();
            if ($userLimit > 0 && isset($userId) && $userId > 0 && static::spent($userId) >= $userLimit) {
                return static::MONTHLY_LIMIT_USER;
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
        return strval(exmtrans('ai_guard.cost.refused' . ($reason === static::MONTHLY_LIMIT_USER ? '_user' : '')));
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
            $limit = static::monthlyLimit()['limit'];
            if ($limit <= 0) {
                return;
            }
            $spent = static::spent(null, $now);
            $percent = static::percent($spent);
            $level = $percent >= 100 ? '100' : ($percent >= static::WARN_PERCENT ? '80' : null);
            $month = $now->format('Y-m');
            $notified = static::settings()['notified'];
            if (is_null($level) || ($notified[$level] ?? '') === $month) {
                return;
            }
            // two requests that end at once tell once (the setting is read and written apart)
            if (!\Cache::add('exment_ai_cost_notified_' . $level . '_' . $month, true, 3600)) {
                return;
            }
            $notified[$level] = $month;
            if ($level === '100') {
                // past the limit at once: no warning of 80% after it
                $notified['80'] = $month;
            }
            $saved = static::guardSetting()[static::PART] ?? [];
            $saved = is_array($saved) ? $saved : [];
            $saved['notified'] = $notified;
            static::put($saved);
            $values = ['spent' => static::money($spent), 'limit' => static::money($limit), 'percent' => $percent, 'url' => admin_url('ai_guard')];
            static::tell(
                strval(exmtrans('ai_guard.cost.notify_' . $level . '_subject', $values)),
                strval(exmtrans('ai_guard.cost.notify_' . $level . '_body', $values))
            );
        } catch (\Throwable $e) {
            \Log::warning('[AiCostLimits] the warning of the cost: ' . get_class($e));
        }
    }

    /**
     * Tell the system administrators with the bell.
     */
    protected static function tell(string $subject, string $body): void
    {
        $admins = array_unique(array_map('intval', (array)System::system_admin_users()));
        foreach ($admins as $userId) {
            if ($userId <= 0) {
                continue;
            }
            try {
                $navbar = new NotifyNavbar();
                $navbar->fill([
                    'notify_id' => 0,
                    'target_user_id' => $userId,
                    'notify_subject' => mb_substr($subject, 0, 200),
                    'notify_body' => mb_substr($body, 0, 2000),
                ]);
                $navbar->save();
            } catch (\Throwable $e) {
                \Log::warning('[AiCostLimits] the bell to user ' . $userId . ': ' . get_class($e));
            }
        }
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
