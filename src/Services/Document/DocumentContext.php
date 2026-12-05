<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Model\DocumentIssuer;

/**
 * What the renderer needs besides the layout: the record, the issuer, the images (files of
 * Exment only) and whether the person may print the seal of an issuer.
 *
 * ExmentDocumentContext answers for the login user; a test gives its own.
 */
interface DocumentContext
{
    public function record(): DocumentRecord;

    /**
     * The issuer of the code, or the default one (null).
     */
    public function issuer(?string $code): ?DocumentIssuer;

    /**
     * The content of a file of Exment (by its uuid), or null. Never a URL nor a path.
     */
    public function image(?string $uuid): ?string;

    /**
     * Whether the person may print the seal of the issuer.
     */
    public function maySeal(DocumentIssuer $issuer): bool;

    /**
     * When the PDF is made (@system.date).
     */
    public function now(): \DateTimeInterface;
}
