<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Database\Eloquent\ExtendedBuilder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Collection;
use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\NotifySavedType;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ValueType;
use Exceedone\Exment\Enums\FormActionType;
use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Enums\JoinedOrgFilterType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\PluginEventTrigger;
use Exceedone\Exment\Enums\ShareTrigger;
use Exceedone\Exment\Enums\UrlTagType;
use Exceedone\Exment\Enums\CustomOperationType;
use Exceedone\Exment\Enums\PluginEventType;
use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Enums\WorkflowGetAuthorityType;
use Exceedone\Exment\Services\AuthUserOrgHelper;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\RecordUrl;
use Exceedone\Exment\Services\Dashboard\SummaryCache;

/**
 * @property-read string $display_avatar
 * @phpstan-consistent-constructor
 * @property mixed $users
 * @property mixed $workflow_values
 * @property mixed $workflow_value
 * @property mixed $value
 * @property mixed $belong_role_groups
 * @property mixed $belong_organizations
 * @property mixed $titleColumn
 * @property mixed $revisionFormattedFields
 * @property mixed $revisionFormattedFieldNames
 * @property mixed $parent_type
 * @property mixed $parent_id
 * @property mixed $parentColumn
 * @property mixed $orderColumn
 * @property mixed $dontKeepRevisionOf
 * @property mixed $custom_table_name
 * @property mixed $created_user_id
 * @property mixed $login_user
 * @property mixed $login_users
 * @property mixed $deleted_user_id
 * @property mixed $updated_user_id
 * @property mixed $created_at
 * @property mixed $deleted_at
 * @property mixed $revisionEnabled
 * @method mixed getUserId()
 * @method static ExtendedBuilder withoutGlobalScopes(array<mixed> $scopes = null)
 * @method static ExtendedBuilder where($column, $operator = null, $value = null, $boolean = 'and')
 */
abstract class CustomValue extends ModelBase
{
    use Traits\AutoSUuidTrait;
    use Traits\DatabaseJsonTrait;
    use Traits\HasCommentMentionTrait;
    use \Illuminate\Database\Eloquent\SoftDeletes;
    use \Exceedone\Exment\Revisionable\RevisionableTrait;

    protected $casts = ['value' => 'json'];

    /** @var string|null the json of "value" last decoded (castAttribute) */
    protected $valueJson;

    /** @var mixed what it decoded to */
    protected $valueDecoded;

    /**
     * "value" is read for every column of every row (the grid, the board, the label, the
     * linked records), and Laravel decodes the json each time. Keep what it decoded to,
     * with the json it came from: a write changes the json, so a stale copy is never given.
     * The array is given as a copy, so whoever changes it changes only its own.
     *
     * @param string $key
     * @param mixed $value
     * @return mixed
     */
    protected function castAttribute($key, $value)
    {
        if ($key !== 'value' || !is_string($value)) {
            return parent::castAttribute($key, $value);
        }
        if ($this->valueJson !== $value) {
            $decoded = parent::castAttribute($key, $value);
            // the encrypted columns are read as their plain values (ISS00148)
            if (is_array($decoded) && str_contains($value, \Exceedone\Exment\Services\Encryption\EncryptedValue::PREFIX)) {
                $decoded = \Exceedone\Exment\Services\Encryption\EncryptedColumns::decryptValues($decoded, $this->custom_table);
            }
            $this->valueDecoded = $decoded;
            $this->valueJson = $value;
        }
        return $this->valueDecoded;
    }

    /**
     * The same as $this->value, without the way through Eloquent's __get (the mutators and
     * the casts are looked up on every read) while the json has not changed since it was
     * decoded: a board reads it for every column of every card.
     *
     * @return mixed
     */
    public function decodedValue()
    {
        $json = $this->attributes['value'] ?? null;
        // a table whose JSON keeps no copy of a single-valued column (ShadowlessRead): the decoded JSON is not the value
        if (is_string($json) && $json === $this->valueJson
            && !($this->storageReadsPhysical() && \Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($this->custom_table))) {
            return $this->valueDecoded;
        }
        return $this->value;
    }
    // protected $appends = ['label'];
    protected $hidden = ['laravel_admin_escape'];

    /**
     * Hidden attributes, plus the hybrid-storage staging columns (pcol_<suuid>) the row has:
     * they are internal and never part of the public value / API output (02 §15.2).
     * Matched by name pattern on the loaded attributes only - no metadata lookup; a JSON table
     * has no such attribute, so its hidden list is unchanged.
     *
     * @return array<int, string>
     */
    public function getHidden()
    {
        $hidden = parent::getHidden();
        foreach (array_keys($this->attributes) as $name) {
            if (\Exceedone\Exment\Services\Storage\PhysicalNaming::isInternalAttribute((string)$name)) {
                $hidden[] = $name;
            }
        }
        return $hidden;
    }

