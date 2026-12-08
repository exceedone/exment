<?php

namespace Exceedone\Exment\Tests;

/**
 * Keys and certificates for the tests of the SAML login (made once for a name).
 */
class SamlTestKeys
{
    /** @var array<string, array{0: string, 1: string}> */
    protected static $made = [];

    /**
     * A private key and its certificate (PEM).
     *
     * @return array{0: string, 1: string}
     */
    public static function keyAndCert(string $name): array
    {
        if (!isset(static::$made[$name])) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $csr = $key !== false ? openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']) : false;
            $x509 = $key !== false && $csr instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']) : false;
            if ($key === false || $x509 === false || !openssl_pkey_export($key, $pem) || !openssl_x509_export($x509, $cert)) {
                throw new \RuntimeException('The key of the test could not be made: ' . openssl_error_string());
            }
            static::$made[$name] = [$pem, $cert];
        }
        return static::$made[$name];
    }
}
