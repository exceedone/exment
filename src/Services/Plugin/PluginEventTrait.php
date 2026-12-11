<?php

namespace Exceedone\Exment\Services\Plugin;

use Exceedone\Exment\Model;
use Exceedone\Exment\Model\CustomValue;

/**
 * Plugin (Event) trait
 *
 */
trait PluginEventTrait
{
    // workflow action(if call as workflow)
    // @phpstan-ignore-next-line
    public $workflow_action;

    // notify(if call as notify)
    // @phpstan-ignore-next-line
    public $notify;

    // the work of an AI worker (if called as "After the AI wrote", BYO AI)
    /** @var \Exceedone\Exment\Model\AiAgentRun|null */
    public $ai_agent_run;

    /**
     * Init event
     *
     * @param Model\Plugin $plugin
     * @param Model\CustomTable|null $custom_table
     * @param Model\CustomValue|null $custom_value
     * @param array $options
     * @return void
     */
    // @phpstan-ignore-next-line
    protected function _initEvent($plugin, $custom_table, $custom_value, $options = [])
    {
        $this->plugin = $plugin;
        $this->custom_table = $custom_table;

        if ($custom_value instanceof CustomValue) {
            $this->custom_value = $custom_value;
        } elseif (!is_nullorempty($custom_value) && !is_nullorempty($custom_table)) {
            $this->custom_value = $custom_table->getValueModel($custom_value);
        }

        if (isset($options['workflow_action'])) {
            $this->workflow_action = $options['workflow_action'];
        }
        if (isset($options['notify'])) {
            $this->notify = $options['notify'];
        }
        if (isset($options['ai_agent_run'])) {
            $this->ai_agent_run = $options['ai_agent_run'];
        }
        $this->isCreate = is_nullorempty($this->custom_value) || $this->custom_value->wasRecentlyCreated;
        $this->isDelete = !is_nullorempty($this->custom_value) &&
            (isset($this->custom_value->deleted_user_id) || isset($this->custom_value->deleted_at));
        $this->isForceDelete = isset($options['force_delete'])? $options['force_delete']: false;
    }
}