    /**
     * The attributes. For the code of a site (App\) the typed columns are left out, as in Exment 7, and `value` is the
     * whole JSON, also on a table whose JSON keeps no copy of the single-valued columns: they were missing with no error.
     * Asked by Exment or Laravel (a save, refresh()): the row as it is stored.
     *
     * @return array<string, mixed>
     */
    public function getAttributes()
    {
        $attributes = parent::getAttributes();
        if (!$this->exists || !array_key_exists('value', $attributes) || !array_key_exists(\Exceedone\Exment\Services\Storage\PhysicalNaming::VALUE_ORIGINAL, $attributes)) {
            return $attributes;
        }
        $callers = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        $of = fn (int $i): bool => str_starts_with(strval($callers[$i]['class'] ?? ''), 'App\\');
        if (!$of(1) && !(($callers[1]['function'] ?? '') === 'replicate' && $of(2))) {
            return $attributes;
        }
        if (\Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($this->custom_table)) {
            $value = $this->value;
            $attributes['value'] = $value === null ? null : $this->encodeStorageJson((array)$value);
        }
        return array_filter($attributes, fn ($name) => !\Exceedone\Exment\Services\Storage\PhysicalNaming::isInternalAttribute(strval($name)), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The attributes as they are stored (getAttributes() gives the code of a site the whole `value`).
     *
     * @return array<string, mixed>
     */
    public function storedAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * Hybrid storage: the dual-write context of the save in progress (null: JSON-only save).
     *
     * @var \Exceedone\Exment\Services\Storage\DualWriteContext|null
     */
    protected $storageWriteContext;

    /**
     * Save through the storage write protocol (Services\Storage\StorageWriteGate).
     *
     * Before the storage migration: exactly as before. After it, every save runs in a
     * transaction that reads the table's storage row under a shared lock first (participation:
     * a state transition waits for it):
     *  - JSON-only states (json, provisioned): the save as before, JSON only;
     *  - projecting states (dual-write states and physical_read): the statement's own
     *    INSERT/UPDATE carries the complete JSON value (the shadow in physical_read), the typed
     *    columns and value_original, projected from the JSON it writes (getAttributesForInsert /
     *    getDirtyForUpdate) - including disable_saving_event, restore_revision and saveQuietly
     *    saves, whose own normalization (none) and lack of events are unchanged;
     *  - cleaning / cleaned (no JSON copy): the same statement, with the keys of the single-valued
     *    columns left out of the `value` it writes (DualWriter); in cleaned a row whose JSON has such a
     *    key (written around Exment) is refused, in cleaning such a key must equal the typed column;
     *  - rehydrating: as physical_read (the whole JSON copy is written);
     *  - failed: the write is refused.
     *
     * @param array<string, mixed> $options
     * @return bool
     */
    public function save(array $options = [])
    {
        $table = $this->custom_table;
        if (!($table instanceof CustomTable) || !\Exceedone\Exment\Services\Storage\TableStorage::installed()) {
            return parent::save($options);
        }
        // the conversion cannot run here and the table is JSON: nothing to wait for (ISS00064 H-02)
        if (\Exceedone\Exment\Services\Storage\StorageWriteGate::skipsGate($table)) {
            return $this->saveWithoutLock($options);
        }

        $outer = $this->eventsBegan;
        try {
            return $this->saveInTransactions($options, $table);
        } finally {
            // a save of the same record in an event of its save: the outer one goes on, and its events have begun
            $this->eventsBegan = $outer;
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return bool
     */
    private function saveInTransactions(array $options, CustomTable $table)
    {
        for ($try = 1; ; $try++) {
            $this->eventsBegan = false;
            try {
                return $this->saveInTransaction($options, $table);
            } catch (\Illuminate\Database\QueryException $ex) {
                // a column was added to the table or dropped between the lock and the look at the row (1412): the transaction
                // was only the one of this save, and nothing of the save has run
                if ($try >= 3 || intval($ex->errorInfo[1] ?? 0) !== 1412 || $this->haveEventsBegun() || $this->getConnection()->transactionLevel() > 0) {
                    throw $ex;
                }
            }
        }
    }

    /** @var bool whether the events of the save that runs have begun */
    private $eventsBegan = false;

    /**
     * saveUnderLock() sets it.
     *
     * @phpstan-impure
     */
    private function haveEventsBegun(): bool
    {
        return $this->eventsBegan;
    }

    /**
     * @param array<string, mixed> $options
     * @return bool
     * @throws \Illuminate\Database\QueryException
     */
    private function saveInTransaction(array $options, CustomTable $table)
    {
        return $this->getConnection()->transaction(function () use ($options, $table) {
            $storage = \Exceedone\Exment\Services\Storage\StorageWriteGate::lock($table);
            if ($storage !== null) {
                $this->readAgainWhenConverted($table, $storage);
            }
            if (\Exceedone\Exment\Services\Storage\StorageWriteGate::classify($storage, $table) === \Exceedone\Exment\Services\Storage\StorageWriteGate::JSON_ONLY) {
                return $this->saveUnderLock($options, $storage, null);
            }

            // saveQuietly / withoutEvents included: the gate and the projection are not model
            // events (save() and the final SQL hooks), so a quiet save keeps its lack of events
            // and of prepare() and is still projected from the JSON it writes
            // A table that reads physical shows the typed columns. A row whose JSON was changed around
            // Exment (a plugin, an SQL) would be saved with the old typed values over that change: refused
            // and logged instead (ISS00064 H-07). The other states read the JSON, which this save writes. While the copy
            // is taken out or written back (cleaning, rehydrating) a key of the JSON is checked the same way, and a key
            // missing from it is no copy (not a change).
            if ($storage !== null && in_array($storage->state(), [
                \Exceedone\Exment\Enums\StorageState::PHYSICAL_READ, \Exceedone\Exment\Enums\StorageState::CLEANING, \Exceedone\Exment\Enums\StorageState::REHYDRATING,
            ], true)) {
                $divergent = \Exceedone\Exment\Services\Storage\PublicValueResolver::divergentColumns($this, $storage);
                if (count($divergent) > 0) {
                    \Log::warning('hybrid storage: a row changed outside Exment is not saved over (table ' . $table->table_name . ', id ' . $this->id . ', columns ' . implode(',', $divergent) . ')');
                    // the screen says so, and what repairs it: a save cannot (it is this save that is refused), the
                    // command can, once an administrator decides which side is right (exment:storage-clean --repair --take)
                    $replace = ['id' => strval($this->id), 'table' => strval($table->table_name), 'columns' => implode(', ', $divergent)];
                    $message = strval(exmtrans('storage_conversion.message_row_changed_outside', $replace));
                    if ($storage->state() === \Exceedone\Exment\Enums\StorageState::PHYSICAL_READ) {
                        $message .= ' ' . strval(exmtrans('storage_conversion.message_row_changed_outside_repair', $replace));
                    }
                    throw new \Exceedone\Exment\Exceptions\StorageConversionException(
                        $message,
                        ['table' => $table->table_name, 'id' => $this->id, 'columns' => $divergent]
                    );
                }
            }
            // A save of this instance inside its own save (a created / updated event that sets a value and saves again):
            // the row as stored is what the outer save wrote (the JSON without the single-valued columns), not the
            // `value` the events see as original - the check below and the save read that
            // (or, when the outer save did not write `value`, what was stored before it: a "saved" event may have synced
            // the whole `value` in memory as the original - savedValue)
            $outer = $this->storageWriteContext;
            $storedNow = $outer !== null && $outer->shadowFree() ? $outer->storedNow() : null;
            if ($storedNow !== null) {
                $this->original['value'] = $storedNow[0];
                $this->publicValueMemo = null;
            }
            // A table that keeps no JSON copy of the single-valued columns: a key of one of them in the JSON was written
            // around Exment (Exment never writes it there), and the save would drop it. Refused and logged as above.
            if ($storage !== null && $storage->isCleaned()) {
                // read without its values (select('id')), and given some: the others would be emptied
                if ($this->exists && isset($this->attributes['value']) && !array_key_exists('value', $this->original) && !array_key_exists(\Exceedone\Exment\Services\Storage\PhysicalNaming::VALUE_ORIGINAL, $this->attributes)) {
                    throw \Exceedone\Exment\Services\Storage\PublicValueResolver::notSelected($this);
                }
                $copies = \Exceedone\Exment\Services\Storage\PublicValueResolver::shadowCopies($this, $storage);
                if (count($copies) > 0) {
                    \Log::warning('hybrid storage: a row changed outside Exment is not saved over (table ' . $table->table_name . ', id ' . $this->id . ', columns ' . implode(',', $copies) . ' in the JSON of a table without the JSON copy)');
                    throw new \Exceedone\Exment\Exceptions\StorageConversionException(
                        "write refused: row {$this->id} of table {$table->table_name} has a value of a single-valued column in its JSON, which this table does not keep there (" . implode(', ', $copies) . '); it was changed outside Exment',
                        ['table' => $table->table_name, 'id' => $this->id, 'columns' => $copies]
                    );
                }
            }
            $this->storageWriteContext = $context = new \Exceedone\Exment\Services\Storage\DualWriteContext($storage, $table);
            if ($context->shadowFree() && $this->exists && array_key_exists('value', $this->original)) {
                $before = $this->getRawOriginal('value');
                $context->rememberStoredBefore(is_string($before) ? $before : null);
            }
            return $this->saveUnderLock($options, $storage, $context);
        });
    }

    /** @var bool a save runs that took no lock (StorageWriteGate::skipsGate) */
    private $savesWithoutLock = false;
    /** @var bool lockStorageAgain() began a transaction for the statement of such a save */
    private $lockedLate = false;

    /**
     * The statement of the save sets it.
     *
     * @phpstan-impure
     */
    private function tookLockLate(): bool
    {
        return $this->lockedLate;
    }

    /**
     * A save on a site where nothing can be converted: the save of before the storage migration, without a transaction. When
     * the conversion was switched on while its events ran, and its table is being prepared, the lock is taken for the statement.
     *
     * @param array<string, mixed> $options
     * @return bool
     */
    private function saveWithoutLock(array $options)
    {
        $outer = [$this->savesWithoutLock, $this->lockedLate];
        [$this->savesWithoutLock, $this->lockedLate] = [true, false];
        try {
            $saved = parent::save($options);
            if ($this->tookLockLate()) {
                $this->lockedLate = false;
                $this->getConnection()->commit();
            }
            return $saved;
        } finally {
            if ($this->tookLockLate()) {
                $this->getConnection()->rollBack();
            }
            [$this->savesWithoutLock, $this->lockedLate] = $outer;
        }
    }

    /** @var int|null TableStorage::learned() when the row was read */
    private $readWhen = null;

    /** @var bool the value was shown with the ones of the typed columns, of a row written late (PublicValueResolver) */
    public $shownFromTyped = false;

    /** Whether the typed columns were the values of the row when it was read, as this process knew it. */
    public function wasReadPhysical(): bool
    {
        $table = $this->custom_table;
        return $this->shownFromTyped || ($table instanceof CustomTable && \Exceedone\Exment\Services\Storage\TableStorage::wasPhysical($table, intval($this->readWhen)));
    }

    /** @var bool readRowAgain() ran for the row as it is loaded */
    private $rowReadAgain = false;

    /**
     * Read the state of the table and the row again, once: the row as it was read does not say what its values are
     * (PublicValueResolver::resolveWith). Only the columns that were loaded; what was changed in memory stays.
     *
     * @return bool false: read again before, or it is not there any more
     */
    public function readRowAgain(): bool
    {
        if ($this->rowReadAgain) {
            return false;
        }
        $this->rowReadAgain = true;
        \Exceedone\Exment\Services\Storage\TableStorage::lookAgain($this->custom_table);
        $row = \DB::table($this->getTable())->where('id', $this->id)->first();
        if ($row === null) {
            return false;
        }
        $others = $this->changedOthers();
        $this->storageReadsPhysical = null;
        $this->setRawAttributes(array_intersect_key((array)$row, $this->original), true);
        $this->attributes = array_merge($this->attributes, $others);
        $this->rowReadAgain = true;
        return true;
    }

    /**
     * The changed attributes besides the value and its typed columns.
     *
     * @return array<string, mixed>
     */
    private function changedOthers(): array
    {
        return array_filter($this->attributes, fn ($value, $name) => $name !== 'value' && !\Exceedone\Exment\Services\Storage\PhysicalNaming::isInternalAttribute(strval($name))
            && (!array_key_exists($name, $this->original) || $this->original[$name] !== $value), ARRAY_FILTER_USE_BOTH);
    }

    /** Whether the row was read before this process learned that a table was converted: maybe in the form of before. */
    public function readBeforeAChange(): bool
    {
        return $this->readWhen !== null && $this->readWhen !== \Exceedone\Exment\Services\Storage\TableStorage::learned($this->getTable());
    }

    /**
     * A row that was read in another form than the table has now (another process converted it since: a script that reads and
     * saves many records, a record held for hours) is read again, and only what was changed is put on it. Otherwise the
     * values this process does not see would be written as empty. Under the lock of the save, before its events, so that they
     * see the whole record. No query when the row has the form of the table.
     *
     * Refused when the values were not shown as they are (the row was read as JSON after its values had left the JSON): what
     * the caller made of the empty values would be wrong.
     *
     * @param \Exceedone\Exment\Services\Storage\TableStorage $storage the state, as locked
     */
    private function readAgainWhenConverted(CustomTable $table, $storage): void
    {
        $known = \Exceedone\Exment\Services\Storage\TableStorage::fromModel($table);
        \Exceedone\Exment\Services\Storage\TableStorage::assertRowsOfNow($table, $storage);
        if ($known->generation() !== $storage->generation() || $known->state() !== $storage->state()) {
            \Exceedone\Exment\Services\Storage\TableStorage::learn($table, $storage);
            $this->publicValueMemo = null;
            $this->storageReadsPhysical = null;
        }
        if (!$this->exists || !array_key_exists('value', $this->original)) {
            return;
        }
        $form = \Exceedone\Exment\Services\Storage\PublicValueResolver::formRead($table, \Exceedone\Exment\Services\Storage\Projection::decode($this->original['value']), $this->original);
        // the row itself says it too: its values are on the side the table does not read
        if (!$this->readBeforeAChange() && !($storage->readsPhysical() ? $form === 'json' || ($form === 'both' && $storage->isCleaned()) : $form === 'typed')) {
            return;
        }
        $row = \DB::table($this->getTable())->where('id', $this->id)->lockForUpdate()->first();
        if ($row === null) {
            return;
        }
        if (!$this->readBeforeAChange() && !$storage->readsPhysical() && ($row->value ?? null) === $this->original['value']) {
            // a JSON table, and the record is as it was read: its typed columns hold what they held before the way back
            return;
        }
        $this->storageReadsPhysical = null;
        $shown = $this->whatWasShown($table);
        $now = $shown;
        if ($this->valueAssigned || ($this->attributes['value'] ?? null) !== ($this->original['value'] ?? null)) {
            $now = (array)$this->value;
        }
        $others = $this->changedOthers();
        $withoutTyped = $this->shownWithoutTyped;
        $fresh = clone $this;
        $fresh->setRawAttributes((array)$row, true);
        $stored = (array)$fresh->value;
        // the caller did not see the values the record has: what it made of that would be wrong
        $typed = \Exceedone\Exment\Services\Storage\PublicValueResolver::typedColumns($table);
        if (count(array_intersect_key($stored, $typed)) > 0 && ($withoutTyped || count(array_intersect_key($shown, $typed)) === 0)) {
            throw new \Exceedone\Exment\Exceptions\StorageConversionException(
                'write refused: ' . strval(exmtrans('storage_conversion.message_read_before_conversion', ['table' => strval($table->table_view_name), 'id' => strval($this->id)])),
                ['table' => $table->table_name, 'id' => $this->id]
            );
        }
        $this->setRawAttributes((array)$row, true);
        $this->attributes = array_merge($this->attributes, $others);
        $changed = array_filter($now, fn ($value, $name) => !array_key_exists($name, $shown) || json_encode($shown[$name]) !== json_encode($value), ARRAY_FILTER_USE_BOTH);
        // a key the caller took out is not there again: a save takes it as it takes it on every table
        $removed = array_diff_key($shown, $now);
        if (count($changed) + count($removed) > 0) {
            $this->value = array_merge(array_diff_key($stored, $removed), $changed);
        }
    }

    /**
     * The value of the row as it was read (its table may have been converted since).
     *
     * @return array<string, mixed>
     */
    private function whatWasShown(CustomTable $table): array
    {
        $json = \Exceedone\Exment\Services\Storage\Projection::decode($this->original['value'] ?? null);
        $value = \Exceedone\Exment\Services\Storage\PublicValueResolver::ofFormRead($table, $json, $this->original, $this->wasReadPhysical()) ?? [];
        return \Exceedone\Exment\Services\Encryption\EncryptedColumns::decryptNamed($value, \Exceedone\Exment\Services\Encryption\EncryptedColumns::namesOf($table));
    }

    /** @var bool the value was shown without the ones of the typed columns, which the row has: read as a row of a JSON table */
    public $shownWithoutTyped = false;

    /** @var array{0: \Exceedone\Exment\Services\Storage\TableStorage|null, 1: int}|null the state this save knows of its table, and when it was locked (StorageWriteGate::isHeld) */
    private $storageLock = null;

    /**
     * The save with the state of its table known by a lock, and what follows it.
     *
     * @param array<mixed> $options
     * @param \Exceedone\Exment\Services\Storage\TableStorage|null $storage
     * @param \Exceedone\Exment\Services\Storage\DualWriteContext|null $context null: the JSON only
     * @return bool
     */
    private function saveUnderLock(array $options, $storage, $context)
    {
        $this->eventsBegan = true;
        $outer = $this->storageLock;
        return \Exceedone\Exment\Services\Storage\StorageWriteGate::holding(function (int $count) use ($options, $storage, $context, $outer) {
            $this->storageLock = [$storage, $count];
            try {
                $saved = parent::save($options);
                // the row is in the form of now
                $this->readWhen = \Exceedone\Exment\Services\Storage\TableStorage::learned($this->getTable());
                // another one when the state was found changed before the statement (lockStorageAgain)
                $context = $this->storageWriteContext ?? $context;
                if ($context === null) {
                    return $saved;
                }
                // no JSON copy: the row as loaded is the row as stored (the JSON without the single-valued columns), so
                // that the next save of this instance checks and completes what is stored; `value` in memory stays whole
                if ($context->wroteShadowFree()) {
                    $this->original['value'] = $context->storedValue();
                    $this->publicValueMemo = null;
                }
                // a value its typed column cannot hold (a plugin or an import around the validation): logged with the row id
                \Exceedone\Exment\Services\Storage\UnfitCells::logWrite($context->table(), $this->id, $context->reasons());
                return $saved;
            } finally {
                $this->storageWriteContext = null;
                $this->storageLock = $outer;
            }
        });
    }

    /**
     * Right before the statement of a save, after every event and listener: is the lock on the state of the table still
     * held? An event may have ended the transaction (a column added to a table: ALTER TABLE commits; a commit; a deadlock
     * it caught), and another process may have converted the table since. Then the lock is taken again and the statement
     * is written in the form the table has now. No query while the lock is held.
     */
    private function lockStorageAgain(): void
    {
        if ($this->savesWithoutLock && !\Exceedone\Exment\Services\Storage\StorageWriteGate::skipsGate($this->custom_table)) {
            // the conversion was switched on while the events of this save ran, and the table is being converted
            if (!$this->lockedLate) {
                $this->getConnection()->beginTransaction();
                $this->lockedLate = true;
            }
            $storage = \Exceedone\Exment\Services\Storage\StorageWriteGate::lock($this->custom_table);
            if ($storage === null || \Exceedone\Exment\Services\Storage\StorageWriteGate::classify($storage, $this->custom_table) === \Exceedone\Exment\Services\Storage\StorageWriteGate::JSON_ONLY) {
                return; // only prepared until now: written as JSON, and the next step waits for it
            }
            throw new \Exceedone\Exment\Exceptions\StorageConversionException(
                'write refused: ' . strval(exmtrans('storage_conversion.message_changed_in_transaction', ['table' => strval($this->custom_table->table_view_name)])),
                ['table' => $this->custom_table->table_name]
            );
        }
        if ($this->storageLock === null || \Exceedone\Exment\Services\Storage\StorageWriteGate::isHeld($this->storageLock[1])) {
            return;
        }
        [$known] = $this->storageLock;
        $table = $this->custom_table;
        [$storage, $count] = \Exceedone\Exment\Services\Storage\StorageWriteGate::lockAgain($table);
        $this->storageLock = [$storage, $count];
        if ($storage?->toArray() === $known?->toArray()) {
            return;
        }
        // what this request knows of the table and its columns is old
        System::clearRequestSession();
        \Exceedone\Exment\Services\SchemaColumns::readAgain($this->getTable());
        $table = CustomTable::getEloquent($this->custom_table_name) ?? $table;
        if ($storage !== null) {
            // as it was read under the lock: a transaction somebody began before the change may still see the old state
            \Exceedone\Exment\Services\Storage\TableStorage::learn($table, $storage);
        }
        $this->storageWriteContext = \Exceedone\Exment\Services\Storage\StorageWriteGate::classify($storage, $table) === \Exceedone\Exment\Services\Storage\StorageWriteGate::JSON_ONLY || $storage === null
            ? null : new \Exceedone\Exment\Services\Storage\DualWriteContext($storage, $table);
        $this->publicValueMemo = null;
        $this->storageReadsPhysical = null;
        if ($this->storageWriteContext !== null) {
            \Exceedone\Exment\Services\SchemaColumns::areThere($this->getTable(), array_merge(
                array_column(\Exceedone\Exment\Services\Storage\Projection::plan($table), 0),
                [\Exceedone\Exment\Services\Storage\PhysicalNaming::VALUE_ORIGINAL]
            ));
        }
    }

    /**
     * The UPDATE attributes, plus the dual-write projection of the `value` it writes.
     * Runs after the updating event and every listener, right before the statement.
     *
     * @return array<string, mixed>
     */
    protected function getDirtyForUpdate()
    {
        $changes = parent::getDirtyForUpdate();
        // the values to write are the ones that were changed, also when the table has another form now
        $this->lockStorageAgain();
        $dirty = ValueWriter::projectStatement($this, $changes, false);
        // nothing to write: no UPDATE follows
        $this->updatesNow = count($dirty) > 0;
        return $dirty;
    }

    /** @var bool the next query keyed for a save is the UPDATE of it (performUpdate asks one right after the other) */
    private $updatesNow = false;

    /**
     * The UPDATE of a save has its typed columns (getDirtyForUpdate): its query is marked, and written as it is. Only this
     * query: a write of a plugin in an event of the save is looked at as any other.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        $query = parent::setKeysForSaveQuery($query);
        $base = $query->getQuery();
        if ($this->updatesNow && $base instanceof \Exceedone\Exment\Database\Query\ExtendedBuilder) {
            $base->ofSave = true;
        }
        $this->updatesNow = false;
        /** @phpstan-ignore return.type (the query of the parent, as it is) */
        return $query;
    }

    /**
     * The INSERT of a save has its typed columns (getAttributesForInsert): written as it is, not split again.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @param array<string, mixed> $attributes
     * @return bool what the parent gives (nothing before Laravel 13.46)
     */
    protected function insertAndSetId(\Illuminate\Database\Eloquent\Builder $query, $attributes)
    {
        return \Exceedone\Exment\Services\Storage\ValuePath::asItIs(fn () => parent::insertAndSetId($query, $attributes));
    }

    /**
     * The INSERT attributes, plus the dual-write projection of the `value` it writes.
     * Runs after the creating event and every listener, right before the statement.
     *
     * @return array<string, mixed>
     */
    protected function getAttributesForInsert()
    {
        $this->lockStorageAgain();
        return ValueWriter::projectStatement($this, parent::getAttributesForInsert(), true);
    }

    /**
     * The public `value` (hybrid storage, Services\Storage\PublicValueResolver): the stored JSON
     * for a table not reading physical (as the json cast returned it); on a table reading
     * physical, reconstructed from the typed columns, value_original and the retained JSON.
     * Writing `value` is unchanged (json cast).
     *
     * @param mixed $raw
     * @return mixed
     */
    public function getValueAttribute($raw)
    {
        // "value" is read for every column of every row (getValue, the label, the grid, the board) and each read
        // used to decode the json again and, on a table reading the typed columns, rebuild it from them (ISS00064:
        // the lists of a converted table were 80-100 ms slower). What the row gives does not change while the
        // stored json, the json it was loaded with, and the other attributes do not: kept for this instance.
        $signature = [$raw, $this->original['value'] ?? null, $this->exists, count($this->attributes)];
        if ($this->publicValueMemo !== null && $this->publicValueMemo[0] === $signature) {
            return $this->publicValueMemo[1];
        }
        $public = $this->resolvePublicValue($raw);
        $this->publicValueMemo = [$signature, $public];
        return $public;
    }

    /**
     * @var array{0: array<int, mixed>, 1: mixed}|null the last public value of getValueAttribute() and what it was
     *      made from; forgotten when an attribute is set (setAttribute, setRawAttributes, setStorageAttribute)
     */
    protected $publicValueMemo;

    /**
     * @param string $key
     * @param mixed $value
     * @return mixed
     */
    public function setAttribute($key, $value)
    {
        $this->publicValueMemo = null;
        if ($key === 'value') {
            $this->valueAssigned = true;
        }
        return parent::setAttribute($key, $value);
    }

    /**
     * @var bool whether `value` was assigned since the row was loaded. A row of a table whose JSON keeps no copy of the
     *      single-valued columns that is emptied of them has the same JSON as before ({}): only this tells it from a
     *      row as it was loaded, whose values are in its typed columns (assignedValueDiffers)
     */
    private $valueAssigned = false;

    /**
     * Whether an assigned `value` is not the one the row was loaded with, its typed columns included (loadedValue), on
     * a table whose JSON keeps no copy of the single-valued columns. Every other table and row: no.
     */
    private function assignedValueDiffers(): bool
    {
        return $this->valueAssigned && $this->exists && array_key_exists('value', $this->original)
            && \Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($this->custom_table)
            && !$this->isLoadedValue();
    }

    /**
     * Whether `value` is the one the row was loaded with, its typed columns included (loadedValue). A number and its
     * text are the same (a typed column gives back a number of a text column as its text); two texts only when they are
     * equal: "01" is not "1", "1.10" not "1.1" (as == of PHP would have it).
     */
    private function isLoadedValue(): bool
    {
        $current = \Exceedone\Exment\Services\Storage\Projection::decode($this->attributes['value'] ?? null) ?? [];
        return self::comparable($current) === self::comparable($this->loadedValue() ?? []);
    }

    /**
     * A decoded value for ===: the numbers and yes / no as texts, the keys of the arrays sorted.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function comparable($value)
    {
        if (is_array($value)) {
            ksort($value);
            return array_map(fn ($v) => self::comparable($v), $value);
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return is_int($value) || is_float($value) ? json_encode($value) : $value;
    }

    /**
     * @param array<string, mixed> $attributes
     * @param bool $sync
     * @return $this
     */
    public function setRawAttributes(array $attributes, $sync = false)
    {
        $this->publicValueMemo = null;
        $this->readWhen = \Exceedone\Exment\Services\Storage\TableStorage::learned($this->getTable());
        $this->shownWithoutTyped = false;
        $this->shownFromTyped = false;
        $this->rowReadAgain = false;
        $this->valueAssigned = false;
        return parent::setRawAttributes($attributes, $sync);
    }

    /**
     * The row as loaded again: nothing is assigned.
     *
     * @return $this
     */
    public function discardChanges()
    {
        $this->publicValueMemo = null;
        $this->valueAssigned = false;
        return parent::discardChanges();
    }

    /**
     * @param mixed $raw
     * @return mixed
     */
    private function resolvePublicValue($raw)
    {
        $json = $raw === null ? null : (is_array($raw) ? $raw : $this->fromJson($raw));
        if (!is_array($json) && $json !== null) {
            return $json;
        }
        // the table and what its rows need (the typed columns, the encrypted columns ...) once per row, and those
        // worked out once per table (PublicValueResolver::plan), not once per row and per use (ISS00064)
        $table = $this->custom_table;
        if (!($table instanceof CustomTable)) {
            $this->storageReadsPhysical = false;
            return $json;
        }
        $plan = \Exceedone\Exment\Services\Storage\PublicValueResolver::plan($table);
        // the answer of storageReadsPhysical() is kept for the instance, as it was
        if ($this->storageReadsPhysical === null) {
            $this->storageReadsPhysical = $plan['readsPhysical'];
        }
        $public = \Exceedone\Exment\Services\Storage\PublicValueResolver::resolveWith($this, $json, $plan);
        // the encrypted columns are read as their plain values (ISS00148). This accessor takes the
        // place of the json cast, where castAttribute() does it, so it is done here as well: for the
        // stored json, and for a table reading physical (its typed columns hold the encrypted text).
        if (is_array($public) && count($plan['encrypted']) > 0
            && ((is_string($raw) && str_contains($raw, \Exceedone\Exment\Services\Encryption\EncryptedValue::PREFIX))
                || $this->storageReadsPhysical || $plan['wayBack'])) {
            $public = \Exceedone\Exment\Services\Encryption\EncryptedColumns::decryptNamed($public, $plan['encrypted']);
        }
        // a decimal stored in the exponent form by an earlier version ("5.0E-5", Decimal::saving through strval) is read
        // as plain text ("0.00005"): the list, the record, the form, the API, the exports and the documents show the
        // number, with no change to the stored data
        if (is_array($public)) {
            foreach ($plan['decimals'] as $name) {
                if (isset($public[$name])) {
                    $public[$name] = \Exceedone\Exment\Services\DecimalText::plainIfExponent($public[$name]);
                }
            }
        }
        return $public;
    }

    /** @var bool|null memo of storageReadsPhysical() for this instance */
    protected $storageReadsPhysical;

    /** Whether this record's table reads physical (from the cached table model; memoized). */
    public function storageReadsPhysical(): bool
    {
        if ($this->storageReadsPhysical === null) {
            $table = $this->custom_table;
            $this->storageReadsPhysical = $table instanceof CustomTable
                && \Exceedone\Exment\Services\Storage\PublicValueResolver::plan($table)['readsPhysical'];
        }
        return $this->storageReadsPhysical;
    }

    /**
     * Whether `value` was assigned in memory since the row was loaded. The same text: no (the usual case, no decoding).
     * A different text is compared decoded: the same JSON written another way (MySQL gives a JSON column back with
     * spaces, `{"a": 1}`, while Exment encodes `{"a":1}`) is no change.
     */
    public function valueChangedInMemory(): bool
    {
        $current = $this->attributes['value'] ?? null;
        $original = $this->original['value'] ?? null;
        if ($current === $original) {
            return $this->assignedValueDiffers();
        }
        if (!is_string($current) || !is_string($original)) {
            return true;
        }
        // MySQL also gives the keys of a JSON object back in its own order: compared without the order of the keys
        return static::sortedJson(\Exceedone\Exment\Services\Storage\Projection::decode($current))
            !== static::sortedJson(\Exceedone\Exment\Services\Storage\Projection::decode($original))
            || $this->assignedValueDiffers();
    }

    /**
     * A decoded JSON value with the keys of its objects sorted (a list keeps its order).
     *
     * @param mixed $value
     * @return mixed
     */
    protected static function sortedJson($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $sorted = array_map(fn ($v) => static::sortedJson($v), $value);
        if (!array_is_list($sorted)) {
            ksort($sorted);
        }
        return $sorted;
    }

    /** @return \Exceedone\Exment\Services\Storage\DualWriteContext|null */
    public function storageWriteContext()
    {
        return $this->storageWriteContext;
    }

    /**
     * Set an internal storage attribute (typed column / value_original) for the save in progress
     * and make sure it is part of the statement even when the loaded value is the same.
     *
     * @param mixed $value
     */
    public function setStorageAttribute(string $name, $value): void
    {
        $this->publicValueMemo = null;
        $this->attributes[$name] = $value;
        unset($this->original[$name]);
    }

    /**
     * JSON text in the same encoding the `value` column gets (the model's json cast).
     *
     * @param array<string, mixed> $value
     */
    public function encodeStorageJson(array $value): string
    {
        return $this->asJson($value);
    }

    /**
     * The `value` this row was loaded with (its raw original), in the stored form, for the places that compare with
     * what is saved rather than read the `value` accessor (the text kept when a form leaves it, the comment before an
     * edit, the login values of a demo, the label before a save): on a table whose JSON keeps no copy of a
     * single-valued column (ShadowlessRead), completed from the typed columns the row was loaded with
     * (PublicValueResolver::withLoadedTyped). Every other table: the raw original decoded, as before.
     *
     * @return array<string, mixed>|null
     */
    public function loadedValue(): ?array
    {
        $raw = $this->getRawOriginal('value');
        $json = \Exceedone\Exment\Services\Storage\Projection::decode($raw);
        if (!\Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($this->custom_table)) {
            return $json;
        }
        return \Exceedone\Exment\Services\Storage\PublicValueResolver::withLoadedTyped($this, $json);
    }

    /**
     * The row as loaded becomes the row as it is now. On a table whose JSON keeps no copy of the single-valued columns
     * the row as stored is the JSON without them (Exment never writes them there), not the whole `value` in memory: a
     * "saved" event that syncs it (savedValue) and a save made again from the events of the row (a plugin, a notify)
     * would otherwise take those keys for a change made outside Exment and be
     * refused. Every other table: as before.
     *
     * @return $this
     */
    public function syncOriginal()
    {
        parent::syncOriginal();
        // only during a save without the JSON copy (its own events): a row read from the database (newFromBuilder syncs
        // it too) keeps its stored text as it is, so a key written around Exment is still found by the next save
        $context = $this->storageWriteContext;
        if ($context !== null && $context->shadowFree() && $this->exists && array_key_exists('value', $this->original)) {
            $table = $context->table();
            $json = \Exceedone\Exment\Services\Storage\Projection::decode($this->original['value']);
            $stripped = is_array($json) ? (\Exceedone\Exment\Services\Storage\Projection::withoutTyped($table, $json) ?? []) : null;
            if ($stripped !== null && count($stripped) !== count((array)$json)) {
                $this->original['value'] = count($stripped) === 0 ? '{}' : $this->encodeStorageJson($stripped);
                $this->publicValueMemo = null;
            }
        }
        return $this;
    }

    /**
     * Whether an attribute is as the row was loaded. `value` of a table whose JSON keeps no copy of the single-valued
     * columns: the row as stored is its JSON without them (and, after a save of this instance, the JSON that save
     * wrote), while `value` in memory is whole; it is unchanged when it equals the row as loaded completed from its
     * typed columns (loadedValue). Without this a row saved once stays "changed" for ever, and a save made again from
     * its own events (a plugin, a notify) is a change each time. Every other attribute and table: as before.
     *
     * @param string $key
     * @return bool
     */
    public function originalIsEquivalent($key)
    {
        if ($key === 'value' && $this->exists && array_key_exists('value', $this->original)
            && \Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($this->custom_table)) {
            if ($this->isLoadedValue()) {
                return true;
            }
            // the same JSON as stored, but emptied of its single-valued columns: a change
            if ($this->valueAssigned) {
                return false;
            }
        }
        return parent::originalIsEquivalent($key);
    }

    /**
     * A copy of the row not saved yet (the form of a new row made from another: create?copy_id=). The `value` of a new
     * row is the JSON being written; on a table whose JSON keeps no copy of the single-valued columns, the copy gets
     * them from the typed columns the row was loaded with (loadedValue, as the JSON copy would hold them), and not the
     * typed columns themselves: the save of the copy writes them from its JSON. Every other table: as before.
     *
     * @param array<int, string>|null $except
     * @return static
     */
    public function replicate(?array $except = null)
    {
        $copy = parent::replicate($except);
        if (!$this->exists || !\Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($this->custom_table)) {
            return $copy;
        }
        $value = $this->loadedValue();
        foreach (\Exceedone\Exment\Services\Storage\PublicValueResolver::plan($this->custom_table)['typed'] as $c) {
            unset($copy->attributes[$c['pcol']]);
        }
        unset($copy->attributes[\Exceedone\Exment\Services\Storage\PhysicalNaming::VALUE_ORIGINAL]);
        if (array_key_exists('value', $copy->attributes)) {
            $copy->attributes['value'] = $value === null ? null : $this->encodeStorageJson($value);
        }
        $copy->publicValueMemo = null;
        return $copy;
    }

    /**
     * The "before" of the revision: on a table whose JSON keeps no copy of a single-valued column, the value the row
     * was loaded with is completed from its typed columns (ShadowlessRead), as the JSON copy would have it.
     *
     * @return array<string, mixed>
     */
    protected function revisionOriginalData(): array
    {
        return $this->withLoadedTypedValue($this->original);
    }

    /**
     * The revision of the delete and of the restore: the whole value too (the row is not saved, so nothing has put its
     * typed columns in `value`). A `value` assigned and not saved is whole already: a column taken out of it stays out.
     *
     * @return array<string, mixed>
     */
    protected function revisionUnsavedData(): array
    {
        return $this->valueAssigned ? $this->attributes : $this->withLoadedTypedValue($this->attributes);
    }

    /**
     * @param array<string, mixed> $data the attributes of this row, or its original ones
     * @return array<string, mixed> with `value` completed from the typed columns the row was loaded with
     */
    private function withLoadedTypedValue(array $data): array
    {
        if (!array_key_exists('value', $data) || !\Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($this->custom_table)) {
            return $data;
        }
        $json = \Exceedone\Exment\Services\Storage\Projection::decode($data['value']);
        $completed = \Exceedone\Exment\Services\Storage\PublicValueResolver::withLoadedTyped($this, $json);
        if (is_array($completed) && $completed !== $json) {
            $data['value'] = $this->encodeStorageJson($completed);
        }
        return $data;
    }

    // @phpstan-ignore-next-line
    protected $keepRevisionOf = ['value'];

    // @phpstan-ignore-next-line
    protected $keepRevisionOfTrigger = ['deleted_at' => 'value'];

    /**
     * remove_file_columns.
     * default flow, if file column is empty, set original value.
     */

    // @phpstan-ignore-next-line
    protected $remove_file_columns = [];

    /**
     * disabled saving event.
     * if true, disable.
     */

    // @phpstan-ignore-next-line
    protected $disable_saving_event = false;

    /**
     * disabled saved event.
     * if true, disable.
     */

    // @phpstan-ignore-next-line
    protected $disable_saved_event = false;

    /**
     * set value directly without processing.
     * if true, skip saving event without revision.
     */

    // @phpstan-ignore-next-line
    protected $restore_revision = false;

    /**
     * saved notify.
     * if false, don't notify
     */

    // @phpstan-ignore-next-line
    protected $saved_notify = true;

    /**
     * already_updated.
     * if true, not call saved event again.
     */

    // @phpstan-ignore-next-line
    protected $already_updated = false;

    /**
     * Saved as a draft of an AI worker (BYO AI, Services\AiAgent\AiAgentChildren): the saving tells
     * nobody (no notification, no plugin "saved", no mention, no automation).
     *
     * @var bool
     */
    protected $ai_draft = false;

    /**
     * label work.
     * get label only first time.
     */

    // @phpstan-ignore-next-line
    protected $_label;

    /**
     * file uuids.
     * *NOW only use edtitor images
     */

    // @phpstan-ignore-next-line
    protected $file_uuids = [];

    /**
     * result validate destroy.
     * if true, pass validate destroy
     */

    // @phpstan-ignore-next-line
    protected $validation_destroy = false;

    /**
     * Create a new Eloquent model instance.
     *
     * @param  array  $attributes
     * @return void
     */

    // @phpstan-ignore-next-line
    public function __construct(array $attributes = [])
    {
        // set parent_id for org
        if ($this->custom_table->table_name == SystemTableName::ORGANIZATION) {
            // treeview
            $this->titleColumn = 'label';
            $this->orderColumn = 'id';
            // the same for every organization: read once in a request (cleared with the other request sessions)
            $custom_table = $this->custom_table;
            $this->parentColumn = System::requestSession(Define::SYSTEM_KEY_SESSION_ORGANIZATION_PARENT_INDEX, function () use ($custom_table) {
                return CustomColumn::getEloquent('parent_organization', $custom_table)->getIndexQueryKey();
            });
        }

        parent::__construct($attributes);
    }


    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOneOrMany<WorkflowValue, $this, WorkflowValue|null>
     */
    public function workflow_value()
    {
        return $this->hasOne(WorkflowValue::class, 'morph_id')
            ->where('morph_type', $this->custom_table->table_name)
            ->where('latest_flg', true)
            ->orderBy('updated_at', 'desc')
        ;
    }

    /**
     * Get all workflow values
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<WorkflowValue, $this>
     */
    public function workflow_values()
    {
        return $this->hasMany(WorkflowValue::class, 'morph_id')
            ->where('morph_type', $this->custom_table->table_name);
    }


    // @phpstan-ignore-next-line
    public function getLabelAttribute()
    {
        if (is_null($this->_label)) {
            $this->_label = $this->getLabel();
        }
        return $this->_label;
    }


    // @phpstan-ignore-next-line
    public function getCustomTableAttribute()
    {
        // return resuly using cache
        return CustomTable::getEloquent($this->custom_table_name);
    }


    // @phpstan-ignore-next-line
    public function getDeletedUserAttribute()
    {
        return $this->getUser('deleted_user_id');
    }

    // @phpstan-ignore-next-line
    public function getDeletedUserValueAttribute()
    {
        return $this->getUserValue('deleted_user_id');
    }

    // @phpstan-ignore-next-line
    public function getDeletedUserTagAttribute()
    {
        return $this->getUser('deleted_user_id', true);
    }

    // @phpstan-ignore-next-line
    public function getDeletedUserAvatarAttribute()
    {
        return $this->getUser('deleted_user_id', true, true);
    }

    // @phpstan-ignore-next-line
    public function getValidationDestroy()
    {
        return $this->validation_destroy;
    }

    // @phpstan-ignore-next-line
    public function setValidationDestroy($value)
    {
        $this->validation_destroy = $value;
    }

    /**
     * Whether this model disable delete
     *
     * @return boolean
     */
    public function getDisabledDeleteAttribute()
    {
        return $this->enableDelete(true) !== true;
    }


    // @phpstan-ignore-next-line
    public function getWorkflowStatusAttribute()
    {
        if (is_null(Workflow::getWorkflowByTable($this->custom_table))) {
            return null;
        }

        return isset($this->workflow_value) ? $this->workflow_value->workflow_status_cache : null;
    }


    // @phpstan-ignore-next-line
    public function getWorkflowStatusNameAttribute()
    {
        if (isset($this->workflow_status)) {
            return $this->workflow_status->status_name;
        }

        // get workflow
        $workflow = isset($this->workflow_value) ? $this->workflow_value->workflow_cache : null;
        if (!isset($workflow)) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
        }
        if (isset($workflow)) {
            return $workflow->start_status_name;
        }

        return null;
    }

    /**
     * Get workflow status tag. Please escape workflow_status_name
     */

    // @phpstan-ignore-next-line
    public function getWorkflowStatusTagAttribute()
    {
        $icon = ' <i class="fa fa-lock" aria-hidden="true" data-bs-toggle="tooltip" title="' . esc_html(exmtrans('workflow.message.locked')) . '"></i>';
        return esc_html($this->workflow_status_name) .
            ($this->lockedWorkflow() ? $icon : '');
    }


    // @phpstan-ignore-next-line
    public function getWorkflowWorkUsersAttribute()
    {
        $workflow_actions = $this->getWorkflowActions(false, true);

        $result = collect();
        foreach ($workflow_actions as $workflow_action) {
            $result = \Exment::uniqueCustomValues(
                $result,
                $workflow_action->getAuthorityTargets($this, WorkflowGetAuthorityType::CURRENT_WORK_USER)
            );
        }

        return $result;
    }


    // @phpstan-ignore-next-line
    public function getWorkflowWorkUsersTagAttribute()
    {
        $users = $this->workflow_work_users;

        return collect($users)->map(function ($user) {
            if (is_string($user)) {
                return $user;
            }
            return getUserName($user, true, true);
        })->implode('');
    }

    // value_authoritable. it's all role data.

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<CustomValueAuthoritable, $this>
     */
    public function custom_value_authoritables()
    {
        return $this->hasMany(CustomValueAuthoritable::class, 'parent_id')
            ->where('parent_type', $this->custom_table_name);
    }

    // user value_authoritable. it's all role data. only filter morph_type

    // @phpstan-ignore-next-line
    public function value_authoritable_users()
    {
        return $this->morphToMany(getModelName(SystemTableName::USER), 'parent', 'custom_value_authoritables', 'parent_id', 'authoritable_target_id')
            ->withPivot('authoritable_target_id', 'authoritable_user_org_type', 'authoritable_type')
            ->wherePivot('authoritable_user_org_type', SystemTableName::USER)
        ;
    }

    // user value_authoritable. it's all role data. only filter morph_type

    // @phpstan-ignore-next-line
    public function value_authoritable_organizations()
    {
        return $this->morphToMany(getModelName(SystemTableName::ORGANIZATION), 'parent', 'custom_value_authoritables', 'parent_id', 'authoritable_target_id')
            ->withPivot('authoritable_target_id', 'authoritable_user_org_type', 'authoritable_type')
            ->wherePivot('authoritable_user_org_type', SystemTableName::ORGANIZATION)
        ;
    }


    /**
     * Get dynamic relation value for custom value.
     *
     * @param int $custom_relation_id
     * @param boolean $isCallAsParent
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany|\Illuminate\Database\Eloquent\Relations\MorphMany|\Illuminate\Database\Eloquent\Relations\BelongsTo
     */

    // @phpstan-ignore-next-line
    public function getDynamicRelationValue(int $custom_relation_id, bool $isCallAsParent)
    {
        $relation = CustomRelation::getEloquent($custom_relation_id);
        return $relation->getDynamicRelationValue($this, $isCallAsParent);
    }


    // get whether workflow is completed

    // @phpstan-ignore-next-line
    public function isWorkflowCompleted()
    {
        $workflow_value = $this->workflow_value;

        // get current status etc
        $workflow_status = isset($workflow_value) ? $workflow_value->workflow_status_cache : null;

        if (isset($workflow_status)) {
            return $workflow_status->completed_flg == 1;
        }

        return false;
    }


    // get workflow actions which has authority
    // $ignoreExecuted: leave out the actions the login user already executed in a step that
    // waits for several approvers (WorkflowValue::isAlreadyExecuted()).

    // @phpstan-ignore-next-line
    public function getWorkflowActions($onlyHasAuthority = false, $ignoreNextWork = false, $ignoreExecuted = false)
    {
        $workflow_value = $this->workflow_value;

        // get workflow.
        $workflow = isset($workflow_value) ? $workflow_value->workflow_cache : null;
        if (!isset($workflow)) {
            $workflow = Workflow::getWorkflowByTable($this->custom_table);
        }

        if (!isset($workflow)) {
            return collect();
        }

        // get current status etc
        $workflow_status = isset($workflow_value) ? $workflow_value->workflow_status_cache : null;

        // get matched actions
        $workflow_actions = $workflow
            ->workflow_actions_cache
            ->filter(function ($workflow_action) use ($workflow_status) {
                if (!isset($workflow_status)) {
                    return $workflow_action->status_from == Define::WORKFLOW_START_KEYNAME;
                }
                return $workflow_action->status_from == $workflow_status->id;
            });

        // check authority
        if ($onlyHasAuthority) {
            $workflow_actions = $workflow_actions->filter(function ($workflow_action) {
                // has authority, and has MatchedCondtionHeader.
                return $workflow_action->hasAuthority($this) && !is_null($workflow_action->getMatchedCondtionHeader($this));
            });
        }

        if ($ignoreNextWork) {
            $workflow_actions = $workflow_actions->filter(function ($workflow_action) {
                return !boolval($workflow_action->ignore_work);
            });
        }

        // A step that waits for several approvers keeps its status until the last of them acts.
        // The ones who already did have nothing left to run: the task list leaves them out
        // (WorkflowTaskService) and the action modal offers them no submit. Executing again
        // only recorded the same approval twice.
        if ($ignoreExecuted && !is_null($login_user = \Exment::user())) {
            $workflow_actions = $workflow_actions->filter(function ($workflow_action) use ($login_user) {
                return !WorkflowValue::isAlreadyExecuted($workflow_action->id, $this, $login_user->base_user);
            });
        }

        return $workflow_actions;
    }

    /**
     * get workflow histories
     *
     * @return Collection
     */

    // @phpstan-ignore-next-line
    public function getWorkflowHistories($appendsStatus = false)
    {
        $workflow_values = WorkflowValue::where('morph_type', $this->custom_table->table_name)
            ->where('morph_id', $this->id)
            ->orderby('workflow_values.created_at', 'desc')
            ->get();


        if (!$appendsStatus) {
            return $workflow_values;
        }

        $results = [];
        foreach ($workflow_values as $v) {
            $v->append('created_user');
            if (isset($v->workflow_action)) {
                $v->workflow_action->append('status_from_name');
                $v->workflow_action->status_from_to_name = exmtrans('workflow.status_from_to_format', optional($v->workflow_action_cache)->status_from_name, $v->workflow_status_name);
            }

            $results[] = $v->toArray();
        }

        /** @var Collection $collection */

        // @phpstan-ignore-next-line
        $collection = collect($results);
        return $collection;
    }

    /**
     * get or set remove_file_columns
     */

    // @phpstan-ignore-next-line
    public function remove_file_columns($key = null)
    {
        // get
        if (!isset($key)) {
            return $this->remove_file_columns;
        }

        // set
        $this->remove_file_columns[] = $key;
        return $this;
    }

    /**
     * get or set file_uuids
     */

    // @phpstan-ignore-next-line
    public function file_uuids($key = null)
    {
        // get
        if (!isset($key)) {
            return $this->file_uuids;
        }

        // set
        $this->file_uuids[] = $key;
        return $this;
    }


    // @phpstan-ignore-next-line
    public function saved_notify($disable_saved_notify)
    {
        $this->saved_notify = $disable_saved_notify;
        return $this;
    }


    /**
     * Save as a draft of an AI worker (BYO AI): the saving tells nobody.
     *
     * @return $this
     */
    public function ai_draft(bool $ai_draft = true)
    {
        $this->ai_draft = $ai_draft;
        if ($ai_draft) {
            $this->saved_notify = false;
        }
        return $this;
    }

    // @phpstan-ignore-next-line
    public function disable_saving_event($disable_saving_event)
    {
        $this->disable_saving_event = $disable_saving_event;
        return $this;
    }

    // @phpstan-ignore-next-line
    public function disable_saved_event($disable_saved_event)
    {
        $this->disable_saved_event = $disable_saved_event;
        return $this;
    }

    // @phpstan-ignore-next-line
    public function restore_revision($restore_revision = true)
    {
        $this->restore_revision = $restore_revision;
        return $this;
    }

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($model) {
            // Before anything else, and before any early return: the comment
            // body still in the database is about to be overwritten, and the
            // mention notifier needs it to tell a newly written name from one
            // the reader has already been told about.
            $model->rememberPreviousCommentText();

            if ($model->disable_saving_event) {
                // W6: a save that skips ValueWriter::prepare - observation only, before its SQL
                ValueWriteObservation::emit(ValueWriteObservation::save(ValueWriteObservation::KIND_SAVING_DISABLED, $model));
                // the encrypted columns are written encrypted, whatever saves the row (ISS00148)
                \Exceedone\Exment\Services\Encryption\EncryptedColumns::encryptForSave($model);
                return;
            }

            if (!$model->restore_revision) {
                $events = $model->exists ? CustomOperationType::UPDATE : CustomOperationType::CREATE;
                // call create or update trigger operations
                CustomOperation::operationExecuteEvent($events, $model);

                // call saving trigger plugins
                Plugin::pluginExecuteEvent(PluginEventTrigger::SAVING, $model->custom_table, [
                    'custom_table' => $model->custom_table,
                    'custom_value' => $model,
                ]);

                // the number and the due date of a sales document saved with them empty (ISS02990)
                \Exceedone\Exment\Services\Document\DocumentAutoValues::fill($model);

                // re-get field data --------------------------------------------------
                $model->prepareValue();
            } else {
                // W6: the revision value as it is, no ValueWriter::prepare - observation only, before its SQL
                ValueWriteObservation::emit(ValueWriteObservation::save(ValueWriteObservation::KIND_RESTORE_REVISION, $model));
            }

            // the encrypted columns are written encrypted (ISS00148), the revision too
            \Exceedone\Exment\Services\Encryption\EncryptedColumns::encryptForSave($model);

            // prepare revision
            $model->preSave();
        });
        static::created(function ($model) {
            $model->savedEvent(true);
        });
        static::updated(function ($model) {
            $model->savedEvent(false);
        });
        static::saved(function ($model) {
            // the kept dashboard aggregations of the table are aggregated again
            SummaryCache::touch($model->custom_table);

            // a line of a sales document: the totals of its document again (ISS02990)
            \Exceedone\Exment\Services\Document\DocumentAutoValues::afterLine($model);

            // The mention notifier is not always reached: savedEvent() bails out
            // when disable_saved_event is set, and a save with nothing dirty
            // never fires updated at all. A snapshot left behind would become
            // the answer for the next save of the same instance, which is a
            // different save entirely. This event does run in all of those
            // cases, and by the time it runs the notifier has already had its
            // turn.
            $model->forgetPreviousCommentText();
        });

        static::deleting(function ($model) {
            $deleteForce = boolval(config('exment.delete_force_custom_value', false));

            if ($deleteForce) {
                $model->forceDeleting = true;
            }

            // delete hard
            if ($model->isForceDeleting()) {
                $model->deleteFile();
                $model->deleteRelationValues();
            }
            // Execute only not force deleting
            else {
                // Delete only children.
                $model->deleteChildrenValues();

                // the row itself is moved to the trash by runSoftDelete(), with one UPDATE and
                // without saving it again: its values stay as they are (ISS03092)
            }
        });

        static::deleted(function ($model) {
            // a hard delete does not save the row first
            SummaryCache::touch($model->custom_table);

            // a line of a sales document deleted: the totals of its document again (ISS02990)
            \Exceedone\Exment\Services\Document\DocumentAutoValues::afterLine($model);

            // call deleted event plugins
            Plugin::pluginExecuteEvent(PluginEventType::DELETED, $model->custom_table, [
                'custom_table' => $model->custom_table,
                'custom_value' => $model,
                'force_delete' => $model->isForceDeleting(),
            ]);

            // Delete file hard delete
            if ($model->isForceDeleting()) {
                // Execute notify if delete_force_custom_value is true
                if ($model->saved_notify && boolval(config('exment.delete_force_custom_value', false))) {
                    $model->notify(NotifySavedType::DELETE);
                }
                $model->postForceDelete();
                // for the plugins and the applications (ISS00334): every way a row is deleted for good
                event(new \Exceedone\Exment\Events\CustomValueForceDeleted($model));
                return;
            }

            $model->preSave(false);
            $model->postDelete();

            if ($model->saved_notify) {
                $model->notify(NotifySavedType::DELETE);
            }
        });

        static::restored(function ($model) {
            $model->restoreChildrenValues();

            // restore() does not save the row again (ISS03092): what the save did for a restore
            // is done here. The revision of the restore, the kept aggregations, the totals of a
            // sales document of a line, the caches of the table.
            $model->preSave(false);
            $model->postRestore();

            SummaryCache::touch($model->custom_table);
            \Exceedone\Exment\Services\Document\DocumentAutoValues::afterLine($model);
            static::callClearCache();

            // for the plugins and the applications (ISS00334): every way a row comes back from the trash
            event(new \Exceedone\Exment\Events\CustomValueRestored($model));
        });

        static::addGlobalScope(new CustomValueModelScope());
    }

