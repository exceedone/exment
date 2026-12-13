<?php

namespace Exceedone\Exment\Services\TemplateImportExport;

/**
 * The forms and views of a template are found by their suuid. When the suuid of one is used on
 * this site by a form or view of another table (the template was exported from this site and its
 * table renamed, or it was imported before under another table name), the imported one gets a new
 * suuid: it must not take over the other table's form or view (and add its columns to them).
 * This keeps the new suuids for the rest of the import, so what names the form or view by its
 * suuid (a menu, a dashboard box, a column, a notification) finds the imported one.
 */
class TemplateSuuids
{
    /**
     * @var array<string, array<string, string>> class => [suuid in the template => suuid given]
     */
    protected static $map = [];

    public static function reset(): void
    {
        static::$map = [];
    }

    public static function set(string $class, string $from, string $to): void
    {
        static::$map[ltrim($class, '\\')][$from] = $to;
    }

    /**
     * The suuid to look for: the one given on this import, or the one of the template.
     *
     * @param mixed $suuid
     * @return mixed
     */
    public static function get(string $class, $suuid)
    {
        if (!is_string($suuid) || $suuid === '') {
            return $suuid;
        }
        return static::$map[ltrim($class, '\\')][$suuid] ?? $suuid;
    }
}
