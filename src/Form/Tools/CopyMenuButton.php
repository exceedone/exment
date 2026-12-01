<?php

namespace Exceedone\Exment\Form\Tools;

use Illuminate\Contracts\Support\Renderable;
use ExmentAdminCore\Admin\Facades\Admin;

/**
 * Copy menu button.
 */
class CopyMenuButton implements Renderable
{
    // @phpstan-ignore-next-line
    protected $copy;
    // @phpstan-ignore-next-line
    protected $custom_table;
    // @phpstan-ignore-next-line
    protected $id;

    // @phpstan-ignore-next-line
    public function __construct($copy, $custom_table, $id = null)
    {
        $this->copy = $copy;
        $this->custom_table = $custom_table;
        $this->id = $id;
    }

    // @phpstan-ignore-next-line
    protected function scriptSwal($uuid, $label)
    {
        $table_name = array_get($this->custom_table, 'table_name');
        // create url
        if (isset($this->id)) {
            $url = admin_urls("data", $table_name, $this->id, "copyClick");
        } else {
            $url = admin_urls("data", $table_name, "copyClick");
        }
        $confirm = trans('admin.confirm');
        $cancel = trans('admin.cancel');

        $label = esc_html($label);
        $label = sprintf(exmtrans('common.message.confirm_execute'), ($label ?? exmtrans('common.copy')));
        // the words as JavaScript strings: a quote in a translation or a name must not end the string
        $labelJs = esc_js_string($label);
        $confirmJs = esc_js_string($confirm);
        $cancelJs = esc_js_string($cancel);
        return <<<EOT

        $('#menu_button_$uuid').off('click').on('click', function(){
            Exment.CommonEvent.ShowSwal("$url", {
                title: {$labelJs},
                confirm:{$confirmJs},
                cancel:{$cancelJs},
                data: {
                    'uuid': '$uuid',
                },
            });
        });
EOT;
    }

    // @phpstan-ignore-next-line
    protected function scriptModal($uuid)
    {
        $table_name = array_get($this->custom_table, 'table_name');
        // create url
        if (isset($this->id)) {
            $url = admin_urls("data", $table_name, $this->id, "copyModal");
        } else {
            $url = admin_urls("data", $table_name, "copyModal");
        }
        return <<<EOT

        $('#menu_button_$uuid').off('click').on('click', function(){
            Exment.ModalEvent.ShowModal($("#modal-form-$uuid"), '$url', {
                'uuid': '$uuid'
            });
            return;
        });
EOT;
    }

    /**
     * render html
     *
     * @return string
     */
    public function render()
    {
        // get label
        if ($this->copy instanceof \Exceedone\Exment\Model\CustomCopy && !is_null($this->copy->label())) {
            $label = $this->copy->label();
        } elseif (!is_null(array_get($this->copy, 'options.label'))) {
            $label = array_get($this->copy, 'options.label');
        } else {
            $label = exmtrans('common.copy');
        }

        // get uuid
        $uuid = array_get($this->copy, 'suuid');

        // get copy input fields
        $copy_input_columns = $this->copy->custom_copy_input_columns ?? [];
        if (count($copy_input_columns) > 0) {
            $script = $this->scriptModal($uuid);
        } else {
            $script = $this->scriptSwal($uuid, $label);
        }
        Admin::script($script);

        // get button_class
        $button_class = array_get($this->copy, 'options.button_class');
        if (!isset($button_class)) {
            $button_class = 'btn-default';
        }

        return view('exment::tools.plugin-menu-button', [
            'uuid' => $uuid,
            'label' => $label ?? null,
            'button_class' => $button_class,
            'icon' => array_get($this->copy, 'options.icon') ?? '',
        ])->render();
    }
}
