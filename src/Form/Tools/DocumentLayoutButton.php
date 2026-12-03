<?php

namespace Exceedone\Exment\Form\Tools;

use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Services\Document\DocumentIssues;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Support\Collection;

/**
 * The button of the documents on the data page (forms without templates, phase F4): for each
 * active layout of the table, "Preview" (the PDF in a new tab, not kept) and, for a user who may
 * change the record, "Issue" (kept as an attachment, after a question).
 */
class DocumentLayoutButton implements Renderable
{
    /**
     * @param Collection<int, DocumentLayout> $layouts
     */
    public function __construct(protected CustomValue $value, protected Collection $layouts)
    {
    }

    public function render()
    {
        if ($this->layouts->isEmpty()) {
            return '';
        }
        $table = $this->value->custom_table;
        $mayIssue = DocumentIssues::mayIssue($this->value);
        $items = '';
        foreach ($this->layouts as $layout) {
            $label = esc_html($layout->button_label ?? $layout->name);
            $url = admin_urls('data', $table->table_name, $this->value->id, 'document', $layout->uuid);
            $items .= '<li class="dropdown-header">' . $label . '</li>'
                . '<li><a class="dropdown-item" style="padding:3px 20px;color:inherit;" href="' . esc_html($url) . '" target="_blank" rel="noopener" data-document-preview="' . esc_html($layout->uuid) . '">'
                . '<i class="fa fa-fw fa-eye" style="margin-right:4px;"></i>' . esc_html(exmtrans('document_layout.issue.preview')) . '</a></li>';
            if ($mayIssue) {
                $items .= '<li><form method="post" action="' . esc_html($url . '/issue') . '" style="margin:0;"'
                    . ' data-exment-confirm="' . esc_html(exmtrans('document_layout.issue.confirm', ['name' => $layout->button_label ?? $layout->name])) . '">'
                    . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
                    . '<button type="submit" class="dropdown-item" style="padding:3px 20px;color:inherit;" data-document-issue="' . esc_html($layout->uuid) . '">'
                    . '<i class="fa fa-fw fa-file-pdf-o" style="margin-right:4px;"></i>' . esc_html(exmtrans('document_layout.issue.issue')) . '</button></form></li>';
            }
        }
        if ($mayIssue && \Exceedone\Exment\Services\Document\DocumentDeliveries::enabled() && DocumentIssues::ofValue($this->value)->isNotEmpty()) {
            $items .= '<li role="separator" class="dropdown-divider"></li><li><a class="dropdown-item" style="padding:3px 20px;color:inherit;" id="document-delivery-link" href="'
                . esc_html(admin_urls('data', $table->table_name, $this->value->id, 'document_delivery')) . '">'
                . '<i class="fa fa-fw fa-envelope-o" style="margin-right:4px;"></i>' . esc_html(exmtrans('document_delivery.menu')) . '</a></li>';
        }
        return '<div class="btn-group pull-right" style="margin-right: 5px">'
            . '<button type="button" class="btn btn-sm btn-default dropdown-toggle" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false" id="document-layout-button">'
            . '<i class="fa fa-file-pdf-o"></i>&nbsp;<span class="d-none d-md-inline">' . esc_html(exmtrans('document_layout.issue.button')) . '&nbsp;</span> <span class="caret"></span></button>'
            . '<ul class="dropdown-menu dropdown-menu-end">' . $items . '</ul></div>';
    }

    public function __toString()
    {
        return (string)$this->render();
    }
}
