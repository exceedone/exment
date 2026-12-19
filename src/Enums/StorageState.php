<?php

namespace Exceedone\Exment\Enums;

/**
 * Conversion phase of a custom table (hybrid storage, 02 §15.7 table; FAILED from §11.4).
 *
 * Reachable through internal code only (no route/command/UI; ConversionAvailability unavailable
 * in production): JSON -> PROVISIONING -> PROVISIONED and back to JSON (PhysicalSchemaManager), PROVISIONED -> DUALWRITE ->
 * BACKFILLING -> VERIFYING -> AWAITING_CONFIRMATION and back to PROVISIONED
 * (StorageTransitions). INITIALIZING: PhysicalTableInitializer (a table created as physical). PHYSICAL_READ via cutover
 * or initialization. CLEANING, CLEANED and FAILED are not entered by any code.
 *
 * CLEANED (shadow-free writes, being prepared): the JSON `value` keeps only the multi-valued columns and the keys
 * that are not columns; every single-valued column is in its typed column and value_original only. Its writes are
 * implemented (shadowFreeWriteStates()); no transition enters it yet.
 */
class StorageState extends EnumBase
{
    public const JSON = 'json';
    /**
     * The typed columns are being added (the provision job runs, or it stopped before it finished): the table
     * is claimed (the column guard refuses column changes), JSON is still the only read and write target.
     * PROVISIONED is entered only after every column is there (ISS00064: the page said "prepared" while the
     * columns were still being added). A stopped provision stays here; running it again continues it.
     */
    public const PROVISIONING = 'provisioning';
    public const PROVISIONED = 'provisioned';
    public const DUALWRITE = 'dualwrite';
    public const BACKFILLING = 'backfilling';
    public const VERIFYING = 'verifying';
    public const AWAITING_CONFIRMATION = 'awaiting_confirmation';
    public const PHYSICAL_READ = 'physical_read';
    public const CLEANING = 'cleaning';
    public const CLEANED = 'cleaned';
    public const FAILED = 'failed';
    /**
     * A table created directly as physical, while its schema is being prepared (02 §16): application
     * data access (reads and writes) is refused; administration (column list, deletion, the conversion
     * screen, recovery) works. Entered from JSON under the exclusive storage lock after the table is
     * proven empty; left for PHYSICAL_READ (schema validated) or back to JSON (cancel).
     */
    public const INITIALIZING = 'initializing';

    /**
     * States whose single-valued columns are read from the physical columns (storage_mode physical).
     *
     * @return array<int, string>
     */
    public static function physicalReadStates(): array
    {
        return [self::PHYSICAL_READ, self::CLEANING, self::CLEANED];
    }

    /**
     * Writes go to the JSON value only (as before). PROVISIONING / PROVISIONED: the schema is being
     * added or exists but nothing writes it - provisioning alone never activates dual-write.
     *
     * @return array<int, string>
     */
    public static function jsonOnlyWriteStates(): array
    {
        return [self::JSON, self::PROVISIONING, self::PROVISIONED];
    }

    /**
     * Model writes go to JSON + typed columns + value_original in one statement; reads stay JSON
     * (§15.7: dualwrite ... awaiting_confirmation, storage_mode json).
     *
     * @return array<int, string>
     */
    public static function dualWriteStates(): array
    {
        return [self::DUALWRITE, self::BACKFILLING, self::VERIFYING, self::AWAITING_CONFIRMATION];
    }

    /**
     * Writes carry the projection (typed columns + value_original) AND the complete JSON value
     * (the shadow in PHYSICAL_READ): the dual-write states (storage_mode json) and PHYSICAL_READ
     * (storage_mode physical).
     *
     * @return array<int, string>
     */
    public static function projectingWriteStates(): array
    {
        return array_merge(static::dualWriteStates(), [self::PHYSICAL_READ]);
    }

    /**
     * Application data access is refused entirely (reads and writes): the schema is being prepared.
     *
     * @return array<int, string>
     */
    public static function dataAccessRefusedStates(): array
    {
        return [self::INITIALIZING];
    }

    /**
     * Writes keep no JSON copy of the single-valued columns (storage_mode physical): a model save writes the typed
     * columns and value_original and leaves the keys of the single-valued columns out of `value`; a set-based write
     * writes the typed column of a single-valued column directly, without the JSON. CLEANED only (no code enters it
     * yet); CLEANING has no write path of its own (refused).
     *
     * @return array<int, string>
     */
    public static function shadowFreeWriteStates(): array
    {
        return [self::CLEANED];
    }

    /**
     * Writes are refused: CLEANING (the cleanup of the JSON is not implemented), FAILED (§11.4).
     *
     * @return array<int, string>
     */
    public static function writeRefusedStates(): array
    {
        return [self::CLEANING, self::FAILED];
    }
}
