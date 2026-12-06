<?php

namespace Exceedone\Exment\Form\Field;

/**
 * At most N rows in a 1:n block of a form (ISS02875: a relation of one child per parent): when the
 * rows shown reach it, the buttons that add a row ("new" and the copy of a row) are hidden, and
 * shown again when a row is removed. The save checks it too (OneChild::rowsErrors); this only keeps
 * people from adding a row that would be refused.
 */
trait MaxRowsTrait
{
    /** @var int|null the rows at most, null: no limit */
    protected $maxRows = null;

    /**
     * @return $this
     */
    public function maxRows(?int $maxRows)
    {
        $this->maxRows = $maxRows;
        return $this;
    }

    public function getMaxRows(): ?int
    {
        return $this->maxRows;
    }

    /**
     * @param string $container the selector of the block
     * @param string $rows the selector of its rows, inside the block
     */
    protected function maxRowsScript(string $container, string $rows): string
    {
        if (is_null($this->maxRows) || is_array($this->column)) {
            return '';
        }
        $max = max(1, intval($this->maxRows));
        $name = 'maxrows_' . preg_replace('/[^A-Za-z0-9_]/', '_', strval($this->column));
        $flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
        $containerJson = json_encode($container, $flags);
        $rowsJson = json_encode($rows, $flags);

        return <<<EOT

var {$name} = function () {
    var box = $({$containerJson});
    var shown = box.find({$rowsJson}).filter(':visible').length;
    box.find('.add, .row-copy').toggle(shown < {$max});
};
{$name}();
$({$containerJson}).off('admin_hasmany_row_change.max_rows').on('admin_hasmany_row_change.max_rows', function () { setTimeout({$name}, 0); });

EOT;
    }
}
