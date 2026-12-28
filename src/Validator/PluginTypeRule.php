<?php

namespace Exceedone\Exment\Validator;

use Illuminate\Contracts\Validation\Rule;
use Exceedone\Exment\Enums\PluginType;

/**
 * PluginTypeRule.
 * Consider comma.
 */
class PluginTypeRule implements Rule
{
    /**
     * The types of config.json that this Exment does not know (a type of a newer Exment, e.g. "column").
     *
     * @var array<int, string>
     */
    protected $unknownTypes = [];

    public function __construct()
    {
    }

    /**
    * Check Validation
    *
    * @param  string  $attribute
    * @param  mixed  $value
    * @return bool
    */
    public function passes($attribute, $value)
    {
        if (is_null($value)) {
            return true;
        }

        $this->unknownTypes = [];
        $values = explode(',', strval($value));
        $pluginTypes = $this->getPluginTypeDifinitions();
        foreach ($values as $v) {
            if (!$pluginTypes->contains($v)) {
                $this->unknownTypes[] = trim(strval($v));
            }
        }

        return count($this->unknownTypes) === 0;
    }

    /**
     * get validation error message
     *
     * The type it does not know, and that the plugin may need a newer Exment: the message used to be
     * "the selected plugin type is invalid", which did not say which type or why.
     *
     * @return string
     */
    public function message()
    {
        $pluginTypes = $this->getPluginTypeDifinitions()->toArray();
        return exmtrans('plugin.error.unknown_type', [
            'types' => implode(exmtrans('common.separate_word'), $this->unknownTypes),
            'values' => implode(exmtrans('common.separate_word'), $pluginTypes),
        ]);
    }

    // @phpstan-ignore-next-line
    protected function getPluginTypeDifinitions()
    {
        return collect(PluginType::keys())->map(function ($p) {
            return strtolower($p);
        });
    }
}
