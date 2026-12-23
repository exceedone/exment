<?php

namespace Exceedone\Exment\Services\Encryption;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Database\DetectsConcurrencyErrors;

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
    use DetectsConcurrencyErrors;

    public const PHASE_ROWS = 'rows';
    public const PHASE_REVISIONS = 'revisions';

    /** Rows (or revisions) in one part. */
    public const CHUNK = 500;

    /** The texts of revisions written in one transaction (bytes): long ones are written in more than one. */
    protected const WRITE_BYTES = 8 * 1024 * 1024;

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
            // a table whose rows may keep no JSON copy of the single-valued columns (CLEANING, CLEANED, REHYDRATING): the
            // value of a single-valued column is in its typed column (as stored: encrypted stays encrypted), read with the row
            $typed = \Exceedone\Exment\Services\Storage\StorageBulkWrite::rowsMayLackCopy($table)
                ? \Exceedone\Exment\Services\Storage\StorageBulkWrite::typedColumn($table, $column) : null;
            $select = ['id', 'value'];
            if ($typed !== null) {
                $select[] = \Exceedone\Exment\Services\Storage\PhysicalNaming::stagingColumn($typed);
                $select[] = \Exceedone\Exment\Services\Storage\PhysicalNaming::VALUE_ORIGINAL;
            }
            $rows = \DB::table($dbTable)->where('id', '>', $after)->orderBy('id')->limit($limit)->get($select);
            $convert = function (\stdClass $row, array &$result) use ($table, $typed, $column, $encrypt, $onlyPlain): ?string {
                /** @var array{phase: string, after: int, done: bool, converted: int, unreadable: int} $result */
                $stored = $row->value;
                if ($typed !== null) {
                    $completed = \Exceedone\Exment\Services\Storage\PublicValueResolver::completeStored($table, \Exceedone\Exment\Services\Storage\Projection::decode($row->value), (array)$row);
                    $stored = $completed === null ? null : json_encode($completed);
                }
                return static::convertJson($stored, $column, $encrypt, $result, $onlyPlain);
            };
            $ids = [];
            foreach ($rows as $row) {
                $result['after'] = intval($row->id);
                if ($convert($row, $result) !== null) {
                    $ids[] = intval($row->id);
                }
            }
            if (count($ids) > 0) {
                // A table that is converted to typed columns (hybrid storage) keeps the value in its typed
                // column and in value_original too: the part is written under the storage write protocol, and
                // the typed column of each row follows its JSON, else the plain value stays there after the
                // column is encrypted (ISS00064 H-06). A JSON table: the same statements as before.
                // The rows are locked in the statement, after the row of the table (StorageWriteGate): the order of a save.
                /** @var array<int, string> $changed */
                $changed = [];
                static::again(fn () => \Exceedone\Exment\Services\Storage\StorageBulkWrite::run(
                    $dbTable,
                    function () use ($dbTable, $select, $ids, $convert, &$changed) {
                        return \DB::transaction(function () use ($dbTable, $select, $ids, $convert, &$changed) {
                            $changed = static::locked($dbTable, $select, $ids, $convert);
                            foreach ($changed as $id => $json) {
                                \DB::table($dbTable)->where('id', $id)->update(['value' => $json]);
                            }
                            return true;
                        });
                    },
                    null,
                    function ($storageTable) use ($dbTable, &$changed, $column) {
                        foreach (array_keys($changed) as $id) {
                            \Exceedone\Exment\Services\Storage\StorageBulkWrite::projectKey($storageTable, $dbTable, $id, $column);
                        }
                    },
                    function ($storageTable) use ($dbTable, $select, $ids, $convert, $column) {
                        // no JSON copy (CLEANED): the converted value goes to the typed column of a single-valued column
                        foreach (static::locked($dbTable, $select, $ids, $convert) as $id => $json) {
                            $values = json_decode($json, true);
                            \Exceedone\Exment\Services\Storage\StorageBulkWrite::writeKey($storageTable, $dbTable, $id, $column, is_array($values) ? ($values[$column] ?? null) : null, function () use ($dbTable, $id, $json) {
                                return \DB::table($dbTable)->where('id', $id)->update(['value' => $json]);
                            });
                        }
                        return true;
                    }
                ));
            }
            if (count($rows) < $limit) {
                // the rows are done: the revisions next
                $result['phase'] = static::PHASE_REVISIONS;
                $result['after'] = 0;
            }
            return $result;
        }

        $types = static::revisionTypes($table);
        $select = ['id', 'old_value', 'new_value'];
        $convert = function (\stdClass $revision, array &$result) use ($column, $encrypt, $onlyPlain): array {
            /** @var array{phase: string, after: int, done: bool, converted: int, unreadable: int} $result */
            return array_filter([
                'old_value' => static::convertJson($revision->old_value, $column, $encrypt, $result, $onlyPlain),
                'new_value' => static::convertJson($revision->new_value, $column, $encrypt, $result, $onlyPlain),
            ], fn ($json) => $json !== null);
        };
        $revisions = \DB::table('revisions')->whereIn('revisionable_type', $types)->where('key', 'value')
            ->where('id', '>', $after)->orderBy('id')->limit($limit)->get($select);
        $result['done'] = count($revisions) < $limit;
        $writes = [];
        $bytes = 0;
        foreach ($revisions as $revision) {
            $result['after'] = intval($revision->id);
            if (count($convert($revision, $result)) > 0) {
                $length = strlen(strval($revision->old_value)) + strlen(strval($revision->new_value));
                if (count($writes) === 0 || $bytes + $length > static::WRITE_BYTES) {
                    $writes[] = [];
                    $bytes = 0;
                }
                $writes[count($writes) - 1][] = intval($revision->id);
                $bytes += $length;
            }
        }
        unset($revisions, $revision);
        foreach ($writes as $ids) {
            // in one transaction (a commit for each one is slow), locked and read again as the rows are: one that was
            // changed since it was read is converted as it is now, one that was deleted is not there
            static::again(fn () => \DB::transaction(function () use ($select, $ids, $convert) {
                $counted = ['phase' => self::PHASE_REVISIONS, 'after' => 0, 'done' => false, 'converted' => 0, 'unreadable' => 0];
                foreach (\DB::table('revisions')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get($select) as $revision) {
                    $update = $convert($revision, $counted);
                    if (count($update) > 0) {
                        \DB::table('revisions')->where('id', $revision->id)->update($update);
                    }
                }
            }));
        }
        return $result;
    }

    /**
     * Write a part, up to three times when the database broke it off for the save of somebody else (a deadlock): nothing
     * of it was written then. Inside a transaction of the caller only once: that one is broken off as a whole.
     */
    protected static function again(\Closure $write): void
    {
        $level = \DB::transactionLevel();
        for ($attempt = 1; ; $attempt++) {
            try {
                $write();
                return;
            } catch (\Throwable $e) {
                if ($level > 0 || $attempt >= 3 || !(new self())->causedByConcurrencyError($e)) {
                    throw $e;
                }
                usleep(100000 * $attempt);
            }
        }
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
     * @return array{converted: int, unreadable: int}
     */
    public static function all(CustomTable $table, string $column, bool $encrypt, int $limit = self::CHUNK, bool $onlyPlain = false): array
    {
        $total = ['converted' => 0, 'unreadable' => 0];
        $phase = static::PHASE_ROWS;
        $after = 0;
        do {
            $step = static::step($table, $column, $encrypt, $phase, $after, $limit, $onlyPlain);
            $total['converted'] += $step['converted'];
            $total['unreadable'] += $step['unreadable'];
            $phase = $step['phase'];
            $after = $step['after'];
        } while (!$step['done']);
        return $total;
    }

    /**
     * The revisionable_type of the history of a table: its name, and the class of its rows. A worker that started before
     * the table was made does not know the name for the class (the morph map is read at the start), and writes the class.
     *
     * @return array<int, string>
     */
    public static function revisionTypes(CustomTable $table): array
    {
        return array_values(array_unique([strval($table->table_name), ltrim(strval(getModelName($table, true)), '\\')]));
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
