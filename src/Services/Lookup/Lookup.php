<?php

namespace Exceedone\Exment\Services\Lookup;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;

/**
 * The postal code, the corporate number and the invoice registration number, typed in a form:
 *
 * - the postal code fills the prefecture, the city and the town of the record (and an address
 *   typed in part gives its postal code). From the data of Japan Post kept on the server
 *   (PostalImporter: KEN_ALL, and the offices when chosen) or from the API of Japan Post
 *   (JapanPostApiClient), as the administrator chooses.
 * - the name or the corporate number of a company: the Web-API of the National Tax Agency
 *   (NtaClient), from the server only, and its answer fills the columns chosen.
 * - the invoice registration number ("T" and 13 digits): its check digit, and whether it is
 *   registered (the Web-API of the invoice registry) when the data is saved.
 *
 * Each is a feature (off until a system administrator turns it on). The application ID of the
 * National Tax Agency and the secret of the Japan Post API are system settings, kept encrypted
 * and never shown again; the browser never gets them: it asks the server (LookupController).
 */
class Lookup
{
    public const POSTAL_FEATURE = 'postal_lookup';
    public const CORPORATE_FEATURE = 'corporate_lookup';
    public const INVOICE_FEATURE = 'invoice_check';

    /** Where the postal codes are looked up. */
    public const SOURCE_LOCAL = 'local';
    public const SOURCE_JAPANPOST_API = 'japanpost_api';

    /** The options of a text column. */
    public const OPTION_POSTAL = 'postal_lookup';
    public const OPTION_CORPORATE = 'corporate_lookup';
    public const OPTION_INVOICE = 'invoice_check';

    /** The columns a postal code fills (option => what of the address). */
    public const POSTAL_TARGETS = [
        'postal_target_pref' => 'prefecture',
        'postal_target_city' => 'city',
        'postal_target_town' => 'town',
        'postal_target_address' => 'address',
    ];

    /** The columns a company found fills (option => what of the company). */
    public const CORPORATE_TARGETS = [
        'corporate_target_name' => 'name',
        'corporate_target_furigana' => 'furigana',
        'corporate_target_number' => 'number',
        'corporate_target_postal' => 'postal_code',
        'corporate_target_pref' => 'prefecture',
        'corporate_target_city' => 'city',
        'corporate_target_street' => 'street',
        'corporate_target_address' => 'address',
    ];

    /** The check of an invoice number on save: a warning, or an error that stops the save. */
    public const INVOICE_MODE_WARN = 'warn';
    public const INVOICE_MODE_BLOCK = 'block';

    public static function postalEnabled(): bool
    {
        return Features::enabled(static::POSTAL_FEATURE);
    }

    public static function corporateEnabled(): bool
    {
        return Features::enabled(static::CORPORATE_FEATURE) && static::ntaAppId() !== null;
    }

    public static function invoiceEnabled(): bool
    {
        return Features::enabled(static::INVOICE_FEATURE);
    }

    /** Whether one of the three is used (the page of the settings is shown then). */
    public static function anyEnabled(): bool
    {
        return Features::enabled(static::POSTAL_FEATURE) || Features::enabled(static::CORPORATE_FEATURE) || Features::enabled(static::INVOICE_FEATURE);
    }

    public static function postalSource(): string
    {
        return System::lookup_postal_source() === static::SOURCE_JAPANPOST_API ? static::SOURCE_JAPANPOST_API : static::SOURCE_LOCAL;
    }

    /** The application ID of the Web-API of the National Tax Agency, null when it is not set. */
    public static function ntaAppId(): ?string
    {
        $id = trim(strval(System::lookup_nta_app_id()));
        return $id === '' ? null : $id;
    }

    /**
     * The 7 digits of a postal code as typed: "123-4567", "〒123-4567", "１２３ー４５６７"; null
     * when it is not one.
     */
    public static function normalizePostalCode(?string $value): ?string
    {
        $value = static::halfWidth(strval($value));
        $value = str_replace('〒', '', $value);
        $value = preg_replace('/[\s\-‐－―ー−]/u', '', $value) ?? '';
        return preg_match('/\A[0-9]{7}\z/', $value) === 1 ? $value : null;
    }

    /** A postal code as it is written: "123-4567". */
    public static function formatPostalCode(string $code): string
    {
        return preg_match('/\A[0-9]{7}\z/', $code) === 1 ? substr($code, 0, 3) . '-' . substr($code, 3) : $code;
    }

    /**
     * A digital address of Japan Post (7 letters and digits, with one letter at least) as typed;
     * null when it is not one.
     */
    public static function normalizeDigitalAddress(?string $value): ?string
    {
        $value = strtoupper(static::halfWidth(strval($value)));
        $value = preg_replace('/[\s\-]/u', '', $value) ?? '';
        return preg_match('/\A(?=.*[A-Z])[A-Z0-9]{7}\z/', $value) === 1 ? $value : null;
    }

