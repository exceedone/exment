<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Model\DocumentIssuer;

/**
 * What the issuer still needs for each kind of document (4.4 of the design of ISS02990): the
 * marks on the page of the issuer, and the note a screen of documents shows before it issues one.
 *
 * - every kind: the name and the address;
 * - a delivery note and a receipt: the registration number too (a qualified invoice may be one);
 * - an invoice: the registration number and the bank account;
 * - a quote and an order: no registration number and no bank account (they are not invoices).
 */
class DocumentIssuerCheck
{
    public const KINDS = ['quote', 'order', 'delivery', 'invoice', 'receipt'];

    protected const NEEDS = [
        'quote' => ['name', 'address'],
        'order' => ['name', 'address'],
        'delivery' => ['name', 'address', 'registration_number'],
        'invoice' => ['name', 'address', 'registration_number', 'bank_account'],
        'receipt' => ['name', 'address', 'registration_number'],
    ];

    /**
     * The items the issuer needs for the kind (an unknown kind: the name and the address).
     *
     * @return array<int, string>
     */
    public static function needs(string $kind): array
    {
        return self::NEEDS[$kind] ?? ['name', 'address'];
    }

    /**
     * The items still empty (all of them without an issuer).
     *
     * @return array<int, string>
     */
    public static function missing(?DocumentIssuer $issuer, string $kind): array
    {
        $missing = [];
        foreach (static::needs($kind) as $key) {
            $value = isset($issuer) ? $issuer->{$key} : null;
            if (!is_string($value) || trim($value) === '') {
                $missing[] = $key;
            }
        }
        return $missing;
    }
}