    /**
     * Move the row to the trash with one UPDATE: deleted_at, updated_at, deleted_user_id and
     * updated_user_id (ISS03092).
     *
     * The row is not saved again, so its values are kept as they are: the saving of each column
     * (a number, a date, yes/no, "the date of the save") does not run, nor the data operations
     * and the plugins of a save, nor the revision of a save. The deleting and deleted events run
     * as before (the children, the revision of the delete, the notification, the plugins).
     *
     * @return void
     */
    protected function runSoftDelete()
    {
        $query = $this->newModelQuery()->where($this->getKeyName(), $this->getKeyForSaveQuery());

        $columns = $this->trashColumns(true);
        $query->update($columns);

        $this->syncOriginalAttributes(array_keys($columns));

        $this->fireModelEvent('trashed', false);
    }

    /**
     * Bring the row back from the trash with one UPDATE: deleted_at and deleted_user_id are
     * emptied, updated_at and updated_user_id set (ISS03092). The row is not saved again, so its
     * values are kept as they are. The restoring and restored events run as before.
     *
     * @return bool
     */
    public function restore()
    {
        if ($this->fireModelEvent('restoring') === false) {
            return false;
        }

        $query = $this->newModelQuery()->where($this->getKeyName(), $this->getKeyForSaveQuery());

        $columns = $this->trashColumns(false);
        $query->update($columns);

        $this->exists = true;
        $this->syncOriginalAttributes(array_keys($columns));

        $this->fireModelEvent('restored', false);

        return true;
    }

