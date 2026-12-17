<?php

namespace Exceedone\Exment\Validator;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomValueModelScope;
use Illuminate\Contracts\Validation\Rule;

/**
 * OrganizationParentRule.
 * The parent of an organization is not the organization itself, nor an organization under it
 * (a circular parent setting). Asked when the parent changes: an organization saved before with
 * such a parent can still be saved as it is.
 */
class OrganizationParentRule implements Rule
{
    /** @var CustomValue|null */
    protected $custom_value;

    public function __construct(?CustomValue $custom_value)
    {
        $this->custom_value = $custom_value;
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
        // a new organization has no organization under it
        if (is_null($this->custom_value) || !$this->custom_value->exists || is_nullorempty($this->custom_value->id)) {
            return true;
        }
        if (is_nullorempty($value)) {
            return true;
        }

        if ($value instanceof CustomValue) {
            $value = [$value->id];
        } elseif (is_string($value)) {
            $value = explode(',', $value);
        } elseif (is_list($value)) {
            $value = toArray($value);
        } else {
            $value = [$value];
        }

        $id = intval($this->custom_value->id);
        // the parent saved now: a value that does not change is not asked again
        $saved = array_get($this->custom_value->value, 'parent_organization');
        if ($saved instanceof CustomValue) {
            $saved = $saved->id;
        }
        $parents = null;
        foreach ($value as $v) {
            if ($v instanceof CustomValue) {
                $v = $v->id;
            }
            // (a value that is not an id is told by the other rules)
            if (!is_numeric($v)) {
                continue;
            }
            if (is_numeric($saved) && intval($saved) === intval($v)) {
                continue;
            }
            $parents = $parents ?? static::parentIds();
            if (static::makesLoop($id, intval($v), $parents)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the organization $id would be its own parent, or above itself, with $parentId as
     * its parent.
     *
     * @param int $id
     * @param int $parentId
     * @param array<int, int|null> $parents id => id of the parent, as they are saved now
     * @return bool
     */
    public static function makesLoop(int $id, int $parentId, array $parents): bool
    {
        $seen = [];
        $at = $parentId;
        while (true) {
            if ($at === $id) {
                return true;
            }
            // a loop that is already there, without this organization
            if (isset($seen[$at])) {
                return false;
            }
            $seen[$at] = true;

            $next = $parents[$at] ?? null;
            if (is_null($next)) {
                return false;
            }
            $at = $next;
        }
    }

    /**
     * The parent of every organization (id => id of the parent, or null), whoever asks.
     *
     * @return array<int, int|null>
     */
    protected static function parentIds(): array
    {
        $modelname = getModelName(SystemTableName::ORGANIZATION);
        $indexName = $modelname::getParentOrgIndexName();

        $parents = [];
        foreach ($modelname::withoutGlobalScopes([CustomValueModelScope::class])->toBase()->get(['id', $indexName]) as $row) {
            $row = (array)$row;
            $parent = $row[$indexName] ?? null;
            $parents[intval($row['id'])] = is_numeric($parent) ? intval($parent) : null;
        }
        return $parents;
    }

    /**
     * get validation error message
     *
     * @return string
     */
    public function message()
    {
        return exmtrans('validation.organization_parent_loop');
    }
}
