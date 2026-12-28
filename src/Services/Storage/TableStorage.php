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

    /** @var float|null when the states were looked at last (seconds of hrtime(): it never goes back); null: not yet */
    private static $lookedAt = null;
    /** @var array<int, self> what was seen then */
    private static $seen = [];
    /** @var array<string, int> how often this process learned that a table (its name in the database) has another state */
    private static $learned = [];
    /** @var bool whether the last look was in a transaction */
    private static $sawAnOldState = false;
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
        if (!static::takeSeen($table)) {
            // the definitions may have been thrown away and loaded again, as they are now: learned too
            $id = (int)$table->id;
            $generation = (int)($table->getAttribute('storage_generation') ?? 0);
            if (isset(self::$last[$id]) && self::$last[$id][0] >= $generation) {
                return;
            }
            // in a transaction the rows may be older than what was loaded now: the state its rows belong to
            if (DB::transactionLevel() > 0 && static::lookSeconds() > 0 && !($generation === 0 && !isset(self::$last[$id]) && StorageWriteGate::neverConverts())) {
                $generation = static::ofTheRows($table);
                if (isset(self::$last[$id]) && self::$last[$id][0] >= $generation) {
                    return;
                }
            }
            if (isset(self::$last[$id])) {
                static::count(getDBTableName($table), self::$last[$id][1]);
            }
            self::$last[$id] = [$generation, static::known($table)->readsPhysical()];
        }
    }

    /**
     * The table as this process holds it gets the state that the rows of the open transaction belong to: the one an ordinary
     * SELECT in it gives. It was loaded in the transaction, maybe as another process converted it since the beginning.
     *
     * @return int its generation
     */
    private static function ofTheRows(CustomTable $table): int
    {
        $row = DB::table('custom_tables')->useWritePdo()->where('id', $table->id)->first(['id', 'storage_mode', 'storage_state', 'storage_generation']);
        $known = (int)($table->getAttribute('storage_generation') ?? 0);
        if ($row === null || (int)($row->storage_generation ?? 0) >= $known) {
            return $known;
        }
        static::saw($row);
        self::$sawAnOldState = true; // the present one is asked for after the transaction
        static::fill($table, self::$seen[(int)$row->id]);
        return (int)$row->storage_generation;
    }

    private static function fill(CustomTable $table, self $storage): void
    {
        $names = ['storage_mode' => $storage->mode(), 'storage_state' => $storage->state(), 'storage_generation' => $storage->generation()];
        // only these: the table may be one that is being changed
        $table->forceFill($names)->syncOriginalAttributes(array_keys($names));
    }

    /** @var array<int, array{0: int, 1: bool}> the generation this process knew last, and whether the table read its typed columns */
    private static $last = [];

    /** The state of a table is another one from here on (learned()). */
    private static function count(string $name, bool $wasPhysical): void
    {
        $when = static::learned($name);
        self::$physicalAt[$name][$when] = $wasPhysical;
        self::$learned[$name] = $when + 1;
        self::$changedAt[$name] = ++self::$changes;
    }

    /** @var int how often this process learned anything (count()) */
    private static $changes = 0;
    /** @var array<string, int> changes() when the state of a table changed last, as this process knows it */
    private static $changedAt = [];

    public static function changes(): int
    {
        return self::$changes;
    }

    /** Whether this process learned another state of a table after $changes. */
    public static function changedSince(CustomTable $table, int $changes): bool
    {
        static::keepCurrent($table);
        return (self::$changedAt[getDBTableName($table)] ?? 0) > $changes;
    }

    private static function takeSeen(CustomTable $table): bool
    {
        $seen = self::$seen[(int)$table->id] ?? null;
        if ($seen === null) {
            return false;
        }
        $known = (int)($table->getAttribute('storage_generation') ?? 0);
        // the first step (its typed columns are made) does not count the generation up, and a write has to take the lock from
        // then on (StorageWriteGate::skipsGate)
        $prepared = $seen->generation() === $known && !$seen->isJson() && ($table->getAttribute('storage_state') ?? StorageState::JSON) === StorageState::JSON;
        if ($seen->generation() <= $known && !$prepared && !static::isCopyBack($table, $seen)) {
            return false;
        }
        static::learn($table, $seen);
        return true;
    }

    /**
     * The end of the way back (rehydrating -> physical_read) does not count the generation up either. A generation never goes
     * from physical_read to rehydrating, so an answer that comes late changes nothing.
     */
    private static function isCopyBack(CustomTable $table, self $seen): bool
    {
        return $seen->generation() === (int)($table->getAttribute('storage_generation') ?? 0) && $seen->mode() === StorageMode::PHYSICAL
            && $seen->state() === StorageState::PHYSICAL_READ && $table->getAttribute('storage_state') === StorageState::REHYDRATING;
    }

    /**
     * This process changed the state of a table: known at once, so that a query made after it is not taken for one of before.
     * Not in a transaction, which may be rolled back.
     */
    public static function changedHere(CustomTable $table, self $storage): void
    {
        if (DB::transactionLevel() > 0) {
            return;
        }
        self::$seen[$storage->tableId()] = $storage;
        static::takeSeen($table);
    }

    /**
     * Look at the states when the last look is older than lookSeconds(). Before the first one the tables may have been loaded
     * at any moment since the process (or the request) began: a script that reads a large file first looks at once.
     */
    public static function lookWhenDue(): void
    {
        $now = static::clock();
        if (self::$lookedAt === null) {
            $began = floatval($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
            $ago = microtime(true) - $began;
            // a clock that was set in between says nothing: as if it was long ago
            self::$lookedAt = $now - ($ago >= 0 && $ago < 3600 ? $ago : 3600);
        }
        // what was seen in a transaction is as old as its beginning: asked again once it is over (also in the callbacks that run
        // after the commit)
        if (self::$sawAnOldState && DB::transactionLevel() === 0 && static::lookSeconds() > 0) {
            static::look();
            return;
        }
        // the cheap comparison first: this is asked for every value that is read
        if ($now - self::$lookedAt >= 1.0 && ($seconds = static::lookSeconds()) > 0 && $now - self::$lookedAt >= $seconds) {
            static::look();
        }
    }

    private static function clock(): float
    {
        return hrtime(true) / 1e9;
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
        try {
            // what is loaded next may be newer than the rows an open transaction sees (assertRowsOfNow())
            self::$loadsAgain = self::$loadsAgain || (static::$installed && DB::transactionLevel() > 0);
        } catch (\Throwable $ex) {
            // no database yet
        }
    }

    /** @var bool whether the definitions were thrown away in the open transaction */
    private static $loadsAgain = false;

    /** The transaction ended: the next one has rows of its own. */
    public static function transactionEnded(): void
    {
        self::$loadsAgain = false;
    }

    /**
     * Ask for the states of all tables now. In a transaction the answer is the one of its snapshot, as the rows it reads are:
     * the two belong together, and nothing is locked.
     */
    public static function look(): void
    {
        self::$lookedAt = static::clock();
        self::$looks++;
        self::$sawAnOldState = DB::transactionLevel() > 0;
        try {
            if (static::installed()) {
                foreach (DB::table('custom_tables')->useWritePdo()->get(['id', 'storage_mode', 'storage_state', 'storage_generation']) as $row) {
                    static::saw($row);
                }
            }
        } catch (\Throwable $ex) {
            if (DB::transactionLevel() > 0) {
                throw $ex; // the transaction may be gone (a deadlock): its caller has to know
            }
            // asked again next time
        }
    }

    /**
     * The state of one table as it is now, also in a transaction: with a shared lock on its row there, as a save takes it.
     *
     * @return bool whether the table has another state than this process knew
     */
    private static function lookAt(CustomTable $table): bool
    {
        if (!static::installed()) {
            return false;
        }
        $query = DB::table('custom_tables')->useWritePdo()->where('id', $table->id);
        if (DB::transactionLevel() > 0) {
            $query->sharedLock();
        }
        $row = $query->first(['id', 'storage_mode', 'storage_state', 'storage_generation']);
        if ($row !== null) {
            static::saw($row);
            static::assertRowsOfNow($table, self::$seen[(int)$table->id]);
            if (DB::transactionLevel() > 0 && static::isCopyBack($table, self::$seen[(int)$table->id])) {
                // the rows this transaction sees may be the ones of before the copy was written back
                $own = DB::table('custom_tables')->useWritePdo()->where('id', $table->id)->first(['id', 'storage_mode', 'storage_state', 'storage_generation']);
                if ($own !== null) {
                    static::saw($own);
                }
            }
        }
        return static::takeSeen($table);
    }

    /**
     * A transaction that has read something before a step of a conversion sees the rows of then until it ends (REPEATABLE
     * READ), and a locked look says the state of now: a search by that state would find nothing, and an import would make
     * records that are there. So it is refused, whole: every further write of a value, and its commit (StorageWriteGate). The
     * state its rows belong to is the one an ordinary SELECT in it gives. No query unless the state is another one than known,
     * or the definitions were loaded again in this transaction.
     *
     * @param self $locked the state, read with a lock
     */
    public static function assertRowsOfNow(CustomTable $table, self $locked): void
    {
        if (DB::transactionLevel() < 1 || (!self::$loadsAgain && $locked->generation() === (int)($table->getAttribute('storage_generation') ?? 0))) {
            return;
        }
        $generation = DB::table('custom_tables')->useWritePdo()->where('id', $table->id)->value('storage_generation');
        if (intval($generation) !== $locked->generation()) {
            throw StorageWriteGate::refuseTransaction($table);
        }
    }

    /** @param \stdClass $row */
    private static function saw($row): void
    {
        self::$seen[(int)$row->id] = new self((int)$row->id, (string)($row->storage_mode ?? StorageMode::JSON), (string)($row->storage_state ?? StorageState::JSON), (int)($row->storage_generation ?? 0));
    }

    /**
     * A row says that this process may not know the state of its table: ask now (once a second for all such rows of a table; a
     * state stays much longer than that before a form of the rows is taken away, waitForReaders()).
     *
     * @return bool whether the table has another state than this process knew
     */
    public static function lookAgain(CustomTable $table): bool
    {
        $now = static::clock();
        if ($now - (self::$askedAt[(int)$table->id] ?? -1.0) >= 1.0) {
            self::$askedAt[(int)$table->id] = $now;
            return static::lookAt($table);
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
        return $table instanceof CustomTable && static::lookAt($table);
    }

    /** @var array<int, float> when lookAgain() asked last, by table */
    private static $askedAt = [];

    /** The table as this process holds it gets the state it has. */
    public static function learn(CustomTable $table, self $storage): void
    {
        $name = getDBTableName($table);
        $id = (int)$table->id;
        static::count($name, self::$last[$id][1] ?? static::known($table)->readsPhysical());
        self::$last[$id] = [$storage->generation(), $storage->readsPhysical()];
        static::fill($table, $storage);
        SchemaColumns::readAgain($name);
    }

    /** @var array<string, array<int, bool>> whether a table read its typed columns, as this process knew it, by learned() */
    private static $physicalAt = [];

    /** Whether a table read its typed columns, as this process knew it, when learned() was $when. */
    public static function wasPhysical(CustomTable $table, int $when): bool
    {
        return self::$physicalAt[getDBTableName($table)][$when] ?? static::known($table)->readsPhysical();
    }

    /** How often learn() ran for a table: a row of it read before the last time may be in the form of before (CustomValue). */
    public static function learned(string $dbTableName): int
    {
        return self::$learned[$dbTableName] ?? 0;
    }

    /**
     * Before a step after which a form of the rows is not there any more (the JSON copy, the typed columns): wait until every
     * process had the time to learn the state of now (keepCurrent()). Only the reads need it: a write takes the lock of the
     * state (StorageWriteGate), so a step waits for the end of the ones made for the state of before, and a read that is
     * running gets the rows as they were when it began. Always the whole time: the clock of the server that changed the state
     * may be another one. Not when the state changed more than a minute ago.
     */
    public static function waitForReaders(int $tableId): void
    {
        $seconds = static::lookSeconds();
        if ($seconds <= 0) {
            return;
        }
        $last = DB::table('custom_table_storage_transitions')->where('custom_table_id', $tableId)->orderByDesc('id')->value('created_at');
        if ($last !== null && now()->getTimestamp() - \Carbon\Carbon::parse(strval($last))->getTimestamp() <= 60) {
            usleep((int)(($seconds + 2.0) * 1000000));
        }
    }

    /** @var float|null the seconds a step waits for the lock of its table (waitingAtMost()) */
    private static $waitAtMost = null;

    /**
     * Run steps that wait for the lock of a table for $seconds at the most (a queued job: it is queued again).
     *
     * @template T
     * @param \Closure(): T $steps
     * @return T
     */
    public static function waitingAtMost(float $seconds, \Closure $steps)
    {
        $before = self::$waitAtMost;
        self::$waitAtMost = $seconds;
        try {
            return $steps();
        } finally {
            self::$waitAtMost = $before;
        }
    }

    /** How long a command or the jobs of a conversion wait for the long processes that write to the table. */
    public static function waitSeconds(): float
    {
        return max(1.0, floatval(config('exment.storage_switch_wait_seconds') ?? 600));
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
        return static::known($table);
    }

    private static function known(CustomTable $table): self
    {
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
     * Must run inside a transaction; waits for every write holding the shared lock, and says in words when one of them goes
     * on longer (an import in one transaction).
     */
    public static function lockedForTransition(int $tableId): self
    {
        if (!static::installed()) {
            throw new \RuntimeException('the storage columns of custom_tables are not installed (run the migrations)');
        }
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('TableStorage::lockedForTransition() needs an open transaction');
        }
        $row = static::lockWhenFree($tableId);
        if (!$row) {
            throw new \InvalidArgumentException("custom table $tableId not found");
        }
        return new self($tableId, (string)$row->storage_mode, (string)$row->storage_state, (int)$row->storage_generation);
    }

    /**
     * The lock of a step. It is asked for without waiting (NOWAIT), every 50 ms: a waiting one holds up every save that comes
     * after it, and may end one of them with a deadlock. Nobody waits for the tries, so there are no pauses between them: on a
     * table where many people save there are only short moments without a save. In the end nothing was changed, and the step can
     * be started again.
     */
    private static function lockWhenFree(int $tableId): ?\stdClass
    {
        $query = fn () => DB::table('custom_tables')->where('id', $tableId);
        $columns = ['storage_mode', 'storage_state', 'storage_generation'];
        if (!in_array(PhysicalSchemaManager::driverFamily(), ['mysql', 'mariadb'], true)) {
            return $query()->lockForUpdate()->first($columns);
        }
        $end = static::clock() + (self::$waitAtMost ?? (app()->runningInConsole() ? static::waitSeconds() : 15.0));
        while (true) {
            try {
                return $query()->lock('for update nowait')->first($columns);
            } catch (\Illuminate\Database\QueryException $ex) {
                if (!DdlLockTimeout::isLockWait($ex)) {
                    throw $ex;
                }
            }
            // (a server set to end the transaction at such an error: innodb_rollback_on_timeout)
            if (static::clock() > $end || !DB::connection()->getPdo()->inTransaction()) {
                throw new \Exceedone\Exment\Exceptions\StorageStepWaitedException(strval(exmtrans('storage_conversion.message_step_waited', [
                    'table' => strval(CustomTable::getEloquent($tableId)->table_view_name ?? $tableId),
                ])), []);
            }
            usleep(50000);
        }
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
        // Above every generation the table has records of: with an older custom_tables imported over the database (a backup
        // from before a conversion) the numbers would come again, and the runs of then would count for the ones of now.
        $generation = $bumpGeneration ? max($this->generation, static::recordedGeneration($this->tableId)) + 1 : $this->generation;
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

    /** The highest generation the runs and the history of the conversions of a table have. */
    public static function recordedGeneration(int $tableId): int
    {
        $schema = DB::connection()->getSchemaBuilder();
        $highest = 0;
        foreach (['custom_table_storage_runs' => 'generation', 'custom_table_storage_transitions' => 'to_generation'] as $name => $column) {
            if ($schema->hasTable($name)) {
                $highest = max($highest, (int)DB::table($name)->where('custom_table_id', $tableId)->max($column));
            }
        }
        return $highest;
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
