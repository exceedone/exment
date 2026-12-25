<?php

namespace Exceedone\Exment\Services\Ai;

use Carbon\Carbon;
use Exceedone\Exment\Model\AiAgentRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How much data was given to an AI (BYO AI, ISS03067, stage 2): never the data, only how much. Each
 * call of MCP and each work of the server is counted, then kept by the day (ai_usage_days): the AI
 * worker, the person, the way (mcp: the tools of MCP; task: the work of an AI worker through MCP;
 * server: the server called the AI), the AI app, the table. A work keeps its own counts too
 * (ai_agent_runs.sent_*). Counted while AiGuard::dataGuardActive() (MCP or the AI workers).
 *
 * - rows_sent: the rows given (each row through AiDataFilter::values())
 * - values_sent: the values of those rows
 * - bytes_sent: the size of the answer of MCP, or of the text sent by the server
 * - input_tokens, output_tokens: the server only (the AI of a person counts its own)
 * - masked: what was masked (AiMasking)
 * - flagged: the calls of an AI app not in the list of the apps allowed (AiGuard)
 */
class AiSent
{
    public const TABLE = 'ai_usage_days';

    public const CHANNEL_MCP = 'mcp';
    public const CHANNEL_TASK = 'task';
    public const CHANNEL_SERVER = 'server';
    public const CHANNELS = [self::CHANNEL_MCP, self::CHANNEL_TASK, self::CHANNEL_SERVER];

    /** The days the counts are kept. */
    public const KEEP_DAYS = 400;

    /** The counts. */
    public const COUNTS = ['calls', 'rows_sent', 'values_sent', 'bytes_sent', 'input_tokens', 'output_tokens', 'masked', 'flagged'];

    /** The sums of COUNTS, as SQL. */
    public const SUMS_SQL = 'SUM(calls) as calls, SUM(rows_sent) as rows_sent, SUM(values_sent) as values_sent, SUM(bytes_sent) as bytes_sent, '
        . 'SUM(input_tokens) as input_tokens, SUM(output_tokens) as output_tokens, SUM(masked) as masked, SUM(flagged) as flagged';

    /** @var array<string, array{rows: int, values: int}> the rows given in this call, by table */
    protected static array $rows = [];

    protected static ?AiAgentRun $run = null;

    protected static ?bool $tableExists = null;

    protected static ?bool $runColumns = null;

    public static function tableExists(): bool
    {
        return static::$tableExists ??= Schema::hasTable(static::TABLE);
    }

    /**
     * Whether it is counted: the guard of the data given to AI is used (AiGuard::dataGuardActive:
     * MCP or the AI workers; the daily limits need the counts of both) and the table is there.
     */
    public static function enabled(): bool
    {
        return AiGuard::dataGuardActive() && static::tableExists();
    }

    /**
     * Count from 0 (a new call of MCP, a new work of the server).
     */
    public static function reset(): void
    {
        static::$rows = [];
        static::$run = null;
        AiMasking::takeTotal();
    }

    /**
     * A row given to an AI, with the number of its values.
     */
    public static function row(string $tableName, int $values): void
    {
        $counts = static::$rows[$tableName] ?? ['rows' => 0, 'values' => 0];
        $counts['rows']++;
        $counts['values'] += max(0, $values);
        static::$rows[$tableName] = $counts;
    }

    /**
     * The work this call is for (its counts are added to it).
     */
    public static function forRun(AiAgentRun $run): void
    {
        static::$run = $run;
    }

    /**
     * The rows given in this call, by table (for the tests and the limits).
     *
     * @return array<string, array{rows: int, values: int}>
     */
    public static function pending(): array
    {
        return static::$rows;
    }

