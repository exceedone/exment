<?php

namespace Exceedone\Exment\Services\Login\Saml;

/**
 * A short check of the SAML response the IdP posts to the ACS, before onelogin/php-saml processes
 * it. A response a SAML IdP sends never has these: a DOCTYPE or an entity, a signature method that
 * is not public-key (HMAC), an XPath or XSLT transform in a signature, or a very large size. Such
 * a response is refused here, whatever the version of onelogin/php-saml installed.
 *
 * The check does not verify anything else: the signature, the issuer, the conditions and so on
 * are verified by onelogin/php-saml.
 */
class SamlResponseCheck
{
    /** The largest decoded response accepted (bytes), when config('exment.saml_response_max_bytes') is not set. */
    public const DEFAULT_MAX_BYTES = 524288;

    public const REASON_NOT_TEXT = 'not_text';
    public const REASON_TOO_LARGE = 'too_large';
    public const REASON_DOCTYPE = 'doctype';
    public const REASON_INVALID_XML = 'invalid_xml';
    public const REASON_SIGNATURE_METHOD = 'signature_method';
    public const REASON_TRANSFORM = 'transform';

    /** Transforms a SAML signature does not use, and which are refused. */
    public const REFUSED_TRANSFORMS = [
        'http://www.w3.org/TR/1999/REC-xpath-19991116',
        'http://www.w3.org/2002/06/xmldsig-filter2',
        'http://www.w3.org/TR/1999/REC-xslt-19991116',
    ];

    /**
     * Checks the SAMLResponse as posted (base64). Null when it may be processed, or the reason
     * (one of the REASON_ constants) when it is refused. A request without a response is left to
     * onelogin/php-saml, which reports it.
     *
     * @param mixed $posted the SAMLResponse parameter as posted
     */
    public static function check($posted, ?int $maxBytes = null): ?string
    {
        if (is_null($posted) || $posted === '') {
            return null;
        }
        if (!is_string($posted)) {
            return static::REASON_NOT_TEXT;
        }

        $maxBytes = $maxBytes ?? static::maxBytes();
        // base64 is 4/3 of the size (and line breaks): refused before it is decoded
        if (strlen($posted) > $maxBytes * 2) {
            return static::REASON_TOO_LARGE;
        }
        $xml = base64_decode($posted);
        if ($xml === false || $xml === '') {
            return static::REASON_INVALID_XML;
        }

        return static::checkXml($xml, $maxBytes);
    }

    /**
     * Checks the decoded XML of a response. Null when it may be processed, or the reason.
     */
    public static function checkXml(string $xml, ?int $maxBytes = null): ?string
    {
        $maxBytes = $maxBytes ?? static::maxBytes();
        if (strlen($xml) > $maxBytes) {
            return static::REASON_TOO_LARGE;
        }
        // before it is parsed
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xml)) {
            return static::REASON_DOCTYPE;
        }

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            // no network, no entity substitution, no DTD loading
            $loaded = $dom->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || is_null($dom->documentElement)) {
            return static::REASON_INVALID_XML;
        }
        // another encoding than the one the pattern above reads
        foreach ($dom->childNodes as $node) {
            if ($node->nodeType === XML_DOCUMENT_TYPE_NODE) {
                return static::REASON_DOCTYPE;
            }
        }

        $xpath = new \DOMXPath($dom);

        // public-key signatures only (RSA, ECDSA, DSA): not a shared secret (HMAC)
        foreach (static::algorithms($xpath, 'SignatureMethod') as $algorithm) {
            if (stripos($algorithm, 'hmac') !== false) {
                return static::REASON_SIGNATURE_METHOD;
            }
        }
        foreach (static::algorithms($xpath, 'Transform') as $algorithm) {
            if (in_array(strtolower(trim($algorithm)), array_map('strtolower', static::REFUSED_TRANSFORMS), true)) {
                return static::REASON_TRANSFORM;
            }
        }

        return null;
    }

    /**
     * The largest decoded response accepted (bytes).
     */
    public static function maxBytes(): int
    {
        $value = intval(config('exment.saml_response_max_bytes', static::DEFAULT_MAX_BYTES));
        return $value > 0 ? $value : static::DEFAULT_MAX_BYTES;
    }

    /**
     * The Algorithm of the elements with this local name, whatever their prefix.
     *
     * @return array<int, string>
     */
    protected static function algorithms(\DOMXPath $xpath, string $localName): array
    {
        $result = [];
        $nodes = $xpath->query("//*[local-name()='{$localName}']/@Algorithm");
        if ($nodes === false) {
            return $result;
        }
        foreach ($nodes as $node) {
            $result[] = (string) $node->nodeValue;
        }
        return $result;
    }
}
