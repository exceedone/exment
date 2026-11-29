<?php

namespace Exceedone\Exment\Services\Document;

use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of the documents (forms without templates, phase F4): Q-202612-0001.
 *
 * - A number is given when the document is saved, never for a draft (the screen says "given
 *   when it is saved"). Two people who save at the same time get two numbers: the row of the
 *   sequence is locked while it is counted up (SELECT ... FOR UPDATE in a transaction).
 * - The format of each kind of document is a text with the parts {YYYY} {YY} {MM} {DD} and one
 *   {SEQ:n} (the number, n digits with zeros in front; {SEQ} without zeros). Other letters stay
 *   as they are. The numbers start again from 1 each month when the format has {MM}, each year
 *   when it has {YYYY} or {YY} only, and never without them; or as the reset option says.
 * - The formats are the ones of config exment.document_layout.number_formats, else DEFAULT_FORMATS.
 * - Nothing is given while the feature document_layout is off.
 */
class DocumentNumbers
{
    public const RESET_MONTH = 'month';
    public const RESET_YEAR = 'year';
    public const RESET_NEVER = 'never';
    public const RESETS = [self::RESET_MONTH, self::RESET_YEAR, self::RESET_NEVER];

    /** the kinds of documents of the sales pack (4.4 of the design) */
    public const DEFAULT_FORMATS = [
        'quote' => 'Q-{YYYY}{MM}-{SEQ:4}',
        'order' => 'SO-{YYYY}{MM}-{SEQ:4}',
        'delivery' => 'D-{YYYY}{MM}-{SEQ:4}',
        'invoice' => 'INV-{YYYY}{MM}-{SEQ:4}',
        'receipt' => 'R-{YYYY}{MM}-{SEQ:4}',
    ];

    public const MAX_FORMAT_LENGTH = 50;
    public const MAX_DIGITS = 10;

    protected const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';
    protected const TOKEN_PATTERN = '/\{([A-Z]+)(?::(\d+))?\}/';

    /**
     * The format of a kind of document.
     */
    public static function formatFor(string $key): ?string
    {
        $formats = config('exment.document_layout.number_formats');
        if (is_array($formats) && is_string($formats[$key] ?? null) && $formats[$key] !== '') {
            return $formats[$key];
        }
        return self::DEFAULT_FORMATS[$key] ?? null;
    }

    /**
     * The mistakes of a format (empty when it is right).
     *
     * @return array<int, string> the codes: empty, too_long, no_seq, many_seq, unknown_part, digits, letters
     */
    public static function check(string $format): array
    {
        $errors = [];
        if ($format === '') {
            return ['empty'];
        }
        if (mb_strlen($format) > self::MAX_FORMAT_LENGTH) {
            $errors[] = 'too_long';
        }
        preg_match_all(self::TOKEN_PATTERN, $format, $matches, PREG_SET_ORDER);
        $seq = 0;
        foreach ($matches as $match) {
            $name = $match[1];
            if ($name === 'SEQ') {
                $seq++;
                if (isset($match[2]) && $match[2] !== '' && ((int)$match[2] < 1 || (int)$match[2] > self::MAX_DIGITS)) {
                    $errors[] = 'digits';
                }
            } elseif (!in_array($name, ['YYYY', 'YY', 'MM', 'DD'], true) || (isset($match[2]) && $match[2] !== '')) {
                $errors[] = 'unknown_part';
            }
        }
        if ($seq === 0) {
            $errors[] = 'no_seq';
        } elseif ($seq > 1) {
            $errors[] = 'many_seq';
        }
        // the letters left: no braces, no control letters, no slash (the number goes in file names)
        $rest = preg_replace(self::TOKEN_PATTERN, '', $format) ?? '';
        if (preg_match('/[{}\/\\\\\x00-\x1f\x7f]/u', $rest) === 1) {
            $errors[] = 'letters';
        }
        return array_values(array_unique($errors));
    }

    /**
     * When the numbers start again from 1, by the parts of the format.
     */
    public static function resetOf(string $format): string
    {
        if (str_contains($format, '{MM}')) {
            return self::RESET_MONTH;
        }
        if (str_contains($format, '{YYYY}') || str_contains($format, '{YY}')) {
            return self::RESET_YEAR;
        }
        return self::RESET_NEVER;
    }

    /**
     * The period a date is in: 202612, 2026 or '' (never).
     */
    public static function periodOf(string $reset, Carbon $date): string
    {
        switch ($reset) {
            case self::RESET_MONTH:
                return $date->format('Ym');
            case self::RESET_YEAR:
                return $date->format('Y');
            default:
                return '';
        }
    }

    /**
     * The number as the format writes it.
     */
    public static function format(string $format, int $number, Carbon $date): string
    {
        return preg_replace_callback(self::TOKEN_PATTERN, function (array $match) use ($number, $date): string {
            switch ($match[1]) {
                case 'YYYY':
                    return $date->format('Y');
                case 'YY':
                    return $date->format('y');
                case 'MM':
                    return $date->format('m');
                case 'DD':
                    return $date->format('d');
                case 'SEQ':
                    $digits = isset($match[2]) && $match[2] !== '' ? (int)$match[2] : 0;
                    return $digits > 0 ? str_pad((string)$number, $digits, '0', STR_PAD_LEFT) : (string)$number;
            }
            return $match[0];
        }, $format) ?? $format;
    }

    /**
     * Give the next number of a kind of document: counts up and returns it as the format writes it.
     *
     * @param string $key the kind of document (quote, invoice...): small letters, digits and _
     * @param string|null $format null: the format of the kind (formatFor)
     * @param Carbon|null $date the date of the document (null: today); it chooses the period
     * @param string|null $reset month, year, never; null: by the parts of the format
     * @throws DocumentLayoutException the feature is off
     * @throws \InvalidArgumentException a wrong key, format or reset
     */
    public static function next(string $key, ?string $format = null, ?Carbon $date = null, ?string $reset = null): string
    {
        if (!DocumentLayouts::enabled()) {
            throw DocumentLayoutException::featureOff();
        }
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException("Wrong key of the numbers: {$key}");
        }
        $format ??= static::formatFor($key);
        if (!is_string($format)) {
            throw new \InvalidArgumentException("No format of the numbers for: {$key}");
        }
        $errors = static::check($format);
        if ($errors !== []) {
            throw new \InvalidArgumentException('Wrong format of the numbers (' . implode(', ', $errors) . "): {$format}");
        }
        $reset ??= static::resetOf($format);
        if (!in_array($reset, self::RESETS, true)) {
            throw new \InvalidArgumentException("Unknown reset of the numbers: {$reset}");
        }
        $date ??= Carbon::now();
        $period = static::periodOf($reset, $date);

        $number = static::countUp($key, $period);
        return static::format($format, $number, $date);
    }

    /**
     * The last number given (0: none yet), without counting up.
     */
    public static function last(string $key, string $period): int
    {
        $last = DB::table('document_number_sequences')->where('sequence_key', $key)->where('period', $period)->value('last_number');
        return is_numeric($last) ? (int)$last : 0;
    }

    /**
     * Count up the row of the key and the period, locked, and return the new number.
     */
    protected static function countUp(string $key, string $period): int
    {
        static::ensureRow($key, $period);
        return (int)DB::transaction(function () use ($key, $period): int {
            $row = DB::table('document_number_sequences')
                ->where('sequence_key', $key)->where('period', $period)
                ->lockForUpdate()->first();
            $number = (is_object($row) ? (int)$row->last_number : 0) + 1;
            DB::table('document_number_sequences')
                ->where('sequence_key', $key)->where('period', $period)
                ->update(['last_number' => $number, 'updated_at' => Carbon::now()]);
            return $number;
        });
    }

    /**
     * Make the row of the key and the period when there is none. Two people who make it at the
     * same time: the second one hits the unique key and uses the row of the first one.
     */
    protected static function ensureRow(string $key, string $period): void
    {
        $query = DB::table('document_number_sequences')->where('sequence_key', $key)->where('period', $period);
        if ($query->exists()) {
            return;
        }
        $now = Carbon::now();
        try {
            DB::table('document_number_sequences')->insert([
                'sequence_key' => $key,
                'period' => $period,
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // made by someone else in between: use that row
        }
    }
}
