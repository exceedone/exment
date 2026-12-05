<?php

namespace Exceedone\Exment\Form\Tools;

use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Automation\Triggers;
use Illuminate\Contracts\Support\Renderable;

/**
 * The buttons of the automations of trigger "button" on the data page (ISS00165): one per flow
 * turned on for the table, for a person who may change the record; pressed (with a
 * confirmation), the flow runs on the record as its maker.
 */
class AutomationButton implements Renderable
{
    public function __construct(protected CustomValue $value)
    {
    }

    public function render()
    {
        $flows = Triggers::buttonsFor($this->value);
        if ($flows->isEmpty()) {
            return '';
        }
        $html = '';
        foreach ($flows as $flow) {
            $url = admin_urls('data', $this->value->custom_table->table_name, $this->value->id, 'automation', $flow->id);
            $label = strval($flow->flow()['trigger']['label'] ?? '') ?: strval($flow->name);
            $html .= '<form method="post" action="' . esc_html($url) . '" class="pull-right automation-button-form" style="margin-right: 5px; display: inline;"'
                . ' data-exment-confirm="' . esc_html(exmtrans('automation.screen.confirm_button', ['name' => $label])) . '" data-exment-confirm-cancel="' . esc_html(trans('admin.cancel')) . '">'
                . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
                . '<button type="submit" class="btn btn-sm btn-default automation-button" data-automation="' . intval($flow->id) . '">'
                . '<i class="fa fa-magic"></i>&nbsp;<span class="d-none d-md-inline">' . esc_html($label) . '</span></button></form>';
        }
        return $html;
    }

    public function __toString()
    {
        return (string) $this->render();
    }
}
