<?php

namespace Exceedone\Exment\Services\Plugin;

use Exceedone\Exment\ColumnItems\CustomColumns\Text;

/**
 * The base of a column type of a plugin (PluginColumnTypes, ISS02874): a column item, as the
 * column types of Exment are. By default it is a one-line text; a plugin overrides what it needs:
 *
 * - getAdminFieldClass() / setAdminOptions(): the field of the form;
 * - text() / html(): what the list and the page of a record show;
 * - setValidates(): the rules of a value;
 * - setCustomColumnOptionForm(): the settings of the column on the column page.
 *
 * The constant ICON (a Font Awesome class) is its icon on the column page.
 */
class PluginColumnBase extends Text
{
    public const ICON = PluginColumnTypes::DEFAULT_ICON;
}
