<?php

namespace Exceedone\Exment\Exceptions;

use Exceedone\Exment\Enums\ErrorCode;

/**
 * An export in the Excel format was not started: the data is larger than the site allows for it
 * ("exment.export_xlsx_max_cells"), or than a sheet of Excel can hold (1,048,576 rows).
 *
 * The code is ErrorCode::ERROR_CODE_VALIDATION_FAILED: the screen goes back to the list with the
 * message (Exment::error), the commands print it.
 */
class ExportTooLargeException extends \Exception
{
    /**
     * The most rows a sheet of Excel holds.
     */
    public const XLSX_MAX_ROWS = 1048576;

    public function __construct(string $message, public int $rows = 0, public int $columns = 0)
    {
        parent::__construct($message, intval(ErrorCode::ERROR_CODE_VALIDATION_FAILED));
    }
}
