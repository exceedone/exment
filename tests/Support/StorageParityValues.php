<?php

namespace Exceedone\Exment\Tests\Support;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ColumnType;

/**
 * The extreme values the parity tests of the storage (JSON table / table with typed columns) save, read, search,
 * sort, filter, export and import: one list per column type. Row i of the fixture takes the value i of each list
 * (the list again from its start when it is shorter), so every value meets every operation.
 *
 * The values: very large and very small decimals (also in the exponent form PHP writes), 0 and -0, '' and null, a
 * text of 10,000 characters, emoji and other characters outside the BMP (surrogate pairs in UTF-16), combining
 * characters, Japanese kana and kanji in full and half width, the edges of dates (1900-01-01, 2038-01-19,
 * 9999-12-31, a leap day, the date that does not exist 2026-02-30), times with seconds, multi-valued columns with
 * 0, 1 and many items, and select values that are not in the options.
 */
final class StorageParityValues
{
    /** The text of 10,000 characters (kana, kanji, ASCII, an emoji: bytes > characters). */
    public static function longText(): string
    {
        return mb_substr(str_repeat('長い文ｶﾅabc😀', 1300), 0, 10000);
    }

    /**
     * Decimals: beyond the 14 integer digits of the typed column (123456789012345.5), the smallest it keeps
     * (0.00000001), the exponent forms, zero and minus zero, empty, more fraction digits than it keeps.
     *
     * @return array<int, mixed>
     */
    public static function decimals(): array
    {
        return ['123456789012345.5', '0.00000001', '1.0E-8', '1E+5', '0', '-0', '', null, '-0.5', '999999999999.99', '0.123456789', '1.10', 'x', '-123.45'];
    }

    /** @return array<int, mixed> */
    public static function integers(): array
    {
        return ['0', '-0', '1', '-1', '', null, '2147483648', '9223372036854775807', '99999999999999999999', 'abc', '1.5', '1E+5', '０', '42'];
    }

    /** @return array<int, mixed> */
    public static function currencies(): array
    {
        return ['1000', '-1', '0', '-0', '', null, '0.005', '123456789012.12', '1E+5', '7'];
    }

    /** @return array<int, mixed> */
    public static function texts(): array
    {
        return [
            'あ', 'ア', 'ｱ', '亜', 'A', 'a', '１', 'Ａ', '', null, '0', '-0',
            static::longText(),
            '😀👍🏽',                 // emoji, one with a skin tone (surrogate pairs)
            '𠮷野家',                 // a kanji outside the BMP
            "か\u{3099}",            // が written as か + the combining voiced mark
            "e\u{0301}",             // é written as e + the combining acute
            ' space ',
            'abc%_\\',
        ];
    }

    /** @return array<int, mixed> */
    public static function textareas(): array
    {
        return ["line1\nline2", "\r\n", static::longText(), 'ｶﾀｶﾅ ﾃﾞｽ', '', null, '😀', "か\u{3099}"];
    }

    /** @return array<int, mixed> */
    public static function editors(): array
    {
        return ['<p>あ</p>', '<b>x</b>', '', null, '<p>' . static::longText() . '</p>', '<p>😀</p>'];
    }

    /** @return array<int, mixed> */
    public static function urls(): array
    {
        return ['https://example.com/?a=1&b=2', 'https://例え.jp/パス', 'http://a', '', null, 'not a url'];
    }

    /** @return array<int, mixed> */
    public static function emails(): array
    {
        // the last one is longer than the 255 characters of its typed column
        return ['a@example.com', 'ＡＢ@example.com', 'x+y@例え.jp', '', null, str_repeat('a', 250) . '@example.jp'];
    }

    /**
     * Dates: the edges, a leap day, a date that does not exist, other forms, and today and its neighbours (for the
     * filters "today", "yesterday", "this month"...).
     *
     * @return array<int, mixed>
     */
    public static function dates(): array
    {
        return [
            '1900-01-01', '2038-01-19', '9999-12-31', '2024-02-29', '2026-02-30', '', null, '2026/12/18', '2026-12-18 10:00:00',
            Carbon::today()->format('Y-m-d'), Carbon::yesterday()->format('Y-m-d'), Carbon::tomorrow()->format('Y-m-d'),
            Carbon::today()->subMonthNoOverflow()->format('Y-m-d'), Carbon::today()->addYear()->format('Y-m-d'),
        ];
    }

    /** @return array<int, mixed> */
    public static function times(): array
    {
        return ['00:00:00', '23:59:59', '12:34:56', '12:34', '', null, '25:00:00', '1:2:3', '09:05:07'];
    }

