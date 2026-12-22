<?php

namespace Exceedone\Exment\Services;

use Illuminate\Http\Request;

/**
 * A form that arrived cut. PHP reads at most max_input_vars fields of a request and drops the others
 * without an error: rows, permissions or settings at the end of a large form were lost, and the rest was
 * saved. Such a request is refused as a whole (Middleware\RefuseCutInput), before anything is written.
 *
 * It is found by the number of fields sent, and in the form of the data by its last field: the form says
 * at its beginning (BEGIN) that it has one (END). A request without BEGIN (the API, another form) is
 * judged by the number only.
 */
class InputCut
{
    public const BEGIN = '_exment_form';
    public const END = '_exment_end';

    /** What the manual recommends for max_input_vars at least (SystemRequire\MaxInputVars). */
    public const RECOMMENDED = 3000;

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
        if (in_array($request->getRealMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }
        $type = strtolower(strval($request->headers->get('CONTENT_TYPE')));
        $urlencoded = strpos($type, 'application/x-www-form-urlencoded') === 0;
        if (!$urlencoded && strpos($type, 'multipart/form-data') !== 0) {
            return false;
        }

        $input = $request->request->all();
        if (array_key_exists(static::BEGIN, $input)) {
            if (!array_key_exists(static::END, $input)) {
                return true;
            }
            // the last one arrived (form_limit.js puts it at the end), so nothing was dropped
            if (array_key_last($input) === static::END) {
                return false;
            }
        }

        $limit = static::limit();
        if ($limit <= 0) {
            return false;
        }
        // as it was sent: the exact number
        if ($urlencoded) {
            return static::sentFields($request) > $limit;
        }
        // PHP keeps no copy of a multipart request, but it leaves a warning
        if (static::hasWarning()) {
            return true;
        }
        // as many as PHP reads: it was cut, or is just as large as it may be
        $count = 0;
        array_walk_recursive($input, function () use (&$count) {
            $count++;
        });
        return $count >= $limit;
    }

    /**
     * What the user is told: nothing was saved, and what to do.
     */
    public static function message(Request $request): string
    {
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
     * too much (form_limit.js). The page puts its numbers in (:count, :max, :recommend, :size).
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
            'recommended' => static::RECOMMENDED,
            'textVars' => exmtrans('error.input_too_many', $names),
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
     * Whether PHP says that it dropped a part of this request (the warning of its start, kept for
     * error_get_last() also when it is not shown). A name sent twice counts once in what arrived, so the
     * number alone does not tell it.
     */
    protected static function hasWarning(): bool
    {
        $error = error_get_last();
        if (!is_array($error) || !preg_match('/Input variables exceeded|Multipart body parts limit exceeded/', strval($error['message']))) {
            return false;
        }
        // for this request only, also when one process runs many
        error_clear_last();
        return true;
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