    /**
     * The columns written when the row goes to the trash or comes back from it, set on the model
     * too: deleted_at and deleted_user_id (the time and the user, or empty), updated_at and
     * updated_user_id as a save sets them.
     *
     * @param bool $trash
     * @return array<string, mixed>
     */
    protected function trashColumns(bool $trash): array
    {
        $time = $this->freshTimestamp();
        $user_id = \Exment::getUserId();

        $this->{$this->getDeletedAtColumn()} = $trash ? $time : null;
        $this->deleted_user_id = $trash ? $user_id : null;
        $columns = [
            $this->getDeletedAtColumn() => $trash ? $this->fromDateTime($time) : null,
            'deleted_user_id' => $trash ? $user_id : null,
        ];

        if ($this->usesTimestamps() && !is_null($this->getUpdatedAtColumn())) {
            $this->{$this->getUpdatedAtColumn()} = $time;
            $columns[$this->getUpdatedAtColumn()] = $this->fromDateTime($time);
        }

        // as a save sets it (ModelBase::setUser)
        if ($this->saving_users && !is_nullorempty($user_id)) {
            $this->updated_user_id = $user_id;
            $columns['updated_user_id'] = $user_id;
        }

        return $columns;
    }

    /**
     * Call saved event
     *
     * @param bool $isCreate
     * @return void
     */
    protected function savedEvent($isCreate)
    {
        if ($this->disable_saved_event) {
            return;
        }

        // a draft of an AI worker (BYO AI) tells nobody; the first saving by a person after it is
        // told as the row being made
        $draft = boolval($this->ai_draft);
        $proceeded = !$isCreate && !$draft && \Exceedone\Exment\Services\AiAgent\AiAgentChildren::proceeded($this);

        // save file value
        $this->setFileValue();

        // call plugins
        if (!$draft) {
            Plugin::pluginExecuteEvent(PluginEventTrigger::SAVED, $this->custom_table, [
                'custom_table' => $this->custom_table,
                'custom_value' => $this,
            ]);
        }

        $this->savedValue();

        // a comment naming a person tells that person
        if (!$draft) {
            $this->notifyMentionedUsersInComment($isCreate || $proceeded);
        }

        if ($isCreate) {
            // save Authoritable
            CustomValueAuthoritable::setValueAuthoritable($this);

            // save external Authoritable
            CustomValueAuthoritable::setValueAuthoritableEx($this, ShareTrigger::CREATE);

            // send notify
            if (!$draft) {
                $this->notify(NotifySavedType::CREATE);
            }

            // set revision
            $this->postCreate();
        } else {
            // Only call already_updated is false
            if (!$this->already_updated) {
                // save external Authoritable
                CustomValueAuthoritable::setValueAuthoritableEx($this, ShareTrigger::UPDATE);

                // send notify
                if (!$draft) {
                    $this->notify($proceeded ? NotifySavedType::CREATE : NotifySavedType::UPDATE);
                }
            }

            // set revision
            $this->postSave();
        }

        // the automations started by a save (ISS00165): only while the feature is used, only the
        // flows turned on; an error of a flow is logged and does not stop the save
        if (!$draft && ($isCreate || !$this->already_updated)) {
            \Exceedone\Exment\Services\Automation\Triggers::recordSaved($this, $isCreate || $proceeded);
        }
    }

