<?php

namespace Exceedone\Exment\Services\AiAgent;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ValidateCalledType;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DataAccessLog;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\AiVia;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\LogManagement\DataAccessLogs;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use ExmentAdminCore\Admin\Auth\Database\OperationLog as OperationLogModel;

/**
 * The plan of a run of an AI agent (BYO AI, ISS03067): checked, kept in the run, written, undone.
 * The same for the AI of a person (MCP: the plan checked, shown to the person, written when the
 * person says yes) and for the AI the server calls.
 *
 * The check (check()):
 * - the columns are those the run may write (write_rules), of the types an AI writes, not "Not
 *   given to AI", not encrypted; the table is not "Hidden from AI"
 * - a value of a select column is one of its choices; every value is checked as the API checks it
 * - nothing masked is written back ("＊＊＊")
 * - one comment at most, when the run may write one, not longer than COMMENT_LENGTH
 * - the row did not change since the AI read it (updated_at)
 * - the user of the AI may edit the row
 *
 * The writing (write()): only the plan kept in the run, checked again; as the user of the AI, the
 * request marked "ai" (the change history and the operation log), the reads and writes of the data
 * marked "ai"; the values before are kept to undo it, the comment is linked to the run; who asked
 * stays on the run and in the operation log.
 */
class AiAgentPlans
{
    /** The longest comment. */
    public const COMMENT_LENGTH = 2000;

    /** The most values of a plan. */
    public const MAX_VALUES = 30;

    /** The column types an AI writes (texts, choices, numbers, dates; not references, files or HTML). */
    public const WRITABLE_TYPES = [
        ColumnType::TEXT, ColumnType::TEXTAREA, ColumnType::SELECT, ColumnType::SELECT_VALTEXT,
        ColumnType::YESNO, ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::DATE,
    ];

    /** The reason of a run whose plan was not written. */
    public const PLAN_INVALID = 'plan_invalid';

