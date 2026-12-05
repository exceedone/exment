<?php

namespace Exceedone\Exment\Form\Tools;

use ExmentAdminCore\Admin\Facades\Admin;

/**
 * Open Share button.
 */
class ShareButton
{
    // @phpstan-ignore-next-line
    protected $id;
    // @phpstan-ignore-next-line
    protected $url;

    // @phpstan-ignore-next-line
    public function __construct($id, $url)
    {
        $this->id = $id;
        $this->url = $url;
    }

    // @phpstan-ignore-next-line
    protected function script($suuid, $label)
    {
        $confirm = trans('admin.confirm');
        $cancel = trans('admin.cancel');

        $label = esc_html(sprintf(exmtrans('common.message.confirm_execute'), ($label ?? exmtrans('common.plugin'))));

        // the words as JavaScript strings: a quote in a translation or a name must not end the string
        $labelJs = esc_js_string($label);
        $confirmJs = esc_js_string($confirm);
        $cancelJs = esc_js_string($cancel);
        return <<<EOT

        $('#menu_button_$suuid').off('click').on('click', function(){
            Exment.CommonEvent.ShowSwal("$this->url", {
                title: {$labelJs},
                confirm:{$confirmJs},
                cancel:{$cancelJs},
                data: {
                    uuid:"$suuid"
                }
            });
        });
EOT;
    }

    // @phpstan-ignore-next-line
    public function render()
    {
        // get label
        $label = exmtrans('common.shared');
        // get uuid
        $suuid = short_uuid();
        //Admin::script($this->script($suuid, $label));

        return view('exment::tools.modal-button', [
            'suuid' => $suuid,
            'label' => $label ?? null,
            'button_class' => 'btn-warning',
            'icon' => 'fa-share',
            'url' => $this->url
        ]);
    }

    /**
     * @return string
     */
    public function __toString()
    {
        return $this->render()->render() ?? '';
    }
}
