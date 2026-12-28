<?php

namespace Exceedone\Exment\Model;

use Carbon\Carbon;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Encryption\Secrets;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * The record of a run of an AI agent (ISS03067).
 *
 * Kept always: what asked for it, the row, who asked, the user of the AI, the state and why it
 * failed, the plan (the columns written, from what to what), the rows the AI read (table and id
 * only, no text of them), the model, the tokens, the cost, the time. The text sent to the AI and
 * its answer only with config exment.ai_agent.keep_full_text (off by default), encrypted, emptied
 * after keep_full_text_days (purgeFullText()).
 *
 * @property int $id
 * @property int|null $ai_agent_id
 * @property string $source
 * @property string|null $source_name
 * @property int|null $workflow_action_id
 * @property int|null $workflow_value_id
 * @property string|null $table_name
 * @property int|null $record_id
 * @property int|null $requested_user_id
 * @property int|null $agent_user_id
 * @property string $status
 * @property string|null $reason
 * @property string|null $error
 * @property string|null $instruction
 * @property string|null $plan
 * @property string|null $referenced_rows
 * @property string|null $provider
 * @property string|null $model
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_tokens
 * @property int $cache_write_tokens
 * @property int $tool_calls
 * @property float|null $cost
 * @property string|null $request_ids
 * @property string|null $masked
 * @property string|null $mode
 * @property string|null $write_rules
 * @property int|null $claimed_by
 * @property \Carbon\Carbon|null $claimed_until
 * @property string|null $confirmation
 * @property string|null $client_name
 * @property bool $client_flagged
 * @property int $sent_rows
 * @property int $sent_values
 * @property int $sent_bytes
 * @property string|null $before_values
 * @property int|null $comment_id
 * @property \Carbon\Carbon|null $written_at
 * @property \Carbon\Carbon|null $undone_at
 * @property int|null $duration_ms
 * @property string|null $prompt_text
 * @property string|null $answer_text
 * @property \Carbon\Carbon|null $started_at
 * @property \Carbon\Carbon|null $finished_at
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class AiAgentRun extends Model
{
    /** Waiting in the queue. */
    public const PENDING = 'pending';
    /** The AI works on it. */
    public const RUNNING = 'running';
    /** Done: the plan was checked and written. */
    public const DONE = 'done';
    /** Given back to a person: nothing was written (reason says why). */
    public const FAILED = 'failed';
    public const STATUSES = [self::PENDING, self::RUNNING, self::DONE, self::FAILED];

    /** What asked for the run. */
    public const SOURCE_WORKFLOW = 'workflow';
    public const SOURCE_PLUGIN = 'plugin';
    public const SOURCE_BUTTON = 'button';
    public const SOURCES = [self::SOURCE_WORKFLOW, self::SOURCE_PLUGIN, self::SOURCE_BUTTON];

    /** How a run is done: the AI of a person takes it (MCP), or Exment calls the AI (server). */
    public const MODE_MCP = 'mcp';
    public const MODE_SERVER = 'server';
    public const MODES = [self::MODE_MCP, self::MODE_SERVER];

    /** The longest error kept (no secret is ever in it). */
    public const ERROR_LENGTH = 1000;

    protected $table = 'ai_agent_runs';

    protected $guarded = ['id'];

    protected $casts = [
        'id' => 'integer',
        'ai_agent_id' => 'integer',
        'workflow_action_id' => 'integer',
        'workflow_value_id' => 'integer',
        'record_id' => 'integer',
        'requested_user_id' => 'integer',
        'agent_user_id' => 'integer',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'cache_read_tokens' => 'integer',
        'cache_write_tokens' => 'integer',
        'tool_calls' => 'integer',
        'cost' => 'float',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'claimed_by' => 'integer',
        'claimed_until' => 'datetime',
        'comment_id' => 'integer',
        'written_at' => 'datetime',
        'undone_at' => 'datetime',
        'client_flagged' => 'boolean',
        'sent_rows' => 'integer',
        'sent_values' => 'integer',
        'sent_bytes' => 'integer',
    ];

    /** @var bool|null whether the table is there (asked once a process) */
    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        return static::$tableExists ??= Schema::hasTable('ai_agent_runs');
    }

    /**
     * A new run, waiting.
     *
     * @param array<string, mixed> $values source, source_name, ai_agent_id, workflow_action_id, workflow_value_id, table_name, record_id, requested_user_id, agent_user_id, instruction
     */
    public static function start(array $values): self
    {
        $source = strval($values['source'] ?? '');
        if (!in_array($source, static::SOURCES, true)) {
            throw new \InvalidArgumentException('The source of a run of an AI agent: ' . implode(', ', static::SOURCES));
        }
        $allowed = ['ai_agent_id', 'source_name', 'workflow_action_id', 'workflow_value_id', 'table_name', 'record_id',
            'requested_user_id', 'agent_user_id', 'instruction', 'mode'];
        $row = array_intersect_key($values, array_flip($allowed));
        if (isset($row['mode']) && !in_array($row['mode'], static::MODES, true)) {
            throw new \InvalidArgumentException('The mode of a run of an AI agent: ' . implode(', ', static::MODES));
        }
        // what it may write: the columns and whether a comment
        if (array_key_exists('write_rules', $values) && is_array($values['write_rules'])) {
            $row['write_rules'] = strval(json_encode(static::rulesOf($values['write_rules']), JSON_UNESCAPED_UNICODE));
        }
        return static::query()->create(array_merge($row, ['source' => $source, 'status' => static::PENDING]));
    }

    /**
     * The AI starts working on it.
     */
    public function markRunning(): void
    {
        $this->status = static::RUNNING;
        $this->started_at = Carbon::now();
        $this->save();
    }

    /**
     * Done: what was written (the plan) and the rows read.
     *
     * @param array<string, mixed> $plan
     * @param array<int, mixed> $referencedRows each: table_name and id (anything else is not kept)
     * @param array<string, mixed> $usage the tokens (input_tokens, output_tokens, cache_read_tokens, cache_write_tokens) + provider, model, tool_calls, cost, request_ids
     */
    public function markDone(array $plan, array $referencedRows = [], array $usage = []): void
    {
        $this->plan = strval(json_encode($plan, JSON_UNESCAPED_UNICODE));
        $this->referenced_rows = strval(json_encode(static::rowsOf($referencedRows)));
        $this->fillUsage($usage);
        $this->finish(static::DONE);
    }

    /**
     * The reason of a run as words in the language of the page (the code when there are none):
     * "limit_<what>" names the limit.
     */
    public static function reasonText(?string $reason): ?string
    {
        if (!isset($reason) || $reason === '') {
            return null;
        }
        if (preg_match('/\Alimit_([a-z_]+)\z/', $reason, $m) === 1) {
            return strval(exmtrans('ai_agent.run.reasons.limit', ['limit' => $m[1]]));
        }
        if (preg_match('/\A[a-z_]+\z/', $reason) === 1 && \Lang::has('exment::exment.ai_agent.run.reasons.' . $reason)) {
            return strval(exmtrans('ai_agent.run.reasons.' . $reason));
        }
        return $reason;
    }

    /**
     * The reason as HTML: the words, and the code in small text (escaped).
     */
    public static function reasonHtml(?string $reason): string
    {
        $text = static::reasonText($reason);
        if (!isset($text)) {
            return '';
        }
        $code = strval($reason);
        return '<span title="' . e($code) . '">' . e($text) . '</span>'
            . ($text !== $code ? ' <small class="text-muted">(' . e($code) . ')</small>' : '');
    }

    /**
     * Given back to a person: nothing was written.
     *
     * @param array<string, mixed> $usage what the AI used before (also a failed run costs)
     */
    public function markFailed(string $reason, ?string $error = null, array $usage = []): void
    {
        $this->reason = mb_substr($reason, 0, 40);
        $this->error = isset($error) ? mb_substr($error, 0, static::ERROR_LENGTH) : null;
        $this->fillUsage($usage);
        $this->finish(static::FAILED);
    }

    /**
     * Keep the text sent to the AI and its answer (only when the settings keep them), encrypted.
     */
    public function keepFullText(string $prompt, string $answer): void
    {
        if (!boolval(config('exment.ai_agent.keep_full_text', false))) {
            return;
        }
        $this->prompt_text = Secrets::encrypt($prompt);
        $this->answer_text = Secrets::encrypt($answer);
        $this->save();
    }

    /**
     * The text sent and the answer, decrypted (null: not kept).
     *
     * @return array{prompt: string|null, answer: string|null}
     */
    public function fullText(): array
    {
        return ['prompt' => Secrets::decrypt($this->prompt_text), 'answer' => Secrets::decrypt($this->answer_text)];
    }

    /**
     * The plan as it was written.
     *
     * @return array<string, mixed>
     */
    public function planArray(): array
    {
        $plan = json_decode(strval($this->plan), true);
        return is_array($plan) ? $plan : [];
    }

    /**
     * What the run may write: the columns (names), whether one comment, and the child tables it
     * may add rows to under the row of the work (table name => the columns of those rows). Only in the
     * tables an AI may write now (AiDataFilter::tableWritable()).
     *
     * @return array{columns: array<int, string>, comment: bool, children: array<string, array<int, string>>}
     */
    public function writeRules(): array
    {
        return static::writableRules(strval($this->table_name), $this->askedRules());
    }

    /**
     * Whether the run was to write, and no table of it may be written by an AI now.
     */
    public function isReadOnly(): bool
    {
        return static::readOnlyRules(strval($this->table_name), $this->askedRules());
    }

    /**
     * The rules it was asked with.
     *
     * @return array{columns: array<int, string>, comment: bool, children: array<string, array<int, string>>}
     */
    protected function askedRules(): array
    {
        $rules = json_decode(strval($this->write_rules), true);
        return static::rulesOf(is_array($rules) ? $rules : []);
    }

    /**
     * Rules without what is of a table an AI may not write.
     *
     * @param array{columns: array<int, string>, comment: bool, children: array<string, array<int, string>>} $rules
     * @return array{columns: array<int, string>, comment: bool, children: array<string, array<int, string>>}
     */
    protected static function writableRules(string $tableName, array $rules): array
    {
        if (!AiDataFilter::tableWritable(CustomTable::getEloquent($tableName))) {
            $rules['columns'] = [];
            $rules['comment'] = false;
        }
        $rules['children'] = array_filter($rules['children'], fn ($childName) => AiDataFilter::tableWritable(CustomTable::getEloquent(strval($childName))), ARRAY_FILTER_USE_KEY);
        return $rules;
    }

    /**
     * Whether rules write something, and nothing of it is in a table an AI may write.
     *
     * @param array<mixed> $rules
     */
    public static function readOnlyRules(string $tableName, array $rules): bool
    {
        $rules = static::rulesOf($rules);
        $none = ['columns' => [], 'comment' => false, 'children' => []];
        return $rules !== $none && static::writableRules($tableName, $rules) === $none;
    }

    /**
     * @param array<mixed> $rules
     * @return array{columns: array<int, string>, comment: bool, children: array<string, array<int, string>>}
     */
    public static function rulesOf(array $rules): array
    {
        $columns = [];
        foreach ((array)($rules['columns'] ?? []) as $column) {
            if (is_string($column) && $column !== '') {
                $columns[] = $column;
            }
        }
        $children = [];
        foreach ((array)($rules['children'] ?? []) as $tableName => $childColumns) {
            if (!is_string($tableName) || $tableName === '') {
                continue;
            }
            $names = array_values(array_unique(array_filter((array)$childColumns, fn ($name) => is_string($name) && $name !== '')));
            if (count($names) > 0) {
                $children[$tableName] = $names;
            }
        }
        return ['columns' => array_values(array_unique($columns)), 'comment' => boolval($rules['comment'] ?? false), 'children' => $children];
    }

    /** @var bool|null whether the column client_flagged is there */
    protected static ?bool $flagColumn = null;

    public static function hasFlagColumn(): bool
    {
        return static::$flagColumn ??= static::tableExists() && Schema::hasColumn('ai_agent_runs', 'client_flagged');
    }

    /** How long a person's AI keeps the work it took (minutes). */
    public const CLAIM_MINUTES = 30;

    /** The most rows kept as read by a run. */
    public const MAX_READ_ROWS = 200;

    /**
     * Whether a person took the run and still has it.
     */
    public function claimedBy(int $userId): bool
    {
        return intval($this->claimed_by) === $userId && isset($this->claimed_until) && $this->claimed_until->isFuture();
    }

    /**
     * Whether a person may take the run: nobody has it, or they have it, or the time is over.
     */
    public function claimableBy(int $userId): bool
    {
        return !isset($this->claimed_by) || intval($this->claimed_by) === $userId || !isset($this->claimed_until) || !$this->claimed_until->isFuture();
    }

    /**
     * Take the run for a person (the time starts again).
     */
    public function claim(int $userId, ?string $clientName = null): void
    {
        $this->claimed_by = $userId;
        $this->claimed_until = Carbon::now()->addMinutes(static::CLAIM_MINUTES);
        if (isset($clientName) && $clientName !== '') {
            $this->client_name = mb_substr($clientName, 0, 100);
        }
        // an app not in the list of the apps allowed, let work and flagged (BYO AI)
        if (\Exceedone\Exment\Services\Ai\AiGuard::clientFlagged($clientName) && static::hasFlagColumn()) {
            $this->client_flagged = true;
        }
        $this->save();
    }

    /**
     * Keep the rows read for the run (table and id only).
     *
     * @param array<int, array{table_name: string, id: int|string}> $rows
     */
    public function addRead(array $rows): void
    {
        if (count($rows) === 0) {
            return;
        }
        $kept = array_slice(static::rowsOf(array_merge($this->referencedRows(), $rows)), 0, static::MAX_READ_ROWS);
        $this->referenced_rows = strval(json_encode($kept));
        $this->save();
    }

    /**
     * Whether the run read a row (or it is its own row).
     */
    public function hasRead(string $tableName, int $id): bool
    {
        if ($tableName === strval($this->table_name) && $id === intval($this->record_id)) {
            return true;
        }
        foreach ($this->referencedRows() as $row) {
            if ($row['table_name'] === $tableName && intval($row['id']) === $id) {
                return true;
            }
        }
        return false;
    }

    /**
     * Add what was masked for the run (by pattern, never the text).
     *
     * @param array<string, int> $counts
     */
    public function addMasked(array $counts): void
    {
        if (count($counts) === 0) {
            return;
        }
        $all = [];
        foreach (explode(',', strval($this->masked)) as $part) {
            $pair = explode(':', $part, 2);
            if (count($pair) === 2 && $pair[0] !== '') {
                $all[$pair[0]] = intval($pair[1]);
            }
        }
        foreach ($counts as $name => $count) {
            $all[strval($name)] = ($all[strval($name)] ?? 0) + intval($count);
        }
        ksort($all);
        $this->masked = \Exceedone\Exment\Services\Ai\AiMasking::countsText($all);
        $this->save();
    }

    /**
     * The values before the writing, by column (to undo it).
     *
     * @return array<string, mixed>
     */
    public function beforeValues(): array
    {
        $values = json_decode(strval($this->before_values), true);
        return is_array($values) ? $values : [];
    }

    /**
     * The rows the AI read (to be shown with the permissions of who looks, every time).
     *
     * @return array<int, array{table_name: string, id: int|string}>
     */
    public function referencedRows(): array
    {
        $rows = json_decode(strval($this->referenced_rows), true);
        return is_array($rows) ? static::rowsOf($rows) : [];
    }

    /**
     * Whether a run of the row is waiting or running (one AI at a time on a row).
     */
    public static function busy(string $tableName, int $recordId): bool
    {
        return static::query()->where('table_name', $tableName)->where('record_id', $recordId)
            ->whereIn('status', [static::PENDING, static::RUNNING])->exists();
    }

    /**
     * The cost of the runs of this month (US dollars), for the monthly limit of the site.
     */
    public static function costThisMonth(?Carbon $now = null): float
    {
        $start = ($now ?? Carbon::now())->copy()->startOfMonth();
        return round(floatval(static::query()->where('created_at', '>=', $start)->sum('cost')), 6);
    }

    /**
     * Empty the text kept of the runs older than the days of the settings; returns how many.
     */
    public static function purgeFullText(?Carbon $now = null): int
    {
        $days = max(1, intval(config('exment.ai_agent.keep_full_text_days', 30)));
        $before = ($now ?? Carbon::now())->copy()->subDays($days);
        return static::query()->where('created_at', '<', $before)
            ->where(function ($query) {
                $query->whereNotNull('prompt_text')->orWhereNotNull('answer_text');
            })
            ->update(['prompt_text' => null, 'answer_text' => null]);
    }

    /**
     * @param array<string, mixed> $usage
     */
    protected function fillUsage(array $usage): void
    {
        foreach (['input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'tool_calls'] as $key) {
            if (array_key_exists($key, $usage)) {
                $this->{$key} = max(0, intval($usage[$key]));
            }
        }
        foreach (['provider', 'model'] as $key) {
            if (isset($usage[$key])) {
                $this->{$key} = mb_substr(strval($usage[$key]), 0, $key === 'model' ? 100 : 40);
            }
        }
        if (array_key_exists('cost', $usage)) {
            $this->cost = is_null($usage['cost']) ? null : floatval($usage['cost']);
        }
        // what was masked in the text given to the AI, by pattern (never the text: AiMasking)
        if (array_key_exists('masked', $usage)) {
            $this->masked = is_array($usage['masked']) ? \Exceedone\Exment\Services\Ai\AiMasking::countsText($usage['masked']) : null;
        }
        if (isset($usage['request_ids'])) {
            $this->request_ids = strval(json_encode(array_values(array_map('strval', (array)$usage['request_ids']))));
        }
    }

    protected function finish(string $status): void
    {
        $now = Carbon::now();
        $this->status = $status;
        $this->finished_at = $now;
        if (isset($this->started_at)) {
            $this->duration_ms = max(0, intval($this->started_at->diffInMilliseconds($now, true)));
        }
        $this->save();
    }

    /**
     * The rows as they are kept: the name of the table and the id, nothing else.
     *
     * @param array<int, mixed> $rows
     * @return array<int, array{table_name: string, id: int|string}>
     */
    protected static function rowsOf(array $rows): array
    {
        $kept = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['table_name'], $row['id'])) {
                continue;
            }
            $id = $row['id'];
            $kept[] = ['table_name' => strval($row['table_name']), 'id' => is_int($id) ? $id : strval($id)];
        }
        return array_values(array_unique($kept, SORT_REGULAR));
    }
}
