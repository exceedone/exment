<?php

namespace Exceedone\Exment\Exceptions;

use Exceedone\Exment\Enums\ErrorCode;

/**
 * The storage of the files did not take a file (no room, no right, not reachable), so nothing is saved that would name it.
 *
 * The message is for the user, in the user's language: a screen shows it and goes back (Exment::error(), by the code). What
 * the storage said is the previous exception, for the log.
 */
class FileNotStoredException extends \RuntimeException
{
    private string $path;

    /**
     * @param string $name the name of the file the user knows
     * @param string $path where it should have been stored
     */
    public function __construct(string $name, string $path, ?\Throwable $previous = null)
    {
        $this->path = $path;
        $message = $previous !== null && \Exment::isFileStorageUnreachable($previous)
            ? exmtrans('error.file_storage_unreachable') : exmtrans('error.file_not_stored', ['name' => $name]);
        parent::__construct(strval($message), intval(ErrorCode::ERROR_CODE_VALIDATION_FAILED), $previous);
    }

    /** @return array<string, string> for the log */
    public function context(): array
    {
        return ['path' => $this->path];
    }

    /**
     * The API says it too, not only "Server Error". Any other request: null, the answer of Exment.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse|null
     */
    public function render($request)
    {
        return \Exment::isApiEndpoint() ? response()->json(['message' => $this->getMessage()], 500) : null;
    }
}
