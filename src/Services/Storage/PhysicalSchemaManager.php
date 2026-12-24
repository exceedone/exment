<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Physical schema of a converted table (Stage B block 1): plan, provision, deprovision of the
 * typed staging columns of single-valued columns (02 §3, §6, §13.4 "provisioned", §15.7).
 *
 * Scope and rules
 *  - Only `pcol_<suuid>` staging columns (PhysicalNaming) are ever created or dropped. Existing
 *    columns - in particular the generated `column_<suuid>` index columns of JSON mode - are
 *    never dropped, replaced or renamed; a name collision is a blocker, reported in the plan.
 *  - Multi-valued columns get nothing (they stay in JSON, R2).
 *  - Columns are added nullable, without default and without index (indexes come with the
 *    physical-read phase, §15.9); no value_original column yet (its format is open).
 *  - Never called from a read/query path. No command or screen calls it yet: provisioning
 *    requires ConversionAvailability, which is unavailable in production.
 *  - DDL auto-commits on MySQL/MariaDB: every step is idempotent and re-checks the live schema;
 *    a failed run leaves the table 'provisioning' and is resumed by calling provision() again.
 */
class PhysicalSchemaManager
{
    /** MySQL/MariaDB InnoDB: max row size of non-LOB data; max columns; max secondary indexes; max key bytes (DYNAMIC). */
    public const MYSQL_MAX_ROW_BYTES = 65535;
    public const MYSQL_MAX_COLUMNS = 1017;
    public const MYSQL_MAX_INDEXES = 64;
    public const MYSQL_MAX_KEY_BYTES = 3072;
    /** SQL Server: max fixed-length in-row bytes; max columns; max nonclustered indexes; max nonclustered key bytes. */
    public const SQLSRV_MAX_FIXED_ROW_BYTES = 8060;
    public const SQLSRV_MAX_COLUMNS = 1024;
    public const SQLSRV_MAX_INDEXES = 999;
    public const SQLSRV_MAX_KEY_BYTES = 1700;

    /**
     * The code (details 'code') of the refusal of dropEmptyStagingColumns() when a staging column still holds values: after a
     * cancelled conversion the staging cleanup comes first. The screen says so in the user's language.
     */
    public const REFUSAL_HOLDS_VALUES = 'staging_holds_values';

    /** @var ConversionAvailability */
    private $availability;

    public function __construct(ConversionAvailability $availability)
    {
        $this->availability = $availability;
    }

