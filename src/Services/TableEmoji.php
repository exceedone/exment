<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\CustomTable;

/**
 * The emoji of a table (ISS00357): set on the table, shown in place of its icon in the left menu
 * (with the favorites and the items used last). Only a short text that is not letters, digits or
 * marks of HTML is kept; it is always written escaped.
 */
class TableEmoji
{
    /** The most characters of an emoji (a sequence with joiners and a skin tone is several). */
    public const MAX_LENGTH = 10;

    /** Whether a value may be kept as the emoji of a table (empty: none). */
    public static function valid(?string $value): bool
    {
        $value = trim(strval($value));
        if ($value === '') {
            return true;
        }
        if (mb_strlen($value) > static::MAX_LENGTH) {
            return false;
        }
        // no letters, digits, spaces or marks of HTML: a picture, not a word
        return preg_match('/[\p{L}\p{N}\s<>&"\'`=\/\\\\]/u', $value) !== 1;
    }

    /** The emoji of a table, or null. */
    public static function ofTable(?CustomTable $table): ?string
    {
        if (!isset($table)) {
            return null;
        }
        $value = trim(strval($table->getOption('emoji')));
        return $value !== '' && static::valid($value) ? $value : null;
    }

    /**
     * The emoji of an item of the menu: the one of its table, for a menu of a table.
     *
     * @param array<string, mixed> $item
     */
    public static function ofMenuItem(array $item): ?string
    {
        $name = $item['table_name'] ?? null;
        if (!is_string($name) || $name === '') {
            return null;
        }
        try {
            return static::ofTable(CustomTable::getEloquent($name));
        } catch (\Throwable $e) {
            return null;
        }
    }
}