    /**
     * Check a plan of a run on its row, as the user of now (the user of the AI). The plan as it is
     * kept: the values (column, label, before, after), the comment, the summary, the notes, the
     * rows referred to, the updated_at of the row read.
     *
     * @param array<string, mixed> $proposal values (a list of {column, value}, or column => value), comment, summary, notes, references, updated_at
     * @return array<string, mixed>
     * @throws AiPlanException
     */
    public static function check(AiAgentRun $run, CustomValue $record, array $proposal): array
    {
        $table = $record->custom_table;
        $errors = [];
        if (!isset($table) || AiDataFilter::tableHidden($table)) {
            throw new AiPlanException(['The table is hidden from AI.']);
        }
        if (strval($run->table_name) !== strval($table->table_name) || intval($run->record_id) !== intval($record->id)) {
            throw new AiPlanException(['The plan is not of the row of the work.']);
        }
        if (in_array($run->status, [AiAgentRun::DONE, AiAgentRun::FAILED], true)) {
            throw new AiPlanException(['The work is finished.'], 'finished');
        }
        // a step that locks the data: its workers still edit the row, the AI worker among them (BYO AI)
        $editable = $record->enableEdit();
        if ($editable !== true && AiAgentWorkflow::actorOfStep($record)) {
            $editable = $record->enableEdit(false, true, false);
        }
        if ($editable !== true) {
            throw new AiPlanException(['The AI agent may not edit the row.'], 'no_permission');
        }
        $rules = $run->writeRules();

        // the row read is the row now (a person did not change it meanwhile)
        $readAt = $proposal['updated_at'] ?? null;
        $now = $record->updated_at?->format('Y-m-d H:i:s');
        if (!is_string($readAt) || $readAt === '') {
            $errors[] = 'updated_at: the updated_at of the row as it was read.';
        } elseif ($readAt !== $now) {
            throw new AiPlanException(['The row was changed after it was read: read it again.'], 'changed');
        }

        $values = static::valuesOf($proposal['values'] ?? []);
        if (!isset($values)) {
            $errors[] = 'values: a list of {column, value}, or an object of column => value.';
            $values = [];
        }
        if (count($values) > static::MAX_VALUES) {
            $errors[] = 'values: at most ' . static::MAX_VALUES . '.';
            $values = [];
        }
        $planned = [];
        $columns = [];
        foreach ($values as $name => $value) {
            $column = CustomColumn::getEloquent($name, $table);
            $error = static::columnError($column, $name, $rules['columns']);
            if (isset($error)) {
                $errors[] = $error;
                continue;
            }
            /** @var CustomColumn $column */
            if (static::hasMask($value)) {
                $errors[] = "values.$name: a masked value (" . AiMasking::MASK . ') is not written back.';
                continue;
            }
            if (in_array($column->column_type, [ColumnType::SELECT, ColumnType::SELECT_VALTEXT], true)) {
                $choices = array_map('strval', array_keys((array)$column->createSelectOptions()));
                foreach ((array)$value as $one) {
                    if ($one !== null && $one !== '' && !in_array(strval($one), $choices, true)) {
                        $errors[] = "values.$name: \"" . mb_substr(strval(is_scalar($one) ? $one : json_encode($one)), 0, 50) . '" is not one of its choices (' . implode(', ', $choices) . ').';
                        continue 2;
                    }
                }
            }
            $columns[$name] = $column;
            $planned[$name] = $value;
        }

        // one comment at most
        if (array_key_exists('comments', $proposal)) {
            $errors[] = 'comments: one comment at most, as "comment".';
        }
        $comment = $proposal['comment'] ?? null;
        $comment = is_string($comment) ? trim($comment) : (is_null($comment) ? '' : null);
        if (!isset($comment)) {
            $errors[] = 'comment: a text.';
            $comment = '';
        } elseif ($comment !== '') {
            if (!$rules['comment']) {
                $errors[] = 'comment: this work does not write a comment.';
            } elseif (!boolval($table->getOption('comment_flg') ?? true)) {
                $errors[] = 'comment: the table does not use comments.';
            } elseif (mb_strlen($comment) > static::COMMENT_LENGTH) {
                $errors[] = 'comment: at most ' . static::COMMENT_LENGTH . ' characters.';
            } elseif (static::hasMask($comment)) {
                $errors[] = 'comment: a masked value (' . AiMasking::MASK . ') is not written back.';
            }
        }
        if (count($planned) === 0 && $comment === '' && count($errors) === 0) {
            $errors[] = 'Nothing to write: give values or a comment.';
        }

        // as the API checks a row (only the errors of the columns written)
        if (count($planned) > 0) {
            $validator = $table->validateValue(['value' => $record->mergeValue($planned)], $record, [
                'systemColumn' => true,
                'column_name_prefix' => 'value.',
                'appendKeyName' => false,
                'asApi' => true,
                'calledType' => ValidateCalledType::API,
                'batch' => true,
            ]);
            if ($validator->fails()) {
                foreach ((array)$validator->getMessages() as $key => $messages) {
                    $name = preg_replace('/^value\./', '', strval($key));
                    if (array_key_exists(strval($name), $planned)) {
                        $errors[] = 'values.' . $name . ': ' . strval(is_array($messages) ? ($messages[0] ?? '') : $messages);
                    }
                }
            }
        }
        if (count($errors) > 0) {
            throw new AiPlanException($errors);
        }

        $current = is_array($record->value) ? $record->value : [];
        $plan = [
            'table' => strval($table->table_name),
            'id' => intval($record->id),
            'updated_at' => $now,
            'values' => [],
            'comment' => $comment === '' ? null : $comment,
            'summary' => is_string($proposal['summary'] ?? null) ? mb_substr(trim($proposal['summary']), 0, 2000) : null,
            'notes' => array_values(array_slice(array_map(fn ($n) => mb_substr(strval($n), 0, 500), array_filter((array)($proposal['notes'] ?? []), 'is_scalar')), 0, 20)),
            'references' => static::referencesOf($proposal['references'] ?? []),
        ];
        foreach ($planned as $name => $value) {
            $plan['values'][] = ['column' => $name, 'label' => strval($columns[$name]->column_view_name), 'before' => $current[$name] ?? null, 'after' => $value];
        }
        return $plan;
    }

