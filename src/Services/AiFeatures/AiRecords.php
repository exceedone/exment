<?php

namespace Exceedone\Exment\Services\AiFeatures;

use Carbon\Carbon;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\CustomTable;

/**
 * The records of every call of BYO AI (ISS03119), one a line: who, when, which feature (AI-OCR, the
 * chatbot, an AI worker), the provider, the model, the tokens, the cost, the size sent, how many
 * values were masked and the state. Never what was sent or answered (neither table keeps it: the
 * send log of the features, Model\AiFeatureRequest, and the runs of the AI workers, Model\AiAgentRun,
 * without their texts).
 *
 * For the page "BYO AI: the records" (Controllers\ByoAiRecordController) and its CSV. The totals of a
 * month are on the page "BYO AI: data given to AI" (AiUsageController): this is the detail.
 */
class AiRecords
{
    /** The feature of the runs of the AI workers. */
    public const AGENT = 'agent';

    /** The features (ai_feature.features.*, and the AI workers). */
    public const FEATURES = [ByoAiOcr::LOG_FEATURE, ByoAiChat::LOG_FEATURE, self::AGENT];

    /** The states as the page shows them (the runs of the AI workers too). */
    public const STATUSES = [AiFeatureRequest::PROCESSING, AiFeatureRequest::COMPLETED, AiFeatureRequest::FAILED];

    /** The lines of a page, and the most lines of a CSV. */
    public const PER_PAGE = 100;
    public const MAX_CSV = 10000;

    /** The days shown when none is asked. */
    public const DEFAULT_DAYS = 30;

    /** The columns of a line (the CSV in this order). */
    public const COLUMNS = ['date', 'feature', 'agent', 'user', 'target', 'provider', 'model', 'input_tokens', 'output_tokens', 'cost', 'bytes', 'masked', 'status', 'error'];

