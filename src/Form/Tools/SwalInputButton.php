<?php

namespace Exceedone\Exment\Form\Tools;

use ExmentAdminCore\Admin\Facades\Admin;

/**
 * SWAL button
 */
class SwalInputButton
{
    // @phpstan-ignore-next-line
    protected $title;
    // @phpstan-ignore-next-line
    protected $text;
    // @phpstan-ignore-next-line
    protected $html;
    // @phpstan-ignore-next-line
    protected $url;
    // @phpstan-ignore-next-line
    protected $label;
    // @phpstan-ignore-next-line
    protected $input;
    // @phpstan-ignore-next-line
    protected $redirectUrl;
    // @phpstan-ignore-next-line
    protected $confirmKeyword;
    // @phpstan-ignore-next-line
    protected $icon;
    // @phpstan-ignore-next-line
    protected $confirmError;
    // @phpstan-ignore-next-line
    protected $btn_class;
    // @phpstan-ignore-next-line
    protected $showCancelButton = true;
    // @phpstan-ignore-next-line
    protected $type = 'warning';
    // @phpstan-ignore-next-line
    protected $method = 'POST';

    // @phpstan-ignore-next-line
    public function __construct($options = [])
    {
        foreach ($options as $key => $value) {
            if (property_exists($this, $key)) {
                $this->{$key} = $value;
            }
        }
    }

    // @phpstan-ignore-next-line
    protected function script($suuid)
    {
        $url = $this->url;
        $redirectUrl = $this->redirectUrl;
        $title = $this->title;
        $text = $this->text;
        $input = $this->input;
        $html = $this->html;
        $type = $this->type;
        $method = $this->method;
        $confirmKeyword = $this->confirmKeyword;
        $showCancelButton = $this->showCancelButton;

        $confirm = trans('admin.confirm');
        $cancel = trans('admin.cancel');
        // as strings of JavaScript: a " in a title, a text or a translation never stops the script
        $isText = $input === 'text' ? 'true' : 'false';
        [$url, $redirectUrl, $title, $text, $input, $html, $type, $method, $confirmKeyword, $showCancelButton, $confirm, $cancel]
            = array_map([\Exceedone\Exment\Services\JsString::class, 'of'], [$url, $redirectUrl, $title, $text, $input, $html, $type, $method, $confirmKeyword, $showCancelButton, $confirm, $cancel]);

        $script = <<<SCRIPT

        $('.btn-{$suuid}').unbind('click').click(function() {
            let select_ids = $('.column-__row_selector__').length > 0 ? $.admin.grid.selected() : null;
            Exment.CommonEvent.ShowSwal({$url}, {
                type: {$type},
                title: {$title},
                text: {$text},
                html: {$html},
                input: {$input},
                method: {$method},
                confirm: {$confirm},
                cancel: {$cancel},
                showCancelButton: {$showCancelButton},
                redirect: {$redirectUrl},
                preConfirmValidate: function(input){
                    if(!{$isText}){
                        return true;
                    }
                    if (input != {$confirmKeyword}) {
                        return "error";
                    } 
        
                    return true;
                },
                data: {
                    select_ids: select_ids
                }
            });
        });
        
SCRIPT;

        Admin::script($script);
    }

    // @phpstan-ignore-next-line
    public function render()
    {
        // get uuid
        $suuid = short_uuid();

        $this->script($suuid);

        return view('exment::tools.swal-input-button', [
            'suuid' => $suuid,
            'label' => $this->label ?? null,
            'btn_class' => $this->btn_class ?? 'btn-warning',
            'icon' => $this->icon ?? 'fa-share',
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
