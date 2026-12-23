<?php

namespace Exceedone\Exment\Validator;

use Illuminate\Contracts\Validation\Rule;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A file that did not arrive whole (larger than the limit of the server, cut on the way, no room to write it) is
 * refused. Without this the record was saved without the file, and the file it had before was deleted. An input left
 * empty is not such a file: Symfony gives it as null.
 */
class FileReceivedRule implements Rule
{
    /** @var string the name of the column, for the message */
    protected $name;

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    /**
     * @param string $attribute
     * @param mixed $value a file, or the files of a column with several
     * @return bool
     */
    public function passes($attribute, $value)
    {
        return is_null(static::notReceived($value));
    }

    /**
     * The first file of these that did not arrive whole, or null.
     *
     * @param mixed $files
     */
    public static function notReceived($files): ?UploadedFile
    {
        foreach (is_array($files) ? $files : [$files] as $file) {
            if ($file instanceof UploadedFile && !$file->isValid()) {
                return $file;
            }
        }
        return null;
    }

    /**
     * @return string
     */
    public function message()
    {
        return static::text($this->name);
    }

    /**
     * What did not arrive (the column, or the name of the file), and the largest file the server takes.
     */
    public static function text(string $name): string
    {
        return strval(exmtrans('validation.file_not_received', ['name' => $name, 'size' => bytesToHuman(\Exment::getUploadMaxFileSize())]));
    }
}
