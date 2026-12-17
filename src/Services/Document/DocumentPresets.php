<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Model\DocumentLayout;

/**
 * The layouts Exment has for each kind of document (forms without templates, phase F4): a quote,
 * an order confirmation, a delivery note, an invoice and a receipt (4.4 of the design of ISS02990).
 * A preset is not saved by itself: it makes the definition of a layout for a table and its columns
 * (a "map" of what each column is), and createDraft saves it as a draft, which a person checks and
 * makes active. The words (the title, the labels) are the ones of the language of the site.
 *
 * The map: the columns of the table (number, date, due_date, valid_until, delivery_date, subject,
 * customer, customer_lines (a list), note, receipt_amount, receipt_for) and of its lines (lines:
 * the child table; line_name, line_quantity, line_unit, line_unit_price, line_amount, line_rate).
 * A column may be "<select_table column>.<column>" (the name of the customer). A part without its
 * columns is left out (no lines: no table of the lines and no tax).
 *
 * What the issuer shows follows the kind: the bank account on an invoice only. The registration
 * number on every kind: an invoice and a receipt need it (a qualified invoice; DocumentIssuerCheck
 * asks for it there and on a delivery note), a quote and an order print it when the issuer has one,
 * as many businesses do on all their documents (not needed there, so not asked for; a layout may
 * leave it out). The issuer is on the right of its row on every kind.
 */
class DocumentPresets
{
    public const KINDS = DocumentIssuerCheck::KINDS;

    public const VALUE_ROLES = ['number', 'date', 'due_date', 'valid_until', 'delivery_date', 'subject', 'customer', 'note', 'receipt_amount', 'receipt_for'];
    public const LINE_ROLES = ['line_name', 'line_quantity', 'line_unit', 'line_unit_price', 'line_amount', 'line_rate'];

    /** the dates of each kind, in their order (4.4: "the dates of the information") */
    protected const DATES = [
        'quote' => ['date', 'valid_until', 'delivery_date'],
        'order' => ['date', 'delivery_date'],
        'delivery' => ['delivery_date', 'date'],
        'invoice' => ['date', 'due_date'],
        'receipt' => ['date'],
    ];

    protected const ISSUER_FIELDS = [
        'quote' => ['name', 'postal_code', 'address', 'tel', 'email', 'registration_number'],
        'order' => ['name', 'postal_code', 'address', 'tel', 'email', 'registration_number'],
        'delivery' => ['name', 'postal_code', 'address', 'tel', 'registration_number'],
        'invoice' => ['name', 'postal_code', 'address', 'tel', 'email', 'registration_number'],
        'receipt' => ['name', 'postal_code', 'address', 'tel', 'registration_number'],
    ];

    /** the kinds whose seal is pressed over the name of the issuer, as a Japanese company seal is */
    protected const SEAL_OVER_NAME = ['invoice', 'receipt'];

    /** the columns of the lines of the sales pack (the quote, the order, the delivery note, the invoice) */
    protected const SALES_LINES = [
        'line_name' => 'item_name', 'line_quantity' => 'quantity', 'line_unit' => 'unit',
        'line_unit_price' => 'unit_price', 'line_amount' => 'amount', 'line_rate' => 'tax_rate',
    ];

    /**
     * The tables of the sales pack and what their columns are, for each kind (ISS02990, S2).
     *
     * @var array<string, array{0: string, 1: array<string, mixed>}>
     */
    public const SALES_PACK = [
        'quote' => ['sales_quote', ['number' => 'quote_no', 'date' => 'quote_date', 'valid_until' => 'valid_until', 'subject' => 'quote_title',
            'customer' => 'customer.customer_name', 'customer_lines' => ['customer.address'], 'note' => 'note', 'lines' => 'sales_quote_detail'] + self::SALES_LINES],
        'order' => ['sales_order', ['number' => 'order_no', 'date' => 'order_date', 'subject' => 'subject',
            'customer' => 'customer.customer_name', 'customer_lines' => ['customer.address'], 'note' => 'note', 'lines' => 'sales_order_detail'] + self::SALES_LINES],
        'delivery' => ['sales_delivery', ['number' => 'delivery_no', 'delivery_date' => 'delivery_date', 'subject' => 'subject',
            'customer' => 'customer.customer_name', 'customer_lines' => ['customer.address'], 'note' => 'note', 'lines' => 'sales_delivery_detail'] + self::SALES_LINES],
        'invoice' => ['sales_invoice', ['number' => 'invoice_no', 'date' => 'invoice_date', 'due_date' => 'due_date', 'subject' => 'subject',
            'customer' => 'customer.customer_name', 'customer_lines' => ['customer.address'], 'note' => 'note', 'lines' => 'sales_invoice_detail'] + self::SALES_LINES],
        'receipt' => ['sales_receipt', ['number' => 'receipt_no', 'date' => 'receipt_date', 'receipt_amount' => 'amount', 'receipt_for' => 'receipt_for',
            'customer' => 'customer.customer_name', 'note' => 'note']],
    ];

