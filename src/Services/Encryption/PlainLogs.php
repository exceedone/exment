<?php

namespace Exceedone\Exment\Services\Encryption;

use Exceedone\Exment\Model\McpLog;
use Exceedone\Exment\Services\LogManagement\LogChain;
use Exceedone\Exment\Services\LogManagement\LogConnection;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use ExmentAdminCore\Admin\Auth\Database\OperationLog;

/**
 * The values of the encrypted columns in the entries of the logs of the operations that are not masked yet, on a site
 * that keeps the input in the logs. For php artisan exment:encrypt-column (--check counts them, --logs masks them). A
 * log is not changed by an update.
 */
class PlainLogs
{
    /**
     * How many entries have such a value.
     *
     * @param bool $write mask them ("***"; the rest of the entry stays)
     * @return array<string, int> table => entries
     */
    public static function run(bool $write = false): array
    {
        $counts = [];
        if (LogConnection::schema()->hasTable((new OperationLog())->getTable())) {
            $counts['operation log'] = static::table(OperationLog::class, 'input', ['id', 'path', 'input'], fn ($query) => $query->where('path', 'like', '%data/%'), $write);
        }
        if (McpLog::tableExists()) {
            $counts['MCP log'] = static::table(McpLog::class, 'args', ['id', 'args'], fn ($query) => $query->where('args', 'like', '%"table"%'), $write);
        }
        return $counts;
    }

    /** Whether a change of an entry would be reported by the check of the logs (LogChain). */
    public static function sealed(): bool
    {
        return LogChain::enabled() && LogConnection::db()->table('log_chain')->where('table_name', 'operation_log')->exists();
    }

    /**
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model
     * @param array<int, string> $select
     */
    protected static function table(string $model, string $field, array $select, \Closure $where, bool $write): int
    {
        $count = 0;
        $query = $model::query()->select($select);
        $where($query);
        $size = new ColumnSize((new $model())->getConnection(), (new $model())->getTable());
        $query->chunkById(1000, function ($logs) use (&$count, $model, $field, $write, $size) {
            $changed = [];
            foreach ($logs as $log) {
                $data = json_decode(strval($log->getAttributes()[$field] ?? ''), true);
                if (!is_array($data)) {
                    continue;
                }
                $names = EncryptedColumns::namesOfRequest($field === 'args' ? 'mcp' : strval($log->getAttributes()['path'] ?? ''), $data);
                $masked = count($names) > 0 ? static::masked($data, $names) : $data;
                if ($masked === $data) {
                    continue;
                }
                $count++;
                $json = strval(json_encode($masked, JSON_UNESCAPED_UNICODE));
                if (!$size->fits($field, $json)) {
                    // the mask is longer than a very short value, and the entry was full: nothing in place of the value
                    $json = strval(json_encode(static::masked($data, $names, ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
                $changed[$log->getKey()] = $json;
            }
            if ($write && count($changed) > 0) {
                $model::query()->getConnection()->transaction(function () use ($model, $field, $changed) {
                    foreach ($changed as $id => $json) {
                        // the entry stays as old as it is
                        $model::query()->toBase()->where('id', $id)->update([$field => $json]);
                    }
                });
            }
        });
        return $count;
    }

    /**
     * @param array<mixed> $data
     * @param array<int, string> $names
     * @return array<mixed>
     */
    protected static function masked(array $data, array $names, string $mask = LogPrivacy::MASK): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = static::masked($value, $names, $mask);
            } elseif (in_array($key, $names, true) && !is_null($value) && $value !== '' && $value !== LogPrivacy::MASK
                && !EncryptedColumns::isMaskLike($value) && !EncryptedValue::isEncrypted($value)) {
                $data[$key] = $mask;
            }
        }
        return $data;
    }
}
