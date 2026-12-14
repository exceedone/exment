<?php

namespace Exceedone\Exment\Services\AiService;

use Carbon\Carbon;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\AiService\Ocr\OcrByoShape;
use Exceedone\Exment\Services\AiService\Ocr\OcrMarketShape;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Illuminate\Support\Str;

/**
 * AI-OCR with the AI of exments.com (ISS03119, stage 2): on the form of a new row, a person gives a
 * document (an image or a PDF); the AI of exments.com reads it and the values it found fill the
 * fields of the form. Nothing is saved by itself: the person checks the values and saves.
 *
 * - only when the connection is on and AI-OCR is set to the AI of exments.com (AiServiceFeatures),
 *   for a table not "Hidden from AI", and a person who may add rows to it
 * - the columns read: text, numbers, dates, URL, email and select columns (of one value), not "Not
 *   given to AI" and not encrypted
 * - sent: the document, the names of the columns (masked, AiMasking) and the choices of the select
 *   columns (masked); not the name of the file (only its extension). The document itself is sent as
 *   it is (an image cannot be masked): the consent of the feature says so.
 * - kept (the send log): the date, the person, the table, the size and how many were masked; never
 *   the document. The values read are given once to the person who asked, then forgotten.
 *
 * The shape of the request and of the result is in Ocr\OcrMarketShape only.
 *
 * With BYO AI (stage 2b: AiServiceFeatures::usesByo, the AI of the site's own key): the same fields
 * (masked the same way), the document read at once by a model that reads images (Ai\AiVision; the
 * name of the file not sent), the answer kept as the output_data of the market (Ocr\OcrByoShape) in
 * the same send log (via "byo"), so the values fill the form the same way. Also counted in the data
 * given to AI of BYO AI (AiSent), and stopped by its daily limit of the site.
 */
class AiServiceOcr
{
    public const ACTION_TYPE = AiServiceFeatures::OCR;

    /** The column types read. */
    public const COLUMN_TYPES = [
        ColumnType::TEXT, ColumnType::TEXTAREA, ColumnType::URL, ColumnType::EMAIL,
        ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY,
        ColumnType::DATE, ColumnType::DATETIME, ColumnType::TIME,
        ColumnType::SELECT, ColumnType::SELECT_VALTEXT,
    ];

    /**
     * Whether the AI-OCR of exments.com is there for a table (the person: the controller checks it).
     */
    public static function available(CustomTable $table): bool
    {
        return !is_null(AiServiceFeatures::via(AiServiceFeatures::OCR))
            && !AiDataFilter::tableHidden($table)
            && count(static::columns($table)) > 0;
    }

    /**
     * The columns of a table the AI reads.
     *
     * @return array<int, CustomColumn>
     */
    public static function columns(CustomTable $table): array
    {
        $columns = [];
        foreach (AiDataFilter::columns($table) as $column) {
            // one value a field: not the columns of several values
            if (!in_array($column->column_type, static::COLUMN_TYPES, true) || EncryptedColumns::isEncrypted($column)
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
            $fields[] = OcrMarketShape::field(strval($column->column_name), strval($column->column_type), $keywords, $options);
        }
        return $fields;
    }

    /**
     * Whether a file can be read (its extension and its size), by the AI used now (or the AI given).
     */
    public static function supports(string $filename, int $size, ?string $via = null): bool
    {
        $via = $via ?? AiServiceFeatures::via(AiServiceFeatures::OCR);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($extension, static::extensions($via), true) || $size <= 0) {
            return false;
        }
        return $size <= ($via === AiServiceFeatures::BYO ? AiVision::maxBytes($extension) : OcrMarketShape::MAX_BYTES);
    }

    /**
     * The extensions read by an AI (service or byo).
     *
     * @return array<int, string>
     */
    public static function extensions(?string $via): array
    {
        return $via === AiServiceFeatures::BYO ? array_keys(AiVision::MEDIA_TYPES) : OcrMarketShape::EXTENSIONS;
    }

    /**
     * Send a document to the AI of exments.com for a table: the request waits for its result
     * (AiServiceRequests: the polling).
     *
     * @throws AiServiceException
     * @throws \InvalidArgumentException a file that cannot be read, or a table without columns to read
     */
    public static function submit(CustomTable $table, string $contents, string $filename): AiServiceRequest
    {
        $via = AiServiceFeatures::via(AiServiceFeatures::OCR);
        if (is_null($via)) {
            throw new AiServiceException(AiServiceException::DISABLED);
        }
        if (!static::supports($filename, strlen($contents), $via)) {
            throw new \InvalidArgumentException('The file cannot be read by the AI-OCR.');
        }
        if ($via === AiServiceFeatures::BYO) {
            return static::submitByo($table, $contents, $filename);
        }
        AiMasking::takeTotal();
        $fields = static::fields($table);
        $masked = AiMasking::takeTotal();
        if (count($fields) === 0) {
            throw new \InvalidArgumentException('The table has no columns the AI-OCR can read.');
        }
        $body = OcrMarketShape::body((string)Str::uuid(), $fields);
        $file = OcrMarketShape::file($contents, pathinfo($filename, PATHINFO_EXTENSION));
        $row = AiServiceRequests::submit(static::ACTION_TYPE, OcrMarketShape::PATH, $body, [], null, [$file]);
        $row->target = mb_substr(strval($table->table_name), 0, 100);
        $row->bytes_sent = strlen($contents) + strlen($body['fields']);
        $row->masked = $masked;
        if (static::hasVia()) {
            $row->via = AiServiceRequest::VIA_SERVICE;
        }
        $row->save();
        return $row;
    }