    /**
     * The drafts of the documents of the sales pack: one for each kind whose table the site has and
     * that has no layout yet (a person checks them and makes them active).
     *
     * @return array<int, DocumentLayout> the drafts made
     */
    public static function createSalesPackDrafts(?LayoutColumns $columns = null): array
    {
        $columns ??= new ExmentLayoutColumns();
        $made = [];
        // in the language of the site (APP_LOCALE), not of the person who pressed the button: the
        // names of the layouts and the words printed are the site's
        $before = app()->getLocale();
        app()->setLocale(\Exceedone\Exment\Model\Menu::siteLocale());
        try {
            foreach (self::SALES_PACK as $kind => [$table, $map]) {
                if (!$columns->tableExists($table)) {
                    continue;
                }
                $tableId = \Exceedone\Exment\Model\CustomTable::getEloquent($table)?->id;
                if ($tableId === null || DocumentLayout::query()->where('custom_table_id', $tableId)->exists()) {
                    continue;
                }
                $made[] = static::createDraft($kind, $table, $map, null, [], $columns);
            }
        } finally {
            app()->setLocale($before);
        }
        return $made;
    }

    /**
     * Whether the site has a table of the sales pack without a layout (the button of the page).
     */
    public static function salesPackWithoutDrafts(?LayoutColumns $columns = null): bool
    {
        $columns ??= new ExmentLayoutColumns();
        foreach (self::SALES_PACK as [$table]) {
            $tableId = $columns->tableExists($table) ? \Exceedone\Exment\Model\CustomTable::getEloquent($table)?->id : null;
            if ($tableId !== null && !DocumentLayout::query()->where('custom_table_id', $tableId)->exists()) {
                return true;
            }
        }
        return false;
    }

