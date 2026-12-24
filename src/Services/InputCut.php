<?php

namespace Exceedone\Exment\Services;

use Illuminate\Http\Request;

/**
 * A form that arrived cut. PHP reads at most max_input_vars fields of a request and drops the others
 * without an error: rows, permissions or settings at the end of a large form were lost, and the rest was
 * saved. Such a request is refused as a whole (Middleware\RefuseCutInput), before anything is written.
 *
 * The same for the files after max_file_uploads: they are dropped alone, every field arrives.
 *
 * It is found by the number of fields sent, and in the form of the data by its last field: the form says
 * at its beginning (BEGIN) that it has one (END). A request without BEGIN (the API, another form) is
 * judged by the number only.
 */
class InputCut
{
    public const BEGIN = '_exment_form';
    public const END = '_exment_end';

    /** What was dropped (cause()). */
    public const FIELDS = 'fields';
    public const FILES = 'files';

    /** What the manual recommends for max_input_vars. The requirements page warns below 3000 only (SystemRequire\MaxInputVars). */
    public const RECOMMENDED = 10000;

    /** What the user is told to ask for at least (max_file_uploads, 20 by default). */
    public const RECOMMENDED_FILES = 50;

    /**
     * For the tests: another limit than the one of PHP.
     *
     * @var int|null
     */
    public static $limit = null;

    /**
     * How many fields one request may have (max_input_vars). 0: not known.
     */
    public static function limit(): int
    {
        return max(0, static::$limit ?? intval(ini_get('max_input_vars')));
    }

    /**
     * How many parts (fields and files) a multipart request may have.
     */
    public static function partsLimit(): int
    {
        $parts = intval(ini_get('max_multipart_body_parts') ?: -1);
        return $parts >= 0 ? $parts : static::limit() + max(0, intval(ini_get('max_file_uploads')));
    }

    /**
     * How many files one request may have (max_file_uploads). 0: not known.
     */
    public static function filesLimit(): int
    {
        return max(0, intval(ini_get('max_file_uploads')));
    }

