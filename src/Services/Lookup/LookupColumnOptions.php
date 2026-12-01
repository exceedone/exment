<?php

namespace Exceedone\Exment\Services\Lookup;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Services\Features;

/**
 * The options of a text column for the lookups, and what they give to its box in the form of a
 * record (address_lookup.js reads them):
 *
 * - postal_lookup: the column is a postal code. Its targets (postal_target_*): the columns of
 *   the same table the address fills
 * - corporate_lookup: a button searches the company of the name or the number in the column.
 *   corporate_lookup_type: what the column holds (name, number); corporate_target_*: the columns
 *   filled with the company chosen
 * - invoice_check: the column is an invoice registration number, checked when the data is
 *   saved; invoice_check_mode: warn (the default) or block; invoice_name_column: the name to
 *   compare with the one registered
 *
 * The options are shown while their feature is used, or when the column has them already (so
 * that they are kept, and can be turned off).
 */
class LookupColumnOptions
{
    /** The kinds of the columns a lookup may fill. */
    public const TARGET_TYPES = [ColumnType::TEXT, ColumnType::TEXTAREA, ColumnType::SELECT, ColumnType::SELECT_VALTEXT];

    /**
     * @param mixed $form the form of the options (embeds)
     */
    public static function setOptionForm($form, ?CustomColumn $column): void
    {
        $columns = static::targetColumns($column);
        $has = function (string $option) use ($column): bool {
            return isset($column) && boolval($column->getOption($option));
        };

        if (Features::enabled(Lookup::POSTAL_FEATURE) || $has(Lookup::OPTION_POSTAL)) {
            $form->switchbool(Lookup::OPTION_POSTAL, exmtrans('lookup.column.postal_lookup'))
                ->attribute(['data-filtertrigger' => true])
                ->help(exmtrans('lookup.column.postal_lookup_help'));
            foreach (array_keys(Lookup::POSTAL_TARGETS) as $option) {
                $form->select($option, exmtrans('lookup.column.' . $option))
                    ->options($columns)
                    ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'options_' . Lookup::OPTION_POSTAL, 'value' => '1'])]);
            }
        }

        if (Features::enabled(Lookup::CORPORATE_FEATURE) || $has(Lookup::OPTION_CORPORATE)) {
            $form->switchbool(Lookup::OPTION_CORPORATE, exmtrans('lookup.column.corporate_lookup'))
                ->attribute(['data-filtertrigger' => true])
                ->help(exmtrans('lookup.column.corporate_lookup_help'));
            $form->select('corporate_lookup_type', exmtrans('lookup.column.corporate_lookup_type'))
                ->options([
                    'name' => exmtrans('lookup.column.corporate_lookup_type_options.name'),
                    'number' => exmtrans('lookup.column.corporate_lookup_type_options.number'),
                ])
                ->default('name')
                ->disableClear()
                ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'options_' . Lookup::OPTION_CORPORATE, 'value' => '1'])]);
            foreach (array_keys(Lookup::CORPORATE_TARGETS) as $option) {
                $form->select($option, exmtrans('lookup.column.' . $option))
                    ->options($columns)
                    ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'options_' . Lookup::OPTION_CORPORATE, 'value' => '1'])]);
            }
        }

        if (Features::enabled(Lookup::INVOICE_FEATURE) || $has(Lookup::OPTION_INVOICE)) {
            $form->switchbool(Lookup::OPTION_INVOICE, exmtrans('lookup.column.invoice_check'))
                ->attribute(['data-filtertrigger' => true])
                ->help(exmtrans('lookup.column.invoice_check_help'));
            $form->select('invoice_check_mode', exmtrans('lookup.column.invoice_check_mode'))
                ->options([
                    Lookup::INVOICE_MODE_WARN => exmtrans('lookup.column.invoice_check_mode_options.warn'),
                    Lookup::INVOICE_MODE_BLOCK => exmtrans('lookup.column.invoice_check_mode_options.block'),
                ])
                ->default(Lookup::INVOICE_MODE_WARN)
                ->disableClear()
                ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'options_' . Lookup::OPTION_INVOICE, 'value' => '1'])]);
            $form->select('invoice_name_column', exmtrans('lookup.column.invoice_name_column'))
                ->options($columns)
                ->help(exmtrans('lookup.column.invoice_name_column_help'))
                ->attribute(['data-filter' => json_encode(['parent' => 1, 'key' => 'options_' . Lookup::OPTION_INVOICE, 'value' => '1'])]);
        }
    }

    /**
     * The columns of the same table a lookup may fill (name => the name shown), the column itself
     * left out.
     *
     * @return array<string, string>
     */
    public static function targetColumns(?CustomColumn $column): array
    {
        $table = isset($column) ? $column->custom_table_cache : null;
        if (!isset($table)) {
            return [];
        }
        $list = [];
        foreach ($table->custom_columns_cache as $custom_column) {
            if (isset($column->id) && $custom_column->id == $column->id) {
                continue;
            }
            if (!in_array($custom_column->column_type, static::TARGET_TYPES, true)) {
                continue;
            }
            $list[strval($custom_column->column_name)] = strval($custom_column->column_view_name);
        }
        return $list;
    }

    /**
     * The attributes of the box of the column in the form of a record: what to fill, for the
     * script. None while the feature is not used, or the user may not use it.
     *
     * @return array<string, string>
     */
    public static function fieldAttributes(CustomColumn $column): array
    {
        $attributes = [];
        if (boolval($column->getOption(Lookup::OPTION_POSTAL)) && Features::allowed(Lookup::POSTAL_FEATURE)) {
            $attributes['data-exment-postal'] = static::json(static::targets($column, Lookup::POSTAL_TARGETS));
        }
        if (boolval($column->getOption(Lookup::OPTION_CORPORATE)) && Lookup::corporateEnabled() && Features::allowed(Lookup::CORPORATE_FEATURE)) {
            $attributes['data-exment-corporate'] = static::json([
                'type' => $column->getOption('corporate_lookup_type') === 'number' ? 'number' : 'name',
                'targets' => static::targets($column, Lookup::CORPORATE_TARGETS),
            ]);
        }
        return $attributes;
    }

    /**
     * @param array<string, string> $definitions option => what
     * @return array<string, string> what => the column name
     */
    protected static function targets(CustomColumn $column, array $definitions): array
    {
        $targets = [];
        foreach ($definitions as $option => $what) {
            $name = $column->getOption($option);
            if (is_string($name) && preg_match('/\A[A-Za-z0-9_\-]+\z/', $name) === 1) {
                $targets[$what] = $name;
            }
        }
        return $targets;
    }

    /**
     * @param array<string, mixed> $value
     */
    protected static function json(array $value): string
    {
        return strval(json_encode($value, JSON_UNESCAPED_UNICODE));
    }
}
