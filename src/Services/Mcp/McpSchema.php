<?php

namespace Exceedone\Exment\Services\Mcp;

/**
 * The arguments of a tool checked against its inputSchema (the part of JSON Schema the tools use).
 * An argument the schema does not have is refused, not ignored.
 */
class McpSchema
{
    /** The longest text without a maxLength of its own. */
    public const MAX_TEXT = 100000;

    public const MAX_ERRORS = 20;

    /**
     * @param array<string, mixed> $schema
     * @param array<mixed> $args
     * @throws ToolError with what is wrong
     */
    public static function check(array $schema, array $args): void
    {
        $errors = static::errors($schema, $args, '');
        if (count($errors) > 0) {
            throw new ToolError("The arguments have errors:\n" . implode("\n", array_slice($errors, 0, static::MAX_ERRORS)));
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<int, string>
     */
    protected static function errors(array $schema, mixed $value, string $at): array
    {
        $name = $at === '' ? 'arguments' : $at;
        switch ($schema['type'] ?? null) {
            case 'object':
                if (!is_array($value) || (count($value) > 0 && array_is_list($value))) {
                    return ["$name: an object."];
                }
                // an object whose properties are not told is open (the values of a row)
                if (!isset($schema['properties'])) {
                    return [];
                }
                $properties = (array)$schema['properties'];
                $errors = [];
                foreach ((array)($schema['required'] ?? []) as $required) {
                    if (!array_key_exists($required, $value)) {
                        $errors[] = ($at === '' ? '' : $at . '.') . $required . ': required.';
                    }
                }
                foreach ($value as $key => $one) {
                    $path = ($at === '' ? '' : $at . '.') . mb_substr(strval($key), 0, 100);
                    if (!array_key_exists($key, $properties)) {
                        $errors[] = $path . ': no such argument.';
                    } elseif ($one === null && !in_array($key, (array)($schema['required'] ?? []), true)) {
                        continue;
                    } else {
                        $errors = array_merge($errors, static::errors((array)$properties[$key], $one, $path));
                    }
                }
                return $errors;
            case 'array':
                $min = intval($schema['minItems'] ?? 0);
                $max = intval($schema['maxItems'] ?? 1000);
                if (!is_array($value) || !array_is_list($value) || count($value) < $min || count($value) > $max) {
                    return ["$name: a list of $min to $max items."];
                }
                $errors = [];
                foreach (isset($schema['items']) ? $value : [] as $i => $one) {
                    $errors = array_merge($errors, static::errors((array)$schema['items'], $one, $at . "[$i]"));
                }
                return $errors;
            case 'string':
                $max = intval($schema['maxLength'] ?? static::MAX_TEXT);
                if (!is_string($value) || mb_strlen($value) > $max) {
                    return ["$name: a text of at most $max characters."];
                }
                break;
            case 'integer':
                if (!is_int($value) && !(is_string($value) && preg_match('/\A-?\d{1,18}\z/', $value) === 1)) {
                    return ["$name: a whole number."];
                }
                break;
            case 'number':
                if (!is_int($value) && !is_float($value)) {
                    return ["$name: a number."];
                }
                break;
            case 'boolean':
                if (!is_bool($value)) {
                    return ["$name: true or false."];
                }
                break;
        }
        if (isset($schema['enum']) && !in_array($value, (array)$schema['enum'], true)) {
            return ["$name: one of " . implode(', ', array_map('strval', (array)$schema['enum'])) . '.'];
        }
        if ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum'])) {
            return ["$name: " . (isset($schema['minimum']) ? 'at least ' . $schema['minimum'] : '') . (isset($schema['minimum'], $schema['maximum']) ? ', ' : '') . (isset($schema['maximum']) ? 'at most ' . $schema['maximum'] : '') . '.'];
        }
        return [];
    }
}
