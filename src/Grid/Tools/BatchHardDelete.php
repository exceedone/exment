<?php

namespace Exceedone\Exment\Grid\Tools;

use ExmentAdminCore\Admin\Grid\Tools\BatchAction;

class BatchHardDelete extends BatchAction
{
    /**
     * Constructor.
     *
     * @param string $title
     */
    public function __construct($title)
    {
        $this->title = $title;
    }

    /**
     * Hard delete carries a stronger icon than a plain trash to hint
     * that the row will not be recoverable. The icon rides along both
     * the dropdown link and its copy in the bulk action bar.
     *
     * @return string
     */
    public function render()
    {
        return '<i class="fa fa-times-circle"></i>&nbsp;' . e((string)$this->getTitle());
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
            'title' => exmtrans('custom_value.hard_delete'),
            'delete_confirm' => exmtrans('custom_value.message.hard_delete'),
            'confirm'        => trans('admin.confirm'),
            'cancel'         => trans('admin.cancel'),
        ];
        // the words go into the script as JavaScript strings: a translation may hold a double quote,
        // which would end the string and stop the script of the page (as #2440)
        $js = array_map(fn ($text) => json_encode(strval($text), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), $trans + ['url' => $url]);

        return <<<EOT

$('{$this->getElementClass()}').on('click', function() {

    swal({
        title: {$js['title']},
        text: {$js['delete_confirm']},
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
                        _token:'{$this->getToken()}',
                        trashed: 1,
                    },
                    success: function (data) {
                        $.pjax.reload('#pjax-container');

                        resolve(data);
                    }
                });
            });
        }
    }).then(function(result) {
        var data = result.value;
        if (typeof data === 'object') {
            if (data.status) {
                swal(data.message, '', 'success');
            } else {
                swal(data.message, '', 'error');
            }
        }
    });
});

EOT;
    }
}
