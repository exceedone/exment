<?php

namespace Exceedone\Exment\Services\AiService;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiMasking;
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
        return AiServiceFeatures::usesService(AiServiceFeatures::OCR)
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
     * Whether a file can be read (its extension and its size).
     */
    public static function supports(string $filename, int $size): bool
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($extension, OcrMarketShape::EXTENSIONS, true) && $size > 0 && $size <= OcrMarketShape::MAX_BYTES;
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
        if (!static::supports($filename, strlen($contents))) {
            throw new \InvalidArgumentException('The file cannot be read by the AI-OCR.');
        }
        if (!AiServiceFeatures::usesService(AiServiceFeatures::OCR)) {
            throw new AiServiceException(AiServiceException::DISABLED);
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
        $row->save();
        return $row;
    }

    /**
     * The values read, by column name, as the fields of the form take them (the value of a choice
     * "value,text" from its text). Only the columns read now.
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
            if (is_null($column)) {
                continue;
            }
            if (!in_array($column->column_type, [ColumnType::SELECT, ColumnType::SELECT_VALTEXT], true)) {
                continue;
            }
            $options = $column->createSelectOptions();
            $key = array_search($value, $options, true);
            if ($key !== false) {
                $values[$name] = strval($key);
            } elseif (!array_key_exists($value, $options)) {
                // not one of the choices: left for the person
                unset($values[$name]);
            }
        }
        return $values;
    }
}
