<?php

namespace Exceedone\Exment\Services\Document;

/**
 * The result of DocumentLayoutSchema: the definition when it is right, or its errors.
 *
 * An error: path ("blocks[2].columns[0].value", '' for the whole), line (when the definition was a
 * JSON text), code (as "unknown_key"), params, and message (translated, with the path and the line).
 */
class LayoutValidation
{
    /** @var array<mixed>|null */
    protected ?array $definition;

    /** @var array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}> */
    protected array $errors;

    /**
     * @param array<mixed>|null $definition
     * @param array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}> $errors
     */
    protected function __construct(?array $definition, array $errors)
    {
        $this->definition = $definition;
        $this->errors = $errors;
    }

    /**
     * @param array<mixed> $definition
     */
    public static function passed(array $definition): self
    {
        return new self($definition, []);
    }

    /**
     * @param array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}> $errors
     */
    public static function failed(array $errors): self
    {
        return new self(null, $errors);
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }

    /**
     * The definition, when it is right.
     *
     * @return array<mixed>|null
     */
    public function definition(): ?array
    {
        return $this->definition;
    }

    /**
     * @return array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * The messages of the errors, to show.
     *
     * @return array<int, string>
     */
    public function messages(): array
    {
        return array_column($this->errors, 'message');
    }

    /**
     * The codes of the errors by their path (for the tests and for Claude).
     *
     * @return array<string, array<int, string>>
     */
    public function codes(): array
    {
        $codes = [];
        foreach ($this->errors as $error) {
            $codes[$error['path']][] = $error['code'];
        }
        return $codes;
    }
}
