<?php

namespace Exceedone\Exment\Form\Tools;

use ExmentAdminCore\Admin\Facades\Admin;

/**
 * delete button.
 */
class DeleteButton
{
    // @phpstan-ignore-next-line
    protected $url;

    // @phpstan-ignore-next-line
    public function __construct($url)
    {
        $this->url = $url;
    }

    // @phpstan-ignore-next-line
    protected function script($id)
    {
        $url = $this->url;
        $title = trans('admin.delete_confirm');
        $confirm = trans('admin.confirm');
        $cancel = trans('admin.cancel');
        // the words as JavaScript strings: a quote in a translation or a name must not end the string
        $titleJs = esc_js_string($title);
        $confirmJs = esc_js_string($confirm);
        $cancelJs = esc_js_string($cancel);
        return <<<EOT
        $('#{$id}').on('click', function(){
            Exment.CommonEvent.ShowSwal('$url', {
                title: {$titleJs},
                method: 'delete',
                confirm:{$confirmJs},
                cancel:{$cancelJs}
            });
        })
EOT;
    }

    // @phpstan-ignore-next-line
    public function render()
    {
        $id =  'btn' . short_uuid();
        Admin::script($this->script($id));

        return view('exment::tools.button', [
            'href' => 'javascript::void();',
            'label' => trans('admin.delete'),
            'icon' => 'fa-trash',
            'btn_class' => 'btn-danger',
            'attributes' => ['id' => $id],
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
