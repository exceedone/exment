<?php

namespace Exceedone\Exment\Services\AiFeatures;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviders;
use Exceedone\Exment\Services\Ai\AiResponse;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Features;

/**
 * AI-OCR (ISS03119): on the form of a new row, a person gives a document (an image or a PDF); an AI
 * reads it and the values it found fill the fields of the form. Nothing is saved by itself: the
 * person checks the values and saves.
 *
 * - off by default: the feature "AI-OCR" (Feature management, which needs BYO AI on the server, the
 *   feature of the AI agents) and a model that reads documents chosen on the page of the guard of
 *   BYO AI (none by default). The guard (the site stopped, the providers and the models allowed, the
 *   daily limits) and the key of BYO AI apply.
 * - the AI is called as every feature of AI calls it (AiFeatureCall: AiProviders, the provider of
 *   the settings), with the document (AiRequest::$attachments) for a provider and a model that read
 *   documents (Ai\AiReadsDocuments, AiVision)
 * - for every table (the tables opened to AI are of the features that read rows: AI-OCR is given
 *   none), and a person who may add rows to it
 * - the columns read: text, numbers, dates, URL, email and select columns (of one value), not "Not
 *   given to AI" (AiDataFilter: neither their names and choices are sent, nor is what the document
 *   says of them put in the row) and not encrypted
 * - sent: the document, the names of the columns (masked, AiMasking) and the choices of the select
 *   columns (masked); not the name of the file. The document itself is sent as it is (an image
 *   cannot be masked): the help of the setting says so.
 * - kept (the send log, Model\AiFeatureRequest): the date, the person, the table, the size and how
 *   many were masked; never the document. The values read are given once to the person who asked,
 *   then forgotten.
 */
class ByoAiOcr
{
    public const FEATURE = Features::BYO_AI_OCR;

    /** The name of the feature in the send log. */
    public const LOG_FEATURE = 'ocr';

    /** The column types read. */
    public const COLUMN_TYPES = [
        ColumnType::TEXT, ColumnType::TEXTAREA, ColumnType::URL, ColumnType::EMAIL,
        ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY,
        ColumnType::DATE, ColumnType::DATETIME, ColumnType::TIME,
        ColumnType::SELECT, ColumnType::SELECT_VALTEXT,
    ];

    /**
     * Whether AI-OCR is used now (for the login user): the feature on, a model chosen that reads
     * documents and is allowed, and an AI that can be called.
     */
    public static function enabled(): bool
    {
        return Features::allowed(static::FEATURE) && static::ready();
    }

    /**
     * Whether what AI-OCR needs is set: a model chosen that reads documents and is allowed, and an AI
     * that can be called (Feature management says so when it is on and not ready).
     */
    public static function ready(): bool
    {
        $model = static::model();
        return $model !== '' && in_array($model, AiVision::selectableModels(), true) && AiFeatureCall::ready();
    }

    /**
     * Whether AI-OCR is there for a table (the person: the controller checks it).
     */
    public static function available(CustomTable $table): bool
    {
        return static::enabled() && count(static::columns($table)) > 0;
    }