    /** 'mysql' (MySQL and MariaDB) or 'sqlsrv'. */
    public static function driverFamily(): string
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlsrv') {
            return 'sqlsrv';
        }
        if ($driver === 'mariadb') {
            return 'mariadb';
        }
        // Exment may run MariaDB through the mysql driver: ask the server once per process
        if (!isset(self::$familyOfMysqlDriver)) {
            try {
                self::$familyOfMysqlDriver = \Schema::isMariaDB() ? 'mariadb' : 'mysql';
            } catch (\Throwable $ex) {
                return 'mysql';
            }
        }
        return self::$familyOfMysqlDriver;
    }

    /** @var string|null */
    private static $familyOfMysqlDriver;

    // ------------------------------------------------------------------ plan

    /**
     * Plan the staging columns of a table against the live schema. Reads only; no DDL. When the row has no room for them,
     * every varchar is planned as a mediumtext (12 bytes, PhysicalColumnType::creationType), also of a searched column: a
     * table with many searched choices keeps its index columns while it has the JSON copy (2,306 bytes each), and is
     * sorted by them (PhysicalTextSearch::sortKey).
     */
    public function plan(CustomTable $table): PhysicalSchemaPlan
    {
        $plan = $this->planAs($table, false);
        $codes = array_column($plan->blockers(), 'code');
        if (count(array_intersect($codes, ['row_size_exceeded', 'inrow_size_exceeded'])) > 0 && PhysicalColumnType::unsearchedAsText()) {
            $asText = $this->planAs($table, true);
            return count($asText->blockers()) < count($codes) ? $asText : $plan;
        }
        return $plan;
    }

    /** What a STORED sort column may take of the page of a record: 40 bytes of its text, and its share of the header. */
    private const SORT_COLUMN_IN_ROW_BYTES = 41;

    private function planAs(CustomTable $table, bool $allAsText): PhysicalSchemaPlan
    {
        $db_table_name = getDBTableName($table);
        $schema = DB::connection()->getSchemaBuilder();
        if (!$schema->hasTable($db_table_name)) {
            return new PhysicalSchemaPlan($db_table_name, [], [['code' => 'value_table_missing', 'message' => "value table $db_table_name does not exist"]], [], []);
        }
        $family = static::driverFamily();
        $isSqlServer = $family === 'sqlsrv';

        $schemaColumns = [];
        foreach ($schema->getColumns($db_table_name) as $c) {
            $schemaColumns[(string)$c['name']] = $c;
        }

        $columns = [];
        $blockers = [];
        $warnings = [];
        $ownStaging = [];
        $newRowBytes = 0;
        $newSqlsrvFixed = 0;
        $newInRowBytes = 0;

        foreach ($table->custom_columns_cache as $column) {
            $type = PhysicalColumnType::of($column);
            $entry = [
                'column_id' => (int)$column->id,
                'column_name' => (string)$column->column_name,
                'column_type' => (string)$column->column_type,
                'physical_type' => $type,
                'creation_type' => $type === null ? null : PhysicalColumnType::creationType($column, $allAsText),
                'staging_column' => null,
                'action' => null,
                'virtual_column' => null,
                'indexable' => false,
                'index_name' => null,
                'reasons' => [],
            ];

            if ($column->isMultipleEnabled()) {
                $entry['action'] = 'json';
                $entry['reasons'][] = 'multi-valued: stays in JSON (R2)';
                $columns[] = $entry;
                continue;
            }
            if ($type === null && PhysicalColumnType::keptInJson($column)) {
                $entry['action'] = 'json';
                $entry['reasons'][] = 'a column type of a plugin: stays in JSON';
                $columns[] = $entry;
                continue;
            }
            if ($type === null) {
                $entry['action'] = 'unsupported';
                $blockers[] = ['code' => 'unsupported_column_type', 'column' => $column->column_name,
                    'message' => "single-valued column type {$column->column_type} has no physical type"];
                $columns[] = $entry;
                continue;
            }

            try {
                $staging = PhysicalNaming::stagingColumn($column);
                $virtual = PhysicalNaming::virtualColumn($column);
                $entry['index_name'] = PhysicalNaming::stagingIndex($column);
            } catch (\InvalidArgumentException $ex) {
                $entry['action'] = 'blocked';
                $blockers[] = ['code' => 'unsafe_identifier', 'column' => $column->column_name, 'message' => $ex->getMessage()];
                $columns[] = $entry;
                continue;
            }
            $entry['staging_column'] = $staging;
            $ownStaging[$staging] = true;

            // the JSON-mode generated index column: reported, never touched
            $virtualColumn = $schemaColumns[$virtual] ?? null;
            $entry['virtual_column'] = [
                'name' => $virtual,
                'exists' => $virtualColumn !== null,
                'generated' => $virtualColumn !== null && !empty($virtualColumn['generation']),
            ];
            if ($virtualColumn !== null && empty($virtualColumn['generation'])) {
                $warnings[] = ['code' => 'virtual_name_is_physical_column', 'column' => $column->column_name,
                    'message' => "$virtual exists and is not a generated column; it is not touched (the typed column is $staging)"];
            }

            $existing = $schemaColumns[$staging] ?? null;
            if ($existing === null) {
                $entry['action'] = 'add';
                $creationType = (string)$entry['creation_type'];
                $newRowBytes += PhysicalColumnType::rowBytes($creationType);
                $newInRowBytes += PhysicalColumnType::inRowBytes($creationType);
                $newSqlsrvFixed += PhysicalColumnType::sqlServerFixedBytes($creationType);
            } elseif (!empty($existing['generation'])) {
                $entry['action'] = 'blocked';
                $blockers[] = ['code' => 'staging_name_is_generated_column', 'column' => $column->column_name,
                    'message' => "$staging exists as a generated column; it is not dropped or replaced"];
            } elseif (!PhysicalColumnType::matches($type, $existing, $family)) {
                $entry['action'] = 'blocked';
                $blockers[] = ['code' => 'staging_name_taken', 'column' => $column->column_name,
                    'message' => "$staging exists with type " . $existing['type'] . ", expected $type; it is not altered"];
            } elseif (!$existing['nullable']) {
                $entry['action'] = 'blocked';
                $blockers[] = ['code' => 'staging_column_not_nullable', 'column' => $column->column_name,
                    'message' => "$staging exists NOT NULL; staging columns are nullable"];
            } else {
                $entry['action'] = 'exists';
            }

            $keyBytes = PhysicalColumnType::keyBytes($type);
            $entry['indexable'] = $keyBytes !== null && $keyBytes <= ($isSqlServer ? self::SQLSRV_MAX_KEY_BYTES : self::MYSQL_MAX_KEY_BYTES);
            $columns[] = $entry;
        }

        // value_original: one JSON column (project convention: Blueprint json(), MariaDB adds
        // CHECK JSON_VALID); an incompatible existing column is a blocker, never altered
        $valueOriginal = $this->planValueOriginal($schemaColumns[PhysicalNaming::VALUE_ORIGINAL] ?? null, $family, $blockers);
        if ($valueOriginal['action'] === 'add') {
            $newRowBytes += 12;
            $newInRowBytes += 40;
        }

        // the columns the long texts are sorted by keep their text on MariaDB (PhysicalTextSearch::sortColumnStored()): they
        // are made after the typed columns, or when the JSON copy goes, and a full record must have room for them too
        if (PhysicalTextSearch::sortColumnStored() && count(array_filter($columns, fn ($c) => $c['action'] === 'add')) > 0) {
            $longTexts = [];
            foreach ($columns as $entry) {
                $live = $schemaColumns[(string)$entry['staging_column']] ?? null;
                $isLongText = $live === null ? $entry['creation_type'] === PhysicalColumnType::MEDIUMTEXT : strtolower($live['type_name']) === PhysicalColumnType::MEDIUMTEXT;
                $made = $schemaColumns[strval($entry['virtual_column']['name'] ?? '')] ?? null;
                if ($entry['staging_column'] !== null && $isLongText && ($made === null || static::isVirtualGenerated($made))) {
                    $longTexts[] = (int)$entry['column_id'];
                }
            }
            $newInRowBytes += self::SORT_COLUMN_IN_ROW_BYTES
                * $table->custom_columns_cache->filter(fn ($column) => boolval($column->index_enabled) && in_array((int)$column->id, $longTexts, true))->count();
        }

        // staging columns that no current column owns (e.g. left by an earlier run): reported, kept
        foreach (array_keys($schemaColumns) as $name) {
            if (PhysicalNaming::isStagingName($name) && !isset($ownStaging[$name])) {
                $warnings[] = ['code' => 'orphan_staging_column', 'message' => "$name has no current column; it is not dropped"];
            }
        }
        // O-5 decided (2026-11-25): the typed column keeps pcol_<suuid> after cutover, so the
        // generated column_<suuid> index columns stay as they are - no naming warning. They still
        // count toward the row-size limit [ĐO MariaDB 10.4.32: error 1118 when exceeded].

        $limits = $this->checkLimits($db_table_name, $schemaColumns, count(array_filter($columns, function ($c) {
            return $c['action'] === 'add';
        })) + ($valueOriginal['action'] === 'add' ? 1 : 0), $newRowBytes, $newSqlsrvFixed, $family, $blockers, $warnings, $newInRowBytes);

        return new PhysicalSchemaPlan($db_table_name, $columns, $blockers, $warnings, $limits, $valueOriginal);
    }

    /**
     * @param array<string, mixed>|null $existing Schema::getColumns() entry of value_original
     * @param array<int, array<string, mixed>> $blockers
     * @return array{name: string, action: string}
     */
    private function planValueOriginal(?array $existing, string $family, array &$blockers): array
    {
        $name = PhysicalNaming::VALUE_ORIGINAL;
        if ($existing === null) {
            return ['name' => $name, 'action' => 'add'];
        }
        if (!empty($existing['generation'])) {
            $blockers[] = ['code' => 'value_original_incompatible', 'message' => "$name exists as a generated column; it is not dropped or replaced"];
            return ['name' => $name, 'action' => 'blocked'];
        }
        if (!static::isJsonColumn($existing, $family)) {
            $blockers[] = ['code' => 'value_original_incompatible', 'message' => "$name exists with type " . ($existing['type'] ?? '?') . ', expected JSON; it is not altered'];
            return ['name' => $name, 'action' => 'blocked'];
        }
        if (!($existing['nullable'] ?? true)) {
            $blockers[] = ['code' => 'value_original_incompatible', 'message' => "$name exists NOT NULL; it must be nullable"];
            return ['name' => $name, 'action' => 'blocked'];
        }
        return ['name' => $name, 'action' => 'exists'];
    }

    /**
     * Whether a schema column is what Blueprint json() creates: MySQL `json`; MariaDB `longtext`
     * (JSON is an alias, with CHECK JSON_VALID); SQL Server `nvarchar(max)` [CHƯA KIỂM CHỨNG for
     * the reported names on MySQL 8 and SQL Server].
     *
     * @param array<string, mixed> $c
     */
    public static function isJsonColumn(array $c, string $family): bool
    {
        $typeName = strtolower((string)($c['type_name'] ?? ''));
        $type = strtolower(str_replace(' ', '', (string)($c['type'] ?? '')));
        if ($family === 'sqlsrv') {
            return $typeName === 'nvarchar' && strpos($type, '(max)') !== false;
        }
        return $typeName === 'json' || $typeName === 'longtext';
    }

    /**
     * Column count, row size and index capacity after adding the planned columns.
     *
     * @param array<string, array<string, mixed>> $schemaColumns
     * @param array<int, array<string, mixed>> $blockers
     * @param array<int, array<string, mixed>> $warnings
     * @return array<string, mixed>
     */
    private function checkLimits(string $db_table_name, array $schemaColumns, int $added, int $newRowBytes, int $newSqlsrvFixed, string $family, array &$blockers, array &$warnings, int $newInRowBytes = 0): array
    {
        $isSqlServer = $family === 'sqlsrv';
        $columnCount = count($schemaColumns) + $added;
        $maxColumns = $isSqlServer ? self::SQLSRV_MAX_COLUMNS : self::MYSQL_MAX_COLUMNS;
        if ($columnCount > $maxColumns) {
            $blockers[] = ['code' => 'too_many_columns', 'message' => "$columnCount columns after provisioning, limit $maxColumns"];
        }

        $limits = ['driver' => $family, 'columns_after' => $columnCount, 'columns_max' => $maxColumns];

        if ($isSqlServer) {
            $fixed = $newSqlsrvFixed;
            foreach ($schemaColumns as $c) {
                $fixed += static::sqlServerFixedBytesOf($c);
            }
            $limits['fixed_row_bytes_after'] = $fixed;
            $limits['fixed_row_bytes_max'] = self::SQLSRV_MAX_FIXED_ROW_BYTES;
            if ($fixed > self::SQLSRV_MAX_FIXED_ROW_BYTES) {
                $blockers[] = ['code' => 'row_size_exceeded', 'message' => "fixed in-row size $fixed bytes after provisioning, limit " . self::SQLSRV_MAX_FIXED_ROW_BYTES];
            }
        } else {
            $bytes = $newRowBytes;
            $generatedBytes = 0;
            $unknown = [];
            foreach ($schemaColumns as $name => $c) {
                $b = static::mysqlRowBytesOf($c);
                if ($b === null) {
                    $unknown[] = $name;
                    $b = 8;
                }
                $bytes += $b;
                if (static::isVirtualGenerated($c)) {
                    $generatedBytes += $b;
                }
            }
            $limits['row_bytes_after'] = $bytes;
            $limits['row_bytes_max'] = self::MYSQL_MAX_ROW_BYTES;
            // the generated (virtual) columns - the search index columns column_<suuid>, nvarchar(768) each - count
            // toward the limit only where the database counts them: asked of the database itself, once per server
            // (generatedColumnsCountTowardRowSize); not known: counted (conservative, as before)
            $countsGenerated = static::generatedColumnsCountTowardRowSize();
            $limits['row_bytes_generated'] = $generatedBytes;
            $limits['row_bytes_counts_generated'] = $countsGenerated;
            if (!$countsGenerated) {
                $bytes -= $generatedBytes;
            }
            $limits['row_bytes_checked'] = $bytes;
            if ($bytes > self::MYSQL_MAX_ROW_BYTES) {
                // proposed initial-release restriction (not an approved decision): such a table is
                // not convertible; nothing is removed, retyped or reformatted to make it fit
                $blockers[] = ['code' => 'row_size_exceeded', 'message' => "estimated row size $bytes bytes after provisioning exceeds the database limit of " . self::MYSQL_MAX_ROW_BYTES
                    . ' bytes (character sets included; generated index columns ' . ($countsGenerated ? 'included: this database counts them' : 'left out: this database does not count them') . '); this table cannot be converted in this release'];
            }
            if (!empty($unknown)) {
                $warnings[] = ['code' => 'row_size_estimate_unknown_type', 'message' => 'estimated as 8 bytes: ' . implode(', ', $unknown)];
            }

            // second limit: the InnoDB record must fit in half a page (DYNAMIC: short columns
            // inline, long ones as pointers; virtual columns not stored). Calibrated on MariaDB
            // 10.4.32 / 16K pages [ĐO]; the documented limit (page/2 - 66) is below every observed
            // boundary, so the check never allows an ALTER the engine rejected in the sweeps.
            $rowFormat = static::rowFormat($db_table_name);
            $limits['row_format'] = $rowFormat;
            if ($rowFormat !== null && !in_array(strtolower($rowFormat), ['dynamic', 'compressed'], true)) {
                $blockers[] = ['code' => 'row_format_unsupported', 'message' => "row format $rowFormat: the in-record size estimate is only established for DYNAMIC; this table cannot be converted in this release"];
            }
            $inRow = $newInRowBytes;
            $stored = 0;
            foreach ($schemaColumns as $c) {
                if (static::isVirtualGenerated($c)) {
                    continue;
                }
                $stored++;
                $inRow += static::innodbInRowBytesOf($c);
            }
            $stored += $added;
            $inRowEstimate = (int)ceil($inRow + $stored * 0.5);
            $inRowLimit = static::innodbInRowLimit();
            $limits['inrow_bytes_after'] = $inRowEstimate;
            $limits['inrow_bytes_max'] = $inRowLimit;
            if ($inRowEstimate > $inRowLimit) {
                $blockers[] = ['code' => 'inrow_size_exceeded', 'message' => "estimated InnoDB record size $inRowEstimate bytes after provisioning exceeds the in-page limit of $inRowLimit bytes (short text columns of the table counted in full); this table cannot be converted in this release"];
            }
        }

        // index capacity: informational for the index phase (no index is created here)
        try {
            $indexes = DB::connection()->getSchemaBuilder()->getIndexes($db_table_name);
            $secondary = count(array_filter($indexes, function ($i) {
                return empty($i['primary']);
            }));
        } catch (\Throwable $ex) {
            $secondary = null;
        }
        $maxIndexes = $isSqlServer ? self::SQLSRV_MAX_INDEXES : self::MYSQL_MAX_INDEXES;
        $limits['indexes_existing'] = $secondary;
        $limits['indexes_max'] = $maxIndexes;
        $limits['indexes_free'] = $secondary === null ? null : max(0, $maxIndexes - $secondary);
        $limits['exment_index_cap'] = (int)config('exment.column_index_enabled_count', 20); // D-8 open
        $limits['key_bytes_max'] = $isSqlServer ? self::SQLSRV_MAX_KEY_BYTES : self::MYSQL_MAX_KEY_BYTES;
        return $limits;
    }

    /**
     * Whether a column the schema reports (Schema::getColumns() entry) is a VIRTUAL generated column.
     *
     * @param array<string, mixed> $c
     */
    public static function isVirtualGenerated(array $c): bool
    {
        return !empty($c['generation']) && strtolower((string)($c['generation']['type'] ?? '')) === 'virtual';
    }

    /** @var array<string, bool> the answer of generatedColumnsCountTowardRowSize() by server, in this process */
    private static $generatedCountsByServer = [];

    /**
     * Whether VIRTUAL generated columns count toward the row size limit (65,535 bytes) of this MySQL / MariaDB server:
     * asked of the server itself, once per server and version (kept in the cache), by creating a TEMPORARY table (no
     * implicit commit, seen by this connection only, dropped at once) whose virtual columns alone are over the limit
     * (22 x varchar(768) utf8mb4 = 67,628 bytes) and whose stored columns are a few bytes: refused with error 1118
     * ("Row size too large") where they count, created where they do not. Any other answer (no right to create a
     * temporary table, another error): not known, so counted, as before (conservative), and asked again next time.
     * SQL Server: true (its limit is checked otherwise).
     */
    public static function generatedColumnsCountTowardRowSize(): bool
    {
        if (static::driverFamily() === 'sqlsrv') {
            return true;
        }
        try {
            $version = strval(DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION));
        } catch (\Throwable $ex) {
            return true;
        }
        $key = 'exment_storage_generated_row_size_' . md5(static::driverFamily() . '|' . $version);
        if (isset(self::$generatedCountsByServer[$key])) {
            return self::$generatedCountsByServer[$key];
        }
        try {
            $cached = \Illuminate\Support\Facades\Cache::get($key);
        } catch (\Throwable $ex) {
            $cached = null;
        }
        if (is_bool($cached)) {
            return self::$generatedCountsByServer[$key] = $cached;
        }
        $answer = static::probeGeneratedColumnsRowSize();
        if ($answer === null) {
            return true;
        }
        try {
            \Illuminate\Support\Facades\Cache::forever($key, $answer);
        } catch (\Throwable $ex) {
            // kept in this process only
        }
        return self::$generatedCountsByServer[$key] = $answer;
    }

    /** Forget the answer of generatedColumnsCountTowardRowSize() kept in this process (tests). */
    public static function forgetGeneratedColumnsAnswer(): void
    {
        self::$generatedCountsByServer = [];
    }

    /**
     * The probe of generatedColumnsCountTowardRowSize(): true (refused: they count), false (created: they do not),
     * null (another answer).
     */
    public static function probeGeneratedColumnsRowSize(): ?bool
    {
        $table = 'exm_row_size_probe_' . substr(md5(uniqid('', true)), 0, 8);
        $columns = ['`id` int NOT NULL PRIMARY KEY', '`value` json NULL'];
        for ($i = 1; $i <= 22; $i++) {
            $columns[] = "`g$i` varchar(768) CHARACTER SET utf8mb4 GENERATED ALWAYS AS (json_unquote(json_extract(`value`, '$.\"g$i\"'))) VIRTUAL";
        }
        $connection = DB::connection();
        try {
            $connection->statement("CREATE TEMPORARY TABLE `$table` (" . implode(', ', $columns) . ') ENGINE=InnoDB');
        } catch (\Illuminate\Database\QueryException $ex) {
            return static::dbErrorCode($ex) === 'mysql:1118' ? true : null;
        } catch (\Throwable $ex) {
            return null;
        }
        try {
            $connection->statement("DROP TEMPORARY TABLE IF EXISTS `$table`");
        } catch (\Throwable $ex) {
            // dropped with the session
        }
        return false;
    }

    /**
     * In-row bytes of an existing column on MySQL/MariaDB utf8mb4 (conservative), null if unknown.
     *
     * @param array<string, mixed> $c Schema::getColumns() entry
     */
    public static function mysqlRowBytesOf(array $c): ?int
    {
        $typeName = strtolower((string)($c['type_name'] ?? ''));
        $type = strtolower((string)($c['type'] ?? ''));
        $len = preg_match('/\((\d+)(?:,(\d+))?\)/', $type, $m) ? (int)$m[1] : null;
        switch ($typeName) {
            case 'varchar':
            case 'nvarchar':
                $bytes = ($len ?? 255) * static::bytesPerChar($c);
                return $bytes + ($bytes > 255 ? 2 : 1);
            case 'varbinary':
                return ($len ?? 255) + (($len ?? 255) > 255 ? 2 : 1);
            case 'char':
            case 'nchar':
                return ($len ?? 1) * static::bytesPerChar($c);
            case 'binary':
                return $len ?? 1;
            case 'tinyint':
            case 'year':
                return 1;
            case 'smallint':
                return 2;
            case 'mediumint':
            case 'date':
            case 'time':
                return 3;
            case 'int':
            case 'integer':
            case 'float':
            case 'timestamp':
                return 4;
            case 'datetime':
                return 5;
            case 'bigint':
            case 'double':
                return 8;
            case 'decimal':
            case 'numeric':
                $scale = isset($m[2]) ? (int)$m[2] : 0;
                return self::decimalBytes(($len ?? 10) - $scale) + self::decimalBytes($scale);
            case 'tinytext':
            case 'text':
            case 'mediumtext':
            case 'longtext':
            case 'tinyblob':
            case 'blob':
            case 'mediumblob':
            case 'longblob':
            case 'json':
                return 12;
            case 'enum':
                return 2;
            case 'set':
                return 8;
        }
        return null;
    }

    /**
     * In-record bytes of an existing stored column for the InnoDB half-page limit (DYNAMIC):
     * variable-length columns whose maximum is <= 255 bytes in full plus a length byte, longer ones
     * and LOB/JSON as a 40-byte pointer, fixed-length columns as mysqlRowBytesOf().
     *
     * @param array<string, mixed> $c
     */
    public static function innodbInRowBytesOf(array $c): int
    {
        $typeName = strtolower((string)($c['type_name'] ?? ''));
        $type = strtolower((string)($c['type'] ?? ''));
        $len = preg_match('/\((\d+)/', $type, $m) ? (int)$m[1] : null;
        switch ($typeName) {
            case 'varchar':
            case 'nvarchar':
                $max = ($len ?? 255) * static::bytesPerChar($c);
                return $max <= 255 ? $max + 1 : 40;
            case 'varbinary':
                return ($len ?? 255) <= 255 ? ($len ?? 255) + 1 : 40;
            case 'tinytext':
            case 'text':
            case 'mediumtext':
            case 'longtext':
            case 'tinyblob':
            case 'blob':
            case 'mediumblob':
            case 'longblob':
            case 'json':
                return 40;
        }
        return static::mysqlRowBytesOf($c) ?? 8;
    }

    /** InnoDB in-page record limit: innodb_page_size / 2 - 66 (8126 for 16K pages). */
    public static function innodbInRowLimit(): int
    {
        if (!isset(self::$innodbPageSize)) {
            try {
                self::$innodbPageSize = (int)(DB::selectOne('select @@innodb_page_size as v')->v ?? 16384);
            } catch (\Throwable $ex) {
                self::$innodbPageSize = 16384;
            }
        }
        return intdiv(self::$innodbPageSize, 2) - 66;
    }

    /** @var int|null */
    private static $innodbPageSize;

    /** The value table's row format (information_schema), or null when unknown. */
    public static function rowFormat(string $db_table_name): ?string
    {
        try {
            $row = DB::selectOne('select ROW_FORMAT as f from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?', [$db_table_name]);
            return $row ? (string)$row->f : null;
        } catch (\Throwable $ex) {
            return null;
        }
    }

    /**
     * Maximum bytes per character of a column's character set, from its collation as the schema
     * reports it (utf8mb4 4, utf8mb3/utf8 3, ucs2 2, latin1/ascii 1); unknown or missing: 4
     * (conservative). Generated (virtual) columns are counted like stored ones: MariaDB 10.4.32
     * rejects the ALTER with error 1118 when they push the definition over 65,535 bytes [ĐO].
     *
     * @param array<string, mixed> $c
     */
    public static function bytesPerChar(array $c): int
    {
        $collation = strtolower((string)($c['collation'] ?? ''));
        if ($collation === '') {
            return 4;
        }
        if (strpos($collation, 'utf8mb4') === 0) {
            return 4;
        }
        if (strpos($collation, 'utf8mb3') === 0 || strpos($collation, 'utf8_') === 0) {
            return 3;
        }
        if (strpos($collation, 'ucs2') === 0) {
            return 2;
        }
        if (strpos($collation, 'latin1') === 0 || strpos($collation, 'ascii') === 0) {
            return 1;
        }
        return 4;
    }

    /**
     * Fixed in-row bytes of an existing SQL Server column (variable-length: 0, may overflow).
     *
     * @param array<string, mixed> $c
     */
    public static function sqlServerFixedBytesOf(array $c): int
    {
        switch (strtolower((string)($c['type_name'] ?? ''))) {
            case 'tinyint':
            case 'bit':
                return 1;
            case 'smallint':
                return 2;
            case 'int':
            case 'date':
            case 'real':
            case 'smalldatetime':
                return 4;
            case 'bigint':
            case 'datetime':
            case 'datetime2':
            case 'float':
            case 'money':
                return 8;
            case 'time':
                return 5;
            case 'decimal':
            case 'numeric':
                return 17;
            case 'uniqueidentifier':
                return 16;
        }
        return 0;
    }

    private static function decimalBytes(int $digits): int
    {
        $leftover = [0, 1, 1, 2, 2, 3, 3, 4, 4, 4];
        return intdiv($digits, 9) * 4 + $leftover[$digits % 9];
    }

    // ------------------------------------------------------------------ provision

    /**
     * Add the missing staging columns and record the table as 'provisioned' (JSON stays the
     * only read source and write target: no generation change). While the columns are added the table
     * is 'provisioning'; it becomes 'provisioned' only after the last one. Resumes a partial run.
     *
     * @return array{state: array<string, mixed>, added: array<int, string>, existing: array<int, string>, json: array<int, string>, warnings: array<int, array<string, mixed>>}
     * @throws StorageConversionException
     */
    public function provision(CustomTable $table): array
    {
        if (!$this->availability->isAvailable()) {
            throw new StorageConversionException('conversion is not available', ['missing' => $this->availability->missing()]);
        }

        $plan = $this->plan($table);
        $eligibility = ConversionEligibility::check($table, $plan);
        if (!$eligibility->isEligible()) {
            throw new StorageConversionException('table is not eligible for conversion', ['blockers' => $eligibility->blockers()]);
        }

        // claim the table first, so the column guard blocks column changes while DDL runs. The claim is
        // 'provisioning' (in progress); 'provisioned' only once every column is there (ISS00064: the page
        // said "prepared" and refused dual-write while the columns were still being added).
        $storage = TableStorage::fresh($table);
        if (in_array($storage->state(), [StorageState::JSON, StorageState::PROVISIONED], true)) {
            $from = $storage->state();
            if ($from === StorageState::PROVISIONED && $this->isComplete($this->plan($table))) {
                // nothing to add (a duplicate or a late job): stays provisioned, no transition
                $storage = null;
            } else {
                $storage = $storage->transitionTo(StorageState::PROVISIONING, StorageMode::JSON, false);
                if ($storage === null) {
                    throw new StorageConversionException('storage state changed concurrently', []);
                }
                StorageAudit::record($storage->tableId(), $from, StorageState::PROVISIONING, $storage->generation(), $storage->generation(), ['operation' => 'provision_started']);
            }
        } elseif ($storage->state() !== StorageState::PROVISIONING) {
            throw new StorageConversionException('storage state is ' . $storage->state(), []);
        }
        // (PROVISIONING: a run that stopped, or a second delivery of the same job: it continues from the live
        // schema - every ADD COLUMN re-checks it, and a column added by another run at the same time is accepted)

        // the columns may have changed between plan() and the claim: plan again under the claim
        $plan = $this->plan($table);
        if (!$plan->isProvisionable()) {
            throw new StorageConversionException('physical schema plan has blockers', ['blockers' => $plan->blockers()]);
        }

        $added = [];
        if ($storage !== null) {
            $added = $this->applyPlanDdl($table, $plan, $storage->generation(), StorageState::PROVISIONING);
            $this->finishProvision($table);
        }

        return [
            'state' => TableStorage::fresh($table)->toArray(),
            'added' => $added,
            'existing' => array_map(function ($e) {
                return (string)$e['staging_column'];
            }, $plan->existing()),
            'json' => array_values(array_map(function ($e) {
                return (string)$e['column_name'];
            }, array_filter($plan->columns(), function ($e) {
                return $e['action'] === 'json';
            }))),
            'warnings' => $eligibility->warnings(),
        ];
    }

    /** Every planned column and value_original are in the live schema, and nothing blocks. */
    private function isComplete(PhysicalSchemaPlan $plan): bool
    {
        return $plan->isProvisionable() && empty($plan->toAdd()) && ($plan->valueOriginal()['action'] ?? null) === 'exists';
    }

    /**
     * provisioning -> provisioned, only when the live schema has every column. Another run of the same
     * provision that finished first already made it provisioned: that is the same result.
     *
     * @throws StorageConversionException
     */
    private function finishProvision(CustomTable $table): void
    {
        $this->forgetColumnListing(getDBTableName($table));
        $plan = $this->plan($table);
        if (!$this->isComplete($plan)) {
            throw new StorageConversionException('provisioning stopped: some columns are still missing; the table stays provisioning', [
                'missing' => array_map(function ($e) {
                    return (string)$e['staging_column'];
                }, $plan->toAdd())]);
        }
        $storage = TableStorage::fresh($table);
        if ($storage->state() !== StorageState::PROVISIONING) {
            if ($storage->state() === StorageState::PROVISIONED) {
                return;
            }
            throw new StorageConversionException('storage state changed while provisioning: ' . $storage->state(), []);
        }
        $next = $storage->transitionTo(StorageState::PROVISIONED, StorageMode::JSON, false);
        if ($next === null) {
            if (TableStorage::fresh($table)->state() === StorageState::PROVISIONED) {
                return;
            }
            throw new StorageConversionException('storage state changed concurrently', []);
        }
        StorageAudit::record($next->tableId(), StorageState::PROVISIONING, StorageState::PROVISIONED, $next->generation(), $next->generation(), ['operation' => 'provision']);
    }

    /**
     * The DDL of a plan: value_original first, then every missing staging column; idempotent, resumable.
     * Shared by provision() (state provisioned) and the initialization of a table created as physical
     * (state initializing). A database refusal leaves the columns added so far (DDL auto-commits), records
     * an audit row with the SQLSTATE/driver code only, and throws; the caller keeps its state.
     *
     * @return array<int, string> the columns added
     * @throws StorageConversionException
     */
    public function applyPlanDdl(CustomTable $table, PhysicalSchemaPlan $plan, int $generation, string $auditState = StorageState::PROVISIONED): array
    {
        $db_table_name = $plan->dbTableName();
        $added = [];
        try {
            // One ALTER for value_original and every missing typed column: each ALTER waits for the metadata lock of
            // the table on its own (DdlLockTimeout), and a MySQL table takes only 64 instant changes. When the database
            // refuses the whole (a row size limit), the columns below are added one by one, so that the refusal falls
            // on the column that causes it, with the columns added before it kept (as before).
            $this->addMissingTogether($db_table_name, $plan);
            // value_original first: a typed column without it could not hold a non-lossless cell
            if (($plan->valueOriginal()['action'] ?? null) === 'add') {
                $this->addValueOriginalColumn($db_table_name);
                $added[] = PhysicalNaming::VALUE_ORIGINAL;
            }
            foreach ($plan->toAdd() as $entry) {
                $this->addStagingColumn($db_table_name, (string)$entry['staging_column'], (string)$entry['physical_type'], (string)$entry['creation_type']);
                $added[] = (string)$entry['staging_column'];
            }
        } catch (\Illuminate\Database\QueryException $ex) {
            // The database refused a DDL the plan accepted (e.g. a row-size estimate below a limit
            // the engine still hits). The columns added so far stay (DDL committed); the table stays
            // 'provisioned' and incomplete - plan() reconciles from the live schema, startDualWrite
            // refuses an incomplete schema, deprovision() can remove the (empty) columns. (provision() passes
            // 'provisioning': the table stays there until a later run adds the rest.) Only the
            // SQLSTATE / driver code is reported: a DB message can carry identifiers and values.
            $code = static::dbErrorCode($ex);
            StorageAudit::record((int)$table->id, $auditState, $auditState, $generation, $generation,
                ['operation' => 'provision_failed', 'db_error' => $code, 'added' => $added]);
            throw new StorageConversionException('provisioning stopped: the database refused a schema change (' . $code . ')'
                . ($code === 'mysql:1118' ? ' - row size limit; this table cannot be converted in this release' : '')
                . (DdlLockTimeout::isLockWait($ex) ? ' - the table is in use (a long query or an open transaction holds it); try again later' : '')
                . '; the table stays ' . $auditState . ' and incomplete', ['added' => $added, 'db_error' => $code]);
        } finally {
            // also after a failure: the columns added so far exist (DDL auto-commits); the table
            // stays 'provisioned' and provision() resumes from the live schema
            $this->forgetColumnListing($db_table_name);
        }

        return $added;
    }

    /**
     * The missing value_original and typed columns of a plan, in one ALTER. Nothing to do for fewer than two missing
     * columns (the per-column path is the same ALTER). A refusal of the database other than a lock wait is left to the
     * per-column path, which tells which column the database refuses; a lock wait is thrown (the table is held).
     *
     * @throws \Illuminate\Database\QueryException a lock wait that ended
     */
    private function addMissingTogether(string $db_table_name, PhysicalSchemaPlan $plan): void
    {
        $withOriginal = ($plan->valueOriginal()['action'] ?? null) === 'add';
        $columns = [];
        foreach ($plan->toAdd() as $entry) {
            if ($this->liveColumn($db_table_name, (string)$entry['staging_column']) === null) {
                $columns[(string)$entry['staging_column']] = (string)$entry['creation_type'];
            }
        }
        if (count($columns) + ($withOriginal ? 1 : 0) < 2) {
            return;
        }
        try {
            DdlLockTimeout::run(function () use ($db_table_name, $withOriginal, $columns) {
                DB::connection()->getSchemaBuilder()->table($db_table_name, function (Blueprint $blueprint) use ($withOriginal, $columns, $db_table_name) {
                    if ($withOriginal) {
                        $blueprint->json(PhysicalNaming::VALUE_ORIGINAL)->nullable();
                    }
                    foreach ($columns as $name => $type) {
                        PhysicalColumnType::addTo($blueprint, $type, $name, PhysicalTextSearch::creationCollation($db_table_name, $name, $type));
                    }
                });
            });
        } catch (\Illuminate\Database\QueryException $ex) {
            if (DdlLockTimeout::isLockWait($ex)) {
                throw $ex;
            }
        }
    }

    /**
     * Idempotent ADD COLUMN: re-checks the live schema; a concurrent add of the same column with
     * the expected type is accepted, anything else is an error (never altered or replaced).
     */
    private function addStagingColumn(string $db_table_name, string $name, string $type, string $creationType): void
    {
        $schema = DB::connection()->getSchemaBuilder();
        if ($this->liveColumn($db_table_name, $name) === null) {
            try {
                DdlLockTimeout::run(function () use ($schema, $db_table_name, $creationType, $name) {
                    $schema->table($db_table_name, function (Blueprint $blueprint) use ($creationType, $name, $db_table_name) {
                        PhysicalColumnType::addTo($blueprint, $creationType, $name, PhysicalTextSearch::creationCollation($db_table_name, $name, $creationType));
                    });
                });
            } catch (\Illuminate\Database\QueryException $ex) {
                $now = $this->liveColumn($db_table_name, $name);
                if ($now === null || !empty($now['generation']) || !PhysicalColumnType::matches($type, $now, static::driverFamily())) {
                    throw $ex;
                }
            }
        }
        $now = $this->liveColumn($db_table_name, $name);
        if ($now === null || !empty($now['generation']) || !PhysicalColumnType::matches($type, $now, static::driverFamily())) {
            throw new StorageConversionException("staging column $name is not as expected after ADD COLUMN", ['column' => $now]);
        }
    }

    /**
     * The driver error of a QueryException as "<driver>:<code>" (MySQL/MariaDB error number,
     * else SQLSTATE) - never the message.
     */
    public static function dbErrorCode(\Illuminate\Database\QueryException $ex): string
    {
        $info = $ex->errorInfo ?? null;
        if (is_array($info) && isset($info[1])) {
            return (static::driverFamily() === 'sqlsrv' ? 'sqlsrv:' : 'mysql:') . $info[1];
        }
        return 'sqlstate:' . (string)$ex->getCode();
    }

    /** Idempotent ADD COLUMN value_original (JSON, nullable), same rules as a staging column. */
    private function addValueOriginalColumn(string $db_table_name): void
    {
        $name = PhysicalNaming::VALUE_ORIGINAL;
        $family = static::driverFamily();
        $ok = function () use ($db_table_name, $name, $family) {
            $now = $this->liveColumn($db_table_name, $name);
            return $now !== null && empty($now['generation']) && static::isJsonColumn($now, $family) && ($now['nullable'] ?? true);
        };
        if ($this->liveColumn($db_table_name, $name) === null) {
            try {
                DdlLockTimeout::run(function () use ($db_table_name, $name) {
                    DB::connection()->getSchemaBuilder()->table($db_table_name, function (Blueprint $blueprint) use ($name) {
                        $blueprint->json($name)->nullable();
                    });
                });
            } catch (\Illuminate\Database\QueryException $ex) {
                if (!$ok()) {
                    throw $ex;
                }
            }
        }
        if (!$ok()) {
            throw new StorageConversionException("$name is not as expected after ADD COLUMN", ['column' => $this->liveColumn($db_table_name, $name)]);
        }
    }

    /**
     * @phpstan-impure the live schema changes between two calls (an ADD COLUMN in between)
     * @return array<string, mixed>|null
     */
    private function liveColumn(string $db_table_name, string $name): ?array
    {
        foreach (DB::connection()->getSchemaBuilder()->getColumns($db_table_name) as $c) {
            if ((string)$c['name'] === $name) {
                return $c;
            }
        }
        return null;
    }

    /** The hasColumn() listing of this table only (Helpers::hasColumn cache key). */
    private function forgetColumnListing(string $db_table_name): void
    {
        System::clearCache(sprintf(Define::SYSTEM_KEY_SESSION_DATABASE_COLUMN_NAMES_IN_TABLE, $db_table_name));
    }

    // ------------------------------------------------------------------ deprovision

    /**
     * Undo provisioning: drop the staging columns of the table's current columns and return the
     * table to 'json'. Only in state 'provisioned' or 'provisioning' (a provision that stopped; nothing reads or
     * writes the columns yet).
     * A staging column is dropped only when it is ours (not generated, expected type) and holds
     * no value; otherwise the call stops before dropping anything.
     *
     * @return array{state: array<string, mixed>, dropped: array<int, string>, kept: array<int, string>}
     * @throws StorageConversionException
     */
    public function deprovision(CustomTable $table): array
    {
        // allowed while the conversion is unavailable too: it only drops empty columns and returns the
        // table to json (ISS00064 H-08)
        $storage = TableStorage::fresh($table);
        if (!in_array($storage->state(), [StorageState::PROVISIONED, StorageState::PROVISIONING], true) || $storage->mode() !== StorageMode::JSON) {
            throw new StorageConversionException('deprovision needs state provisioned', ['storage' => $storage->toArray()]);
        }

        [$plan, $drop] = $this->dropEmptyStagingColumns($table);

        $next = $storage->transitionTo(StorageState::JSON, StorageMode::JSON, false);
        if ($next === null) {
            throw new StorageConversionException('storage state changed concurrently; staging columns were dropped', ['dropped' => $drop]);
        }
        StorageAudit::record($next->tableId(), $storage->state(), StorageState::JSON, $storage->generation(), $next->generation(), ['operation' => 'deprovision', 'dropped' => $drop]);

        $kept = array_map(function ($w) {
            return (string)$w['message'];
        }, array_filter($plan->warnings(), function ($w) {
            return $w['code'] === 'orphan_staging_column';
        }));

        return ['state' => $next->toArray(), 'dropped' => $drop, 'kept' => array_values($kept)];
    }

    /**
     * The rows of a value table as they are stored, for a question of the conversion itself about its columns (does one hold a
     * value, before it is dropped?): asked by the names in the database, whatever the state of the table is, and of the server
     * that is written to (one that only reads may be late).
     */
    public static function storedRows(string $db_table_name): \Illuminate\Database\Query\Builder
    {
        $query = DB::table($db_table_name)->useWritePdo();
        if ($query instanceof \Exceedone\Exment\Database\Query\ExtendedBuilder) {
            $query->ofStoredColumns = true;
        }
        return $query;
    }

    /**
     * Drop the staging columns of the table's current columns and value_original - only when every one is
     * ours (not generated, expected type) AND empty; otherwise nothing is dropped. Shared by deprovision()
     * and the cancellation of an initializing table.
     *
     * @return array{0: PhysicalSchemaPlan, 1: array<int, string>} the plan used, the columns dropped
     * @throws StorageConversionException
     */
    public function dropEmptyStagingColumns(CustomTable $table): array
    {
        $plan = $this->plan($table);
        $db_table_name = $plan->dbTableName();
        $family = static::driverFamily();

        // verify every candidate before the first DROP
        $drop = [];
        foreach ($plan->columns() as $entry) {
            if (!in_array($entry['action'], ['exists'], true)) {
                continue;
            }
            $name = (string)$entry['staging_column'];
            $live = $this->liveColumn($db_table_name, $name);
            if ($live === null) {
                continue;
            }
            if (!empty($live['generation']) || !PhysicalColumnType::matches((string)$entry['physical_type'], $live, $family)) {
                throw new StorageConversionException("$name is not a staging column of this code; nothing dropped", ['column' => $live]);
            }
            if (static::storedRows($db_table_name)->whereNotNull($name)->exists()) {
                throw new StorageConversionException("$name holds values; nothing dropped", ['code' => self::REFUSAL_HOLDS_VALUES]);
            }
            $drop[] = $name;
        }
        if (($plan->valueOriginal()['action'] ?? null) === 'exists') {
            $name = PhysicalNaming::VALUE_ORIGINAL;
            if (static::storedRows($db_table_name)->whereNotNull($name)->exists()) {
                throw new StorageConversionException("$name holds values; nothing dropped", ['code' => self::REFUSAL_HOLDS_VALUES]);
            }
            $drop[] = $name;
        }

        if (!empty($drop)) {
            DdlLockTimeout::run(function () use ($db_table_name, $drop) {
                DB::connection()->getSchemaBuilder()->table($db_table_name, function (Blueprint $blueprint) use ($drop) {
                    $blueprint->dropColumn($drop);
                });
            });
            $this->forgetColumnListing($db_table_name);
        }

        return [$plan, $drop];
    }

    // ------------------------------------------------------------------ per-column DDL (02 §16 lifecycle)

    /**
     * Idempotent: make sure value_original and the typed column of a single-valued column exist with the
     * expected type (a name taken by anything else is refused, never altered). Returns the typed column
     * name, or null for a column that has none (multi-valued: stays in JSON, R2).
     *
     * @throws StorageConversionException a database refusal (code only) or an unexpected live column
     */
    public function addColumnDdl(CustomTable $table, \Exceedone\Exment\Model\CustomColumn $column): ?string
    {
        if ($column->isMultipleEnabled() || PhysicalColumnType::keptInJson($column)) {
            return null;
        }
        $type = PhysicalColumnType::of($column);
        if ($type === null) {
            throw new StorageConversionException("column type {$column->column_type} has no physical type", ['column' => $column->column_name]);
        }
        $db_table_name = getDBTableName($table);
        $name = PhysicalNaming::stagingColumn($column);
        try {
            $this->addValueOriginalColumn($db_table_name);
            // with its sort column, made right after it (addIndexColumnDdl())
            $creationType = (string)PhysicalColumnType::creationType($column);
            $sorted = $creationType === PhysicalColumnType::MEDIUMTEXT && boolval($column->index_enabled) && PhysicalTextSearch::sortColumnStored()
                && TableStorage::fresh($table)->state() === StorageState::CLEANED;
            $this->refuseOverThePage($table, $name, PhysicalColumnType::inRowBytes($creationType) + ($sorted ? self::SORT_COLUMN_IN_ROW_BYTES : 0), (string)$column->column_name);
            $this->withRoom($table, function () use ($db_table_name, $name, $type, $column) {
                $this->addStagingColumn($db_table_name, $name, $type, (string)PhysicalColumnType::creationType($column));
            });
        } catch (\Illuminate\Database\QueryException $ex) {
            $code = static::dbErrorCode($ex);
            if (DdlLockTimeout::isLockWait($ex)) {
                throw static::busyRefusal($ex, 'the database refused the column change (' . $code . ')', ['column' => $column->column_name]);
            }
            throw self::columnRefusal($ex, 'the database refused the column change (' . $code . ')', ['column' => $column->column_name]);
        } finally {
            $this->forgetColumnListing($db_table_name);
        }
        return $name;
    }

    /**
     * MariaDB lets a table have more columns than a record can fill: a record has 8,126 bytes in its page, a text takes up to
     * 40 of them, and a save with more is refused ("Row size too large", 1118) - after months, when a record is full. MySQL
     * refuses the column. So the column is refused here too, as when many are made at once (checkLimits()).
     *
     * @throws StorageConversionException
     */
    private function refuseOverThePage(CustomTable $table, string $name, int $bytes, string $column): void
    {
        $all = $this->bytesOverThePage($table, [$name => $bytes]);
        if ($all !== null) {
            throw new StorageConversionException(strval(exmtrans('storage_conversion.message_row_too_large')), ['column' => $column, 'over_the_page' => $all,
                'technical' => "a full record would have $all bytes in its page, the limit is " . static::innodbInRowLimit()]);
        }
    }

    /**
     * The bytes a full record of the table would have in its page with these new columns, when they are more than it may have;
     * null when they fit, are all there already, or on another database than MariaDB (MySQL refuses the column itself).
     *
     * @param array<string, int> $new name => bytes in the page
     */
    private function bytesOverThePage(CustomTable $table, array $new): ?int
    {
        if (static::driverFamily() !== 'mariadb') {
            return null;
        }
        $live = array_column(DB::connection()->getSchemaBuilder()->getColumns(getDBTableName($table)), null, 'name');
        // a virtual column of that name is replaced by the new one: it is not in the record
        $new = array_filter($new, fn ($name) => !isset($live[$name]) || static::isVirtualGenerated($live[$name]), ARRAY_FILTER_USE_KEY);
        if (count($new) === 0) {
            return null;
        }
        $stored = array_filter($live, fn ($c) => !static::isVirtualGenerated($c));
        $all = (int)ceil(array_sum(array_map(fn ($c) => static::innodbInRowBytesOf($c), $stored)) + array_sum($new) + (count($stored) + count($new)) * 0.5);
        return $all > static::innodbInRowLimit() ? $all : null;
    }

    /** Whether a full record has room for the sort column of $column (STORED on MariaDB), or it needs none. */
    public function hasRoomForSortColumn(CustomTable $table, \Exceedone\Exment\Model\CustomColumn $column): bool
    {
        return !PhysicalTextSearch::sortColumnStored() || $this->bytesOverThePage($table, [PhysicalNaming::virtualColumn($column) => self::SORT_COLUMN_IN_ROW_BYTES]) === null;
    }

    /**
     * A column change the database gave up because the table was held (DdlLockTimeout: a long query or an open
     * transaction of other users). The reason a screen shows is the plain message of the user's language (the table
     * is in use, nothing was saved, try again a little later); the code and the technical text stay in the details
     * (the log). Thrown before the metadata row is written, so nothing of the change is saved.
     *
     * @param array<string, mixed> $details
     */
    public static function busyRefusal(\Illuminate\Database\QueryException $ex, string $technical, array $details = []): StorageConversionException
    {
        return new StorageConversionException(exmtrans('storage_conversion.message_table_busy'),
            array_merge($details, ['db_error' => static::dbErrorCode($ex), 'technical' => $technical . ' - the table is in use (a long query or an open transaction holds it)']));
    }

    /**
     * A column change the database refused. A row over the size limit (1118: 65,535 bytes, or the page of InnoDB) or too
     * many columns (1117): what it is and what to do, in the user's language; the code and the technical text
     * stay in the details (the log). Any other refusal: the technical text.
     *
     * @param array<string, mixed> $details
     */
    private static function columnRefusal(\Illuminate\Database\QueryException $ex, string $technical, array $details): StorageConversionException
    {
        $code = static::dbErrorCode($ex);
        $details['db_error'] = $code;
        if (in_array($code, ['mysql:1118', 'mysql:1117'], true)) {
            return new StorageConversionException(strval(exmtrans('storage_conversion.message_row_too_large')), $details + ['technical' => $technical . ' - row size limit']);
        }
        if ($code === 'mysql:1069') {
            return static::tooManyIndexes($details + ['technical' => $technical . ' - number of indexes']);
        }
        return new StorageConversionException($technical, $details);
    }

    /** @param array<string, mixed> $details */
    private static function tooManyIndexes(array $details): StorageConversionException
    {
        return new StorageConversionException(strval(exmtrans('storage_conversion.message_too_many_indexes')), $details);
    }

    /**
     * The indexes a column needs (its search index; a column of several values always has one) beside the ones that are
     * there: refused in words before anything is changed when the table may not have so many (MySQL / MariaDB: 64 with the
     * primary key). The numeric index column is left out: the column works without it.
     *
     * @throws StorageConversionException
     */
    public function refuseOverTheIndexes(CustomTable $table, \Exceedone\Exment\Model\CustomColumn $column): void
    {
        $several = $column->isMultipleEnabled();
        if (static::driverFamily() === 'sqlsrv' || (!$several && !boolval($column->index_enabled))) {
            return;
        }
        // several values: the one of its index column. One value: the one of its typed column, and of its index column when it has one
        $needed = $several || static::needsNoIndexColumn($table, $column) ? 1 : 2;
        $db_table_name = getDBTableName($table);
        $there = DB::connection()->getSchemaBuilder()->getIndexes($db_table_name);
        $own = [PhysicalNaming::virtualColumn($column), PhysicalNaming::stagingColumn($column)];
        $needed -= count(array_filter($there, fn ($index) => in_array($index['columns'][0] ?? null, $own, true)));
        if ($needed > 0 && count($there) + $needed > self::MYSQL_MAX_INDEXES) {
            throw static::tooManyIndexes(['column' => $column->column_name, 'indexes' => count($there)]);
        }
    }

    /**
     * The generated index column of a column whose "search index" (index_enabled) is on - column_<suuid> and its
     * index, the objects CustomColumn::alterColumn creates - added with the short lock wait (DdlLockTimeout) BEFORE
     * the metadata row says the column is indexed. CustomColumn::alterColumn, run after the save, then finds the
     * column and changes nothing. Without this, that ALTER and the CREATE INDEX wait for the server's lock wait
     * (1 day to 1 year) while a long query holds the table, and every query of the table waits behind them.
     * Idempotent: each statement is skipped when its object exists.
     *
     * @throws StorageConversionException a lock wait that ended (busyRefusal) or another refusal of the database
     */
    public function addIndexColumnDdl(CustomTable $table, \Exceedone\Exment\Model\CustomColumn $column, bool $fromJson = false): void
    {
        // a table without the JSON copy: the column would be NULL in every row; its typed column has the index
        if (!$fromJson && static::needsNoIndexColumn($table, $column)) {
            return;
        }
        $db_table_name = getDBTableName($table);
        $name = PhysicalNaming::virtualColumn($column);
        $index = "index_$name";
        $connection = DB::connection();
        $grammar = $connection->getSchemaGrammar();
        if (!($grammar instanceof \Exceedone\Exment\Database\Schema\Grammars\GrammarInterface)) {
            return; // not an Exment connection: CustomColumn::alterColumn does it as before
        }
        $prefixed = $connection->getTablePrefix() . $db_table_name;
        $sqls = array_values($grammar->compileAlterIndexColumn($prefixed, $name, $index, (string)$column->column_name, $column));
        if (!$fromJson && self::sortColumnFromTyped($table, $column)) {
            if (PhysicalTextSearch::sortColumnStored()) {
                $this->refuseOverThePage($table, $name, self::SORT_COLUMN_IN_ROW_BYTES, (string)$column->column_name);
            }
            // a long text of a table without the JSON copy: from its typed column, to sort by (PhysicalTextSearch::sortKey)
            $sqls[0] = "alter table {$prefixed} add " . PhysicalTextSearch::sortColumnDefinition($column);
        }
        try {
            // an index of that name left without its column has its place
            IndexesOfColumns::dropLeft($db_table_name, $index);
            foreach ($sqls as $i => $sql) {
                // the first statement adds the column, the next ones its index (MySQL / MariaDB)
                $done = $i === 0 ? $this->liveColumn($db_table_name, $name) !== null : \Schema::hasCustomIndex($prefixed, $name, $index);
                if (!$done) {
                    $this->withRoom($table, function () use ($connection, $sql) {
                        DdlLockTimeout::run(function () use ($connection, $sql) {
                            $connection->statement($sql);
                        });
                    });
                }
            }
        } catch (\Illuminate\Database\QueryException $ex) {
            $code = static::dbErrorCode($ex);
            if (DdlLockTimeout::isLockWait($ex)) {
                throw static::busyRefusal($ex, 'the database refused the index column (' . $code . ')', ['column' => $column->column_name]);
            }
            throw self::columnRefusal($ex, 'the database refused the index column (' . $code . ')', ['column' => $column->column_name]);
        } finally {
            $this->forgetColumnListing($db_table_name);
        }
    }

    /**
     * Whether the index column of $column is to be made from its typed column: a long text with the search index
     * (PhysicalTextSearch::sortsByIndexColumn) of a table without the JSON copy, on MySQL / MariaDB.
     */
    private static function sortColumnFromTyped(CustomTable $table, \Exceedone\Exment\Model\CustomColumn $column): bool
    {
        if (!PhysicalTextSearch::sortsByIndexColumn($column) || !in_array(static::driverFamily(), ['mysql', 'mariadb'], true)) {
            return false;
        }
        return in_array(TableStorage::fresh($table)->state(), [StorageState::CLEANING, StorageState::CLEANED], true);
    }

    /**
     * The index column of a long text column made from its typed column where it is still made from the JSON (a table whose
     * JSON copy was taken out, a table made before). Idempotent. Returns whether it was made now.
     *
     * @throws StorageConversionException a lock wait that ended (busyRefusal) or another refusal of the database
     */
    public function ensureSortColumn(CustomTable $table, \Exceedone\Exment\Model\CustomColumn $column): bool
    {
        if (!self::sortColumnFromTyped($table, $column)) {
            return false;
        }
        $db_table_name = getDBTableName($table);
        $name = PhysicalNaming::virtualColumn($column);
        $live = $this->liveColumn($db_table_name, $name);
        if ($this->liveColumn($db_table_name, PhysicalNaming::stagingColumn($column)) === null || ($live !== null && empty($live['generation']))) {
            return false;
        }
        if ($live !== null && PhysicalTextSearch::isSortColumnOfNow($live)) {
            // stopped between the column and its index (a lock wait that ended, a killed process): the index alone
            if (\Schema::hasCustomIndex(DB::connection()->getTablePrefix() . $db_table_name, $name, "index_$name")) {
                return false;
            }
        } else {
            // no room for it: the typed column sorts, slower, in the same order except emoji (and, on a page MariaDB sorts
            // without an index, texts whose first 256 characters are equal). A virtual one of a release candidate stays, one made
            // from the JSON goes: it is empty, and nothing reads it. Logged for the table (StorageAutoIndexer).
            if (!$this->hasRoomForSortColumn($table, $column)) {
                if ($live !== null && !PhysicalTextSearch::sortsRight(strval($live['generation']['expression'] ?? ''))) {
                    $this->dropIndexColumnDdl($table, $column);
                }
                return false;
            }
            $this->dropIndexColumnDdl($table, $column);
        }
        $this->addIndexColumnDdl($table, $column);
        return true;
    }

    /**
     * The sort columns of a table that are not as sortColumnDefinition() makes them now, all in one ALTER TABLE: with STORED
     * columns (MariaDB) each ALTER TABLE copies the table. Fewer than two: nothing is done, ensureSortColumn() does it. A
     * refusal is logged, and ensureSortColumn() tries one after the other.
     */
    public function makeSortColumnsAtOnce(CustomTable $table): void
    {
        if (!PhysicalTextSearch::sortColumnStored()) {
            return;
        }
        $db_table_name = getDBTableName($table);
        $grammar = DB::connection()->getQueryGrammar();
        $live = array_column(DB::connection()->getSchemaBuilder()->getColumns($db_table_name), null, 'name');
        $drop = [];
        $add = [];
        $names = [];
        foreach ($table->custom_columns()->get() as $column) {
            /** @var \Exceedone\Exment\Model\CustomColumn $column */
            $name = PhysicalNaming::virtualColumn($column);
            if (!self::sortColumnFromTyped($table, $column) || !isset($live[PhysicalNaming::stagingColumn($column)])) {
                continue;
            }
            if (isset($live[$name])) {
                if (empty($live[$name]['generation']) || PhysicalTextSearch::isSortColumnOfNow($live[$name])) {
                    continue;
                }
                $drop[] = $name;
            }
            $names[] = $name;
            $add[] = 'ADD COLUMN ' . PhysicalTextSearch::sortColumnDefinition($column);
            $add[] = 'ADD INDEX ' . $grammar->wrap("index_$name") . ' (' . $grammar->wrap($name) . ')';
        }
        if (count($add) < 4) {
            return;
        }
        if ($this->bytesOverThePage($table, array_fill_keys($names, self::SORT_COLUMN_IN_ROW_BYTES)) !== null) {
            return; // not all of them have room: one after the other, as many as fit (ensureSortColumn())
        }
        try {
            if (count($drop) > 0) {
                // virtual: at once, the index of a column goes with it
                DdlLockTimeout::run(function () use ($db_table_name, $drop) {
                    DB::connection()->getSchemaBuilder()->table($db_table_name, function (Blueprint $blueprint) use ($drop) {
                        $blueprint->dropColumn($drop);
                    });
                });
            }
            foreach ($names as $name) {
                IndexesOfColumns::dropLeft($db_table_name, "index_$name");
            }
            DdlLockTimeout::run(function () use ($grammar, $db_table_name, $add) {
                DB::statement('ALTER TABLE ' . $grammar->wrapTable($db_table_name) . ' ' . implode(', ', $add));
            });
        } catch (\Illuminate\Database\QueryException $ex) {
            \Illuminate\Support\Facades\Log::info("storage: the sort columns of table {$table->id} were not made at once (" . static::dbErrorCode($ex) . ')');
        } finally {
            $this->forgetColumnListing($db_table_name);
        }
    }

    /**
     * The index columns a table without the JSON copy has no use for (needsNoIndexColumn) taken away, in one ALTER TABLE:
     * for a table that is about to be made so, and for one made before (they are NULL in every row there, and count
     * 2,306 bytes each toward the size of its row). Returns whether there was one.
     *
     * @throws StorageConversionException a lock wait that ended (busyRefusal) or another refusal of the database
     */
    public function dropNeedlessIndexColumns(CustomTable $table): bool
    {
        if (!boolval(config('exment.storage_no_index_column', true)) || !PhysicalTextSearch::enabled()) {
            return false;
        }
        $db_table_name = getDBTableName($table);
        $schema = DB::connection()->getSchemaBuilder();
        // The state now, not the one the caller read: on the way back to JSON (rehydrating) they are filled again and needed.
        // Empty are they without the copy, or in a table that is about to be made so (no record yet).
        $state = TableStorage::fresh($table)->state();
        if (!in_array($state, [StorageState::CLEANING, StorageState::CLEANED], true)
            && !(in_array($state, [StorageState::JSON, StorageState::INITIALIZING], true) && !DB::table($db_table_name)->exists())) {
            return false;
        }
        $live = array_column($schema->getColumns($db_table_name), null, 'name');
        $names = [];
        foreach ($table->custom_columns()->get() as $column) {
            /** @var \Exceedone\Exment\Model\CustomColumn $column */
            $name = PhysicalNaming::virtualColumn($column);
            // the numeric index column of a number (made from the JSON, read on a JSON table only)
            $numeric = \Exceedone\Exment\Services\Search\NumericIndexColumn::name($column);
            if (!empty($live[$numeric]['generation']) && !$column->isMultipleEnabled() && in_array($state, [StorageState::CLEANING, StorageState::CLEANED], true)) {
                $names[] = $numeric;
            }
            if (!empty($live[$name]['generation']) && PhysicalColumnType::of($column) !== null && !$column->isMultipleEnabled()
                && !PhysicalTextSearch::sortsByIndexColumn($column)) {
                $names[] = $name;
            }
        }
        if (empty($names)) {
            return false;
        }
        try {
            // the index of a column goes with it
            DdlLockTimeout::run(function () use ($schema, $db_table_name, $names) {
                $schema->table($db_table_name, function (Blueprint $blueprint) use ($names) {
                    $blueprint->dropColumn($names);
                });
            });
        } catch (\Illuminate\Database\QueryException $ex) {
            $code = static::dbErrorCode($ex);
            throw DdlLockTimeout::isLockWait($ex) ? static::busyRefusal($ex, 'the database refused to drop the index columns (' . $code . ')')
                : new StorageConversionException('the database refused to drop the index columns (' . $code . ')', ['db_error' => $code]);
        } finally {
            $this->forgetColumnListing($db_table_name);
        }
        return true;
    }

    /**
     * The index columns made from a typed column made from the JSON again, before the JSON is written back and the typed
     * columns can go (StorageTransitions::startRehydrate). Nothing sorts by them until then (the typed column does). One
     * that is not there (stopped between the drop and the add) is made too: a JSON table would make it when a user asks.
     *
     * @throws StorageConversionException a lock wait that ended (busyRefusal) or another refusal of the database
     */
    public function restoreIndexColumns(CustomTable $table): void
    {
        $db_table_name = getDBTableName($table);
        foreach ($table->custom_columns()->get() as $column) {
            /** @var \Exceedone\Exment\Model\CustomColumn $column */
            if (!boolval($column->index_enabled)) {
                continue;
            }
            $live = $this->liveColumn($db_table_name, PhysicalNaming::virtualColumn($column));
            if ($live !== null && self::madeFromTyped($live)) {
                $this->dropIndexColumnDdl($table, $column);
            }
            // each statement is skipped when its object is there
            try {
                $this->addIndexColumnDdl($table, $column, true);
            } catch (StorageConversionException $ex) {
                if (($ex->details()['db_error'] ?? null) !== 'mysql:1118' || !$this->typedColumnsAsText($table)) {
                    throw $ex;
                }
                $this->addIndexColumnDdl($table, $column, true);
            }
        }
    }

    /** Up to this many records the columns make room for a new one by themselves (withRoom()). */
    public const MAKE_ROOM_ROWS = 100000;

    /** So many columns with the search index 7.3 lets a table have (exment.column_index_enabled_count): they fit whatever they are. */
    public const SEARCHED_THAT_FIT = 20;

    /**
     * Run a change that adds to the row. When the row is full (1118), the typed columns without the search index that are
     * still varchar (made before, or their search index turned off since) become mediumtext and the change is tried once
     * more; after them the searched ones, on a table with the JSON copy and on one with up to SEARCHED_THAT_FIT of them (it
     * is sorted by such a column slower than by a varchar). A table with more records is left: that ALTER TABLE copies it
     * while the user waits, so the change is refused with what to do.
     */
    private function withRoom(CustomTable $table, \Closure $change): void
    {
        try {
            $change();
        } catch (\Illuminate\Database\QueryException $ex) {
            // over the page of a record ("(> 8126)"), not over the 65,535 bytes: a mediumtext takes as much of it as a varchar
            $full = fn (\Illuminate\Database\QueryException $e) => static::dbErrorCode($e) === 'mysql:1118' && preg_match('/\(> \d+\)/', $e->getMessage()) !== 1;
            if (!$full($ex) || DB::table(getDBTableName($table))->offset(self::MAKE_ROOM_ROWS)->limit(1)->exists()) {
                throw $ex;
            }
            // with the JSON copy a searched column counts twice (its typed column and its index column of the JSON)
            $searchedToo = !in_array(TableStorage::fresh($table)->state(), [StorageState::CLEANING, StorageState::CLEANED], true)
                || $table->custom_columns()->get()->filter(fn ($column) => boolval($column->index_enabled))->count() <= self::SEARCHED_THAT_FIT;
            foreach ($searchedToo ? [false, true] : [false] as $searched) {
                if (!$this->typedColumnsAsText($table, $searched)) {
                    continue;
                }
                try {
                    $change();
                    return;
                } catch (\Illuminate\Database\QueryException $again) {
                    if (!$full($again)) {
                        throw $again;
                    }
                }
            }
            throw $ex;
        }
    }

    /**
     * The varchar typed columns of a table as mediumtext (12 bytes of the row each, not 1,022 or 3,074), in one ALTER TABLE:
     * room for its index columns (restoreIndexColumns), or for more columns on a table made before. The database copies the
     * table (100,000 records with 100 columns: 6 s), writes wait. $searched false: only the columns without the search
     * index. The index of a changed column keeps its first 255 characters. Returns whether there was one.
     *
     * @throws StorageConversionException a lock wait that ended (busyRefusal) or another refusal of the database
     */
    public function typedColumnsAsText(CustomTable $table, bool $searched = true): bool
    {
        if (!PhysicalColumnType::unsearchedAsText()) {
            return false;
        }
        $db_table_name = getDBTableName($table);
        $live = array_column(DB::connection()->getSchemaBuilder()->getColumns($db_table_name), null, 'name');
        $grammar = DB::connection()->getQueryGrammar();
        $changes = [];
        foreach ($table->custom_columns()->get() as $column) {
            /** @var \Exceedone\Exment\Model\CustomColumn $column */
            $pcol = PhysicalNaming::stagingColumn($column);
            if ($column->isMultipleEnabled() || !in_array(PhysicalColumnType::of($column), [PhysicalColumnType::VARCHAR255, PhysicalColumnType::VARCHAR768], true)
                || strtolower(strval($live[$pcol]['type_name'] ?? '')) !== 'varchar' || (!$searched && boolval($column->index_enabled))) {
                continue;
            }
            $index = PhysicalNaming::stagingIndex($column);
            if (\Schema::hasCustomIndex(DB::connection()->getTablePrefix() . $db_table_name, $pcol, $index)) {
                // (whole column, deleted_at, id): made again below on its first characters
                $changes[] = 'DROP INDEX ' . $grammar->wrap($index);
                $changes[] = 'ADD INDEX ' . $grammar->wrap($index) . ' (' . $grammar->wrap($pcol) . '(' . PhysicalTextSearch::MEDIUMTEXT_INDEX_PREFIX . '), '
                    . $grammar->wrap('deleted_at') . ', ' . $grammar->wrap('id') . ')';
            }
            $changes[] = 'MODIFY ' . $grammar->wrap($pcol) . ' MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE ' . strval($live[$pcol]['collation']) . ' NULL';
        }
        if (empty($changes)) {
            return false;
        }
        $sql = 'ALTER TABLE ' . $grammar->wrapTable($db_table_name) . ' ' . implode(', ', $changes);
        try {
            DdlLockTimeout::run(function () use ($sql) {
                DB::statement($sql);
            });
        } catch (\Illuminate\Database\QueryException $ex) {
            $code = static::dbErrorCode($ex);
            throw DdlLockTimeout::isLockWait($ex) ? static::busyRefusal($ex, 'the database refused to change the typed columns (' . $code . ')')
                : new StorageConversionException('the database refused to change the typed columns (' . $code . ')', ['db_error' => $code]);
        } finally {
            $this->forgetColumnListing($db_table_name);
        }
        return true;
    }

    /** @param array<string, mixed> $live a column of the schema builder */
    private static function madeFromTyped(array $live): bool
    {
        return strpos(strval($live['generation']['expression'] ?? ''), PhysicalNaming::STAGING_PREFIX) !== false;
    }

    /**
     * Whether the generated index column (column_<suuid>, 2,306 bytes of the row) of a column is of no use: the table keeps
     * no JSON copy of its single-valued columns, so it is NULL in every row and nothing reads it. A table made before
     * may have it all the same. A multi-valued column stays in the JSON and keeps it; a long text is sorted by it
     * (PhysicalTextSearch::sortsByIndexColumn).
     */
    public static function needsNoIndexColumn(?CustomTable $table, \Exceedone\Exment\Model\CustomColumn $column): bool
    {
        return $table instanceof CustomTable && PhysicalColumnType::of($column) !== null
            && boolval(config('exment.storage_no_index_column', true))
            && PhysicalTextSearch::enabled() && ShadowlessQuery::appliesTo($table) && !PhysicalTextSearch::sortsByIndexColumn($column);
    }

    /**
     * The generated index column of a column that is deleted, dropped with the short lock wait (DdlLockTimeout)
     * BEFORE the metadata row is deleted - the order CustomColumn's deleting event had already; it then finds
     * nothing to drop. Idempotent.
     *
     * @throws StorageConversionException a lock wait that ended (busyRefusal) or another refusal of the database
     */
    public function dropIndexColumnDdl(CustomTable $table, \Exceedone\Exment\Model\CustomColumn $column): void
    {
        $db_table_name = getDBTableName($table);
        $name = PhysicalNaming::virtualColumn($column);
        $index = "index_$name";
        $schema = DB::connection()->getSchemaBuilder();
        try {
            if (\Schema::hasCustomIndex(DB::connection()->getTablePrefix() . $db_table_name, $name, $index)) {
                DdlLockTimeout::run(function () use ($schema, $db_table_name, $index) {
                    $schema->table($db_table_name, function (Blueprint $blueprint) use ($index) {
                        $blueprint->dropIndex($index);
                    });
                });
            }
            if ($this->liveColumn($db_table_name, $name) !== null) {
                DdlLockTimeout::run(function () use ($schema, $db_table_name, $name) {
                    $schema->table($db_table_name, function (Blueprint $blueprint) use ($name) {
                        $blueprint->dropColumn($name);
                    });
                });
            }
        } catch (\Illuminate\Database\QueryException $ex) {
            $code = static::dbErrorCode($ex);
            if (DdlLockTimeout::isLockWait($ex)) {
                throw static::busyRefusal($ex, 'the database refused to drop the index column (' . $code . ')', ['column' => $column->column_name]);
            }
            throw new StorageConversionException('the database refused to drop the index column (' . $code . ')', ['db_error' => $code, 'column' => $column->column_name]);
        } finally {
            $this->forgetColumnListing($db_table_name);
        }
    }

    /**
     * Idempotent: drop the typed column of a column suuid and its index (SQL Server refuses to drop an
     * indexed column; MySQL drops a single-column index with it, but is told explicitly for symmetry).
     * Only a column of our naming that is not a generated column is dropped. Returns whether one was dropped.
     */
    public function dropColumnDdl(CustomTable $table, string $suuid): bool
    {
        $name = PhysicalNaming::STAGING_PREFIX . $suuid;
        if (!PhysicalNaming::isStagingName($name) || strlen(PhysicalNaming::STAGING_INDEX_PREFIX . $suuid) > PhysicalNaming::MAX_IDENTIFIER_LENGTH) {
            throw new StorageConversionException('not a valid typed column name', []);
        }
        $db_table_name = getDBTableName($table);
        $live = $this->liveColumn($db_table_name, $name);
        if ($live === null) {
            return false;
        }
        if (!empty($live['generation'])) {
            throw new StorageConversionException("$name is a generated column; it is not dropped", []);
        }
        $index = PhysicalNaming::STAGING_INDEX_PREFIX . $suuid;
        try {
            $schema = DB::connection()->getSchemaBuilder();
            // the index column made from it first: the database refuses to drop a column another one is made from. A column
            // that stays gets a new one after its save (CustomColumn::alterColumn).
            $virtual = PhysicalNaming::VIRTUAL_PREFIX . $suuid;
            $made = $this->liveColumn($db_table_name, $virtual);
            if ($made !== null && self::madeFromTyped($made)) {
                DdlLockTimeout::run(function () use ($schema, $db_table_name, $virtual) {
                    $schema->table($db_table_name, function (Blueprint $blueprint) use ($virtual) {
                        $blueprint->dropColumn($virtual);
                    });
                });
            }
            foreach ($schema->getIndexes($db_table_name) as $i) {
                if ((string)$i['name'] === $index) {
                    DdlLockTimeout::run(function () use ($schema, $db_table_name, $index) {
                        $schema->table($db_table_name, function (Blueprint $blueprint) use ($index) {
                            $blueprint->dropIndex($index);
                        });
                    });
                    break;
                }
            }
            DdlLockTimeout::run(function () use ($schema, $db_table_name, $name) {
                $schema->table($db_table_name, function (Blueprint $blueprint) use ($name) {
                    $blueprint->dropColumn($name);
                });
            });
        } catch (\Illuminate\Database\QueryException $ex) {
            if ($this->liveColumn($db_table_name, $name) !== null) {
                $code = static::dbErrorCode($ex);
                if (DdlLockTimeout::isLockWait($ex)) {
                    throw static::busyRefusal($ex, 'the database refused to drop the column (' . $code . ')');
                }
                throw new StorageConversionException('the database refused to drop the column (' . $code . ')', ['db_error' => $code]);
            }
        } finally {
            $this->forgetColumnListing($db_table_name);
        }
        return true;
    }

    /**
     * Typed columns of the live schema that no current column owns.
     *
     * @return array<int, string>
     */
    public function orphanStagingColumns(CustomTable $table): array
    {
        $own = [];
        foreach ($table->custom_columns_cache as $column) {
            if (!$column->isMultipleEnabled() && PhysicalColumnType::of($column) !== null && !empty($column->suuid)) {
                $own[PhysicalNaming::stagingColumn($column)] = true;
            }
        }
        $orphans = [];
        foreach (DB::connection()->getSchemaBuilder()->getColumns(getDBTableName($table)) as $c) {
            $name = (string)$c['name'];
            if (PhysicalNaming::isStagingName($name) && !isset($own[$name]) && empty($c['generation'])) {
                $orphans[] = $name;
            }
        }
        return $orphans;
    }
    /** Idempotent: make sure the value_original column exists (recovery of an interrupted lifecycle step). */
    public function ensureValueOriginal(CustomTable $table): void
    {
        $db_table_name = getDBTableName($table);
        try {
            $this->addValueOriginalColumn($db_table_name);
        } catch (\Illuminate\Database\QueryException $ex) {
            throw new StorageConversionException('the database refused to add value_original (' . static::dbErrorCode($ex) . ')', []);
        } finally {
            $this->forgetColumnListing($db_table_name);
        }
    }
}
