<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\SchemaColumns;
use Illuminate\Support\Facades\DB;

/**
 * Storage metadata of one custom table: mode, state, generation (02 §2.1, §11.4, §15.7).
 *
 * Guards and transitions read it FRESH from custom_tables (never from the CustomTable model,
 * which is cached per request and possibly in the persistent cache), and change it only by a
 * compare-and-set on (state, generation). Before the storage migration has run the columns are
 * missing: every table is then reported as JSON, which is what it is.
 */
final class TableStorage
{
    /** @var int */
    private $tableId;
    /** @var string */
    private $mode;
    /** @var string */
    private $state;
    /** @var int */
    private $generation;

    private function __construct(int $tableId, string $mode, string $state, int $generation)
    {
        $this->tableId = $tableId;
        $this->mode = $mode;
        $this->state = $state;
        $this->generation = $generation;
    }

    /**
     * Whether the storage columns exist on custom_tables (the migration has run).
     * "Yes" may come from the listing of the columns kept between requests (SchemaColumns, under the version
     * of the schema): the columns are only ever added, and every page asks. "No" is always checked against
     * the schema: the migration may have run since.
     */
    public static function installed(): bool
    {
        // a positive answer is kept for the process (the columns are never dropped while it runs)
        if (static::$installed) {
            return true;
        }
        // a negative one only for the request: before the migration every save and every query of a value
        // asked the schema, one query each (ISS00064 H-16). Not longer: the migration may run later in the
        // same process, and it forgets the answer (forgetInstalled()).
        $installed = (bool)System::requestSession(static::INSTALLED_SESSION_KEY, function () {
            $columns = ['storage_mode', 'storage_state', 'storage_generation'];
            if (count(array_diff($columns, array_map('strtolower', SchemaColumns::listing('custom_tables')))) === 0) {
                return true;
            }
            return DB::connection()->getSchemaBuilder()->hasColumns('custom_tables', $columns);
        });
        return static::$installed = $installed;
    }

    /** Forget the answer of installed(): the migration that adds the columns calls it. */
    public static function forgetInstalled(): void
    {
        static::$installed = false;
        System::clearRequestSession(static::INSTALLED_SESSION_KEY);
    }

    private const INSTALLED_SESSION_KEY = 'exment_storage_installed';

    /** @var bool */
    private static $installed = false;

    /**
     * The table's storage metadata read from the database now.
     *
     * @param CustomTable|int|string $table
     */
    public static function fresh($table): self
    {
        $id = (int)($table instanceof CustomTable ? $table->id : $table);
        if (!static::installed()) {
            return new self($id, StorageMode::JSON, StorageState::JSON, 0);
        }
        $row = DB::table('custom_tables')->where('id', $id)->first(['storage_mode', 'storage_state', 'storage_generation']);
        if (!$row) {
            throw new \InvalidArgumentException("custom table $id not found");
        }
        return new self(
            $id,
            (string)($row->storage_mode ?? StorageMode::JSON),
            (string)($row->storage_state ?? StorageState::JSON),
            (int)($row->storage_generation ?? 0)
        );
    }