    /**
     * Validator before saving.
     * Almost multiple columns validation
     *
     * @param array $input laravel-admin input
     * @return mixed
     */

    // @phpstan-ignore-next-line
    public function validateSaving($input, array $options = [])
    {
        $options = array_merge([
            'asApi' => false,
            'appendErrorAllColumn' => true,
            'column_name_prefix' => null,
            'uniqueCheckSiblings' => [], // unique validation Siblings
            'calledType' => null, // Whether this validation is called.
        ], $options);

        // validate multiple column set is unique
        $errors = $this->custom_table->validatorUniques($input, $this, $options);

        $errors = array_merge($this->custom_table->validatorCompareColumns($input, $this, $options), $errors);

        $errors = array_merge($this->custom_table->validatorLock($input, $this, $options['asApi']), $errors);

        // call plugin validator
        $errors = array_merge_recursive($errors, $this->custom_table->validatorPlugin($input, $this, ['called_type' => $options['calledType']]));

        // demo mode: the login ID of a user who can log in stays
        $errors = array_merge($errors, DemoMode::userLoginErrors($this->custom_table, $input, $this, $options));

        // a parent that has its one child already (a relation of one child per parent, ISS02875)
        $errors = array_merge($errors, \Exceedone\Exment\Services\Relation\OneChild::childErrors($this->custom_table, (array) $input, $this, $options));

        return count($errors) > 0 ? $errors : true;
    }

    // re-set field data --------------------------------------------------
    // if user update form and save, but other field remove if not conatins form field, so re-set field before update

    // @phpstan-ignore-next-line
    protected function prepareValue()
    {
        ///// saving event for image, file event
        // https://github.com/z-song/laravel-admin/issues/1024
        // the full snapshot of the value: column saving(), omitted keys from the original (V-3),
        // null keys removed (V-2) - the single-record write point (ValueWriter, B1)
        ValueWriter::prepare($this);
    }

    /**
     * set original data.
     */

    // @phpstan-ignore-next-line
    protected function setAgainOriginalValue(&$value, $original, $custom_column)
    {
        return ValueWriter::takeOriginal($this, $value, $original, $custom_column);
    }

    /**
     * saved file id.
     */

    // @phpstan-ignore-next-line
    protected function setFileValue()
    {
        // if requestsession "file upload uuid"(for set data this value's id and type into files)
        $uuids = System::requestSession(Define::SYSTEM_KEY_SESSION_FILE_UPLOADED_UUID);
        if (isset($uuids)) {
            foreach ($uuids as &$uuid) {
                if (boolval(array_get($uuid, 'setted'))) {
                    continue;
                }
                // get id matching path
                $file = File::getData(array_get($uuid, 'uuid'));
                if (!$file) {
                    continue;
                }
                $value = $file->getCustomValueFromForm($this, $uuid);
                if (is_null($value)) {
                    continue;
                }

                $file->saveCustomValueAndColumn(array_get($value, 'id')?? $this->id, array_get($uuid, 'column_name'), array_get($uuid, 'custom_table'), array_get($uuid, 'replace'));
                $uuid['setted'] = true;
            }
            System::requestSession(Define::SYSTEM_KEY_SESSION_FILE_UPLOADED_UUID, $uuids);
        }
    }

    /**
     * saved value event.
     */

    // @phpstan-ignore-next-line
    protected function savedValue()
    {
        $this->syncOriginal();

        // if already updated, not save again
        if ($this->already_updated) {
            return;
        }

        $columns = $this->custom_table
            ->custom_columns_cache;

        $update_flg = false;
        // loop columns
        foreach ($columns as $custom_column) {
            $column_name = array_get($custom_column, 'column_name');
            // get saved value
            $v = $custom_column->column_item->setCustomValue($this)->saved();

            // if has value, update
            if (isset($v)) {
                $this->setValue($column_name, $v);
                $update_flg = true;
            }
        }
        // if update
        if ($update_flg) {
            $this->already_updated = true;
            $this->save();
        }
    }


    /**
     * delete file and document.
     */

    // @phpstan-ignore-next-line
    public function deleteFile()
    {
        ///// delete file column
        $this->custom_table
            ->custom_columns_cache
            ->filter(function ($custom_column) {
                return ColumnType::isAttachment($custom_column);
            })->each(function ($custom_column) {
                $values = array_get($this->value, $custom_column->column_name);
                if (!$values) {
                    return;
                }

                foreach (toArray($values) as $value) {
                    $file = File::getData($value);
                    if (!$file) {
                        continue;
                    }
                    File::deleteFileInfo($file);
                }
            });


        // Delete Attachment ----------------------------------------------------
        $this->getDocuments()
            ->each(function ($document) {
                $value = array_get($document->value, 'file_uuid');
                if (!$value) {
                    return;
                }

                $file = File::getData($value);
                if (!$file) {
                    return;
                }
                File::deleteDocumentModel($file);
            });
    }


    // notify user --------------------------------------------------

    // @phpstan-ignore-next-line
    public function notify($notifySavedType)
    {
        // if $saved_notify is false, return
        if ($this->saved_notify === false) {
            return;
        }

        $notifies = $this->custom_table->notifies;

        // loop for $notifies
        foreach ($notifies as $notify) {
            $notify->notifyCreateUpdateUser($this, $notifySavedType);
        }
    }

    /**
     * delete relation if record delete
     */