    /** @return array<int, mixed> */
    public static function datetimes(): array
    {
        return [
            '1900-01-01 00:00:00', '2038-01-19 03:14:08', '9999-12-31 23:59:59', '2024-02-29 12:00:00', '2026-02-30 10:00:00', '', null,
            '2026-12-18', Carbon::now()->startOfMinute()->format('Y-m-d H:i:s'), Carbon::yesterday()->format('Y-m-d') . ' 23:59:59',
        ];
    }

    /** select: options a, b, c; "zz" and "あ" are not options */
    public const SELECT_ITEMS = "a\nb\nc";

    /** @return array<int, mixed> */
    public static function selects(): array
    {
        return ['a', 'b', 'c', 'zz', '', null, 'あ'];
    }

    /** select_valtext: 1 One, 2 Two; "9" and "One" (the text, not the value) are not values */
    public const SELECT_VALTEXT_ITEMS = "1,One\n2,Two";

    /** @return array<int, mixed> */
    public static function valtexts(): array
    {
        return ['1', '2', '9', '', null, 'One'];
    }

    /** @return array<int, mixed> */
    public static function yesnos(): array
    {
        return ['1', '0', '', null, 'yes', 1, 0, true, false];
    }

    /**
     * boolean: true_value "ok", false_value "ng"; "other" is neither
     *
     * @return array<int, mixed>
     */
    public static function booleans(): array
    {
        return ['ok', 'ng', '', null, 'other'];
    }

    /** @return array<int, mixed> */
    public static function files(): array
    {
        // the last one is longer than the 768 characters of its typed column
        return ['parity/a.png', 'parity/b.pdf', '', null, 'parity/' . str_repeat('f', 800) . '.txt'];
    }

    /**
     * Ids of rows of other tables (select_table, user, organization): those that exist, one that does not, 0, text.
     *
     * @param array<int, int> $ids
     * @return array<int, mixed>
     */
    public static function references(array $ids): array
    {
        $out = array_map('strval', array_slice($ids, 0, 3));
        return array_merge($out, ['', null, '99999', '0', 'x']);
    }

    /**
     * Multi-valued: 0, 1 and many items, a value that is not an option, null, a string in place of the array.
     *
     * @param array<int, mixed> $items
     * @param mixed $outside
     * @return array<int, mixed>
     */
    public static function multiples(array $items, $outside): array
    {
        $items = array_values(array_filter($items, function ($v) {
            return !is_null($v) && $v !== '';
        }));
        return [[], [$items[0]], $items, [$outside], null, strval($items[0]), [$items[0], $outside]];
    }

