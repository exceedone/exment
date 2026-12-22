<?php

namespace Exceedone\Exment\Services\Encryption;

use Exceedone\Exment\Model\CustomTable;

/**
 * The values already there of a column converted when its option "encrypted" is turned on or
 * off (ISS00148): the rows of the table (deleted ones too), then the revisions of them (their
 * old and new json). A part at a time, from an id on, so a job or a command goes on where it
 * stopped. Written straight (no saving event, no revision, no new updated_at): the value is
 * the same, only the way it is kept changes.
 *
 * Encrypting also encrypts again a value of a key that is not the current one (a rotation).
 */
class ColumnConverter
{
    public const PHASE_ROWS = 'rows';
    public const PHASE_REVISIONS = 'revisions';

    /** Rows (or revisions) in one part. */
    public const CHUNK = 500;

    /**
     * Convert one part.
     *
     * @param bool $onlyPlain the values that are not encrypted yet, and no other (no rotation)
     * @return array{phase: string, after: int, done: bool, converted: int, unreadable: int}
     */
    public static function step(CustomTable $table, string $column, bool $encrypt, string $phase = self::PHASE_ROWS, int $after = 0, int $limit = self::CHUNK, bool $onlyPlain = false): array
    {
        $result = ['phase' => $phase, 'after' => $after, 'done' => false, 'converted' => 0, 'unreadable' => 0];
        if ($phase === static::PHASE_ROWS) {
            $dbTable = getDBTableName($table);
            $select = ['id', 'value'];
            $rows = \DB::table($dbTable)->where('id', '>', $after)->orderBy('id')->limit($limit)->get($select);
            $convert = function (\stdClass $row, array &$result) use ($column, $encrypt, $onlyPlain): ?string {
                /** @var array{phase: string, after: int, done: bool, converted: int, unreadable: int} $result */
                return static::convertJson($row->value, $column, $encrypt, $result, $onlyPlain);
            };
            $ids = [];
            foreach ($rows as $row) {
                $result['after'] = intval($row->id);
                if ($convert($row, $result) !== null) {
                    $ids[] = intval($row->id);
                }
            }
            if (count($ids) > 0) {
                \DB::transaction(function () use ($dbTable, $select, $ids, $convert) {
                    foreach (static::locked($dbTable, $select, $ids, $convert) as $id => $json) {
                        \DB::table($dbTable)->where('id', $id)->update(['value' => $json]);
                    }
                });
            }
            if (count($rows) < $limit) {
                // the rows are done: the revisions next
                $result['phase'] = static::PHASE_REVISIONS;
                $result['after'] = 0;
            }
            return $result;
        }

        $type = static::morphClass($table);
        $revisions = \DB::table('revisions')->where('revisionable_type', $type)->where('key', 'value')
            ->where('id', '>', $after)->orderBy('id')->limit($limit)->get(['id', 'old_value', 'new_value']);
        foreach ($revisions as $revision) {
            $result['after'] = intval($revision->id);
            $update = [];
            foreach (['old_value', 'new_value'] as $field) {
                $json = static::convertJson($revision->{$field}, $column, $encrypt, $result, $onlyPlain);
                if (isset($json)) {
                    $update[$field] = $json;
                }
            }
            if (count($update) > 0) {
                \DB::table('revisions')->where('id', $revision->id)->update($update);
            }
        }
        $result['done'] = count($revisions) < $limit;
        return $result;
    }

    /**
     * The rows to convert, locked and read again: a save made since they were read is not lost. Inside a transaction.
     *
     * @param array<int, string> $select
     * @param array<int, int> $ids
     * @param \Closure $convert the json of a row, null: nothing to do
     * @return array<int, string> id => json
     */
    protected static function locked(string $dbTable, array $select, array $ids, \Closure $convert): array
    {
        $counted = ['phase' => self::PHASE_ROWS, 'after' => 0, 'done' => false, 'converted' => 0, 'unreadable' => 0];
        $changed = [];
        foreach (\DB::table($dbTable)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get($select) as $row) {
            $json = $convert($row, $counted);
            if (isset($json)) {
                $changed[intval($row->id)] = $json;
            }
        }
        return $changed;
    }

    /**
     * Convert the whole column (the command, the tests).
     *
     * @param float|null $until stop after the part that ends later (microtime(true)); null: to the end
     * @return array{converted: int, unreadable: int, done: bool}
     */
    public static function all(CustomTable $table, string $column, bool $encrypt, int $limit = self::CHUNK, bool $onlyPlain = false, ?float $until = null): array
    {
        $total = ['converted' => 0, 'unreadable' => 0, 'done' => true];
        $phase = static::PHASE_ROWS;
        $after = 0;
        do {
            $step = static::step($table, $column, $encrypt, $phase, $after, $limit, $onlyPlain);
            $total['converted'] += $step['converted'];
            $total['unreadable'] += $step['unreadable'];
            $phase = $step['phase'];
            $after = $step['after'];
            if (!$step['done'] && $until !== null && microtime(true) >= $until) {
                $total['done'] = false;
                break;
            }
        } while (!$step['done']);
        return $total;
    }

    /**
     * The revisionable_type of the rows of a table.
     */
    public static function morphClass(CustomTable $table): string
    {
        $model = $table->getValueModel();
        return isset($model) ? $model->getMorphClass() : $table->table_name;
    }

    /**
     * The json with the value of the column converted, null: not changed.
     *
     * @param mixed $json
     * @param array{phase: string, after: int, done: bool, converted: int, unreadable: int} $result counted
     */
    protected static function convertJson($json, string $column, bool $encrypt, array &$result, bool $onlyPlain = false): ?string
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        $values = json_decode($json, true);
        if (!is_array($values) || !array_key_exists($column, $values)) {
            return null;
        }
        $value = $values[$column];
        if ($onlyPlain && EncryptedValue::isEncrypted($value)) {
            return null;
        }
        $converted = EncryptedColumns::convertValue($value, $encrypt);
        if (!isset($converted)) {
            if (EncryptedValue::isEncrypted($value) && (!$encrypt || EncryptedValue::needsRotation($value))) {
                // its key is not here: left as it is
                $result['unreadable']++;
            }
            return null;
        }
        $values[$column] = $converted;
        $result['converted']++;
        return json_encode($values) ?: null;
    }
}
