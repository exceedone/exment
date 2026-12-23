<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * Write protocol of value writes against their table's storage state (Stage B block 3).
 *
 * Participation: once the storage columns are installed, EVERY value write Exment performs -
 * model save (CustomValue::save) and set-based write (StorageBulkWrite) - runs in a transaction
 * that first reads its table's storage row under a SHARED lock (TableStorage::lockedForWrite)
 * and decides from the locked values; the lock is held until commit. JSON-only writes included:
 * a transition (exclusive lock on the same row) therefore waits for every participating write
 * that started under the previous state, and every write that starts after it sees the new state.
 * This closes the provisioned -> dualwrite race for participating writes; it does not reach
 * processes running older code, raw SQL, or plugins writing `value->` themselves - those need the
 * operational drain/exclusion attested at StorageTransitions::startBackfill().
 *
 * Lock order (all participants): 1. custom_tables row of the target table (S for writes and
 * runs, X for transitions), 2. value rows. A transition holds only its one custom_tables row.
 *
 * Generation fencing: the generation is read under the lock and cannot change before commit;
 * runs store the generation they started at and stop (stale) when it differs.
 */
final class StorageWriteGate
{
    public const JSON_ONLY = 'json_only';
    public const DUAL_WRITE = 'dual_write';
    /** CLEANING, CLEANED: the typed columns and value_original, no JSON copy of the single-valued columns */
    public const SHADOW_FREE = 'shadow_free';

    /**
     * Whether a model save of this table needs no gate at all: the conversion cannot run on this
     * site (ConversionAvailability) and the table is plain JSON. Then no transition can start, so
     * nothing is there to wait for or to wake: the save is the save of before the storage
     * migration, with no transaction and no shared lock on the custom_tables row (that lock made
     * the saving of a table's settings wait for every save of its data, and an error in a
     * `saved` listener undid the row; ISS00064 H-02).
     *
     * The table is read as the model holds it (request/persistent cache): a table is JSON in the
     * model unless it was converted, and only a site where the conversion is available converts
     * (and clears that cache). A site where it was converted and then became unavailable has a
     * table that is not JSON, and keeps the gate.
     *
     * A process that began before the conversion was switched on goes on without the lock until it sees that the table is
     * being prepared (TableStorage::lookWhenDue(), every 2 seconds; the first step after that waits longer). In a transaction
     * it may never see it, and its rows are written when it ends: one that is open for longer than that takes the lock, once
     * for each table.
     */
    public static function skipsGate(CustomTable $table): bool
    {
        if (!static::neverConverts()) {
            return false;
        }
        $storage = TableStorage::fromModel($table);
        if ($storage->mode() !== StorageMode::JSON || $storage->state() !== StorageState::JSON) {
            return false;
        }
        $seconds = TableStorage::lookSeconds();
        if ($seconds > 0 && static::$transactionBegan !== null && DB::transactionLevel() > 0 && hrtime(true) / 1e9 - static::$transactionBegan >= $seconds) {
            $storage = static::lockOnce($table);
            return $storage === null || $storage->isJson();
        }
        return true;
    }

    /** Whether the conversion is switched off on this site, as this process knows it. */
    public static function neverConverts(): bool
    {
        return !app(ConversionAvailability::class)->isAvailable();
    }

    /**
     * The locked storage state of a table for a write inside the current transaction.
     *
     * @return TableStorage|null null when storage is not installed or the table row is gone
     */
    public static function lock(CustomTable $table): ?TableStorage
    {
        static::assertNotRefused();
        $id = (int)$table->id;
        if (static::$kept === null) {
            return TableStorage::lockedForWrite($id);
        }
        // the database ended the transaction by itself (MySQL and MariaDB commit at an ALTER TABLE),
        // which Laravel does not notice: no lock is held, so nothing is kept
        if (!DB::connection()->getPdo()->inTransaction()) {
            static::forgetLocks();
            return TableStorage::lockedForWrite($id);
        }
        if (!isset(static::$kept[$id])) {
            // no answer (a statement of DB::pretend() has none) is not a state: asked again
            $storage = TableStorage::lockedForWrite($id);
            if ($storage === null) {
                return null;
            }
            static::$kept[$id] = $storage;
        }
        return static::$kept[$id];
    }