    /**
     * How many bytes one request may have (post_max_size). 0: no limit.
     */
    public static function sizeLimit(): int
    {
        $value = trim(strval(ini_get('post_max_size')));
        $unit = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($value, -1))] ?? 1;
        return max(0, intval($value) * $unit);
    }

    /**
     * Whether PHP dropped a part of the form that was sent.
     */
    public static function isCut(Request $request): bool
    {
        return !is_null(static::cause($request));
    }

    /**
     * What PHP dropped of the form that was sent: FIELDS, FILES, or null (nothing).
     */
    public static function cause(Request $request): ?string
    {
        if (in_array($request->getRealMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }
        $type = strtolower(strval($request->headers->get('CONTENT_TYPE')));
        $urlencoded = strpos($type, 'application/x-www-form-urlencoded') === 0;
        if (!$urlencoded && strpos($type, 'multipart/form-data') !== 0) {
            return null;
        }
        // PHP keeps no copy of a multipart request, but it leaves a warning. First: without some of its
        // files, a form has all its fields, also the last one
        if (!$urlencoded && !is_null($cause = static::warning()) && !($cause === static::FILES && static::haveAllFilesArrived($request))) {
            return $cause;
        }

        $input = $request->request->all();
        if (array_key_exists(static::BEGIN, $input)) {
            if (!array_key_exists(static::END, $input)) {
                return static::FIELDS;
            }
            // the last one arrived (form_limit.js puts it at the end), so no field was dropped
            if (array_key_last($input) === static::END) {
                return null;
            }
        }

        $limit = static::limit();
        if ($limit <= 0) {
            return null;
        }
        // as it was sent: whether anything comes after the last field PHP takes
        if ($urlencoded) {
            return static::hasMoreThan($request->getContent(), $limit) ? static::FIELDS : null;
        }
        // as many as PHP reads: it was cut, or is just as large as it may be
        $count = 0;
        array_walk_recursive($input, function () use (&$count) {
            $count++;
        });
        return $count >= $limit ? static::FIELDS : null;
    }

    /**
     * What the user is told: nothing was saved, and what to do.
     */
    public static function message(Request $request, string $cause = self::FIELDS): string
    {
        if ($cause === static::FILES) {
            $limit = static::filesLimit();
            return exmtrans('error.input_files_cut', ['max' => $limit, 'recommend' => static::recommendFiles($limit + 1)]);
        }
        $limit = static::limit();
        return exmtrans('error.input_cut', ['max' => $limit, 'recommend' => static::recommend(max(static::sentFields($request), $limit + 1))]);
    }

    /**
     * The same for a request larger than post_max_size, of which nothing arrived.
     */
    public static function messageTooLarge(Request $request): string
    {
        $megabytes = function (int $bytes): string {
            return strval(ceil($bytes / 104857.6) / 10);
        };
        return exmtrans('error.input_too_large', ['size' => $megabytes(intval($request->server('CONTENT_LENGTH'))), 'max' => $megabytes(static::sizeLimit())]);
    }

    /**
     * The value for max_input_vars that is enough for this number of fields, with some room.
     */
    public static function recommend(int $fields): int
    {
        return max(static::RECOMMENDED, intval(ceil($fields * 1.2 / 1000)) * 1000);
    }

    /**
     * The value for max_file_uploads that is enough for this number of files, with some room.
     */
    public static function recommendFiles(int $files): int
    {
        return max(static::RECOMMENDED_FILES, intval(ceil($files * 1.2 / 10)) * 10);
    }

    /**
     * What can be given back to the form: without the row PHP cut in the middle.
     *
     * @param array<int|string, mixed> $input
     * @return array<int|string, mixed>
     */
    public static function inputToKeep(array $input): array
    {
        unset($input[static::BEGIN], $input[static::END]);
        foreach ($input as $key => $rows) {
            if (!is_array($rows) || count($rows) === 0) {
                continue;
            }
            $last = array_key_last($rows);
            $first = reset($rows);
            $isRows = is_array($first) && is_array($rows[$last]) && (array_key_exists('_remove_', $first) || (count($rows) === 1 && array_key_exists('value', $first)));
            if ($isRows && !array_key_exists('_remove_', $rows[$last])) {
                unset($input[$key][$last]);
            }
        }
        return $input;
    }

    /**
     * The page of the form the request came from (with PJAX the address before it is another one), or
     * null: not the form of the data (also its preview).
     */
    public static function formUrl(Request $request): ?string
    {
        if (!array_key_exists(static::BEGIN, $request->request->all())) {
            return null;
        }
        $url = $request->url();
        if (!preg_match('#/data/[^/]+(/\d+)?$#', $url, $matches)) {
            return null;
        }
        $url .= isset($matches[1]) ? '/edit' : '/create';
        return $request->getQueryString() ? $url . '?' . $request->getQueryString() : $url;
    }

    /**
     * The limits of the server and what the user is told, so that the page can stop a form before it sends
     * too much (form_limit.js). The page puts its numbers in (:count, :max, :recommend, :size, :name).
     *
     * @return array<string, mixed>
     */
    public static function scriptConfig(): array
    {
        $names = ['count' => ':count', 'max' => ':max', 'recommend' => ':recommend', 'size' => ':size'];
        return [
            'vars' => static::limit(),
            'parts' => static::partsLimit(),
            'size' => static::sizeLimit(),
            'files' => static::filesLimit(),
            'recommended' => static::RECOMMENDED,
            'recommendedFiles' => static::RECOMMENDED_FILES,
            'textVars' => exmtrans('error.input_too_many', $names),
            'textFiles' => exmtrans('error.input_too_many_files', $names),
            'textLarge' => exmtrans('error.input_file_too_large', ['name' => ':name', 'max' => ':max']),
            'textGone' => exmtrans('error.input_file_gone', ['name' => ':name']),
            'textNoAnswer' => exmtrans('error.no_answer_of_save'),
            'textMaintenance' => exmtrans('error.maintenance_of_save'),
            'textSize' => exmtrans('error.input_too_large', $names),
            'help' => \Exment::isPublicFormEndpoint() ? null : getManualUrl('additional_php_ini'),
            'helpText' => exmtrans('common.manual'),
        ];
    }

    /**
     * The first field of the form of the data. A public form has the limits with it (the other pages:
     * Middleware\Bootstrap).
     */
    public static function beginHtml(): string
    {
        $limits = \Exment::isPublicFormEndpoint() ? ' data-form-limit="' . e(strval(json_encode(static::scriptConfig()))) . '"' : '';
        return '<input type="hidden" name="' . static::BEGIN . '" value="1"' . $limits . '>';
    }

    /**
     * Whether as many files arrived as the page said it sends (the last field, form_limit.js). PHP warns
     * already when an input without a file follows the last file it takes: nothing is missing then. False
     * when the page did not say it: the warning counts.
     */
    protected static function haveAllFilesArrived(Request $request): bool
    {
        $end = $request->request->all()[static::END] ?? null;
        if (!is_string($end) || !preg_match('/^files:(\d+)$/', $end, $matches)) {
            return false;
        }
        // an input without a file is null here; a file with an error (too large ...) is one that arrived
        $files = $request->files->all();
        $arrived = 0;
        array_walk_recursive($files, function ($file) use (&$arrived) {
            $arrived += is_null($file) ? 0 : 1;
        });
        return $arrived >= intval($matches[1]);
    }

    /**
     * What PHP says that it dropped of this request (the warning of its start, kept for error_get_last()
     * also when it is not shown). A name sent twice counts once in what arrived, so the number alone does
     * not tell it, and nothing else tells that files are missing.
     */
    protected static function warning(): ?string
    {
        $error = error_get_last();
        $message = is_array($error) ? strval($error['message']) : '';
        $cause = null;
        if (preg_match('/Input variables exceeded|Multipart body parts limit exceeded/', $message)) {
            $cause = static::FIELDS;
        } elseif (strpos($message, 'Maximum number of allowable file uploads') !== false) {
            $cause = static::FILES;
        }
        if (!is_null($cause)) {
            // for this request only, also when one process runs many
            error_clear_last();
        }
        return $cause;
    }

    /**
     * Whether a form sent as urlencoded has something after this number of parts. PHP counts the empty
     * parts too ("a=1&&b=2" has three), so with empty ones in between it drops fields although there are
     * fewer than the limit; empty ones at the end are no loss.
     */
    protected static function hasMoreThan(string $body, int $limit): bool
    {
        $position = -1;
        for ($i = 0; $i < $limit; $i++) {
            $position = strpos($body, '&', $position + 1);
            if ($position === false) {
                return false;
            }
        }
        return trim(substr($body, $position + 1), '&') !== '';
    }

    /**
     * How many fields were sent: exact for a form without files, else 0.
     */
    protected static function sentFields(Request $request): int
    {
        $type = strtolower(strval($request->headers->get('CONTENT_TYPE')));
        if (strpos($type, 'application/x-www-form-urlencoded') !== 0) {
            return 0;
        }
        $body = $request->getContent();
        return $body === '' ? 0 : substr_count($body, '&') + 1;
    }
}
