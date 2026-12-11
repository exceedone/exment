<?php

namespace Exceedone\Exment\Enums;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Features;

/**
 * Role Group Type Difinition.
 *
 * @method static RoleGroupType SYSTEM()
 * @method static RoleGroupType TABLE()
 * @method static RoleGroupType MASTER()
 * @method static RoleGroupType PLUGIN()
 * @method static RoleGroupType ROLE_GROUP()
 */
class RoleGroupType extends EnumBase
{
    public const SYSTEM = "system";
    public const TABLE = "table";
    public const MASTER = "master";
    public const PLUGIN = "plugin";
    public const ROLE_GROUP = "role_group";

    // @phpstan-ignore-next-line
    public function getRoleGroupOptions()
    {
        $permissions = $this->getRoleGroupPermissions();
        return collect($permissions)->mapWithKeys(function ($permission) {
            return [$permission => exmtrans("role_group.role_type_option_{$this->lowerKey()}.$permission.label")];
        });
    }

    // @phpstan-ignore-next-line
    public function getRoleGroupHelps()
    {
        $permissions = $this->getRoleGroupPermissions();
        return collect($permissions)->mapWithKeys(function ($permission) {
            return [$permission => exmtrans("role_group.role_type_option_{$this->lowerKey()}.$permission.help")];
        });
    }

    // @phpstan-ignore-next-line
    public function getRoleGroupPermissions()
    {
        switch ($this->lowerKey()) {
            case self::SYSTEM()->lowerKey():
                $permissions = Permission::SYSTEM_ROLE_PERMISSIONS;
                if (System::filter_multi_user() != JoinedMultiUserFilterType::NOT_FILTER) {
                    $permissions[] = Permission::FILTER_MULTIUSER_ALL;
                }
                return static::withoutFeaturesOff($permissions);
            case self::TABLE()->lowerKey():
                $permissions = Permission::TABLE_ROLE_PERMISSION;
                if (!boolval(System::publicform_available())) {
                    $permissions = collect($permissions)->filter(function ($permission) {
                        return !in_array($permission, [Permission::CUSTOM_FORM_PUBLIC]);
                    })->toArray();
                }
                return static::withoutFeaturesOff($permissions);
            case self::MASTER()->lowerKey():
                return static::withoutFeaturesOff(Permission::MASTER_ROLE_PERMISSION);
            case self::ROLE_GROUP()->lowerKey():
                return Permission::ROLE_GROUP_ROLE_PERMISSION;
            case self::PLUGIN()->lowerKey():
                return Permission::ROLE_GROUP_PLUGIN_PERMISSION;
        }
    }

    /**
     * The permissions of a feature (Feature management): offered on the role group screen only while
     * the feature is used. The values already saved are kept while it is off (RoleGroupController).
     * (A method, not a constant: the constants of an enum are its values.)
     *
     * @return array<string, string> the permission => the feature
     */
    public static function featurePermissions(): array
    {
        return [
            // BYO AI: manage the AI workers
            Permission::AI_AGENT_MANAGE => Features::AI_AGENT,
            // show the encrypted values (ISS00148)
            Permission::CUSTOM_VALUE_REVEAL => EncryptedColumns::FEATURE,
        ];
    }

    /**
     * Whether a permission is offered: a permission of a feature only while the feature is used.
     */
    public static function permissionShown(string $permission): bool
    {
        $feature = static::featurePermissions()[$permission] ?? null;
        return $feature === null || Features::enabled($feature);
    }

    /**
     * The permissions not offered now, as their features are off.
     *
     * @return string[]
     */
    public static function hiddenPermissions(): array
    {
        return array_values(array_filter(array_keys(static::featurePermissions()), function ($permission) {
            return !static::permissionShown($permission);
        }));
    }

    /**
     * The permissions to save from a screen (or a file) that does not offer the ones of the features
     * that are off: those are as saved before, the others as given. Nothing saved is deleted while
     * its feature is off.
     *
     * @param array<mixed> $given the permissions given
     * @param mixed $saved the permissions saved before (null: none)
     * @return array<mixed>
     */
    public static function keepHiddenPermissions(array $given, $saved): array
    {
        $hidden = static::hiddenPermissions();
        if (count($hidden) === 0) {
            return $given;
        }
        $kept = array_intersect(is_array($saved) ? $saved : [], $hidden);
        return array_values(array_unique(array_merge(array_diff($given, $hidden), $kept)));
    }

    /**
     * The permissions without the ones of the features that are off ("Show the encrypted values"
     * while the encrypted columns are off, ISS00148; "Manage the AI workers" while they are off).
     *
     * @param array<mixed> $permissions
     * @return array<mixed>
     */
    protected static function withoutFeaturesOff(array $permissions): array
    {
        $hidden = static::hiddenPermissions();
        if (count($hidden) === 0) {
            return $permissions;
        }
        return collect($permissions)->filter(function ($permission) use ($hidden) {
            return !in_array($permission, $hidden, true);
        })->values()->toArray();
    }
}
