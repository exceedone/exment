<?php

namespace Exceedone\Exment\Services\Document;

/**
 * Reads a JSON text only to know where its values are: the line of each value (by its path,
 * as "blocks[2].columns[0].value"), and the line of the first error (a syntax error, a key
 * written twice, a nesting too deep). The values themselves come from json_decode().
 *
 * So the errors of a document layout can say "line 12" to the person (or Claude) who wrote it.
 */
class JsonLines
{
    protected string $text;
    protected int $length;
    protected int $position = 0;
    protected int $line = 1;
    protected int $maxDepth;

    /** @var array<string, int> */
    protected array $lines = [];

    /** @var array{code: string, line: int, params: array<string, mixed>}|null */
    protected ?array $error = null;

    protected function __construct(string $text, int $maxDepth)
    {
        $this->text = $text;
        $this->length = strlen($text);
        $this->maxDepth = $maxDepth;
    }

    /**
     * @return array{lines: array<string, int>, error: array{code: string, line: int, params: array<string, mixed>}|null}
     *   lines: the line of each path ('' is the whole); error: json_invalid, duplicate_key or too_deep
     */
    public static function scan(string $text, int $maxDepth = 512): array
    {
        $scanner = new self($text, $maxDepth);
        try {
            $scanner->skipSpace();
            $scanner->value('', 1);
            $scanner->skipSpace();
            if ($scanner->position < $scanner->length) {
                $scanner->fail('json_invalid');
            }
        } catch (\RuntimeException $stop) {
            // stopped at the first error (kept in $scanner->error)
        }
        return ['lines' => $scanner->lines, 'error' => $scanner->error];
    }

    /**
     * The path of a key in an object.
     */
    public static function child(string $path, string $key): string
    {
        return $path === '' ? $key : "{$path}.{$key}";
    }

    /**
     * The path of an item of a list.
     */
    public static function item(string $path, int $index): string
    {
        return "{$path}[{$index}]";
    }

    protected function value(string $path, int $depth): void
    {
        $this->lines[$path] = $this->line;
        $char = $this->peek();
        if ($char === '{' || $char === '[') {
            if ($depth > $this->maxDepth) {
                $this->fail('too_deep', ['max' => $this->maxDepth]);
            }
            $char === '{' ? $this->objectValue($path, $depth) : $this->listValue($path, $depth);
            return;
        }
        if ($char === '"') {
            $this->stringValue();
            return;
        }
        if (preg_match('/\G(?:-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null)/A', $this->text, $matches, 0, $this->position) === 1) {
            $this->position += strlen($matches[0]);
            return;
        }
        $this->fail('json_invalid');
    }

    protected function objectValue(string $path, int $depth): void
    {
        $this->position++; // {
        $this->skipSpace();
        if ($this->peek() === '}') {
            $this->position++;
            return;
        }
        $keys = [];
        while (true) {
            $this->skipSpace();
            if ($this->peek() !== '"') {
                $this->fail('json_invalid');
            }
            $keyLine = $this->line;
            $key = $this->stringValue();
            if (isset($keys[$key])) {
                $this->fail('duplicate_key', ['key' => $key], $keyLine);
            }
            $keys[$key] = true;
            $this->skipSpace();
            if ($this->peek() !== ':') {
                $this->fail('json_invalid');
            }
            $this->position++;
            $this->skipSpace();
            $this->value(static::child($path, $key), $depth + 1);
            $this->skipSpace();
            $char = $this->peek();
            $this->position++;
            if ($char === '}') {
                return;
            }
            if ($char !== ',') {
                $this->position--;
                $this->fail('json_invalid');
            }
        }
    }

    protected function listValue(string $path, int $depth): void
    {
        $this->position++; // [
        $this->skipSpace();
        if ($this->peek() === ']') {
            $this->position++;
            return;
        }
        $index = 0;
        while (true) {
            $this->skipSpace();
            $this->value(static::item($path, $index++), $depth + 1);
            $this->skipSpace();
            $char = $this->peek();
            $this->position++;
            if ($char === ']') {
                return;
            }
            if ($char !== ',') {
                $this->position--;
                $this->fail('json_invalid');
            }
        }
    }

    /**
     * Reads a string (the position is on its first quote) and gives its value.
     */
    protected function stringValue(): string
    {
        if (preg_match('/\G"(?:[^"\\\\\x00-\x1f]++|\\\\(?:["\\\\\/bfnrt]|u[0-9a-fA-F]{4}))*+"/A', $this->text, $matches, 0, $this->position) !== 1) {
            $this->fail('json_invalid');
        }
        $this->position += strlen($matches[0]);
        $value = json_decode($matches[0]);
        return is_string($value) ? $value : '';
    }

    protected function skipSpace(): void
    {
        while ($this->position < $this->length) {
            $char = $this->text[$this->position];
            if ($char === "\n") {
                $this->line++;
            } elseif ($char !== ' ' && $char !== "\t" && $char !== "\r") {
                return;
            }
            $this->position++;
        }
    }

    protected function peek(): ?string
    {
        return $this->position < $this->length ? $this->text[$this->position] : null;
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function fail(string $code, array $params = [], ?int $line = null): never
    {
        $this->error = ['code' => $code, 'line' => $line ?? $this->line, 'params' => $params];
        throw new \RuntimeException('stop');
    }
}
