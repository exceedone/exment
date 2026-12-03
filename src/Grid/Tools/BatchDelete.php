<?php

namespace Exceedone\Exment\Grid\Tools;

use ExmentAdminCore\Admin\Grid\Tools\BatchDelete as BatchDeleteBase;

class BatchDelete extends BatchDeleteBase
{
    /**
     * Prefix the standard batch delete label with a trash icon. The
     * icon shows up both in the stock dropdown menu (`{!! $action->render() !!}`)
     * and in the copy grid_tools.js hangs in the floating selection bar,
     * so the two entries stay recognisable at a glance without wiring
     * two icon lookups.
     *
     * @return string
     */
    public function render()
    {
        return '<i class="fa fa-trash"></i>&nbsp;' . e((string)$this->getTitle());
    }

    /**
     * Script of batch delete action.
     *
     * @return string
     */
    public function script()
    {
        $url = url($this->resource);
        $trans = [
            'delete_confirm' => trans('admin.delete_confirm'),
            'confirm'        => trans('admin.confirm'),
            'cancel'         => trans('admin.cancel'),
        ];
        // the words go into the script as JavaScript strings: a translation may hold a double quote,
        // which would end the string and stop the script of the page (as #2440)
        $js = array_map(fn ($text) => json_encode(strval($text), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), $trans + ['url' => $url]);

        return <<<EOT

$('{$this->getElementClass()}').on('click', function() {
    event.preventDefault(); 

    swal({
        title: {$js['delete_confirm']},
        type: "warning",
        showCancelButton: true,
        confirmButtonColor: "#DD6B55",
        confirmButtonText: {$js['confirm']},
        showLoaderOnConfirm: true,
        allowOutsideClick: false,
        cancelButtonText: {$js['cancel']},
        preConfirm: function() {
            $('.swal2-cancel').hide();
            return new Promise(function(resolve) {
                $.ajax({
                    method: 'post',
                    url: {$js['url']} + '/' + $.admin.grid.selected().join(),
                    data: {
                        _method:'delete',
                        _token:'{$this->getToken()}'
                    },
                    success: function (repsonse) {
                        Exment.CommonEvent.CallbackExmentAjax(repsonse, resolve);
                    },
                    error: function (repsonse) {
                        Exment.CommonEvent.CallbackExmentAjax(repsonse, resolve);
                    }
                });
            });
        }
    });
});

EOT;
    }
}
