<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\AccountGate;
use Illuminate\Support\Facades\Auth;

/**
 * Runs a flow (ISS00165): its actions in order, as the person who made it.
 *
 * - The person who made the flow must still be there, allowed to log in (not suspended, not a
 *   guest kept out) and a system administrator (only they make flows). Else the flow is not run:
 *   the result says why (skipped), nothing is done.
 * - Each action is done as that person, and Exment checks each time that the person may do it
 *   (the scope of the data, the permission of the table, a workflow that locks the record): a
 *   flow never does what its maker could not do by hand. A permission lost stops the action.
 * - RunLimits keeps flows from calling each other without end.
 * - A test run (dryRun) says what each action would do and does nothing: no record is written,
 *   nothing is sent outside.
 * - The result keeps no value of the records (personal data): what was done, not with what. The
 *   values are shown only in a test run, to the administrator who asked for it.
 */
class FlowRunner
{
    /**
     * @param array<string, mixed> $flow FlowDefinition
     * @param array<string, array{url: string, secret?: string|null}> $destinations the webhook destinations of the site
     * @return array{status: string, reason: string, dry_run: bool, actions: array<int, array<string, mixed>>, left_out: array<int, string>}
     */
    public static function run(array $flow, string $flowKey, int|string|null $creatorId, RunContext $context, array $destinations = [], bool $dryRun = false): array
    {
        $result = ['status' => 'success', 'reason' => '', 'dry_run' => $dryRun, 'actions' => [], 'left_out' => []];
        if (count(FlowDefinition::errors($flow)) > 0) {
            return ['status' => 'invalid', 'reason' => 'definition'] + $result;
        }
        $creator = static::creator($creatorId, $reason);
        if ($creator === null) {
            return ['status' => 'skipped', 'reason' => $reason] + $result;
        }
        $limit = RunLimits::begin($flowKey, $context->record !== null ? $context->record->custom_table->table_name . ':' . $context->record->id : null);
        if ($limit !== null) {
            return ['status' => 'skipped', 'reason' => $limit] + $result;
        }

        $guard = Auth::guard('admin');
        $before = $guard->user();
        $guard->setUser($creator);
        System::clearRequestSession();
        try {
            foreach (array_values($flow['actions']) as $i => $action) {
                $index = $i + 1;
                $left = [];
                try {
                    $done = static::action($action, $context, $destinations, $dryRun, $left);
                } catch (\Throwable $ex) {
                    // rolled back by the database: the record is gone too
                    \Exceedone\Exment\Exceptions\TransactionRolledBackException::throwIfRolledBack();
                    $done = ['status' => 'failed', 'error' => 'exception'];
                    \Log::warning('[Exment] automation ' . $flowKey . ' action ' . $index . ': ' . $ex->getMessage());
                }
                $done = ['index' => $index, 'type' => $action['type']] + $done;
                $result['actions'][] = $done;
                $result['left_out'] = array_values(array_unique(array_merge($result['left_out'], $left)));
                if ($done['status'] === 'failed') {
                    if (($action['on_error'] ?? 'stop') === 'continue') {
                        continue;
                    }
                    $result['status'] = 'failed';
                    $result['reason'] = 'action';
                    break;
                }
                $context->add($index, $done['gives'] ?? []);
            }
        } finally {
            if ($before !== null) {
                $guard->setUser($before);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
            System::clearRequestSession();
            RunLimits::end();
        }
        if ($result['status'] === 'success' && count(array_filter($result['actions'], fn ($a) => $a['status'] === 'failed')) > 0) {
            $result['reason'] = 'some_actions';
        }

        return $result;
    }

    /**
     * The person a flow runs as, or null with the reason: creator_missing, creator_disabled,
     * creator_not_admin.
     */
    public static function creator(int|string|null $creatorId, ?string &$reason = null): ?LoginUser
    {
        $login = is_numeric($creatorId) ? LoginUser::find(intval($creatorId)) : null;
        if ($login === null || $login->base_user === null) {
            $reason = 'creator_missing';
            return null;
        }
        if (!AccountGate::mayEnter($login)) {
            $reason = 'creator_disabled';
            return null;
        }
        if (!$login->isAdministrator()) {
            $reason = 'creator_not_admin';
            return null;
        }
        $reason = '';
        return $login;
    }

    /**
     * @param array<string, mixed> $action
     * @param array<string, array{url: string, secret?: string|null}> $destinations
     * @param array<int, string> $left
     * @return array<string, mixed> status (done, planned, failed), error, gives (for the next actions), planned (a test run)
     */
    protected static function action(array $action, RunContext $context, array $destinations, bool $dryRun, array &$left): array
    {
        switch ($action['type']) {
            case 'update_value':
                return static::updateValue($action, $context, $dryRun);
            case 'create_record':
                return static::createRecord($action, $context, $dryRun);
            case 'webhook':
                $body = Template::renderAll($action['body'], $context, true, $left);
                if ($dryRun) {
                    // a test run sends nothing outside, but says when the destination is not there
                    if (!isset($destinations[strval($action['target'])])) {
                        return ['status' => 'failed', 'error' => 'destination_unknown'];
                    }
                    return ['status' => 'planned', 'planned' => ['destination' => strval($action['target']), 'body' => $body]];
                }
                $sent = WebhookSender::send(strval($action['target']), $body, $destinations);
                return $sent['ok'] ? ['status' => 'done', 'gives' => ['status' => strval($sent['status'])]] : ['status' => 'failed', 'error' => $sent['error']];
            case 'notify':
                return NotifyAction::run($action, $context, $dryRun);
        }
        return ['status' => 'failed', 'error' => 'type'];
    }

    /**
     * @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    protected static function updateValue(array $action, RunContext $context, bool $dryRun): array
    {
        if ($context->record === null) {
            return ['status' => 'failed', 'error' => 'no_record'];
        }
        $table = $context->record->custom_table;
        // through the scope of the maker: a record the maker may not see is not found
        $record = $table->getValueModel()->query()->whereKey($context->record->id)->first();
        if ($record === null) {
            return ['status' => 'failed', 'error' => 'not_found'];
        }
        if ($record->enableEdit(true) !== true) {
            return ['status' => 'failed', 'error' => $record->lockedWorkflow() ? 'workflow' : 'permission'];
        }
        $values = Template::renderAll($action['values'], $context, false);
        if (static::missingColumn($table, array_keys($values)) !== null) {
            return ['status' => 'failed', 'error' => 'column'];
        }
        $gives = ['id' => strval($record->id), 'table' => $table->table_name, 'status' => 'updated'];
        if ($dryRun) {
            return ['status' => 'planned', 'planned' => ['table' => $table->table_name, 'id' => $record->id, 'values' => $values], 'gives' => $gives];
        }
        $record->setValue(static::emptyAsNull($values));
        $record->saveOrFail();

        return ['status' => 'done', 'gives' => $gives];
    }

    /**
     * @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    protected static function createRecord(array $action, RunContext $context, bool $dryRun): array
    {
        $table = CustomTable::getEloquent(strval($action['table']));
        if ($table === null) {
            return ['status' => 'failed', 'error' => 'table'];
        }
        if (!boolval($table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE))) {
            return ['status' => 'failed', 'error' => 'permission'];
        }
        $values = Template::renderAll($action['values'], $context, false);
        if (static::missingColumn($table, array_keys($values)) !== null) {
            return ['status' => 'failed', 'error' => 'column'];
        }
        if ($dryRun) {
            return ['status' => 'planned', 'planned' => ['table' => $table->table_name, 'values' => $values], 'gives' => ['id' => '', 'table' => $table->table_name, 'status' => 'created']];
        }
        $record = $table->getValueModel();
        $record->setValue(static::emptyAsNull($values));
        $record->saveOrFail();

        return ['status' => 'done', 'gives' => ['id' => strval($record->id), 'table' => $table->table_name, 'status' => 'created']];
    }

    /**
     * An empty text is no value, as in the API ("" is null there): else a number became 0 and a
     * date the day of the run.
     *
     * @param array<string, string> $values
     * @return array<string, string|null>
     */
    protected static function emptyAsNull(array $values): array
    {
        return array_map(fn ($value) => $value === '' ? null : $value, $values);
    }

    /** @param array<int, string> $columns */
    protected static function missingColumn(CustomTable $table, array $columns): ?string
    {
        foreach ($columns as $column) {
            if (CustomColumn::getEloquent($column, $table) === null) {
                return $column;
            }
        }
        return null;
    }
}