    /**
     * The model of AI-OCR ('' : none chosen, off).
     */
    public static function model(): string
    {
        try {
            return trim(strval(System::byo_ai_ocr_model() ?? ''));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Save the model of AI-OCR: one of the models that may be chosen, else none.
     */
    public static function saveModel(?string $model): void
    {
        $model = trim(strval($model));
        System::byo_ai_ocr_model($model !== '' && in_array($model, AiVision::selectableModels(), true) ? $model : '');
    }

    /**
     * The columns of a table the AI fills: those an AI may write.
     *
     * @return array<int, CustomColumn>
     */
    public static function columns(CustomTable $table): array
    {
        $columns = [];
        foreach (AiDataFilter::columns($table) as $column) {
            // one value a field: not the columns of several values
            if (!AiDataFilter::columnWritable($column) || !in_array($column->column_type, static::COLUMN_TYPES, true) || EncryptedColumns::isEncrypted($column)
                || boolval($column->getOption('multiple_enabled'))) {
                continue;
            }
            $columns[] = $column;
        }
        return $columns;
    }

    /**
     * The fields asked of the AI (masked: the names and the choices).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function fields(CustomTable $table): array
    {
        $fields = [];
        foreach (static::columns($table) as $column) {
            $keywords = array_values(array_unique(array_filter([
                AiMasking::mask(strval($column->column_view_name)),
                strval($column->column_name),
            ], fn ($keyword) => $keyword !== '')));
            $options = null;
            if (in_array($column->column_type, [ColumnType::SELECT, ColumnType::SELECT_VALTEXT], true)) {
                $options = [];
                foreach ($column->createSelectOptions() as $label) {
                    if (is_string($label) && $label !== '') {
                        $options[] = AiMasking::mask($label);
                    }
                }
            }
            $fields[] = ByoAiOcrPrompt::field(strval($column->column_name), strval($column->column_type), $keywords, $options);
        }
        return $fields;
    }

    /**
     * Whether a file can be read (its extension and its size).
     */
    public static function supports(string $filename, int $size): bool
    {
        return AiVision::supports($filename, $size) && (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'pdf' || static::readsPdf());
    }

    /**
     * Whether the model of AI-OCR reads PDFs (an OpenAI-compatible model may read images only).
     */
    public static function readsPdf(): bool
    {
        $provider = AiFeatureCall::provider();
        return !is_null($provider) && AiVision::canReadType($provider, static::model(), 'application/pdf');
    }

    /**
     * The extensions read.
     *
     * @return array<int, string>
     */
    public static function extensions(): array
    {
        $extensions = array_keys(AiVision::MEDIA_TYPES);
        return static::readsPdf() ? $extensions : array_values(array_diff($extensions, ['pdf']));
    }

    /**
     * Give a document of a table to the AI: the request of the send log, completed (its values kept
     * encrypted until the person takes them), failed, or processing (a provider that answers later).
     *
     * @throws \InvalidArgumentException a file that cannot be read, or a table without columns to read
     */
    public static function submit(CustomTable $table, string $contents, string $filename): AiFeatureRequest
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mediaType = AiVision::mediaType($extension);
        if (is_null($mediaType) || !static::supports($filename, strlen($contents))) {
            throw new \InvalidArgumentException('The file cannot be read by the AI-OCR.');
        }
        AiMasking::takeTotal();
        $fields = static::fields($table);
        $masked = AiMasking::takeTotal();
        if (count($fields) === 0) {
            throw new \InvalidArgumentException('The table has no columns the AI-OCR can read.');
        }
        $text = ByoAiOcrPrompt::text($fields);
        $request = AiProviders::request(ByoAiOcrPrompt::system(), $text, [], ByoAiOcrPrompt::schema($fields), [
            'model' => static::model(),
            'fallbacks' => static::fallbacks(static::model()),
            'max_tool_calls' => 0,
        ]);
        // the document: its bytes and their media type only (never the name of the file)
        $request->attachments = [['media_type' => $mediaType, 'data' => base64_encode($contents)]];
        return AiFeatureCall::start(static::LOG_FEATURE, $request, [
            'target' => strval($table->table_name),
            'bytes' => strlen($contents) + strlen($text),
            'masked' => $masked,
        ], fn (AiResponse $response) => static::keep($response));
    }

    /**
     * Ask again for a request still processing (a provider that answers later).
     */
    public static function check(AiFeatureRequest $row): AiFeatureRequest
    {
        return AiFeatureCall::check($row, fn (AiResponse $response) => static::keep($response));
    }

    /**
     * What is kept of an answer: the values by column name.
     *
     * @return array<string, mixed>
     */
    protected static function keep(AiResponse $response): array
    {
        return is_array($response->data) ? $response->data : [];
    }

    /**
     * The fallback models of the settings that read documents too and that the guard allows.
     *
     * @return array<int, string>
     */
    protected static function fallbacks(string $model): array
    {
        $selectable = AiVision::selectableModels();
        return array_values(array_filter(
            AiProviders::fallbackModelsOf(config('exment.ai_agent.fallbacks', ''), $model),
            fn ($fallback) => in_array($fallback, $selectable, true)
        ));
    }

    /**
     * The values read, given once (then forgotten), by column name, as the fields of the form take
     * them: a choice by its value (from its text, or from its text as it was masked when it was
     * sent), a date as Y-m-d, a date and time as Y-m-d H:i:s, a time as H:i:s, a number without its
     * separators. What cannot be read so is left for the person. Only the columns read now.
     *
     * @return array<string, string>
     */
    public static function take(AiFeatureRequest $row, CustomTable $table): array
    {
        $columns = [];
        foreach (static::columns($table) as $column) {
            $columns[strval($column->column_name)] = $column;
        }
        $values = ByoAiOcrPrompt::values(AiFeatureCall::take($row), array_map('strval', array_keys($columns)));
        foreach ($values as $name => $value) {
            $column = $columns[$name] ?? null;
            $value = is_null($column) ? null : static::normalize($column, $value);
            if (is_null($value)) {
                unset($values[$name]);
                continue;
            }
            $values[$name] = $value;
        }
        return $values;
    }

    /**
     * A value read as the field of its column takes it; null: left for the person.
     */
    public static function normalize(CustomColumn $column, string $value): ?string
    {
        switch ($column->column_type) {
            case ColumnType::SELECT:
            case ColumnType::SELECT_VALTEXT:
                return static::choice($column, $value);
            case ColumnType::DATE:
                $parts = static::dateParts($value);
                return is_null($parts) ? null : $parts['date'];
            case ColumnType::DATETIME:
                $parts = static::dateParts($value);
                return is_null($parts) ? null : $parts['date'] . ' ' . ($parts['time'] ?? '00:00:00');
            case ColumnType::TIME:
                return static::timeOf($value);
            case ColumnType::INTEGER:
            case ColumnType::DECIMAL:
            case ColumnType::CURRENCY:
                return static::number($value, $column->column_type === ColumnType::INTEGER);
        }
        return $value;
    }

    /**
     * The value of a choice: from its value, its text, or its text as it was sent (masked). A masked
     * text two choices share is not taken.
     */
    protected static function choice(CustomColumn $column, string $value): ?string
    {
        $options = $column->createSelectOptions();
        $key = array_search($value, $options, true);
        if ($key !== false) {
            return strval($key);
        }
        if (array_key_exists($value, $options)) {
            return $value;
        }
        // the choices were sent masked (AiMasking): the AI answers with the masked text
        $masked = [];
        foreach ($options as $optionKey => $label) {
            if (!is_string($label) || $label === '') {
                continue;
            }
            $text = AiMasking::mask($label);
            if ($text === $label) {
                continue;
            }
            $masked[$text][] = strval($optionKey);
        }
        // only counting the masks of what is sent
        AiMasking::takeTotal();
        AiMasking::takeCounts();
        $keys = $masked[$value] ?? [];
        return count($keys) === 1 ? $keys[0] : null;
    }

    /**
     * A date (and its time) in the forms a document has: 2027-04-05, 2027/4/5, 2027.4.5,
     * 2027年4月5日, with a time 9:30, 09:30:15 or 9時30分 (half or full width).
     *
     * @return array{date: string, time: string|null}|null
     */
    protected static function dateParts(string $value): ?array
    {
        $era = null;
        $text = static::westernYear(trim(mb_convert_kana($value, 'as')), $era);
        if (preg_match('/\A(\d{4})\s*[\-\/\.年]\s*(\d{1,2})\s*[\-\/\.月]\s*(\d{1,2})\s*日?(?:\s*\([^)]*\))?(?:(?:[\sT]+|(?=午))(.+))?\z/u', $text, $match) !== 1) {
            return null;
        }
        if (!checkdate(intval($match[2]), intval($match[3]), intval($match[1]))) {
            return null;
        }
        $date = sprintf('%04d-%02d-%02d', intval($match[1]), intval($match[2]), intval($match[3]));
        // a date of an era must be within it (R1.4.1, H32.1.1, S64.1.8 are not dates)
        if (!is_null($era) && ($date < static::ERAS[$era][1] || (!is_null(static::ERAS[$era][2]) && $date > static::ERAS[$era][2]))) {
            return null;
        }
        $time = null;
        if (isset($match[4]) && trim($match[4]) !== '') {
            $time = static::timeOf($match[4]);
            if (is_null($time)) {
                return null;
            }
        }
        return ['date' => $date, 'time' => $time];
    }

    /**
     * The Japanese eras: name => [its letter, its first day, its last day (null: the current one)].
     */
    public const ERAS = [
        '明治' => ['M', '1868-10-23', '1912-07-29'],
        '大正' => ['T', '1912-07-30', '1926-12-24'],
        '昭和' => ['S', '1926-12-25', '1989-01-07'],
        '平成' => ['H', '1989-01-08', '2019-04-30'],
        '令和' => ['R', '2019-05-01', null],
    ];

    /**
     * The year of a Japanese era as the western year: 令和7年 → 2025年, 平成元年 → 1989年, and the
     * letters R7.11.3 → 2025.11.3 (M, T, S, H, R; Meiji to Reiwa). Other text as it is; a year
     * without its era (7年11月3日) is not guessed (left for the person).
     *
     * @param string|null $era set to the name of the era read (null: none)
     * @param-out string|null $era
     */
    protected static function westernYear(string $text, ?string &$era = null): string
    {
        $era = null;
        $names = [];
        foreach (static::ERAS as $name => $item) {
            $names[$item[0]] = $name;
        }
        $convert = function (string $name, string $year) use (&$era): string {
            $era = $name;
            $first = intval(substr(static::ERAS[$name][1], 0, 4));
            return strval($first + ($year === '元' ? 1 : intval($year)) - 1);
        };
        $text = strval(preg_replace_callback('/\A(明治|大正|昭和|平成|令和)\s*(元|\d{1,2})\s*年/u', function ($match) use ($convert) {
            return $convert($match[1], $match[2]) . '年';
        }, $text, -1, $count));
        if ($count > 0) {
            return $text;
        }
        return strval(preg_replace_callback('/\A([MTSHRmtshr])\s*(元|\d{1,2})\s*([\.\-\/年])/u', function ($match) use ($convert, $names) {
            return $convert($names[strtoupper($match[1])], $match[2]) . $match[3];
        }, $text));
    }

    /**
     * A time as H:i:s: 9:30, 09:30:15, 9時30分(15秒), with AM/PM or 午前/午後; null: not a time.
     */
    protected static function timeOf(string $value): ?string
    {
        $text = trim(mb_convert_kana($value, 'as'));
        $pm = null;
        if (preg_match('/\A(午前|午後)\s*(.+)\z/u', $text, $match) === 1) {
            $pm = $match[1] === '午後';
            $text = $match[2];
        } elseif (preg_match('/\A(.+?)\s*([AaPp])\.?[Mm]\.?\z/u', $text, $match) === 1) {
            $pm = strtolower($match[2]) === 'p';
            $text = $match[1];
        }
        if (preg_match('/\A(\d{1,2})\s*(?::|時)\s*(\d{1,2})\s*分?\s*(?:(?::)?\s*(\d{1,2})\s*秒?)?(?:\.\d+)?(?:Z|[+\-]\d{2}:?\d{2})?\z/u', $text, $match) !== 1) {
            return null;
        }
        $hour = intval($match[1]);
        $minute = intval($match[2]);
        $second = intval($match[3] ?? 0);
        if (!is_null($pm)) {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = ($hour % 12) + ($pm ? 12 : 0);
        }
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    }

    /**
     * A number without its separators and its currency (1,234円 → 1234); null: not a number.
     */
    protected static function number(string $value, bool $integer): ?string
    {
        $text = mb_convert_kana($value, 'as');
        $text = str_replace([',', ' ', '¥', '￥', '$', '円', '€'], '', $text);
        $pattern = $integer ? '/\A-?\d+(?:\.0+)?\z/' : '/\A-?\d+(?:\.\d+)?\z/';
        if (preg_match($pattern, $text) !== 1) {
            return null;
        }
        return $integer ? strval(preg_replace('/\.0+\z/', '', $text)) : $text;
    }
}
