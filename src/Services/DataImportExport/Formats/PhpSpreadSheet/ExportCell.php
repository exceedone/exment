<?php

namespace Exceedone\Exment\Services\DataImportExport\Formats\PhpSpreadSheet;

use PhpOffice\PhpSpreadsheet\Cell\Cell;

/**
 * A cell of the sheet of an export (ExportWorksheet::createNewCell()): a copy of one empty cell, that shares the
 * object of its "ignored errors" (the green corners of Excel, which an export does not set) with the others. A cell
 * of PhpSpreadsheet has one of its own: 190 of the 400 bytes of a cell, in an export of a million cells.
 */
class ExportCell extends Cell
{
    /**
     * Not the copy of the library, which copies the objects of the cell too.
     */
    public function __clone()
    {
    }
}
