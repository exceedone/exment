<?php

namespace Exceedone\Exment\Services\Automation;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;

/**
 * The values of an automation, written as the body of a notification is:
 * - ${value:column}: the value of the record of the trigger
 * - ${id}: the id of that record
 * - ${prev:key}: what the previous action gave (id, table, status)
 * - ${action.N:key}: what the action N (from 1) gave
 *
 * The result is plain text: nothing in it is run or read again as a template (a value holding
 * "${...}" stays as it is). A placeholder that is not known is left empty.
 *
 * Secrets never leave Exment through an automation: for an action that sends outside (a webhook),
 * the value of an encrypted column is left out (empty) and counted in $left.
 */
class Template
{
    public const PATTERN = '/\$\{(value|prev|action\.([1-9][0-9]?)|id)(?::([A-Za-z_][A-Za-z0-9_-]{0,99}))?\}/';

    /**
     * @param array<int, string> $left the placeholders left out because they are secret
     */
    public static function render(string $template, RunContext $context, bool $outside, array &$left = []): string
    {
        return strval(preg_replace_callback(static::PATTERN, function ($m) use ($context, $outside, &$left) {
            $kind = $m[1];
            $key = $m[3] ?? '';
            if ($kind === 'id') {
                return $context->record !== null ? strval($context->record->id) : '';
            }
            if ($kind === 'value') {
                if ($key === '' || $context->record === null) {
                    return '';
                }
                if ($outside && static::isSecret($context->record, $key)) {
                    $left[] = $m[0];
                    return '';
                }
                return static::text($context->record->getValue($key));
            }
            $result = $kind === 'prev' ? $context->previous() : $context->result(intval($m[2]));
            if ($result === null || $key === '') {
                return '';
            }
            return static::text($result[$key] ?? null);
        }, $template));
    }

    /**
     * Render each value of a map.
     *
     * @param array<string, mixed> $templates
     * @param array<int, string> $left
     * @return array<string, string>
     */
    public static function renderAll(array $templates, RunContext $context, bool $outside, array &$left = []): array
    {
        $out = [];
        foreach ($templates as $name => $template) {
            $out[strval($name)] = static::render(strval($template ?? ''), $context, $outside, $left);
        }
        return $out;
    }

    /** A column whose value must not be sent outside: an encrypted column. */
    public static function isSecret(CustomValue $record, string $column): bool
    {
        $model = CustomColumn::getEloquent($column, $record->custom_table);
        return isset($model) && EncryptedColumns::isEncrypted($model);
    }

    /** A value as text (a list joined with commas, a record by its id). */
    protected static function text(mixed $value): string
    {
        if ($value instanceof CustomValue) {
            return strval($value->id);
        }
        if ($value instanceof \Illuminate\Support\Collection) {
            $value = $value->all();
        }
        if (is_array($value)) {
            return implode(',', array_map(function ($v) {
                return static::text($v);
            }, $value));
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_object($value) && !method_exists($value, '__toString')) {
            return '';
        }
        return strval($value ?? '');
    }
}