    /**
     * The confirmation of a plan of a run for a person: the person says yes to this plan, and only
     * this plan of this run is written with it.
     *
     * @param array<string, mixed> $plan
     */
    public static function confirmationOf(AiAgentRun $run, array $plan, int $userId): string
    {
        return substr(hash_hmac('sha256', strval(json_encode(['ai_agent_run', intval($run->id), $plan, $userId], JSON_UNESCAPED_UNICODE)), 'exment-ai-agent|' . strval(config('app.key'))), 0, 32);
    }

    /**
     * Keep a plan checked in the run (with the confirmation of the person, MCP). A plan kept before
     * is replaced: its confirmation is not used any more.
     *
     * @param array<string, mixed> $plan
     */
    public static function keep(AiAgentRun $run, array $plan, ?int $userId = null): ?string
    {
        $run->plan = strval(json_encode($plan, JSON_UNESCAPED_UNICODE));
        $run->confirmation = isset($userId) ? static::confirmationOf($run, $plan, $userId) : null;
        $run->save();
        return $run->confirmation;
    }

    /**
     * Write the plan kept in the run, checked again on the row now, as the user of the AI. The run
     * is done; nothing is written when the check fails (AiPlanException).
     *
     * @param array<string, mixed> $usage what the AI used (the server), kept on the run
     * @return array{written: array<int, string>, comment_id: int|null}
     * @throws AiPlanException
     */
    public static function write(AiAgentRun $run, LoginUser $agent, array $usage = []): array
    {
        $plan = $run->planArray();
        if (!isset($plan['values']) || !is_array($plan['values'])) {
            throw new AiPlanException(['No plan is kept for the work.']);
        }
        $written = null;
        $result = AiAgentRunner::actingAs($agent, function () use ($run, $agent, $plan, $usage, &$written) {
            $record = AiAgentRunner::record($run);
            if (!isset($record)) {
                throw new AiPlanException(['No such row, or the AI agent may not read it.'], 'no_permission');
            }
            $values = [];
            foreach ($plan['values'] as $value) {
                if (is_array($value) && isset($value['column'])) {
                    $values[strval($value['column'])] = $value['after'] ?? null;
                }
            }
            // the plan kept, checked again on the row now
            $checked = static::check($run, $record, [
                'values' => $values,
                'comment' => $plan['comment'] ?? null,
                'summary' => $plan['summary'] ?? null,
                'notes' => $plan['notes'] ?? [],
                'references' => $plan['references'] ?? [],
                'updated_at' => $plan['updated_at'] ?? null,
            ]);

            $current = is_array($record->value) ? $record->value : [];
            $before = [];
            foreach (array_keys($values) as $name) {
                $before[$name] = $current[$name] ?? null;
            }
            $commentId = null;
            static::asAi(function () use ($record, $values, $checked, &$commentId) {
                \DB::transaction(function () use ($record, $values, $checked, &$commentId) {
                    if (count($values) > 0) {
                        $record->setValue($values);
                        $record->saveOrFail();
                    }
                    if (isset($checked['comment'])) {
                        $comment = $record->addComment($checked['comment']);
                        $commentId = intval($comment->id);
                    }
                });
            });

            $fresh = AiAgentRun::query()->find($run->id) ?? $run;
            $fresh->before_values = strval(json_encode($before, JSON_UNESCAPED_UNICODE));
            $fresh->comment_id = $commentId;
            $fresh->written_at = Carbon::now();
            $references = array_merge([['table_name' => strval($fresh->table_name), 'id' => intval($fresh->record_id)]], array_map(
                fn ($r) => ['table_name' => $r['table'], 'id' => $r['id']],
                $checked['references']
            ));
            $fresh->markDone($checked, $references, $usage);
            static::log($fresh, $agent, array_keys($values), $commentId);
            $written = [$record, $fresh];
            return ['written' => array_map('strval', array_keys($values)), 'comment_id' => $commentId];
        });
        if (isset($written)) {
            static::tellWritten($written[0], $written[1], $result['written'], $result['comment_id']);
        }
        return $result;
    }