    // @phpstan-ignore-next-line
    protected function deleteRelationValues()
    {
        if (!$this->isForceDeleting()) {
            return;
        }

        $custom_table = $this->custom_table;
        // delete custom relation is 1:n value
        $this->deleteChildrenValues();

        // delete custom relation is n:n value
        $relations = CustomRelation::getRelationsByParent($custom_table, RelationType::MANY_TO_MANY);
        // loop relations
        foreach ($relations as $relation) {
            // ge pivot table
            $pivot_name = $relation->getRelationName();

            // find keys and delete
            \DB::table($pivot_name)
                ->where('parent_id', $this->id)
                ->delete();
        }

        // delete custom relation is n:n value (for children)
        $relations = CustomRelation::getRelationsByChild($custom_table, RelationType::MANY_TO_MANY);
        // loop relations
        foreach ($relations as $relation) {
            // ge pivot table
            $pivot_name = $relation->getRelationName();

            // find keys and delete
            \DB::table($pivot_name)
                ->where('child_id', $this->id)
                ->delete();
        }

        // delete value_authoritables
        CustomValueAuthoritable::deleteValueAuthoritable($this);
        // delete role group
        RoleGroupUserOrganization::deleteRoleGroupUserOrganization($this);

        // remove history if hard deleting
        $this->revisionHistory()->delete();

        // Delete all workflow values
        $this->workflow_values->each(function ($workflow_value) {
            $workflow_value->delete();
        });

        // Feature 1: drop the "seen" marks of this record.
        // WorkflowAction::forwardWorkflowValue() only clears them when an action is executed, so
        // without this a hard-deleted record would leave one row per user in workflow_task_reads with
        // nothing left to point at - and nothing would ever clean them up.
        // withoutGlobalScopes(): the marks of every user have to go, not only those of the one
        // pressing delete. A soft delete deliberately keeps them, so a restore keeps its state.
        WorkflowTaskRead::withoutGlobalScopes()
            ->where('custom_table_id', $custom_table->id)
            ->where('morph_id', $this->id)
            ->delete();

        // ... and if the deleted record IS a user, that user's own marks go with it.
        if ($custom_table->table_name == SystemTableName::USER) {
            WorkflowTaskRead::withoutGlobalScopes()
                ->where('target_user_id', $this->id)
                ->delete();

            // and its LINE link, so that LINE account can be linked to another user.
            // A soft delete keeps it, so a restore keeps the link.
            LineAccountLink::where('user_id', $this->id)->delete();
        }

        // the deleting user sees this record leave their own task list on their very next
        // navbar poll; other users' caches expire within one poll interval. Once the delete has
        // committed, when it runs in a transaction (see
        // WorkflowTaskService::navbarCacheForgetAfterCommit()).
        \Exceedone\Exment\Services\Workflow\WorkflowTaskService::navbarCacheForgetAfterCommit();
    }

    /**
     * Delete the model from the database.
     *
     * @return bool|null
     *
     * @throws \LogicException
     */
    public function delete()
    {
        if(!$this->getValidationDestroy()) {
            $res = Plugin::pluginValidateDestroy($this);
            if (!empty($res)) {
                throw new \Exception(array_get($res, 'message'));
            }
            $this->setValidationDestroy(true);
        }
        parent::delete();
    }

    /**
     * delete relation if record delete
     */

    // @phpstan-ignore-next-line
    protected function deleteChildrenValues()
    {
        $custom_table = $this->custom_table;
        $deleteForce = $this->isForceDeleting();

        // delete custom relation is 1:n value
        $relations = CustomRelation::getRelationsByParent($custom_table, RelationType::ONE_TO_MANY);
        // loop relations
        foreach ($relations as $relation) {
            $this->getChildrenValues($relation, true)
                ->withTrashed()
                ->get()
                ->each(function ($child) use ($deleteForce) {
                    // disable notify
                    $child->saved_notify(false);
                    if ($deleteForce) {
                        $child->forceDelete();
                    } else {
                        if(!$child->getValidationDestroy()) {
                            $res = Plugin::pluginValidateDestroy($child);
                            if (!empty($res)) {
                                throw new \Exception(array_get($res, 'message'));
                            }
                            $child->setValidationDestroy(true);
                        }
                        $child->delete();
                    }
                });
        }
    }

    /**
     * restore relation if record delete
     */

    // @phpstan-ignore-next-line
    protected function restoreChildrenValues()
    {
        $custom_table = $this->custom_table;
        // delete custom relation is 1:n value
        $relations = CustomRelation::getRelationsByParent($custom_table, RelationType::ONE_TO_MANY);
        // loop relations
        foreach ($relations as $relation) {
            $child_table = $relation->child_custom_table;
            // find keys
            getModelName($child_table)::where('parent_id', $this->id)
                ->where('parent_type', $custom_table->table_name)
                ->withTrashed()
                ->update([
                    $this->getDeletedAtColumn() => null,
                    'deleted_user_id' => null,
                ]);
        }
    }

    /**
     * get Authoritable values.
     * this function selects value_authoritable, and get all values.
     */

    // @phpstan-ignore-next-line
    public function getAuthoritable($related_type)
    {
        // check request session for grid.
        $key = sprintf(Define::SYSTEM_KEY_SESSION_GRID_AUTHORITABLE, $this->custom_table->id);
        $reqSessions = System::requestSession($key);

        // If already getting, filter value.
        if (!is_null($reqSessions)) {
            return $reqSessions->filter(function ($value) use ($related_type) {
                $value = (array)$value;
                if ($value['authoritable_user_org_type'] != $related_type) {
                    return false;
                }
                if ($value['parent_id'] != $this->id) {
                    return false;
                }

                // check has user or org id
                if ($related_type == SystemTableName::USER) {
                    return $value['authoritable_target_id'] == \Exment::getUserId();
                } elseif ($related_type == SystemTableName::ORGANIZATION) {
                    $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_custom_value(), JoinedOrgFilterType::ONLY_JOIN);
                    return in_array($value['authoritable_target_id'], \Exment::user()->getOrganizationIdsForQuery($enum));
                }
            });
        }

        // if not get before, now get.
        if ($related_type == SystemTableName::USER) {
            $query = $this
            ->value_authoritable_users()
            ->where('authoritable_target_id', \Exment::getUserId());
        } elseif ($related_type == SystemTableName::ORGANIZATION) {
            $enum = JoinedOrgFilterType::getEnum(System::org_joined_type_custom_value(), JoinedOrgFilterType::ONLY_JOIN);
            $query = $this
                ->value_authoritable_organizations()
                ->whereIn('authoritable_target_id', \Exment::user()->getOrganizationIdsForQuery($enum));
        } else {
            throw new \Exception();
        }