    /**
     * The columns of a parity table (template form: column_name, column_type, options). Every column type, the
     * multi-valued variants, a calc column (a decimal with a formula), an auto number. Search ("index_enabled",
     * "freeword_search") on 10 columns of different types, not on all: each one has a generated index column of
     * nvarchar(768) (3,072 bytes), and with them on every column the row is over the 65,535 bytes of MySQL, so the
     * table is made JSON in place of typed columns (NewTableStorage M3, row_size_exceeded).
     *
     * @param string $selectTarget the name of the table the select_table columns point to
     * @return array<int, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function columns(string $selectTarget): array
    {
        $index = ['index_enabled' => '1', 'freeword_search' => '1'];
        return [
            ['c_text', ColumnType::TEXT, $index],
            ['c_textarea', ColumnType::TEXTAREA, []],
            ['c_editor', ColumnType::EDITOR, []],
            ['c_url', ColumnType::URL, []],
            ['c_email', ColumnType::EMAIL, $index],
            ['c_integer', ColumnType::INTEGER, $index],
            ['c_decimal', ColumnType::DECIMAL, $index + ['decimal_digit' => '8']],
            ['c_currency', ColumnType::CURRENCY, $index + ['decimal_digit' => '2', 'currency_symbol' => 'JPY1']],
            ['c_date', ColumnType::DATE, $index],
            ['c_time', ColumnType::TIME, []],
            ['c_datetime', ColumnType::DATETIME, $index],
            ['c_select', ColumnType::SELECT, $index + ['select_item' => self::SELECT_ITEMS]],
            ['c_valtext', ColumnType::SELECT_VALTEXT, ['select_item_valtext' => self::SELECT_VALTEXT_ITEMS]],
            ['c_seltable', ColumnType::SELECT_TABLE, $index + ['select_target_table_name' => $selectTarget]],
            ['c_user', ColumnType::USER, $index + ['showing_all_user_organizations' => '1']],
            ['c_org', ColumnType::ORGANIZATION, ['showing_all_user_organizations' => '1']],
            ['c_yesno', ColumnType::YESNO, []],
            ['c_boolean', ColumnType::BOOLEAN, ['true_value' => 'ok', 'true_label' => 'OK', 'false_value' => 'ng', 'false_label' => 'NG']],
            ['c_autonum', ColumnType::AUTO_NUMBER, ['auto_number_type' => 'format', 'auto_number_format' => 'AN-${id}']],
            ['c_image', ColumnType::IMAGE, []],
            ['c_file', ColumnType::FILE, []],
            ['c_calc', ColumnType::DECIMAL, ['decimal_digit' => '2', 'calc_formula' => '${value:c_integer} * 2']],
            ['m_select', ColumnType::SELECT, $index + ['select_item' => self::SELECT_ITEMS, 'multiple_enabled' => '1']],
            ['m_valtext', ColumnType::SELECT_VALTEXT, ['select_item_valtext' => self::SELECT_VALTEXT_ITEMS, 'multiple_enabled' => '1']],
            ['m_seltable', ColumnType::SELECT_TABLE, ['select_target_table_name' => $selectTarget, 'multiple_enabled' => '1']],
            ['m_user', ColumnType::USER, ['showing_all_user_organizations' => '1', 'multiple_enabled' => '1']],
            ['m_org', ColumnType::ORGANIZATION, ['showing_all_user_organizations' => '1', 'multiple_enabled' => '1']],
            ['m_image', ColumnType::IMAGE, ['multiple_enabled' => '1']],
            ['m_file', ColumnType::FILE, ['multiple_enabled' => '1']],
        ];
    }

    /**
     * The values of each column (the columns the rows set: not the auto number and the calc column, made by Exment).
     *
     * @param array<int, int> $targetIds rows of the table of the select_table columns
     * @param array<int, int> $userIds
     * @param array<int, int> $orgIds
     * @return array<string, array<int, mixed>>
     */
    public static function valuesByColumn(array $targetIds, array $userIds, array $orgIds): array
    {
        return [
            'c_text' => static::texts(),
            'c_textarea' => static::textareas(),
            'c_editor' => static::editors(),
            'c_url' => static::urls(),
            'c_email' => static::emails(),
            'c_integer' => static::integers(),
            'c_decimal' => static::decimals(),
            'c_currency' => static::currencies(),
            'c_date' => static::dates(),
            'c_time' => static::times(),
            'c_datetime' => static::datetimes(),
            'c_select' => static::selects(),
            'c_valtext' => static::valtexts(),
            'c_seltable' => static::references($targetIds),
            'c_user' => static::references($userIds),
            'c_org' => static::references($orgIds),
            'c_yesno' => static::yesnos(),
            'c_boolean' => static::booleans(),
            'c_image' => static::files(),
            'c_file' => static::files(),
            'm_select' => static::multiples(['a', 'b', 'c'], 'zz'),
            'm_valtext' => static::multiples(['1', '2'], '9'),
            'm_seltable' => static::multiples(array_map('strval', $targetIds), '99999'),
            'm_user' => static::multiples(array_map('strval', $userIds), '99999'),
            'm_org' => static::multiples(array_map('strval', $orgIds), '99999'),
            'm_image' => static::multiples(['parity/a.png', 'parity/b.png'], ''),
            'm_file' => static::multiples(['parity/a.pdf', 'parity/b.pdf', 'parity/c.pdf'], ''),
        ];
    }

    /**
     * One value per row: each value of each list alone in its row (the other columns empty), so that a value the
     * API, the form or the import refuses does not take the other values of its row with it.
     *
     * @param array<string, array<int, mixed>> $valuesByColumn
     * @return array<int, array<string, mixed>>
     */
    public static function oneValueRows(array $valuesByColumn): array
    {
        $rows = [];
        foreach ($valuesByColumn as $column => $values) {
            foreach ($values as $value) {
                $rows[] = [$column => $value];
            }
        }
        return $rows;
    }

    /**
     * The rows: row i takes the value i of each list (from its start again when the list is shorter).
     *
     * @param array<string, array<int, mixed>> $valuesByColumn
     * @return array<int, array<string, mixed>>
     */
    public static function rows(array $valuesByColumn): array
    {
        $count = max(array_merge([1], array_values(array_map('count', $valuesByColumn))));
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $row = [];
            foreach ($valuesByColumn as $column => $values) {
                $row[$column] = $values[$i % count($values)];
            }
            $rows[] = $row;
        }
        return $rows;
    }
}