    /**
     * After the AI wrote: the event of Laravel (AiAgentWritten) and the event plugins of the table
     * with the trigger "After the AI wrote". As the user of the request (the person whose AI did
     * the work, or the queue); what they do fails alone (the writing is done).
     *
     * @param array<int, string> $columns
     */
    protected static function tellWritten(CustomValue $record, AiAgentRun $run, array $columns, ?int $commentId): void
    {
        try {
            event(new \Exceedone\Exment\Events\AiAgentWritten($record, $run, $columns, $commentId));
        } catch (\Throwable $e) {
            \Log::warning('[AiAgentPlans] a listener of the writing of run ' . $run->id . ': ' . get_class($e) . ' ' . $e->getMessage());
        }
        try {
            \Exceedone\Exment\Model\Plugin::pluginExecuteEvent(\Exceedone\Exment\Enums\PluginEventTrigger::AI_AGENT_WRITTEN, $record->custom_table, [
                'custom_table' => $record->custom_table,
                'custom_value' => $record,
                'ai_agent_run' => $run,
            ]);
        } catch (\Throwable $e) {
            \Log::warning('[AiAgentPlans] a plugin after the writing of run ' . $run->id . ': ' . get_class($e) . ' ' . $e->getMessage());
        }
    }

    /**
     * Undo the writing of a run: each column back to its value before, when it still has the value
     * the AI wrote (a column a person changed since is left, and said so). As the person.
     *
     * @return array{restored: array<int, string>, skipped: array<int, string>}
     * @throws AiPlanException
     */
    public static function undo(AiAgentRun $run, LoginUser $by): array
    {
        if ($run->status !== AiAgentRun::DONE || !isset($run->written_at)) {
            throw new AiPlanException(['Nothing was written by the work.']);
        }
        if (isset($run->undone_at)) {
            throw new AiPlanException(['The work was undone already.'], 'undone');
        }
        $plan = $run->planArray();
        $after = [];
        foreach ((array)($plan['values'] ?? []) as $value) {
            if (is_array($value) && isset($value['column'])) {
                $after[strval($value['column'])] = $value['after'] ?? null;
            }
        }
        return AiAgentRunner::actingAs($by, function () use ($run, $after, $by) {
            $record = AiAgentRunner::record($run);
            if (!isset($record) || $record->enableEdit() !== true) {
                throw new AiPlanException(['No such row, or no permission to edit it.'], 'no_permission');
            }
            $current = is_array($record->value) ? $record->value : [];
            $restore = [];
            $skipped = [];
            foreach ($run->beforeValues() as $name => $before) {
                if (static::same($current[$name] ?? null, $after[$name] ?? null)) {
                    $restore[$name] = $before;
                } else {
                    $skipped[] = strval($name);
                }
            }
            if (count($restore) > 0) {
                foreach ($restore as $name => $value) {
                    // an empty value before is set as empty (forgetting the key leaves the value
                    // of the AI: the saving keeps the values not given)
                    $record->setValue($name, $value);
                }
                $record->saveOrFail();
            }
            $plan = $run->planArray();
            $plan['undo'] = ['by' => intval($by->base_user_id), 'at' => Carbon::now()->format('Y-m-d H:i:s'), 'restored' => array_keys($restore), 'skipped' => $skipped];
            $run->plan = strval(json_encode($plan, JSON_UNESCAPED_UNICODE));
            $run->undone_at = Carbon::now();
            $run->save();
            return ['restored' => array_map('strval', array_keys($restore)), 'skipped' => $skipped];
        });
    }

    /**
     * What is wrong with writing a column, or null.
     *
     * @param array<int, string> $allowed
     */
    protected static function columnError(?CustomColumn $column, string $name, array $allowed): ?string
    {
        if (!isset($column) || AiDataFilter::columnExcluded($column)) {
            return "values.$name: the table has no such column.";
        }
        if (EncryptedColumns::isEncrypted($column)) {
            return "values.$name: an encrypted column is not written by an AI.";
        }
        if (!in_array($name, $allowed, true)) {
            return "values.$name: not one of the columns this work may write (" . implode(', ', $allowed) . ').';
        }
        if (!in_array($column->column_type, static::WRITABLE_TYPES, true)) {
            return "values.$name: a column of the type \"{$column->column_type}\" is not written by an AI.";
        }
        return null;
    }

