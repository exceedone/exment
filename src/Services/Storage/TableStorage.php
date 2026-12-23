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

    /**
     * The storage metadata as the (request/persistent-cached) CustomTable model holds it - for
     * READ routing only, never for guards or transitions. A stale value is safe for reads in
     * every reachable state: from dualwrite to physical_read the JSON shadow and the typed
     * columns are written together, so either source returns the same public value; only the
     * L5 query semantics of a stale reader lag one request/job behind a cutover or rollback.
     */
    public static function fromModel(CustomTable $table): self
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