    /**
     * Read a document with the AI of the site's own key (BYO AI, stage 2b), now: the request is kept
     * in the send log, completed (its values kept encrypted until the person takes them) or failed.
     *
     * @throws AiProviderException the AI could not read it (kept in the send log as failed)
     * @throws \InvalidArgumentException a table without columns to read
     */
    protected static function submitByo(CustomTable $table, string $contents, string $filename): AiServiceRequest
    {
        $userId = intval(\Exment::getUserId());
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mediaType = AiVision::mediaType($extension);
        $model = AiServiceFeatures::byoOcrModel();
        if (is_null($mediaType)) {
            throw new \InvalidArgumentException('The file cannot be read by the AI-OCR.');
        }
        AiMasking::takeTotal();
        $fields = static::fields($table);
        $masked = AiMasking::takeTotal();
        if (count($fields) === 0) {
            throw new \InvalidArgumentException('The table has no columns the AI-OCR can read.');
        }
        $system = OcrByoShape::system();
        $text = OcrByoShape::text($fields);
        $bytes = strlen($contents) + strlen($text);

        $now = Carbon::now();
        $row = new AiServiceRequest();
        $row->fill([
            'request_id' => (string)Str::uuid(),
            'action_type' => static::ACTION_TYPE,
            'status' => AiServiceRequest::PROCESSING,
            'attempts' => 0,
            'expires_at' => $now->copy()->addMinutes(AiServiceRequests::PENDING_MINUTES),
            'created_user_id' => $userId,
            'target' => mb_substr(strval($table->table_name), 0, 100),
            'bytes_sent' => $bytes,
            'masked' => $masked,
        ]);
        if (static::hasVia()) {
            $row->via = AiServiceRequest::VIA_BYO;
        }

        // the daily limit of the data given to AI (the guard of BYO AI): nothing sent
        $limit = AiGuard::limitReached(null, $userId);
        if (!is_null($limit)) {
            $row->bytes_sent = 0;
            static::failByo($row, new AiProviderException('daily_limit', $limit));
        }
        $row->save();

        try {
            $result = AiVision::read($model, $system, $contents, $mediaType, $text, OcrByoShape::schema($fields));
        } catch (AiProviderException $e) {
            AiSent::flush(AiSent::CHANNEL_SERVER, $userId, AiVision::provider() . ' ' . $model . ' ocr', $bytes);
            static::failByo($row, $e);
        }
        $row->setOutput(OcrByoShape::output($result['data'], $fields));
        $row->usage = strval(json_encode([
            'provider' => AiVision::provider(),
            'model' => $result['model'],
            'input_tokens' => $result['usage']->totalInputTokens(),
            'output_tokens' => $result['usage']->outputTokens,
        ]));
        $row->status = AiServiceRequest::COMPLETED;
        $row->finished_at = Carbon::now();
        $row->save();
        AiSent::flush(AiSent::CHANNEL_SERVER, $userId, AiVision::provider() . ' ' . $model . ' ocr', $bytes, [
            'input' => $result['usage']->totalInputTokens(),
            'output' => $result['usage']->outputTokens,
        ]);
        return $row;
    }

    /**
     * Keep a reading of BYO AI as failed (the reason, never the document), and throw.
     *
     * @return never
     * @throws AiProviderException
     */
    protected static function failByo(AiServiceRequest $row, AiProviderException $e)
    {
        $row->status = AiServiceRequest::FAILED;
        $row->error_code = mb_substr('byo_' . $e->reason, 0, 50);
        $row->error_message = mb_substr($e->getMessage(), 0, AiServiceRequest::ERROR_LENGTH);
        $row->finished_at = Carbon::now();
        $row->save();
        throw $e;
    }

    /** @var bool|null whether the column "via" is there (asked once a process) */
    protected static ?bool $hasVia = null;

    protected static function hasVia(): bool
    {
        try {
            return static::$hasVia ??= \Illuminate\Support\Facades\Schema::hasColumn('ai_service_requests', 'via');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The values read, by column name, as the fields of the form take them: a choice by its value
     * (from its text, or from its text as it was masked when it was sent), a date as Y-m-d, a date
     * and time as Y-m-d H:i:s, a time as H:i:s, a number without its separators. What cannot be
     * read so is left for the person. Only the columns read now.
     *
     * @return array<string, string>
     */
    public static function values(AiServiceRequest $row, CustomTable $table): array
    {
        $columns = [];
        foreach (static::columns($table) as $column) {
            $columns[strval($column->column_name)] = $column;
        }
        $values = OcrMarketShape::values($row->output(), array_map('strval', array_keys($columns)));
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

    /**
     * The text of a failure for the person (the code of the contract, a reason of the OCR of the
     * market, or "could not read" with its code).
     */
    public static function failureText(string $code): string
    {
        if (in_array($code, AiServiceException::CODES, true)) {
            return AiServiceException::textOf($code);
        }
        $reason = OcrMarketShape::failureReason($code) ?? 'failed';
        return strval(exmtrans('ai_service.ocr.failures.' . $reason, ['code' => strval(preg_replace('/[^a-z0-9_]/', '', $code))]));
    }
}
