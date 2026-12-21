<?php

namespace Exceedone\Exment\Exceptions;

use Exceedone\Exment\Enums\ErrorCode;

/**
 * An export in the Excel format was not started: the data is larger than the site allows for it
 * ("exment.export_xlsx_max_cells"), or than a sheet of Excel can hold (1,048,576 rows).
 *
 * The code is ErrorCode::ERROR_CODE_VALIDATION_FAILED: the screen goes back to the list with the
 * message (Exment::error), the commands print it. It is expected, not a fault of the server: the
 * exception handler logs one warning line (logMessage), without the stack trace.
 */
class ExportTooLargeException extends \Exception
{
    /**
     * The most rows a sheet of Excel holds.
     */
    public const XLSX_MAX_ROWS = 1048576;

    public function __construct(string $message, public int $rows = 0, public int $columns = 0, public ?string $table = null, public int $limit = 0)
    {
        parent::__construct($message, intval(ErrorCode::ERROR_CODE_VALIDATION_FAILED));
    }

    /**
     * The line of the log: the table, the rows, the cells and the limit.
     */
    public function logMessage(): string
    {
        return '[Exment] xlsx export not started (too large): table ' . ($this->table ?? '-')
            . ', rows ' . $this->rows . ', columns ' . $this->columns . ', cells ' . ($this->rows * $this->columns)
            . ', limit ' . ($this->limit > 0 ? $this->limit . ' cells' : 'none') . ', excel rows ' . static::XLSX_MAX_ROWS;
    }
}
