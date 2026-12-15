<?php

namespace Exceedone\Exment\ColumnItems\CustomColumns;

use ExmentAdminCore\Admin\Form;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Validator;

class Organization extends SelectTable
{
    // @phpstan-ignore-next-line
    public function __construct($custom_column, $custom_value, $view_column_target = null)
    {
        parent::__construct($custom_column, $custom_value, $view_column_target);

        $this->target_table = CustomTable::getEloquent(SystemTableName::ORGANIZATION);
    }


    /**
     * Set Custom Column Option Form. Using laravel-admin form option
     * https://laravel-admin.org/docs/#/en/model-form-fields
     *
     * @param Form $form
     * @return void
     */
    public function setCustomColumnOptionForm(&$form)
    {
        $this->setCustomColumnOptionFormSelectTable($form, ColumnType::ORGANIZATION);

        $form->switchbool('showing_all_user_organizations', exmtrans("custom_column.options.showing_all_user_organizations"))
            ->help(exmtrans("custom_column.help.showing_all_user_organizations"))
            ->default('0');
    }

    // @phpstan-ignore-next-line
    protected function setValidates(&$validates)
    {
        parent::setValidates($validates);

        // the parent of an organization: not itself, nor an organization under it
        if ($this->isParentOrganizationColumn()) {
            // the record of this validation only: the item is shared by the records of a request,
            // and a validation without a record (a new organization) leaves the record of the one
            // before in it, with no id
            $custom_value = $this->custom_value;
            if (!($custom_value instanceof CustomValue) || is_nullorempty($this->id) || $custom_value->id != $this->id) {
                $custom_value = null;
            }
            $validates[] = new Validator\OrganizationParentRule($custom_value);
        }
    }

    /**
     * Whether this is the column "parent_organization" of the organization table.
     */
    protected function isParentOrganizationColumn(): bool
    {
        if ($this->custom_column->column_name !== 'parent_organization') {
            return false;
        }
        $custom_table = $this->custom_column->custom_table_cache;
        return isset($custom_table) && $custom_table->table_name === SystemTableName::ORGANIZATION;
    }
}