    /** @var array<int, TableStorage>|null the locks of the open transaction, while keepLocks() runs */
    private static $kept = null;

    /**
     * Whether somebody wants to know that a transaction ended: keepLocks() or a save (holding()) runs, or a table was locked
     * once for the transaction (lockOnce()).
     */
    public static function keepsLocks(): bool
    {
        return static::$kept !== null || static::$holding > 0 || count(static::$once) > 0;
    }

    /**
     * Lock each table once in a transaction while this runs: a form saves many rows of the same table
     * in one transaction. The shared lock is held until that transaction ends, so the state cannot
     * change before; forgetLocks() is called when one begins (what runs after a commit comes before the
     * event of its end) and ends, and when this process changes a state.
     *
     * @return mixed what $work gives
     */
    public static function keepLocks(\Closure $work)
    {
        $outer = static::$kept;
        static::$kept = $outer ?? [];
        try {
            return $work();
        } finally {
            // inside of another one: what was forgotten here stays so
            static::$kept = $outer === null ? null : static::$kept;
        }
    }

    /**
     * The locks read so far do not count any more.
     */
    public static function forgetLocks(): void
    {
        static::$ended++;
        static::$once = [];
        if (static::$kept !== null) {
            static::$kept = [];
        }
    }

    /** @var float|null when the open transaction began (hrtime(), seconds) */
    private static $transactionBegan = null;

    public static function transactionBegan(?float $at): void
    {
        static::$transactionBegan = $at;
    }

    /** @var StorageConversionException|null why the open transaction can write no value any more, and is not committed */
    private static $refused = null;

    /**
     * The open transaction sees the rows of before a step of a conversion (TableStorage::assertRowsOfNow()). Code that catches
     * the error of one record and goes on with the next would commit a part: it is refused until it is rolled back.
     */
    public static function refuseTransaction(CustomTable $table): StorageConversionException
    {
        return static::$refused = new StorageConversionException(
            'write refused: ' . strval(exmtrans('storage_conversion.message_changed_in_transaction', ['table' => strval($table->table_view_name)])),
            ['table' => $table->table_name]
        );
    }

    private static function assertNotRefused(): void
    {
        if (static::$refused !== null) {
            throw static::$refused;
        }
    }

    /** The transaction ended: with the refusal (false), or now, instead of its commit (true). */
    public static function endRefused(\Illuminate\Database\Connection $connection, bool $committing): void
    {
        if (static::$refused === null || $connection->getName() !== DB::getDefaultConnection()) {
            return;
        }
        $ex = static::$refused;
        static::$refused = null;
        if ($committing) {
            // as a whole, for Laravel too: its callbacks for after the commit are thrown away, and its count of the levels is 0
            $connection->rollBack(0);
            static::forgetLocks();
            throw $ex;
        }
    }

    /** @var array<int, TableStorage> the locks lockOnce() took in the open transaction */
    private static $once = [];

    /**
     * The state of a table for a write with the query builder: locked once in a transaction, however many statements follow
     * (the shared lock is held until the transaction ends).
     */
    public static function lockOnce(CustomTable $table): ?TableStorage
    {
        $id = (int)$table->id;
        if (static::$kept !== null) {
            return static::lock($table);
        }
        static::assertNotRefused();
        if (isset(static::$once[$id]) && DB::connection()->getPdo()->inTransaction()) {
            return static::$once[$id];
        }
        $storage = TableStorage::lockedForWrite($id);
        if ($storage !== null) {
            static::$once[$id] = $storage;
        }
        return $storage;
    }

    /**
     * Whether the open transaction has the locks of all these tables (lockOnce(), keepLocks()).
     *
     * @param array<int, int> $ids
     */
    public static function hasAll(array $ids): bool
    {
        $held = static::$kept ?? static::$once;
        return count(array_diff_key(array_flip($ids), $held)) === 0 && DB::connection()->getPdo()->inTransaction();
    }

    /** @var int saves that hold a lock and run the code of others now (events) */
    private static $holding = 0;
    /** @var int how often a transaction ended, or may have */
    private static $ended = 0;