    /**
     * The values of a proposal as column => value (null: not of the form).
     *
     * @param mixed $values
     * @return array<string, mixed>|null
     */
    protected static function valuesOf($values): ?array
    {
        if (!is_array($values)) {
            return null;
        }
        if (count($values) === 0 || !array_is_list($values)) {
            $out = [];
            foreach ($values as $name => $value) {
                $out[strval($name)] = $value;
            }
            return $out;
        }
        $out = [];
        foreach ($values as $item) {
            if (!is_array($item) || !is_string($item['column'] ?? null)) {
                return null;
            }
            $out[$item['column']] = $item['value'] ?? null;
        }
        return $out;
    }

    /**
     * The rows referred to, as table and id (the rows are checked with the permissions of who
     * looks, every time they are shown).
     *
     * @param mixed $references
     * @return array<int, array{table: string, id: int}>
     */
    protected static function referencesOf($references): array
    {
        $out = [];
        foreach (array_slice(is_array($references) ? $references : [], 0, 20) as $reference) {
            if (is_array($reference) && is_string($reference['table'] ?? null) && is_numeric($reference['id'] ?? null)) {
                $out[] = ['table' => mb_substr($reference['table'], 0, 100), 'id' => intval($reference['id'])];
            }
        }
        return array_values(array_unique($out, SORT_REGULAR));
    }

    /**
     * @param mixed $value
     */
    protected static function hasMask($value): bool
    {
        if (is_string($value)) {
            return str_contains($value, AiMasking::MASK);
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (static::hasMask($item)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param mixed $a
     * @param mixed $b
     */
    protected static function same($a, $b): bool
    {
        $norm = fn ($v) => is_array($v) ? array_map('strval', $v) : (is_null($v) || $v === '' ? null : strval($v));
        return $norm($a) === $norm($b);
    }

    /**
     * Run as done through an AI: the change history, the operation log and the reads and writes of
     * the data marked "ai" (the request as before afterwards).
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    public static function asAi(\Closure $call)
    {
        $request = app()->bound('request') ? request() : null;
        $before = isset($request) ? $request->attributes->get(AiVia::ATTRIBUTE) : null;
        AiVia::mark($request, AiVia::AI);
        try {
            return DataAccessLogs::from(DataAccessLog::VIA_AI, $call);
        } finally {
            if (isset($request)) {
                if (isset($before)) {
                    $request->attributes->set(AiVia::ATTRIBUTE, $before);
                } else {
                    $request->attributes->remove(AiVia::ATTRIBUTE);
                }
            }
        }
    }

    /**
     * The line of the operation log: the user of the AI wrote, for whom (never the values).
     *
     * @param array<int, string> $columns
     */
    protected static function log(AiAgentRun $run, LoginUser $agent, array $columns, ?int $commentId): void
    {
        try {
            $row = [
                'user_id' => $agent->id,
                'path' => 'ai_agent/runs/' . $run->id . '/write',
                'method' => 'AI',
                'ip' => LogPrivacy::ip(app()->bound('request') ? request()->ip() : null) ?? '127.0.0.1',
                'input' => strval(json_encode([
                    'run' => intval($run->id),
                    'table' => $run->table_name,
                    'id' => $run->record_id,
                    'columns' => $columns,
                    'comment' => $commentId,
                    'requested_user_id' => $run->requested_user_id,
                    // the person whose AI did the work (MCP)
                    'acted_by' => $run->claimed_by,
                    'mode' => $run->mode,
                ], JSON_UNESCAPED_UNICODE)),
            ];
            if (AiVia::tableHasColumn((new OperationLogModel())->getTable())) {
                $row[AiVia::COLUMN] = AiVia::AI;
            }
            LogWriter::insert(OperationLogModel::class, $row);
        } catch (\Throwable $e) {
            \Log::warning('[AiAgentPlans] the operation log of run ' . $run->id . ' was not written: ' . get_class($e));
        }
    }
}
