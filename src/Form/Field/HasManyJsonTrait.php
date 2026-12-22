<?php

namespace Exceedone\Exment\Form\Field;

use ExmentAdminCore\Admin\Form\NestedForm;
use Illuminate\Support\Arr;

/**
 * Class HasMany.
 */
trait HasManyJsonTrait
{
    /**
     * Get the HasMany relation key name.
     *
     * @return string|null
     */
    protected function getKeyName()
    {
        return null;
    }


    // @phpstan-ignore-next-line
    public function prepare($input)
    {
        $input = parent::prepare($input);

        $values =  collect($input)->reject(function ($item) {
            return array_get($item, NestedForm::REMOVE_FLAG_NAME) == 1;
        })->map(function ($item) {
            unset($item[NestedForm::REMOVE_FLAG_NAME]);

            return $item;
        })->filter(function ($item) {
            /** @phpstan-ignore-next-line */
            return !is_nullorempty($item);
        })->values();

        /** @phpstan-ignore-next-line */
        if (is_nullorempty($values)) {
            return null;
        }

        return $values->toArray();
    }

    /**
     * Build Nested form for json data.
     *
     * @throws \Exception
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function buildRelatedForms()
    {
        $forms = [];

        /** @phpstan-ignore-next-line Call to function is_null() with array will always evaluate to false. */
        if (!is_null($this->relatedValue)) {
            foreach ($this->relatedValue as $index => $data) {
                // @phpstan-ignore-next-line
                $forms[$index] = $this->buildNestedForm($this->column, $this->builder, null, $index)
                    ->fill($data, $index);
            }
        }

        /** @phpstan-ignore-next-line Call to function is_null() with ExmentAdminCore\Admin\Form will always evaluate to false. */
        if (is_null($this->form)) {
            return $forms;
        }

        $model = $this->form->model();

        // @phpstan-ignore-next-line
        if (is_null($this->value)) {
            $this->value = [];
        /** @phpstan-ignore-next-line */
        } elseif (is_string($this->value) && is_json($this->value)) {
            /** @phpstan-ignore-next-line */
            $this->value = json_decode_ex($this->value, true);
        }

        /*
         * If redirect from `exception` or `validation error` page.
         *
         * Then get form data from session flash.
         *
         * Else get data from database.
         */
        // @phpstan-ignore-next-line
        if ($values = old($this->column)) {
            $index = 0;
            foreach ($values as $key => $data) {
                if (array_get($data, NestedForm::REMOVE_FLAG_NAME) == 1) {
                    continue;
                }

                // If has value, reset forms
                if ($index === 0) {
                    $forms = [];
                }

                // @phpstan-ignore-next-line
                $forms[$key] = $this->buildNestedForm($this->column, $this->builder, $key, $index)
                    ->fill($data, $index);
                $index++;
            }
        } else {
            foreach ($this->value as $index => $data) {
                if (is_int($index)) {
                    /** @phpstan-ignore-next-line */
                    $key = make_uuid();
                } else {
                    $key = $index;
                }
                // $key = Arr::get($data, $relation->getRelated()->getKeyName());

                // if(!isset($key)){
                //     $key = 'new_' . ($index + 1);
                // }

                // If has value, reset forms
                if ($index === 0) {
                    $forms = [];
                }

                // $forms[$key] = $this->buildNestedForm($this->column, $this->builder, $data, $index)
                //     ->fill($data, $index);
                // @phpstan-ignore-next-line
                $forms[] = $this->buildNestedForm($this->column, $this->builder, $key, $index)
                    ->fill($data, $index);
            }
        }

        return $forms;
    }


    // @phpstan-ignore-next-line
    protected function buildNestedForm($column, \Closure $builder, $key = null, $index = null)
    {
        $form = new NestedForm($column);

        $form->setIndex($index);

        $form->setForm($this->form)
            ->setKey($key);

        call_user_func($builder, $form);

        $form->hidden(NestedForm::REMOVE_FLAG_NAME)->default(0)->addElementClass(NestedForm::REMOVE_FLAG_CLASS);

        return $form;
    }
}
