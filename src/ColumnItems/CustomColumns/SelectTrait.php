<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use Exceedone\Exment\Model\ColumnQueryKey;

trait SelectTrait
{
    // @phpstan-ignore-next-line
    public function getSelectFilterQuery($query, $input)
    {
        // the index column as a query expression; index() stays the display / field-name helper
        return $query->whereInArrayString(ColumnQueryKey::index($this->custom_column)->expression(), $input);
    }

    // @phpstan-ignore-next-line
    public function isMultipleEnabledTrait()
    {
        return boolval(array_get($this->custom_column, 'options.multiple_enabled', false));
    }

    /** Under the switch "allow multiple select": not turned off once records have values, and where the manual says what to do. */
    protected function multipleToSingleHelp(): string
    {
        // the heading has a mark of its own, which stays when its text changes: not the "?id=" of getManualUrl() with the text
        $manual = rtrim(explode('#', strval(config('exment.manual_url')))[0], '/') . (config('app.locale') == 'ja' ? '/ja' : '') . '/column.html#several-to-one';
        return ' ' . exmtrans('custom_column.help.multiple_to_single') . exmtrans('common.help.more_help_here', $manual);
    }

    /**
     * Get default type and value
     *
     * @return array offset 0: type, 1: value
     */
    // @phpstan-ignore-next-line
    protected function getDefaultSetting()
    {
        list($default_type, $default) = parent::getDefaultSetting();

        if ($this->isMultipleEnabled() && is_string($default)) {
            $default = explode(',', $default);
        }

        return [$default_type, $default];
    }
}