        return $query->get();
    }

    /**
     * Set value for custom column.
     *
     * @param string|array|Collection $key
     * @param mixed $val if $key is string, set value
     * @param boolean $forgetIfNull if true, and val is null, remove DB's column from "value".
     * @return $this
     */

    // @phpstan-ignore-next-line
    public function setValue($key, $val = null, $forgetIfNull = false)
    {
        $custom_columns = $this->custom_table->custom_columns_cache;

        if (is_list($key)) {
            $key = collect($key)->filter(function ($item, $itemkey) use ($custom_columns) {
                return $custom_columns->contains(function ($rec) use ($itemkey) {
                    return $rec->column_name == $itemkey;
                });
            })->toArray();
        } else {
            $is_exists = $custom_columns->contains(function ($rec) use ($key) {
                return $rec->column_name == $key;
            });
            if (!$is_exists) {
                return $this;
            }
        }

        ValueWriter::set($this, $key, $val, (bool)$forgetIfNull);
        return $this;
    }

    /**
     * Set value for custom column, strictly.
     * (1) Execute validation before set value.
     * If validate is failed, throw exception.
     * (2) Set value.
     *
     * @param array|Collection $list custom value's list(array or collection)
     * @param boolean $forgetIfNull if true, and val is null, remove DB's column from "value".
     * @throws ValidationException validation error
     * @return $this
     */

    // @phpstan-ignore-next-line
    public function setValueStrictly($list, $forgetIfNull = false)
    {
        // validation value
        $validator = $this->custom_table->validateValue(toArray($list), $this, [
            'appendKeyName' => false,
            'checkCustomValueExists' => true,
            'checkUnnecessaryColumn' => true,
            'addValue' => false,
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $this->setValue($list, null, $forgetIfNull);
    }

    /**
     * Set value for custom column, not check custom column contains.
     *
     * @param string|array|Collection $key
     * @param mixed $val if $key is string, set value
     * @param boolean $forgetIfNull if true, and val is null, remove DB's column from "value".
     * @return $this
     */

    // @phpstan-ignore-next-line
    public function setValueDirectly($key, $val = null, $forgetIfNull = false)
    {
        ValueWriter::set($this, $key, $val, (bool)$forgetIfNull);
        return $this;
    }

    /**
     * Get all column's getValue.
     * "$this->value" : return data on database
     * "$this->getValues()" : return data converting getValue
     */

    // @phpstan-ignore-next-line
    public function getValues($label = false, $options = [])
    {
        $custom_table = $this->custom_table;
        $values = [];

        foreach ($custom_table->custom_columns_cache as $custom_column) {
            $values[$custom_column->column_name] = $this->getValue($custom_column, $label, $options);
        }
        return $values;
    }


    // @phpstan-ignore-next-line
    public function getValue($column, $label = false, $options = [])
    {
        $time_start = microtime(true);
        if (is_null($column)) {
            return null;
        }

        $options = array_merge(
            [
                'format' => null,
                'disable_currency_symbol' => false,
            ],
            $options
        );
        $custom_table = $this->custom_table;

        // if $column is string and  and contains comma
        if (is_string($column) && str_contains($column, ',')) {
            ///// getting value Recursively
            // split comma
            $columns = explode(",", $column);
            // if $columns count >= 2, loop columns
            if (count($columns) >= 2) {
                $loop_value = $this;
                foreach ($columns as $k => $c) {
                    $lastIndex = ($k == count($columns) - 1);
                    // if $k is not last index, $loop_label is false(because using CustomValue Object)
                    if (!$lastIndex) {
                        $loop_label = false;
                    }
                    // if last index, $loop_label is called $label
                    else {
                        $loop_label = $label;
                    }
                    // get value using $c
                    $loop_value = $loop_value->getValue($c, $loop_label);
                    // if null, return
                    if (is_null($loop_value)) {
                        return null;
                    }

                    // if last index, return value
                    if ($lastIndex) {
                        return $loop_value;
                    }

                    // get custom table. if CustomValue
                    if (!($loop_value instanceof CustomValue)) {
                        return null;
                    }
                }
                return $loop_value;
            } else {
                $column = $columns[0];
            }
        }

        ///// get custom column
        // if string
        $column = CustomColumn::getEloquent($column, $custom_table);
        if (is_null($column)) {
            return null;
        }

        $item = CustomItem::getItem($column, $this);
        if (!isset($item)) {
            return null;
        }

        $item->options($options);


        // get value
        // using ValueType
        $valueType = ValueType::getEnum($label);
        if (!is_bool($label) && isset($valueType)) {
            return $valueType->getCustomValue($item, $this);
        }

        if ($label === true) {
            return $item->text();
        }
        return $item->value();
    }

    /**
     * Get vustom_value's label
    * @param \Illuminate\Support\Collection<int, mixed>|string|null $label_columns
     * @return string
     */
    public function getLabel($label_columns = null)
    {
        if (!is_null($this->_label)) {
            return $this->_label;
        }

        $label_columns = $label_columns ?? $this->custom_table->getLabelColumns();

        if (isset($label_columns) && is_string($label_columns)) {
            $this->_label = $this->getExpansionLabel($label_columns);
        } else {
            $this->_label = $this->getBasicLabel($label_columns);
        }
        return  $this->_label;
    }

    /**
     * get label string (general setting case)
     */

    // @phpstan-ignore-next-line
    protected function getBasicLabel($label_columns)
    {
        $custom_table = $this->custom_table;

        if (!isset($label_columns) || count($label_columns) == 0) {
            $columns = [$custom_table->custom_columns_cache->first()];
        } elseif ($label_columns->first() instanceof CustomColumn) {
            $columns = $label_columns;
        } else {
            $columns = $label_columns->map(function ($label_column) {
                return CustomColumn::getEloquent($label_column->table_label_id);
            });
        }

        // loop for columns and get value
        $labels = [];

        // if table's use_label_id_flg is true, add id
        if (boolval($custom_table->getOption('use_label_id_flg', false))) {
            $labels[] = '#'.strval($this->id);
        }

        foreach ($columns as $column) {
            if (!isset($column)) {
                continue;
            }
            $label = $this->getValue($column, true);
            if (empty($label)) {
                continue;
            }
            $labels[] = $label;
        }
        if (count($labels) == 0) {
            return strval($this->id);
        }

        return implode(' ', $labels);
    }

    /**
     * get custom format label
     */

    // @phpstan-ignore-next-line
    protected function getExpansionLabel($label_format)
    {
        $options['afterCallback'] = function ($text, $custom_value, $options) {
            return $this->replaceText($text, $options);
        };
        return replaceTextFromFormat($label_format, $this, $options);
    }

    /**
     * replace text. ex.comma, &yen, etc...
     */

    // @phpstan-ignore-next-line
    protected function replaceText($text, $documentItem = [])
    {
        // add comma if number_format
        if (array_key_exists('number_format', $documentItem) && !str_contains($text, ',') && is_numeric($text)) {

            // @phpstan-ignore-next-line
            $text = number_format($text);
        }

        // replace <br/> or \r\n, \n, \r to new line
        $text = preg_replace("/\\\\r\\\\n|\\\\r|\\\\n/", "\n", $text);
        // &yen; to
        $text = str_replace("&yen;", "¥", $text);

        return $text;
    }

    /**
     * get target custom_value's self link url
     */

    // @phpstan-ignore-next-line
    public function getUrl($options = [])
    {
        // options is boolean, tag is true
        if (is_bool($options)) {
            $options = ['tag' => true];
        }
        $options = array_merge(
            [
                'tag' => false,
                'uri' => null,
                'list' => false,
                'icon' => null,
                'modal' => true,
                'add_id' => false,
                'add_avatar' => false,
                'only_avatar' => false,
                'asApi' => false,
                'blank' => false,
                // the screen of the plugin that shows this table, when one does (RecordUrl)
                'record_url' => false,
            ],
            $options
        );
        $tag = boolval($options['tag']);

        // if this table is document, create target blank link
        if ($this->custom_table->table_name == SystemTableName::DOCUMENT) {
            $url = $options['asApi'] ? exment_api_urls('api', 'files', $this->getValue('file_uuid', true)) : admin_urls('files', $this->getValue('file_uuid', true));
            $file = File::where('uuid', $this->getValue('file_uuid', true))->first();
            $document_name = $file ? $file->filename : $this->getValue('document_name');

            if (!$tag) {
                return $url;
            }

            // Exment helper class not recognized
            return \Exment::getUrlTag($url, $document_name, UrlTagType::BLANK, [], [
                'tooltipTitle' => exmtrans('common.download')
            ]);
        }
        $url = admin_urls('data', $this->custom_table->table_name);
        if (!boolval($options['list'])) {
            $url = url_join($url, $this->id);
        }

        if (isset($options['uri'])) {
            $url = url_join($url, $options['uri']);
        } elseif (boolval($options['record_url']) && !boolval($options['list']) && !boolval($options['asApi'])) {
            $url = RecordUrl::pluginUrl($this) ?? $url;
        }
        if (!$tag) {
            return $url;
        }

        $attributes = [];
        $escape = true;

        if (isset($options['icon'])) {
            $label = '<i class="fa ' . esc_html($options['icon']) . '" aria-hidden="true"></i>';
            $escape = false;
        } else {
            $label = $this->getLabel();
        }

        if (boolval($options['add_id'])) {
            $attributes['data-id'] = $this->id;
        }

        if (!is_nullorempty($label) && (boolval($options['add_avatar']) || boolval($options['only_avatar'])) && method_exists($this, 'getDisplayAvatarAttribute')) {
            $img = "<img src='{$this->display_avatar}' class='user-avatar' />";
            $label = '<span class="d-inline-block user-avatar-block">' . $img . esc_html($label) . '</span>';
            $escape = false;

            if (boolval($options['only_avatar'])) {
                return $label;
            }
        }

        $urlType = boolval($options['modal']) ? UrlTagType::MODAL : UrlTagType::TOP;
        return \Exment::getUrlTag($url, $label, $urlType, $attributes, [
            'notEscape' => !$escape,
        ]);
    }

    /**
     * Get document list
     *
     * @return \Illuminate\Database\Eloquent\Collection|AbstractPaginator
     */

    // @phpstan-ignore-next-line
    public function getDocuments($options = [])
    {
        $options = array_merge(
            [
                'count' => 20,
                'paginate' => false,
            ],
            $options
        );
        $query = getModelName(SystemTableName::DOCUMENT)::where('parent_id', $this->id)
            ->where('parent_type', $this->custom_table_name)
        ;

        if ($options['paginate']) {
            return $query->paginate($options['count']);
        }
        return $query->get();
    }

    /**
     * Whether the table of this data takes comments (the table setting "comment_flg").
     *
     * @return bool
     */
    public function isCommentEnabled(): bool
    {
        return boolval($this->custom_table->getOption('comment_flg') ?? true);
    }

    /**
     * Get the comments of this data, oldest first.
     *
     * @param array<string, mixed> $options count: rows per page, paginate: whether to paginate
     * @return \Illuminate\Database\Eloquent\Collection|AbstractPaginator
     */
    // @phpstan-ignore-next-line
    public function getComments($options = [])
    {
        $options = array_merge(
            [
                'count' => 20,
                'paginate' => false,
            ],
            $options
        );
        $query = getModelName(SystemTableName::COMMENT)::where('parent_id', $this->id)
            ->where('parent_type', $this->custom_table_name)
            ->orderBy('id')
        ;

        if ($options['paginate']) {
            return $query->paginate($options['count']);
        }
        return $query->get();
    }

    /**
     * Add a comment to this data and notify (NotifySavedType::COMMENT).
     * The screen and the API both come here, so both save and notify the same way.
     *
     * @param string $comment
     * @return CustomValue the saved comment
     */
    public function addComment($comment)
    {
        $model = CustomTable::getEloquent(SystemTableName::COMMENT)->getValueModel();
        $model->parent_id = $this->id;
        $model->parent_type = $this->custom_table_name;
        $model->setValue([
            'comment_detail' => $comment,
        ]);
        $model->save();

        // execute notify
        foreach ($this->custom_table->notifies as $notify) {
            $notify->notifyCreateUpdateUser($this, NotifySavedType::COMMENT, ['comment' => $comment]);
        }

        return $model;
    }

    /**
     * A comment is changed and deleted only by the user who wrote it, or by an
     * administrator (as deleteComment()). The comment table is editable by
     * everyone who may edit the record, so the data API would let any of them
     * rewrite or delete another user's comment without this.
     */
    protected function isCommentOfAnotherUser(): bool
    {
        if ($this->custom_table->table_name != SystemTableName::COMMENT || !$this->exists) {
            return false;
        }
        $login_user = \Exment::user();
        if (!isset($login_user) || $login_user->isAdministrator()) {
            return false;
        }
        return !isMatchString($this->created_user_id, \Exment::getUserId());
    }

    /**
     * Delete a comment of this data. Only the user who wrote it, or a system administrator, can.
     * The screen and the API both come here.
     *
     * @param string $suuid suuid of the comment
     * @return true|ErrorCode true: deleted, DATA_NOT_FOUND: this data has no such comment, PERMISSION_DENY: written by another user
     */
    public function deleteComment($suuid)
    {
        if (is_nullorempty($suuid)) {
            return ErrorCode::DATA_NOT_FOUND();
        }

        $comment = getModelName(SystemTableName::COMMENT)::where('suuid', $suuid)
            ->where('parent_id', $this->id)
            ->where('parent_type', $this->custom_table_name)
            ->first();
        if (!isset($comment)) {
            return ErrorCode::DATA_NOT_FOUND();
        }

        $login_user = \Exment::user();
        $isAuthor = isset($login_user) && isMatchString($comment->created_user_id, \Exment::getUserId());
        if (!$isAuthor && !(isset($login_user) && $login_user->isAdministrator())) {
            return ErrorCode::PERMISSION_DENY();
        }

        $comment->delete();
        return true;
    }

    /**
     * get target custom_value's relation search url
     */

    // @phpstan-ignore-next-line
    public function getRelationSearchUrl($options = [])
    {
        if (is_bool($options)) {
            $options = ['force' => true];
        }
        $options = array_merge(
            [
                'force' => false
            ],
            $options
        );
        return admin_url("search?table_name={$this->custom_table->table_name}&value_id={$this->id}" . ($options['force'] ? '&relation=1' : ''));
    }

    /**
     * merge value from custom_value
     */

    // @phpstan-ignore-next-line
    public function mergeValue($value)
    {
        foreach ($this->custom_table->custom_columns_cache as $custom_column) {
            $column_name = $custom_column->column_name;
            // if not key in value, set default value
            if (!array_has($value, $column_name)) {
                $pure = $this->getValue($column_name, ValueType::PURE_VALUE);
                // a decimal is read as a float (Decimal::_format), which PHP writes in the exponent form when it is small
                // or large (0.00005 is 5.0E-5): its own validation refused it, so an update that did not send the column
                // failed. Its plain digits instead, as it is stored.
                if (is_float($pure) && is_finite($pure) && strpbrk(strval($pure), 'eE') !== false) {
                    $pure = \Exceedone\Exment\Services\DecimalText::plain($pure);
                }
                $value[$column_name] = $pure;
            }
        }

        return $value;
    }

    /**
     * get parent value
     */

    // @phpstan-ignore-next-line
    public function getParentValue(?CustomRelation $custom_relation = null, bool $noScope = false)
    {
        // if not has arg or custom relation is one to many
        if (!$custom_relation || $custom_relation->relation_type == RelationType::ONE_TO_MANY) {
            if (is_nullorempty($this->parent_type) || is_nullorempty($this->parent_id)) {
                return null;
            }

            $parent = CustomTable::getEloquent($this->parent_type);
            if (isset($parent)) {
                if ($noScope) {
                    // The parent the login user can see is the same row: when it is kept for the
                    // request already (getValueModel(), as enableEdit() reads it just before), it is
                    // not read again - the list of a child table asked once per row. A parent the
                    // user cannot see, or one in the trash, is read without the scopes as before.
                    System::syncModelCacheUser();
                    $kept = System::requestSession(sprintf(Define::SYSTEM_KEY_SESSION_CUSTOM_VALUE_VALUE, $parent->table_name, $this->parent_id));
                    $model = ($kept instanceof CustomValue && !$kept->trashed())
                        ? $kept
                        : $parent->getValueModel()->withoutGlobalScopes()->find($this->parent_id);
                } else {
                    $model = $parent->getValueModel($this->parent_id);
                }
            }

            return $model ?? null;
        }

        ///// get as n:n relation custom table
        $parent_table = $custom_relation->parent_custom_table_cache;
        $child_table = $custom_relation->child_custom_table_cache;
        $query = $parent_table->getValueQuery();

        // Add join query to child
        RelationTable::setChildJoinManyMany($query, $parent_table, $child_table);

        $query->where(getDBTableName($child_table) . '.id', $this->id)
            ->select(getDBTableName($parent_table) . '.*')
            ->distinct();
        return $query->get();
    }

    /**
     * Get Custom children value summary
     */

    // @phpstan-ignore-next-line
    public function getSum($custom_column)
    {
        $name = $custom_column->getQueryKeyFor(CustomColumn::QUERY_PURPOSE_CAST);

        if (!isset($name)) {
            return 0;
        }
        $query = $this->getChildrenValues($custom_column, true);
        if (\DB::connection()->getDriverName() === 'sqlsrv') {
            // json_value() is text, and SQL Server cannot sum text (a column without the index setting reads the JSON)
            // @phpstan-ignore argument.type (the SQL text is made of the grammar's quoted names and fixed words; every value is bound)
            return $query->sum(\DB::raw('try_convert(float, ' . \DB::connection()->getQueryGrammar()->wrap($name) . ')'));
        }
        return $query->sum($name);
    }

    /**
     * Get Custom children Value.
     * v1.1.0 changes ... get children values using relation or select_table
     */

    // @phpstan-ignore-next-line
    public function getChildrenValues($relation, $returnBuilder = false)
    {
        // first, get children values as relation
        if ($relation instanceof CustomColumn) {
            // get custom column as array
            // target column is select table and has index, get index name

            // @phpstan-ignore-next-line
            if (ColumnType::isSelectTable($relation->column_type) && $relation->indexEnabled()) {
                $index_name = ColumnQueryKey::index($relation)->expression();
                // get children values where this id
                $query = getModelName(CustomTable::getEloquent($relation))::where($index_name, $this->id);
                return $returnBuilder ? $query : $query->get();
            }
        }

        // get custom column as array
        if ($relation instanceof CustomRelation) {
            $pivot_table_name = $relation->getRelationName();
        } else {
            $child_table = CustomTable::getEloquent($relation);
            $pivot_table_name = CustomRelation::getRelationNameByTables($this->custom_table, $child_table);
        }

        if (!is_nullorempty($pivot_table_name)) {
            return $returnBuilder ? $this->{$pivot_table_name}() : $this->{$pivot_table_name};
        }

        return collect();
    }

    /**
     * set revision data
     */

    // @phpstan-ignore-next-line
    public function setRevision($revision_suuid)
    {
        $revision_value = $this->revisionHistory()->where('suuid', $revision_suuid)->first()->new_value;
        if (is_json($revision_value)) {
            $revision_value = \json_decode_ex($revision_value, true);
        }
        ValueWriter::replace($this, $revision_value);
        return $this;
    }

    /**
     * Get Query for text search.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */

    // @phpstan-ignore-next-line
    public function getSearchQuery($q, $options = [])
    {
        $options = $this->getQueryOptions($q, $options);
        $searchColumns = $options['searchColumns'];

        // if search and not has searchColumns, return null;
        if ($options['executeSearch'] && is_nullorempty($searchColumns)) {
            // return no value if searchColumns is not has
            return static::query()->whereNotMatch();
        }

        $getQueryFunc = function ($searchColumn, $options) {
            $takeCount = $options['takeCount'];

            $queries = [];
            // if not search, set only pure query
            if (!$options['executeSearch']) {
                $query = static::query();
                //$query->take($takeCount);
                $queries[] = $query;
            } elseif ($searchColumn instanceof CustomColumn) {
                $column_item = $searchColumn->column_item;
                if (!isset($column_item)) {
                    return;
                }

                foreach ($column_item->getSearchQueries($options['mark'], $options['value'], $takeCount, $options['q'], $options) as $query) {
                    $query->take($takeCount);
                    $queries[] = $query;
                }
            } else {
                $query = static::query();
                if (isset($searchColumn)) {
                    $query->whereOrIn($searchColumn, $options['mark'], $options['value'])->select('id');
                }
                $query->take($takeCount);

                $queries[] = $query;
            }

            foreach ($queries as &$query) {
                // if has relationColumn, set query filtering
                if (isset($options['relationColumn'])) {
                    $options['relationColumn']->setQueryFilter($query, array_get($options, 'relationColumnValue'));
                }

                ///// if has display table, filter display table
                if (isset($options['display_table'])) {
                    $this->custom_table->filterDisplayTable($query, $options['display_table'], $options);
                }

                // set custom view's filter
                if (isset($options['target_view'])) {
                    $options['target_view']->filterModel($query); // sort is false.
                }

                // Only the columns of this table: a filter on a column of the table a column
                // selects (the pivot) joins that table, and "select *" then has its id as well,
                // which the sub query of searchValue cannot take ("Duplicate column name 'id'").
                if (!$options['executeSearch'] && empty($query->getQuery()->columns)) {
                    $query->select(getDBTableName($this->custom_table) . '.*');
                }
            }

            return $queries;
        };

        // crate union query
        $queries = [];
        $searchColumns = collect($searchColumns);
        for ($i = 0; $i < count($searchColumns) - 1; $i++) {
            $searchColumn = collect($searchColumns)->values()->get($i);

            foreach ($getQueryFunc($searchColumn, $options) as $query) {
                $queries[] = $query;
            }
        }

        $searchColumn = $searchColumns->last();
        $subquery = $getQueryFunc($searchColumn, $options)[0];

        foreach ($queries as $inq) {
            $subquery->union($inq);
        }
        //$subquery->take($takeCount);

        if ($options['searchDocument'] && boolval(config('exment.search_document', false))) {
            $subquery->union(\Exment::getSearchDocumentQuery($this->custom_table, $q)->select('id'));
        }
        // the words in the files of the records, without Meilisearch (ISS02836)
        if ($options['searchDocument'] && \Exceedone\Exment\Services\Meili\FileTextDb::searched() && is_string($q) && trim($q) !== '') {
            $subquery->union($this->custom_table->getValueQuery()->select('id')->whereIn('id', \Exceedone\Exment\Services\Meili\FileTextDb::recordIdsQuery($this->custom_table, $q)));
        }

        // create main query
        // $mainQuery = \DB::query()->fromSub($subquery, 'sub');

        // return $mainQuery;
        return $subquery;
    }

    /**
     * Set Query for text search. use orwhere
     *
     * @return void
     */

    // @phpstan-ignore-next-line
    public function setSearchQueryOrWhere(&$query, $q, $options = [])
    {
        $options = $this->getQueryOptions($q, $options);

        $query->where(function ($query) use ($options, $q) {
            $searchColumns = collect($options['searchColumns']);
            if (is_nullorempty($searchColumns)) {
                $query->whereNotMatch();
            }

            for ($i = 0; $i < count($searchColumns); $i++) {
                $searchColumn = $searchColumns->values()->get($i);

                if ($searchColumn instanceof CustomColumn) {
                    $column_item = $searchColumn->column_item;
                    if (!isset($column_item)) {
                        continue;
                    }

                    $column_item->setSearchOrWhere($query, $options['mark'], $options['value'], $options['q']);
                } else {
                    $query->orWhere($searchColumn, $options['mark'], $options['value']);
                }
            }

            if ($options['searchDocument'] && boolval(config('exment.search_document', false))) {
                $query->orWhere(function ($query) use ($q) {
                    \Exment::getSearchDocumentQuery($this->custom_table, $q, $query);
                });
            }
            // the words in the files of the records, without Meilisearch (ISS02836)
            if ($options['searchDocument'] && \Exceedone\Exment\Services\Meili\FileTextDb::searched() && is_string($q) && trim($q) !== '') {
                $query->orWhereIn('id', \Exceedone\Exment\Services\Meili\FileTextDb::recordIdsQuery($this->custom_table, $q));
            }
        });
    }

    /**
     * Get Query Options for search
     *
     * @param string $q search text
     * @param array $options
     * @return array query option for search.
     */

    // @phpstan-ignore-next-line
    protected function getQueryOptions($q, $options = [])
    {
        $options = array_merge(
            [
                'isLike' => true,
                'maxCount' => 5,
                'paginate' => false,
                'makeHidden' => false,
                'searchColumns' => null,
                'relation' => false,
                'executeSearch' => true, // if true, search $q . If false,  not filter.
                'searchDocument' => false, // is search document.

                // append default
                'takeCount' => null,
                'mark' => null,
                'value' => null,
                'q' => $q,
                'isApi' => false,
            ],
            $options
        );

        // if selected target column,
        if (!isset($options['searchColumns']) && !$options['isApi']) {
            $options['searchColumns'] = $this->custom_table->getFreewordSearchColumns();
        }

        if (!isset($options['searchColumns']) || count($options['searchColumns']) == 0) {
            return $options;
        }

        list($mark, $value) = $this->getQueryMarkAndValue($options['isLike'], $q, $options['relation']);

        if (boolval($options['relation'])) {
            $takeCount = intval(config('exment.keyword_search_relation_count', 5000));
        } else {
            $takeCount = intval(config('exment.keyword_search_count', 1000));
        }

        // if not paginate, only take maxCount
        if (!boolval($options['paginate'])) {
            $takeCount = !isset($options['maxCount']) ? $takeCount : min($takeCount, $options['maxCount']);
        }

        //$options['searchColumns'] = $searchColumns;
        $options['takeCount'] = $takeCount;
        $options['mark'] = $mark;
        $options['value'] = $value;
        $options['q'] = $q;

        return $options;
    }

    /**
     * Get mark and value for search
     *
     * @param bool $isLike
     * @param string $q search string
     * @return array
     */

    // @phpstan-ignore-next-line
    protected function getQueryMarkAndValue($isLike, $q, bool $relation)
    {
        // if relation search, return always "=" and $q
        if ($relation) {
            return ["=", $q];
        }

        return \Exment::getQueryMarkAndValue($isLike, $q);
    }

    /**
     * Set CustomValue's model for request session.
     *
     */

    // @phpstan-ignore-next-line
    public function setValueModel()
    {
        System::syncModelCacheUser();
        $key = sprintf(Define::SYSTEM_KEY_SESSION_CUSTOM_VALUE_VALUE, $this->custom_table_name, $this->id);
        System::setRequestSession($key, $this);

        return $this;
    }

    /**
     * Is locked by workflow
     *
     * @return bool is lock this data.
     */
    public function lockedWorkflow()
    {
        // check workflow
        if (is_null($workflow = Workflow::getWorkflowByTable($this->custom_table))) {
            return false;
        }

        // check workflow value
        if ($this->workflow_value === null || $this->workflow_status === null) {
            return false;
        }

        return boolval($this->workflow_status->datalock_flg);
    }

    /**
     * User can access this custom value
     *
     * @return bool|ErrorCode
     */
    public function enableAccess()
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            return $code;
        }

        if (!$this->custom_table->hasPermissionData($this)) {
            return ErrorCode::PERMISSION_DENY();
        }

        // a comment or a document is only for those who can access the record it hangs off
        if (in_array($this->custom_table->table_name, CustomValueModelScope::PARENT_ATTACHED_TABLES, true)
            && $this->isParentInaccessible()) {
            return ErrorCode::PERMISSION_DENY();
        }

        return true;
    }

    /**
     * Whether this row hangs off a parent record (parent_type and parent_id)
     * that exists but that the login user cannot access.
     *
     * getParentValue() answers null for such a parent, the same as for a row
     * without a parent, so a check written as "if there is a parent, ask it"
     * is skipped for exactly the rows it is meant to refuse.
     *
     * False for a row without a parent, for a parent_type that is not a table
     * and for a parent record that no longer exists at all. A soft deleted
     * parent counts as the record it was.
     *
     * @return bool
     */
    public function isParentInaccessible(): bool
    {
        if (is_nullorempty($this->parent_type) || is_nullorempty($this->parent_id)) {
            return false;
        }

        $parent_table = CustomTable::getEloquent($this->parent_type);
        if (!isset($parent_table)) {
            return false;
        }

        // through the login user's scope of the parent table
        if (!is_null($parent_table->getValueModel($this->parent_id, true))) {
            return false;
        }

        // not there for this user: refused if it is there at all
        return $parent_table->getValueModel()->withoutGlobalScopes()->where('id', $this->parent_id)->exists();
    }

    /**
     * User can edit this custom value
     *
     * @param bool $checkFormAction if true, check as display
     * @param bool $checkAdministrator false for what hangs off the record - its child records,
     *        attachments and documents - rather than its own values: only those values of an
     *        administrator's user record are kept from other users (UserTrait::disabled_edit_trait),
     *        the rest stays as on v6.2.15
     * @param bool $checkWorkflow false for the button of a data update setting that is shown also
     *        for a data the workflow locks (CustomOperation::enableButton)
     * @return bool|ErrorCode
     */
    public function enableEdit($checkFormAction = false, $checkAdministrator = true, $checkWorkflow = true)
    {
        // Deleted to address the case where users with view authority are sharing data
        // if (($code = $this->custom_table->enableEdit($checkFormAction)) !== true) {
        //     return $code;
        // }

        if ($checkFormAction && $this->custom_table->formActionDisable(FormActionType::EDIT)) {
            return ErrorCode::FORM_ACTION_DISABLED();
        }

        if (!$this->custom_table->hasPermissionEditData($this)) {
            return ErrorCode::PERMISSION_DENY();
        }

        if ($this->isCommentOfAnotherUser()) {
            return ErrorCode::PERMISSION_DENY();
        }

        // if ($this->custom_table->isOneRecord()) {
        //     return ErrorCode::PERMISSION_DENY();
        // }

        // check workflow
        if ($checkWorkflow && $this->lockedWorkflow()) {
            return ErrorCode::WORKFLOW_LOCK();
        }

        // check parent permission
        if (!is_null($parent_value = $this->getParentValue())) {
            if (boolval($this->custom_table->getOption('editable_with_parent')??1)) {
                if (($code = $parent_value->enableEdit($checkFormAction, false)) !== true) {
                    return $code;
                }
            } else {
                if (($code = $parent_value->enableAccess()) !== true) {
                    return $code;
                }
            }
        } elseif ($this->isDeniedByInaccessibleParent()) {
            return ErrorCode::PERMISSION_DENY();
        }

        if ($this->trashed()) {
            return ErrorCode::ALREADY_DELETED();
        }

        // only administrator can edit administrator record (UserTrait::disabled_edit_trait).
        // Last, so that every other answer stays as it was.
        if ($checkAdministrator && method_exists($this, 'disabled_edit_trait') && $this->disabled_edit_trait()) {
            return ErrorCode::PERMISSION_DENY();
        }

        return true;
    }

    /**
     * User can delete this custom value
     *
     * @param bool $checkFormAction if true, check as display
     * @return bool|ErrorCode
     */
    public function enableDelete($checkFormAction = false)
    {
        if (!$this->custom_table->hasPermissionEditData($this)) {
            return ErrorCode::PERMISSION_DENY();
        }

        if ($this->isCommentOfAnotherUser()) {
            return ErrorCode::PERMISSION_DENY();
        }

        if ($checkFormAction && $this->custom_table->formActionDisable(FormActionType::DELETE)) {
            return ErrorCode::FORM_ACTION_DISABLED();
        }

        if ($this->custom_table->isOneRecord()) {
            return ErrorCode::PERMISSION_DENY();
        }

        // check workflow
        if ($this->lockedWorkflow()) {
            return ErrorCode::WORKFLOW_LOCK();
        }

        if (method_exists($this, 'disabled_delete_trait') && $this->disabled_delete_trait()) {
            return ErrorCode::DELETE_DISABLED();
        }

        // check parent permission
        if (!is_null($parent_value = $this->getParentValue())) {
            if (boolval($this->custom_table->getOption('editable_with_parent')??1)) {
                if (($code = $parent_value->enableDelete($checkFormAction)) !== true) {
                    return $code;
                }
            } else {
                if (($code = $parent_value->enableAccess()) !== true) {
                    return $code;
                }
            }
        } elseif ($this->isDeniedByInaccessibleParent()) {
            return ErrorCode::PERMISSION_DENY();
        }

        return true;
    }

    /**
     * Whether editing or deleting this row is refused because its parent
     * record is one the login user cannot access (isParentInaccessible()).
     *
     * A comment or a document always follows its record. A child record of a
     * relation needs its parent as long as the table asks for the parent's
     * edit permission ("editable_with_parent", on unless switched off): a
     * parent that cannot even be accessed cannot be edited either.
     *
     * @return bool
     */
    protected function isDeniedByInaccessibleParent(): bool
    {
        if (!in_array($this->custom_table->table_name, CustomValueModelScope::PARENT_ATTACHED_TABLES, true)
            && !boolval($this->custom_table->getOption('editable_with_parent')??1)) {
            return false;
        }

        return $this->isParentInaccessible();
    }

    /**
     * User can share this custom value
     * @return bool
     */
    public function enableShare()
    {
        // if system doesn't use role, return false
        if (!System::permission_available()) {
            return false;
        }

        if ($this->trashed()) {
            return false;
        }

        $custom_table = $this->custom_table;

        // if master, false
        if (in_array($custom_table->table_name, SystemTableName::SYSTEM_TABLE_NAME_MASTER())) {
            return false;
        }

        // if custom table has all_user_editable_flg, return false(not necessary use share)
        if (boolval($custom_table->getOption('all_user_editable_flg'))) {
            return false;
        }

        // if not has edit data, return false
        if (!$custom_table->hasPermissionEditData($this)) {
            return false;
        }

        // if not has share data, return false
        if (!$custom_table->hasPermission([Permission::CUSTOM_TABLE, Permission::CUSTOM_VALUE_SHARE])) {
            return false;
        }

        return true;
    }

    /**
     * Get all accessible users on this value. (get model)
     */

    // @phpstan-ignore-next-line
    public function getAccessibleUsers()
    {
        $custom_table = $this->custom_table;
        $ids = $this->value_authoritable_users()->pluck('authoritable_target_id')->toArray();

        // get custom table's user ids(contains all table and permission role group)
        $queryTable = AuthUserOrgHelper::getRoleUserAndOrgBelongsUserQueryTable($custom_table, Permission::AVAILABLE_ALL_CUSTOM_VALUE);

        if (!is_nullorempty($queryTable)) {
            $queryTable->withoutGlobalScope(CustomValueModelScope::class);

            $tablename = getDBTableName(SystemTableName::USER);
            $ids = array_merge($queryTable->pluck("$tablename.id")->toArray(), $ids);
        }

        // get real value
        return getModelName(SystemTableName::USER)::query()
            ->withoutGlobalScope(CustomValueModelScope::class)
            ->whereIn('id', $ids)
            ->get()
            ->unique();
    }

    /**
     * Filter all accessible users on this value.
     */

    // @phpstan-ignore-next-line
    public function filterAccessibleUsers($userIds): \Illuminate\Support\Collection
    {
        if (is_nullorempty($userIds)) {
            return collect();
        }

        $accessibleUsers = $this->getAccessibleUsers();

        $result = collect();
        foreach ($userIds as $user) {
            if ($accessibleUsers->contains(function ($accessibleUser) use ($user) {
                return $accessibleUser->id == $user;
            })) {
                $result->push($user);
            }
        }

        return $result;
    }


    /**
     * Get all accessible organization on this value. (get model)
     */

    // @phpstan-ignore-next-line
    public function getAccessibleOrganizations()
    {
        $custom_table = $this->custom_table;
        $ids = $this->value_authoritable_organizations()->pluck('authoritable_target_id')->toArray();

        // get custom table's organization ids(contains all table and permission role group)
        $queryTable = AuthUserOrgHelper::getRoleOrganizationQueryTable($custom_table, Permission::AVAILABLE_ALL_CUSTOM_VALUE);

        if (!is_nullorempty($queryTable)) {
            $queryTable->withoutGlobalScope(CustomValueModelScope::class);

            $tablename = getDBTableName(SystemTableName::ORGANIZATION);
            $ids = array_merge($queryTable->pluck("$tablename.id")->toArray(), $ids);
        }

        // get real value
        return getModelName(SystemTableName::ORGANIZATION)::query()
            ->withoutGlobalScope(CustomValueModelScope::class)
            ->whereIn('id', $ids)
            ->get()
            ->unique();
    }

    /**
     * Filter all accessible orgs on this value.
     */

    // @phpstan-ignore-next-line
    public function filterAccessibleOrganizations($organizationIds): \Illuminate\Support\Collection
    {
        if (is_nullorempty($organizationIds)) {
            return collect();
        }

        $accessibleOrganizations = $this->getAccessibleOrganizations();

        $result = collect();
        foreach ($organizationIds as $org) {
            if ($accessibleOrganizations->contains(function ($accessibleOrganization) use ($org) {
                return $accessibleOrganization->id == $org;
            })) {
                $result->push($org);
            }
        }

        return $result;
    }
}
