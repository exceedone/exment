<?php

namespace Exceedone\Exment\Form\Tools;

use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Sync\SyncExport;
use Illuminate\Contracts\Support\Renderable;

/**
 * The button of the export of the data sync on the data page: for each mapping of the table whose
 * connector can send (SyncExport::mappingsFor), "Send to ..." opens the page that tries it
 * (nothing is sent there; the person presses "Send" on it). System administrators only, while the
 * data sync is on.
 */
class SyncExportButton implements Renderable
{
    public function __construct(protected CustomValue $value)
    {
    }

    public function render()
    {
        $mappings = SyncExport::mappingsFor($this->value);
        if ($mappings->isEmpty()) {
            return '';
        }
        $items = '';
        foreach ($mappings as $mapping) {
            $url = admin_urls('sync', 'mappings', $mapping->id, 'export', $this->value->id);
            $items .= '<li><a class="dropdown-item" style="padding:3px 20px;color:inherit;" href="' . esc_html($url) . '" data-sync-export="' . intval($mapping->id) . '">'
                . '<i class="fa fa-fw fa-upload" style="margin-right:4px;"></i>' . esc_html(exmtrans('sync.export.button_to', ['name' => $mapping->name])) . '</a></li>';
        }
        return '<div class="btn-group pull-right" style="margin-right: 5px">'
            . '<button type="button" class="btn btn-sm btn-default dropdown-toggle" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false" id="sync-export-button">'
            . '<i class="fa fa-upload"></i>&nbsp;<span class="d-none d-md-inline">' . esc_html(exmtrans('sync.export.button')) . '&nbsp;</span> <span class="caret"></span></button>'
            . '<ul class="dropdown-menu dropdown-menu-end">' . $items . '</ul></div>';
    }

    public function __toString()
    {
        return (string)$this->render();
    }
}