    /**
     * The table's storage metadata read under a SHARED row lock of custom_tables. Must run inside
     * a transaction: the lock is held until it ends, so a transition (an UPDATE of that row,
     * transitionTo()) waits for every write that validated the state this way, and no write
     * starts against a state that is being changed. Lock clause per driver by the query builder
     * (MySQL/MariaDB `lock in share mode`, SQL Server `with(rowlock,holdlock)`).
     *
     * @return self|null null when the storage columns are not installed or the table row is gone
     */
    public static function lockedForWrite(int $tableId): ?self
    {
        if (!static::installed()) {
            return null;
        }
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('TableStorage::lockedForWrite() needs an open transaction');
        }
        // the query builder's shared lock on every driver: LOCK IN SHARE MODE on MySQL (5.7 and 8;
        // FOR SHARE only exists from MySQL 8.0.1, and Exment still takes 5.7.8) and MariaDB,
        // WITH (ROWLOCK, HOLDLOCK) on SQL Server
        $query = DB::table('custom_tables')->where('id', $tableId)->sharedLock();
        $row = $query->first(['storage_mode', 'storage_state', 'storage_generation']);
        if (!$row) {
            return null;
        }
        return new self($tableId, (string)$row->storage_mode, (string)$row->storage_state, (int)$row->storage_generation);
    }

    /** @var float|null when the states were looked at last (the first use in this process counts as one) */
    private static $lookedAt = null;
    /** @var array<int, self> what was seen then */
    private static $seen = [];
    /** @var int how often this process learned that a table has another state than it knew */
    private static $learned = 0;
    /** @var int how often the states were looked at */
    private static $looks = 0;

    /**
     * Seconds after which a process that runs for a long time (a script, a job, a long export) looks at the states of the
     * tables again; 0: never. A conversion waits longer than this before it stops writing a form somebody may still read
     * (waitForReaders()).
     */
    public static function lookSeconds(): float
    {
        $value = config('exment.storage_look_seconds');
        if ($value === null) {
            return app()->runningUnitTests() ? 0.0 : 2.0;
        }
        return max(0.0, min(10.0, floatval($value)));
    }

    /**
     * A long process knows its tables as they were when it read them. Every lookSeconds() one query asks for the states, and
     * the table as this process holds it is brought up to date, so that its reads and searches follow a conversion made by
     * another process. A web request is shorter than that: no query.
     */
    public static function keepCurrent(CustomTable $table): void
    {
        static::lookWhenDue();
        static::takeSeen($table);
    }

    private static function takeSeen(CustomTable $table): bool
    {
        $seen = self::$seen[(int)$table->id] ?? null;
        if ($seen === null || $seen->generation() <= (int)($table->getAttribute('storage_generation') ?? 0)) {
            return false;
        }
        static::learn($table, $seen);
        return true;
    }

    /** Look at the states when the last look is older than lookSeconds(). */
    public static function lookWhenDue(): void
    {
        $now = microtime(true);
        if (self::$lookedAt === null) {
            self::$lookedAt = $now;
            return;
        }
        // the cheap comparison first: this is asked for every value that is read
        if ($now - self::$lookedAt >= 1.0 && ($seconds = static::lookSeconds()) > 0 && $now - self::$lookedAt >= $seconds) {
            static::look();
        }
    }

    /** How often this process looked (lookWhenDue): a query made before the last look may name the columns of another state. */
    public static function looks(): int
    {
        return self::$looks;
    }

    /** What was seen of the tables is forgotten (what is loaded next is newer: a restore, another job of a worker). */
    public static function forgetSeen(): void
    {
        self::$seen = [];
    }

    /**
     * Ask for the states of all tables now. In a transaction the answer is the one of its snapshot, as the rows it reads are:
     * the two belong together, and nothing is locked.
     *
     * @param bool $current the state as it is now, also in a transaction (a shared lock until it ends)
     */
    public static function look(bool $current = false): void
    {
        self::$lookedAt = microtime(true);
        self::$looks++;
        try {
            if (!static::installed()) {
                return;
            }
            $query = DB::table('custom_tables');
            if ($current && DB::transactionLevel() > 0) {
                $query->sharedLock();
            }
            foreach ($query->get(['id', 'storage_mode', 'storage_state', 'storage_generation']) as $row) {
                self::$seen[(int)$row->id] = new self((int)$row->id, (string)($row->storage_mode ?? StorageMode::JSON), (string)($row->storage_state ?? StorageState::JSON), (int)($row->storage_generation ?? 0));
            }
        } catch (\Throwable $ex) {
            // asked again next time
        }
    }

    /**
     * A row says that this process may not know the state of its table: ask now (once a second for all such rows; a state
     * stays much longer than that before a form of the rows is taken away, waitForReaders()).
     *
     * @return bool whether the table has another state than this process knew
     */
    public static function lookAgain(CustomTable $table): bool
    {
        $now = microtime(true);
        if (self::$askedAt === null || $now - self::$askedAt >= 1.0) {
            self::$askedAt = $now;
            static::look(true);
        }
        return static::takeSeen($table);
    }

    /**
     * A write was refused under the lock, as the table (its name in the database, maybe with an alias) has another state than
     * this process knew.
     *
     * @return bool whether this process knows a newer state now
     */
    public static function learnNow(string $from): bool
    {
        $table = CustomTable::firstRecordCacheBy(['suuid'], [preg_split('/\s/u', substr($from, 5))[0] ?? '']);
        if (!($table instanceof CustomTable)) {
            return false;
        }
        static::look(true);
        return static::takeSeen($table);
    }

    /** @var float|null when lookAgain() asked last */
    private static $askedAt = null;

    /** The table as this process holds it gets the state it has. */
    public static function learn(CustomTable $table, self $storage): void
    {
        $names = ['storage_mode' => $storage->mode(), 'storage_state' => $storage->state(), 'storage_generation' => $storage->generation()];
        // only these: the table may be one that is being changed
        $table->forceFill($names)->syncOriginalAttributes(array_keys($names));
        self::$learned++;
        SchemaColumns::readAgain(getDBTableName($table));
    }

    /** How often learn() ran: a row read before the last time may be in the form of before (CustomValue). */
    public static function learned(): int
    {
        return self::$learned;
    }

    /**
     * Before a step after which a form of the rows is not written any more (the JSON copy, the typed columns): wait until every
     * process had the time to learn the state that was there before (keepCurrent()), counted from the last change of the state.
     */
    public static function waitForReaders(int $tableId): void
    {
        $seconds = static::lookSeconds();
        if ($seconds <= 0) {
            return;
        }
        $last = DB::table('custom_table_storage_transitions')->where('custom_table_id', $tableId)->orderByDesc('id')->value('created_at');
        if ($last === null) {
            return;
        }
        $wait = \Carbon\Carbon::parse(strval($last))->getTimestamp() + $seconds + 2.0 - microtime(true);
        if ($wait > 0) {
            usleep((int)(min($wait, $seconds + 2.0) * 1000000));
        }
    }

    /**
     * The storage metadata as the (request/persistent-cached) CustomTable model holds it - for
     * READ routing only, never for guards or transitions. A stale value is safe for reads in
     * every reachable state: from dualwrite to physical_read the JSON shadow and the typed
     * columns are written together, so either source returns the same public value; only the
     * L5 query semantics of a stale reader lag one request/job behind a cutover or rollback.
     */
    public static function fromModel(CustomTable $table): self
    {
        static::keepCurrent($table);
        $mode = $table->getAttribute('storage_mode');
        $state = $table->getAttribute('storage_state');
        return new self(
            (int)$table->id,
            $mode === null ? StorageMode::JSON : (string)$mode,
            $state === null ? StorageState::JSON : (string)$state,
            (int)($table->getAttribute('storage_generation') ?? 0)
        );
    }

    /**
     * Whether application data access to the table is refused (02 §16), from the loaded custom_tables
     * row: the same answer as installed() && fromModel($table)->refusesDataAccess(), without a query of
     * the schema in the usual case. A row without storage_state (before the migration that adds the
     * columns, or read before it) is JSON and never refused; only a row in a refused state asks
     * installed() (a row kept from before a restore of an older schema is not trusted alone).
     *
     * A refused state is read again from the database: the loaded row may be older than it (a model kept in the cache
     * while the table was being initialized, by this process or another one). When the table is ready, the loaded
     * row is brought up to date (the reads of this request follow its storage) and the cache is cleared, instead of
     * refusing the access until the cache is made again.
     */
    public static function refusesDataAccessOf(CustomTable $table): bool
    {
        if (!static::fromModel($table)->refusesDataAccess()) {
            return false;
        }
        if (!static::installed()) {
            return false;
        }
        try {
            $fresh = static::fresh($table);
        } catch (\InvalidArgumentException $ex) {
            return true;
        }
        if ($fresh->refusesDataAccess()) {
            return true;
        }
        $table->forceFill([
            'storage_state' => $fresh->state(),
            'storage_mode' => $fresh->mode(),
            'storage_generation' => $fresh->generation(),
        ]);
        $table->syncOriginalAttributes(['storage_state', 'storage_mode', 'storage_generation']);
        // its columns and the rest were loaded with it: read again
        $table->setRelations([]);
        \Exceedone\Exment\Model\System::clearCache();
        return false;
    }

    /** Application data access (reads and writes of values) is refused in this state: schema being prepared (02 §16). */
    public function refusesDataAccess(): bool
    {
        return in_array($this->state, \Exceedone\Exment\Enums\StorageState::dataAccessRefusedStates(), true);
    }

    /** Single-valued typed columns are the read source (storage_mode physical, physical-read state). */
    public function readsPhysical(): bool
    {
        return $this->mode === StorageMode::PHYSICAL && in_array($this->state, StorageState::physicalReadStates(), true);
    }

    /**
     * Writes keep no JSON copy of the single-valued columns (StorageState::shadowFreeWriteStates, storage_mode
     * physical): CLEANING and CLEANED.
     */
    public function writesWithoutShadow(): bool
    {
        return $this->mode === StorageMode::PHYSICAL && in_array($this->state, StorageState::shadowFreeWriteStates(), true);
    }

    /**
     * The JSON shadow is complete and synchronized (every projecting write state). Not in CLEANING, CLEANED and
     * REHYDRATING (rowsMayLackCopy).
     */
    public function hasCompleteShadow(): bool
    {
        if ($this->rowsMayLackCopy()) {
            return false;
        }
        return in_array($this->state, array_merge(StorageState::jsonOnlyWriteStates(), StorageState::projectingWriteStates()), true);
    }

    /**
     * A row of the table may have no JSON copy of its single-valued columns (StorageState::rowsWithoutCopyStates,
     * storage_mode physical): CLEANING, CLEANED, REHYDRATING.
     */
    public function rowsMayLackCopy(): bool
    {
        return $this->mode === StorageMode::PHYSICAL && in_array($this->state, StorageState::rowsWithoutCopyStates(), true);
    }

    /** The table keeps no JSON copy of its single-valued columns at all: CLEANED (storage_mode physical). */
    public function isCleaned(): bool
    {
        return $this->mode === StorageMode::PHYSICAL && $this->state === StorageState::CLEANED;
    }

    /**
     * Ids of the tables whose state is not plain JSON (fresh). Empty before the migration.
     *
     * @return array<int, int>
     */
    public static function nonJsonTableIds(): array
    {
        if (!static::installed()) {
            return [];
        }
        return DB::table('custom_tables')
            ->where(function ($query) {
                $query->where('storage_state', '<>', StorageState::JSON)
                    ->orWhere('storage_mode', '<>', StorageMode::JSON);
            })
            ->pluck('id')->map(function ($id) {
                return (int)$id;
            })->all();
    }

    /**
     * Ids of the tables that are neither plain JSON nor settled on physical reading (storage_mode physical, state
     * physical_read or cleaned): the tables in the middle of a conversion (initializing, provisioned, dual-write ...
     * awaiting confirmation, cleaning, rehydrating, failed). Their schema and their data are about to change, so a load that replaces the
     * whole database waits for them (fresh). Empty before the migration.
     *
     * @return array<int, int>
     */
    public static function inConversionTableIds(): array
    {
        if (!static::installed()) {
            return [];
        }
        return DB::table('custom_tables')
            ->where(function ($query) {
                $query->where('storage_state', '<>', StorageState::JSON)
                    ->orWhere('storage_mode', '<>', StorageMode::JSON);
            })
            ->where(function ($query) {
                $query->whereNotIn('storage_state', [StorageState::PHYSICAL_READ, StorageState::CLEANED])
                    ->orWhere('storage_mode', '<>', StorageMode::PHYSICAL);
            })
            ->pluck('id')->map(function ($id) {
                return (int)$id;
            })->all();
    }

    /**
     * Ids of the tables settled on physical reading (storage_mode physical, state physical_read or cleaned; fresh).
     * Empty before the migration.
     *
     * @return array<int, int>
     */
    public static function physicalReadTableIds(): array
    {
        if (!static::installed()) {
            return [];
        }
        return DB::table('custom_tables')
            ->whereIn('storage_state', [StorageState::PHYSICAL_READ, StorageState::CLEANED])
            ->where('storage_mode', StorageMode::PHYSICAL)
            ->pluck('id')->map(function ($id) {
                return (int)$id;
            })->all();
    }

    /**
     * Ids of the tables whose rows may have no JSON copy of their single-valued columns (storage_mode physical, state
     * cleaning, cleaned or rehydrating; fresh): what a backup marks (Backup::writeVersionFile). Empty before the
     * migration.
     *
     * @return array<int, int>
     */
    public static function withoutCopyTableIds(): array
    {
        if (!static::installed()) {
            return [];
        }
        return DB::table('custom_tables')
            ->whereIn('storage_state', StorageState::rowsWithoutCopyStates())
            ->where('storage_mode', StorageMode::PHYSICAL)
            ->pluck('id')->map(function ($id) {
                return (int)$id;
            })->all();
    }

    /**
     * The table's storage metadata read under an EXCLUSIVE row lock of custom_tables (transitions).
     * Must run inside a transaction; waits for every write holding the shared lock.
     */
    public static function lockedForTransition(int $tableId): self
    {
        if (!static::installed()) {
            throw new \RuntimeException('the storage columns of custom_tables are not installed (run the migrations)');
        }
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('TableStorage::lockedForTransition() needs an open transaction');
        }
        $row = DB::table('custom_tables')->where('id', $tableId)->lockForUpdate()
            ->first(['storage_mode', 'storage_state', 'storage_generation']);
        if (!$row) {
            throw new \InvalidArgumentException("custom table $tableId not found");
        }
        return new self($tableId, (string)$row->storage_mode, (string)$row->storage_state, (int)$row->storage_generation);
    }

    /**
     * Compare-and-set transition: succeeds only when the row still has the state and generation
     * this object was read with. The generation is incremented when the read source or the write
     * target changes (§11.4); a schema-only step (provisioning) does not change either.
     *
     * @return self|null the new metadata, or null when another process changed the row first
     */
    public function transitionTo(string $state, string $mode, bool $bumpGeneration): ?self
    {
        if (!StorageState::isValid($state) || !StorageMode::isValid($mode)) {
            throw new \InvalidArgumentException("invalid storage state/mode: $state/$mode");
        }
        StorageWriteGate::forgetLocks();
        if (!static::installed()) {
            throw new \RuntimeException('the storage columns of custom_tables are not installed (run the migrations)');
        }
        $generation = $bumpGeneration ? $this->generation + 1 : $this->generation;
        $updated = DB::table('custom_tables')
            ->where('id', $this->tableId)
            ->where('storage_state', $this->state)
            ->where('storage_mode', $this->mode)
            ->where('storage_generation', $this->generation)
            ->update([
                'storage_state' => $state,
                'storage_mode' => $mode,
                'storage_generation' => $generation,
            ]);
        if ($updated !== 1) {
            return null;
        }
        // The cached CustomTable models are stale now. Same invalidation as any save of a
        // CustomTable today (ClearCacheTrait => System::clearCache()); other processes keep
        // their cached model until their own cache is cleared - which is why guards read fresh
        // and why request/job generation checks are a later block (§11.4).
        // after commit when called inside a transaction (a cache rebuilt before the commit would
        // hold the old state)
        System::clearCacheAfterCommit();
        return new self($this->tableId, $mode, $state, $generation);
    }

    public function tableId(): int
    {
        return $this->tableId;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function state(): string
    {
        return $this->state;
    }

    public function generation(): int
    {
        return $this->generation;
    }

    /** Plain JSON table: the only state in which existing behaviour applies unchanged. */
    public function isJson(): bool
    {
        return $this->mode === StorageMode::JSON && $this->state === StorageState::JSON;
    }

    /** @return array{mode: string, state: string, generation: int} */
    public function toArray(): array
    {
        return ['mode' => $this->mode, 'state' => $this->state, 'generation' => $this->generation];
    }
}