    /**
     * Keep what this call gave: on the day, and on its work. Nothing breaks when it cannot be kept.
     *
     * @param array{input?: int, output?: int} $tokens
     */
    public static function flush(string $channel, int $userId, ?string $client, int $bytes, array $tokens = [], bool $flagged = false): void
    {
        $rows = static::$rows;
        $run = static::$run;
        $masked = AiMasking::takeTotal();
        static::$rows = [];
        static::$run = null;
        if (!static::enabled()) {
            return;
        }
        if (isset($run) && $channel === static::CHANNEL_MCP) {
            $channel = static::CHANNEL_TASK;
        }
        try {
            $day = Carbon::today()->format('Y-m-d');
            $base = [
                'day' => $day,
                'ai_agent_id' => isset($run) ? intval($run->ai_agent_id) : 0,
                'user_id' => max(0, $userId),
                'channel' => in_array($channel, static::CHANNELS, true) ? $channel : static::CHANNEL_MCP,
                'client_name' => mb_substr(trim(strval($client)), 0, 100),
            ];
            if (count($rows) === 0) {
                $rows = ['' => ['rows' => 0, 'values' => 0]];
            }
            $first = true;
            foreach ($rows as $tableName => $counts) {
                $add = ['rows_sent' => $counts['rows'], 'values_sent' => $counts['values']];
                // the call itself once (on its first table)
                if ($first) {
                    $add += [
                        'calls' => 1,
                        'bytes_sent' => max(0, $bytes),
                        'input_tokens' => max(0, intval($tokens['input'] ?? 0)),
                        'output_tokens' => max(0, intval($tokens['output'] ?? 0)),
                        'masked' => $masked,
                        'flagged' => $flagged ? 1 : 0,
                    ];
                    $first = false;
                }
                static::add($base + ['table_name' => mb_substr(strval($tableName), 0, 100)], $add);
            }
            if (isset($run) && static::runColumns()) {
                $total = ['sent_rows' => 0, 'sent_values' => 0];
                foreach ($rows as $counts) {
                    $total['sent_rows'] += $counts['rows'];
                    $total['sent_values'] += $counts['values'];
                }
                DB::table('ai_agent_runs')->where('id', $run->id)->incrementEach([
                    'sent_rows' => $total['sent_rows'],
                    'sent_values' => $total['sent_values'],
                    'sent_bytes' => max(0, $bytes),
                ]);
            }
            static::purgeOnceADay();
        } catch (\Throwable $e) {
            \Log::warning('[AiSent] the counts of the data given to an AI were not kept: ' . get_class($e) . ' ' . $e->getMessage());
        }
    }

    /**
     * Add counts to the row of a key (made when missing).
     *
     * @param array<string, mixed> $key
     * @param array<string, int> $add
     */
    protected static function add(array $key, array $add): void
    {
        $update = [];
        foreach ($add as $name => $count) {
            if (in_array($name, static::COUNTS, true) && $count > 0) {
                $update[$name] = intval($count);
            }
        }
        if (count($update) === 0 && !array_key_exists('calls', $add)) {
            return;
        }
        $query = DB::table(static::TABLE)->where($key);
        if ($query->exists()) {
            if (count($update) > 0) {
                DB::table(static::TABLE)->where($key)->incrementEach($update, ['updated_at' => Carbon::now()]);
            }
            return;
        }
        $row = $key;
        foreach (static::COUNTS as $name) {
            $row[$name] = max(0, intval($add[$name] ?? 0));
        }
        $row['created_at'] = $row['updated_at'] = Carbon::now();
        try {
            DB::table(static::TABLE)->insert($row);
        } catch (\Illuminate\Database\QueryException $e) {
            // made at the same time by another call: add to it
            if (count($update) > 0) {
                DB::table(static::TABLE)->where($key)->incrementEach($update, ['updated_at' => Carbon::now()]);
            }
        }
    }

    protected static function runColumns(): bool
    {
        return static::$runColumns ??= AiAgentRun::tableExists() && Schema::hasColumn('ai_agent_runs', 'sent_bytes');
    }

    /**
     * Delete the days older than KEEP_DAYS, once a day.
     */
    protected static function purgeOnceADay(): void
    {
        try {
            if (!\Cache::add('exment_ai_usage_purged_' . Carbon::today()->format('Ymd'), 1, 86400)) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }
        DB::table(static::TABLE)->where('day', '<', Carbon::today()->subDays(static::KEEP_DAYS)->format('Y-m-d'))->delete();
    }

    /**
     * The counts of a day: of the site, of an AI worker, or of a person.
     *
     * @return array<string, int>
     */
    public static function totalOf(?Carbon $day = null, ?int $agentId = null, ?int $userId = null): array
    {
        $out = array_fill_keys(static::COUNTS, 0);
        if (!static::tableExists()) {
            return $out;
        }
        $query = DB::table(static::TABLE)->where('day', ($day ?? Carbon::today())->format('Y-m-d'));
        if (isset($agentId)) {
            $query->where('ai_agent_id', $agentId);
        }
        if (isset($userId)) {
            $query->where('user_id', $userId);
        }
        $row = $query->selectRaw(self::SUMS_SQL)->first();
        foreach (static::COUNTS as $name) {
            $out[$name] = intval($row->{$name} ?? 0);
        }
        return $out;
    }
}