    /**
     * Run a save that holds the lock of its table: what may end its transaction is counted meanwhile (forgetLocks()).
     *
     * @param \Closure(int): mixed $save gets the count to ask isHeld() with
     * @return mixed what $save gives
     */
    public static function holding(\Closure $save)
    {
        static::$holding++;
        try {
            return $save(static::$ended);
        } finally {
            static::$holding--;
        }
    }

    /**
     * Whether the transaction in which the lock was taken is still the open one. No query: the database says with every
     * answer whether a transaction is open (an ALTER TABLE of MySQL / MariaDB ends it, and Laravel does not notice).
     */
    public static function isHeld(int $count): bool
    {
        return static::$ended === $count && DB::connection()->getPdo()->inTransaction();
    }

    /**
     * Take the lock again, after isHeld() said no: in a transaction, which is begun again when it is gone, so that the
     * lock holds until the statement is written and the save ends.
     *
     * @return array{0: TableStorage|null, 1: int} the state now, and the count for isHeld()
     */
    public static function lockAgain(CustomTable $table): array
    {
        static::openAgain();
        $storage = TableStorage::lockedForWrite((int)$table->id);
        // after a deadlock somebody caught, only the next answer of the database says that the transaction is gone
        if (static::openAgain()) {
            $storage = TableStorage::lockedForWrite((int)$table->id);
        }
        return [$storage, static::$ended];
    }

    /** Begin a transaction where the save has none any more. The end of the save commits it. */
    private static function openAgain(): bool
    {
        $connection = DB::connection();
        // begun again only after a commit (an ALTER TABLE), not after the database rolled everything back
        if (method_exists($connection, 'assertNotRolledBack')) {
            $connection->assertNotRolledBack();
        }
        if ($connection->getPdo()->inTransaction()) {
            return false;
        }
        if ($connection->transactionLevel() === 0) {
            // committed with DB::commit(): the transaction() of the save commits the level it finds
            $connection->beginTransaction();
        } else {
            $connection->getPdo()->beginTransaction();
            // the savepoints of the transactions inside of it, as Laravel names them: an error rolls back to one
            for ($level = 2; $level <= $connection->transactionLevel() && $connection->getQueryGrammar()->supportsSavepoints(); $level++) {
                $connection->getPdo()->exec($connection->getQueryGrammar()->compileSavepoint('trans' . $level));
            }
        }
        // a save around this one has lost its lock too
        static::forgetLocks();
        return true;
    }

    /**
     * @return string self::JSON_ONLY | self::DUAL_WRITE | self::SHADOW_FREE
     * @throws StorageConversionException write refused (failed, a state that does not match its mode)
     */
    public static function classify(?TableStorage $storage, CustomTable $table): string
    {
        if ($storage === null) {
            return self::JSON_ONLY;
        }
        $state = $storage->state();
        if (in_array($state, StorageState::jsonOnlyWriteStates(), true) && $storage->mode() === StorageMode::JSON) {
            return self::JSON_ONLY;
        }
        if (in_array($state, StorageState::dualWriteStates(), true) && $storage->mode() === StorageMode::JSON) {
            return self::DUAL_WRITE;
        }
        // physical reads: writes keep the typed columns, value_original AND the complete JSON shadow; REHYDRATING too
        // (the copy is being written back: a row a write reaches gets it whole)
        if (in_array($state, [StorageState::PHYSICAL_READ, StorageState::REHYDRATING], true) && $storage->mode() === StorageMode::PHYSICAL) {
            return self::DUAL_WRITE;
        }
        // no JSON copy of the single-valued columns (CLEANING, CLEANED)
        if ($storage->writesWithoutShadow()) {
            return self::SHADOW_FREE;
        }
        // being prepared (a table created as physical, for a few seconds): the user is asked to try again
        if ($state === StorageState::INITIALIZING) {
            throw new \Exceedone\Exment\Exceptions\TableInitializingException(strval($table->table_name));
        }
        throw new StorageConversionException("write refused: table {$table->table_name} storage is {$storage->mode()}/{$state}", ['storage' => $storage->toArray()]);
    }
}