    /**
     * The 13 digits of a corporate number as typed (spaces and hyphens taken off, full-width
     * digits too), with a right check digit; null otherwise.
     */
    public static function normalizeCorporateNumber(?string $value): ?string
    {
        $value = static::halfWidth(strval($value));
        $value = preg_replace('/[\s\-‐－―ー−]/u', '', $value) ?? '';
        if (preg_match('/\A[0-9]{13}\z/', $value) !== 1) {
            return null;
        }
        return static::checkDigit(substr($value, 1)) === intval($value[0]) ? $value : null;
    }

    /**
     * Whether the value looks like a corporate number (13 digits), right or not: a search by the
     * number, not by the name.
     */
    public static function looksLikeNumber(?string $value): bool
    {
        $value = static::halfWidth(strval($value));
        $value = preg_replace('/[\s\-‐－―ー−]/u', '', $value) ?? '';
        return preg_match('/\A[0-9]{13}\z/', $value) === 1;
    }

    /**
     * The check digit of the 12 digits of a corporate number (and of the number of an invoice
     * registration): 9 - (the sum of each digit times 1 or 2, from the right, mod 9).
     */
    public static function checkDigit(string $twelve): int
    {
        $sum = 0;
        $digits = strrev($twelve);
        for ($n = 1; $n <= 12; $n++) {
            $sum += intval($digits[$n - 1]) * ($n % 2 === 1 ? 1 : 2);
        }
        return 9 - ($sum % 9);
    }

    /**
     * An invoice registration number as typed ("T" and 13 digits; full-width, lowercase, spaces
     * and hyphens are taken); null otherwise. The check digit is not asked here
     * (invoiceCheckDigitOk).
     */
    public static function normalizeInvoiceNumber(?string $value): ?string
    {
        $value = strtoupper(static::halfWidth(strval($value)));
        $value = preg_replace('/[\s\-‐－―ー−]/u', '', $value) ?? '';
        return preg_match('/\AT[0-9]{13}\z/', $value) === 1 ? $value : null;
    }

    /**
     * Whether the check digit of an invoice registration number is right: the one of the corporate
     * number for a company ("T" and its corporate number). The numbers of the sole proprietors are
     * other numbers: the Web-API decides for them (InvoiceCheck).
     */
    public static function invoiceCheckDigitOk(string $number): bool
    {
        return preg_match('/\AT([0-9]{13})\z/', $number, $match) === 1 && static::normalizeCorporateNumber($match[1]) !== null;
    }

    /**
     * A name to compare with another: the width, the spaces, and the kind of the company written
     * short or long ("（株）", "株式会社") made the same.
     */
    public static function comparableName(?string $name): string
    {
        $name = static::halfWidth(strval($name));
        if (function_exists('normalizer_normalize')) {
            $name = strval(normalizer_normalize($name, \Normalizer::FORM_KC) ?: $name);
        }
        $name = preg_replace('/\s+/u', '', $name) ?? '';
        $name = str_replace(
            ['(株)', '(有)', '(合)', '(同)', '(資)', '(名)', '(一社)', '(一財)', '(公社)', '(公財)', '(特非)', '(医)', '(学)', '(宗)', '(福)'],
            ['株式会社', '有限会社', '合同会社', '合同会社', '合資会社', '合名会社', '一般社団法人', '一般財団法人', '公益社団法人', '公益財団法人', '特定非営利活動法人', '医療法人', '学校法人', '宗教法人', '社会福祉法人'],
            $name
        );
        return mb_strtolower($name);
    }

    /** Full-width letters, digits and symbols made half-width (the kana stay as they are). */
    public static function halfWidth(string $value): string
    {
        return mb_convert_kana($value, 'as', 'UTF-8');
    }

    /**
     * What the script of the forms needs (address_lookup.js): the addresses of the searches and
     * the texts. No secret.
     *
     * @return array<string, mixed>
     */
    public static function scriptConfig(): array
    {
        $texts = [];
        foreach (['too_many_requests', 'failed', 'close', 'type_more', 'searching', 'not_found', 'postal_title', 'postal_choose', 'postal_kept', 'postal_candidate', 'postal_apply', 'address_title', 'address_placeholder', 'address_button', 'digital_address', 'corporate_title', 'corporate_placeholder', 'corporate_button', 'corporate_number', 'closed'] as $key) {
            $texts[$key] = strval(exmtrans('lookup.script.' . $key));
        }
        // the terms of use of the corporate number Web-API (article 6): shown with the companies found
        $texts['corporate_notice'] = strval(exmtrans('lookup.notice.corporate'));
        return [
            'urls' => [
                'postal_code' => admin_urls('webapi', 'postal_lookup', 'code'),
                'postal_address' => admin_urls('webapi', 'postal_lookup', 'address'),
                'corporate' => admin_urls('webapi', 'corporate_lookup', 'search'),
            ],
            'digital' => static::postalSource() === static::SOURCE_JAPANPOST_API,
            'texts' => $texts,
        ];
    }

    /**
     * An error of a service, as the user reads it.
     */
    public static function errorMessage(LookupException $ex): string
    {
        $message = strval(exmtrans('lookup.errors.' . $ex->reason));
        return $ex->detail === '' ? $message : $message . ' (' . $ex->detail . ')';
    }
}
