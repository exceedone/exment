<?php

namespace Exceedone\Exment\Database\Query;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Services\Storage\PhysicalColumnType;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\PhysicalTextSearch;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;

/**
 * Characters outside the BMP (an emoji, or a kanji such as the first one of the name 𠮷野) compared with the index column of
 * a text (`column_<suuid>`). It is nvarchar, which is utf8mb3 on MySQL and MariaDB: it holds "?" in the place of such a
 * character, and the database refuses to compare it with a text that has one (error 1267). So a search, a filter and
 * the check for duplicates failed.
 *
 * Such a text is compared twice: the index column with the text as the index column holds it ("?野"), which uses the
 * index, and the value itself, exactly. A text with a "?" of its own is also compared with the value itself: else "?野"
 * would find 𠮷野. Every other condition is the one of Laravel, with the same SQL.
 *
 * The typed column of a text (`pcol_<suuid>`) is utf8mb4 and has the character itself, but its collation (general_ci) takes
 * all characters outside the BMP for the same one: there a text that has one is compared as it is written, too.
 */
final class WideCharacters
{
    private const NAME = '/^(?:(.*)\.)?[`]?(' . PhysicalNaming::VIRTUAL_PREFIX . '|' . PhysicalNaming::STAGING_PREFIX . ')([0-9a-z]{20})[`]?$/';

    /** operator => whether it is a "not" */
    private const OPERATORS = ['=' => false, 'like' => false, '<>' => true, '!=' => true, 'not like' => true];

    /**
     * Whether a value is compared here: a text with such a character, or with a "?".
     *
     * @param mixed $value
     */
    public static function has($value): bool
    {
        return is_string($value) && strpbrk($value, "?\xF0\xF1\xF2\xF3\xF4") !== false;
    }

    /**
     * The condition `$key $operator $value` as SQL and its values, or null: the one of Laravel.
     *
     * @param mixed $key
     * @param mixed $operator
     * @param mixed $value
     * @return array{0: string, 1: array<int, string>}|null
     */
    public static function condition(\Illuminate\Database\Query\Builder $query, $key, $operator, $value): ?array
    {
        $operator = is_string($operator) ? strtolower($operator) : '';
        if (!is_string($value) || !static::has($value) || !isset(self::OPERATORS[$operator]) || ($names = static::names($query, $key)) === null) {
            return null;
        }
        [$index, $text] = $names;
        $held = static::asHeld($value);
        $wide = $held !== $value;
        if ($index === $text) {
            // the typed column: it holds the text itself
            if (!$wide) {
                return null;
            }
            $held = $value;
        }
        // general_ci: as the index column compares (upper and lower case are the same). It takes all the characters outside
        // the BMP for the same one, so a text that has one is compared as it is written
        $text .= $wide ? ' collate utf8mb4_bin' : ' collate utf8mb4_general_ci';
        $and = self::OPERATORS[$operator] ? 'or' : 'and';
        return ["({$index} {$operator} ? {$and} {$text} {$operator} ?)", [$held, $value]];
    }

    /**
     * Whether a list of values needs condition() for some of them.
     *
     * @param mixed $key
     * @param array<mixed> $values
     */
    public static function inList(\Illuminate\Database\Query\Builder $query, $key, array $values): bool
    {
        foreach ($values as $value) {
            if (static::has($value)) {
                return static::names($query, $key) !== null;
            }
        }
        return false;
    }

    /** The text as the index column holds it: "?" for each character utf8mb3 does not have. */
    private static function asHeld(string $value): string
    {
        return preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', $value) ?? $value;
    }

    /**
     * The index column a key names (also with its table, or quoted in an expression) and the value it is made from, as
     * SQL. Null: anything else, and SQL Server, whose nvarchar has every character.
     *
     * @param mixed $key
     * @return array{0: string, 1: string}|null
     */
    private static function names(\Illuminate\Database\Query\Builder $query, $key): ?array
    {
        $grammar = $query->getGrammar();
        if (!($grammar instanceof \Illuminate\Database\Query\Grammars\MySqlGrammar)) {
            return null;
        }
        if ($key instanceof \Illuminate\Contracts\Database\Query\Expression) {
            $key = $key->getValue($grammar);
        }
        if (!is_string($key) || preg_match(self::NAME, $key, $m) !== 1 || strpbrk($m[1], '() ') !== false) {
            return null;
        }
        $column = CustomColumn::firstRecordCacheBy(['suuid'], [$m[3]]);
        if (!($column instanceof CustomColumn)) {
            return null;
        }
        $table = str_replace('`', '', $m[1]);
        $table = $table === '' ? '' : $table . '.';
        $typed = $grammar->wrap($table . PhysicalNaming::stagingColumn($column));
        if ($m[2] === PhysicalNaming::STAGING_PREFIX) {
            return PhysicalTextSearch::isTextType(PhysicalColumnType::of($column)) ? [$typed, $typed] : null;
        }
        $text = ShadowlessQuery::key($column, true) !== null ? $typed : $grammar->wrap($table . CustomColumn::jsonValuePath($column->column_name));
        return [$grammar->wrap($table . PhysicalNaming::virtualColumn($column)), $text];
    }
}
