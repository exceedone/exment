<?php

namespace Exceedone\Exment\Grid\Tools;

use ExmentAdminCore\Admin\Grid\Tools\BatchAction;

class BatchRestore extends BatchAction
{
    /**
     * Create a new Tools instance.
     */
    public function __construct()
    {
    }

    /**
     * Prefix the restore label with an undo icon so it stands apart
     * from delete / hard delete when the row appears in the copied
     * bulk action bar as well as in the stock dropdown.
     *
     * @return string
     */
    public function render()
    {
        return '<i class="fa fa-undo"></i>&nbsp;' . e((string)$this->getTitle());
    }

    /**
     * Script of batch delete action.
     *
     * @return string
     */
    public function script()
    {
        $url = url($this->resource);

        $confirm = trans('admin.confirm');
        $cancel = trans('admin.cancel');

        $label = exmtrans('custom_value.restore');
        $text = exmtrans('custom_value.message.restore');

        // the words as JavaScript strings: a quote in a translation or a name must not end the string
        $labelJs = esc_js_string($label);
        $confirmJs = esc_js_string($confirm);
        $cancelJs = esc_js_string($cancel);
        $textJs = esc_js_string($text);
        return <<<EOT

$('{$this->getElementClass()}').on('click', function() {
    var url = '{$url}/rowRestore';
    Exment.CommonEvent.ShowSwal(url, {
        title: {$labelJs},
        confirm:{$confirmJs},
        cancel:{$cancelJs},
        text:{$textJs},
        data: {
            _method:'post',
            _token:'{$this->getToken()}',
            id: $.admin.grid.selected().join()
        },
    });
});

EOT;
    }
}
