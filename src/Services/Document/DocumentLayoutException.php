<?php

namespace Exceedone\Exment\Services\Document;

/**
 * A layout or an issuer not saved: the feature is off, or the values are wrong (the errors, as
 * LayoutValidation gives them).
 */
class DocumentLayoutException extends \RuntimeException
{
    /** @var array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}> */
    protected array $errors;

    /**
     * @param array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}> $errors
     */
    public function __construct(string $message, array $errors = [])
    {
        parent::__construct($message);
        $this->errors = $errors;
    }

    public static function featureOff(): self
    {
        return new self(exmtrans('document_layout.feature_off'));
    }

    /**
     * @param array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}> $errors
     */
    public static function invalid(array $errors): self
    {
        return new self(implode("\n", array_column($errors, 'message')), $errors);
    }

    /**
     * @return array<int, array{path: string, line: int|null, code: string, params: array<string, string>, message: string}>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * The codes of the errors by their path.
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