    /**
     * The definition of a layout of the kind for the table.
     *
     * @param array<string, mixed> $map what each column is (see the class)
     * @param array<string, mixed> $options seal (bool, default true), font (embedded / cid0jp)
     * @return array<string, mixed>
     * @throws \InvalidArgumentException an unknown kind, or a value of the map that is not a column name
     */
    public static function definition(string $kind, string $table, array $map, array $options = []): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown kind of document: {$kind}");
        }
        $map = static::checkedMap($map);
        $t = fn (string $key, array $params = []) => strval(exmtrans("document_layout.presets.{$key}", $params));
        $value = fn (string $role) => isset($map[$role]) ? '@value.' . $map[$role] : null;
        $row = fn (string $role) => isset($map[$role]) ? '@row.' . $map[$role] : null;
        $title = $t("titles.{$kind}");

        // the left: to whom, and the dates, the number, the subject
        $left = [];
        if (isset($map['customer'])) {
            $addressee = ['type' => 'addressee', 'name' => $value('customer')];
            if ($t('suffix') !== '') {
                // 御中 (not in every language)
                $addressee['suffix'] = $t('suffix');
            }
            $lines = array_values(array_filter((array)($map['customer_lines'] ?? []), 'is_string'));
            if ($lines !== []) {
                $addressee['lines'] = array_map(fn ($column) => '@value.' . $column, array_slice($lines, 0, 6));
            }
            $left[] = $addressee;
        }
        $fields = [];
        if (isset($map['number'])) {
            $fields[] = ['label' => $t("number.{$kind}"), 'value' => $value('number')];
        }
        foreach (self::DATES[$kind] as $role) {
            if (isset($map[$role])) {
                $fields[] = ['label' => $t($role === 'date' ? "date.{$kind}" : $role), 'value' => $value($role), 'format' => 'date_ja'];
            }
        }
        if (isset($map['subject'])) {
            $fields[] = ['label' => $t('subject'), 'value' => $value('subject')];
        }
        if ($fields !== []) {
            $left[] = ['type' => 'fields', 'items' => $fields];
        }

        // the right: the issuer, and its seal (over the name on an invoice and a receipt)
        $overName = boolval($options['seal'] ?? true) && in_array($kind, self::SEAL_OVER_NAME, true) && boolval($options['seal_over_name'] ?? true);
        // the issuer on the right on every kind (with the seal over the name, its name ends where the seal is)
        $right = [['type' => 'issuer', 'show' => self::ISSUER_FIELDS[$kind], 'align' => 'right']];
        if (boolval($options['seal'] ?? true)) {
            $right[] = $overName
                ? ['type' => 'seal', 'width_mm' => 12, 'overlap' => true, 'offset_x_mm' => 0, 'offset_y_mm' => 0, 'opacity' => 75]
                : ['type' => 'seal', 'width_mm' => 18, 'align' => 'right'];
        }

        $blocks = [
            // the logo of the issuer, at the top on the right (nothing when there is none)
            ['type' => 'issuer', 'show' => ['logo'], 'align' => 'right'],
            ['type' => 'title', 'text' => $title, 'size' => 'large'],
        ];
        $blocks[] = $left === [] ? ['type' => 'two_columns', 'left' => [['type' => 'spacer', 'height_mm' => 1]], 'right' => $right]
            : ['type' => 'two_columns', 'left' => $left, 'right' => $right];

        $hasLines = isset($map['lines'], $map['line_amount']);
        $hasTax = $hasLines && isset($map['line_rate']);
        if ($kind === 'receipt') {
            if (isset($map['receipt_amount'])) {
                $blocks[] = ['type' => 'total', 'label' => $t('total.receipt'), 'value' => $value('receipt_amount'), 'format' => 'yen'];
            } elseif ($hasTax) {
                $blocks[] = ['type' => 'total', 'label' => $t('total.receipt'), 'value' => '@tax.total_with_tax', 'format' => 'yen'];
            }
            if (isset($map['receipt_for'])) {
                $blocks[] = ['type' => 'note', 'label' => $t('receipt_for'), 'value' => $value('receipt_for')];
            }
            $blocks[] = ['type' => 'text', 'text' => $t('receipt_text')];
        } elseif ($hasTax) {
            $blocks[] = ['type' => 'total', 'label' => $t("total.{$kind}"), 'value' => '@tax.total_with_tax', 'format' => 'yen'];
        }

        if ($hasLines) {
            $columns = [['label' => $t('line.no'), 'value' => '@row.no', 'align' => 'center', 'width' => 6]];
            foreach ([
                'line_name' => ['line.name', null, 'left', null],
                'line_quantity' => ['line.quantity', 'number', 'right', 10],
                'line_unit' => ['line.unit', null, 'center', 8],
                'line_unit_price' => ['line.unit_price', 'yen', 'right', 14],
                'line_amount' => ['line.amount', 'yen', 'right', 14],
                'line_rate' => ['line.rate', 'tax_mark', 'center', 8],
            ] as $role => [$label, $format, $align, $width]) {
                if (!isset($map[$role])) {
                    continue;
                }
                $column = ['label' => $t($label), 'value' => $row($role), 'align' => $align];
                if (isset($format)) {
                    $column['format'] = $format;
                }
                if (isset($width)) {
                    $column['width'] = $width;
                }
                $columns[] = $column;
            }
            $blocks[] = ['type' => 'items', 'source' => '@loop.' . $map['lines'], 'columns' => $columns];
            if ($hasTax && $kind !== 'receipt') {
                // the subtotal, the tax and the total under the lines; the tax of each rate under them
                $blocks[] = ['type' => 'two_columns',
                    'left' => [['type' => 'spacer', 'height_mm' => 1]],
                    'right' => [['type' => 'fields', 'border' => true, 'items' => [
                        ['label' => $t('sum.subtotal'), 'value' => '@tax.subtotal', 'format' => 'yen'],
                        ['label' => $t('sum.tax'), 'value' => '@tax.tax', 'format' => 'yen'],
                        ['label' => $t('sum.total'), 'value' => '@tax.total_with_tax', 'format' => 'yen'],
                    ]]],
                ];
                $blocks[] = ['type' => 'tax_summary', 'source' => '@loop.' . $map['lines'], 'amount' => $row('line_amount'), 'rate' => $row('line_rate')];
            }
        }
        if ($kind === 'receipt' && $hasTax && !isset($map['receipt_amount'])) {
            $blocks[] = ['type' => 'tax_summary', 'source' => '@loop.' . $map['lines'], 'amount' => $row('line_amount'), 'rate' => $row('line_rate')];
        }

        if ($kind === 'invoice') {
            $blocks[] = ['type' => 'issuer', 'show' => ['bank_account']];
        }
        if (isset($map['note'])) {
            $blocks[] = ['type' => 'note', 'label' => $t('note'), 'value' => $value('note')];
        }

        $definition = [
            'schema' => DocumentLayoutSchema::VERSION,
            'table' => $table,
            'paper' => ['size' => 'A4', 'orientation' => 'P', 'margin_mm' => 15],
            // the language its words were written in: the fixed words follow it (ISS02999)
            'locale' => in_array(app()->getLocale(), DocumentLayoutSchema::LOCALES, true) ? app()->getLocale() : 'ja',
            'file_name' => $title . '_{' . ($value('number') ?? '@value.id') . '}',
            'blocks' => $blocks,
        ];
        if (isset($options['font']) && in_array($options['font'], DocumentLayoutSchema::FONTS, true)) {
            $definition['font'] = $options['font'];
        }
        return $definition;
    }

    /**
     * Save the preset as a draft of the table (a person makes it active).
     *
     * @param array<string, mixed> $map
     * @param array<string, mixed> $options
     * @throws DocumentLayoutException the feature is off, or the columns of the map are not of the table
     */
    public static function createDraft(string $kind, string $table, array $map, ?string $name = null, array $options = [], ?LayoutColumns $columns = null): DocumentLayout
    {
        $definition = static::definition($kind, $table, static::columnsThere($table, $map, $columns ?? new ExmentLayoutColumns()), $options);
        $title = strval(exmtrans("document_layout.presets.titles.{$kind}"));
        return DocumentLayouts::saveDraft([
            'name' => $name ?? $title,
            'button_label' => $title,
            'definition' => $definition,
        ], DocumentLayout::SOURCE_SCREEN, null, $columns);
    }

    /**
     * The map without the columns the tables do not have: a sales pack of a site may lack the
     * quantity, the unit or the unit price of its lines, and those parts are then not printed.
     *
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    public static function columnsThere(string $table, array $map, LayoutColumns $columns): array
    {
        $there = function (string $owner, string $column) use ($columns): bool {
            $parts = explode('.', $column, 2);
            if (!$columns->columnExists($owner, $parts[0])) {
                return false;
            }
            if (!isset($parts[1])) {
                return true;
            }
            $target = $columns->selectTargetTable($owner, $parts[0]);
            return $target !== null && $columns->columnExists($target, $parts[1]);
        };
        $lines = isset($map['lines']) && is_string($map['lines']) && $columns->isChildTable($table, $map['lines']) ? $map['lines'] : null;
        $kept = [];
        foreach ($map as $role => $column) {
            if ($role === 'lines') {
                if ($lines !== null) {
                    $kept[$role] = $lines;
                }
            } elseif ($role === 'customer_lines') {
                $kept[$role] = array_values(array_filter((array)$column, fn ($item) => is_string($item) && $there($table, $item)));
            } elseif (in_array($role, self::LINE_ROLES, true)) {
                if ($lines !== null && is_string($column) && $there($lines, $column)) {
                    $kept[$role] = $column;
                }
            } elseif (is_string($column) && $there($table, $column)) {
                $kept[$role] = $column;
            }
        }
        return $kept;
    }

    /**
     * Only names of columns (and "<column>.<column>"): a map is never a way to write a reference
     * of another kind (@tax, @issuer) or anything else.
     *
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    protected static function checkedMap(array $map): array
    {
        $name = '/^' . DocumentLayoutSchema::NAME_PATTERN . '(\.' . DocumentLayoutSchema::NAME_PATTERN . ')?$/';
        $checked = [];
        foreach ($map as $role => $column) {
            if ($role === 'customer_lines') {
                $list = is_array($column) ? array_values($column) : [];
                foreach ($list as $item) {
                    if (!is_string($item) || preg_match($name, $item) !== 1) {
                        throw new \InvalidArgumentException("Not a column: {$role}");
                    }
                }
                $checked[$role] = $list;
                continue;
            }
            if (!in_array($role, array_merge(self::VALUE_ROLES, self::LINE_ROLES, ['lines']), true)) {
                throw new \InvalidArgumentException("Unknown part of a document: {$role}");
            }
            if ($column === null || $column === '') {
                continue;
            }
            $pattern = $role === 'lines' || in_array($role, self::LINE_ROLES, true) ? '/^' . DocumentLayoutSchema::NAME_PATTERN . '$/' : $name;
            if (!is_string($column) || preg_match($pattern, $column) !== 1) {
                throw new \InvalidArgumentException("Not a column: {$role}");
            }
            $checked[$role] = $column;
        }
        return $checked;
    }
}