    /**
     * The filters from a request: from, to (Y-m-d; the last DEFAULT_DAYS days by default), feature,
     * user (a base user id), status. What is not known is left out.
     *
     * @param array<string, mixed> $input
     * @return array{from: Carbon, to: Carbon, feature: string|null, user: int|null, status: string|null}
     */
    public static function filters(array $input): array
    {
        $date = function ($value): ?Carbon {
            $value = is_string($value) ? trim($value) : '';
            if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
                return null;
            }
            try {
                $day = Carbon::createFromFormat('Y-m-d', $value);
                return $day instanceof Carbon ? $day->startOfDay() : null;
            } catch (\Throwable $e) {
                return null;
            }
        };
        $to = $date($input['to'] ?? null) ?? Carbon::today();
        $from = $date($input['from'] ?? null) ?? $to->copy()->subDays(static::DEFAULT_DAYS - 1);
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }
        $feature = strval($input['feature'] ?? '');
        $status = strval($input['status'] ?? '');
        $user = intval($input['user'] ?? 0);
        return [
            'from' => $from->copy()->startOfDay(),
            'to' => $to->copy()->endOfDay(),
            'feature' => in_array($feature, static::FEATURES, true) ? $feature : null,
            'user' => $user > 0 ? $user : null,
            'status' => in_array($status, static::STATUSES, true) ? $status : null,
        ];
    }

    /**
     * The lines of the filters, the newest first: those of one page and how many in all.
     *
     * @param array{from: Carbon, to: Carbon, feature: string|null, user: int|null, status: string|null} $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public static function find(array $filters, int $limit, int $offset = 0): array
    {
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $rows = [];
        $total = 0;
        $features = static::featureQuery($filters);
        if (isset($features)) {
            $total += (clone $features)->count();
            foreach ($features->orderByDesc('created_at')->orderByDesc('id')->limit($offset + $limit)->get() as $row) {
                /** @var AiFeatureRequest $row */
                $rows[] = static::featureLine($row);
            }
        }
        $runs = static::runQuery($filters);
        if (isset($runs)) {
            $total += (clone $runs)->count();
            foreach ($runs->orderByDesc('created_at')->orderByDesc('id')->limit($offset + $limit)->get() as $run) {
                /** @var AiAgentRun $run */
                $rows[] = static::runLine($run);
            }
        }
        usort($rows, fn ($a, $b) => strcmp(strval($b['date']), strval($a['date'])) ?: ($b['sort'] <=> $a['sort']));
        return ['rows' => array_slice($rows, $offset, $limit), 'total' => $total];
    }

    /**
     * The people who called an AI in the days of the filters (base user id => name).
     *
     * @param array{from: Carbon, to: Carbon, feature: string|null, user: int|null, status: string|null} $filters
     * @return array<int, string>
     */
    public static function users(array $filters): array
    {
        $filters['user'] = null;
        $ids = [];
        $features = static::featureQuery($filters);
        if (isset($features)) {
            $ids = array_merge($ids, $features->whereNotNull('created_user_id')->distinct()->limit(500)->pluck('created_user_id')->all());
        }
        $runs = static::runQuery($filters);
        if (isset($runs)) {
            $ids = array_merge($ids, $runs->whereNotNull('requested_user_id')->distinct()->limit(500)->pluck('requested_user_id')->all());
        }
        $users = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id > 0) {
                $users[$id] = static::userName($id);
            }
        }
        asort($users);
        return $users;
    }

    /**
     * @param array{from: Carbon, to: Carbon, feature: string|null, user: int|null, status: string|null} $filters
     * @return \Illuminate\Database\Eloquent\Builder<AiFeatureRequest>|null
     */
    protected static function featureQuery(array $filters)
    {
        if ($filters['feature'] === static::AGENT || !AiFeatureRequest::tableExists()) {
            return null;
        }
        $query = AiFeatureRequest::query()->whereBetween('created_at', [$filters['from'], $filters['to']]);
        if (isset($filters['feature'])) {
            $query->where('feature', $filters['feature']);
        }
        if (isset($filters['user'])) {
            $query->where('created_user_id', $filters['user']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        return $query;
    }

    /**
     * @param array{from: Carbon, to: Carbon, feature: string|null, user: int|null, status: string|null} $filters
     * @return \Illuminate\Database\Eloquent\Builder<AiAgentRun>|null
     */
    protected static function runQuery(array $filters)
    {
        if ((isset($filters['feature']) && $filters['feature'] !== static::AGENT) || !AiAgentRun::tableExists()) {
            return null;
        }
        $query = AiAgentRun::query()->whereBetween('created_at', [$filters['from'], $filters['to']]);
        if (isset($filters['user'])) {
            $query->where('requested_user_id', $filters['user']);
        }
        switch ($filters['status']) {
            case AiFeatureRequest::COMPLETED:
                $query->where('status', AiAgentRun::DONE);
                break;
            case AiFeatureRequest::FAILED:
                $query->where('status', AiAgentRun::FAILED);
                break;
            case AiFeatureRequest::PROCESSING:
                $query->whereIn('status', [AiAgentRun::PENDING, AiAgentRun::RUNNING]);
                break;
        }
        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function featureLine(AiFeatureRequest $row): array
    {
        $usage = $row->usageArray();
        $cost = $usage['cost'] ?? null;
        return [
            'sort' => intval($row->id),
            'date' => strval($row->created_at),
            'feature' => strval($row->feature),
            'agent' => '',
            'user_id' => $row->created_user_id,
            'target' => strval($row->target ?? ''),
            'provider' => strval($row->provider ?? ''),
            'model' => strval(($usage['model'] ?? null) ?: ($row->model ?? '')),
            'input_tokens' => isset($usage['input_tokens']) ? intval($usage['input_tokens']) : null,
            'output_tokens' => isset($usage['output_tokens']) ? intval($usage['output_tokens']) : null,
            'cost' => is_numeric($cost) ? floatval($cost) : null,
            'bytes' => is_null($row->bytes_sent) ? null : intval($row->bytes_sent),
            'masked' => is_null($row->masked) ? null : intval($row->masked),
            'status' => in_array($row->status, static::STATUSES, true) ? $row->status : AiFeatureRequest::PROCESSING,
            'error' => strval($row->error_code ?? ''),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function runLine(AiAgentRun $run): array
    {
        $status = match ($run->status) {
            AiAgentRun::DONE => AiFeatureRequest::COMPLETED,
            AiAgentRun::FAILED => AiFeatureRequest::FAILED,
            default => AiFeatureRequest::PROCESSING,
        };
        return [
            'sort' => intval($run->id),
            'date' => strval($run->created_at),
            'feature' => static::AGENT,
            'agent' => static::agentName($run->ai_agent_id),
            'user_id' => $run->requested_user_id,
            'target' => strval($run->table_name ?? ''),
            'provider' => strval($run->provider ?? ''),
            'model' => strval($run->model ?? ''),
            'input_tokens' => intval($run->input_tokens) + intval($run->cache_read_tokens) + intval($run->cache_write_tokens),
            'output_tokens' => intval($run->output_tokens),
            'cost' => is_null($run->cost) ? null : floatval($run->cost),
            'bytes' => intval($run->sent_bytes),
            'masked' => static::maskedCount($run->masked),
            'status' => $status,
            'error' => strval($run->reason ?? ''),
        ];
    }

    /**
     * How many were masked, from the counts kept by pattern ("email:2,phone:1").
     */
    public static function maskedCount(?string $counts): ?int
    {
        if (is_nullorempty($counts)) {
            return null;
        }
        $total = 0;
        foreach (explode(',', strval($counts)) as $part) {
            $at = strrpos($part, ':');
            $total += $at === false ? 0 : max(0, intval(substr($part, $at + 1)));
        }
        return $total;
    }

    /**
     * A line as the page and the CSV show it (by COLUMNS).
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    public static function display(array $row): array
    {
        $feature = strval($row['feature']);
        $status = strval(exmtrans('byo_ai_feature.sent.statuses.' . $row['status']));
        $number = fn ($value) => is_null($value) ? '' : strval($value);
        return [
            'date' => strval($row['date']),
            'feature' => $feature === static::AGENT ? strval(exmtrans('byo_ai_security.records.agent')) : (in_array($feature, static::FEATURES, true) ? strval(exmtrans('byo_ai_feature.features.' . $feature)) : $feature),
            'agent' => strval($row['agent']),
            'user' => is_null($row['user_id']) ? '' : static::userName(intval($row['user_id'])),
            'target' => static::targetName(strval($row['target'])),
            'provider' => strval($row['provider']),
            'model' => strval($row['model']),
            'input_tokens' => $number($row['input_tokens']),
            'output_tokens' => $number($row['output_tokens']),
            'cost' => is_null($row['cost']) ? '' : number_format(floatval($row['cost']), 4, '.', ''),
            'bytes' => $number($row['bytes']),
            'masked' => $number($row['masked']),
            'status' => $status,
            'error' => strval($row['error']),
        ];
    }

    /**
     * A cell of the CSV that a spreadsheet never reads as a formula: a text starting with =, +, -, @
     * (after spaces too, full width too), a tab or a return gets a ' before it. A number stays.
     */
    public static function csvCell(string $value): string
    {
        if ($value === '' || is_numeric($value)) {
            return $value;
        }
        return preg_match('/\A[\s\x{3000}]*[=+\-@＝＋－＠]|\A[\t\r\n]/u', $value) === 1 ? "'" . $value : $value;
    }

    /** @var array<int, string> */
    protected static array $userNames = [];

    /** @var array<int, string> */
    protected static array $agentNames = [];

    protected static function userName(int $id): string
    {
        if (!array_key_exists($id, static::$userNames)) {
            try {
                static::$userNames[$id] = strval(getUserName(strval($id)) ?: '#' . $id);
            } catch (\Throwable $e) {
                static::$userNames[$id] = '#' . $id;
            }
        }
        return static::$userNames[$id];
    }

    protected static function agentName(?int $id): string
    {
        if (is_null($id)) {
            return '';
        }
        if (!array_key_exists($id, static::$agentNames)) {
            $agent = AiAgent::query()->find($id);
            static::$agentNames[$id] = $agent instanceof AiAgent ? strval($agent->name ?? '') : '';
        }
        return static::$agentNames[$id];
    }

    protected static function targetName(string $tableName): string
    {
        if ($tableName === '') {
            return '';
        }
        $table = CustomTable::getEloquent($tableName);
        return isset($table) ? strval($table->table_view_name) : $tableName;
    }

    /**
     * Forget the names read (a test, a job of the queue).
     */
    public static function reset(): void
    {
        static::$userNames = [];
        static::$agentNames = [];
    }
}
