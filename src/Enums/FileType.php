<?php

namespace Exceedone\Exment\Enums;

class FileType extends EnumBase
{
    /**
     * custom value's column(file, image)
     */
    public const CUSTOM_VALUE_COLUMN = '1';

    /**
     * Custom value's document
     */
    public const CUSTOM_VALUE_DOCUMENT = '2';

    /**
     * User avatar
     */
    public const AVATAR = '3';

    /**
     * System icon, logo, etc
     */
    public const SYSTEM = '4';

    /**
     * Custom form column
     */
    public const CUSTOM_FORM_COLUMN = '5';

    /**
     * Public form logo etc.
     */
    public const PUBLIC_FORM = '6';

    /*
     * '7' is used by Exment SaaS (its AI OCR files): Exment does not use it.
     * '50' to '99' are kept for Exment SaaS and the plugins: Exment does not use them.
     */

    /**
     * The logo and the seal of the issuer of the documents (document_issuer): only the system
     * administrators open them by their URL (the seal is not a public image). It was '7' in the
     * release candidates of 7.3.0: the migration 2026_12_19 makes those files '8'.
     */
    public const DOCUMENT_ISSUER = '8';
}
