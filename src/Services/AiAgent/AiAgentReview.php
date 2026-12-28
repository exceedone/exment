<?php

namespace Exceedone\Exment\Services\AiAgent;

use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Features;

/**
 * What people see of the works of the AI workers (BYO AI, ISS03067): the box "the suggestion of
 * the AI" on the page of a data, and the list of the works for the system administrators and
 * Audit. The rows the AI referred to are checked with the permissions of who looks, every time
 * (a row they may not read is only "a data without permission"). People undo what the AI wrote
 * (AiAgentPlans::undo) or stop a work that waits.
 */
class AiAgentReview
{
    /** The works shown on the page of a data, the newest first. */
    public const BOX_RUNS = 5;

    /** The reason of a work a person stopped. */
    public const CANCELLED = 'cancelled';

    /** The longest text of a value shown. */
    public const VALUE_LENGTH = 1000;

    public static function enabled(): bool
    {
        return Features::enabled(Features::AI_AGENT) && AiAgentRun::tableExists();
    }

    /**
     * The works of a row, the newest first.
     *
     * @return \Illuminate\Support\Collection<int, AiAgentRun>
     */
    public static function runsOf(CustomValue $record, int $limit = self::BOX_RUNS)
    {
        if (!isset($record->id) || !static::enabled()) {
            return collect();
        }
        return AiAgentRun::query()
            ->where('table_name', strval($record->custom_table_name))
            ->where('record_id', intval($record->id))
            ->orderByDesc('id')->limit($limit)->get();
    }

    /**
     * A work as it is shown.
     *
     * @param CustomValue|null $record the row of the work (to know whether who looks may undo it)
     * @param bool $mask whether the values are masked (the list of the works: who looks may not read the row)
     * @return array<string, mixed>
     */
    public static function view(AiAgentRun $run, ?CustomValue $record, bool $mask): array
    {
        $plan = $run->planArray();
        $values = [];
        foreach ((array)($plan['values'] ?? []) as $value) {
            if (!is_array($value) || !isset($value['column'])) {
                continue;
            }
            $values[] = [
                'column' => strval($value['column']),
                'label' => strval($value['label'] ?? $value['column']),
                'before' => static::text($value['before'] ?? null, $mask),
                'after' => static::text($value['after'] ?? null, $mask),
            ];
        }
        $undo = is_array($plan['undo'] ?? null) ? $plan['undo'] : null;
        $view = [
            'id' => intval($run->id),
            'agent' => static::agentName($run),
            'status' => $run->status,
            'status_label' => strval(exmtrans('ai_agent.run.statuses.' . $run->status)),
            'reason' => $run->reason,
            'reason_html' => AiAgentRun::reasonHtml($run->reason),
            'mode' => strval(exmtrans('ai_agent.mode_options.' . (in_array($run->mode, AiAgentRun::MODES, true) ? $run->mode : AiAgentRun::MODE_SERVER))),
            'requested_by' => static::userName($run->requested_user_id),
            'acted_by' => static::userName($run->claimed_by),
            'client' => $run->client_name,
            // done with an AI app not in the list of the apps allowed (BYO AI)
            'client_flagged' => boolval($run->client_flagged),
            // how much was given to the AI (BYO AI)
            'sent' => ['rows' => intval($run->sent_rows), 'values' => intval($run->sent_values), 'kb' => round(intval($run->sent_bytes) / 1024, 1)],
            'created_at' => $run->created_at?->format('Y-m-d H:i'),
            'written_at' => $run->written_at?->format('Y-m-d H:i'),
            'undone_at' => $run->undone_at?->format('Y-m-d H:i'),
            'undo_skipped' => isset($undo) ? array_map('strval', (array)($undo['skipped'] ?? [])) : [],
            'values' => $values,
            'comment' => isset($plan['comment']) ? static::text($plan['comment'], $mask, 2000) : null,
            'summary' => isset($plan['summary']) ? static::text($plan['summary'], $mask, 2000) : null,
            'notes' => array_map(fn ($note) => static::text($note, $mask, 500), array_values((array)($plan['notes'] ?? []))),
            'references' => static::references((array)($plan['references'] ?? []), $mask),
            // the rows added under the row (stage 3), checked with the permissions of who looks
            'children' => static::children((array)($plan['children'] ?? []), $mask),
            'undo_kept' => isset($undo) ? array_map('strval', (array)($undo['kept'] ?? [])) : [],
            'can_undo' => false,
            'can_cancel' => false,
            'url' => null,
        ];
        if (isset($record)) {
            $view['url'] = admin_urls('data', $record->custom_table_name, $record->id);
            $editable = static::mayHandle($run, $record);
            $view['can_undo'] = $editable && $run->status === AiAgentRun::DONE && isset($run->written_at)
                && !isset($run->undone_at) && (count($values) > 0 || count($view['children']) > 0) && $record->enableEdit() === true;
            $view['can_cancel'] = $editable && in_array($run->status, [AiAgentRun::PENDING, AiAgentRun::RUNNING], true);
        }
        if ($mask) {
            // the counts of this masking are not of a work
            AiMasking::takeCounts();
        }
        return $view;
    }

    /**
     * Whether who looks may undo or stop the work of the row, whatever the state of the work: who may edit the row (or
     * acts on its step of a workflow) and, when the AI worker names who may undo or stop its work, only they (BYO AI).
     */
    public static function mayHandle(AiAgentRun $run, CustomValue $record): bool
    {
        $editable = $record->enableEdit() === true || AiAgentWorkflow::actorOfStep($record);
        $agent = isset($run->ai_agent_id) ? \Exceedone\Exment\Model\AiAgent::query()->find($run->ai_agent_id) : null;
        $user = \Exment::user();
        if ($agent instanceof \Exceedone\Exment\Model\AiAgent && (!$user instanceof LoginUser || !$agent->mayReview($user))) {
            return false;
        }
        return $editable;
    }

