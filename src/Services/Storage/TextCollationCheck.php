<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * Whether the typed text columns of a table have the collation the text search needs once the JSON copy is gone
 * (R1 of D-6): the utf8mb4 version of the collation of the column's generated index column, or of the server's default
 * collation of utf8mb3 when it has none. A table converted before exment:storage-text-collation existed keeps the
 * collation of the table (utf8mb4_unicode_ci), which treats full and half width, hiragana and katakana, and the voiced
 * marks as the same: after the cleanup the search, the sort and the aggregates would answer differently than today.
 *
 * Reads only; exment:storage-clean refuses such a table (run exment:storage-text-collation first) unless --force. The
 * same rule as PhysicalTextSearch::collationChanges (exment:storage-text-collation), read from information_schema;
 * MySQL and MariaDB only.
 */
final class TextCollationCheck
{
    private const TEXT_TYPES = [PhysicalColumnType::MEDIUMTEXT, PhysicalColumnType::VARCHAR255, PhysicalColumnType::VARCHAR768];

    /**
     * The typed text columns whose collation is not the one R1 asks for.
     *
     * @return array<int, array{column: string, staging_column: string, has: string, wants: string}>
     */
    public static function mismatches(CustomTable $table): array
    {
        $collations = static::collations(getDBTableName($table));
        $out = [];
        foreach ($table->custom_columns_cache as $column) {
            if (!in_array(PhysicalColumnType::of($column), self::TEXT_TYPES, true)) {
                continue;
            }
            $pcol = PhysicalNaming::stagingColumn($column);
            $has = $collations[$pcol] ?? null;
            if ($has === null) {
                continue; // no typed column
            }
            $generated = $collations[PhysicalNaming::virtualColumn($column)] ?? null;
            $wants = $generated !== null ? static::toUtf8mb4($generated) : static::serverDefault();
            if (strtolower($has) === strtolower($wants)) {
                continue;
            }
            $out[] = ['column' => strval($column->column_name), 'staging_column' => $pcol, 'has' => $has, 'wants' => $wants];
        }
        return $out;
    }

    /**
     * The collation of each text column of a table (column name => collation).
     *
     * @return array<string, string>
     */
    private static function collations(string $db_table_name): array
    {
        $rows = DB::select(
            'SELECT COLUMN_NAME AS name, COLLATION_NAME AS collation_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLLATION_NAME IS NOT NULL',
            [DB::getTablePrefix() . $db_table_name]
        );
        $out = [];
        foreach ($rows as $row) {
            $row = (array)$row;
            $out[strval($row['name'])] = strval($row['collation_name']);
        }
        return $out;
    }

    /** `utf8mb3_x` / `utf8_x` -> `utf8mb4_x`; a utf8mb4 collation as it is. */
    public static function toUtf8mb4(string $collation): string
    {
        $collation = strtolower($collation);
        if (strpos($collation, 'utf8mb3_') === 0) {
            return 'utf8mb4_' . substr($collation, strlen('utf8mb3_'));
        }
        if (strpos($collation, 'utf8_') === 0) {
            return 'utf8mb4_' . substr($collation, strlen('utf8_'));
        }
        return $collation;
    }

    /** The server's default collation of utf8mb3, in utf8mb4. */
    public static function serverDefault(): string
    {
        foreach (["CONVERT('' USING utf8mb3)", "CONVERT('' USING utf8)"] as $expr) {
            try {
                $row = DB::selectOne('SELECT COLLATION(' . $expr . ') AS c');
                $found = $row !== null ? strval(((array)$row)['c'] ?? '') : '';
            } catch (\Illuminate\Database\QueryException $ex) {
                $found = '';
            }
            if ($found !== '' && preg_match('/^[a-z0-9_]+$/i', $found) === 1) {
                return static::toUtf8mb4($found);
            }
        }
        return 'utf8mb4_general_ci';
    }
}
