<?php

namespace Exceedone\Exment\Enums;

class TemplateExportTarget extends EnumBase
{
    public const TABLE = 'table';
    public const MENU = 'menu';
    public const DASHBOARD = 'dashboard';
    public const ROLE_GROUP = 'role_group';
    public const PUBLIC_FORM = 'public_form';
    public const WORKFLOW = 'workflow';
    public const NOTIFY = 'notify';
    /** The plugins (TemplatePlugins): only while the feature template_plugins is on. */
    public const PLUGIN = 'plugin';

    // @phpstan-ignore-next-line
    public static function TEMPLATE_EXPORT_OPTIONS()
    {
        return [
            static::TABLE,
            static::MENU,
            static::DASHBOARD,
            static::ROLE_GROUP,
            static::WORKFLOW,
            static::NOTIFY,
        ];
    }

    /**
     * The targets on the export page: the plugins only while the feature is on.
     *
     * @return array<int, string>
     */
    public static function exportOptions(): array
    {
        $options = static::TEMPLATE_EXPORT_OPTIONS();
        if (\Exceedone\Exment\Services\TemplateImportExport\TemplatePlugins::enabled()) {
            $options[] = static::PLUGIN;
        }
        return $options;
    }
}