    /**
     * A view of a work without the values of the row (for who may see the works but not read the row): the
     * values before and after, the comment, the summary, the notes, the rows referred to and added.
     *
     * @param array<string, mixed> $view
     * @return array<string, mixed>
     */
    public static function withoutValues(array $view): array
    {
        $hidden = strval(exmtrans('ai_agent.run.values_hidden'));
        foreach ((array)$view['values'] as $i => $value) {
            $view['values'][$i]['before'] = $hidden;
            $view['values'][$i]['after'] = $hidden;
        }
        foreach (['comment', 'summary'] as $key) {
            if (isset($view[$key])) {
                $view[$key] = $hidden;
            }
        }
        $view['notes'] = [];
        $view['references'] = [];
        $view['children'] = [];
        $view['values_hidden'] = true;
        return $view;
    }

    /**
     * Stop a work that waits or runs: nothing is written, a person handles it.
     *
     * @throws AiPlanException
     */
    public static function cancel(AiAgentRun $run, LoginUser $by): void
    {
        if (!in_array($run->status, [AiAgentRun::PENDING, AiAgentRun::RUNNING], true)) {
            throw new AiPlanException(['The work is finished.'], 'finished');
        }
        $run->markFailed(static::CANCELLED, 'Stopped by user ' . intval($by->base_user_id) . '.');
    }

    /**
     * The rows referred to, checked with the permissions of who looks (their labels masked when asked).
     *
     * @param array<int, mixed> $references
     * @return array<int, array{label: string, url: string|null}>
     */
    public static function references(array $references, bool $mask = false): array
    {
        $out = [];
        foreach ($references as $reference) {
            if (!is_array($reference) || !isset($reference['table'], $reference['id'])) {
                continue;
            }
            $label = strval(exmtrans('ai_agent.run.no_permission'));
            $url = null;
            $table = CustomTable::getEloquent(strval($reference['table']));
            if (isset($table) && $table->enableAccess() === true) {
                /** @var CustomValue|null $row */
                $row = $table->getValueQuery()->where('id', intval($reference['id']))->first();
                if (isset($row) && $row->enableAccess() === true) {
                    $label = strval($table->table_view_name) . ' : ' . static::text(strval($row->getLabel()), $mask);
                    $url = admin_urls('data', $table->table_name, $row->id);
                }
            }
            $out[] = ['label' => $label, 'url' => $url];
        }
        return $out;
    }

    /**
     * The rows a work added under its row: the table, the values (masked when asked), whether still
     * a draft, the link; a row who looks may not read is only "a data without permission".
     *
     * @param array<int, mixed> $children
     * @return array<int, array{table: string, label: string, values: array<int, array{label: string, value: string}>, draft: bool, url: string|null}>
     */
    public static function children(array $children, bool $mask = false): array
    {
        $out = [];
        foreach ($children as $child) {
            if (!is_array($child) || !isset($child['table'])) {
                continue;
            }
            $table = CustomTable::getEloquent(strval($child['table']));
            $row = null;
            if (isset($child['id']) && isset($table) && $table->enableAccess() === true) {
                /** @var CustomValue|null $row */
                $row = $table->getValueQuery()->where('id', intval($child['id']))->first();
                if (isset($row) && $row->enableAccess() !== true) {
                    $row = null;
                }
            }
            $readable = isset($row) || (!isset($child['id']) && isset($table) && $table->enableAccess() === true);
            $values = [];
            if ($readable) {
                foreach ((array)($child['values'] ?? []) as $value) {
                    if (is_array($value) && isset($value['column'])) {
                        $values[] = ['label' => strval($value['label'] ?? $value['column']), 'value' => static::text($value['value'] ?? null, $mask)];
                    }
                }
            }
            $out[] = [
                'table' => $readable && isset($table) ? strval($table->table_view_name) : strval(exmtrans('ai_agent.run.no_permission')),
                'label' => isset($row) ? static::text(strval($row->getLabel()), $mask) : '',
                'values' => $values,
                'draft' => isset($row) && AiAgentChildren::isDraft($row),
                'url' => isset($row) ? admin_urls('data', strval($row->custom_table_name), $row->id) : null,
            ];
        }
        return $out;
    }

    /**
     * The text of a value (a list as one line), masked when asked.
     *
     * @param mixed $value
     */
    public static function text($value, bool $mask, int $length = self::VALUE_LENGTH): string
    {
        if (is_array($value)) {
            $value = implode(', ', array_map(fn ($v) => is_scalar($v) ? strval($v) : strval(json_encode($v, JSON_UNESCAPED_UNICODE)), $value));
        } elseif (is_bool($value)) {
            $value = $value ? '1' : '0';
        } elseif (!is_scalar($value)) {
            $value = '';
        }
        return $mask ? AiMasking::maskStart(strval($value), $length) : mb_substr(strval($value), 0, $length);
    }

    protected static function agentName(AiAgentRun $run): string
    {
        if (isset($run->ai_agent_id) && AiAgent::tableExists()) {
            $agent = AiAgent::query()->find($run->ai_agent_id);
            if ($agent instanceof AiAgent) {
                return strval($agent->name);
            }
        }
        return static::userName($run->agent_user_id) ?? strval(exmtrans('ai_agent.default_user_name'));
    }

    protected static function userName(?int $id): ?string
    {
        if (!isset($id)) {
            return null;
        }
        $name = getUserName(strval($id));
        return is_string($name) && $name !== '' ? $name : null;
    }
}
