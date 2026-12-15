<?php

namespace Exceedone\Exment\Form\Field\Workflow;

use ExmentAdminCore\Admin\Form\Field\Select;

class StatusSelects extends Select
{
    protected $view = 'exment::workflow.status-selects';

    /**
     * Column name.
     *
     * @var array
     */
    // @phpstan-ignore-next-line
    protected $column = [];

    /**
     * @param $column
     * @param $arguments
     */
    // @phpstan-ignore-next-line
    public function __construct($column = '', $arguments = [])
    {
        $this->column['action_name'] = 'action_name';
        $this->column['status_from'] = 'status_from';

        $this->label = $this->formatLabel($arguments);
        $this->id = $this->formatId($this->column);

        // $this->options(['format' => $this->format]);
    }

    /**
     * Set form element class.
     *
     * @param string|array<mixed> $class
     *
     * @return $this
     */
    public function setElementClass($class): self
    {
        $classItem = collect($class)->map(function ($c) {
            return is_array($c) ? implode("_", $c) : $c;
        })->toArray();
        $this->elementClass = array_merge($this->elementClass, $classItem);

        $this->elementClass = array_unique($this->elementClass);

        return $this;
    }

    public function render()
    {
        $configs = array_merge([
            'allowClear'  => true,
            'language' =>  \App::getLocale(),
            'placeholder' => [
                'id'   => '',
                'text' => $this->label,
            ],
        ], $this->config);

        $configs = json_encode($configs);

        // get classname

        if (empty($this->script)) {
            $this->script = "$('.workflow_actions_status_from').select2($configs);";
        }

        if ($this->options instanceof \Closure) {
            // @phpstan-ignore-next-line
            if ($this->form && $this->form->model()) {
                $this->options = $this->options->bindTo($this->form->model());
            }

            $this->options(call_user_func($this->options, $this->value, $this, $this->form->model()));
        }
        // @phpstan-ignore-next-line
        $this->options = array_filter($this->options, static function ($option) {
            // a name read from the database may be null: strlen(null) is deprecated
            return $option !== null && $option !== '';
        });

        // Whether is show id
        $action_id = null;
        if (boolval(config('exment.show_workflow_id', false))) {
            $action_id = array_get($this->data, 'id');
        }

        // @phpstan-ignore-next-line
        return parent::render()->with([
            'options' => $this->options,
            'action_id' => $action_id,
        ]);
    }
}
