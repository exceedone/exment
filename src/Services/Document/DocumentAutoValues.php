<?php

namespace Exceedone\Exment\Services\Document;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentIssuer;

/**
 * The values a sales document gets when it is saved (ISS02990):
 *
 * - its number when it is empty (DocumentNumbers: Q-202612-0001, INV-202612-0001...) and, for an
 *   invoice, its due date when it is empty: from the closing day and the payment term of its
 *   customer, else the payment term of the issuer (the end of the next month unless it is set
 *   otherwise). A number or a due date written by a person or a plugin is never changed.
 * - the amount of a line: always the quantity × the unit price, in yen, rounded as TaxSummary
 *   rounds (toward zero), however the line is saved (the screen, the API, a plugin, an import).
 *   An amount sent that is not that one is replaced, and written to the log (an import goes on).
 *   A line without a quantity or a unit price (a line of text) keeps its amount.
 * - the subtotal, the tax and the total of a document: from all its lines (TaxSummary, once by
 *   rate), when the document is saved and when one of its lines is saved or deleted.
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

    /** the payment terms (of an issuer, or of a customer: sales_customer.payment_term) */
    public const TERMS = ['next_month_end', 'next_next_month_end', 'month_end', 'days_30'];
    public const DEFAULT_TERM = 'next_month_end';

    /**
     * The tables of the lines and their documents.
     *
     * @var array<string, string>
     */
    public const LINES = [
        'sales_quote_detail' => 'sales_quote',
        'sales_order_detail' => 'sales_order',
        'sales_delivery_detail' => 'sales_delivery',
        'sales_invoice_detail' => 'sales_invoice',
    ];

    /**
     * Fill the values of a document or a line being saved.
     */
    public static function fill(CustomValue $value): void
    {
        $table = $value->custom_table;
        if (array_key_exists($table->table_name, self::LINES)) {
            static::lineAmount($value);
            return;
        }
        if (in_array($table->table_name, self::LINES, true) && $value->exists) {
            static::setTotals($value);
        }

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
            [$term, $closing] = static::termOf($value);
            $value->setValue('due_date', static::dueDate($date, $term, $closing)->format('Y-m-d'));
        }
    }

    /**
     * After a line was saved or deleted: the totals of its document again (saved without its
     * events: no plugin, no notice, no revision for a total that follows its lines).
     */
    public static function afterLine(CustomValue $line): void
    {
        $header = self::LINES[$line->custom_table->table_name] ?? null;
        if ($header === null || $line->parent_type !== $header || !is_numeric($line->parent_id)) {
            return;
        }
        $table = \Exceedone\Exment\Model\CustomTable::getEloquent($header);
        $document = $table?->getValueModel()->newQuery()
            ->withoutGlobalScope(\Exceedone\Exment\Model\CustomValueModelScope::class)
            ->find(intval($line->parent_id));
        if (!$document instanceof CustomValue) {
            return;
        }
        if (static::setTotals($document) && $document->isDirty()) {
            $document->disable_saving_event(true)->disable_saved_event(true)->save();
        }
    }

    /**
     * The amount of a line: the quantity × the unit price (a sent amount that differs is replaced and logged).
     */
    protected static function lineAmount(CustomValue $line): void
    {
        $table = $line->custom_table;
        if (!static::has($table, 'amount') || !static::has($table, 'quantity') || !static::has($table, 'unit_price')) {
            return;
        }
        $quantity = $line->getValue('quantity');
        $price = $line->getValue('unit_price');
        if (!is_numeric($quantity) || !is_numeric($price)) {
            return;
        }
        $amount = static::multiply($quantity, $price);
        $sent = $line->getValue('amount');
        if (!static::isEmpty($sent) && (!is_numeric($sent) || (int)round((float)$sent) !== $amount)) {
            \Log::warning('[Exment] the amount of a line of ' . $table->table_name . ' (id ' . ($line->id ?? 'new') . ') was '
                . json_encode($sent) . ', not the quantity × the unit price: ' . $amount . ' is kept');
        }
        $line->setValue('amount', $amount);
    }

    /**
     * The quantity (up to 2 decimals) × the unit price (yen), in yen, rounded toward zero as TaxSummary rounds.
     *
     * @param int|float|string $quantity
     * @param int|float|string $price
     */
    public static function multiply($quantity, $price): int
    {
        $hundredths = (int)round((float)$quantity * 100);
        $product = $hundredths * (int)round((float)$price);
        $sign = $product < 0 ? -1 : 1;
        return $sign * intdiv(abs($product), 100);
    }

    /**
     * The subtotal, the tax and the total of a document from all its lines (whoever saves it).
     * Whether something was set.
     */
    public static function setTotals(CustomValue $document): bool
    {
        $table = $document->custom_table;
        $child = array_search($table->table_name, self::LINES, true);
        if (!is_string($child) || !$document->exists || !static::has($table, 'total')) {
            return false;
        }
        $lineTable = \Exceedone\Exment\Model\CustomTable::getEloquent($child);
        if (!$lineTable instanceof \Exceedone\Exment\Model\CustomTable) {
            return false;
        }
        $lines = [];
        $rows = $lineTable->getValueModel()->newQuery()
            ->withoutGlobalScope(\Exceedone\Exment\Model\CustomValueModelScope::class)
            ->where('parent_id', $document->id)->where('parent_type', $table->table_name)
            ->orderBy('id')->get();
        foreach ($rows as $row) {
            if (!$row instanceof CustomValue) {
                continue;
            }
            $amount = $row->getValue('amount');
            $rate = $row->getValue('tax_rate');
            if (static::isEmpty($amount)) {
                continue;
            }
            $lines[] = ['amount' => (int)round((float)$amount), 'rate' => is_numeric($rate) ? (int)$rate : 0];
        }
        try {
            $summary = TaxSummary::calculate($lines, TaxSummary::ROUNDING_FLOOR, $document->getValue('price_mode') === 'inclusive');
        } catch (\InvalidArgumentException $e) {
            \Log::warning('[Exment] the totals of ' . $table->table_name . ' (id ' . $document->id . '): ' . $e->getMessage());
            return false;
        }
        $values = ['total' => $summary->total()];
        if (static::has($table, 'subtotal')) {
            $values['subtotal'] = $summary->subtotal();
        }
        if (static::has($table, 'tax')) {
            $values['tax'] = $summary->tax();
        }
        $document->setValue($values);
        return true;
    }

    /**
     * The payment term and the closing day of the customer of an invoice, else the term of the issuer (closing: the end of the month).
     *
     * @return array{0: string, 1: string}
     */
    public static function termOf(CustomValue $invoice): array
    {
        $customer = static::has($invoice->custom_table, 'customer') ? $invoice->getValue('customer') : null;
        if ($customer instanceof CustomValue) {
            $term = $customer->getValue('payment_term');
            $closing = $customer->getValue('closing_day');
            if (is_string($term) && in_array($term, self::TERMS, true)) {
                return [$term, is_string($closing) || is_numeric($closing) ? strval($closing) : 'end'];
            }
        }
        return [static::term(), 'end'];
    }

    /**
     * The closing date of a date: the end of its month ("end"), or the day n of its month when the
     * date is on it or before, else of the next month.
     */
    public static function closingDate(Carbon $date, string $closing): Carbon
    {
        $date = $date->copy()->startOfDay();
        if (!ctype_digit($closing) || (int)$closing < 1 || (int)$closing > 28) {
            return $date->endOfMonth()->startOfDay();
        }
        $day = (int)$closing;
        if ($date->day <= $day) {
            return $date->setDay($day);
        }
        return $date->startOfMonth()->addMonthNoOverflow()->setDay($day);
    }

    /**
     * The due date of an invoice of a date, by a payment term, from the closing date.
     */
    public static function dueDate(Carbon $date, string $term, string $closing = 'end'): Carbon
    {
        $date = static::closingDate($date, $closing);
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
