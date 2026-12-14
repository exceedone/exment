<?php

namespace Exceedone\Exment\Services\AiService\Ocr;

/**
 * The shape of the AI-OCR of exments.com (ISS03119, stage 2): what is sent and what comes back. Only
 * this class knows it, so a change of the market changes only this class.
 *
 * As the market has it now (exment-market, ISS03120: OcrController::extractFieldsWithBoundingBox,
 * OcrExtractionService, OcrCallbackPayloadBuilder; the PRs #61 and #62 are not merged yet, so the
 * shape may still change):
 *
 * - POST {host}/api/ocr/parse-bbox, multipart: "file" (jpg, jpeg, png, pdf, tif, tiff, bmp, webp;
 *   20 MB at most), "fields" (JSON: [{column_name, value_type, keywords[], default_value, options[]?}]),
 *   "request_id" (a UUID made by the site), "session_id" (optional, a UUID)
 * - answer 202: {request_id, session_id, action_type: "ocr_parse", status: "accepted"}
 * - the result (GET /api/ai/requests/{id}, or the callback): output_data
 *   {column_name: {value: string, value_type}} (the default_value when the AI found nothing)
 */
class OcrMarketShape
{
    public const PATH = 'ocr/parse-bbox';

    /** What the market reads (it refuses GIF). */
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'pdf', 'tif', 'tiff', 'bmp', 'webp'];

    /** The largest file the market takes. */
    public const MAX_BYTES = 20 * 1024 * 1024;

    /**
     * One field to read.
     *
     * @param array<int, string> $keywords the words the document may name it with
     * @param array<int, string>|null $options the choices of a select column (the AI picks one)
     * @return array<string, mixed>
     */
    public static function field(string $columnName, string $valueType, array $keywords, ?array $options = null): array
    {
        $field = [
            'column_name' => $columnName,
            'value_type' => $valueType,
            'keywords' => array_values($keywords),
            'default_value' => null,
        ];
        if (!is_null($options) && count($options) > 0) {
            $field['options'] = array_values($options);
        }
        return $field;
    }

    /**
     * The parts of the request (not the file).
     *
     * @param array<int, array<string, mixed>> $fields
     * @return array<string, string>
     */
    public static function body(string $requestId, array $fields): array
    {
        return [
            'request_id' => $requestId,
            'fields' => strval(json_encode(array_values($fields), JSON_UNESCAPED_UNICODE)),
        ];
    }

    /**
     * The file part: its name is not the name of the file of the user (only its extension is sent).
     *
     * @return array{name: string, contents: string, filename: string}
     */
    public static function file(string $contents, string $extension): array
    {
        return ['name' => 'file', 'contents' => $contents, 'filename' => 'document.' . strtolower($extension)];
    }

    /**
     * The values read, by column name, from the output_data of the result (what is not a field asked
     * is left out; an empty value too).
     *
     * @param mixed $output
     * @param array<int, string> $columnNames the fields asked
     * @return array<string, string>
     */
    public static function values($output, array $columnNames): array
    {
        if (!is_array($output)) {
            return [];
        }
        $values = [];
        foreach ($columnNames as $name) {
            $item = $output[$name] ?? null;
            $value = is_array($item) ? ($item['value'] ?? null) : $item;
            if (!is_scalar($value)) {
                continue;
            }
            $value = trim(strval($value));
            if ($value === '') {
                continue;
            }
            $values[$name] = mb_substr($value, 0, 2000);
        }
        return $values;
    }
}
