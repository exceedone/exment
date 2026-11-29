<?php

namespace Exceedone\Exment\Services\Document;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentIssuer;

/**
 * The values a sales document gets when it is saved with them empty (ISS02990, 4.2 of the
 * design): its number (DocumentNumbers: Q-202612-0001, INV-202612-0001...) and, for an
 * invoice, its due date (the payment term of the issuer: the end of the next month unless it is
 * set otherwise). A value written by a person or a plugin is never changed.
 *
 * Only for the tables of the sales pack below, only for the columns the table has, and only while
 * the feature document_layout is used (nothing is numbered while it is off). A number is given
 * when the document is saved, so two people who save at the same time get two numbers.
 */
class DocumentAutoValues
{
    /**
     * The tables of the sales pack: [the column of the number, the kind of document, the column of the date].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const NUMBERED = [
        'sales_quote' => ['quote_no', 'quote', 'quote_date'],
        'sales_order' => ['order_no', 'order', 'order_date'],
        'sales_delivery' => ['delivery_no', 'delivery', 'delivery_date'],
        'sales_invoice' => ['invoice_no', 'invoice', 'invoice_date'],
        'sales_receipt' => ['receipt_no', 'receipt', 'receipt_date'],
    ];

    /** the payment terms (of an issuer now; of a customer in a later step) */
    public const TERMS = ['next_month_end', 'next_next_month_end', 'month_end', 'days_30'];
    public const DEFAULT_TERM = 'next_month_end';

    /**
     * Fill the empty number and due date of a document being saved.
     */
    public static function fill(CustomValue $value): void
    {
        $table = $value->custom_table;
        $rule = self::NUMBERED[$table->table_name] ?? null;
        if ($rule === null || !DocumentLayouts::enabled()) {
            return;
        }
        [$numberColumn, $kind, $dateColumn] = $rule;
        $date = static::date($value->getValue($dateColumn));

        if (static::has($table, $numberColumn) && static::isEmpty($value->getValue($numberColumn))) {
            try {
                $value->setValue($numberColumn, DocumentNumbers::next($kind, null, $date ?? Carbon::now()));
            } catch (\Throwable $e) {
                // a wrong format in the settings: the document is saved without its number
                \Log::warning('[Exment] the number of a ' . $kind . ': ' . $e->getMessage());
            }
        }

        if ($kind === 'invoice' && $date !== null && static::has($table, 'due_date') && static::isEmpty($value->getValue('due_date'))) {
            $value->setValue('due_date', static::dueDate($date, static::term())->format('Y-m-d'));
        }
    }

    /**
     * The due date of an invoice of a date, by a payment term.
     */
    public static function dueDate(Carbon $date, string $term): Carbon
    {
        $date = $date->copy()->startOfDay();
        switch ($term) {
            case 'month_end':
                return $date->endOfMonth()->startOfDay();
            case 'next_next_month_end':
                return $date->startOfMonth()->addMonthsNoOverflow(2)->endOfMonth()->startOfDay();
            case 'days_30':
                return $date->addDays(30);
            default:
                return $date->startOfMonth()->addMonthNoOverflow()->endOfMonth()->startOfDay();
        }
    }

    /**
     * The payment term of the default issuer (the setting of the page of the issuer), or the end of the next month.
     */
    public static function term(): string
    {
        $issuer = DocumentIssuer::findByCode(null);
        $term = isset($issuer) ? array_get((array)($issuer->options ?? []), 'payment_term') : null;
        return is_string($term) && in_array($term, self::TERMS, true) ? $term : self::DEFAULT_TERM;
    }

    protected static function has(\Exceedone\Exment\Model\CustomTable $table, string $column): bool
    {
        return CustomColumn::getEloquent($column, $table) instanceof CustomColumn;
    }

    /**
     * @param mixed $value
     */
    protected static function isEmpty($value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * @param mixed $value
     */
    protected static function date($value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
