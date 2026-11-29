<?php

namespace Exceedone\Exment\Services\Lookup;

use Exceedone\Exment\Model\CustomColumn;

/**
 * The check of an invoice registration number when the data is saved (the option of a text
 * column, while the feature is used; Validator\InvoiceNumberRule):
 *
 * - the form: "T" and 13 digits
 * - registered now (the Web-API of the invoice issuer publication site), not cancelled nor ended
 * - registered as the name of the record (a column of the same table, when it is chosen): the
 *   width, the spaces and "（株）" / "株式会社" do not count
 *
 * A problem found is "certain"; a check that could not be made (no application ID, the Web-API
 * did not answer) is not, and it never stops a save. The check digit is the one of the corporate
 * number for a company: when the Web-API cannot be asked, a wrong one is a warning only (the
 * numbers of the sole proprietors are other numbers, the Web-API decides for them).
 */
class InvoiceCheck
{
    /** @var array<string, bool> the warnings already shown in this request */
    protected static array $warned = [];

    /** @var int the depth of the batch saves running (batch()) */
    protected static int $batch = 0;

    /**
     * Runs the callback as a batch save (an import, a save of many records by the API, a
     * synchronization): the rules made in it do not ask the Web-API, unless the number of a
     * record changes (InvoiceNumberRule).
     *
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    public static function batch(\Closure $callback): mixed
    {
        static::$batch++;
        try {
            return $callback();
        } finally {
            static::$batch--;
        }
    }

    /**
     * Whether the saves now are a batch: in batch(), or in the console (a batch of a plugin, a
     * job of the queue, a command), not in the tests.
     */
    public static function inBatch(): bool
    {
        if (static::$batch > 0) {
            return true;
        }
        return app()->runningInConsole() && !app()->runningUnitTests();
    }

    /**
     * The problem of a number (its message, and whether it is certain); null: none.
     * Not online: the Web-API is not asked (the form and the check digit only).
     *
     * @return array{0: string, 1: bool}|null
     */
    public static function check(string $value, ?string $name = null, ?NtaClient $client = null, bool $online = true): ?array
    {
        if (!Lookup::invoiceEnabled()) {
            return null;
        }
        $number = Lookup::normalizeInvoiceNumber($value);
        if ($number === null) {
            return [strval(exmtrans('lookup.invoice.invalid_format')), true];
        }
        if (!$online) {
            // a wrong check digit is a warning only (a number of a sole proprietor may have another one)
            if (!Lookup::invoiceCheckDigitOk($number)) {
                return [strval(exmtrans('lookup.invoice.check_digit', ['number' => $number])), false];
            }
            return null;
        }
        try {
            $client = $client ?? NtaClient::fromSettings();
            $result = $client->checkInvoice($number);
        } catch (LookupException $ex) {
            // not asked: the check digit only (a number of a sole proprietor may have another one)
            if (!Lookup::invoiceCheckDigitOk($number)) {
                return [strval(exmtrans('lookup.invoice.check_digit', ['number' => $number])), false];
            }
            return [strval(exmtrans('lookup.invoice.not_checked', ['reason' => Lookup::errorMessage($ex)])), false];
        }
        if (!$result['found']) {
            return [static::withNotice(exmtrans('lookup.invoice.not_found', ['number' => $number])), true];
        }
        if (!$result['registered']) {
            $date = $result['disposal_date'] !== '' ? $result['disposal_date'] : $result['expire_date'];
            return [static::withNotice(exmtrans('lookup.invoice.not_registered', ['number' => $number, 'date' => $date])), true];
        }
        if (!is_nullorempty($name) && !static::sameName(strval($name), $result['name'])) {
            return [static::withNotice(exmtrans('lookup.invoice.name_mismatch', ['number' => $number, 'name' => $result['name']])), true];
        }
        return null;
    }

    /**
     * A message made from what the Web-API answered, with the source of the information that
     * the terms of use of the Web-API (article 6) ask to show.
     */
    public static function withNotice(mixed $message): string
    {
        return strval($message) . ' ' . strval(exmtrans('lookup.notice.invoice'));
    }

    /**
     * Whether two names are the one of the same company (one in the other, after the width,
     * the spaces and the kind written short made the same).
     */
    public static function sameName(string $a, string $b): bool
    {
        $a = Lookup::comparableName($a);
        $b = Lookup::comparableName($b);
        if ($a === '' || $b === '') {
            return true;
        }
        return $a === $b || str_contains($a, $b) || str_contains($b, $a);
    }

    public static function blocks(CustomColumn $column): bool
    {
        return $column->getOption('invoice_check_mode') === Lookup::INVOICE_MODE_BLOCK;
    }

    /**
     * A warning shown with the page after the save (once a request for a message).
     */
    public static function warn(CustomColumn $column, string $message): void
    {
        $text = strval($column->column_view_name) . ': ' . $message;
        if (array_key_exists($text, static::$warned)) {
            return;
        }
        static::$warned[$text] = true;
        try {
            // not a toastr: the form puts its own toastr ("saved") after this and the session keeps
            // one toastr only, so the warning was lost. A warning box on the page after the save
            session()->flash('warning', new \Illuminate\Support\MessageBag([
                'title' => strval(exmtrans('lookup.features.invoice')),
                'message' => implode(' / ', array_keys(static::$warned)),
            ]));
        } catch (\Throwable $ex) {
            // without a session (the API, the console): nothing is shown
        }
    }

    public static function reset(): void
    {
        static::$warned = [];
    }
}
